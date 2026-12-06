<?php

namespace Shirahcan\Pml\Tests\Swl;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Psl\ConformanceCorpus;
use Shirahcan\Pml\Swl\Swl;
use Shirahcan\Pml\Swl\Values;

/**
 * Disposable helpers 02a: the server evaluator gives the SAME result as the browser for every program in the
 * conformance corpus (Portify's parity test runs the browser over the same file), from the AST in compiled.json.
 */
class SwlConformanceTest extends TestCase
{
    /** @return array<string, array{0: array<string, mixed>}> */
    public static function programs(): array
    {
        $out = [];
        foreach (ConformanceCorpus::programs() as $p) {
            if (! isset($p['expect']['diagnostics'])) {
                $out[$p['name']] = [$p];
            }
        }

        return $out;
    }

    #[DataProvider('programs')]
    public function test_the_server_agrees_with_the_corpus(array $program): void
    {
        $ast = json_decode((string) file_get_contents(ConformanceCorpus::dir().'/compiled.json'), true)[$program['name']];

        $result = Swl::run($ast, $program['context'] ?? [], $program['maxSteps'] ?? null);

        if (isset($program['expect']['value'])) {
            $this->assertSame([], $result['diagnostics'], $program['name']);
            $this->assertTrue($result['ok']);
            $this->assertSame($program['expect']['value'], Values::toString($result['value']));
        } else {
            $this->assertFalse($result['ok'], $program['name']);
            $this->assertSame($program['expect']['error'], $result['diagnostics'][0]['code']);
        }
    }
}
