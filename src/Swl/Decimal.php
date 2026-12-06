<?php

namespace Shirahcan\Pml\Swl;

/**
 * PSL's number on the server: an exact decimal (an integer mantissa as a bcmath string, times 10^-scale), never a
 * float, so `0.1 + 0.2` is exactly `0.3`. A line-for-line mirror of pml-ui's `Decimal` (values.ts), down to the
 * division (20 places, half up) and the canonical string, because the conformance corpus holds both to the same
 * answers. Immutable and total: division by zero returns null, never throws.
 */
final class Decimal
{
    private function __construct(public readonly string $int, public readonly int $scale) {}

    public static function of(string $int, int $scale): self
    {
        return (new self($int, $scale))->normalize();
    }

    public static function fromString(string $s): self
    {
        $neg = str_starts_with($s, '-');
        $body = $neg ? substr($s, 1) : $s;
        $dot = strpos($body, '.');
        if ($dot === false) {
            [$digits, $scale] = [$body, 0];
        } else {
            [$digits, $scale] = [substr($body, 0, $dot).substr($body, $dot + 1), strlen($body) - $dot - 1];
        }
        $digits = ltrim($digits, '0');
        $int = $digits === '' ? '0' : $digits;

        return self::of($neg && $int !== '0' ? '-'.$int : $int, $scale);
    }

    public static function int(int $n): self
    {
        return self::of((string) $n, 0);
    }

    public function isZero(): bool
    {
        return $this->int === '0';
    }

    public function add(self $o): self
    {
        [$a, $b, $s] = self::align($this, $o);

        return self::of(bcadd($a, $b, 0), $s);
    }

    public function sub(self $o): self
    {
        [$a, $b, $s] = self::align($this, $o);

        return self::of(bcsub($a, $b, 0), $s);
    }

    public function mul(self $o): self
    {
        return self::of(bcmul($this->int, $o->int, 0), $this->scale + $o->scale);
    }

    /** Division to a bounded scale with half-up rounding; null on a zero divisor. */
    public function div(self $o, int $maxScale = 20): ?self
    {
        if ($o->isZero()) {
            return null;
        }
        $shift = $maxScale + $o->scale - $this->scale;
        [$num, $den] = [$this->int, $o->int];
        if ($shift >= 0) {
            $num = bcmul($num, bcpow('10', (string) $shift, 0), 0);
        } else {
            $den = bcmul($den, bcpow('10', (string) -$shift, 0), 0);
        }

        return self::of(self::divRoundHalfUp($num, $den), $maxScale);
    }

    /** Remainder with the dividend's sign (as JS BigInt `%`); null on a zero divisor. */
    public function mod(self $o): ?self
    {
        if ($o->isZero()) {
            return null;
        }
        [$a, $b, $s] = self::align($this, $o);

        return self::of(bcmod($a, $b, 0), $s);
    }

    public function neg(): self
    {
        return $this->isZero() ? $this : new self(str_starts_with($this->int, '-') ? substr($this->int, 1) : '-'.$this->int, $this->scale);
    }

    public function abs(): self
    {
        return str_starts_with($this->int, '-') ? $this->neg() : $this;
    }

    /** Toward negative infinity: floor(-2.1) is -3. */
    public function floor(): self
    {
        if ($this->scale === 0) {
            return $this;
        }
        $f = bcpow('10', (string) $this->scale, 0);
        $q = bcdiv($this->int, $f, 0); // truncates toward zero, as BigInt division
        if (bcmod($this->int, $f, 0) !== '0' && str_starts_with($this->int, '-')) {
            $q = bcsub($q, '1', 0);
        }

        return self::of($q, 0);
    }

    /** Toward positive infinity: ceil(2.1) is 3. */
    public function ceil(): self
    {
        if ($this->scale === 0) {
            return $this;
        }
        $f = bcpow('10', (string) $this->scale, 0);
        $q = bcdiv($this->int, $f, 0);
        if (bcmod($this->int, $f, 0) !== '0' && ! str_starts_with($this->int, '-')) {
            $q = bcadd($q, '1', 0);
        }

        return self::of($q, 0);
    }

    public function compare(self $o): int
    {
        [$a, $b] = self::align($this, $o);

        return bccomp($a, $b, 0);
    }

    public function eq(self $o): bool
    {
        return $this->compare($o) === 0;
    }

    /** A PHP int for an index or a count (only when the value is a whole number that fits). */
    public function toInt(): ?int
    {
        if ($this->scale !== 0 || bccomp($this->int, (string) PHP_INT_MAX, 0) > 0 || bccomp($this->int, (string) PHP_INT_MIN, 0) < 0) {
            return null;
        }

        return (int) $this->int;
    }

    /** The canonical string: no trailing fractional zeros, no negative zero. */
    public function toString(): string
    {
        if ($this->scale === 0) {
            return $this->int;
        }
        $neg = str_starts_with($this->int, '-');
        $digits = $neg ? substr($this->int, 1) : $this->int;
        $digits = str_pad($digits, $this->scale + 1, '0', STR_PAD_LEFT);
        $cut = strlen($digits) - $this->scale;

        return ($neg ? '-' : '').substr($digits, 0, $cut).'.'.substr($digits, $cut);
    }

    private function normalize(): self
    {
        [$int, $scale] = [$this->int, $this->scale];
        while ($scale > 0 && str_ends_with($int, '0')) {
            $int = substr($int, 0, -1);
            $scale--;
        }
        if ($int === '' || $int === '-' || $int === '-0' || trim($int, '-0') === '') {
            return new self('0', 0);
        }

        return new self($int, $scale);
    }

    /** @return array{0: string, 1: string, 2: int} both mantissas raised to the larger scale */
    private static function align(self $a, self $b): array
    {
        $scale = max($a->scale, $b->scale);

        return [
            bcmul($a->int, bcpow('10', (string) ($scale - $a->scale), 0), 0),
            bcmul($b->int, bcpow('10', (string) ($scale - $b->scale), 0), 0),
            $scale,
        ];
    }

    private static function divRoundHalfUp(string $num, string $den): string
    {
        $negative = str_starts_with($num, '-') !== str_starts_with($den, '-');
        $a = ltrim($num, '-');
        $b = ltrim($den, '-');
        $q = bcdiv($a, $b, 0);
        $r = bcmod($a, $b, 0);
        $rounded = bccomp(bcmul('2', $r, 0), $b, 0) >= 0 ? bcadd($q, '1', 0) : $q;

        return $negative && $rounded !== '0' ? '-'.$rounded : $rounded;
    }
}
