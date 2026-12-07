<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Compression\Brotli;
use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Font\TrueTypeFont;
use Callismart\PhpPdf\Font\Woff;
use Callismart\PhpPdf\Html\HtmlOptions;

final class WoffTest extends TestCase {
	private const FONTS = __DIR__ . '/fixtures/fonts/';
	private const BROTLI = __DIR__ . '/fixtures/brotli/';

	public function testBrotliMatchesReferenceEncoder() : void {
		$expected = file_get_contents( self::BROTLI . 'readme.txt' );
		$files = glob( self::BROTLI . '*.br' ) ?: [];
		$this->assertNotEmpty( $files );
		foreach ( $files as $file ) {
			$this->assertSame( $expected, Brotli::decompress( file_get_contents( $file ) ), basename( $file ) );
		}
	}

	public function testBrotliSmallStreams() : void {
		$this->assertSame( '', Brotli::decompress( "\x06" ) );            // empty, 16-bit window
		$this->assertSame( '', Brotli::decompress( "\x3b" ) );            // empty, 22-bit window
		$this->assertSame( 'a', Brotli::decompress( "\x0b\x00\x80\x61\x03" ) ); // one uncompressed byte
	}

	public function testBrotliRejectsCorruptData() : void {
		$data = file_get_contents( self::BROTLI . 'readme-q11-w22-m1.br' );
		$failures = 0;
		mt_srand( 42 );
		for ( $i = 0; $i < 40; $i++ ) {
			$broken = 0 === $i % 2 ? substr( $data, 0, mt_rand( 1, strlen( $data ) - 1 ) ) : $data;
			if ( 1 === $i % 2 ) {
				$p = mt_rand( 0, strlen( $broken ) - 1 );
				$broken[$p] = chr( ord( $broken[$p] ) ^ 0x10 );
			}
			try {
				Brotli::decompress( $broken );
			} catch ( PdfException ) {
				$failures++;
			}
		}
		$this->assertGreaterThan( 20, $failures ); // corrupt input throws instead of hanging or erroring
	}

	public function testBrotliOutputLimit() : void {
		$this->expectException( PdfException::class );
		Brotli::decompress( file_get_contents( self::BROTLI . 'readme-q5-w16-m0.br' ), 1000 );
	}

	public function testWoffUnpacksToTheOriginalTables() : void {
		$ttf = self::tables( file_get_contents( self::FONTS . 'DejaVuSans-subset.ttf' ) );
		$woff = self::tables( Woff::toSfnt( file_get_contents( self::FONTS . 'DejaVuSans-subset.woff' ) ) );
		$this->assertSame( $ttf, $woff );
	}

	public function testWoff2RebuildsGlyphsAndMetrics() : void {
		$ttf = self::tables( file_get_contents( self::FONTS . 'DejaVuSans-subset.ttf' ) );
		foreach ( ['DejaVuSans-subset.woff2', 'DejaVuSans-subset-hmtx.woff2'] as $file ) {
			$out = self::tables( Woff::toSfnt( file_get_contents( self::FONTS . $file ) ) );
			$this->assertSame( array_keys( $ttf ), array_keys( $out ), $file );
			foreach ( $ttf as $tag => $data ) {
				if ( in_array( $tag, ['glyf', 'loca', 'head'], true ) ) {
					continue; // re-encoded; compared below
				}
				$this->assertSame( $data, $out[$tag], "{$file}: {$tag}" );
			}
			$this->assertSame( self::glyphs( $ttf ), self::glyphs( $out ), $file );
		}
	}

	public function testWoffFontsMeasureLikeTheTtf() : void {
		$text = 'Hamburgefonstiv ÄÖÜ €→✓';
		$ttf = TrueTypeFont::fromFile( self::FONTS . 'DejaVuSans-subset.ttf' );
		foreach ( ['DejaVuSans-subset.woff', 'DejaVuSans-subset.woff2', 'DejaVuSans-subset-hmtx.woff2'] as $file ) {
			$font = TrueTypeFont::fromFile( self::FONTS . $file );
			$this->assertSame( $ttf->postScriptName(), $font->postScriptName() );
			$this->assertEqualsWithDelta( $ttf->stringWidth( $text, 12 ), $font->stringWidth( $text, 12 ), 1e-9, $file );
		}
	}

	public function testFontFaceWithWoff2() : void {
		$html = '<style>@font-face { font-family: Web; src: url("DejaVuSans-subset.woff2") format("woff2") }'
			. ' p { font-family: Web }</style><p>Web font → ✓</p>';
		$pdf = Document::fromHtml( $html, HtmlOptions::create()->basePath( self::FONTS ) )->output();
		$this->assertValidPdf( $pdf );
		$this->assertMatchesRegularExpression( '#/BaseFont /[A-Z]{6}\+DejaVuSans#', $pdf );
		$text = $this->pdftotext( $pdf );
		if ( null !== $text ) {
			$this->assertStringContainsString( 'Web font → ✓', $text );
		}
	}

	public function testRegisterWoffFont() : void {
		$doc = Document::create();
		$doc->registerFont( 'Web', self::FONTS . 'DejaVuSans-subset.woff' );
		$doc->addPage()->font( 'Web', 12 )->text( 10, 10, 'Ünïcode' );
		$this->assertStringContainsString( 'DejaVuSans', $doc->output() );
	}

	public function testInvalidWoffThrows() : void {
		$this->expectException( PdfException::class );
		TrueTypeFont::fromString( 'wOF2' . str_repeat( "\0", 60 ) );
	}

	/**
	 * @return array<string,string> tag => table data
	 */
	private static function tables( string $sfnt ) : array {
		$n = unpack( 'n', $sfnt, 4 )[1];
		$tables = [];
		for ( $i = 0; $i < $n; $i++ ) {
			$e = unpack( 'a4tag/Nsum/Noffset/Nlength', $sfnt, 12 + 16 * $i );
			$tables[$e['tag']] = substr( $sfnt, $e['offset'], $e['length'] );
		}
		ksort( $tables );
		return $tables;
	}

	/**
	 * Glyph outlines decoded from glyf/loca: contours, bounding box,
	 * contour ends, instructions and absolute points, or the raw bytes of
	 * composite glyphs.
	 *
	 * @param array<string,string> $t
	 * @return list<mixed>
	 */
	private static function glyphs( array $t ) : array {
		$long = 1 === unpack( 'n', $t['head'], 50 )[1];
		$count = unpack( 'n', $t['maxp'], 4 )[1];
		$offsets = array_values( unpack( ( $long ? 'N' : 'n' ) . ( $count + 1 ), $t['loca'] ) );
		if ( ! $long ) {
			$offsets = array_map( static fn ( int $o ) : int => $o * 2, $offsets );
		}
		$glyphs = [];
		for ( $g = 0; $g < $count; $g++ ) {
			$data = substr( $t['glyf'], $offsets[$g], $offsets[$g + 1] - $offsets[$g] );
			if ( '' === $data ) {
				$glyphs[] = null;
				continue;
			}
			$head = array_values( unpack( 'n5', $data ) );
			$contours = $head[0] >= 0x8000 ? $head[0] - 0x10000 : $head[0];
			if ( $contours < 0 ) {
				$glyphs[] = rtrim( $data, "\0" );
				continue;
			}
			$p = 10;
			$ends = array_values( unpack( "n{$contours}", $data, $p ) );
			$p += 2 * $contours;
			$il = unpack( 'n', $data, $p )[1];
			$instructions = substr( $data, $p + 2, $il );
			$p += 2 + $il;
			$points = end( $ends ) + 1;
			$flags = [];
			while ( count( $flags ) < $points ) {
				$f = ord( $data[$p++] );
				$flags[] = $f;
				if ( $f & 8 ) {
					for ( $r = ord( $data[$p++] ); $r > 0; $r-- ) {
						$flags[] = $f;
					}
				}
			}
			$coords = [[], []];
			foreach ( [[0x02, 0x10], [0x04, 0x20]] as $axis => [$short, $same] ) {
				$v = 0;
				foreach ( $flags as $f ) {
					if ( $f & $short ) {
						$v += ( $f & $same ? 1 : -1 ) * ord( $data[$p++] );
					} elseif ( ! ( $f & $same ) ) {
						$d = unpack( 'n', $data, $p )[1];
						$v += $d >= 0x8000 ? $d - 0x10000 : $d;
						$p += 2;
					}
					$coords[$axis][] = $v;
				}
			}
			$glyphs[] = [$contours, array_slice( $head, 1 ), $ends, $instructions, array_map( static fn ( int $f ) : int => $f & 1, $flags ), $coords];
		}
		return $glyphs;
	}
}
