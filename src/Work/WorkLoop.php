<?php

namespace Shirahcan\Pml\Work;

/**
 * One turn of a work session (Porter work sessions, 2026-12-03). Porter reads the goal and the log, declares what it
 * needs as tool calls (the model routes; code never guesses), the tools run, everything is logged, and the session
 * either carries on, waits (for the user or their tab), is done, or failed.
 *
 * The budget is checked BEFORE every model call: an unset limit and a reached limit both pause with a plain question,
 * never a silent stop and never a call over the ceiling.
 *
 * The product runs this inside a queued job (never inside a web request) and calls {@see step()} until the status is
 * not `running`.
 */
final class WorkLoop
{
    public const TASK = 'porter.work_step';

    public const RUNNING = 'running';

    public const WAITING_FOR_YOU = 'waiting_for_you';

    public const WAITING_FOR_TAB = 'waiting_for_tab';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const STOPPED = 'stopped';

    /** The kind of question the budget pause asks; the product's "carry on" answer raises the session's allowance. */
    public const BUDGET_QUESTION = 'budget';

    /** A chunk turn: the model reads one chunk of a resource into its memory (plan porter-resource-memory 5). */
    public const CHUNK_TASK = 'porter.work_chunk';

    /** A normal turn on the memory path: the same as TASK, with the working memory and its delta contract. */
    public const MEMORY_TASK = 'porter.work_step_memory';

    /** @return string the session's status after this turn */
    public function step(WorkHost $host, WorkContext $ctx, string $goal): string
    {
        $id = $ctx->sessionId;
        $memory = $host instanceof MemoryHost && $host->usesMemory($id) ? $host : null;
        // A read once started is read to its last chunk: chunk turns come before the budget check (owner 2026-12-05).
        if ($memory !== null && ($chunk = $memory->nextChunk($id)) !== null) {
            return $this->readChunk($host, $memory, $ctx, $goal, $chunk);
        }
        if (($paused = $this->overBudget($host, $id)) !== null) {
            return $paused;
        }

        $tools = [];
        foreach ($host->tools($ctx->kind) as $tool) {
            // Each path offers only its own tools: resources by handle with memory, log records without.
            if ($memory !== null ? $tool instanceof LogPathTool : $tool instanceof MemoryPathTool) {
                continue;
            }
            $tools[$tool->name()] = $tool;
        }

        $vars = [
            'goal' => $goal,
            'kind' => $ctx->kind,
            'kind_rules' => $host->kindRules($ctx->kind),
            'tools' => $this->describe($tools, $ctx),
            'log' => $host->log($id),
        ];
        if ($memory !== null) {
            $vars['memory'] = $memory->memory($id)->forModel();
            $vars['memory_refused'] = $memory->lastRefusals($id);
        }
        try {
            $reply = $host->model($id, $memory !== null ? self::MEMORY_TASK : self::TASK, $vars);
        } catch (\Throwable $e) {
            $host->append($id, ['type' => 'error', 'summary' => 'I could not decide my next step: '.$e->getMessage()]);
            $host->status($id, self::FAILED);

            return self::FAILED;
        }
        if ($memory !== null) {
            $this->remember($memory, $id, WorkMemory::deltas($reply['memory'] ?? []));
        }

        if (is_string($say = $reply['say'] ?? null) && trim($say) !== '') {
            $host->append($id, ['type' => 'say', 'summary' => trim($say)]);
        }

        // A turn in which a tool was refused or broke never ends the session, even if the reply said done: the model
        // claimed done before it saw the refusal (2026-12-06: a helper session ended "done" on a refused save).
        $unanswered = false;
        foreach ((array) ($reply['needs'] ?? []) as $need) {
            $name = is_array($need) ? (string) ($need['tool'] ?? '') : '';
            $input = is_array($need) && is_array($need['input'] ?? null) ? $need['input'] : [];
            $why = is_array($need) ? trim((string) ($need['why'] ?? '')) : '';
            if ($name === '' && $input === []) {
                continue; // an empty entry asks for nothing (2026-12-05: 4 times in 3 sessions, logged as a refusal)
            }
            $tool = $tools[$name] ?? null;
            if ($name === '') {
                $host->append($id, ['type' => 'refused', 'tool' => '', 'summary' => 'A need named no tool. Name one of: '
                    .implode(', ', array_keys(array_filter($tools, fn ($t) => $ctx->allows($t)))).'.', 'data' => ['input' => $input]]);
                $unanswered = true;

                continue;
            }
            if ($tool === null || ! $ctx->allows($tool)) {
                $host->append($id, ['type' => 'refused', 'tool' => $name, 'summary' => $tool === null
                    ? "There is no tool called \"{$name}\"."
                    : "{$name} cannot be used in this session.", 'data' => ['input' => $input]]);
                $unanswered = true;

                continue;
            }
            if ($why === '' && $tool instanceof StatesItsStep) {
                try {
                    $why = trim($tool->stepLine($input));
                } catch (\Throwable) {
                    $why = '';
                }
            }
            $host->append($id, ['type' => 'need', 'tool' => $name, 'summary' => $why !== '' ? $why : "I'm using {$name}.", 'data' => ['input' => $input]]);

            try {
                $result = $tool->run($input, $ctx);
            } catch (\Throwable $e) {
                $host->append($id, ['type' => 'error', 'tool' => $name, 'summary' => "{$name} failed: ".$e->getMessage()]);
                $unanswered = true;

                continue;
            }

            if ($result->outcome === WorkResult::FAIL) {
                $host->append($id, ['type' => 'refused', 'tool' => $name, 'summary' => $result->summary]);
                $unanswered = true;

                continue;
            }
            $host->append($id, ['type' => 'result', 'tool' => $name, 'summary' => $result->summary, 'data' => $result->data]);
            if ($result->outcome === WorkResult::PAUSE) {
                $status = $result->waitingFor === WorkResult::WAIT_TAB ? self::WAITING_FOR_TAB : self::WAITING_FOR_YOU;
                $host->status($id, $status, ['tool' => $name] + $result->data);

                return $status;
            }
        }

        $status = ($reply['done'] ?? false) === true && ! $unanswered ? self::DONE : self::RUNNING;
        $host->status($id, $status);

        return $status;
    }

    /**
     * One chunk into memory. The model's only answer is memory deltas and what the chunk covers; the chunk is marked
     * served only after the model read it, so a failed call reads the same chunk again next turn.
     *
     * @param  array{handle: string, chunk: int, of: int, text: string, about?: string}  $chunk
     */
    private function readChunk(WorkHost $host, MemoryHost $memory, WorkContext $ctx, string $goal, array $chunk): string
    {
        $id = $ctx->sessionId;
        try {
            $reply = $host->model($id, self::CHUNK_TASK, [
                'goal' => $goal,
                'kind' => $ctx->kind,
                'memory' => $memory->memory($id)->forModel(),
                'memory_refused' => $memory->lastRefusals($id),
                'chunk' => $chunk,
            ]);
        } catch (\Throwable $e) {
            $host->append($id, ['type' => 'error', 'tool' => 'read', 'summary' => "I could not read chunk {$chunk['chunk']} of {$chunk['of']} of {$chunk['handle']}: ".$e->getMessage()]);
            $host->status($id, self::FAILED);

            return self::FAILED;
        }
        $refused = $this->remember($memory, $id, WorkMemory::deltas($reply['memory'] ?? []));
        $memory->chunkServed($id, $chunk);
        $covered = trim((string) ($reply['covered'] ?? ''));
        $host->append($id, ['type' => 'result', 'tool' => 'read', 'summary' => "I read chunk {$chunk['chunk']} of {$chunk['of']} of {$chunk['handle']}".($covered !== '' ? ": {$covered}" : '.'),
            'data' => ['handle' => $chunk['handle'], 'chunk' => $chunk['chunk'], 'of' => $chunk['of'], 'refused' => $refused]]);
        $host->status($id, self::RUNNING);

        return self::RUNNING;
    }

    /** @param list<array<string, mixed>> $deltas @return list<string> the refusals */
    private function remember(MemoryHost $memory, string $id, array $deltas): array
    {
        [$next, $refused] = $memory->memory($id)->apply(array_values(array_filter($deltas, 'is_array')), $memory->quotes());
        $memory->saveMemory($id, $next, $refused);

        return $refused;
    }

    /** The pause the budget asks for, or null when there is room for another model call. */
    private function overBudget(WorkHost $host, string $id): ?string
    {
        $limits = $host->limits($id);
        if ($limits['calls'] === null || $limits['tokens'] === null) {
            $question = 'My budget for work sessions is not set up yet, so I have not started. Ask an admin to set it in the platform values.';
            $host->append($id, ['type' => 'question', 'summary' => $question, 'data' => ['kind' => self::BUDGET_QUESTION, 'unset' => true]]);
            $host->status($id, self::WAITING_FOR_YOU, ['question' => $question, 'kind' => self::BUDGET_QUESTION, 'choices' => ['stop']]);

            return self::WAITING_FOR_YOU;
        }
        $spent = $host->spent($id);
        if ($spent['calls'] >= $limits['calls'] || $spent['tokens'] >= $limits['tokens']) {
            $question = 'I have used my budget for this session. Shall I carry on for another round?';
            $host->append($id, ['type' => 'question', 'summary' => $question, 'data' => ['kind' => self::BUDGET_QUESTION, 'spent' => $spent, 'limits' => $limits]]);
            $host->status($id, self::WAITING_FOR_YOU, ['question' => $question, 'kind' => self::BUDGET_QUESTION, 'choices' => ['carry_on', 'stop']]);

            return self::WAITING_FOR_YOU;
        }

        return null;
    }

    /**
     * @param  array<string, WorkTool>  $tools
     * @return list<array<string, mixed>> only the tools this session may use, each fully described
     */
    private function describe(array $tools, WorkContext $ctx): array
    {
        $out = [];
        foreach ($tools as $name => $tool) {
            if ($ctx->allows($tool)) {
                $out[] = ['name' => $name] + $tool->describe();
            }
        }

        return $out;
    }
}
