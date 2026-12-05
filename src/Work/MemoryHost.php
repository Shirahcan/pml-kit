<?php

namespace Shirahcan\Pml\Work;

/**
 * A host whose sessions keep a working memory and read resources in full, chunk by chunk (owner 2026-12-05, plan
 * porter-resource-memory 5). A {@see WorkHost} that also implements this, and says {@see usesMemory()} for a session,
 * gets the memory path in {@see WorkLoop}; every other host runs exactly as before.
 */
interface MemoryHost
{
    /** Whether this session runs on memory and chunk turns (a product gate decides). */
    public function usesMemory(string $sessionId): bool;

    public function memory(string $sessionId): WorkMemory;

    /** @return list<string> the deltas the last turn refused, told to the model once on its next turn */
    public function lastRefusals(string $sessionId): array;

    /** @param list<string> $refused */
    public function saveMemory(string $sessionId, WorkMemory $memory, array $refused): void;

    public function quotes(): QuoteResolver;

    /**
     * The next chunk the session must read, from the host's own reading queue (a read once started is read to its last
     * chunk), or null when nothing is queued.
     *
     * @return array{handle: string, chunk: int, of: int, text: string, about?: string}|null
     */
    public function nextChunk(string $sessionId): ?array;

    /** Records that the chunk was served and read (the host's read ledger; "read in full" is the host's fact). */
    public function chunkServed(string $sessionId, array $chunk): void;
}
