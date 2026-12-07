<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Html\Layout;

use Callismart\PhpPdf\Html\Css\ComputedStyle;
use Callismart\PhpPdf\Html\Css\CssParser;

/**
 * Lays out the box tree in continuous "flow" coordinates.
 *
 * Pagination is integrated: line boxes, table rows, flex lines, grid rows
 * and unbreakable blocks that would straddle a page boundary are pushed to
 * the next page, and forced breaks (break-before/after: page) jump to the
 * next page. Page n covers flow y in [n * pageHeight, (n + 1) * pageHeight).
 */
final class LayoutEngine {
	use InlineLayout;
	use FlexLayout;
	use GridLayout;
	use TableLayout;
	use IntrinsicSizing;

	private const EPS = 0.01;

	/** @var list<array{string,float,float,float,float}> floats of the current BFC: side, x1, x2, y1, y2 */
	private array $floats = [];
	private int $noPaginate = 0;
	/** @var list<Box> stack of containing blocks for absolutely positioned boxes */
	private array $cbStack = [];
	/** @var array<int,Box> */
	public array $fixedBoxes = [];
	/** Highest flow y reached (for page counting). */
	public float $maxY = 0;
	/** @var list<float> flow y positions of forced page breaks (start of new page) */
	public array $forcedBreaks = [];
	/** @var array<int,true> page indexes left empty by left/right breaks */
	public array $blankPages = [];
	/** Document page number of the first page of this flow (for left/right breaks). */
	public int $firstPageNumber = 1;
	/** Bottom of the lowest content (lines, images, tables…) placed so far. */
	private float $contentBottom = -1.0;
	private ?PageFlow $flow = null;

	public function __construct(
		public readonly BoxBuilder $builder,
		public readonly float $pageHeight,
		public readonly float $pageWidth,
		private bool $paginate = true,
	) {
		$this->sizeCache = new \WeakMap();
	}

	// ------------------------------------------------------------------
	// Pagination helpers
	// ------------------------------------------------------------------

	public function paginating() : bool {
		return $this->paginate && 0 === $this->noPaginate && $this->pageHeight > 0;
	}

	/** How the flow maps onto pages; uniform pages unless the renderer set one. */
	public function flow() : PageFlow {
		return $this->flow ??= PageFlow::uniform( $this->pageHeight > 0 ? $this->pageHeight : PHP_FLOAT_MAX );
	}

	public function setFlow( PageFlow $flow ) : void {
		$this->flow = $flow;
	}

	public function pageIndex( float $y ) : int {
		return $this->pageHeight > 0 ? $this->flow()->index( $y + self::EPS ) : 0;
	}

	/** Content height of the page containing $y. */
	public function pageHeightAt( float $y ) : float {
		return $this->pageHeight > 0 ? $this->flow()->height( $this->pageIndex( $y ) ) : 0.0;
	}

	public function nextPageStart( float $y ) : float {
		return $this->flow()->start( $this->pageIndex( $y ) + 1 );
	}

	public function isPageTop( float $y ) : bool {
		if ( $this->pageHeight <= 0 ) {
			return $y <= self::EPS;
		}
		return $y - $this->flow()->start( $this->pageIndex( $y ) ) <= self::EPS;
	}

	/** Return the y at which a block of height $h starting at $y should be placed. */
	public function fit( float $y, float $h ) : float {
		if ( ! $this->paginating() || $h <= 0 ) {
			return $y;
		}
		$end = $this->nextPageStart( $y );
		if ( $y + $h <= $end + self::EPS ) {
			return $y;
		}
		// Too tall for the next page too: leave it where it is and let it split.
		if ( $h > $this->flow()->height( $this->pageIndex( $end ) ) + self::EPS ) {
			return $y;
		}
		return $end;
	}

	/**
	 * Start a new page after flow position $y. For left/right/recto/verso
	 * breaks an empty page is inserted when needed so the content starts
	 * on that side. Page 1 is a right-hand (recto) page.
	 */
	public function forceBreak( float $y, string $kind ) : float {
		$start = $this->nextPageStart( $y );
		if ( ! $this->onSide( $start, $kind ) ) {
			$index = $this->pageIndex( $start );
			$this->blankPages[$index] = true;
			$start = $this->flow()->start( $index + 1 );
		}
		$this->forcedBreaks[] = $start;
		return $start;
	}

	/** Whether the page containing $y satisfies a left/right break value. */
	private function onSide( float $y, string $kind ) : bool {
		$right = 1 === ( $this->firstPageNumber + $this->pageIndex( $y ) ) % 2;
		return match ( $kind ) {
			'right', 'recto' => $right,
			'left', 'verso' => ! $right,
			default => true,
		};
	}

	/** @template T @param \Closure(): T $fn @return T */
	public function withoutPagination( \Closure $fn ) : mixed {
		$this->noPaginate++;
		try {
			return $fn();
		} finally {
			$this->noPaginate--;
		}
	}

	// ------------------------------------------------------------------
	// Entry point
	// ------------------------------------------------------------------

	/** Lay out the root box at the given width. Returns the content height. */
	public function layoutRoot( Box $root, float $width, float $y = 0.0 ) : float {
		$this->floats = [];
		$this->resolveBoxModel( $root, $width );
		$root->collapsedTop = $root->margin[0];
		$this->cbStack = [$root];
		$this->layoutBlock( $root, 0, $width, $y + $root->margin[0] );
		$this->layoutAbsolutes( $root, true );
		$this->cbStack = [];
		$end = $root->y + $root->h + $root->margin[2];
		foreach ( $this->floats as $f ) {
			$end = max( $end, $f[4] );
		}
		$this->maxY = max( $this->maxY, $end );
		$this->computeExtents( $root );
		return $end;
	}

	// ------------------------------------------------------------------
	// Box model
	// ------------------------------------------------------------------

	/** Resolve margins, borders and paddings against the containing block width. */
	public function resolveBoxModel( Box $box, float $cbWidth ) : void {
		$s = $box->style;
		$sides = ['top', 'right', 'bottom', 'left'];
		foreach ( $sides as $i => $side ) {
			$box->margin[$i] = $s->length( "margin-{$side}", $cbWidth ) ?? 0.0;
			$box->padding[$i] = max( 0.0, $s->length( "padding-{$side}", $cbWidth ) ?? 0.0 );
			$box->border[$i] = $s->borderWidth( $side );
		}
		if ( Box::TABLE === $box->kind && 'collapse' === strtolower( $s->get( 'border-collapse' ) ) ) {
			$box->padding = [0, 0, 0, 0];
		}
	}

	public function isBfcRoot( Box $box, ?Box $parent = null ) : bool {
		if ( Box::BLOCK !== $box->kind || $box->inline || $box->isFloat() || $box->isOutOfFlow() ) {
			return true;
		}
		if ( null !== $parent && in_array( $parent->kind, [Box::FLEX, Box::GRID], true ) ) {
			return true;
		}
		$ov = strtolower( $box->style->get( 'overflow' ) );
		return ! in_array( $ov, ['visible', 'clip'], true ) || 'flow-root' === $box->style->display()
			|| 'html' === $box->tag() || Box::CELL === $box->kind;
	}

	private static function collapse( float $a, float $b ) : float {
		if ( $a >= 0 && $b >= 0 ) {
			return max( $a, $b );
		}
		if ( $a < 0 && $b < 0 ) {
			return min( $a, $b );
		}
		return $a + $b;
	}

	/** First in-flow block child, if margins can collapse through it. */
	private function firstFlowChild( Box $box ) : ?Box {
		foreach ( $box->children as $c ) {
			if ( ! $c->isOutOfFlow() && ! $c->isFloat() ) {
				return $c;
			}
			if ( $c->isFloat() ) {
				return null;
			}
		}
		return null;
	}

	private function canCollapseTop( Box $box ) : bool {
		return Box::BLOCK === $box->kind && null === $box->atoms && 0 == $box->border[0] && 0 == $box->padding[0]
			&& ! $this->isBfcRoot( $box ) && ! $box->listItem;
	}

	private function canCollapseBottom( Box $box ) : bool {
		return Box::BLOCK === $box->kind && null === $box->atoms && 0 == $box->border[2] && 0 == $box->padding[2]
			&& ! $this->isBfcRoot( $box ) && 'auto' === $box->style->get( 'height' ) && 'auto' === $box->style->get( 'min-height' );
	}

	/** Top margin after collapsing with first descendants (box model must be resolved). */
	private function collapsedTopMargin( Box $box, float $cbWidth ) : float {
		$m = $box->margin[0];
		if ( ! $this->canCollapseTop( $box ) ) {
			return $m;
		}
		$child = $this->firstFlowChild( $box );
		if ( null === $child ) {
			return $m;
		}
		$this->resolveBoxModel( $child, $cbWidth );
		if ( 'none' !== strtolower( $child->style->get( 'clear' ) ) ) {
			return $m;
		}
		return self::collapse( $m, $this->collapsedTopMargin( $child, $cbWidth ) );
	}

	// ------------------------------------------------------------------
	// Block layout
	// ------------------------------------------------------------------

	/**
	 * Lay out a block-level box whose border-box top is at $top.
	 * Box model must be resolved; the left margin is applied here.
	 */
	public function layoutBlock( Box $box, float $cbX, float $cbWidth, float $top, bool $topAbsorbed = false ) : void {
		$s = $box->style;
		$extrasH = $box->horizontalExtras();
		$borderBox = 'border-box' === strtolower( $s->get( 'box-sizing' ) );

		// ----- width -----
		$specW = $s->length( 'width', $cbWidth );
		$autoLeft = 'auto' === strtolower( $s->get( 'margin-left' ) );
		$autoRight = 'auto' === strtolower( $s->get( 'margin-right' ) );
		$ml = $autoLeft ? 0.0 : $box->margin[3];
		$mr = $autoRight ? 0.0 : $box->margin[1];

		if ( null !== $box->forcedWidth ) {
			$w = $box->forcedWidth;
		} elseif ( Box::IMAGE === $box->kind ) {
			[$w] = $this->replacedSize( $box, $cbWidth );
		} elseif ( null !== $specW ) {
			$w = $borderBox ? max( $specW, $extrasH ) : $specW + $extrasH;
		} elseif ( Box::TABLE === $box->kind ) {
			$w = $this->tableAutoWidth( $box, $cbWidth - $ml - $mr );
		} elseif ( $box->isFloat() || $box->inline || $box->isOutOfFlow() ) {
			$avail = max( 0.0, $cbWidth - $ml - $mr );
			$w = min( max( $this->minContent( $box ), $avail ), $this->maxContent( $box ) );
		} else {
			$w = max( 0.0, $cbWidth - $ml - $mr );
			if ( $this->isBfcRoot( $box ) && $this->floats && 'html' !== $box->tag() ) {
				[$fx, $fw] = $this->availableAt( $cbX, $cbWidth, $top, 1.0 );
				if ( $fw < $cbWidth ) {
					$cbX = $fx;
					$w = max( 0.0, $fw - $ml - $mr );
				}
			}
		}
		if ( null === $box->forcedWidth && Box::IMAGE !== $box->kind ) {
			$w = $this->clampWidth( $box, $w, $cbWidth, $borderBox );
		}
		$w = max( $w, Box::IMAGE === $box->kind ? 0 : 0 );

		// auto margins
		if ( null === $box->forcedWidth && ! $box->inline && ! $box->isFloat() && ( $autoLeft || $autoRight ) ) {
			$free = $cbWidth - $w - $ml - $mr;
			if ( $free > 0 ) {
				if ( $autoLeft && $autoRight ) {
					$ml += $free / 2;
					$mr += $free / 2;
				} elseif ( $autoLeft ) {
					$ml += $free;
				} else {
					$mr += $free;
				}
			}
		}
		$box->margin[3] = $ml;
		$box->margin[1] = $mr;
		$box->x = $cbX + $ml;
		$box->y = $top;
		$box->w = $w;

		$isBfc = $this->isBfcRoot( $box );
		$savedFloats = null;
		if ( $isBfc && Box::BLOCK === $box->kind ) {
			$savedFloats = $this->floats;
			$this->floats = [];
		}

		$contentX = $box->contentX();
		$contentY = $box->contentY();
		$contentW = $box->contentWidth();
		$contentH = 0.0;
		$pushed = 'static' !== $box->position && Box::IMAGE !== $box->kind;
		if ( $pushed ) {
			$this->cbStack[] = $box;
		}

		switch ( $box->kind ) {
			case Box::IMAGE:
				[, $ih] = $this->replacedSize( $box, $cbWidth );
				$box->h = $ih;
				$box->lastBaseline = $box->firstBaseline = null;
				if ( $this->paginating() && ! $box->inline ) {
					$newTop = $this->fit( $top, $ih );
					if ( $newTop !== $top ) {
						$box->y = $newTop;
					}
				}
				$this->finishBox( $box );
				return;
			case Box::FLEX:
				$contentH = $this->layoutFlex( $box, $contentX, $contentY, $contentW );
				break;
			case Box::GRID:
				$contentH = $this->layoutGrid( $box, $contentX, $contentY, $contentW );
				break;
			case Box::TABLE:
				$contentH = $this->layoutTable( $box, $contentX, $contentY, $contentW );
				break;
			default:
				if ( null !== $box->atoms ) {
					$contentH = $this->layoutInline( $box, $contentX, $contentY, $contentW );
				} else {
					$absorbed = $this->canCollapseTop( $box );
					[$bottom, $escaping] = $this->layoutChildren( $box, $contentX, $contentW, $contentY, $absorbed );
					if ( $this->canCollapseBottom( $box ) ) {
						$box->collapsedBottom = self::collapse( $box->margin[2], $escaping );
						$contentH = $bottom - $contentY;
					} else {
						$contentH = $bottom + $escaping - $contentY;
						$box->collapsedBottom = $box->margin[2];
					}
				}
		}
		if ( Box::BLOCK !== $box->kind || null !== $box->atoms ) {
			$box->collapsedBottom = $box->margin[2];
		}
		if ( $pushed ) {
			array_pop( $this->cbStack );
		}

		if ( $isBfc && null !== $savedFloats ) {
			foreach ( $this->floats as $f ) {
				$contentH = max( $contentH, $f[4] - $contentY );
			}
			$this->floats = $savedFloats;
		}

		// ----- height -----
		$extrasV = $box->verticalExtras();
		$specH = $s->length( 'height', null );
		if ( null !== $specH && Box::TABLE !== $box->kind ) {
			$h = $borderBox ? max( $specH, $extrasV ) : $specH + $extrasV;
		} else {
			$h = $contentH + $extrasV;
		}
		$minH = $s->length( 'min-height', null );
		if ( null !== $minH ) {
			$h = max( $h, $borderBox ? $minH : $minH + $extrasV );
		}
		$maxH = $s->length( 'max-height', null );
		if ( null !== $maxH && null === $box->forcedHeight ) {
			$h = min( $h, $borderBox ? $maxH : $maxH + $extrasV );
		}
		if ( null !== $box->forcedHeight ) {
			$h = max( $h, $box->forcedHeight );
		}
		$box->h = max( 0.0, $h );
		$this->finishBox( $box );
	}

	private function clampWidth( Box $box, float $w, float $cbWidth, bool $borderBox ) : float {
		$s = $box->style;
		$extras = $box->horizontalExtras();
		$max = $s->length( 'max-width', $cbWidth );
		if ( null !== $max ) {
			$w = min( $w, $borderBox ? $max : $max + $extras );
		}
		$min = $s->length( 'min-width', $cbWidth );
		if ( null !== $min ) {
			$w = max( $w, $borderBox ? $min : $min + $extras );
		}
		return max( $w, $extras );
	}

	/** Baselines and absolutely positioned descendants. */
	private function finishBox( Box $box ) : void {
		if ( $box->lines || Box::IMAGE === $box->kind || in_array( $box->kind, [Box::FLEX, Box::GRID, Box::TABLE], true ) ) {
			$this->contentBottom = max( $this->contentBottom, $box->y + $box->h );
		}
		if ( null === $box->firstBaseline ) {
			$first = null;
			$last = null;
			if ( $box->lines ) {
				$first = $box->lines[0]->baseline - $box->y;
				$last = $box->lines[count( $box->lines ) - 1]->baseline - $box->y;
			} else {
				foreach ( $box->children as $c ) {
					if ( $c->isOutOfFlow() || $c->isFloat() ) {
						continue;
					}
					if ( null !== $c->firstBaseline ) {
						$first ??= $c->y - $box->y + $c->firstBaseline;
					}
					if ( null !== $c->lastBaseline ) {
						$last = $c->y - $box->y + $c->lastBaseline;
					}
				}
			}
			$box->firstBaseline = $first;
			$box->lastBaseline = $last;
		}
		if ( 'static' !== $box->position && $box->absolutes ) {
			$this->layoutAbsolutes( $box, false );
		}
		$this->maxY = max( $this->maxY, $box->y + $box->h );
	}

	/**
	 * Lay out block-level children.
	 *
	 * @return array{float,float} [bottom of last child's border box (or content top), escaping bottom margin]
	 */
	private function layoutChildren( Box $parent, float $x, float $width, float $y, bool $topAbsorbed ) : array {
		$cursor = $y;
		$pending = 0.0; // margin pending collapse
		$first = true;
		$children = $parent->children;
		$count = count( $children );
		for ( $i = 0; $i < $count; $i++ ) {
			$child = $children[$i];
			if ( $child->isOutOfFlow() ) {
				$child->staticPosition = [$x, $cursor + $pending];
				$cb = $this->cbStack[count( $this->cbStack ) - 1] ?? $parent;
				$cb->absolutes[spl_object_id( $child )] = $child;
				if ( $child->fixed ) {
					$this->fixedBoxes[spl_object_id( $child )] = $child;
				}
				continue;
			}
			$this->resolveBoxModel( $child, $width );
			if ( $child->isFloat() ) {
				$this->placeFloat( $child, $x, $width, $cursor + $pending );
				continue;
			}
			$cs = $child->style;

			// forced break before
			$breakBefore = strtolower( $cs->get( 'break-before' ) );
			$forced = in_array( $breakBefore, ['page', 'always', 'left', 'right', 'recto', 'verso'], true );

			$mt = $this->collapsedTopMargin( $child, $width );
			if ( $first && $topAbsorbed ) {
				$mt = 0.0;
			}
			$gap = self::collapse( $pending, $mt );
			$top = $cursor + $gap;

			// clearance
			$clear = strtolower( $cs->get( 'clear' ) );
			if ( 'none' !== $clear && '' !== $clear ) {
				$fb = $this->floatBottom( $clear );
				if ( $fb > $top ) {
					$top = $fb;
				}
			}
			if ( $forced && $this->paginating() ) {
				// Break only when this page already shows something; an
				// empty page just needs to be on the requested side.
				$pageStart = $this->flow()->start( $this->pageIndex( $cursor ) );
				if ( $this->contentBottom > $pageStart + self::EPS ) {
					$top = $this->forceBreak( $cursor, $breakBefore );
				} elseif ( ! $this->onSide( $cursor, $breakBefore ) ) {
					$index = $this->pageIndex( $cursor );
					$this->blankPages[$index] = true;
					$top = $this->flow()->start( $index + 1 );
					$this->forcedBreaks[] = $top;
				}
			} elseif ( $this->paginating() && $this->isPageTop( $cursor ) && $cursor > 0 && $this->pageIndex( $cursor ) > $this->pageIndex( $cursor - 1 ) ) {
				// Margins are truncated at unforced page breaks.
				$top = max( $cursor, $top - $gap );
			}

			$absorbedChild = $this->canCollapseTop( $child );
			$floatCount = count( $this->floats );
			$this->layoutBlock( $child, $x, $width, $top, $absorbedChild );

			if ( $this->paginating() ) {
				$avoidInside = 'avoid' === strtolower( $cs->get( 'break-inside' ) ) || 'avoid-page' === strtolower( $cs->get( 'break-inside' ) );
				$straddles = $this->pageIndex( $child->y ) !== $this->pageIndex( $child->y + $child->h - self::EPS );
				$avoidAfter = in_array( strtolower( $cs->get( 'break-after' ) ), ['avoid', 'avoid-page'], true );
				$moveTo = null;
				if ( $avoidInside && $straddles && $child->h <= $this->flow()->height( $this->pageIndex( $child->y ) + 1 ) && ! $this->isPageTop( $child->y ) ) {
					$moveTo = $this->nextPageStart( $child->y );
				} elseif ( $avoidAfter && $i + 1 < $count && ! $this->isPageTop( $child->y ) ) {
					$next = $children[$i + 1];
					$need = $next->style->lineHeight() * 2 + ( $next->style->length( 'margin-top', $width ) ?? 0 );
					$bottom = $child->y + $child->h;
					if ( ! $straddles && $bottom + $need > $this->nextPageStart( $child->y ) + self::EPS && $child->h + $need < $this->pageHeight ) {
						$moveTo = $this->nextPageStart( $child->y );
					}
				}
				if ( null !== $moveTo ) {
					array_splice( $this->floats, $floatCount );
					$this->resolveBoxModel( $child, $width );
					$child->lines = [];
					$child->firstBaseline = $child->lastBaseline = null;
					$this->layoutBlock( $child, $x, $width, $moveTo, $absorbedChild );
				}
			}

			$cursor = $child->y + $child->h;
			$pending = $child->collapsedBottom;
			$first = false;

			$breakAfter = strtolower( $cs->get( 'break-after' ) );
			if ( in_array( $breakAfter, ['page', 'always', 'left', 'right', 'recto', 'verso'], true ) && $this->paginating() && $i + 1 < $count ) {
				$cursor = $this->forceBreak( $cursor + $pending - self::EPS, $breakAfter );
				$pending = 0.0;
			}
			$this->applyRelative( $child, $width );
		}
		return [$cursor, $pending];
	}

	public function applyRelative( Box $box, float $cbWidth ) : void {
		if ( 'relative' !== $box->position ) {
			return;
		}
		$s = $box->style;
		$dx = $s->length( 'left', $cbWidth ) ?? ( ( $r = $s->length( 'right', $cbWidth ) ) !== null ? -$r : 0.0 );
		$dy = $s->length( 'top', null ) ?? ( ( $b = $s->length( 'bottom', null ) ) !== null ? -$b : 0.0 );
		if ( 0 != $dx || 0 != $dy ) {
			$box->shift( $dx, $dy );
		}
	}

	// ------------------------------------------------------------------
	// Floats
	// ------------------------------------------------------------------

	private function placeFloat( Box $box, float $cbX, float $cbWidth, float $y ) : void {
		$box->forcedWidth = null;
		$savedFloats = $this->floats;
		$this->withoutPagination( fn () => $this->layoutBlock( $box, 0, $cbWidth, 0 ) );
		$this->floats = $savedFloats;
		$outerW = $box->w + $box->margin[1] + $box->margin[3];
		$outerH = $box->h + $box->margin[0] + $box->margin[2];
		$clear = strtolower( $box->style->get( 'clear' ) );
		if ( 'none' !== $clear ) {
			$y = max( $y, $this->floatBottom( $clear ) );
		}
		// Find a position where it fits beside existing floats.
		for ( $guard = 0; $guard < 50; $guard++ ) {
			[$ax, $aw] = $this->availableAt( $cbX, $cbWidth, $y, max( 1.0, $outerH ) );
			if ( $aw >= $outerW - self::EPS || $aw >= $cbWidth - self::EPS ) {
				break;
			}
			$next = PHP_FLOAT_MAX;
			foreach ( $this->floats as $f ) {
				if ( $f[4] > $y + self::EPS ) {
					$next = min( $next, $f[4] );
				}
			}
			if ( PHP_FLOAT_MAX === $next ) {
				break;
			}
			$y = $next;
		}
		[$ax, $aw] = $this->availableAt( $cbX, $cbWidth, $y, max( 1.0, $outerH ) );
		$y = $this->fit( $y, $outerH );
		$x = 'right' === $box->float ? $ax + $aw - $outerW : $ax;
		$box->shift( $x + $box->margin[3] - $box->x, $y + $box->margin[0] - $box->y );
		$this->floats[] = [$box->float, $x, $x + $outerW, $y, $y + $outerH];
		$this->applyRelative( $box, $cbWidth );
		$this->computeExtents( $box );
	}

	/**
	 * Horizontal space available at a vertical band, after floats.
	 *
	 * @return array{float,float} [x, width]
	 */
	public function availableAt( float $x, float $width, float $y, float $h ) : array {
		$left = $x;
		$right = $x + $width;
		foreach ( $this->floats as [$side, $x1, $x2, $y1, $y2] ) {
			if ( $y2 <= $y + self::EPS || $y1 >= $y + $h - self::EPS ) {
				continue;
			}
			if ( $x2 <= $x || $x1 >= $x + $width ) {
				continue;
			}
			if ( 'left' === $side ) {
				$left = max( $left, $x2 );
			} else {
				$right = min( $right, $x1 );
			}
		}
		return [$left, max( 0.0, $right - $left )];
	}

	private function floatBottom( string $clear ) : float {
		$b = 0.0;
		foreach ( $this->floats as [$side, , , , $y2] ) {
			if ( 'both' === $clear || $clear === $side || ( 'inline-start' === $clear && 'left' === $side ) || ( 'inline-end' === $clear && 'right' === $side ) ) {
				$b = max( $b, $y2 );
			}
		}
		return $b;
	}

	// ------------------------------------------------------------------
	// Replaced elements
	// ------------------------------------------------------------------

	/** @return array{float,float} border-box width and height */
	public function replacedSize( Box $box, float $cbWidth ) : array {
		$s = $box->style;
		$img = $box->image;
		$iw = $img ? $img->width * 0.75 : 0.0;
		$ih = $img ? $img->height * 0.75 : 0.0;
		$ratio = $iw > 0 ? $ih / $iw : 1.0;
		$ar = trim( $s->get( 'aspect-ratio' ) );
		if ( 'auto' !== $ar && '' !== $ar ) {
			$parts = array_map( 'trim', explode( '/', str_replace( 'auto', '', $ar ) ) );
			if ( is_numeric( $parts[0] ?? '' ) && (float) $parts[0] > 0 ) {
				$ratio = (float) ( $parts[1] ?? 1 ) / (float) $parts[0];
			}
		}
		$extrasH = $box->horizontalExtras();
		$extrasV = $box->verticalExtras();
		$borderBox = 'border-box' === strtolower( $s->get( 'box-sizing' ) );
		$w = $s->length( 'width', $cbWidth );
		$h = $s->length( 'height', null );
		if ( null !== $w && $borderBox ) {
			$w -= $extrasH;
		}
		if ( null !== $h && $borderBox ) {
			$h -= $extrasV;
		}
		if ( null !== $box->forcedWidth ) {
			$w = $box->forcedWidth - $extrasH;
		}
		if ( null === $w && null === $h ) {
			$w = $iw;
			$h = $ih;
		} elseif ( null === $w ) {
			$w = $h / $ratio;
		} elseif ( null === $h ) {
			$h = $w * $ratio;
		}
		// max/min constraints, keeping the aspect ratio
		$maxW = $s->length( 'max-width', $cbWidth );
		if ( null !== $maxW ) {
			$maxW -= $borderBox ? $extrasH : 0;
			if ( $w > $maxW ) {
				$h = 'auto' === $s->get( 'height' ) ? $h * $maxW / max( 0.001, $w ) : $h;
				$w = $maxW;
			}
		}
		$maxH = $s->length( 'max-height', null );
		if ( null !== $maxH && $h > $maxH ) {
			$w = 'auto' === $s->get( 'width' ) ? $w * $maxH / max( 0.001, $h ) : $w;
			$h = $maxH;
		}
		$minW = $s->length( 'min-width', $cbWidth );
		if ( null !== $minW && $w < $minW ) {
			$w = $minW;
		}
		// Never exceed a page
		if ( $this->pageHeight > 0 && $h + $extrasV > $this->pageHeight ) {
			$scale = ( $this->pageHeight - $extrasV ) / max( 0.001, $h );
			$h *= $scale;
			$w *= $scale;
		}
		return [max( 0.0, $w ) + $extrasH, max( 0.0, $h ) + $extrasV];
	}

	// ------------------------------------------------------------------
	// Absolute positioning
	// ------------------------------------------------------------------

	private function layoutAbsolutes( Box $cb, bool $initial ) : void {
		$list = $cb->absolutes;
		$cb->absolutes = [];
		foreach ( $list as $box ) {
			$this->layoutAbsolute( $box, $cb, $initial );
		}
	}

	private function layoutAbsolute( Box $box, Box $cb, bool $initial ) : void {
		$s = $box->style;
		if ( $box->fixed ) {
			[$cx, $cy, $cw, $ch] = [0.0, 0.0, $this->pageWidth, $this->pageHeight];
		} elseif ( $initial ) {
			[$cx, $cy, $cw, $ch] = [0.0, 0.0, $this->pageWidth, $this->pageHeight];
		} else {
			$cx = $cb->x + $cb->border[3];
			$cy = $cb->y + $cb->border[0];
			$cw = $cb->w - $cb->border[1] - $cb->border[3];
			$ch = $cb->h - $cb->border[0] - $cb->border[2];
		}
		$this->resolveBoxModel( $box, $cw );
		$left = $s->length( 'left', $cw );
		$right = $s->length( 'right', $cw );
		$top = $s->length( 'top', $ch );
		$bottom = $s->length( 'bottom', $ch );
		$box->forcedWidth = null;
		if ( 'auto' === $s->get( 'width' ) && null !== $left && null !== $right && Box::IMAGE !== $box->kind ) {
			$box->forcedWidth = max( 0.0, $cw - $left - $right - $box->margin[1] - $box->margin[3] );
		}
		$saved = $this->floats;
		$this->floats = [];
		$this->withoutPagination( fn () => $this->layoutBlock( $box, 0, $cw, 0 ) );
		$this->floats = $saved;
		$outerW = $box->w + $box->margin[1] + $box->margin[3];
		$outerH = $box->h + $box->margin[0] + $box->margin[2];
		[$sx, $sy] = $box->staticPosition ?? [$cx, $cy];
		$x = null !== $left ? $cx + $left : ( null !== $right ? $cx + $cw - $right - $outerW : $sx );
		$y = null !== $top ? $cy + $top : ( null !== $bottom ? $cy + $ch - $bottom - $outerH : $sy );
		$box->shift( $x + $box->margin[3] - $box->x, $y + $box->margin[0] - $box->y );
		$this->computeExtents( $box );
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/** Lay out a box detached from the flow (measurement or atomic inline) at (0,0). */
	public function layoutDetached( Box $box, float $cbWidth, ?float $forcedWidth = null ) : void {
		$saved = $this->floats;
		$this->floats = [];
		$this->resolveBoxModel( $box, $cbWidth );
		$box->forcedWidth = $forcedWidth;
		$box->lines = [];
		$box->firstBaseline = $box->lastBaseline = null;
		$this->withoutPagination( fn () => $this->layoutBlock( $box, 0, $cbWidth, 0 ) );
		$this->floats = $saved;
	}

	/** Move the content of a box (not the box itself) vertically. */
	public function shiftContent( Box $box, float $dy ) : void {
		if ( 0 == $dy ) {
			return;
		}
		foreach ( $box->lines as $line ) {
			$line->y += $dy;
			$line->baseline += $dy;
			foreach ( $line->fragments as $f ) {
				if ( null !== $f['atom']->box ) {
					$f['atom']->box->shift( 0, $dy );
				}
			}
		}
		foreach ( $box->children as $c ) {
			$c->shift( 0, $dy );
		}
		if ( null !== $box->firstBaseline ) {
			$box->firstBaseline += $dy;
		}
		if ( null !== $box->lastBaseline ) {
			$box->lastBaseline += $dy;
		}
	}

	/** Compute vertical paint extents (minY/maxY) recursively. */
	public function computeExtents( Box $box ) : void {
		$min = $box->y;
		$max = $box->y + $box->h;
		foreach ( $box->lines as $line ) {
			$min = min( $min, $line->y );
			$max = max( $max, $line->y + $line->height );
			foreach ( $line->fragments as $f ) {
				if ( null !== $f['atom']->box ) {
					$this->computeExtents( $f['atom']->box );
					$min = min( $min, $f['atom']->box->minY );
					$max = max( $max, $f['atom']->box->maxY );
				}
			}
		}
		foreach ( [...$box->children, ...$box->repeated] as $c ) {
			$this->computeExtents( $c );
			$min = min( $min, $c->minY );
			$max = max( $max, $c->maxY );
		}
		$box->minY = $min;
		$box->maxY = $max;
	}

	/** @return list<string> */
	public static function tokens( string $v ) : array {
		return CssParser::splitWhitespace( $v );
	}

	public static function styleLength( ComputedStyle $s, string $v, ?float $base ) : ?float {
		return $s->toPoints( $v, $base );
	}
}
