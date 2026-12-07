<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Barcode;

use Callismart\PhpPdf\Exception\PdfException;

/**
 * Code 128 (ISO/IEC 15417). Encodes any ASCII character, switching between
 * code sets A (control characters), B (text) and C (digit pairs) to keep
 * the symbol short.
 */
final class Code128 extends LinearBarcode {
	/** Bar/space widths of symbol values 0-106 (106 is the stop pattern). */
	private const PATTERNS = [
		'212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
		'221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
		'221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
		'212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
		'231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
		'231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
		'314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
		'112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
		'111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
		'214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
		'114131', '311141', '411131', '211412', '211214', '211232', '2331112',
	];

	private const START = ['A' => 103, 'B' => 104, 'C' => 105];
	private const STOP = 106;

	public function __construct( private readonly string $data ) {
		parent::__construct();
		if ( '' === $data ) {
			throw new PdfException( 'Code 128 needs at least one character' );
		}
		if ( preg_match( '/[^\x00-\x7F]/', $data ) ) {
			throw new PdfException( 'Code 128 encodes ASCII characters only' );
		}
		$this->refresh();
	}

	public function text() : string {
		return preg_replace( '/[\x00-\x1F\x7F]/', ' ', $this->data ) ?? $this->data;
	}

	/**
	 * Symbol values, start and check characters included, stop excluded.
	 *
	 * @return list<int>
	 */
	public function values() : array {
		$data = $this->data;
		$len = strlen( $data );
		$digitsAt = static function ( int $i ) use ( $data, $len ) : int {
			$n = 0;
			while ( $i + $n < $len && ctype_digit( $data[$i + $n] ) ) {
				$n++;
			}
			return $n;
		};
		// Set A is needed for control characters, B for lower case.
		$needsA = static function ( int $from ) use ( $data, $len ) : bool {
			for ( $i = $from; $i < $len; $i++ ) {
				$o = ord( $data[$i] );
				if ( $o < 32 ) {
					return true;
				}
				if ( $o >= 96 ) {
					return false;
				}
			}
			return false;
		};

		$run = $digitsAt( 0 );
		if ( $run >= 4 || ( $run === $len && 0 === $run % 2 ) ) {
			$set = 'C';
		} else {
			$set = $needsA( 0 ) ? 'A' : 'B';
		}
		$values = [self::START[$set]];
		$i = 0;
		while ( $i < $len ) {
			if ( 'C' === $set ) {
				if ( $digitsAt( $i ) >= 2 ) {
					$values[] = (int) substr( $data, $i, 2 );
					$i += 2;
					continue;
				}
				$set = $needsA( $i ) ? 'A' : 'B';
				$values[] = 'A' === $set ? 101 : 100;
				continue;
			}
			// Switch to C for a run of digits worth it: 4 at the end, 6 elsewhere.
			$run = $digitsAt( $i );
			if ( $run >= 4 && ( $i + $run === $len || $run >= 6 ) ) {
				if ( 1 === $run % 2 ) {
					$values[] = $this->value( $data[$i], $set );
					$i++;
				}
				$set = 'C';
				$values[] = 99;
				continue;
			}
			$o = ord( $data[$i] );
			if ( 'B' === $set && $o < 32 || 'A' === $set && $o >= 96 ) {
				$other = 'A' === $set ? 'B' : 'A';
				// A single character from the other set: use SHIFT.
				$next = $i + 1 < $len ? ord( $data[$i + 1] ) : null;
				$nextFits = null === $next || ( 'B' === $set ? $next >= 32 : $next < 96 );
				if ( $nextFits ) {
					$values[] = 98;
					$values[] = $this->value( $data[$i], $other );
					$i++;
					continue;
				}
				$set = $other;
				$values[] = 'A' === $set ? 101 : 100;
				continue;
			}
			$values[] = $this->value( $data[$i], $set );
			$i++;
		}
		$sum = $values[0];
		foreach ( $values as $k => $v ) {
			$sum += $k * $v;
		}
		$values[] = $sum % 103;
		return $values;
	}

	protected function encode() : string {
		$out = '';
		foreach ( $this->values() as $v ) {
			$out .= self::widths( self::PATTERNS[$v] );
		}
		return $out . self::widths( self::PATTERNS[self::STOP] );
	}

	private function value( string $char, string $set ) : int {
		$o = ord( $char );
		if ( 'A' === $set ) {
			return $o < 32 ? $o + 64 : $o - 32;
		}
		return $o - 32;
	}
}
