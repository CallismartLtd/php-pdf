<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf;

use Callismart\PhpPdf\Barcode\Barcode;
use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Font\FontFace;
use Callismart\PhpPdf\Graphics\Canvas;
use Callismart\PhpPdf\Graphics\Gradient;
use Callismart\PhpPdf\Graphics\TextWrapper;
use Callismart\PhpPdf\Image\Image;
use Callismart\PhpPdf\Svg\SvgImage;
use Callismart\PhpPdf\Text\Bidi;

/**
 * A page with a fluent drawing API.
 *
 * Coordinates and lengths use the document unit (see Document::setUnit())
 * with the origin at the top-left corner. Font sizes are always in points.
 */
final class Page {
	private Canvas $canvas;
	private Canvas $mainCanvas;
	/** @var list<array<string,mixed>> */
	private array $annotations = [];

	private string $fontFamily;
	private int $fontWeight = 400;
	private string $fontStyle = 'normal';
	private float $fontSize = 12;
	private Color $textColor;
	private Color $fillColor;
	private Color $strokeColor;
	private float $lineHeight = 1.25;
	private float $letterSpacing = 0;
	/** Base direction of text: 0 left-to-right, 1 right-to-left, null from the text itself. */
	private ?int $direction = null;
	private float $cursorY;

	/** @param array{float,float,float,float} $margins top, right, bottom, left in points */
	public function __construct(
		private readonly Document $document,
		private readonly PageSize $size,
		private array $margins,
		private readonly int $index,
	) {
		$this->mainCanvas = new Canvas( $document->resources(), $size->height );
		$this->canvas = $this->mainCanvas;
		$this->fontFamily = $document->fonts()->defaultFamily();
		$this->textColor = Color::black();
		$this->fillColor = Color::gray( 0.9 );
		$this->strokeColor = Color::black();
		$this->cursorY = $margins[0];
	}

	// ------------------------------------------------------------------
	// Accessors
	// ------------------------------------------------------------------

	public function document() : Document {
		return $this->document;
	}

	/** Return to the document for further chaining. */
	public function end() : Document {
		return $this->document;
	}

	/** 1-based page number. */
	public function number() : int {
		return $this->index + 1;
	}

	public function index() : int {
		return $this->index;
	}

	public function size() : PageSize {
		return $this->size;
	}

	public function width() : float {
		return $this->fromPt( $this->size->width );
	}

	public function height() : float {
		return $this->fromPt( $this->size->height );
	}

	/** @return array{top:float,right:float,bottom:float,left:float} in document units */
	public function margins() : array {
		[$t, $r, $b, $l] = $this->margins;
		return ['top' => $this->fromPt( $t ), 'right' => $this->fromPt( $r ), 'bottom' => $this->fromPt( $b ), 'left' => $this->fromPt( $l )];
	}

	/** @return array{float,float,float,float} margins in points */
	public function marginsPt() : array {
		return $this->margins;
	}

	/** Width available between the left and right margins. */
	public function contentWidth() : float {
		return $this->fromPt( $this->size->width - $this->margins[1] - $this->margins[3] );
	}

	/** Vertical position below the last flowing text block (document units). */
	public function cursor() : float {
		return $this->fromPt( $this->cursorY );
	}

	public function setCursor( float $y ) : self {
		$this->cursorY = $this->pt( $y );
		return $this;
	}

	/** Raw canvas for advanced drawing (points, top-left origin). */
	public function canvas() : Canvas {
		return $this->canvas;
	}

	/** @internal */
	public function mainCanvas() : Canvas {
		return $this->mainCanvas;
	}

	/** @internal Temporarily draw onto another canvas (headers, footers, overlays). */
	public function drawOn( Canvas $canvas, \Closure $fn ) : void {
		$prev = $this->canvas;
		$this->canvas = $canvas;
		try {
			$fn( $this );
		} finally {
			$this->canvas = $prev;
		}
	}

	/** @return list<array<string,mixed>> */
	public function annotations() : array {
		return $this->annotations;
	}

	private function pt( float $v ) : float {
		return $this->document->unit()->toPoints( $v );
	}

	private function fromPt( float $v ) : float {
		return $this->document->unit()->fromPoints( $v );
	}

	// ------------------------------------------------------------------
	// State
	// ------------------------------------------------------------------

	/**
	 * Select a font.
	 *
	 * @param string $style any of "bold", "italic", "bold italic", or a numeric weight like "600"
	 * @param float|null $size size in points
	 */
	public function font( string $family, ?float $size = null, string $style = '' ) : self {
		$this->fontFamily = $family;
		$this->fontWeight = 400;
		$this->fontStyle = 'normal';
		foreach ( preg_split( '/\s+/', strtolower( trim( $style ) ) ) ?: [] as $token ) {
			if ( 'italic' === $token || 'oblique' === $token ) {
				$this->fontStyle = 'italic';
			} elseif ( '' !== $token && 'normal' !== $token && 'regular' !== $token ) {
				$this->fontWeight = Font\FontManager::weight( $token );
			}
		}
		if ( null !== $size ) {
			$this->fontSize = $size;
		}
		return $this;
	}

	public function fontSize( float $points ) : self {
		$this->fontSize = $points;
		return $this;
	}

	public function bold( bool $bold = true ) : self {
		$this->fontWeight = $bold ? 700 : 400;
		return $this;
	}

	public function italic( bool $italic = true ) : self {
		$this->fontStyle = $italic ? 'italic' : 'normal';
		return $this;
	}

	public function textColor( Color|string|array $color ) : self {
		$this->textColor = Color::of( $color );
		return $this;
	}

	public function fillColor( Color|string|array $color ) : self {
		$this->fillColor = Color::of( $color );
		return $this;
	}

	public function strokeColor( Color|string|array $color ) : self {
		$this->strokeColor = Color::of( $color );
		return $this;
	}

	/** Line width in document units. */
	public function lineWidth( float $width ) : self {
		$this->canvas->lineWidth( $this->pt( $width ) );
		return $this;
	}

	/** @param list<float> $pattern dash pattern in document units; [] for solid */
	public function dash( array $pattern = [], float $phase = 0 ) : self {
		$this->canvas->dash( array_map( $this->pt( ... ), $pattern ), $this->pt( $phase ) );
		return $this;
	}

	public function lineHeight( float $factor ) : self {
		$this->lineHeight = $factor;
		return $this;
	}

	/** Extra space between characters, in points. */
	public function letterSpacing( float $points ) : self {
		$this->letterSpacing = $points;
		return $this;
	}

	/**
	 * Base direction for text: 'ltr', 'rtl', or 'auto' (the default) to
	 * take it from the first strong character of each paragraph.
	 *
	 * Right-to-left and mixed text is always reordered with the Unicode
	 * bidirectional algorithm; the base direction decides the order of
	 * the runs and what 'start' and 'end' alignment mean.
	 */
	public function direction( string $direction ) : self {
		$this->direction = match ( strtolower( $direction ) ) {
			'ltr' => 0,
			'rtl' => 1,
			'auto' => null,
			default => throw new PdfException( "Unknown text direction '{$direction}'" ),
		};
		return $this;
	}

	public function face() : FontFace {
		return $this->document->fonts()->resolve( $this->fontFamily, $this->fontWeight, $this->fontStyle );
	}

	/** Width of a string with the current font, in document units. */
	public function textWidth( string $text ) : float {
		return $this->fromPt( $this->face()->width( $text, $this->fontSize, $this->letterSpacing ) );
	}

	// ------------------------------------------------------------------
	// Text
	// ------------------------------------------------------------------

	/**
	 * Draw a single line of text. $y is the top of the line box.
	 *
	 * @param 'left'|'center'|'right'|'start'|'end' $align alignment relative to $x
	 *        ('start' is left for left-to-right text, right for right-to-left text)
	 */
	public function text( float $x, float $y, string $text, string $align = 'left' ) : self {
		$face = $this->face();
		$size = $this->fontSize;
		$level = $this->levelOf( $text );
		$w = $this->measure( $text, $face, $size );
		$xPt = $this->pt( $x );
		$xPt -= match ( self::physicalAlign( $align, $level ) ) {
			'center' => $w / 2, 'right' => $w, default => 0
		};
		$baseline = $this->pt( $y ) + $this->baselineOffset( $face, $size );
		$this->drawRun( $xPt, $baseline, $text, $face, $size, $level );
		return $this;
	}

	/**
	 * A function giving the width of text in points: the face's own widths
	 * when no fallback fonts are set, else measure().
	 */
	private function measurer( FontFace $face, float $size ) : ?\Closure {
		return $this->document->fonts()->fallbackFaces( $this->fontWeight, $this->fontStyle )
			? fn ( string $t ) : float => $this->measure( $t, $face, $size )
			: null; // TextWrapper's default
	}

	/** Width of text in points, measured with the fonts it will be drawn with. */
	private function measure( string $text, FontFace $face, float $size ) : float {
		$fallbacks = $this->document->fonts()->fallbackFaces( $this->fontWeight, $this->fontStyle );
		if ( ! $fallbacks ) {
			return $face->width( $text, $size, $this->letterSpacing );
		}
		$w = 0.0;
		foreach ( self::splitByFont( $text, $face, $fallbacks ) as [$piece, $pieceFace] ) {
			$w += $pieceFace->width( $piece, $size, $this->letterSpacing );
		}
		return $w;
	}

	/** Paragraph level of a text: the page direction, or from its first strong character. */
	private function levelOf( string $text ) : int {
		if ( null !== $this->direction ) {
			return $this->direction;
		}
		if ( ! Bidi::hasRtl( $text ) ) {
			return 0;
		}
		return Bidi::paragraphLevel( array_map( static fn ( string $c ) : int => mb_ord( $c, 'UTF-8' ), mb_str_split( $text, 1, 'UTF-8' ) ) );
	}

	private static function physicalAlign( string $align, int $level ) : string {
		return match ( $align ) {
			'start' => 1 === $level ? 'right' : 'left',
			'end' => 1 === $level ? 'left' : 'right',
			default => $align,
		};
	}

	private function baselineOffset( FontFace $face, float $size ) : float {
		$asc = $face->font->ascent() * $size / 1000;
		$desc = -$face->font->descent() * $size / 1000;
		$lh = $size * $this->lineHeight;
		return ( $lh - ( $asc + $desc ) ) / 2 + $asc;
	}

	/**
	 * Draw one line of text in logical order: reorder it into directional
	 * runs, then draw each run with the fonts that have its characters.
	 */
	private function drawRun( float $x, float $baseline, string $text, FontFace $face, float $size, int $level = 0 ) : void {
		$runs = 0 === $level && ! Bidi::hasRtl( $text ) ? [['text' => $text, 'level' => 0]] : Bidi::visualRuns( $text, $level );
		// Character-level fallback to other fonts when glyphs are missing.
		$fallbacks = $this->document->fonts()->fallbackFaces( $this->fontWeight, $this->fontStyle );
		foreach ( $runs as $run ) {
			$rtl = 1 === $run['level'] % 2;
			$pieces = $fallbacks ? self::splitByFont( $run['text'], $face, $fallbacks ) : [[$run['text'], $face]];
			foreach ( $rtl ? array_reverse( $pieces ) : $pieces as [$piece, $pieceFace] ) {
				$this->canvas->text( $x, $baseline, $piece, $pieceFace, $size, $this->textColor, $this->letterSpacing, 100.0, $rtl );
				$x += $pieceFace->width( $piece, $size, $this->letterSpacing );
			}
		}
	}

	/**
	 * @param list<FontFace> $fallbacks
	 * @return list<array{string,FontFace}>
	 */
	public static function splitByFont( string $text, FontFace $face, array $fallbacks ) : array {
		$runs = [];
		$cur = '';
		$curFace = $face;
		foreach ( mb_str_split( $text ) as $ch ) {
			$cp = mb_ord( $ch );
			$use = $face;
			if ( ! $face->font->hasGlyph( $cp ) && $cp > 32 ) {
				foreach ( $fallbacks as $fb ) {
					if ( $fb->font->hasGlyph( $cp ) ) {
						$use = $fb;
						break;
					}
				}
			}
			if ( $use !== $curFace && '' !== $cur ) {
				$runs[] = [$cur, $curFace];
				$cur = '';
			}
			$curFace = $use;
			$cur .= $ch;
		}
		if ( '' !== $cur ) {
			$runs[] = [$cur, $curFace];
		}
		return $runs;
	}

	/**
	 * Draw word-wrapped text inside a column. Updates the cursor to the
	 * bottom of the block.
	 *
	 * @param float|null $y top of the block; defaults to the current cursor
	 * @param 'left'|'center'|'right'|'justify'|'start'|'end' $align
	 *        ('start' is left for left-to-right paragraphs, right for right-to-left ones)
	 */
	public function textBox( float $x, ?float $y, float $width, string $text, string $align = 'start' ) : self {
		$face = $this->face();
		$size = $this->fontSize;
		$wPt = $this->pt( $width );
		$xPt = $this->pt( $x );
		$top = null === $y ? $this->cursorY : $this->pt( $y );
		$lh = $size * $this->lineHeight;
		$offset = $this->baselineOffset( $face, $size );
		$i = 0;
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) ?: [] as $paragraph ) {
			$level = $this->levelOf( $paragraph );
			$lines = TextWrapper::wrap( $paragraph, $face, $size, $wPt, $this->letterSpacing, $this->measurer( $face, $size ) );
			$last = count( $lines ) - 1;
			foreach ( $lines as $n => $line ) {
				$this->drawLine( $xPt, $top + $i++ * $lh + $offset, $wPt, $line, $align, $n < $last, $face, $size, $level );
			}
		}
		$this->cursorY = $top + $i * $lh;
		return $this;
	}

	/** Draw a line stretched to the column width by widening its spaces. */
	private function justifyLine( float $x, float $baseline, float $width, string $line, FontFace $face, float $size, int $level ) : void {
		$ltr = 0 === $level && ! Bidi::hasRtl( $line );
		// The common case, one left-to-right run in one font: a single text
		// operation with word spacing.
		if ( $ltr && ! $face->shapes( $line ) && ! $this->document->fonts()->fallbackFaces( $this->fontWeight, $this->fontStyle ) ) {
			$words = explode( ' ', $line );
			$natural = 0.0;
			foreach ( $words as $word ) {
				$natural += $face->width( $word, $size, $this->letterSpacing );
			}
			$spaces = count( $words ) - 1;
			$natural += $spaces * $face->width( ' ', $size, $this->letterSpacing );
			$this->canvas->text( $x, $baseline, $line, $face, $size, $this->textColor, $this->letterSpacing, 100.0, false, ( $width - $natural ) / $spaces );
			return;
		}
		$runs = $ltr ? [['text' => $line, 'level' => 0]] : Bidi::visualRuns( $line, $level );
		// words and spaces in display order
		$tokens = [];
		foreach ( $runs as $run ) {
			$parts = preg_split( '/( )/', $run['text'], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY ) ?: [];
			$rtl = 1 === $run['level'] % 2;
			foreach ( $rtl ? array_reverse( $parts ) : $parts as $part ) {
				$tokens[] = [$part, $run['level']];
			}
		}
		$spaces = 0;
		$natural = 0.0;
		foreach ( $tokens as [$part] ) {
			$natural += $this->measure( $part, $face, $size );
			$spaces += ' ' === $part ? 1 : 0;
		}
		$extra = $spaces > 0 ? ( $width - $natural ) / $spaces : 0.0;
		foreach ( $tokens as [$part, $partLevel] ) {
			$w = $this->measure( $part, $face, $size );
			if ( ' ' !== $part ) {
				$this->drawRun( $x, $baseline, $part, $face, $size, $partLevel % 2 );
			}
			$x += $w + ( ' ' === $part ? $extra : 0 );
		}
	}

	/** Draw one wrapped line of a text block; $more is true for every line but a paragraph's last. */
	private function drawLine( float $xPt, float $baseline, float $wPt, string $line, string $align, bool $more, FontFace $face, float $size, int $level ) : void {
		if ( 'justify' === $align && $more && str_contains( $line, ' ' ) ) {
			$this->justifyLine( $xPt, $baseline, $wPt, $line, $face, $size, $level );
			return;
		}
		$lineAlign = self::physicalAlign( 'justify' === $align ? 'start' : $align, $level );
		$lw = $this->measure( $line, $face, $size );
		$dx = match ( $lineAlign ) {
			'center' => ( $wPt - $lw ) / 2, 'right' => $wPt - $lw, default => 0
		};
		$this->drawRun( $xPt + $dx, $baseline, $line, $face, $size, $level );
	}

	/**
	 * Flowing paragraph between the page margins starting at the cursor.
	 *
	 * Text that does not fit above the bottom margin continues at the top
	 * of the next page (added when needed, with the same size, margins and
	 * text settings). Returns the page the paragraph ends on, so chains
	 * carry on there:
	 *
	 *     foreach ( $paragraphs as $p ) { $page = $page->paragraph( $p, 'justify', 3 ); }
	 */
	public function paragraph( string $text, string $align = 'start', float $spaceAfter = 0 ) : self {
		$page = $this;
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) ?: [] as $paragraph ) {
			$page = $page->flow( $paragraph, $align );
		}
		$page->cursorY += $page->pt( $spaceAfter );
		return $page;
	}

	private function flow( string $paragraph, string $align ) : self {
		$face = $this->face();
		$size = $this->fontSize;
		$wPt = $this->size->width - $this->margins[1] - $this->margins[3];
		$lh = $size * $this->lineHeight;
		$offset = $this->baselineOffset( $face, $size );
		$level = $this->levelOf( $paragraph );
		$lines = TextWrapper::wrap( $paragraph, $face, $size, $wPt, $this->letterSpacing, $this->measurer( $face, $size ) );
		$last = count( $lines ) - 1;
		$page = $this;
		foreach ( $lines as $n => $line ) {
			if ( $page->cursorY + $lh > $page->size->height - $page->margins[2] && $page->cursorY > $page->margins[0] ) {
				$page = $page->continuation();
			}
			$page->drawLine( $page->margins[3], $page->cursorY + $offset, $wPt, $line, $align, $n < $last, $face, $size, $level );
			$page->cursorY += $lh;
		}
		return $page;
	}

	/** The next page (added if this is the last), with this page's text settings and the cursor at its top. */
	private function continuation() : self {
		$next = $this->document->pages()[$this->index + 1] ?? $this->document->addPageWithMargins( $this->size, $this->margins );
		$next->fontFamily = $this->fontFamily;
		$next->fontWeight = $this->fontWeight;
		$next->fontStyle = $this->fontStyle;
		$next->fontSize = $this->fontSize;
		$next->textColor = $this->textColor;
		$next->lineHeight = $this->lineHeight;
		$next->letterSpacing = $this->letterSpacing;
		$next->direction = $this->direction;
		$next->cursorY = $next->margins[0];
		return $next;
	}

	// ------------------------------------------------------------------
	// Shapes
	// ------------------------------------------------------------------

	private function paint( string $style ) : void {
		$style = strtoupper( $style );
		$fill = str_contains( $style, 'F' );
		$stroke = str_contains( $style, 'S' ) || str_contains( $style, 'D' );
		if ( $fill ) {
			$this->canvas->fillColor( $this->fillColor );
		}
		if ( $stroke ) {
			$this->canvas->strokeColor( $this->strokeColor );
		}
		match ( true ) {
			$fill && $stroke => $this->canvas->fillAndStroke(),
			$fill => $this->canvas->fill(),
			default => $this->canvas->stroke(),
		};
	}

	public function line( float $x1, float $y1, float $x2, float $y2 ) : self {
		$this->canvas->save();
		$this->canvas->strokeColor( $this->strokeColor );
		$this->canvas->moveTo( $this->pt( $x1 ), $this->pt( $y1 ) )->lineTo( $this->pt( $x2 ), $this->pt( $y2 ) )->stroke();
		$this->canvas->restore();
		return $this;
	}

	/**
	 * @param string $style "S" stroke, "F" fill, "FS" both
	 * @param float|list<float> $radius corner radius or [tl, tr, br, bl]
	 */
	public function rect( float $x, float $y, float $w, float $h, string $style = 'S', float|array $radius = 0 ) : self {
		$this->canvas->save();
		$r = is_array( $radius ) ? array_map( $this->pt( ... ), $radius ) : $this->pt( $radius );
		if ( 0.0 === $r || $r === [0.0, 0.0, 0.0, 0.0] ) {
			$this->canvas->rect( $this->pt( $x ), $this->pt( $y ), $this->pt( $w ), $this->pt( $h ) );
		} else {
			$this->canvas->roundedRect( $this->pt( $x ), $this->pt( $y ), $this->pt( $w ), $this->pt( $h ), $r );
		}
		$this->paint( $style );
		$this->canvas->restore();
		return $this;
	}

	public function circle( float $cx, float $cy, float $r, string $style = 'S' ) : self {
		return $this->ellipse( $cx, $cy, $r, $r, $style );
	}

	public function ellipse( float $cx, float $cy, float $rx, float $ry, string $style = 'S' ) : self {
		$this->canvas->save();
		$this->canvas->ellipse( $this->pt( $cx ), $this->pt( $cy ), $this->pt( $rx ), $this->pt( $ry ) );
		$this->paint( $style );
		$this->canvas->restore();
		return $this;
	}

	/** @param list<array{float,float}> $points */
	public function polygon( array $points, string $style = 'S', bool $close = true ) : self {
		$this->canvas->save();
		$this->canvas->polygon( array_map( fn ( $p ) => [$this->pt( $p[0] ), $this->pt( $p[1] )], $points ), $close );
		$this->paint( $style );
		$this->canvas->restore();
		return $this;
	}

	/**
	 * Fill a rectangle with a gradient.
	 *
	 * @param Gradient|list<Color|string> $gradient gradient or colours for a linear gradient
	 * @param float $angle CSS angle (180 = top to bottom) when colours are given
	 */
	public function gradient( float $x, float $y, float $w, float $h, Gradient|array $gradient, float $angle = 180, float|array $radius = 0 ) : self {
		$g = $gradient instanceof Gradient ? $gradient : Gradient::linear( $gradient, $angle );
		$c = $this->canvas;
		$c->save();
		$r = is_array( $radius ) ? array_map( $this->pt( ... ), $radius ) : $this->pt( $radius );
		$c->roundedRect( $this->pt( $x ), $this->pt( $y ), $this->pt( $w ), $this->pt( $h ), $r )->clip();
		$c->gradient( $g, $this->pt( $x ), $this->pt( $y ), $this->pt( $w ), $this->pt( $h ), false );
		$c->restore();
		return $this;
	}

	// ------------------------------------------------------------------
	// Images
	// ------------------------------------------------------------------

	/**
	 * Place an image. Give width and/or height; the missing one keeps the
	 * aspect ratio. With both and $fit = true, the image is scaled to fit
	 * inside the box and centred.
	 */
	public function image( string|Image|SvgImage $source, float $x, float $y, ?float $width = null, ?float $height = null, bool $fit = false ) : self {
		$img = is_string( $source ) ? $this->document->loadImage( $source ) : $source;
		$ratio = $img->height / max( 1e-6, $img->width );
		$xPt = $this->pt( $x );
		$yPt = $this->pt( $y );
		if ( null === $width && null === $height ) {
			$w = $img->width * 0.75; // 96 dpi
			$h = $img->height * 0.75;
		} elseif ( null === $height ) {
			$w = $this->pt( (float) $width );
			$h = $w * $ratio;
		} elseif ( null === $width ) {
			$h = $this->pt( $height );
			$w = $h / $ratio;
		} else {
			$w = $this->pt( $width );
			$h = $this->pt( $height );
			if ( $fit ) {
				$scale = min( $w / max( 1e-6, $img->width ), $h / max( 1e-6, $img->height ) );
				$nw = $img->width * $scale;
				$nh = $img->height * $scale;
				$xPt += ( $w - $nw ) / 2;
				$yPt += ( $h - $nh ) / 2;
				[$w, $h] = [$nw, $nh];
			}
		}
		if ( $img instanceof SvgImage ) {
			$img->render( $this->canvas, $xPt, $yPt, $w, $h, $this->document->fonts() );
		} else {
			$this->canvas->image( $img, $xPt, $yPt, $w, $h );
		}
		return $this;
	}

	/**
	 * Draw a barcode or QR code. With only a width, the height follows the
	 * code's natural proportions (square for QR codes).
	 *
	 *     $page->barcode( Barcode::code128( 'ABC-123' ), 10, 10, 60, 15 );
	 */
	public function barcode( Barcode $code, float $x, float $y, ?float $width = null, ?float $height = null ) : self {
		$ratio = $code->height / max( 1e-6, $code->width );
		if ( null === $width && null === $height ) {
			$w = $code->width * 0.75;
			$h = $code->height * 0.75;
		} elseif ( null === $height ) {
			$w = $this->pt( (float) $width );
			$h = $w * $ratio;
		} elseif ( null === $width ) {
			$h = $this->pt( $height );
			$w = $h / $ratio;
		} else {
			$w = $this->pt( $width );
			$h = $this->pt( $height );
		}
		$code->render( $this->canvas, $this->pt( $x ), $this->pt( $y ), $w, $h, $this->document->fonts() );
		return $this;
	}

	/**
	 * Draw a QR code $size units square, quiet zone included.
	 *
	 * @param string $errorCorrection L, M, Q or H
	 */
	public function qrCode( string $data, float $x, float $y, float $size, string $errorCorrection = 'M' ) : self {
		return $this->barcode( Barcode::qr( $data, $errorCorrection ), $x, $y, $size, $size );
	}

	// ------------------------------------------------------------------
	// Links, transforms, HTML
	// ------------------------------------------------------------------

	/** Clickable area opening an external URL. */
	public function link( float $x, float $y, float $w, float $h, string $url ) : self {
		return $this->addLinkPt( $this->pt( $x ), $this->pt( $y ), $this->pt( $w ), $this->pt( $h ), $url );
	}

	/** Clickable area jumping to another page (1-based) of this document. */
	public function linkToPage( float $x, float $y, float $w, float $h, int $page, float $top = 0 ) : self {
		$this->annotations[] = ['rect' => [$this->pt( $x ), $this->pt( $y ), $this->pt( $w ), $this->pt( $h )], 'page' => $page - 1, 'top' => $this->pt( $top )];
		return $this;
	}

	/** @internal link in points; "#name" targets a named destination */
	public function addLinkPt( float $x, float $y, float $w, float $h, string $target ) : self {
		$this->annotations[] = str_starts_with( $target, '#' )
			? ['rect' => [$x, $y, $w, $h], 'name' => substr( $target, 1 )]
			: ['rect' => [$x, $y, $w, $h], 'uri' => $target];
		return $this;
	}

	// ------------------------------------------------------------------
	// Form fields
	// ------------------------------------------------------------------

	/**
	 * A text box the reader can type into.
	 *
	 * @param array<string,mixed> $options see Form\Field and Form\TextField:
	 *        multiline, password, maxLength, tooltip, required, readOnly, font,
	 *        fontSize, color, background, border, borderWidth, align
	 */
	public function textField( string $name, float $x, float $y, float $w, float $h, string $value = '', array $options = [] ) : self {
		$field = new Form\TextField( $name, $options );
		$field->value = $value;
		$this->document->addField( $field );
		$field->addWidget( $this->index, $this->pt( $x ), $this->pt( $y ), $this->pt( $w ), $this->pt( $h ) );
		return $this;
	}

	/**
	 * A check box, $size units square.
	 *
	 * @param array<string,mixed> $options exportValue, style (check, cross, circle, square, diamond) and the common options
	 */
	public function checkbox( string $name, float $x, float $y, float $size, bool $checked = false, array $options = [] ) : self {
		$field = new Form\CheckBox( $name, $options );
		$field->checked = $checked;
		$this->document->addField( $field );
		$field->addWidget( $this->index, $this->pt( $x ), $this->pt( $y ), $this->pt( $size ), $this->pt( $size ) );
		return $this;
	}

	/**
	 * One radio button of the group $name; buttons of a group share the
	 * name and each has its own value. Options apply to the group and are
	 * taken from its first button.
	 *
	 * @param array<string,mixed> $options style (circle by default), allowNone and the common options
	 */
	public function radio( string $name, string $value, float $x, float $y, float $size, bool $checked = false, array $options = [] ) : self {
		$field = $this->document->field( $name );
		if ( null === $field ) {
			$field = new Form\RadioGroup( $name, $options );
			$this->document->addField( $field );
		} elseif ( ! $field instanceof Form\RadioGroup ) {
			throw new Exception\PdfException( "A field named '{$name}' already exists and is not a radio group" );
		}
		$state = $field->addChoice( $value, $checked );
		$field->addWidget( $this->index, $this->pt( $x ), $this->pt( $y ), $this->pt( $size ), $this->pt( $size ), $state );
		return $this;
	}

	/**
	 * A drop-down list, or a list box with ['list' => true].
	 *
	 * @param array<int|string,string> $choices labels, or value => label
	 * @param string|list<string>|null $value selected value(s)
	 * @param array<string,mixed> $options list, multiple, editable, sort and the common options
	 */
	public function select( string $name, float $x, float $y, float $w, float $h, array $choices, string|array|null $value = null, array $options = [] ) : self {
		$field = new Form\ChoiceField( $name, $choices, $value, $options );
		$this->document->addField( $field );
		$field->addWidget( $this->index, $this->pt( $x ), $this->pt( $y ), $this->pt( $w ), $this->pt( $h ) );
		return $this;
	}

	/**
	 * Draw rotated content: the callback receives this page with a rotated
	 * coordinate system (counter-clockwise degrees around (cx, cy)).
	 *
	 * @param \Closure(Page): mixed $draw
	 */
	public function rotated( float $degrees, float $cx, float $cy, \Closure $draw ) : self {
		$this->canvas->save();
		$this->canvas->rotate( $degrees, $this->pt( $cx ), $this->pt( $cy ) );
		$draw( $this );
		$this->canvas->restore();
		return $this;
	}

	/**
	 * Draw with reduced opacity.
	 *
	 * @param \Closure(Page): mixed $draw
	 */
	public function withOpacity( float $opacity, \Closure $draw ) : self {
		$this->canvas->save();
		$this->canvas->opacity( $opacity );
		$draw( $this );
		$this->canvas->restore();
		return $this;
	}

	/**
	 * Render an HTML fragment into a box on this page. Content that does
	 * not fit is clipped; use Document::html() for content that flows
	 * across pages.
	 */
	public function html( string $html, ?float $x = null, ?float $y = null, ?float $width = null, ?Html\HtmlOptions $options = null ) : self {
		$xPt = null === $x ? $this->margins[3] : $this->pt( $x );
		$yPt = null === $y ? $this->cursorY : $this->pt( $y );
		$wPt = null === $width ? $this->size->width - $this->margins[1] - $xPt : $this->pt( $width );
		$renderer = new Html\HtmlRenderer( $this->document, $options ?? new Html\HtmlOptions() );
		$height = $renderer->renderInto( $this, $html, $xPt, $yPt, $wPt );
		$this->cursorY = $yPt + $height;
		return $this;
	}

	/** Add a bookmark pointing at this page. */
	public function bookmark( string $title, float $y = 0, int $level = 0 ) : self {
		$this->document->addBookmark( $title, $this->index, $this->pt( $y ), $level );
		return $this;
	}
}
