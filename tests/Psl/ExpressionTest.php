<?php

namespace Shirahcan\Pml\Tests\Psl;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Psl\Expression;
use Shirahcan\Pml\Psl\PslException;
use Shirahcan\Pml\Swl\Values;

/**
 * BWL arithmetic (2026-12-07): one expression over a walk's flat saved values. The cases file is shared with pml-ui,
 * which cannot parse PSL, so each case stores the compiled program; this test proves the stored program is exactly
 * what compile() makes today and that evaluating it reaches the expected text and type (or the expected error).
 */
class ExpressionTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function cases(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/resources/psl/expression-cases.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_every_shared_case_compiles_to_its_stored_program_and_reaches_its_answer(): void
    {
        $file = self::cases();
        $this->assertGreaterThanOrEqual(12, count($file['cases']));
        foreach ($file['cases'] as $case) {
            $program = Expression::compile($case['source']);
            $this->assertSame($case['program'], $program, "{$case['name']}: the stored program is stale; recompile it");

            $r = Expression::evaluate($program, $file['saved'], $file['today']);
            if (isset($case['expect']['error'])) {
                $this->assertFalse($r['ok'], $case['name']);
                $this->assertSame($case['expect']['error'], $r['message'], $case['name']);
            } else {
                $this->assertTrue($r['ok'], $case['name'].': '.($r['message'] ?? ''));
                $this->assertSame($case['expect']['text'], Expression::text($r['value']), $case['name']);
                $this->assertSame($case['expect']['type'], Values::typeName($r['value']), $case['name']);
            }
        }
    }

    public function test_an_expression_that_would_do_something_is_refused_by_name(): void
    {
        foreach (['x = 1' => 'cannot set "x"', 'x++' => 'cannot use ++ or --', '(a) => a' => 'cannot define a function', '' => 'is empty'] as $src => $says) {
            try {
                Expression::compile($src);
                $this->fail("{$src} compiled");
            } catch (PslException $e) {
                $this->assertStringContainsString($says, $e->getMessage(), $src);
            }
        }
    }

    public function test_names_lists_the_walk_values_read_not_members_or_the_standard_library(): void
    {
        $this->assertSame(['plan', 'first'], Expression::names(Expression::compile('number.round(plan.total - first.amount, 2)')));
        $this->assertSame(['applicants'], Expression::names(Expression::compile('list.length(applicants)')));
    }

    public function test_the_scope_makes_maps_lists_numbers_and_booleans_from_flat_keys(): void
    {
        $scope = Expression::scope(['a.b' => '1.50', 'xs.1' => 'second', 'xs.0' => 'first', 'yes' => 'false', 'id' => '007', 'n' => 'Ada']);
        // A number prints as PSL prints it (1.5); a walk that wants cents writes number.format(x, 2).
        $this->assertSame('1.5', Values::toString($scope['a']->entries['b']));
        $this->assertSame(['first', 'second'], $scope['xs']->items);
        $this->assertFalse($scope['yes']);
        $this->assertSame('007', $scope['id']);
        $this->assertSame('Ada', $scope['n']);
    }
}
