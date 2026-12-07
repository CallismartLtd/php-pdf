<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Text;

/**
 * Unicode character properties used for shaping (from the generated
 * table in Data/unicode.php).
 */
final class Unicode {
	/** @var array<string,array<int,string>> */
	private static array $cache = ['joining' => [], 'scripts' => []];

	/** Joining_Type: D (dual), R (right), L (left), C (join causing), T (transparent) or U (non-joining). */
	public static function joiningType( int $cp ) : string {
		if ( $cp < 0x0300 ) {
			return 'U';
		}
		return self::$cache['joining'][$cp] ??= self::range( 'joining', $cp, 'U' );
	}

	/**
	 * OpenType script tag of a character: arab, syrc, nko, hebr, thaa,
	 * mong, latn (any other script), zinh (inherited) or zyyy (common).
	 */
	public static function script( int $cp ) : string {
		if ( $cp < 0x80 ) {
			return ( $cp >= 0x41 && $cp <= 0x5A ) || ( $cp >= 0x61 && $cp <= 0x7A ) ? 'latn' : 'zyyy';
		}
		return self::$cache['scripts'][$cp] ??= self::range( 'scripts', $cp, 'latn' );
	}

	/** Canonical combining class (0 for base characters). */
	public static function combiningClass( int $cp ) : int {
		return Bidi::data()['ccc'][$cp] ?? 0;
	}

	/** Default ignorable characters that are never drawn (joiners, directional marks ...). */
	public static function isDefaultIgnorable( int $cp ) : bool {
		return 0x00AD === $cp || 0x034F === $cp || 0x061C === $cp || ( $cp >= 0x200B && $cp <= 0x200F )
			|| ( $cp >= 0x202A && $cp <= 0x202E ) || ( $cp >= 0x2060 && $cp <= 0x206F ) || 0xFEFF === $cp
			|| ( $cp >= 0xFE00 && $cp <= 0xFE0F ) || ( $cp >= 0x180B && $cp <= 0x180F );
	}

	private static function range( string $table, int $cp, string $default ) : string {
		$ranges = Bidi::data()[$table];
		$lo = 0;
		$hi = count( $ranges ) - 1;
		while ( $lo <= $hi ) {
			$mid = ( $lo + $hi ) >> 1;
			if ( $cp < $ranges[$mid][0] ) {
				$hi = $mid - 1;
			} elseif ( $cp > $ranges[$mid][1] ) {
				$lo = $mid + 1;
			} else {
				return $ranges[$mid][2];
			}
		}
		return $default;
	}
}
