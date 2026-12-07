<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Security;

use Callismart\PhpPdf\Exception\PdfException;

/**
 * Just enough ASN.1 DER to build CMS signatures and timestamp requests,
 * and to read certificates and timestamp responses.
 *
 * @internal used by Signer
 */
final class Der {
	public const SEQUENCE = 0x30;
	public const SET = 0x31;
	public const INTEGER = 0x02;
	public const OCTET_STRING = 0x04;
	public const NULL = 0x05;
	public const OID = 0x06;
	public const BOOLEAN = 0x01;

	public static function tlv( int $tag, string $content ) : string {
		$len = strlen( $content );
		if ( $len < 0x80 ) {
			return chr( $tag ) . chr( $len ) . $content;
		}
		$bytes = ltrim( pack( 'N', $len ), "\0" );
		return chr( $tag ) . chr( 0x80 | strlen( $bytes ) ) . $bytes . $content;
	}

	public static function sequence( string ...$items ) : string {
		return self::tlv( self::SEQUENCE, implode( '', $items ) );
	}

	/** A SET OF, sorted as DER requires. */
	public static function set( string ...$items ) : string {
		sort( $items, SORT_STRING );
		return self::tlv( self::SET, implode( '', $items ) );
	}

	/** Context-specific tag [n], constructed (explicit, or implicit over a constructed type). */
	public static function context( int $n, string $content ) : string {
		return self::tlv( 0xA0 | $n, $content );
	}

	public static function integer( int $v ) : string {
		$bytes = ltrim( pack( 'J', $v ), "\0" );
		if ( '' === $bytes || ord( $bytes[0] ) & 0x80 ) {
			$bytes = "\0" . $bytes;
		}
		return self::tlv( self::INTEGER, $bytes );
	}

	public static function octets( string $bytes ) : string {
		return self::tlv( self::OCTET_STRING, $bytes );
	}

	public static function null() : string {
		return "\x05\x00";
	}

	public static function boolean( bool $v ) : string {
		return self::tlv( self::BOOLEAN, $v ? "\xFF" : "\x00" );
	}

	public static function oid( string $dotted ) : string {
		$parts = array_map( 'intval', explode( '.', $dotted ) );
		$out = chr( 40 * $parts[0] + $parts[1] );
		foreach ( array_slice( $parts, 2 ) as $p ) {
			$chunk = chr( $p & 0x7F );
			$p >>= 7;
			while ( $p > 0 ) {
				$chunk = chr( 0x80 | ( $p & 0x7F ) ) . $chunk;
				$p >>= 7;
			}
			$out .= $chunk;
		}
		return self::tlv( self::OID, $out );
	}

	/** AlgorithmIdentifier with no parameters, or NULL parameters. */
	public static function algorithm( string $oid, bool $nullParams = false ) : string {
		return self::sequence( self::oid( $oid ), $nullParams ? self::null() : '' );
	}

	/**
	 * Read one element at $offset.
	 *
	 * @return array{tag:int,start:int,length:int,end:int} start of the content, end of the element
	 */
	public static function read( string $der, int $offset ) : array {
		if ( $offset + 2 > strlen( $der ) ) {
			throw new PdfException( 'Truncated DER data' );
		}
		$tag = ord( $der[$offset] );
		$len = ord( $der[$offset + 1] );
		$pos = $offset + 2;
		if ( $len & 0x80 ) {
			$n = $len & 0x7F;
			if ( 0 === $n || $n > 4 ) {
				throw new PdfException( 'Unsupported DER length' );
			}
			$len = 0;
			for ( $i = 0; $i < $n; $i++ ) {
				$len = ( $len << 8 ) | ord( $der[$pos + $i] ?? "\0" );
			}
			$pos += $n;
		}
		if ( $pos + $len > strlen( $der ) ) {
			throw new PdfException( 'Truncated DER data' );
		}
		return ['tag' => $tag, 'start' => $pos, 'length' => $len, 'end' => $pos + $len];
	}

	/**
	 * The elements inside a constructed element.
	 *
	 * @param array{tag:int,start:int,length:int,end:int} $el
	 * @return list<array{tag:int,start:int,length:int,end:int,offset:int}>
	 */
	public static function children( string $der, array $el ) : array {
		$out = [];
		$pos = $el['start'];
		while ( $pos < $el['end'] ) {
			$child = self::read( $der, $pos ) + ['offset' => $pos];
			$out[] = $child;
			$pos = $child['end'];
		}
		return $out;
	}

	/**
	 * The complete encoding of an element.
	 *
	 * @param array{offset:int,end:int} $el
	 */
	public static function raw( string $der, array $el ) : string {
		return substr( $der, $el['offset'], $el['end'] - $el['offset'] );
	}
}
