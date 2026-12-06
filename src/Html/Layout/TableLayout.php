<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html\Layout;

/**
 * Table layout: automatic and fixed column sizing, colspan/rowspan,
 * border-spacing, collapsed borders, captions, vertical alignment in cells,
 * rows kept whole across pages and repeated header rows (thead).
 *
 * @internal used by LayoutEngine
 */
trait TableLayout
{
    /** @var \WeakMap<Box,array>|null */
    private ?\WeakMap $tableGrids = null;

    /**
     * @return array{rows:list<array{row:Box,group:Box,header:bool}>,cells:list<array{cell:Box,r:int,c:int}>,cols:int}
     */
    private function tableGrid(Box $table): array
    {
        $this->tableGrids ??= new \WeakMap();
        if (isset($this->tableGrids[$table])) {
            return $this->tableGrids[$table];
        }
        $rows = [];
        $cells = [];
        $occupied = [];
        $maxCols = count($table->columnSpecs);
        $r = 0;
        foreach ($table->children as $group) {
            if ($group->kind !== Box::ROW_GROUP) {
                continue;
            }
            foreach ($group->children as $row) {
                $rows[] = ['row' => $row, 'group' => $group, 'header' => $group->headerGroup];
                $c = 0;
                foreach ($row->children as $cell) {
                    while (isset($occupied[$r][$c])) {
                        $c++;
                    }
                    for ($dr = 0; $dr < $cell->rowspan; $dr++) {
                        for ($dc = 0; $dc < $cell->colspan; $dc++) {
                            $occupied[$r + $dr][$c + $dc] = true;
                        }
                    }
                    $cells[] = ['cell' => $cell, 'r' => $r, 'c' => $c];
                    $c += $cell->colspan;
                    $maxCols = max($maxCols, $c);
                }
                $r++;
            }
        }
        // Clamp rowspans to the table
        foreach ($cells as &$entry) {
            $entry['cell']->rowspan = max(1, min($entry['cell']->rowspan, count($rows) - $entry['r']));
        }
        unset($entry);
        return $this->tableGrids[$table] = ['rows' => $rows, 'cells' => $cells, 'cols' => max(1, $maxCols)];
    }

    /** @return array{float,float} horizontal and vertical spacing */
    private function tableSpacing(Box $table): array
    {
        if ($this->isCollapsed($table)) {
            return [0.0, 0.0];
        }
        $p = \Callismart\PhpPdf\Html\Css\CssParser::splitWhitespace($table->style->get('border-spacing'));
        $h = $table->style->toPoints($p[0] ?? '0') ?? 0.0;
        $v = $table->style->toPoints($p[1] ?? ($p[0] ?? '0')) ?? $h;
        return [$h, $v];
    }

    private function isCollapsed(Box $table): bool
    {
        return strtolower($table->style->get('border-collapse')) === 'collapse';
    }

    /**
     * Column minimum and maximum widths plus fixed / percentage specs.
     *
     * @return array{min:list<float>,max:list<float>,fixed:list<?float>,pct:list<?float>}
     */
    private function tableColumnInfo(Box $table, float $refWidth): array
    {
        $grid = $this->tableGrid($table);
        $n = $grid['cols'];
        $min = array_fill(0, $n, 0.0);
        $max = array_fill(0, $n, 0.0);
        $fixed = array_fill(0, $n, null);
        $pct = array_fill(0, $n, null);
        foreach ($table->columnSpecs as $i => $spec) {
            if ($spec === null || $i >= $n) {
                continue;
            }
            if (str_ends_with((string) $spec, '%')) {
                $pct[$i] = (float) $spec;
            } else {
                $fixed[$i] = $table->style->toPoints((string) $spec, $refWidth);
            }
        }
        $this->prepareCollapsedBorders($table);
        $spanning = [];
        foreach ($grid['cells'] as ['cell' => $cell, 'c' => $c]) {
            $cmin = $this->minContent($cell);
            $cmax = max($cmin, $this->maxContent($cell));
            $wv = $cell->style->get('width');
            $spec = null;
            if ($wv !== 'auto' && !str_ends_with($wv, '%')) {
                $spec = $cell->style->toPoints($wv, $refWidth);
                if ($spec !== null && strtolower($cell->style->get('box-sizing')) !== 'border-box') {
                    $spec += $cell->horizontalExtras();
                }
            }
            if ($cell->colspan === 1) {
                $min[$c] = max($min[$c], $cmin);
                $max[$c] = max($max[$c], $cmax);
                if ($spec !== null) {
                    $fixed[$c] = max($fixed[$c] ?? 0.0, $spec);
                } elseif (str_ends_with($wv, '%')) {
                    $pct[$c] = max($pct[$c] ?? 0.0, (float) $wv);
                }
            } else {
                $spanning[] = [$c, $cell->colspan, $cmin, $cmax];
            }
        }
        [$hs] = $this->tableSpacing($table);
        foreach ($spanning as [$c, $span, $cmin, $cmax]) {
            $span = min($span, $n - $c);
            $curMin = $hs * ($span - 1);
            $curMax = $hs * ($span - 1);
            for ($i = $c; $i < $c + $span; $i++) {
                $curMin += $min[$i];
                $curMax += $max[$i];
            }
            if ($cmin > $curMin) {
                for ($i = $c; $i < $c + $span; $i++) {
                    $min[$i] += ($cmin - $curMin) / $span;
                }
            }
            if ($cmax > $curMax) {
                for ($i = $c; $i < $c + $span; $i++) {
                    $max[$i] += ($cmax - $curMax) / $span;
                }
            }
        }
        for ($i = 0; $i < $n; $i++) {
            if ($fixed[$i] !== null) {
                $min[$i] = max($min[$i], min($fixed[$i], $min[$i]));
                $max[$i] = max($min[$i], $fixed[$i]);
            }
            $max[$i] = max($max[$i], $min[$i]);
        }
        return ['min' => $min, 'max' => $max, 'fixed' => $fixed, 'pct' => $pct];
    }

    /** Collapsed borders: keep only one of two adjacent cell borders. */
    private function prepareCollapsedBorders(Box $table): void
    {
        $grid = $this->tableGrid($table);
        foreach ($grid['cells'] as ['cell' => $cell]) {
            $this->resolveBoxModel($cell, 0);
        }
        if (!$this->isCollapsed($table)) {
            return;
        }
        $at = [];
        foreach ($grid['cells'] as $e) {
            $at[$e['r']][$e['c']] = $e['cell'];
        }
        foreach ($grid['cells'] as ['cell' => $cell, 'r' => $r, 'c' => $c]) {
            if ($c > 0) {
                $left = $at[$r][$c - 1] ?? null;
                if ($left === null) {
                    for ($k = $c - 1; $k >= 0 && $left === null; $k--) {
                        $left = $at[$r][$k] ?? null;
                    }
                }
                if ($left !== null && $left->border[1] > 0) {
                    $left->border[1] = max($left->border[1], $cell->border[3]);
                    $cell->border[3] = 0.0;
                }
            } elseif ($table->border[3] > 0) {
                $cell->border[3] = 0.0;
            }
            if ($r > 0) {
                $up = null;
                for ($k = $r - 1; $k >= 0 && $up === null; $k--) {
                    $up = $at[$k][$c] ?? null;
                }
                if ($up !== null && $up->border[2] > 0) {
                    $up->border[2] = max($up->border[2], $cell->border[0]);
                    $cell->border[0] = 0.0;
                }
            } elseif ($table->border[0] > 0) {
                $cell->border[0] = 0.0;
            }
            if ($c + $cell->colspan >= $grid['cols'] && $table->border[1] > 0) {
                $cell->border[1] = 0.0;
            }
            if ($r + $cell->rowspan >= count($grid['rows']) && $table->border[2] > 0) {
                $cell->border[2] = 0.0;
            }
        }
    }

    /** Border-box width of an auto-width table. */
    private function tableAutoWidth(Box $table, float $avail): float
    {
        $info = $this->tableColumnInfo($table, $avail);
        [$hs] = $this->tableSpacing($table);
        $n = count($info['min']);
        $extras = $table->horizontalExtras() + $hs * ($n + 1);
        $sumMin = array_sum($info['min']);
        $sumMax = array_sum($info['max']);
        $pctTotal = array_sum(array_map(fn ($p) => $p ?? 0.0, $info['pct']));
        if ($pctTotal > 0) {
            return max($sumMin + $extras, min($avail, max($sumMax + $extras, $avail * min(100, $pctTotal) / 100)));
        }
        return max($sumMin + $extras, min($avail, $sumMax + $extras));
    }

    /** @return list<float> */
    private function distributeColumns(Box $table, float $avail, float $refWidth): array
    {
        $info = $this->tableColumnInfo($table, $refWidth);
        $n = count($info['min']);
        $min = $info['min'];
        $max = $info['max'];
        if (strtolower($table->style->get('table-layout')) === 'fixed' && $table->style->get('width') !== 'auto') {
            $widths = [];
            $known = 0.0;
            $unknown = 0;
            for ($i = 0; $i < $n; $i++) {
                $w = $info['fixed'][$i] ?? ($info['pct'][$i] !== null ? $avail * $info['pct'][$i] / 100 : null);
                $widths[$i] = $w;
                if ($w === null) {
                    $unknown++;
                } else {
                    $known += $w;
                }
            }
            $each = $unknown > 0 ? max(0.0, ($avail - $known) / $unknown) : 0.0;
            return array_map(fn ($w) => $w ?? $each, $widths);
        }
        foreach ($info['pct'] as $i => $p) {
            if ($p !== null) {
                $target = $avail * $p / 100;
                $max[$i] = max($min[$i], $target);
                $min[$i] = max($min[$i], min($target, $max[$i]));
            }
        }
        $sumMin = array_sum($min);
        $sumMax = array_sum($max);
        if ($avail <= $sumMin + self::EPS) {
            $scale = $sumMin > 0 ? $avail / $sumMin : 0;
            return array_map(fn ($v) => $v * $scale, $min);
        }
        if ($avail <= $sumMax) {
            $t = ($avail - $sumMin) / max(self::EPS, $sumMax - $sumMin);
            $out = [];
            for ($i = 0; $i < $n; $i++) {
                $out[$i] = $min[$i] + ($max[$i] - $min[$i]) * $t;
            }
            return $out;
        }
        $extra = $avail - $sumMax;
        $flexible = [];
        for ($i = 0; $i < $n; $i++) {
            if ($info['fixed'][$i] === null && $info['pct'][$i] === null) {
                $flexible[] = $i;
            }
        }
        if (!$flexible) {
            $flexible = range(0, $n - 1);
        }
        $weight = 0.0;
        foreach ($flexible as $i) {
            $weight += $max[$i];
        }
        foreach ($flexible as $i) {
            $max[$i] += $weight > 0 ? $extra * $max[$i] / $weight : $extra / count($flexible);
        }
        return $max;
    }

    private function layoutTable(Box $table, float $x, float $y, float $width): float
    {
        $grid = $this->tableGrid($table);
        [$hs, $vs] = $this->tableSpacing($table);
        $n = $grid['cols'];
        $colW = $this->distributeColumns($table, max(0.0, $width - $hs * ($n + 1)), $width);
        $colX = [];
        $acc = $hs;
        foreach ($colW as $c => $w) {
            $colX[$c] = $acc;
            $acc += $w + $hs;
        }
        $cursor = $y;
        $table->repeated = [];

        // Captions on top (and bottom)
        $bottomCaptions = [];
        foreach ($table->children as $cap) {
            if ($cap->kind !== Box::CAPTION) {
                continue;
            }
            if (strtolower($cap->style->get('caption-side')) === 'bottom') {
                $bottomCaptions[] = $cap;
                continue;
            }
            $this->resolveBoxModel($cap, $width);
            $this->layoutBlock($cap, $x, $width, $cursor + $cap->margin[0]);
            $cursor = $cap->y + $cap->h + $cap->margin[2];
        }

        $rowCount = count($grid['rows']);
        $byRow = [];
        foreach ($grid['cells'] as $e) {
            $byRow[$e['r']][] = $e;
        }

        // Measure cells
        $cellW = fn (array $e) => array_sum(array_slice($colW, $e['c'], $e['cell']->colspan)) + $hs * ($e['cell']->colspan - 1);
        foreach ($grid['cells'] as $e) {
            $this->measureCell($e['cell'], $cellW($e));
        }
        // Row heights
        $rowH = [];
        for ($r = 0; $r < $rowCount; $r++) {
            $h = $grid['rows'][$r]['row']->style->length('height', null) ?? 0.0;
            foreach ($byRow[$r] ?? [] as $e) {
                if ($e['cell']->rowspan === 1) {
                    $h = max($h, $e['cell']->h);
                }
            }
            $rowH[$r] = $h;
        }
        foreach ($grid['cells'] as $e) {
            $span = $e['cell']->rowspan;
            if ($span > 1) {
                $have = $vs * ($span - 1);
                for ($r = $e['r']; $r < $e['r'] + $span; $r++) {
                    $have += $rowH[$r];
                }
                if ($e['cell']->h > $have) {
                    $rowH[$e['r'] + $span - 1] += $e['cell']->h - $have;
                }
            }
        }

        $headerRows = [];
        foreach ($grid['rows'] as $r => $info) {
            if ($info['header']) {
                $headerRows[] = $r;
            }
        }
        $headerHeight = 0.0;
        foreach ($headerRows as $r) {
            $headerHeight += $rowH[$r] + $vs;
        }

        $cursor += $vs;
        $rowTop = [];
        $lastPage = $this->pageIndex($cursor);
        for ($r = 0; $r < $rowCount; $r++) {
            $top = $cursor;
            // Keep a row together with rowspan partners where possible
            $blockH = $rowH[$r];
            $top = $this->fit($top, $blockH);
            $newPage = $this->paginating() && $this->pageIndex($top) > $lastPage;
            if ($newPage && $headerRows && !$grid['rows'][$r]['header'] && $r > max($headerRows)) {
                $top = $this->placeRepeatedHeader($table, $grid, $headerRows, $rowH, $colX, $x, $top, $vs, $hs, $colW);
            }
            $rowTop[$r] = $top;
            $tall = $this->paginating() && $blockH > $this->pageHeight;
            foreach ($byRow[$r] ?? [] as $e) {
                $cell = $e['cell'];
                $h = $vs * ($cell->rowspan - 1);
                for ($k = $r; $k < $r + $cell->rowspan; $k++) {
                    $h += $rowH[$k];
                }
                $cx = $x + $colX[$e['c']];
                if ($tall) {
                    $w = $cellW($e);
                    $saved = $this->floats;
                    $this->floats = [];
                    $borders = $cell->border;
                    $this->resolveBoxModel($cell, $w);
                    $cell->border = $borders;
                    $cell->forcedWidth = $w;
                    $cell->forcedHeight = null;
                    $cell->lines = [];
                    $cell->firstBaseline = $cell->lastBaseline = null;
                    $this->layoutBlock($cell, $cx, $w, $top);
                    $this->floats = $saved;
                    $rowH[$r] = max($rowH[$r], $cell->h);
                } else {
                    $natural = $cell->h;
                    $cell->shift($cx - $cell->x, $top - $cell->y);
                    $cell->h = $h;
                    $this->alignCellContent($cell, $natural);
                }
            }
            $row = $grid['rows'][$r]['row'];
            $row->x = $x;
            $row->y = $top;
            $row->w = $width;
            $row->h = $rowH[$r];
            $cursor = $top + $rowH[$r] + $vs;
            $lastPage = $this->pageIndex($top + $rowH[$r] - self::EPS);
        }
        // Row-group geometry (for backgrounds)
        foreach ($table->children as $group) {
            if ($group->kind !== Box::ROW_GROUP || !$group->children) {
                continue;
            }
            $first = $group->children[0];
            $last = $group->children[count($group->children) - 1];
            $group->x = $x;
            $group->y = $first->y;
            $group->w = $width;
            $group->h = $last->y + $last->h - $first->y;
        }
        foreach ($bottomCaptions as $cap) {
            $this->resolveBoxModel($cap, $width);
            $this->layoutBlock($cap, $x, $width, $cursor + $cap->margin[0]);
            $cursor = $cap->y + $cap->h + $cap->margin[2];
        }
        return $cursor - $y;
    }

    private function measureCell(Box $cell, float $width): void
    {
        $borders = $cell->border;
        $saved = $this->floats;
        $this->floats = [];
        $this->resolveBoxModel($cell, $width);
        $cell->border = $borders;
        $cell->forcedWidth = $width;
        $cell->forcedHeight = null;
        $cell->lines = [];
        $cell->firstBaseline = $cell->lastBaseline = null;
        $this->withoutPagination(fn () => $this->layoutBlock($cell, 0, $width, 0));
        $this->floats = $saved;
    }

    private function alignCellContent(Box $cell, float $natural): void
    {
        $extra = $cell->h - $natural;
        if ($extra <= self::EPS) {
            return;
        }
        $va = strtolower($cell->style->get('vertical-align'));
        $dy = match ($va) {
            'middle' => $extra / 2,
            'bottom' => $extra,
            default => 0.0,
        };
        $this->shiftContent($cell, $dy);
    }

    /**
     * Lay out copies of the header rows at the top of a new page.
     *
     * @param list<int> $headerRows
     * @param list<float> $rowH
     * @param list<float> $colX
     * @param list<float> $colW
     */
    private function placeRepeatedHeader(Box $table, array $grid, array $headerRows, array $rowH, array $colX, float $x, float $top, float $vs, float $hs, array $colW): float
    {
        foreach ($headerRows as $r) {
            $original = $grid['rows'][$r]['row'];
            $clone = $original->deepClone();
            $c = 0;
            foreach ($grid['cells'] as $e) {
                if ($e['r'] !== $r) {
                    continue;
                }
                $cell = $clone->children[$c] ?? null;
                $c++;
                if ($cell === null) {
                    continue;
                }
                $w = array_sum(array_slice($colW, $e['c'], $cell->colspan)) + $hs * ($cell->colspan - 1);
                $cell->border = $e['cell']->border;
                $this->measureCell($cell, $w);
                $natural = $cell->h;
                $cell->shift($x + $colX[$e['c']] - $cell->x, $top - $cell->y);
                $cell->h = $rowH[$r];
                $this->alignCellContent($cell, $natural);
            }
            $clone->x = $x;
            $clone->y = $top;
            $clone->h = $rowH[$r];
            $clone->w = $table->contentWidth();
            $table->repeated[] = $clone;
            $top += $rowH[$r] + $vs;
        }
        return $top;
    }
}
