<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Html\HtmlOptions;
use Callismart\PhpPdf\Svg\PathData;
use Callismart\PhpPdf\Svg\SvgImage;
use Callismart\PhpPdf\Svg\SvgRenderer;

final class SvgTest extends TestCase {
	public function testPathDataNormalisesCommands() : void {
		$p = PathData::parse( 'm10 10 h20 v20 H10 z' );
		$this->assertSame( ['M', 10.0, 10.0], $p->segments[0] );
		$this->assertSame( ['L', 30.0, 10.0], $p->segments[1] );
		$this->assertSame( ['L', 30.0, 30.0], $p->segments[2] );
		$this->assertSame( ['L', 10.0, 30.0], $p->segments[3] );
		$this->assertSame( 'Z', $p->segments[4][0] );
		$this->assertSame( [10.0, 10.0, 20.0, 20.0], $p->bbox() ); // x, y, width, height
	}

	public function testSmoothCurveReflectsControlPoint() : void {
		$p = PathData::parse( 'M0 0 C 0 10 10 10 10 0 S 20 -10 20 0' );
		$this->assertSame( 'C', $p->segments[2][0] );
		$this->assertEqualsWithDelta( [10.0, -10.0], [$p->segments[2][1], $p->segments[2][2]], 1e-9 );
	}

	public function testQuadraticBecomesCubic() : void {
		$p = PathData::parse( 'M0 0 Q 10 10 20 0' );
		$this->assertSame( 'C', $p->segments[1][0] );
		$this->assertEqualsWithDelta( [20 / 3, 20 / 3, 40 / 3, 20 / 3, 20.0, 0.0], array_slice( $p->segments[1], 1 ), 1e-9 );
	}

	public function testArcWithGluedFlags() : void {
		// "a5 5 0 1010 0" = rx 5, ry 5, rot 0, large 1, sweep 0, dx 10, dy 0
		$p = PathData::parse( 'M0 0a5 5 0 1010 0' );
		$last = end( $p->segments );
		$this->assertSame( 'C', $last[0] );
		$this->assertEqualsWithDelta( [10.0, 0.0], [$last[5], $last[6]], 1e-6 );
		[, $minY, $w, $h] = $p->bbox();
		$this->assertEqualsWithDelta( 0.0, $minY, 0.01 ); // sweep 0 from (0,0) to (10,0) bulges downwards
		$this->assertEqualsWithDelta( [10.0, 5.0], [$w, $h], 0.01 );
	}

	public function testViewBoxMatrix() : void {
		// meet, centred: 100x50 viewBox in a 100x100 box
		$this->assertEqualsWithDelta( [1, 0, 0, 1, 0, 25], SvgRenderer::viewBoxMatrix( [0, 0, 100, 50], 0, 0, 100, 100, '' ), 1e-9 );
		// slice fills the box: scale 2, the excess is centred
		$this->assertEqualsWithDelta( [2, 0, 0, 2, -50, 0], SvgRenderer::viewBoxMatrix( [0, 0, 100, 50], 0, 0, 100, 100, 'xMidYMid slice' ), 1e-9 );
		// none stretches
		$this->assertEqualsWithDelta( [1, 0, 0, 2, 0, 0], SvgRenderer::viewBoxMatrix( [0, 0, 100, 50], 0, 0, 100, 100, 'none' ), 1e-9 );
		// min-x/min-y offset
		$this->assertEqualsWithDelta( [1, 0, 0, 1, -10, -20], SvgRenderer::viewBoxMatrix( [10, 20, 100, 100], 0, 0, 100, 100, '' ), 1e-9 );
	}

	public function testIntrinsicSize() : void {
		$svg = SvgImage::fromString( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 100"/>' );
		$this->assertSame( [200.0, 100.0], [$svg->width, $svg->height] );
		$svg = SvgImage::fromString( '<svg xmlns="http://www.w3.org/2000/svg" width="50" viewBox="0 0 200 100"/>' );
		$this->assertSame( [50.0, 25.0], [$svg->width, $svg->height] );
		$svg = SvgImage::fromString( '<svg xmlns="http://www.w3.org/2000/svg" width="1in" height="72pt"/>' );
		$this->assertSame( [96.0, 96.0], [$svg->width, $svg->height] );
	}

	public function testDetectionAndInvalidInput() : void {
		$this->assertTrue( SvgImage::isSvg( "<?xml version=\"1.0\"?>\n<svg xmlns=\"http://www.w3.org/2000/svg\"/>" ) );
		$this->assertFalse( SvgImage::isSvg( "\x89PNG\r\n" ) );
		$this->expectException( PdfException::class );
		SvgImage::fromString( '<html><body/></html>' );
	}

	public function testPageImageDrawsVectors() : void {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="#ff0000"/></svg>';
		$doc = Document::create();
		$doc->addPage()->image( $svg, 10, 10, 100 );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		$streams = $this->streams( $pdf );
		$this->assertStringContainsString( '1 0 0 rg', $streams );
		$this->assertStringNotContainsString( '/Subtype /Image', $pdf );
	}

	public function testGradientsAndClipPaths() : void {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10">'
			. '<defs><linearGradient id="g"><stop offset="0" stop-color="red"/><stop offset="1" stop-color="blue"/></linearGradient>'
			. '<clipPath id="c"><circle cx="5" cy="5" r="5"/></clipPath></defs>'
			. '<rect width="10" height="10" fill="url(#g)" clip-path="url(#c)"/></svg>';
		$doc = Document::create();
		$doc->addPage()->image( $svg, 10, 10, 100 );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		$this->assertStringContainsString( '/ShadingType 2', $pdf );
		$this->assertMatchesRegularExpression( '/W n|W\* n/', $this->streams( $pdf ) );
	}

	public function testFontShorthandInSvgStyleSheet() : void {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 20"><style>.l{font: bold 12px sans-serif}</style>'
			. '<text class="l" x="0" y="15">Label</text></svg>';
		$doc = Document::create();
		$doc->addPage()->image( $svg, 10, 10, 100 );
		$pdf = $doc->output();
		$this->assertStringContainsString( '/Helvetica-Bold', $pdf );
		$this->assertStringNotContainsString( '/Times', $pdf );
	}

	public function testInlineSvgInHtmlKeepsCaseAndInheritsColor() : void {
		$html = '<div style="color:#00ff00"><svg width="20" height="20" viewBox="0 0 20 20">'
			. '<defs><linearGradient id="lg"><stop offset="0" stop-color="#ff0000"/><stop offset="1" stop-color="#0000ff"/></linearGradient></defs>'
			. '<rect width="10" height="10" fill="url(#lg)"/><circle cx="15" cy="15" r="4" fill="currentColor"/></svg></div>';
		$pdf = Document::fromHtml( $html )->output();
		$this->assertValidPdf( $pdf );
		$this->assertStringContainsString( '/ShadingType 2', $pdf ); // linearGradient survived the HTML parser
		$this->assertStringContainsString( '0 1 0 rg', $this->streams( $pdf ) );
	}

	public function testCssFillReachesInlineSvg() : void {
		$html = '<style>.icon{fill:#0000ff;width:30px}</style><p>a <svg class="icon" viewBox="0 0 10 10"><path d="M0 0H10V10z"/></svg> b</p>';
		$pdf = Document::fromHtml( $html )->output();
		$this->assertStringContainsString( '0 0 1 rg', $this->streams( $pdf ) );
	}

	public function testSvgInCommentsAndScriptsIsLeftAlone() : void {
		$html = '<!-- <svg><rect width="5" height="5" fill="#ff0000"/></svg> --><script>var s = "<svg>";</script><p>text</p>';
		$pdf = Document::fromHtml( $html )->output();
		$this->assertValidPdf( $pdf );
		$this->assertStringNotContainsString( '1 0 0 rg', $this->streams( $pdf ) );
	}

	public function testImgAndBackgroundWithSvg() : void {
		$svg = base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 4 4"><rect width="4" height="4" fill="#0000ff"/></svg>' );
		$html = "<img src=\"data:image/svg+xml;base64,{$svg}\" width=\"40\">"
			. "<div style=\"height:20px;background:url(data:image/svg+xml;base64,{$svg}) no-repeat\"></div>";
		$pdf = Document::fromHtml( $html )->output();
		$this->assertValidPdf( $pdf );
		$this->assertSame( 2, substr_count( $this->streams( $pdf ), '0 0 1 rg' ) );
	}

	public function testSvgFileImagesStayInsideItsDirectory() : void {
		$dir = sys_get_temp_dir() . '/phppdf-svg-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir . '/inner', 0777, true );
		$gd = imagecreatetruecolor( 2, 2 );
		imagepng( $gd, $dir . '/outside.png' );
		imagepng( $gd, $dir . '/inner/inside.png' );
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="10" height="10">%s</svg>';
		try {
			file_put_contents( $dir . '/inner/a.svg', sprintf( $svg, '<image href="../outside.png" width="5" height="5"/>' ) );
			file_put_contents( $dir . '/inner/b.svg', sprintf( $svg, '<image xlink:href="inside.png" width="5" height="5"/>' ) );
			$doc = Document::create();
			$doc->addPage()->image( $dir . '/inner/a.svg', 0, 0, 50 );
			$this->assertStringNotContainsString( '/Subtype /Image', $doc->output() );
			$doc = Document::create();
			$doc->addPage()->image( $dir . '/inner/b.svg', 0, 0, 50 );
			$this->assertStringContainsString( '/Subtype /Image', $doc->output() );
		} finally {
			array_map( 'unlink', glob( $dir . '/inner/*' ) ?: [] );
			@unlink( $dir . '/outside.png' );
			@rmdir( $dir . '/inner' );
			@rmdir( $dir );
		}
	}

	public function testHtmlSvgReferencesFollowRendererRoots() : void {
		$dir = sys_get_temp_dir() . '/phppdf-svgh-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir . '/site', 0777, true );
		imagepng( imagecreatetruecolor( 2, 2 ), $dir . '/secret.png' );
		try {
			$html = '<svg width="10" height="10"><image href="' . $dir . '/secret.png" width="5" height="5"/></svg>';
			$opts = HtmlOptions::create()->basePath( $dir . '/site' );
			$this->assertStringNotContainsString( '/Subtype /Image', Document::fromHtml( $html, $opts )->output() );
			$opts = HtmlOptions::create()->basePath( $dir );
			$this->assertStringContainsString( '/Subtype /Image', Document::fromHtml( $html, $opts )->output() );
		} finally {
			@unlink( $dir . '/secret.png' );
			@rmdir( $dir . '/site' );
			@rmdir( $dir );
		}
	}
}
