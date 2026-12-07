<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Html\Layout\PageFlow;

final class PagedMediaTest extends TestCase {
	public function testPageFlowWithDifferentHeights() : void {
		$flow = new PageFlow( static fn ( int $i ) : float => 0 === $i ? 100.0 : 200.0 );
		$this->assertSame( 0.0, $flow->start( 0 ) );
		$this->assertSame( 100.0, $flow->start( 1 ) );
		$this->assertSame( 500.0, $flow->start( 3 ) );
		$this->assertSame( 0, $flow->index( 99.9 ) );
		$this->assertSame( 1, $flow->index( 100.0 ) );
		$this->assertSame( 2, $flow->index( 450.0 ) );
		$this->assertSame( 1, $flow->count( 100.0 ) );
		$this->assertSame( 2, $flow->count( 100.5 ) );
	}

	public function testFirstPageRuleChangesMarginsAndMarginBoxes() : void {
		$p = str_repeat( '<p>Lorem ipsum dolor sit amet, consectetur adipiscing elit.</p>', 30 );
		$html = '<style>@page { size: A6; margin: 10mm; @top-center { content: "HEADER" } }
			@page :first { margin-top: 60mm; @top-center { content: none } }</style>' . $p;
		$doc = Document::fromHtml( $html );
		$this->assertGreaterThan( 1, $doc->pageCount() );
		$this->assertEqualsWithDelta( 60 / 25.4 * 72, $doc->page( 1 )->marginsPt()[0], 0.01 );
		$this->assertEqualsWithDelta( 10 / 25.4 * 72, $doc->page( 2 )->marginsPt()[0], 0.01 );
		$text = $this->pdftotext( $doc->output() );
		if ( null !== $text ) {
			$pages = explode( "\f", $text );
			$this->assertStringNotContainsString( 'HEADER', $pages[0] );
			$this->assertStringContainsString( 'HEADER', $pages[1] );
		}
	}

	public function testLeftAndRightPagesMirrorMargins() : void {
		$html = '<style>@page { size: A6; margin: 10mm } @page :left { margin-left: 25mm; margin-right: 5mm }
			@page :right { margin-left: 5mm; margin-right: 25mm } .b { break-before: page }</style>
			<p>one</p><p class="b">two</p><p class="b">three</p>';
		$doc = Document::fromHtml( $html );
		$this->assertSame( 3, $doc->pageCount() );
		$mm = 72 / 25.4;
		$this->assertEqualsWithDelta( 5 * $mm, $doc->page( 1 )->marginsPt()[3], 0.01 );
		$this->assertEqualsWithDelta( 25 * $mm, $doc->page( 2 )->marginsPt()[3], 0.01 );
		$this->assertEqualsWithDelta( 5 * $mm, $doc->page( 3 )->marginsPt()[3], 0.01 );
	}

	public function testRightBreaksInsertBlankPages() : void {
		$html = '<style>@page { size: A6; @top-center { content: "head" } }
			@page :blank { @top-center { content: "BLANK" } }
			h1 { break-before: right }</style>
			<h1>One</h1><p>a</p><h1>Two</h1><p>b</p><h1>Three</h1>';
		$doc = Document::fromHtml( $html );
		// One p1, blank p2, Two p3, blank p4, Three p5
		$this->assertSame( 5, $doc->pageCount() );
		$text = $this->pdftotext( $doc->output() );
		if ( null !== $text ) {
			$pages = explode( "\f", $text );
			$this->assertStringContainsString( 'One', $pages[0] );
			$this->assertStringContainsString( 'BLANK', $pages[1] );
			$this->assertStringContainsString( 'Two', $pages[2] );
			$this->assertStringContainsString( 'BLANK', $pages[3] );
			$this->assertStringContainsString( 'Three', $pages[4] );
			$this->assertStringNotContainsString( 'BLANK', $pages[0] . $pages[2] . $pages[4] );
		}
	}

	public function testBreakBeforeFirstElementDoesNotAddAPage() : void {
		$this->assertSame( 1, Document::fromHtml( '<style>h1 { break-before: page }</style><h1>A</h1><p>b</p>' )->pageCount() );
		$this->assertSame( 1, Document::fromHtml( '<style>h1 { break-before: right }</style><h1>A</h1>' )->pageCount() );
		// After a fluent page the HTML starts on page 2, a left page
		$doc = Document::create();
		$doc->addPage();
		$doc->html( '<style>h1 { break-before: right }</style><h1>A</h1>' );
		$this->assertSame( 3, $doc->pageCount() );
	}

	public function testCustomCounters() : void {
		$html = '<style>
			body { counter-reset: chapter }
			h1 { counter-increment: chapter; counter-reset: section }
			h1::before { content: "Chapter " counter(chapter, upper-roman) ": " }
			h2 { counter-increment: section }
			h2::before { content: counter(chapter) "." counter(section) " " }
			ol { counter-reset: item; list-style: none }
			li { counter-increment: item }
			li::before { content: counters(item, ".") ". " }
			.jump { counter-set: chapter 9 }
			.hidden { display: none; counter-increment: chapter 100 }
		</style>
		<h1>Intro</h1><h2>Scope</h2><h2>Terms</h2><h1>Design</h1><h2>Parts</h2>
		<ol><li>A<ol><li>A1</li><li>A2</li></ol></li><li>B</li></ol>
		<div class="hidden"></div><div class="jump"></div><h1>Later</h1>';
		$text = $this->pdftotext( Document::fromHtml( $html )->output() );
		if ( null === $text ) {
			$this->markTestSkipped( 'pdftotext not available' );
		}
		$lines = array_values( array_filter( array_map( static fn ( string $l ) : string => trim( $l, " \t\r\f" ), explode( "\n", $text ) ) ) );
		$this->assertSame(
			['Chapter I: Intro', '1.1 Scope', '1.2 Terms', 'Chapter II: Design', '2.1 Parts', '1. A', '1.1. A1', '1.2. A2', '2. B', 'Chapter X: Later'],
			$lines,
		);
	}

	public function testCounterParsing() : void {
		$this->assertSame( ['a' => 1, 'b' => 5], \Callismart\PhpPdf\Html\Layout\Counters::parse( 'a b 5', 1 ) );
		$this->assertSame( [], \Callismart\PhpPdf\Html\Layout\Counters::parse( 'none', 1 ) );
		$this->assertSame( 'xiv', \Callismart\PhpPdf\Html\Layout\Counters::format( 14, 'lower-roman' ) );
		$this->assertSame( 'aa', \Callismart\PhpPdf\Html\Layout\Counters::format( 27, 'lower-alpha' ) );
		$this->assertSame( '07', \Callismart\PhpPdf\Html\Layout\Counters::format( 7, 'decimal-leading-zero' ) );
	}

	/**
	 * Lines per page for a 5-line paragraph after a spacer that leaves
	 * room for $fit lines on the first page (A6, 20pt margins and lines).
	 *
	 * @return list<int>
	 */
	private function linesPerPage( int $fit, string $css = '' ) : array {
		$contentHeight = 419.53 - 40;
		$spacer = $contentHeight - 20 * $fit;
		$html = "<style>@page { size: A6; margin: 20pt } body { font: 12pt/20pt Helvetica } {$css}</style>"
			. "<div style='height: {$spacer}pt'></div><p style='margin: 0'>L1<br>L2<br>L3<br>L4<br>L5</p>";
		$doc = Document::fromHtml( $html )->setCompression( false );
		preg_match_all( '/\((L\d)\) Tj/', $doc->output(), $all );
		$counts = [];
		foreach ( $doc->pages() as $page ) {
			$counts[] = substr_count( $page->mainCanvas()->content(), ') Tj' );
		}
		$this->assertSame( 5, count( $all[1] ) );
		return array_values( array_filter( $counts ) );
	}

	public function testOrphansMoveTheWholeParagraph() : void {
		$this->assertSame( [5], $this->linesPerPage( 1 ) );
	}

	public function testWidowsPullLinesToTheNextPage() : void {
		$this->assertSame( [3, 2], $this->linesPerPage( 4 ) );
		$this->assertSame( [3, 2], $this->linesPerPage( 3 ) );
		$this->assertSame( [4, 1], $this->linesPerPage( 4, 'p { widows: 1 }' ) );
		$this->assertSame( [2, 3], $this->linesPerPage( 4, 'p { widows: 3 }' ) );
	}
}
