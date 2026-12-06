<?php

namespace Shirahcan\Pml\Tests\Psl;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Psl\Analyzer;
use Shirahcan\Pml\Psl\Parser;
use Shirahcan\Pml\Psl\PslException;

/**
 * Disposable helpers plan 01b: switch / try / throw / for...of parse into new nodes, the words stay usable as names
 * everywhere else, and `break` / `continue` in the wrong place is an analyzer error.
 */
class ParserModernStatementsTest extends TestCase
{
    /** @return array<string, mixed> */
    private function program(string $source): array
    {
        return (new Parser)->parseProgram($source);
    }

    /** @return list<string> */
    private function codes(string $source, array $roots = []): array
    {
        return array_map(fn ($d) => $d->code.':'.$d->message, (new Analyzer)->analyze($this->program($source), $roots));
    }

    public function test_switch_with_cases_fall_through_and_default(): void
    {
        $s = $this->program('switch (x) { case 1: case 2: y = 1; break; default: y = 2; }')['body'][0];
        $this->assertSame('Switch', $s['type']);
        $this->assertSame('Identifier', $s['discriminant']['type']);
        $this->assertCount(3, $s['cases']);
        $this->assertSame([], $s['cases'][0]['body'], 'case 1 falls through');
        $this->assertSame(['Assign', 'Break'], array_column($s['cases'][1]['body'], 'type'));
        $this->assertNull($s['cases'][2]['test']);
    }

    public function test_try_catch_finally_and_throw(): void
    {
        $t = $this->program('try { risky(); } catch (e) { log(e); } finally { done(); }')['body'][0];
        $this->assertSame('Try', $t['type']);
        $this->assertSame('e', $t['param']['name']);
        $this->assertSame('Block', $t['handler']['type']);
        $this->assertSame('Block', $t['finalizer']['type']);

        $bare = $this->program('try { a(); } catch { b(); }')['body'][0];
        $this->assertNull($bare['param']);
        $this->assertNull($bare['finalizer']);

        $throw = $this->program('throw { field: "email", message: "Required" };')['body'][0];
        $this->assertSame('Throw', $throw['type']);
        $this->assertSame('MapLit', $throw['argument']['type']);
    }

    public function test_for_of_with_a_declaration_a_pattern_or_a_bare_name(): void
    {
        $p = $this->program('for (const x of xs) { } for (let [k, v] of pairs) { } for (item of items) { }')['body'];
        $this->assertSame(['ForOf', 'ForOf', 'ForOf'], array_column($p, 'type'));
        $this->assertSame(['const', 'let', null], array_column($p, 'kind'));
        $this->assertSame('ArrayPattern', $p[1]['target']['type']);
        $this->assertSame('item', $p[2]['target']['name']);

        $old = $this->program('for (k, v in m) { }')['body'][0];
        $this->assertSame('For', $old['type'], 'for...in is unchanged');
    }

    public function test_the_words_stay_usable_as_names(): void
    {
        $p = $this->program('const o = {default: 1, case: 2}; o.default = o.case; switch(1); throw.x = 1; let catch = 3;');
        $this->assertSame('VarDecl', $p['body'][0]['type']);
        $this->assertSame('Assign', $p['body'][1]['type']);
        $this->assertSame('Call', $p['body'][2]['type'], 'switch(1) with no block is a call to a function named switch');
        $this->assertSame('Assign', $p['body'][3]['type']);
        $this->assertSame('VarDecl', $p['body'][4]['type']);
    }

    public function test_malformed_statements_fail_with_a_position(): void
    {
        foreach ([
            'try { a(); }' => 'needs a "catch" or a "finally"',
            'switch (x) { y = 1; }' => 'Expected "case" or "default"',
            'switch (x) { default: a(); default: b(); }' => 'only one "default"',
            'for (const x in xs) { }' => 'Expected "of"',
        ] as $source => $says) {
            try {
                $this->program($source);
                $this->fail("\"{$source}\" must not parse.");
            } catch (PslException $e) {
                $this->assertStringContainsString($says, $e->getMessage(), $source);
                $this->assertStringContainsString('(line 1, column', $e->getMessage());
            }
        }
    }

    public function test_break_and_continue_outside_their_place_are_errors(): void
    {
        $this->assertContains('misplaced-break:"break" can only be used inside a loop or a switch.', $this->codes('break;'));
        $this->assertContains('misplaced-break:"continue" can only be used inside a loop.', $this->codes('switch (1) { case 1: continue; }'));
        $this->assertContains('misplaced-break:"break" can only be used inside a loop or a switch.',
            $this->codes('for (const x of xs) { const f = () => { break; }; f(); }', ['xs']), 'a function body starts fresh');

        $fine = $this->codes('for (const x of xs) { if (x) { continue; } switch (x) { case 1: break; } } while (true) { break; }', ['xs']);
        $this->assertSame([], array_values(array_filter($fine, fn ($c) => str_starts_with($c, 'misplaced-break'))));
    }

    public function test_the_analyzer_binds_catch_and_for_of_names_and_finds_undefined_ones(): void
    {
        $codes = $this->codes('for (const {id} of rows) { try { use(id); } catch (err) { log(err.message, missing); } }', ['rows', 'use', 'log']);
        $undefined = array_values(array_filter($codes, fn ($c) => str_starts_with($c, 'undefined-variable')));
        $this->assertSame(['undefined-variable:"missing" is not defined.'], $undefined);
        $this->assertContains('const-reassignment:"x" is a const and cannot be reassigned.', $this->codes('for (const x of xs) { x = 1; }', ['xs']));
    }

    public function test_code_after_throw_is_unreachable(): void
    {
        $this->assertContains('unreachable-code:This code can never run; an exit above always runs first.', $this->codes('function f() { throw "no"; return 1; } f();'));
    }
}
