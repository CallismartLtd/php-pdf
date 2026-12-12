<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Graphics;

use Callismart\PhpPdf\Font\FontFace;

/**
 * Greedy word wrapping for plain text.
 */
final class TextWrapper {
	/**
	 * @param (\Closure(string):float)|null $measure width of a string in points
	 *        (defaults to the face; pass one that accounts for fallback fonts)
	 * @return list<string> lines
	 */
	public static function wrap( string $text, FontFace $face, float $size, float $maxWidth, float $letterSpacing = 0.0, ?\Closure $measure = null ) : array {
		$measure ??= static fn ( string $t ) : float => $face->width( $t, $size, $letterSpacing );
		$out = [];
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) ?: [] as $paragraph ) {
			$words = preg_split( '/[ \t]+/', $paragraph ) ?: [];
			$line = '';
			$lineWidth = 0.0;
			// Slack for the one kerning pair that adding a word to the line
			// leaves out (last character and space): lines this close to
			// the limit are measured whole.
			$slack = 0.05 * $size;
			foreach ( $words as $word ) {
				if ( '' === $line ) {
					$line = $word;
					$lineWidth = $measure( $word );
				} else {
					$candidate = $line . ' ' . $word;
					$width = $lineWidth + $measure( ' ' . $word );
					if ( $width > $maxWidth - $slack && $width < $maxWidth + $slack ) {
						$width = $measure( $candidate );
					}
					if ( $width > $maxWidth ) {
						$out[] = $line;
						$line = $word;
						$lineWidth = $measure( $word );
					} else {
						$line = $candidate;
						$lineWidth = $width;
					}
				}
				// Break words that are longer than a full line.
				while ( $lineWidth > $maxWidth && mb_strlen( $line ) > 1 ) {
					$chars = mb_str_split( $line );
					$part = '';
					foreach ( $chars as $i => $ch ) {
						if ( '' !== $part && $measure( $part . $ch ) > $maxWidth ) {
							break;
						}
						$part .= $ch;
					}
					$out[] = $part;
					$line = mb_substr( $line, mb_strlen( $part ) );
					$lineWidth = $measure( $line );
				}
			}
			$out[] = $line;
		}
		return $out;
	}
}
