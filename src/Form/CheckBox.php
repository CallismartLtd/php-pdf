<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Form;

use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Writer\PdfName;

/**
 * A check box. Options: exportValue (the value submitted when checked,
 * default "Yes"), style (check, cross, circle, square or diamond).
 */
class CheckBox extends Field {
	public const STYLES = ['check', 'cross', 'circle', 'square', 'diamond'];

	public bool $checked = false;
	public string $exportValue = 'Yes';
	public string $style = 'check';

	public function type() : string {
		return 'Btn';
	}

	public function hasText() : bool {
		return false;
	}

	protected function ownOptions() : array {
		return ['exportValue', 'style'];
	}

	protected function applyOptions( array $o ) : void {
		if ( isset( $o['exportValue'] ) ) {
			$this->exportValue = self::stateName( (string) $o['exportValue'] );
		}
		if ( isset( $o['style'] ) ) {
			$this->style = self::checkStyle( (string) $o['style'] );
		}
	}

	public function dictionary() : array {
		$v = new PdfName( $this->checked ? $this->exportValue : 'Off' );
		return ['FT' => 'Btn', 'Ff' => $this->baseFlags() ?: null, 'V' => $v, 'DV' => $v];
	}

	/** The appearance state of a widget: its "on" name, or Off. */
	public function stateOf( ?string $widgetState ) : string {
		return $this->checked ? $this->exportValue : 'Off';
	}

	/** The "on" state name of a widget. */
	public function onState( ?string $widgetState ) : string {
		return $this->exportValue;
	}

	protected static function stateName( string $v ) : string {
		if ( '' === $v || 'Off' === $v ) {
			throw new PdfException( "Invalid button value '{$v}': it cannot be empty or 'Off'" );
		}
		return $v;
	}

	protected static function checkStyle( string $style ) : string {
		$style = strtolower( $style );
		if ( ! in_array( $style, self::STYLES, true ) ) {
			throw new PdfException( "Unknown check style '{$style}': use " . implode( ', ', self::STYLES ) );
		}
		return $style;
	}
}
