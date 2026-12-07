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
			foreach ( $words as $word ) {
				$candidate = '' === $line ? $word : $line . ' ' . $word;
				if ( '' !== $line && $measure( $candidate ) > $maxWidth ) {
					$out[] = $line;
					$line = $word;
				} else {
					$line = $candidate;
				}
				// Break words that are longer than a full line.
				while ( $measure( $line ) > $maxWidth && mb_strlen( $line ) > 1 ) {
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
				}
			}
			$out[] = $line;
		}
		return $out;
	}
}
