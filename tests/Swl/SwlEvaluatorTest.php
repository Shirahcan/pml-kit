<?php

namespace Shirahcan\Pml\Tests\Swl;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Psl\Parser;
use Shirahcan\Pml\Swl\Swl;
use Shirahcan\Pml\Swl\Values;

/**
 * Disposable helpers 02a: what the conformance corpus cannot say. A program can never name a PHP function, class or
 * method (nothing it writes is looked up in PHP), lists and maps are shared by reference as in the browser, and a
 * native's own PHP error is a soft fault, never a crash.
 */
class SwlEvaluatorTest extends TestCase
{
    /** @return array{ok: bool, value: mixed, diagnostics: list<array<string, mixed>>} */
    private function runSwl(string $source, array $context = []): array
    {
        return Swl::run((new Parser)->parseProgram($source), $context, 10_000);
    }

    public function test_a_program_cannot_reach_php_functions_classes_or_methods(): void
    {
        foreach ([
            'return strtoupper("a")' => 'undefined-variable',
            'return system("whoami")' => 'undefined-variable',
            'return PDO' => 'undefined-variable',
            'return "abc".__toString()' => 'type-mismatch', // only the manifest's members exist, never a PHP method
            'return [1].getIterator' => 'type-mismatch',
            'return string.upper.name' => 'type-mismatch',
            'return list.__construct([])' => 'not-callable',
            'return string["upper"]["bindTo"]' => 'type-mismatch',
        ] as $source => $code) {
            $r = $this->runSwl($source);
            $this->assertFalse($r['ok'], $source);
            $this->assertSame($code, $r['diagnostics'][0]['code'], $source);
        }
    }

    public function test_values_have_their_own_members_with_javascripts_names(): void
    {
        // Owner 2026-12-07: each type has its own properties and methods (Porter's first helper wrote `input.city.trim()`).
        foreach ([
            'return " Lagos ".trim().toUpperCase()' => 'LAGOS',
            "const xs = [3, 1, 2]\nxs.push(9)\nreturn [xs.length, xs.slice(1), xs.filter(x => x > 1).map(x => x * 2)]" => '[4, [1, 2, 9], [6, 4, 18]]',
            'return [[1, 2].some(x => x > 1), [1, 2].every(x => x > 1), [1, 2].includes(2), ["a", "b"].join("-")]' => '[true, false, true, a-b]',
            "const m = {keys: 5}\nconst n = {a: 1}\nreturn [m.keys, n.keys(), n.size, n.has(\"a\"), n.missing]" => '[5, [a], 1, true, null]',
            'return (12.5).toFixed(2)' => '12.50',
            "const t = \"ab\".startsWith\nreturn t(\"a\")" => 'true',
        ] as $source => $want) {
            $r = $this->runSwl($source);
            $this->assertTrue($r['ok'], $source.' '.json_encode($r['diagnostics']));
            $this->assertSame($want, Values::toString($r['value']), $source);
        }

        $bad = $this->runSwl('return "abc".nope()');
        $this->assertFalse($bad['ok']);
        $this->assertStringContainsString('A string has: length, trim', $bad['diagnostics'][0]['message']);
    }

    public function test_the_spec_teaches_every_member_and_every_standard_function(): void
    {
        $spec = \Shirahcan\Pml\Swl\SwlSpec::text();
        $this->assertStringContainsString('string: length, trim(), toUpperCase()', $spec);
        foreach (\Shirahcan\Pml\Swl\Stdlib::globals() as $module => $ns) {
            foreach (array_keys($ns->entries) as $fn) {
                $this->assertStringContainsString("{$module}.{$fn}", $spec);
            }
        }
    }

    public function test_lists_and_maps_are_shared_by_reference(): void
    {
        $r = $this->runSwl("const a = [1, 2]\nconst b = a\nb[0] = 9\nconst m = {n: 1}\nconst f = (x) => { x.n = 5 }\nf(m)\nreturn [a[0], m.n]");
        $this->assertSame('[9, 5]', Values::toString($r['value']));
    }

    public function test_context_values_become_psl_values(): void
    {
        $r = $this->runSwl('return [person.name, person.kids + 1, list.length(tags), total * 2]', [
            'person' => ['name' => 'Ada', 'kids' => 2], 'tags' => ['a', 'b'], 'total' => 0.1,
        ]);
        $this->assertSame('[Ada, 3, 2, 0.2]', Values::toString($r['value']));
    }

    public function test_a_failing_native_is_a_soft_fault(): void
    {
        $r = $this->runSwl('return list.map([1], (x) => x / 0)');
        $this->assertFalse($r['ok']);
        $this->assertSame('division-by-zero', $r['diagnostics'][0]['code'], 'a callback fault keeps its own code');
    }
}
