<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Html\Layout;

use Callismart\PhpPdf\Text\Bidi;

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
		$this->resolveBidi( $box );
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

	/**
	 * Resolve the bidi embedding level of the inline content of a block
	 * (once): words that change direction inside are split, and every
	 * atom gets its level. Skipped for left-to-right text without
	 * right-to-left characters or bidi controls.
	 */
	private function resolveBidi( Box $box ) : void {
		if ( $box->bidiResolved ) {
			return;
		}
		$box->bidiResolved = true;
		$atoms = $box->atoms ?? [];
		$style = $box->style;
		$rtl = 'rtl' === strtolower( $style->get( 'direction' ) );
		$plaintext = 'plaintext' === strtolower( $style->get( 'unicode-bidi' ) );
		$needed = $rtl;
		foreach ( $atoms as $a ) {
			if ( $needed ) {
				break;
			}
			$needed = '' !== $a->bidi || ( InlineAtom::WORD === $a->type && Bidi::hasRtl( $a->text ) );
		}
		if ( ! $needed ) {
			return;
		}

		// the paragraph as code points; atoms map to [start, length]
		$cps = [];
		$map = [];
		foreach ( $atoms as $i => $a ) {
			$start = count( $cps );
			switch ( $a->type ) {
				case InlineAtom::WORD:
					foreach ( mb_str_split( $a->text, 1, 'UTF-8' ) as $ch ) {
						$cps[] = mb_ord( $ch, 'UTF-8' );
					}
					break;
				case InlineAtom::SPACE:
					$cps[] = 0x20;
					break;
				case InlineAtom::BREAK:
					$cps[] = 0x2029;
					break;
				case InlineAtom::ATOMIC:
					$cps[] = 0xFFFC;
					break;
				default:
					foreach ( mb_str_split( $a->bidi, 1, 'UTF-8' ) as $ch ) {
						$cps[] = mb_ord( $ch, 'UTF-8' );
					}
			}
			$map[$i] = [$start, count( $cps ) - $start];
		}
		[$level, $levels] = Bidi::resolve( $cps, $plaintext ? null : ( $rtl ? 1 : 0 ) );
		$box->bidiLevel = $level;

		$out = [];
		foreach ( $atoms as $i => $a ) {
			[$start, $length] = $map[$i];
			if ( InlineAtom::WORD !== $a->type || $length < 2 ) {
				$l = $length > 0 ? $levels[$start] : Bidi::REMOVED;
				$a->level = Bidi::REMOVED === $l ? -1 : $l;
				$out[] = $a;
				continue;
			}
			// split a word where its level changes ("word." in right-to-left text)
			$chars = mb_str_split( $a->text, 1, 'UTF-8' );
			$parts = [];
			$prev = null;
			foreach ( $chars as $k => $ch ) {
				$l = $levels[$start + $k];
				if ( Bidi::REMOVED === $l ) {
					$l = $prev ?? $level;
				}
				if ( $l !== $prev ) {
					$parts[] = ['', $l];
					$prev = $l;
				}
				$parts[count( $parts ) - 1][0] .= $ch;
			}
			if ( 1 === count( $parts ) ) {
				$a->level = $parts[0][1];
				$out[] = $a;
				continue;
			}
			foreach ( $parts as $n => [$text, $l] ) {
				$part = $this->wordPart( $a, $text, $n === count( $parts ) - 1 && $a->breakAfter );
				$part->level = $l;
				$out[] = $part;
			}
		}
		// element edges stay next to their content
		$n = count( $out );
		for ( $i = 0; $i < $n; $i++ ) {
			if ( -1 !== $out[$i]->level ) {
				continue;
			}
			$near = $level;
			$step = InlineAtom::CLOSE === $out[$i]->type ? -1 : 1;
			for ( $j = $i + $step; $j >= 0 && $j < $n; $j += $step ) {
				if ( -1 !== $out[$j]->level && InlineAtom::OPEN !== $out[$j]->type && InlineAtom::CLOSE !== $out[$j]->type ) {
					$near = $out[$j]->level;
					break;
				}
			}
			$out[$i]->level = $near;
		}
		$box->atoms = $out;
	}

	/** @param array<int,true> $breaks line indexes that must start a new page */
	private function layoutLines( Box $box, float $x, float $y, float $width, array $breaks ) : float {
		$atoms = $box->atoms ?? [];
		$box->lines = [];
		$style = $box->style;
		$rtl = null !== $box->bidiLevel ? 1 === $box->bidiLevel : 'rtl' === strtolower( $style->get( 'direction' ) );
		$align = strtolower( $style->get( 'text-align' ) );
		$align = match ( $align ) {
			'start' => $rtl ? 'right' : 'left',
			'end' => $rtl ? 'left' : 'right',
			'-webkit-left', 'left' => 'left',
			'-webkit-right', 'right' => 'right',
			'center', '-webkit-center' => 'center',
			'justify' => 'justify',
			default => $rtl ? 'right' : 'left',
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
				$lx += $rtl ? 0 : $indent; // the indent is on the start side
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
				$lx = $lx2 + ( $firstLine && ! $rtl ? $indent : 0 );
				$lw = $lw2 - ( $firstLine ? $indent : 0 );
			}

			// Horizontal alignment
			$free = $lw - $contentWidth;
			$offset = 0.0;
			$extraPerSpace = 0.0;
			$lineAlign = $isLast && 'justify' === $align ? strtolower( $style->get( 'text-align-last' ) ) : $align;
			$lineAlign = match ( $lineAlign ) {
				'auto', 'start' => $rtl ? 'right' : 'left',
				'end' => $rtl ? 'left' : 'right',
				default => $lineAlign,
			};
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
			$order = array_keys( $line );
			if ( null !== $box->bidiLevel ) {
				// display order (UAX #9 L1, L2): trailing spaces take the paragraph level
				$levels = [];
				foreach ( $line as $k => $a ) {
					$levels[$k] = $k >= $trailing || InlineAtom::BREAK === $a->type ? $box->bidiLevel : $a->level;
				}
				$order = Bidi::reorder( $levels );
			}
			foreach ( $order as $k ) {
				$a = $line[$k];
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
		return [$this->wordPart( $a, $part, true ), $this->wordPart( $a, $rest, $a->breakAfter )];
	}

	/** A copy of a word atom holding part of its text. */
	private function wordPart( InlineAtom $a, string $text, bool $breakAfter ) : InlineAtom {
		$size = $a->style->fontSize;
		$ls = $a->style->letterSpacing();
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
