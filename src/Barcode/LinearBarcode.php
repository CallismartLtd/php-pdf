<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Barcode;

use Callismart\PhpPdf\Font\FontManager;

/**
 * A one-dimensional barcode: a row of bars with optional human-readable
 * text underneath.
 */
abstract class LinearBarcode extends Barcode {
	/** Intrinsic module (narrowest bar) width in CSS pixels. */
	protected float $moduleWidth = 2.0;

	/** Intrinsic bar height in CSS pixels. */
	protected float $barHeight = 60.0;

	protected bool $showText = true;

	private ?string $modules = null;

	/** Show or hide the human-readable text (default shown). */
	public function showText( bool $on = true ) : static {
		$this->showText = $on;
		$this->refresh();
		return $this;
	}

	/**
	 * Intrinsic size used when the code is placed without an explicit size:
	 * module width and bar height in CSS pixels.
	 */
	public function size( float $moduleWidth, float $barHeight ) : static {
		$this->moduleWidth = max( 0.1, $moduleWidth );
		$this->barHeight = max( 1.0, $barHeight );
		$this->refresh();
		return $this;
	}

	/** The bar pattern: '1' for a dark module, '0' for a light one. */
	public function modules() : string {
		return $this->modules ??= $this->encode();
	}

	/** The human-readable text. */
	abstract public function text() : string;

	abstract protected function encode() : string;

	/** @return array{int,int} quiet zone in modules, left and right */
	protected function quietModules() : array {
		return [10, 10];
	}

	/**
	 * Text placement, in modules from the first bar (negative values reach
	 * into the left quiet zone).
	 *
	 * @return list<array{string,float,float,bool}> text, from, to, spread over the range
	 */
	protected function textGroups() : array {
		return [[$this->text(), 0.0, (float) strlen( $this->modules() ), false]];
	}

	/** @return array<int,true> modules drawn as long guard bars */
	protected function guards() : array {
		return [];
	}

	protected function refresh() : void {
		[$q0, $q1] = $this->quietZone ? $this->quietModules() : [0, 0];
		$this->width = ( $q0 + strlen( $this->modules() ) + $q1 ) * $this->moduleWidth;
		$this->height = $this->barHeight + ( $this->showText ? max( 12.0, $this->moduleWidth * 8 ) * 1.25 : 0.0 );
	}

	protected function layout( float $w, float $h, FontManager $fonts ) : array {
		$modules = $this->modules();
		$n = strlen( $modules );
		[$q0, $q1] = $this->quietZone ? $this->quietModules() : [0, 0];
		$m = $w / ( $q0 + $n + $q1 );
		$ox = $q0 * $m;
		$groups = $this->showText ? array_filter( $this->textGroups(), static fn ( array $g ) : bool => '' !== trim( $g[0] ) ) : [];

		$face = $fonts->resolve( 'helvetica' );
		$fs = 0.0;
		if ( $groups ) {
			$fs = min( $h * 0.2, max( $m * 9, $h * 0.12 ) );
			foreach ( $groups as [$text, $from, $to] ) {
				$natural = $face->width( $text, $fs );
				$room = ( $to - $from ) * $m;
				if ( $natural > $room && $natural > 0 ) {
					$fs *= $room / $natural;
				}
			}
		}
		$textH = $fs > 0 ? $fs * 1.25 : 0.0;
		$barH = max( 0.0, $h - $textH );
		$guards = $this->guards();
		$guardH = $guards ? min( $h, $barH + $fs * 0.6 ) : $barH;

		$rects = [];
		foreach ( self::runs( array_map( static fn ( string $c ) : bool => '1' === $c, str_split( $modules ) ) ) as [$start, $len] ) {
			$rects[] = [$ox + $start * $m, 0.0, $len * $m, isset( $guards[$start] ) ? $guardH : $barH];
		}

		$texts = [];
		$baseline = $h - $fs * 0.22;
		foreach ( $groups as [$text, $from, $to, $spread] ) {
			$natural = $face->width( $text, $fs );
			$room = ( $to - $from ) * $m;
			$chars = max( 1, mb_strlen( $text ) );
			$spacing = $spread && $chars > 1 ? max( 0.0, ( $room - $natural ) / $chars ) : 0.0;
			$extent = $natural + $spacing * ( $chars - 1 );
			$texts[] = [$ox + $from * $m + ( $room - $extent ) / 2, $baseline, $text, $fs, $spacing];
		}
		return [$rects, $texts];
	}

	/**
	 * Expand a bar/space width pattern ("212222") into modules, starting
	 * with a bar.
	 */
	protected static function widths( string $pattern ) : string {
		$out = '';
		foreach ( str_split( $pattern ) as $i => $w ) {
			$out .= str_repeat( 0 === $i % 2 ? '1' : '0', (int) $w );
		}
		return $out;
	}
}
