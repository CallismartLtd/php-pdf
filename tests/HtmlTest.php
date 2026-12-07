<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Html\HtmlOptions;

final class HtmlTest extends TestCase {
	public function testBasicHtml() : void {
		$doc = Document::fromHtml( '<h1>Title</h1><p>Hello <b>bold</b> <a href="https://example.org">link</a></p>' );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		$this->assertSame( 1, $doc->pageCount() );
		$this->assertStringContainsString( '/URI (https://example.org)', $pdf );
		$text = $this->pdftotext( $pdf );
		if ( null !== $text ) {
			$this->assertStringContainsString( 'Title', $text );
			$this->assertStringContainsString( 'Hello bold link', $text );
		}
	}

	public function testMetadataImport() : void {
		$pdf = Document::fromHtml( '<html lang="fr"><head><title>Mon titre</title><meta name="author" content="Alice, Bob"><meta name="keywords" content="a, b"><meta name="description" content="Desc"></head><body>x</body></html>' )->output();
		$this->assertStringContainsString( '/Title (Mon titre)', $pdf );
		$this->assertStringContainsString( '/Author (Alice; Bob)', $pdf );
		$this->assertStringContainsString( '/Subject (Desc)', $pdf );
		$this->assertStringContainsString( '/Lang (fr)', $pdf );
		$own = Document::create()->setTitle( 'Mine' )->setCreator( 'App' );
		$own->html( '<title>Theirs</title><meta name="generator" content="CMS"><p>x</p>' );
		$pdf = $own->output();
		$this->assertStringContainsString( '/Title (Mine)', $pdf );
		$this->assertStringContainsString( '/Creator (App)', $pdf );
	}

	public function testForcedPageBreaksAndPageRule() : void {
		$html = '<style>@page { size: A5 landscape; margin: 10mm } .b { break-before: page }</style><p>1</p><p class="b">2</p><p style="page-break-before: always">3</p>';
		$doc = Document::fromHtml( $html );
		$this->assertSame( 3, $doc->pageCount() );
		$this->assertEqualsWithDelta( 595.28, $doc->page( 1 )->size()->width, 0.1 );
	}

	public function testLongContentPaginatesAndRepeatsTableHeader() : void {
		$rows = str_repeat( '<tr><td>cell</td><td>value</td></tr>', 120 );
		$doc = Document::fromHtml( "<table><thead><tr><th>HEAD</th><th>H2</th></tr></thead><tbody>{$rows}</tbody></table>" );
		$this->assertGreaterThan( 1, $doc->pageCount() );
		$text = $this->pdftotext( $doc->output() );
		if ( null !== $text ) {
			$this->assertSame( $doc->pageCount(), substr_count( $text, 'HEAD' ) );
		}
	}

	public function testTableFooterRepeatsOnEveryPage() : void {
		$rows = str_repeat( '<tr><td>cell</td><td>value</td></tr>', 120 );
		$doc = Document::fromHtml( "<table><tfoot><tr><td>FOOT</td><td>F2</td></tr></tfoot><thead><tr><th>HEAD</th><th>H2</th></tr></thead><tbody>{$rows}</tbody></table><p>AFTER</p>" );
		$this->assertGreaterThan( 1, $doc->pageCount() );
		$text = $this->pdftotext( $doc->output() );
		if ( null === $text ) {
			$this->markTestSkipped( 'pdftotext not available' );
		}
		$pages = array_values( array_filter( explode( "\f", $text ), 'trim' ) );
		foreach ( $pages as $i => $page ) {
			$this->assertSame( 1, substr_count( $page, 'HEAD' ), "header on page {$i}" );
			$this->assertSame( 1, substr_count( $page, 'FOOT' ), "footer on page {$i}" );
			// the footer closes the table on every page
			$this->assertGreaterThan( strrpos( $page, 'cell' ), strpos( $page, 'FOOT' ) );
		}
		$this->assertStringContainsString( 'AFTER', end( $pages ) );
	}

	public function testMarginBoxesWithCounters() : void {
		$html = '<style>@page { @bottom-center { content: "Page " counter(page) " / " counter(pages) } } .b{break-before:page}</style><p>a</p><p class="b">b</p>';
		$doc = Document::fromHtml( $html );
		$content = $this->streams( $doc->output() );
		$this->assertStringContainsString( '(2) Tj', $content );
		$text = $this->pdftotext( $doc->output() );
		if ( null !== $text ) {
			$this->assertStringContainsString( 'Page 1 / 2', $text );
			$this->assertStringContainsString( 'Page 2 / 2', $text );
		}
	}

	public function testHeadingsBecomeBookmarksAndAnchorsWork() : void {
		$pdf = Document::fromHtml( '<h1>Intro</h1><p><a href="#end">jump</a></p><h2 id="end">End</h2>' )->output();
		$this->assertStringContainsString( '/Title (Intro)', $pdf );
		$this->assertStringContainsString( '/Title (End)', $pdf );
		$this->assertStringContainsString( '/Dests', $pdf );
		$this->assertMatchesRegularExpression( '/\/Dest \[\d+ 0 R \/XYZ/', $pdf );
	}

	public function testFontFaceAndFlexGrid() : void {
		$font = $this->requireFont();
		$html = "<style>@font-face { font-family: Brand; src: url('{$font}') }
            body { font-family: Brand }
            .f { display: flex; gap: 10px } .f div { flex: 1; background: #eee }
            .g { display: grid; grid-template-columns: 100px 1fr; gap: 4px }</style>
            <div class='f'><div>Ä</div><div>Ж</div></div><div class='g'><div>a</div><div>b</div></div>";
		$pdf = Document::fromHtml( $html, HtmlOptions::create()->allowPath( dirname( $font ) ) )->output();
		$this->assertValidPdf( $pdf );
		$this->assertStringContainsString( 'DejaVuSans', $pdf );
		$text = $this->pdftotext( $pdf );
		if ( null !== $text ) {
			$this->assertStringContainsString( 'Ж', $text );
		}
	}

	public function testImagesFromDataUriAndBasePath() : void {
		if ( ! function_exists( 'imagepng' ) ) {
			$this->markTestSkipped( 'GD required' );
		}
		$dir = sys_get_temp_dir() . '/phppdf-test-' . uniqid();
		mkdir( $dir );
		$gd = imagecreatetruecolor( 20, 10 );
		imagepng( $gd, $dir . '/a.png' );
		ob_start();
		imagepng( $gd );
		$uri = 'data:image/png;base64,' . base64_encode( (string) ob_get_clean() );
		$pdf = Document::create()->html( "<img src='a.png'><img src='{$uri}' style='width:50px'><img src='missing.png' alt='Missing'>", HtmlOptions::create()->basePath( $dir ) )->output();
		unlink( $dir . '/a.png' );
		rmdir( $dir );
		$this->assertSame( 1, substr_count( $pdf, '/Subtype /Image' ), 'identical images are embedded once' );
		$this->assertStringContainsString( '(Missing) Tj', $this->streams( $pdf ) );
	}

	public function testFilesOutsideAllowedRootsAreNotRead() : void {
		$font = $this->requireFont();
		$html = "<style>@font-face{font-family:B;src:url('{$font}')} p{font-family:B}</style><p>x</p>";
		// cwd is the project root, the font lives elsewhere: denied
		$this->assertStringNotContainsString( 'DejaVuSans', Document::fromHtml( $html )->output() );
		$opts = HtmlOptions::create()->basePath( __DIR__ );
		$this->assertStringNotContainsString( 'DejaVuSans', Document::fromHtml( $html, $opts )->output() );
		// traversal out of basePath is denied too
		$rel = str_repeat( '../', 10 ) . ltrim( $font, '/' );
		$html2 = "<style>@font-face{font-family:B;src:url('{$rel}')} p{font-family:B}</style><p>x</p>";
		$this->assertStringNotContainsString( 'DejaVuSans', Document::fromHtml( $html2, $opts )->output() );
		$this->assertStringContainsString( 'DejaVuSans', Document::fromHtml( $html, HtmlOptions::create()->allowPath( dirname( $font ) ) )->output() );
	}

	public function testRestrictedPathsAreNotRead() : void {
		$opts = HtmlOptions::create()->allowPath( sys_get_temp_dir() . '/definitely-not-here' );
		$pdf = Document::create()->html( '<link rel="stylesheet" href="/etc/hostname"><p>ok</p>', $opts )->output();
		$this->assertValidPdf( $pdf );
	}

	public function testPageHtmlFragment() : void {
		$doc = Document::create();
		$page = $doc->addPage();
		$page->html( '<p style="color: red">Fragment</p>', 20, 20, 100 );
		$this->assertGreaterThan( 20, $page->cursor() );
		$this->assertStringContainsString( '(Fragment) Tj', $this->streams( $doc->output() ) );
	}

	public function testTextStateDoesNotLeakAfterSyntheticBoldOrLetterSpacing() : void {
		$font = $this->requireFont();
		$html = "<style>@font-face{font-family:B;src:url('{$font}')} div{font-family:B}</style>"
			. "<div>a <b>bold</b> <span style='letter-spacing:2px'>wide</span> after</div>";
		$content = $this->streams( Document::fromHtml( $html, HtmlOptions::create()->allowPath( dirname( $font ) ) )->output() );
		$this->assertMatchesRegularExpression( '/q\nBT\n[^Q]*2 Tr\n[^Q]*ET\nQ\n/', $content );
		$this->assertMatchesRegularExpression( '/q\nBT\n[^Q]*Tc\n[^Q]*ET\nQ\n/', $content );
	}

	public function testMediaQueriesUseThePageArea() : void {
		$html = '<style>p{display:none} @page{size:A4 landscape} @media (orientation: landscape){.l{display:block}}'
			. '@media (orientation: portrait){.p{display:block}} @media (max-width: 300px){.n{display:block}}</style>'
			. '<p class="l">LAND</p><p class="p">PORT</p><p class="n">NARROW</p>';
		$content = $this->streams( Document::fromHtml( $html )->output() );
		$this->assertStringContainsString( '(LAND) Tj', $content );
		$this->assertStringNotContainsString( '(PORT) Tj', $content );
		$this->assertStringNotContainsString( '(NARROW) Tj', $content );
	}

	public function testMalformedHtmlDoesNotCrash() : void {
		$doc = Document::fromHtml( '<div><p>Unclosed <b>tags <i>everywhere<table><tr><td>cell</div><section>html5 <article>elements</article></section>' );
		$this->assertValidPdf( $doc->output() );
	}
}
