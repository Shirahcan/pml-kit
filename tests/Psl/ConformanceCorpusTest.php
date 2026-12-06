<?php

namespace Shirahcan\Pml\Tests\Psl;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Psl\Analyzer;
use Shirahcan\Pml\Psl\ConformanceCorpus;
use Shirahcan\Pml\Psl\Parser;

/**
 * The conformance corpus (disposable helpers 01d) is well formed, its committed compiled.json is exactly what this
 * parser makes (run bin/psl-compile-corpus when this fails), and its analyzer expectations hold. The runtime
 * expectations are run by the browser evaluator in Portify's parity test, and by the PHP evaluator from 02a.
 */
class ConformanceCorpusTest extends TestCase
{
    public function test_there_are_at_least_forty_programs_each_with_a_unique_name_and_exactly_one_expectation(): void
    {
        $programs = ConformanceCorpus::programs();
        $this->assertGreaterThanOrEqual(40, count($programs));

        $names = array_column($programs, 'name');
        $this->assertSame($names, array_values(array_unique($names)), 'names are unique');

        foreach ($programs as $p) {
            $this->assertIsString($p['source'], $p['name']);
            $kinds = array_keys($p['expect']);
            $this->assertCount(1, $kinds, "{$p['name']}: expect holds exactly one of value / error / diagnostics");
            $this->assertContains($kinds[0], ['value', 'error', 'diagnostics'], $p['name']);
        }
    }

    public function test_the_committed_compiled_json_is_current(): void
    {
        $committed = (string) file_get_contents(ConformanceCorpus::dir().'/compiled.json');

        $this->assertSame(ConformanceCorpus::compiledJson(), str_replace("\r\n", "\n", $committed),
            'compiled.json is stale: run php bin/psl-compile-corpus');
    }

    public function test_the_analyzer_expectations_hold(): void
    {
        $checked = 0;
        foreach (ConformanceCorpus::programs() as $p) {
            if (! isset($p['expect']['diagnostics'])) {
                continue;
            }
            $found = array_map(fn ($d) => [$d->code, $d->severity, $d->line],
                (new Analyzer)->analyze((new Parser)->parseProgram($p['source']), array_keys($p['context'] ?? [])));
            foreach ($p['expect']['diagnostics'] as $want) {
                $this->assertContains([$want['code'], $want['severity'], $want['line']], $found, $p['name']);
            }
            $checked++;
        }
        $this->assertGreaterThan(0, $checked);
    }
}
