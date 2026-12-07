<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Html\Css\CssParser;
use Callismart\PhpPdf\Html\Css\Selector;
use Callismart\PhpPdf\Html\Css\Shorthands;
use Callismart\PhpPdf\Html\Css\StyleResolver;
use Callismart\PhpPdf\Html\Css\Value;

final class CssTest extends TestCase {
	private function dom( string $html ) : \DOMDocument {
		$d = new \DOMDocument();
		@$d->loadHTML( '<?xml encoding="UTF-8">' . $html );
		return $d;
	}

	public function testParserHandlesMediaFontFaceAndPage() : void {
		$css = '/* c */ a{color:red} @media screen { b { color: blue } } @media print { i { color: green } }
            @font-face { font-family: X; src: url("x.ttf"); } @page { size: A5; margin: 1cm; @bottom-center { content: counter(page) } }
            .u { background: url(data:image/png;base64,AAA=) }';
		$sheet = ( new CssParser( 'print' ) )->parse( $css );
		$selectors = array_map( fn ( $r ) => $r['selector']->text, $sheet->rules );
		$this->assertSame( ['a', 'i', '.u'], $selectors );
		$this->assertSame( 'X', $sheet->fontFaces[0]['font-family'] );
		$this->assertSame( 'counter(page)', $sheet->pageRules[0]['margins']['bottom-center'][0][1] );
		$this->assertSame( 'url(data:image/png;base64,AAA=)', $sheet->rules[2]['declarations'][0][1] );
	}

	public function testSelectorMatching() : void {
		$d = $this->dom( '<div id="m" class="a b"><p>1</p><p class="x" data-k="hello-world">2</p><span>3</span><p>4</p></div>' );
		$ps = $d->getElementsByTagName( 'p' );
		$match = fn ( string $sel, \DOMElement $el ) => Selector::parse( $sel )->matches( $el );
		$this->assertTrue( $match( '#m > p:first-child', $ps->item( 0 ) ) );
		$this->assertTrue( $match( 'div.a.b p.x', $ps->item( 1 ) ) );
		$this->assertTrue( $match( 'p[data-k^=hello]', $ps->item( 1 ) ) );
		$this->assertTrue( $match( 'p[data-k|=hello]', $ps->item( 1 ) ) );
		$this->assertTrue( $match( 'p:nth-child(2n+1)', $ps->item( 0 ) ) );
		$this->assertTrue( $match( 'span + p', $ps->item( 2 ) ) );
		$this->assertTrue( $match( 'p.x ~ p', $ps->item( 2 ) ) );
		$this->assertTrue( $match( 'p:last-of-type', $ps->item( 2 ) ) );
		$this->assertTrue( $match( 'p:not(.x)', $ps->item( 0 ) ) );
		$this->assertFalse( $match( 'p:not(.x)', $ps->item( 1 ) ) );
		$this->assertTrue( $match( ':is(span, p.x)', $ps->item( 1 ) ) );
		$this->assertTrue( $match( 'div:has(span)', $d->getElementById( 'm' ) ) );
		$this->assertFalse( $match( 'p:hover', $ps->item( 0 ) ) );
	}

	public function testSpecificity() : void {
		$this->assertSame( 1000000, Selector::parse( '#a' )->specificity );
		$this->assertSame( 2001, Selector::parse( 'p.a.b' )->specificity );
		$this->assertSame( 1, Selector::parse( ':where(.a) p' )->specificity );
		$this->assertSame( 1001, Selector::parse( 'p:not(.a)' )->specificity );
	}

	public function testLengthsAndCalc() : void {
		$this->assertEqualsWithDelta( 12.0, Value::toPoints( '16px', 10, 12 ), 0.001 );
		$this->assertEqualsWithDelta( 72.0, Value::toPoints( '1in', 10, 12 ), 0.001 );
		$this->assertEqualsWithDelta( 20.0, Value::toPoints( '2em', 10, 12 ), 0.001 );
		$this->assertEqualsWithDelta( 24.0, Value::toPoints( '2rem', 10, 12 ), 0.001 );
		$this->assertEqualsWithDelta( 50.0, Value::toPoints( '50%', 10, 12, 100 ), 0.001 );
		$this->assertEqualsWithDelta( 80.0, Value::toPoints( 'calc(100% - 20pt)', 10, 12, 100 ), 0.001 );
		$this->assertEqualsWithDelta( 35.0, Value::toPoints( 'calc((10pt + 4pt) * 2.5)', 10, 12 ), 0.001 );
		$this->assertEqualsWithDelta( 30.0, Value::toPoints( 'min(30pt, 50%)', 10, 12, 100 ), 0.001 );
		$this->assertEqualsWithDelta( 40.0, Value::toPoints( 'clamp(40pt, 10%, 90pt)', 10, 12, 100 ), 0.001 );
		$this->assertNull( Value::toPoints( 'auto', 10, 12 ) );
	}

	public function testShorthands() : void {
		$this->assertSame( ['margin-top' => '1px', 'margin-right' => '2px', 'margin-bottom' => '3px', 'margin-left' => '2px'], Shorthands::expand( 'margin', '1px 2px 3px' ) );
		$b = Shorthands::expand( 'border', '2px dashed #f00' );
		$this->assertSame( 'dashed', $b['border-left-style'] );
		$this->assertSame( '#f00', $b['border-top-color'] );
		$f = Shorthands::expand( 'font', 'italic bold 12px/1.5 "Open Sans", sans-serif' );
		$this->assertSame( ['font-style' => 'italic', 'font-weight' => 'bold', 'font-size' => '12px', 'line-height' => '1.5', 'font-family' => '"Open Sans", sans-serif'], $f );
		$flex = Shorthands::expand( 'flex', '1' );
		$this->assertSame( ['flex-grow' => '1', 'flex-shrink' => '1', 'flex-basis' => '0%'], $flex );
		$bg = Shorthands::expand( 'background', 'url(a.png) center / cover no-repeat #eee' );
		$this->assertSame( '#eee', $bg['background-color'] );
		$this->assertSame( 'cover', $bg['background-size'] );
		$this->assertSame( 'no-repeat', $bg['background-repeat'] );
	}

	public function testCascadeVariablesAndInheritance() : void {
		$d = $this->dom( '<html><body><div id="a" style="color: var(--c)"><p class="t">x</p></div></body></html>' );
		$author = ( new CssParser() )->parse( ':root { --c: rgb(1 2 3); --pad: 4px } p { color: blue !important; padding: var(--pad) var(--missing, 8px) } .t { color: red } div { font-size: 20px; line-height: 1.5em }' );
		$ua = ( new CssParser() )->parse( 'p { margin: 1em 0 }' );
		$r = new StyleResolver( $ua, $author );
		$html = $d->documentElement;
		$sh = $r->compute( $html, null );
		$body = $d->getElementsByTagName( 'body' )->item( 0 );
		$sb = $r->compute( $body, $sh );
		$div = $d->getElementById( 'a' );
		$sd = $r->compute( $div, $sb );
		$p = $d->getElementsByTagName( 'p' )->item( 0 );
		$sp = $r->compute( $p, $sd );
		$this->assertSame( 'rgb(1 2 3)', $sd->get( 'color' ) );
		$this->assertSame( 'blue', $sp->get( 'color' ) );
		$this->assertSame( '4px', $sp->get( 'padding-top' ) );
		$this->assertSame( '8px', $sp->get( 'padding-right' ) );
		$this->assertEqualsWithDelta( 15.0, $sp->fontSize, 0.01 );
		// line-height in em is inherited as an absolute value
		$this->assertEqualsWithDelta( 22.5, $sp->lineHeight(), 0.01 );
		$this->assertEqualsWithDelta( 15.0, $sp->length( 'margin-top' ), 0.01 );
	}

	/** @param array{float,float,float,float,float,float} $m @return array{float,float} */
	private static function apply( array $m, float $x, float $y ) : array {
		return [round( $m[0] * $x + $m[2] * $y + $m[4], 6 ), round( $m[1] * $x + $m[3] * $y + $m[5], 6 )];
	}

	public function testTransformMatrices() : void {
		$style = static function ( string $transform, string $origin = '' ) : \Callismart\PhpPdf\Html\Css\ComputedStyle {
			$props = ['transform' => $transform];
			if ( '' !== $origin ) {
				$props['transform-origin'] = $origin;
			}
			return new \Callismart\PhpPdf\Html\Css\ComputedStyle( $props, 12.0, 12.0 );
		};
		$T = \Callismart\PhpPdf\Html\Css\Transform::class;
		$this->assertNull( $T::matrix( $style( 'none' ), 0, 0, 100, 50 ) );
		$this->assertNull( $T::matrix( $style( 'rotate(0deg)' ), 0, 0, 100, 50 ) );

		// rotate 90° clockwise (y down) about the centre (50, 25): the top-right corner ends bottom-centre
		$m = $T::matrix( $style( 'rotate(90deg)' ), 0, 0, 100, 50 );
		$this->assertSame( [75.0, 75.0], self::apply( $m, 100, 0 ) );
		$this->assertSame( [50.0, 25.0], self::apply( $m, 50, 25 ) );

		// translate then rotate: the rightmost function applies first (10px = 7.5pt)
		$m = $T::matrix( $style( 'translate(10px, 0) rotate(90deg)', 'left top' ), 0, 0, 100, 50 );
		$this->assertSame( [7.5, 0.0], self::apply( $m, 0, 0 ) );
		$this->assertSame( [7.5, 10.0], self::apply( $m, 10, 0 ) );

		// percentages refer to the box, origin offsets by the box position
		$m = $T::matrix( $style( 'translateX(50%) scale(2)', '0 0' ), 20, 30, 100, 50 );
		$this->assertSame( [70.0, 30.0], self::apply( $m, 20, 30 ) );
		$this->assertSame( [90.0, 30.0], self::apply( $m, 30, 30 ) );

		$this->assertEqualsWithDelta( M_PI / 2, $T::angle( '0.25turn' ), 1e-9 );
		$this->assertEqualsWithDelta( M_PI, $T::angle( '200grad' ), 1e-9 );
		$this->assertEqualsWithDelta( 1.0, $T::angle( '1rad' ), 1e-9 );
	}
}
