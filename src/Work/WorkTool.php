<?php

namespace Shirahcan\Pml\Work;

/**
 * One thing a work session can do (Porter work sessions, 2026-12-03). The model picks tools by their description, so
 * `describe()` must say what the tool is for, when to use it and when NOT to (owner 2026-11-25: models route, not code).
 *
 * Tiers decide WHERE a tool may run: reading is allowed everywhere; acting for the user (each write confirmed) may run on
 * production in later kinds; test-data tools run on a test server only. The product's {@see WorkContext} names the tiers
 * a session may use.
 */
interface WorkTool
{
    /** Reads only: dumps, knowledge, a read-only browse. */
    public const TIER_READ = 'read';

    /** Acts for the signed-in user; every write is confirmed by them first. */
    public const TIER_ACT = 'act';

    /** Makes or changes TEST data; a test server only. */
    public const TIER_TEST_DATA = 'test_data';

    public const TIERS = [self::TIER_READ, self::TIER_ACT, self::TIER_TEST_DATA];

    /** The name the model calls it by, e.g. `read_dump`. */
    public function name(): string;

    public function tier(): string;

    /**
     * @return array{purpose: string, when: string, when_not: string, input_schema: array<string, mixed>}
     */
    public function describe(): array;

    /** @param array<string, mixed> $input */
    public function run(array $input, WorkContext $ctx): WorkResult;
}
