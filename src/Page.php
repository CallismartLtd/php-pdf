<?php

declare(strict_types=1);

namespace Callismart\PhpPdf;

use Callismart\PhpPdf\Font\FontFace;
use Callismart\PhpPdf\Graphics\Canvas;
use Callismart\PhpPdf\Graphics\Gradient;
use Callismart\PhpPdf\Graphics\TextWrapper;
use Callismart\PhpPdf\Image\Image;

/**
 * A page with a fluent drawing API.
 *
 * Coordinates and lengths use the document unit (see Document::setUnit())
 * with the origin at the top-left corner. Font sizes are always in points.
 */
final class Page
{
    private Canvas $canvas;
    private Canvas $mainCanvas;
    /** @var list<array<string,mixed>> */
    private array $annotations = [];

    private string $fontFamily;
    private int $fontWeight = 400;
    private string $fontStyle = 'normal';
    private float $fontSize = 12;
    private Color $textColor;
    private Color $fillColor;
    private Color $strokeColor;
    private float $lineHeight = 1.25;
    private float $letterSpacing = 0;
    private float $cursorY;

    /** @param array{float,float,float,float} $margins top, right, bottom, left in points */
    public function __construct(
        private readonly Document $document,
        private readonly PageSize $size,
        private array $margins,
        private readonly int $index,
    ) {
        $this->mainCanvas = new Canvas($document->resources(), $size->height);
        $this->canvas = $this->mainCanvas;
        $this->fontFamily = $document->fonts()->defaultFamily();
        $this->textColor = Color::black();
        $this->fillColor = Color::gray(0.9);
        $this->strokeColor = Color::black();
        $this->cursorY = $margins[0];
    }

    // ------------------------------------------------------------------
    // Accessors
    // ------------------------------------------------------------------

    public function document(): Document
    {
        return $this->document;
    }

    /** Return to the document for further chaining. */
    public function end(): Document
    {
        return $this->document;
    }

    /** 1-based page number. */
    public function number(): int
    {
        return $this->index + 1;
    }

    public function index(): int
    {
        return $this->index;
    }

    public function size(): PageSize
    {
        return $this->size;
    }

    public function width(): float
    {
        return $this->fromPt($this->size->width);
    }

    public function height(): float
    {
        return $this->fromPt($this->size->height);
    }

    /** @return array{top:float,right:float,bottom:float,left:float} in document units */
    public function margins(): array
    {
        [$t, $r, $b, $l] = $this->margins;
        return ['top' => $this->fromPt($t), 'right' => $this->fromPt($r), 'bottom' => $this->fromPt($b), 'left' => $this->fromPt($l)];
    }

    /** @return array{float,float,float,float} margins in points */
    public function marginsPt(): array
    {
        return $this->margins;
    }

    /** Width available between the left and right margins. */
    public function contentWidth(): float
    {
        return $this->fromPt($this->size->width - $this->margins[1] - $this->margins[3]);
    }

    /** Vertical position below the last flowing text block (document units). */
    public function cursor(): float
    {
        return $this->fromPt($this->cursorY);
    }

    public function setCursor(float $y): self
    {
        $this->cursorY = $this->pt($y);
        return $this;
    }

    /** Raw canvas for advanced drawing (points, top-left origin). */
    public function canvas(): Canvas
    {
        return $this->canvas;
    }

    /** @internal */
    public function mainCanvas(): Canvas
    {
        return $this->mainCanvas;
    }

    /** @internal Temporarily draw onto another canvas (headers, footers, overlays). */
    public function drawOn(Canvas $canvas, \Closure $fn): void
    {
        $prev = $this->canvas;
        $this->canvas = $canvas;
        try {
            $fn($this);
        } finally {
            $this->canvas = $prev;
        }
    }

    /** @return list<array<string,mixed>> */
    public function annotations(): array
    {
        return $this->annotations;
    }

    private function pt(float $v): float
    {
        return $this->document->unit()->toPoints($v);
    }

    private function fromPt(float $v): float
    {
        return $this->document->unit()->fromPoints($v);
    }

    // ------------------------------------------------------------------
    // State
    // ------------------------------------------------------------------

    /**
     * Select a font.
     *
     * @param string $style any of "bold", "italic", "bold italic", or a numeric weight like "600"
     * @param float|null $size size in points
     */
    public function font(string $family, ?float $size = null, string $style = ''): self
    {
        $this->fontFamily = $family;
        $this->fontWeight = 400;
        $this->fontStyle = 'normal';
        foreach (preg_split('/\s+/', strtolower(trim($style))) ?: [] as $token) {
            if ($token === 'italic' || $token === 'oblique') {
                $this->fontStyle = 'italic';
            } elseif ($token !== '' && $token !== 'normal' && $token !== 'regular') {
                $this->fontWeight = Font\FontManager::weight($token);
            }
        }
        if ($size !== null) {
            $this->fontSize = $size;
        }
        return $this;
    }

    public function fontSize(float $points): self
    {
        $this->fontSize = $points;
        return $this;
    }

    public function bold(bool $bold = true): self
    {
        $this->fontWeight = $bold ? 700 : 400;
        return $this;
    }

    public function italic(bool $italic = true): self
    {
        $this->fontStyle = $italic ? 'italic' : 'normal';
        return $this;
    }

    public function textColor(Color|string|array $color): self
    {
        $this->textColor = Color::of($color);
        return $this;
    }

    public function fillColor(Color|string|array $color): self
    {
        $this->fillColor = Color::of($color);
        return $this;
    }

    public function strokeColor(Color|string|array $color): self
    {
        $this->strokeColor = Color::of($color);
        return $this;
    }

    /** Line width in document units. */
    public function lineWidth(float $width): self
    {
        $this->canvas->lineWidth($this->pt($width));
        return $this;
    }

    /** @param list<float> $pattern dash pattern in document units; [] for solid */
    public function dash(array $pattern = [], float $phase = 0): self
    {
        $this->canvas->dash(array_map($this->pt(...), $pattern), $this->pt($phase));
        return $this;
    }

    public function lineHeight(float $factor): self
    {
        $this->lineHeight = $factor;
        return $this;
    }

    /** Extra space between characters, in points. */
    public function letterSpacing(float $points): self
    {
        $this->letterSpacing = $points;
        return $this;
    }

    public function face(): FontFace
    {
        return $this->document->fonts()->resolve($this->fontFamily, $this->fontWeight, $this->fontStyle);
    }

    /** Width of a string with the current font, in document units. */
    public function textWidth(string $text): float
    {
        return $this->fromPt($this->face()->width($text, $this->fontSize, $this->letterSpacing));
    }

    // ------------------------------------------------------------------
    // Text
    // ------------------------------------------------------------------

    /**
     * Draw a single line of text. $y is the top of the line box.
     *
     * @param 'left'|'center'|'right' $align alignment relative to $x
     */
    public function text(float $x, float $y, string $text, string $align = 'left'): self
    {
        $face = $this->face();
        $size = $this->fontSize;
        $w = $face->width($text, $size, $this->letterSpacing);
        $xPt = $this->pt($x);
        $xPt -= match ($align) { 'center' => $w / 2, 'right' => $w, default => 0 };
        $baseline = $this->pt($y) + $this->baselineOffset($face, $size);
        $this->drawRun($xPt, $baseline, $text, $face, $size);
        return $this;
    }

    private function baselineOffset(FontFace $face, float $size): float
    {
        $asc = $face->font->ascent() * $size / 1000;
        $desc = -$face->font->descent() * $size / 1000;
        $lh = $size * $this->lineHeight;
        return ($lh - ($asc + $desc)) / 2 + $asc;
    }

    private function drawRun(float $x, float $baseline, string $text, FontFace $face, float $size): void
    {
        // Character-level fallback to other fonts when glyphs are missing.
        $fallbacks = $this->document->fonts()->fallbackFaces($this->fontWeight, $this->fontStyle);
        if (!$fallbacks) {
            $this->canvas->text($x, $baseline, $text, $face, $size, $this->textColor, $this->letterSpacing);
            return;
        }
        foreach (self::splitByFont($text, $face, $fallbacks) as [$run, $runFace]) {
            $this->canvas->text($x, $baseline, $run, $runFace, $size, $this->textColor, $this->letterSpacing);
            $x += $runFace->width($run, $size, $this->letterSpacing);
        }
    }

    /**
     * @param list<FontFace> $fallbacks
     * @return list<array{string,FontFace}>
     */
    public static function splitByFont(string $text, FontFace $face, array $fallbacks): array
    {
        $runs = [];
        $cur = '';
        $curFace = $face;
        foreach (mb_str_split($text) as $ch) {
            $cp = mb_ord($ch);
            $use = $face;
            if (!$face->font->hasGlyph($cp) && $cp > 32) {
                foreach ($fallbacks as $fb) {
                    if ($fb->font->hasGlyph($cp)) {
                        $use = $fb;
                        break;
                    }
                }
            }
            if ($use !== $curFace && $cur !== '') {
                $runs[] = [$cur, $curFace];
                $cur = '';
            }
            $curFace = $use;
            $cur .= $ch;
        }
        if ($cur !== '') {
            $runs[] = [$cur, $curFace];
        }
        return $runs;
    }

    /**
     * Draw word-wrapped text inside a column. Updates the cursor to the
     * bottom of the block.
     *
     * @param float|null $y top of the block; defaults to the current cursor
     * @param 'left'|'center'|'right'|'justify' $align
     */
    public function textBox(float $x, ?float $y, float $width, string $text, string $align = 'left'): self
    {
        $face = $this->face();
        $size = $this->fontSize;
        $wPt = $this->pt($width);
        $xPt = $this->pt($x);
        $top = $y === null ? $this->cursorY : $this->pt($y);
        $lh = $size * $this->lineHeight;
        $lines = TextWrapper::wrap($text, $face, $size, $wPt, $this->letterSpacing);
        $offset = $this->baselineOffset($face, $size);
        $count = count($lines);
        foreach ($lines as $i => $line) {
            $baseline = $top + $i * $lh + $offset;
            $lw = $face->width($line, $size, $this->letterSpacing);
            if ($align === 'justify' && $i < $count - 1 && str_contains($line, ' ')) {
                $words = explode(' ', $line);
                $wordsW = array_sum(array_map(fn ($w) => $face->width($w, $size, $this->letterSpacing), $words));
                $gap = ($wPt - $wordsW) / (count($words) - 1);
                $cx = $xPt;
                foreach ($words as $word) {
                    $this->drawRun($cx, $baseline, $word, $face, $size);
                    $cx += $face->width($word, $size, $this->letterSpacing) + $gap;
                }
                continue;
            }
            $dx = match ($align) { 'center' => ($wPt - $lw) / 2, 'right' => $wPt - $lw, default => 0 };
            $this->drawRun($xPt + $dx, $baseline, $line, $face, $size);
        }
        $this->cursorY = $top + $count * $lh;
        return $this;
    }

    /**
     * Flowing paragraph between the page margins starting at the cursor.
     */
    public function paragraph(string $text, string $align = 'left', float $spaceAfter = 0): self
    {
        $this->textBox($this->fromPt($this->margins[3]), null, $this->contentWidth(), $text, $align);
        $this->cursorY += $this->pt($spaceAfter);
        return $this;
    }

    // ------------------------------------------------------------------
    // Shapes
    // ------------------------------------------------------------------

    private function paint(string $style): void
    {
        $style = strtoupper($style);
        $fill = str_contains($style, 'F');
        $stroke = str_contains($style, 'S') || str_contains($style, 'D');
        if ($fill) {
            $this->canvas->fillColor($this->fillColor);
        }
        if ($stroke) {
            $this->canvas->strokeColor($this->strokeColor);
        }
        match (true) {
            $fill && $stroke => $this->canvas->fillAndStroke(),
            $fill => $this->canvas->fill(),
            default => $this->canvas->stroke(),
        };
    }

    public function line(float $x1, float $y1, float $x2, float $y2): self
    {
        $this->canvas->save();
        $this->canvas->strokeColor($this->strokeColor);
        $this->canvas->moveTo($this->pt($x1), $this->pt($y1))->lineTo($this->pt($x2), $this->pt($y2))->stroke();
        $this->canvas->restore();
        return $this;
    }

    /**
     * @param string $style "S" stroke, "F" fill, "FS" both
     * @param float|list<float> $radius corner radius or [tl, tr, br, bl]
     */
    public function rect(float $x, float $y, float $w, float $h, string $style = 'S', float|array $radius = 0): self
    {
        $this->canvas->save();
        $r = is_array($radius) ? array_map($this->pt(...), $radius) : $this->pt($radius);
        if ($r === 0.0 || $r === [0.0, 0.0, 0.0, 0.0]) {
            $this->canvas->rect($this->pt($x), $this->pt($y), $this->pt($w), $this->pt($h));
        } else {
            $this->canvas->roundedRect($this->pt($x), $this->pt($y), $this->pt($w), $this->pt($h), $r);
        }
        $this->paint($style);
        $this->canvas->restore();
        return $this;
    }

    public function circle(float $cx, float $cy, float $r, string $style = 'S'): self
    {
        return $this->ellipse($cx, $cy, $r, $r, $style);
    }

    public function ellipse(float $cx, float $cy, float $rx, float $ry, string $style = 'S'): self
    {
        $this->canvas->save();
        $this->canvas->ellipse($this->pt($cx), $this->pt($cy), $this->pt($rx), $this->pt($ry));
        $this->paint($style);
        $this->canvas->restore();
        return $this;
    }

    /** @param list<array{float,float}> $points */
    public function polygon(array $points, string $style = 'S', bool $close = true): self
    {
        $this->canvas->save();
        $this->canvas->polygon(array_map(fn ($p) => [$this->pt($p[0]), $this->pt($p[1])], $points), $close);
        $this->paint($style);
        $this->canvas->restore();
        return $this;
    }

    /**
     * Fill a rectangle with a gradient.
     *
     * @param Gradient|list<Color|string> $gradient gradient or colours for a linear gradient
     * @param float $angle CSS angle (180 = top to bottom) when colours are given
     */
    public function gradient(float $x, float $y, float $w, float $h, Gradient|array $gradient, float $angle = 180, float|array $radius = 0): self
    {
        $g = $gradient instanceof Gradient ? $gradient : Gradient::linear($gradient, $angle);
        $c = $this->canvas;
        $c->save();
        $r = is_array($radius) ? array_map($this->pt(...), $radius) : $this->pt($radius);
        $c->roundedRect($this->pt($x), $this->pt($y), $this->pt($w), $this->pt($h), $r)->clip();
        $c->gradient($g, $this->pt($x), $this->pt($y), $this->pt($w), $this->pt($h), false);
        $c->restore();
        return $this;
    }

    // ------------------------------------------------------------------
    // Images
    // ------------------------------------------------------------------

    /**
     * Place an image. Give width and/or height; the missing one keeps the
     * aspect ratio. With both and $fit = true, the image is scaled to fit
     * inside the box and centred.
     */
    public function image(string|Image $source, float $x, float $y, ?float $width = null, ?float $height = null, bool $fit = false): self
    {
        $img = $source instanceof Image ? $source : $this->document->loadImage($source);
        $ratio = $img->height / max(1, $img->width);
        $xPt = $this->pt($x);
        $yPt = $this->pt($y);
        if ($width === null && $height === null) {
            $w = $img->width * 0.75; // 96 dpi
            $h = $img->height * 0.75;
        } elseif ($height === null) {
            $w = $this->pt((float) $width);
            $h = $w * $ratio;
        } elseif ($width === null) {
            $h = $this->pt($height);
            $w = $h / $ratio;
        } else {
            $w = $this->pt($width);
            $h = $this->pt($height);
            if ($fit) {
                $scale = min($w / max(1, $img->width), $h / max(1, $img->height));
                $nw = $img->width * $scale;
                $nh = $img->height * $scale;
                $xPt += ($w - $nw) / 2;
                $yPt += ($h - $nh) / 2;
                [$w, $h] = [$nw, $nh];
            }
        }
        $this->canvas->image($img, $xPt, $yPt, $w, $h);
        return $this;
    }

    // ------------------------------------------------------------------
    // Links, transforms, HTML
    // ------------------------------------------------------------------

    /** Clickable area opening an external URL. */
    public function link(float $x, float $y, float $w, float $h, string $url): self
    {
        return $this->addLinkPt($this->pt($x), $this->pt($y), $this->pt($w), $this->pt($h), $url);
    }

    /** Clickable area jumping to another page (1-based) of this document. */
    public function linkToPage(float $x, float $y, float $w, float $h, int $page, float $top = 0): self
    {
        $this->annotations[] = ['rect' => [$this->pt($x), $this->pt($y), $this->pt($w), $this->pt($h)], 'page' => $page - 1, 'top' => $this->pt($top)];
        return $this;
    }

    /** @internal link in points; "#name" targets a named destination */
    public function addLinkPt(float $x, float $y, float $w, float $h, string $target): self
    {
        $this->annotations[] = str_starts_with($target, '#')
            ? ['rect' => [$x, $y, $w, $h], 'name' => substr($target, 1)]
            : ['rect' => [$x, $y, $w, $h], 'uri' => $target];
        return $this;
    }

    /**
     * Draw rotated content: the callback receives this page with a rotated
     * coordinate system (counter-clockwise degrees around (cx, cy)).
     *
     * @param \Closure(Page): mixed $draw
     */
    public function rotated(float $degrees, float $cx, float $cy, \Closure $draw): self
    {
        $this->canvas->save();
        $this->canvas->rotate($degrees, $this->pt($cx), $this->pt($cy));
        $draw($this);
        $this->canvas->restore();
        return $this;
    }

    /**
     * Draw with reduced opacity.
     *
     * @param \Closure(Page): mixed $draw
     */
    public function withOpacity(float $opacity, \Closure $draw): self
    {
        $this->canvas->save();
        $this->canvas->opacity($opacity);
        $draw($this);
        $this->canvas->restore();
        return $this;
    }

    /**
     * Render an HTML fragment into a box on this page. Content that does
     * not fit is clipped; use Document::html() for content that flows
     * across pages.
     */
    public function html(string $html, ?float $x = null, ?float $y = null, ?float $width = null, ?Html\HtmlOptions $options = null): self
    {
        $xPt = $x === null ? $this->margins[3] : $this->pt($x);
        $yPt = $y === null ? $this->cursorY : $this->pt($y);
        $wPt = $width === null ? $this->size->width - $this->margins[1] - $xPt : $this->pt($width);
        $renderer = new Html\HtmlRenderer($this->document, $options ?? new Html\HtmlOptions());
        $height = $renderer->renderInto($this, $html, $xPt, $yPt, $wPt);
        $this->cursorY = $yPt + $height;
        return $this;
    }

    /** Add a bookmark pointing at this page. */
    public function bookmark(string $title, float $y = 0, int $level = 0): self
    {
        $this->document->addBookmark($title, $this->index, $this->pt($y), $level);
        return $this;
    }
}
