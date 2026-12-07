<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Html\Layout;

use Callismart\PhpPdf\Html\Css\ComputedStyle;
use Callismart\PhpPdf\Html\Css\CssParser;

/**
 * CSS counters (counter-reset, counter-set, counter-increment) with the
 * scoping rules of CSS Lists: a counter created on an element is visible
 * to that element, its descendants and its following siblings.
 *
 * Elements are tracked by depth while the box tree is built in document
 * order: enter() before an element's content, leave() after it.
 *
 * @internal used by BoxBuilder
 */
final class Counters {
	/** @var array<string,list<array{int,int}>> name => stack of [value, owner depth] */
	private array $stacks = [];
	private int $depth = 0;

	/** Apply an element's counter properties and descend into it. */
	public function enter( ComputedStyle $style ) : void {
		$this->depth++;
		$this->apply( $style, $this->depth - 1 );
	}

	/** Leave the element entered last, dropping counters its children created. */
	public function leave() : void {
		foreach ( $this->stacks as $name => $stack ) {
			while ( $stack && end( $stack )[1] >= $this->depth ) {
				array_pop( $stack );
			}
			$this->stacks[$name] = $stack;
		}
		$this->depth--;
	}

	/**
	 * Apply counter properties of a ::before/::after box. Pseudo-elements
	 * are children of their element, so new counters belong to it.
	 */
	public function applyPseudo( ComputedStyle $style ) : void {
		$this->apply( $style, $this->depth );
	}

	public function value( string $name ) : int {
		$stack = $this->stacks[$name] ?? [];
		return $stack ? end( $stack )[0] : 0;
	}

	/** @return list<int> outermost first, for counters() */
	public function values( string $name ) : array {
		return array_map( static fn ( array $i ) : int => $i[0], $this->stacks[$name] ?? [] ) ?: [0];
	}

	/** @return array{array<string,list<array{int,int}>>,int} */
	public function snapshot() : array {
		return [$this->stacks, $this->depth];
	}

	/** @param array{array<string,list<array{int,int}>>,int} $state */
	public function restore( array $state ) : void {
		[$this->stacks, $this->depth] = $state;
	}

	private function apply( ComputedStyle $style, int $owner ) : void {
		foreach ( self::parse( $style->get( 'counter-reset' ), 0 ) as $name => $v ) {
			$stack = $this->stacks[$name] ?? [];
			if ( $stack && end( $stack )[1] === $owner ) {
				array_pop( $stack ); // a sibling's counter is replaced, not nested
			}
			$stack[] = [$v, $owner];
			$this->stacks[$name] = $stack;
		}
		foreach ( self::parse( $style->get( 'counter-set' ), 0 ) as $name => $v ) {
			$this->ensure( $name, $owner );
			$this->stacks[$name][count( $this->stacks[$name] ) - 1][0] = $v;
		}
		foreach ( self::parse( $style->get( 'counter-increment' ), 1 ) as $name => $v ) {
			$this->ensure( $name, $owner );
			$this->stacks[$name][count( $this->stacks[$name] ) - 1][0] += $v;
		}
	}

	private function ensure( string $name, int $owner ) : void {
		if ( empty( $this->stacks[$name] ) ) {
			$this->stacks[$name] = [[0, $owner]];
		}
	}

	/**
	 * Parse "name [int] name [int] ..." into name => value.
	 *
	 * @return array<string,int>
	 */
	public static function parse( string $value, int $default ) : array {
		$value = trim( $value );
		if ( '' === $value || 'none' === strtolower( $value ) ) {
			return [];
		}
		$out = [];
		$name = null;
		foreach ( CssParser::splitWhitespace( $value ) as $tok ) {
			if ( preg_match( '/^[+-]?\d+$/', $tok ) && null !== $name ) {
				$out[$name] = (int) $tok;
				$name = null;
			} elseif ( preg_match( '/^-?[a-z_][\w-]*$/i', $tok ) ) {
				$name = $tok;
				$out[$name] = $default;
			}
		}
		return $out;
	}

	/** Format a counter value in a list-style-type. */
	public static function format( int $n, string $style ) : string {
		return match ( strtolower( trim( $style ) ) ) {
			'none' => '',
			'disc' => "\u{2022}",
			'circle' => "\u{25E6}",
			'square' => "\u{25AA}",
			'decimal-leading-zero' => sprintf( '%02d', $n ),
			'lower-alpha', 'lower-latin' => self::alpha( $n ),
			'upper-alpha', 'upper-latin' => strtoupper( self::alpha( $n ) ),
			'lower-roman' => strtolower( self::roman( $n ) ),
			'upper-roman' => self::roman( $n ),
			'lower-greek' => $n > 0 ? ( mb_chr( 0x3B1 + ( ( $n - 1 ) % 24 ) ) ?: '' ) : (string) $n,
			default => (string) $n,
		};
	}

	public static function alpha( int $n ) : string {
		if ( $n <= 0 ) {
			return (string) $n;
		}
		$s = '';
		while ( $n > 0 ) {
			$n--;
			$s = chr( 97 + $n % 26 ) . $s;
			$n = intdiv( $n, 26 );
		}
		return $s;
	}

	public static function roman( int $n ) : string {
		if ( $n <= 0 || $n >= 4000 ) {
			return (string) $n;
		}
		$map = ['M' => 1000, 'CM' => 900, 'D' => 500, 'CD' => 400, 'C' => 100, 'XC' => 90, 'L' => 50, 'XL' => 40, 'X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1];
		$s = '';
		foreach ( $map as $r => $v ) {
			while ( $n >= $v ) {
				$s .= $r;
				$n -= $v;
			}
		}
		return $s;
	}
}
