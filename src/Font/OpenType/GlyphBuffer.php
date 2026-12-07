<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Font\OpenType;

/**
 * The glyphs of a text run while it is shaped: glyph ids with their
 * source clusters, feature masks and glyph classes, then positions.
 *
 * Positions follow the OpenType conventions, in font units: the advance
 * of each glyph and an offset applied when it is drawn. Attachments
 * (marks, cursive joins) are resolved into offsets by {@see finishPositions()}.
 *
 * @internal used by the shaper
 */
final class GlyphBuffer {
	public const BASE = 1;
	public const LIGATURE = 2;
	public const MARK = 3;
	public const COMPONENT = 4;

	public const ZWNJ = 1;
	public const ZWJ = 2;
	public const OTHER_IGNORABLE = 3;

	public const ATTACH_MARK = 1;
	public const ATTACH_CURSIVE = 2;

	/** @var list<int> glyph ids */
	public array $glyphs = [];
	/** @var list<int> index of the first source character */
	public array $clusters = [];
	/** @var list<int> feature mask bits */
	public array $masks = [];
	/** @var list<int> GDEF glyph class */
	public array $classes = [];
	/** @var list<int> ligature id shared by a ligature and the marks inside it */
	public array $ligIds = [];
	/** @var list<int> ligature component a mark belongs to (1 based), else 0 */
	public array $ligComps = [];
	/** @var list<int> default ignorable kind: 0 none, ZWNJ, ZWJ or OTHER_IGNORABLE */
	public array $ignorable = [];

	/** @var list<int> */
	public array $xAdvance = [];
	/** @var list<int> */
	public array $xOffset = [];
	/** @var list<int> */
	public array $yOffset = [];
	/** @var list<int> relative index of the glyph this one is attached to */
	public array $chain = [];
	/** @var list<int> */
	public array $attachType = [];

	private int $nextLigId = 0;

	public function count() : int {
		return count( $this->glyphs );
	}

	public function add( int $glyph, int $cluster, int $mask, int $class, int $ignorable = 0 ) : void {
		$this->ignorable[] = $ignorable;
		$this->glyphs[] = $glyph;
		$this->clusters[] = $cluster;
		$this->masks[] = $mask;
		$this->classes[] = $class;
		$this->ligIds[] = 0;
		$this->ligComps[] = 0;
	}

	public function newLigatureId() : int {
		$this->nextLigId = ( $this->nextLigId % 255 ) + 1;
		return $this->nextLigId;
	}

	/**
	 * Replace $remove glyphs at $at with copies of glyph $at carrying the
	 * given glyph ids and classes.
	 *
	 * @param list<int> $glyphs
	 * @param list<int> $classes
	 */
	public function replace( int $at, int $remove, array $glyphs, array $classes ) : void {
		$n = count( $glyphs );
		$fill = static fn ( int $v ) : array => array_fill( 0, $n, $v );
		$cluster = $this->clusters[$at];
		$mask = $this->masks[$at];
		$ligId = $this->ligIds[$at];
		$ligComp = $this->ligComps[$at];
		$ignorable = $this->ignorable[$at];
		array_splice( $this->glyphs, $at, $remove, $glyphs );
		array_splice( $this->classes, $at, $remove, $classes );
		array_splice( $this->clusters, $at, $remove, $fill( $cluster ) );
		array_splice( $this->masks, $at, $remove, $fill( $mask ) );
		array_splice( $this->ligIds, $at, $remove, $fill( $ligId ) );
		array_splice( $this->ligComps, $at, $remove, $fill( $ligComp ) );
		array_splice( $this->ignorable, $at, $remove, $fill( $ignorable ) );
	}

	/** Remove one glyph (a ligature component). */
	public function delete( int $at ) : void {
		array_splice( $this->glyphs, $at, 1 );
		array_splice( $this->classes, $at, 1 );
		array_splice( $this->clusters, $at, 1 );
		array_splice( $this->masks, $at, 1 );
		array_splice( $this->ligIds, $at, 1 );
		array_splice( $this->ligComps, $at, 1 );
		array_splice( $this->ignorable, $at, 1 );
	}

	/** Give every glyph between $from and $to the lowest cluster of the range. */
	public function mergeClusters( int $from, int $to ) : void {
		$min = min( array_slice( $this->clusters, $from, $to - $from + 1 ) );
		for ( $i = $from; $i <= $to; $i++ ) {
			$this->clusters[$i] = $min;
		}
	}

	/** @param list<int> $advances default advances by glyph id */
	public function initPositions( array $advances ) : void {
		$n = $this->count();
		$this->xAdvance = [];
		foreach ( $this->glyphs as $g ) {
			$this->xAdvance[] = $advances[$g] ?? 0;
		}
		$this->xOffset = array_fill( 0, $n, 0 );
		$this->yOffset = array_fill( 0, $n, 0 );
		$this->chain = array_fill( 0, $n, 0 );
		$this->attachType = array_fill( 0, $n, 0 );
	}

	/**
	 * Zero the advance of marks, then turn attachments into offsets
	 * (the glyphs are still in logical order).
	 */
	public function finishPositions( bool $rtl ) : void {
		$n = $this->count();
		for ( $i = 0; $i < $n; $i++ ) {
			if ( self::MARK === $this->classes[$i] ) {
				$this->xAdvance[$i] = 0;
			}
		}
		for ( $i = 0; $i < $n; $i++ ) {
			$this->propagate( $i, $rtl, 64 );
		}
	}

	private function propagate( int $i, bool $rtl, int $depth ) : void {
		$chain = $this->chain[$i];
		if ( 0 === $chain || $depth <= 0 ) {
			return;
		}
		$this->chain[$i] = 0;
		$j = $i + $chain;
		if ( $j < 0 || $j >= $this->count() ) {
			return;
		}
		$this->propagate( $j, $rtl, $depth - 1 );
		if ( self::ATTACH_CURSIVE === $this->attachType[$i] ) {
			$this->yOffset[$i] += $this->yOffset[$j];
			return;
		}
		$this->xOffset[$i] += $this->xOffset[$j];
		$this->yOffset[$i] += $this->yOffset[$j];
		if ( $rtl ) {
			for ( $k = $j + 1; $k <= $i; $k++ ) {
				$this->xOffset[$i] += $this->xAdvance[$k];
			}
		} else {
			for ( $k = $j; $k < $i; $k++ ) {
				$this->xOffset[$i] -= $this->xAdvance[$k];
			}
		}
	}
}
