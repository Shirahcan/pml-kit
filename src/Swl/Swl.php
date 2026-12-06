<?php

namespace Shirahcan\Pml\Swl;

/**
 * Run a PSL program on the server, the server twin of pml-ui's `runPsl`: the standard library is in scope, the
 * caller's context is layered over it (a context name shadows a module, as on a page), and "today" comes from the
 * context's `now` (a YYYY-MM-DD string) or the option, never a wall clock. The host globals (`me`, `db`, `actions`)
 * arrive in 02b on top of this.
 */
final class Swl
{
    /**
     * @param  array<string, mixed>  $program  a Program AST from pml-kit's parser
     * @param  array<string, mixed>  $context  plain PHP values (JSON-like), turned into PSL values
     * @return array{ok: bool, value: mixed, diagnostics: list<array<string, mixed>>}
     */
    public static function run(array $program, array $context = [], ?int $maxSteps = null, ?string $now = null): array
    {
        $now ??= is_string($context['now'] ?? null) ? $context['now'] : null;
        $globals = Stdlib::globals();
        foreach ($context as $name => $value) {
            $globals[(string) $name] = self::fromPhp($value);
        }

        return (new Evaluator($maxSteps ?? 1_000_000, $now))->run($program, $globals);
    }

    /**
     * A PSL value handed to the host as plain PHP: a number as its exact decimal string, a list or map as an array, a
     * record as itself (the host knows it), a function as null.
     */
    public static function toPhp(mixed $v): mixed
    {
        return match (true) {
            $v instanceof Decimal => $v->toString(),
            $v instanceof PslList => array_map([self::class, 'toPhp'], $v->items),
            $v instanceof PslMap => array_combine($v->keys(), array_map([self::class, 'toPhp'], array_values($v->entries))),
            $v instanceof PslRecord, $v === null, is_bool($v), is_string($v) => $v,
            default => null,
        };
    }

    /** A JSON-like PHP value as a PSL value: numbers become exact decimals, lists and maps become shared objects. */
    public static function fromPhp(mixed $v): mixed
    {
        return match (true) {
            $v instanceof \stdClass => new PslMap(array_map([self::class, 'fromPhp'], get_object_vars($v))),
            $v instanceof PslRecord, $v instanceof PslMap, $v instanceof PslList, $v instanceof Decimal => $v,
            $v === null, is_bool($v), is_string($v) => $v,
            is_int($v) => Decimal::int($v),
            is_float($v) => Decimal::fromString(rtrim(rtrim(sprintf('%.15F', $v), '0'), '.')),
            is_array($v) && array_is_list($v) => new PslList(array_map([self::class, 'fromPhp'], $v)),
            is_array($v) => new PslMap(array_map([self::class, 'fromPhp'], $v)),
            default => $v,
        };
    }
}
