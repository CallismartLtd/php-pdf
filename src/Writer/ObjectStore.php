<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Writer;

use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Security\Encryption;

/**
 * Collects indirect objects and serializes a complete PDF file
 * (header, body, cross-reference table and trailer).
 */
final class ObjectStore {
	/** @var array<int,string> */
	private array $objects = [];
	private int $next = 1;

	private const ESCAPES = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f", '(' => '(', ')' => ')', '\\' => '\\'];

	private ?Encryption $encryption = null;
	/** @var array<int,true> objects written without encryption */
	private array $plain = [];
	/** @var array<int,true> signature values: their /Contents stays unencrypted */
	private array $signatures = [];

	public function __construct( private readonly bool $compress = true ) {}

	public function reserve() : PdfReference {
		return new PdfReference( $this->next++ );
	}

	/** Store any value as an indirect object. Returns its reference. */
	public function add( mixed $value, ?PdfReference $ref = null ) : PdfReference {
		$ref ??= $this->reserve();
		$this->objects[$ref->id] = Serializer::value( $value );
		return $ref;
	}

	/**
	 * Store a stream object.
	 *
	 * @param array<string,mixed> $dict extra dictionary entries
	 * @param bool|null $compress override the store-wide compression flag;
	 *                            pass false for data that is already encoded
	 */
	public function addStream( string $data, array $dict = [], ?PdfReference $ref = null, ?bool $compress = null ) : PdfReference {
		$ref ??= $this->reserve();
		if ( ( $compress ?? $this->compress ) && ! isset( $dict['Filter'] ) ) {
			$z = gzcompress( $data, 6 );
			if ( false !== $z && strlen( $z ) < strlen( $data ) ) {
				$data = $z;
				$dict['Filter'] = new PdfName( 'FlateDecode' );
			}
		}
		$dict['Length'] = strlen( $data );
		$this->objects[$ref->id] = Serializer::dict( $dict ) . "\nstream\n" . $data . "\nendstream";
		return $ref;
	}

	/**
	 * Encrypt every string and stream on output, except in the listed
	 * objects (the Encrypt dictionary itself, unencrypted metadata).
	 *
	 * @param list<int> $plain object numbers left as they are
	 * @param list<int> $signatures signature dictionaries, whose /Contents is not encrypted
	 */
	public function encryptWith( Encryption $encryption, array $plain, array $signatures = [] ) : void {
		$this->encryption = $encryption;
		$this->plain = array_fill_keys( $plain, true );
		$this->signatures = array_fill_keys( $signatures, true );
	}

	public function compressionEnabled() : bool {
		return $this->compress;
	}

	/**
	 * Produce the final file.
	 *
	 * @param array<string,mixed> $trailerExtra
	 */
	public function output( PdfReference $root, ?PdfReference $info, array $trailerExtra = [], string $version = '1.7' ) : string {
		$count = $this->next;
		$out = "%PDF-{$version}\n%\xE2\xE3\xCF\xD3\n";
		$offsets = [];
		for ( $i = 1; $i < $count; $i++ ) {
			if ( ! isset( $this->objects[$i] ) ) {
				throw new PdfException( "Object {$i} was reserved but never written" );
			}
			$offsets[$i] = strlen( $out );
			$body = null !== $this->encryption && ! isset( $this->plain[$i] ) ? $this->encryptObject( $this->objects[$i], $i ) : $this->objects[$i];
			$out .= $i . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen( $out );
		$out .= "xref\n0 {$count}\n0000000000 65535 f \n";
		for ( $i = 1; $i < $count; $i++ ) {
			$out .= sprintf( "%010d 00000 n \n", $offsets[$i] );
		}
		$trailer = ['Size' => $count, 'Root' => $root, 'Info' => $info] + $trailerExtra;
		$out .= "trailer\n" . Serializer::dict( $trailer ) . "\nstartxref\n{$xref}\n%%EOF\n";
		return $out;
	}

	/**
	 * Encrypt the strings and the stream data of one serialized object.
	 * Strings are re-written in hex; a stream's Length is updated.
	 */
	private function encryptObject( string $object, int $num ) : string {
		$enc = $this->encryption;
		$out = '';
		$len = strlen( $object );
		$i = 0;
		while ( $i < $len ) {
			if ( ! preg_match( '/[(<]|\nstream\n/', $object, $m, PREG_OFFSET_CAPTURE, $i ) ) {
				$out .= substr( $object, $i );
				break;
			}
			$at = $m[0][1];
			$out .= substr( $object, $i, $at - $i );
			if ( "\nstream\n" === $m[0][0] ) {
				$start = $at + 8;
				$end = strrpos( $object, "\nendstream" );
				if ( false === $end || $end < $start ) {
					throw new PdfException( "Malformed stream in object {$num}" );
				}
				$data = $enc->encrypt( substr( $object, $start, $end - $start ), $num );
				$out = preg_replace( '/\/Length \d+(?=>>$)/', '/Length ' . strlen( $data ), $out, 1 ) ?? $out;
				return $out . "\nstream\n" . $data . substr( $object, $end );
			}
			if ( '<' === $m[0][0] ) {
				if ( '<' === ( $object[$at + 1] ?? '' ) ) {
					$out .= '<<';
					$i = $at + 2;
					continue;
				}
				$close = strpos( $object, '>', $at );
				if ( false === $close ) {
					throw new PdfException( "Malformed hex string in object {$num}" );
				}
				if ( isset( $this->signatures[$num] ) && str_ends_with( $out, '/Contents ' ) ) {
					$out .= substr( $object, $at, $close + 1 - $at );
					$i = $close + 1;
					continue;
				}
				$hex = preg_replace( '/[^0-9A-Fa-f]/', '', substr( $object, $at + 1, $close - $at - 1 ) ) ?? '';
				$bytes = (string) hex2bin( strlen( $hex ) % 2 ? $hex . '0' : $hex );
				$i = $close + 1;
			} else {
				[$bytes, $i] = self::literal( $object, $at );
			}
			$out .= '<' . strtoupper( bin2hex( $enc->encrypt( $bytes, $num ) ) ) . '>';
		}
		return $out;
	}

	/**
	 * Decode the literal string starting at $start ('(').
	 *
	 * @return array{string,int} bytes and the offset after the closing ')'
	 */
	private static function literal( string $s, int $start ) : array {
		$bytes = '';
		$depth = 0;
		$len = strlen( $s );
		for ( $i = $start + 1; $i < $len; $i++ ) {
			$c = $s[$i];
			if ( '\\' === $c ) {
				$n = $s[++$i] ?? '';
				if ( isset( self::ESCAPES[$n] ) ) {
					$bytes .= self::ESCAPES[$n];
				} elseif ( $n >= '0' && $n <= '7' ) {
					$oct = $n;
					while ( strlen( $oct ) < 3 && isset( $s[$i + 1] ) && $s[$i + 1] >= '0' && $s[$i + 1] <= '7' ) {
						$oct .= $s[++$i];
					}
					$bytes .= chr( octdec( $oct ) & 0xFF );
				} elseif ( "\r" === $n ) {
					if ( "\n" === ( $s[$i + 1] ?? '' ) ) {
						$i++;
					}
				} elseif ( "\n" !== $n ) {
					$bytes .= $n;
				}
				continue;
			}
			if ( '(' === $c ) {
				$depth++;
			} elseif ( ')' === $c ) {
				if ( 0 === $depth ) {
					return [$bytes, $i + 1];
				}
				$depth--;
			}
			$bytes .= $c;
		}
		throw new PdfException( 'Unterminated string' );
	}
}
