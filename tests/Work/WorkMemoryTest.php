<?php

namespace Shirahcan\Pml\Tests\Work;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Work\QuoteResolver;
use Shirahcan\Pml\Work\WorkMemory;

/** Working memory: deltas applied by code, every quote checked (owner 2026-12-05). */
final class WorkMemoryTest extends TestCase
{
    private function quotes(): QuoteResolver
    {
        return new class implements QuoteResolver
        {
            public function quoted(string $handle, string $quote, ?int $line): bool
            {
                return $handle === 'source #4' && $quote === 'the first box takes the whole code' && ($line === null || $line === 40);
            }
        };
    }

    public function test_a_quoted_fact_is_kept_and_a_paraphrase_is_refused(): void
    {
        [$m, $refused] = (new WorkMemory)->apply([
            ['op' => 'add_fact', 'text' => 'Typing the code in the first box fills all six', 'cites' => [['handle' => 'source #4', 'line' => 40, 'quote' => 'the first box takes the whole code']]],
            ['op' => 'add_fact', 'text' => 'invented', 'cites' => [['handle' => 'source #4', 'line' => 40, 'quote' => 'the first box accepts everything']]],
            ['op' => 'add_fact', 'text' => 'no source', 'cites' => []],
        ], $this->quotes());

        $this->assertCount(1, $m->facts);
        $this->assertSame('F1', $m->facts[0]['id']);
        $this->assertCount(2, $refused);
        $this->assertStringContainsString('is not in source #4 at line 40', $refused[0]);
        $this->assertSame(1, $m->version);
    }

    public function test_nothing_is_removed_without_a_reason_and_removals_are_kept(): void
    {
        [$m] = (new WorkMemory)->apply([['op' => 'add_fact', 'text' => 't', 'cites' => [['handle' => 'source #4', 'quote' => 'the first box takes the whole code']]]], $this->quotes());
        [$same, $refused] = $m->apply([['op' => 'remove_fact', 'id' => 'F1']], $this->quotes());
        [$gone] = $m->apply([['op' => 'remove_fact', 'id' => 'F1', 'why' => 'the page changed']], $this->quotes());

        $this->assertCount(1, $same->facts);
        $this->assertStringContainsString('say why', $refused[0]);
        $this->assertSame([], $gone->facts);
        $this->assertSame([['id' => 'F1', 'why' => 'the page changed']], $gone->removed);
    }

    public function test_plan_decisions_and_questions_round_trip(): void
    {
        [$m] = (new WorkMemory)->apply([
            ['op' => 'set_plan', 'steps' => ['read /register', 'read the code page']],
            ['op' => 'add_question', 'text' => 'Does the sixth digit submit by itself?'],
        ], $this->quotes());
        [$m2] = $m->apply([['op' => 'close_question', 'id' => 'Q1', 'answer' => 'yes, see F1']], $this->quotes());
        $back = WorkMemory::fromArray(json_decode(json_encode($m2->toArray()), true));

        $this->assertSame(['read /register', 'read the code page'], $back->plan);
        $this->assertSame([], $back->questions);
        $this->assertSame(['Does the sixth digit submit by itself? -> yes, see F1'], $back->decisions);
        $this->assertSame(2, $back->version);
        $this->assertArrayNotHasKey('removed', $back->forModel());
    }

    public function test_deltas_are_found_inside_any_wrapper_the_model_puts_round_them(): void
    {
        $fact = ['op' => 'add_fact', 'text' => 'x', 'cites' => [['handle' => 'page #1', 'quote' => 'x']]];
        $plan = ['op' => 'set_plan', 'plan' => ['a']];

        $this->assertSame([$fact, $plan], WorkMemory::deltas([$fact, $plan]), 'the asked shape');
        $this->assertSame([$fact, $plan], WorkMemory::deltas(['changes' => [$fact, $plan]]), 'the judge wrapped the list');
        $this->assertSame([$fact], WorkMemory::deltas($fact), 'one delta on its own');
        $this->assertSame([$fact, $plan], WorkMemory::deltas([['deltas' => [$fact]], $plan]), 'a wrapper inside the list');
        $this->assertSame([], WorkMemory::deltas('nothing'));
        $this->assertSame([], WorkMemory::deltas(null));
    }
}
