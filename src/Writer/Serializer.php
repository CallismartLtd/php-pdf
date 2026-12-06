<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Writer;

use Callismart\PhpPdf\Exception\PdfException;

/**
 * Converts PHP values into PDF syntax.
 *
 * - null, bool, int, float map to their PDF counterparts
 * - list arrays become PDF arrays, associative arrays become dictionaries
 * - PdfName, PdfReference, PdfString and PdfRaw serialize themselves
 * - plain PHP strings are treated as names for convenience
 */
final class Serializer
{
    public static function value(mixed $v): string
    {
        return match (true) {
            $v === null => 'null',
            is_bool($v) => $v ? 'true' : 'false',
            is_int($v) => (string) $v,
            is_float($v) => self::number($v),
            is_string($v) => (string) new PdfName($v),
            $v instanceof PdfName, $v instanceof PdfReference, $v instanceof PdfString, $v instanceof PdfRaw => (string) $v,
            is_array($v) => array_is_list($v) ? self::arr($v) : self::dict($v),
            default => throw new PdfException('Cannot serialize value of type ' . get_debug_type($v)),
        };
    }

    /** @param array<string,mixed> $d */
    public static function dict(array $d): string
    {
        $out = '<<';
        foreach ($d as $k => $v) {
            if ($v === null) {
                continue;
            }
            $out .= (string) new PdfName((string) $k) . ' ' . self::value($v);
        }
        return $out . '>>';
    }

    /** @param list<mixed> $a */
    public static function arr(array $a): string
    {
        return '[' . implode(' ', array_map(self::value(...), $a)) . ']';
    }

    /** Format a number compactly with up to 4 decimals. */
    public static function number(float|int $n): string
    {
        if (is_int($n)) {
            return (string) $n;
        }
        if (!is_finite($n)) {
            return '0';
        }
        $s = number_format($n, 4, '.', '');
        $s = rtrim(rtrim($s, '0'), '.');
        return ($s === '-0' || $s === '') ? '0' : $s;
    }
}
