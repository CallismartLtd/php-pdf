<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Form;

/**
 * A text box. Options: multiline, password, maxLength (characters),
 * spellCheck (default true).
 */
final class TextField extends Field {
	public string $value = '';
	public bool $multiline = false;
	public bool $password = false;
	public ?int $maxLength = null;
	public bool $spellCheck = true;

	public function type() : string {
		return 'Tx';
	}

	protected function ownOptions() : array {
		return ['multiline', 'password', 'maxLength', 'spellCheck'];
	}

	protected function applyOptions( array $o ) : void {
		$this->multiline = (bool) ( $o['multiline'] ?? $this->multiline );
		$this->password = (bool) ( $o['password'] ?? $this->password );
		$this->spellCheck = (bool) ( $o['spellCheck'] ?? $this->spellCheck );
		if ( array_key_exists( 'maxLength', $o ) ) {
			$this->maxLength = null === $o['maxLength'] ? null : max( 1, (int) $o['maxLength'] );
		}
	}

	public function dictionary() : array {
		$flags = $this->baseFlags()
			| ( $this->multiline ? 1 << 12 : 0 )
			| ( $this->password ? 1 << 13 : 0 )
			| ( $this->spellCheck ? 0 : 1 << 22 );
		return [
			'FT' => 'Tx',
			'Ff' => $flags ?: null,
			'V' => self::text( $this->value ),
			'DV' => self::text( $this->value ),
			'MaxLen' => $this->maxLength,
		];
	}

	/** What the box shows: a password is masked. */
	public function displayText() : string {
		return $this->password ? str_repeat( '•', mb_strlen( $this->value, 'UTF-8' ) ) : $this->value;
	}
}
