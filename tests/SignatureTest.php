<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Security\Der;
use Callismart\PhpPdf\Security\Signer;

final class SignatureTest extends TestCase {
	/** @var array<string,array{string,string}> */
	private static array $keys = [];

	protected function setUp() : void {
		if ( ! extension_loaded( 'openssl' ) ) {
			$this->markTestSkipped( 'openssl extension not available' );
		}
	}

	/** A self-signed certificate and its key (PEM), made once per key type. */
	private static function certificate( string $type = 'rsa' ) : array {
		return self::$keys[$type] ??= ( static function () use ( $type ) : array {
			$key = 'rsa' === $type
				? openssl_pkey_new( ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048] )
				: openssl_pkey_new( ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'] );
			$csr = openssl_csr_new( ['commonName' => 'Test Signer ' . strtoupper( $type ), 'organizationName' => 'PHP-PDF Tests'], $key, ['digest_alg' => 'sha256'] );
			$cert = openssl_csr_sign( $csr, null, $key, 30, ['digest_alg' => 'sha256'] );
			openssl_x509_export( $cert, $certPem );
			openssl_pkey_export( $key, $keyPem );
			return [$certPem, $keyPem];
		} )();
	}

	private function signer( string $type = 'rsa' ) : Signer {
		[$cert, $key] = self::certificate( $type );
		return Signer::fromPem( $cert, $key );
	}

	private function document() : Document {
		$doc = Document::create()->setCompression( false );
		$doc->addPage()->text( 20, 20, 'Signed document' );
		return $doc;
	}

	/**
	 * Check a signed file the way a validator does: the byte ranges cover
	 * everything but the signature, the digest matches, and the signature
	 * over the signed attributes verifies with the certificate.
	 *
	 * @return array{cms:string,attributes:string} the CMS and its signed attributes
	 */
	private function assertSignatureValid( string $pdf, string $certPem ) : array {
		$this->assertMatchesRegularExpression( '/\/ByteRange \[0 (\d+) (\d+) (\d+) *\]/', $pdf );
		preg_match( '/\/ByteRange \[0 (\d+) (\d+) (\d+) *\]/', $pdf, $m );
		[, $a, $b, $c] = array_map( 'intval', $m );
		$this->assertSame( strlen( $pdf ), $b + $c, 'the ranges reach the end of the file' );
		$this->assertSame( '<', $pdf[$a] );
		$this->assertSame( '>', $pdf[$b - 1] );
		$data = substr( $pdf, 0, $a ) . substr( $pdf, $b, $c );
		$der = (string) hex2bin( substr( $pdf, $a + 1, $b - $a - 2 ) );
		$cms = substr( $der, 0, Der::read( $der, 0 )['end'] );

		// ContentInfo > [0] > SignedData > signerInfos > SignerInfo
		$info = Der::read( $cms, 0 );
		$signedData = Der::children( $cms, Der::children( $cms, $info )[1] )[0];
		$parts = Der::children( $cms, $signedData );
		$signerInfo = Der::children( $cms, end( $parts ) )[0];
		$fields = Der::children( $cms, $signerInfo );
		$attrs = $fields[3];
		$this->assertSame( 0xA0, $attrs['tag'] );
		$signedAttrs = "\x31" . substr( Der::raw( $cms, $attrs ), 1 ); // signed as a SET
		$signature = substr( $cms, $fields[5]['start'], $fields[5]['length'] );

		$this->assertStringContainsString( Der::octets( hash( 'sha256', $data, true ) ), $signedAttrs, 'message digest' );
		$this->assertSame( 1, openssl_verify( $signedAttrs, $signature, $certPem, OPENSSL_ALGO_SHA256 ), 'signature verifies' );

		if ( '' !== trim( (string) shell_exec( 'command -v openssl 2>/dev/null' ) ) ) {
			$dir = sys_get_temp_dir() . '/phppdf-sig-' . bin2hex( random_bytes( 4 ) );
			mkdir( $dir );
			file_put_contents( "{$dir}/sig.der", $cms );
			file_put_contents( "{$dir}/data.bin", $data );
			$out = (string) shell_exec( "openssl cms -verify -binary -inform DER -in {$dir}/sig.der -content {$dir}/data.bin -noverify -out /dev/null 2>&1" );
			array_map( 'unlink', glob( "{$dir}/*" ) ?: [] );
			rmdir( $dir );
			$this->assertStringContainsString( 'Verification successful', $out );
		}
		return ['cms' => $cms, 'attributes' => $signedAttrs];
	}

	public function testPadesSignature() : void {
		[$cert] = self::certificate();
		$doc = $this->document()->sign( $this->signer()->reason( 'Approved' )->location( 'Lagos' )->contactInfo( 'sign@example.com' ) );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		$sig = $this->assertSignatureValid( $pdf, $cert );

		$this->assertStringContainsString( '/Type /Sig/Filter /Adobe.PPKLite/SubFilter /ETSI.CAdES.detached', $pdf );
		$this->assertStringContainsString( '/Name (Test Signer RSA)/Reason (Approved)/Location (Lagos)/ContactInfo (sign@example.com)', $pdf );
		$this->assertStringContainsString( '/SigFlags 3', $pdf );
		$this->assertMatchesRegularExpression( '/\/FT \/Sig\/T \(Signature1\)\/V \d+ 0 R\/Type \/Annot\/Subtype \/Widget\/Rect \[0 0 0 0\]\/F 132/', $pdf );
		// PAdES: signing-certificate-v2, and no signing-time attribute
		$this->assertStringContainsString( Der::oid( '1.2.840.113549.1.9.16.2.47' ), $sig['attributes'] );
		$this->assertStringNotContainsString( Der::oid( '1.2.840.113549.1.9.5' ), $sig['attributes'] );
	}

	public function testPkcs7CertificationWithEcKey() : void {
		[$cert] = self::certificate( 'ec' );
		$doc = $this->document()->sign( $this->signer( 'ec' )->format( 'pkcs7' )->certify( 1 ) );
		$pdf = $doc->output();
		$sig = $this->assertSignatureValid( $pdf, $cert );
		$this->assertStringContainsString( '/SubFilter /adbe.pkcs7.detached', $pdf );
		$this->assertStringContainsString( Der::oid( '1.2.840.113549.1.9.5' ), $sig['attributes'] ); // signing time
		$this->assertStringContainsString( Der::oid( '1.2.840.10045.4.3.2' ), $sig['cms'] );         // ECDSA with SHA-256
		$this->assertMatchesRegularExpression( '/\/Reference \[<<\/Type \/SigRef\/TransformMethod \/DocMDP\/TransformParams <<\/Type \/TransformParams\/P 1\/V \/1.2>>>>\]/', $pdf );
		$this->assertMatchesRegularExpression( '/\/Perms <<\/DocMDP \d+ 0 R>>/', $pdf );
	}

	public function testVisibleSignature() : void {
		[$cert] = self::certificate();
		$doc = $this->document();
		$doc->addPage()->text( 20, 20, 'Second page' );
		$doc->sign( $this->signer()->reason( 'Approved' ), 2, 20, 40, 80, 20 );
		$pdf = $doc->output();
		$this->assertSignatureValid( $pdf, $cert );
		// 80 × 20 mm at (20, 40) mm on page 2 of an A4 document
		$this->assertMatchesRegularExpression( '/\/Rect \[56\.6929 671\.811 283\.4646 728\.5039\]\/F 132/', $pdf );
		$this->assertStringContainsString( '(Digitally signed by Test Signer RSA) Tj', $pdf );
		$this->assertStringContainsString( '(Reason: Approved) Tj', $pdf );
	}

	public function testSignatureInEncryptedDocument() : void {
		[$cert] = self::certificate();
		$doc = $this->document()->encrypt( '', 'owner' )->sign( $this->signer()->reason( 'Encrypted' ) );
		$pdf = $doc->output();
		// the signature value stays readable; the reason is encrypted
		$this->assertSignatureValid( $pdf, $cert );
		$this->assertStringNotContainsString( '(Encrypted)', $pdf );
	}

	public function testSignedPdfA() : void {
		[$cert] = self::certificate();
		$doc = Document::create()->pdfA( '2b' )
			->registerFont( 'DejaVu', __DIR__ . '/fixtures/fonts/DejaVuSans-subset.ttf' )
			->setDefaultFont( 'DejaVu' );
		$doc->addPage()->text( 20, 20, 'Archived' );
		$doc->sign( $this->signer(), 1, 20, 40, 80, 20 );
		$pdf = $doc->output();
		$this->assertSignatureValid( $pdf, $cert );
		$this->assertStringNotContainsString( '/Type1', $pdf );
	}

	public function testTimestamp() : void {
		[$cert] = self::certificate();
		$token = Der::sequence( Der::oid( '1.2.840.113549.1.7.2' ), Der::context( 0, Der::sequence( Der::integer( 3 ) ) ) );
		$requests = [];
		$transport = static function ( string $url, string $request ) use ( &$requests, $token ) : string {
			$requests[] = [$url, $request];
			return Der::sequence( Der::sequence( Der::integer( 0 ) ), $token );
		};
		$pdf = $this->document()->sign( $this->signer()->timestamp( 'https://tsa.example', $transport ) )->output();
		$sig = $this->assertSignatureValid( $pdf, $cert );
		$this->assertCount( 1, $requests );
		$this->assertSame( 'https://tsa.example', $requests[0][0] );
		// the request is for the SHA-256 of the signature value
		$this->assertStringContainsString( Der::oid( '2.16.840.1.101.3.4.2.1' ), $requests[0][1] );
		// the token is an unsigned attribute of the signer
		$this->assertStringContainsString( Der::sequence( Der::oid( '1.2.840.113549.1.9.16.2.14' ), Der::set( $token ) ), $sig['cms'] );

		$refuse = static fn () : string => Der::sequence( Der::sequence( Der::integer( 2 ) ) );
		$this->expectException( PdfException::class );
		$this->expectExceptionMessage( 'refused' );
		$this->document()->sign( $this->signer()->timestamp( 'https://tsa.example', $refuse ) )->output();
	}

	public function testPkcs12() : void {
		[$cert, $key] = self::certificate();
		$p12 = '';
		openssl_pkcs12_export( $cert, $p12, $key, 'secret' );
		$signer = Signer::fromPkcs12( $p12, 'secret' );
		$this->assertSame( 'Test Signer RSA', $signer->signerName() );
		$this->assertSignatureValid( $this->document()->sign( $signer )->output(), $cert );

		$this->expectException( PdfException::class );
		Signer::fromPkcs12( $p12, 'wrong' );
	}

	public function testKeyMustMatchCertificate() : void {
		[$cert] = self::certificate();
		[, $otherKey] = self::certificate( 'ec' );
		$this->expectException( PdfException::class );
		$this->expectExceptionMessage( 'does not belong' );
		Signer::fromPem( $cert, $otherKey );
	}

	public function testDerEncoding() : void {
		$this->assertSame( "\x06\x09\x60\x86\x48\x01\x65\x03\x04\x02\x01", Der::oid( '2.16.840.1.101.3.4.2.1' ) );
		$this->assertSame( "\x02\x01\x00", Der::integer( 0 ) );
		$this->assertSame( "\x02\x02\x00\x80", Der::integer( 128 ) );
		$long = str_repeat( 'a', 300 );
		$this->assertSame( "\x04\x82\x01\x2C" . $long, Der::octets( $long ) );
		// SET OF is sorted
		$this->assertSame( "\x31\x06\x02\x01\x01\x02\x01\x02", Der::set( Der::integer( 2 ), Der::integer( 1 ) ) );
	}
}
