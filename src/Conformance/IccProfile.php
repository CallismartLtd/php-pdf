<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Conformance;

/**
 * A compact sRGB ICC profile (version 2.1), built in code so no binary
 * file has to ship with the library. It describes IEC 61966-2.1: the sRGB
 * primaries adapted to D50 and the sRGB tone curve, sampled at 1024 points.
 *
 * Used as the output intent of PDF/A files.
 */
final class IccProfile {
	public const SRGB_DESCRIPTION = 'sRGB IEC61966-2.1';

	private static ?string $srgb = null;

	public static function srgb() : string {
		return self::$srgb ??= self::buildSrgb();
	}

	private static function buildSrgb() : string {
		$curve = '';
		$n = 1024;
		for ( $i = 0; $i < $n; $i++ ) {
			$v = $i / ( $n - 1 );
			$lin = $v <= 0.04045 ? $v / 12.92 : ( ( $v + 0.055 ) / 1.055 ) ** 2.4;
			$curve .= pack( 'n', (int) round( $lin * 65535 ) );
		}
		$trc = 'curv' . "\0\0\0\0" . pack( 'N', $n ) . $curve;

		$tags = [
			'desc' => self::description( self::SRGB_DESCRIPTION ),
			'cprt' => 'text' . "\0\0\0\0" . "No copyright, use freely\0",
			'wtpt' => self::xyz( 0.9642, 1.0, 0.8249 ),
			'rXYZ' => self::xyz( 0.4361, 0.2225, 0.0139 ),
			'gXYZ' => self::xyz( 0.3851, 0.7169, 0.0971 ),
			'bXYZ' => self::xyz( 0.1431, 0.0606, 0.7141 ),
			'rTRC' => $trc,
			'gTRC' => $trc,
			'bTRC' => $trc,
		];

		// tag table, then the tag data (4-byte aligned; the three curves share one copy)
		$count = count( $tags );
		$offset = 128 + 4 + 12 * $count;
		$table = pack( 'N', $count );
		$data = '';
		$placed = [];
		foreach ( $tags as $sig => $bytes ) {
			$key = md5( $bytes );
			if ( ! isset( $placed[$key] ) ) {
				$placed[$key] = $offset + strlen( $data );
				$data .= $bytes . str_repeat( "\0", ( 4 - strlen( $bytes ) % 4 ) % 4 );
			}
			$table .= $sig . pack( 'NN', $placed[$key], strlen( $bytes ) );
		}
		$size = 128 + strlen( $table ) + strlen( $data );

		$header = pack( 'N', $size )
			. "\0\0\0\0"               // preferred CMM
			. "\x02\x10\0\0"           // version 2.1
			. 'mntr' . 'RGB ' . 'XYZ '
			. pack( 'nnnnnn', 2024, 1, 1, 0, 0, 0 )
			. 'acsp'
			. "\0\0\0\0"               // platform
			. "\0\0\0\0"               // flags
			. "\0\0\0\0" . "\0\0\0\0"  // manufacturer, model
			. "\0\0\0\0\0\0\0\0"       // attributes
			. "\0\0\0\0"               // rendering intent: perceptual
			. self::s15( 0.9642 ) . self::s15( 1.0 ) . self::s15( 0.8249 ) // PCS illuminant (D50)
			. "\0\0\0\0";              // creator
		$header .= str_repeat( "\0", 128 - strlen( $header ) );

		return $header . $table . $data;
	}

	private static function xyz( float $x, float $y, float $z ) : string {
		return 'XYZ ' . "\0\0\0\0" . self::s15( $x ) . self::s15( $y ) . self::s15( $z );
	}

	private static function s15( float $v ) : string {
		return pack( 'N', (int) round( $v * 65536 ) & 0xFFFFFFFF );
	}

	/** textDescriptionType: ASCII, then empty Unicode and ScriptCode parts. */
	private static function description( string $text ) : string {
		$ascii = $text . "\0";
		return 'desc' . "\0\0\0\0" . pack( 'N', strlen( $ascii ) ) . $ascii
			. "\0\0\0\0" . "\0\0\0\0"        // Unicode language code and count
			. "\0\0" . "\0" . str_repeat( "\0", 67 ); // ScriptCode code, count and 67 bytes
	}
}
