<?php

namespace Shirahcan\Pml\Swl;

/**
 * Assignment (`=`, `+=` ...) and `++` / `--` for the {@see Evaluator}, as in evaluator.ts. A null target counts as
 * 0 (or "" for `+= "text"`), so `count++` on an unset value starts from 0.
 */
trait EvaluatesWrites
{
    private function evalWrite(array $node, Environment $env): mixed
    {
        if ($node['type'] === 'Assign') {
            $rhs = $this->evalExpr($node['value'], $env);
            $current = $node['op'] === '=' ? null : $this->readTarget($node['target'], $env, $node);
            $value = $node['op'] === '=' ? $rhs : $this->compound($node['op'], $current, $rhs, $node);
            $this->writeTarget($node['target'], $value, $env, $node);

            return $value;
        }

        // Update: ++x / x-- read and write their operand; a prefix gives the new value, a postfix the old.
        $current = $this->readTarget($node['operand'], $env, $node);
        $base = $current ?? Decimal::int(0);
        if (! $base instanceof Decimal) {
            throw $this->fail('type-mismatch', 'Cannot '.($node['op'] === '++' ? 'increment' : 'decrement').' a '.Values::typeName($base).'.', $node);
        }
        $next = $node['op'] === '++' ? $base->add(Decimal::int(1)) : $base->sub(Decimal::int(1));
        $this->writeTarget($node['operand'], $next, $env, $node);

        return $node['prefix'] ? $next : $base;
    }

    private function compound(string $op, mixed $current, mixed $rhs, array $node): mixed
    {
        if ($current === null) {
            $current = $rhs instanceof Decimal ? Decimal::int(0) : (is_string($rhs) ? '' : null);
        }

        return match ($op) {
            '+=' => $this->plus($current, $rhs, $node),
            '-=' => $this->numeric($current, $rhs, $node, fn (Decimal $a, Decimal $b) => $a->sub($b)),
            '*=' => $this->numeric($current, $rhs, $node, fn (Decimal $a, Decimal $b) => $a->mul($b)),
            '/=' => $this->divide($current, $rhs, $node, fn (Decimal $a, Decimal $b) => $a->div($b), 'division-by-zero'),
            default => throw $this->fail('internal', "Unknown assignment \"{$op}\".", $node),
        };
    }

    /** Read an l-value: a name, `obj.name` or `obj[key]`. */
    private function readTarget(array $target, Environment $env, array $node): mixed
    {
        return match ($target['type']) {
            'Identifier' => $this->readIdentifier($target['name'], $env, $node),
            'Member' => $this->memberOf($this->evalExpr($target['object'], $env), $target['name'], $node),
            default => $this->indexOf($this->evalExpr($target['object'], $env), $this->evalExpr($target['index'], $env), $node),
        };
    }

    private function writeTarget(array $target, mixed $value, Environment $env, array $node): void
    {
        if ($target['type'] === 'Identifier') {
            $outcome = $env->assign($target['name'], $value);
            if ($outcome === 'not-found') {
                throw $this->fail('undefined-variable', "\"{$target['name']}\" is not defined.", $node);
            }
            if ($outcome === 'const') {
                throw $this->fail('const-reassignment', "\"{$target['name']}\" is a const and cannot be reassigned.", $node);
            }

            return;
        }
        $container = $this->evalExpr($target['object'], $env);
        if ($target['type'] === 'Member') {
            if (! $container instanceof PslMap) {
                throw $this->fail('type-mismatch', 'Cannot set a property on a '.Values::typeName($container).'.', $node);
            }
            $container->entries[$target['name']] = $value;

            return;
        }
        $key = $this->evalExpr($target['index'], $env);
        if ($container instanceof PslList) {
            $container->items[$this->listIndex($key, $container, $node)] = $value;

            return;
        }
        if ($container instanceof PslMap) {
            $container->entries[$this->mapKey($key, $node)] = $value;

            return;
        }

        throw $this->fail('type-mismatch', 'Cannot index into a '.Values::typeName($container).'.', $node);
    }
}
