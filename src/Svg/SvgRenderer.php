<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Svg;

use Callismart\PhpPdf\Color;
use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Font\FontManager;
use Callismart\PhpPdf\Graphics\Canvas;
use Callismart\PhpPdf\Graphics\Gradient;
use Callismart\PhpPdf\Html\Css\CssParser;
use Callismart\PhpPdf\Html\Css\Shorthands;
use Callismart\PhpPdf\Html\Css\Selector;
use Callismart\PhpPdf\Html\Css\Transform;
use Callismart\PhpPdf\Image\Image;
use Callismart\PhpPdf\Page;

/**
 * Draws an SvgImage onto a Canvas.
 *
 * Coordinates stay in SVG user units: the viewBox mapping and every
 * transform attribute are concatenated onto the canvas, so stroke widths,
 * font sizes and gradients scale like in a browser.
 *
 * @internal used by SvgImage
 */
final class SvgRenderer {
	private const MAX_DEPTH = 64;

	/** Properties inherited from the parent element. */
	private const INHERITED = [
		'fill' => true, 'fill-opacity' => true, 'fill-rule' => true, 'stroke' => true, 'stroke-width' => true,
		'stroke-opacity' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'stroke-miterlimit' => true,
		'stroke-dasharray' => true, 'stroke-dashoffset' => true, 'font-family' => true, 'font-size' => true,
		'font-weight' => true, 'font-style' => true, 'text-anchor' => true, 'color' => true, 'visibility' => true,
		'clip-rule' => true, 'letter-spacing' => true, 'dominant-baseline' => true, 'xml:space' => true,
	];

	/** Properties settable as presentation attributes. */
	private const PRESENTATION = [
		'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-opacity', 'stroke-linecap',
		'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset', 'font-family', 'font-size',
		'font-weight', 'font-style', 'text-anchor', 'color', 'visibility', 'clip-rule', 'letter-spacing',
		'dominant-baseline', 'opacity', 'display', 'clip-path', 'stop-color', 'stop-opacity', 'overflow',
	];

	private const ROOT_STYLE = [
		'fill' => 'black', 'stroke' => 'none', 'stroke-width' => '1', 'fill-opacity' => '1', 'stroke-opacity' => '1',
		'fill-rule' => 'nonzero', 'stroke-linecap' => 'butt', 'stroke-linejoin' => 'miter', 'stroke-miterlimit' => '4',
		'stroke-dasharray' => 'none', 'stroke-dashoffset' => '0', 'font-family' => 'serif', 'font-size' => '16',
		'font-weight' => 'normal', 'font-style' => 'normal', 'text-anchor' => 'start', 'color' => 'black',
		'visibility' => 'visible', 'clip-rule' => 'nonzero', 'letter-spacing' => '0', 'dominant-baseline' => 'auto',
	];

	/** @var array<string,\DOMElement> */
	private array $ids = [];

	/** @var list<array{selector:Selector,declarations:list<array{string,string,bool}>,order:int}> */
	private array $rules = [];

	/** @var list<array{float,float}> viewport sizes for percentages */
	private array $viewports = [];

	private int $depth = 0;

	/** @var array<string,true> ids being expanded by <use> (cycle guard) */
	private array $using = [];

	/** @param \Closure(string $href): ?string|null $loader */
	public function __construct(
		private readonly SvgImage $svg,
		private readonly Canvas $c,
		private readonly FontManager $fonts,
		private readonly ?\Closure $loader,
	) {
		$root = $svg->root;
		$css = '';
		foreach ( $this->all( $root ) as $el ) {
			$id = $el->getAttribute( 'id' );
			if ( '' !== $id ) {
				$this->ids[$id] ??= $el;
			}
			if ( 'style' === self::tag( $el ) ) {
				$css .= $el->textContent . "\n";
			}
		}
		if ( '' !== trim( $css ) ) {
			$this->rules = ( new CssParser( 'screen' ) )->parse( $css )->rules;
		}
	}

	/**
	 * @param array<string,string> $inherit inherited properties from the
	 *        embedding context (an inline <svg> inherits from its HTML parent)
	 */
	public function render( float $x, float $y, float $w, float $h, array $inherit = [] ) : void {
		if ( $w <= 0 || $h <= 0 ) {
			return;
		}
		$root = $this->svg->root;
		$vb = $this->svg->viewBox ?? [0.0, 0.0, $this->svg->width, $this->svg->height];
		$style = $this->computeStyle( $root, array_merge( self::ROOT_STYLE, array_intersect_key( $inherit, self::INHERITED ) ) );
		$this->c->save();
		$this->c->rect( $x, $y, $w, $h )->clip();
		$this->c->transformTopLeft( ...self::viewBoxMatrix( $vb, $x, $y, $w, $h, $root->getAttribute( 'preserveAspectRatio' ) ) );
		$this->viewports[] = [$vb[2], $vb[3]];
		$this->renderChildren( $root, $style );
		array_pop( $this->viewports );
		$this->c->restore();
	}

	// ------------------------------------------------------------------
	// Tree walking
	// ------------------------------------------------------------------

	/** @param array<string,string> $style */
	private function renderChildren( \DOMElement $el, array $style ) : void {
		foreach ( $el->childNodes as $child ) {
			if ( $child instanceof \DOMElement ) {
				$this->renderElement( $child, $style );
			}
		}
	}

	/** @param array<string,string> $parentStyle */
	private function renderElement( \DOMElement $el, array $parentStyle ) : void {
		$tag = self::tag( $el );
		if ( in_array( $tag, ['defs', 'symbol', 'style', 'title', 'desc', 'metadata', 'lineargradient', 'radialgradient', 'clippath', 'mask', 'pattern', 'marker', 'filter', 'script', 'foreignobject'], true ) ) {
			return;
		}
		if ( $this->depth >= self::MAX_DEPTH ) {
			return;
		}
		$style = $this->computeStyle( $el, $parentStyle );
		if ( 'none' === $style['display'] ) {
			return;
		}
		$this->depth++;
		$this->c->save();
		try {
			$matrix = $this->transformAttr( $el->getAttribute( 'transform' ) );
			if ( null !== $matrix ) {
				$this->c->transformTopLeft( ...$matrix );
			}
			$opacity = self::number( $style['opacity'], 1.0 );
			if ( $opacity <= 0 ) {
				return;
			}
			if ( $opacity < 1 ) {
				$this->c->multiplyOpacity( $opacity );
			}
			if ( ! $this->applyClipPath( $style['clip-path'], fn () => $this->elementBBox( $el ) ) ) {
				return;
			}
			match ( $tag ) {
				'g', 'a', 'switch' => 'switch' === $tag ? $this->renderSwitch( $el, $style ) : $this->renderChildren( $el, $style ),
				'svg' => $this->renderNestedSvg( $el, $style, null ),
				'use' => $this->renderUse( $el, $style ),
				'text' => $this->renderText( $el, $style ),
				'image' => $this->renderImage( $el, $style ),
				default => $this->renderShape( $el, $style ),
			};
		} finally {
			$this->c->restore();
			$this->depth--;
		}
	}

	/** @param array<string,string> $style */
	private function renderSwitch( \DOMElement $el, array $style ) : void {
		foreach ( $el->childNodes as $child ) {
			if ( $child instanceof \DOMElement && ! in_array( self::tag( $child ), ['title', 'desc', 'metadata'], true ) ) {
				$this->renderElement( $child, $style );
				return;
			}
		}
	}

	/**
	 * A nested <svg>, or a <symbol>/<svg> instantiated by <use>.
	 *
	 * @param array<string,string> $style
	 * @param array{float|null,float|null}|null $size width/height from <use>
	 */
	private function renderNestedSvg( \DOMElement $el, array $style, ?array $size, ?\DOMElement $use = null ) : void {
		$isSymbol = 'symbol' === self::tag( $el );
		$x = $isSymbol ? 0.0 : $this->length( $el->getAttribute( 'x' ), 'x', $style );
		$y = $isSymbol ? 0.0 : $this->length( $el->getAttribute( 'y' ), 'y', $style );
		$w = $size[0] ?? null;
		$h = $size[1] ?? null;
		$w ??= '' !== $el->getAttribute( 'width' ) ? $this->length( $el->getAttribute( 'width' ), 'x', $style ) : $this->length( '100%', 'x', $style );
		$h ??= '' !== $el->getAttribute( 'height' ) ? $this->length( $el->getAttribute( 'height' ), 'y', $style ) : $this->length( '100%', 'y', $style );
		if ( $w <= 0 || $h <= 0 ) {
			return;
		}
		$vb = SvgImage::parseViewBox( $el->getAttribute( 'viewBox' ) ?: $el->getAttribute( 'viewbox' ) );
		$this->c->save();
		if ( ! in_array( strtolower( $style['overflow'] ?? '' ), ['visible', 'auto'], true ) ) {
			$this->c->rect( $x, $y, $w, $h )->clip();
		}
		if ( null !== $vb ) {
			$this->c->transformTopLeft( ...self::viewBoxMatrix( $vb, $x, $y, $w, $h, $el->getAttribute( 'preserveAspectRatio' ) ) );
			$this->viewports[] = [$vb[2], $vb[3]];
		} else {
			$this->c->transformTopLeft( 1, 0, 0, 1, $x, $y );
			$this->viewports[] = [$w, $h];
		}
		$this->renderChildren( $el, $style );
		array_pop( $this->viewports );
		$this->c->restore();
	}

	/** @param array<string,string> $style */
	private function renderUse( \DOMElement $el, array $style ) : void {
		$id = self::fragment( self::href( $el ) );
		if ( null === $id || isset( $this->using[$id] ) || ! isset( $this->ids[$id] ) ) {
			return;
		}
		$target = $this->ids[$id];
		$x = $this->length( $el->getAttribute( 'x' ), 'x', $style );
		$y = $this->length( $el->getAttribute( 'y' ), 'y', $style );
		$this->using[$id] = true;
		try {
			$this->c->transformTopLeft( 1, 0, 0, 1, $x, $y );
			$tag = self::tag( $target );
			if ( 'symbol' === $tag || 'svg' === $tag ) {
				$w = '' !== $el->getAttribute( 'width' ) ? $this->length( $el->getAttribute( 'width' ), 'x', $style ) : null;
				$h = '' !== $el->getAttribute( 'height' ) ? $this->length( $el->getAttribute( 'height' ), 'y', $style ) : null;
				$targetStyle = $this->computeStyle( $target, $style );
				if ( 'none' !== $targetStyle['display'] ) {
					$this->renderNestedSvg( $target, $targetStyle, [$w, $h], $el );
				}
			} else {
				$this->renderElement( $target, $style );
			}
		} finally {
			unset( $this->using[$id] );
		}
	}

	// ------------------------------------------------------------------
	// Shapes
	// ------------------------------------------------------------------

	/** @param array<string,string> $style */
	private function renderShape( \DOMElement $el, array $style ) : void {
		$path = $this->geometry( $el, $style );
		if ( null === $path || $path->isEmpty() || 'visible' !== $style['visibility'] ) {
			return;
		}
		$this->paintPath( $path, $style );
	}

	/** Geometry of a basic shape or path in user units; null for non-shapes. */
	private function geometry( \DOMElement $el, array $style ) : ?PathData {
		$len = fn ( string $attr, string $axis ) : float => $this->length( $el->getAttribute( $attr ), $axis, $style );
		$p = new PathData();
		switch ( self::tag( $el ) ) {
			case 'path':
				return PathData::parse( $el->getAttribute( 'd' ) );
			case 'rect':
				$x = $len( 'x', 'x' );
				$y = $len( 'y', 'y' );
				$w = $len( 'width', 'x' );
				$h = $len( 'height', 'y' );
				if ( $w <= 0 || $h <= 0 ) {
					return null;
				}
				$rxA = $el->getAttribute( 'rx' );
				$ryA = $el->getAttribute( 'ry' );
				$rx = '' !== $rxA && 'auto' !== $rxA ? $len( 'rx', 'x' ) : null;
				$ry = '' !== $ryA && 'auto' !== $ryA ? $len( 'ry', 'y' ) : null;
				$rx ??= $ry ?? 0.0;
				$ry ??= $rx;
				$rx = min( max( 0.0, $rx ), $w / 2 );
				$ry = min( max( 0.0, $ry ), $h / 2 );
				if ( $rx <= 0 || $ry <= 0 ) {
					$p->add( ['M', $x, $y] );
					$p->add( ['L', $x + $w, $y] );
					$p->add( ['L', $x + $w, $y + $h] );
					$p->add( ['L', $x, $y + $h] );
					$p->segments[] = ['Z'];
					return $p;
				}
				$p->add( ['M', $x + $rx, $y] );
				$p->add( ['L', $x + $w - $rx, $y] );
				$p->arc( $x + $w - $rx, $y, $rx, $ry, 0, false, true, $x + $w, $y + $ry );
				$p->add( ['L', $x + $w, $y + $h - $ry] );
				$p->arc( $x + $w, $y + $h - $ry, $rx, $ry, 0, false, true, $x + $w - $rx, $y + $h );
				$p->add( ['L', $x + $rx, $y + $h] );
				$p->arc( $x + $rx, $y + $h, $rx, $ry, 0, false, true, $x, $y + $h - $ry );
				$p->add( ['L', $x, $y + $ry] );
				$p->arc( $x, $y + $ry, $rx, $ry, 0, false, true, $x + $rx, $y );
				$p->segments[] = ['Z'];
				return $p;
			case 'circle':
			case 'ellipse':
				$cx = $len( 'cx', 'x' );
				$cy = $len( 'cy', 'y' );
				if ( 'circle' === self::tag( $el ) ) {
					$rx = $ry = $len( 'r', 'o' );
				} else {
					$rx = $len( 'rx', 'x' );
					$ry = $len( 'ry', 'y' );
				}
				if ( $rx <= 0 || $ry <= 0 ) {
					return null;
				}
				$p->add( ['M', $cx + $rx, $cy] );
				$p->arc( $cx + $rx, $cy, $rx, $ry, 0, false, true, $cx - $rx, $cy );
				$p->arc( $cx - $rx, $cy, $rx, $ry, 0, false, true, $cx + $rx, $cy );
				$p->segments[] = ['Z'];
				return $p;
			case 'line':
				$p->add( ['M', $len( 'x1', 'x' ), $len( 'y1', 'y' )] );
				$p->add( ['L', $len( 'x2', 'x' ), $len( 'y2', 'y' )] );
				return $p;
			case 'polyline':
			case 'polygon':
				$nums = array_map( 'floatval', preg_split( '/[\s,]+/', trim( $el->getAttribute( 'points' ) ) ) ?: [] );
				if ( count( $nums ) < 4 ) {
					return null;
				}
				for ( $i = 0; $i + 1 < count( $nums ); $i += 2 ) {
					$p->add( [0 === $i ? 'M' : 'L', $nums[$i], $nums[$i + 1]] );
				}
				if ( 'polygon' === self::tag( $el ) ) {
					$p->segments[] = ['Z'];
				}
				return $p;
		}
		return null;
	}

	/** @param array<string,string> $style */
	private function paintPath( PathData $path, array $style ) : void {
		$bbox = $path->bbox();
		$fill = $this->paint( $style['fill'], $style, self::number( $style['fill-opacity'], 1.0 ), $bbox );
		$stroke = $this->paint( $style['stroke'], $style, self::number( $style['stroke-opacity'], 1.0 ), $bbox );
		$strokeWidth = $this->length( $style['stroke-width'], 'o', $style );
		if ( $strokeWidth <= 0 ) {
			$stroke = null;
		}
		$evenOdd = 'evenodd' === strtolower( $style['fill-rule'] );

		if ( $fill instanceof Color && $stroke instanceof Color ) {
			$this->strokeSetup( $style, $strokeWidth );
			$this->c->fillColor( $fill )->strokeColor( $stroke );
			$this->emit( $path );
			$this->c->fillAndStroke( $evenOdd );
			return;
		}
		if ( $fill instanceof Color ) {
			$this->c->fillColor( $fill );
			$this->emit( $path );
			$this->c->fill( $evenOdd );
		} elseif ( is_array( $fill ) ) {
			$this->c->save();
			$this->emit( $path );
			$this->c->clip( $evenOdd );
			$this->shade( $fill );
			$this->c->restore();
		}
		if ( null !== $stroke ) {
			// Gradient strokes are drawn with the gradient's first colour.
			$color = $stroke instanceof Color ? $stroke : $stroke[3];
			$this->strokeSetup( $style, $strokeWidth );
			$this->c->strokeColor( $color );
			$this->emit( $path );
			$this->c->stroke();
		}
	}

	/** @param array<string,string> $style */
	private function strokeSetup( array $style, float $width ) : void {
		$this->c->lineWidth( $width );
		$cap = strtolower( $style['stroke-linecap'] );
		$this->c->lineCap( in_array( $cap, ['round', 'square'], true ) ? $cap : 'butt' );
		$join = strtolower( $style['stroke-linejoin'] );
		$this->c->lineJoin( match ( $join ) {
			'round' => 'round', 'bevel' => 'bevel', default => 'miter'
		} );
		$this->c->miterLimit( self::number( $style['stroke-miterlimit'], 4.0 ) );
		$dash = strtolower( trim( $style['stroke-dasharray'] ) );
		if ( 'none' !== $dash && '' !== $dash ) {
			$values = array_map( fn ( string $v ) : float => max( 0.0, $this->length( $v, 'o', $style ) ), preg_split( '/[\s,]+/', $dash ) ?: [] );
			if ( array_sum( $values ) > 0 ) {
				if ( 1 === count( $values ) % 2 ) {
					$values = [...$values, ...$values];
				}
				$this->c->dash( $values, $this->length( $style['stroke-dashoffset'], 'o', $style ) );
			}
		}
	}

	private function emit( PathData $path ) : void {
		foreach ( $path->segments as $s ) {
			match ( $s[0] ) {
				'M' => $this->c->moveTo( $s[1], $s[2] ),
				'L' => $this->c->lineTo( $s[1], $s[2] ),
				'C' => $this->c->curveTo( $s[1], $s[2], $s[3], $s[4], $s[5], $s[6] ),
				default => $this->c->closePath(),
			};
		}
	}

	// ------------------------------------------------------------------
	// Paint servers
	// ------------------------------------------------------------------

	/**
	 * Resolve a fill/stroke value.
	 *
	 * @param array<string,string> $style
	 * @param array{float,float,float,float} $bbox
	 * @return Color|array{Gradient,list<float>,array{float,float,float,float,float,float},Color}|null
	 */
	private function paint( string $value, array $style, float $opacity, array $bbox ) : Color|array|null {
		$value = trim( $value );
		$lower = strtolower( $value );
		if ( '' === $value || 'none' === $lower || 'transparent' === $lower ) {
			return null;
		}
		if ( preg_match( '/^url\(\s*[\'"]?#([^\'")\s]+)[\'"]?\s*\)\s*(.*)$/i', $value, $m ) ) {
			$gradient = $this->gradient( $m[1], $bbox, $opacity, $style );
			if ( null !== $gradient ) {
				return $gradient;
			}
			$fallback = trim( $m[2] );
			return '' === $fallback ? null : $this->paint( $fallback, $style, $opacity, $bbox );
		}
		$color = 'currentcolor' === $lower ? Color::parse( $style['color'] ) : Color::parse( $value );
		if ( null === $color ) {
			return null;
		}
		$alpha = $color->alpha * max( 0.0, min( 1.0, $opacity ) );
		return $alpha <= 0 ? null : $color->withAlpha( $alpha );
	}

	/**
	 * A gradient paint: the Gradient, its coordinates in gradient space, the
	 * matrix from gradient space to user space, and its first colour.
	 *
	 * @param array{float,float,float,float} $bbox
	 * @param array<string,string> $style
	 * @return Color|array{Gradient,list<float>,array{float,float,float,float,float,float},Color}|null
	 */
	private function gradient( string $id, array $bbox, float $opacity, array $style ) : Color|array|null {
		$chain = [];
		$el = $this->ids[$id] ?? null;
		while ( null !== $el && in_array( self::tag( $el ), ['lineargradient', 'radialgradient'], true ) && count( $chain ) < 16 ) {
			$chain[] = $el;
			$next = self::fragment( self::href( $el ) );
			$el = null !== $next ? ( $this->ids[$next] ?? null ) : null;
			if ( null !== $el && in_array( $el, $chain, true ) ) {
				break;
			}
		}
		if ( ! $chain ) {
			return null;
		}
		$attr = static function ( string $name ) use ( $chain ) : ?string {
			foreach ( $chain as $g ) {
				if ( $g->hasAttribute( $name ) ) {
					return $g->getAttribute( $name );
				}
			}
			return null;
		};
		$stops = [];
		foreach ( $chain as $g ) {
			foreach ( $g->childNodes as $s ) {
				if ( $s instanceof \DOMElement && 'stop' === self::tag( $s ) ) {
					$stops[] = $s;
				}
			}
			if ( $stops ) {
				break;
			}
		}
		$list = [];
		$last = 0.0;
		foreach ( $stops as $s ) {
			$ss = $this->computeStyle( $s, $style );
			$offset = trim( $s->getAttribute( 'offset' ) );
			$o = str_ends_with( $offset, '%' ) ? (float) $offset / 100 : (float) $offset;
			$o = max( $last, min( 1.0, max( 0.0, $o ) ) );
			$last = $o;
			$stopColor = $ss['stop-color'] ?? 'black';
			$color = 'currentcolor' === strtolower( $stopColor ) ? Color::parse( $style['color'] ) : Color::parse( $stopColor );
			$list[] = [$o, $color ?? Color::of( 'black' )];
		}
		if ( ! $list ) {
			return null;
		}
		$first = $list[0][1]->withAlpha( $list[0][1]->alpha * $opacity );
		if ( 1 === count( $list ) ) {
			return $first;
		}
		$radial = 'radialgradient' === self::tag( $chain[0] );
		$userSpace = 'userspaceonuse' === strtolower( $attr( 'gradientUnits' ) ?? '' );
		if ( ! $userSpace && ( $bbox[2] <= 0 || $bbox[3] <= 0 ) ) {
			return null; // bounding-box units on a zero-area shape
		}
		$coord = function ( ?string $v, string $default, string $axis ) use ( $userSpace, $style ) : float {
			$v = trim( $v ?? $default );
			if ( $userSpace ) {
				return $this->length( $v, $axis, $style );
			}
			return str_ends_with( $v, '%' ) ? (float) $v / 100 : (float) $v;
		};
		if ( $radial ) {
			$cx = $coord( $attr( 'cx' ), '50%', 'x' );
			$cy = $coord( $attr( 'cy' ), '50%', 'y' );
			$r = $coord( $attr( 'r' ), '50%', 'o' );
			$fx = null !== $attr( 'fx' ) ? $coord( $attr( 'fx' ), '50%', 'x' ) : $cx;
			$fy = null !== $attr( 'fy' ) ? $coord( $attr( 'fy' ), '50%', 'y' ) : $cy;
			$fr = $coord( $attr( 'fr' ), '0', 'o' );
			$coords = [$fx, $fy, $fr, $cx, $cy, $r];
			$gradient = Gradient::radial( $list );
		} else {
			$coords = [
				$coord( $attr( 'x1' ), '0%', 'x' ), $coord( $attr( 'y1' ), '0%', 'y' ),
				$coord( $attr( 'x2' ), '100%', 'x' ), $coord( $attr( 'y2' ), '0%', 'y' ),
			];
			$gradient = Gradient::linear( $list );
		}
		$matrix = $userSpace ? [1.0, 0.0, 0.0, 1.0, 0.0, 0.0] : [$bbox[2], 0.0, 0.0, $bbox[3], $bbox[0], $bbox[1]];
		$gt = $this->transformAttr( $attr( 'gradientTransform' ) ?? '' );
		if ( null !== $gt ) {
			$matrix = Transform::multiply( $matrix, $gt );
		}
		return [$gradient, $coords, $matrix, $first];
	}

	/** @param array{Gradient,list<float>,array{float,float,float,float,float,float},Color} $paint */
	private function shade( array $paint ) : void {
		[$gradient, $coords, $matrix] = $paint;
		$this->c->transformTopLeft( ...$matrix );
		$this->c->shade( $gradient, $coords );
	}

	// ------------------------------------------------------------------
	// Clipping
	// ------------------------------------------------------------------

	/**
	 * Apply clip-path: url(#id). Returns false when the clip leaves
	 * nothing visible.
	 *
	 * @param \Closure(): array{float,float,float,float} $bbox
	 */
	private function applyClipPath( string $value, \Closure $bbox ) : bool {
		if ( ! preg_match( '/^url\(\s*[\'"]?#([^\'")\s]+)[\'"]?\s*\)$/i', trim( $value ), $m ) ) {
			return true;
		}
		$clip = $this->ids[$m[1]] ?? null;
		if ( null === $clip || 'clippath' !== self::tag( $clip ) ) {
			return true;
		}
		$units = $bbox();
		$matrix = 'objectboundingbox' === strtolower( $clip->getAttribute( 'clipPathUnits' ) )
			? [$units[2], 0.0, 0.0, $units[3], $units[0], $units[1]]
			: [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
		$own = $this->transformAttr( $clip->getAttribute( 'transform' ) );
		if ( null !== $own ) {
			$matrix = Transform::multiply( $matrix, $own );
		}
		$clipStyle = $this->computeStyle( $clip, self::ROOT_STYLE );
		$combined = new PathData();
		$evenOdd = false;
		foreach ( $clip->childNodes as $child ) {
			if ( ! $child instanceof \DOMElement ) {
				continue;
			}
			$shape = 'use' === self::tag( $child ) ? ( $this->ids[(string) self::fragment( self::href( $child ) )] ?? null ) : $child;
			if ( null === $shape ) {
				continue;
			}
			$st = $this->computeStyle( $shape, $clipStyle );
			if ( 'none' === $st['display'] ) {
				continue;
			}
			$geometry = $this->geometry( $shape, $st );
			if ( null === $geometry ) {
				continue;
			}
			$m2 = $this->transformAttr( $child->getAttribute( 'transform' ) ) ?? [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
			if ( 'use' === self::tag( $child ) ) {
				$m2 = Transform::multiply( $m2, [1.0, 0.0, 0.0, 1.0, $this->length( $child->getAttribute( 'x' ), 'x', $st ), $this->length( $child->getAttribute( 'y' ), 'y', $st )] );
			}
			$evenOdd = 'evenodd' === strtolower( $st['clip-rule'] );
			foreach ( self::transformPath( $geometry, $m2 )->segments as $seg ) {
				$combined->add( $seg );
			}
		}
		if ( $combined->isEmpty() ) {
			return false;
		}
		// The caller's save()/restore() scopes the clip.
		$this->c->transformTopLeft( ...$matrix );
		$this->emit( $combined );
		$this->c->clip( $evenOdd );
		// Undo the matrix but keep the clip: invert by a balanced transform.
		$inverse = self::invert( $matrix );
		if ( null === $inverse ) {
			return false;
		}
		$this->c->transformTopLeft( ...$inverse );
		return true;
	}

	/** Approximate bounding box of an element in its own user space. */
	private function elementBBox( \DOMElement $el ) : array {
		$style = $this->computeStyle( $el, self::ROOT_STYLE );
		$g = $this->geometry( $el, $style );
		if ( null !== $g ) {
			return $g->bbox();
		}
		$minX = $minY = INF;
		$maxX = $maxY = -INF;
		foreach ( $el->childNodes as $child ) {
			if ( $child instanceof \DOMElement ) {
				$cg = $this->geometry( $child, $style );
				if ( null === $cg || $cg->isEmpty() ) {
					continue;
				}
				[$x, $y, $w, $h] = $cg->bbox();
				$minX = min( $minX, $x );
				$minY = min( $minY, $y );
				$maxX = max( $maxX, $x + $w );
				$maxY = max( $maxY, $y + $h );
			}
		}
		return INF === $minX ? [0.0, 0.0, 0.0, 0.0] : [$minX, $minY, $maxX - $minX, $maxY - $minY];
	}

	// ------------------------------------------------------------------
	// Text
	// ------------------------------------------------------------------

	/** @param array<string,string> $style */
	private function renderText( \DOMElement $el, array $style ) : void {
		$runs = [];
		$pos = ['x' => 0.0, 'y' => 0.0];
		$this->collectText( $el, $style, $runs, $pos, true );
		if ( ! $runs ) {
			return;
		}
		// Trim leading/trailing whitespace of the whole text element.
		$runs[0]['text'] = ltrim( $runs[0]['text'] );
		$last = count( $runs ) - 1;
		$runs[$last]['text'] = rtrim( $runs[$last]['text'] );

		// Chunks start at each absolute x; text-anchor aligns each chunk.
		$chunks = [];
		foreach ( $runs as $run ) {
			if ( $run['absX'] || ! $chunks ) {
				$chunks[] = [];
			}
			$chunks[count( $chunks ) - 1][] = $run;
		}
		$x = 0.0;
		$y = 0.0;
		foreach ( $chunks as $chunk ) {
			$width = 0.0;
			$measured = [];
			foreach ( $chunk as $run ) {
				$size = $this->length( $run['style']['font-size'], 'o', $run['style'] );
				$face = $this->fonts->resolve( $run['style']['font-family'], $run['style']['font-weight'], $run['style']['font-style'] );
				$pieces = Page::splitByFont( $run['text'], $face, $this->fonts->fallbackFaces( $run['style']['font-weight'], $run['style']['font-style'] ) );
				$spacing = $this->length( $run['style']['letter-spacing'], 'o', $run['style'] );
				$w = 0.0;
				foreach ( $pieces as [$t, $f] ) {
					$w += $f->width( $t, $size, $spacing );
				}
				$measured[] = [$run, $size, $face, $pieces, $w, $spacing];
				$width += $w + $run['dx'];
			}
			$anchor = strtolower( $chunk[0]['style']['text-anchor'] );
			$shift = match ( $anchor ) {
				'middle' => -$width / 2,
				'end' => -$width,
				default => 0.0,
			};
			foreach ( $measured as $k => [$run, $size, $face, $pieces, $w, $spacing] ) {
				$x = null !== $run['x'] ? $run['x'] + ( 0 === $k ? $shift : 0.0 ) : $x;
				$y = $run['y'] ?? $y;
				$x += $run['dx'];
				$y += $run['dy'];
				$st = $run['style'];
				$fill = $this->paint( $st['fill'], $st, self::number( $st['fill-opacity'], 1.0 ), [$x, $y - $size, $w, $size] );
				if ( is_array( $fill ) ) {
					$fill = $fill[3];
				}
				$baseline = $y + match ( strtolower( $st['dominant-baseline'] ) ) {
					'middle', 'central' => ( $face->font->ascent() + $face->font->descent() ) / 2000 * $size,
					'hanging', 'text-before-edge' => $face->font->ascent() / 1000 * $size,
					'text-after-edge', 'ideographic' => $face->font->descent() / 1000 * $size,
					default => 0.0,
				};
				if ( $fill instanceof Color && 'visible' === $st['visibility'] ) {
					foreach ( $pieces as [$t, $f] ) {
						$this->c->text( $x, $baseline, $t, $f, $size, $fill, $spacing );
						$x += $f->width( $t, $size, $spacing );
					}
				} else {
					$x += $w;
				}
			}
		}
	}

	/**
	 * Flatten text content into runs with their positioning.
	 *
	 * @param array<string,string> $style
	 * @param list<array{text:string,style:array<string,string>,x:?float,y:?float,dx:float,dy:float,absX:bool}> $runs
	 * @param array{x:float,y:float} $pos
	 */
	private function collectText( \DOMElement $el, array $style, array &$runs, array &$pos, bool $isRoot ) : void {
		$x = $this->firstLength( $el->getAttribute( 'x' ), 'x', $style );
		$y = $this->firstLength( $el->getAttribute( 'y' ), 'y', $style );
		$dx = $this->firstLength( $el->getAttribute( 'dx' ), 'x', $style ) ?? 0.0;
		$dy = $this->firstLength( $el->getAttribute( 'dy' ), 'y', $style ) ?? 0.0;
		if ( $isRoot ) {
			$x ??= 0.0;
			$y ??= 0.0;
		}
		$pending = ['x' => $x, 'y' => $y, 'dx' => $dx, 'dy' => $dy];
		$preserve = 'preserve' === ( $el->getAttribute( 'xml:space' ) ?: ( $style['xml:space'] ?? '' ) );
		foreach ( $el->childNodes as $node ) {
			if ( $node instanceof \DOMText ) {
				$text = str_replace( ["\r\n", "\n", "\r", "\t"], $preserve ? ' ' : ['', '', '', ' '], (string) $node->nodeValue );
				if ( ! $preserve ) {
					$text = preg_replace( '/ {2,}/', ' ', $text ) ?? $text;
					// collapse with the previous run's trailing space
					if ( $runs && str_ends_with( $runs[count( $runs ) - 1]['text'], ' ' ) && str_starts_with( $text, ' ' ) ) {
						$text = substr( $text, 1 );
					}
				}
				if ( '' === $text ) {
					continue;
				}
				$runs[] = [
					'text' => $text, 'style' => $style,
					'x' => $pending['x'], 'y' => $pending['y'], 'dx' => $pending['dx'], 'dy' => $pending['dy'],
					'absX' => null !== $pending['x'],
				];
				$pending = ['x' => null, 'y' => null, 'dx' => 0.0, 'dy' => 0.0];
			} elseif ( $node instanceof \DOMElement && in_array( self::tag( $node ), ['tspan', 'a', 'textpath'], true ) ) {
				$childStyle = $this->computeStyle( $node, $style );
				if ( 'none' === $childStyle['display'] ) {
					continue;
				}
				// Positioning of this element applies to the child's first run.
				$before = count( $runs );
				$this->collectText( $node, $childStyle, $runs, $pos, false );
				if ( count( $runs ) > $before ) {
					$first = &$runs[$before];
					$first['x'] ??= $pending['x'];
					$first['y'] ??= $pending['y'];
					$first['dx'] += $pending['dx'];
					$first['dy'] += $pending['dy'];
					$first['absX'] = null !== $first['x'];
					unset( $first );
					$pending = ['x' => null, 'y' => null, 'dx' => 0.0, 'dy' => 0.0];
				}
			}
		}
	}

	// ------------------------------------------------------------------
	// Images
	// ------------------------------------------------------------------

	/** @param array<string,string> $style */
	private function renderImage( \DOMElement $el, array $style ) : void {
		$href = trim( self::href( $el ) );
		if ( '' === $href || 'visible' !== $style['visibility'] ) {
			return;
		}
		$x = $this->length( $el->getAttribute( 'x' ), 'x', $style );
		$y = $this->length( $el->getAttribute( 'y' ), 'y', $style );
		try {
			if ( str_starts_with( $href, 'data:' ) ) {
				if ( ! preg_match( '#^data:([^,;]*)(;base64)?,(.*)$#s', $href, $m ) ) {
					return;
				}
				$data = '' !== $m[2] ? base64_decode( preg_replace( '/\s+/', '', $m[3] ) ?? '', true ) : rawurldecode( $m[3] );
			} else {
				$data = null !== $this->loader ? ( $this->loader )( $href ) : null;
			}
			if ( null === $data || false === $data || '' === $data ) {
				return;
			}
			$nested = SvgImage::isSvg( $data ) ? SvgImage::fromString( $data ) : null;
			$image = null === $nested ? Image::fromString( $data ) : null;
		} catch ( PdfException ) {
			return;
		}
		$iw = $nested ? $nested->width : (float) $image->width;
		$ih = $nested ? $nested->height : (float) $image->height;
		$w = '' !== $el->getAttribute( 'width' ) && 'auto' !== $el->getAttribute( 'width' ) ? $this->length( $el->getAttribute( 'width' ), 'x', $style ) : null;
		$h = '' !== $el->getAttribute( 'height' ) && 'auto' !== $el->getAttribute( 'height' ) ? $this->length( $el->getAttribute( 'height' ), 'y', $style ) : null;
		$w ??= null !== $h && $ih > 0 ? $h * $iw / $ih : $iw;
		$h ??= $iw > 0 ? $w * $ih / $iw : $ih;
		if ( $w <= 0 || $h <= 0 || $iw <= 0 || $ih <= 0 ) {
			return;
		}
		$this->c->save();
		$this->c->rect( $x, $y, $w, $h )->clip();
		$m = self::viewBoxMatrix( [0.0, 0.0, $iw, $ih], $x, $y, $w, $h, $el->getAttribute( 'preserveAspectRatio' ) );
		if ( null !== $nested ) {
			$this->c->transformTopLeft( ...$m );
			$nested->render( $this->c, 0, 0, $iw, $ih, $this->fonts );
		} else {
			$this->c->image( $image, $m[4], $m[5], $iw * $m[0], $ih * $m[3] );
		}
		$this->c->restore();
	}

	// ------------------------------------------------------------------
	// Styles and values
	// ------------------------------------------------------------------

	/**
	 * A declaration with shorthands (font, ...) expanded to longhands.
	 *
	 * @return array<string,string>
	 */
	private static function expand( string $prop, string $value ) : array {
		$prop = strtolower( trim( $prop ) );
		return Shorthands::expand( $prop, $value ) ?? [$prop => $value];
	}

	/**
	 * Computed style: inherited properties, then presentation attributes,
	 * then <style> rules, then the style attribute.
	 *
	 * @param array<string,string> $parent
	 * @return array<string,string>
	 */
	private function computeStyle( \DOMElement $el, array $parent ) : array {
		$style = [];
		foreach ( $parent as $k => $v ) {
			if ( isset( self::INHERITED[$k] ) ) {
				$style[$k] = $v;
			}
		}
		$style += ['opacity' => '1', 'display' => 'inline', 'clip-path' => 'none', 'overflow' => 'hidden'];
		$declared = [];
		foreach ( self::PRESENTATION as $prop ) {
			if ( $el->hasAttribute( $prop ) ) {
				$declared[$prop] = $el->getAttribute( $prop );
			}
		}
		$important = [];
		if ( $this->rules ) {
			$matching = [];
			foreach ( $this->rules as $rule ) {
				if ( null === $rule['selector']->pseudoElement && $rule['selector']->matches( $el ) ) {
					$matching[] = $rule;
				}
			}
			usort( $matching, static fn ( array $a, array $b ) : int => [$a['selector']->specificity, $a['order']] <=> [$b['selector']->specificity, $b['order']] );
			foreach ( $matching as $rule ) {
				foreach ( $rule['declarations'] as [$p, $v, $imp] ) {
					foreach ( self::expand( $p, $v ) as $ep => $ev ) {
						if ( $imp ) {
							$important[$ep] = $ev;
						} else {
							$declared[$ep] = $ev;
						}
					}
				}
			}
		}
		$inline = $el->getAttribute( 'style' );
		if ( '' !== trim( $inline ) ) {
			foreach ( CssParser::parseDeclarations( $inline ) as [$p, $v, $imp] ) {
				foreach ( self::expand( $p, $v ) as $ep => $ev ) {
					if ( $imp ) {
						$important[$ep] = $ev;
					} elseif ( ! isset( $important[$ep] ) ) {
						$declared[$ep] = $ev;
					}
				}
			}
		}
		// !important declarations win over everything else.
		foreach ( $important as $p => $v ) {
			$declared[$p] = $v;
		}
		foreach ( $declared as $p => $v ) {
			$v = trim( $v );
			if ( 'inherit' === strtolower( $v ) ) {
				if ( isset( $parent[$p] ) ) {
					$style[$p] = $parent[$p];
				}
				continue;
			}
			$style[$p] = $v;
		}
		if ( 'currentcolor' === strtolower( $style['color'] ?? '' ) ) {
			$style['color'] = $parent['color'] ?? 'black';
		}
		return $style;
	}

	/**
	 * A length in user units.
	 *
	 * @param 'x'|'y'|'o' $axis direction for percentages (o: diagonal)
	 * @param array<string,string> $style
	 */
	private function length( string $value, string $axis, array $style ) : float {
		$value = trim( $value );
		if ( '' === $value || ! preg_match( '/^([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)\s*(px|pt|pc|mm|cm|in|em|ex|%)?$/i', $value, $m ) ) {
			return 0.0;
		}
		$n = (float) $m[1];
		$unit = strtolower( $m[2] ?? '' );
		if ( '%' === $unit ) {
			[$vw, $vh] = $this->viewports ? $this->viewports[count( $this->viewports ) - 1] : [$this->svg->width, $this->svg->height];
			$base = match ( $axis ) {
				'x' => $vw,
				'y' => $vh,
				default => sqrt( ( $vw * $vw + $vh * $vh ) / 2 ),
			};
			return $n / 100 * $base;
		}
		if ( 'em' === $unit || 'ex' === $unit ) {
			$fs = $this->length( $style['font-size'] ?? '16', 'o', ['font-size' => '16'] );
			return $n * $fs * ( 'ex' === $unit ? 0.5 : 1.0 );
		}
		return $n * match ( $unit ) {
			'pt' => 4 / 3,
			'pc' => 16.0,
			'mm' => 96 / 25.4,
			'cm' => 96 / 2.54,
			'in' => 96.0,
			default => 1.0,
		};
	}

	/** First value of a list attribute such as x="10 20 30". */
	private function firstLength( string $value, string $axis, array $style ) : ?float {
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}
		$first = preg_split( '/[\s,]+/', $value )[0] ?? '';
		return $this->length( $first, $axis, $style );
	}

	private static function number( string $value, float $default ) : float {
		$value = trim( $value );
		if ( str_ends_with( $value, '%' ) && is_numeric( substr( $value, 0, -1 ) ) ) {
			return (float) $value / 100;
		}
		return is_numeric( $value ) ? (float) $value : $default;
	}

	/**
	 * Parse an SVG transform attribute into a top-left matrix.
	 *
	 * @return array{float,float,float,float,float,float}|null
	 */
	private function transformAttr( string $value ) : ?array {
		if ( '' === trim( $value ) || ! preg_match_all( '/(matrix|translate|scale|rotate|skewX|skewY)\s*\(([^)]*)\)/i', $value, $fns, PREG_SET_ORDER ) ) {
			return null;
		}
		$m = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
		foreach ( $fns as [, $name, $args] ) {
			$a = array_map( 'floatval', preg_split( '/[\s,]+/', trim( $args ) ) ?: [] );
			$f = match ( strtolower( $name ) ) {
				'matrix' => 6 === count( $a ) ? $a : null,
				'translate' => [1, 0, 0, 1, $a[0] ?? 0, $a[1] ?? 0],
				'scale' => [$a[0] ?? 1, 0, 0, $a[1] ?? ( $a[0] ?? 1 ), 0, 0],
				'rotate' => null,
				'skewx' => [1, 0, tan( deg2rad( $a[0] ?? 0 ) ), 1, 0, 0],
				'skewy' => [1, tan( deg2rad( $a[0] ?? 0 ) ), 0, 1, 0, 0],
				default => null,
			};
			if ( 'rotate' === strtolower( $name ) ) {
				$r = deg2rad( $a[0] ?? 0 );
				$rot = [cos( $r ), sin( $r ), -sin( $r ), cos( $r ), 0.0, 0.0];
				if ( isset( $a[1], $a[2] ) ) {
					$rot = Transform::multiply( Transform::multiply( [1.0, 0.0, 0.0, 1.0, $a[1], $a[2]], $rot ), [1.0, 0.0, 0.0, 1.0, -$a[1], -$a[2]] );
				}
				$f = $rot;
			}
			if ( null !== $f ) {
				$m = Transform::multiply( $m, array_map( 'floatval', $f ) );
			}
		}
		return $m;
	}

	/**
	 * Matrix mapping a viewBox onto a viewport (preserveAspectRatio).
	 *
	 * @param array{float,float,float,float} $vb
	 * @return array{float,float,float,float,float,float}
	 */
	public static function viewBoxMatrix( array $vb, float $x, float $y, float $w, float $h, string $preserve ) : array {
		[$vx, $vy, $vw, $vh] = $vb;
		$sx = $w / $vw;
		$sy = $h / $vh;
		$parts = preg_split( '/\s+/', strtolower( trim( $preserve ) ) ) ?: [];
		if ( 'defer' === ( $parts[0] ?? '' ) ) {
			array_shift( $parts );
		}
		$align = $parts[0] ?? '' ?: 'xmidymid';
		$slice = 'slice' === ( $parts[1] ?? 'meet' );
		if ( 'none' === $align ) {
			return [$sx, 0.0, 0.0, $sy, $x - $vx * $sx, $y - $vy * $sy];
		}
		$s = $slice ? max( $sx, $sy ) : min( $sx, $sy );
		$tx = $x - $vx * $s;
		$ty = $y - $vy * $s;
		$freeX = $w - $vw * $s;
		$freeY = $h - $vh * $s;
		if ( str_contains( $align, 'xmid' ) ) {
			$tx += $freeX / 2;
		} elseif ( str_contains( $align, 'xmax' ) ) {
			$tx += $freeX;
		}
		if ( str_contains( $align, 'ymid' ) ) {
			$ty += $freeY / 2;
		} elseif ( str_contains( $align, 'ymax' ) ) {
			$ty += $freeY;
		}
		return [$s, 0.0, 0.0, $s, $tx, $ty];
	}

	/** @param array{float,float,float,float,float,float} $m */
	private static function transformPath( PathData $path, array $m ) : PathData {
		$out = new PathData();
		foreach ( $path->segments as $seg ) {
			if ( 'Z' === $seg[0] ) {
				$out->segments[] = ['Z'];
				continue;
			}
			$t = [$seg[0]];
			for ( $k = 1; $k + 1 < count( $seg ); $k += 2 ) {
				$t[] = $m[0] * $seg[$k] + $m[2] * $seg[$k + 1] + $m[4];
				$t[] = $m[1] * $seg[$k] + $m[3] * $seg[$k + 1] + $m[5];
			}
			$out->add( $t );
		}
		return $out;
	}

	/**
	 * @param array{float,float,float,float,float,float} $m
	 * @return array{float,float,float,float,float,float}|null
	 */
	private static function invert( array $m ) : ?array {
		$det = $m[0] * $m[3] - $m[1] * $m[2];
		if ( abs( $det ) < 1e-12 ) {
			return null;
		}
		return [
			$m[3] / $det, -$m[1] / $det, -$m[2] / $det, $m[0] / $det,
			( $m[2] * $m[5] - $m[3] * $m[4] ) / $det,
			( $m[1] * $m[4] - $m[0] * $m[5] ) / $det,
		];
	}

	private static function tag( \DOMElement $el ) : string {
		return strtolower( $el->localName ?? $el->nodeName );
	}

	private static function href( \DOMElement $el ) : string {
		if ( $el->hasAttribute( 'href' ) ) {
			return $el->getAttribute( 'href' );
		}
		return $el->getAttributeNS( 'http://www.w3.org/1999/xlink', 'href' ) ?: $el->getAttribute( 'xlink:href' );
	}

	private static function fragment( string $href ) : ?string {
		$href = trim( $href );
		return str_starts_with( $href, '#' ) && strlen( $href ) > 1 ? substr( $href, 1 ) : null;
	}

	/** @return \Generator<\DOMElement> */
	private function all( \DOMElement $el ) : \Generator {
		yield $el;
		foreach ( $el->childNodes as $child ) {
			if ( $child instanceof \DOMElement ) {
				yield from $this->all( $child );
			}
		}
	}
}
