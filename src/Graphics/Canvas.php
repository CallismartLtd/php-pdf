<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Graphics;

use Callismart\PhpPdf\Color;
use Callismart\PhpPdf\Font\FontFace;
use Callismart\PhpPdf\Image\Image;
use Callismart\PhpPdf\Writer\Serializer;

/**
 * Low-level content stream builder.
 *
 * All coordinates are in points with the origin at the TOP-LEFT corner of
 * the page and y growing downwards; the canvas converts to PDF space.
 */
final class Canvas
{
    private string $ops = '';
    /** @var array<string,true> resource names used by this canvas */
    private array $used = [];
    /** @var list<array{float,float,float}> stack of [fillAlpha, strokeAlpha, groupAlpha] */
    private array $alphaStack = [];
    private float $fillAlpha = 1.0;
    private float $strokeAlpha = 1.0;
    /** Opacity applied to everything drawn (multiplies colour alpha). */
    private float $groupAlpha = 1.0;

    public function __construct(
        private readonly Resources $resources,
        private readonly float $pageHeight,
    ) {
    }

    private static function n(float $v): string
    {
        return Serializer::number($v);
    }

    private function y(float $y): float
    {
        return $this->pageHeight - $y;
    }

    public function raw(string $operators): self
    {
        $this->ops .= rtrim($operators) . "\n";
        return $this;
    }

    public function content(): string
    {
        return $this->ops;
    }

    public function isEmpty(): bool
    {
        return trim($this->ops) === '';
    }

    /** @return list<string> */
    public function usedResources(): array
    {
        return array_keys($this->used);
    }

    public function use(string $name): string
    {
        $this->used[$name] = true;
        return $name;
    }

    public function pageHeight(): float
    {
        return $this->pageHeight;
    }

    // ------------------------------------------------------------------
    // State
    // ------------------------------------------------------------------

    public function save(): self
    {
        $this->alphaStack[] = [$this->fillAlpha, $this->strokeAlpha, $this->groupAlpha];
        $this->ops .= "q\n";
        return $this;
    }

    public function restore(): self
    {
        [$this->fillAlpha, $this->strokeAlpha, $this->groupAlpha] = array_pop($this->alphaStack) ?? [1.0, 1.0, 1.0];
        $this->ops .= "Q\n";
        return $this;
    }

    /**
     * Set the opacity for everything drawn afterwards (until restore()).
     * Colour alpha values multiply with it.
     */
    public function opacity(float $alpha, ?float $stroke = null, ?string $blendMode = null): self
    {
        $this->groupAlpha = max(0.0, min(1.0, $alpha));
        $this->setAlpha($this->groupAlpha, $stroke ?? $this->groupAlpha, $blendMode);
        return $this;
    }

    /** Multiply the current opacity (for nested transparent groups). */
    public function multiplyOpacity(float $alpha): self
    {
        return $this->opacity($this->groupAlpha * $alpha);
    }

    private function setAlpha(float $fill, float $stroke, ?string $blendMode = null): void
    {
        $fill = round($fill, 3);
        $stroke = round($stroke, 3);
        if ($fill === $this->fillAlpha && $stroke === $this->strokeAlpha && $blendMode === null) {
            return;
        }
        $this->fillAlpha = $fill;
        $this->strokeAlpha = $stroke;
        $name = $this->use($this->resources->state($fill, $stroke, $blendMode));
        $this->ops .= "/{$name} gs\n";
    }

    public function fillColor(Color $c): self
    {
        $this->ops .= $c->operator(false) . "\n";
        $this->setAlpha($this->groupAlpha * $c->alpha, $this->strokeAlpha);
        return $this;
    }

    public function strokeColor(Color $c): self
    {
        $this->ops .= $c->operator(true) . "\n";
        $this->setAlpha($this->fillAlpha, $this->groupAlpha * $c->alpha);
        return $this;
    }

    public function lineWidth(float $w): self
    {
        $this->ops .= self::n($w) . " w\n";
        return $this;
    }

    /** @param 'butt'|'round'|'square' $cap */
    public function lineCap(string $cap): self
    {
        $this->ops .= match ($cap) { 'round' => 1, 'square' => 2, default => 0 } . " J\n";
        return $this;
    }

    /** @param 'miter'|'round'|'bevel' $join */
    public function lineJoin(string $join): self
    {
        $this->ops .= match ($join) { 'round' => 1, 'bevel' => 2, default => 0 } . " j\n";
        return $this;
    }

    /** @param list<float> $pattern empty for solid lines */
    public function dash(array $pattern = [], float $phase = 0): self
    {
        $this->ops .= '[' . implode(' ', array_map(self::n(...), $pattern)) . '] ' . self::n($phase) . " d\n";
        return $this;
    }

    /** Concatenate a matrix given in PDF space. */
    public function transform(float $a, float $b, float $c, float $d, float $e, float $f): self
    {
        $this->ops .= implode(' ', array_map(self::n(...), [$a, $b, $c, $d, $e, $f])) . " cm\n";
        return $this;
    }

    /** Rotate counter-clockwise by $degrees around the point (x, y). */
    public function rotate(float $degrees, float $x, float $y): self
    {
        $r = deg2rad($degrees);
        $cos = cos($r);
        $sin = sin($r);
        $py = $this->y($y);
        return $this->transform($cos, $sin, -$sin, $cos, $x - $x * $cos + $py * $sin, $py - $x * $sin - $py * $cos);
    }

    public function translate(float $dx, float $dy): self
    {
        return $this->transform(1, 0, 0, 1, $dx, -$dy);
    }

    /** Scale around the point (x, y). */
    public function scale(float $sx, float $sy, float $x = 0, float $y = 0): self
    {
        $py = $this->y($y);
        return $this->transform($sx, 0, 0, $sy, $x - $x * $sx, $py - $py * $sy);
    }

    // ------------------------------------------------------------------
    // Paths
    // ------------------------------------------------------------------

    public function moveTo(float $x, float $y): self
    {
        $this->ops .= self::n($x) . ' ' . self::n($this->y($y)) . " m\n";
        return $this;
    }

    public function lineTo(float $x, float $y): self
    {
        $this->ops .= self::n($x) . ' ' . self::n($this->y($y)) . " l\n";
        return $this;
    }

    public function curveTo(float $x1, float $y1, float $x2, float $y2, float $x3, float $y3): self
    {
        $this->ops .= implode(' ', [
            self::n($x1), self::n($this->y($y1)), self::n($x2), self::n($this->y($y2)), self::n($x3), self::n($this->y($y3)),
        ]) . " c\n";
        return $this;
    }

    public function closePath(): self
    {
        $this->ops .= "h\n";
        return $this;
    }

    public function rect(float $x, float $y, float $w, float $h): self
    {
        $this->ops .= self::n($x) . ' ' . self::n($this->y($y + $h)) . ' ' . self::n($w) . ' ' . self::n($h) . " re\n";
        return $this;
    }

    /**
     * Rectangle with rounded corners.
     *
     * @param float|array{0:float|array{float,float},1:float|array{float,float},2:float|array{float,float},3:float|array{float,float}} $radii
     *        one radius, or [top-left, top-right, bottom-right, bottom-left], each a radius or [rx, ry]
     */
    public function roundedRect(float $x, float $y, float $w, float $h, float|array $radii): self
    {
        $r = is_array($radii) ? $radii : [$radii, $radii, $radii, $radii];
        $r = array_map(fn ($v) => is_array($v) ? [(float) $v[0], (float) $v[1]] : [(float) $v, (float) $v], $r);
        // Scale radii down if they overlap (CSS rule).
        $f = 1.0;
        foreach ([[$r[0][0] + $r[1][0], $w], [$r[3][0] + $r[2][0], $w], [$r[0][1] + $r[3][1], $h], [$r[1][1] + $r[2][1], $h]] as [$sum, $len]) {
            if ($sum > $len && $sum > 0) {
                $f = min($f, $len / $sum);
            }
        }
        $r = array_map(fn ($v) => [max(0, $v[0] * $f), max(0, $v[1] * $f)], $r);
        if ($r === [[0, 0], [0, 0], [0, 0], [0, 0]] || max(array_merge(...$r)) <= 0) {
            return $this->rect($x, $y, $w, $h);
        }
        $k = 0.5522847498;
        [$tl, $tr, $br, $bl] = $r;
        $this->moveTo($x + $tl[0], $y);
        $this->lineTo($x + $w - $tr[0], $y);
        if ($tr[0] > 0 || $tr[1] > 0) {
            $this->curveTo($x + $w - $tr[0] + $tr[0] * $k, $y, $x + $w, $y + $tr[1] - $tr[1] * $k, $x + $w, $y + $tr[1]);
        }
        $this->lineTo($x + $w, $y + $h - $br[1]);
        if ($br[0] > 0 || $br[1] > 0) {
            $this->curveTo($x + $w, $y + $h - $br[1] + $br[1] * $k, $x + $w - $br[0] + $br[0] * $k, $y + $h, $x + $w - $br[0], $y + $h);
        }
        $this->lineTo($x + $bl[0], $y + $h);
        if ($bl[0] > 0 || $bl[1] > 0) {
            $this->curveTo($x + $bl[0] - $bl[0] * $k, $y + $h, $x, $y + $h - $bl[1] + $bl[1] * $k, $x, $y + $h - $bl[1]);
        }
        $this->lineTo($x, $y + $tl[1]);
        if ($tl[0] > 0 || $tl[1] > 0) {
            $this->curveTo($x, $y + $tl[1] - $tl[1] * $k, $x + $tl[0] - $tl[0] * $k, $y, $x + $tl[0], $y);
        }
        return $this->closePath();
    }

    public function ellipse(float $cx, float $cy, float $rx, float $ry): self
    {
        $k = 0.5522847498;
        $this->moveTo($cx + $rx, $cy);
        $this->curveTo($cx + $rx, $cy + $ry * $k, $cx + $rx * $k, $cy + $ry, $cx, $cy + $ry);
        $this->curveTo($cx - $rx * $k, $cy + $ry, $cx - $rx, $cy + $ry * $k, $cx - $rx, $cy);
        $this->curveTo($cx - $rx, $cy - $ry * $k, $cx - $rx * $k, $cy - $ry, $cx, $cy - $ry);
        $this->curveTo($cx + $rx * $k, $cy - $ry, $cx + $rx, $cy - $ry * $k, $cx + $rx, $cy);
        return $this->closePath();
    }

    public function circle(float $cx, float $cy, float $r): self
    {
        return $this->ellipse($cx, $cy, $r, $r);
    }

    /** @param list<array{float,float}> $points */
    public function polygon(array $points, bool $close = true): self
    {
        foreach (array_values($points) as $i => [$x, $y]) {
            $i === 0 ? $this->moveTo($x, $y) : $this->lineTo($x, $y);
        }
        return $close ? $this->closePath() : $this;
    }

    public function fill(bool $evenOdd = false): self
    {
        $this->ops .= ($evenOdd ? 'f*' : 'f') . "\n";
        return $this;
    }

    public function stroke(): self
    {
        $this->ops .= "S\n";
        return $this;
    }

    public function fillAndStroke(bool $evenOdd = false): self
    {
        $this->ops .= ($evenOdd ? 'B*' : 'B') . "\n";
        return $this;
    }

    /** Intersect the clipping region with the current path. */
    public function clip(bool $evenOdd = false): self
    {
        $this->ops .= ($evenOdd ? 'W*' : 'W') . " n\n";
        return $this;
    }

    public function endPath(): self
    {
        $this->ops .= "n\n";
        return $this;
    }

    // ------------------------------------------------------------------
    // Text
    // ------------------------------------------------------------------

    /**
     * Draw a single line of text with its baseline at $baseline.
     */
    public function text(
        float $x,
        float $baseline,
        string $text,
        FontFace $face,
        float $size,
        ?Color $color = null,
        float $letterSpacing = 0.0,
        float $horizontalScale = 100.0,
    ): self {
        if ($text === '') {
            return $this;
        }
        $name = $this->use($this->resources->font($face->font));
        $ops = "BT\n/{$name} " . self::n($size) . " Tf\n";
        if ($color !== null) {
            $ops .= $color->operator(false) . "\n";
        }
        $skew = $face->syntheticItalic ? 0.21 : 0;
        if ($face->syntheticBold) {
            $ops .= "2 Tr\n" . self::n($size * 0.03) . " w\n";
            if ($color !== null) {
                $ops .= $color->operator(true) . "\n";
            }
            $letterSpacing += $size * 0.02;
        }
        if ($letterSpacing != 0.0) {
            $ops .= self::n($letterSpacing) . " Tc\n";
        }
        if ($horizontalScale != 100.0) {
            $ops .= self::n($horizontalScale) . " Tz\n";
        }
        $ops .= '1 0 ' . self::n($skew) . ' 1 ' . self::n($x) . ' ' . self::n($this->y($baseline)) . " Tm\n";
        $encoded = $face->font->encode($text);
        $ops .= $encoded . ($encoded[0] === '[' ? " TJ\n" : " Tj\n");
        $this->setAlpha($this->groupAlpha * ($color?->alpha ?? 1.0), $this->groupAlpha * ($color?->alpha ?? 1.0));
        // Tr, Tc, Tz, line width and stroke colour belong to the graphics
        // state and outlive ET, so isolate them from following drawing.
        $isolate = $face->syntheticBold || $letterSpacing != 0.0 || $horizontalScale != 100.0;
        $this->ops .= $isolate ? "q\n" . $ops . "ET\nQ\n" : $ops . "ET\n";
        return $this;
    }

    // ------------------------------------------------------------------
    // Images & shadings
    // ------------------------------------------------------------------

    public function image(Image $image, float $x, float $y, float $w, float $h): self
    {
        $name = $this->use($this->resources->image($image));
        $this->setAlpha($this->groupAlpha, $this->strokeAlpha);
        $this->ops .= "q\n" . self::n($w) . ' 0 0 ' . self::n($h) . ' ' . self::n($x) . ' ' . self::n($this->y($y + $h)) . " cm\n/{$name} Do\nQ\n";
        return $this;
    }

    /**
     * Fill the rectangle (optionally clipped to an already defined path) with a gradient.
     * Call inside save()/restore() when combining with a custom clip.
     */
    public function gradient(Gradient $g, float $x, float $y, float $w, float $h, bool $clipRect = true): self
    {
        $this->save();
        if ($clipRect) {
            $this->rect($x, $y, $w, $h)->clip();
        }
        if ($g->type === 'linear') {
            // CSS gradient line: length chosen so corners get the end colours.
            $a = deg2rad($g->angle);
            $dx = sin($a);
            $dy = -cos($a); // in y-up space
            $len = abs($w * sin($a)) + abs($h * cos($a));
            $cx = $x + $w / 2;
            $cy = $this->y($y + $h / 2);
            $coords = [$cx - $dx * $len / 2, $cy - $dy * $len / 2, $cx + $dx * $len / 2, $cy + $dy * $len / 2];
        } else {
            $cx = $x + $w / 2;
            $cy = $this->y($y + $h / 2);
            $r = sqrt(($w / 2) ** 2 + ($h / 2) ** 2);
            $coords = [$cx, $cy, 0, $cx, $cy, $r];
        }
        $name = $this->use($this->resources->shading($g->shading(array_map('floatval', $coords))));
        $this->setAlpha($this->groupAlpha, $this->strokeAlpha);
        $this->ops .= "/{$name} sh\n";
        return $this->restore();
    }
}
