<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Writer;

/**
 * A PDF name object (/Name).
 */
final class PdfName {
	public function __construct( public readonly string $name ) {}

	public function __toString() : string {
		// most names are plain letters and digits
		if ( 1 === preg_match( '/^[A-Za-z0-9.\-_+*]+$/D', $this->name ) ) {
			return '/' . $this->name;
		}
		$out = '/';
		$len = strlen( $this->name );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $this->name[$i];
			$o = ord( $c );
			if ( $o < 33 || $o > 126 || false !== strpbrk( $c, '#()<>[]{}/%' ) ) {
				$out .= sprintf( '#%02X', $o );
			} else {
				$out .= $c;
			}
		}
		return $out;
	}
}
