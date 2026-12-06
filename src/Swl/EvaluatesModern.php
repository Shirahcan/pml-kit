<?php

namespace Shirahcan\Pml\Swl;

/**
 * The JS-like nodes for the {@see Evaluator}, a mirror of pml-ui's modern.ts: arrows, templates, `?.` chains, spread,
 * destructuring with defaults, default / rest / pattern parameters, switch, try / catch / finally, throw, for...of.
 * PSL has no `undefined`: a default applies when the value is null, and `?.` stops at null.
 */
trait EvaluatesModern
{
    /** @return list<mixed> list elements or call arguments, with `...xs` spread in place */
    private function evalElements(array $nodes, Environment $env): array
    {
        $out = [];
        foreach ($nodes as $n) {
            if ($n['type'] !== 'Spread') {
                $out[] = $this->evalExpr($n, $env);

                continue;
            }
            $v = $this->evalExpr($n['argument'], $env);
            if ($v instanceof PslList) {
                array_push($out, ...$v->items);
            } elseif (is_string($v)) {
                array_push($out, ...mb_str_split($v));
            } else {
                throw $this->fail('type-mismatch', 'Cannot spread a '.Values::typeName($v).' into a list.', $n);
            }
        }

        return $out;
    }

    private function evalMapEntries(array $entries, Environment $env, array $node): PslMap
    {
        $map = new PslMap;
        foreach ($entries as $entry) {
            if (! array_key_exists('spread', $entry)) {
                $map->entries[$entry['key']] = $this->evalExpr($entry['value'], $env);

                continue;
            }
            $source = $this->evalExpr($entry['spread'], $env);
            if (! $source instanceof PslMap) {
                throw $this->fail('type-mismatch', 'Cannot spread a '.Values::typeName($source).' into a map.', $node);
            }
            foreach ($source->entries as $k => $v) {
                $map->entries[$k] = $v;
            }
        }

        return $map;
    }

    private function evalModernExpr(array $node, Environment $env): mixed
    {
        switch ($node['type']) {
            case 'ArrowFunc':
                $body = $node['expressionBody']
                    ? ['type' => 'Block', 'body' => [['type' => 'Return', 'value' => $node['body'], 'line' => $node['line'], 'col' => $node['col']]], 'line' => $node['line'], 'col' => $node['col']]
                    : $node['body'];

                return new PslFunction($node['params'], $body, $env);
            case 'Template':
                $out = $node['quasis'][0] ?? '';
                foreach ($node['expressions'] as $i => $e) {
                    $out .= Values::toString($this->evalExpr($e, $env)).($node['quasis'][$i + 1] ?? '');
                }

                return $out;
            case 'OptionalChain':
                $v = $this->link($node['expression'], $env);

                return $v instanceof ShortCircuit ? null : $v;
            case 'OptionalMember':
            case 'OptionalIndex':
            case 'OptionalCall':
                $v = $this->link($node, $env);

                return $v instanceof ShortCircuit ? null : $v;
            case 'Spread':
                throw $this->fail('type-mismatch', '"..." can only be used inside a list, a map or a call.', $node);
            default:
                throw $this->fail('internal', "Cannot evaluate a {$node['type']}.", $node);
        }
    }

    /** One link of a `?.` chain: a `?.` link on null ends the chain; a plain link on null still fails, as in JS. */
    private function link(array $node, Environment $env): mixed
    {
        switch ($node['type']) {
            case 'Member':
            case 'OptionalMember':
                $obj = $this->link($node['object'], $env);
                if ($obj instanceof ShortCircuit || ($obj === null && $node['type'] === 'OptionalMember')) {
                    return ShortCircuit::get();
                }
                $this->tick($node);

                return $this->memberOf($obj, $node['name'], $node);
            case 'Index':
            case 'OptionalIndex':
                $obj = $this->link($node['object'], $env);
                if ($obj instanceof ShortCircuit || ($obj === null && $node['type'] === 'OptionalIndex')) {
                    return ShortCircuit::get();
                }
                $this->tick($node);

                return $this->indexOf($obj, $this->evalExpr($node['index'], $env), $node);
            case 'Call':
            case 'OptionalCall':
                $callee = $this->link($node['callee'], $env);
                if ($callee instanceof ShortCircuit || ($callee === null && $node['type'] === 'OptionalCall')) {
                    return ShortCircuit::get();
                }

                return $this->callFunction($callee, $this->evalElements($node['args'], $env), $node);
            default:
                return $this->evalExpr($node, $env);
        }
    }

    /** A called function's parameters: plain, `= default` (earlier ones in scope), `...rest`, or a pattern. */
    private function bindParams(array $params, array $args, Environment $env, array $node): void
    {
        foreach ($params as $i => $p) {
            if ($p['rest'] ?? false) {
                $env->define($p['name'], new PslList(array_values(array_slice($args, $i))), false);

                continue;
            }
            $v = $args[$i] ?? null;
            if ($v === null && isset($p['default'])) {
                $v = $this->evalExpr($p['default'], $env);
            }
            if (isset($p['pattern'])) {
                $this->bindPattern($p['pattern'], $v, $env, false);
            } else {
                $env->define($p['name'], $v, false);
            }
        }
    }

    /** Put a value into a name or a `{...}` / `[...]` pattern, declaring each name. */
    private function bindPattern(array $target, mixed $value, Environment $env, bool $const): void
    {
        if ($target['type'] === 'Identifier') {
            if ($env->hasLocal($target['name'])) {
                throw $this->fail('duplicate-declaration', "\"{$target['name']}\" is already declared in this scope.", $target);
            }
            $env->define($target['name'], $value, $const);

            return;
        }
        $restTarget = fn () => ['type' => 'Identifier', 'name' => $target['rest'], 'line' => $target['line'], 'col' => $target['col']];

        if ($target['type'] === 'ObjectPattern') {
            if (! $value instanceof PslMap) {
                throw $this->fail('type-mismatch', 'Cannot destructure a '.Values::typeName($value).' with "{...}"; it needs a map.', $target);
            }
            $taken = [];
            foreach ($target['properties'] as $prop) {
                $taken[$prop['key']] = true;
                $v = $value->get($prop['key']);
                if ($v === null && $prop['default'] !== null) {
                    $v = $this->evalExpr($prop['default'], $env);
                }
                $this->bindPattern($prop['target'], $v, $env, $const);
            }
            if ($target['rest'] !== null) {
                $rest = new PslMap;
                foreach ($value->keys() as $k) {
                    if (! isset($taken[$k])) {
                        $rest->entries[$k] = $value->entries[$k];
                    }
                }
                $this->bindPattern($restTarget(), $rest, $env, $const);
            }

            return;
        }

        $items = $value instanceof PslList ? $value->items : (is_string($value) ? mb_str_split($value) : null);
        if ($items === null) {
            throw $this->fail('type-mismatch', 'Cannot destructure a '.Values::typeName($value).' with "[...]"; it needs a list.', $target);
        }
        foreach ($target['elements'] as $i => $el) {
            if ($el === null) {
                continue;
            }
            $v = $items[$i] ?? null;
            if ($v === null && $el['default'] !== null) {
                $v = $this->evalExpr($el['default'], $env);
            }
            $this->bindPattern($el['target'], $v, $env, $const);
        }
        if ($target['rest'] !== null) {
            $this->bindPattern($restTarget(), new PslList(array_values(array_slice($items, count($target['elements'])))), $env, $const);
        }
    }

    /** Run one of the JS-like statements, or null when the node is not one. */
    private function execModernStatement(array $node, Environment $env): ?array
    {
        switch ($node['type']) {
            case 'PatternDecl':
                $this->bindPattern($node['pattern'], $this->evalExpr($node['init'], $env), $env, $node['kind'] === 'const');

                return self::NORMAL;
            case 'Throw':
                $value = $this->evalExpr($node['argument'], $env);
                throw new SwlThrown($value, self::thrownMessage($value), $node['line'], $node['col']);
            case 'Switch':
                return $this->execSwitch($node, $env);
            case 'Try':
                return $this->execTry($node, $env);
            case 'ForOf':
                return $this->execForOf($node, $env);
            default:
                return null;
        }
    }

    private function execSwitch(array $node, Environment $env): array
    {
        $d = $this->evalExpr($node['discriminant'], $env);
        $start = null;
        foreach ($node['cases'] as $i => $case) {
            if ($case['test'] !== null && Values::equals($this->evalExpr($case['test'], $env), $d)) {
                $start = $i;
                break;
            }
        }
        if ($start === null) {
            foreach ($node['cases'] as $i => $case) {
                if ($case['test'] === null) {
                    $start = $i;
                    break;
                }
            }
        }
        if ($start === null) {
            return self::NORMAL;
        }
        $scope = new Environment($env); // one scope for every case, as in JS
        for ($i = $start; $i < count($node['cases']); $i++) {
            $signal = $this->execBody($node['cases'][$i]['body'], $scope);
            if ($signal['kind'] === 'break') {
                return self::NORMAL;
            }
            if ($signal['kind'] !== 'normal') {
                return $signal;
            }
        }

        return self::NORMAL;
    }

    /** A throw gives `catch` its value, a runtime fault `{code, message}`; the step budget is never caught. */
    private function execTry(array $node, Environment $env): array
    {
        $signal = self::NORMAL;
        $pending = null;
        try {
            $signal = $this->execBody($node['block']['body'], new Environment($env));
        } catch (SwlFault $e) {
            if (self::uncatchable($e)) {
                throw $e;
            }
            if ($node['handler'] === null) {
                $pending = $e;
            } else {
                $catchEnv = new Environment($env);
                if ($node['param'] !== null) {
                    $caught = $e instanceof SwlThrown ? $e->value : new PslMap(['code' => $e->faultCode, 'message' => $e->getMessage()]);
                    $this->bindPattern($node['param'], $caught, $catchEnv, false);
                }
                try {
                    $signal = $this->execBody($node['handler']['body'], $catchEnv);
                } catch (SwlFault $inner) {
                    if ($node['finalizer'] === null || self::uncatchable($inner)) {
                        throw $inner;
                    }
                    $pending = $inner;
                }
            }
        }
        if ($node['finalizer'] !== null) {
            $fin = $this->execBody($node['finalizer']['body'], new Environment($env));
            if ($fin['kind'] !== 'normal') {
                return $fin;
            }
        }
        if ($pending !== null) {
            throw $pending;
        }

        return $signal;
    }

    private function execForOf(array $node, Environment $env): array
    {
        $v = $this->evalExpr($node['iterable'], $env);
        $items = match (true) {
            $v instanceof PslList => $v->items,
            is_string($v) => mb_str_split($v),
            $v instanceof PslMap => array_map(fn ($k) => new PslList([$k, $v->entries[$k]]), $v->keys()),
            default => throw $this->fail('not-iterable', 'Cannot loop over a '.Values::typeName($v).'.', $node),
        };
        foreach ($items as $item) {
            $this->iterate($node);
            $loop = new Environment($env);
            $this->bindPattern($node['target'], $item, $loop, $node['kind'] === 'const');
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

    /**
     * A cap (the step budget included) or the host's refusal: a program's `try` never swallows these, so a helper
     * cannot loop past a limit or carry on after a refused permission (the run rolls back instead).
     */
    private static function uncatchable(SwlFault $e): bool
    {
        return $e instanceof SwlLimit || $e instanceof SwlRefused;
    }

    /** What an uncaught `throw` says: a string as itself, a map's `message`, anything else written out. */
    private static function thrownMessage(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if ($value instanceof PslMap && is_string($value->get('message'))) {
            return $value->get('message');
        }

        return Values::toString($value);
    }
}
