<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html\Css;

/**
 * CSS value helpers: length resolution (absolute, font relative, viewport
 * and percentage units) and math functions calc(), min(), max(), clamp().
 *
 * All lengths resolve to points (1px = 0.75pt).
 */
final class Value
{
    public static float $viewportWidth = 595.0;
    public static float $viewportHeight = 842.0;

    /**
     * Convert a CSS length to points.
     *
     * @return float|null null for "auto"/"none"/invalid, or when a percentage has no base
     */
    public static function toPoints(string $v, float $fontSize, float $rootFontSize, ?float $percentBase = null): ?float
    {
        $v = strtolower(trim($v));
        if ($v === '' || $v === 'auto' || $v === 'none' || $v === 'normal') {
            return null;
        }
        if (preg_match('/^(calc|min|max|clamp)\(/', $v)) {
            try {
                $tokens = self::tokenize($v);
                $pos = 0;
                $r = self::expr($tokens, $pos, $fontSize, $rootFontSize, $percentBase);
                return $r;
            } catch (\Throwable) {
                return null;
            }
        }
        if (!preg_match('/^([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)([a-z%]*)$/', $v, $m)) {
            return match ($v) {
                'thin' => 0.75,
                'medium' => 2.25,
                'thick' => 3.75,
                default => null,
            };
        }
        return self::unit((float) $m[1], $m[2], $fontSize, $rootFontSize, $percentBase);
    }

    private static function unit(float $n, string $unit, float $fontSize, float $rootFontSize, ?float $percentBase): ?float
    {
        return match ($unit) {
            '', 'px' => $n * 0.75,
            'pt' => $n,
            'pc' => $n * 12,
            'in' => $n * 72,
            'cm' => $n * 72 / 2.54,
            'mm' => $n * 72 / 25.4,
            'q' => $n * 72 / 101.6,
            'em' => $n * $fontSize,
            'rem' => $n * $rootFontSize,
            'ex' => $n * $fontSize * 0.5,
            'ch' => $n * $fontSize * 0.5,
            'cap' => $n * $fontSize * 0.7,
            'lh' => $n * $fontSize * 1.2,
            'vw' => $n * self::$viewportWidth / 100,
            'vh' => $n * self::$viewportHeight / 100,
            'vmin' => $n * min(self::$viewportWidth, self::$viewportHeight) / 100,
            'vmax' => $n * max(self::$viewportWidth, self::$viewportHeight) / 100,
            '%' => $percentBase === null ? null : $n * $percentBase / 100,
            default => null,
        };
    }

    public static function isLength(string $v): bool
    {
        $v = strtolower(trim($v));
        return (bool) preg_match('/^([+-]?(?:\d+\.?\d*|\.\d+))(px|pt|pc|in|cm|mm|q|em|rem|ex|ch|vw|vh|vmin|vmax|%)?$/', $v)
            || (bool) preg_match('/^(calc|min|max|clamp)\(/', $v);
    }

    public static function isPercent(string $v): bool
    {
        return str_ends_with(trim($v), '%') && !str_contains($v, '(');
    }

    /** @return list<array{string,mixed}> */
    private static function tokenize(string $s): array
    {
        preg_match_all('/\s*((?:[a-z-]+)\(|[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?[a-z%]*|[()+\-*\/,])/', $s, $m);
        $out = [];
        foreach ($m[1] as $t) {
            if (str_ends_with($t, '(') && strlen($t) > 1) {
                $out[] = ['fn', substr($t, 0, -1)];
            } elseif (in_array($t, ['(', ')', '+', '-', '*', '/', ','], true)) {
                $out[] = ['op', $t];
            } else {
                $out[] = ['num', $t];
            }
        }
        return $out;
    }

    /** @param list<array{string,mixed}> $t */
    private static function expr(array $t, int &$p, float $fs, float $rfs, ?float $pb): ?float
    {
        $v = self::term($t, $p, $fs, $rfs, $pb);
        while (isset($t[$p]) && $t[$p][0] === 'op' && ($t[$p][1] === '+' || $t[$p][1] === '-')) {
            $op = $t[$p++][1];
            $r = self::term($t, $p, $fs, $rfs, $pb);
            if ($v === null || $r === null) {
                return null;
            }
            $v = $op === '+' ? $v + $r : $v - $r;
        }
        return $v;
    }

    /** @param list<array{string,mixed}> $t */
    private static function term(array $t, int &$p, float $fs, float $rfs, ?float $pb): ?float
    {
        $v = self::factor($t, $p, $fs, $rfs, $pb);
        while (isset($t[$p]) && $t[$p][0] === 'op' && ($t[$p][1] === '*' || $t[$p][1] === '/')) {
            $op = $t[$p++][1];
            $r = self::factor($t, $p, $fs, $rfs, $pb);
            if ($v === null || $r === null) {
                return null;
            }
            $v = $op === '*' ? $v * $r : ($r == 0 ? 0 : $v / $r);
        }
        return $v;
    }

    /** @param list<array{string,mixed}> $t */
    private static function factor(array $t, int &$p, float $fs, float $rfs, ?float $pb): ?float
    {
        $tok = $t[$p++] ?? throw new \RuntimeException('Unexpected end');
        if ($tok[0] === 'num') {
            if (preg_match('/^([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)([a-z%]*)$/', $tok[1], $m)) {
                // A bare number is a multiplier inside calc()
                return $m[2] === '' ? (float) $m[1] : self::unit((float) $m[1], $m[2], $fs, $rfs, $pb);
            }
            return null;
        }
        if ($tok[0] === 'op' && $tok[1] === '(') {
            $v = self::expr($t, $p, $fs, $rfs, $pb);
            $p++; // ')'
            return $v;
        }
        if ($tok[0] === 'op' && $tok[1] === '-') {
            $v = self::factor($t, $p, $fs, $rfs, $pb);
            return $v === null ? null : -$v;
        }
        if ($tok[0] === 'fn') {
            $args = [];
            do {
                $args[] = self::expr($t, $p, $fs, $rfs, $pb);
                $sep = $t[$p++][1] ?? ')';
            } while ($sep === ',');
            if (in_array(null, $args, true)) {
                return null;
            }
            return match ($tok[1]) {
                'calc' => $args[0],
                'min' => min($args),
                'max' => max($args),
                'clamp' => max($args[0], min($args[1], $args[2] ?? $args[1])),
                default => null,
            };
        }
        throw new \RuntimeException('Bad calc() expression');
    }

    /** Strip quotes from a CSS string token. */
    public static function unquote(string $s): string
    {
        $s = trim($s);
        if (strlen($s) >= 2 && ($s[0] === '"' || $s[0] === "'") && $s[strlen($s) - 1] === $s[0]) {
            $s = substr($s, 1, -1);
        }
        return preg_replace_callback('/\\\\([0-9a-fA-F]{1,6})\s?|\\\\(.)/', function ($m) {
            if (($m[1] ?? '') !== '') {
                return mb_chr((int) hexdec($m[1]), 'UTF-8') ?: '';
            }
            return $m[2];
        }, $s) ?? $s;
    }

    /** Extract the target of url(...). */
    public static function url(string $v): ?string
    {
        if (preg_match('/url\(\s*(["\']?)(.*?)\1\s*\)/is', $v, $m)) {
            return trim($m[2]);
        }
        return null;
    }
}
