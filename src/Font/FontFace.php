<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Font;

/**
 * A resolved font plus the synthetic styles needed to approximate the
 * requested weight/style when the family lacks a matching face.
 */
final class FontFace {
	public function __construct(
		public readonly FontInterface $font,
		public readonly bool $syntheticBold = false,
		public readonly bool $syntheticItalic = false,
	) {}

	public function width( string $text, float $size, float $letterSpacing = 0.0 ) : float {
		$w = $this->font->stringWidth( $text, $size );
		if ( $this->shapes( $text ) ) {
			return $w; // spacing would break cursive joins and marks: not applied
		}
		if ( 0.0 != $letterSpacing ) {
			$w += $letterSpacing * mb_strlen( $text, 'UTF-8' );
		}
		if ( $this->syntheticBold ) {
			$w += $size * 0.02 * mb_strlen( $text, 'UTF-8' );
		}
		return $w;
	}

	/** Whether the text is drawn as an OpenType-shaped run (letter spacing does not apply). */
	public function shapes( string $text ) : bool {
		return $this->font instanceof TrueTypeFont && TrueTypeFont::isComplex( $text );
	}
}
