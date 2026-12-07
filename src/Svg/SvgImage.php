<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Svg;

use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Font\FontManager;
use Callismart\PhpPdf\Graphics\Canvas;

/**
 * A parsed SVG document, drawn as vector graphics.
 *
 * Supported: shapes, paths, groups, nested svg, use/symbol/defs, CSS
 * (presentation attributes, style attributes and <style> sheets), linear
 * and radial gradients, clip paths, text with tspans, embedded images,
 * transforms, viewBox and preserveAspectRatio, opacity.
 */
final class SvgImage {
	/** Intrinsic width in CSS pixels. */
	public readonly float $width;

	/** Intrinsic height in CSS pixels. */
	public readonly float $height;

	/** @var array{float,float,float,float}|null min-x, min-y, width, height */
	public readonly ?array $viewBox;

	/**
	 * @param \Closure(string $href): ?string|null $loader loads external
	 *        resources (images) referenced by the SVG; data: URIs always work
	 */
	private function __construct( public readonly \DOMElement $root, private readonly ?\Closure $loader ) {
		$this->viewBox = self::parseViewBox( $root->getAttribute( 'viewBox' ) ?: $root->getAttribute( 'viewbox' ) );
		$vbW = $this->viewBox[2] ?? null;
		$vbH = $this->viewBox[3] ?? null;
		$w = self::absoluteLength( $root->getAttribute( 'width' ) );
		$h = self::absoluteLength( $root->getAttribute( 'height' ) );
		$ratio = null !== $vbW && null !== $vbH && $vbW > 0 ? $vbH / $vbW : null;
		if ( null === $w && null === $h ) {
			$w = $vbW ?? 300.0;
			$h = $vbH ?? ( null !== $vbW && null !== $ratio ? $w * $ratio : 150.0 );
		} elseif ( null === $w ) {
			$w = null !== $ratio && $ratio > 0 ? $h / $ratio : 300.0;
		} elseif ( null === $h ) {
			$h = null !== $ratio ? $w * $ratio : 150.0;
		}
		$this->width = max( 0.0, $w );
		$this->height = max( 0.0, $h );
	}

	/**
	 * @param \Closure(string $href): ?string|null $loader
	 */
	public static function fromString( string $svg, ?\Closure $loader = null ) : self {
		$svg = self::xmlEntities( $svg );
		$dom = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		try {
			$ok = $dom->loadXML( $svg, LIBXML_NONET | LIBXML_COMPACT );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
		$root = $ok ? $dom->documentElement : null;
		if ( null === $root || 'svg' !== strtolower( $root->localName ?? '' ) ) {
			throw new PdfException( 'Not a valid SVG document' );
		}
		return new self( $root, $loader );
	}

	/**
	 * Load an SVG file. Images it references are read only from the
	 * file's own directory.
	 */
	public static function fromFile( string $path ) : self {
		$data = @file_get_contents( $path );
		if ( false === $data ) {
			throw new PdfException( "Cannot read SVG file '{$path}'" );
		}
		$dir = realpath( dirname( $path ) );
		$loader = static function ( string $href ) use ( $dir ) : ?string {
			if ( false === $dir || preg_match( '#^[a-z][a-z0-9+.-]*:#i', $href ) ) {
				return null;
			}
			$real = realpath( $dir . DIRECTORY_SEPARATOR . rawurldecode( $href ) );
			if ( false === $real || ! str_starts_with( $real, $dir . DIRECTORY_SEPARATOR ) || ! is_file( $real ) ) {
				return null;
			}
			return @file_get_contents( $real ) ?: null;
		};
		return self::fromString( $data, $loader );
	}

	/** Whether raw bytes look like an SVG document. */
	public static function isSvg( string $data ) : bool {
		$head = ltrim( substr( $data, 0, 4096 ), "\xEF\xBB\xBF \t\r\n" );
		if ( ! str_starts_with( $head, '<' ) ) {
			return false;
		}
		return (bool) preg_match( '/<svg[\s>]/i', $head );
	}

	/**
	 * Draw the SVG into a box on the canvas, honouring the root's viewBox
	 * and preserveAspectRatio. Coordinates are in points, top-left origin.
	 *
	 * @param array<string,string> $inherit inherited SVG/CSS properties
	 *        (color, fill, font-family, ...) the root should start from
	 */
	public function render( Canvas $canvas, float $x, float $y, float $w, float $h, FontManager $fonts, array $inherit = [] ) : void {
		( new SvgRenderer( $this, $canvas, $fonts, $this->loader ) )->render( $x, $y, $w, $h, $inherit );
	}

	/** @return array{float,float,float,float}|null */
	public static function parseViewBox( string $value ) : ?array {
		$parts = preg_split( '/[\s,]+/', trim( $value ) ) ?: [];
		if ( 4 !== count( $parts ) || ! array_reduce( $parts, static fn ( bool $ok, string $p ) : bool => $ok && is_numeric( $p ), true ) ) {
			return null;
		}
		$vb = array_map( 'floatval', $parts );
		return $vb[2] > 0 && $vb[3] > 0 ? [$vb[0], $vb[1], $vb[2], $vb[3]] : null;
	}

	/** An absolute length in CSS px, or null for auto/percentages. */
	private static function absoluteLength( string $value ) : ?float {
		$value = trim( $value );
		if ( ! preg_match( '/^([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)\s*(px|pt|pc|mm|cm|in|em|ex)?$/i', $value, $m ) ) {
			return null;
		}
		$n = (float) $m[1];
		return $n * match ( strtolower( $m[2] ?? 'px' ) ) {
			'pt' => 4 / 3,
			'pc' => 16.0,
			'mm' => 96 / 25.4,
			'cm' => 96 / 2.54,
			'in' => 96.0,
			'em' => 16.0,
			'ex' => 8.0,
			default => 1.0,
		};
	}

	/** Replace HTML named entities (common in inline SVG) with characters. */
	private static function xmlEntities( string $svg ) : string {
		return preg_replace_callback( '/&([a-zA-Z][a-zA-Z0-9]*);/', static function ( array $m ) : string {
			if ( in_array( $m[1], ['amp', 'lt', 'gt', 'quot', 'apos'], true ) ) {
				return $m[0];
			}
			$decoded = html_entity_decode( $m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return $decoded === $m[0] ? '' : htmlspecialchars( $decoded, ENT_XML1, 'UTF-8' );
		}, $svg ) ?? $svg;
	}
}
