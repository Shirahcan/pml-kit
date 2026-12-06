<?php

namespace Shirahcan\Pml\Swl;

/**
 * PSL's standard library on the server: the same modules and functions as pml-ui's stdlib/registry.ts, declared by
 * the same `resources/psl/stdlib/manifest.json` (names and arity), so a program reads the same on a page and in a
 * helper. Every function is TOTAL: a wrong-typed argument gives a sensible default (usually null), never a throw.
 * Dates are strict YYYY-MM-DD strings and "today" is the evaluator's injected `now`, never a wall clock.
 */
final class Stdlib
{
    /** @return array<string, PslMap> one global per module, each a map of natives */
    public static function globals(): array
    {
        $manifest = self::manifest();
        $impls = self::impls();
        $out = [];
        foreach ($manifest['modules'] as $module => $fns) {
            $ns = new PslMap;
            foreach ($fns as $fn => $decl) {
                if (isset($impls[$module][$fn])) {
                    $ns->entries[$fn] = new NativeFunction("{$module}.{$fn}", $decl['arity'] ?? null, $impls[$module][$fn]);
                }
            }
            $out[$module] = $ns;
        }

        return $out;
    }

    /** @var array<string, mixed>|null the shared manifest, read once */
    private static ?array $manifest = null;

    /** @return array<string, mixed> */
    public static function manifest(): array
    {
        return self::$manifest ??= json_decode((string) file_get_contents(dirname(__DIR__, 2).'/resources/psl/stdlib/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * A value's own member (owner 2026-12-07: each type has its own properties and methods), from the manifest's
     * `types`: `{kind: property|method, module, fn}`, or null when the type has no such member. The member runs the
     * module function with the value first, so `x.trim()` and `string.trim(x)` are the same code.
     *
     * @return array{kind: string, module: string, fn: string}|null
     */
    public static function member(string $type, string $name): ?array
    {
        $decl = self::manifest()['types'][$type][$name] ?? null;
        if (! is_array($decl)) {
            return null;
        }
        $kind = isset($decl['property']) ? 'property' : 'method';
        [$module, $fn] = explode('.', (string) $decl[$kind], 2);

        return ['kind' => $kind, 'module' => $module, 'fn' => $fn];
    }

    /** @return array<string, array<string, \Closure>> */
    public static function impls(): array
    {
        $str = fn ($v) => is_string($v);
        $dec = fn ($v) => $v instanceof Decimal;
        $list = fn ($v) => $v instanceof PslList;
        $map = fn ($v) => $v instanceof PslMap;
        $int = fn ($v, int $fallback) => $v instanceof Decimal ? (int) floor((float) $v->toString()) : $fallback;

        return [
            'string' => [
                'upper' => fn ($a) => $str($a[0]) ? mb_strtoupper($a[0]) : null,
                'lower' => fn ($a) => $str($a[0]) ? mb_strtolower($a[0]) : null,
                'trim' => fn ($a) => $str($a[0]) ? trim($a[0]) : null,
                'length' => fn ($a) => $str($a[0]) ? Decimal::int(mb_strlen($a[0])) : null,
                'contains' => fn ($a) => $str($a[0]) && $str($a[1]) && str_contains($a[0], $a[1]),
                'replace' => fn ($a) => $str($a[0]) && $str($a[1]) && $str($a[2]) ? implode($a[2], self::split($a[0], $a[1])) : null,
                'split' => fn ($a) => new PslList($str($a[0]) && $str($a[1]) ? self::split($a[0], $a[1]) : []),
                'join' => fn ($a) => $list($a[0]) && $str($a[1]) ? implode($a[1], array_map([Values::class, 'toString'], $a[0]->items)) : '',
                'startsWith' => fn ($a) => $str($a[0]) && $str($a[1]) && str_starts_with($a[0], $a[1]),
                'endsWith' => fn ($a) => $str($a[0]) && $str($a[1]) && str_ends_with($a[0], $a[1]),
            ],
            'number' => [
                'round' => fn ($a) => $dec($a[0]) ? $a[0]->div(Decimal::int(1), max(0, $int($a[1], 0))) : null,
                'floor' => fn ($a) => $dec($a[0]) ? $a[0]->floor() : null,
                'ceil' => fn ($a) => $dec($a[0]) ? $a[0]->ceil() : null,
                'abs' => fn ($a) => $dec($a[0]) ? $a[0]->abs() : null,
                'min' => fn ($a) => self::pick($a[0], -1),
                'max' => fn ($a) => self::pick($a[0], 1),
                'format' => fn ($a) => $dec($a[0]) ? self::fixed($a[0], $int($a[1], 0)) : null,
            ],
            'list' => [
                // push/concat/slice/reverse/sort return a NEW list, as in the browser.
                'length' => fn ($a) => $list($a[0]) ? Decimal::int(count($a[0]->items)) : null,
                'push' => fn ($a) => $list($a[0]) ? new PslList([...$a[0]->items, $a[1]]) : null,
                'concat' => fn ($a) => $list($a[0]) && $list($a[1]) ? new PslList([...$a[0]->items, ...$a[1]->items]) : null,
                'contains' => fn ($a) => $list($a[0]) && self::indexIn($a[0], $a[1]) >= 0,
                'indexOf' => fn ($a) => $list($a[0]) ? Decimal::int(self::indexIn($a[0], $a[1])) : null,
                'slice' => fn ($a) => $list($a[0]) ? self::slice($a[0]->items, $int($a[1], 0), $int($a[2], count($a[0]->items))) : null,
                'reverse' => fn ($a) => $list($a[0]) ? new PslList(array_reverse($a[0]->items)) : null,
                'sort' => fn ($a) => $list($a[0]) ? self::sorted($a[0]->items) : null,
                'map' => fn ($a, Evaluator $ev) => $list($a[0]) ? new PslList(array_map(fn ($x) => $ev->callFunction($a[1], [$x], [] ), $a[0]->items)) : null,
                'filter' => fn ($a, Evaluator $ev) => $list($a[0]) ? new PslList(array_values(array_filter($a[0]->items, fn ($x) => Values::truthy($ev->callFunction($a[1], [$x], []))))) : null,
                'find' => fn ($a, Evaluator $ev) => $list($a[0]) ? self::find($a[0]->items, fn ($x) => Values::truthy($ev->callFunction($a[1], [$x], []))) : null,
                'reduce' => fn ($a, Evaluator $ev) => $list($a[0]) ? array_reduce($a[0]->items, fn ($acc, $x) => $ev->callFunction($a[1], [$acc, $x], []), $a[2]) : null,
                'sum' => fn ($a) => $list($a[0]) ? array_reduce($a[0]->items, fn (Decimal $acc, $v) => $v instanceof Decimal ? $acc->add($v) : $acc, Decimal::int(0)) : null,
                // `xs.push(x)`: adds IN PLACE, as JavaScript does (list.push returns a new list), and returns the list.
                'add' => function ($a) use ($list) {
                    if (! $list($a[0])) {
                        return null;
                    }
                    $a[0]->items[] = $a[1];

                    return $a[0];
                },
                'some' => function ($a, Evaluator $ev) use ($list) {
                    foreach ($list($a[0]) ? $a[0]->items : [] as $x) {
                        if (Values::truthy($ev->callFunction($a[1], [$x], []))) {
                            return true;
                        }
                    }

                    return false;
                },
                'every' => function ($a, Evaluator $ev) use ($list) {
                    if (! $list($a[0])) {
                        return false;
                    }
                    foreach ($a[0]->items as $x) {
                        if (! Values::truthy($ev->callFunction($a[1], [$x], []))) {
                            return false;
                        }
                    }

                    return true;
                },
            ],
            'map' => [
                'keys' => fn ($a) => $map($a[0]) ? new PslList($a[0]->keys()) : null,
                'values' => fn ($a) => $map($a[0]) ? new PslList(array_values($a[0]->entries)) : null,
                'entries' => fn ($a) => $map($a[0]) ? new PslList(array_map(fn ($k) => new PslList([$k, $a[0]->entries[$k]]), $a[0]->keys())) : null,
                'has' => fn ($a) => $map($a[0]) && $str($a[1]) && $a[0]->has($a[1]),
                'get' => fn ($a) => $map($a[0]) && $str($a[1]) ? $a[0]->get($a[1]) : null,
                'set' => fn ($a) => $map($a[0]) && $str($a[1]) ? new PslMap([...$a[0]->entries, $a[1] => $a[2]]) : null,
                'merge' => fn ($a) => $map($a[0]) && $map($a[1]) ? new PslMap(array_replace($a[0]->entries, $a[1]->entries)) : null,
                'size' => fn ($a) => $map($a[0]) ? Decimal::int(count($a[0]->entries)) : null,
            ],
            'date' => [
                'today' => fn ($a, Evaluator $ev) => $ev->now,
                'parse' => fn ($a) => ($p = self::parseIso($a[0])) ? $p->format('Y-m-d') : null,
                'format' => fn ($a) => ($p = self::parseIso($a[0])) && $str($a[1])
                    ? str_replace('DD', $p->format('d'), str_replace('MM', $p->format('m'), str_replace('YYYY', $p->format('Y'), $a[1]))) : null,
                'addDays' => fn ($a) => ($p = self::parseIso($a[0])) && $dec($a[1]) && ($n = $a[1]->toInt()) !== null
                    ? $p->modify(($n >= 0 ? '+' : '').$n.' days')->format('Y-m-d') : null,
                'diffDays' => fn ($a) => ($f = self::parseIso($a[0])) && ($t = self::parseIso($a[1]))
                    ? Decimal::int(intdiv($t->getTimestamp() - $f->getTimestamp(), 86400)) : null,
                'age' => fn ($a) => self::age($a[0], $a[1]),
            ],
            // Arithmetic over figures the page supplies: no government constants here, by design (registry.ts).
            'imm' => [
                'age' => fn ($a) => self::age($a[0], $a[1]),
                'feeTotal' => fn ($a) => $map($a[0]) && $map($a[1]) ? self::feeTotal($a[0], $a[1]) : null,
                'pointsTotal' => fn ($a) => $list($a[0]) ? self::pointsTotal($a[0]->items, $a[1]) : null,
            ],
        ];
    }

    /** JS `split`: an empty separator splits into characters. @return list<string> */
    private static function split(string $s, string $sep): array
    {
        return $sep === '' ? mb_str_split($s) : explode($sep, $s);
    }

    private static function pick(mixed $list, int $dir): ?Decimal
    {
        if (! $list instanceof PslList) {
            return null;
        }
        $best = null;
        foreach ($list->items as $v) {
            if ($v instanceof Decimal && ($best === null || $v->compare($best) === $dir)) {
                $best = $v;
            }
        }

        return $best;
    }

    /** Exactly `$places` fractional digits, half up (money-style display). */
    private static function fixed(Decimal $n, int $places): string
    {
        $p = max(0, $places);
        $s = ($n->div(Decimal::int(1), $p) ?? $n)->toString();
        if ($p === 0) {
            return explode('.', $s)[0];
        }
        [$int, $frac] = array_pad(explode('.', $s), 2, '');

        return $int.'.'.substr($frac.str_repeat('0', $p), 0, $p);
    }

    private static function indexIn(PslList $list, mixed $value): int
    {
        foreach ($list->items as $i => $x) {
            if (Values::equals($x, $value)) {
                return $i;
            }
        }

        return -1;
    }

    /** JS `slice(start, end)`, negatives counting from the end. */
    private static function slice(array $items, int $start, int $end): PslList
    {
        $len = count($items);
        $s = $start < 0 ? max($len + $start, 0) : min($start, $len);
        $e = $end < 0 ? max($len + $end, 0) : min($end, $len);

        return new PslList(array_values(array_slice($items, $s, max($e - $s, 0))));
    }

    /** Numbers numerically, strings lexically, anything else equal (a stable sort, as in JS). */
    private static function sorted(array $items): PslList
    {
        usort($items, fn ($x, $y) => match (true) {
            $x instanceof Decimal && $y instanceof Decimal => $x->compare($y),
            is_string($x) && is_string($y) => $x <=> $y,
            default => 0,
        });

        return new PslList($items);
    }

    private static function find(array $items, \Closure $test): mixed
    {
        foreach ($items as $x) {
            if ($test($x)) {
                return $x;
            }
        }

        return null;
    }

    /** A strict, real YYYY-MM-DD calendar date at UTC midnight, or null. */
    private static function parseIso(mixed $v): ?\DateTimeImmutable
    {
        if (! is_string($v) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($v), $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return new \DateTimeImmutable("{$m[1]}-{$m[2]}-{$m[3]}T00:00:00", new \DateTimeZone('UTC'));
    }

    private static function age(mixed $birth, mixed $asOf): ?Decimal
    {
        $b = self::parseIso($birth);
        $on = self::parseIso($asOf);
        if ($b === null || $on === null) {
            return null;
        }
        $years = (int) $on->format('Y') - (int) $b->format('Y');
        if ($on->format('md') < $b->format('md')) {
            $years--;
        }

        return Decimal::int($years);
    }

    private static function feeTotal(PslMap $counts, PslMap $rates): Decimal
    {
        $total = Decimal::int(0);
        foreach ($counts->keys() as $type) {
            $count = $counts->entries[$type];
            $rate = $rates->get($type);
            if ($count instanceof Decimal && $rate instanceof Decimal) {
                $total = $total->add($count->mul($rate));
            }
        }

        return $total;
    }

    private static function pointsTotal(array $blocks, mixed $cap): Decimal
    {
        $sum = Decimal::int(0);
        foreach ($blocks as $v) {
            if ($v instanceof Decimal) {
                $sum = $sum->add($v);
            }
        }

        return $cap instanceof Decimal && $sum->compare($cap) > 0 ? $cap : $sum;
    }
}
