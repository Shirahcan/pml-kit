<?php

namespace Shirahcan\Pml\Work;

/**
 * What a tool's run came to: done with data, a pause (waiting for the user or for their browser tab), or a failure the
 * model reads on its next turn. Every outcome carries a first-person summary for the card ("I read 12 routes").
 */
final class WorkResult
{
    public const OK = 'ok';

    public const PAUSE = 'pause';

    public const FAIL = 'fail';

    /** Waiting for the user to answer or decide. */
    public const WAIT_YOU = 'you';

    /** Waiting for the user's browser tab to run a step. */
    public const WAIT_TAB = 'tab';

    /** @param array<string, mixed> $data */
    private function __construct(
        public readonly string $outcome,
        public readonly string $summary,
        public readonly array $data = [],
        public readonly ?string $waitingFor = null,
    ) {}

    /** @param array<string, mixed> $data */
    public static function ok(array $data, string $summary): self
    {
        return new self(self::OK, $summary, $data);
    }

    /** @param array<string, mixed> $payload what the card shows while it waits (a question, a proposal, a script) */
    public static function pause(string $waitingFor, array $payload, string $summary): self
    {
        if (! in_array($waitingFor, [self::WAIT_YOU, self::WAIT_TAB], true)) {
            throw new \InvalidArgumentException("A work step waits for \"you\" or \"tab\", not \"{$waitingFor}\".");
        }

        return new self(self::PAUSE, $summary, $payload, $waitingFor);
    }

    public static function fail(string $why): self
    {
        return new self(self::FAIL, $why);
    }
}
