<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Security;

use Callismart\PhpPdf\Exception\PdfException;

/**
 * A digital signer: a certificate and its private key, plus the details
 * shown in the signature (name, reason, location, contact).
 *
 *     $signer = Signer::fromPkcs12( 'company.p12', 'password' )
 *         ->reason( 'Invoice approved' )
 *         ->location( 'Lagos' );
 *     $doc->sign( $signer );
 *
 * Signatures are CMS (PKCS #7) detached signatures with SHA-256. The
 * default format is PAdES (ETSI.CAdES.detached, baseline B-B), accepted
 * by EU validators; "pkcs7" gives the older adbe.pkcs7.detached format.
 * Add a trusted time with timestamp() (PAdES B-T). Needs the openssl
 * extension.
 */
final class Signer {
	private const SHA256 = '2.16.840.1.101.3.4.2.1';
	private const ID_DATA = '1.2.840.113549.1.7.1';
	private const ID_SIGNED_DATA = '1.2.840.113549.1.7.2';
	private const CONTENT_TYPE = '1.2.840.113549.1.9.3';
	private const MESSAGE_DIGEST = '1.2.840.113549.1.9.4';
	private const SIGNING_TIME = '1.2.840.113549.1.9.5';
	private const SIGNING_CERTIFICATE_V2 = '1.2.840.113549.1.9.16.2.47';
	private const TIMESTAMP_TOKEN = '1.2.840.113549.1.9.16.2.14';
	private const RSA = '1.2.840.113549.1.1.1';
	private const ECDSA_SHA256 = '1.2.840.10045.4.3.2';

	private ?string $name = null;
	private ?string $reason = null;
	private ?string $location = null;
	private ?string $contactInfo = null;
	private string $format = 'pades';
	private ?string $tsaUrl = null;
	/** @var (\Closure(string,string): string)|null */
	private ?\Closure $transport = null;
	private ?int $certify = null;
	private ?\DateTimeImmutable $time = null;

	/** @param list<string> $chain DER certificates of the issuers */
	private function __construct(
		private readonly string $certificate,
		private readonly \OpenSSLAsymmetricKey $key,
		private readonly array $chain,
	) {
		$type = openssl_pkey_get_details( $key )['type'] ?? -1;
		if ( OPENSSL_KEYTYPE_RSA !== $type && OPENSSL_KEYTYPE_EC !== $type ) {
			throw new PdfException( 'Only RSA and EC (ECDSA) signing keys are supported' );
		}
		if ( ! openssl_x509_check_private_key( self::pem( $certificate ), $key ) ) {
			throw new PdfException( 'The private key does not belong to the certificate' );
		}
	}

	/**
	 * Load a PKCS #12 bundle (.p12 / .pfx): certificate, key and chain.
	 *
	 * @param string $file path, or the file's contents
	 */
	public static function fromPkcs12( string $file, string $password ) : self {
		self::requireOpenssl();
		$data = self::isPath( $file ) ? (string) file_get_contents( $file ) : $file;
		$certs = [];
		if ( ! openssl_pkcs12_read( $data, $certs, $password ) ) {
			throw new PdfException( 'Could not read the PKCS #12 file: wrong password, or an old cipher OpenSSL 3 no longer reads by default (re-export it with AES)' );
		}
		$key = openssl_pkey_get_private( $certs['pkey'] );
		if ( false === $key ) {
			throw new PdfException( 'The PKCS #12 file has no usable private key' );
		}
		return new self( self::der( $certs['cert'] ), $key, array_map( self::der( ... ), $certs['extracerts'] ?? [] ) );
	}

	/**
	 * Load a PEM certificate and private key.
	 *
	 * @param string $certificate path, or PEM text
	 * @param string $privateKey path, or PEM text
	 * @param list<string> $chain issuer certificates (paths or PEM), sent with the signature
	 */
	public static function fromPem( string $certificate, string $privateKey, ?string $passphrase = null, array $chain = [] ) : self {
		self::requireOpenssl();
		$read = static fn ( string $v ) : string => self::isPath( $v ) ? (string) file_get_contents( $v ) : $v;
		$key = openssl_pkey_get_private( $read( $privateKey ), $passphrase );
		if ( false === $key ) {
			throw new PdfException( 'Could not read the private key (wrong passphrase?)' );
		}
		$certs = [];
		foreach ( $chain as $c ) {
			$text = $read( $c );
			preg_match_all( '/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $text, $m );
			foreach ( $m[0] ?: [$text] as $pem ) {
				$certs[] = self::der( $pem );
			}
		}
		return new self( self::der( $read( $certificate ) ), $key, $certs );
	}

	/** The signer's name shown in viewers (default: the certificate's common name). */
	public function name( string $name ) : self {
		$this->name = $name;
		return $this;
	}

	public function reason( string $reason ) : self {
		$this->reason = $reason;
		return $this;
	}

	public function location( string $location ) : self {
		$this->location = $location;
		return $this;
	}

	public function contactInfo( string $contact ) : self {
		$this->contactInfo = $contact;
		return $this;
	}

	/** "pades" (ETSI.CAdES.detached, the default) or "pkcs7" (adbe.pkcs7.detached). */
	public function format( string $format ) : self {
		$format = strtolower( $format );
		if ( ! in_array( $format, ['pades', 'pkcs7'], true ) ) {
			throw new PdfException( "Unknown signature format '{$format}': use pades or pkcs7" );
		}
		$this->format = $format;
		return $this;
	}

	/**
	 * Add a trusted timestamp from an RFC 3161 time-stamping authority.
	 *
	 * @param \Closure(string $url, string $request): string|null $transport sends the
	 *        DER request and returns the DER response (default: an HTTP POST)
	 */
	public function timestamp( string $url, ?\Closure $transport = null ) : self {
		$this->tsaUrl = $url;
		$this->transport = $transport;
		return $this;
	}

	/**
	 * Make this a certification signature: the author's signature, which
	 * says what may change afterwards without invalidating it.
	 *
	 * @param int $permissions 1: no changes; 2: filling in forms and signing;
	 *                         3: also annotations
	 */
	public function certify( int $permissions = 2 ) : self {
		if ( $permissions < 1 || $permissions > 3 ) {
			throw new PdfException( 'Certification permissions are 1, 2 or 3' );
		}
		$this->certify = $permissions;
		return $this;
	}

	/** @internal the signing time used for the signature dictionary */
	public function setTime( \DateTimeImmutable $time ) : void {
		$this->time = $time;
	}

	public function time() : \DateTimeImmutable {
		return $this->time ??= new \DateTimeImmutable( '@' . time() );
	}

	public function certification() : ?int {
		return $this->certify;
	}

	public function subFilter() : string {
		return 'pades' === $this->format ? 'ETSI.CAdES.detached' : 'adbe.pkcs7.detached';
	}

	public function signerName() : string {
		return $this->name ?? $this->commonName();
	}

	/** @return array{name:?string,reason:?string,location:?string,contactInfo:?string} */
	public function details() : array {
		return ['name' => $this->name ?? $this->commonName(), 'reason' => $this->reason, 'location' => $this->location, 'contactInfo' => $this->contactInfo];
	}

	/** Bytes to reserve for the signature in the file. */
	public function estimatedSize() : int {
		$size = strlen( $this->certificate ) + array_sum( array_map( 'strlen', $this->chain ) ) + 2048;
		if ( null !== $this->tsaUrl ) {
			$size += 12288;
		}
		return $size;
	}

	/** The certificate's subject common name. */
	public function commonName() : string {
		$info = openssl_x509_parse( self::pem( $this->certificate ) );
		$cn = $info['subject']['CN'] ?? ( $info['subject']['O'] ?? 'Unknown signer' );
		return is_array( $cn ) ? (string) reset( $cn ) : (string) $cn;
	}

	/**
	 * Sign: a DER CMS SignedData of $data (detached).
	 */
	public function sign( string $data ) : string {
		[$issuer, $serial] = $this->issuerAndSerial();
		$attributes = [
			self::attribute( self::CONTENT_TYPE, Der::oid( self::ID_DATA ) ),
			self::attribute( self::MESSAGE_DIGEST, Der::octets( hash( 'sha256', $data, true ) ) ),
		];
		if ( 'pades' === $this->format ) {
			// ESS signing-certificate-v2: binds the certificate to the signature
			$attributes[] = self::attribute( self::SIGNING_CERTIFICATE_V2, Der::sequence( Der::sequence( Der::sequence(
				Der::octets( hash( 'sha256', $this->certificate, true ) )
			) ) ) );
		} else {
			$attributes[] = self::attribute( self::SIGNING_TIME, Der::tlv( 0x17, $this->time()->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'ymdHis' ) . 'Z' ) );
		}
		$signedAttrs = Der::set( ...$attributes );

		$signature = '';
		if ( ! openssl_sign( $signedAttrs, $signature, $this->key, OPENSSL_ALGO_SHA256 ) ) {
			throw new PdfException( 'Signing failed: ' . ( openssl_error_string() ?: 'unknown OpenSSL error' ) );
		}
		$rsa = OPENSSL_KEYTYPE_RSA === ( openssl_pkey_get_details( $this->key )['type'] ?? -1 );

		$unsigned = '';
		if ( null !== $this->tsaUrl ) {
			$unsigned = Der::context( 1, self::attribute( self::TIMESTAMP_TOKEN, $this->timestampToken( $signature ) ) );
		}

		$signerInfo = Der::sequence(
			Der::integer( 1 ),
			Der::sequence( $issuer, $serial ),
			Der::algorithm( self::SHA256 ),
			// [0] IMPLICIT: the same attributes, tagged in place of the SET
			Der::context( 0, substr( $signedAttrs, self::headerLength( $signedAttrs ) ) ),
			$rsa ? Der::algorithm( self::RSA, true ) : Der::algorithm( self::ECDSA_SHA256 ),
			Der::octets( $signature ),
			$unsigned,
		);
		$signedData = Der::sequence(
			Der::integer( 1 ),
			Der::set( Der::algorithm( self::SHA256 ) ),
			Der::sequence( Der::oid( self::ID_DATA ) ),
			Der::context( 0, implode( '', [$this->certificate, ...$this->chain] ) ),
			Der::set( $signerInfo ),
		);
		return Der::sequence( Der::oid( self::ID_SIGNED_DATA ), Der::context( 0, $signedData ) );
	}

	/** Length of an element's tag and length bytes. */
	private static function headerLength( string $der ) : int {
		return Der::read( $der, 0 )['start'];
	}

	private static function attribute( string $oid, string $value ) : string {
		return Der::sequence( Der::oid( $oid ), Der::set( $value ) );
	}

	/** @return array{string,string} the issuer Name and serial number INTEGER, as encoded in the certificate */
	private function issuerAndSerial() : array {
		$der = $this->certificate;
		$cert = Der::read( $der, 0 );
		$tbs = Der::children( $der, $cert )[0];
		$fields = Der::children( $der, $tbs );
		if ( 0xA0 === $fields[0]['tag'] ) {
			array_shift( $fields ); // version
		}
		return [Der::raw( $der, $fields[2] ), Der::raw( $der, $fields[0] )];
	}

	/** Ask the time-stamping authority for a token over the signature value. */
	private function timestampToken( string $signature ) : string {
		$request = Der::sequence(
			Der::integer( 1 ),
			Der::sequence( Der::algorithm( self::SHA256, true ), Der::octets( hash( 'sha256', $signature, true ) ) ),
			Der::integer( random_int( 1, PHP_INT_MAX ) ),
			Der::boolean( true ),
		);
		$transport = $this->transport ?? self::httpPost( ... );
		$response = $transport( (string) $this->tsaUrl, $request );
		try {
			$resp = Der::read( $response, 0 );
			$parts = Der::children( $response, $resp );
			$status = Der::children( $response, $parts[0] )[0];
			$code = (int) hexdec( bin2hex( substr( $response, $status['start'], $status['length'] ) ) );
		} catch ( PdfException ) {
			throw new PdfException( 'The time-stamping authority sent an invalid response' );
		}
		if ( $code > 1 || ! isset( $parts[1] ) ) {
			throw new PdfException( "The time-stamping authority refused the request (status {$code})" );
		}
		return Der::raw( $response, $parts[1] );
	}

	private static function httpPost( string $url, string $request ) : string {
		$context = stream_context_create( ['http' => [
			'method' => 'POST',
			'header' => "Content-Type: application/timestamp-query\r\nAccept: application/timestamp-reply\r\n",
			'content' => $request,
			'timeout' => 15,
			'ignore_errors' => true,
		]] );
		$response = @file_get_contents( $url, false, $context );
		if ( false === $response || '' === $response ) {
			throw new PdfException( "Could not reach the time-stamping authority at {$url}" );
		}
		return $response;
	}

	private static function der( string $pem ) : string {
		if ( ! str_contains( $pem, '-----BEGIN' ) ) {
			return $pem; // already DER
		}
		$x509 = openssl_x509_read( $pem );
		if ( false === $x509 || ! openssl_x509_export( $x509, $out ) ) {
			throw new PdfException( 'Could not read the certificate' );
		}
		return (string) base64_decode( preg_replace( '/-----[^-]+-----|\s+/', '', $out ) ?? '', true );
	}

	private static function pem( string $der ) : string {
		return "-----BEGIN CERTIFICATE-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END CERTIFICATE-----\n";
	}

	private static function isPath( string $v ) : bool {
		return ! str_contains( $v, '-----BEGIN' ) && strlen( $v ) < 4096 && ! str_contains( $v, "\0" ) && is_file( $v );
	}

	private static function requireOpenssl() : void {
		if ( ! extension_loaded( 'openssl' ) ) {
			throw new PdfException( 'Digital signatures need the openssl extension' );
		}
	}
}
