<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Form;

use Callismart\PhpPdf\Color;
use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Writer\PdfString;

/**
 * An interactive form field (AcroForm). A field has a name, a value and
 * one or more widgets: the boxes on the pages where it is shown.
 *
 * Options shared by every field type:
 *
 * - tooltip (string): shown when hovering, and read by screen readers
 * - required, readOnly (bool)
 * - font (string): family for the text (default: Helvetica, or the
 *   document's default font in PDF/A), fontSize (points, 0 = fit the box)
 * - color: text colour; background: fill (null = none);
 *   border: border colour (null = none); borderWidth (points)
 * - align: left, center or right
 */
abstract class Field {
	private const COMMON = ['tooltip', 'required', 'readOnly', 'font', 'fontSize', 'color', 'background', 'border', 'borderWidth', 'align'];

	public ?string $tooltip = null;
	public bool $required = false;
	public bool $readOnly = false;
	public ?string $font = null;
	public float $fontSize = 0.0;
	public Color $color;
	public ?Color $background = null;
	public ?Color $border;
	public float $borderWidth = 1.0;
	public string $align = 'left';

	/** @var list<array{page:int,rect:array{float,float,float,float},state:?string}> */
	public array $widgets = [];

	/** @param array<string,mixed> $options */
	public function __construct( public readonly string $name, array $options = [] ) {
		if ( '' === $name || str_contains( $name, '.' ) ) {
			throw new PdfException( "Invalid field name '{$name}': use a non-empty name without dots" );
		}
		$this->color = Color::black();
		$this->border = Color::gray( 0.55 );
		$this->configure( $options );
	}

	/** Field type: Tx (text), Btn (buttons), Ch (choice) or Sig (signature). */
	abstract public function type() : string;

	/** Option names this type accepts besides the common ones. @return list<string> */
	abstract protected function ownOptions() : array;

	/** @param array<string,mixed> $o */
	abstract protected function applyOptions( array $o ) : void;

	/**
	 * Field dictionary entries besides the name and the widgets.
	 *
	 * @return array<string,mixed>
	 */
	abstract public function dictionary() : array;

	/** Whether the field shows text (and so needs a default appearance string). */
	public function hasText() : bool {
		return true;
	}

	/** @param array<string,mixed> $options */
	public function configure( array $options ) : void {
		$unknown = array_diff( array_keys( $options ), [...self::COMMON, ...$this->ownOptions()] );
		if ( $unknown ) {
			throw new PdfException( "Unknown option '" . reset( $unknown ) . "' for field '{$this->name}'" );
		}
		foreach ( $options as $k => $v ) {
			match ( $k ) {
				'tooltip' => $this->tooltip = null === $v ? null : (string) $v,
				'required' => $this->required = (bool) $v,
				'readOnly' => $this->readOnly = (bool) $v,
				'font' => $this->font = null === $v ? null : (string) $v,
				'fontSize' => $this->fontSize = max( 0.0, (float) $v ),
				'color' => $this->color = Color::of( $v ),
				'background' => $this->background = null === $v ? null : Color::of( $v ),
				'border' => $this->border = null === $v ? null : Color::of( $v ),
				'borderWidth' => $this->borderWidth = max( 0.0, (float) $v ),
				'align' => $this->align = self::alignment( (string) $v ),
				default => null,
			};
		}
		$this->applyOptions( array_diff_key( $options, array_flip( self::COMMON ) ) );
	}

	/** Field flags (Ff) common to all types. */
	protected function baseFlags() : int {
		return ( $this->readOnly ? 1 : 0 ) | ( $this->required ? 2 : 0 );
	}

	/** Quadding: 0 left, 1 centre, 2 right. */
	public function quadding() : int {
		return match ( $this->align ) {
			'center' => 1, 'right' => 2, default => 0,
		};
	}

	/** @internal add a widget of this field on a page (rect in points from the top left) */
	public function addWidget( int $page, float $x, float $y, float $w, float $h, ?string $state = null ) : void {
		if ( $w <= 0 || $h <= 0 ) {
			throw new PdfException( "Field '{$this->name}' needs a positive width and height" );
		}
		$this->widgets[] = ['page' => $page, 'rect' => [$x, $y, $w, $h], 'state' => $state];
	}

	protected static function text( string $s ) : PdfString {
		return PdfString::text( $s );
	}

	private static function alignment( string $v ) : string {
		$v = strtolower( $v );
		if ( ! in_array( $v, ['left', 'center', 'right'], true ) ) {
			throw new PdfException( "Unknown alignment '{$v}': use left, center or right" );
		}
		return $v;
	}
}
