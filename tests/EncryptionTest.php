<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Security\Encryption;

final class EncryptionTest extends TestCase {
	private const PAD = "\x28\xBF\x4E\x5E\x4E\x75\x8A\x41\x64\x00\x4E\x56\xFF\xFA\x01\x08\x2E\x2E\x00\xB6\xD0\x68\x3E\x80\x2F\x0C\xA9\xFE\x64\x53\x69\x7A";

	private static function document() : Document {
		$doc = Document::create();
		$doc->metadata()->setTitle( 'Secret (report) ü' );
		$doc->addPage()->font( 'helvetica', 12 )->text( 10, 10, 'Confidential text' )->link( 10, 20, 30, 5, 'https://example.com/(x)' );
		return $doc;
	}

	public function testAes256Structure() : void {
		$pdf = self::document()->encrypt( 'user', 'owner', ['print'] )->output();
		$this->assertValidPdf( $pdf );
		$enc = self::encryptDict( $pdf );
		$this->assertSame( ['5', '6', '256', 'AESV3'], [$enc['V'], $enc['R'], $enc['Length'], $enc['CFM']] );
		$this->assertStringContainsString( '/ExtensionLevel 8', $pdf );
		$this->assertMatchesRegularExpression( '#/Encrypt \d+ 0 R#', $pdf );
		// nothing readable leaks
		$this->assertStringNotContainsString( 'Secret', $pdf );
		$this->assertStringNotContainsString( 'example.com', $pdf );
		$this->assertStringNotContainsString( 'Confidential', $this->streams( $pdf ) );
	}

	public function testAes256DecryptsWithUserAndOwnerPasswords() : void {
		$pdf = self::document()->encrypt( 'user', 'owner', ['print', 'copy'] )->output();
		$enc = self::encryptDict( $pdf );
		$u = $enc['U'];
		$o = $enc['O'];
		// password validation (ISO 32000-2, algorithms 11 and 12)
		$this->assertSame( substr( $u, 0, 32 ), Encryption::hash6( 'user', substr( $u, 32, 8 ), '' ) );
		$this->assertSame( substr( $o, 0, 32 ), Encryption::hash6( 'owner', substr( $o, 32, 8 ), $u ) );
		$this->assertNotSame( substr( $u, 0, 32 ), Encryption::hash6( 'wrong', substr( $u, 32, 8 ), '' ) );

		// both routes give the same file key
		$zero = str_repeat( "\0", 16 );
		$userKey = openssl_decrypt( $enc['UE'], 'aes-256-cbc', Encryption::hash6( 'user', substr( $u, 40, 8 ), '' ), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $zero );
		$ownerKey = openssl_decrypt( $enc['OE'], 'aes-256-cbc', Encryption::hash6( 'owner', substr( $o, 40, 8 ), $u ), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $zero );
		$this->assertSame( $userKey, $ownerKey );

		// Perms carries P and the "adb" marker
		$perms = openssl_decrypt( $enc['Perms'], 'aes-256-ecb', $userKey, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING );
		$this->assertSame( 'Tadb', substr( $perms, 8, 4 ) );
		$this->assertSame( (int) $enc['P'], unpack( 'l', substr( $perms, 0, 4 ) )[1] );

		$decrypt = static fn ( string $data ) : string => (string) openssl_decrypt( substr( $data, 16 ), 'aes-256-cbc', $userKey, OPENSSL_RAW_DATA, substr( $data, 0, 16 ) );
		$this->assertDecrypts( $pdf, $decrypt );
	}

	public function testAes128DecryptsWithUserPassword() : void {
		$pdf = self::document()->encrypt( Encryption::aes128( 'user' )->ownerPassword( 'owner' )->deny( 'modify' ) )->output();
		$enc = self::encryptDict( $pdf );
		$this->assertSame( ['4', '4', '128', 'AESV2'], [$enc['V'], $enc['R'], $enc['Length'], $enc['CFM']] );
		preg_match( '#/ID \[<([0-9A-F]+)>#', $pdf, $m );
		$id = hex2bin( $m[1] );

		// file key (algorithm 2) and user check (algorithm 5)
		$h = md5( substr( 'user' . self::PAD, 0, 32 ) . $enc['O'] . pack( 'V', (int) $enc['P'] & 0xFFFFFFFF ) . $id, true );
		for ( $i = 0; $i < 50; $i++ ) {
			$h = md5( $h, true );
		}
		$key = $h;
		$check = self::rc4( $key, md5( self::PAD . $id, true ) );
		for ( $i = 1; $i <= 19; $i++ ) {
			$check = self::rc4( $key ^ str_repeat( chr( $i ), 16 ), $check );
		}
		$this->assertSame( substr( $enc['U'], 0, 16 ), $check );
		$wrong = md5( substr( 'wrong' . self::PAD, 0, 32 ) . $enc['O'] . pack( 'V', (int) $enc['P'] & 0xFFFFFFFF ) . $id, true );
		$this->assertNotSame( $key, $wrong );

		$this->assertDecrypts( $pdf, static function ( string $data, int $num ) use ( $key ) : string {
			$objectKey = substr( md5( $key . substr( pack( 'V', $num ), 0, 3 ) . "\0\0sAlT", true ), 0, 16 );
			return (string) openssl_decrypt( substr( $data, 16 ), 'aes-128-cbc', $objectKey, OPENSSL_RAW_DATA, substr( $data, 0, 16 ) );
		} );
	}

	public function testPermissionBits() : void {
		$this->assertSame( -4, Encryption::aes256()->pValue() );                       // everything allowed
		$this->assertSame( -3904 | 4 | 2048 | 512, Encryption::aes256()->allow( 'print' )->pValue() );
		$this->assertSame( -3904 | 4 | 512, Encryption::aes256()->allow( 'print-low' )->pValue() );
		$p = Encryption::aes256()->deny( 'print', 'copy' )->pValue();
		$this->assertSame( 0, $p & ( 4 | 16 | 2048 ) );
		$this->assertSame( 8, $p & 8 );
		$this->expectException( PdfException::class );
		Encryption::aes256()->allow( 'teleport' );
	}

	public function testUnencryptedMetadataOption() : void {
		$doc = self::document()->encrypt( Encryption::aes256( 'x' )->encryptMetadata( false ) );
		$pdf = $doc->output();
		$this->assertStringContainsString( '<x:xmpmeta', $pdf );
		$this->assertStringContainsString( '/EncryptMetadata false', $pdf );
		$this->assertStringNotContainsString( 'Confidential', $this->streams( $pdf ) );
	}

	public function testEveryRenderUsesFreshKeys() : void {
		$doc = self::document()->encrypt( 'a' );
		$this->assertNotSame( self::encryptDict( $doc->output() )['UE'], self::encryptDict( $doc->output() )['UE'] );
	}

	/** Cross-check with pypdf when it is installed (pip install pypdf cryptography). */
	public function testPypdfOpensEncryptedFiles() : void {
		$python = trim( (string) shell_exec( 'command -v python3 2>/dev/null' ) );
		if ( '' === $python || '' !== trim( (string) shell_exec( $python . ' -c "import pypdf, cryptography" 2>&1' ) ) ) {
			$this->markTestSkipped( 'pypdf is not installed' );
		}
		$script = 'import sys, pypdf; r = pypdf.PdfReader(sys.argv[1]); print(r.decrypt(sys.argv[2]).value, r.metadata.title, r.pages[0].extract_text().strip())';
		foreach ( ['aes256' => Encryption::aes256( 'pw' ), 'aes128' => Encryption::aes128( 'pw' )] as $name => $enc ) {
			$file = tempnam( sys_get_temp_dir(), 'enc' );
			file_put_contents( $file, self::document()->encrypt( $enc->ownerPassword( 'own' ) )->output() );
			foreach ( ['pw' => 1, 'own' => 2] as $password => $kind ) {
				$out = trim( (string) shell_exec( $python . ' -c ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $file ) . ' ' . $password . ' 2>&1' ) );
				$this->assertSame( "{$kind} Secret (report) ü Confidential text", $out, "{$name} with '{$password}'" );
			}
			unlink( $file );
		}
	}

	/**
	 * Decrypt the Info title and the page content stream with $decrypt
	 * and compare them with the plain document.
	 *
	 * @param \Closure(string,int):string $decrypt
	 */
	private function assertDecrypts( string $pdf, \Closure $decrypt ) : void {
		preg_match( '#/Info (\d+) 0 R#', $pdf, $m );
		preg_match( '#\n' . $m[1] . ' 0 obj\n.*?/Title <([0-9A-F]+)>#s', $pdf, $t );
		$this->assertSame( "\xFE\xFF" . mb_convert_encoding( 'Secret (report) ü', 'UTF-16BE', 'UTF-8' ), $decrypt( hex2bin( $t[1] ), (int) $m[1] ) );

		// the first stream is the page content, compressed only when that is smaller
		preg_match( '#\n(\d+) 0 obj\n<<(/Filter /FlateDecode)?/Length (\d+)>>\nstream\n#', $pdf, $s, PREG_OFFSET_CAPTURE );
		$data = substr( $pdf, $s[0][1] + strlen( $s[0][0] ), (int) $s[3][0] );
		$content = $decrypt( $data, (int) $s[1][0] );
		if ( '' !== $s[2][0] ) {
			$content = gzuncompress( $content );
		}
		$this->assertStringContainsString( '(Confidential text) Tj', (string) $content );

		preg_match( '#/URI <([0-9A-F]+)>#', $pdf, $u );
		$this->assertNotEmpty( $u );
	}

	/** Reference RC4 (OpenSSL 3 ships it only in the legacy provider). */
	private static function rc4( string $key, string $data ) : string {
		$s = range( 0, 255 );
		for ( $i = 0, $j = 0; $i < 256; $i++ ) {
			$j = ( $j + $s[$i] + ord( $key[$i % strlen( $key )] ) ) % 256;
			[$s[$i], $s[$j]] = [$s[$j], $s[$i]];
		}
		$out = '';
		for ( $k = 0, $i = 0, $j = 0; $k < strlen( $data ); $k++ ) {
			$i = ( $i + 1 ) % 256;
			$j = ( $j + $s[$i] ) % 256;
			[$s[$i], $s[$j]] = [$s[$j], $s[$i]];
			$out .= chr( ord( $data[$k] ) ^ $s[( $s[$i] + $s[$j] ) % 256] );
		}
		return $out;
	}

	/** @return array<string,string> raw values of the Encrypt dictionary */
	private static function encryptDict( string $pdf ) : array {
		preg_match( '#/Encrypt (\d+) 0 R#', $pdf, $m );
		preg_match( '#\n' . $m[1] . ' 0 obj\n(.*?)\nendobj#s', $pdf, $o );
		$dict = $o[1];
		$out = [];
		foreach ( ['V', 'R', 'Length', 'P'] as $k ) {
			preg_match( '#/' . $k . ' (-?\d+)#', $dict, $v );
			$out[$k] = $v[1];
		}
		preg_match( '#/CFM /(\w+)#', $dict, $v );
		$out['CFM'] = $v[1];
		foreach ( ['O', 'U', 'OE', 'UE', 'Perms'] as $k ) {
			if ( preg_match( '#/' . $k . ' <([0-9A-F]+)>#', $dict, $v ) ) {
				$out[$k] = (string) hex2bin( $v[1] );
			}
		}
		return $out;
	}
}
