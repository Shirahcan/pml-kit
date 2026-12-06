<?php

namespace Shirahcan\Pml\Tests\Swl;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Psl\Parser;
use Shirahcan\Pml\Swl\Runner;
use Shirahcan\Pml\Swl\Values;

/**
 * Disposable helpers 02c: a helper's declared fields are checked on the server before anything runs. Every type and
 * rule gives a plain message under its field, custom checks and `throw fieldError(...)` too, a field error never
 * commits anything, and the declarations export for the page.
 */
class ValidationTest extends TestCase
{
    private FakeHost $host;

    private const FORM = 'const most = 500
input.amount = field.money({label: "Amount", currency: "CAD", min: 1, max: most, required: true})
input.date = field.date({label: "Payment date", notAfter: today()})
input.note = field.text({maxLength: 10})
input.kind = field.choice({label: "Kind", options: ["card", {value: "bank", label: "Bank transfer"}], required: true})
input.proof = field.file({label: "Proof", maxSizeMb: 1, types: ["pdf", ".jpg"]})
input.count = field.number({label: "Count", integer: true})
input.case = field.picker({label: "Case", model: "case"})
validate(input.date, d => d != "2026-12-05", "We do not process on the 5th.")
';

    protected function setUp(): void
    {
        $this->host = new FakeHost;
    }

    private function runForm(array $inputs, string $after = 'db.case.find("c1").update({status: "closed"})
return [input.amount + 1, input.date, input.kind, input.case.title, input.count]', string $mode = Runner::LIVE): array
    {
        return Runner::run((new Parser)->parseProgram(self::FORM.$after), $this->host, $inputs, $mode);
    }

    private function valid(): array
    {
        return ['amount' => '120.50', 'date' => '2026-12-01', 'note' => 'ok', 'kind' => 'bank', 'count' => '3', 'case' => 'c2',
            'proof' => ['name' => 'proof.PDF', 'size' => 2000, 'type' => 'application/pdf']];
    }

    public function test_valid_answers_reach_the_program_typed(): void
    {
        $r = $this->runForm($this->valid());

        $this->assertTrue($r['ok'], json_encode($r['error']));
        $this->assertSame(['121.5', '2026-12-01', 'bank', 'Study Permit', '3'], $r['value']);
        $this->assertSame('closed', $this->host->db['case']['c1']['status']);
    }

    public function test_each_rule_gives_one_plain_message_under_its_field_and_nothing_runs(): void
    {
        $r = $this->runForm(['amount' => '600', 'date' => '2026-12-31', 'note' => 'far too long text', 'kind' => 'cash',
            'proof' => ['name' => 'x.exe', 'size' => 10], 'count' => '2.5', 'case' => 'nope']);

        $this->assertFalse($r['ok']);
        $this->assertSame('invalid', $r['error']['code']);
        $this->assertSame([
            'amount' => 'Amount must be at most $500 CAD.',
            'date' => "Payment date can't be after 2026-12-06.",
            'note' => 'Note must be at most 10 characters.',
            'kind' => 'Pick one of the options for Kind.',
            'proof' => 'Proof must be a PDF or JPG file.',
            'count' => 'Count must be a whole number.',
            'case' => 'Pick Case from the list.',
        ], $r['fieldErrors']);
        $this->assertSame('open', $this->host->db['case']['c1']['status'], 'nothing ran');
        $this->assertSame([], $r['steps']);
    }

    public function test_required_number_format_money_places_and_size(): void
    {
        $r = $this->runForm(['amount' => '1.234', 'kind' => '', 'count' => 'abc', 'proof' => ['name' => 'a.pdf', 'size' => 5 * 1024 * 1024]]);

        $this->assertSame('Amount can have at most 2 decimal places.', $r['fieldErrors']['amount']);
        $this->assertSame('Kind is required.', $r['fieldErrors']['kind']);
        $this->assertSame('Count must be a number.', $r['fieldErrors']['count']);
        $this->assertSame('Proof must be smaller than 1 MB.', $r['fieldErrors']['proof']);
        $this->assertArrayNotHasKey('date', $r['fieldErrors'], 'an optional empty field is fine');
    }

    public function test_a_custom_check_runs_after_the_type_rules(): void
    {
        $r = $this->runForm(['date' => '2026-12-05'] + $this->valid());

        $this->assertSame(['date' => 'We do not process on the 5th.'], $r['fieldErrors']);
    }

    public function test_a_field_error_thrown_by_the_program_rolls_back_and_lands_under_its_field(): void
    {
        $r = $this->runForm($this->valid(), 'db.case.find("c1").update({status: "closed"})
if (input.amount > 100) { throw fieldError("amount", "Over 100 needs a second approval.") }');

        $this->assertFalse($r['ok']);
        $this->assertSame(['amount' => 'Over 100 needs a second approval.'], $r['fieldErrors']);
        $this->assertSame('open', $this->host->db['case']['c1']['status']);
    }

    public function test_the_declarations_export_for_the_page(): void
    {
        $d = Runner::declare((new Parser)->parseProgram(self::FORM.'db.case.find("c1").update({status: "closed"})'), $this->host);

        $this->assertTrue($d['ok']);
        $this->assertSame(['amount', 'date', 'note', 'kind', 'proof', 'count', 'case'], array_column($d['fields'], 'name'));
        $this->assertSame(['name' => 'amount', 'type' => 'money', 'label' => 'Amount', 'currency' => 'CAD', 'min' => '1', 'max' => '500',
            'required' => true, 'custom_checks' => 0], $d['fields'][0]);
        $this->assertSame('2026-12-06', $d['fields'][1]['notAfter'], 'a rule computed from today() is exported as its value');
        $this->assertSame(1, $d['fields'][1]['custom_checks']);
        $this->assertSame('open', $this->host->db['case']['c1']['status'], 'declaring never runs the program');
    }

    public function test_a_const_that_reads_input_belongs_to_the_program(): void
    {
        $r = Runner::run((new Parser)->parseProgram('input.n = field.number({required: true})
const twice = input.n * 2
return twice'), $this->host, ['n' => '21']);

        $this->assertTrue($r['ok'], json_encode($r['error']));
        $this->assertSame('42', Values::toString($r['value']));
    }
}
