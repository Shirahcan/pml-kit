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
    use EvaluatesOperators;
    use EvaluatesWrites;

    public const NORMAL = ['kind' => 'normal'];

    private int $steps = 0;

    private int $budget;

    /** Loop iterations and call depth so far (02b caps; unlimited unless a {@see Limits} is given). */
    private int $iterations = 0;

    private int $depth = 0;

    private float $startedAt = 0.0;

    /** How `record.name` is read when a host is plugged in: fn (PslRecord, string): mixed (set by the Runner). */
    public ?\Closure $records = null;

    /**
     * @param  ?string  $now  "today" as YYYY-MM-DD for the date natives, supplied by the caller (never a wall clock)
     * @param  ?Limits  $limits  the server caps (02b); without them only the step budget applies, as in the browser
     */
    public function __construct(private readonly int $maxSteps = 1_000_000, public readonly ?string $now = null, public readonly ?Limits $limits = null)
    {
        $this->budget = $limits?->steps ?? $maxSteps;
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
        $this->start();

        return $this->runIn($program['body'], $env);
    }

    /** Begin a run: the counters behind the caps start from zero. */
    public function start(): void
    {
        $this->steps = 0;
        $this->iterations = 0;
        $this->depth = 0;
        $this->startedAt = microtime(true);
        $this->budget = $this->limits?->steps ?? $this->maxSteps;
    }

    /**
     * Run statements in an existing environment, within the current run's caps: a helper's declarations and then the
     * rest of its program share one scope (02c).
     *
     * @param  list<array<string, mixed>>  $body
     * @return array{ok: bool, value: mixed, diagnostics: list<array<string, mixed>>}
     */
    public function runIn(array $body, Environment $env): array
    {
        try {
            $signal = $this->execBody($body, $env);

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
                    $this->iterate($node);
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
            $this->iterate($node);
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
        if ($obj instanceof PslMap && $obj->has($name)) {
            return $obj->get($name); // a map's own entry wins over a map method
        }
        if ($obj instanceof PslRecord) {
            // A field, `update`, or a relation: the host decides (HostGlobals::member); without one, fields only.
            return $this->records !== null ? ($this->records)($obj, $name) : ($obj->fields[$name] ?? null);
        }

        // The value's own member (owner 2026-12-07): `city.trim()`, `xs.length`, `xs.filter(f)`, run on the module
        // function with the value first. A method read without a call is that function, bound to the value.
        $type = Values::typeName($obj);
        $member = Stdlib::member($type, $name);
        if ($member !== null) {
            $impl = Stdlib::impls()[$member['module']][$member['fn']] ?? null;
            if ($impl !== null) {
                if ($member['kind'] === 'property') {
                    return $impl([$obj], $this);
                }

                // Optional trailing arguments read as null (`xs.slice(1)`), as JavaScript's do.
                $arity = (int) (Stdlib::manifest()['modules'][$member['module']][$member['fn']]['arity'] ?? 0);

                return new NativeFunction("{$type}.{$name}", null, fn (array $args, Evaluator $ev) => $impl(array_pad([$obj, ...$args], $arity, null), $ev));
            }
        }
        if ($obj instanceof PslMap) {
            return null; // a missing entry reads as null, as before
        }

        $known = array_keys(Stdlib::manifest()['types'][$type] ?? []);
        $hint = $known !== [] ? ' A '.$type.' has: '.implode(', ', $known).'.' : '';

        throw $this->fail('type-mismatch', "Cannot read property \"{$name}\" of a {$type}.{$hint}", $node);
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
            } catch (SwlFault|HostFailure $e) {
                throw $e; // a PSL fault keeps its code; a host failure goes to the Runner to be reported
            } catch (\Throwable) {
                throw $this->fail('native-error', "{$callee->name}() could not complete.", $node);
            }
        }
        if (! $callee instanceof PslFunction) {
            throw $this->fail('not-callable', 'You can only call a function; this is a '.Values::typeName($callee).'.', $node);
        }
        $this->tick($node);
        if ($this->limits !== null && ++$this->depth > $this->limits->depth) {
            throw new SwlLimit('limit-depth', 'The script called itself too deeply and was stopped.', $node['line'] ?? 0, $node['col'] ?? 0);
        }
        try {
            $local = new Environment($callee->closure);
            $this->bindParams($callee->params, $args, $local, $node);
            $signal = $this->execBody($callee->body['body'], $local);
        } finally {
            if ($this->limits !== null) {
                $this->depth--;
            }
        }

        return $signal['kind'] === 'return' ? $signal['value'] : null;
    }

    // --- Machinery ---

    public function tick(array $node): void
    {
        if (++$this->steps > $this->budget) {
            throw new SwlLimit('budget-exceeded', 'The script did too much work and was stopped.', $node['line'] ?? 0, $node['col'] ?? 0);
        }
        // Wall time is read every 512 steps (a clock read per step would cost more than the step).
        if ($this->limits !== null && ($this->steps & 511) === 0 && (microtime(true) - $this->startedAt) * 1000 > $this->limits->wallMs) {
            throw new SwlLimit('limit-time', 'The script ran too long and was stopped.', $node['line'] ?? 0, $node['col'] ?? 0);
        }
    }

    /** One loop iteration: a step, and the loop-iteration cap across the whole run. */
    public function iterate(array $node): void
    {
        $this->tick($node);
        if ($this->limits !== null && ++$this->iterations > $this->limits->loopIterations) {
            throw new SwlLimit('limit-loop', 'The script looped too many times and was stopped.', $node['line'] ?? 0, $node['col'] ?? 0);
        }
    }

    public function fail(string $code, string $message, array $node): SwlFault
    {
        return new SwlFault($code, $message, $node['line'] ?? 0, $node['col'] ?? 0);
    }
}
