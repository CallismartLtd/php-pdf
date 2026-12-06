<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html\Layout;

/**
 * Flexbox layout (CSS Flexible Box Layout Level 1, single pass).
 *
 * Supports flex-direction (row, column and reversed), flex-wrap,
 * flex-grow/shrink/basis, order, gap, justify-content, align-items,
 * align-self, align-content (stretch/start) and auto margins.
 *
 * @internal used by LayoutEngine
 */
trait FlexLayout
{
    private function layoutFlex(Box $box, float $x, float $y, float $width): float
    {
        $s = $box->style;
        $dir = strtolower($s->get('flex-direction'));
        $items = array_values(array_filter($box->children, fn (Box $c) => !$c->isOutOfFlow()));
        foreach ($box->children as $c) {
            if ($c->isOutOfFlow()) {
                $c->staticPosition = [$x, $y];
                $cb = $this->cbStack[count($this->cbStack) - 1] ?? $box;
                $cb->absolutes[spl_object_id($c)] = $c;
                if ($c->fixed) {
                    $this->fixedBoxes[spl_object_id($c)] = $c;
                }
            }
        }
        // order property (stable)
        $indexed = [];
        foreach ($items as $k => $it) {
            $indexed[] = [(int) $it->style->get('order'), $k, $it];
        }
        usort($indexed, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $items = array_map(fn ($e) => $e[2], $indexed);
        if (str_ends_with($dir, '-reverse')) {
            $items = array_reverse($items);
        }
        if (str_starts_with($dir, 'column')) {
            return $this->layoutFlexColumn($box, $items, $x, $y, $width);
        }
        return $this->layoutFlexRow($box, $items, $x, $y, $width, $dir === 'row-reverse');
    }

    /** @param list<Box> $items */
    private function layoutFlexRow(Box $box, array $items, float $x, float $y, float $width, bool $reverse): float
    {
        $s = $box->style;
        $colGap = $s->gap('column-gap', $width);
        $rowGap = $s->gap('row-gap', $width);
        $wrap = strtolower($s->get('flex-wrap')) !== 'nowrap';
        $justify = strtolower($s->get('justify-content'));
        $alignItems = strtolower($s->get('align-items'));

        // Hypothetical sizes
        $data = [];
        foreach ($items as $it) {
            $this->resolveBoxModel($it, $width);
            $is = $it->style;
            $borderBox = strtolower($is->get('box-sizing')) === 'border-box';
            $extras = $it->horizontalExtras();
            $basisV = strtolower($is->get('flex-basis'));
            $basis = null;
            if ($basisV !== 'auto' && $basisV !== 'content') {
                $b = $is->toPoints($basisV, $width);
                if ($b !== null) {
                    $basis = $borderBox ? max($b, $extras) : $b + $extras;
                }
            }
            if ($basis === null) {
                $w = $is->length('width', $width);
                if ($w !== null) {
                    $basis = $borderBox ? max($w, $extras) : $w + $extras;
                } elseif ($it->kind === Box::IMAGE) {
                    [$basis] = $this->replacedSize($it, $width);
                } else {
                    $basis = $this->maxContent($it);
                }
            }
            $minW = $is->length('min-width', $width);
            $minAuto = $minW === null && in_array(strtolower($is->get('overflow')), ['visible', 'clip'], true);
            $min = $minW !== null ? ($borderBox ? $minW : $minW + $extras) : ($minAuto ? min($this->minContent($it), $basis > 0 ? max($basis, $this->minContent($it)) : $this->minContent($it)) : $extras);
            if ($minAuto && $is->length('width', $width) !== null) {
                $min = min($min, $basis);
            }
            $maxW = $is->length('max-width', $width);
            $max = $maxW !== null ? ($borderBox ? $maxW : $maxW + $extras) : INF;
            $mlAuto = strtolower($is->get('margin-left')) === 'auto';
            $mrAuto = strtolower($is->get('margin-right')) === 'auto';
            $data[] = [
                'box' => $it,
                'base' => $basis,
                'hypo' => max($min, min($max, $basis)),
                'min' => $min,
                'max' => $max,
                'grow' => max(0.0, (float) $is->get('flex-grow')),
                'shrink' => max(0.0, (float) $is->get('flex-shrink')),
                'ml' => $mlAuto ? 0.0 : $it->margin[3],
                'mr' => $mrAuto ? 0.0 : $it->margin[1],
                'mlAuto' => $mlAuto,
                'mrAuto' => $mrAuto,
            ];
        }

        // Collect lines
        $lines = [];
        $cur = [];
        $used = 0.0;
        foreach ($data as $d) {
            $outer = $d['hypo'] + $d['ml'] + $d['mr'];
            if ($wrap && $cur && $used + $colGap + $outer > $width + self::EPS) {
                $lines[] = $cur;
                $cur = [];
                $used = 0.0;
            }
            $used += ($cur ? $colGap : 0) + $outer;
            $cur[] = $d;
        }
        if ($cur) {
            $lines[] = $cur;
        }

        $specH = $s->length('height', null);
        $cursor = $y;
        foreach ($lines as $li => $line) {
            if ($li > 0) {
                $cursor += $rowGap;
            }
            // Resolve flexible lengths
            $sumOuter = 0.0;
            foreach ($line as $d) {
                $sumOuter += $d['hypo'] + $d['ml'] + $d['mr'];
            }
            $sumOuter += $colGap * (count($line) - 1);
            $free = $width - $sumOuter;
            $sizes = array_map(fn ($d) => $d['hypo'], $line);
            if ($free > 0) {
                $grow = array_sum(array_map(fn ($d) => $d['grow'], $line));
                if ($grow > 0) {
                    // Iteratively distribute respecting max sizes
                    $frozen = [];
                    for ($pass = 0; $pass < 5 && $free > self::EPS; $pass++) {
                        $g = 0.0;
                        foreach ($line as $k => $d) {
                            if (!isset($frozen[$k])) {
                                $g += $d['grow'];
                            }
                        }
                        if ($g <= 0) {
                            break;
                        }
                        $dist = $free;
                        foreach ($line as $k => $d) {
                            if (isset($frozen[$k]) || $d['grow'] <= 0) {
                                continue;
                            }
                            $add = $dist * $d['grow'] / $g;
                            $new = min($d['max'], $sizes[$k] + $add);
                            $free -= $new - $sizes[$k];
                            if ($new >= $d['max']) {
                                $frozen[$k] = true;
                            }
                            $sizes[$k] = $new;
                        }
                    }
                }
            } elseif ($free < 0) {
                for ($pass = 0; $pass < 5 && $free < -self::EPS; $pass++) {
                    $weights = 0.0;
                    foreach ($line as $k => $d) {
                        if ($sizes[$k] > $d['min'] + self::EPS) {
                            $weights += $d['shrink'] * $d['base'];
                        }
                    }
                    if ($weights <= 0) {
                        break;
                    }
                    $deficit = -$free;
                    foreach ($line as $k => $d) {
                        if ($sizes[$k] <= $d['min'] + self::EPS) {
                            continue;
                        }
                        $cut = $deficit * $d['shrink'] * $d['base'] / $weights;
                        $new = max($d['min'], $sizes[$k] - $cut);
                        $free += $sizes[$k] - $new;
                        $sizes[$k] = $new;
                    }
                }
            }

            // Auto margins absorb remaining free space
            $free = $width - array_sum($sizes) - $colGap * (count($line) - 1);
            foreach ($line as $d) {
                $free -= $d['ml'] + $d['mr'];
            }
            $autoCount = 0;
            foreach ($line as $d) {
                $autoCount += ($d['mlAuto'] ? 1 : 0) + ($d['mrAuto'] ? 1 : 0);
            }
            $autoShare = ($autoCount > 0 && $free > 0) ? $free / $autoCount : 0.0;
            if ($autoCount > 0 && $free > 0) {
                $free = 0.0;
            }

            // Lay out items (measure without pagination)
            $lineH = 0.0;
            $maxAbove = 0.0;
            foreach ($line as $k => $d) {
                $it = $d['box'];
                $it->forcedHeight = null;
                $this->layoutDetached($it, $width, $sizes[$k]);
                $outerH = $it->h + $it->margin[0] + $it->margin[2];
                $lineH = max($lineH, $outerH);
                if ($it->firstBaseline !== null) {
                    $maxAbove = max($maxAbove, $it->margin[0] + $it->firstBaseline);
                }
            }
            if ($specH !== null && count($lines) === 1) {
                $borderBox = strtolower($s->get('box-sizing')) === 'border-box';
                $lineH = max($lineH, $borderBox ? $specH - $box->verticalExtras() : $specH);
            }
            if ($box->forcedHeight !== null && count($lines) === 1) {
                $lineH = max($lineH, $box->forcedHeight - $box->verticalExtras());
            }

            // Stretch
            foreach ($line as $k => $d) {
                $it = $d['box'];
                $self = strtolower($it->style->get('align-self'));
                $al = $self === 'auto' ? $alignItems : $self;
                if (in_array($al, ['stretch', 'normal'], true) && $it->style->get('height') === 'auto') {
                    $target = $lineH - $it->margin[0] - $it->margin[2];
                    if ($target > $it->h + self::EPS) {
                        $it->forcedHeight = $target;
                        $this->layoutDetached($it, $width, $sizes[$k]);
                    }
                }
            }

            // Main axis placement
            $n = count($line);
            $start = 0.0;
            $between = $colGap;
            if ($free > 0) {
                switch ($justify) {
                    case 'flex-end':
                    case 'end':
                    case 'right':
                        $start = $free;
                        break;
                    case 'center':
                        $start = $free / 2;
                        break;
                    case 'space-between':
                        $between += $n > 1 ? $free / ($n - 1) : 0;
                        break;
                    case 'space-around':
                        $start = $free / $n / 2;
                        $between += $free / $n;
                        break;
                    case 'space-evenly':
                        $start = $free / ($n + 1);
                        $between += $free / ($n + 1);
                        break;
                }
            }
            if ($reverse) {
                $start = $free > 0 && in_array($justify, ['normal', 'flex-start', 'start'], true) ? $free : $start;
            }

            $lineTop = $this->fit($cursor, $lineH);
            $paginateInside = $this->paginating() && $lineH > $this->pageHeight;
            $cx = $x + $start;
            foreach ($line as $k => $d) {
                $it = $d['box'];
                $ml = $d['ml'] + ($d['mlAuto'] ? $autoShare : 0);
                $mr = $d['mr'] + ($d['mrAuto'] ? $autoShare : 0);
                $outerH = $it->h + $it->margin[0] + $it->margin[2];
                $self = strtolower($it->style->get('align-self'));
                $al = $self === 'auto' ? $alignItems : $self;
                $dy = match ($al) {
                    'center' => ($lineH - $outerH) / 2,
                    'flex-end', 'end', 'self-end' => $lineH - $outerH,
                    'baseline', 'first baseline' => $it->firstBaseline !== null ? $maxAbove - $it->margin[0] - $it->firstBaseline : 0.0,
                    default => 0.0,
                };
                $targetX = $cx + $ml;
                $targetY = $lineTop + $it->margin[0] + $dy;
                if ($paginateInside) {
                    $saved = $this->floats;
                    $this->floats = [];
                    $forced = $it->forcedHeight;
                    $this->resolveBoxModel($it, $width);
                    $it->forcedWidth = $sizes[$k];
                    $it->forcedHeight = $forced;
                    $it->lines = [];
                    $it->firstBaseline = $it->lastBaseline = null;
                    $this->layoutBlock($it, $targetX - $it->margin[3], $sizes[$k] + $it->margin[1] + $it->margin[3], $targetY);
                    $this->floats = $saved;
                } else {
                    $it->shift($targetX - $it->x, $targetY - $it->y);
                }
                $it->margin[3] = $ml;
                $it->margin[1] = $mr;
                $this->applyRelative($it, $width);
                $cx += $ml + $sizes[$k] + $mr + $between;
            }
            $cursor = $lineTop + $lineH;
            if ($paginateInside) {
                foreach ($line as $d) {
                    $cursor = max($cursor, $d['box']->y + $d['box']->h + $d['box']->margin[2]);
                }
            }
        }
        return max(0.0, $cursor - $y);
    }

    /** @param list<Box> $items */
    private function layoutFlexColumn(Box $box, array $items, float $x, float $y, float $width): float
    {
        $s = $box->style;
        $rowGap = $s->gap('row-gap', $width);
        $alignItems = strtolower($s->get('align-items'));
        $justify = strtolower($s->get('justify-content'));
        $specH = $s->length('height', null);
        $borderBox = strtolower($s->get('box-sizing')) === 'border-box';
        $containerH = $specH !== null ? ($borderBox ? $specH - $box->verticalExtras() : $specH) : null;
        if ($box->forcedHeight !== null) {
            $containerH = max($containerH ?? 0, $box->forcedHeight - $box->verticalExtras());
        }

        // First pass: natural sizes
        $sizes = [];
        foreach ($items as $k => $it) {
            $this->resolveBoxModel($it, $width);
            $self = strtolower($it->style->get('align-self'));
            $al = $self === 'auto' ? $alignItems : $self;
            $forcedW = null;
            if ($it->style->get('width') === 'auto' && $it->kind !== Box::IMAGE) {
                $avail = max(0.0, $width - $it->margin[1] - $it->margin[3]);
                $forcedW = in_array($al, ['stretch', 'normal'], true)
                    ? $avail
                    : min(max($this->minContent($it), min($this->maxContent($it), $avail)), $avail);
            }
            $it->forcedHeight = null;
            $basis = $it->style->toPoints(strtolower($it->style->get('flex-basis')), $containerH);
            if ($basis !== null) {
                $it->forcedHeight = $basis + (strtolower($it->style->get('box-sizing')) === 'border-box' ? 0 : $it->verticalExtras());
            }
            $this->layoutDetached($it, $width, $forcedW);
            $sizes[$k] = $forcedW;
        }

        $total = 0.0;
        foreach ($items as $it) {
            $total += $it->h + $it->margin[0] + $it->margin[2];
        }
        $total += $rowGap * max(0, count($items) - 1);
        $free = $containerH !== null ? $containerH - $total : 0.0;

        // Grow in the column direction when the height is definite
        if ($free > 0) {
            $grow = 0.0;
            foreach ($items as $it) {
                $grow += max(0.0, (float) $it->style->get('flex-grow'));
            }
            if ($grow > 0) {
                foreach ($items as $k => $it) {
                    $g = max(0.0, (float) $it->style->get('flex-grow'));
                    if ($g > 0) {
                        $it->forcedHeight = $it->h + $free * $g / $grow;
                        $this->layoutDetached($it, $width, $sizes[$k]);
                    }
                }
                $free = 0.0;
            }
        }
        $n = count($items);
        $start = 0.0;
        $between = $rowGap;
        if ($free > 0) {
            switch ($justify) {
                case 'flex-end':
                case 'end':
                    $start = $free;
                    break;
                case 'center':
                    $start = $free / 2;
                    break;
                case 'space-between':
                    $between += $n > 1 ? $free / ($n - 1) : 0;
                    break;
                case 'space-around':
                    $start = $free / $n / 2;
                    $between += $free / $n;
                    break;
                case 'space-evenly':
                    $start = $free / ($n + 1);
                    $between += $free / ($n + 1);
                    break;
            }
        }

        // Final placement with pagination
        $cursor = $y + $start;
        foreach ($items as $k => $it) {
            $self = strtolower($it->style->get('align-self'));
            $al = $self === 'auto' ? $alignItems : $self;
            $outerW = $it->w + $it->margin[1] + $it->margin[3];
            $dx = match ($al) {
                'center' => ($width - $outerW) / 2,
                'flex-end', 'end', 'self-end', 'right' => $width - $outerW,
                default => 0.0,
            };
            $forcedH = $it->forcedHeight;
            $saved = $this->floats;
            $this->floats = [];
            $this->resolveBoxModel($it, $width);
            $it->forcedWidth = $sizes[$k] ?? $it->w;
            $it->forcedHeight = $forcedH;
            $it->lines = [];
            $it->firstBaseline = $it->lastBaseline = null;
            $top = $cursor + $it->margin[0];
            if (strtolower($it->style->get('break-inside')) === 'avoid') {
                $top = $this->fit($top, $it->h);
            }
            $this->layoutBlock($it, $x + $dx, $it->forcedWidth + $it->margin[1] + $it->margin[3], $top);
            $this->floats = $saved;
            $this->applyRelative($it, $width);
            $cursor = $it->y + $it->h + $it->margin[2] + ($k < $n - 1 ? $between : 0);
        }
        $used = $cursor - $y;
        return $containerH !== null ? max($containerH, $used) : $used;
    }
}
