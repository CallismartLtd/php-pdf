<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Barcode\Barcode;
use Callismart\PhpPdf\Barcode\Ean;
use Callismart\PhpPdf\Barcode\QrCode;
use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Svg\SvgImage;

final class BarcodeTest extends TestCase {
	public function testEanCheckDigits() : void {
		$this->assertSame( 1, Ean::checkDigit( '400638133393' ) );
		$this->assertSame( '4006381333931', Barcode::ean13( '400638133393' )->text() );
		$this->assertSame( '4006381333931', Barcode::ean13( '4006381333931' )->text() );
		$this->assertSame( '96385074', Barcode::ean8( '9638507' )->text() );
		$this->assertSame( '036000291452', Barcode::upca( '03600029145' )->text() );
	}

	public function testEanRejectsWrongCheckDigit() : void {
		$this->expectException( PdfException::class );
		Barcode::ean13( '4006381333932' );
	}

	public function testEanStructure() : void {
		$m = Barcode::ean13( '590123412345' )->modules();
		$this->assertSame( 95, strlen( $m ) );
		$this->assertStringStartsWith( '101', $m );
		$this->assertStringEndsWith( '101', $m );
		$this->assertSame( '01010', substr( $m, 45, 5 ) );
		$this->assertSame( 67, strlen( Barcode::ean8( '9638507' )->modules() ) );
	}

	public function testCode128SwitchesCodeSets() : void {
		// B for letters, then C for the digit run, check value 68
		$this->assertSame( [104, 40, 41, 99, 34, 56, 78, 68], Barcode::code128( 'HI345678' )->values() );
		// all digits, even count: start in C
		$this->assertSame( 105, Barcode::code128( '123456' )->values()[0] );
		// a lone control character in B uses SHIFT (98)
		$this->assertSame( [104, 65, 98, 73, 66], array_slice( Barcode::code128( "a\tb" )->values(), 0, 5 ) );
	}

	public function testCode128PatternsAreElevenModules() : void {
		$code = Barcode::code128( 'Hello, World! 1234567890' );
		// every symbol is 11 modules, the stop pattern 13
		$this->assertSame( 11 * count( $code->values() ) + 13, strlen( $code->modules() ) );
	}

	public function testCode128RejectsNonAscii() : void {
		$this->expectException( PdfException::class );
		Barcode::code128( 'café' );
	}

	public function testCode39() : void {
		$this->assertSame( 'CODE 39', Barcode::code39( 'CODE 39', true )->text() );
		// start + 7 chars + check + stop = 10 chars of 15 modules, 9 gaps
		$this->assertSame( 10 * 15 + 9, strlen( Barcode::code39( 'CODE 39', true )->modules() ) );
		$this->expectException( PdfException::class );
		Barcode::code39( 'lower' );
	}

	public function testQrVersionAndCapacity() : void {
		$this->assertSame( 1, Barcode::qr( 'HELLO WORLD', 'Q' )->version() );
		$this->assertCount( 21, Barcode::qr( 'HELLO WORLD', 'Q' )->matrix() );
		// version 40-L limits: 7089 digits, 4296 alphanumerics, 2953 bytes
		$this->assertSame( 40, Barcode::qr( str_repeat( '7', 7089 ), 'L' )->version() );
		$this->assertSame( 40, Barcode::qr( str_repeat( 'A', 4296 ), 'L' )->version() );
		$this->assertSame( 40, Barcode::qr( str_repeat( 'a', 2953 ), 'L' )->version() );
		$this->expectException( PdfException::class );
		Barcode::qr( str_repeat( 'a', 2954 ), 'L' );
	}

	public function testQrFunctionPatterns() : void {
		$qr = Barcode::qr( 'https://example.com', 'H' );
		$m = $qr->matrix();
		$size = count( $m );
		$this->assertSame( $qr->version() * 4 + 17, $size );
		// finder pattern corners and centres
		foreach ( [[0, 0], [$size - 7, 0], [0, $size - 7]] as [$x, $y] ) {
			$this->assertTrue( $m[$y][$x] && $m[$y + 6][$x + 6] && $m[$y + 3][$x + 3] );
			$this->assertFalse( $m[$y + 1][$x + 1] );
		}
		// timing patterns alternate
		for ( $i = 8; $i < $size - 8; $i++ ) {
			$this->assertSame( 0 === $i % 2, $m[6][$i] );
			$this->assertSame( 0 === $i % 2, $m[$i][6] );
		}
		$this->assertTrue( $m[$size - 8][8] ); // dark module
		// format information read back from around the top-left finder
		$bits = 0;
		foreach ( [[8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8], [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8]] as $i => [$x, $y] ) {
			$bits |= ( $m[$y][$x] ? 1 : 0 ) << $i;
		}
		$format = ( $bits ^ 0x5412 ) >> 10;
		$this->assertSame( 2, $format >> 3 ); // level H
		$this->assertSame( $qr->mask(), $format & 7 );
	}

	public function testQrRejectsBadInput() : void {
		$this->expectException( PdfException::class );
		Barcode::qr( 'x', 'Z' );
	}

	/** Decode with zxing-cpp when it is installed (pip install zxing-cpp pillow). */
	public function testQrCodesDecode() : void {
		$python = trim( (string) shell_exec( 'command -v python3 2>/dev/null' ) );
		if ( '' === $python || '' !== trim( (string) shell_exec( $python . ' -c "import zxingcpp, PIL" 2>&1' ) ) || ! function_exists( 'imagepng' ) ) {
			$this->markTestSkipped( 'zxing-cpp for Python is not installed' );
		}
		$cases = [
			['0123456789', 'L'], ['HELLO WORLD $%*+-./:', 'M'], ['https://example.com/ünïcødé?✓', 'Q'],
			[str_repeat( 'The quick brown fox. ', 40 ), 'H'], [str_repeat( 'x', 1200 ), 'L'],
		];
		foreach ( $cases as [$data, $level] ) {
			$file = tempnam( sys_get_temp_dir(), 'qr' ) . '.png';
			$m = Barcode::qr( $data, $level )->matrix();
			$n = count( $m );
			$im = imagecreatetruecolor( ( $n + 8 ) * 3, ( $n + 8 ) * 3 );
			imagefill( $im, 0, 0, imagecolorallocate( $im, 255, 255, 255 ) );
			$black = imagecolorallocate( $im, 0, 0, 0 );
			foreach ( $m as $y => $row ) {
				foreach ( $row as $x => $dark ) {
					if ( $dark ) {
						imagefilledrectangle( $im, ( $x + 4 ) * 3, ( $y + 4 ) * 3, ( $x + 5 ) * 3 - 1, ( $y + 5 ) * 3 - 1, $black );
					}
				}
			}
			imagepng( $im, $file );
			$script = 'import sys, zxingcpp; from PIL import Image; r = zxingcpp.read_barcodes(Image.open(sys.argv[1])); sys.stdout.buffer.write(r[0].text.encode() if r else b"")';
			$decoded = shell_exec( $python . ' -c ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $file ) );
			unlink( $file );
			$this->assertSame( $data, $decoded, "QR {$level}: " . substr( $data, 0, 20 ) );
		}
	}

	public function testPageBarcodes() : void {
		$doc = Document::create();
		$doc->addPage()
			->barcode( Barcode::ean13( '400638133393' ), 10, 10, 40 )
			->barcode( Barcode::code128( 'ABC' )->color( '#ff0000' ), 10, 50, 40, 15 )
			->qrCode( 'hello', 10, 80, 30 );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		$streams = $this->streams( $pdf );
		$this->assertStringContainsString( '1 0 0 rg', $streams );
		$this->assertStringContainsString( '(4) Tj', $streams );
	}

	public function testHtmlBarcodeElement() : void {
		$html = '<p>Before <barcode type="qr" value="hi" style="width:50px;height:50px;color:#0000ff" /> after</p>'
			. '<barcode type="code128">TEXT-CONTENT</barcode>';
		$pdf = Document::fromHtml( $html )->output();
		$this->assertValidPdf( $pdf );
		$streams = $this->streams( $pdf );
		$this->assertStringContainsString( '0 0 1 rg', $streams ); // CSS colour
		$this->assertStringContainsString( '(after) Tj', $streams ); // self-closing tag did not swallow the text
		$this->assertStringContainsString( '(TEXT-CONTENT) Tj', $streams );
	}

	public function testHtmlBarcodeWithInvalidDataThrows() : void {
		$this->expectException( PdfException::class );
		Document::fromHtml( '<barcode type="ean13" value="12"></barcode>' );
	}

	public function testSvgExport() : void {
		$svg = Barcode::ean13( '400638133393' )->toSvg();
		$image = SvgImage::fromString( $svg );
		$this->assertGreaterThan( 0, $image->width );
		$this->assertStringContainsString( '<path fill="#000000"', $svg );
		$this->assertInstanceOf( QrCode::class, Barcode::create( 'QR-Code', 'x' ) );
	}
}
