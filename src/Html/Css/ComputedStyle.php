<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html\Css;

use Callismart\PhpPdf\Color;
use Callismart\PhpPdf\Font\FontManager;

/**
 * The computed style of an element (or pseudo-element).
 *
 * Values are kept as strings (after var() substitution and inheritance) and
 * converted on demand: lengths into points, colours into Color objects.
 */
final class ComputedStyle
{
    public const INHERITED = [
        'color' => true, 'font-family' => true, 'font-size' => true, 'font-weight' => true, 'font-style' => true,
        'font-variant' => true, 'line-height' => true, 'text-align' => true, 'text-indent' => true,
        'text-transform' => true, 'letter-spacing' => true, 'word-spacing' => true, 'white-space' => true,
        'list-style-type' => true, 'list-style-position' => true, 'list-style-image' => true, 'visibility' => true,
        'direction' => true, 'border-collapse' => true, 'border-spacing' => true, 'orphans' => true,
        'widows' => true, 'word-break' => true, 'overflow-wrap' => true, 'hyphens' => true,
        'text-align-last' => true, 'quotes' => true, 'caption-side' => true, 'empty-cells' => true,
        'tab-size' => true, 'font-feature-settings' => true, 'text-shadow' => true,
    ];

    public const INITIAL = [
        'display' => 'inline', 'position' => 'static', 'float' => 'none', 'clear' => 'none',
        'color' => '#000', 'font-family' => 'serif', 'font-size' => '12pt', 'font-weight' => '400',
        'font-style' => 'normal', 'line-height' => 'normal', 'text-align' => 'start', 'text-indent' => '0',
        'text-transform' => 'none', 'letter-spacing' => 'normal', 'word-spacing' => 'normal', 'white-space' => 'normal',
        'list-style-type' => 'disc', 'list-style-position' => 'outside', 'list-style-image' => 'none',
        'visibility' => 'visible', 'direction' => 'ltr', 'vertical-align' => 'baseline',
        'width' => 'auto', 'height' => 'auto', 'min-width' => 'auto', 'min-height' => 'auto',
        'max-width' => 'none', 'max-height' => 'none', 'box-sizing' => 'content-box',
        'margin-top' => '0', 'margin-right' => '0', 'margin-bottom' => '0', 'margin-left' => '0',
        'padding-top' => '0', 'padding-right' => '0', 'padding-bottom' => '0', 'padding-left' => '0',
        'border-top-width' => 'medium', 'border-right-width' => 'medium', 'border-bottom-width' => 'medium', 'border-left-width' => 'medium',
        'border-top-style' => 'none', 'border-right-style' => 'none', 'border-bottom-style' => 'none', 'border-left-style' => 'none',
        'border-top-color' => 'currentcolor', 'border-right-color' => 'currentcolor', 'border-bottom-color' => 'currentcolor', 'border-left-color' => 'currentcolor',
        'border-top-left-radius' => '0', 'border-top-right-radius' => '0', 'border-bottom-right-radius' => '0', 'border-bottom-left-radius' => '0',
        'background-color' => 'transparent', 'background-image' => 'none', 'background-repeat' => 'repeat',
        'background-position' => '0% 0%', 'background-size' => 'auto',
        'opacity' => '1', 'overflow' => 'visible', 'z-index' => 'auto',
        'top' => 'auto', 'right' => 'auto', 'bottom' => 'auto', 'left' => 'auto',
        'text-decoration-line' => 'none', 'text-decoration-color' => 'currentcolor', 'text-decoration-style' => 'solid',
        'text-decoration-thickness' => 'auto',
        'flex-direction' => 'row', 'flex-wrap' => 'nowrap', 'flex-grow' => '0', 'flex-shrink' => '1', 'flex-basis' => 'auto',
        'justify-content' => 'normal', 'align-items' => 'normal', 'align-self' => 'auto', 'align-content' => 'normal',
        'justify-items' => 'normal', 'justify-self' => 'auto', 'order' => '0',
        'row-gap' => 'normal', 'column-gap' => 'normal',
        'grid-template-columns' => 'none', 'grid-template-rows' => 'none', 'grid-auto-rows' => 'auto',
        'grid-column-start' => 'auto', 'grid-column-end' => 'auto', 'grid-row-start' => 'auto', 'grid-row-end' => 'auto',
        'border-collapse' => 'separate', 'border-spacing' => '0', 'table-layout' => 'auto', 'caption-side' => 'top',
        'break-before' => 'auto', 'break-after' => 'auto', 'break-inside' => 'auto', 'orphans' => '2', 'widows' => '2',
        'content' => 'normal', 'word-break' => 'normal', 'overflow-wrap' => 'normal', 'hyphens' => 'manual',
        'box-shadow' => 'none', 'transform' => 'none', 'object-fit' => 'fill', 'aspect-ratio' => 'auto',
        'column-count' => 'auto', 'column-width' => 'auto', 'text-shadow' => 'none', 'tab-size' => '8',
    ];

    /** @var array<string,true> */
    public array $decorations = [];
    public ?Color $decorationColor = null;
    public string $decorationStyle = 'solid';

    /**
     * @param array<string,string> $props
     * @param array<string,string> $custom custom properties (--*)
     */
    public function __construct(
        public array $props,
        public readonly float $fontSize,
        public readonly float $rootFontSize,
        public readonly array $custom = [],
        public readonly ?ComputedStyle $parent = null,
    ) {
    }

    public function get(string $prop): string
    {
        return $this->props[$prop] ?? self::INITIAL[$prop] ?? '';
    }

    public function is(string $prop, string ...$values): bool
    {
        return in_array(strtolower($this->get($prop)), $values, true);
    }

    /** Resolve a length property in points; null when auto/none. */
    public function length(string $prop, ?float $percentBase = null): ?float
    {
        return Value::toPoints($this->get($prop), $this->fontSize, $this->rootFontSize, $percentBase);
    }

    public function lengthOr(string $prop, ?float $percentBase, float $default): float
    {
        return $this->length($prop, $percentBase) ?? $default;
    }

    /** Resolve an arbitrary value string as a length. */
    public function toPoints(string $value, ?float $percentBase = null): ?float
    {
        return Value::toPoints($value, $this->fontSize, $this->rootFontSize, $percentBase);
    }

    public function color(string $prop = 'color'): ?Color
    {
        $v = trim($this->get($prop));
        if (strtolower($v) === 'currentcolor') {
            return $prop === 'color' ? Color::black() : $this->color('color');
        }
        return Color::parse($v);
    }

    public function display(): string
    {
        return strtolower($this->get('display'));
    }

    public function fontWeight(): int
    {
        $w = strtolower($this->get('font-weight'));
        $parent = $this->parent?->fontWeight() ?? 400;
        return match ($w) {
            'bolder' => $parent < 400 ? 400 : ($parent < 600 ? 700 : 900),
            'lighter' => $parent < 600 ? 100 : ($parent < 800 ? 400 : 700),
            default => FontManager::weight($w),
        };
    }

    public function fontStyle(): string
    {
        return in_array(strtolower($this->get('font-style')), ['italic', 'oblique'], true) ? 'italic' : 'normal';
    }

    /** @return list<string> */
    public function fontFamilies(): array
    {
        return FontManager::parseFamilyList($this->get('font-family'));
    }

    /** Used line height in points. */
    public function lineHeight(): float
    {
        $v = strtolower(trim($this->get('line-height')));
        if ($v === 'normal') {
            return $this->fontSize * 1.2;
        }
        if (is_numeric($v)) {
            return (float) $v * $this->fontSize;
        }
        return Value::toPoints($v, $this->fontSize, $this->rootFontSize, $this->fontSize) ?? $this->fontSize * 1.2;
    }

    public function isLineHeightNormal(): bool
    {
        return strtolower(trim($this->get('line-height'))) === 'normal';
    }

    public function letterSpacing(): float
    {
        return $this->length('letter-spacing') ?? 0.0;
    }

    public function wordSpacing(): float
    {
        return $this->length('word-spacing') ?? 0.0;
    }

    /** Border width of a side in points (0 if the style is none/hidden). */
    public function borderWidth(string $side): float
    {
        if ($this->is("border-{$side}-style", 'none', 'hidden')) {
            return 0.0;
        }
        return max(0.0, $this->length("border-{$side}-width") ?? 0.0);
    }

    public function borderStyle(string $side): string
    {
        return strtolower($this->get("border-{$side}-style"));
    }

    public function borderColor(string $side): Color
    {
        return $this->color("border-{$side}-color") ?? $this->color() ?? Color::black();
    }

    /** @return array{float,float} horizontal and vertical radius */
    public function radius(string $corner, float $width, float $height): array
    {
        $p = CssParser::splitWhitespace($this->get("border-{$corner}-radius"));
        $rx = $this->toPoints($p[0] ?? '0', $width) ?? 0.0;
        $ry = $this->toPoints($p[1] ?? ($p[0] ?? '0'), $height) ?? $rx;
        return [max(0, $rx), max(0, $ry)];
    }

    /** @return list<array{float,float}> tl, tr, br, bl */
    public function radii(float $width, float $height): array
    {
        return [
            $this->radius('top-left', $width, $height),
            $this->radius('top-right', $width, $height),
            $this->radius('bottom-right', $width, $height),
            $this->radius('bottom-left', $width, $height),
        ];
    }

    public function hasRadius(): bool
    {
        foreach (['top-left', 'top-right', 'bottom-right', 'bottom-left'] as $c) {
            $v = trim($this->get("border-{$c}-radius"));
            if ($v !== '0' && $v !== '' && $v !== '0px') {
                return true;
            }
        }
        return false;
    }

    public function opacity(): float
    {
        $v = trim($this->get('opacity'));
        $f = str_ends_with($v, '%') ? (float) $v / 100 : (float) $v;
        return max(0.0, min(1.0, $f));
    }

    public function gap(string $prop, float $percentBase = 0): float
    {
        $v = $this->get($prop);
        return $v === 'normal' ? 0.0 : ($this->toPoints($v, $percentBase) ?? 0.0);
    }
}
