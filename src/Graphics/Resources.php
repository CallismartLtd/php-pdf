<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Graphics;

use Callismart\PhpPdf\Font\FontInterface;
use Callismart\PhpPdf\Image\Image;
use Callismart\PhpPdf\Writer\ObjectStore;
use Callismart\PhpPdf\Writer\PdfReference;

/**
 * Document-wide registry of shared resources (fonts, images, graphics
 * states, shadings). Each resource gets a stable name such as /F1 or /Im3.
 */
final class Resources {
	/** @var array<string,array{string,FontInterface}> key => [name, font] */
	private array $fonts = [];
	/** @var array<string,array{string,Image}> hash => [name, image] */
	private array $images = [];
	/** @var array<string,array{string,array<string,mixed>}> */
	private array $states = [];
	/** @var array<string,array<string,mixed>> name => shading dict */
	private array $shadings = [];
	/** @var array<string,PdfReference> */
	private array $refs = [];

	private ?ObjectStore $refStore = null;

	public function font( FontInterface $font ) : string {
		$key = $font->key();
		return ( $this->fonts[$key] ??= ['F' . ( count( $this->fonts ) + 1 ), $font] )[0];
	}

	public function image( Image $image ) : string {
		return ( $this->images[$image->hash] ??= ['Im' . ( count( $this->images ) + 1 ), $image] )[0];
	}

	/** Graphics state for fill/stroke opacity and blend mode. */
	public function state( float $fillAlpha, float $strokeAlpha, ?string $blend = null ) : string {
		$key = round( $fillAlpha, 3 ) . '/' . round( $strokeAlpha, 3 ) . '/' . $blend;
		$dict = ['Type' => 'ExtGState', 'ca' => round( $fillAlpha, 3 ), 'CA' => round( $strokeAlpha, 3 )];
		if ( null !== $blend ) {
			$dict['BM'] = $blend;
		}
		return ( $this->states[$key] ??= ['GS' . ( count( $this->states ) + 1 ), $dict] )[0];
	}

	/** @param array<string,mixed> $dict */
	public function shading( array $dict ) : string {
		$name = 'Sh' . ( count( $this->shadings ) + 1 );
		$this->shadings[$name] = $dict;
		return $name;
	}

	/**
	 * Reference for a named resource, reserving an object number on first use.
	 */
	public function ref( ObjectStore $store, string $name ) : PdfReference {
		// References belong to one output pass: rendering a document twice
		// must not reuse object numbers reserved in a previous store.
		if ( $this->refStore !== $store ) {
			$this->refStore = $store;
			$this->refs = [];
		}
		return $this->refs[$name] ??= $store->reserve();
	}

	/** Category of a resource name for the page /Resources dictionary. */
	public static function category( string $name ) : string {
		return match ( true ) {
			str_starts_with( $name, 'Im' ) => 'XObject',
			str_starts_with( $name, 'GS' ) => 'ExtGState',
			str_starts_with( $name, 'Sh' ) => 'Shading',
			default => 'Font',
		};
	}

	/**
	 * The fonts and images the output in $store refers to.
	 *
	 * @return array{fonts:list<FontInterface>,images:list<Image>}
	 */
	public function used( ObjectStore $store ) : array {
		$out = ['fonts' => [], 'images' => []];
		if ( $this->refStore !== $store ) {
			return $out;
		}
		foreach ( $this->fonts as [$name, $font] ) {
			if ( isset( $this->refs[$name] ) ) {
				$out['fonts'][] = $font;
			}
		}
		foreach ( $this->images as [$name, $image] ) {
			if ( isset( $this->refs[$name] ) ) {
				$out['images'][] = $image;
			}
		}
		return $out;
	}

	/** Write every referenced resource into the store. */
	public function writeAll( ObjectStore $store ) : void {
		if ( $this->refStore !== $store ) {
			return;
		}
		foreach ( $this->fonts as [$name, $font] ) {
			if ( isset( $this->refs[$name] ) ) {
				$font->embed( $store, $this->refs[$name] );
			}
		}
		foreach ( $this->images as [$name, $image] ) {
			if ( isset( $this->refs[$name] ) ) {
				$image->embed( $store, $this->refs[$name] );
			}
		}
		foreach ( $this->states as [$name, $dict] ) {
			if ( isset( $this->refs[$name] ) ) {
				$store->add( $dict, $this->refs[$name] );
			}
		}
		foreach ( $this->shadings as $name => $dict ) {
			if ( isset( $this->refs[$name] ) ) {
				$store->add( $dict, $this->refs[$name] );
			}
		}
	}
}
