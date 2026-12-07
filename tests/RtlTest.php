<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Font\TrueTypeFont;
use Callismart\PhpPdf\Text\Bidi;
use Callismart\PhpPdf\Text\Unicode;

final class RtlTest extends TestCase {
	private const NASKH = __DIR__ . '/fixtures/fonts/NotoNaskhArabic-subset.ttf';

	public function testBidiConformanceSample() : void {
		$total = 0;
		foreach ( file( __DIR__ . '/fixtures/unicode/BidiCharacterTest-sample.txt', FILE_IGNORE_NEW_LINES ) as $line ) {
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}
			[$cps, $dir, $expLevel, $expLevels, $expOrder] = explode( ';', $line );
			$cps = array_map( 'hexdec', explode( ' ', $cps ) );
			[$level, $levels] = Bidi::resolve( $cps, '2' === $dir ? null : (int) $dir );
			$levels = Bidi::lineLevels( $cps, $levels, $level );
			$this->assertSame( (int) $expLevel, $level, $line );
			$this->assertSame( $expLevels, implode( ' ', array_map( static fn ( int $l ) : string => Bidi::REMOVED === $l ? 'x' : (string) $l, $levels ) ), $line );
			$this->assertSame( $expOrder, implode( ' ', Bidi::reorder( $levels ) ), $line );
			$total++;
		}
		$this->assertGreaterThan( 500, $total );
	}

	public function testVisualRuns() : void {
		$this->assertFalse( Bidi::hasRtl( 'plain text' ) );
		$this->assertTrue( Bidi::hasRtl( 'abc عربي' ) );

		// an LTR paragraph with an Arabic phrase: the Arabic run stays in logical order, at level 1
		$runs = Bidi::visualRuns( 'abc عربي def', null );
		$this->assertSame( [['text' => 'abc ', 'level' => 0], ['text' => 'عربي', 'level' => 1], ['text' => ' def', 'level' => 0]], $runs );

		// an RTL paragraph: the runs come right to left, numbers keep their order
		$runs = Bidi::visualRuns( 'سعر 123 دولار', null );
		$this->assertSame( [' دولار', '123', 'سعر '], array_column( $runs, 'text' ) );
		$this->assertSame( [1, 2, 1], array_column( $runs, 'level' ) );

		// mirrored brackets
		$this->assertSame( 0x29, Bidi::mirror( 0x28 ) );
		$this->assertSame( ')a(', Bidi::mirrorString( '(a)' ) );
	}

	public function testUnicodeProperties() : void {
		$this->assertSame( 'D', Unicode::joiningType( 0x0628 ) ); // beh
		$this->assertSame( 'R', Unicode::joiningType( 0x0627 ) ); // alef
		$this->assertSame( 'T', Unicode::joiningType( 0x064E ) ); // fatha
		$this->assertSame( 'U', Unicode::joiningType( 0x0041 ) );
		$this->assertSame( 'arab', Unicode::script( 0x0628 ) );
		$this->assertSame( 'hebr', Unicode::script( 0x05D0 ) );
		$this->assertSame( 'zinh', Unicode::script( 0x064E ) );
		$this->assertSame( 30, Unicode::combiningClass( 0x064E ) );
		$this->assertTrue( Unicode::isDefaultIgnorable( 0x200D ) );
	}

	/**
	 * Expected glyphs and positions come from HarfBuzz shaping the same
	 * font (in visual order).
	 */
	public function testArabicShapingMatchesHarfBuzz() : void {
		$font = TrueTypeFont::fromFile( self::NASKH );
		$cases = [
			// joining forms
			'مرحبا' => [[3, 23, 42, 52, 123], [253, 292, 636, 404, 456], [0, 0, 0, 0, 0], [0, 0, 0, 0, 0]],
			// the lam-alef ligature and a hamza below
			'لا إله' => [[131, 118, 8, 220, 4, 119], [452, 212, 256, 221, 0, 518], [0, 0, 0, 0, 0, 0], [0, 0, 0, 0, 0, 0]],
			// marks attached with GPOS
			'بِسْمِ' => [[242, 121, 247, 57, 242, 24], [0, 528, 0, 663, 0, 275], [262, 0, 292, 0, 63, 0], [-94, 0, 17, 0, -233, 0]],
			'عَلَيْكُمْ' => [
				[247, 121, 239, 102, 247, 144, 236, 116, 236, 82],
				[0, 528, 0, 459, 0, 360, 0, 245, 0, 505],
				[213, 0, 36, 0, 133, 0, 9, 0, 129, 0],
				[103, 0, 143, 0, -51, 0, 278, 0, 125, 0],
			],
			'كتب' => [[22, 29, 103], [817, 360, 415], [0, 0, 0], [0, 0, 0]],
		];
		foreach ( $cases as $text => [$glyphs, $advances, $xOffsets, $yOffsets] ) {
			$b = $font->shape( $text, true );
			$this->assertSame( $glyphs, $b->glyphs, $text );
			$this->assertSame( $advances, $b->xAdvance, $text );
			$this->assertSame( $xOffsets, $b->xOffset, $text );
			$this->assertSame( $yOffsets, $b->yOffset, $text );
		}
	}

	public function testShapedWidthAndComplexDetection() : void {
		$font = TrueTypeFont::fromFile( self::NASKH );
		$this->assertTrue( TrueTypeFont::isComplex( 'مرحبا' ) );
		$this->assertTrue( TrueTypeFont::isComplex( 'שלום' ) );
		$this->assertFalse( TrueTypeFont::isComplex( 'hello' ) );
		// the width of a shaped word is the sum of its shaped advances
		$units = 253 + 292 + 636 + 404 + 456; // the font has 1000 units per em
		$this->assertEqualsWithDelta( $units * 10 / 1000, $font->stringWidth( 'مرحبا', 10 ), 0.01 );
	}

	public function testPageDrawsShapedRtlText() : void {
		$doc = Document::create();
		$doc->registerFont( 'Naskh', self::NASKH );
		$doc->addPage()->font( 'Naskh', 20 )->direction( 'rtl' )
			->text( 20, 20, 'مرحبا بالعالم' )
			->textBox( 20, 40, 120, 'هذه فقرة طويلة تلتف على عدة أسطر من اليمين إلى اليسار', 'justify' );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		$streams = $this->streams( $pdf );
		// visual order: the final alef (glyph 123) comes first
		$this->assertStringContainsString( '<007B', $streams );
		$this->assertStringContainsString( 'TJ', $streams );
		$this->assertStringContainsString( '/ToUnicode', $pdf );
		$text = $this->pdftotext( $pdf );
		if ( null !== $text ) {
			$this->assertStringContainsString( 'مرحبا', $text );
			$this->assertStringContainsString( 'بالعالم', $text );
		}
	}

	public function testPageDirectionValidation() : void {
		$this->expectException( PdfException::class );
		Document::create()->addPage()->direction( 'sideways' );
	}

	public function testHtmlRtlDocument() : void {
		$doc = Document::create();
		$doc->registerFont( 'Naskh', self::NASKH );
		$doc->html( '<html dir="rtl"><body style="font-family: Naskh"><p>مرحبا بالعالم</p>'
			. '<ol><li>كتب</li></ol><p dir="ltr">١٢٣</p></body></html>' );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		$text = $this->pdftotext( $pdf );
		if ( null !== $text ) {
			$this->assertStringContainsString( 'مرحبا', $text );
			$this->assertStringContainsString( 'كتب', $text );
		}
		// the RTL paragraph and the list item end at the right margin, the LTR paragraph starts at the left
		preg_match_all( '/1 0 0 1 ([\d.]+) [\d.]+ Tm/', $this->streams( $pdf ), $m );
		$xs = array_map( 'floatval', $m[1] );
		$this->assertCount( 5, $xs ); // two words, the marker, the item and the LTR paragraph
		$this->assertGreaterThan( 300, $xs[0] );
		$this->assertGreaterThan( 400, $xs[2] );
		$this->assertLessThan( 1, end( $xs ) );
	}

	public function testHtmlDirectionAwareCss() : void {
		$doc = Document::create();
		$doc->registerFont( 'Naskh', self::NASKH );
		$html = '<div dir="rtl" style="font-family: Naskh; width: 200px"><p style="margin-inline-start: 50px; border-inline-start: 3px solid red">كتب</p></div>';
		$doc->html( $html );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		// the 150pt wide div puts the paragraph at 0..112.5 (its start margin is on
		// the right), and the red start border on the paragraph's right edge
		$this->assertMatchesRegularExpression( '/1 0 0 rg\n112\.5 [\d.]+ m\n112\.5 [\d.]+ l\n110\.25 /', $this->streams( $pdf ) );
	}
}
