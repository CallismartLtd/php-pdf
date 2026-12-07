<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Html\Css;

use Callismart\PhpPdf\Text\Bidi;

/**
 * Applies the cascade: matches rules, orders declarations by importance,
 * origin, specificity and source order, resolves custom properties and
 * var(), expands shorthands and handles inheritance.
 */
final class StyleResolver {
	private const ORIGIN_UA = 0;
	private const ORIGIN_AUTHOR = 1;
	private const ORIGIN_INLINE = 2;

	/** @var array<string,list<array{rule:array,origin:int}>> */
	private array $index = [];
	private float $rootFontSize = 12.0;

	public function __construct( Stylesheet $ua, Stylesheet $author ) {
		foreach ( [[$ua, self::ORIGIN_UA], [$author, self::ORIGIN_AUTHOR]] as [$sheet, $origin] ) {
			foreach ( $sheet->rules as $rule ) {
				$this->index[$rule['selector']->indexKey()][] = ['rule' => $rule, 'origin' => $origin];
			}
		}
	}

	public function setRootFontSize( float $pt ) : void {
		$this->rootFontSize = $pt;
	}

	/**
	 * Compute the style of an element, or of its ::before/::after
	 * pseudo-element. Returns null for a pseudo-element without content.
	 */
	public function compute( \DOMElement $el, ?ComputedStyle $parent, ?string $pseudo = null, array $hints = [] ) : ?ComputedStyle {
		$decls = [];
		foreach ( $this->candidates( $el ) as ['rule' => $rule, 'origin' => $origin] ) {
			/** @var Selector $sel */
			$sel = $rule['selector'];
			if ( $sel->pseudoElement !== $pseudo || ! $sel->matches( $el ) ) {
				continue;
			}
			foreach ( $rule['declarations'] as $i => [$p, $v, $imp] ) {
				$decls[] = [$p, $v, $imp, $origin, $sel->specificity, $rule['order'] * 1000 + $i];
			}
		}
		if ( null === $pseudo ) {
			foreach ( $hints as $i => [$p, $v] ) {
				$decls[] = [$p, $v, false, self::ORIGIN_AUTHOR, -1, -1000 + $i];
			}
			$inline = $el->getAttribute( 'style' );
			if ( '' !== $inline ) {
				foreach ( CssParser::parseDeclarations( $inline ) as $i => [$p, $v, $imp] ) {
					$decls[] = [$p, $v, $imp, self::ORIGIN_INLINE, 0, $i];
				}
			}
		} elseif ( ! $decls ) {
			return null;
		}
		usort( $decls, function ( $a, $b ) {
			return [$a[2], $a[2] ? -$a[3] : $a[3], $a[4], $a[5]] <=> [$b[2], $b[2] ? -$b[3] : $b[3], $b[4], $b[5]];
		} );

		// Custom properties first (they are inherited).
		$custom = $parent?->custom ?? [];
		foreach ( $decls as [$p, $v] ) {
			if ( str_starts_with( $p, '--' ) ) {
				$custom[$p] = $v;
			}
		}
		foreach ( $custom as $k => $v ) {
			if ( str_contains( $v, 'var(' ) ) {
				$custom[$k] = self::substitute( $v, $custom, 0 ) ?? '';
			}
		}

		// The direction decides which side logical properties (margin-inline-start ...) mean.
		$direction = strtolower( $parent?->get( 'direction' ) ?? 'ltr' );
		foreach ( $decls as [$p, $v] ) {
			if ( 'direction' === $p && in_array( strtolower( trim( $v ) ), ['ltr', 'rtl'], true ) ) {
				$direction = strtolower( trim( $v ) );
			}
		}
		$autoDirection = null !== $el && ( 'auto' === strtolower( $el->getAttribute( 'dir' ) ) || ( 'bdi' === strtolower( $el->nodeName ) && ! $el->hasAttribute( 'dir' ) ) );
		if ( $autoDirection ) {
			// dir="auto": the direction of the first strong character
			$text = mb_substr( (string) $el->textContent, 0, 500 );
			$cps = array_map( static fn ( string $c ) : int => mb_ord( $c, 'UTF-8' ), mb_str_split( $text, 1, 'UTF-8' ) );
			$direction = 1 === Bidi::paragraphLevel( $cps, 'rtl' === $direction ? 1 : 0 ) ? 'rtl' : 'ltr';
		}
		$rtl = 'rtl' === $direction;

		$specified = [];
		if ( $autoDirection ) {
			$specified['direction'] = $direction;
		}
		foreach ( $decls as [$p, $v] ) {
			if ( str_starts_with( $p, '--' ) ) {
				continue;
			}
			if ( str_contains( $v, 'var(' ) ) {
				$v = self::substitute( $v, $custom, 0 );
				if ( null === $v ) {
					continue;
				}
			}
			$expanded = Shorthands::expand( $p, $v, $rtl );
			if ( null === $expanded ) {
				$specified[$p] = $v;
			} else {
				foreach ( $expanded as $lp => $lv ) {
					$specified[$lp] = $lv;
				}
			}
		}
		return $this->finish( $specified, $parent, $custom, $el );
	}

	/** Build a style for anonymous boxes, inheriting from a parent. */
	public function anonymous( ComputedStyle $parent, array $props = [] ) : ComputedStyle {
		return $this->finish( $props, $parent, $parent->custom, null );
	}

	/** @param array<string,string> $specified */
	private function finish( array $specified, ?ComputedStyle $parent, array $custom, ?\DOMElement $el ) : ComputedStyle {
		$props = [];
		// Inherit
		if ( null !== $parent ) {
			foreach ( ComputedStyle::INHERITED as $p => $_ ) {
				if ( isset( $parent->props[$p] ) ) {
					$props[$p] = $parent->props[$p];
				}
			}
		}
		foreach ( $specified as $p => $v ) {
			$lv = strtolower( trim( $v ) );
			if ( 'inherit' === $lv || ( 'unset' === $lv && isset( ComputedStyle::INHERITED[$p] ) ) ) {
				if ( null !== $parent && isset( $parent->props[$p] ) ) {
					$props[$p] = $parent->props[$p];
				} else {
					unset( $props[$p] );
				}
				continue;
			}
			if ( 'initial' === $lv || 'unset' === $lv || 'revert' === $lv ) {
				unset( $props[$p] );
				continue;
			}
			$props[$p] = trim( $v );
		}

		$parentSize = $parent?->fontSize ?? 12.0;
		$fontSize = $this->fontSize( $specified['font-size'] ?? null, $parentSize, null === $parent );
		$props['font-size'] = round( $fontSize, 4 ) . 'pt';
		$isRoot = null !== $el && $el->parentNode instanceof \DOMDocument;
		if ( $isRoot ) {
			$this->rootFontSize = $fontSize;
		}
		$root = $this->rootFontSize;

		// Make inherited relative lengths absolute.
		if ( isset( $specified['line-height'] ) ) {
			$lh = strtolower( trim( $props['line-height'] ?? 'normal' ) );
			if ( 'normal' !== $lh && ! is_numeric( $lh ) ) {
				$abs = Value::toPoints( $lh, $fontSize, $root, $fontSize );
				if ( null !== $abs ) {
					$props['line-height'] = round( $abs, 4 ) . 'pt';
				}
			}
		}
		foreach ( ['letter-spacing', 'word-spacing', 'text-indent', 'border-spacing'] as $p ) {
			if ( isset( $specified[$p] ) && isset( $props[$p] ) && ! str_contains( $props[$p], '%' ) ) {
				$parts = CssParser::splitWhitespace( $props[$p] );
				$abs = array_map( fn ( $x ) => ( $pt = Value::toPoints( $x, $fontSize, $root ) ) !== null ? round( $pt, 4 ) . 'pt' : $x, $parts );
				$props[$p] = implode( ' ', $abs );
			}
		}
		// currentcolor in 'color' means inherit
		if ( isset( $props['color'] ) && 'currentcolor' === strtolower( $props['color'] ) ) {
			$props['color'] = $parent?->props['color'] ?? '#000';
		}

		$style = new ComputedStyle( $props, $fontSize, $root, $custom, $parent );

		// Text decorations propagate to descendants.
		if ( null !== $parent ) {
			$style->decorations = $parent->decorations;
			$style->decorationColor = $parent->decorationColor;
			$style->decorationStyle = $parent->decorationStyle;
		}
		$line = strtolower( $props['text-decoration-line'] ?? 'none' );
		if ( 'none' !== $line && isset( $specified['text-decoration-line'] ) ) {
			foreach ( preg_split( '/\s+/', $line ) ?: [] as $d ) {
				$style->decorations[$d] = true;
			}
			$style->decorationColor = $style->color( 'text-decoration-color' ) ?? $style->color();
			$style->decorationStyle = strtolower( $props['text-decoration-style'] ?? 'solid' );
		} elseif ( 'none' === $line && isset( $specified['text-decoration-line'] ) && null !== $el && in_array( strtolower( $el->nodeName ), ['a'], true ) ) {
			// "text-decoration: none" on links is common; it only removes the link's own decoration.
			$style->decorations = $parent?->decorations ?? [];
		}
		return $style;
	}

	private function fontSize( ?string $v, float $parentSize, bool $isRoot ) : float {
		if ( null === $v ) {
			return $parentSize;
		}
		$lv = strtolower( trim( $v ) );
		$keywords = [
			'xx-small' => 7.0, 'x-small' => 7.5, 'small' => 9.75, 'medium' => 12.0, 'large' => 13.5,
			'x-large' => 18.0, 'xx-large' => 24.0, 'xxx-large' => 36.0,
		];
		if ( isset( $keywords[$lv] ) ) {
			return $keywords[$lv];
		}
		if ( 'smaller' === $lv ) {
			return $parentSize / 1.2;
		}
		if ( 'larger' === $lv ) {
			return $parentSize * 1.2;
		}
		if ( 'inherit' === $lv || 'unset' === $lv ) {
			return $parentSize;
		}
		if ( 'initial' === $lv ) {
			return 12.0;
		}
		// em and % are relative to the parent's font size
		$pt = Value::toPoints( $lv, $parentSize, $isRoot ? 12.0 : $this->rootFontSize, $parentSize );
		return null !== $pt && $pt > 0 ? $pt : $parentSize;
	}

	/** @return iterable<array{rule:array,origin:int}> */
	private function candidates( \DOMElement $el ) : iterable {
		$keys = ['*', strtolower( $el->nodeName )];
		if ( $el->hasAttribute( 'id' ) ) {
			$keys[] = '#' . $el->getAttribute( 'id' );
		}
		if ( $el->hasAttribute( 'class' ) ) {
			foreach ( preg_split( '/\s+/', trim( $el->getAttribute( 'class' ) ) ) ?: [] as $c ) {
				if ( '' !== $c ) {
					$keys[] = '.' . $c;
				}
			}
		}
		$seen = [];
		foreach ( array_unique( $keys ) as $k ) {
			foreach ( $this->index[$k] ?? [] as $entry ) {
				$id = spl_object_id( $entry['rule']['selector'] );
				if ( isset( $seen[$id] ) ) {
					continue;
				}
				$seen[$id] = true;
				yield $entry;
			}
		}
	}

	/**
	 * Replace var(--name, fallback) references.
	 *
	 * @param array<string,string> $custom
	 * @return string|null null when a variable is undefined without fallback
	 */
	public static function substitute( string $value, array $custom, int $depth ) : ?string {
		if ( $depth > 20 ) {
			return null;
		}
		$out = '';
		$len = strlen( $value );
		$i = 0;
		while ( $i < $len ) {
			$pos = stripos( $value, 'var(', $i );
			if ( false === $pos ) {
				$out .= substr( $value, $i );
				break;
			}
			$out .= substr( $value, $i, $pos - $i );
			$depthP = 0;
			$j = $pos + 3;
			for ( ; $j < $len; $j++ ) {
				if ( '(' === $value[$j] ) {
					$depthP++;
				} elseif ( ')' === $value[$j] && 0 === --$depthP ) {
					break;
				}
			}
			$inner = substr( $value, $pos + 4, $j - $pos - 4 );
			$comma = CssParser::splitTopLevel( $inner, ',' );
			$name = trim( $comma[0] ?? '' );
			$fallback = count( $comma ) > 1 ? trim( substr( $inner, strpos( $inner, ',' ) + 1 ) ) : null;
			if ( isset( $custom[$name] ) && '' !== trim( $custom[$name] ) ) {
				$rep = $custom[$name];
			} elseif ( null !== $fallback ) {
				$rep = $fallback;
			} else {
				return null;
			}
			if ( str_contains( $rep, 'var(' ) ) {
				$rep = self::substitute( $rep, $custom, $depth + 1 );
				if ( null === $rep ) {
					return null;
				}
			}
			$out .= $rep;
			$i = $j + 1;
		}
		return $out;
	}
}
