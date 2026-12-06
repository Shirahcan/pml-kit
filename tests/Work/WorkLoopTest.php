<?php

namespace Shirahcan\Pml\Tests\Work;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Work\WorkContext;
use Shirahcan\Pml\Work\WorkHost;
use Shirahcan\Pml\Work\WorkLoop;
use Shirahcan\Pml\Work\WorkResult;
use Shirahcan\Pml\Work\WorkTool;

/** Porter work sessions (2026-12-03): one turn reads, runs tools in order, logs everything, pauses, and keeps to budget. */
final class WorkLoopTest extends TestCase
{
    private function tool(string $name, string $tier, \Closure $run): WorkTool
    {
        return new class($name, $tier, $run) implements WorkTool
        {
            public array $calls = [];

            public function __construct(private string $n, private string $t, private \Closure $r) {}

            public function name(): string
            {
                return $this->n;
            }

            public function tier(): string
            {
                return $this->t;
            }

            public function describe(): array
            {
                return ['purpose' => "Does {$this->n}.", 'when' => 'When asked.', 'when_not' => 'Otherwise.', 'input_schema' => []];
            }

            public function run(array $input, WorkContext $ctx): WorkResult
            {
                $this->calls[] = $input;

                return ($this->r)($input);
            }
        };
    }

    /** @param list<WorkTool> $tools */
    private function host(array $tools, array|\Closure $reply, array $limits = ['calls' => 10, 'tokens' => 100000], array $spent = ['calls' => 0, 'tokens' => 0]): WorkHost
    {
        return new class($tools, $reply, $limits, $spent) implements WorkHost
        {
            public array $steps = [];

            public array $statuses = [];

            public array $modelVars = [];

            public function __construct(private array $t, private mixed $reply, private array $lim, private array $sp) {}

            public function log(string $sessionId): array
            {
                return $this->steps;
            }

            public function append(string $sessionId, array $step): void
            {
                $this->steps[] = $step;
            }

            public function status(string $sessionId, string $status, ?array $waiting = null): void
            {
                $this->statuses[] = [$status, $waiting];
            }

            public function model(string $sessionId, string $task, array $vars): array
            {
                $this->modelVars = $vars;

                return $this->reply instanceof \Closure ? ($this->reply)() : $this->reply;
            }

            public function tools(string $kind): array
            {
                return $this->t;
            }

            public function kindRules(string $kind): string
            {
                return 'Map first.';
            }

            public function spent(string $sessionId): array
            {
                return $this->sp;
            }

            public function limits(string $sessionId): array
            {
                return $this->lim;
            }
        };
    }

    private function ctx(array $tiers = [WorkTool::TIER_READ]): WorkContext
    {
        return new WorkContext('s1', 'owner-1', 'generate_tests', $tiers);
    }

    public function test_two_tools_run_in_order_and_everything_is_logged(): void
    {
        $a = $this->tool('read_dump', WorkTool::TIER_READ, fn () => WorkResult::ok(['rows' => 3], 'I read 3 routes.'));
        $b = $this->tool('read_knowledge', WorkTool::TIER_READ, fn () => WorkResult::ok([], 'I read 1 entry.'));
        $host = $this->host([$a, $b], ['say' => 'I am starting with the routes.', 'needs' => [
            ['tool' => 'read_dump', 'input' => ['kind' => 'route'], 'why' => 'I need the client routes.'],
            ['tool' => 'read_knowledge', 'input' => ['words' => 'booking'], 'why' => 'I check what users are told.'],
        ]]);

        $status = (new WorkLoop)->step($host, $this->ctx(), 'client journey');

        $this->assertSame(WorkLoop::RUNNING, $status);
        $this->assertSame(['say', 'need', 'result', 'need', 'result'], array_column($host->steps, 'type'));
        $this->assertSame('I read 3 routes.', $host->steps[2]['summary']);
        $this->assertSame([['kind' => 'route']], $a->calls);
        $this->assertSame('Map first.', $host->modelVars['kind_rules']);
        $this->assertSame(['read_dump', 'read_knowledge'], array_column($host->modelVars['tools'], 'name'));
    }

    public function test_a_need_without_a_why_is_stated_by_the_tool_and_the_models_why_wins(): void
    {
        $saves = new class implements \Shirahcan\Pml\Work\StatesItsStep
        {
            public function name(): string
            {
                return 'write_demo';
            }

            public function tier(): string
            {
                return WorkTool::TIER_READ;
            }

            public function describe(): array
            {
                return ['purpose' => 'Saves a demo.', 'when' => 'When written.', 'when_not' => 'Otherwise.', 'input_schema' => []];
            }

            public function stepLine(array $input): string
            {
                return "I am saving the demo \"{$input['title']}\" as a draft.";
            }

            public function run(array $input, WorkContext $ctx): WorkResult
            {
                return WorkResult::ok([], 'Saved.');
            }
        };
        $plain = $this->tool('read_dump', WorkTool::TIER_READ, fn () => WorkResult::ok([], 'Read.'));
        $host = $this->host([$saves, $plain], ['needs' => [
            ['tool' => 'write_demo', 'input' => ['title' => 'Sign-up']],
            ['tool' => 'write_demo', 'input' => ['title' => 'Sign-up'], 'why' => 'I save the fixed captions.'],
            ['tool' => 'read_dump', 'input' => []],
        ]]);

        (new WorkLoop)->step($host, $this->ctx(), 'demo');

        $needs = array_values(array_filter($host->steps, fn ($s) => $s['type'] === 'need'));
        $this->assertSame('I am saving the demo "Sign-up" as a draft.', $needs[0]['summary']);
        $this->assertSame('I save the fixed captions.', $needs[1]['summary'], "the model's own why wins");
        $this->assertSame("I'm using read_dump.", $needs[2]['summary'], 'a tool that cannot say keeps the plain line');
    }

    public function test_a_pause_stops_the_turn_before_the_next_tool(): void
    {
        $ask = $this->tool('ask_user', WorkTool::TIER_READ, fn () => WorkResult::pause(WorkResult::WAIT_YOU, ['question' => 'Which case types?'], 'I asked which case types count.'));
        $after = $this->tool('read_dump', WorkTool::TIER_READ, fn () => WorkResult::ok([], 'x'));
        $host = $this->host([$ask, $after], ['needs' => [['tool' => 'ask_user', 'input' => []], ['tool' => 'read_dump', 'input' => []]]]);

        $status = (new WorkLoop)->step($host, $this->ctx(), 'goal');

        $this->assertSame(WorkLoop::WAITING_FOR_YOU, $status);
        $this->assertSame([], $after->calls, 'nothing runs after a pause');
        $this->assertSame('Which case types?', end($host->statuses)[1]['question']);
    }

    public function test_a_browser_step_waits_for_the_tab(): void
    {
        $browse = $this->tool('browse', WorkTool::TIER_READ, fn () => WorkResult::pause(WorkResult::WAIT_TAB, ['script' => 'goto /x'], 'I am opening /x.'));
        $host = $this->host([$browse], ['needs' => [['tool' => 'browse', 'input' => []]]]);

        $this->assertSame(WorkLoop::WAITING_FOR_TAB, (new WorkLoop)->step($host, $this->ctx(), 'goal'));
    }

    public function test_an_unknown_tool_and_a_tool_outside_the_tiers_are_refused_and_logged(): void
    {
        $make = $this->tool('server_make', WorkTool::TIER_TEST_DATA, fn () => WorkResult::ok([], 'made'));
        $host = $this->host([$make], ['needs' => [['tool' => 'delete_everything', 'input' => []], ['tool' => 'server_make', 'input' => []]]]);

        (new WorkLoop)->step($host, $this->ctx([WorkTool::TIER_READ]), 'goal');

        $this->assertSame(['refused', 'refused'], array_column($host->steps, 'type'));
        $this->assertStringContainsString('no tool called "delete_everything"', $host->steps[0]['summary']);
        $this->assertSame([], $make->calls);
        $this->assertSame([], $host->modelVars['tools'], 'a tool outside the tiers is never even offered');
    }

    public function test_an_empty_need_is_skipped_and_a_nameless_one_is_told_the_tool_names(): void
    {
        $read = $this->tool('read_page', WorkTool::TIER_READ, fn () => WorkResult::ok([], 'read'));
        $host = $this->host([$read], ['needs' => [[], ['tool' => '', 'input' => []], ['tool' => '', 'input' => ['page' => 3]]]]);

        (new WorkLoop)->step($host, $this->ctx([WorkTool::TIER_READ]), 'goal');

        $this->assertSame(['refused'], array_column($host->steps, 'type'), 'two empty entries ask for nothing; only the one with input is answered');
        $this->assertStringContainsString('Name one of: read_page.', $host->steps[0]['summary']);
    }

    public function test_a_failed_tool_is_logged_for_the_model_and_the_turn_goes_on(): void
    {
        $bad = $this->tool('read_dump', WorkTool::TIER_READ, fn () => WorkResult::fail('No dump of kind "x".'));
        $boom = $this->tool('read_knowledge', WorkTool::TIER_READ, fn () => throw new \RuntimeException('db down'));
        $host = $this->host([$bad, $boom], ['needs' => [['tool' => 'read_dump', 'input' => []], ['tool' => 'read_knowledge', 'input' => []]], 'done' => true]);

        // The reply said done, but it was written before the refusals: the model must see them (2026-12-06: a helper
        // session ended "done" on a refused save, with nothing saved).
        $this->assertSame(WorkLoop::RUNNING, (new WorkLoop)->step($host, $this->ctx(), 'goal'));
        $this->assertSame(['need', 'refused', 'need', 'error'], array_column($host->steps, 'type'));
    }

    public function test_done_is_honoured_when_every_tool_answered(): void
    {
        $read = $this->tool('read_dump', WorkTool::TIER_READ, fn () => WorkResult::ok([], 'read'));
        $host = $this->host([$read], ['needs' => [['tool' => 'read_dump', 'input' => []]], 'done' => true]);

        $this->assertSame(WorkLoop::DONE, (new WorkLoop)->step($host, $this->ctx(), 'goal'));
    }

    public function test_a_model_failure_fails_the_session_with_the_reason(): void
    {
        $host = $this->host([], fn () => throw new \RuntimeException('provider timeout'));

        $this->assertSame(WorkLoop::FAILED, (new WorkLoop)->step($host, $this->ctx(), 'goal'));
        $this->assertStringContainsString('provider timeout', $host->steps[0]['summary']);
    }

    public function test_an_unset_budget_pauses_before_any_model_call(): void
    {
        $host = $this->host([], fn () => throw new \LogicException('the model must not be called'), ['calls' => null, 'tokens' => 1000]);

        $this->assertSame(WorkLoop::WAITING_FOR_YOU, (new WorkLoop)->step($host, $this->ctx(), 'goal'));
        $this->assertStringContainsString('not set up yet', $host->steps[0]['summary']);
    }

    public function test_a_reached_budget_asks_to_carry_on(): void
    {
        $host = $this->host([], fn () => throw new \LogicException('the model must not be called'), ['calls' => 5, 'tokens' => 1000], ['calls' => 5, 'tokens' => 10]);

        $this->assertSame(WorkLoop::WAITING_FOR_YOU, (new WorkLoop)->step($host, $this->ctx(), 'goal'));
        $this->assertSame(['carry_on', 'stop'], end($host->statuses)[1]['choices']);
    }

    public function test_a_pause_only_waits_for_you_or_the_tab(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        WorkResult::pause('someone', [], 'x');
    }
}
