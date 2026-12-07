<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Font;

use Callismart\PhpPdf\Exception\PdfException;

/**
 * Converts WOFF and WOFF2 web fonts back to the TrueType/OpenType (sfnt)
 * data they wrap.
 */
final class Woff {
	/** Whether the data is a WOFF or WOFF2 font. */
	public static function isWoff( string $data ) : bool {
		$sig = substr( $data, 0, 4 );
		return 'wOFF' === $sig || 'wOF2' === $sig;
	}

	/** The sfnt (TTF/OTF) data of a WOFF or WOFF2 font. */
	public static function toSfnt( string $data ) : string {
		return match ( substr( $data, 0, 4 ) ) {
			'wOFF' => self::woff1( $data ),
			'wOF2' => Woff2::toSfnt( $data ),
			default => throw new PdfException( 'Not a WOFF font' ),
		};
	}

	/** WOFF 1.0: tables compressed one by one with zlib. */
	private static function woff1( string $data ) : string {
		if ( strlen( $data ) < 44 ) {
			throw new PdfException( 'Truncated WOFF font' );
		}
		$h = unpack( 'Nflavor/Nlength/nnumTables', $data, 4 );
		$n = $h['numTables'];
		if ( 44 + 20 * $n > strlen( $data ) ) {
			throw new PdfException( 'Truncated WOFF table directory' );
		}
		$tables = [];
		for ( $i = 0; $i < $n; $i++ ) {
			$e = unpack( 'a4tag/Noffset/NcompLength/NorigLength', $data, 44 + 20 * $i );
			if ( $e['offset'] + $e['compLength'] > strlen( $data ) || $e['compLength'] > $e['origLength'] ) {
				throw new PdfException( "Invalid WOFF table '{$e['tag']}'" );
			}
			$raw = substr( $data, $e['offset'], $e['compLength'] );
			if ( $e['compLength'] < $e['origLength'] ) {
				$raw = @gzuncompress( $raw, $e['origLength'] );
				if ( false === $raw ) {
					throw new PdfException( "Could not decompress WOFF table '{$e['tag']}'" );
				}
			}
			if ( strlen( $raw ) !== $e['origLength'] ) {
				throw new PdfException( "WOFF table '{$e['tag']}' has the wrong length" );
			}
			$tables[$e['tag']] = $raw;
		}
		return self::sfnt( $h['flavor'], $tables );
	}

	/**
	 * Assemble an sfnt file from its tables.
	 *
	 * @param array<string,string> $tables tag => data
	 */
	public static function sfnt( int $flavor, array $tables ) : string {
		ksort( $tables, SORT_STRING );
		$n = count( $tables );
		$entrySelector = 0;
		while ( ( 2 << $entrySelector ) <= $n ) {
			$entrySelector++;
		}
		$searchRange = ( 1 << $entrySelector ) * 16;
		$head = pack( 'Nnnnn', $flavor, $n, $searchRange, $entrySelector, $n * 16 - $searchRange );
		$offset = 12 + 16 * $n;
		$dir = '';
		$body = '';
		foreach ( $tables as $tag => $table ) {
			$len = strlen( $table );
			$padded = $table . str_repeat( "\0", ( 4 - $len % 4 ) % 4 );
			$dir .= pack( 'a4NNN', $tag, self::checksum( $padded ), $offset + strlen( $body ), $len );
			$body .= $padded;
		}
		return $head . $dir . $body;
	}

	private static function checksum( string $padded ) : int {
		$sum = 0;
		foreach ( unpack( 'N*', $padded ) ?: [] as $word ) {
			$sum = ( $sum + $word ) & 0xFFFFFFFF;
		}
		return $sum;
	}
}
