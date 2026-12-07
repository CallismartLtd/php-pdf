<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Font\OpenType;

/**
 * Glyph definitions (GDEF): glyph classes, mark attachment classes and
 * mark filtering sets used by lookup flags.
 *
 * @internal used by the shaper
 */
final class Gdef {
	/** @var array<int,int> */
	private array $classes = [];
	/** @var array<int,int> */
	private array $markClasses = [];
	/** @var list<int> offsets of the mark glyph set coverages */
	private array $markSets = [];
	/** @var array<int,array<int,int>> */
	private array $markSetCache = [];

	/** Whether the font has a glyph class definition (otherwise classes come from Unicode). */
	public readonly bool $hasClasses;

	public function __construct( private readonly string $d = '', ?int $at = null ) {
		$has = false;
		if ( null !== $at ) {
			$u16 = static fn ( int $o ) : int => ( ord( $d[$o] ) << 8 ) | ord( $d[$o + 1] );
			$minor = $u16( $at + 2 );
			if ( 0 !== $u16( $at + 4 ) ) {
				$this->classes = Layout::readClassDef( $d, $at + $u16( $at + 4 ) );
				$has = true;
			}
			if ( 0 !== $u16( $at + 10 ) ) {
				$this->markClasses = Layout::readClassDef( $d, $at + $u16( $at + 10 ) );
			}
			if ( $minor >= 2 && 0 !== $u16( $at + 12 ) ) {
				$sets = $at + $u16( $at + 12 );
				$n = $u16( $sets + 2 );
				for ( $k = 0; $k < $n; $k++ ) {
					$this->markSets[] = $sets + unpack( 'N', $d, $sets + 4 + 4 * $k )[1];
				}
			}
		}
		$this->hasClasses = $has;
	}

	/** Glyph class (base, ligature, mark, component); $fallback when the font does not say. */
	public function glyphClass( int $glyph, int $fallback ) : int {
		if ( ! $this->hasClasses ) {
			return $fallback;
		}
		return $this->classes[$glyph] ?? 0;
	}

	public function markAttachClass( int $glyph ) : int {
		return $this->markClasses[$glyph] ?? 0;
	}

	public function inMarkSet( int $set, int $glyph ) : bool {
		if ( ! isset( $this->markSets[$set] ) ) {
			return false;
		}
		return isset( ( $this->markSetCache[$set] ??= Layout::readCoverage( $this->d, $this->markSets[$set] ) )[$glyph] );
	}
}
