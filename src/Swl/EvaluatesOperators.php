<?php

namespace Shirahcan\Pml\Swl;

/**
 * Unary and binary operators for the {@see Evaluator}, as in evaluator.ts: `&&` `||` `??` short-circuit and give the
 * deciding operand, arithmetic is exact (no cross-type coercion), `+` also joins two strings, comparison works on two
 * numbers or two strings.
 */
trait EvaluatesOperators
{
    private function evalUnary(array $node, Environment $env): mixed
    {
        $v = $this->evalExpr($node['operand'], $env);
        if ($node['op'] === '!') {
            return ! Values::truthy($v);
        }
        if ($v instanceof Decimal) {
            return $v->neg();
        }

        throw $this->fail('type-mismatch', 'Cannot negate a '.Values::typeName($v).'.', $node);
    }

    private function evalBinary(array $node, Environment $env): mixed
    {
        if ($node['op'] === '&&' || $node['op'] === '||' || $node['op'] === '??') {
            $left = $this->evalExpr($node['left'], $env);
            $keep = match ($node['op']) {
                '&&' => ! Values::truthy($left),
                '||' => Values::truthy($left),
                default => $left !== null, // ?? falls through only on null
            };

            return $keep ? $left : $this->evalExpr($node['right'], $env);
        }
        $l = $this->evalExpr($node['left'], $env);
        $r = $this->evalExpr($node['right'], $env);

        return match ($node['op']) {
            '+' => $this->plus($l, $r, $node),
            '-' => $this->numeric($l, $r, $node, fn (Decimal $a, Decimal $b) => $a->sub($b)),
            '*' => $this->numeric($l, $r, $node, fn (Decimal $a, Decimal $b) => $a->mul($b)),
            '/' => $this->divide($l, $r, $node, fn (Decimal $a, Decimal $b) => $a->div($b), 'division-by-zero'),
            '%' => $this->divide($l, $r, $node, fn (Decimal $a, Decimal $b) => $a->mod($b), 'modulo-by-zero'),
            '==' => Values::equals($l, $r),
            '!=' => ! Values::equals($l, $r),
            '<' => $this->compare($l, $r, $node) < 0,
            '<=' => $this->compare($l, $r, $node) <= 0,
            '>' => $this->compare($l, $r, $node) > 0,
            '>=' => $this->compare($l, $r, $node) >= 0,
            default => throw $this->fail('internal', "Unknown operator \"{$node['op']}\".", $node),
        };
    }

    public function plus(mixed $l, mixed $r, array $node): mixed
    {
        if ($l instanceof Decimal && $r instanceof Decimal) {
            return $l->add($r);
        }
        if (is_string($l) && is_string($r)) {
            return $l.$r;
        }

        throw $this->fail('type-mismatch', 'Cannot add a '.Values::typeName($l).' and a '.Values::typeName($r).'.', $node);
    }

    public function numeric(mixed $l, mixed $r, array $node, \Closure $fn): mixed
    {
        if ($l instanceof Decimal && $r instanceof Decimal) {
            return $fn($l, $r);
        }

        throw $this->fail('type-mismatch', 'Cannot do arithmetic on a '.Values::typeName($l).' and a '.Values::typeName($r).'.', $node);
    }

    public function divide(mixed $l, mixed $r, array $node, \Closure $fn, string $zeroCode): mixed
    {
        if (! $l instanceof Decimal || ! $r instanceof Decimal) {
            throw $this->fail('type-mismatch', 'Cannot do arithmetic on a '.Values::typeName($l).' and a '.Values::typeName($r).'.', $node);
        }

        return $fn($l, $r) ?? throw $this->fail($zeroCode, 'Cannot divide by zero.', $node);
    }

    private function compare(mixed $l, mixed $r, array $node): int
    {
        if ($l instanceof Decimal && $r instanceof Decimal) {
            return $l->compare($r);
        }
        if (is_string($l) && is_string($r)) {
            return $l <=> $r;
        }

        throw $this->fail('type-mismatch', 'Cannot compare a '.Values::typeName($l).' and a '.Values::typeName($r).'.', $node);
    }
}
