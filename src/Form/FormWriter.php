<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Form;

use Callismart\PhpPdf\Color;
use Callismart\PhpPdf\Font\FontFace;
use Callismart\PhpPdf\Font\FontManager;
use Callismart\PhpPdf\Font\TrueTypeFont;
use Callismart\PhpPdf\Graphics\Canvas;
use Callismart\PhpPdf\Graphics\Resources;
use Callismart\PhpPdf\Graphics\TextWrapper;
use Callismart\PhpPdf\Writer\ObjectStore;
use Callismart\PhpPdf\Writer\PdfName;
use Callismart\PhpPdf\Writer\PdfReference;
use Callismart\PhpPdf\Writer\PdfString;

/**
 * Writes form fields: one widget annotation per box, with appearance
 * streams so every viewer (and print) shows the values, and the
 * document's AcroForm dictionary.
 *
 * @internal used by Document
 */
final class FormWriter {
	/** Characters a viewer may need to type into a field set in an embedded font. */
	private const TYPING = " !\"#$%&'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~"
		. '¡¢£¤¥¦§¨©ª«¬®¯°±²³´µ¶·¸¹º»¼½¾¿ÀÁÂÃÄÅÆÇÈÉÊËÌÍÎÏÐÑÒÓÔÕÖ×ØÙÚÛÜÝÞßàáâãäåæçèéêëìíîïðñòóôõö÷øùúûüýþÿ€–—‘’“”•…';

	/** @var array<string,PdfReference> field name => field object */
	private array $fieldRefs = [];
	/** @var array<string,list<PdfReference>> field name => widget objects (fields with several widgets) */
	private array $kids = [];
	/** @var array<string,Field> */
	private array $fields = [];
	/** @var array<string,true> fonts used by fields, by resource name */
	private array $fonts = [];
	private bool $signed = false;

	public function __construct(
		private readonly ObjectStore $store,
		private readonly Resources $resources,
		private readonly FontManager $fontManager,
	) {}

	/**
	 * Write the widget $index of a field on a page; returns the annotation
	 * to list in the page's /Annots.
	 */
	public function widget( Field $field, int $index, PdfReference $page, float $pageHeight ) : PdfReference {
		$this->fields[$field->name] = $field;
		$single = 1 === count( $field->widgets ) && ! $field instanceof RadioGroup;
		$fieldRef = $this->fieldRefs[$field->name] ??= $this->store->reserve();

		$wd = $field->widgets[$index];
		[$x, $y, $w, $h] = $wd['rect'];
		$dict = [
			'Type' => 'Annot',
			'Subtype' => 'Widget',
			'Rect' => [$x, $pageHeight - $y - $h, $x + $w, $pageHeight - $y],
			'F' => 4, // printable
			'P' => $page,
			'BS' => ['W' => null !== $field->border ? $field->borderWidth : 0, 'S' => new PdfName( 'S' )],
			'MK' => $this->mk( $field ),
		];
		if ( $field instanceof CheckBox ) {
			$on = $field->onState( $wd['state'] );
			$dict['AP'] = ['N' => [
				$on => $this->appearance( $field, $w, $h, true ),
				'Off' => $this->appearance( $field, $w, $h, false ),
			]];
			$dict['AS'] = new PdfName( $field->stateOf( $wd['state'] ) );
		} else {
			$dict['AP'] = ['N' => $this->appearance( $field, $w, $h, false )];
		}
		if ( $field->hasText() ) {
			$dict['DA'] = PdfString::text( $this->defaultAppearance( $field ) );
			$dict['Q'] = $field->quadding() ?: null;
		}

		if ( $single ) {
			$this->store->add( $this->fieldEntries( $field ) + $dict, $fieldRef );
			return $fieldRef;
		}
		$ref = $this->store->add( ['Parent' => $fieldRef] + $dict );
		$this->kids[$field->name][] = $ref;
		return $ref;
	}

	/** @internal the document has a signature field */
	public function markSigned() : void {
		$this->signed = true;
	}

	/** @internal register a field written elsewhere (a signature field) */
	public function addField( string $name, PdfReference $ref ) : void {
		$this->fieldRefs[$name] = $ref;
	}

	/** Write the fields with several widgets and return the AcroForm dictionary. */
	public function acroForm() : ?array {
		if ( ! $this->fieldRefs ) {
			return null;
		}
		foreach ( $this->kids as $name => $kids ) {
			$field = $this->fields[$name];
			$parent = $this->fieldEntries( $field ) + ['Kids' => $kids];
			if ( $field->hasText() ) {
				$parent['DA'] = PdfString::text( $this->defaultAppearance( $field ) );
			}
			$this->store->add( $parent, $this->fieldRefs[$name] );
		}
		$fonts = [];
		foreach ( array_keys( $this->fonts ) as $name ) {
			$fonts[$name] = $this->resources->ref( $this->store, $name );
		}
		$form = ['Fields' => array_values( $this->fieldRefs )];
		if ( $fonts ) {
			$form['DR'] = ['Font' => $fonts];
			$first = array_key_first( $fonts );
			$form['DA'] = PdfString::text( "/{$first} 0 Tf 0 g" );
		}
		if ( $this->signed ) {
			$form['SigFlags'] = 3; // signatures exist; save incrementally
		}
		return $form;
	}

	/** @return array<string,mixed> */
	private function fieldEntries( Field $field ) : array {
		return ['T' => PdfString::text( $field->name ), 'TU' => null !== $field->tooltip ? PdfString::text( $field->tooltip ) : null] + $field->dictionary();
	}

	/** @return array<string,mixed> */
	private function mk( Field $field ) : array {
		$rgb = static fn ( ?Color $c ) : ?array => null === $c || $c->isTransparent() ? null : array_map( 'floatval', $c->toRgb() );
		$mk = ['BC' => $rgb( $field->border ), 'BG' => $rgb( $field->background )];
		if ( $field instanceof CheckBox ) {
			// the ZapfDingbats character viewers use to redraw the mark
			$mk['CA'] = PdfString::text( match ( $field->style ) {
				'cross' => '8', 'circle' => 'l', 'square' => 'n', 'diamond' => 'u', default => '4',
			} );
		}
		return array_filter( $mk, static fn ( $v ) : bool => null !== $v );
	}

	private function face( Field $field ) : FontFace {
		return $this->fontManager->resolve( $field->font ?? 'helvetica' );
	}

	/** The default appearance string (font, size, colour) viewers use when the value is edited. */
	private function defaultAppearance( Field $field ) : string {
		$face = $this->face( $field );
		$name = $this->resources->font( $face->font );
		$this->fonts[$name] = true;
		// reserve it now: the resources are written before the AcroForm dictionary
		$this->resources->ref( $this->store, $name );
		if ( $face->font instanceof TrueTypeFont ) {
			// keep the glyphs for typing in the subset
			$face->font->useText( self::TYPING );
		}
		return "/{$name} " . $this->number( $field->fontSize ) . ' Tf ' . $field->color->withAlpha( 1.0 )->operator();
	}

	private function number( float $v ) : string {
		return \Callismart\PhpPdf\Writer\Serializer::number( $v );
	}

	// ------------------------------------------------------------------
	// Appearances
	// ------------------------------------------------------------------

	private function appearance( Field $field, float $w, float $h, bool $on ) : PdfReference {
		$c = new Canvas( $this->resources, $h );
		$round = $field instanceof RadioGroup && 'circle' === $field->style;
		$bw = null !== $field->border ? $field->borderWidth : 0.0;

		if ( null !== $field->background && ! $field->background->isTransparent() ) {
			$c->fillColor( $field->background );
			$round ? $c->ellipse( $w / 2, $h / 2, $w / 2, $h / 2 ) : $c->rect( 0, 0, $w, $h );
			$c->fill();
		}
		if ( $bw > 0 && null !== $field->border && ! $field->border->isTransparent() ) {
			$c->strokeColor( $field->border )->lineWidth( $bw );
			$round
				? $c->ellipse( $w / 2, $h / 2, ( $w - $bw ) / 2, ( $h - $bw ) / 2 )
				: $c->rect( $bw / 2, $bw / 2, $w - $bw, $h - $bw );
			$c->stroke();
		}

		if ( $field instanceof CheckBox ) {
			if ( $on ) {
				$this->mark( $c, $field, $w, $h, $bw );
			}
		} else {
			$c->raw( "/Tx BMC\n" );
			$c->save();
			$c->rect( $bw, $bw, $w - 2 * $bw, $h - 2 * $bw )->clip();
			if ( $field instanceof ChoiceField && $field->list ) {
				$this->listItems( $c, $field, $w, $h, $bw );
			} elseif ( $field instanceof TextField && $field->multiline ) {
				$this->multiline( $c, $field, $field->displayText(), $w, $h, $bw );
			} else {
				$text = $field instanceof TextField ? $field->displayText() : ( $field instanceof ChoiceField ? $field->displayText() : '' );
				$this->singleLine( $c, $field, $text, $w, $h, $bw );
			}
			$c->restore();
			$c->raw( "EMC\n" );
		}

		$res = [];
		foreach ( $c->usedResources() as $name ) {
			$res[Resources::category( $name )][$name] = $this->resources->ref( $this->store, $name );
		}
		return $this->store->addStream( $c->content(), [
			'Type' => 'XObject',
			'Subtype' => 'Form',
			'BBox' => [0, 0, (float) $w, (float) $h],
			'Resources' => $res ?: ['ProcSet' => [new PdfName( 'PDF' )]],
		] );
	}

	private function size( Field $field, FontFace $face, string $text, float $w, float $h, float $pad ) : float {
		if ( $field->fontSize > 0 ) {
			return $field->fontSize;
		}
		$size = min( 12.0, max( 4.0, ( $h - 2 * $pad ) * 0.72 ) );
		$tw = $face->width( $text, $size );
		if ( $tw > $w - 2 * $pad && $tw > 0 ) {
			$size = max( 4.0, $size * ( $w - 2 * $pad ) / $tw );
		}
		return $size;
	}

	private function singleLine( Canvas $c, Field $field, string $text, float $w, float $h, float $bw ) : void {
		if ( '' === $text ) {
			return;
		}
		$face = $this->face( $field );
		$pad = $bw + 2;
		$size = $this->size( $field, $face, $text, $w, $h, $pad );
		$asc = $face->font->ascent() * $size / 1000;
		$desc = $face->font->descent() * $size / 1000;
		$baseline = $h / 2 + ( $asc + $desc ) / 2;
		$this->line( $c, $field, $face, $text, $size, $baseline, $w, $pad );
	}

	private function multiline( Canvas $c, Field $field, string $text, float $w, float $h, float $bw ) : void {
		$face = $this->face( $field );
		$pad = $bw + 2;
		$size = $field->fontSize > 0 ? $field->fontSize : 10.0;
		$lead = $size * 1.15;
		$y = $pad + $face->font->ascent() * $size / 1000;
		foreach ( TextWrapper::wrap( $text, $face, $size, $w - 2 * $pad ) as $line ) {
			if ( $y - $lead > $h ) {
				break;
			}
			$this->line( $c, $field, $face, $line, $size, $y, $w, $pad );
			$y += $lead;
		}
	}

	private function listItems( Canvas $c, ChoiceField $field, float $w, float $h, float $bw ) : void {
		$face = $this->face( $field );
		$pad = $bw + 2;
		$size = $field->fontSize > 0 ? $field->fontSize : 10.0;
		$lead = $size * 1.15;
		$top = $bw;
		foreach ( $field->choices as $value => $label ) {
			if ( $top > $h ) {
				break;
			}
			if ( in_array( (string) $value, $field->selected, true ) ) {
				$c->fillColor( Color::rgb( 153, 191, 219 ) )->rect( $bw, $top, $w - 2 * $bw, $lead )->fill();
			}
			$baseline = $top + $lead / 2 + ( $face->font->ascent() + $face->font->descent() ) * $size / 2000;
			$this->line( $c, $field, $face, $label, $size, $baseline, $w, $pad );
			$top += $lead;
		}
	}

	private function line( Canvas $c, Field $field, FontFace $face, string $text, float $size, float $baseline, float $w, float $pad ) : void {
		$tw = $face->width( $text, $size );
		$x = match ( $field->align ) {
			'center' => ( $w - $tw ) / 2,
			'right' => $w - $pad - $tw,
			default => $pad,
		};
		$c->text( $x, $baseline, $text, $face, $size, $field->color );
	}

	/** The mark of a checked box or a selected radio button. */
	private function mark( Canvas $c, CheckBox $field, float $w, float $h, float $bw ) : void {
		$s = min( $w, $h ) - 2 * $bw;
		$cx = $w / 2;
		$cy = $h / 2;
		$c->fillColor( $field->color )->strokeColor( $field->color );
		switch ( $field->style ) {
			case 'circle':
				$c->circle( $cx, $cy, $s * 0.25 )->fill();
				break;
			case 'square':
				$c->rect( $cx - $s * 0.25, $cy - $s * 0.25, $s * 0.5, $s * 0.5 )->fill();
				break;
			case 'diamond':
				$c->polygon( [[$cx, $cy - $s * 0.32], [$cx + $s * 0.32, $cy], [$cx, $cy + $s * 0.32], [$cx - $s * 0.32, $cy]] )->fill();
				break;
			case 'cross':
				$d = $s * 0.28;
				$c->lineWidth( max( 0.8, $s * 0.12 ) )->lineCap( 'round' )
					->moveTo( $cx - $d, $cy - $d )->lineTo( $cx + $d, $cy + $d )
					->moveTo( $cx + $d, $cy - $d )->lineTo( $cx - $d, $cy + $d )->stroke();
				break;
			default: // check
				$c->lineWidth( max( 0.8, $s * 0.12 ) )->lineCap( 'round' )->lineJoin( 'round' )
					->moveTo( $cx - $s * 0.3, $cy + $s * 0.02 )
					->lineTo( $cx - $s * 0.08, $cy + $s * 0.25 )
					->lineTo( $cx + $s * 0.32, $cy - $s * 0.25 )->stroke();
		}
	}
}
