<?php

declare(strict_types=1);

namespace Callismart\PhpPdf;

use Callismart\PhpPdf\Exception\PdfException;

/**
 * An immutable colour in the RGB, CMYK or gray colour space with alpha.
 *
 * Accepts every CSS Color Level 4 notation that maps to sRGB:
 * hex (#rgb, #rgba, #rrggbb, #rrggbbaa), rgb()/rgba(), hsl()/hsla(), hwb(),
 * the 148 named colours and "transparent". In addition the print oriented
 * notations cmyk(c, m, y, k) / device-cmyk() and gray(g) are recognised.
 */
final class Color
{
    public const RGB = 'rgb';
    public const CMYK = 'cmyk';
    public const GRAY = 'gray';

    private const NAMED = [
        'aliceblue' => 'f0f8ff',
        'antiquewhite' => 'faebd7',
        'aqua' => '00ffff',
        'aquamarine' => '7fffd4',
        'azure' => 'f0ffff',
        'beige' => 'f5f5dc',
        'bisque' => 'ffe4c4',
        'black' => '000000',
        'blanchedalmond' => 'ffebcd',
        'blue' => '0000ff',
        'blueviolet' => '8a2be2',
        'brown' => 'a52a2a',
        'burlywood' => 'deb887',
        'cadetblue' => '5f9ea0',
        'chartreuse' => '7fff00',
        'chocolate' => 'd2691e',
        'coral' => 'ff7f50',
        'cornflowerblue' => '6495ed',
        'cornsilk' => 'fff8dc',
        'crimson' => 'dc143c',
        'cyan' => '00ffff',
        'darkblue' => '00008b',
        'darkcyan' => '008b8b',
        'darkgoldenrod' => 'b8860b',
        'darkgray' => 'a9a9a9',
        'darkgreen' => '006400',
        'darkgrey' => 'a9a9a9',
        'darkkhaki' => 'bdb76b',
        'darkmagenta' => '8b008b',
        'darkolivegreen' => '556b2f',
        'darkorange' => 'ff8c00',
        'darkorchid' => '9932cc',
        'darkred' => '8b0000',
        'darksalmon' => 'e9967a',
        'darkseagreen' => '8fbc8f',
        'darkslateblue' => '483d8b',
        'darkslategray' => '2f4f4f',
        'darkslategrey' => '2f4f4f',
        'darkturquoise' => '00ced1',
        'darkviolet' => '9400d3',
        'deeppink' => 'ff1493',
        'deepskyblue' => '00bfff',
        'dimgray' => '696969',
        'dimgrey' => '696969',
        'dodgerblue' => '1e90ff',
        'firebrick' => 'b22222',
        'floralwhite' => 'fffaf0',
        'forestgreen' => '228b22',
        'fuchsia' => 'ff00ff',
        'gainsboro' => 'dcdcdc',
        'ghostwhite' => 'f8f8ff',
        'gold' => 'ffd700',
        'goldenrod' => 'daa520',
        'gray' => '808080',
        'green' => '008000',
        'greenyellow' => 'adff2f',
        'grey' => '808080',
        'honeydew' => 'f0fff0',
        'hotpink' => 'ff69b4',
        'indianred' => 'cd5c5c',
        'indigo' => '4b0082',
        'ivory' => 'fffff0',
        'khaki' => 'f0e68c',
        'lavender' => 'e6e6fa',
        'lavenderblush' => 'fff0f5',
        'lawngreen' => '7cfc00',
        'lemonchiffon' => 'fffacd',
        'lightblue' => 'add8e6',
        'lightcoral' => 'f08080',
        'lightcyan' => 'e0ffff',
        'lightgoldenrodyellow' => 'fafad2',
        'lightgray' => 'd3d3d3',
        'lightgreen' => '90ee90',
        'lightgrey' => 'd3d3d3',
        'lightpink' => 'ffb6c1',
        'lightsalmon' => 'ffa07a',
        'lightseagreen' => '20b2aa',
        'lightskyblue' => '87cefa',
        'lightslategray' => '778899',
        'lightslategrey' => '778899',
        'lightsteelblue' => 'b0c4de',
        'lightyellow' => 'ffffe0',
        'lime' => '00ff00',
        'limegreen' => '32cd32',
        'linen' => 'faf0e6',
        'magenta' => 'ff00ff',
        'maroon' => '800000',
        'mediumaquamarine' => '66cdaa',
        'mediumblue' => '0000cd',
        'mediumorchid' => 'ba55d3',
        'mediumpurple' => '9370db',
        'mediumseagreen' => '3cb371',
        'mediumslateblue' => '7b68ee',
        'mediumspringgreen' => '00fa9a',
        'mediumturquoise' => '48d1cc',
        'mediumvioletred' => 'c71585',
        'midnightblue' => '191970',
        'mintcream' => 'f5fffa',
        'mistyrose' => 'ffe4e1',
        'moccasin' => 'ffe4b5',
        'navajowhite' => 'ffdead',
        'navy' => '000080',
        'oldlace' => 'fdf5e6',
        'olive' => '808000',
        'olivedrab' => '6b8e23',
        'orange' => 'ffa500',
        'orangered' => 'ff4500',
        'orchid' => 'da70d6',
        'palegoldenrod' => 'eee8aa',
        'palegreen' => '98fb98',
        'paleturquoise' => 'afeeee',
        'palevioletred' => 'db7093',
        'papayawhip' => 'ffefd5',
        'peachpuff' => 'ffdab9',
        'peru' => 'cd853f',
        'pink' => 'ffc0cb',
        'plum' => 'dda0dd',
        'powderblue' => 'b0e0e6',
        'purple' => '800080',
        'rebeccapurple' => '663399',
        'red' => 'ff0000',
        'rosybrown' => 'bc8f8f',
        'royalblue' => '4169e1',
        'saddlebrown' => '8b4513',
        'salmon' => 'fa8072',
        'sandybrown' => 'f4a460',
        'seagreen' => '2e8b57',
        'seashell' => 'fff5ee',
        'sienna' => 'a0522d',
        'silver' => 'c0c0c0',
        'skyblue' => '87ceeb',
        'slateblue' => '6a5acd',
        'slategray' => '708090',
        'slategrey' => '708090',
        'snow' => 'fffafa',
        'springgreen' => '00ff7f',
        'steelblue' => '4682b4',
        'tan' => 'd2b48c',
        'teal' => '008080',
        'thistle' => 'd8bfd8',
        'tomato' => 'ff6347',
        'turquoise' => '40e0d0',
        'violet' => 'ee82ee',
        'wheat' => 'f5deb3',
        'white' => 'ffffff',
        'whitesmoke' => 'f5f5f5',
        'yellow' => 'ffff00',
        'yellowgreen' => '9acd32',
    ];

    /** @param list<float> $components values in the 0..1 range */
    private function __construct(
        public readonly string $space,
        public readonly array $components,
        public readonly float $alpha = 1.0,
    ) {
    }

    public static function rgb(float $r, float $g, float $b, float $alpha = 1.0): self
    {
        return new self(self::RGB, [self::clamp($r / 255), self::clamp($g / 255), self::clamp($b / 255)], self::clamp($alpha));
    }

    /** CMYK with components given in percent (0-100). */
    public static function cmyk(float $c, float $m, float $y, float $k, float $alpha = 1.0): self
    {
        return new self(self::CMYK, array_map(fn ($v) => self::clamp($v / 100), [$c, $m, $y, $k]), self::clamp($alpha));
    }

    /** Gray level 0 (black) to 1 (white). */
    public static function gray(float $level, float $alpha = 1.0): self
    {
        return new self(self::GRAY, [self::clamp($level)], self::clamp($alpha));
    }

    public static function black(): self
    {
        return new self(self::RGB, [0.0, 0.0, 0.0]);
    }

    public static function transparent(): self
    {
        return new self(self::RGB, [0.0, 0.0, 0.0], 0.0);
    }

    /** Coerce a Color, CSS string or [r,g,b] array into a Color. */
    public static function of(self|string|array $value): self
    {
        if ($value instanceof self) {
            return $value;
        }
        if (is_array($value)) {
            $v = array_values($value);
            return match (count($v)) {
                1 => self::gray($v[0] / 255),
                3 => self::rgb(...$v),
                4 => self::cmyk(...$v),
                default => throw new PdfException('Color arrays need 1, 3 or 4 components'),
            };
        }
        return self::parse($value) ?? throw new PdfException("Invalid colour '{$value}'");
    }

    /** Parse a CSS colour string. Returns null if not a colour. */
    public static function parse(string $css): ?self
    {
        $s = strtolower(trim($css));
        if ($s === '') {
            return null;
        }
        if ($s === 'transparent') {
            return self::transparent();
        }
        if (isset(self::NAMED[$s])) {
            $s = '#' . self::NAMED[$s];
        }
        if ($s[0] === '#') {
            return self::parseHex(substr($s, 1));
        }
        if (!preg_match('/^([a-z-]+)\(\s*(.*?)\s*\)$/s', $s, $m)) {
            return null;
        }
        [$fn, $args] = [$m[1], $m[2]];
        $alpha = 1.0;
        if (str_contains($args, '/')) {
            [$args, $a] = array_map('trim', explode('/', $args, 2));
            $alpha = self::alphaValue($a);
        }
        $parts = preg_split('/\s*,\s*|\s+/', trim($args)) ?: [];
        try {
            switch ($fn) {
                case 'rgb':
                case 'rgba':
                    if (count($parts) === 4) {
                        $alpha = self::alphaValue(array_pop($parts));
                    }
                    if (count($parts) !== 3) {
                        return null;
                    }
                    $c = array_map(fn ($p) => str_ends_with($p, '%') ? (float) $p * 2.55 : (float) $p, $parts);
                    return self::rgb($c[0], $c[1], $c[2], $alpha);
                case 'hsl':
                case 'hsla':
                case 'hwb':
                    if (count($parts) === 4) {
                        $alpha = self::alphaValue(array_pop($parts));
                    }
                    if (count($parts) !== 3) {
                        return null;
                    }
                    $h = self::hue($parts[0]);
                    $a = self::clamp((float) $parts[1] / 100);
                    $b = self::clamp((float) $parts[2] / 100);
                    [$r, $g, $bl] = $fn === 'hwb' ? self::hwbToRgb($h, $a, $b) : self::hslToRgb($h, $a, $b);
                    return new self(self::RGB, [$r, $g, $bl], $alpha);
                case 'cmyk':
                case 'device-cmyk':
                    if (count($parts) === 5) {
                        $alpha = self::alphaValue(array_pop($parts));
                    }
                    if (count($parts) !== 4) {
                        return null;
                    }
                    $c = array_map(fn ($p) => str_ends_with($p, '%') || (float) $p > 1 ? (float) $p : (float) $p * 100, $parts);
                    return self::cmyk($c[0], $c[1], $c[2], $c[3], $alpha);
                case 'gray':
                case 'grey':
                    $g = str_ends_with($parts[0], '%') ? (float) $parts[0] / 100 : (float) $parts[0] / 255;
                    return self::gray($g, $alpha);
            }
        } catch (\Throwable) {
            return null;
        }
        return null;
    }

    private static function parseHex(string $h): ?self
    {
        if (!ctype_xdigit($h)) {
            return null;
        }
        if (strlen($h) === 3 || strlen($h) === 4) {
            $h = implode('', array_map(fn ($c) => $c . $c, str_split($h)));
        }
        if (strlen($h) !== 6 && strlen($h) !== 8) {
            return null;
        }
        $a = strlen($h) === 8 ? hexdec(substr($h, 6, 2)) / 255 : 1.0;
        return self::rgb(hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2)), $a);
    }

    private static function alphaValue(string $a): float
    {
        return self::clamp(str_ends_with($a, '%') ? (float) $a / 100 : (float) $a);
    }

    private static function hue(string $h): float
    {
        $v = (float) $h;
        if (str_ends_with($h, 'rad')) {
            $v = rad2deg($v);
        } elseif (str_ends_with($h, 'turn')) {
            $v *= 360;
        } elseif (str_ends_with($h, 'grad')) {
            $v *= 0.9;
        }
        $v = fmod($v, 360);
        return $v < 0 ? $v + 360 : $v;
    }

    /** @return array{float,float,float} */
    private static function hslToRgb(float $h, float $s, float $l): array
    {
        $f = function (int $n) use ($h, $s, $l): float {
            $k = fmod($n + $h / 30, 12);
            $a = $s * min($l, 1 - $l);
            return $l - $a * max(-1, min($k - 3, 9 - $k, 1));
        };
        return [$f(0), $f(8), $f(4)];
    }

    /** @return array{float,float,float} */
    private static function hwbToRgb(float $h, float $w, float $b): array
    {
        if ($w + $b >= 1) {
            $g = $w / ($w + $b);
            return [$g, $g, $g];
        }
        $rgb = self::hslToRgb($h, 1, 0.5);
        return array_map(fn ($c) => $c * (1 - $w - $b) + $w, $rgb);
    }

    private static function clamp(float $v): float
    {
        return max(0.0, min(1.0, $v));
    }

    public function withAlpha(float $alpha): self
    {
        return new self($this->space, $this->components, self::clamp($alpha));
    }

    public function isTransparent(): bool
    {
        return $this->alpha <= 0.0;
    }

    /** Convert to RGB components (0..1). @return array{float,float,float} */
    public function toRgb(): array
    {
        return match ($this->space) {
            self::GRAY => [$this->components[0], $this->components[0], $this->components[0]],
            self::CMYK => (function () {
                [$c, $m, $y, $k] = $this->components;
                return [(1 - $c) * (1 - $k), (1 - $m) * (1 - $k), (1 - $y) * (1 - $k)];
            })(),
            default => [$this->components[0], $this->components[1], $this->components[2]],
        };
    }

    /** Linear interpolation between two colours (in RGB). */
    public function mix(self $other, float $t): self
    {
        $a = $this->toRgb();
        $b = $other->toRgb();
        $c = [];
        for ($i = 0; $i < 3; $i++) {
            $c[] = $a[$i] + ($b[$i] - $a[$i]) * $t;
        }
        return new self(self::RGB, $c, $this->alpha + ($other->alpha - $this->alpha) * $t);
    }

    /** PDF operator to set this colour for filling (or stroking). */
    public function operator(bool $stroke = false): string
    {
        $nums = implode(' ', array_map(fn ($v) => Writer\Serializer::number($v), $this->components));
        $op = match ($this->space) {
            self::GRAY => 'g',
            self::CMYK => 'k',
            default => 'rg',
        };
        return $nums . ' ' . ($stroke ? strtoupper($op) : $op);
    }

    public function toHex(): string
    {
        return '#' . implode('', array_map(fn ($v) => sprintf('%02x', (int) round($v * 255)), $this->toRgb()));
    }
}
