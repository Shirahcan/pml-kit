<?php

namespace Shirahcan\Pml\Tests\Swl;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Psl\Parser;
use Shirahcan\Pml\Swl\Limits;
use Shirahcan\Pml\Swl\Runner;

/**
 * Disposable helpers 02b: an SWL run over a host. Reads and writes go through the host and each records one plain
 * step; a dry run never commits or sends; a live run commits only when nothing threw; a refused write, a fault or a
 * cap rolls everything back (and `try` cannot swallow a refusal or a cap); a host failure is handed back to report.
 */
class RunnerTest extends TestCase
{
    private FakeHost $host;

    protected function setUp(): void
    {
        $this->host = new FakeHost;
    }

    private function runSwl(string $source, string $mode = Runner::DRY, array $inputs = [], ?Limits $limits = null): array
    {
        return Runner::run((new Parser)->parseProgram($source), $this->host, $inputs, $mode, $limits);
    }

    public function test_reads_go_through_the_host_and_each_records_a_plain_step(): void
    {
        $r = $this->runSwl('const open = db.case.where({status: "open"})
ui.say(`${list.length(open)} open, first for ${open[0].client.name}, fee ${money.format(open[0].fee, "CAD")}`)
return [me.name, today(), input.note]', Runner::DRY, ['note' => 'hi']);

        $this->assertTrue($r['ok'], json_encode($r['error']));
        $this->assertSame(['Consultant One', '2026-12-06', 'hi'], $r['value']);
        $this->assertSame([['line' => 'Found 2 case records', 'outcome' => 'done']], $r['steps']);
        $this->assertSame([['kind' => 'say', 'text' => '2 open, first for Maria Garcia, fee $100 CAD']], $r['ui']);
    }

    public function test_ask_names_the_next_form_and_what_it_carries_and_the_next_step_reads_carried(): void
    {
        $first = $this->runSwl('const c = db.case.first({status: "open"})
ui.say(`Found ${c.client.name}`)
ask("rename", {case_id: c.id})');

        $this->assertTrue($first['ok'], json_encode($first['error']));
        $this->assertSame('ask', $first['ui'][1]['kind']);
        $this->assertSame('rename', $first['ui'][1]['form']);
        $this->assertArrayHasKey('case_id', $first['ui'][1]['carried']);

        $next = Runner::run((new Parser)->parseProgram('return carried.case_id'), $this->host, [], Runner::DRY, null, ['case_id' => 'c-1']);
        $this->assertSame('c-1', $next['value']);

        $alone = $this->runSwl('return carried.case_id');
        $this->assertTrue($alone['ok'], json_encode($alone['error']));
        $this->assertNull($alone['value']);
    }

    public function test_a_dry_run_never_commits_and_a_live_run_does(): void
    {
        $source = 'const c = db.case.find("c1")
c.update({status: "closed"})';

        $dry = $this->runSwl($source);
        $this->assertTrue($dry['ok']);
        $this->assertSame('open', $this->host->db['case']['c1']['status'], 'a dry run rolls back');
        $this->assertSame(['Opened a case', 'Updated Spousal Sponsorship'], array_column($dry['steps'], 'line'));
        $this->assertSame([['op' => 'update', 'model' => 'case', 'id' => 'c1', 'fields' => ['status' => 'closed']]], $dry['changes']);

        $live = $this->runSwl($source, Runner::LIVE);
        $this->assertTrue($live['ok']);
        $this->assertSame('closed', $this->host->db['case']['c1']['status']);
    }

    public function test_a_throw_after_a_write_rolls_the_live_run_back_and_says_so(): void
    {
        $r = $this->runSwl('db.case.find("c1").update({status: "closed"})
throw "The bank is closed today."', Runner::LIVE);

        $this->assertFalse($r['ok']);
        $this->assertSame('uncaught-throw', $r['error']['code']);
        $this->assertSame('The bank is closed today.', $r['error']['message']);
        $this->assertSame('open', $this->host->db['case']['c1']['status']);
        $this->assertSame(['rolled back', 'rolled back'], array_column($r['steps'], 'outcome'));
    }

    public function test_a_refused_write_ends_the_run_with_the_reason_and_try_cannot_swallow_it(): void
    {
        $r = $this->runSwl('const c = db.case.find("c1")
c.update({status: "closed"})
try { c.update({fee: 1}) } catch (e) { ui.say("ignored") }', Runner::LIVE);

        $this->assertFalse($r['ok']);
        $this->assertSame('refused', $r['error']['code']);
        $this->assertSame("You can't change the fee here.", $r['error']['message']);
        $this->assertSame([], $r['ui'], 'the catch never ran');
        $this->assertSame('open', $this->host->db['case']['c1']['status'], 'the allowed write before it rolled back too');
        $this->assertSame(['refused', "You can't change the fee here."], [$r['steps'][2]['outcome'], $r['steps'][2]['reason']]);
    }

    public function test_a_dry_run_checks_an_action_and_never_runs_it(): void
    {
        $dry = $this->runSwl('actions.reassign(db.case.find("c1"), "p2")');
        $this->assertTrue($dry['ok']);
        $this->assertSame(0, $this->host->ran, 'a calendar or a payment is not undone by a rollback, so it never runs');
        $this->assertSame('p1', $this->host->db['case']['c1']['client']);
        $this->assertContains('Would reassign', array_column($dry['steps'], 'line'));

        $refused = $this->runSwl('actions.reassign(db.case.find("c3"), "p2")');
        $this->assertSame('Only the consultant on the case can reassign it.', $refused['error']['message'], 'the check still refuses');
    }

    public function test_a_live_action_runs_last_so_a_failure_in_the_program_never_reaches_it(): void
    {
        $r = $this->runSwl('const result = actions.reassign(db.case.find("c1"), "p2")
db.case.find("c1").update({status: "closed"})
if (result != null) { ui.say("saw a result") }
throw "Something later failed."', Runner::LIVE);

        $this->assertFalse($r['ok']);
        $this->assertSame(0, $this->host->ran, 'the action was only checked: the program failed before the queue ran');
        $this->assertSame([], $r['stranded']);
        $this->assertSame([], $r['ui'], 'a program never sees an action\'s result');
    }

    public function test_an_action_that_ran_before_a_later_one_failed_is_stranded_for_a_person(): void
    {
        $r = $this->runSwl('db.case.find("c1").update({status: "closed"})
actions.reassign(db.case.find("c1"), "p2")
actions.charge()', Runner::LIVE);

        $this->assertFalse($r['ok']);
        $this->assertSame('The card was declined.', $r['error']['message']);
        $this->assertSame(1, $this->host->ran, 'the first action ran (an outside effect, not undone)');
        $this->assertSame('open', $this->host->db['case']['c1']['status'], 'the database rolled back');
        $this->assertSame([['line' => 'Ran reassign', 'outcome' => 'kept', 'kept' => true]], $r['stranded']);
        // find, update, find (all undone), the reassign that ran (kept), the charge (refused)
        $this->assertSame(['rolled back', 'rolled back', 'rolled back', 'kept', 'refused'], array_column($r['steps'], 'outcome'));
    }

    public function test_an_action_runs_its_own_policy(): void
    {
        $ok = $this->runSwl('actions.reassign(db.case.find("c1"), "p2")', Runner::LIVE);
        $this->assertTrue($ok['ok']);
        $this->assertSame('p2', $this->host->db['case']['c1']['client']);

        $no = $this->runSwl('actions.reassign(db.case.find("c3"), "p2")', Runner::LIVE);
        $this->assertFalse($no['ok']);
        $this->assertSame('Only the consultant on the case can reassign it.', $no['error']['message']);
    }

    public function test_notifications_wait_for_a_live_commit(): void
    {
        $source = 'notify(db.case.find("c1").client, "case_reminder", {when: "today"})';

        $this->runSwl($source);
        $this->assertSame([], $this->host->sent, 'a dry run never sends');

        $this->runSwl($source."\nthrow \"stop\"", Runner::LIVE);
        $this->assertSame([], $this->host->sent, 'a failed live run never sends');

        $live = $this->runSwl($source, Runner::LIVE);
        $this->assertSame([['to' => 'p1', 'template' => 'case_reminder']], $this->host->sent);
        $this->assertContains('Emailed Maria Garcia', array_column($live['steps'], 'line'));

        $unknown = $this->runSwl('notify(me, "anything_goes", {})', Runner::LIVE);
        $this->assertFalse($unknown['ok'], 'an unregistered template is refused when queued, before anything commits');
        $this->assertSame('refused', $unknown['error']['code']);
        $this->assertCount(1, $this->host->sent);
    }

    public function test_every_cap_stops_the_run_and_none_can_be_caught(): void
    {
        foreach ([
            ['try { while (true) { } } catch (e) { }', new Limits(loopIterations: 50), 'limit-loop'],
            ['try { while (true) { } } catch (e) { }', new Limits(steps: 300), 'budget-exceeded'],
            ['function f(n) { return f(n + 1) }
try { f(0) } catch (e) { }', new Limits(depth: 10), 'limit-depth'],
            ['for (const i of [1, 2, 3]) { db.case.where({}) }', new Limits(rowsRead: 5), 'limit-rows'],
            ['let n = 0
while (true) { n += 1 }', new Limits(wallMs: 0, loopIterations: 1_000_000, steps: 1_000_000), 'limit-time'],
        ] as [$source, $limits, $code]) {
            $r = $this->runSwl($source, Runner::DRY, [], $limits);
            $this->assertFalse($r['ok'], $code);
            $this->assertSame($code, $r['error']['code']);
        }
    }

    public function test_a_host_failure_is_handed_back_to_report_and_changes_nothing(): void
    {
        $this->host->failRelation = new \RuntimeException('SQLSTATE[HY000]: connection lost');

        $r = $this->runSwl('const c = db.case.find("c1")
c.update({status: "closed"})
return c.client.name', Runner::LIVE);

        $this->assertFalse($r['ok']);
        $this->assertSame('host-error', $r['error']['code']);
        $this->assertStringNotContainsString('SQLSTATE', $r['error']['message']);
        $this->assertSame('SQLSTATE[HY000]: connection lost', $r['exception']->getMessage());
        $this->assertSame('open', $this->host->db['case']['c1']['status']);
    }

    public function test_a_record_field_cannot_be_written_directly(): void
    {
        $r = $this->runSwl('const c = db.case.find("c1")
c.status = "closed"', Runner::LIVE);

        $this->assertFalse($r['ok']);
        $this->assertSame('type-mismatch', $r['error']['code']);
        $this->assertSame('open', $this->host->db['case']['c1']['status']);
    }
}
