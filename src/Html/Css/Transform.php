<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Html\Css;

/**
 * CSS 2D transforms: parses a transform list and transform-origin into
 * one affine matrix [a, b, c, d, e, f] in top-left (y-down) coordinates,
 * where x' = a·x + c·y + e and y' = b·x + d·y + f.
 *
 * @internal used by the HTML painter
 */
final class Transform {
	/**
	 * @param float $x left edge of the reference (border) box
	 * @param float $y top edge of the reference box
	 * @return array{float,float,float,float,float,float}|null null for none/identity
	 */
	public static function matrix( ComputedStyle $style, float $x, float $y, float $w, float $h ) : ?array {
		$value = trim( $style->get( 'transform' ) );
		if ( '' === $value || 'none' === strtolower( $value ) ) {
			return null;
		}
		$m = self::parseList( $value, $style, $w, $h );
		if ( null === $m || self::isIdentity( $m ) ) {
			return null;
		}
		[$ox, $oy] = self::origin( $style->get( 'transform-origin' ), $style, $w, $h );
		$ox += $x;
		$oy += $y;
		return self::multiply( self::multiply( [1.0, 0.0, 0.0, 1.0, $ox, $oy], $m ), [1.0, 0.0, 0.0, 1.0, -$ox, -$oy] );
	}

	/** @return array{float,float,float,float,float,float}|null */
	public static function parseList( string $value, ComputedStyle $style, float $w, float $h ) : ?array {
		if ( ! preg_match_all( '/([a-z0-9]+)\(([^)]*)\)/i', $value, $fns, PREG_SET_ORDER ) ) {
			return null;
		}
		$m = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
		foreach ( $fns as [, $name, $args] ) {
			$a = array_values( array_filter( array_map( 'trim', preg_split( '/\s*,\s*|\s+/', trim( $args ) ) ?: [] ), static fn ( string $v ) : bool => '' !== $v ) );
			$len = static fn ( int $i, float $base ) : float => isset( $a[$i] ) ? ( $style->toPoints( $a[$i], $base ) ?? 0.0 ) : 0.0;
			$num = static fn ( int $i, float $default ) : float => isset( $a[$i] ) ? (float) $a[$i] : $default;
			$f = match ( strtolower( $name ) ) {
				'translate' => [1, 0, 0, 1, $len( 0, $w ), $len( 1, $h )],
				'translatex' => [1, 0, 0, 1, $len( 0, $w ), 0],
				'translatey' => [1, 0, 0, 1, 0, $len( 0, $h )],
				'scale' => [$num( 0, 1 ), 0, 0, $num( 1, $num( 0, 1 ) ), 0, 0],
				'scalex' => [$num( 0, 1 ), 0, 0, 1, 0, 0],
				'scaley' => [1, 0, 0, $num( 0, 1 ), 0, 0],
				'rotate', 'rotatez' => self::rotation( self::angle( $a[0] ?? '0' ) ),
				'skew' => [1, tan( self::angle( $a[1] ?? '0' ) ), tan( self::angle( $a[0] ?? '0' ) ), 1, 0, 0],
				'skewx' => [1, 0, tan( self::angle( $a[0] ?? '0' ) ), 1, 0, 0],
				'skewy' => [1, tan( self::angle( $a[0] ?? '0' ) ), 0, 1, 0, 0],
				'matrix' => 6 === count( $a ) ? array_map( 'floatval', $a ) : null,
				default => null, // 3D and unknown functions are ignored
			};
			if ( null !== $f ) {
				$m = self::multiply( $m, array_map( 'floatval', $f ) );
			}
		}
		return $m;
	}

	/**
	 * Matrix product A·B: B is applied first.
	 *
	 * @param array{float,float,float,float,float,float} $p
	 * @param array{float,float,float,float,float,float} $q
	 * @return array{float,float,float,float,float,float}
	 */
	public static function multiply( array $p, array $q ) : array {
		return [
			$p[0] * $q[0] + $p[2] * $q[1],
			$p[1] * $q[0] + $p[3] * $q[1],
			$p[0] * $q[2] + $p[2] * $q[3],
			$p[1] * $q[2] + $p[3] * $q[3],
			$p[0] * $q[4] + $p[2] * $q[5] + $p[4],
			$p[1] * $q[4] + $p[3] * $q[5] + $p[5],
		];
	}

	/** Angle in radians from deg, rad, grad or turn (unitless means degrees). */
	public static function angle( string $v ) : float {
		$v = strtolower( trim( $v ) );
		if ( ! preg_match( '/^([+-]?(?:\d+\.?\d*|\.\d+))(deg|rad|grad|turn)?$/', $v, $m ) ) {
			return 0.0;
		}
		$n = (float) $m[1];
		return match ( $m[2] ?? 'deg' ) {
			'rad' => $n,
			'grad' => $n * M_PI / 200,
			'turn' => $n * 2 * M_PI,
			default => deg2rad( $n ),
		};
	}

	/** @return array{float,float,float,float,float,float} clockwise on screen */
	private static function rotation( float $r ) : array {
		return [cos( $r ), sin( $r ), -sin( $r ), cos( $r ), 0.0, 0.0];
	}

	/** @param array{float,float,float,float,float,float} $m */
	private static function isIdentity( array $m ) : bool {
		return abs( $m[0] - 1 ) < 1e-9 && abs( $m[1] ) < 1e-9 && abs( $m[2] ) < 1e-9
			&& abs( $m[3] - 1 ) < 1e-9 && abs( $m[4] ) < 1e-9 && abs( $m[5] ) < 1e-9;
	}

	/** @return array{float,float} offset of transform-origin within the box */
	private static function origin( string $value, ComputedStyle $style, float $w, float $h ) : array {
		$parts = preg_split( '/\s+/', strtolower( trim( $value ) ) ) ?: [];
		$parts = array_values( array_filter( $parts, static fn ( string $p ) : bool => '' !== $p ) );
		if ( ! $parts ) {
			return [$w / 2, $h / 2];
		}
		$x = null;
		$y = null;
		$keyword = ['left' => ['x', 0.0], 'right' => ['x', 1.0], 'top' => ['y', 0.0], 'bottom' => ['y', 1.0]];
		$rest = [];
		foreach ( array_slice( $parts, 0, 2 ) as $p ) {
			if ( isset( $keyword[$p] ) ) {
				[$axis, $f] = $keyword[$p];
				${$axis} = $f * ( 'x' === $axis ? $w : $h );
			} else {
				$rest[] = $p;
			}
		}
		foreach ( $rest as $p ) {
			if ( null === $x ) {
				$x = 'center' === $p ? $w / 2 : ( $style->toPoints( $p, $w ) ?? $w / 2 );
			} elseif ( null === $y ) {
				$y = 'center' === $p ? $h / 2 : ( $style->toPoints( $p, $h ) ?? $h / 2 );
			}
		}
		return [$x ?? $w / 2, $y ?? $h / 2];
	}
}
