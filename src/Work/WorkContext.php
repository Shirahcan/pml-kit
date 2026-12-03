<?php

namespace Shirahcan\Pml\Work;

/** The session a tool runs in: whose it is, what kind, and which tool tiers it may use. */
final class WorkContext
{
    /** @param list<string> $allowedTiers */
    public function __construct(
        public readonly string $sessionId,
        public readonly string $ownerId,
        public readonly string $kind,
        public readonly array $allowedTiers,
    ) {}

    public function allows(WorkTool $tool): bool
    {
        return in_array($tool->tier(), $this->allowedTiers, true);
    }
}
