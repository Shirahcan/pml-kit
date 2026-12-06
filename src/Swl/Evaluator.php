<?php

namespace Shirahcan\Pml\Swl;

/**
 * SWL: PSL run on the server (disposable helpers 02a). A tree-walking interpreter over the AST pml-kit's parser
 * makes, with the same semantics as pml-ui's browser evaluator (evaluator.ts + modern.ts), which the conformance
 * corpus proves program by program. Never `eval`: a program can only do what these methods expose, and no name it
 * writes is ever looked up in PHP.
 *
 * Two failure channels, as in the browser: break / continue / return are SIGNALS returned up the statement walk
 * (never exceptions), and a runtime fault is a {@see SwlFault} thrown inside and caught at the boundary as
 * `{ok: false, diagnostics}`. The step budget bounds every run.
 */
final class Evaluator
{
    use EvaluatesModern;
    use EvaluatesWrites;

    public const NORMAL = ['kind' => 'normal'];

    private int $steps = 0;

    private int $budget;

    /**
     * @param  ?string  $now  "today" as YYYY-MM-DD for the date natives, supplied by the caller (never a wall clock)
     */
    public function __construct(private readonly int $maxSteps = 1_000_000, public readonly ?string $now = null)
    {
        $this->budget = $maxSteps;
    }

    /**
     * Run a Program with the given globals.
     *
     * @param  array<string, mixed>  $program
     * @param  array<string, mixed>  $globals  PSL values by name (the standard library, the page's or host's context)
     * @return array{ok: bool, value: mixed, diagnostics: list<array<string, mixed>>}
     */
    public function run(array $program, array $globals = []): array
    {
        $env = new Environment;
        foreach ($globals as $name => $value) {
            $env->define((string) $name, $value, false);
        }
        $this->steps = 0;
        $this->budget = $this->maxSteps;
        try {
            $signal = $this->execBody($program['body'], $env);

            return ['ok' => true, 'value' => $signal['kind'] === 'return' ? $signal['value'] : null, 'diagnostics' => []];
        } catch (SwlFault $e) {
            return ['ok' => false, 'value' => null, 'diagnostics' => [$e->diagnostic()]];
        }
    }

    // --- Statements ---

    /** @param list<array<string, mixed>> $body */
    public function execBody(array $body, Environment $env): array
    {
        foreach ($body as $stmt) {
            $signal = $this->execStatement($stmt, $env);
            if ($signal['kind'] !== 'normal') {
                return $signal;
            }
        }

        return self::NORMAL;
    }

    private function execStatement(array $node, Environment $env): array
    {
        $this->tick($node);

        switch ($node['type']) {
            case 'VarDecl':
                $value = $node['init'] !== null ? $this->evalExpr($node['init'], $env) : null;
                if ($env->hasLocal($node['name'])) {
                    throw $this->fail('duplicate-declaration', "\"{$node['name']}\" is already declared in this scope.", $node);
                }
                $env->define($node['name'], $value, $node['kind'] === 'const');

                return self::NORMAL;
            case 'Block':
                return $this->execBody($node['body'], new Environment($env));
            case 'If':
                foreach ($node['branches'] as $branch) {
                    if ($branch['cond'] === null || Values::truthy($this->evalExpr($branch['cond'], $env))) {
                        return $this->execBody($branch['body']['body'], new Environment($env));
                    }
                }

                return self::NORMAL;
            case 'While':
                while (Values::truthy($this->evalExpr($node['cond'], $env))) {
                    $this->tick($node);
                    $signal = $this->execBody($node['body']['body'], new Environment($env));
                    if ($signal['kind'] === 'break') {
                        break;
                    }
                    if ($signal['kind'] === 'return') {
                        return $signal;
                    }
                }

                return self::NORMAL;
            case 'For':
                return $this->execFor($node, $env);
            case 'Return':
                return ['kind' => 'return', 'value' => $node['value'] !== null ? $this->evalExpr($node['value'], $env) : null];
            case 'Break':
                return ['kind' => 'break'];
            case 'Continue':
                return ['kind' => 'continue'];
            case 'FuncDecl':
                $env->define($node['name'], new PslFunction($node['params'], $node['body'], $env), false);

                return self::NORMAL;
            default:
                $signal = $this->execModernStatement($node, $env);
                if ($signal !== null) {
                    return $signal;
                }
                $this->evalExpr($node, $env);

                return self::NORMAL;
        }
    }

    /** `for (x in list)` / `for (i, x in list)` / `for (k, v in map)`. */
    private function execFor(array $node, Environment $env): array
    {
        $iterable = $this->evalExpr($node['iterable'], $env);
        if ($iterable instanceof PslList) {
            $pairs = array_map(fn ($i) => [Decimal::int($i), $iterable->items[$i]], array_keys($iterable->items));
        } elseif ($iterable instanceof PslMap) {
            $pairs = array_map(fn ($k) => [$k, $iterable->entries[$k]], $iterable->keys());
        } else {
            throw $this->fail('not-iterable', 'Cannot loop over a '.Values::typeName($iterable).'.', $node);
        }
        foreach ($pairs as [$key, $item]) {
            $this->tick($node);
            $loop = new Environment($env);
            $loop->define($node['itemVar'], $item, false);
            if ($node['keyVar'] !== null) {
                $loop->define($node['keyVar'], $key, false);
            }
            $signal = $this->execBody($node['body']['body'], new Environment($loop));
            if ($signal['kind'] === 'break') {
                break;
            }
            if ($signal['kind'] === 'return') {
                return $signal;
            }
        }

        return self::NORMAL;
    }

    // --- Expressions ---

    public function evalExpr(array $node, Environment $env): mixed
    {
        $this->tick($node);

        return match ($node['type']) {
            'NumberLit' => Decimal::fromString($node['value']),
            'StringLit' => $node['value'],
            'BoolLit' => $node['value'],
            'NullLit' => null,
            'Identifier' => $this->readIdentifier($node['name'], $env, $node),
            'ListLit' => new PslList($this->evalElements($node['elements'], $env)),
            'MapLit' => $this->evalMapEntries($node['entries'], $env, $node),
            'Unary' => $this->evalUnary($node, $env),
            'Binary' => $this->evalBinary($node, $env),
            'Ternary' => Values::truthy($this->evalExpr($node['cond'], $env)) ? $this->evalExpr($node['then'], $env) : $this->evalExpr($node['else'], $env),
            'Assign', 'Update' => $this->evalWrite($node, $env),
            'Member' => $this->memberOf($this->evalExpr($node['object'], $env), $node['name'], $node),
            'Index' => $this->indexOf($this->evalExpr($node['object'], $env), $this->evalExpr($node['index'], $env), $node),
            'FuncExpr' => new PslFunction($node['params'], $node['body'], $env),
            'Call' => $this->callFunction($this->evalExpr($node['callee'], $env), $this->evalElements($node['args'], $env), $node),
            default => $this->evalModernExpr($node, $env),
        };
    }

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
        // Logical operators short-circuit and give the deciding operand (JS-like); ?? falls through only on null.
        if ($node['op'] === '&&' || $node['op'] === '||' || $node['op'] === '??') {
            $left = $this->evalExpr($node['left'], $env);
            $keep = match ($node['op']) {
                '&&' => ! Values::truthy($left),
                '||' => Values::truthy($left),
                default => $left !== null,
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

    public function readIdentifier(string $name, Environment $env, array $node): mixed
    {
        if (! $env->has($name)) {
            throw $this->fail('undefined-variable', "\"{$name}\" is not defined.", $node);
        }

        return $env->get($name);
    }

    /** `obj.name` on an evaluated object: a map's entry, or null when it has none. */
    public function memberOf(mixed $obj, string $name, array $node): mixed
    {
        if ($obj instanceof PslMap) {
            return $obj->get($name);
        }

        throw $this->fail('type-mismatch', "Cannot read property \"{$name}\" of a ".Values::typeName($obj).'.', $node);
    }

    /** `obj[key]` on evaluated values. */
    public function indexOf(mixed $obj, mixed $key, array $node): mixed
    {
        if ($obj instanceof PslList) {
            return $obj->items[$this->listIndex($key, $obj, $node)];
        }
        if ($obj instanceof PslMap) {
            return $obj->get($this->mapKey($key, $node));
        }

        throw $this->fail('type-mismatch', 'Cannot index into a '.Values::typeName($obj).'.', $node);
    }

    public function listIndex(mixed $key, PslList $list, array $node): int
    {
        if (! $key instanceof Decimal) {
            throw $this->fail('type-mismatch', 'A list index must be a number.', $node);
        }
        $i = $key->toInt();
        if ($i === null || $i < 0 || $i >= count($list->items)) {
            throw $this->fail('index-out-of-range', 'Index '.$key->toString().' is out of range.', $node);
        }

        return $i;
    }

    public function mapKey(mixed $key, array $node): string
    {
        return is_string($key) ? $key : throw $this->fail('type-mismatch', 'A map key must be a string.', $node);
    }

    /**
     * Call a function VALUE with evaluated arguments. Also how a native (list.map) calls a PSL callback, so the
     * callback runs under the same step budget. A native's own PHP error becomes a `native-error` fault.
     *
     * @param  list<mixed>  $args
     */
    public function callFunction(mixed $callee, array $args, array $node): mixed
    {
        if ($callee instanceof NativeFunction) {
            if ($callee->arity !== null && count($args) !== $callee->arity) {
                throw $this->fail('wrong-arity', "{$callee->name}() expects {$callee->arity} argument(s), got ".count($args).'.', $node);
            }
            $this->tick($node);
            try {
                return ($callee->impl)($args, $this);
            } catch (SwlFault $e) {
                throw $e;
            } catch (\Throwable) {
                throw $this->fail('native-error', "{$callee->name}() could not complete.", $node);
            }
        }
        if (! $callee instanceof PslFunction) {
            throw $this->fail('not-callable', 'You can only call a function; this is a '.Values::typeName($callee).'.', $node);
        }
        $this->tick($node);
        $local = new Environment($callee->closure);
        $this->bindParams($callee->params, $args, $local, $node);
        $signal = $this->execBody($callee->body['body'], $local);

        return $signal['kind'] === 'return' ? $signal['value'] : null;
    }

    // --- Machinery ---

    public function tick(array $node): void
    {
        if (++$this->steps > $this->budget) {
            throw new SwlFault('budget-exceeded', 'The script did too much work and was stopped.', $node['line'] ?? 0, $node['col'] ?? 0);
        }
    }

    public function fail(string $code, string $message, array $node): SwlFault
    {
        return new SwlFault($code, $message, $node['line'] ?? 0, $node['col'] ?? 0);
    }
}
