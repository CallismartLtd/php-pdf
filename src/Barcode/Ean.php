<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Barcode;

use Callismart\PhpPdf\Exception\PdfException;

/**
 * EAN-13, EAN-8 and UPC-A retail barcodes. The check digit is added when
 * left out and verified when given.
 */
final class Ean extends LinearBarcode {
	public const EAN13 = 'EAN-13';
	public const EAN8 = 'EAN-8';
	public const UPCA = 'UPC-A';

	/** Left-hand odd parity (L) codes; R is their complement, G the reverse of R. */
	private const L = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011'];

	/** Parity of the six left digits, selected by the first EAN-13 digit. */
	private const PARITY = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];

	private readonly string $digits;

	public function __construct( public readonly string $type, string $digits ) {
		parent::__construct();
		$digits = preg_replace( '/[\s-]/', '', $digits ) ?? $digits;
		$length = match ( $type ) {
			self::EAN13 => 13,
			self::EAN8 => 8,
			self::UPCA => 12,
			default => throw new PdfException( "Unknown EAN type '{$type}'" ),
		};
		if ( ! ctype_digit( $digits ) || ( strlen( $digits ) !== $length && strlen( $digits ) !== $length - 1 ) ) {
			throw new PdfException( "{$type} needs " . ( $length - 1 ) . " or {$length} digits" );
		}
		$check = self::checkDigit( substr( $digits, 0, $length - 1 ) );
		if ( strlen( $digits ) === $length && (int) $digits[$length - 1] !== $check ) {
			throw new PdfException( "Invalid {$type} check digit: expected {$check}" );
		}
		$this->digits = substr( $digits, 0, $length - 1 ) . $check;
		$this->barHeight = $this->moduleWidth * ( self::EAN8 === $type ? 55 : 69 ); // nominal proportions
		$this->refresh();
	}

	/** Modulo-10 check digit, weights 3 and 1 from the right. */
	public static function checkDigit( string $digits ) : int {
		$sum = 0;
		foreach ( array_reverse( str_split( $digits ) ) as $i => $d ) {
			$sum += (int) $d * ( 0 === $i % 2 ? 3 : 1 );
		}
		return ( 10 - $sum % 10 ) % 10;
	}

	/** All digits, check digit included. */
	public function text() : string {
		return $this->digits;
	}

	protected function encode() : string {
		$d = self::UPCA === $this->type ? '0' . $this->digits : $this->digits;
		if ( self::EAN8 === $this->type ) {
			return '101' . $this->side( substr( $d, 0, 4 ), 'LLLL' ) . '01010' . $this->side( substr( $d, 4 ), 'RRRR' ) . '101';
		}
		return '101' . $this->side( substr( $d, 1, 6 ), self::PARITY[(int) $d[0]] ) . '01010' . $this->side( substr( $d, 7 ), 'RRRRRR' ) . '101';
	}

	private function side( string $digits, string $parity ) : string {
		$out = '';
		foreach ( str_split( $digits ) as $i => $c ) {
			$l = self::L[(int) $c];
			$r = strtr( $l, '01', '10' );
			$out .= match ( $parity[$i] ) {
				'L' => $l,
				'G' => strrev( $r ),
				default => $r,
			};
		}
		return $out;
	}

	protected function quietModules() : array {
		return match ( $this->type ) {
			self::EAN8 => [7, 7],
			self::UPCA => [11, 11],
			default => [11, 7],
		};
	}

	protected function guards() : array {
		$n = strlen( $this->modules() );
		$ranges = [[0, 2], [( $n - 5 ) / 2, ( $n + 3 ) / 2], [$n - 3, $n - 1]];
		if ( self::UPCA === $this->type ) {
			// UPC-A also draws the first and last digit full length
			$ranges[] = [3, 9];
			$ranges[] = [$n - 10, $n - 4];
		}
		$guards = [];
		foreach ( $ranges as [$from, $to] ) {
			for ( $i = (int) $from; $i <= (int) $to; $i++ ) {
				$guards[$i] = true;
			}
		}
		return $guards;
	}

	protected function textGroups() : array {
		$d = $this->digits;
		return match ( $this->type ) {
			self::EAN8 => [[substr( $d, 0, 4 ), 4.0, 30.0, true], [substr( $d, 4 ), 36.0, 62.0, true]],
			self::UPCA => [
				[$d[0], -9.0, -2.0, false], [substr( $d, 1, 5 ), 11.0, 44.0, true],
				[substr( $d, 6, 5 ), 50.0, 83.0, true], [$d[11], 97.0, 104.0, false],
			],
			default => [[$d[0], -9.0, -2.0, false], [substr( $d, 1, 6 ), 4.0, 44.0, true], [substr( $d, 7 ), 50.0, 90.0, true]],
		};
	}
}
