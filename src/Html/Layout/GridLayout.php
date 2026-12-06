<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html\Layout;

/**
 * CSS Grid layout (practical subset).
 *
 * Columns: lengths, percentages, fr, auto, min-content, max-content,
 * minmax(), fit-content() and repeat() including auto-fill / auto-fit.
 * Rows: auto-sized (or grid-template-rows / grid-auto-rows lengths).
 * Placement: auto-flow by rows, explicit column lines and spans
 * (grid-column: 2 / 4, span 2). Gaps, justify-items/align-items and
 * justify-self/align-self are honoured.
 *
 * @internal used by LayoutEngine
 */
trait GridLayout
{
    private function layoutGrid(Box $box, float $x, float $y, float $width): float
    {
        $s = $box->style;
        $colGap = $s->gap('column-gap', $width);
        $rowGap = $s->gap('row-gap', $width);
        $items = array_values(array_filter($box->children, fn (Box $c) => !$c->isOutOfFlow()));
        $indexed = [];
        foreach ($items as $k => $it) {
            $indexed[] = [(int) $it->style->get('order'), $k, $it];
            $this->resolveBoxModel($it, $width);
        }
        usort($indexed, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $items = array_map(fn ($e) => $e[2], $indexed);

        $tracks = $this->parseTracks($s->get('grid-template-columns'), $width, $colGap, $s);
        if (!$tracks) {
            $tracks = [['type' => 'fr', 'value' => 1.0, 'min' => 0.0]];
        }
        $nCols = count($tracks);

        // Placement
        $placed = [];
        $occupied = [];
        $row = 0;
        $col = 0;
        foreach ($items as $it) {
            [$start, $span] = $this->gridColumn($it, $nCols);
            if ($start !== null) {
                if ($start < $col) {
                    $row++;
                }
                $col = $start;
            }
            // find a free slot
            for ($guard = 0; $guard < 10000; $guard++) {
                if ($col + $span > $nCols) {
                    $row++;
                    $col = $start ?? 0;
                    if ($col + $span > $nCols) {
                        $col = 0;
                    }
                }
                $free = true;
                for ($c = $col; $c < $col + $span; $c++) {
                    if (isset($occupied[$row][$c])) {
                        $free = false;
                        break;
                    }
                }
                if ($free) {
                    break;
                }
                $col++;
            }
            $rowSpan = $this->gridRowSpan($it);
            for ($r = $row; $r < $row + $rowSpan; $r++) {
                for ($c = $col; $c < $col + min($span, $nCols); $c++) {
                    $occupied[$r][$c] = true;
                }
            }
            $placed[] = ['box' => $it, 'row' => $row, 'col' => $col, 'span' => min($span, $nCols), 'rowspan' => $rowSpan];
            $col += $span;
        }

        $colWidths = $this->sizeTracks($tracks, $placed, $width, $colGap);
        $colX = [];
        $acc = 0.0;
        foreach ($colWidths as $c => $w) {
            $colX[$c] = $acc;
            $acc += $w + $colGap;
        }

        // Rows
        $rowsSpec = \Callismart\PhpPdf\Html\Css\CssParser::splitWhitespace($s->get('grid-template-rows'));
        $autoRows = $s->get('grid-auto-rows');
        $byRow = [];
        foreach ($placed as $p) {
            $byRow[$p['row']][] = $p;
        }
        $nRows = $byRow ? max(array_keys($byRow)) + 1 : 0;
        $justifyItems = strtolower($s->get('justify-items'));
        $alignItems = strtolower($s->get('align-items'));
        $cursor = $y;
        $rowTops = [];
        $rowHeights = [];
        for ($r = 0; $r < $nRows; $r++) {
            if ($r > 0) {
                $cursor += $rowGap;
            }
            $spec = $rowsSpec[$r] ?? ($autoRows !== 'auto' ? $autoRows : null);
            $fixed = $spec !== null ? $s->toPoints($spec, null) : null;
            $rowH = $fixed ?? 0.0;
            $cells = $byRow[$r] ?? [];
            foreach ($cells as $p) {
                $it = $p['box'];
                $cellW = $this->spanWidth($colWidths, $p['col'], $p['span'], $colGap);
                $self = strtolower($it->style->get('justify-self'));
                $j = $self === 'auto' ? $justifyItems : $self;
                $forcedW = null;
                if (in_array($j, ['stretch', 'normal', 'legacy'], true) && $it->style->get('width') === 'auto' && $it->kind !== Box::IMAGE) {
                    $forcedW = max(0.0, $cellW - $it->margin[1] - $it->margin[3]);
                }
                $it->forcedHeight = null;
                $this->layoutDetached($it, $cellW, $forcedW);
                if ($p['rowspan'] === 1) {
                    $rowH = max($rowH, $it->h + $it->margin[0] + $it->margin[2]);
                }
            }
            if (str_contains((string) $spec, 'minmax') && $fixed === null) {
                if (preg_match('/minmax\(\s*([^,]+),/', (string) $spec, $mm)) {
                    $rowH = max($rowH, $s->toPoints(trim($mm[1]), null) ?? 0.0);
                }
            }
            $top = $this->fit($cursor, $rowH);
            $paginateInside = $this->paginating() && $rowH > $this->pageHeight;
            foreach ($cells as $p) {
                $it = $p['box'];
                $cellW = $this->spanWidth($colWidths, $p['col'], $p['span'], $colGap);
                $selfA = strtolower($it->style->get('align-self'));
                $a = $selfA === 'auto' ? $alignItems : $selfA;
                if (in_array($a, ['stretch', 'normal'], true) && $it->style->get('height') === 'auto' && $p['rowspan'] === 1) {
                    $target = $rowH - $it->margin[0] - $it->margin[2];
                    if ($target > $it->h + self::EPS) {
                        $it->forcedHeight = $target;
                        $this->layoutDetached($it, $cellW, $it->forcedWidth);
                    }
                }
                $outerW = $it->w + $it->margin[1] + $it->margin[3];
                $outerH = $it->h + $it->margin[0] + $it->margin[2];
                $self = strtolower($it->style->get('justify-self'));
                $j = $self === 'auto' ? $justifyItems : $self;
                $dx = match ($j) {
                    'center' => ($cellW - $outerW) / 2,
                    'end', 'right', 'flex-end' => $cellW - $outerW,
                    default => 0.0,
                };
                $dy = match ($a) {
                    'center' => ($rowH - $outerH) / 2,
                    'end', 'flex-end' => $rowH - $outerH,
                    default => 0.0,
                };
                $tx = $x + $colX[$p['col']] + $dx + $it->margin[3];
                $ty = $top + $dy + $it->margin[0];
                if ($paginateInside) {
                    $fw = $it->forcedWidth;
                    $fh = $it->forcedHeight;
                    $saved = $this->floats;
                    $this->floats = [];
                    $this->resolveBoxModel($it, $cellW);
                    $it->forcedWidth = $fw;
                    $it->forcedHeight = $fh;
                    $it->lines = [];
                    $it->firstBaseline = $it->lastBaseline = null;
                    $this->layoutBlock($it, $tx - $it->margin[3], $cellW, $ty);
                    $this->floats = $saved;
                } else {
                    $it->shift($tx - $it->x, $ty - $it->y);
                }
                $this->applyRelative($it, $cellW);
            }
            $rowTops[$r] = $top;
            $rowHeights[$r] = $rowH;
            $cursor = $top + $rowH;
            if ($paginateInside) {
                foreach ($cells as $p) {
                    $cursor = max($cursor, $p['box']->y + $p['box']->h + $p['box']->margin[2]);
                }
            }
        }
        return max(0.0, $cursor - $y);
    }

    /** @param list<float> $widths */
    private function spanWidth(array $widths, int $col, int $span, float $gap): float
    {
        $w = 0.0;
        for ($c = $col; $c < $col + $span && isset($widths[$c]); $c++) {
            $w += $widths[$c];
        }
        return $w + $gap * max(0, $span - 1);
    }

    /** @return array{?int,int} [0-based start column or null, span] */
    private function gridColumn(Box $it, int $nCols): array
    {
        $s = $it->style;
        $start = strtolower(trim($s->get('grid-column-start')));
        $end = strtolower(trim($s->get('grid-column-end')));
        $span = 1;
        $startIdx = null;
        if (preg_match('/^span\s+(\d+)$/', $start, $m)) {
            $span = (int) $m[1];
        } elseif (is_numeric($start)) {
            $n = (int) $start;
            $startIdx = $n > 0 ? $n - 1 : max(0, $nCols + 1 + $n - 1);
        }
        if (preg_match('/^span\s+(\d+)$/', $end, $m)) {
            $span = (int) $m[1];
        } elseif (is_numeric($end) && $startIdx !== null) {
            $e = (int) $end;
            $endIdx = $e > 0 ? $e - 1 : $nCols + 1 + $e - 1;
            $span = max(1, $endIdx - $startIdx);
        }
        return [$startIdx !== null ? min($startIdx, max(0, $nCols - 1)) : null, max(1, min($span, $nCols))];
    }

    private function gridRowSpan(Box $it): int
    {
        $end = strtolower(trim($it->style->get('grid-row-end')));
        $start = strtolower(trim($it->style->get('grid-row-start')));
        foreach ([$start, $end] as $v) {
            if (preg_match('/^span\s+(\d+)$/', $v, $m)) {
                return max(1, (int) $m[1]);
            }
        }
        return 1;
    }

    /**
     * Parse grid-template-columns into track definitions.
     *
     * @return list<array{type:string,value:float,min:float,max?:float}>
     */
    private function parseTracks(string $v, float $width, float $gap, \Callismart\PhpPdf\Html\Css\ComputedStyle $s): array
    {
        $v = trim(preg_replace('/\[[^\]]*\]/', ' ', $v) ?? $v); // drop line names
        if ($v === '' || strtolower($v) === 'none') {
            return [];
        }
        $out = [];
        foreach (\Callismart\PhpPdf\Html\Css\CssParser::splitWhitespace($v) as $tok) {
            $lt = strtolower($tok);
            if (preg_match('/^repeat\(\s*([^,]+)\s*,(.*)\)$/s', $lt, $m)) {
                $inner = $this->parseTracks(trim($m[2]), $width, $gap, $s);
                $count = trim($m[1]);
                if ($count === 'auto-fill' || $count === 'auto-fit') {
                    $unit = 0.0;
                    foreach ($inner as $t) {
                        $unit += max($t['min'], $t['type'] === 'fixed' ? $t['value'] : 0.0);
                    }
                    $unit = max($unit, 1.0);
                    $n = max(1, (int) floor(($width + $gap) / ($unit + $gap)));
                } else {
                    $n = max(1, (int) $count);
                }
                for ($i = 0; $i < $n; $i++) {
                    foreach ($inner as $t) {
                        $out[] = $t;
                    }
                }
                continue;
            }
            $out[] = $this->parseTrack($lt, $width, $s);
        }
        return $out;
    }

    /** @return array{type:string,value:float,min:float,max?:float} */
    private function parseTrack(string $t, float $width, \Callismart\PhpPdf\Html\Css\ComputedStyle $s): array
    {
        if (preg_match('/^minmax\(\s*([^,]+)\s*,\s*(.+)\)$/', $t, $m)) {
            $min = $this->parseTrack(trim($m[1]), $width, $s);
            $max = $this->parseTrack(trim($m[2]), $width, $s);
            $minV = $min['type'] === 'fixed' ? $min['value'] : 0.0;
            if ($max['type'] === 'fr') {
                return ['type' => 'fr', 'value' => $max['value'], 'min' => $minV];
            }
            if ($max['type'] === 'fixed') {
                return ['type' => 'minmax', 'value' => $max['value'], 'min' => $minV];
            }
            return ['type' => 'auto', 'value' => 0.0, 'min' => $minV];
        }
        if (preg_match('/^fit-content\((.+)\)$/', $t, $m)) {
            return ['type' => 'fit', 'value' => $s->toPoints(trim($m[1]), $width) ?? 0.0, 'min' => 0.0];
        }
        if (preg_match('/^([\d.]+)fr$/', $t, $m)) {
            return ['type' => 'fr', 'value' => (float) $m[1], 'min' => 0.0];
        }
        if (in_array($t, ['auto', 'min-content', 'max-content'], true)) {
            return ['type' => $t === 'min-content' ? 'min' : ($t === 'max-content' ? 'max' : 'auto'), 'value' => 0.0, 'min' => 0.0];
        }
        $len = $s->toPoints($t, $width);
        return ['type' => 'fixed', 'value' => $len ?? 0.0, 'min' => $len ?? 0.0];
    }

    /**
     * @param list<array{type:string,value:float,min:float}> $tracks
     * @param list<array{box:Box,row:int,col:int,span:int}> $placed
     * @return list<float>
     */
    private function sizeTracks(array $tracks, array $placed, float $width, float $gap): array
    {
        $n = count($tracks);
        $minC = array_fill(0, $n, 0.0);
        $maxC = array_fill(0, $n, 0.0);
        foreach ($placed as $p) {
            if ($p['span'] !== 1) {
                continue;
            }
            $it = $p['box'];
            $extra = $it->margin[1] + $it->margin[3];
            $minC[$p['col']] = max($minC[$p['col']], $this->minContent($it) + $extra);
            $maxC[$p['col']] = max($maxC[$p['col']], $this->maxContent($it) + $extra);
        }
        $sizes = [];
        $frTotal = 0.0;
        foreach ($tracks as $i => $t) {
            $sizes[$i] = match ($t['type']) {
                'fixed' => $t['value'],
                'minmax' => max($t['min'], min($t['value'], $maxC[$i])),
                'min' => $minC[$i],
                'max', 'auto' => max($t['min'], $maxC[$i]),
                'fit' => min($maxC[$i], max($minC[$i], $t['value'])),
                default => $t['min'],
            };
            if ($t['type'] === 'fr') {
                $frTotal += $t['value'];
            }
        }
        $avail = $width - $gap * max(0, $n - 1);
        $used = array_sum($sizes);
        if ($used > $avail) {
            // Shrink auto tracks towards their min-content
            $shrinkable = 0.0;
            foreach ($tracks as $i => $t) {
                if (in_array($t['type'], ['auto', 'max', 'minmax', 'fit'], true)) {
                    $shrinkable += max(0.0, $sizes[$i] - max($minC[$i], $t['min']));
                }
            }
            if ($shrinkable > 0) {
                $ratio = min(1.0, ($used - $avail) / $shrinkable);
                foreach ($tracks as $i => $t) {
                    if (in_array($t['type'], ['auto', 'max', 'minmax', 'fit'], true)) {
                        $sizes[$i] -= max(0.0, $sizes[$i] - max($minC[$i], $t['min'])) * $ratio;
                    }
                }
            }
        }
        $left = $avail - array_sum($sizes);
        if ($frTotal > 0) {
            // fr tracks: share the leftover, but never below their minimum
            $frUnit = max(0.0, $left + array_sum(array_map(fn ($i) => $tracks[$i]['type'] === 'fr' ? $sizes[$i] : 0.0, array_keys($tracks)))) / $frTotal;
            for ($pass = 0; $pass < 3; $pass++) {
                $fixedFr = 0.0;
                $flexFr = 0.0;
                foreach ($tracks as $i => $t) {
                    if ($t['type'] !== 'fr') {
                        continue;
                    }
                    $minimum = max($t['min'], $t['value'] > 0 ? 0.0 : 0.0);
                    if ($frUnit * $t['value'] < $minimum) {
                        $fixedFr += $minimum;
                    } else {
                        $flexFr += $t['value'];
                    }
                }
                $pool = $left + array_sum(array_map(fn ($i) => $tracks[$i]['type'] === 'fr' ? $sizes[$i] : 0.0, array_keys($tracks))) - $fixedFr;
                $frUnit = $flexFr > 0 ? max(0.0, $pool) / $flexFr : 0.0;
            }
            foreach ($tracks as $i => $t) {
                if ($t['type'] === 'fr') {
                    $sizes[$i] = max($t['min'], $frUnit * $t['value']);
                }
            }
        } elseif ($left > 0) {
            // Stretch auto tracks
            $autos = array_keys(array_filter($tracks, fn ($t) => $t['type'] === 'auto'));
            foreach ($autos as $i) {
                $sizes[$i] += $left / count($autos);
            }
        }
        return array_values($sizes);
    }
}
