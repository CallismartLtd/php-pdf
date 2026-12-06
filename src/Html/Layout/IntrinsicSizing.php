<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html\Layout;

/**
 * Min-content and max-content widths (border-box) used for shrink-to-fit
 * boxes, flex bases, grid tracks and table columns.
 *
 * @internal used by LayoutEngine
 */
trait IntrinsicSizing
{
    /** @var \WeakMap<Box,array{float,float}> */
    private \WeakMap $sizeCache;

    public function minContent(Box $box): float
    {
        return $this->intrinsic($box)[0];
    }

    public function maxContent(Box $box): float
    {
        return $this->intrinsic($box)[1];
    }

    /** @return array{float,float} */
    private function intrinsic(Box $box): array
    {
        if (isset($this->sizeCache[$box])) {
            return $this->sizeCache[$box];
        }
        $this->sizeCache[$box] = [0.0, 0.0]; // recursion guard
        $s = $box->style;
        if ($box->kind !== Box::CELL) {
            $this->resolveBoxModel($box, 0);
        }
        $extras = $box->horizontalExtras();
        $borderBox = strtolower($s->get('box-sizing')) === 'border-box';

        if ($box->kind === Box::IMAGE) {
            [$w] = $this->replacedSize($box, 0);
            $pct = str_ends_with(trim($s->get('width')), '%') || str_ends_with(trim($s->get('max-width')), '%');
            return $this->sizeCache[$box] = [$pct ? 0.0 : $w, $w];
        }
        $specW = $s->get('width');
        if ($specW !== 'auto' && !str_contains($specW, '%') && $box->kind !== Box::CELL) {
            $w = $s->toPoints($specW, null);
            if ($w !== null) {
                $w = $borderBox ? max($w, $extras) : $w + $extras;
                return $this->sizeCache[$box] = [$w, $w];
            }
        }

        $min = 0.0;
        $max = 0.0;
        switch ($box->kind) {
            case Box::TABLE:
                $info = $this->tableColumnInfo($box, 0);
                [$hs] = $this->tableSpacing($box);
                $n = count($info['min']);
                $min = array_sum($info['min']) + $hs * ($n + 1);
                $max = array_sum($info['max']) + $hs * ($n + 1);
                break;
            case Box::FLEX:
                $row = !str_starts_with(strtolower($s->get('flex-direction')), 'column');
                $gap = $s->gap('column-gap');
                $wrap = strtolower($s->get('flex-wrap')) !== 'nowrap';
                $count = 0;
                foreach ($box->children as $c) {
                    if ($c->isOutOfFlow()) {
                        continue;
                    }
                    [$cmin, $cmax] = $this->contribution($c);
                    if ($row) {
                        $max += $cmax;
                        $min = $wrap ? max($min, $cmin) : $min + $cmin;
                        $count++;
                    } else {
                        $max = max($max, $cmax);
                        $min = max($min, $cmin);
                    }
                }
                if ($row && $count > 1) {
                    $max += $gap * ($count - 1);
                    if (!$wrap) {
                        $min += $gap * ($count - 1);
                    }
                }
                break;
            case Box::GRID:
                $tracks = \Callismart\PhpPdf\Html\Css\CssParser::splitWhitespace($s->get('grid-template-columns'));
                $cols = 0;
                foreach ($tracks as $t) {
                    $cols += preg_match('/^repeat\(\s*(\d+)/', $t, $m) ? (int) $m[1] : 1;
                }
                $cols = max(1, $cols);
                $gap = $s->gap('column-gap');
                $colMin = [];
                $colMax = [];
                $i = 0;
                foreach ($box->children as $c) {
                    if ($c->isOutOfFlow()) {
                        continue;
                    }
                    [$cmin, $cmax] = $this->contribution($c);
                    $k = $i % $cols;
                    $colMin[$k] = max($colMin[$k] ?? 0.0, $cmin);
                    $colMax[$k] = max($colMax[$k] ?? 0.0, $cmax);
                    $i++;
                }
                $min = array_sum($colMin) + $gap * max(0, count($colMin) - 1);
                $max = array_sum($colMax) + $gap * max(0, count($colMax) - 1);
                break;
            default:
                if ($box->atoms !== null) {
                    [$min, $max] = $this->inlineIntrinsic($box->atoms);
                    $indent = $s->toPoints($s->get('text-indent'), null) ?? 0.0;
                    $max += max(0.0, $indent);
                } else {
                    foreach ($box->children as $c) {
                        if ($c->isOutOfFlow()) {
                            continue;
                        }
                        [$cmin, $cmax] = $this->contribution($c);
                        $min = max($min, $cmin);
                        $max = $c->isFloat() ? $max + $cmax : max($max, $cmax);
                    }
                }
        }
        $min += $extras;
        $max = max($min, $max + $extras);
        // min/max-width constraints
        $maxW = $s->get('max-width');
        if ($maxW !== 'none' && !str_contains($maxW, '%')) {
            $mw = $s->toPoints($maxW, null);
            if ($mw !== null) {
                $mw = $borderBox ? $mw : $mw + $extras;
                $max = min($max, max($mw, $min));
            }
        }
        $minW = $s->get('min-width');
        if ($minW !== 'auto' && !str_contains($minW, '%')) {
            $mw = $s->toPoints($minW, null);
            if ($mw !== null) {
                $mw = $borderBox ? $mw : $mw + $extras;
                $min = max($min, $mw);
                $max = max($max, $mw);
            }
        }
        return $this->sizeCache[$box] = [$min, $max];
    }

    /** Intrinsic contribution of a child including its margins. @return array{float,float} */
    private function contribution(Box $c): array
    {
        [$min, $max] = $this->intrinsic($c);
        $ml = $c->style->toPoints($c->style->get('margin-left'), null) ?? 0.0;
        $mr = $c->style->toPoints($c->style->get('margin-right'), null) ?? 0.0;
        return [$min + $ml + $mr, $max + $ml + $mr];
    }

    /**
     * @param list<InlineAtom> $atoms
     * @return array{float,float}
     */
    private function inlineIntrinsic(array $atoms): array
    {
        $min = 0.0;
        $max = 0.0;
        $segment = 0.0;
        $line = 0.0;
        foreach ($atoms as $a) {
            if ($a->type === InlineAtom::BREAK) {
                $max = max($max, $line);
                $min = max($min, $segment);
                $line = 0.0;
                $segment = 0.0;
                continue;
            }
            $w = $a->width;
            if ($a->type === InlineAtom::ATOMIC && $a->box !== null) {
                [$cmin, $cmax] = $this->contribution($a->box);
                $min = max($min, $segment);
                $segment = 0.0;
                $min = max($min, $cmin);
                $line += $cmax;
                continue;
            }
            $line += $w;
            if ($a->type === InlineAtom::SPACE) {
                if ($a->breakAfter) {
                    $min = max($min, $segment);
                    $segment = 0.0;
                } else {
                    $segment += $w;
                }
                continue;
            }
            $segment += $w;
            if ($a->breakAfter) {
                $min = max($min, $segment);
                $segment = 0.0;
            }
        }
        $min = max($min, $segment);
        $max = max($max, $line);
        return [$min, $max];
    }
}
