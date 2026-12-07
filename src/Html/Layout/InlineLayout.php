<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html\Layout;

/**
 * Line breaking and inline formatting.
 *
 * @internal used by LayoutEngine
 */
trait InlineLayout
{
    /**
     * Lay out the inline atoms of a block into line boxes.
     *
     * @return float content height
     */
    private function layoutInline(Box $box, float $x, float $y, float $width): float
    {
        $atoms = $box->atoms ?? [];
        $box->lines = [];
        $style = $box->style;
        $align = strtolower($style->get('text-align'));
        $align = match ($align) {
            'start', '-webkit-left', 'left' => 'left',
            'end', '-webkit-right', 'right' => 'right',
            'center', '-webkit-center' => 'center',
            'justify' => 'justify',
            default => 'left',
        };
        $indent = $style->length('text-indent', $width) ?? 0.0;
        $wrap = !in_array(strtolower($style->get('white-space')), ['nowrap', 'pre'], true);

        // Strut of the block container
        $face = $this->builder->face($style);
        $size = $style->fontSize;
        $strutA = $face->font->ascent() * $size / 1000;
        $strutD = -$face->font->descent() * $size / 1000;
        $strutL = $style->lineHeight();
        $strutHL = ($strutL - ($strutA + $strutD)) / 2;
        $strutAbove = $strutA + $strutHL;
        $strutBelow = $strutD + $strutHL;

        $n = count($atoms);
        $i = 0;
        $lineTop = $y;
        $firstLine = true;
        $guard = 0;
        while ($i < $n && $guard++ < 100000) {
            // Skip collapsible spaces at the start of a line
            while ($i < $n && $atoms[$i]->type === InlineAtom::SPACE && $this->collapsible($atoms[$i])) {
                $i++;
            }
            if ($i >= $n) {
                break;
            }
            [$lx, $lw] = $this->availableAt($x, $width, $lineTop, $strutL);
            if ($firstLine) {
                $lx += $indent;
                $lw -= $indent;
            }

            $line = [];
            $lineWidth = 0.0;
            $breakAt = -1;        // index into $atoms after which we may break
            $breakCount = 0;      // count($line) at that point
            $forced = false;
            $j = $i;
            while ($j < $n) {
                $a = $atoms[$j];
                if ($a->type === InlineAtom::BREAK) {
                    $line[] = $a;
                    $j++;
                    $forced = true;
                    break;
                }
                if ($a->type === InlineAtom::ATOMIC) {
                    $this->prepareAtomic($a, $lw > 0 ? $lw : $width);
                    if ($line) {
                        $breakAt = $j - 1;
                        $breakCount = count($line);
                    }
                }
                $aw = $a->width;
                if ($a->type === InlineAtom::SPACE) {
                    $line[] = $a;
                    $lineWidth += $aw;
                    if ($a->breakAfter) {
                        $breakAt = $j;
                        $breakCount = count($line);
                    }
                    $j++;
                    continue;
                }
                if ($lineWidth + $aw > $lw + self::EPS && self::hasContent($line)) {
                    if ($breakAt >= $i && $wrap) {
                        $line = array_slice($line, 0, $breakCount);
                        $j = $breakAt + 1;
                    } elseif ($a->type === InlineAtom::WORD && $lw - $lineWidth > $a->style->fontSize) {
                        // Break inside the word to avoid overflowing the page.
                        $split = $this->splitWord($a, $lw - $lineWidth);
                        if ($split !== null) {
                            array_splice($atoms, $j, 1, $split);
                            $n = count($atoms);
                            $line[] = $atoms[$j];
                            $j++;
                        }
                    } elseif ($breakAt >= $i) {
                        $line = array_slice($line, 0, $breakCount);
                        $j = $breakAt + 1;
                    }
                    break;
                }
                if ($lineWidth + $aw > $lw + self::EPS && !self::hasContent($line) && $a->type === InlineAtom::WORD && $wrap) {
                    // A single word wider than the line: split it.
                    $split = $this->splitWord($a, max($lw - $lineWidth, $a->style->fontSize));
                    if ($split !== null) {
                        array_splice($atoms, $j, 1, $split);
                        $n = count($atoms);
                        $line[] = $atoms[$j];
                        $j++;
                        break;
                    }
                }
                $line[] = $a;
                $lineWidth += $aw;
                if ($a->breakAfter || $a->type === InlineAtom::ATOMIC) {
                    $breakAt = $j;
                    $breakCount = count($line);
                }
                $j++;
            }
            if ($j === $i) {
                $j++; // safety: always make progress
            }
            $i = $j;
            $isLast = $i >= $n || $forced;
            // Trailing collapsible spaces do not count
            $contentWidth = 0.0;
            $trailing = count($line);
            while ($trailing > 0 && $line[$trailing - 1]->type === InlineAtom::SPACE && $this->collapsible($line[$trailing - 1])) {
                $trailing--;
            }
            if ($trailing > 0 && $line[$trailing - 1]->type === InlineAtom::BREAK) {
                // keep
            }
            foreach ($line as $k => $a) {
                if ($k < $trailing && $a->type !== InlineAtom::BREAK) {
                    $contentWidth += $a->width;
                }
            }
            if (!self::hasContent($line) && !$forced) {
                continue;
            }

            // Vertical metrics
            $above = $strutAbove;
            $below = $strutBelow;
            $shifts = [];
            foreach ($line as $k => $a) {
                $shift = $this->verticalShift($a, $style);
                $shifts[$k] = $shift;
                if ($a->type === InlineAtom::ATOMIC) {
                    $b = $a->box;
                    $outerH = $b->h + $b->margin[0] + $b->margin[2];
                    $va = strtolower($a->style->get('vertical-align'));
                    if ($va === 'middle') {
                        $xh = $face->font->xHeight() * $size / 1000;
                        $aAbove = $outerH / 2 + $xh / 2;
                    } elseif ($va === 'top' || $va === 'text-top') {
                        $aAbove = $strutAbove;
                    } elseif ($va === 'bottom' || $va === 'text-bottom') {
                        $aAbove = $outerH - $strutBelow;
                    } else {
                        $aAbove = $b->lastBaseline !== null && $b->kind !== Box::IMAGE && strtolower($b->style->get('overflow')) === 'visible'
                            ? $b->margin[0] + $b->lastBaseline
                            : $outerH;
                    }
                    $a->ascent = $aAbove;
                    $a->descent = $outerH - $aAbove;
                    $above = max($above, $aAbove + $shift);
                    $below = max($below, $outerH - $aAbove - $shift);
                    continue;
                }
                if ($a->type === InlineAtom::OPEN || $a->type === InlineAtom::CLOSE) {
                    continue;
                }
                $L = $a->style->lineHeight();
                $hl = ($L - ($a->ascent + $a->descent)) / 2;
                $above = max($above, $a->ascent + $hl + $shift);
                $below = max($below, $a->descent + $hl - $shift);
            }
            $height = $above + $below;
            $top = $this->fit($lineTop, $height);
            if ($top !== $lineTop) {
                $lineTop = $top;
                [$lx2, $lw2] = $this->availableAt($x, $width, $lineTop, $height);
                $lx = $lx2 + ($firstLine ? $indent : 0);
                $lw = $lw2 - ($firstLine ? $indent : 0);
            }

            // Horizontal alignment
            $free = $lw - $contentWidth;
            $offset = 0.0;
            $extraPerSpace = 0.0;
            $lineAlign = $isLast && $align === 'justify' ? strtolower($style->get('text-align-last')) : $align;
            if ($lineAlign === 'auto' || $lineAlign === 'start') {
                $lineAlign = 'left';
            }
            if ($lineAlign === 'justify' && $free > 0) {
                $spaces = 0;
                foreach ($line as $k => $a) {
                    if ($k < $trailing && $a->type === InlineAtom::SPACE && $k > 0) {
                        $spaces++;
                    }
                }
                if ($spaces > 0) {
                    $extraPerSpace = $free / $spaces;
                }
            } elseif ($lineAlign === 'center') {
                $offset = $free / 2;
            } elseif ($lineAlign === 'right' || $lineAlign === 'end') {
                $offset = $free;
            }
            $offset = max($offset, $lineAlign === 'left' ? 0 : -INF);

            $lb = new LineBox($lx, $lineTop, $lw);
            $lb->height = $height;
            $lb->baseline = $lineTop + $above;
            $cx = $lx + $offset;
            foreach ($line as $k => $a) {
                if ($a->type === InlineAtom::BREAK) {
                    continue;
                }
                $w = $a->width;
                if ($k >= $trailing) {
                    $w = 0.0; // trailing spaces collapse
                }
                if ($a->type === InlineAtom::SPACE && $extraPerSpace > 0 && $k < $trailing && $k > 0) {
                    $w += $extraPerSpace;
                }
                $lb->fragments[] = ['atom' => $a, 'x' => $cx, 'w' => $w, 'shift' => $shifts[$k] ?? 0.0];
                if ($a->type === InlineAtom::ATOMIC && $a->box !== null) {
                    $b = $a->box;
                    $boxTop = $lb->baseline - $shifts[$k] - $a->ascent + $b->margin[0];
                    $b->shift($cx + $b->margin[3] - $b->x, $boxTop - $b->y);
                }
                $cx += $w;
            }
            $box->lines[] = $lb;
            $lineTop += $height;
            $firstLine = false;
        }
        return $lineTop - $y;
    }

    private function collapsible(InlineAtom $a): bool
    {
        return !in_array(strtolower($a->style->get('white-space')), ['pre', 'pre-wrap', 'break-spaces'], true);
    }

    /** @param list<InlineAtom> $line */
    private static function hasContent(array $line): bool
    {
        foreach ($line as $a) {
            if ($a->type === InlineAtom::WORD || $a->type === InlineAtom::ATOMIC) {
                return true;
            }
            if ($a->type === InlineAtom::SPACE && !in_array(strtolower($a->style->get('white-space')), ['normal', 'nowrap', 'pre-line'], true)) {
                return true;
            }
        }
        return false;
    }

    /** Baseline shift (positive = up) for vertical-align. */
    private function verticalShift(InlineAtom $a, \Callismart\PhpPdf\Html\Css\ComputedStyle $blockStyle): float
    {
        $va = strtolower($a->style->get('vertical-align'));
        if ($va === 'baseline' || $va === '' || $va === 'middle' || $va === 'top' || $va === 'bottom') {
            // Inherit shifts from enclosing spans
            $shift = 0.0;
            foreach ($a->spans as $span) {
                $shift += $this->spanShift($span->style);
            }
            return $shift;
        }
        $shift = 0.0;
        foreach ($a->spans as $span) {
            if ($span->style !== $a->style) {
                $shift += $this->spanShift($span->style);
            }
        }
        return $shift + $this->spanShift($a->style);
    }

    private function spanShift(\Callismart\PhpPdf\Html\Css\ComputedStyle $s): float
    {
        $va = strtolower($s->get('vertical-align'));
        $parentSize = $s->parent?->fontSize ?? $s->fontSize;
        return match ($va) {
            'super' => $parentSize * 0.34,
            'sub' => -$parentSize * 0.2,
            'baseline', 'middle', 'top', 'bottom', 'text-top', 'text-bottom', '' => 0.0,
            default => (function () use ($s, $va) {
                $v = $s->toPoints($va, $s->lineHeight());
                return $v ?? 0.0;
            })(),
        };
    }

    /**
     * Split a word so that the first part fits in $avail.
     *
     * @return list<InlineAtom>|null
     */
    private function splitWord(InlineAtom $a, float $avail): ?array
    {
        $chars = mb_str_split($a->text);
        if (count($chars) < 2) {
            return null;
        }
        [$face] = [$a->runs[0][1]];
        $size = $a->style->fontSize;
        $ls = $a->style->letterSpacing();
        $part = '';
        $w = 0.0;
        foreach ($chars as $ch) {
            $cw = $face->width($ch, $size, $ls);
            if ($part !== '' && $w + $cw > $avail) {
                break;
            }
            $part .= $ch;
            $w += $cw;
        }
        $rest = mb_substr($a->text, mb_strlen($part));
        if ($rest === '' || $part === '') {
            return null;
        }
        $make = function (string $text, bool $breakAfter) use ($a, $size, $ls): InlineAtom {
            $n = clone $a;
            $n->text = $text;
            $fallbacks = count($a->runs) > 1;
            $n->runs = $fallbacks ? BoxBuilder::splitRuns($text, $a->runs[0][1], array_map(fn ($r) => $r[1], array_slice($a->runs, 1))) : [[$text, $a->runs[0][1]]];
            $n->width = 0;
            foreach ($n->runs as [$t, $f]) {
                $n->width += $f->width($t, $size, $ls);
            }
            $n->breakAfter = $breakAfter;
            return $n;
        };
        return [$make($part, true), $make($rest, $a->breakAfter)];
    }

    /** Lay out an atomic inline box and set the atom width (margin box). */
    private function prepareAtomic(InlineAtom $a, float $avail): void
    {
        $b = $a->box;
        if ($b === null) {
            return;
        }
        $this->layoutDetached($b, $avail);
        $a->width = $b->w + $b->margin[1] + $b->margin[3];
    }
}
