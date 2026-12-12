<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Graphics\Gradient;
use Callismart\PhpPdf\Page;
use Callismart\PhpPdf\PageSize;
use Callismart\PhpPdf\Unit;
use Callismart\PhpPdf\Watermark;

final class DocumentTest extends TestCase {
	public function testEmptyDocumentIsValid() : void {
		$pdf = Document::create()->output();
		$this->assertValidPdf( $pdf );
		$this->assertStringContainsString( '/Count 1', $pdf );
	}

	public function testFluentDrawing() : void {
		$doc = Document::create( 'A4' )
			->setUnit( 'mm' )
			->addPage()
			->font( 'helvetica', 14, 'bold' )->textColor( '#123456' )->text( 20, 20, 'Hello' )
			->fillColor( '#eee' )->strokeColor( 'red' )->rect( 10, 40, 50, 20, 'FS', 3 )
			->line( 0, 0, 100, 100 )
			->circle( 50, 100, 10, 'F' )
			->polygon( [[10, 10], [20, 10], [15, 20]], 'F' )
			->gradient( 10, 150, 80, 20, ['red', 'blue'], 90 )
			->link( 20, 20, 30, 8, 'https://example.com' )
			->end();
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		$content = $this->streams( $pdf );
		$this->assertStringContainsString( '(Hello) Tj', $content );
		$this->assertStringContainsString( '/Sh1 sh', $content );
		$this->assertStringContainsString( '/URI (https://example.com)', $pdf );
		$this->assertStringContainsString( '/BaseFont /Helvetica-Bold', $pdf );
	}

	public function testPageSizesAndUnits() : void {
		$doc = Document::create( 'letter', 'landscape' );
		$page = $doc->addPage();
		$this->assertEqualsWithDelta( 279.4, $page->width(), 0.01 );
		$doc->setUnit( Unit::Inch );
		$this->assertEqualsWithDelta( 11.0, $page->width(), 0.001 );
		$p2 = $doc->addPage( PageSize::custom( 100, 50 ) );
		$this->assertEqualsWithDelta( 100 / 25.4, $p2->width(), 0.001 );
		$this->assertStringContainsString( '/MediaBox [0 0 792 612]', $doc->output() );
	}

	public function testMetadataInfoAndXmp() : void {
		$pdf = Document::create()
			->setTitle( 'Résumé' )
			->setAuthor( 'Ada Lovelace', 'Charles Babbage' )
			->setSubject( 'Engines' )
			->setKeywords( ['math', 'computing'] )
			->setCreator( 'Unit test' )
			->setLanguage( 'en-GB' )
			->setCopyright( '© 2026 Example', 'https://example.com/license' )
			->setMeta( 'Department', 'R&D' )
			->setCreationDate( '2026-01-02T03:04:05+00:00' )
			->output();
		$this->assertValidPdf( $pdf );
		$this->assertStringContainsString( '/Title <FEFF', $pdf );
		$this->assertStringContainsString( '/Author (Ada Lovelace; Charles Babbage)', $pdf );
		$this->assertStringContainsString( '/Keywords (math, computing)', $pdf );
		$this->assertStringContainsString( "/CreationDate (D:20260102030405Z)", $pdf );
		$this->assertStringContainsString( '/Department (R&D)', $pdf );
		$this->assertStringContainsString( '/Lang (en-GB)', $pdf );
		$this->assertStringContainsString( '<rdf:li>Charles Babbage</rdf:li>', $pdf );
		$this->assertStringContainsString( '<dc:title><rdf:Alt><rdf:li xml:lang="x-default">Résumé</rdf:li>', $pdf );
		$this->assertStringContainsString( '<pdfx:Department>R&amp;D</pdfx:Department>', $pdf );
		$this->assertStringContainsString( '<xmpRights:WebStatement>https://example.com/license</xmpRights:WebStatement>', $pdf );
	}

	public function testWatermarksHeadersAndBookmarks() : void {
		$doc = Document::create()
			->watermark( Watermark::text( 'SECRET' )->opacity( 0.2 )->onPages( 'odd' ) )
			->watermark( Watermark::text( 'tiled' )->tiled()->fontSize( 10 )->behindContent() )
			->pageNumbers( '{page}/{pages}', 'bottom-right' );
		$doc->addPage()->text( 10, 10, 'one' )->bookmark( 'First' );
		$doc->addPage()->text( 10, 10, 'two' )->bookmark( 'Child', level: 1 );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		$content = $this->streams( $pdf );
		$this->assertSame( 1, substr_count( $content, '(SECRET) Tj' ) );
		$this->assertStringContainsString( '(1/2) Tj', $content );
		$this->assertStringContainsString( '(2/2) Tj', $content );
		$this->assertStringContainsString( '/Type /Outlines', $pdf );
		$this->assertStringContainsString( '/PageMode /UseOutlines', $pdf );
		$this->assertMatchesRegularExpression( '/\/ca 0\.2/', $pdf );
	}

	public function testUnicodeTextWithEmbeddedFont() : void {
		$doc = Document::create()->registerFont( 'DejaVu', $this->requireFont() );
		$doc->addPage()->font( 'DejaVu', 12 )->text( 10, 10, 'Привет ✓' )->textBox( 10, 30, 100, str_repeat( 'Слово ', 40 ), 'justify' );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		$this->assertStringContainsString( '/ToUnicode', $pdf );
		$text = $this->pdftotext( $pdf );
		if ( null !== $text ) {
			$this->assertStringContainsString( 'Привет ✓', $text );
		}
	}

	public function testFallbackFonts() : void {
		$doc = Document::create()->registerFont( 'DejaVu', $this->requireFont() )->setFallbackFonts( 'DejaVu' );
		$doc->addPage()->font( 'helvetica', 12 )->text( 10, 10, 'Price: 10€ → ✓' );
		$pdf = $doc->output();
		$this->assertStringContainsString( '/BaseFont /Helvetica', $pdf );
		$this->assertStringContainsString( 'DejaVuSans', $pdf );
	}

	public function testCallbacksReceivePageNumbers() : void {
		$seen = [];
		$doc = Document::create()->onEveryPage( function ( Page $p, int $n, int $total ) use ( &$seen ) {
			$seen[] = "{$n}/{$total}";
		} );
		$doc->addPage();
		$doc->addPage();
		$doc->output();
		$this->assertSame( ['1/2', '2/2'], $seen );
	}

	public function testRenderingTwiceIsIdempotent() : void {
		$doc = Document::create()->registerFont( 'DejaVu', $this->requireFont() );
		$doc->addPage()->font( 'DejaVu', 12 )->text( 10, 10, 'Ж' );
		$first = $doc->output();
		$second = $doc->output();
		$this->assertValidPdf( $second );
		$this->assertSame( strlen( $first ), strlen( $second ) );
	}

	public function testSaveWritesFile() : void {
		$file = tempnam( sys_get_temp_dir(), 'pdf' );
		Document::create()->addPage()->text( 10, 10, 'x' )->end()->save( $file );
		$this->assertValidPdf( (string) file_get_contents( $file ) );
		unlink( $file );
	}

	public function testGradientStops() : void {
		$g = Gradient::linear( [[0, 'red'], [0.5, 'white'], [1, 'blue']] );
		$sh = $g->shading( [0, 0, 100, 0] );
		$this->assertSame( 3, $sh['Function']['FunctionType'] );
		$this->assertCount( 2, $sh['Function']['Functions'] );
	}

	public function testParagraphFlowsOntoNewPages() : void {
		$doc = Document::create()->setCompression( false );
		$first = $doc->addPage()->font( 'helvetica', 11 )->textColor( '#336699' )->lineHeight( 1.5 );
		$text = trim( str_repeat( 'The quick brown fox jumps over the lazy dog. ', 400 ) );
		$page = $first->paragraph( $text, 'justify', 2 );
		$this->assertGreaterThan( 2, $doc->pageCount() );
		$this->assertSame( $doc->lastPage(), $page );
		$this->assertNotSame( $first, $page );
		// the text stays inside the margins on every page
		foreach ( $doc->pages() as $p ) {
			$this->assertLessThanOrEqual( $p->height() - 20 + 0.001, $p->cursor() );
		}
		// settings carry over to the continuation pages
		$page->paragraph( 'Last words' );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		$this->assertGreaterThanOrEqual( $doc->pageCount(), substr_count( $pdf, '0.2 0.4 0.6 rg' ) );
		$this->assertStringContainsString( '(Last words) Tj', $pdf );
	}

	public function testConsecutiveTextSharesOneTextObject() : void {
		$doc = Document::create()->setCompression( false );
		$doc->addPage()->font( 'helvetica', 10 )->text( 20, 20, 'One' )->text( 40, 20, 'Two' )
			->textColor( '#ff0000' )->text( 60, 20, 'Three' )
			->rect( 20, 30, 10, 10 )->text( 20, 50, 'Four' );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		// one text object for the first three, the font set once, the colour when it changes
		$this->assertMatchesRegularExpression( '/BT\n\/F1 10 Tf\n0 0 0 rg\n[^\n]+ Tm\n\(One\) Tj\n[^\n]+ Tm\n\(Two\) Tj\n1 0 0 rg\n[^\n]+ Tm\n\(Three\) Tj\nET\n/', $pdf );
		// drawing in between closes it
		$this->assertMatchesRegularExpression( '/ re\n[^B]*BT\n\/F1 10 Tf\n1 0 0 rg\n[^\n]+ Tm\n\(Four\) Tj\nET\n/', $pdf );
	}

	public function testJustifiedLinesAreSingleTextOperations() : void {
		$text = trim( str_repeat( 'Words spread to both margins of the column. ', 6 ) );
		$doc = Document::create()->setCompression( false )
			->registerFont( 'DejaVu', __DIR__ . '/fixtures/fonts/DejaVuSans-subset.ttf' );
		$doc->addPage()->font( 'helvetica', 10 )->textBox( 20, 20, 100, $text, 'justify' )
			->font( 'DejaVu', 10 )->textBox( 20, 60, 100, $text, 'justify' );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		// standard font: word spacing on the whole line
		$this->assertMatchesRegularExpression( '/q\nBT\n\/F1 10 Tf\n0 0 0 rg\n[^\n]+ Tm\n[\d.]+ Tw\n\(Words spread to both margins of the [^)]*\) Tj\nET\nQ/', $pdf );
		// embedded font (two-byte codes, which Tw ignores): offsets after the spaces
		$this->assertMatchesRegularExpression( '/\[<[0-9A-F]+> -[\d.]+ <[0-9A-F]+> -[\d.]+ /', $pdf );
		// the last line of the paragraph is not stretched
		$this->assertMatchesRegularExpression( '/ Tm\n\([^)]*column\.\) Tj\nET/', $pdf );
		$text = $this->pdftotext( $pdf );
		if ( null !== $text ) {
			$this->assertStringContainsString( 'Words spread to both margins', $text );
		}
	}

	public function testWrappingMatchesWholeLineMeasurement() : void {
		$face = Document::create()->fonts()->resolve( 'helvetica' );
		$text = trim( str_repeat( 'Lorem ipsum dolor sit amet, consectetur adipiscing elit. ', 20 ) );
		foreach ( [80.0, 150.0, 233.3] as $width ) {
			$lines = \Callismart\PhpPdf\Graphics\TextWrapper::wrap( $text, $face, 10, $width );
			$this->assertSame( $text, implode( ' ', $lines ) );
			foreach ( $lines as $i => $line ) {
				$this->assertLessThanOrEqual( $width, $face->width( $line, 10 ) );
				if ( isset( $lines[$i + 1] ) ) {
					// greedy: the next word would not have fitted
					$next = explode( ' ', $lines[$i + 1] )[0];
					$this->assertGreaterThan( $width, $face->width( $line . ' ' . $next, 10 ) );
				}
			}
		}
	}
}
