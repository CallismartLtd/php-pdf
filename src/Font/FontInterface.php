<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Font;

use Callismart\PhpPdf\Writer\ObjectStore;
use Callismart\PhpPdf\Writer\PdfReference;

/**
 * A font usable for drawing text.
 *
 * Metrics are expressed in 1/1000 em (PDF glyph space).
 */
interface FontInterface
{
    /** Unique key identifying the font program (used for resource naming). */
    public function key(): string;

    /** PostScript name of the font. */
    public function postScriptName(): string;

    /** Whether the font can render the given Unicode code point. */
    public function hasGlyph(int $codepoint): bool;

    /** Width of a UTF-8 string in points at the given size. */
    public function stringWidth(string $text, float $size): float;

    /** Advance width of one code point in 1/1000 em. */
    public function charWidth(int $codepoint): float;

    /** Encode a UTF-8 string into a PDF string operand (literal or hex) for Tj. */
    public function encode(string $text): string;

    public function ascent(): float;

    public function descent(): float;

    public function lineGap(): float;

    public function capHeight(): float;

    public function xHeight(): float;

    public function underlinePosition(): float;

    public function underlineThickness(): float;

    public function isBold(): bool;

    public function isItalic(): bool;

    public function isMonospace(): bool;

    /**
     * Write the font objects to the store. The font dictionary is written
     * at $ref when given (so it can be referenced before embedding).
     */
    public function embed(ObjectStore $store, ?PdfReference $ref = null): PdfReference;
}
