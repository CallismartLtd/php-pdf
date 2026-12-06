<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Font;

use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Writer\ObjectStore;
use Callismart\PhpPdf\Writer\PdfReference;
use Callismart\PhpPdf\Writer\PdfString;

/**
 * One of the standard PDF fonts (Helvetica, Times, Courier families) that
 * every viewer provides. They need no embedding but only cover the
 * Windows-1252 character set; use TrueTypeFont for full Unicode.
 */
final class CoreFont implements FontInterface
{
    /** @var array<string,array{ascent:int,descent:int,widths:list<int>}>|null */
    private static ?array $metrics = null;
    /** @var array<int,int>|null unicode code point => cp1252 byte */
    private static ?array $unicodeToAnsi = null;

    /** @var list<int> */
    private array $widths;
    private int $ascent;
    private int $descent;

    public function __construct(private readonly string $name)
    {
        self::$metrics ??= require __DIR__ . '/Data/core_metrics.php';
        if (!isset(self::$metrics[$name])) {
            throw new PdfException("'{$name}' is not a standard PDF font");
        }
        $m = self::$metrics[$name];
        $this->widths = $m['widths'];
        $this->ascent = $m['ascent'];
        $this->descent = $m['descent'];
        self::buildMap();
    }

    /** @return list<string> */
    public static function names(): array
    {
        self::$metrics ??= require __DIR__ . '/Data/core_metrics.php';
        return array_keys(self::$metrics);
    }

    private static function buildMap(): void
    {
        if (self::$unicodeToAnsi !== null) {
            return;
        }
        $map = [];
        for ($b = 32; $b < 256; $b++) {
            if (in_array($b, [0x7F, 0x81, 0x8D, 0x8F, 0x90, 0x9D], true)) {
                continue;
            }
            $u = mb_convert_encoding(chr($b), 'UTF-8', 'Windows-1252');
            $cp = mb_ord($u, 'UTF-8');
            if ($cp !== false) {
                $map[$cp] = $b;
            }
        }
        // Useful substitutions for common characters outside cp1252.
        $map[0x2010] = 0x2D; // hyphen
        $map[0x2011] = 0x2D;
        $map[0x2212] = 0x2D; // minus
        $map[0x00A0] = 0xA0;
        $map[0x2007] = 0x20;
        $map[0x2009] = 0x20;
        $map[0x200A] = 0x20;
        $map[0x202F] = 0x20;
        self::$unicodeToAnsi = $map;
    }

    public function key(): string
    {
        return 'core:' . $this->name;
    }

    public function postScriptName(): string
    {
        return $this->name;
    }

    public function hasGlyph(int $codepoint): bool
    {
        return isset(self::$unicodeToAnsi[$codepoint]) || $codepoint === 0x0A || $codepoint === 0x09;
    }

    private function code(int $cp): int
    {
        return self::$unicodeToAnsi[$cp] ?? 0x3F; // '?'
    }

    public function charWidth(int $codepoint): float
    {
        return $this->widths[$this->code($codepoint)] ?? 0;
    }

    public function stringWidth(string $text, float $size): float
    {
        $w = 0;
        foreach (mb_str_split($text, 1, 'UTF-8') as $ch) {
            $w += $this->widths[$this->code(mb_ord($ch, 'UTF-8') ?: 0x3F)] ?? 0;
        }
        return $w * $size / 1000;
    }

    public function encode(string $text): string
    {
        $bytes = '';
        foreach (mb_str_split($text, 1, 'UTF-8') as $ch) {
            $bytes .= chr($this->code(mb_ord($ch, 'UTF-8') ?: 0x3F));
        }
        return '(' . PdfString::escape($bytes) . ')';
    }

    public function ascent(): float
    {
        return $this->ascent;
    }

    public function descent(): float
    {
        return $this->descent;
    }

    public function lineGap(): float
    {
        return 1000 * 1.15 - ($this->ascent - $this->descent);
    }

    public function capHeight(): float
    {
        return str_starts_with($this->name, 'Courier') ? 562 : (str_starts_with($this->name, 'Times') ? 662 : 718);
    }

    public function xHeight(): float
    {
        return str_starts_with($this->name, 'Courier') ? 426 : (str_starts_with($this->name, 'Times') ? 450 : 523);
    }

    public function underlinePosition(): float
    {
        return -100;
    }

    public function underlineThickness(): float
    {
        return 50;
    }

    public function isBold(): bool
    {
        return str_contains($this->name, 'Bold');
    }

    public function isItalic(): bool
    {
        return str_contains($this->name, 'Italic') || str_contains($this->name, 'Oblique');
    }

    public function isMonospace(): bool
    {
        return str_starts_with($this->name, 'Courier');
    }

    public function embed(ObjectStore $store, ?PdfReference $ref = null): PdfReference
    {
        return $store->add([
            'Type' => 'Font',
            'Subtype' => 'Type1',
            'BaseFont' => $this->name,
            'Encoding' => 'WinAnsiEncoding',
        ], $ref);
    }
}
