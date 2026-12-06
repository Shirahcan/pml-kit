<?php

namespace Shirahcan\Pml\Tests\Psl;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Psl\Analyzer;
use Shirahcan\Pml\Psl\Parser;
use Shirahcan\Pml\Psl\PslException;

/**
 * Disposable helpers plan 01a: PSL parses JS-like expressions (arrows, template literals, `?.`, `??`, spread, map
 * shorthand, destructuring) into new node types, leaves every old shape as it was, and fails malformed forms with a
 * line and column. The analyzer declares the names they bind.
 */
class ParserModernExpressionsTest extends TestCase
{
    /** @return array<string, mixed> */
    private function expr(string $source): array
    {
        return (new Parser)->parseExpression($source);
    }

    /** @return array<string, mixed> */
    private function program(string $source): array
    {
        return (new Parser)->parseProgram($source);
    }

    /** @return list<string> the codes of the analyzer's diagnostics */
    private function codes(string $source, array $roots = []): array
    {
        return array_map(fn ($d) => $d->code.':'.$d->message, (new Analyzer)->analyze($this->program($source), $roots));
    }

    public function test_arrow_functions_with_one_name_parens_a_block_or_no_params(): void
    {
        $one = $this->expr('x => x * 2');
        $this->assertSame('ArrowFunc', $one['type']);
        $this->assertSame([['name' => 'x', 'paramType' => null]], $one['params']);
        $this->assertTrue($one['expressionBody']);
        $this->assertSame('Binary', $one['body']['type']);

        $two = $this->expr('(a, b: number) => { return a + b; }');
        $this->assertSame(['a', 'b'], array_column($two['params'], 'name'));
        $this->assertSame('number', $two['params'][1]['paramType']);
        $this->assertFalse($two['expressionBody']);
        $this->assertSame('Block', $two['body']['type']);

        $none = $this->expr('() => 1');
        $this->assertSame([], $none['params']);

        $this->assertSame('Binary', $this->expr('(a + b) * 2')['type'], 'a group is still a group');
    }

    public function test_arrow_parameters_take_defaults_rest_and_patterns(): void
    {
        $f = $this->expr('({a, b: c} = {}, [x] , n = 1, ...more) => n');
        $this->assertSame('ObjectPattern', $f['params'][0]['pattern']['type']);
        $this->assertNull($f['params'][0]['name']);
        $this->assertSame('MapLit', $f['params'][0]['default']['type']);
        $this->assertSame('ArrayPattern', $f['params'][1]['pattern']['type']);
        $this->assertSame('1', $f['params'][2]['default']['value']);
        $this->assertTrue($f['params'][3]['rest']);
    }

    public function test_a_template_literal_keeps_its_text_and_parses_each_part(): void
    {
        $t = $this->expr('`Hi ${name}, you owe ${total - paid}.`');
        $this->assertSame('Template', $t['type']);
        $this->assertSame(['Hi ', ', you owe ', '.'], $t['quasis']);
        $this->assertSame('Identifier', $t['expressions'][0]['type']);
        $this->assertSame('Binary', $t['expressions'][1]['type']);

        $nested = $this->expr('`a ${ {k: "}"}.k } ${`in ${x}`} \` \${no}`');
        $this->assertSame(['a ', ' ', ' ` ${no}'], $nested['quasis']);
        $this->assertSame('Template', $nested['expressions'][1]['type']);
    }

    public function test_an_error_inside_a_template_part_points_at_the_real_line_and_column(): void
    {
        try {
            $this->program("const a = 1;\n".'const s = `x ${a +}`;');
            $this->fail('A broken ${} part must not parse.');
        } catch (PslException $e) {
            $this->assertSame(2, $e->atLine);
            $this->assertSame(19, $e->atColumn);
        }
    }

    public function test_optional_chaining_wraps_the_whole_chain(): void
    {
        $c = $this->expr('a?.b.c?.[0]?.(1)');
        $this->assertSame('OptionalChain', $c['type']);
        $this->assertSame('OptionalCall', $c['expression']['type']);
        $this->assertSame('OptionalIndex', $c['expression']['callee']['type']);
        $this->assertSame('Member', $c['expression']['callee']['object']['type']);
        $this->assertSame('OptionalMember', $c['expression']['callee']['object']['object']['type']);

        $this->assertSame('Member', $this->expr('a.b')['type'], 'a plain chain is unchanged');
        $this->assertSame('Ternary', $this->expr('a ? b : c')['type']);
    }

    public function test_nullish_binds_below_or_and_above_the_ternary(): void
    {
        $n = $this->expr('a ?? b || c');
        $this->assertSame('??', $n['op']);
        $this->assertSame('||', $n['right']['op']);

        $t = $this->expr('a ?? b ? 1 : 2');
        $this->assertSame('Ternary', $t['type']);
        $this->assertSame('??', $t['cond']['op']);
    }

    public function test_spread_in_lists_calls_and_maps_and_no_map_shorthand(): void
    {
        $list = $this->expr('[...xs, 1]');
        $this->assertSame('Spread', $list['elements'][0]['type']);

        $call = $this->expr('f(...args, 2,)');
        $this->assertSame('Spread', $call['args'][0]['type']);
        $this->assertCount(2, $call['args']);

        $map = $this->expr('{...base, "x": 1}');
        $this->assertSame('Identifier', $map['entries'][0]['spread']['type']);
        $this->assertSame('x', $map['entries'][1]['key']);

        // `{ name }` stays an error: in PML words it is a mistyped {{name}} that must be refused.
        $this->expectException(PslException::class);
        $this->expr('{ name }');
    }

    public function test_destructuring_declarations(): void
    {
        $p = $this->program('const {a, b: {c}, "d-e": d = 2, ...rest} = m; let [x, , y = 1, ...ys] = xs;');
        $obj = $p['body'][0];
        $this->assertSame('PatternDecl', $obj['type']);
        $this->assertSame('const', $obj['kind']);
        $this->assertSame(['a', 'b', 'd-e'], array_column($obj['pattern']['properties'], 'key'));
        $this->assertSame('ObjectPattern', $obj['pattern']['properties'][1]['target']['type']);
        $this->assertSame('rest', $obj['pattern']['rest']);

        $arr = $p['body'][1];
        $this->assertSame('let', $arr['kind']);
        $this->assertNull($arr['pattern']['elements'][1]);
        $this->assertSame('1', $arr['pattern']['elements'][2]['default']['value']);
        $this->assertSame('ys', $arr['pattern']['rest']);
    }

    public function test_old_shapes_are_unchanged(): void
    {
        $p = $this->program('const n: number = 1; function f(a, b) { return a; } for (k, v in m) { }');
        $this->assertSame(['type' => 'VarDecl', 'kind' => 'const', 'name' => 'n', 'varType' => 'number',
            'init' => ['type' => 'NumberLit', 'value' => '1', 'line' => 1, 'col' => 19], 'line' => 1, 'col' => 1], $p['body'][0]);
        $this->assertSame([['name' => 'a', 'paramType' => null], ['name' => 'b', 'paramType' => null]], $p['body'][1]['params']);
        $this->assertSame(['key' => 'k', 'value' => ['type' => 'NumberLit', 'value' => '1', 'line' => 1, 'col' => 5]], $this->expr('{k: 1}')['entries'][0]);
    }

    /** @return array<string, array{0: string}> */
    public static function malformed(): array
    {
        return [
            'unterminated template' => ['`abc'],
            'empty ${}' => ['`a ${} b`'],
            'unclosed ${' => ['`a ${x b`'],
            '?. with nothing after' => ['a?.'],
            'arrow without a body' => ['x =>'],
            'pattern without a value' => ['const {a};'],
            'rest not last in a pattern' => ['const [...a, b] = xs;'],
            'rest not last in params' => ['(...a, b) => 1'],
            'assign to an optional chain' => ['a?.b = 1'],
            'quoted key without a target' => ['const {"a"} = m;'],
        ];
    }

    #[DataProvider('malformed')]
    public function test_a_malformed_form_fails_with_a_position(string $source): void
    {
        try {
            $this->program($source);
            $this->fail("\"{$source}\" must not parse.");
        } catch (PslException $e) {
            $this->assertGreaterThanOrEqual(1, $e->atLine);
            $this->assertGreaterThanOrEqual(1, $e->atColumn);
            $this->assertStringContainsString('(line ', $e->getMessage());
        }
    }

    public function test_the_analyzer_declares_names_bound_by_patterns_and_params(): void
    {
        $clean = $this->codes(
            "const {a, b: [c], ...rest} = m;\nconst f = ({x}, y = a, ...zs) => x + y + zs[0] + c;\n"
            .'const s = `${rest?.k ?? f(...[1])}`;'."\nlist.push(s);",
            ['m', 'list'],
        );
        $this->assertSame([], array_values(array_filter($clean, fn ($c) => str_starts_with($c, 'undefined-variable'))));

        $bad = $this->codes('const g = (p) => `${p} ${missing}`; g(1);');
        $this->assertContains('undefined-variable:"missing" is not defined.', $bad);
    }

    public function test_the_analyzer_reassigning_a_destructured_const_is_an_error(): void
    {
        $this->assertContains('const-reassignment:"a" is a const and cannot be reassigned.', $this->codes('const {a} = m; a = 2;', ['m']));
    }

    public function test_defaults_rest_and_spread_never_raise_a_false_arity_warning(): void
    {
        $codes = $this->codes('function f(a, b = 1) { return a; } function g(...xs) { return xs; } f(1); g(1, 2, 3); f(...[1, 2]);');
        $this->assertSame([], array_values(array_filter($codes, fn ($c) => str_starts_with($c, 'wrong-arity'))));
        $this->assertContains('wrong-arity:"h" expects 1 argument(s) but got 2.', $this->codes('function h(a) { return a; } h(1, 2);'));
    }
}
