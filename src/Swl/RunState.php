<?php

namespace Shirahcan\Pml\Swl;

/**
 * What one SWL run collects as it goes (disposable helpers 02b): the plain steps the person sees, the changes for
 * the audit, the notifications held until commit, the page output (`ui.*`, `ask`), and the rows read against the cap.
 */
final class RunState
{
    /** @var list<array{line: string, outcome: string, reason?: string}> */
    public array $steps = [];

    /** @var list<array<string, mixed>> */
    public array $changes = [];

    /** @var list<array{person: PslRecord, template: string, data: array<string, mixed>}> */
    public array $notifications = [];

    /** @var list<array<string, mixed>> */
    public array $ui = [];

    private int $rows = 0;

    public function __construct(private readonly Limits $limits) {}

    /** `$kept`: an action with an outside effect that already ran; a later failure cannot roll it back. */
    public function did(string $line, bool $kept = false): void
    {
        $this->steps[] = ['line' => $line, 'outcome' => 'done'] + ($kept ? ['kept' => true] : []);
    }

    public function refused(string $line, string $reason): void
    {
        $this->steps[] = ['line' => $line, 'outcome' => 'refused', 'reason' => $reason];
    }

    /** A live run failed after these steps: what they did was undone, except an action that already ran outside. */
    public function rolledBack(): void
    {
        foreach ($this->steps as &$step) {
            if ($step['outcome'] === 'done') {
                $step['outcome'] = ($step['kept'] ?? false) ? 'kept' : 'rolled back';
            }
        }
    }

    public function read(int $rows): void
    {
        $this->rows += $rows;
        if ($this->rows > $this->limits->rowsRead) {
            throw new SwlLimit('limit-rows', 'The script read too many records and was stopped.');
        }
    }
}
