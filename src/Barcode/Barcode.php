<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Barcode;

use Callismart\PhpPdf\Color;
use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Font\FontManager;
use Callismart\PhpPdf\Graphics\Canvas;

/**
 * A barcode or 2D code, drawn as vector rectangles so it scans at any
 * size and resolution.
 *
 *     $page->barcode( Barcode::qr( 'https://example.com' ), 10, 10, 30 );
 *     $page->barcode( Barcode::ean13( '400638133393' ), 10, 50, 40, 20 );
 *
 * Use the static factories to create one; the fluent setters change its
 * appearance.
 */
abstract class Barcode {
	/**
	 * Intrinsic width in CSS pixels, used when no size is given.
	 * Read only: change it through the appearance setters.
	 */
	public float $width = 0.0;

	/** Intrinsic height in CSS pixels. Read only. */
	public float $height = 0.0;

	protected Color $color;
	protected ?Color $background = null;
	protected bool $quietZone = true;

	protected function __construct() {
		$this->color = Color::black();
	}

	// ------------------------------------------------------------------
	// Factories
	// ------------------------------------------------------------------

	/** QR code. $errorCorrection: L (7%), M (15%), Q (25%) or H (30%). */
	public static function qr( string $data, string $errorCorrection = 'M' ) : QrCode {
		return new QrCode( $data, $errorCorrection );
	}

	/** Code 128, for any ASCII text. Switches between code sets A, B and C to keep it short. */
	public static function code128( string $data ) : Code128 {
		return new Code128( $data );
	}

	/** Code 39: digits, A-Z and - . space $ / + %. */
	public static function code39( string $data, bool $checksum = false ) : Code39 {
		return new Code39( $data, $checksum );
	}

	/** EAN-13 from 12 digits (check digit added) or 13 digits (check digit verified). */
	public static function ean13( string $digits ) : Ean {
		return new Ean( Ean::EAN13, $digits );
	}

	/** EAN-8 from 7 or 8 digits. */
	public static function ean8( string $digits ) : Ean {
		return new Ean( Ean::EAN8, $digits );
	}

	/** UPC-A from 11 or 12 digits. */
	public static function upca( string $digits ) : Ean {
		return new Ean( Ean::UPCA, $digits );
	}

	/**
	 * Create by type name: qr, code128, code39, ean13, ean8 or upca.
	 *
	 * @param array{errorCorrection?:string,checksum?:bool} $options
	 */
	public static function create( string $type, string $data, array $options = [] ) : self {
		return match ( strtolower( str_replace( ['-', '_', ' '], '', $type ) ) ) {
			'qr', 'qrcode' => self::qr( $data, $options['errorCorrection'] ?? 'M' ),
			'code128', 'c128' => self::code128( $data ),
			'code39', 'c39' => self::code39( $data, $options['checksum'] ?? false ),
			'ean13', 'ean' => self::ean13( $data ),
			'ean8' => self::ean8( $data ),
			'upca', 'upc' => self::upca( $data ),
			default => throw new PdfException( "Unknown barcode type '{$type}'" ),
		};
	}

	// ------------------------------------------------------------------
	// Appearance
	// ------------------------------------------------------------------

	/** Colour of the bars or modules (default black). */
	public function color( Color|string|array $color ) : static {
		$this->color = Color::of( $color );
		return $this;
	}

	/** Background fill behind the whole code, quiet zone included (default none). */
	public function background( Color|string|array|null $color ) : static {
		$this->background = null === $color ? null : Color::of( $color );
		return $this;
	}

	/**
	 * Include the blank margin scanners need around the code (default on).
	 * Turn it off only when the surroundings are already blank.
	 */
	public function quietZone( bool $on = true ) : static {
		$this->quietZone = $on;
		$this->refresh();
		return $this;
	}

	// ------------------------------------------------------------------
	// Drawing
	// ------------------------------------------------------------------

	/**
	 * Draw into a box on the canvas, in points with a top-left origin.
	 */
	public function render( Canvas $canvas, float $x, float $y, float $w, float $h, FontManager $fonts ) : void {
		if ( $w <= 0 || $h <= 0 ) {
			return;
		}
		[$rects, $texts] = $this->layout( $w, $h, $fonts );
		$canvas->save();
		if ( null !== $this->background ) {
			$canvas->fillColor( $this->background )->rect( $x, $y, $w, $h )->fill();
		}
		if ( $rects ) {
			$canvas->fillColor( $this->color );
			foreach ( $rects as [$rx, $ry, $rw, $rh] ) {
				$canvas->rect( $x + $rx, $y + $ry, $rw, $rh );
			}
			$canvas->fill();
		}
		if ( $texts ) {
			$face = $fonts->resolve( 'helvetica' );
			foreach ( $texts as [$tx, $baseline, $text, $size, $spacing] ) {
				$canvas->text( $x + $tx, $y + $baseline, $text, $face, $size, $this->color, $spacing );
			}
		}
		$canvas->restore();
	}

	/**
	 * The code as a standalone SVG document. Sizes are in CSS pixels and
	 * default to the intrinsic size.
	 */
	public function toSvg( ?float $width = null, ?float $height = null ) : string {
		$w = $width ?? $this->width;
		$h = $height ?? ( null !== $width && $this->width > 0 ? $width * $this->height / $this->width : $this->height );
		[$rects, $texts] = $this->layout( $w, $h, new FontManager() );
		$n = static fn ( float $v ) : string => rtrim( rtrim( number_format( $v, 3, '.', '' ), '0' ), '.' );
		$out = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $n( $w ) . '" height="' . $n( $h ) . '" viewBox="0 0 ' . $n( $w ) . ' ' . $n( $h ) . '">';
		if ( null !== $this->background ) {
			$out .= '<rect width="100%" height="100%" fill="' . $this->background->toHex() . '"/>';
		}
		$d = '';
		foreach ( $rects as [$rx, $ry, $rw, $rh] ) {
			$d .= 'M' . $n( $rx ) . ' ' . $n( $ry ) . 'h' . $n( $rw ) . 'v' . $n( $rh ) . 'h' . $n( -$rw ) . 'z';
		}
		$fill = $this->color->toHex();
		if ( '' !== $d ) {
			$out .= '<path fill="' . $fill . '" d="' . $d . '"/>';
		}
		foreach ( $texts as [$tx, $baseline, $text, $size, $spacing] ) {
			$out .= '<text x="' . $n( $tx ) . '" y="' . $n( $baseline ) . '" font-family="Helvetica, Arial, sans-serif" font-size="' . $n( $size ) . '"'
				. ( $spacing > 0 ? ' letter-spacing="' . $n( $spacing ) . '"' : '' ) . ' fill="' . $fill . '">'
				. htmlspecialchars( $text, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '</text>';
		}
		return $out . '</svg>';
	}

	/**
	 * Geometry for a box of the given size, relative to its top-left corner.
	 *
	 * @return array{list<array{float,float,float,float}>,list<array{float,float,string,float,float}>}
	 *         rectangles [x, y, w, h] and texts [x, baseline, text, size, letter spacing]
	 */
	abstract protected function layout( float $w, float $h, FontManager $fonts ) : array;

	/** Recompute the intrinsic size after an option changed. */
	abstract protected function refresh() : void;

	/**
	 * Merge each run of dark modules in a row into one rectangle.
	 *
	 * @param list<bool> $row
	 * @return list<array{int,int}> start index and length of each run
	 */
	protected static function runs( array $row ) : array {
		$runs = [];
		$start = null;
		foreach ( $row as $i => $dark ) {
			if ( $dark && null === $start ) {
				$start = $i;
			} elseif ( ! $dark && null !== $start ) {
				$runs[] = [$start, $i - $start];
				$start = null;
			}
		}
		if ( null !== $start ) {
			$runs[] = [$start, count( $row ) - $start];
		}
		return $runs;
	}
}
