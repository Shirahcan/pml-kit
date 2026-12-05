<?php

namespace Shirahcan\Pml\Tests\Work;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Work\MemoryHost;
use Shirahcan\Pml\Work\QuoteResolver;
use Shirahcan\Pml\Work\WorkContext;
use Shirahcan\Pml\Work\WorkHost;
use Shirahcan\Pml\Work\WorkLoop;
use Shirahcan\Pml\Work\WorkMemory;
use Shirahcan\Pml\Work\WorkTool;

/** The memory path (0.48.0, owner 2026-12-05): chunk turns read a resource in full; memory changes by deltas. */
final class WorkLoopMemoryTest extends TestCase
{
    private function host(array $queue, array $replies, array $limits = ['calls' => 10, 'tokens' => 100000], array $spent = ['calls' => 0, 'tokens' => 0]): WorkHost&MemoryHost
    {
        return new class($queue, $replies, $limits, $spent) implements WorkHost, MemoryHost
        {
            public array $steps = [];

            public array $tasks = [];

            public array $served = [];

            public WorkMemory $mem;

            public array $refused = [];

            public function __construct(public array $queue, private array $replies, private array $lim, private array $sp)
            {
                $this->mem = new WorkMemory;
            }

            public function log(string $sessionId): array
            {
                return $this->steps;
            }

            public function append(string $sessionId, array $step): void
            {
                $this->steps[] = $step;
            }

            public function status(string $sessionId, string $status, ?array $waiting = null): void {}

            public function model(string $sessionId, string $task, array $vars): array
            {
                $this->tasks[] = [$task, $vars];
                $r = array_shift($this->replies) ?? [];
                if ($r instanceof \Throwable) {
                    throw $r;
                }

                return $r;
            }

            public array $extra = [];

            public function tools(string $kind): array
            {
                return $this->extra;
            }

            public function kindRules(string $kind): string
            {
                return '';
            }

            public function spent(string $sessionId): array
            {
                return $this->sp;
            }

            public function limits(string $sessionId): array
            {
                return $this->lim;
            }

            public function usesMemory(string $sessionId): bool
            {
                return true;
            }

            public function memory(string $sessionId): WorkMemory
            {
                return $this->mem;
            }

            public function lastRefusals(string $sessionId): array
            {
                return $this->refused;
            }

            public function saveMemory(string $sessionId, WorkMemory $memory, array $refused): void
            {
                [$this->mem, $this->refused] = [$memory, $refused];
            }

            public function quotes(): QuoteResolver
            {
                return new class implements QuoteResolver
                {
                    public function quoted(string $handle, string $quote, ?int $line): bool
                    {
                        return $quote === 'Create account';
                    }
                };
            }

            public function nextChunk(string $sessionId): ?array
            {
                return $this->queue[0] ?? null;
            }

            public function chunkServed(string $sessionId, array $chunk): void
            {
                $this->served[] = $chunk['chunk'];
                array_shift($this->queue);
            }
        };
    }

    private function ctx(): WorkContext
    {
        return new WorkContext('s1', 'owner-1', 'walkthrough', [WorkTool::TIER_READ]);
    }

    private function chunk(int $k): array
    {
        return ['handle' => 'page #7', 'chunk' => $k, 'of' => 3, 'text' => "line {$k}"];
    }

    public function test_a_queued_read_runs_chunk_turns_to_the_end_even_over_budget(): void
    {
        $fact = ['op' => 'add_fact', 'text' => 'the button', 'cites' => [['handle' => 'page #7', 'line' => 3, 'quote' => 'Create account']]];
        $host = $this->host([$this->chunk(1), $this->chunk(2), $this->chunk(3)],
            [['memory' => [$fact], 'covered' => 'the form'], ['memory' => [], 'covered' => 'links'], ['covered' => 'footer'], ['done' => true]],
            ['calls' => 1, 'tokens' => 10], ['calls' => 5, 'tokens' => 99]);
        $loop = new WorkLoop;

        foreach (range(1, 3) as $_) {
            $this->assertSame(WorkLoop::RUNNING, $loop->step($host, $this->ctx(), 'g'));
        }

        $this->assertSame([1, 2, 3], $host->served, 'every chunk, in order, though the budget is spent');
        $this->assertSame([WorkLoop::CHUNK_TASK, WorkLoop::CHUNK_TASK, WorkLoop::CHUNK_TASK], array_column($host->tasks, 0));
        $this->assertSame('line 2', $host->tasks[1][1]['chunk']['text']);
        $this->assertSame('the button', $host->tasks[1][1]['memory']['facts'][0]['text'], 'the memory carries what chunk 1 gave');
        $this->assertSame('I read chunk 1 of 3 of page #7: the form', $host->steps[0]['summary']);
        // Queue empty: the next turn is a normal turn, and the budget applies again.
        $this->assertSame(WorkLoop::WAITING_FOR_YOU, $loop->step($host, $this->ctx(), 'g'));
    }

    public function test_a_refused_delta_is_told_to_the_model_next_turn_and_a_failed_read_is_not_marked_served(): void
    {
        $bad = ['op' => 'add_fact', 'text' => 'x', 'cites' => [['handle' => 'page #7', 'quote' => 'Sign up now']]];
        $host = $this->host([], [['memory' => [$bad], 'say' => 'reading'], ['done' => true]]);
        $loop = new WorkLoop;

        $loop->step($host, $this->ctx(), 'g');
        $loop->step($host, $this->ctx(), 'g');

        $this->assertSame([], $host->mem->facts);
        $this->assertStringContainsString('"Sign up now" is not in page #7', $host->tasks[1][1]['memory_refused'][0]);
        $this->assertSame(WorkLoop::MEMORY_TASK, $host->tasks[0][0], 'a normal turn on the memory path');
    }

    public function test_each_path_offers_only_its_own_tools(): void
    {
        $host = $this->host([], [['done' => true]]);
        $host->extra = [
            new class implements \Shirahcan\Pml\Work\MemoryPathTool
            {
                public function name(): string { return 'read_resource'; }

                public function tier(): string { return WorkTool::TIER_READ; }

                public function describe(): array { return ['purpose' => 'p']; }

                public function run(array $input, WorkContext $ctx): \Shirahcan\Pml\Work\WorkResult { return \Shirahcan\Pml\Work\WorkResult::ok([], 'ok'); }
            },
            new class implements \Shirahcan\Pml\Work\LogPathTool
            {
                public function name(): string { return 'open_page'; }

                public function tier(): string { return WorkTool::TIER_READ; }

                public function describe(): array { return ['purpose' => 'p']; }

                public function run(array $input, WorkContext $ctx): \Shirahcan\Pml\Work\WorkResult { return \Shirahcan\Pml\Work\WorkResult::ok([], 'ok'); }
            },
        ];

        (new WorkLoop)->step($host, $this->ctx(), 'g');

        $this->assertSame(['read_resource'], array_column($host->tasks[0][1]['tools'], 'name'));
    }

    public function test_a_failed_chunk_read_is_not_marked_served(): void
    {
        $host = $this->host([$this->chunk(1)], [new \RuntimeException('model down')]);

        $this->assertSame(WorkLoop::FAILED, (new WorkLoop)->step($host, $this->ctx(), 'g'));
        $this->assertSame([], $host->served, 'the same chunk is read again when the session resumes');
        $this->assertStringContainsString('could not read chunk 1 of 3 of page #7', $host->steps[0]['summary']);
    }
}
