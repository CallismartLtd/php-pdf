<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Form;

use Callismart\PhpPdf\Exception\PdfException;

/**
 * A drop-down (combo box) or a list box. Choices are a list of labels,
 * or value => label pairs. Options: list (a list box instead of a
 * drop-down), multiple (list boxes: several selections), editable
 * (drop-downs: free text allowed), sort.
 */
final class ChoiceField extends Field {
	/** @var array<string,string> export value => label */
	public array $choices = [];
	/** @var list<string> selected export values */
	public array $selected = [];
	public bool $list = false;
	public bool $multiple = false;
	public bool $editable = false;
	public bool $sort = false;

	/**
	 * @param array<int|string,string> $choices
	 * @param string|list<string>|null $value
	 * @param array<string,mixed> $options
	 */
	public function __construct( string $name, array $choices, string|array|null $value = null, array $options = [] ) {
		parent::__construct( $name, $options );
		if ( ! $choices ) {
			throw new PdfException( "Choice field '{$name}' needs at least one choice" );
		}
		foreach ( $choices as $k => $label ) {
			$this->choices[array_is_list( $choices ) ? (string) $label : (string) $k] = (string) $label;
		}
		$values = null === $value ? [] : array_map( 'strval', (array) $value );
		if ( count( $values ) > 1 && ! $this->multiple ) {
			throw new PdfException( "Choice field '{$name}' has several values but is not 'multiple'" );
		}
		foreach ( $values as $v ) {
			if ( ! isset( $this->choices[$v] ) && ! $this->editable ) {
				throw new PdfException( "'{$v}' is not one of the choices of field '{$name}'" );
			}
		}
		$this->selected = $values;
	}

	public function type() : string {
		return 'Ch';
	}

	protected function ownOptions() : array {
		return ['list', 'multiple', 'editable', 'sort'];
	}

	protected function applyOptions( array $o ) : void {
		$this->list = (bool) ( $o['list'] ?? $this->list );
		$this->multiple = (bool) ( $o['multiple'] ?? $this->multiple );
		$this->editable = (bool) ( $o['editable'] ?? $this->editable );
		$this->sort = (bool) ( $o['sort'] ?? $this->sort );
		if ( $this->multiple && ! $this->list ) {
			throw new PdfException( "Field '{$this->name}': only list boxes ('list' => true) can be 'multiple'" );
		}
		if ( $this->editable && $this->list ) {
			throw new PdfException( "Field '{$this->name}': only drop-downs can be 'editable'" );
		}
	}

	public function dictionary() : array {
		$flags = $this->baseFlags()
			| ( $this->list ? 0 : 1 << 17 )
			| ( $this->editable ? 1 << 18 : 0 )
			| ( $this->sort ? 1 << 19 : 0 )
			| ( $this->multiple ? 1 << 21 : 0 );
		$opt = [];
		foreach ( $this->choices as $value => $label ) {
			$opt[] = (string) $value === $label ? self::text( $label ) : [self::text( (string) $value ), self::text( $label )];
		}
		$v = match ( count( $this->selected ) ) {
			0 => null,
			1 => self::text( $this->selected[0] ),
			default => array_map( self::text( ... ), $this->selected ),
		};
		$indices = [];
		if ( $this->multiple ) {
			$keys = array_map( 'strval', array_keys( $this->choices ) );
			foreach ( $this->selected as $s ) {
				$i = array_search( $s, $keys, true );
				if ( false !== $i ) {
					$indices[] = $i;
				}
			}
			sort( $indices );
		}
		return [
			'FT' => 'Ch',
			'Ff' => $flags ?: null,
			'Opt' => $opt,
			'V' => $v,
			'DV' => $v,
			'I' => $indices ?: null,
		];
	}

	/** The text a drop-down shows: the label of the selected value (or the free text). */
	public function displayText() : string {
		$v = $this->selected[0] ?? null;
		return null === $v ? '' : ( $this->choices[$v] ?? $v );
	}
}
