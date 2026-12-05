<?php

namespace Shirahcan\Pml\Tests\Work;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Work\WorkLog;

/** The model's log never carries a page record, only its handle (owner 2026-12-04, page by page). */
final class WorkLogTest extends TestCase
{
    public function test_a_record_is_shown_by_its_handle_never_whole(): void
    {
        $record = ['look' => ['buttons' => ['No, it is for me'], 'texts' => array_fill(0, 500, 'agreement words')]];
        $out = WorkLog::compact([
            ['seq' => 7, 'type' => 'result', 'tool' => 'browse', 'summary' => 'I read page #7', 'data' => ['page' => '/client/cases/{id}', 'record' => $record]],
        ]);

        $this->assertStringNotContainsString('No, it is for me', $out[0]['data']);
        $this->assertStringContainsString('page #7', $out[0]['data']);
        $this->assertStringContainsString('/client/cases/{id}', $out[0]['data'], 'what the record is about stays');
        $this->assertSame('I read page #7', $out[0]['summary']);
    }

    public function test_plain_data_is_cut_by_age_and_says_so(): void
    {
        $big = ['rows' => str_repeat('x', 5000)];
        $log = [];
        foreach (range(1, 6) as $seq) {
            $log[] = ['seq' => $seq, 'type' => 'result', 'data' => $big];
        }
        $out = WorkLog::compact($log, 4, 20000, 3000);

        $this->assertStringEndsWith('...(cut)', $out[0]['data'], 'an older step is cut');
        $this->assertStringEndsNotWith('...(cut)', $out[5]['data'], 'a recent one is whole');
        $this->assertSame(['seq' => 1, 'type' => 'say', 'summary' => 'hi'], WorkLog::compact([['seq' => 1, 'type' => 'say', 'summary' => 'hi']])[0], 'a step with no data is untouched');
    }

    public function test_a_code_read_is_whole_while_recent_then_shown_by_its_handle(): void
    {
        $read = fn (int $seq) => ['seq' => $seq, 'type' => 'result', 'tool' => 'read_source', 'data' => ['path' => 'a.tsx', 'record_kind' => 'source', 'record' => ['code' => "40: the first box takes the whole code {$seq}"]]];
        $log = [$read(1), ['seq' => 2, 'type' => 'say'], ['seq' => 3, 'type' => 'say'], ['seq' => 4, 'type' => 'say'], $read(5)];
        $out = WorkLog::compact($log, 4);

        $this->assertStringNotContainsString('the whole code 1', $out[0]['data'], 'an older read shows only its handle');
        $this->assertStringContainsString('source #1', $out[0]['data']);
        $this->assertStringContainsString('the whole code 5', $out[4]['data'], 'a recent read is used at once');
        $this->assertStringContainsString('source #5', $out[4]['data'], 'and carries the handle to cite it by');

        $long = ['seq' => 9, 'type' => 'result', 'data' => ['record_kind' => 'source', 'record' => ['code' => str_repeat('y', 30000).' LAST LINE']]];
        $whole = WorkLog::compact([$long], 4, 20000)[0]['data'];
        $this->assertStringContainsString('LAST LINE', $whole, 'a recent code read is never cut');
        $this->assertStringStartsWith('{"handle":"source #9"', $whole, 'its handle comes first');
    }

    public function test_a_page_record_is_never_whole_even_when_recent(): void
    {
        $out = WorkLog::compact([['seq' => 3, 'type' => 'result', 'data' => ['record' => ['texts' => ['secret words']]]]]);

        $this->assertStringNotContainsString('secret words', $out[0]['data']);
    }

    public function test_a_handle_is_read_in_any_usual_shape(): void
    {
        $this->assertSame(42, WorkLog::seqOf('source #42'));
        $this->assertSame('source #9', WorkLog::handle(9, 'source'));
        $this->assertSame(42, WorkLog::seqOf('page #42'));
        $this->assertSame(42, WorkLog::seqOf('#42'));
        $this->assertSame(42, WorkLog::seqOf('42'));
        $this->assertSame(42, WorkLog::seqOf(42));
        $this->assertNull(WorkLog::seqOf('the journey page'));
        $this->assertSame('page #9', WorkLog::handle(9));
    }
}
