<?php

declare(strict_types=1);

namespace Callismart\PhpPdf;

use Callismart\PhpPdf\Exception\PdfException;

/**
 * Page dimensions in points.
 */
final class PageSize
{
    /** @var array<string,array{float,float}> width/height in mm */
    private const NAMED = [
        'A0' => [841, 1189], 'A1' => [594, 841], 'A2' => [420, 594], 'A3' => [297, 420],
        'A4' => [210, 297], 'A5' => [148, 210], 'A6' => [105, 148], 'A7' => [74, 105],
        'B4' => [250, 353], 'B5' => [176, 250], 'B6' => [125, 176],
        'C4' => [229, 324], 'C5' => [162, 229], 'C6' => [114, 162], 'DL' => [110, 220],
        'LETTER' => [215.9, 279.4], 'LEGAL' => [215.9, 355.6], 'TABLOID' => [279.4, 431.8],
        'LEDGER' => [431.8, 279.4], 'EXECUTIVE' => [184.15, 266.7], 'STATEMENT' => [139.7, 215.9],
    ];

    public function __construct(public readonly float $width, public readonly float $height)
    {
        if ($width <= 0 || $height <= 0) {
            throw new PdfException('Page dimensions must be positive');
        }
    }

    /** Resolve a named size ("A4", "letter", "A4 landscape") or a PageSize. */
    public static function of(string|self $size, ?string $orientation = null): self
    {
        if ($size instanceof self) {
            $ps = $size;
        } else {
            $parts = preg_split('/\s+/', trim($size)) ?: [];
            $name = strtoupper((string) array_shift($parts));
            foreach ($parts as $p) {
                $orientation ??= strtolower($p);
            }
            if (!isset(self::NAMED[$name])) {
                throw new PdfException("Unknown page size '{$size}'");
            }
            [$w, $h] = self::NAMED[$name];
            $ps = new self($w * 72 / 25.4, $h * 72 / 25.4);
        }
        return match (strtolower((string) $orientation)) {
            'landscape', 'l' => $ps->landscape(),
            'portrait', 'p' => $ps->portrait(),
            default => $ps,
        };
    }

    public static function isNamed(string $name): bool
    {
        return isset(self::NAMED[strtoupper($name)]);
    }

    public static function custom(float $width, float $height, Unit|string $unit = Unit::Millimeter): self
    {
        $u = Unit::from_($unit);
        return new self($u->toPoints($width), $u->toPoints($height));
    }

    public function landscape(): self
    {
        return $this->width >= $this->height ? $this : new self($this->height, $this->width);
    }

    public function portrait(): self
    {
        return $this->width <= $this->height ? $this : new self($this->height, $this->width);
    }
}
