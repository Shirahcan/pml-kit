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

    /** @return string the session's status after this turn */
    public function step(WorkHost $host, WorkContext $ctx, string $goal): string
    {
        $id = $ctx->sessionId;
        if (($paused = $this->overBudget($host, $id)) !== null) {
            return $paused;
        }

        $tools = [];
        foreach ($host->tools($ctx->kind) as $tool) {
            $tools[$tool->name()] = $tool;
        }

        try {
            $reply = $host->model($id, self::TASK, [
                'goal' => $goal,
                'kind' => $ctx->kind,
                'kind_rules' => $host->kindRules($ctx->kind),
                'tools' => $this->describe($tools, $ctx),
                'log' => $host->log($id),
            ]);
        } catch (\Throwable $e) {
            $host->append($id, ['type' => 'error', 'summary' => 'I could not decide my next step: '.$e->getMessage()]);
            $host->status($id, self::FAILED);

            return self::FAILED;
        }

        if (is_string($say = $reply['say'] ?? null) && trim($say) !== '') {
            $host->append($id, ['type' => 'say', 'summary' => trim($say)]);
        }

        foreach ((array) ($reply['needs'] ?? []) as $need) {
            $name = is_array($need) ? (string) ($need['tool'] ?? '') : '';
            $input = is_array($need) && is_array($need['input'] ?? null) ? $need['input'] : [];
            $why = is_array($need) ? trim((string) ($need['why'] ?? '')) : '';
            $tool = $tools[$name] ?? null;
            if ($tool === null || ! $ctx->allows($tool)) {
                $host->append($id, ['type' => 'refused', 'tool' => $name, 'summary' => $tool === null
                    ? "There is no tool called \"{$name}\"."
                    : "{$name} cannot be used in this session.", 'data' => ['input' => $input]]);

                continue;
            }
            $host->append($id, ['type' => 'need', 'tool' => $name, 'summary' => $why !== '' ? $why : "I'm using {$name}.", 'data' => ['input' => $input]]);

            try {
                $result = $tool->run($input, $ctx);
            } catch (\Throwable $e) {
                $host->append($id, ['type' => 'error', 'tool' => $name, 'summary' => "{$name} failed: ".$e->getMessage()]);

                continue;
            }

            if ($result->outcome === WorkResult::FAIL) {
                $host->append($id, ['type' => 'refused', 'tool' => $name, 'summary' => $result->summary]);

                continue;
            }
            $host->append($id, ['type' => 'result', 'tool' => $name, 'summary' => $result->summary, 'data' => $result->data]);
            if ($result->outcome === WorkResult::PAUSE) {
                $status = $result->waitingFor === WorkResult::WAIT_TAB ? self::WAITING_FOR_TAB : self::WAITING_FOR_YOU;
                $host->status($id, $status, ['tool' => $name] + $result->data);

                return $status;
            }
        }

        $status = ($reply['done'] ?? false) === true ? self::DONE : self::RUNNING;
        $host->status($id, $status);

        return $status;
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
