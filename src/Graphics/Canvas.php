<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Graphics;

use Callismart\PhpPdf\Color;
use Callismart\PhpPdf\Font\FontFace;
use Callismart\PhpPdf\Font\TrueTypeFont;
use Callismart\PhpPdf\Image\Image;
use Callismart\PhpPdf\Text\Bidi;
use Callismart\PhpPdf\Writer\Serializer;

/**
 * Low-level content stream builder.
 *
 * All coordinates are in points with the origin at the TOP-LEFT corner of
 * the page and y growing downwards; the canvas converts to PDF space.
 */
final class Canvas {
	private string $ops = '';
	/** Whether the last thing drawn was plain text whose text object is still open. */
	private bool $textOpen = false;
	/** Font and fill colour operators set in the open text object. */
	private string $textFont = '';
	private string $textFill = '';
	/** @var array<string,true> resource names used by this canvas */
	private array $used = [];
	/** @var list<array{float,float,float}> stack of [fillAlpha, strokeAlpha, groupAlpha] */
	private array $alphaStack = [];
	private float $fillAlpha = 1.0;
	private float $strokeAlpha = 1.0;
	/** Opacity applied to everything drawn (multiplies colour alpha). */
	private float $groupAlpha = 1.0;

	public function __construct(
		private readonly Resources $resources,
		private readonly float $pageHeight,
	) {}

	private static function n( float $v ) : string {
		return Serializer::number( $v );
	}

	private function y( float $y ) : float {
		return $this->pageHeight - $y;
	}

	/** Append operators, first closing a text object left open by text(). */
	private function emit( string $operators ) : void {
		if ( $this->textOpen ) {
			$this->ops .= "ET\n";
			$this->textOpen = false;
		}
		$this->ops .= $operators;
	}

	public function raw( string $operators ) : self {
		$this->emit( rtrim( $operators ) . "\n" );
		return $this;
	}

	public function content() : string {
		$this->emit( '' );
		return $this->ops;
	}

	public function isEmpty() : bool {
		return '' === trim( $this->ops );
	}

	/** @return list<string> */
	public function usedResources() : array {
		return array_keys( $this->used );
	}

	public function use( string $name ) : string {
		$this->used[$name] = true;
		return $name;
	}

	public function pageHeight() : float {
		return $this->pageHeight;
	}

	// ------------------------------------------------------------------
	// State
	// ------------------------------------------------------------------

	public function save() : self {
		$this->alphaStack[] = [$this->fillAlpha, $this->strokeAlpha, $this->groupAlpha];
		$this->emit( "q\n" );
		return $this;
	}

	public function restore() : self {
		[$this->fillAlpha, $this->strokeAlpha, $this->groupAlpha] = array_pop( $this->alphaStack ) ?? [1.0, 1.0, 1.0];
		$this->emit( "Q\n" );
		return $this;
	}

	/**
	 * Set the opacity for everything drawn afterwards (until restore()).
	 * Colour alpha values multiply with it.
	 */
	public function opacity( float $alpha, ?float $stroke = null, ?string $blendMode = null ) : self {
		$this->groupAlpha = max( 0.0, min( 1.0, $alpha ) );
		$this->setAlpha( $this->groupAlpha, $stroke ?? $this->groupAlpha, $blendMode );
		return $this;
	}

	/** Multiply the current opacity (for nested transparent groups). */
	public function multiplyOpacity( float $alpha ) : self {
		return $this->opacity( $this->groupAlpha * $alpha );
	}

	private function setAlpha( float $fill, float $stroke, ?string $blendMode = null ) : void {
		$fill = round( $fill, 3 );
		$stroke = round( $stroke, 3 );
		if ( $fill === $this->fillAlpha && $stroke === $this->strokeAlpha && null === $blendMode ) {
			return;
		}
		$this->fillAlpha = $fill;
		$this->strokeAlpha = $stroke;
		$name = $this->use( $this->resources->state( $fill, $stroke, $blendMode ) );
		$this->emit( "/{$name} gs\n" );
	}

	public function fillColor( Color $c ) : self {
		$this->emit( $c->operator( false ) . "\n" );
		$this->setAlpha( $this->groupAlpha * $c->alpha, $this->strokeAlpha );
		return $this;
	}

	public function strokeColor( Color $c ) : self {
		$this->emit( $c->operator( true ) . "\n" );
		$this->setAlpha( $this->fillAlpha, $this->groupAlpha * $c->alpha );
		return $this;
	}

	public function lineWidth( float $w ) : self {
		$this->emit( self::n( $w ) . " w\n" );
		return $this;
	}

	/** @param 'butt'|'round'|'square' $cap */
	public function lineCap( string $cap ) : self {
		$this->emit( match ( $cap ) {
			'round' => 1, 'square' => 2, default => 0
		} . " J\n" );
		return $this;
	}

	/** @param 'miter'|'round'|'bevel' $join */
	public function lineJoin( string $join ) : self {
		$this->emit( match ( $join ) {
			'round' => 1, 'bevel' => 2, default => 0
		} . " j\n" );
		return $this;
	}

	public function miterLimit( float $limit ) : self {
		$this->emit( self::n( max( 1.0, $limit ) ) . " M\n" );
		return $this;
	}

	/** @param list<float> $pattern empty for solid lines */
	public function dash( array $pattern = [], float $phase = 0 ) : self {
		$this->emit( '[' . implode( ' ', array_map( self::n( ... ), $pattern ) ) . '] ' . self::n( $phase ) . " d\n" );
		return $this;
	}

	/** Concatenate a matrix given in PDF space. */
	public function transform( float $a, float $b, float $c, float $d, float $e, float $f ) : self {
		$this->emit( implode( ' ', array_map( self::n( ... ), [$a, $b, $c, $d, $e, $f] ) ) . " cm\n" );
		return $this;
	}

	/**
	 * Concatenate a matrix given in this canvas's top-left coordinates
	 * (y down), as CSS and SVG express them: x' = a·x + c·y + e,
	 * y' = b·x + d·y + f.
	 */
	public function transformTopLeft( float $a, float $b, float $c, float $d, float $e, float $f ) : self {
		$h = $this->pageHeight;
		return $this->transform( $a, -$b, -$c, $d, $c * $h + $e, $h - $d * $h - $f );
	}

	/** Rotate counter-clockwise by $degrees around the point (x, y). */
	public function rotate( float $degrees, float $x, float $y ) : self {
		$r = deg2rad( $degrees );
		$cos = cos( $r );
		$sin = sin( $r );
		$py = $this->y( $y );
		return $this->transform( $cos, $sin, -$sin, $cos, $x - $x * $cos + $py * $sin, $py - $x * $sin - $py * $cos );
	}

	public function translate( float $dx, float $dy ) : self {
		return $this->transform( 1, 0, 0, 1, $dx, -$dy );
	}

	/** Scale around the point (x, y). */
	public function scale( float $sx, float $sy, float $x = 0, float $y = 0 ) : self {
		$py = $this->y( $y );
		return $this->transform( $sx, 0, 0, $sy, $x - $x * $sx, $py - $py * $sy );
	}

	// ------------------------------------------------------------------
	// Paths
	// ------------------------------------------------------------------

	public function moveTo( float $x, float $y ) : self {
		$this->emit( self::n( $x ) . ' ' . self::n( $this->y( $y ) ) . " m\n" );
		return $this;
	}

	public function lineTo( float $x, float $y ) : self {
		$this->emit( self::n( $x ) . ' ' . self::n( $this->y( $y ) ) . " l\n" );
		return $this;
	}

	public function curveTo( float $x1, float $y1, float $x2, float $y2, float $x3, float $y3 ) : self {
		$this->emit( implode( ' ', [
			self::n( $x1 ), self::n( $this->y( $y1 ) ), self::n( $x2 ), self::n( $this->y( $y2 ) ), self::n( $x3 ), self::n( $this->y( $y3 ) ),
		] ) . " c\n" );
		return $this;
	}

	public function closePath() : self {
		$this->emit( "h\n" );
		return $this;
	}

	public function rect( float $x, float $y, float $w, float $h ) : self {
		$this->emit( self::n( $x ) . ' ' . self::n( $this->y( $y + $h ) ) . ' ' . self::n( $w ) . ' ' . self::n( $h ) . " re\n" );
		return $this;
	}

	/**
	 * Rectangle with rounded corners.
	 *
	 * @param float|array{0:float|array{float,float},1:float|array{float,float},2:float|array{float,float},3:float|array{float,float}} $radii
	 *        one radius, or [top-left, top-right, bottom-right, bottom-left], each a radius or [rx, ry]
	 */
	public function roundedRect( float $x, float $y, float $w, float $h, float|array $radii ) : self {
		$r = is_array( $radii ) ? $radii : [$radii, $radii, $radii, $radii];
		$r = array_map( fn ( $v ) => is_array( $v ) ? [(float) $v[0], (float) $v[1]] : [(float) $v, (float) $v], $r );
		// Scale radii down if they overlap (CSS rule).
		$f = 1.0;
		foreach ( [[$r[0][0] + $r[1][0], $w], [$r[3][0] + $r[2][0], $w], [$r[0][1] + $r[3][1], $h], [$r[1][1] + $r[2][1], $h]] as [$sum, $len] ) {
			if ( $sum > $len && $sum > 0 ) {
				$f = min( $f, $len / $sum );
			}
		}
		$r = array_map( fn ( $v ) => [max( 0, $v[0] * $f ), max( 0, $v[1] * $f )], $r );
		if ( $r === [[0, 0], [0, 0], [0, 0], [0, 0]] || max( array_merge( ...$r ) ) <= 0 ) {
			return $this->rect( $x, $y, $w, $h );
		}
		$k = 0.5522847498;
		[$tl, $tr, $br, $bl] = $r;
		$this->moveTo( $x + $tl[0], $y );
		$this->lineTo( $x + $w - $tr[0], $y );
		if ( $tr[0] > 0 || $tr[1] > 0 ) {
			$this->curveTo( $x + $w - $tr[0] + $tr[0] * $k, $y, $x + $w, $y + $tr[1] - $tr[1] * $k, $x + $w, $y + $tr[1] );
		}
		$this->lineTo( $x + $w, $y + $h - $br[1] );
		if ( $br[0] > 0 || $br[1] > 0 ) {
			$this->curveTo( $x + $w, $y + $h - $br[1] + $br[1] * $k, $x + $w - $br[0] + $br[0] * $k, $y + $h, $x + $w - $br[0], $y + $h );
		}
		$this->lineTo( $x + $bl[0], $y + $h );
		if ( $bl[0] > 0 || $bl[1] > 0 ) {
			$this->curveTo( $x + $bl[0] - $bl[0] * $k, $y + $h, $x, $y + $h - $bl[1] + $bl[1] * $k, $x, $y + $h - $bl[1] );
		}
		$this->lineTo( $x, $y + $tl[1] );
		if ( $tl[0] > 0 || $tl[1] > 0 ) {
			$this->curveTo( $x, $y + $tl[1] - $tl[1] * $k, $x + $tl[0] - $tl[0] * $k, $y, $x + $tl[0], $y );
		}
		return $this->closePath();
	}

	public function ellipse( float $cx, float $cy, float $rx, float $ry ) : self {
		$k = 0.5522847498;
		$this->moveTo( $cx + $rx, $cy );
		$this->curveTo( $cx + $rx, $cy + $ry * $k, $cx + $rx * $k, $cy + $ry, $cx, $cy + $ry );
		$this->curveTo( $cx - $rx * $k, $cy + $ry, $cx - $rx, $cy + $ry * $k, $cx - $rx, $cy );
		$this->curveTo( $cx - $rx, $cy - $ry * $k, $cx - $rx * $k, $cy - $ry, $cx, $cy - $ry );
		$this->curveTo( $cx + $rx * $k, $cy - $ry, $cx + $rx, $cy - $ry * $k, $cx + $rx, $cy );
		return $this->closePath();
	}

	public function circle( float $cx, float $cy, float $r ) : self {
		return $this->ellipse( $cx, $cy, $r, $r );
	}

	/** @param list<array{float,float}> $points */
	public function polygon( array $points, bool $close = true ) : self {
		foreach ( array_values( $points ) as $i => [$x, $y] ) {
			0 === $i ? $this->moveTo( $x, $y ) : $this->lineTo( $x, $y );
		}
		return $close ? $this->closePath() : $this;
	}

	public function fill( bool $evenOdd = false ) : self {
		$this->emit( ( $evenOdd ? 'f*' : 'f' ) . "\n" );
		return $this;
	}

	public function stroke() : self {
		$this->emit( "S\n" );
		return $this;
	}

	public function fillAndStroke( bool $evenOdd = false ) : self {
		$this->emit( ( $evenOdd ? 'B*' : 'B' ) . "\n" );
		return $this;
	}

	/** Intersect the clipping region with the current path. */
	public function clip( bool $evenOdd = false ) : self {
		$this->emit( ( $evenOdd ? 'W*' : 'W' ) . " n\n" );
		return $this;
	}

	public function endPath() : self {
		$this->emit( "n\n" );
		return $this;
	}

	// ------------------------------------------------------------------
	// Text
	// ------------------------------------------------------------------

	/**
	 * Draw a single line of text with its baseline at $baseline.
	 *
	 * Text is given in logical order. With $rtl null, right-to-left text
	 * is reordered with the Unicode bidirectional algorithm; true or false
	 * draws one run in that direction (already resolved by the caller).
	 * Arabic, Hebrew and other complex scripts are shaped with the font's
	 * OpenType tables.
	 */
	public function text(
		float $x,
		float $baseline,
		string $text,
		FontFace $face,
		float $size,
		?Color $color = null,
		float $letterSpacing = 0.0,
		float $horizontalScale = 100.0,
		?bool $rtl = null,
		float $wordSpacing = 0.0,
	) : self {
		if ( '' === $text ) {
			return $this;
		}
		if ( null === $rtl ) {
			if ( ! Bidi::hasRtl( $text ) ) {
				$rtl = false;
			} else {
				foreach ( Bidi::visualRuns( $text ) as $run ) {
					$this->text( $x, $baseline, $run['text'], $face, $size, $color, $letterSpacing, $horizontalScale, 1 === $run['level'] % 2 );
					$x += $face->width( $run['text'], $size, $letterSpacing ) * $horizontalScale / 100;
				}
				return $this;
			}
		}
		$shaped = $face->shapes( $text ) || ( $rtl && $face->font instanceof TrueTypeFont );
		$name = $this->use( $this->resources->font( $face->font ) );
		$font = "/{$name} " . self::n( $size ) . " Tf\n";
		$fill = null !== $color ? $color->operator( false ) . "\n" : '';
		$ops = '';
		$skew = $face->syntheticItalic ? 0.21 : 0;
		if ( $shaped ) {
			$letterSpacing = 0.0; // spacing would break joins and mark positions
		}
		if ( $face->syntheticBold ) {
			$ops .= "2 Tr\n" . self::n( $size * 0.03 ) . " w\n";
			if ( null !== $color ) {
				$ops .= $color->operator( true ) . "\n";
			}
			if ( ! $shaped ) {
				$letterSpacing += $size * 0.02;
			}
		}
		if ( 0.0 != $letterSpacing ) {
			$ops .= self::n( $letterSpacing ) . " Tc\n";
		}
		if ( 100.0 != $horizontalScale ) {
			$ops .= self::n( $horizontalScale ) . " Tz\n";
		}
		$ops .= '1 0 ' . self::n( $skew ) . ' 1 ' . self::n( $x ) . ' ' . self::n( $this->y( $baseline ) ) . " Tm\n";
		if ( $shaped ) {
			/** @var TrueTypeFont $ttf */
			$ttf = $face->font;
			$ops .= $ttf->showShaped( $text, $rtl, $size );
		} elseif ( 0.0 != $wordSpacing && ! $rtl && str_contains( $text, ' ' ) ) {
			$ops .= $this->spacedWords( $text, $face, $size, $wordSpacing * 100 / $horizontalScale );
		} else {
			$encoded = $face->font->encode( $rtl ? self::reverse( Bidi::mirrorString( $text ) ) : $text );
			$ops .= $encoded . ( '[' === $encoded[0] ? " TJ\n" : " Tj\n" );
		}
		$this->setAlpha( $this->groupAlpha * ( $color?->alpha ?? 1.0 ), $this->groupAlpha * ( $color?->alpha ?? 1.0 ) );
		// Tr, Tc, Tw, Tz, line width and stroke colour belong to the
		// graphics state and outlive ET, so isolate them from what follows.
		if ( $face->syntheticBold || 0.0 != $letterSpacing || 100.0 != $horizontalScale || 0.0 != $wordSpacing ) {
			$this->emit( "q\nBT\n" . $font . $fill . $ops . "ET\nQ\n" );
			return $this;
		}
		// Plain text continues the text object of the text drawn just
		// before it, if nothing came between, setting only what changed.
		if ( ! $this->textOpen ) {
			$this->emit( "BT\n" );
			$this->textOpen = true;
			$this->textFont = $this->textFill = '';
		}
		if ( $font !== $this->textFont ) {
			$this->ops .= $font;
			$this->textFont = $font;
		}
		if ( '' !== $fill && $fill !== $this->textFill ) {
			$this->ops .= $fill;
			$this->textFill = $fill;
		}
		$this->ops .= $ops;
		return $this;
	}

	/**
	 * Show text with extra space after each space character, as one
	 * operation: Tw for single-byte fonts, and for the two-byte encoding of
	 * embedded fonts (which Tw does not affect) a TJ array with an offset
	 * after each space.
	 */
	private function spacedWords( string $text, FontFace $face, float $size, float $spacing ) : string {
		if ( ! $face->font instanceof TrueTypeFont ) {
			return self::n( $spacing ) . " Tw\n" . $face->font->encode( $text ) . " Tj\n";
		}
		$offset = self::n( -$spacing * 1000 / $size );
		$words = explode( ' ', $text );
		$last = count( $words ) - 1;
		$items = [];
		foreach ( $words as $i => $word ) {
			$encoded = $face->font->encode( $i < $last ? $word . ' ' : $word );
			$items[] = '[' === $encoded[0] ? substr( $encoded, 1, -1 ) : $encoded;
			if ( $i < $last ) {
				$items[] = $offset;
			}
		}
		return '[' . implode( ' ', $items ) . "] TJ\n";
	}

	private static function reverse( string $text ) : string {
		return implode( '', array_reverse( mb_str_split( $text, 1, 'UTF-8' ) ) );
	}

	// ------------------------------------------------------------------
	// Images & shadings
	// ------------------------------------------------------------------

	public function image( Image $image, float $x, float $y, float $w, float $h ) : self {
		$name = $this->use( $this->resources->image( $image ) );
		$this->setAlpha( $this->groupAlpha, $this->strokeAlpha );
		$this->emit( "q\n" . self::n( $w ) . ' 0 0 ' . self::n( $h ) . ' ' . self::n( $x ) . ' ' . self::n( $this->y( $y + $h ) ) . " cm\n/{$name} Do\nQ\n" );
		return $this;
	}

	/**
	 * Fill the rectangle (optionally clipped to an already defined path) with a gradient.
	 * Call inside save()/restore() when combining with a custom clip.
	 */
	public function gradient( Gradient $g, float $x, float $y, float $w, float $h, bool $clipRect = true ) : self {
		$this->save();
		if ( $clipRect ) {
			$this->rect( $x, $y, $w, $h )->clip();
		}
		if ( 'linear' === $g->type ) {
			// CSS gradient line: length chosen so corners get the end colours.
			$a = deg2rad( $g->angle );
			$dx = sin( $a );
			$dy = -cos( $a ); // in y-up space
			$len = abs( $w * sin( $a ) ) + abs( $h * cos( $a ) );
			$cx = $x + $w / 2;
			$cy = $this->y( $y + $h / 2 );
			$coords = [$cx - $dx * $len / 2, $cy - $dy * $len / 2, $cx + $dx * $len / 2, $cy + $dy * $len / 2];
		} else {
			$cx = $x + $w / 2;
			$cy = $this->y( $y + $h / 2 );
			$r = sqrt( ( $w / 2 ) ** 2 + ( $h / 2 ) ** 2 );
			$coords = [$cx, $cy, 0, $cx, $cy, $r];
		}
		$name = $this->use( $this->resources->shading( $g->shading( array_map( 'floatval', $coords ) ) ) );
		$this->setAlpha( $this->groupAlpha, $this->strokeAlpha );
		$this->emit( "/{$name} sh\n" );
		return $this->restore();
	}

	/**
	 * Paint a gradient over the current clipping area with its geometry
	 * given in this canvas's top-left coordinates (after any transform):
	 * [x1, y1, x2, y2] for linear gradients, [fx, fy, fr, cx, cy, r] for
	 * radial ones, where the f-circle is where the gradient starts.
	 *
	 * @param list<float> $coords
	 */
	public function shade( Gradient $g, array $coords ) : self {
		$c = array_map( 'floatval', $coords );
		$pdf = 'linear' === $g->type
			? [$c[0], $this->y( $c[1] ), $c[2], $this->y( $c[3] )]
			: [$c[0], $this->y( $c[1] ), max( 0.0, $c[2] ), $c[3], $this->y( $c[4] ), max( 0.0, $c[5] )];
		$name = $this->use( $this->resources->shading( $g->shading( $pdf ) ) );
		$this->setAlpha( $this->groupAlpha, $this->strokeAlpha );
		$this->emit( "/{$name} sh\n" );
		return $this;
	}
}
