<?php

namespace Shirahcan\Pml\Psl;

use Shirahcan\Pml\Swl\Decimal;
use Shirahcan\Pml\Swl\Environment;
use Shirahcan\Pml\Swl\Evaluator;
use Shirahcan\Pml\Swl\PslList;
use Shirahcan\Pml\Swl\PslMap;
use Shirahcan\Pml\Swl\Stdlib;
use Shirahcan\Pml\Swl\Values;

/**
 * One PSL expression worked out over a set of flat saved values (BWL arithmetic, walk audit finding 5, 2026-12-07):
 * a walk's `{= plan.total - first.amount }` and `expect value {= ... }`.
 *
 * Compiled ONCE here, in PHP (PSL is only parsed in PHP), into a one-statement program `return <expr>`; the server
 * runs it with {@see Evaluator}, the browser with pml-ui's `evaluateExpression` over the same AST, and both read the
 * same scope rules ({@see scope()}), proved by `resources/psl/expression-cases.json`.
 *
 * An expression computes; it never changes anything: assignment, `++`/`--` and functions are refused at compile time,
 * and the only names it can call are the standard library's (`number.round(x, 2)`, `date.today()`).
 */
final class Expression
{
    /** Nodes that would make an expression DO something rather than work something out. */
    private const REFUSED = [
        'Assign' => 'an expression only works a value out, so it cannot set "%s"',
        'Update' => 'an expression only works a value out, so it cannot use ++ or --',
        'ArrowFunc' => 'an expression cannot define a function',
        'FunctionExpr' => 'an expression cannot define a function',
    ];

    /**
     * A saved value that is a plain decimal number reads as a number; anything else stays text. A leading zero
     * (`0123`, a reference or a phone) is text, so it is never quietly turned into 123.
     */
    public const NUMBER = '/^-?(0|[1-9]\d*)(\.\d+)?$/';

    /**
     * @return array<string, mixed> the program `{type: Program, body: [{type: Return, value: <expr>}]}`
     *
     * @throws PslException in a plain sentence when it does not parse or would do something
     */
    public static function compile(string $source): array
    {
        $source = trim($source);
        if ($source === '') {
            throw new PslException('The expression is empty.');
        }
        $expr = (new Parser)->parseExpression($source);
        self::refuse($expr);

        return ['type' => 'Program', 'body' => [['type' => 'Return', 'value' => $expr, 'line' => 1, 'col' => 1]]];
    }

    /**
     * The root names a compiled expression reads (`plan` for `plan.total`), so a walk's analyzer can check each was
     * saved before it. The standard library's modules are not reads of the walk.
     *
     * @param  array<string, mixed>  $program
     * @return list<string>
     */
    public static function names(array $program): array
    {
        $names = [];
        $walk = function (mixed $node) use (&$walk, &$names): void {
            if (! is_array($node)) {
                return;
            }
            if (($node['type'] ?? null) === 'Identifier' && is_string($node['name'] ?? null)) {
                $names[$node['name']] = true;
            }
            foreach ($node as $key => $child) {
                // A member's name (`.total`) is not a read; only what it is read from is.
                if ($key !== 'name' || ($node['type'] ?? null) === 'Identifier') {
                    $walk($child);
                }
            }
        };
        $walk($program);

        return array_values(array_diff(array_keys($names), array_keys(Stdlib::globals())));
    }

    /**
     * The scope an expression reads, from a walk's flat saved values: `plan.total` becomes `plan` (a map) with `total`;
     * keys that are all digits make a list (`applicants.0.id` is `applicants[0].id`); a plain decimal string is a number
     * and `true`/`false` are booleans; everything else is text.
     *
     * ⚠ A NAME THAT HAS A VALUE OF ITS OWN READS AS THAT VALUE, and the dotted keys under it are left out (v0.59.1).
     * Until then the map won, and a walk's fetch saves its answer as `total` PLUS `total.value` and `total.id`, so
     * `{= total == due }` compared a map {value, id} with a number and was false for every fetched number (test box
     * 2026-12-08: a plan of 2535.00 against 2535 due). A name with no value of its own (`plan.total`, `applicants.0.id`)
     * still makes its map or list.
     *
     * @param  array<string, mixed>  $flat
     * @return array<string, mixed> PSL values by name
     */
    public static function scope(array $flat): array
    {
        $tree = [];
        foreach ($flat as $key => $value) {
            if (self::underAValue((string) $key, $flat)) {
                continue;
            }
            $parts = explode('.', (string) $key);
            $at = &$tree;
            foreach ($parts as $i => $part) {
                if ($i === count($parts) - 1) {
                    if (! is_array($at[$part] ?? null)) {
                        $at[$part] = self::leaf($value);
                    }
                } else {
                    if (! is_array($at[$part] ?? null)) {
                        $at[$part] = [];
                    }
                    $at = &$at[$part];
                }
            }
            unset($at);
        }

        return array_map([self::class, 'psl'], $tree);
    }

    /**
     * Whether a dotted key sits under a name that has a value of its own (`total.id` under a saved `total`).
     *
     * @param  array<string, mixed>  $flat
     */
    private static function underAValue(string $key, array $flat): bool
    {
        $head = $key;
        while (($cut = strrpos($head, '.')) !== false) {
            $head = substr($head, 0, $cut);
            if (array_key_exists($head, $flat) && $flat[$head] !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Work a compiled expression out over flat saved values.
     *
     * @param  array<string, mixed>  $program  from {@see compile()}
     * @param  array<string, mixed>  $flat
     * @param  ?string  $today  YYYY-MM-DD for `date.today()`; never the wall clock, so a run can be replayed
     * @return array{ok: true, value: mixed}|array{ok: false, message: string}
     */
    public static function evaluate(array $program, array $flat, ?string $today = null): array
    {
        $result = (new Evaluator(100_000, $today))->run($program, self::scope($flat) + Stdlib::globals());
        if (! $result['ok']) {
            return ['ok' => false, 'message' => (string) ($result['diagnostics'][0]['message'] ?? 'The expression could not be worked out.')];
        }

        return ['ok' => true, 'value' => $result['value']];
    }

    /** A value as the text a walk types or shows: `60.25`, `true`, `Ada`. */
    public static function text(mixed $value): string
    {
        return Values::toString($value);
    }

    /** True when a value counts as "yes" for `expect value` (PSL's own truthiness). */
    public static function truthy(mixed $value): bool
    {
        return Values::truthy($value);
    }

    /** @param array<string, mixed> $node */
    private static function refuse(array $node): void
    {
        $type = $node['type'] ?? null;
        if (is_string($type) && isset(self::REFUSED[$type])) {
            $target = $node['target']['name'] ?? ($node['name'] ?? '');
            throw new PslException(ucfirst(sprintf(self::REFUSED[$type], $target)).'.', (int) ($node['line'] ?? 1), (int) ($node['col'] ?? 1));
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                self::refuse($child);
            }
        }
    }

    private static function leaf(mixed $value): mixed
    {
        if (is_bool($value) || $value === null) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        $text = (string) $value;
        if ($text === 'true' || $text === 'false') {
            return $text === 'true';
        }

        return preg_match(self::NUMBER, $text) === 1 ? Decimal::fromString($text) : $text;
    }

    private static function psl(mixed $node): mixed
    {
        if (! is_array($node)) {
            return $node;
        }
        $keys = array_keys($node);
        $isList = $keys !== [] && array_reduce($keys, fn (bool $all, $k) => $all && ctype_digit((string) $k), true);
        if ($isList) {
            ksort($node, SORT_NUMERIC);

            return new PslList(array_values(array_map([self::class, 'psl'], $node)));
        }

        return new PslMap(array_map([self::class, 'psl'], $node));
    }
}
