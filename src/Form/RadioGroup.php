<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Form;

use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Writer\PdfName;

/**
 * Radio buttons sharing a name: one widget per choice, at most one on.
 * Options: style (circle by default), allowNone (whether clicking the
 * selected button turns it off; default false).
 */
final class RadioGroup extends CheckBox {
	/** The selected value, or null. */
	public ?string $value = null;
	public bool $allowNone = false;

	public function __construct( string $name, array $options = [] ) {
		$this->style = 'circle';
		parent::__construct( $name, $options );
	}

	protected function ownOptions() : array {
		return ['style', 'allowNone'];
	}

	protected function applyOptions( array $o ) : void {
		parent::applyOptions( array_diff_key( $o, ['allowNone' => true] ) );
		if ( isset( $o['allowNone'] ) ) {
			$this->allowNone = (bool) $o['allowNone'];
		}
	}

	/** @internal */
	public function addChoice( string $value, bool $checked ) : string {
		$value = self::stateName( $value );
		foreach ( $this->widgets as $w ) {
			if ( $w['state'] === $value ) {
				throw new PdfException( "Radio group '{$this->name}' already has a button with value '{$value}'" );
			}
		}
		if ( $checked ) {
			$this->value = $value;
		}
		return $value;
	}

	public function dictionary() : array {
		$v = new PdfName( $this->value ?? 'Off' );
		$flags = $this->baseFlags() | ( 1 << 15 ) | ( $this->allowNone ? 0 : 1 << 14 );
		return ['FT' => 'Btn', 'Ff' => $flags, 'V' => $v, 'DV' => $v];
	}

	public function stateOf( ?string $widgetState ) : string {
		return null !== $this->value && $widgetState === $this->value ? $this->value : 'Off';
	}

	public function onState( ?string $widgetState ) : string {
		return (string) $widgetState;
	}
}
