<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Font;

/**
 * A resolved font plus the synthetic styles needed to approximate the
 * requested weight/style when the family lacks a matching face.
 */
final class FontFace {
	private const CACHE_SIZE = 20000;

	/** @var array<string,array{float,int}> width at 1 pt and character count (0 when shaped), by text */
	private array $widths = [];

	public function __construct(
		public readonly FontInterface $font,
		public readonly bool $syntheticBold = false,
		public readonly bool $syntheticItalic = false,
	) {}

	public function width( string $text, float $size, float $letterSpacing = 0.0 ) : float {
		// Text is measured over and over while lines are wrapped and
		// justified: keep the width at 1 pt and the character count.
		if ( ! isset( $this->widths[$text] ) ) {
			if ( count( $this->widths ) >= self::CACHE_SIZE ) {
				$this->widths = [];
			}
			$this->widths[$text] = $this->shapes( $text )
				? [$this->font->stringWidth( $text, 1.0 ), 0] // spacing would break cursive joins and marks: not applied
				: [$this->font->stringWidth( $text, 1.0 ), mb_strlen( $text, 'UTF-8' )];
		}
		[$w, $chars] = $this->widths[$text];
		$w *= $size;
		if ( $chars > 0 ) {
			if ( 0.0 != $letterSpacing ) {
				$w += $letterSpacing * $chars;
			}
			if ( $this->syntheticBold ) {
				$w += $size * 0.02 * $chars;
			}
		}
		return $w;
	}

	/** Whether the text is drawn as an OpenType-shaped run (letter spacing does not apply). */
	public function shapes( string $text ) : bool {
		return $this->font instanceof TrueTypeFont && TrueTypeFont::isComplex( $text );
	}
}
