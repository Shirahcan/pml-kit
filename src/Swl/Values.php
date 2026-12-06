<?php

namespace Shirahcan\Pml\Swl;

/**
 * PSL's values on the server, mirroring pml-ui's values.ts: null, bool, string, {@see Decimal}, a list, a map, a
 * PSL function or a native. Lists and maps are OBJECTS (not PHP arrays), because in PSL, as in JS, they are shared by
 * reference: `const b = a; b[0] = 9` changes `a` too. The helpers here are the one definition of truthy, equals,
 * type name and printing, so the evaluator, the standard library and the runner all agree with the browser.
 */
final class Values
{
    /** Falsy: null, false, "" (or only spaces), 0, [], {}. */
    public static function truthy(mixed $v): bool
    {
        return match (true) {
            $v === null => false,
            is_bool($v) => $v,
            is_string($v) => trim($v) !== '',
            $v instanceof Decimal => ! $v->isZero(),
            $v instanceof PslList => $v->items !== [],
            $v instanceof PslMap => $v->entries !== [],
            default => true, // a function or a record
        };
    }

    /** Structural equality with no cross-type coercion; never throws. */
    public static function equals(mixed $a, mixed $b): bool
    {
        if ($a instanceof Decimal && $b instanceof Decimal) {
            return $a->eq($b);
        }
        if ($a instanceof PslList && $b instanceof PslList) {
            if (count($a->items) !== count($b->items)) {
                return false;
            }
            foreach ($a->items as $i => $x) {
                if (! self::equals($x, $b->items[$i])) {
                    return false;
                }
            }

            return true;
        }
        if ($a instanceof PslMap && $b instanceof PslMap) {
            if (count($a->entries) !== count($b->entries)) {
                return false;
            }
            foreach ($a->entries as $k => $x) {
                if (! array_key_exists($k, $b->entries) || ! self::equals($x, $b->entries[$k])) {
                    return false;
                }
            }

            return true;
        }

        if ($a instanceof PslRecord && $b instanceof PslRecord) {
            return $a->model === $b->model && $a->id === $b->id; // the same row
        }

        return $a === $b; // same scalar, or the same function / native
    }

    public static function typeName(mixed $v): string
    {
        return match (true) {
            $v === null => 'null',
            is_bool($v) => 'boolean',
            is_string($v) => 'string',
            $v instanceof Decimal => 'number',
            $v instanceof PslList => 'list',
            $v instanceof PslMap => 'map',
            $v instanceof PslRecord => 'record',
            default => 'function',
        };
    }

    /** The value written out the way the conformance corpus expects it. */
    public static function toString(mixed $v): string
    {
        return match (true) {
            $v === null => 'null',
            is_bool($v) => $v ? 'true' : 'false',
            is_string($v) => $v,
            $v instanceof Decimal => $v->toString(),
            $v instanceof PslList => '['.implode(', ', array_map([self::class, 'toString'], $v->items)).']',
            $v instanceof PslMap => '{'.implode(', ', array_map(
                fn ($k) => $k.': '.self::toString($v->entries[$k]), array_map('strval', array_keys($v->entries)))).'}',
            $v instanceof PslRecord => $v->label !== '' ? $v->label : $v->model,
            default => 'function',
        };
    }
}
