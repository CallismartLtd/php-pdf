<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Conformance;

use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Font\FontInterface;
use Callismart\PhpPdf\Font\TrueTypeFont;
use Callismart\PhpPdf\Image\Image;
use Callismart\PhpPdf\Writer\ObjectStore;
use Callismart\PhpPdf\Writer\PdfReference;
use Callismart\PhpPdf\Writer\PdfString;

/**
 * PDF/A archival conformance (ISO 19005): parts 2 and 3, levels B (visual
 * appearance) and U (B plus searchable Unicode text).
 *
 * The document writer adds what PDF/A asks for (an sRGB output intent,
 * XMP identification, printable annotations) and this class checks what
 * it cannot fix on its own: fonts must be embedded, every character must
 * have a glyph, and colours must be RGB or gray.
 */
final class PdfA {
	/** Attachment relationships PDF/A-3 accepts (AFRelationship). */
	public const RELATIONSHIPS = ['Source', 'Data', 'Alternative', 'Supplement', 'Unspecified'];

	/** @var list<string> */
	private array $problems = [];

	private function __construct( public readonly int $part, public readonly string $level ) {}

	/** Parse "2b", "3u", "PDF/A-2B" … */
	public static function parse( string $spec ) : self {
		if ( ! preg_match( '/^(?:pdf\/?a-?)?([1-4])([abu])$/i', trim( $spec ), $m ) ) {
			throw new PdfException( "Unknown PDF/A level '{$spec}': use 2b, 2u, 3b or 3u" );
		}
		$part = (int) $m[1];
		$level = strtoupper( $m[2] );
		if ( 2 !== $part && 3 !== $part ) {
			throw new PdfException( "PDF/A-{$part} is not supported: use PDF/A-2 or PDF/A-3 (2b, 2u, 3b or 3u)" );
		}
		if ( 'A' === $level ) {
			throw new PdfException( "PDF/A-{$part}a needs a tagged (structured) PDF, which is not supported: use {$part}u or {$part}b" );
		}
		return new self( $part, $level );
	}

	public function name() : string {
		return "PDF/A-{$this->part}" . strtolower( $this->level );
	}

	/** The catalog's OutputIntents array: sRGB. */
	public function outputIntents( ObjectStore $store ) : array {
		$profile = $store->addStream( IccProfile::srgb(), ['N' => 3] );
		return [[
			'Type' => 'OutputIntent',
			'S' => 'GTS_PDFA1',
			'OutputConditionIdentifier' => PdfString::text( IccProfile::SRGB_DESCRIPTION ),
			'RegistryName' => PdfString::text( 'http://www.color.org' ),
			'Info' => PdfString::text( IccProfile::SRGB_DESCRIPTION ),
			'DestOutputProfile' => $profile,
		]];
	}

	/** Colours in a content stream: CMYK operators are not allowed with an RGB output intent. */
	public function checkContent( string $content, string $where ) : void {
		if ( preg_match( '/(?:^|\s)(?:-?[\d.]+\s+){4}[kK]\s/', $content ) ) {
			$this->problems[] = "{$where} uses CMYK colours; PDF/A files here use sRGB, so give colours in RGB or gray";
		}
	}

	/** @param list<FontInterface> $fonts */
	public function checkFonts( array $fonts ) : void {
		foreach ( $fonts as $font ) {
			if ( ! $font instanceof TrueTypeFont ) {
				$this->problems[] = "the built-in font '{$font->postScriptName()}' cannot be embedded; "
					. 'register a TrueType or OpenType font, make it the default with Document::setDefaultFont(), and call pdfA() before adding content';
				continue;
			}
			$missing = $font->missingCharacters();
			if ( $missing ) {
				$list = implode( ' ', array_map( static fn ( string $c ) : string => sprintf( "'%s' (U+%04X)", $c, mb_ord( $c, 'UTF-8' ) ), array_slice( $missing, 0, 10 ) ) );
				$this->problems[] = "the font '{$font->postScriptName()}' has no glyph for {$list}"
					. ( count( $missing ) > 10 ? ' and ' . ( count( $missing ) - 10 ) . ' more' : '' )
					. '; use a font that has them, or add one with Document::setFallbackFonts()';
			}
		}
	}

	/** @param list<Image> $images */
	public function checkImages( array $images ) : void {
		foreach ( $images as $image ) {
			if ( 'DeviceCMYK' === $image->colorSpace() ) {
				$this->problems[] = "a CMYK image ({$image->width}×{$image->height}) is used; PDF/A files here use sRGB, so convert it to RGB first";
			}
		}
	}

	/** @param list<array{name:string,mime:string}> $attachments */
	public function checkAttachments( array $attachments ) : void {
		if ( 2 !== $this->part ) {
			return;
		}
		foreach ( $attachments as $a ) {
			if ( 'application/pdf' !== $a['mime'] ) {
				$this->problems[] = "PDF/A-2 can only embed PDF/A files, not '{$a['name']}' ({$a['mime']}); use PDF/A-3 for other attachments";
			}
		}
	}

	public function fail( string $problem ) : void {
		$this->problems[] = $problem;
	}

	/** Throw if anything is not allowed. */
	public function assertValid() : void {
		if ( ! $this->problems ) {
			return;
		}
		$problems = array_values( array_unique( $this->problems ) );
		$this->problems = [];
		throw new PdfException( "The document cannot be saved as {$this->name()}:\n- " . implode( "\n- ", $problems ) );
	}
}
