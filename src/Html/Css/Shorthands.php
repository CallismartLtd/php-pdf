<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html\Css;

use Callismart\PhpPdf\Color;

/**
 * Expands CSS shorthand properties into their longhands.
 */
final class Shorthands
{
    private const BORDER_STYLES = ['none', 'hidden', 'dotted', 'dashed', 'solid', 'double', 'groove', 'ridge', 'inset', 'outset'];
    private const SIDES = ['top', 'right', 'bottom', 'left'];

    /**
     * @return array<string,string>|null longhands, or null when $prop is not a shorthand
     */
    public static function expand(string $prop, string $value): ?array
    {
        $v = trim($value);
        $global = in_array(strtolower($v), ['inherit', 'initial', 'unset', 'revert'], true);
        switch ($prop) {
            case 'margin':
            case 'padding':
                return self::box($prop . '-%s', $v, $global);
            case 'inset':
                return self::box('%s', $v, $global);
            case 'margin-inline':
            case 'padding-inline':
                $base = substr($prop, 0, -7);
                $p = CssParser::splitWhitespace($v);
                return ["{$base}-left" => $p[0], "{$base}-right" => $p[1] ?? $p[0]];
            case 'margin-block':
            case 'padding-block':
                $base = substr($prop, 0, -6);
                $p = CssParser::splitWhitespace($v);
                return ["{$base}-top" => $p[0], "{$base}-bottom" => $p[1] ?? $p[0]];
            case 'margin-inline-start':
            case 'padding-inline-start':
                return [str_replace('-inline-start', '-left', $prop) => $v];
            case 'margin-inline-end':
            case 'padding-inline-end':
                return [str_replace('-inline-end', '-right', $prop) => $v];
            case 'margin-block-start':
            case 'padding-block-start':
                return [str_replace('-block-start', '-top', $prop) => $v];
            case 'margin-block-end':
            case 'padding-block-end':
                return [str_replace('-block-end', '-bottom', $prop) => $v];
            case 'border-width':
                return self::box('border-%s-width', $v, $global);
            case 'border-style':
                return self::box('border-%s-style', $v, $global);
            case 'border-color':
                return self::box('border-%s-color', $v, $global);
            case 'border':
                $out = [];
                foreach (self::SIDES as $side) {
                    $out += self::borderSide("border-{$side}", $v, $global);
                }
                return $out;
            case 'border-top':
            case 'border-right':
            case 'border-bottom':
            case 'border-left':
                return self::borderSide($prop, $v, $global);
            case 'border-block':
                return self::borderSide('border-top', $v, $global) + self::borderSide('border-bottom', $v, $global);
            case 'border-inline':
                return self::borderSide('border-left', $v, $global) + self::borderSide('border-right', $v, $global);
            case 'border-radius':
                return self::radius($v, $global);
            case 'background':
                return self::background($v, $global);
            case 'font':
                return self::font($v, $global);
            case 'flex':
                return self::flex($v, $global);
            case 'flex-flow':
                $out = [];
                foreach (CssParser::splitWhitespace($v) as $t) {
                    $out[str_contains($t, 'wrap') ? 'flex-wrap' : 'flex-direction'] = $t;
                }
                return $out;
            case 'gap':
            case 'grid-gap':
                $p = CssParser::splitWhitespace($v);
                return ['row-gap' => $p[0], 'column-gap' => $p[1] ?? $p[0]];
            case 'grid-row-gap':
                return ['row-gap' => $v];
            case 'grid-column-gap':
                return ['column-gap' => $v];
            case 'place-items':
                $p = CssParser::splitWhitespace($v);
                return ['align-items' => $p[0], 'justify-items' => $p[1] ?? $p[0]];
            case 'place-content':
                $p = CssParser::splitWhitespace($v);
                return ['align-content' => $p[0], 'justify-content' => $p[1] ?? $p[0]];
            case 'list-style':
                $out = [];
                foreach (CssParser::splitWhitespace($v) as $t) {
                    if (in_array($t, ['inside', 'outside'], true)) {
                        $out['list-style-position'] = $t;
                    } elseif (str_starts_with($t, 'url(')) {
                        $out['list-style-image'] = $t;
                    } else {
                        $out['list-style-type'] = $t;
                    }
                }
                return $out;
            case 'text-decoration':
                $lines = [];
                $out = ['text-decoration-line' => 'none'];
                foreach (CssParser::splitWhitespace($v) as $t) {
                    $lt = strtolower($t);
                    if (in_array($lt, ['underline', 'overline', 'line-through', 'none'], true)) {
                        $lines[] = $lt;
                    } elseif (in_array($lt, ['solid', 'double', 'dotted', 'dashed', 'wavy'], true)) {
                        $out['text-decoration-style'] = $lt;
                    } elseif (Value::isLength($lt)) {
                        $out['text-decoration-thickness'] = $lt;
                    } else {
                        $out['text-decoration-color'] = $t;
                    }
                }
                if ($lines) {
                    $out['text-decoration-line'] = implode(' ', $lines);
                }
                return $global ? ['text-decoration-line' => $v] : $out;
            case 'overflow':
                return ['overflow' => CssParser::splitWhitespace($v)[0] ?? 'visible'];
            case 'page-break-before':
            case 'page-break-after':
                $k = str_replace('page-', '', $prop);
                return [$k => in_array($v, ['always', 'left', 'right'], true) ? 'page' : $v];
            case 'page-break-inside':
                return ['break-inside' => $v];
            case 'grid-column':
            case 'grid-row':
                $p = array_map('trim', explode('/', $v));
                return ["{$prop}-start" => $p[0], "{$prop}-end" => $p[1] ?? 'auto'];
            case 'grid-area':
                $p = array_map('trim', explode('/', $v));
                return ['grid-row-start' => $p[0], 'grid-column-start' => $p[1] ?? 'auto', 'grid-row-end' => $p[2] ?? 'auto', 'grid-column-end' => $p[3] ?? 'auto'];
            case 'columns':
                $out = [];
                foreach (CssParser::splitWhitespace($v) as $t) {
                    $out[ctype_digit($t) ? 'column-count' : 'column-width'] = $t;
                }
                return $out;
            case 'word-wrap':
                return ['overflow-wrap' => $v];
        }
        return null;
    }

    /** @return array<string,string> */
    private static function box(string $pattern, string $v, bool $global): array
    {
        $p = $global ? [$v] : CssParser::splitWhitespace($v);
        $t = $p[0] ?? '0';
        $r = $p[1] ?? $t;
        $b = $p[2] ?? $t;
        $l = $p[3] ?? $r;
        return [sprintf($pattern, 'top') => $t, sprintf($pattern, 'right') => $r, sprintf($pattern, 'bottom') => $b, sprintf($pattern, 'left') => $l];
    }

    /** @return array<string,string> */
    private static function borderSide(string $prefix, string $v, bool $global): array
    {
        if ($global) {
            return ["{$prefix}-width" => $v, "{$prefix}-style" => $v, "{$prefix}-color" => $v];
        }
        $out = ["{$prefix}-width" => 'medium', "{$prefix}-style" => 'none', "{$prefix}-color" => 'currentcolor'];
        foreach (CssParser::splitWhitespace($v) as $t) {
            $lt = strtolower($t);
            if (in_array($lt, self::BORDER_STYLES, true)) {
                $out["{$prefix}-style"] = $lt;
            } elseif (Value::isLength($lt) || in_array($lt, ['thin', 'medium', 'thick'], true)) {
                $out["{$prefix}-width"] = $lt;
            } else {
                $out["{$prefix}-color"] = $t;
            }
        }
        return $out;
    }

    /** @return array<string,string> */
    private static function radius(string $v, bool $global): array
    {
        $corners = ['border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius'];
        if ($global) {
            return array_fill_keys($corners, $v);
        }
        [$h, $vert] = array_pad(array_map('trim', explode('/', $v, 2)), 2, null);
        $expand = function (?string $s): ?array {
            if ($s === null) {
                return null;
            }
            $p = CssParser::splitWhitespace($s);
            $a = $p[0] ?? '0';
            $b = $p[1] ?? $a;
            $c = $p[2] ?? $a;
            $d = $p[3] ?? $b;
            return [$a, $b, $c, $d];
        };
        $hs = $expand($h);
        $vs = $expand($vert) ?? $hs;
        $out = [];
        foreach ($corners as $i => $corner) {
            $out[$corner] = $hs[$i] === $vs[$i] ? $hs[$i] : $hs[$i] . ' ' . $vs[$i];
        }
        return $out;
    }

    /** @return array<string,string> */
    private static function background(string $v, bool $global): array
    {
        $keys = ['background-color', 'background-image', 'background-repeat', 'background-position', 'background-size'];
        if ($global) {
            return array_fill_keys($keys, $v);
        }
        $out = ['background-color' => 'transparent', 'background-image' => 'none', 'background-repeat' => 'repeat', 'background-position' => '0% 0%', 'background-size' => 'auto'];
        $layers = CssParser::splitTopLevel($v, ',');
        $images = [];
        foreach ($layers as $idx => $layer) {
            $tokens = CssParser::splitWhitespace(trim($layer));
            $pos = [];
            $size = null;
            $afterSlash = false;
            foreach ($tokens as $t) {
                $lt = strtolower($t);
                if (str_contains($t, '/') && !str_contains($t, '(')) {
                    [$before, $after] = explode('/', $t, 2);
                    if ($before !== '') {
                        $pos[] = $before;
                    }
                    $afterSlash = true;
                    if ($after !== '') {
                        $size = $after;
                    }
                    continue;
                }
                if (preg_match('/^(url|linear-gradient|radial-gradient|repeating-linear-gradient|repeating-radial-gradient)\(/i', $t)) {
                    $images[] = $t;
                } elseif (in_array($lt, ['repeat', 'no-repeat', 'repeat-x', 'repeat-y', 'space', 'round'], true)) {
                    $out['background-repeat'] = $lt;
                } elseif (in_array($lt, ['fixed', 'scroll', 'local', 'border-box', 'padding-box', 'content-box'], true)) {
                    continue;
                } elseif ($afterSlash && (in_array($lt, ['auto', 'cover', 'contain'], true) || Value::isLength($lt))
                    && ($size === null || !str_contains($size, ' '))) {
                    $size = $size === null ? $t : $size . ' ' . $t;
                    if (in_array($lt, ['cover', 'contain'], true)) {
                        $afterSlash = false;
                    }
                } elseif (in_array($lt, ['left', 'right', 'top', 'bottom', 'center'], true) || Value::isLength($lt)) {
                    $pos[] = $t;
                } elseif ($idx === count($layers) - 1 && Color::parse($t) !== null || $lt === 'currentcolor') {
                    $out['background-color'] = $t;
                }
            }
            if ($pos) {
                $out['background-position'] = implode(' ', $pos);
            }
            if ($size !== null) {
                $out['background-size'] = $size;
            }
        }
        if ($images) {
            $out['background-image'] = implode(', ', $images);
        }
        return $out;
    }

    /** @return array<string,string> */
    private static function font(string $v, bool $global): array
    {
        $keys = ['font-style', 'font-weight', 'font-size', 'line-height', 'font-family'];
        if ($global) {
            return array_fill_keys($keys, $v);
        }
        if (!preg_match('/^(.*?)((?:[\d.]+[a-z%]*|xx-small|x-small|small|medium|large|x-large|xx-large|smaller|larger))(?:\s*\/\s*([^\s]+))?\s+(.+)$/i', $v, $m)) {
            return [];
        }
        $out = ['font-style' => 'normal', 'font-weight' => 'normal', 'font-size' => $m[2], 'line-height' => $m[3] !== '' ? $m[3] : 'normal', 'font-family' => trim($m[4])];
        foreach (CssParser::splitWhitespace($m[1]) as $t) {
            $lt = strtolower($t);
            if (in_array($lt, ['italic', 'oblique'], true)) {
                $out['font-style'] = $lt;
            } elseif (in_array($lt, ['bold', 'bolder', 'lighter'], true) || ctype_digit($lt)) {
                $out['font-weight'] = $lt;
            }
        }
        return $out;
    }

    /** @return array<string,string> */
    private static function flex(string $v, bool $global): array
    {
        if ($global) {
            return ['flex-grow' => $v, 'flex-shrink' => $v, 'flex-basis' => $v];
        }
        $lv = strtolower($v);
        if ($lv === 'none') {
            return ['flex-grow' => '0', 'flex-shrink' => '0', 'flex-basis' => 'auto'];
        }
        if ($lv === 'auto') {
            return ['flex-grow' => '1', 'flex-shrink' => '1', 'flex-basis' => 'auto'];
        }
        $p = CssParser::splitWhitespace($v);
        $out = ['flex-grow' => '1', 'flex-shrink' => '1', 'flex-basis' => '0%'];
        $nums = [];
        foreach ($p as $t) {
            if (is_numeric($t)) {
                $nums[] = $t;
            } else {
                $out['flex-basis'] = $t;
            }
        }
        if (isset($nums[0])) {
            $out['flex-grow'] = $nums[0];
        }
        if (isset($nums[1])) {
            $out['flex-shrink'] = $nums[1];
        }
        return $out;
    }
}
