<?php

declare(strict_types=1);

namespace Callismart\PhpPdf;

use Callismart\PhpPdf\Font\FontManager;
use Callismart\PhpPdf\Graphics\Canvas;
use Callismart\PhpPdf\Image\Image;

/**
 * A text or image watermark stamped on document pages.
 *
 *   Watermark::text('CONFIDENTIAL')->color('#c00')->opacity(0.12)->rotate(45);
 *   Watermark::image('logo.png')->width(0.4)->opacity(0.08)->behindContent();
 *   Watermark::text('DRAFT')->tiled(gap: 120)->fontSize(28);
 */
final class Watermark
{
    private ?string $text = null;
    private ?Image $image = null;
    private string $fontFamily = 'helvetica';
    private int $fontWeight = 700;
    private string $fontStyle = 'normal';
    private ?float $fontSize = null;
    private Color $color;
    private float $opacity = 0.15;
    private ?float $angle = null;
    private float $imageWidth = 0.5;
    private bool $behind = false;
    private bool $tiled = false;
    private float $gap = 100;
    private float $offsetX = 0;
    private float $offsetY = 0;
    private string $position = 'center';
    /** @var 'all'|'first'|'odd'|'even'|list<int>|\Closure */
    private string|array|\Closure $pages = 'all';
    private bool $outline = false;

    private function __construct()
    {
        $this->color = Color::gray(0.5);
    }

    public static function text(string $text): self
    {
        $w = new self();
        $w->text = $text;
        return $w;
    }

    public static function image(string|Image $image): self
    {
        $w = new self();
        $w->image = $image instanceof Image ? $image : (str_starts_with($image, 'data:') ? Image::fromDataUri($image) : Image::fromFile($image));
        $w->angle = 0;
        return $w;
    }

    public function font(string $family, int|string $weight = 700, string $style = 'normal'): self
    {
        $this->fontFamily = $family;
        $this->fontWeight = FontManager::weight($weight);
        $this->fontStyle = $style;
        return $this;
    }

    /** Font size in points; omit to fit the page diagonal automatically. */
    public function fontSize(float $points): self
    {
        $this->fontSize = $points;
        return $this;
    }

    public function color(Color|string|array $color): self
    {
        $this->color = Color::of($color);
        return $this;
    }

    /** Draw the text as an outline instead of filled glyphs. */
    public function outlined(bool $outline = true): self
    {
        $this->outline = $outline;
        return $this;
    }

    public function opacity(float $opacity): self
    {
        $this->opacity = max(0, min(1, $opacity));
        return $this;
    }

    /** Counter-clockwise rotation in degrees. Omit for the page diagonal. */
    public function rotate(float $degrees): self
    {
        $this->angle = $degrees;
        return $this;
    }

    /** Image width as a fraction (0..1) of the page width. */
    public function width(float $fraction): self
    {
        $this->imageWidth = $fraction;
        return $this;
    }

    /** Place the watermark underneath the page content (default: on top). */
    public function behindContent(bool $behind = true): self
    {
        $this->behind = $behind;
        return $this;
    }

    public function isBehind(): bool
    {
        return $this->behind;
    }

    /** Repeat the watermark across the whole page. */
    public function tiled(bool $tiled = true, float $gap = 100): self
    {
        $this->tiled = $tiled;
        $this->gap = $gap;
        return $this;
    }

    /** One of center, top, bottom, left, right, top-left, top-right, bottom-left, bottom-right. */
    public function position(string $position, float $offsetX = 0, float $offsetY = 0): self
    {
        $this->position = strtolower($position);
        $this->offsetX = $offsetX;
        $this->offsetY = $offsetY;
        return $this;
    }

    /**
     * Restrict the watermark to some pages.
     *
     * @param 'all'|'first'|'odd'|'even'|list<int>|\Closure(int $pageNumber, int $total): bool $pages
     */
    public function onPages(string|array|\Closure $pages): self
    {
        $this->pages = $pages;
        return $this;
    }

    public function appliesTo(int $pageNumber, int $total): bool
    {
        $p = $this->pages;
        return match (true) {
            $p instanceof \Closure => (bool) $p($pageNumber, $total),
            is_array($p) => in_array($pageNumber, $p, true),
            $p === 'first' => $pageNumber === 1,
            $p === 'odd' => $pageNumber % 2 === 1,
            $p === 'even' => $pageNumber % 2 === 0,
            default => true,
        };
    }

    public function apply(Canvas $canvas, float $pageWidth, float $pageHeight, FontManager $fonts): void
    {
        $angle = $this->angle ?? rad2deg(atan2($pageHeight, $pageWidth));
        $canvas->save();
        $canvas->opacity($this->opacity);

        if ($this->text !== null) {
            $face = $fonts->resolve($this->fontFamily, $this->fontWeight, $this->fontStyle);
            $size = $this->fontSize;
            if ($size === null) {
                $diag = $this->angle === null ? hypot($pageWidth, $pageHeight) : $pageWidth;
                $unit = max(1, $face->width($this->text, 1));
                $size = min(0.7 * $diag / $unit, $pageHeight / 4);
            }
            $w = $face->width($this->text, $size);
            $capH = $face->font->capHeight() * $size / 1000;
            $draw = function (float $cx, float $cy) use ($canvas, $face, $size, $w, $capH, $angle) {
                $canvas->save();
                $canvas->rotate($angle, $cx, $cy);
                if ($this->outline) {
                    $canvas->strokeColor($this->color->withAlpha(1))->lineWidth(max(0.5, $size / 60))
                        ->raw('1 Tr');
                }
                $canvas->text($cx - $w / 2, $cy + $capH / 2, $this->text, $face, $size, $this->color->withAlpha(1));
                $canvas->restore();
            };
            $this->place($pageWidth, $pageHeight, $w, $size, $draw);
        } elseif ($this->image !== null) {
            $w = $pageWidth * $this->imageWidth;
            $h = $w * $this->image->height / max(1, $this->image->width);
            $img = $this->image;
            $draw = function (float $cx, float $cy) use ($canvas, $img, $w, $h, $angle) {
                $canvas->save();
                if ($angle != 0) {
                    $canvas->rotate($angle, $cx, $cy);
                }
                $canvas->image($img, $cx - $w / 2, $cy - $h / 2, $w, $h);
                $canvas->restore();
            };
            $this->place($pageWidth, $pageHeight, $w, $h, $draw);
        }
        $canvas->restore();
    }

    private function place(float $pw, float $ph, float $w, float $h, \Closure $draw): void
    {
        if ($this->tiled) {
            $stepX = $w + $this->gap;
            $stepY = $h + $this->gap;
            $row = 0;
            for ($y = -$stepY; $y < $ph + $stepY; $y += $stepY, $row++) {
                $shift = ($row % 2) * $stepX / 2;
                for ($x = -$stepX; $x < $pw + $stepX; $x += $stepX) {
                    $draw($x + $shift, $y);
                }
            }
            return;
        }
        $margin = 36;
        $cx = match (true) {
            str_contains($this->position, 'left') => $margin + $w / 2,
            str_contains($this->position, 'right') => $pw - $margin - $w / 2,
            default => $pw / 2,
        };
        $cy = match (true) {
            str_contains($this->position, 'top') => $margin + $h / 2,
            str_contains($this->position, 'bottom') => $ph - $margin - $h / 2,
            default => $ph / 2,
        };
        $draw($cx + $this->offsetX, $cy + $this->offsetY);
    }
}
