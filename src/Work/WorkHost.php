<?php

namespace Shirahcan\Pml\Work;

/**
 * What a product provides so a work session can run (the kit stores nothing): the session's log and status, the model
 * call (the product calls ai-service and counts what it spent), the tools for a kind, the kind's own rules, and the
 * budget. Portify's host is `App\Services\Porter\Work\PorterWorkHost`.
 */
interface WorkHost
{
    /** @return list<array<string, mixed>> the steps so far, oldest first */
    public function log(string $sessionId): array;

    /** @param array{type: string, tool?: ?string, summary: string, data?: array<string, mixed>} $step */
    public function append(string $sessionId, array $step): void;

    /** @param array<string, mixed>|null $waiting what the card shows while the session waits */
    public function status(string $sessionId, string $status, ?array $waiting = null): void;

    /**
     * One model call for this session, counted against its budget.
     *
     * @param  array<string, mixed>  $vars
     * @return array<string, mixed> the model's JSON reply
     */
    public function model(string $sessionId, string $task, array $vars): array;

    /** @return list<WorkTool> */
    public function tools(string $kind): array;

    /** The kind's own guidance for the model (e.g. generate_tests: map first, then one sub-feature at a time). */
    public function kindRules(string $kind): string;

    /** @return array{calls: int, tokens: int} */
    public function spent(string $sessionId): array;

    /** @return array{calls: ?int, tokens: ?int} null when the limit is not configured */
    public function limits(string $sessionId): array;
}
