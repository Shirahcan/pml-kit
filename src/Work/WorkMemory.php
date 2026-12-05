<?php

namespace Shirahcan\Pml\Work;

/**
 * An assistant's working memory in a work session (owner 2026-12-05, plan porter-resource-memory 4): what it is doing,
 * what it decided, what it still has to find out, and what it knows, every fact citing the resource it came from with a
 * verbatim quote. Passed whole every turn; resources themselves never are.
 *
 * It changes only by DELTAS the assistant returns and code applies ({@see apply()}): a model rewriting a long memory
 * drops things silently, a delta makes every loss explicit (`remove_fact` needs a reason). Every cited quote is checked
 * against its resource, so a paraphrase or an invented fact is refused at the source and the refusal goes back to the
 * assistant on its next turn.
 */
final class WorkMemory
{
    public const OPS = ['add_fact', 'replace_fact', 'remove_fact', 'set_plan', 'add_decision', 'add_question', 'close_question'];

    /**
     * @param  list<string>  $plan
     * @param  list<string>  $decisions
     * @param  list<array{id: string, text: string}>  $questions
     * @param  list<array{id: string, text: string, cites: list<array{handle: string, line?: ?int, quote: string}>}>  $facts
     * @param  list<array{id: string, why: string}>  $removed
     */
    public function __construct(
        public readonly int $version = 0,
        public readonly array $plan = [],
        public readonly array $decisions = [],
        public readonly array $questions = [],
        public readonly array $facts = [],
        public readonly array $removed = [],
        public readonly int $nextId = 1,
    ) {}

    /** @param array<string, mixed>|null $data */
    public static function fromArray(?array $data): self
    {
        $d = $data ?? [];

        return new self((int) ($d['version'] ?? 0), array_values((array) ($d['plan'] ?? [])), array_values((array) ($d['decisions'] ?? [])),
            array_values((array) ($d['questions'] ?? [])), array_values((array) ($d['facts'] ?? [])), array_values((array) ($d['removed'] ?? [])),
            (int) ($d['next_id'] ?? 1));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['version' => $this->version, 'plan' => $this->plan, 'decisions' => $this->decisions, 'questions' => $this->questions,
            'facts' => $this->facts, 'removed' => $this->removed, 'next_id' => $this->nextId];
    }

    /** The memory as the assistant reads it each turn (no bookkeeping). @return array<string, mixed> */
    public function forModel(): array
    {
        return ['plan' => $this->plan, 'decisions' => $this->decisions, 'open_questions' => $this->questions, 'facts' => $this->facts];
    }

    /**
     * The deltas in a model's `memory` answer, whatever wrapper the model put round them: a list of deltas (the asked
     * shape), one delta on its own, or an object holding the list under any key (`{"changes": [...]}`, seen from the
     * audit judge 2026-12-05, when every one of its facts was refused as an op-less delta).
     *
     * @return list<array<string, mixed>>
     */
    public static function deltas(mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }
        if (array_is_list($raw)) {
            $out = [];
            foreach ($raw as $item) {
                if (is_array($item)) {
                    $out = array_merge($out, isset($item['op']) || ! self::wraps($item) ? [$item] : self::deltas($item));
                }
            }

            return $out;
        }
        if (isset($raw['op'])) {
            return [$raw];
        }
        $out = [];
        foreach ($raw as $value) {
            if (is_array($value)) {
                $out = array_merge($out, self::deltas($value));
            }
        }

        return $out;
    }

    /** An op-less object whose values hold deltas: a wrapper, not a delta. */
    private static function wraps(array $item): bool
    {
        foreach ($item as $value) {
            if (is_array($value) && $value !== [] && (array_is_list($value) || isset($value['op']))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Applies the deltas in order. A delta that fails a check is skipped and named; the rest still apply.
     *
     * @param  list<array<string, mixed>>  $deltas
     * @return array{0: self, 1: list<string>} the new memory and the refusals
     */
    public function apply(array $deltas, QuoteResolver $quotes): array
    {
        [$plan, $decisions, $questions, $facts, $removed, $next] = [$this->plan, $this->decisions, $this->questions, $this->facts, $this->removed, $this->nextId];
        $refused = [];
        foreach ($deltas as $i => $d) {
            $op = (string) ($d['op'] ?? '');
            $n = $i + 1;
            switch ($op) {
                case 'add_fact':
                case 'replace_fact':
                    $text = trim((string) ($d['text'] ?? ''));
                    $cites = array_values(array_filter((array) ($d['cites'] ?? []), 'is_array'));
                    if ($text === '' || $cites === []) {
                        $refused[] = "delta {$n} ({$op}): a fact needs its text and at least one citation (handle, line, verbatim quote).";
                        break;
                    }
                    $bad = array_values(array_filter($cites, fn ($c) => ! $quotes->quoted((string) ($c['handle'] ?? ''), (string) ($c['quote'] ?? ''),
                        isset($c['line']) && $c['line'] !== null ? (int) $c['line'] : null)));
                    if ($bad !== []) {
                        $refused[] = "delta {$n} ({$op}): ".implode('; ', array_map(fn ($c) => '"'.mb_substr((string) ($c['quote'] ?? ''), 0, 80).'" is not in '
                            .($c['handle'] ?? '?').(isset($c['line']) ? ' at line '.$c['line'] : ''), $bad)).'. Quote the resource word for word.';
                        break;
                    }
                    $cites = array_map(fn ($c) => ['handle' => (string) $c['handle'], 'line' => isset($c['line']) ? (int) $c['line'] : null, 'quote' => (string) $c['quote']], $cites);
                    if ($op === 'add_fact') {
                        $facts[] = ['id' => 'F'.$next++, 'text' => $text, 'cites' => $cites];
                        break;
                    }
                    $at = self::indexOf($facts, (string) ($d['id'] ?? ''));
                    if ($at === null) {
                        $refused[] = "delta {$n} (replace_fact): no fact ".($d['id'] ?? '?').'.';
                        break;
                    }
                    $facts[$at] = ['id' => $facts[$at]['id'], 'text' => $text, 'cites' => $cites];
                    break;
                case 'remove_fact':
                    $at = self::indexOf($facts, (string) ($d['id'] ?? ''));
                    $why = trim((string) ($d['why'] ?? ''));
                    if ($at === null || $why === '') {
                        $refused[] = "delta {$n} (remove_fact): ".($at === null ? 'no fact '.($d['id'] ?? '?') : 'say why it is removed').'.';
                        break;
                    }
                    $removed[] = ['id' => $facts[$at]['id'], 'why' => $why];
                    array_splice($facts, $at, 1);
                    break;
                case 'set_plan':
                    $plan = array_values(array_filter(array_map(fn ($s) => trim((string) $s), (array) ($d['steps'] ?? [])), fn ($s) => $s !== ''));
                    break;
                case 'add_decision':
                    $t = trim((string) ($d['text'] ?? ''));
                    $t === '' ? $refused[] = "delta {$n} (add_decision): empty." : $decisions[] = $t;
                    break;
                case 'add_question':
                    $t = trim((string) ($d['text'] ?? ''));
                    $t === '' ? $refused[] = "delta {$n} (add_question): empty." : $questions[] = ['id' => 'Q'.$next++, 'text' => $t];
                    break;
                case 'close_question':
                    $at = self::indexOf($questions, (string) ($d['id'] ?? ''));
                    if ($at === null) {
                        $refused[] = "delta {$n} (close_question): no question ".($d['id'] ?? '?').'.';
                        break;
                    }
                    $answer = trim((string) ($d['answer'] ?? ''));
                    if ($answer !== '') {
                        $decisions[] = "{$questions[$at]['text']} -> {$answer}";
                    }
                    array_splice($questions, $at, 1);
                    break;
                default:
                    $refused[] = "delta {$n}: unknown op \"{$op}\" (use ".implode(', ', self::OPS).').';
            }
        }

        return [new self($this->version + 1, $plan, $decisions, $questions, $facts, $removed, $next), $refused];
    }

    /** @param list<array{id: string}> $items */
    private static function indexOf(array $items, string $id): ?int
    {
        foreach ($items as $i => $item) {
            if (($item['id'] ?? null) === $id) {
                return $i;
            }
        }

        return null;
    }
}
