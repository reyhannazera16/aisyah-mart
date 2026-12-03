<?php

namespace App\Domain\Support;

/**
 * Aritmatika desimal presisi (bcmath) dengan pembulatan half-up.
 * Semua nominal uang/qty/HPP dihitung lewat kelas ini — tidak memakai float.
 */
final class Dec
{
    private const WORK = 10;

    public static function of(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '0';
        }
        if (is_float($v)) {
            $v = sprintf('%.10F', $v);
        }

        return (string) $v;
    }

    public static function add(mixed $a, mixed $b, int $scale = 4): string
    {
        return self::round(bcadd(self::of($a), self::of($b), self::WORK), $scale);
    }

    public static function sub(mixed $a, mixed $b, int $scale = 4): string
    {
        return self::round(bcsub(self::of($a), self::of($b), self::WORK), $scale);
    }

    public static function mul(mixed $a, mixed $b, int $scale = 4): string
    {
        return self::round(bcmul(self::of($a), self::of($b), self::WORK), $scale);
    }

    public static function div(mixed $a, mixed $b, int $scale = 4): string
    {
        if (self::cmp($b, 0) === 0) {
            return self::round('0', $scale);
        }

        return self::round(bcdiv(self::of($a), self::of($b), self::WORK), $scale);
    }

    public static function cmp(mixed $a, mixed $b): int
    {
        return bccomp(self::of($a), self::of($b), self::WORK);
    }

    public static function isZero(mixed $a): bool
    {
        return self::cmp($a, 0) === 0;
    }

    public static function isPositive(mixed $a): bool
    {
        return self::cmp($a, 0) > 0;
    }

    public static function isNegative(mixed $a): bool
    {
        return self::cmp($a, 0) < 0;
    }

    public static function min(mixed $a, mixed $b): string
    {
        return self::cmp($a, $b) <= 0 ? self::of($a) : self::of($b);
    }

    public static function neg(mixed $a, int $scale = 4): string
    {
        return self::sub(0, $a, $scale);
    }

    public static function abs(mixed $a, int $scale = 4): string
    {
        return self::isNegative($a) ? self::neg($a, $scale) : self::add($a, 0, $scale);
    }

    /** Pembulatan half-up (menjauhi nol). */
    public static function round(mixed $v, int $scale = 2): string
    {
        $v = self::of($v);
        $offset = '0.'.str_repeat('0', $scale).'5';
        $result = str_starts_with($v, '-') ? bcsub($v, $offset, $scale) : bcadd($v, $offset, $scale);

        return self::cmp($result, 0) === 0 ? bcadd('0', '0', $scale) : $result;
    }

    /** @param iterable<mixed> $values */
    public static function sum(iterable $values, int $scale = 2): string
    {
        $total = '0';
        foreach ($values as $v) {
            $total = bcadd($total, self::of($v), self::WORK);
        }

        return self::round($total, $scale);
    }
}
