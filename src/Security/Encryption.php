<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Security;

use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Writer\PdfName;
use Callismart\PhpPdf\Writer\PdfString;

/**
 * Password protection and permissions (PDF standard security handler).
 *
 *     $doc->encrypt( Encryption::aes256( 'open-me' )->ownerPassword( 'admin' )->allow( 'print' ) );
 *
 * - AES-256 (revision 6, the default): Acrobat X+, Chrome, Firefox,
 *   macOS Preview, poppler and other current readers.
 * - AES-128 (revision 4): also opens in older readers.
 *
 * The user password is needed to open the document (leave it empty to let
 * anyone open it). The owner password grants full access regardless of
 * permissions; when none is set a random one is used, so the permissions
 * cannot be lifted.
 *
 * Needs the openssl extension.
 */
final class Encryption {
	/** Permission names and their P-entry bits. */
	public const PERMISSIONS = [
		'print' => 4 | 2048,         // print at full quality
		'print-low' => 4,            // degraded (low resolution) printing only
		'modify' => 8,               // change the document
		'copy' => 16,                // copy or extract text and graphics
		'annotate' => 32,            // add comments, fill in forms
		'fill-forms' => 256,         // fill in existing form fields
		'accessibility' => 512,      // extract text for screen readers
		'assemble' => 1024,          // insert, rotate or delete pages, create bookmarks
	];

	private const PAD = "\x28\xBF\x4E\x5E\x4E\x75\x8A\x41\x64\x00\x4E\x56\xFF\xFA\x01\x08\x2E\x2E\x00\xB6\xD0\x68\x3E\x80\x2F\x0C\xA9\xFE\x64\x53\x69\x7A";

	private ?string $ownerPassword = null;
	private int $permissions;
	private bool $encryptMetadata = true;

	/** File encryption key, set by dictionary(). */
	private ?string $key = null;

	private function __construct( private readonly int $revision, private readonly string $userPassword ) {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			throw new PdfException( 'Encryption needs the openssl extension' );
		}
		$this->permissions = array_reduce( self::PERMISSIONS, static fn ( int $carry, int $bits ) : int => $carry | $bits, 0 );
	}

	/** AES-256 encryption (PDF 2.0 / Acrobat X and later). */
	public static function aes256( string $userPassword = '' ) : self {
		return new self( 6, $userPassword );
	}

	/** AES-128 encryption (PDF 1.6), for older readers. Passwords should be Latin-1. */
	public static function aes128( string $userPassword = '' ) : self {
		return new self( 4, $userPassword );
	}

	/** Password that grants full access whatever the permissions. */
	public function ownerPassword( string $password ) : self {
		$this->ownerPassword = $password;
		return $this;
	}

	/**
	 * Allow only these actions (see PERMISSIONS for the names); everything
	 * else is denied. Without a call, everything is allowed. Text
	 * extraction for accessibility stays allowed (PDF 2.0 requires readers
	 * to permit it) unless you deny() it explicitly.
	 */
	public function allow( string ...$permissions ) : self {
		$this->permissions = self::PERMISSIONS['accessibility'];
		foreach ( $permissions as $p ) {
			$this->permissions |= self::bits( $p );
		}
		return $this;
	}

	/** Deny these actions and allow the rest. */
	public function deny( string ...$permissions ) : self {
		foreach ( $permissions as $p ) {
			$bits = self::bits( $p );
			// denying "print" also denies low-quality printing
			$this->permissions &= ~( 'print' === strtolower( $p ) ? self::PERMISSIONS['print'] : $bits );
		}
		return $this;
	}

	/**
	 * Whether the XMP metadata stream is encrypted too (default true). Turn
	 * it off to let search engines and file managers read the metadata.
	 */
	public function encryptMetadata( bool $on = true ) : self {
		$this->encryptMetadata = $on;
		return $this;
	}

	public function metadataEncrypted() : bool {
		return $this->encryptMetadata;
	}

	public function revision() : int {
		return $this->revision;
	}

	/** The signed P value written to the file. */
	public function pValue() : int {
		$p = 0xFFFFF0C0 | $this->permissions;
		return $p > 0x7FFFFFFF ? $p - 0x100000000 : $p;
	}

	/**
	 * Generate the keys and return the Encrypt dictionary.
	 *
	 * @param string $fileId first element of the trailer ID
	 * @return array<string,mixed>
	 */
	public function dictionary( string $fileId ) : array {
		$owner = $this->ownerPassword ?? bin2hex( random_bytes( 16 ) );
		return 6 === $this->revision ? $this->revision6( $owner ) : $this->revision4( $owner, $fileId );
	}

	/** Encrypt a string or stream belonging to object $num. */
	public function encrypt( string $data, int $num, int $gen = 0 ) : string {
		if ( null === $this->key ) {
			throw new PdfException( 'Encryption keys have not been generated' );
		}
		$iv = random_bytes( 16 );
		if ( 6 === $this->revision ) {
			return $iv . openssl_encrypt( $data, 'aes-256-cbc', $this->key, OPENSSL_RAW_DATA, $iv );
		}
		$objectKey = substr( md5( $this->key . substr( pack( 'V', $num ), 0, 3 ) . substr( pack( 'V', $gen ), 0, 2 ) . 'sAlT', true ), 0, 16 );
		return $iv . openssl_encrypt( $data, 'aes-128-cbc', $objectKey, OPENSSL_RAW_DATA, $iv );
	}

	// ------------------------------------------------------------------
	// Revision 6 (AES-256)
	// ------------------------------------------------------------------

	/** @return array<string,mixed> */
	private function revision6( string $owner ) : array {
		$user = self::password6( $this->userPassword );
		$owner = self::password6( $owner );
		$this->key = random_bytes( 32 );

		$salts = random_bytes( 32 );
		[$uValidation, $uKey, $oValidation, $oKey] = str_split( $salts, 8 );
		$u = self::hash6( $user, $uValidation, '' ) . $uValidation . $uKey;
		$ue = self::aesNoPad( 'aes-256-cbc', $this->key, self::hash6( $user, $uKey, '' ) );
		$o = self::hash6( $owner, $oValidation, $u ) . $oValidation . $oKey;
		$oe = self::aesNoPad( 'aes-256-cbc', $this->key, self::hash6( $owner, $oKey, $u ) );
		$perms = pack( 'V', $this->pValue() & 0xFFFFFFFF ) . "\xFF\xFF\xFF\xFF" . ( $this->encryptMetadata ? 'T' : 'F' ) . 'adb' . random_bytes( 4 );
		$perms = self::aesNoPad( 'aes-256-ecb', $perms, $this->key );

		return [
			'Filter' => new PdfName( 'Standard' ),
			'V' => 5,
			'R' => 6,
			'Length' => 256,
			'CF' => ['StdCF' => ['AuthEvent' => new PdfName( 'DocOpen' ), 'CFM' => new PdfName( 'AESV3' ), 'Length' => 32]],
			'StmF' => new PdfName( 'StdCF' ),
			'StrF' => new PdfName( 'StdCF' ),
			'O' => PdfString::binary( $o ),
			'U' => PdfString::binary( $u ),
			'OE' => PdfString::binary( $oe ),
			'UE' => PdfString::binary( $ue ),
			'Perms' => PdfString::binary( $perms ),
			'P' => $this->pValue(),
			'EncryptMetadata' => $this->encryptMetadata,
		];
	}

	/** UTF-8 password, at most 127 bytes. */
	private static function password6( string $password ) : string {
		if ( class_exists( \Normalizer::class ) ) {
			$password = \Normalizer::normalize( $password, \Normalizer::FORM_KC ) ?: $password;
		}
		return substr( $password, 0, 127 );
	}

	/** Hash algorithm 2.B (ISO 32000-2, 7.6.4.3.4). */
	public static function hash6( string $password, string $salt, string $udata ) : string {
		$k = hash( 'sha256', $password . $salt . $udata, true );
		$i = 0;
		do {
			$k1 = str_repeat( $password . $k . $udata, 64 );
			$e = (string) openssl_encrypt( $k1, 'aes-128-cbc', substr( $k, 0, 16 ), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, substr( $k, 16, 16 ) );
			$mod = array_sum( unpack( 'C16', $e ) ) % 3;
			$k = hash( ['sha256', 'sha384', 'sha512'][$mod], $e, true );
			$i++;
		} while ( $i < 64 || ord( $e[strlen( $e ) - 1] ) > $i - 32 );
		return substr( $k, 0, 32 );
	}

	private static function aesNoPad( string $cipher, string $data, string $key ) : string {
		$iv = str_contains( $cipher, 'cbc' ) ? str_repeat( "\0", 16 ) : '';
		return (string) openssl_encrypt( $data, $cipher, $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv );
	}

	// ------------------------------------------------------------------
	// Revision 4 (AES-128)
	// ------------------------------------------------------------------

	/** @return array<string,mixed> */
	private function revision4( string $owner, string $fileId ) : array {
		$user = self::pad( self::latin1( $this->userPassword ) );
		$owner = self::pad( self::latin1( $owner ) );

		// owner entry (algorithm 3)
		$h = md5( $owner, true );
		for ( $i = 0; $i < 50; $i++ ) {
			$h = md5( $h, true );
		}
		$o = self::rc4( $h, $user );
		for ( $i = 1; $i <= 19; $i++ ) {
			$o = self::rc4( $h ^ str_repeat( chr( $i ), 16 ), $o );
		}

		// file key (algorithm 2)
		$h = md5( $user . $o . pack( 'V', $this->pValue() & 0xFFFFFFFF ) . $fileId . ( $this->encryptMetadata ? '' : "\xFF\xFF\xFF\xFF" ), true );
		for ( $i = 0; $i < 50; $i++ ) {
			$h = md5( $h, true );
		}
		$this->key = $h;

		// user entry (algorithm 5)
		$u = self::rc4( $this->key, md5( self::PAD . $fileId, true ) );
		for ( $i = 1; $i <= 19; $i++ ) {
			$u = self::rc4( $this->key ^ str_repeat( chr( $i ), 16 ), $u );
		}
		$u .= str_repeat( "\0", 16 );

		return [
			'Filter' => new PdfName( 'Standard' ),
			'V' => 4,
			'R' => 4,
			'Length' => 128,
			'CF' => ['StdCF' => ['AuthEvent' => new PdfName( 'DocOpen' ), 'CFM' => new PdfName( 'AESV2' ), 'Length' => 16]],
			'StmF' => new PdfName( 'StdCF' ),
			'StrF' => new PdfName( 'StdCF' ),
			'O' => PdfString::binary( $o ),
			'U' => PdfString::binary( $u ),
			'P' => $this->pValue(),
			'EncryptMetadata' => $this->encryptMetadata,
		];
	}

	private static function pad( string $password ) : string {
		return substr( $password . self::PAD, 0, 32 );
	}

	private static function latin1( string $utf8 ) : string {
		return mb_convert_encoding( $utf8, 'ISO-8859-1', 'UTF-8' );
	}

	/** RC4, used only inside the revision 4 key algorithms. */
	private static function rc4( string $key, string $data ) : string {
		$s = range( 0, 255 );
		$len = strlen( $key );
		for ( $i = 0, $j = 0; $i < 256; $i++ ) {
			$j = ( $j + $s[$i] + ord( $key[$i % $len] ) ) & 255;
			[$s[$i], $s[$j]] = [$s[$j], $s[$i]];
		}
		$out = '';
		$n = strlen( $data );
		for ( $k = 0, $i = 0, $j = 0; $k < $n; $k++ ) {
			$i = ( $i + 1 ) & 255;
			$j = ( $j + $s[$i] ) & 255;
			[$s[$i], $s[$j]] = [$s[$j], $s[$i]];
			$out .= chr( ord( $data[$k] ) ^ $s[( $s[$i] + $s[$j] ) & 255] );
		}
		return $out;
	}

	private static function bits( string $permission ) : int {
		$key = strtolower( trim( $permission ) );
		if ( ! isset( self::PERMISSIONS[$key] ) ) {
			throw new PdfException( "Unknown permission '{$permission}'. Use: " . implode( ', ', array_keys( self::PERMISSIONS ) ) );
		}
		return self::PERMISSIONS[$key];
	}
}
