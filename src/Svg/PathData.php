<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Svg;

/**
 * SVG path data ("M 10 10 L 20 20 ...") normalised to absolute moveto,
 * lineto, cubic Bézier and closepath segments. Quadratic curves, smooth
 * curves, horizontal/vertical lines and elliptical arcs are converted.
 *
 * @internal used by SvgRenderer
 */
final class PathData {
	/** @var list<array{0:string,1?:float,2?:float,3?:float,4?:float,5?:float,6?:float}> */
	public array $segments = [];

	private float $minX = INF;
	private float $minY = INF;
	private float $maxX = -INF;
	private float $maxY = -INF;

	public static function parse( string $d ) : self {
		$path = new self();
		$tokens = self::tokenize( $d );
		$n = count( $tokens );
		$i = 0;
		$cmd = '';
		$x = $y = 0.0;          // current point
		$sx = $sy = 0.0;        // start of the current subpath
		$cx = $cy = null;       // last cubic control point (for S)
		$qx = $qy = null;       // last quadratic control point (for T)
		$num = static function () use ( &$i, $tokens, $n ) : ?float {
			if ( $i < $n && is_float( $tokens[$i] ) ) {
				return $tokens[$i++];
			}
			return null;
		};
		$guard = 0;
		while ( $i < $n && $guard++ < 1000000 ) {
			if ( is_string( $tokens[$i] ) ) {
				$cmd = $tokens[$i++];
			} elseif ( '' === $cmd ) {
				break; // numbers before any command: invalid path
			}
			$rel = ctype_lower( $cmd );
			$up = strtoupper( $cmd );
			$ox = $rel ? $x : 0.0;
			$oy = $rel ? $y : 0.0;
			switch ( $up ) {
				case 'M':
					$a = $num();
					$b = $num();
					if ( null === $a || null === $b ) {
						break 2;
					}
					$x = $ox + $a;
					$y = $oy + $b;
					$sx = $x;
					$sy = $y;
					$path->add( ['M', $x, $y] );
					$cmd = $rel ? 'l' : 'L'; // further pairs are linetos
					$cx = $cy = $qx = $qy = null;
					break;
				case 'L':
					$a = $num();
					$b = $num();
					if ( null === $a || null === $b ) {
						break 2;
					}
					$x = $ox + $a;
					$y = $oy + $b;
					$path->add( ['L', $x, $y] );
					$cx = $cy = $qx = $qy = null;
					break;
				case 'H':
					$a = $num();
					if ( null === $a ) {
						break 2;
					}
					$x = $ox + $a;
					$path->add( ['L', $x, $y] );
					$cx = $cy = $qx = $qy = null;
					break;
				case 'V':
					$a = $num();
					if ( null === $a ) {
						break 2;
					}
					$y = $oy + $a;
					$path->add( ['L', $x, $y] );
					$cx = $cy = $qx = $qy = null;
					break;
				case 'C':
					$v = [$num(), $num(), $num(), $num(), $num(), $num()];
					if ( in_array( null, $v, true ) ) {
						break 2;
					}
					$path->add( ['C', $ox + $v[0], $oy + $v[1], $ox + $v[2], $oy + $v[3], $ox + $v[4], $oy + $v[5]] );
					$cx = $ox + $v[2];
					$cy = $oy + $v[3];
					$x = $ox + $v[4];
					$y = $oy + $v[5];
					$qx = $qy = null;
					break;
				case 'S':
					$v = [$num(), $num(), $num(), $num()];
					if ( in_array( null, $v, true ) ) {
						break 2;
					}
					$x1 = null !== $cx ? 2 * $x - $cx : $x;
					$y1 = null !== $cy ? 2 * $y - $cy : $y;
					$path->add( ['C', $x1, $y1, $ox + $v[0], $oy + $v[1], $ox + $v[2], $oy + $v[3]] );
					$cx = $ox + $v[0];
					$cy = $oy + $v[1];
					$x = $ox + $v[2];
					$y = $oy + $v[3];
					$qx = $qy = null;
					break;
				case 'Q':
					$v = [$num(), $num(), $num(), $num()];
					if ( in_array( null, $v, true ) ) {
						break 2;
					}
					$qx = $ox + $v[0];
					$qy = $oy + $v[1];
					$ex = $ox + $v[2];
					$ey = $oy + $v[3];
					$path->quad( $x, $y, $qx, $qy, $ex, $ey );
					$x = $ex;
					$y = $ey;
					$cx = $cy = null;
					break;
				case 'T':
					$v = [$num(), $num()];
					if ( in_array( null, $v, true ) ) {
						break 2;
					}
					$qx = null !== $qx ? 2 * $x - $qx : $x;
					$qy = null !== $qy ? 2 * $y - $qy : $y;
					$ex = $ox + $v[0];
					$ey = $oy + $v[1];
					$path->quad( $x, $y, $qx, $qy, $ex, $ey );
					$x = $ex;
					$y = $ey;
					$cx = $cy = null;
					break;
				case 'A':
					$v = [$num(), $num(), $num(), $num(), $num(), $num(), $num()];
					if ( in_array( null, $v, true ) ) {
						break 2;
					}
					$ex = $ox + $v[5];
					$ey = $oy + $v[6];
					$path->arc( $x, $y, $v[0], $v[1], $v[2], 0.0 !== $v[3], 0.0 !== $v[4], $ex, $ey );
					$x = $ex;
					$y = $ey;
					$cx = $cy = $qx = $qy = null;
					break;
				case 'Z':
					$path->segments[] = ['Z'];
					$x = $sx;
					$y = $sy;
					$cx = $cy = $qx = $qy = null;
					// Z takes no numbers; a number after it is invalid
					if ( $i < $n && is_float( $tokens[$i] ) ) {
						break 2;
					}
					break;
				default:
					break 2;
			}
		}
		return $path;
	}

	/** @param array{0:string,1?:float,2?:float,3?:float,4?:float,5?:float,6?:float} $segment */
	public function add( array $segment ) : void {
		$this->segments[] = $segment;
		for ( $k = 1; $k + 1 < count( $segment ); $k += 2 ) {
			$this->extend( $segment[$k], $segment[$k + 1] );
		}
	}

	public function isEmpty() : bool {
		return ! $this->segments;
	}

	/** @return array{float,float,float,float} x, y, width, height of the control-point hull */
	public function bbox() : array {
		if ( INF === $this->minX ) {
			return [0.0, 0.0, 0.0, 0.0];
		}
		return [$this->minX, $this->minY, $this->maxX - $this->minX, $this->maxY - $this->minY];
	}

	private function extend( float $x, float $y ) : void {
		$this->minX = min( $this->minX, $x );
		$this->minY = min( $this->minY, $y );
		$this->maxX = max( $this->maxX, $x );
		$this->maxY = max( $this->maxY, $y );
	}

	private function quad( float $x0, float $y0, float $qx, float $qy, float $x, float $y ) : void {
		$this->add( [
			'C',
			$x0 + 2 / 3 * ( $qx - $x0 ), $y0 + 2 / 3 * ( $qy - $y0 ),
			$x + 2 / 3 * ( $qx - $x ), $y + 2 / 3 * ( $qy - $y ),
			$x, $y,
		] );
	}

	/**
	 * Elliptical arc to cubic Béziers (SVG implementation notes, F.6).
	 */
	public function arc( float $x1, float $y1, float $rx, float $ry, float $angle, bool $large, bool $sweep, float $x2, float $y2 ) : void {
		if ( abs( $x1 - $x2 ) < 1e-9 && abs( $y1 - $y2 ) < 1e-9 ) {
			return;
		}
		$rx = abs( $rx );
		$ry = abs( $ry );
		if ( $rx < 1e-9 || $ry < 1e-9 ) {
			$this->add( ['L', $x2, $y2] );
			return;
		}
		$phi = deg2rad( fmod( $angle, 360.0 ) );
		$cos = cos( $phi );
		$sin = sin( $phi );
		$dx = ( $x1 - $x2 ) / 2;
		$dy = ( $y1 - $y2 ) / 2;
		$x1p = $cos * $dx + $sin * $dy;
		$y1p = -$sin * $dx + $cos * $dy;
		$lambda = ( $x1p * $x1p ) / ( $rx * $rx ) + ( $y1p * $y1p ) / ( $ry * $ry );
		if ( $lambda > 1 ) {
			$rx *= sqrt( $lambda );
			$ry *= sqrt( $lambda );
		}
		$num = $rx * $rx * $ry * $ry - $rx * $rx * $y1p * $y1p - $ry * $ry * $x1p * $x1p;
		$den = $rx * $rx * $y1p * $y1p + $ry * $ry * $x1p * $x1p;
		$coef = $den > 0 ? sqrt( max( 0.0, $num / $den ) ) : 0.0;
		if ( $large === $sweep ) {
			$coef = -$coef;
		}
		$cxp = $coef * $rx * $y1p / $ry;
		$cyp = -$coef * $ry * $x1p / $rx;
		$cx = $cos * $cxp - $sin * $cyp + ( $x1 + $x2 ) / 2;
		$cy = $sin * $cxp + $cos * $cyp + ( $y1 + $y2 ) / 2;
		$vAngle = static function ( float $ux, float $uy, float $vx, float $vy ) : float {
			$a = atan2( $vy, $vx ) - atan2( $uy, $ux );
			return $a;
		};
		$theta1 = $vAngle( 1, 0, ( $x1p - $cxp ) / $rx, ( $y1p - $cyp ) / $ry );
		$delta = $vAngle( ( $x1p - $cxp ) / $rx, ( $y1p - $cyp ) / $ry, ( -$x1p - $cxp ) / $rx, ( -$y1p - $cyp ) / $ry );
		$delta = fmod( $delta, 2 * M_PI );
		if ( ! $sweep && $delta > 0 ) {
			$delta -= 2 * M_PI;
		} elseif ( $sweep && $delta < 0 ) {
			$delta += 2 * M_PI;
		}
		$parts = max( 1, (int) ceil( abs( $delta ) / ( M_PI / 2 ) - 1e-9 ) );
		$step = $delta / $parts;
		$t = 4 / 3 * tan( $step / 4 );
		$point = static fn ( float $a ) : array => [
			$cx + $rx * cos( $a ) * $cos - $ry * sin( $a ) * $sin,
			$cy + $rx * cos( $a ) * $sin + $ry * sin( $a ) * $cos,
		];
		$deriv = static fn ( float $a ) : array => [
			-$rx * sin( $a ) * $cos - $ry * cos( $a ) * $sin,
			-$rx * sin( $a ) * $sin + $ry * cos( $a ) * $cos,
		];
		$a = $theta1;
		for ( $k = 0; $k < $parts; $k++ ) {
			$b = $a + $step;
			[$px, $py] = $point( $a );
			[$qx, $qy] = $k === $parts - 1 ? [$x2, $y2] : $point( $b );
			[$dax, $day] = $deriv( $a );
			[$dbx, $dby] = $deriv( $b );
			$this->add( ['C', $px + $t * $dax, $py + $t * $day, $qx - $t * $dbx, $qy - $t * $dby, $qx, $qy] );
			$a = $b;
		}
	}

	/**
	 * Numbers (as floats) and command letters. Arc flags may be written
	 * without separators ("a1 1 0 01 10 10"), so they are split apart.
	 *
	 * @return list<float|string>
	 */
	private static function tokenize( string $d ) : array {
		preg_match_all( '/[MmZzLlHhVvCcSsQqTtAa]|[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?/', $d, $m );
		$out = [];
		$arcIndex = -1; // position within the current arc's 7 arguments
		foreach ( $m[0] as $tok ) {
			if ( ctype_alpha( $tok ) ) {
				$out[] = $tok;
				$arcIndex = 'a' === strtolower( $tok ) ? 0 : -1;
				continue;
			}
			if ( $arcIndex >= 0 ) {
				$pos = $arcIndex % 7;
				if ( ( 3 === $pos || 4 === $pos ) && strlen( ltrim( $tok, '+' ) ) > 1 && preg_match( '/^[01]/', $tok ) ) {
					// a flag glued to the following number(s), e.g. "01" or "110.5"
					$out[] = (float) $tok[0];
					$arcIndex++;
					$rest = substr( $tok, 1 );
					if ( 3 === $pos && '' !== $rest && preg_match( '/^[01]/', $rest ) ) {
						$out[] = (float) $rest[0];
						$arcIndex++;
						$rest = substr( $rest, 1 );
					}
					if ( '' !== $rest ) {
						$out[] = (float) $rest;
						$arcIndex++;
					}
					continue;
				}
				$arcIndex++;
			}
			$out[] = (float) $tok;
		}
		return $out;
	}
}
