<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Barcode;

use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Font\FontManager;

/**
 * QR Code (ISO/IEC 18004) encoder: versions 1-40, error correction levels
 * L/M/Q/H, numeric, alphanumeric and byte (UTF-8) modes, and automatic
 * mask selection.
 */
final class QrCode extends Barcode {
	private const ALPHANUMERIC = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:';

	/** Error correction codewords per block, by level and version. */
	private const ECC_PER_BLOCK = [
		'L' => [-1, 7, 10, 15, 20, 26, 18, 20, 24, 30, 18, 20, 24, 26, 30, 22, 24, 28, 30, 28, 28, 28, 28, 30, 30, 26, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
		'M' => [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28],
		'Q' => [-1, 13, 22, 18, 26, 18, 24, 18, 22, 20, 24, 28, 26, 24, 20, 30, 24, 28, 28, 26, 30, 28, 30, 30, 30, 30, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
		'H' => [-1, 17, 28, 22, 16, 22, 28, 26, 26, 24, 28, 24, 28, 22, 24, 24, 30, 28, 28, 26, 28, 30, 24, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
	];

	/** Number of error correction blocks, by level and version. */
	private const BLOCKS = [
		'L' => [-1, 1, 1, 1, 1, 1, 2, 2, 2, 2, 4, 4, 4, 4, 4, 6, 6, 6, 6, 7, 8, 8, 9, 9, 10, 12, 12, 12, 13, 14, 15, 16, 17, 18, 19, 19, 20, 21, 22, 24, 25],
		'M' => [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49],
		'Q' => [-1, 1, 1, 2, 2, 4, 4, 6, 6, 8, 8, 8, 10, 12, 16, 12, 17, 16, 18, 21, 20, 23, 23, 25, 27, 29, 34, 34, 35, 38, 40, 43, 45, 48, 51, 53, 56, 59, 62, 65, 68],
		'H' => [-1, 1, 1, 2, 4, 4, 4, 5, 6, 8, 8, 11, 11, 16, 16, 18, 16, 19, 21, 25, 25, 25, 34, 30, 32, 35, 37, 40, 42, 45, 48, 51, 54, 57, 60, 63, 66, 70, 74, 77, 81],
	];

	/** Format information bits identifying each level. */
	private const LEVEL_BITS = ['L' => 1, 'M' => 0, 'Q' => 3, 'H' => 2];

	/** Intrinsic module size in CSS pixels. */
	private float $moduleSize = 4.0;

	public readonly string $errorCorrection;
	private int $version = 0;
	private int $mask = 0;

	/** @var list<list<bool>> */
	private array $modules = [];

	/** @var list<list<bool>> */
	private array $function = [];

	public function __construct( public readonly string $data, string $errorCorrection = 'M' ) {
		parent::__construct();
		$level = strtoupper( trim( $errorCorrection ) );
		if ( ! isset( self::LEVEL_BITS[$level] ) ) {
			throw new PdfException( "Unknown QR error correction level '{$errorCorrection}': use L, M, Q or H" );
		}
		if ( '' === $data ) {
			throw new PdfException( 'A QR code needs some data' );
		}
		$this->errorCorrection = $level;
		$this->build();
		$this->refresh();
	}

	/** Intrinsic module size in CSS pixels, used when no size is given. */
	public function moduleSize( float $px ) : static {
		$this->moduleSize = max( 0.1, $px );
		$this->refresh();
		return $this;
	}

	/** QR version, 1 (21×21 modules) to 40 (177×177). */
	public function version() : int {
		return $this->version;
	}

	/** The mask pattern chosen, 0-7. */
	public function mask() : int {
		return $this->mask;
	}

	/** @return list<list<bool>> rows of modules, true for dark */
	public function matrix() : array {
		return $this->modules;
	}

	protected function refresh() : void {
		$this->width = $this->height = ( count( $this->modules ) + ( $this->quietZone ? 8 : 0 ) ) * $this->moduleSize;
	}

	protected function layout( float $w, float $h, FontManager $fonts ) : array {
		$size = count( $this->modules );
		$total = $size + ( $this->quietZone ? 8 : 0 );
		$side = min( $w, $h );
		$m = $side / $total;
		$ox = ( $w - $side ) / 2 + ( $this->quietZone ? 4 * $m : 0 );
		$oy = ( $h - $side ) / 2 + ( $this->quietZone ? 4 * $m : 0 );
		$rects = [];
		foreach ( $this->modules as $y => $row ) {
			foreach ( self::runs( $row ) as [$x, $len] ) {
				$rects[] = [$ox + $x * $m, $oy + $y * $m, $len * $m, $m];
			}
		}
		return [$rects, []];
	}

	// ------------------------------------------------------------------
	// Encoding
	// ------------------------------------------------------------------

	private function build() : void {
		$data = $this->data;
		if ( ctype_digit( $data ) ) {
			$mode = 1;
		} elseif ( strspn( $data, self::ALPHANUMERIC ) === strlen( $data ) ) {
			$mode = 2;
		} else {
			$mode = 4;
		}
		$level = $this->errorCorrection;

		// Smallest version the data fits in.
		$bits = null;
		for ( $version = 1; $version <= 40; $version++ ) {
			$capacity = self::dataCodewords( $version, $level ) * 8;
			$bits = self::segment( $data, $mode, $version );
			if ( count( $bits ) <= $capacity ) {
				break;
			}
		}
		if ( $version > 40 ) {
			throw new PdfException( 'Data too long for a QR code at error correction level ' . $level );
		}
		$this->version = $version;

		// Terminator, byte alignment and pad codewords.
		$capacity = self::dataCodewords( $version, $level ) * 8;
		for ( $i = 0; $i < 4 && count( $bits ) < $capacity; $i++ ) {
			$bits[] = 0;
		}
		while ( 0 !== count( $bits ) % 8 ) {
			$bits[] = 0;
		}
		$codewords = [];
		foreach ( array_chunk( $bits, 8 ) as $byte ) {
			$codewords[] = (int) bindec( implode( '', $byte ) );
		}
		for ( $pad = 0xEC; count( $codewords ) < $capacity / 8; $pad ^= 0xEC ^ 0x11 ) {
			$codewords[] = $pad;
		}

		$size = $version * 4 + 17;
		$this->modules = array_fill( 0, $size, array_fill( 0, $size, false ) );
		$this->function = $this->modules;
		$this->drawFunctionPatterns();
		$this->drawCodewords( $this->interleave( $codewords ) );

		// Pick the mask with the lowest penalty.
		$best = 0;
		$bestPenalty = PHP_INT_MAX;
		for ( $mask = 0; $mask < 8; $mask++ ) {
			$this->applyMask( $mask );
			$this->drawFormatBits( $mask );
			$penalty = $this->penalty();
			if ( $penalty < $bestPenalty ) {
				$best = $mask;
				$bestPenalty = $penalty;
			}
			$this->applyMask( $mask ); // XOR again to undo
		}
		$this->mask = $best;
		$this->applyMask( $best );
		$this->drawFormatBits( $best );
	}

	/**
	 * Mode indicator, character count and data bits.
	 *
	 * @return list<int>
	 */
	private static function segment( string $data, int $mode, int $version ) : array {
		$bits = [];
		$append = static function ( int $value, int $length ) use ( &$bits ) : void {
			for ( $i = $length - 1; $i >= 0; $i-- ) {
				$bits[] = ( $value >> $i ) & 1;
			}
		};
		$tier = $version <= 9 ? 0 : ( $version <= 26 ? 1 : 2 );
		$append( $mode, 4 );
		if ( 1 === $mode ) {
			$append( strlen( $data ), [10, 12, 14][$tier] );
			foreach ( str_split( $data, 3 ) as $group ) {
				$append( (int) $group, [1 => 4, 2 => 7, 3 => 10][strlen( $group )] );
			}
		} elseif ( 2 === $mode ) {
			$append( strlen( $data ), [9, 11, 13][$tier] );
			foreach ( str_split( $data, 2 ) as $pair ) {
				$a = strpos( self::ALPHANUMERIC, $pair[0] );
				if ( 2 === strlen( $pair ) ) {
					$append( $a * 45 + strpos( self::ALPHANUMERIC, $pair[1] ), 11 );
				} else {
					$append( $a, 6 );
				}
			}
		} else {
			$append( strlen( $data ), [8, 16, 16][$tier] );
			foreach ( str_split( $data ) as $c ) {
				$append( ord( $c ), 8 );
			}
		}
		return $bits;
	}

	/** Modules available for data and error correction. */
	private static function rawModules( int $version ) : int {
		$result = ( 16 * $version + 128 ) * $version + 64;
		if ( $version >= 2 ) {
			$align = intdiv( $version, 7 ) + 2;
			$result -= ( 25 * $align - 10 ) * $align - 55;
			if ( $version >= 7 ) {
				$result -= 36;
			}
		}
		return $result;
	}

	private static function dataCodewords( int $version, string $level ) : int {
		return intdiv( self::rawModules( $version ), 8 ) - self::ECC_PER_BLOCK[$level][$version] * self::BLOCKS[$level][$version];
	}

	/**
	 * Split into blocks, add Reed-Solomon codewords and interleave.
	 *
	 * @param list<int> $data
	 * @return list<int>
	 */
	private function interleave( array $data ) : array {
		$version = $this->version;
		$level = $this->errorCorrection;
		$blocks = self::BLOCKS[$level][$version];
		$eccLen = self::ECC_PER_BLOCK[$level][$version];
		$raw = intdiv( self::rawModules( $version ), 8 );
		$short = $blocks - $raw % $blocks;
		$shortLen = intdiv( $raw, $blocks );
		$divisor = self::rsDivisor( $eccLen );
		$all = [];
		$k = 0;
		for ( $i = 0; $i < $blocks; $i++ ) {
			$len = $shortLen - $eccLen + ( $i < $short ? 0 : 1 );
			$dat = array_slice( $data, $k, $len );
			$k += $len;
			$ecc = self::rsRemainder( $dat, $divisor );
			if ( $i < $short ) {
				$dat[] = 0; // placeholder, skipped below
			}
			$all[] = array_merge( $dat, $ecc );
		}
		$out = [];
		$width = count( $all[0] );
		for ( $i = 0; $i < $width; $i++ ) {
			foreach ( $all as $j => $block ) {
				if ( $i !== $shortLen - $eccLen || $j >= $short ) {
					$out[] = $block[$i];
				}
			}
		}
		return $out;
	}

	/** @return list<int> */
	private static function rsDivisor( int $degree ) : array {
		$result = array_fill( 0, $degree, 0 );
		$result[$degree - 1] = 1;
		$root = 1;
		for ( $i = 0; $i < $degree; $i++ ) {
			for ( $j = 0; $j < $degree; $j++ ) {
				$result[$j] = self::gfMultiply( $result[$j], $root );
				if ( $j + 1 < $degree ) {
					$result[$j] ^= $result[$j + 1];
				}
			}
			$root = self::gfMultiply( $root, 0x02 );
		}
		return $result;
	}

	/**
	 * @param list<int> $data
	 * @param list<int> $divisor
	 * @return list<int>
	 */
	private static function rsRemainder( array $data, array $divisor ) : array {
		$result = array_fill( 0, count( $divisor ), 0 );
		foreach ( $data as $b ) {
			$factor = $b ^ array_shift( $result );
			$result[] = 0;
			foreach ( $divisor as $i => $coef ) {
				$result[$i] ^= self::gfMultiply( $coef, $factor );
			}
		}
		return $result;
	}

	/** Multiplication in GF(2^8) modulo x^8 + x^4 + x^3 + x^2 + 1. */
	private static function gfMultiply( int $x, int $y ) : int {
		$z = 0;
		for ( $i = 7; $i >= 0; $i-- ) {
			$z = ( $z << 1 ) ^ ( ( $z >> 7 ) * 0x11D );
			$z ^= ( ( $y >> $i ) & 1 ) * $x;
		}
		return $z;
	}

	// ------------------------------------------------------------------
	// Matrix
	// ------------------------------------------------------------------

	private function set( int $x, int $y, bool $dark ) : void {
		$this->modules[$y][$x] = $dark;
		$this->function[$y][$x] = true;
	}

	private function drawFunctionPatterns() : void {
		$size = count( $this->modules );
		for ( $i = 0; $i < $size; $i++ ) {
			$this->set( 6, $i, 0 === $i % 2 );
			$this->set( $i, 6, 0 === $i % 2 );
		}
		foreach ( [[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy] ) {
			for ( $dy = -4; $dy <= 4; $dy++ ) {
				for ( $dx = -4; $dx <= 4; $dx++ ) {
					$x = $cx + $dx;
					$y = $cy + $dy;
					if ( $x >= 0 && $x < $size && $y >= 0 && $y < $size ) {
						$dist = max( abs( $dx ), abs( $dy ) );
						$this->set( $x, $y, 2 !== $dist && 4 !== $dist );
					}
				}
			}
		}
		$positions = $this->alignmentPositions();
		$last = count( $positions ) - 1;
		foreach ( $positions as $i => $px ) {
			foreach ( $positions as $j => $py ) {
				if ( ( 0 === $i && 0 === $j ) || ( 0 === $i && $j === $last ) || ( $i === $last && 0 === $j ) ) {
					continue; // overlaps a finder pattern
				}
				for ( $dy = -2; $dy <= 2; $dy++ ) {
					for ( $dx = -2; $dx <= 2; $dx++ ) {
						$this->set( $px + $dx, $py + $dy, 1 !== max( abs( $dx ), abs( $dy ) ) );
					}
				}
			}
		}
		// Reserve the format areas (drawn later) and draw version bits.
		$this->drawFormatBits( 0 );
		if ( $this->version >= 7 ) {
			$rem = $this->version;
			for ( $i = 0; $i < 12; $i++ ) {
				$rem = ( $rem << 1 ) ^ ( ( $rem >> 11 ) * 0x1F25 );
			}
			$bits = $this->version << 12 | $rem;
			for ( $i = 0; $i < 18; $i++ ) {
				$dark = 1 === ( ( $bits >> $i ) & 1 );
				$a = $size - 11 + $i % 3;
				$b = intdiv( $i, 3 );
				$this->set( $a, $b, $dark );
				$this->set( $b, $a, $dark );
			}
		}
	}

	/** @return list<int> */
	private function alignmentPositions() : array {
		$v = $this->version;
		if ( 1 === $v ) {
			return [];
		}
		$count = intdiv( $v, 7 ) + 2;
		$step = intdiv( $v * 8 + $count * 3 + 5, $count * 4 - 4 ) * 2;
		$result = [];
		for ( $i = 0, $pos = $v * 4 + 10; $i < $count - 1; $i++, $pos -= $step ) {
			array_unshift( $result, $pos );
		}
		array_unshift( $result, 6 );
		return $result;
	}

	private function drawFormatBits( int $mask ) : void {
		$data = self::LEVEL_BITS[$this->errorCorrection] << 3 | $mask;
		$rem = $data;
		for ( $i = 0; $i < 10; $i++ ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 9 ) * 0x537 );
		}
		$bits = ( $data << 10 | $rem ) ^ 0x5412;
		$bit = static fn ( int $i ) : bool => 1 === ( ( $bits >> $i ) & 1 );
		$size = count( $this->modules );
		for ( $i = 0; $i <= 5; $i++ ) {
			$this->set( 8, $i, $bit( $i ) );
		}
		$this->set( 8, 7, $bit( 6 ) );
		$this->set( 8, 8, $bit( 7 ) );
		$this->set( 7, 8, $bit( 8 ) );
		for ( $i = 9; $i < 15; $i++ ) {
			$this->set( 14 - $i, 8, $bit( $i ) );
		}
		for ( $i = 0; $i < 8; $i++ ) {
			$this->set( $size - 1 - $i, 8, $bit( $i ) );
		}
		for ( $i = 8; $i < 15; $i++ ) {
			$this->set( 8, $size - 15 + $i, $bit( $i ) );
		}
		$this->set( 8, $size - 8, true ); // always dark
	}

	/** @param list<int> $codewords */
	private function drawCodewords( array $codewords ) : void {
		$size = count( $this->modules );
		$total = count( $codewords ) * 8;
		$i = 0;
		for ( $right = $size - 1; $right >= 1; $right -= 2 ) {
			if ( 6 === $right ) {
				$right = 5; // skip the vertical timing pattern
			}
			$upward = 0 === ( ( $right + 1 ) & 2 );
			for ( $vert = 0; $vert < $size; $vert++ ) {
				$y = $upward ? $size - 1 - $vert : $vert;
				for ( $j = 0; $j < 2; $j++ ) {
					$x = $right - $j;
					if ( ! $this->function[$y][$x] && $i < $total ) {
						$this->modules[$y][$x] = 1 === ( ( $codewords[$i >> 3] >> ( 7 - ( $i & 7 ) ) ) & 1 );
						$i++;
					}
				}
			}
		}
	}

	private function applyMask( int $mask ) : void {
		$size = count( $this->modules );
		for ( $y = 0; $y < $size; $y++ ) {
			for ( $x = 0; $x < $size; $x++ ) {
				if ( $this->function[$y][$x] ) {
					continue;
				}
				$invert = match ( $mask ) {
					0 => 0 === ( $x + $y ) % 2,
					1 => 0 === $y % 2,
					2 => 0 === $x % 3,
					3 => 0 === ( $x + $y ) % 3,
					4 => 0 === ( intdiv( $x, 3 ) + intdiv( $y, 2 ) ) % 2,
					5 => 0 === $x * $y % 2 + $x * $y % 3,
					6 => 0 === ( $x * $y % 2 + $x * $y % 3 ) % 2,
					default => 0 === ( ( $x + $y ) % 2 + $x * $y % 3 ) % 2,
				};
				if ( $invert ) {
					$this->modules[$y][$x] = ! $this->modules[$y][$x];
				}
			}
		}
	}

	/** Penalty score of the current matrix (ISO/IEC 18004, 7.8.3). */
	private function penalty() : int {
		$size = count( $this->modules );
		$penalty = 0;
		$dark = 0;
		$lines = [];
		for ( $i = 0; $i < $size; $i++ ) {
			$row = '';
			$col = '';
			for ( $j = 0; $j < $size; $j++ ) {
				$row .= $this->modules[$i][$j] ? '1' : '0';
				$col .= $this->modules[$j][$i] ? '1' : '0';
			}
			$lines[] = $row;
			$lines[] = $col;
			$dark += substr_count( $row, '1' );
		}
		foreach ( $lines as $line ) {
			// Rule 1: runs of five or more modules of one colour.
			preg_match_all( '/0{5,}|1{5,}/', $line, $m );
			foreach ( $m[0] as $run ) {
				$penalty += strlen( $run ) - 2;
			}
			// Rule 3: finder-like patterns with four light modules on a side.
			$padded = '0000' . $line . '0000';
			$penalty += 40 * ( preg_match_all( '/(?=00001011101)/', $padded ) + preg_match_all( '/(?=10111010000)/', $padded ) );
		}
		// Rule 2: 2×2 blocks of one colour.
		for ( $y = 0; $y < $size - 1; $y++ ) {
			for ( $x = 0; $x < $size - 1; $x++ ) {
				$c = $this->modules[$y][$x];
				if ( $c === $this->modules[$y][$x + 1] && $c === $this->modules[$y + 1][$x] && $c === $this->modules[$y + 1][$x + 1] ) {
					$penalty += 3;
				}
			}
		}
		// Rule 4: balance of dark and light modules.
		$total = $size * $size;
		$k = intdiv( abs( $dark * 20 - $total * 10 ) + $total - 1, $total ) - 1;
		return $penalty + max( 0, $k ) * 10;
	}
}
