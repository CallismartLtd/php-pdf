<?php

declare(strict_types=1);

namespace Callismart\PhpPdf;

use Callismart\PhpPdf\Exception\PdfException;

/**
 * Measurement units. PDF's native unit is the point (1/72 inch).
 */
enum Unit: string
{
    case Point = 'pt';
    case Millimeter = 'mm';
    case Centimeter = 'cm';
    case Inch = 'in';
    case Pixel = 'px';

    public static function from_(string|self $u): self
    {
        if ($u instanceof self) {
            return $u;
        }
        return self::tryFrom(strtolower($u)) ?? throw new PdfException("Unknown unit '{$u}'");
    }

    /** Number of points in one of this unit. */
    public function points(): float
    {
        return match ($this) {
            self::Point => 1.0,
            self::Millimeter => 72 / 25.4,
            self::Centimeter => 72 / 2.54,
            self::Inch => 72.0,
            self::Pixel => 0.75,
        };
    }

    public function toPoints(float $v): float
    {
        return $v * $this->points();
    }

    public function fromPoints(float $pt): float
    {
        return $pt / $this->points();
    }
}
