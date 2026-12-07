<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Barcode;

use Callismart\PhpPdf\Exception\PdfException;

/**
 * Code 39 (ISO/IEC 16388): digits, upper-case letters and - . space $ / + %,
 * with an optional modulo-43 check character.
 */
final class Code39 extends LinearBarcode {
	private const CHARS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ-. $/+%';

	/** Narrow (n) and wide (w) elements, bar first, for each character and the * start/stop. */
	private const PATTERNS = [
		'0' => 'nnnwwnwnn', '1' => 'wnnwnnnnw', '2' => 'nnwwnnnnw', '3' => 'wnwwnnnnn', '4' => 'nnnwwnnnw',
		'5' => 'wnnwwnnnn', '6' => 'nnwwwnnnn', '7' => 'nnnwnnwnw', '8' => 'wnnwnnwnn', '9' => 'nnwwnnwnn',
		'A' => 'wnnnnwnnw', 'B' => 'nnwnnwnnw', 'C' => 'wnwnnwnnn', 'D' => 'nnnnwwnnw', 'E' => 'wnnnwwnnn',
		'F' => 'nnwnwwnnn', 'G' => 'nnnnnwwnw', 'H' => 'wnnnnwwnn', 'I' => 'nnwnnwwnn', 'J' => 'nnnnwwwnn',
		'K' => 'wnnnnnnww', 'L' => 'nnwnnnnww', 'M' => 'wnwnnnnwn', 'N' => 'nnnnwnnww', 'O' => 'wnnnwnnwn',
		'P' => 'nnwnwnnwn', 'Q' => 'nnnnnnwww', 'R' => 'wnnnnnwwn', 'S' => 'nnwnnnwwn', 'T' => 'nnnnwnwwn',
		'U' => 'wwnnnnnnw', 'V' => 'nwwnnnnnw', 'W' => 'wwwnnnnnn', 'X' => 'nwnnwnnnw', 'Y' => 'wwnnwnnnn',
		'Z' => 'nwwnwnnnn', '-' => 'nwnnnnwnw', '.' => 'wwnnnnwnn', ' ' => 'nwwnnnwnn', '$' => 'nwnwnwnnn',
		'/' => 'nwnwnnnwn', '+' => 'nwnnnwnwn', '%' => 'nnnwnwnwn', '*' => 'nwnnwnwnn',
	];

	private readonly string $encoded;

	public function __construct( private readonly string $data, bool $checksum = false ) {
		parent::__construct();
		if ( '' === $data || strspn( $data, self::CHARS ) !== strlen( $data ) ) {
			throw new PdfException( 'Code 39 encodes only 0-9, A-Z and - . space $ / + %' );
		}
		$encoded = $data;
		if ( $checksum ) {
			$sum = 0;
			foreach ( str_split( $data ) as $c ) {
				$sum += strpos( self::CHARS, $c );
			}
			$encoded .= self::CHARS[$sum % 43];
		}
		$this->encoded = $encoded;
		$this->refresh();
	}

	/** The data, without the start/stop characters or the check character. */
	public function text() : string {
		return $this->data;
	}

	protected function encode() : string {
		$out = [];
		foreach ( str_split( '*' . $this->encoded . '*' ) as $c ) {
			$out[] = self::widths( strtr( self::PATTERNS[$c], ['n' => '1', 'w' => '3'] ) );
		}
		return implode( '0', $out ); // narrow gap between characters
	}
}
