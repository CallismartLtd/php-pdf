<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Html\Layout;

use Callismart\PhpPdf\Color;
use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Form;
use Callismart\PhpPdf\Graphics\Canvas;
use Callismart\PhpPdf\Graphics\Gradient;
use Callismart\PhpPdf\Html\Css\ComputedStyle;
use Callismart\PhpPdf\Html\Css\Transform;
use Callismart\PhpPdf\Html\Css\CssParser;
use Callismart\PhpPdf\Html\Css\Value;
use Callismart\PhpPdf\Barcode\Barcode;
use Callismart\PhpPdf\Image\Image;
use Callismart\PhpPdf\Svg\SvgImage;
use Callismart\PhpPdf\Page;

/**
 * Paints a laid out box tree onto pages.
 */
final class Painter {
	private Canvas $c;
	private Page $page;
	private int $pageIndex = 0;
	private float $top = 0;
	private float $bottom = 0;
	/** Translation from flow to page coordinates. */
	private float $dx = 0;
	private float $dy = 0;
	private int $pageNumber = 1;
	private int $pageTotal = 1;
	/** @var array<int,true> */
	private array $bookmarked = [];
	/** @var array<string,true> */
	private array $anchored = [];
	public bool $headingBookmarks = true;
	/** Turn form controls into fillable fields. */
	public bool $forms = false;

	/**
	 * @param \Closure(string): (Image|SvgImage|null) $imageLoader
	 */
	public function __construct(
		private readonly Document $doc,
		private readonly BoxBuilder $builder,
		private readonly \Closure $imageLoader,
	) {}

	/**
	 * Paint the slice of the flow that falls on one page.
	 *
	 * @param float $flowTop first flow y shown on this page
	 * @param float $flowHeight height of the slice
	 * @param array{float,float} $origin page coordinates of the flow slice's top-left corner
	 * @param array{float,float,float,float}|null $clip clip rectangle in page coordinates
	 */
	public function paintSlice( Page $page, Box $root, int $documentPageIndex, float $flowTop, float $flowHeight, array $origin, ?array $clip, int $pageNumber, int $pageTotal ) : void {
		$this->page = $page;
		$this->c = $page->canvas();
		$this->pageIndex = $documentPageIndex;
		$this->top = $flowTop;
		$this->bottom = $flowTop + $flowHeight;
		$this->dx = $origin[0];
		$this->dy = $origin[1] - $flowTop;
		$this->pageNumber = $pageNumber;
		$this->pageTotal = $pageTotal;

		$this->c->save();
		if ( null !== $clip ) {
			$this->c->rect( ...$clip )->clip();
		}
		$this->c->translate( $this->dx, $this->dy );
		$this->paintBox( $root, true );
		$this->c->restore();
	}

	/** Paint position: fixed boxes (they repeat on every page). */
	public function paintFixed( Page $page, Box $box, array $origin, int $pageNumber, int $pageTotal ) : void {
		$this->page = $page;
		$this->c = $page->canvas();
		$this->top = -1e9;
		$this->bottom = 1e9;
		$this->dx = $origin[0];
		$this->dy = $origin[1];
		$this->pageNumber = $pageNumber;
		$this->pageTotal = $pageTotal;
		$this->c->save();
		$this->c->translate( $this->dx, $this->dy );
		$this->paintBox( $box, true, true );
		$this->c->restore();
	}

	private function visible( float $y1, float $y2 ) : bool {
		return $y2 > $this->top + 0.01 && $y1 < $this->bottom - 0.01;
	}

	private function paintBox( Box $box, bool $root = false, bool $fixedPass = false ) : void {
		if ( ! $root && $box->fixed && ! $fixedPass ) {
			return;
		}
		if ( ! $this->visible( $box->minY, $box->maxY ) && ! $root ) {
			return;
		}
		$s = $box->style;
		$opacity = $s->opacity();
		if ( $opacity <= 0 ) {
			return;
		}
		$hidden = 'hidden' === strtolower( $s->get( 'visibility' ) );
		$this->c->save();
		$matrix = Transform::matrix( $s, $box->x, $box->y, $box->w, $box->h );
		if ( null !== $matrix ) {
			$this->c->transformTopLeft( ...$matrix );
		}
		if ( $opacity < 1 ) {
			$this->c->multiplyOpacity( $opacity );
		}
		$this->register( $box );
		if ( ! $hidden && Box::ROW !== $box->kind && Box::ROW_GROUP !== $box->kind ) {
			$this->paintShadow( $box );
			$this->paintBackground( $box );
			$this->paintBorder( $box );
		}
		if ( Box::IMAGE === $box->kind && ! $hidden ) {
			$this->paintImage( $box );
		}
		$clipped = false;
		if ( ! in_array( strtolower( $s->get( 'overflow' ) ), ['visible', ''], true ) && Box::TABLE !== $box->kind ) {
			$this->c->save();
			$clipped = true;
			$inner = $this->paddingBox( $box );
			$this->roundedPath( $inner, $this->innerRadii( $box ) )->clip();
		}
		if ( $box->listItem && $box->marker && ! $hidden && 'inside' !== strtolower( $s->get( 'list-style-position' ) ) ) {
			$this->paintMarker( $box );
		}
		$field = $this->forms && ! $hidden && $this->formField( $box );
		if ( null !== $box->control && ! $hidden && ! $field ) {
			$this->paintControl( $box );
		}
		if ( $box->lines && ! $hidden && ! $field ) {
			$this->paintLines( $box );
		} elseif ( $box->lines ) {
			foreach ( $box->lines as $line ) {
				foreach ( $line->fragments as $f ) {
					if ( null !== $f['atom']->box ) {
						$this->paintBox( $f['atom']->box );
					}
				}
			}
		}
		if ( Box::TABLE === $box->kind ) {
			$this->paintTable( $box );
		} else {
			$this->paintChildren( $box->children );
		}
		if ( $clipped ) {
			$this->c->restore();
		}
		$this->c->restore();
	}

	/** @param list<Box> $children */
	private function paintChildren( array $children ) : void {
		$positioned = [];
		$negative = [];
		foreach ( $children as $child ) {
			$z = $child->style->get( 'z-index' );
			if ( 'static' !== $child->position && 'auto' !== $z && (int) $z < 0 ) {
				$negative[] = $child;
			}
		}
		foreach ( $negative as $child ) {
			$this->paintBox( $child );
		}
		// floats after in-flow blocks' backgrounds is the CSS order; approximate in tree order
		foreach ( $children as $child ) {
			if ( 'static' !== $child->position && ! in_array( $child, $negative, true ) ) {
				$positioned[] = $child;
				continue;
			}
			if ( ! in_array( $child, $negative, true ) ) {
				$this->paintBox( $child );
			}
		}
		usort( $positioned, fn ( Box $a, Box $b ) => (int) ( 'auto' === $a->style->get( 'z-index' ) ? 0 : $a->style->get( 'z-index' ) ) <=> (int) ( 'auto' === $b->style->get( 'z-index' ) ? 0 : $b->style->get( 'z-index' ) ) );
		foreach ( $positioned as $child ) {
			$this->paintBox( $child );
		}
		foreach ( $children as $child ) {
			foreach ( $child->absolutes as $abs ) {
				// laid out but owned by a containing block deeper in the tree
			}
		}
	}

	private function paintTable( Box $table ) : void {
		foreach ( $table->children as $part ) {
			if ( Box::CAPTION === $part->kind ) {
				$this->paintBox( $part );
				continue;
			}
			$this->paintRowGroup( $part );
		}
		foreach ( $table->repeated as $row ) {
			$this->paintRow( $row );
		}
	}

	private function paintRowGroup( Box $group ) : void {
		if ( ! $this->visible( $group->y, $group->y + $group->h ) ) {
			return;
		}
		$this->paintBackground( $group );
		foreach ( $group->children as $row ) {
			$this->paintRow( $row );
		}
	}

	private function paintRow( Box $row ) : void {
		if ( ! $this->visible( $row->y, $row->y + $row->h ) && ! $this->cellsVisible( $row ) ) {
			return;
		}
		$this->paintBackground( $row );
		foreach ( $row->children as $cell ) {
			$this->paintBox( $cell );
		}
	}

	private function cellsVisible( Box $row ) : bool {
		foreach ( $row->children as $cell ) {
			if ( $this->visible( $cell->minY, $cell->maxY ) ) {
				return true;
			}
		}
		return false;
	}

	// ------------------------------------------------------------------
	// Links, anchors, bookmarks
	// ------------------------------------------------------------------

	private function pageY( float $flowY ) : float {
		return $flowY + $this->dy;
	}

	private function register( Box $box ) : void {
		$onThisPage = $box->y >= $this->top - 0.01 && $box->y < $this->bottom - 0.01;
		if ( null !== $box->id && $onThisPage && ! isset( $this->anchored[$box->id] ) ) {
			$this->anchored[$box->id] = true;
			$this->doc->addDestination( $box->id, $this->pageIndex, max( 0, $this->pageY( $box->y ) ) );
		}
		if ( $this->headingBookmarks && $box->headingLevel > 0 && $onThisPage && ! isset( $this->bookmarked[spl_object_id( $box )] ) ) {
			$this->bookmarked[spl_object_id( $box )] = true;
			$text = trim( preg_replace( '/\s+/u', ' ', $box->element?->textContent ?? '' ) ?? '' );
			if ( '' !== $text ) {
				$this->doc->addBookmark( $text, $this->pageIndex, max( 0, $this->pageY( $box->y ) ), $box->headingLevel - 1 );
			}
		}
		if ( null !== $box->href && $this->visible( $box->y, $box->y + $box->h ) && $box->h > 0 ) {
			$y1 = max( $box->y, $this->top );
			$y2 = min( $box->y + $box->h, $this->bottom );
			$this->link( $box->href, $box->x, $y1, $box->w, $y2 - $y1 );
		}
	}

	/**
	 * Make a fillable field of an <input>, <select> or <textarea>, over its
	 * CSS box (which keeps its own background and border). Returns false
	 * for elements that stay static: buttons, file inputs, controls split
	 * across pages.
	 */
	private function formField( Box $box ) : bool {
		$el = $box->element;
		if ( null === $el || $this->top < -1e8 ) {
			return false;
		}
		$tag = strtolower( $el->nodeName );
		$type = strtolower( $el->getAttribute( 'type' ) ?: 'text' );
		if ( ! in_array( $tag, ['input', 'select', 'textarea'], true )
			|| ( 'input' === $tag && in_array( $type, ['submit', 'button', 'reset', 'image', 'file', 'hidden', 'range', 'color'], true ) ) ) {
			return false;
		}
		if ( $box->y < $this->top - 0.01 || $box->y + $box->h > $this->bottom + 0.01 ) {
			return false;
		}
		[$x, $y, $w, $h] = $this->paddingBox( $box );
		if ( $w <= 0 || $h <= 0 ) {
			return false;
		}
		$s = $box->style;
		$common = [
			'tooltip' => $el->getAttribute( 'title' ) ?: ( $el->getAttribute( 'placeholder' ) ?: null ),
			'required' => $el->hasAttribute( 'required' ),
			'readOnly' => $el->hasAttribute( 'readonly' ) || $el->hasAttribute( 'disabled' ),
			'font' => $s->get( 'font-family' ),
			'fontSize' => $s->fontSize,
			'color' => $s->color() ?? Color::black(),
			'background' => null,
			'border' => null,
		];
		$align = strtolower( $s->get( 'text-align' ) );
		if ( in_array( $align, ['center', 'right'], true ) ) {
			$common['align'] = $align;
		}
		$name = preg_replace( '/[.\s]+/', '_', trim( $el->getAttribute( 'name' ) ) ) ?: '';
		$page = $this->pageIndex;
		$x += $this->dx;
		$y += $this->dy;

		try {
			if ( 'input' === $tag && 'radio' === $type ) {
				if ( '' === $name ) {
					return false;
				}
				$group = $this->doc->field( $name );
				if ( null === $group ) {
					$group = new Form\RadioGroup( $name, ['style' => 'circle'] + $common );
					$this->doc->addField( $group );
				} elseif ( ! $group instanceof Form\RadioGroup ) {
					return false;
				}
				$state = $group->addChoice( $el->getAttribute( 'value' ) ?: 'on', $el->hasAttribute( 'checked' ) );
				$group->addWidget( $page, $x, $y, $w, $h, $state );
				return true;
			}
			$name = $this->uniqueFieldName( '' !== $name ? $name : $tag );
			if ( 'input' === $tag && 'checkbox' === $type ) {
				$field = new Form\CheckBox( $name, ['exportValue' => $el->getAttribute( 'value' ) ?: 'Yes'] + $common );
				$field->checked = $el->hasAttribute( 'checked' );
			} elseif ( 'select' === $tag ) {
				$choices = [];
				$selected = [];
				foreach ( $el->getElementsByTagName( 'option' ) as $opt ) {
					$label = trim( $opt->textContent );
					$value = $opt->hasAttribute( 'value' ) ? $opt->getAttribute( 'value' ) : $label;
					$choices[$value] = $label;
					if ( $opt->hasAttribute( 'selected' ) ) {
						$selected[] = $value;
					}
				}
				if ( ! $choices ) {
					return false;
				}
				$multiple = $el->hasAttribute( 'multiple' );
				$list = $multiple || (int) $el->getAttribute( 'size' ) > 1;
				if ( ! $selected && ! $list ) {
					$selected = [(string) array_key_first( $choices )];
				}
				$field = new Form\ChoiceField( $name, $choices, $multiple ? $selected : ( $selected[0] ?? null ), ['list' => $list, 'multiple' => $multiple] + $common );
			} else {
				$field = new Form\TextField( $name, [
					'multiline' => 'textarea' === $tag,
					'password' => 'password' === $type,
					'maxLength' => $el->hasAttribute( 'maxlength' ) ? (int) $el->getAttribute( 'maxlength' ) : null,
				] + $common );
				$field->value = 'textarea' === $tag ? $el->textContent : $el->getAttribute( 'value' );
			}
			$this->doc->addField( $field );
			$field->addWidget( $page, $x, $y, $w, $h );
		} catch ( PdfException ) {
			return false; // a value the field cannot hold: keep the static rendering
		}
		return true;
	}

	/** The parts of a static form control that are shapes, not text. */
	private function paintControl( Box $box ) : void {
		[$x, $y, $w, $h] = $this->paddingBox( $box );
		$color = $box->style->color() ?? Color::black();
		$this->c->save();
		switch ( $box->control ) {
			case 'checkbox':
				if ( $box->controlSelected ) {
					$s = min( $w, $h );
					$cx = $x + $w / 2;
					$cy = $y + $h / 2;
					$this->c->strokeColor( $color )->lineWidth( max( 0.8, $s * 0.14 ) )->lineCap( 'round' )->lineJoin( 'round' )
						->moveTo( $cx - $s * 0.3, $cy + $s * 0.02 )->lineTo( $cx - $s * 0.08, $cy + $s * 0.25 )
						->lineTo( $cx + $s * 0.32, $cy - $s * 0.25 )->stroke();
				}
				break;
			case 'radio':
				if ( $box->controlSelected ) {
					$this->c->fillColor( $color )->circle( $x + $w / 2, $y + $h / 2, min( $w, $h ) * 0.27 )->fill();
				}
				break;
			case 'select':
				$a = min( $h * 0.3, 4.0 );
				$ax = $x + $w - $box->padding[1] - $a * 1.2;
				$ay = $y + $h / 2;
				$this->c->fillColor( $color )->polygon( [[$ax - $a, $ay - $a / 2], [$ax + $a, $ay - $a / 2], [$ax, $ay + $a / 2]] )->fill();
				break;
			case 'listbox':
				$this->c->fillColor( Color::rgb( 153, 191, 219 ) );
				foreach ( $box->controlSelected as $row ) {
					if ( isset( $box->lines[$row] ) ) {
						$line = $box->lines[$row];
						$this->c->rect( $x, $line->y, $w, $line->height )->fill();
					}
				}
				break;
		}
		$this->c->restore();
	}

	private function uniqueFieldName( string $name ) : string {
		$unique = $name;
		for ( $n = 2; null !== $this->doc->field( $unique ); $n++ ) {
			$unique = "{$name}_{$n}";
		}
		return $unique;
	}

	private function link( string $href, float $x, float $y, float $w, float $h ) : void {
		$href = trim( $href );
		if ( '' === $href || str_starts_with( strtolower( $href ), 'javascript:' ) ) {
			return;
		}
		$this->page->addLinkPt( $x + $this->dx, $y + $this->dy, $w, $h, $href );
	}

	// ------------------------------------------------------------------
	// Inline content
	// ------------------------------------------------------------------

	private function paintLines( Box $box ) : void {
		foreach ( $box->lines as $line ) {
			if ( ! $this->visible( $line->y, $line->y + $line->height ) ) {
				// atomic children may still need painting if they overflow; skip for speed
				continue;
			}
			$this->paintSpanDecorations( $line );
			$links = [];
			foreach ( $line->fragments as $k => $f ) {
				$a = $f['atom'];
				$baseline = $line->baseline - $f['shift'];
				if ( InlineAtom::ATOMIC === $a->type && null !== $a->box ) {
					$this->paintBox( $a->box );
				} elseif ( InlineAtom::WORD === $a->type ) {
					$this->paintText( $a, $f['x'], $baseline );
				}
				if ( ( InlineAtom::WORD === $a->type || InlineAtom::SPACE === $a->type ) && $a->style->decorations && $f['w'] > 0 ) {
					$this->paintDecoration( $a, $f['x'], $f['w'], $baseline );
				}
				// anchors on inline elements
				foreach ( $a->spans as $span ) {
					if ( null !== $span->id && ! isset( $this->anchored[$span->id] ) ) {
						$this->anchored[$span->id] = true;
						$this->doc->addDestination( $span->id, $this->pageIndex, max( 0, $this->pageY( $line->y ) ) );
					}
				}
				$href = null;
				foreach ( array_reverse( $a->spans ) as $span ) {
					if ( null !== $span->href ) {
						$href = $span->href;
						break;
					}
				}
				if ( null !== $href && $f['w'] > 0 ) {
					$last = count( $links ) - 1;
					if ( $last >= 0 && $links[$last][0] === $href && abs( $links[$last][2] - $f['x'] ) < 1 ) {
						$links[$last][2] = $f['x'] + $f['w'];
					} else {
						$links[] = [$href, $f['x'], $f['x'] + $f['w']];
					}
				}
			}
			foreach ( $links as [$href, $x1, $x2] ) {
				$this->link( $href, $x1, $line->y, $x2 - $x1, $line->height );
			}
		}
	}

	private function paintText( InlineAtom $a, float $x, float $baseline ) : void {
		$s = $a->style;
		if ( 'hidden' === strtolower( $s->get( 'visibility' ) ) ) {
			return;
		}
		$color = $s->color() ?? Color::black();
		$size = $s->fontSize;
		$ls = $s->letterSpacing();
		$runs = $a->runs;
		if ( $a->dynamic ) {
			$text = BoxBuilder::substituteCounters( $a->text, $this->pageNumber, $this->pageTotal );
			$runs = [[$text, $runs[0][1]]];
		}
		$shadow = $this->textShadow( $s );
		// the bidi level was resolved with the paragraph: draw in that direction
		$rtl = 1 === $a->level % 2;
		foreach ( $rtl ? array_reverse( $runs ) : $runs as [$text, $face] ) {
			if ( null !== $shadow ) {
				[$sx, $sy, $sc] = $shadow;
				$this->c->text( $x + $sx, $baseline + $sy, $text, $face, $size, $sc, $ls, 100.0, $rtl );
			}
			$this->c->text( $x, $baseline, $text, $face, $size, $color, $ls, 100.0, $rtl );
			$x += $face->width( $text, $size, $ls );
		}
	}

	/** @return array{float,float,Color}|null */
	private function textShadow( ComputedStyle $s ) : ?array {
		$v = trim( $s->get( 'text-shadow' ) );
		if ( '' === $v || 'none' === strtolower( $v ) ) {
			return null;
		}
		$first = CssParser::splitTopLevel( $v, ',' )[0];
		$nums = [];
		$color = null;
		foreach ( CssParser::splitWhitespace( trim( $first ) ) as $t ) {
			$len = $s->toPoints( $t );
			if ( null !== $len && null === $color || ( null !== $len && count( $nums ) < 3 ) ) {
				$nums[] = $len;
			} else {
				$color = Color::parse( $t );
			}
		}
		return [$nums[0] ?? 0.0, $nums[1] ?? 0.0, $color ?? Color::gray( 0, 0.5 )];
	}

	private function paintDecoration( InlineAtom $a, float $x, float $w, float $baseline ) : void {
		$s = $a->style;
		$face = $a->runs[0][1] ?? $this->builder->face( $s );
		$size = $s->fontSize;
		$thick = max( 0.5, $face->font->underlineThickness() * $size / 1000 );
		$tv = $s->get( 'text-decoration-thickness' );
		if ( 'auto' !== $tv && ( $tp = $s->toPoints( $tv, $size ) ) !== null ) {
			$thick = $tp;
		}
		$color = $s->decorationColor ?? $s->color() ?? Color::black();
		$this->c->save();
		$this->c->strokeColor( $color )->lineWidth( $thick );
		if ( 'dotted' === $s->decorationStyle ) {
			$this->c->lineCap( 'round' )->dash( [0, $thick * 2] );
		} elseif ( 'dashed' === $s->decorationStyle ) {
			$this->c->dash( [$thick * 3, $thick * 2] );
		}
		foreach ( array_keys( $s->decorations ) as $d ) {
			$y = match ( $d ) {
				'underline' => $baseline - $face->font->underlinePosition() * $size / 1000 + $thick / 2,
				'overline' => $baseline - $face->font->ascent() * $size / 1000,
				'line-through' => $baseline - $face->font->xHeight() * $size / 2000,
				default => null,
			};
			if ( null === $y ) {
				continue;
			}
			$this->c->moveTo( $x, $y )->lineTo( $x + $w, $y )->stroke();
			if ( 'double' === $s->decorationStyle ) {
				$this->c->moveTo( $x, $y + $thick * 2 )->lineTo( $x + $w, $y + $thick * 2 )->stroke();
			}
		}
		$this->c->restore();
	}

	/** Backgrounds and borders of inline elements (per line). */
	private function paintSpanDecorations( LineBox $line ) : void {
		$extents = [];
		foreach ( $line->fragments as $f ) {
			foreach ( $f['atom']->spans as $depth => $span ) {
				if ( ! $span->decorated ) {
					continue;
				}
				$id = spl_object_id( $span );
				$x1 = $f['x'];
				$x2 = $f['x'] + $f['w'];
				if ( InlineAtom::OPEN === $f['atom']->type && $f['atom']->span === $span ) {
					$x1 += $span->margin[0];
				}
				if ( InlineAtom::CLOSE === $f['atom']->type && $f['atom']->span === $span ) {
					$x2 -= $span->margin[1];
				}
				if ( ! isset( $extents[$id] ) ) {
					$extents[$id] = [$span, $x1, $x2, $depth, $f['shift']];
				} else {
					$extents[$id][1] = min( $extents[$id][1], $x1 );
					$extents[$id][2] = max( $extents[$id][2], $x2 );
				}
			}
		}
		uasort( $extents, fn ( $a, $b ) => $a[3] <=> $b[3] );
		foreach ( $extents as [$span, $x1, $x2, , $shift] ) {
			$s = $span->style;
			$face = $this->builder->face( $s );
			$asc = $face->font->ascent() * $s->fontSize / 1000;
			$desc = -$face->font->descent() * $s->fontSize / 1000;
			$base = $line->baseline - $shift;
			$y1 = $base - $asc - $span->padding[0] - $span->border[0];
			$y2 = $base + $desc + $span->padding[2] + $span->border[2];
			$fake = new Box( Box::BLOCK, $s, null );
			$fake->x = $x1;
			$fake->y = $y1;
			$fake->w = max( 0, $x2 - $x1 );
			$fake->h = $y2 - $y1;
			$fake->border = $span->border;
			$fake->padding = $span->padding;
			$this->paintBackground( $fake );
			$this->paintBorder( $fake );
		}
	}

	/**
	 * A right-to-left marker reads "1." from the right: the suffix goes
	 * on the left of the number, as in browsers.
	 */
	private static function mirrorMarker( string $text ) : string {
		if ( preg_match( '/^(.*?)([.)\-:]\s*)$/u', $text, $m ) && '' !== $m[1] ) {
			return rtrim( $m[2] ) . $m[1];
		}
		return $text;
	}

	private function paintMarker( Box $box ) : void {
		$s = $box->style;
		$face = $this->builder->face( $s );
		$size = $s->fontSize;
		$baseline = $box->y + ( $box->firstBaseline ?? ( $face->font->ascent() * $size / 1000 + $box->border[0] + $box->padding[0] ) );
		if ( ! $this->visible( $baseline - $size, $baseline ) ) {
			return;
		}
		$color = $s->color() ?? Color::black();
		$marker = (string) $box->marker;
		$gap = $size * 0.5;
		// right-to-left list items have their marker on the right
		$rtl = 'rtl' === strtolower( $s->get( 'direction' ) );
		if ( in_array( $marker, ['disc', 'circle', 'square'], true ) ) {
			$r = $size * 0.17;
			$cy = $baseline - $face->font->xHeight() * $size / 2000;
			$cx = $rtl ? $box->x + $box->w + $gap + $r : $box->x - $gap - $r;
			$this->c->save();
			if ( 'square' === $marker ) {
				$this->c->fillColor( $color )->rect( $cx - $r, $cy - $r, 2 * $r, 2 * $r )->fill();
			} elseif ( 'circle' === $marker ) {
				$this->c->strokeColor( $color )->lineWidth( $size * 0.06 )->circle( $cx, $cy, $r * 0.9 )->stroke();
			} else {
				$this->c->fillColor( $color )->circle( $cx, $cy, $r )->fill();
			}
			$this->c->restore();
			return;
		}
		$text = str_starts_with( $marker, 'text:' ) ? substr( $marker, 5 ) : $marker;
		$runs = BoxBuilder::splitRuns( $text, $face, $this->doc->fonts()->fallbackFaces( $s->fontWeight(), $s->fontStyle(), $s->fontFamilies() ) );
		$w = 0.0;
		foreach ( $runs as [$t, $f] ) {
			$w += $f->width( $t, $size );
		}
		$x = $rtl ? $box->x + $box->w + $gap * 0.6 : $box->x - $gap * 0.6 - $w;
		if ( $rtl ) {
			$text = self::mirrorMarker( $text );
			$runs = BoxBuilder::splitRuns( $text, $face, $this->doc->fonts()->fallbackFaces( $s->fontWeight(), $s->fontStyle(), $s->fontFamilies() ) );
		}
		foreach ( $runs as [$t, $f] ) {
			$this->c->text( $x, $baseline, $t, $f, $size, $color );
			$x += $f->width( $t, $size );
		}
	}

	// ------------------------------------------------------------------
	// Boxes
	// ------------------------------------------------------------------

	/** @return array{float,float,float,float} */
	private function paddingBox( Box $b ) : array {
		return [
			$b->x + $b->border[3],
			$b->y + $b->border[0],
			max( 0, $b->w - $b->border[1] - $b->border[3] ),
			max( 0, $b->h - $b->border[0] - $b->border[2] ),
		];
	}

	/** @return list<array{float,float}> */
	private function outerRadii( Box $b ) : array {
		return $b->style->hasRadius() ? $b->style->radii( $b->w, $b->h ) : [[0, 0], [0, 0], [0, 0], [0, 0]];
	}

	/** @return list<array{float,float}> */
	private function innerRadii( Box $b ) : array {
		$r = $this->outerRadii( $b );
		[$t, $rr, $bb, $l] = $b->border;
		return [
			[max( 0, $r[0][0] - $l ), max( 0, $r[0][1] - $t )],
			[max( 0, $r[1][0] - $rr ), max( 0, $r[1][1] - $t )],
			[max( 0, $r[2][0] - $rr ), max( 0, $r[2][1] - $bb )],
			[max( 0, $r[3][0] - $l ), max( 0, $r[3][1] - $bb )],
		];
	}

	/** @param array{float,float,float,float} $rect @param list<array{float,float}> $radii */
	private function roundedPath( array $rect, array $radii ) : Canvas {
		[$x, $y, $w, $h] = $rect;
		$any = false;
		foreach ( $radii as [$rx, $ry] ) {
			if ( $rx > 0 || $ry > 0 ) {
				$any = true;
			}
		}
		return $any ? $this->c->roundedRect( $x, $y, $w, $h, $radii ) : $this->c->rect( $x, $y, $w, $h );
	}

	private function paintBackground( Box $box ) : void {
		$s = $box->style;
		if ( $box->w <= 0 || $box->h <= 0 ) {
			return;
		}
		if ( ! $this->visible( $box->y, $box->y + $box->h ) ) {
			return;
		}
		$bg = $s->color( 'background-color' );
		$images = trim( $s->get( 'background-image' ) );
		$hasImages = '' !== $images && 'none' !== strtolower( $images );
		if ( ( null === $bg || $bg->isTransparent() ) && ! $hasImages ) {
			return;
		}
		$rect = [$box->x, $box->y, $box->w, $box->h];
		$radii = $this->outerRadii( $box );
		if ( null !== $bg && ! $bg->isTransparent() ) {
			$this->c->save();
			$this->c->fillColor( $bg );
			$this->roundedPath( $rect, $radii )->fill();
			$this->c->restore();
		}
		if ( ! $hasImages ) {
			return;
		}
		$layers = array_reverse( CssParser::splitTopLevel( $images, ',' ) );
		$sizes = CssParser::splitTopLevel( $s->get( 'background-size' ), ',' );
		$positions = CssParser::splitTopLevel( $s->get( 'background-position' ), ',' );
		$repeats = CssParser::splitTopLevel( $s->get( 'background-repeat' ), ',' );
		$count = count( $layers );
		foreach ( $layers as $ri => $layer ) {
			$i = $count - 1 - $ri;
			$layer = trim( $layer );
			$this->c->save();
			$this->roundedPath( $rect, $radii )->clip();
			if ( preg_match( '/^(repeating-)?(linear|radial)-gradient\((.*)\)$/is', $layer, $m ) ) {
				$g = $this->parseGradient( strtolower( $m[2] ), $m[3], $box->w, $box->h );
				if ( null !== $g ) {
					$this->c->gradient( $g, $box->x, $box->y, $box->w, $box->h, false );
				}
			} elseif ( ( $url = Value::url( $layer ) ) !== null ) {
				$img = ( $this->imageLoader )( $url );
				if ( null !== $img ) {
					$this->paintBackgroundImage( $box, $img, trim( $sizes[$i] ?? $sizes[0] ?? 'auto' ), trim( $positions[$i] ?? $positions[0] ?? '0% 0%' ), strtolower( trim( $repeats[$i] ?? $repeats[0] ?? 'repeat' ) ) );
				}
			}
			$this->c->restore();
		}
	}

	private function paintBackgroundImage( Box $box, Image|SvgImage $img, string $size, string $position, string $repeat ) : void {
		$s = $box->style;
		// Background positioning area: padding box
		[$px, $py, $pw, $ph] = $this->paddingBox( $box );
		$iw = $img->width * 0.75;
		$ih = $img->height * 0.75;
		$ratio = $iw > 0 ? $ih / $iw : 1;
		$sz = strtolower( $size );
		if ( 'cover' === $sz ) {
			$scale = max( $pw / max( 1, $iw ), $ph / max( 1, $ih ) );
			$w = $iw * $scale;
			$h = $ih * $scale;
		} elseif ( 'contain' === $sz ) {
			$scale = min( $pw / max( 1, $iw ), $ph / max( 1, $ih ) );
			$w = $iw * $scale;
			$h = $ih * $scale;
		} else {
			$parts = CssParser::splitWhitespace( $sz );
			$w = ( $parts[0] ?? 'auto' ) === 'auto' ? null : $s->toPoints( $parts[0], $pw );
			$h = ( $parts[1] ?? 'auto' ) === 'auto' ? null : $s->toPoints( $parts[1], $ph );
			if ( null === $w && null === $h ) {
				[$w, $h] = [$iw, $ih];
			} elseif ( null === $w ) {
				$w = $h / $ratio;
			} elseif ( null === $h ) {
				$h = $w * $ratio;
			}
		}
		if ( $w <= 0 || $h <= 0 ) {
			return;
		}
		[$ox, $oy] = $this->bgPosition( $position, $pw - $w, $ph - $h, $s );
		$x0 = $px + $ox;
		$y0 = $py + $oy;
		$repX = in_array( $repeat, ['repeat', 'repeat-x', 'space', 'round'], true ) || str_starts_with( $repeat, 'repeat ' );
		$repY = in_array( $repeat, ['repeat', 'repeat-y', 'space', 'round'], true ) || str_ends_with( $repeat, ' repeat' );
		$xs = [$x0];
		$ys = [$y0];
		if ( $repX ) {
			$xs = [];
			$start = $x0 - ceil( ( $x0 - $box->x ) / $w ) * $w;
			for ( $x = $start; $x < $box->x + $box->w && count( $xs ) < 200; $x += $w ) {
				$xs[] = $x;
			}
		}
		if ( $repY ) {
			$ys = [];
			$start = $y0 - ceil( ( $y0 - $box->y ) / $h ) * $h;
			for ( $y = $start; $y < $box->y + $box->h && count( $ys ) < 200; $y += $h ) {
				$ys[] = $y;
			}
		}
		foreach ( $ys as $y ) {
			if ( ! $this->visible( $y, $y + $h ) ) {
				continue;
			}
			foreach ( $xs as $x ) {
				$this->drawImage( $img, $x, $y, $w, $h );
			}
		}
	}

	private function drawImage( Image|SvgImage|Barcode $img, float $x, float $y, float $w, float $h, ?Box $inline = null ) : void {
		if ( $img instanceof Barcode ) {
			$img->render( $this->c, $x, $y, $w, $h, $this->doc->fonts() );
			return;
		}
		if ( $img instanceof SvgImage ) {
			$this->c->save();
			$img->render( $this->c, $x, $y, $w, $h, $this->doc->fonts(), null !== $inline ? $this->svgInherit( $inline->style ) : [] );
			$this->c->restore();
			return;
		}
		$this->c->image( $img, $x, $y, $w, $h );
	}

	/**
	 * Properties an inline <svg> inherits from the HTML around it.
	 *
	 * @return array<string,string>
	 */
	private function svgInherit( ComputedStyle $s ) : array {
		$inherit = [
			'color' => $s->color()?->toHex() ?? '#000000',
			'font-family' => $s->get( 'font-family' ),
			'font-size' => round( $s->fontSize / 0.75, 3 ) . 'px',
			'font-weight' => (string) $s->fontWeight(),
			'font-style' => $s->fontStyle(),
			'visibility' => $s->get( 'visibility' ),
		];
		foreach ( ['fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-opacity', 'stroke-linecap', 'stroke-linejoin', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-miterlimit', 'text-anchor'] as $p ) {
			if ( isset( $s->props[$p] ) ) {
				$inherit[$p] = $s->props[$p];
			}
		}
		return $inherit;
	}

	/** @return array{float,float} offsets for the given free space */
	private function bgPosition( string $position, float $freeX, float $freeY, ComputedStyle $s ) : array {
		$parts = CssParser::splitWhitespace( strtolower( $position ) );
		$x = '0%';
		$y = '0%';
		if ( 1 === count( $parts ) ) {
			$p = $parts[0];
			if ( in_array( $p, ['top', 'bottom'], true ) ) {
				$y = $p;
				$x = 'center';
			} elseif ( 'center' === $p ) {
				$x = $y = 'center';
			} else {
				$x = $p;
				$y = 'center';
			}
		} elseif ( count( $parts ) >= 2 ) {
			[$x, $y] = $parts;
			if ( in_array( $x, ['top', 'bottom'], true ) || in_array( $y, ['left', 'right'], true ) ) {
				[$x, $y] = [$y, $x];
			}
		}
		$kw = ['left' => '0%', 'top' => '0%', 'center' => '50%', 'right' => '100%', 'bottom' => '100%'];
		$x = $kw[$x] ?? $x;
		$y = $kw[$y] ?? $y;
		return [$s->toPoints( $x, $freeX ) ?? 0.0, $s->toPoints( $y, $freeY ) ?? 0.0];
	}

	public function parseGradient( string $type, string $args, float $w, float $h ) : ?Gradient {
		$parts = CssParser::splitTopLevel( $args, ',' );
		if ( ! $parts ) {
			return null;
		}
		$angle = 180.0;
		$first = strtolower( trim( $parts[0] ) );
		if ( 'linear' === $type ) {
			if ( preg_match( '/^(-?[\d.]+)(deg|rad|turn|grad)$/', $first, $m ) ) {
				$angle = match ( $m[2] ) {
					'rad' => rad2deg( (float) $m[1] ),
					'turn' => (float) $m[1] * 360,
					'grad' => (float) $m[1] * 0.9,
					default => (float) $m[1],
				};
				array_shift( $parts );
			} elseif ( str_starts_with( $first, 'to ' ) ) {
				$dirs = preg_split( '/\s+/', substr( $first, 3 ) ) ?: [];
				$vx = in_array( 'right', $dirs, true ) ? 1 : ( in_array( 'left', $dirs, true ) ? -1 : 0 );
				$vy = in_array( 'bottom', $dirs, true ) ? 1 : ( in_array( 'top', $dirs, true ) ? -1 : 0 );
				if ( 0 !== $vx && 0 !== $vy ) {
					// corner: perpendicular to the diagonal
					$angle = rad2deg( atan2( $vx * $h, -$vy * $w ) );
				} else {
					$angle = rad2deg( atan2( $vx, -$vy ) );
				}
				array_shift( $parts );
			}
		} elseif ( ! preg_match( '/^(#|rgb|hsl|hwb|[a-z]+\s*$)/', $first ) || preg_match( '/(circle|ellipse|closest|farthest|\bat\b)/', $first ) ) {
			array_shift( $parts );
		}
		$stops = [];
		$n = count( $parts );
		$len = 'linear' === $type ? abs( $w * sin( deg2rad( $angle ) ) ) + abs( $h * cos( deg2rad( $angle ) ) ) : sqrt( $w * $w + $h * $h ) / 2;
		foreach ( $parts as $i => $p ) {
			$tokens = CssParser::splitWhitespace( trim( $p ) );
			$pos = null;
			$colorTokens = [];
			foreach ( $tokens as $t ) {
				if ( preg_match( '/^-?[\d.]+(%|px|pt|em|rem|cm|mm|in)?$/', $t ) ) {
					$pos ??= str_ends_with( $t, '%' ) ? (float) $t / 100 : ( Value::toPoints( $t, 12, 12 ) ?? 0 ) / max( 1, $len );
				} else {
					$colorTokens[] = $t;
				}
			}
			$color = Color::parse( implode( ' ', $colorTokens ) );
			if ( null === $color ) {
				continue;
			}
			$stops[] = [$pos ?? ( $n > 1 ? $i / ( $n - 1 ) : 0.0 ), $color];
		}
		if ( ! $stops ) {
			return null;
		}
		// Monotonic positions
		$prev = 0.0;
		foreach ( $stops as $k => [$p, $c] ) {
			$stops[$k][0] = max( $prev, min( 1.0, $p ) );
			$prev = $stops[$k][0];
		}
		return 'linear' === $type ? Gradient::linear( $stops, $angle ) : Gradient::radial( $stops );
	}

	private function paintBorder( Box $box ) : void {
		[$t, $r, $b, $l] = $box->border;
		if ( $t + $r + $b + $l <= 0 || ! $this->visible( $box->y, $box->y + $box->h ) ) {
			return;
		}
		$s = $box->style;
		$sides = ['top', 'right', 'bottom', 'left'];
		$colors = [];
		$styles = [];
		foreach ( $sides as $i => $side ) {
			$colors[$i] = $s->borderColor( $side );
			$styles[$i] = $s->borderStyle( $side );
		}
		$uniform = 1 === count( array_unique( $box->border ) )
			&& 1 === count( array_unique( array_map( fn ( Color $c ) => $c->toHex() . $c->alpha, $colors ) ) )
			&& 1 === count( array_unique( $styles ) );
		$outer = [$box->x, $box->y, $box->w, $box->h];
		$inner = [$box->x + $l, $box->y + $t, max( 0, $box->w - $l - $r ), max( 0, $box->h - $t - $b )];
		$this->c->save();
		if ( $uniform && in_array( $styles[0], ['solid', 'inset', 'outset', 'groove', 'ridge'], true ) ) {
			$this->c->fillColor( $colors[0] );
			$this->roundedPath( $outer, $this->outerRadii( $box ) );
			$this->roundedPath( $inner, $this->innerRadii( $box ) );
			$this->c->fill( true );
		} elseif ( $uniform && 'double' === $styles[0] && $t >= 3 ) {
			$third = $t / 3;
			$this->c->fillColor( $colors[0] );
			$mid1 = [$box->x + $third, $box->y + $third, $box->w - 2 * $third, $box->h - 2 * $third];
			$mid2 = [$box->x + 2 * $third, $box->y + 2 * $third, $box->w - 4 * $third, $box->h - 4 * $third];
			$this->roundedPath( $outer, $this->outerRadii( $box ) );
			$this->c->rect( ...$mid1 );
			$this->c->fill( true );
			$this->c->rect( ...$mid2 );
			$this->roundedPath( $inner, $this->innerRadii( $box ) );
			$this->c->fill( true );
		} elseif ( $uniform && in_array( $styles[0], ['dashed', 'dotted'], true ) && $this->outerRadii( $box ) !== [[0, 0], [0, 0], [0, 0], [0, 0]] ) {
			$this->c->strokeColor( $colors[0] )->lineWidth( $t );
			$this->dashFor( $styles[0], $t );
			$half = $t / 2;
			$this->roundedPath( [$box->x + $half, $box->y + $half, $box->w - $t, $box->h - $t], $this->innerRadii( $box ) )->stroke();
		} else {
			$x1 = $box->x;
			$y1 = $box->y;
			$x2 = $box->x + $box->w;
			$y2 = $box->y + $box->h;
			$polys = [
				[[$x1, $y1], [$x2, $y1], [$x2 - $r, $y1 + $t], [$x1 + $l, $y1 + $t]],
				[[$x2, $y1], [$x2, $y2], [$x2 - $r, $y2 - $b], [$x2 - $r, $y1 + $t]],
				[[$x2, $y2], [$x1, $y2], [$x1 + $l, $y2 - $b], [$x2 - $r, $y2 - $b]],
				[[$x1, $y2], [$x1, $y1], [$x1 + $l, $y1 + $t], [$x1 + $l, $y2 - $b]],
			];
			$lines = [
				[[$x1, $y1 + $t / 2], [$x2, $y1 + $t / 2]],
				[[$x2 - $r / 2, $y1], [$x2 - $r / 2, $y2]],
				[[$x2, $y2 - $b / 2], [$x1, $y2 - $b / 2]],
				[[$x1 + $l / 2, $y2], [$x1 + $l / 2, $y1]],
			];
			foreach ( $sides as $i => $_ ) {
				$width = $box->border[$i];
				if ( $width <= 0 ) {
					continue;
				}
				if ( in_array( $styles[$i], ['dashed', 'dotted'], true ) ) {
					$this->c->save();
					$this->c->strokeColor( $colors[$i] )->lineWidth( $width );
					$this->dashFor( $styles[$i], $width );
					$this->c->moveTo( ...$lines[$i][0] )->lineTo( ...$lines[$i][1] )->stroke();
					$this->c->restore();
					continue;
				}
				$this->c->fillColor( $colors[$i] );
				$this->c->polygon( $polys[$i] )->fill();
			}
		}
		$this->c->restore();
	}

	private function dashFor( string $style, float $w ) : void {
		if ( 'dotted' === $style ) {
			$this->c->lineCap( 'round' )->dash( [0, $w * 2] );
		} else {
			$this->c->dash( [$w * 3, $w * 2] );
		}
	}

	private function paintShadow( Box $box ) : void {
		$v = trim( $box->style->get( 'box-shadow' ) );
		if ( '' === $v || 'none' === strtolower( $v ) || $box->w <= 0 || $box->h <= 0 ) {
			return;
		}
		foreach ( array_reverse( CssParser::splitTopLevel( $v, ',' ) ) as $shadow ) {
			$tokens = CssParser::splitWhitespace( trim( $shadow ) );
			if ( in_array( 'inset', array_map( 'strtolower', $tokens ), true ) ) {
				continue;
			}
			$nums = [];
			$color = null;
			foreach ( $tokens as $t ) {
				$len = $box->style->toPoints( $t );
				if ( null !== $len && preg_match( '/^-?[\d.]/', $t ) ) {
					$nums[] = $len;
				} else {
					$color = Color::parse( $t ) ?? $color;
				}
			}
			[$ox, $oy, $blur, $spread] = array_pad( $nums, 4, 0.0 );
			$color ??= Color::gray( 0, 0.3 );
			$radii = $this->outerRadii( $box );
			$steps = $blur > 0 ? max( 3, min( 10, (int) ceil( $blur / 2 ) ) ) : 1;
			$this->c->save();
			for ( $i = 0; $i < $steps; $i++ ) {
				$grow = $spread + ( $steps > 1 ? $blur * ( $i / ( $steps - 1 ) - 0.5 ) : 0 );
				$alpha = $color->alpha / $steps * ( $steps > 1 ? 1.6 : 1 );
				$this->c->fillColor( $color->withAlpha( min( 1, $alpha ) ) );
				$rect = [$box->x + $ox - $grow, $box->y + $oy - $grow, $box->w + 2 * $grow, $box->h + 2 * $grow];
				$rr = array_map( fn ( $r ) => [max( 0, $r[0] + $grow ), max( 0, $r[1] + $grow )], $radii );
				$this->roundedPath( $rect, $rr )->fill();
			}
			$this->c->restore();
		}
	}

	private function paintImage( Box $box ) : void {
		if ( null === $box->image || ! $this->visible( $box->y, $box->y + $box->h ) ) {
			return;
		}
		$img = $box->image;
		$x = $box->contentX();
		$y = $box->contentY();
		$w = $box->contentWidth();
		$h = $box->contentHeight();
		if ( $w <= 0 || $h <= 0 ) {
			return;
		}
		$fit = strtolower( $box->style->get( 'object-fit' ) );
		$iw = max( 1, $img->width );
		$ih = max( 1, $img->height );
		$dw = $w;
		$dh = $h;
		if ( 'contain' === $fit || 'scale-down' === $fit ) {
			$scale = min( $w / $iw, $h / $ih );
			if ( 'scale-down' === $fit ) {
				$scale = min( $scale, 0.75 );
			}
			$dw = $iw * $scale;
			$dh = $ih * $scale;
		} elseif ( 'cover' === $fit ) {
			$scale = max( $w / $iw, $h / $ih );
			$dw = $iw * $scale;
			$dh = $ih * $scale;
		} elseif ( 'none' === $fit ) {
			$dw = $iw * 0.75;
			$dh = $ih * 0.75;
		}
		[$ox, $oy] = $this->bgPosition( $box->style->get( 'object-position' ) ?: '50% 50%', $w - $dw, $h - $dh, $box->style );
		if ( '' === $fit || 'fill' === $fit ) {
			$ox = $oy = 0.0;
		}
		$this->c->save();
		if ( $box->style->hasRadius() || 'cover' === $fit || 'none' === $fit ) {
			$this->roundedPath( [$x, $y, $w, $h], $this->innerRadii( $box ) )->clip();
		}
		$this->drawImage( $img, $x + $ox, $y + $oy, $dw, $dh, null !== $box->element && 'svg' === strtolower( $box->element->nodeName ) ? $box : null );
		$this->c->restore();
	}
}
