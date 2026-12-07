<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Html\Layout;

/**
 * Line breaking and inline formatting.
 *
 * @internal used by LayoutEngine
 */
trait InlineLayout {
	/**
	 * Lay out the inline atoms of a block into line boxes.
	 *
	 * @return float content height
	 */
	private function layoutInline( Box $box, float $x, float $y, float $width ) : float {
		$breaks = [];
		$height = $this->layoutLines( $box, $x, $y, $width, $breaks );
		if ( ! $this->paginating() || count( $box->lines ) < 2 ) {
			return $height;
		}
		// orphans/widows: move lines to the next page until every page
		// break inside the block leaves enough lines on both sides.
		$orphans = max( 1, (int) $box->style->get( 'orphans' ) );
		$widows = max( 1, (int) $box->style->get( 'widows' ) );
		for ( $attempt = 0; $attempt < 8; $attempt++ ) {
			$fix = $this->lineBreakFix( $box->lines, $orphans, $widows, $breaks );
			if ( null === $fix ) {
				break;
			}
			$breaks[$fix] = true;
			$height = $this->layoutLines( $box, $x, $y, $width, $breaks );
		}
		return $height;
	}

	/**
	 * Find a line that should start a new page to satisfy orphans and
	 * widows, or null when the current breaks are fine.
	 *
	 * @param list<LineBox> $lines
	 * @param array<int,true> $breaks lines already forced onto a new page
	 */
	private function lineBreakFix( array $lines, int $orphans, int $widows, array $breaks ) : ?int {
		$n = count( $lines );
		$segmentStart = 0;
		for ( $k = 1; $k <= $n; $k++ ) {
			$pageChange = $k < $n && $this->pageIndex( $lines[$k]->y ) !== $this->pageIndex( $lines[$k - 1]->y );
			if ( ! $pageChange ) {
				continue;
			}
			$before = $k - $segmentStart;
			$nextBreak = $n;
			for ( $j = $k + 1; $j < $n; $j++ ) {
				if ( $this->pageIndex( $lines[$j]->y ) !== $this->pageIndex( $lines[$j - 1]->y ) ) {
					$nextBreak = $j;
					break;
				}
			}
			$after = $nextBreak - $k;
			if ( $before < $orphans && 0 === $segmentStart && ! isset( $breaks[0] ) && ! $this->isPageTop( $lines[0]->y ) ) {
				return 0; // too few lines at the bottom: move the whole block
			}
			if ( $after < $widows && $nextBreak === $n ) {
				$move = $k - ( $widows - $after );
				if ( $move - $segmentStart >= $orphans && ! isset( $breaks[$move] ) ) {
					return $move;
				}
				if ( 0 === $segmentStart && ! isset( $breaks[0] ) && ! $this->isPageTop( $lines[0]->y ) && $n <= $this->pageHeightAt( $lines[$k]->y ) / max( 1.0, $lines[0]->height ) ) {
					return 0; // the block is too short to split well
				}
			}
			$segmentStart = $k;
		}
		return null;
	}

	/** @param array<int,true> $breaks line indexes that must start a new page */
	private function layoutLines( Box $box, float $x, float $y, float $width, array $breaks ) : float {
		$atoms = $box->atoms ?? [];
		$box->lines = [];
		$style = $box->style;
		$align = strtolower( $style->get( 'text-align' ) );
		$align = match ( $align ) {
			'start', '-webkit-left', 'left' => 'left',
			'end', '-webkit-right', 'right' => 'right',
			'center', '-webkit-center' => 'center',
			'justify' => 'justify',
			default => 'left',
		};
		$indent = $style->length( 'text-indent', $width ) ?? 0.0;
		$wrap = ! in_array( strtolower( $style->get( 'white-space' ) ), ['nowrap', 'pre'], true );

		// Strut of the block container
		$face = $this->builder->face( $style );
		$size = $style->fontSize;
		$strutA = $face->font->ascent() * $size / 1000;
		$strutD = -$face->font->descent() * $size / 1000;
		$strutL = $style->lineHeight();
		$strutHL = ( $strutL - ( $strutA + $strutD ) ) / 2;
		$strutAbove = $strutA + $strutHL;
		$strutBelow = $strutD + $strutHL;

		$n = count( $atoms );
		$i = 0;
		$lineTop = $y;
		$firstLine = true;
		$guard = 0;
		while ( $i < $n && $guard++ < 100000 ) {
			// Skip collapsible spaces at the start of a line
			while ( $i < $n && InlineAtom::SPACE === $atoms[$i]->type && $this->collapsible( $atoms[$i] ) ) {
				$i++;
			}
			if ( $i >= $n ) {
				break;
			}
			[$lx, $lw] = $this->availableAt( $x, $width, $lineTop, $strutL );
			if ( $firstLine ) {
				$lx += $indent;
				$lw -= $indent;
			}

			$line = [];
			$lineWidth = 0.0;
			$breakAt = -1;        // index into $atoms after which we may break
			$breakCount = 0;      // count($line) at that point
			$forced = false;
			$j = $i;
			while ( $j < $n ) {
				$a = $atoms[$j];
				if ( InlineAtom::BREAK === $a->type ) {
					$line[] = $a;
					$j++;
					$forced = true;
					break;
				}
				if ( InlineAtom::ATOMIC === $a->type ) {
					$this->prepareAtomic( $a, $lw > 0 ? $lw : $width );
					if ( $line ) {
						$breakAt = $j - 1;
						$breakCount = count( $line );
					}
				}
				$aw = $a->width;
				if ( InlineAtom::SPACE === $a->type ) {
					$line[] = $a;
					$lineWidth += $aw;
					if ( $a->breakAfter ) {
						$breakAt = $j;
						$breakCount = count( $line );
					}
					$j++;
					continue;
				}
				if ( $lineWidth + $aw > $lw + self::EPS && self::hasContent( $line ) ) {
					if ( $breakAt >= $i && $wrap ) {
						$line = array_slice( $line, 0, $breakCount );
						$j = $breakAt + 1;
					} elseif ( InlineAtom::WORD === $a->type && $lw - $lineWidth > $a->style->fontSize ) {
						// Break inside the word to avoid overflowing the page.
						$split = $this->splitWord( $a, $lw - $lineWidth );
						if ( null !== $split ) {
							array_splice( $atoms, $j, 1, $split );
							$n = count( $atoms );
							$line[] = $atoms[$j];
							$j++;
						}
					} elseif ( $breakAt >= $i ) {
						$line = array_slice( $line, 0, $breakCount );
						$j = $breakAt + 1;
					}
					break;
				}
				if ( $lineWidth + $aw > $lw + self::EPS && ! self::hasContent( $line ) && InlineAtom::WORD === $a->type && $wrap ) {
					// A single word wider than the line: split it.
					$split = $this->splitWord( $a, max( $lw - $lineWidth, $a->style->fontSize ) );
					if ( null !== $split ) {
						array_splice( $atoms, $j, 1, $split );
						$n = count( $atoms );
						$line[] = $atoms[$j];
						$j++;
						break;
					}
				}
				$line[] = $a;
				$lineWidth += $aw;
				if ( $a->breakAfter || InlineAtom::ATOMIC === $a->type ) {
					$breakAt = $j;
					$breakCount = count( $line );
				}
				$j++;
			}
			if ( $j === $i ) {
				$j++; // safety: always make progress
			}
			$i = $j;
			$isLast = $i >= $n || $forced;
			// Trailing collapsible spaces do not count
			$contentWidth = 0.0;
			$trailing = count( $line );
			while ( $trailing > 0 && InlineAtom::SPACE === $line[$trailing - 1]->type && $this->collapsible( $line[$trailing - 1] ) ) {
				$trailing--;
			}
			if ( $trailing > 0 && InlineAtom::BREAK === $line[$trailing - 1]->type ) {
				// keep
			}
			foreach ( $line as $k => $a ) {
				if ( $k < $trailing && InlineAtom::BREAK !== $a->type ) {
					$contentWidth += $a->width;
				}
			}
			if ( ! self::hasContent( $line ) && ! $forced ) {
				continue;
			}

			// Vertical metrics
			$above = $strutAbove;
			$below = $strutBelow;
			$shifts = [];
			foreach ( $line as $k => $a ) {
				$shift = $this->verticalShift( $a, $style );
				$shifts[$k] = $shift;
				if ( InlineAtom::ATOMIC === $a->type ) {
					$b = $a->box;
					$outerH = $b->h + $b->margin[0] + $b->margin[2];
					$va = strtolower( $a->style->get( 'vertical-align' ) );
					if ( 'middle' === $va ) {
						$xh = $face->font->xHeight() * $size / 1000;
						$aAbove = $outerH / 2 + $xh / 2;
					} elseif ( 'top' === $va || 'text-top' === $va ) {
						$aAbove = $strutAbove;
					} elseif ( 'bottom' === $va || 'text-bottom' === $va ) {
						$aAbove = $outerH - $strutBelow;
					} else {
						$aAbove = null !== $b->lastBaseline && Box::IMAGE !== $b->kind && 'visible' === strtolower( $b->style->get( 'overflow' ) )
							? $b->margin[0] + $b->lastBaseline
							: $outerH;
					}
					$a->ascent = $aAbove;
					$a->descent = $outerH - $aAbove;
					$above = max( $above, $aAbove + $shift );
					$below = max( $below, $outerH - $aAbove - $shift );
					continue;
				}
				if ( InlineAtom::OPEN === $a->type || InlineAtom::CLOSE === $a->type ) {
					continue;
				}
				$L = $a->style->lineHeight();
				$hl = ( $L - ( $a->ascent + $a->descent ) ) / 2;
				$above = max( $above, $a->ascent + $hl + $shift );
				$below = max( $below, $a->descent + $hl - $shift );
			}
			$height = $above + $below;
			$top = isset( $breaks[count( $box->lines )] ) && ! $this->isPageTop( $lineTop )
				? $this->nextPageStart( $lineTop )
				: $this->fit( $lineTop, $height );
			if ( $top !== $lineTop ) {
				$lineTop = $top;
				[$lx2, $lw2] = $this->availableAt( $x, $width, $lineTop, $height );
				$lx = $lx2 + ( $firstLine ? $indent : 0 );
				$lw = $lw2 - ( $firstLine ? $indent : 0 );
			}

			// Horizontal alignment
			$free = $lw - $contentWidth;
			$offset = 0.0;
			$extraPerSpace = 0.0;
			$lineAlign = $isLast && 'justify' === $align ? strtolower( $style->get( 'text-align-last' ) ) : $align;
			if ( 'auto' === $lineAlign || 'start' === $lineAlign ) {
				$lineAlign = 'left';
			}
			if ( 'justify' === $lineAlign && $free > 0 ) {
				$spaces = 0;
				foreach ( $line as $k => $a ) {
					if ( $k < $trailing && InlineAtom::SPACE === $a->type && $k > 0 ) {
						$spaces++;
					}
				}
				if ( $spaces > 0 ) {
					$extraPerSpace = $free / $spaces;
				}
			} elseif ( 'center' === $lineAlign ) {
				$offset = $free / 2;
			} elseif ( 'right' === $lineAlign || 'end' === $lineAlign ) {
				$offset = $free;
			}
			$offset = max( $offset, 'left' === $lineAlign ? 0 : -INF );

			$lb = new LineBox( $lx, $lineTop, $lw );
			$lb->height = $height;
			$lb->baseline = $lineTop + $above;
			$cx = $lx + $offset;
			foreach ( $line as $k => $a ) {
				if ( InlineAtom::BREAK === $a->type ) {
					continue;
				}
				$w = $a->width;
				if ( $k >= $trailing ) {
					$w = 0.0; // trailing spaces collapse
				}
				if ( InlineAtom::SPACE === $a->type && $extraPerSpace > 0 && $k < $trailing && $k > 0 ) {
					$w += $extraPerSpace;
				}
				$lb->fragments[] = ['atom' => $a, 'x' => $cx, 'w' => $w, 'shift' => $shifts[$k] ?? 0.0];
				if ( InlineAtom::ATOMIC === $a->type && null !== $a->box ) {
					$b = $a->box;
					$boxTop = $lb->baseline - $shifts[$k] - $a->ascent + $b->margin[0];
					$b->shift( $cx + $b->margin[3] - $b->x, $boxTop - $b->y );
				}
				$cx += $w;
			}
			$box->lines[] = $lb;
			$lineTop += $height;
			$firstLine = false;
		}
		return $lineTop - $y;
	}

	private function collapsible( InlineAtom $a ) : bool {
		return ! in_array( strtolower( $a->style->get( 'white-space' ) ), ['pre', 'pre-wrap', 'break-spaces'], true );
	}

	/** @param list<InlineAtom> $line */
	private static function hasContent( array $line ) : bool {
		foreach ( $line as $a ) {
			if ( InlineAtom::WORD === $a->type || InlineAtom::ATOMIC === $a->type ) {
				return true;
			}
			if ( InlineAtom::SPACE === $a->type && ! in_array( strtolower( $a->style->get( 'white-space' ) ), ['normal', 'nowrap', 'pre-line'], true ) ) {
				return true;
			}
		}
		return false;
	}

	/** Baseline shift (positive = up) for vertical-align. */
	private function verticalShift( InlineAtom $a, \Callismart\PhpPdf\Html\Css\ComputedStyle $blockStyle ) : float {
		$va = strtolower( $a->style->get( 'vertical-align' ) );
		if ( 'baseline' === $va || '' === $va || 'middle' === $va || 'top' === $va || 'bottom' === $va ) {
			// Inherit shifts from enclosing spans
			$shift = 0.0;
			foreach ( $a->spans as $span ) {
				$shift += $this->spanShift( $span->style );
			}
			return $shift;
		}
		$shift = 0.0;
		foreach ( $a->spans as $span ) {
			if ( $span->style !== $a->style ) {
				$shift += $this->spanShift( $span->style );
			}
		}
		return $shift + $this->spanShift( $a->style );
	}

	private function spanShift( \Callismart\PhpPdf\Html\Css\ComputedStyle $s ) : float {
		$va = strtolower( $s->get( 'vertical-align' ) );
		$parentSize = $s->parent?->fontSize ?? $s->fontSize;
		return match ( $va ) {
			'super' => $parentSize * 0.34,
			'sub' => -$parentSize * 0.2,
			'baseline', 'middle', 'top', 'bottom', 'text-top', 'text-bottom', '' => 0.0,
			default => ( function () use ( $s, $va ) {
				$v = $s->toPoints( $va, $s->lineHeight() );
				return $v ?? 0.0;
			} )(),
		};
	}

	/**
	 * Split a word so that the first part fits in $avail.
	 *
	 * @return list<InlineAtom>|null
	 */
	private function splitWord( InlineAtom $a, float $avail ) : ?array {
		$chars = mb_str_split( $a->text );
		if ( count( $chars ) < 2 ) {
			return null;
		}
		[$face] = [$a->runs[0][1]];
		$size = $a->style->fontSize;
		$ls = $a->style->letterSpacing();
		$part = '';
		$w = 0.0;
		foreach ( $chars as $ch ) {
			$cw = $face->width( $ch, $size, $ls );
			if ( '' !== $part && $w + $cw > $avail ) {
				break;
			}
			$part .= $ch;
			$w += $cw;
		}
		$rest = mb_substr( $a->text, mb_strlen( $part ) );
		if ( '' === $rest || '' === $part ) {
			return null;
		}
		$make = function ( string $text, bool $breakAfter ) use ( $a, $size, $ls ) : InlineAtom {
			$n = clone $a;
			$n->text = $text;
			$fallbacks = count( $a->runs ) > 1;
			$n->runs = $fallbacks ? BoxBuilder::splitRuns( $text, $a->runs[0][1], array_map( fn ( $r ) => $r[1], array_slice( $a->runs, 1 ) ) ) : [[$text, $a->runs[0][1]]];
			$n->width = 0;
			foreach ( $n->runs as [$t, $f] ) {
				$n->width += $f->width( $t, $size, $ls );
			}
			$n->breakAfter = $breakAfter;
			return $n;
		};
		return [$make( $part, true ), $make( $rest, $a->breakAfter )];
	}

	/** Lay out an atomic inline box and set the atom width (margin box). */
	private function prepareAtomic( InlineAtom $a, float $avail ) : void {
		$b = $a->box;
		if ( null === $b ) {
			return;
		}
		$this->layoutDetached( $b, $avail );
		$a->width = $b->w + $b->margin[1] + $b->margin[3];
	}
}
