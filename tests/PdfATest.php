<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Color;
use Callismart\PhpPdf\Conformance\IccProfile;
use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Exception\PdfException;

final class PdfATest extends TestCase {
	private const FONT = __DIR__ . '/fixtures/fonts/DejaVuSans-subset.ttf';

	private function document( string $level ) : Document {
		return Document::create()->pdfA( $level )
			->registerFont( 'DejaVu', self::FONT )
			->setDefaultFont( 'DejaVu' )
			->setTitle( 'Report' )
			->setAuthor( 'Ada', 'Grace' );
	}

	public function testPdfA2bStructure() : void {
		$doc = $this->document( '2b' );
		$doc->metadata()->set( 'Department', 'Finance' );
		$doc->html( '<h1>Report</h1><p>Total: <a href="https://example.com">details</a></p><pre>code</pre>' );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		$this->assertSame( 'PDF/A-2b', $doc->conformance() );

		// sRGB output intent
		$this->assertStringContainsString( '/OutputIntents [<</Type /OutputIntent/S /GTS_PDFA1', $pdf );
		$this->assertStringContainsString( '(sRGB IEC61966-2.1)', $pdf );
		// identification, one dc:creator entry, and a schema for the custom property
		$this->assertStringContainsString( '<pdfaid:part>2</pdfaid:part>', $pdf );
		$this->assertStringContainsString( '<pdfaid:conformance>B</pdfaid:conformance>', $pdf );
		$this->assertStringContainsString( '<dc:creator><rdf:Seq><rdf:li>Ada; Grace</rdf:li></rdf:Seq></dc:creator>', $pdf );
		$this->assertStringContainsString( '<pdfaSchema:namespaceURI>http://ns.adobe.com/pdfx/1.3/</pdfaSchema:namespaceURI>', $pdf );
		$this->assertStringContainsString( '<pdfaProperty:name>Department</pdfaProperty:name>', $pdf );
		// printable link annotation
		$this->assertMatchesRegularExpression( '/\/Subtype \/Link[^>]*\/F 4/', $pdf );
		// no built-in fonts: serif and monospace fell back to the embedded font
		$this->assertStringNotContainsString( '/Type1', $pdf );
		$this->assertStringContainsString( '/FontFile2', $pdf );
	}

	public function testInfoAndXmpDatesMatch() : void {
		$doc = $this->document( '2u' );
		$doc->addPage()->text( 10, 10, 'Hello' );
		$pdf = $doc->output();
		preg_match( '/\/CreationDate \(D:(\d{4})(\d\d)(\d\d)(\d\d)(\d\d)(\d\d)Z\)/', $pdf, $info );
		preg_match( '/<xmp:CreateDate>([^<]+)<\/xmp:CreateDate>/', $pdf, $xmp );
		$this->assertNotEmpty( $info );
		$this->assertSame( "{$info[1]}-{$info[2]}-{$info[3]}T{$info[4]}:{$info[5]}:{$info[6]}Z", $xmp[1] );
	}

	public function testPdfA3Attachment() : void {
		$doc = $this->document( '3b' );
		$doc->addPage()->text( 10, 10, 'Invoice' );
		$doc->attachData( '<Invoice/>', 'factur-x.xml', description: 'Invoice data', relationship: 'Data' );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		$this->assertStringContainsString( '/Type /EmbeddedFile/Subtype /text#2Fxml', $pdf );
		$this->assertStringContainsString( '/AFRelationship /Data', $pdf );
		$this->assertMatchesRegularExpression( '/\/AF \[\d+ 0 R\]/', $pdf );
		$this->assertStringContainsString( '/EmbeddedFiles', $pdf );
		$this->assertStringContainsString( '(factur-x.xml)', $pdf );
	}

	public function testAttachmentsWorkWithoutPdfA() : void {
		$doc = Document::create();
		$doc->addPage()->text( 10, 10, 'Hi' );
		$doc->attachData( 'a,b', 'data.csv' )->attachData( 'x', 'data.csv' );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		$this->assertStringContainsString( '/Subtype /text#2Fcsv', $pdf );
		$this->assertStringContainsString( '(data.csv \(2\))', $pdf );
	}

	public function testRefusesWhatPdfACannotHold() : void {
		$cases = [
			'built-in font' => static function () : Document {
				$doc = Document::create()->pdfA( '2b' );
				$doc->addPage()->text( 10, 10, 'Helvetica' );
				return $doc;
			},
			'no glyph' => function () : Document {
				$doc = $this->document( '2u' );
				$doc->addPage()->text( 10, 10, '漢' );
				return $doc;
			},
			'CMYK' => function () : Document {
				$doc = $this->document( '2b' );
				$doc->addPage()->textColor( Color::cmyk( 0, 100, 0, 0 ) )->text( 10, 10, 'magenta' );
				return $doc;
			},
			'only embed PDF/A' => function () : Document {
				$doc = $this->document( '2b' );
				$doc->addPage()->text( 10, 10, 'x' );
				return $doc->attachData( '<x/>', 'a.xml' );
			},
			'encrypted' => function () : Document {
				$doc = $this->document( '3b' )->encrypt( 'secret' );
				$doc->addPage()->text( 10, 10, 'x' );
				return $doc;
			},
		];
		foreach ( $cases as $expected => $make ) {
			try {
				$make()->output();
				$this->fail( "No exception for {$expected}" );
			} catch ( PdfException $e ) {
				$this->assertStringContainsString( $expected, $e->getMessage() );
			}
		}
	}

	public function testUnsupportedLevels() : void {
		foreach ( ['1b' => 'not supported', '2a' => 'tagged', 'x' => 'Unknown'] as $level => $message ) {
			try {
				Document::create()->pdfA( $level );
				$this->fail( "No exception for {$level}" );
			} catch ( PdfException $e ) {
				$this->assertStringContainsString( $message, $e->getMessage() );
			}
		}
		$this->assertSame( 'PDF/A-3u', Document::create()->pdfA( 'PDF/A-3U' )->conformance() );
	}

	public function testSrgbProfile() : void {
		$icc = IccProfile::srgb();
		$this->assertSame( strlen( $icc ), unpack( 'N', $icc )[1] );
		$this->assertSame( 'mntr', substr( $icc, 12, 4 ) );
		$this->assertSame( 'RGB ', substr( $icc, 16, 4 ) );
		$this->assertSame( 'acsp', substr( $icc, 36, 4 ) );
		$this->assertStringContainsString( 'sRGB IEC61966-2.1', $icc );
	}
}
