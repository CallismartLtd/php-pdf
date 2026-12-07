<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Html\Layout;

use Callismart\PhpPdf\Barcode\Barcode;
use Callismart\PhpPdf\Barcode\LinearBarcode;
use Callismart\PhpPdf\Font\FontFace;
use Callismart\PhpPdf\Font\FontManager;
use Callismart\PhpPdf\Html\Css\ComputedStyle;
use Callismart\PhpPdf\Html\Css\CssParser;
use Callismart\PhpPdf\Html\Css\StyleResolver;
use Callismart\PhpPdf\Html\Css\Value;
use Callismart\PhpPdf\Image\Image;
use Callismart\PhpPdf\Svg\SvgImage;

/**
 * Builds the box tree from the DOM and computed styles: generates
 * anonymous boxes, flattens inline content into atoms, creates list
 * markers, ::before/::after content and table structures.
 */
final class BoxBuilder {
	private const BLOCK_DISPLAYS = [
		'block', 'list-item', 'table', 'flex', 'grid', 'flow-root', 'table-caption',
		'table-row-group', 'table-header-group', 'table-footer-group', 'table-row', 'table-cell',
		'table-column', 'table-column-group',
	];

	/** @var \WeakMap<ComputedStyle,FontFace> */
	private \WeakMap $faces;
	/** @var array<string,list<FontFace>> */
	private array $fallbackCache = [];

	/** @var list<Box> */
	public array $runningElements = [];

	public readonly Counters $counters;

	/** Image-loader key prefix for an inline <svg> extracted before parsing. */
	public const INLINE_SVG = 'phppdf-inline-svg:';

	/**
	 * @param \Closure(string): (Image|SvgImage|null) $imageLoader
	 */
	public function __construct(
		private readonly StyleResolver $resolver,
		private readonly FontManager $fonts,
		private readonly \Closure $imageLoader,
	) {
		$this->faces = new \WeakMap();
		$this->counters = new Counters();
	}

	public function face( ComputedStyle $style ) : FontFace {
		return $this->faces[$style] ??= $this->fonts->resolve( $style->fontFamilies(), $style->fontWeight(), $style->fontStyle() );
	}

	/** @return list<FontFace> */
	private function fallbacks( ComputedStyle $style ) : array {
		$families = $style->fontFamilies();
		$key = $style->fontWeight() . $style->fontStyle() . '|' . implode( ',', $families );
		return $this->fallbackCache[$key] ??= $this->fonts->fallbackFaces( $style->fontWeight(), $style->fontStyle(), $families );
	}

	/** Build the root box for the <html> element. */
	public function buildRoot( \DOMElement $html ) : Box {
		$style = $this->resolver->compute( $html, null, null, [] );
		$root = new Box( Box::BLOCK, $style, $html );
		$this->applyCommon( $root, $html, $style );
		$this->counters->enter( $style );
		$this->buildContainer( $root, $html, $style );
		$this->counters->leave();
		return $root;
	}

	/** Build a box for an element; null if it generates none. */
	public function buildElement( \DOMElement $el, ComputedStyle $style ) : ?Box {
		if ( 'none' === $style->display() ) {
			return null; // display: none elements do not touch counters
		}
		$this->counters->enter( $style );
		try {
			return $this->buildElementBox( $el, $style );
		} finally {
			$this->counters->leave();
		}
	}

	private function buildElementBox( \DOMElement $el, ComputedStyle $style ) : ?Box {
		$display = $style->display();
		$tag = strtolower( $el->nodeName );
		if ( 'img' === $tag || 'image' === $tag ) {
			return $this->buildImage( $el, $style );
		}
		if ( 'barcode' === $tag ) {
			return $this->buildBarcode( $el, $style );
		}
		if ( 'svg' === $tag && $el->hasAttribute( 'data-phppdf-svg' ) ) {
			return $this->buildImage( $el, $style, self::INLINE_SVG . $el->getAttribute( 'data-phppdf-svg' ) );
		}
		if ( in_array( $tag, ['svg', 'video', 'iframe', 'canvas', 'object', 'embed', 'audio'], true ) ) {
			return null;
		}
		$kind = match ( $display ) {
			'flex', 'inline-flex' => Box::FLEX,
			'grid', 'inline-grid' => Box::GRID,
			'table', 'inline-table' => Box::TABLE,
			default => Box::BLOCK,
		};
		$box = new Box( $kind, $style, $el );
		$this->applyCommon( $box, $el, $style );
		$box->inline = in_array( $display, ['inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'inline'], true );
		$box->listItem = 'list-item' === $display;

		if ( 'input' === $tag || 'select' === $tag || 'textarea' === $tag ) {
			$this->buildFormControl( $box, $el, $style );
			return $box;
		}
		match ( $kind ) {
			Box::TABLE => $this->buildTable( $box, $el, $style ),
			Box::FLEX, Box::GRID => $this->buildItems( $box, $el, $style ),
			default => $this->buildContainer( $box, $el, $style ),
		};
		return $box;
	}

	private function applyCommon( Box $box, \DOMElement $el, ComputedStyle $style ) : void {
		$pos = strtolower( $style->get( 'position' ) );
		if ( str_starts_with( $pos, 'running(' ) ) {
			$box->running = trim( substr( $pos, 8, -1 ) );
		} else {
			$box->position = in_array( $pos, ['absolute', 'fixed', 'relative', 'sticky'], true ) ? ( 'sticky' === $pos ? 'relative' : $pos ) : 'static';
			$box->fixed = 'fixed' === $pos;
		}
		$float = strtolower( $style->get( 'float' ) );
		$box->float = in_array( $float, ['left', 'right', 'inline-start', 'inline-end'], true )
			? ( in_array( $float, ['right', 'inline-end'], true ) ? 'right' : 'left' ) : 'none';
		$id = $el->getAttribute( 'id' );
		if ( '' === $id && 'a' === strtolower( $el->nodeName ) ) {
			$id = $el->getAttribute( 'name' );
		}
		$box->id = '' !== $id ? $id : null;
		if ( 'a' === strtolower( $el->nodeName ) && $el->hasAttribute( 'href' ) ) {
			$box->href = $el->getAttribute( 'href' );
		}
		if ( preg_match( '/^h([1-6])$/', strtolower( $el->nodeName ), $m ) ) {
			$box->headingLevel = (int) $m[1];
		}
	}

	// ------------------------------------------------------------------
	// Block containers & inline content
	// ------------------------------------------------------------------

	/**
	 * Fill a block container with block children or inline atoms.
	 */
	private function buildContainer( Box $box, \DOMElement $el, ComputedStyle $style ) : void {
		$acc = (object) ['blocks' => [], 'atoms' => [], 'space' => true, 'counter' => null];
		$tag = strtolower( $el->nodeName );
		if ( 'ol' === $tag || 'ul' === $tag || 'menu' === $tag ) {
			$acc->counter = $this->listStart( $el );
		}
		if ( $box->listItem && 'inside' === strtolower( $style->get( 'list-style-position' ) ) ) {
			$markerText = $this->markerText( $style, $box->marker ?? '1.' );
			$this->addText( $acc, $markerText . ' ', $style, [], 'pre' );
		}
		$this->pseudo( $acc, $el, $style, 'before', [] );
		$this->walk( $acc, $el, $style, [] );
		$this->pseudo( $acc, $el, $style, 'after', [] );

		if ( ! $acc->blocks ) {
			$box->atoms = self::meaningful( $acc->atoms ) ? $acc->atoms : [];
			return;
		}
		$this->flush( $acc, $style );
		$box->children = $acc->blocks;
	}

	private function listStart( \DOMElement $el ) : array {
		$count = 0;
		foreach ( $el->childNodes as $c ) {
			if ( $c instanceof \DOMElement && 'li' === strtolower( $c->nodeName ) ) {
				$count++;
			}
		}
		$reversed = $el->hasAttribute( 'reversed' );
		$start = $el->hasAttribute( 'start' ) ? (int) $el->getAttribute( 'start' ) : ( $reversed ? $count : 1 );
		return ['next' => $start, 'step' => $reversed ? -1 : 1];
	}

	/** @param list<InlineAtom> $atoms */
	private static function meaningful( array $atoms ) : bool {
		foreach ( $atoms as $a ) {
			if ( InlineAtom::SPACE !== $a->type && InlineAtom::OPEN !== $a->type && InlineAtom::CLOSE !== $a->type ) {
				return true;
			}
		}
		return false;
	}

	private function flush( object $acc, ComputedStyle $parentStyle ) : void {
		if ( self::meaningful( $acc->atoms ) ) {
			$anon = new Box( Box::BLOCK, $this->resolver->anonymous( $parentStyle ), null );
			$anon->anonymous = true;
			$anon->atoms = $acc->atoms;
			$acc->blocks[] = $anon;
		}
		$acc->atoms = [];
		$acc->space = true;
	}

	/** @param list<InlineSpan> $spans */
	private function walk( object $acc, \DOMElement $el, ComputedStyle $style, array $spans ) : void {
		foreach ( $el->childNodes as $node ) {
			if ( $node instanceof \DOMText ) {
				if ( $node instanceof \DOMComment ) {
					continue;
				}
				$this->addText( $acc, $node->nodeValue ?? '', $style, $spans, null );
				continue;
			}
			if ( ! $node instanceof \DOMElement ) {
				continue;
			}
			$cs = $this->resolver->compute( $node, $style, null, $this->hints( $node ) );
			$display = $cs->display();
			if ( 'none' === $display ) {
				continue;
			}
			$tag = strtolower( $node->nodeName );
			if ( 'br' === $tag ) {
				$atom = new InlineAtom( InlineAtom::BREAK, $cs );
				$atom->spans = $spans;
				$this->metrics( $atom, $cs );
				$acc->atoms[] = $atom;
				$acc->space = true;
				continue;
			}
			$pos = strtolower( $cs->get( 'position' ) );
			$outOfFlow = in_array( $pos, ['absolute', 'fixed'], true ) || str_starts_with( $pos, 'running(' );
			$floated = ! in_array( strtolower( $cs->get( 'float' ) ), ['none', ''], true );
			if ( 'contents' === $display ) {
				$this->counters->enter( $cs );
				$this->pseudo( $acc, $node, $cs, 'before', $spans );
				$this->walk( $acc, $node, $cs, $spans );
				$this->pseudo( $acc, $node, $cs, 'after', $spans );
				$this->counters->leave();
				continue;
			}
			if ( $outOfFlow || $floated || in_array( $display, self::BLOCK_DISPLAYS, true ) ) {
				$countersBefore = $this->counters->snapshot();
				$child = $this->buildElement( $node, $cs );
				if ( null === $child ) {
					continue;
				}
				if ( null !== $child->running ) {
					$this->runningElements[] = $child;
					continue;
				}
				if ( $child->listItem ) {
					$acc->counter ??= ['next' => 1, 'step' => 1];
					if ( $node->hasAttribute( 'value' ) ) {
						$acc->counter['next'] = (int) $node->getAttribute( 'value' );
					}
					$child->marker = $this->formatMarker( $cs, $acc->counter['next'] );
					$acc->counter['next'] += $acc->counter['step'];
					// Inside markers were not known when the children were built; rebuild.
					if ( 'inside' === strtolower( $cs->get( 'list-style-position' ) ) && Box::BLOCK === $child->kind ) {
						$child->children = [];
						$child->atoms = null;
						// replay counters so the rebuild sees the same values
						$this->counters->restore( $countersBefore );
						$this->counters->enter( $cs );
						$this->buildContainer( $child, $node, $cs );
						$this->counters->leave();
					}
				}
				if ( $floated || $outOfFlow ) {
					// Floats and positioned boxes are block-level siblings of the inline run.
					$this->flush( $acc, $style );
					$acc->blocks[] = $child;
					continue;
				}
				$this->flush( $acc, $style );
				$acc->blocks[] = $child;
				continue;
			}
			if ( 'inline' === $display && ! in_array( $tag, ['img', 'svg', 'barcode', 'input', 'select', 'textarea', 'button'], true ) ) {
				$span = $this->span( $node, $cs );
				[$bidiOpen, $bidiClose] = self::bidiControls( $cs, $node );
				if ( $span->startWidth() > 0 || '' !== $bidiOpen ) {
					$open = new InlineAtom( InlineAtom::OPEN, $cs );
					$open->span = $span;
					$open->width = $span->startWidth();
					$open->spans = [...$spans, $span];
					$open->bidi = $bidiOpen;
					$acc->atoms[] = $open;
				}
				$inner = [...$spans, $span];
				$this->counters->enter( $cs );
				$this->pseudo( $acc, $node, $cs, 'before', $inner );
				$this->walk( $acc, $node, $cs, $inner );
				$this->pseudo( $acc, $node, $cs, 'after', $inner );
				$this->counters->leave();
				if ( $span->endWidth() > 0 || '' !== $bidiClose ) {
					$close = new InlineAtom( InlineAtom::CLOSE, $cs );
					$close->span = $span;
					$close->width = $span->endWidth();
					$close->spans = $inner;
					$close->bidi = $bidiClose;
					$acc->atoms[] = $close;
				}
				continue;
			}
			// Atomic inline (inline-block, image, form control ...)
			$child = $this->buildElement( $node, $cs );
			if ( null === $child ) {
				$alt = $node->getAttribute( 'alt' );
				if ( 'img' === $tag && '' !== $alt ) {
					$this->addText( $acc, $alt, $cs, $spans, null );
				}
				continue;
			}
			$child->inline = true;
			$atom = new InlineAtom( InlineAtom::ATOMIC, $cs );
			$atom->box = $child;
			$atom->spans = $spans;
			$atom->breakAfter = true;
			$acc->atoms[] = $atom;
			$acc->space = false;
		}
	}

	/**
	 * Directional formatting characters that open and close an inline
	 * element for its unicode-bidi value (CSS Writing Modes, 2.4.2).
	 *
	 * @return array{string,string}
	 */
	private static function bidiControls( ComputedStyle $cs, \DOMElement $el ) : array {
		$rtl = 'rtl' === strtolower( $cs->get( 'direction' ) );
		$isolate = $rtl ? "\u{2067}" : "\u{2066}"; // RLI / LRI
		$override = $rtl ? "\u{202E}" : "\u{202D}"; // RLO / LRO
		return match ( strtolower( $cs->get( 'unicode-bidi' ) ) ) {
			'embed' => [$rtl ? "\u{202B}" : "\u{202A}", "\u{202C}"],
			'isolate' => [$isolate, "\u{2069}"],
			'bidi-override' => [$override, "\u{202C}"],
			'isolate-override' => [$isolate . $override, "\u{202C}\u{2069}"],
			'plaintext' => ["\u{2068}", "\u{2069}"], // FSI
			default => ['', ''],
		};
	}

	private function span( \DOMElement $el, ComputedStyle $cs ) : InlineSpan {
		$span = new InlineSpan( $cs, $el );
		if ( 'a' === strtolower( $el->nodeName ) && $el->hasAttribute( 'href' ) ) {
			$span->href = $el->getAttribute( 'href' );
		}
		$id = $el->getAttribute( 'id' ) ?: ( 'a' === strtolower( $el->nodeName ) ? $el->getAttribute( 'name' ) : '' );
		$span->id = '' !== $id ? $id : null;
		$sides = ['top', 'right', 'bottom', 'left'];
		foreach ( $sides as $i => $side ) {
			$span->padding[$i] = max( 0, $cs->length( "padding-{$side}", 0 ) ?? 0 );
			$span->border[$i] = $cs->borderWidth( $side );
		}
		$span->margin = [$cs->length( 'margin-left', 0 ) ?? 0, $cs->length( 'margin-right', 0 ) ?? 0];
		$bg = $cs->color( 'background-color' );
		$span->decorated = ( null !== $bg && ! $bg->isTransparent() ) || array_sum( $span->border ) > 0 || 'none' !== $cs->get( 'background-image' );
		return $span;
	}

	/** @param list<InlineSpan> $spans */
	private function pseudo( object $acc, \DOMElement $el, ComputedStyle $style, string $which, array $spans ) : void {
		$ps = $this->resolver->compute( $el, $style, $which );
		if ( null === $ps ) {
			return;
		}
		$content = trim( $ps->get( 'content' ) );
		if ( '' === $content || in_array( strtolower( $content ), ['none', 'normal'], true ) || 'none' === $ps->display() ) {
			return;
		}
		$this->counters->applyPseudo( $ps );
		$text = $this->contentText( $content, $el );
		if ( '' === $text ) {
			return;
		}
		$display = $ps->display();
		if ( in_array( $display, self::BLOCK_DISPLAYS, true ) || 'inline-block' === $display ) {
			$box = new Box( Box::BLOCK, $ps, null );
			$box->inline = 'inline-block' === $display;
			$inner = (object) ['blocks' => [], 'atoms' => [], 'space' => true, 'counter' => null];
			$this->addText( $inner, $text, $ps, [], null );
			$box->atoms = $inner->atoms;
			if ( $box->inline ) {
				$atom = new InlineAtom( InlineAtom::ATOMIC, $ps );
				$atom->box = $box;
				$atom->spans = $spans;
				$acc->atoms[] = $atom;
				$acc->space = false;
			} else {
				$this->flush( $acc, $style );
				$acc->blocks[] = $box;
			}
			return;
		}
		$span = $this->span( $el, $ps );
		$span->href = null;
		$span->id = null;
		$inner = [...$spans, $span];
		if ( $span->startWidth() > 0 ) {
			$open = new InlineAtom( InlineAtom::OPEN, $ps );
			$open->span = $span;
			$open->width = $span->startWidth();
			$open->spans = $inner;
			$acc->atoms[] = $open;
		}
		$this->addText( $acc, $text, $ps, $inner, null );
		if ( $span->endWidth() > 0 ) {
			$close = new InlineAtom( InlineAtom::CLOSE, $ps );
			$close->span = $span;
			$close->width = $span->endWidth();
			$close->spans = $inner;
			$acc->atoms[] = $close;
		}
	}

	/** Evaluate a CSS content value. */
	public function contentText( string $content, ?\DOMElement $el ) : string {
		$out = '';
		foreach ( CssParser::splitWhitespace( $content ) as $tok ) {
			$lt = strtolower( $tok );
			if ( '"' === $tok[0] || "'" === $tok[0] ) {
				$out .= Value::unquote( $tok );
			} elseif ( preg_match( '/^attr\(\s*([\w-]+)\s*\)$/i', $tok, $m ) ) {
				$out .= $el?->getAttribute( $m[1] ) ?? '';
			} elseif ( preg_match( '/^counter\(\s*(page|pages)\s*(?:,\s*([\w-]+))?\)$/i', $tok, $m ) ) {
				$out .= '{{' . strtolower( $m[1] ) . ( isset( $m[2] ) ? ':' . strtolower( $m[2] ) : '' ) . '}}';
			} elseif ( preg_match( '/^counter\(\s*([\w-]+)\s*(?:,\s*([\w-]+))?\s*\)$/i', $tok, $m ) ) {
				$out .= Counters::format( $this->counters->value( $m[1] ), $m[2] ?? 'decimal' );
			} elseif ( preg_match( '/^counters\(\s*([\w-]+)\s*,\s*("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')\s*(?:,\s*([\w-]+))?\s*\)$/i', $tok, $m ) ) {
				$style = $m[3] ?? 'decimal';
				$parts = array_map( static fn ( int $v ) : string => Counters::format( $v, $style ), $this->counters->values( $m[1] ) );
				$out .= implode( Value::unquote( $m[2] ), $parts );
			} elseif ( 'open-quote' === $lt ) {
				$out .= "\u{201C}";
			} elseif ( 'close-quote' === $lt ) {
				$out .= "\u{201D}";
			}
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// Text atoms
	// ------------------------------------------------------------------

	/**
	 * @param list<InlineSpan> $spans
	 */
	public function addText( object $acc, string $text, ComputedStyle $style, array $spans, ?string $forceWhiteSpace ) : void {
		$ws = $forceWhiteSpace ?? strtolower( $style->get( 'white-space' ) );
		$preserveSpaces = in_array( $ws, ['pre', 'pre-wrap', 'break-spaces'], true );
		$preserveNewlines = $preserveSpaces || 'pre-line' === $ws;
		$wrap = ! in_array( $ws, ['nowrap', 'pre'], true );

		$text = str_replace( ["\r\n", "\r", "\u{00AD}"], ["\n", "\n", ''], $text );
		$transform = strtolower( $style->get( 'text-transform' ) );
		$text = match ( $transform ) {
			'uppercase' => mb_strtoupper( $text ),
			'lowercase' => mb_strtolower( $text ),
			'capitalize' => preg_replace_callback( '/(^|[\s\-"(\[])(\p{Ll})/u', fn ( $m ) => $m[1] . mb_strtoupper( $m[2] ), $text ) ?? $text,
			default => $text,
		};
		if ( $preserveSpaces ) {
			$text = str_replace( "\t", '    ', $text );
		}

		$face = $this->face( $style );
		$size = $style->fontSize;
		$ls = $style->letterSpacing();
		$wsExtra = $style->wordSpacing();
		$fallbacks = $this->fallbacks( $style );

		$lines = $preserveNewlines ? explode( "\n", $text ) : [preg_replace( '/\s+/u', ' ', $text ) ?? $text];
		foreach ( $lines as $li => $line ) {
			if ( $li > 0 ) {
				$br = new InlineAtom( InlineAtom::BREAK, $style );
				$br->spans = $spans;
				$this->metrics( $br, $style );
				$acc->atoms[] = $br;
				$acc->space = true;
			}
			if ( ! $preserveSpaces ) {
				$line = preg_replace( '/[ \t\n\f]+/', ' ', $line ) ?? $line;
			}
			// Tokenize into words and spaces
			preg_match_all( '/( +)|([^ ]+)/u', $line, $m, PREG_SET_ORDER );
			foreach ( $m as $tok ) {
				if ( ( $tok[1] ?? '' ) !== '' ) {
					if ( ! $preserveSpaces ) {
						if ( $acc->space ) {
							continue;
						}
						$spaces = ' ';
					} else {
						$spaces = $tok[1];
					}
					$atom = new InlineAtom( InlineAtom::SPACE, $style );
					$atom->text = $spaces;
					$atom->runs = [[$spaces, $face]];
					$atom->width = $face->width( $spaces, $size, $ls ) + $wsExtra * strlen( $spaces );
					$atom->breakAfter = $wrap;
					$atom->spans = $spans;
					$this->metrics( $atom, $style );
					$acc->atoms[] = $atom;
					$acc->space = ! $preserveSpaces;
					continue;
				}
				foreach ( $this->segments( $tok[2] ) as [$word, $breakAfter] ) {
					$atom = new InlineAtom( InlineAtom::WORD, $style );
					$atom->text = $word;
					$atom->runs = $fallbacks ? self::splitRuns( $word, $face, $fallbacks ) : [[$word, $face]];
					$w = 0;
					foreach ( $atom->runs as [$t, $f] ) {
						$w += $f->width( $t, $size, $ls );
					}
					$atom->width = $w;
					$atom->breakAfter = $breakAfter && $wrap;
					$atom->spans = $spans;
					$atom->dynamic = str_contains( $word, '{{page' );
					if ( $atom->dynamic ) {
						$atom->width = $face->width( preg_replace( '/\{\{pages?(:[\w-]+)?\}\}/', '000', $word ) ?? $word, $size, $ls );
					}
					$this->metrics( $atom, $style );
					$acc->atoms[] = $atom;
					$acc->space = false;
				}
			}
		}
	}

	/**
	 * Split a word at internal break opportunities (CJK characters,
	 * hyphens, zero-width spaces).
	 *
	 * @return list<array{string,bool}> [text, break allowed after]
	 */
	private function segments( string $word ) : array {
		if ( ! preg_match( '/[\x{2E80}-\x{9FFF}\x{AC00}-\x{D7AF}\x{F900}-\x{FAFF}\x{FF00}-\x{FFEF}\x{200B}\-\/]/u', $word ) ) {
			return [[$word, false]];
		}
		$out = [];
		$buf = '';
		$chars = mb_str_split( $word );
		$n = count( $chars );
		foreach ( $chars as $i => $ch ) {
			$cp = mb_ord( $ch );
			if ( 0x200B === $cp ) {
				if ( '' !== $buf ) {
					$out[] = [$buf, true];
					$buf = '';
				}
				continue;
			}
			$cjk = ( $cp >= 0x2E80 && $cp <= 0x9FFF ) || ( $cp >= 0xAC00 && $cp <= 0xD7AF ) || ( $cp >= 0xF900 && $cp <= 0xFAFF ) || ( $cp >= 0xFF00 && $cp <= 0xFFEF );
			if ( $cjk ) {
				if ( '' !== $buf ) {
					$out[] = [$buf, true];
					$buf = '';
				}
				$out[] = [$ch, true];
				continue;
			}
			$buf .= $ch;
			if ( ( '-' === $ch || '/' === $ch ) && $i > 0 && $i < $n - 1 && mb_strlen( $buf ) > 1 ) {
				$out[] = [$buf, true];
				$buf = '';
			}
		}
		if ( '' !== $buf ) {
			$out[] = [$buf, false];
		} elseif ( $out ) {
			$out[count( $out ) - 1][1] = false;
		}
		return $out;
	}

	/**
	 * @param list<FontFace> $fallbacks
	 * @return list<array{string,FontFace}>
	 */
	public static function splitRuns( string $text, FontFace $face, array $fallbacks ) : array {
		return \Callismart\PhpPdf\Page::splitByFont( $text, $face, $fallbacks );
	}

	private function metrics( InlineAtom $atom, ComputedStyle $style ) : void {
		$face = $this->face( $style );
		$size = $style->fontSize;
		$atom->ascent = $face->font->ascent() * $size / 1000;
		$atom->descent = -$face->font->descent() * $size / 1000;
	}

	/**
	 * Replace {{page}} / {{pages}} placeholders in a (cloned) box with real
	 * numbers and re-measure the affected words.
	 */
	public function resolveDynamic( Box $box, int $page, int $total ) : void {
		foreach ( $box->atoms ?? [] as $a ) {
			if ( $a->dynamic ) {
				$a->text = self::substituteCounters( $a->text, $page, $total );
				$face = $a->runs[0][1];
				$a->runs = [[$a->text, $face]];
				$a->width = $face->width( $a->text, $a->style->fontSize, $a->style->letterSpacing() );
				$a->dynamic = false;
			}
			if ( null !== $a->box ) {
				$this->resolveDynamic( $a->box, $page, $total );
			}
		}
		foreach ( $box->children as $c ) {
			$this->resolveDynamic( $c, $page, $total );
		}
	}

	public static function substituteCounters( string $text, int $page, int $total ) : string {
		return preg_replace_callback( '/\{\{(page|pages)(?::([\w-]+))?\}\}/', function ( $m ) use ( $page, $total ) {
			$n = 'page' === $m[1] ? $page : $total;
			return match ( $m[2] ?? '' ) {
				'lower-roman' => strtolower( self::roman( $n ) ),
				'upper-roman' => self::roman( $n ),
				'lower-alpha', 'lower-latin' => self::alpha( $n ),
				'upper-alpha', 'upper-latin' => strtoupper( self::alpha( $n ) ),
				'decimal-leading-zero' => sprintf( '%02d', $n ),
				default => (string) $n,
			};
		}, $text ) ?? $text;
	}

	// ------------------------------------------------------------------
	// Lists
	// ------------------------------------------------------------------

	private function formatMarker( ComputedStyle $style, int $n ) : string {
		$type = strtolower( $style->get( 'list-style-type' ) );
		if ( str_starts_with( $type, '"' ) || str_starts_with( $type, "'" ) ) {
			return 'text:' . Value::unquote( $type );
		}
		return match ( $type ) {
			'none' => '',
			'disc', 'circle', 'square' => $type,
			'decimal-leading-zero' => sprintf( '%02d.', $n ),
			'lower-alpha', 'lower-latin' => self::alpha( $n ) . '.',
			'upper-alpha', 'upper-latin' => strtoupper( self::alpha( $n ) ) . '.',
			'lower-roman' => strtolower( self::roman( $n ) ) . '.',
			'upper-roman' => self::roman( $n ) . '.',
			'lower-greek' => ( mb_chr( 0x3B1 + ( ( $n - 1 ) % 24 ) ) ?: '' ) . '.',
			default => $n . '.',
		};
	}

	private function markerText( ComputedStyle $style, string $marker ) : string {
		return match ( $marker ) {
			'disc' => "\u{2022}",
			'circle' => "\u{25E6}",
			'square' => "\u{25AA}",
			'' => '',
			default => str_starts_with( $marker, 'text:' ) ? substr( $marker, 5 ) : $marker,
		};
	}

	private static function alpha( int $n ) : string {
		$s = '';
		while ( $n > 0 ) {
			$n--;
			$s = chr( 97 + $n % 26 ) . $s;
			$n = intdiv( $n, 26 );
		}
		return $s;
	}

	private static function roman( int $n ) : string {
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

	// ------------------------------------------------------------------
	// Replaced elements & form controls
	// ------------------------------------------------------------------

	private function buildImage( \DOMElement $el, ComputedStyle $style, ?string $src = null ) : ?Box {
		$src ??= trim( $el->getAttribute( 'src' ) );
		if ( '' === $src && $el->hasAttribute( 'srcset' ) ) {
			$src = trim( explode( ' ', trim( explode( ',', $el->getAttribute( 'srcset' ) )[0] ) )[0] );
		}
		$img = '' !== $src ? ( $this->imageLoader )( $src ) : null;
		if ( null === $img ) {
			return null;
		}
		$box = new Box( Box::IMAGE, $style, $el );
		$this->applyCommon( $box, $el, $style );
		$box->image = $img;
		$box->inline = ! in_array( $style->display(), self::BLOCK_DISPLAYS, true );
		return $box;
	}

	/**
	 * <barcode type="qr" value="…"> (or the value as text content). The
	 * bars take the CSS colour; width and height come from CSS.
	 * Invalid data throws: a silently missing barcode is worse.
	 */
	private function buildBarcode( \DOMElement $el, ComputedStyle $style ) : Box {
		$value = $el->hasAttribute( 'value' ) ? $el->getAttribute( 'value' ) : trim( $el->textContent );
		$flag = static fn ( string $name, bool $default ) : bool => $el->hasAttribute( $name )
			? ! in_array( strtolower( trim( $el->getAttribute( $name ) ) ), ['false', 'no', 'off', '0', 'none', 'hide'], true )
			: $default;
		$code = Barcode::create( $el->getAttribute( 'type' ) ?: 'qr', $value, [
			'errorCorrection' => $el->getAttribute( 'ec' ) ?: ( $el->getAttribute( 'error-correction' ) ?: 'M' ),
			'checksum' => $flag( 'checksum', false ),
		] );
		$code->quietZone( $flag( 'quiet-zone', true ) );
		if ( $code instanceof LinearBarcode ) {
			$code->showText( $flag( 'text', true ) );
		}
		$color = $style->color();
		if ( null !== $color ) {
			$code->color( $color );
		}
		$box = new Box( Box::IMAGE, $style, $el );
		$this->applyCommon( $box, $el, $style );
		$box->image = $code;
		$box->inline = ! in_array( $style->display(), self::BLOCK_DISPLAYS, true );
		return $box;
	}

	private function buildFormControl( Box $box, \DOMElement $el, ComputedStyle $style ) : void {
		$tag = strtolower( $el->nodeName );
		$type = strtolower( $el->getAttribute( 'type' ) );
		$acc = (object) ['blocks' => [], 'atoms' => [], 'space' => true, 'counter' => null];
		if ( 'input' === $tag && in_array( $type, ['checkbox', 'radio'], true ) ) {
			// the mark is drawn as a shape (the built-in fonts have no check mark)
			$box->control = $type;
			$box->controlSelected = $el->hasAttribute( 'checked' ) ? [0] : [];
			$this->addText( $acc, "\u{00A0}", $style, [], 'pre' );
		} elseif ( 'input' === $tag && 'hidden' === $type ) {
			$box->atoms = [];
			$box->style->props['display'] = 'none';
			return;
		} elseif ( 'select' === $tag && ( $el->hasAttribute( 'multiple' ) || (int) $el->getAttribute( 'size' ) > 1 ) ) {
			// a list box: one option per line, the selected ones highlighted
			$box->control = 'listbox';
			$labels = [];
			foreach ( $el->getElementsByTagName( 'option' ) as $i => $opt ) {
				$labels[] = trim( $opt->textContent );
				if ( $opt->hasAttribute( 'selected' ) ) {
					$box->controlSelected[] = $i;
				}
			}
			$this->addText( $acc, implode( "\n", $labels ) ?: "\u{00A0}", $style, [], 'pre' );
		} elseif ( 'select' === $tag ) {
			$label = '';
			foreach ( $el->getElementsByTagName( 'option' ) as $i => $opt ) {
				if ( 0 === $i || $opt->hasAttribute( 'selected' ) ) {
					$label = $opt->textContent;
				}
			}
			// room for the drop-down arrow, drawn as a shape
			$box->control = 'select';
			$this->addText( $acc, $label . "\u{00A0}\u{00A0}\u{00A0}\u{00A0}", $style, [], null );
		} elseif ( 'textarea' === $tag ) {
			$this->addText( $acc, $el->textContent, $style, [], 'pre-wrap' );
		} else {
			$value = $el->getAttribute( 'value' );
			if ( '' === $value && in_array( $type, ['submit', 'button', 'reset'], true ) ) {
				$value = ucfirst( $type ?: 'submit' );
			}
			$this->addText( $acc, '' !== $value ? $value : ( $el->getAttribute( 'placeholder' ) ?: "\u{00A0}" ), $style, [], 'pre' );
		}
		$box->atoms = $acc->atoms;
	}

	// ------------------------------------------------------------------
	// Flex / grid items
	// ------------------------------------------------------------------

	private function buildItems( Box $box, \DOMElement $el, ComputedStyle $style ) : void {
		$acc = (object) ['blocks' => [], 'atoms' => [], 'space' => true, 'counter' => null];
		$this->pseudo( $acc, $el, $style, 'before', [] );
		foreach ( $el->childNodes as $node ) {
			if ( $node instanceof \DOMText && ! $node instanceof \DOMComment ) {
				$this->addText( $acc, $node->nodeValue ?? '', $style, [], null );
				continue;
			}
			if ( ! $node instanceof \DOMElement ) {
				continue;
			}
			$cs = $this->resolver->compute( $node, $style, null, $this->hints( $node ) );
			if ( 'none' === $cs->display() ) {
				continue;
			}
			$this->flush( $acc, $style );
			$child = $this->buildElement( $node, $cs );
			if ( null === $child ) {
				continue;
			}
			if ( null !== $child->running ) {
				$this->runningElements[] = $child;
				continue;
			}
			$child->inline = false; // flex/grid items are blockified
			$acc->blocks[] = $child;
		}
		$this->pseudo( $acc, $el, $style, 'after', [] );
		$this->flush( $acc, $style );
		$box->children = $acc->blocks;
	}

	// ------------------------------------------------------------------
	// Tables
	// ------------------------------------------------------------------

	private function buildTable( Box $table, \DOMElement $el, ComputedStyle $style ) : void {
		$groups = [];
		$captions = [];
		$anon = null;
		foreach ( $el->childNodes as $node ) {
			if ( ! $node instanceof \DOMElement ) {
				continue;
			}
			$cs = $this->resolver->compute( $node, $style, null, $this->hints( $node ) );
			$display = $cs->display();
			if ( 'none' === $display ) {
				continue;
			}
			switch ( $display ) {
				case 'table-caption':
					$cap = new Box( Box::CAPTION, $cs, $node );
					$this->buildContainer( $cap, $node, $cs );
					$captions[] = $cap;
					break;
				case 'table-column-group':
				case 'table-column':
					$this->columnSpecs( $table, $node, $cs );
					break;
				case 'table-row-group':
				case 'table-header-group':
				case 'table-footer-group':
					$g = new Box( Box::ROW_GROUP, $cs, $node );
					$g->headerGroup = 'table-header-group' === $display;
					$g->footerGroup = 'table-footer-group' === $display;
					$this->buildRows( $g, $node, $cs );
					$groups[] = $g;
					$anon = null;
					break;
				case 'table-row':
					if ( null === $anon ) {
						$anon = new Box( Box::ROW_GROUP, $this->resolver->anonymous( $style ), null );
						$anon->anonymous = true;
						$groups[] = $anon;
					}
					$row = $this->buildRow( $node, $cs );
					if ( null !== $row ) {
						$anon->children[] = $row;
					}
					break;
			}
		}
		// thead first, tfoot last
		usort( $groups, fn ( Box $a, Box $b ) => ( $b->headerGroup <=> $a->headerGroup ) ?: ( $a->footerGroup <=> $b->footerGroup ) );
		$table->children = [...$captions, ...$groups];
	}

	private function columnSpecs( Box $table, \DOMElement $node, ComputedStyle $cs ) : void {
		if ( 'colgroup' === strtolower( $node->nodeName ) ) {
			$hasCols = false;
			foreach ( $node->childNodes as $c ) {
				if ( $c instanceof \DOMElement && 'col' === strtolower( $c->nodeName ) ) {
					$hasCols = true;
					$this->columnSpecs( $table, $c, $this->resolver->compute( $c, $cs, null, $this->hints( $c ) ) );
				}
			}
			if ( $hasCols ) {
				return;
			}
		}
		$span = max( 1, (int) ( $node->getAttribute( 'span' ) ?: 1 ) );
		$w = $cs->get( 'width' );
		for ( $i = 0; $i < $span; $i++ ) {
			$table->columnSpecs[] = 'auto' === $w ? null : $w;
		}
	}

	private function buildRows( Box $group, \DOMElement $el, ComputedStyle $style ) : void {
		foreach ( $el->childNodes as $node ) {
			if ( ! $node instanceof \DOMElement ) {
				continue;
			}
			$cs = $this->resolver->compute( $node, $style, null, $this->hints( $node ) );
			if ( 'none' === $cs->display() ) {
				continue;
			}
			$row = $this->buildRow( $node, $cs );
			if ( null !== $row ) {
				$group->children[] = $row;
			}
		}
	}

	private function buildRow( \DOMElement $el, ComputedStyle $style ) : ?Box {
		$row = new Box( Box::ROW, $style, $el );
		foreach ( $el->childNodes as $node ) {
			if ( ! $node instanceof \DOMElement ) {
				continue;
			}
			$cs = $this->resolver->compute( $node, $style, null, $this->hints( $node ) );
			if ( 'none' === $cs->display() ) {
				continue;
			}
			$cell = new Box( Box::CELL, $cs, $node );
			$this->applyCommon( $cell, $node, $cs );
			$cell->colspan = max( 1, min( 1000, (int) ( $node->getAttribute( 'colspan' ) ?: 1 ) ) );
			$cell->rowspan = max( 1, min( 65534, (int) ( $node->getAttribute( 'rowspan' ) ?: 1 ) ) );
			$this->buildContainer( $cell, $node, $cs );
			$row->children[] = $cell;
		}
		return $row;
	}

	// ------------------------------------------------------------------
	// Presentational hints from legacy HTML attributes
	// ------------------------------------------------------------------

	/** @return list<array{string,string}> */
	public function hints( \DOMElement $el ) : array {
		$tag = strtolower( $el->nodeName );
		$h = [];
		$len = function ( string $v ) : ?string {
			$v = trim( $v );
			if ( '' === $v ) {
				return null;
			}
			if ( preg_match( '/^\d+(\.\d+)?$/', $v ) ) {
				return $v . 'px';
			}
			if ( preg_match( '/^\d+(\.\d+)?%$/', $v ) ) {
				return $v;
			}
			return null;
		};
		if ( in_array( $tag, ['img', 'table', 'td', 'th', 'col', 'colgroup', 'hr', 'canvas', 'video', 'iframe', 'input'], true ) ) {
			if ( $el->hasAttribute( 'width' ) && ( $w = $len( $el->getAttribute( 'width' ) ) ) !== null ) {
				$h[] = ['width', $w];
			}
			if ( $el->hasAttribute( 'height' ) && ( $v = $len( $el->getAttribute( 'height' ) ) ) !== null && 'col' !== $tag ) {
				$h[] = ['height', $v];
			}
		}
		if ( 'textarea' === $tag ) {
			// rows and cols, as browsers size a textarea
			$h[] = ['height', round( max( 1, (int) ( $el->getAttribute( 'rows' ) ?: 2 ) ) * 1.2, 2 ) . 'em'];
			if ( (int) $el->getAttribute( 'cols' ) > 0 ) {
				$h[] = ['width', round( (int) $el->getAttribute( 'cols' ) * 0.55, 2 ) . 'em'];
			}
		}
		if ( 'select' === $tag && ( $el->hasAttribute( 'multiple' ) || (int) $el->getAttribute( 'size' ) > 1 ) ) {
			// a list box shows "size" rows (4 by default)
			$rows = (int) $el->getAttribute( 'size' ) > 1 ? (int) $el->getAttribute( 'size' ) : 4;
			$h[] = ['height', round( $rows * 1.15, 2 ) . 'em'];
		}
		if ( $el->hasAttribute( 'bgcolor' ) ) {
			$h[] = ['background-color', $el->getAttribute( 'bgcolor' )];
		}
		if ( $el->hasAttribute( 'align' ) ) {
			$a = strtolower( $el->getAttribute( 'align' ) );
			if ( 'table' === $tag || 'img' === $tag ) {
				if ( 'center' === $a && 'table' === $tag ) {
					$h[] = ['margin-left', 'auto'];
					$h[] = ['margin-right', 'auto'];
				} elseif ( 'left' === $a || 'right' === $a ) {
					$h[] = ['float', $a];
				}
			} elseif ( in_array( $a, ['left', 'right', 'center', 'justify'], true ) ) {
				$h[] = ['text-align', $a];
			}
		}
		if ( $el->hasAttribute( 'valign' ) ) {
			$h[] = ['vertical-align', strtolower( $el->getAttribute( 'valign' ) )];
		}
		if ( 'table' === $tag ) {
			if ( $el->hasAttribute( 'cellspacing' ) && ( $v = $len( $el->getAttribute( 'cellspacing' ) ) ) !== null ) {
				$h[] = ['border-spacing', $v];
			}
			$border = $el->getAttribute( 'border' );
			if ( '' !== $border && (int) $border > 0 ) {
				$h[] = ['border', ( (int) $border ) . 'px outset #808080'];
			}
		}
		if ( 'td' === $tag || 'th' === $tag ) {
			if ( $el->hasAttribute( 'nowrap' ) ) {
				$h[] = ['white-space', 'nowrap'];
			}
			$table = $el->parentNode;
			while ( null !== $table && ! ( $table instanceof \DOMElement && 'table' === strtolower( $table->nodeName ) ) ) {
				$table = $table->parentNode;
			}
			if ( $table instanceof \DOMElement ) {
				if ( $table->hasAttribute( 'cellpadding' ) && ( $v = $len( $table->getAttribute( 'cellpadding' ) ) ) !== null ) {
					$h[] = ['padding', $v];
				}
				$border = $table->getAttribute( 'border' );
				if ( '' !== $border && (int) $border > 0 ) {
					$h[] = ['border', '1px inset #808080'];
				}
			}
		}
		if ( 'font' === $tag ) {
			if ( $el->hasAttribute( 'color' ) ) {
				$h[] = ['color', $el->getAttribute( 'color' )];
			}
			if ( $el->hasAttribute( 'face' ) ) {
				$h[] = ['font-family', $el->getAttribute( 'face' )];
			}
			if ( $el->hasAttribute( 'size' ) ) {
				$sizes = [1 => 'x-small', 2 => 'small', 3 => 'medium', 4 => 'large', 5 => 'x-large', 6 => 'xx-large', 7 => 'xxx-large'];
				$h[] = ['font-size', $sizes[max( 1, min( 7, (int) $el->getAttribute( 'size' ) ) )]];
			}
		}
		if ( 'body' === $tag ) {
			if ( $el->hasAttribute( 'text' ) ) {
				$h[] = ['color', $el->getAttribute( 'text' )];
			}
		}
		if ( 'hr' === $tag ) {
			if ( $el->hasAttribute( 'color' ) ) {
				$h[] = ['border-color', $el->getAttribute( 'color' )];
			}
			if ( $el->hasAttribute( 'size' ) && ( $v = $len( $el->getAttribute( 'size' ) ) ) !== null ) {
				$h[] = ['border-width', '0'];
				$h[] = ['border-top-width', $v];
				$h[] = ['border-top-style', 'solid'];
			}
		}
		return $h;
	}
}
