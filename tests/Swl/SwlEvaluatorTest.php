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
            'return "abc".length' => 'type-mismatch',
            'return string.upper.name' => 'type-mismatch',
            'return list.__construct([])' => 'not-callable',
            'return string["upper"]["bindTo"]' => 'type-mismatch',
        ] as $source => $code) {
            $r = $this->runSwl($source);
            $this->assertFalse($r['ok'], $source);
            $this->assertSame($code, $r['diagnostics'][0]['code'], $source);
        }
    }

    public function test_a_method_written_as_javascript_names_the_function_to_call(): void
    {
        // 2026-12-06: Porter's first helper wrote `input.city.trim()` and got only "Cannot read property".
        $r = $this->runSwl('const c = " Lagos "
return c.trim()');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('write string.trim(...) with the value first', $r['diagnostics'][0]['message']);

        $plain = $this->runSwl('return "abc".nope');
        $this->assertStringNotContainsString('Values have no methods', $plain['diagnostics'][0]['message'], 'no hint for a name no module has');
    }

    public function test_the_spec_teaches_every_standard_function_and_no_methods(): void
    {
        $spec = \Shirahcan\Pml\Swl\SwlSpec::text();
        $this->assertStringContainsString('Values have NO methods', $spec);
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
