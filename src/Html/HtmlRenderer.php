<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Html;

use Callismart\PhpPdf\Color;
use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Font\TrueTypeFont;
use Callismart\PhpPdf\Html\Css\ComputedStyle;
use Callismart\PhpPdf\Html\Css\CssParser;
use Callismart\PhpPdf\Html\Css\Shorthands;
use Callismart\PhpPdf\Html\Css\StyleResolver;
use Callismart\PhpPdf\Html\Css\Stylesheet;
use Callismart\PhpPdf\Html\Css\UserAgentStyles;
use Callismart\PhpPdf\Html\Css\Value;
use Callismart\PhpPdf\Html\Layout\Box;
use Callismart\PhpPdf\Html\Layout\BoxBuilder;
use Callismart\PhpPdf\Html\Layout\LayoutEngine;
use Callismart\PhpPdf\Html\Layout\PageFlow;
use Callismart\PhpPdf\Html\Layout\Painter;
use Callismart\PhpPdf\Image\Image;
use Callismart\PhpPdf\Svg\SvgImage;
use Callismart\PhpPdf\Page;
use Callismart\PhpPdf\PageSize;

/**
 * Renders HTML + CSS into a Document.
 */
final class HtmlRenderer {
	/** @var array<string,string> inline <svg> markup by placeholder id */
	private array $inlineSvgs = [];

	/** @var array<string,Image|SvgImage|null> */
	private array $images = [];
	private static ?Stylesheet $uaSheet = null;
	/** @var array<string,array> */
	private array $pageSetups = [];

	public function __construct( private readonly Document $doc, private readonly HtmlOptions $options ) {}

	/**
	 * Render flowing HTML onto new pages appended to the document.
	 */
	public function render( string $html ) : void {
		$dom = $this->parse( $html );
		$htmlEl = $this->rootElement( $dom );
		// Media queries depend on the page area, which @page itself can
		// change: parse with the default geometry, then again if it moved.
		$defaults = $this->pageSetup( [], ['first' => false, 'left' => false, 'right' => true, 'blank' => false] );
		Value::$viewportWidth = $defaults[0]->width - $defaults[1][1] - $defaults[1][3];
		Value::$viewportHeight = $defaults[0]->height - $defaults[1][0] - $defaults[1][2];
		[$author, $pageRule] = $this->collectStyles( $dom );

		// Page geometry: options > @page > document defaults. Probe the
		// default page plus the :first/:left/:right variants; the content
		// width is the narrowest of them so the flow fits on every page.
		$firstIndex = $this->doc->pageCount();
		$setup = function ( int $i, bool $blank = false ) use ( &$pageRule, $firstIndex ) : array {
			return $this->pageSetup( $pageRule, $this->pageContext( $i, $firstIndex + $i + 1, $blank ) );
		};
		$geometry = function () use ( $setup ) : array {
			$w = PHP_FLOAT_MAX;
			foreach ( [0, 1, 2] as $i ) {
				[$size, $m] = $setup( $i );
				$w = min( $w, $size->width - $m[1] - $m[3] );
			}
			[$size, $m] = $setup( 1 );
			return [$w, $size->height - $m[0] - $m[2]];
		};
		[$contentW, $contentH] = $geometry();
		if ( abs( $contentW - Value::$viewportWidth ) > 0.5 || abs( $contentH - Value::$viewportHeight ) > 0.5 ) {
			Value::$viewportWidth = $contentW;
			Value::$viewportHeight = $contentH;
			[$author, $pageRule] = $this->collectStyles( $dom );
			[$contentW, $contentH] = $geometry();
		}
		$heightOf = function ( int $i ) use ( $setup ) : float {
			[$size, $m] = $setup( $i );
			return $size->height - $m[0] - $m[2];
		};
		foreach ( [0, 1, 2] as $i ) {
			if ( $contentW <= 10 || $heightOf( $i ) <= 10 ) {
				throw new PdfException( 'Page margins leave no room for content' );
			}
		}
		Value::$viewportWidth = $contentW;
		Value::$viewportHeight = $contentH;

		if ( $this->options->importMetadata ) {
			$this->importMetadata( $dom, $htmlEl );
		}
		$this->registerFontFaces( $author );

		$resolver = new StyleResolver( self::uaSheet(), $author );
		$builder = new BoxBuilder( $resolver, $this->doc->fonts(), $this->loader() );
		$root = $builder->buildRoot( $htmlEl );

		$flow = new PageFlow( $heightOf );
		$engine = new LayoutEngine( $builder, $contentH, $contentW, true );
		$engine->setFlow( $flow );
		$engine->firstPageNumber = $firstIndex + 1;
		$height = $engine->layoutRoot( $root, $contentW );
		$pages = $flow->count( $height );
		foreach ( $engine->forcedBreaks as $b ) {
			$pages = max( $pages, $flow->index( $b + 0.01 ) + 1 );
		}
		foreach ( array_keys( $engine->blankPages ) as $b ) {
			$pages = max( $pages, $b + 2 );
		}

		$painter = new Painter( $this->doc, $builder, $this->loader() );
		$painter->headingBookmarks = $this->options->headingBookmarks;
		$painter->forms = $this->options->forms;
		$running = [];
		foreach ( $builder->runningElements as $re ) {
			$running[$re->running] ??= $re;
		}

		$setups = [];
		for ( $i = 0; $i < $pages; $i++ ) {
			$blank = isset( $engine->blankPages[$i] );
			[$size, $margins] = $setup( $i );
			// :blank only changes what is painted, not the geometry
			[, , $pageStyle, $marginBoxes] = $setup( $i, $blank );
			$setups[$i] = [$size, $margins, $marginBoxes];
			$page = $this->doc->addPageWithMargins( $size, $margins );
			$pageBg = $this->pageBackground( $root, $pageStyle );
			if ( null !== $pageBg ) {
				$page->canvas()->save()->fillColor( $pageBg )->rect( 0, 0, $size->width, $size->height )->fill();
				$page->canvas()->restore();
			}
		}
		$total = $this->doc->pageCount();
		for ( $i = 0; $i < $pages; $i++ ) {
			[$size, $margins, $marginBoxes] = $setups[$i];
			$page = $this->doc->page( $firstIndex + $i + 1 );
			$sliceH = $flow->height( $i );
			$painter->paintSlice(
				$page,
				$root,
				$firstIndex + $i,
				$flow->start( $i ),
				$sliceH,
				[$margins[3], $margins[0]],
				[$margins[3] - 0.5, $margins[0] - 0.5, $contentW + 1, $sliceH + 1],
				$firstIndex + $i + 1,
				$total,
			);
			foreach ( $engine->fixedBoxes as $fixed ) {
				$painter->paintFixed( $page, $fixed, [$margins[3], $margins[0]], $firstIndex + $i + 1, $total );
			}
			$this->paintMarginBoxes( $page, $marginBoxes, $running, $resolver, $builder, $painter, $root->style, $size, $margins, $firstIndex + $i + 1, $total );
		}
	}

	/**
	 * Which @page pseudo-classes apply to a page.
	 *
	 * @param int $i 0-based page index within this render
	 * @param int $number 1-based page number in the document
	 * @return array{first:bool,left:bool,right:bool,blank:bool}
	 */
	private function pageContext( int $i, int $number, bool $blank ) : array {
		$right = 1 === $number % 2;
		return ['first' => 0 === $i, 'left' => ! $right, 'right' => $right, 'blank' => $blank];
	}

	/**
	 * Render HTML into a fixed box on an existing page (no pagination).
	 *
	 * @return float height used, in points
	 */
	public function renderInto( Page $page, string $html, float $x, float $y, float $width ) : float {
		$dom = $this->parse( $html );
		$htmlEl = $this->rootElement( $dom );
		Value::$viewportWidth = $width;
		Value::$viewportHeight = $page->size()->height;
		[$author] = $this->collectStyles( $dom );
		$this->registerFontFaces( $author );
		$resolver = new StyleResolver( self::uaSheet(), $author );
		$builder = new BoxBuilder( $resolver, $this->doc->fonts(), $this->loader() );
		$root = $builder->buildRoot( $htmlEl );
		$engine = new LayoutEngine( $builder, 0.0, $width, false );
		$height = $engine->layoutRoot( $root, $width );
		$painter = new Painter( $this->doc, $builder, $this->loader() );
		$painter->headingBookmarks = false;
		$painter->paintSlice( $page, $root, $page->index(), 0, max( $height, 1 ), [$x, $y], null, $page->number(), $this->doc->pageCount() );
		return $height;
	}

	// ------------------------------------------------------------------
	// Parsing
	// ------------------------------------------------------------------

	private function parse( string $html ) : \DOMDocument {
		$dom = new \DOMDocument( '1.0', 'UTF-8' );
		$prev = libxml_use_internal_errors( true );
		if ( ! preg_match( '/<html[\s>]/i', $html ) && ! preg_match( '/<body[\s>]/i', $html ) ) {
			$html = '<!DOCTYPE html><html><head></head><body>' . $html . '</body></html>';
		}
		// Force UTF-8 decoding in libxml's HTML parser.
		$html = preg_replace( '/^\xEF\xBB\xBF/', '', $html ) ?? $html;
		$html = $this->extractInlineSvgs( $html );
		// <barcode … /> is not a void element to the HTML parser: close it.
		$html = preg_replace( '#<barcode\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*?)\s*/>#i', '<barcode$1></barcode>', $html ) ?? $html;
		$dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE );
		foreach ( iterator_to_array( $dom->childNodes ) as $node ) {
			if ( $node instanceof \DOMProcessingInstruction ) {
				$dom->removeChild( $node );
			}
		}
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		return $dom;
	}

	/**
	 * The HTML parser lowercases names (viewBox, linearGradient) and does
	 * not know SVG's XML rules, so each outermost inline <svg> is cut out
	 * here and replaced with an empty placeholder that keeps its
	 * attributes for CSS. The markup is parsed later as XML.
	 */
	private function extractInlineSvgs( string $html ) : string {
		if ( false === stripos( $html, '<svg' ) ) {
			return $html;
		}
		$out = '';
		$pos = 0;
		$len = strlen( $html );
		while ( $pos < $len ) {
			if ( ! preg_match( '/<!--|<(script|style|textarea)\b|<svg(?=[\s>\/])/i', $html, $m, PREG_OFFSET_CAPTURE, $pos ) ) {
				break;
			}
			$at = $m[0][1];
			$out .= substr( $html, $pos, $at - $pos );
			if ( '<!--' === $m[0][0] || isset( $m[1] ) && '' !== $m[1][0] ) {
				// Copy comments and raw-text elements untouched.
				$close = '<!--' === $m[0][0] ? '-->' : '</' . $m[1][0];
				$end = stripos( $html, $close, $at + strlen( $m[0][0] ) );
				$end = false === $end ? $len : $end + strlen( $close );
				$out .= substr( $html, $at, $end - $at );
				$pos = $end;
				continue;
			}
			$end = $this->svgEnd( $html, $at );
			if ( null === $end ) {
				$out .= substr( $html, $at );
				$pos = $len;
				break;
			}
			$markup = substr( $html, $at, $end - $at );
			$id = (string) count( $this->inlineSvgs );
			$this->inlineSvgs[$id] = self::svgNamespaces( $markup );
			preg_match( '/^<svg\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*?)\/?>/i', $markup, $open );
			$out .= '<svg data-phppdf-svg="' . $id . '"' . rtrim( $open[1] ?? '' ) . '></svg>';
			$pos = $end;
		}
		return $out . substr( $html, $pos );
	}

	/** Offset just past the element that starts with the <svg at $start. */
	private function svgEnd( string $html, int $start ) : ?int {
		$depth = 0;
		$offset = $start;
		while ( preg_match( '/<(\/?)svg\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*?(\/?)>/i', $html, $m, PREG_OFFSET_CAPTURE, $offset ) ) {
			$offset = $m[0][1] + strlen( $m[0][0] );
			if ( '/' === $m[1][0] ) {
				$depth--;
			} elseif ( '/' !== $m[2][0] ) {
				$depth++;
			}
			if ( $depth <= 0 ) {
				return $offset;
			}
		}
		return null;
	}

	/** Declare the SVG and XLink namespaces that inline SVG may omit. */
	private static function svgNamespaces( string $markup ) : string {
		preg_match( '/^<svg\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', $markup, $m );
		$open = $m[0] ?? '';
		$add = '';
		if ( ! preg_match( '/\sxmlns\s*=/', $open ) ) {
			$add .= ' xmlns="http://www.w3.org/2000/svg"';
		}
		if ( str_contains( $markup, 'xlink:' ) && ! str_contains( $open, 'xmlns:xlink' ) ) {
			$add .= ' xmlns:xlink="http://www.w3.org/1999/xlink"';
		}
		return '' === $add ? $markup : '<svg' . $add . substr( $markup, 4 );
	}

	private function rootElement( \DOMDocument $dom ) : \DOMElement {
		$html = $dom->documentElement;
		if ( ! $html instanceof \DOMElement ) {
			throw new PdfException( 'Could not parse HTML' );
		}
		return $html;
	}

	private static function uaSheet() : Stylesheet {
		return self::$uaSheet ??= ( new CssParser( 'print' ) )->parse( UserAgentStyles::CSS );
	}

	/** @return array{Stylesheet,list<array>} */
	private function collectStyles( \DOMDocument $dom ) : array {
		$parser = new CssParser( $this->options->media, function ( string $url ) : ?string {
			return $this->fetch( $url );
		}, Value::$viewportWidth / 0.75, Value::$viewportHeight / 0.75 );
		$sheet = new Stylesheet();
		$xpath = new \DOMXPath( $dom );
		foreach ( $xpath->query( '//style | //link' ) ?: [] as $node ) {
			/** @var \DOMElement $node */
			$media = $node->getAttribute( 'media' );
			if ( '' !== $media && ! $parser->mediaMatches( $media ) ) {
				continue;
			}
			if ( 'style' === strtolower( $node->nodeName ) ) {
				$sheet->merge( $parser->parse( $node->textContent ) );
				continue;
			}
			if ( ! str_contains( strtolower( $node->getAttribute( 'rel' ) ), 'stylesheet' ) ) {
				continue;
			}
			$css = $this->fetch( $node->getAttribute( 'href' ) );
			if ( null !== $css ) {
				$sheet->merge( $parser->parse( $css ) );
			}
		}
		if ( '' !== trim( $this->options->css ) ) {
			$sheet->merge( $parser->parse( $this->options->css ) );
		}
		return [$sheet, $sheet->pageRules];
	}

	// ------------------------------------------------------------------
	// @page
	// ------------------------------------------------------------------

	/**
	 * @param list<array{selector:string,declarations:list<array{string,string,bool}>,margins:array}> $pageRules
	 * @return array{PageSize,array{float,float,float,float},array<string,string>,array<string,array<string,string>>}
	 */
	private function pageSetup( array $pageRules, array $context ) : array {
		$key = md5( serialize( [$pageRules, $context] ) );
		if ( isset( $this->pageSetups[$key] ) ) {
			return $this->pageSetups[$key];
		}
		$size = $this->doc->pageSize();
		$margins = $this->doc->marginsPt();
		$props = [];
		$boxes = [];
		// Matching rules in cascade order: :first/:blank outweigh
		// :left/:right, which outweigh the plain @page rule; ties go to
		// the later rule.
		$matching = [];
		foreach ( $pageRules as $order => $rule ) {
			preg_match_all( '/:(first|left|right|blank)\b/i', $rule['selector'], $m );
			$weight = 0;
			foreach ( $m[1] as $pseudo ) {
				$pseudo = strtolower( $pseudo );
				if ( ! $context[$pseudo] ) {
					continue 2;
				}
				$weight += 'first' === $pseudo || 'blank' === $pseudo ? 10 : 1;
			}
			$matching[] = [$weight, $order, $rule];
		}
		usort( $matching, static fn ( array $a, array $b ) : int => [$a[0], $a[1]] <=> [$b[0], $b[1]] );
		foreach ( $matching as [, , $rule] ) {
			foreach ( $rule['declarations'] as [$p, $v] ) {
				$exp = Shorthands::expand( $p, $v ) ?? [$p => $v];
				foreach ( $exp as $k => $val ) {
					$props[$k] = $val;
				}
			}
			foreach ( $rule['margins'] as $name => $decls ) {
				foreach ( $decls as [$p, $v] ) {
					$boxes[$name][$p] = $v;
				}
			}
		}
		if ( isset( $props['size'] ) ) {
			$size = $this->parsePageSize( $props['size'] ) ?? $size;
		}
		if ( null !== $this->options->pageSize ) {
			$size = PageSize::of( $this->options->pageSize );
		}
		$sides = ['top', 'right', 'bottom', 'left'];
		foreach ( $sides as $i => $side ) {
			if ( isset( $props["margin-{$side}"] ) ) {
				$base = 0 === $i % 2 ? $size->height : $size->width;
				$margins[$i] = Value::toPoints( $props["margin-{$side}"], 12, 12, $base ) ?? $margins[$i];
			}
		}
		if ( null !== $this->options->margins ) {
			$exp = Shorthands::expand( 'margin', $this->options->margins ) ?? [];
			foreach ( $sides as $i => $side ) {
				$margins[$i] = Value::toPoints( $exp["margin-{$side}"] ?? '0', 12, 12, $size->width ) ?? $margins[$i];
			}
		}
		return $this->pageSetups[$key] = [$size, $margins, $props, $boxes];
	}

	private function parsePageSize( string $v ) : ?PageSize {
		$parts = CssParser::splitWhitespace( strtolower( trim( $v ) ) );
		$orientation = null;
		$named = null;
		$lengths = [];
		foreach ( $parts as $p ) {
			if ( 'landscape' === $p || 'portrait' === $p ) {
				$orientation = $p;
			} elseif ( PageSize::isNamed( $p ) ) {
				$named = $p;
			} elseif ( ( $pt = Value::toPoints( $p, 12, 12 ) ) !== null ) {
				$lengths[] = $pt;
			}
		}
		if ( $lengths ) {
			$ps = new PageSize( $lengths[0], $lengths[1] ?? $lengths[0] );
			return PageSize::of( $ps, $orientation );
		}
		if ( null !== $named ) {
			return PageSize::of( $named, $orientation );
		}
		if ( null !== $orientation ) {
			return PageSize::of( $this->doc->pageSize(), $orientation );
		}
		return null;
	}

	/** @param array<string,string> $pageStyle */
	private function pageBackground( Box $root, array $pageStyle ) : ?Color {
		if ( isset( $pageStyle['background-color'] ) ) {
			$c = Color::parse( $pageStyle['background-color'] );
			if ( null !== $c && ! $c->isTransparent() ) {
				return $c;
			}
		}
		$candidates = [$root];
		foreach ( $root->children as $c ) {
			if ( 'body' === $c->tag() ) {
				$candidates[] = $c;
			}
		}
		foreach ( $candidates as $box ) {
			$c = $box->style->color( 'background-color' );
			if ( null !== $c && ! $c->isTransparent() ) {
				// The canvas takes the root/body background; do not paint it twice.
				$box->style->props['background-color'] = 'transparent';
				return $c;
			}
		}
		return null;
	}

	/**
	 * @param array<string,array<string,string>> $boxes
	 * @param array<string,Box> $running
	 * @param array{float,float,float,float} $margins
	 */
	private function paintMarginBoxes( Page $page, array $boxes, array $running, StyleResolver $resolver, BoxBuilder $builder, Painter $painter, ComputedStyle $rootStyle, PageSize $size, array $margins, int $pageNo, int $total ) : void {
		$areas = [
			'top-left' => ['top', 'left'], 'top-center' => ['top', 'center'], 'top-right' => ['top', 'right'],
			'bottom-left' => ['bottom', 'left'], 'bottom-center' => ['bottom', 'center'], 'bottom-right' => ['bottom', 'right'],
			'top-left-corner' => null, 'top-right-corner' => null, 'bottom-left-corner' => null, 'bottom-right-corner' => null,
		];
		$contentW = $size->width - $margins[1] - $margins[3];
		foreach ( $boxes as $name => $decls ) {
			$area = $areas[$name] ?? null;
			if ( null === $area || ! isset( $decls['content'] ) ) {
				continue;
			}
			[$edge, $hAlign] = $area;
			$content = trim( $decls['content'] );
			$props = $decls;
			unset( $props['content'] );
			$expanded = [];
			foreach ( $props as $p => $v ) {
				foreach ( Shorthands::expand( $p, $v ) ?? [$p => $v] as $k => $val ) {
					$expanded[$k] = $val;
				}
			}
			$expanded['text-align'] ??= $hAlign;
			$style = $resolver->anonymous( $rootStyle, $expanded );
			$width = $contentW;
			$engine = new LayoutEngine( $builder, 0.0, $width, false );
			if ( preg_match( '/^element\(\s*([\w-]+)\s*\)$/i', $content, $m ) ) {
				$source = $running[strtolower( $m[1] )] ?? null;
				if ( null === $source ) {
					continue;
				}
				$box = $source->deepClone();
				$box->running = null;
				$box->position = 'static';
				$builder->resolveDynamic( $box, $pageNo, $total );
			} else {
				$text = BoxBuilder::substituteCounters( $builder->contentText( $content, null ), $pageNo, $total );
				if ( '' === $text ) {
					continue;
				}
				$box = new Box( Box::BLOCK, $style, null );
				$acc = (object) ['blocks' => [], 'atoms' => [], 'space' => true, 'counter' => null];
				$builder->addText( $acc, $text, $style, [], null );
				$box->atoms = $acc->atoms;
			}
			$h = $engine->layoutRoot( $box, $width );
			$areaH = 'top' === $edge ? $margins[0] : $margins[2];
			$y = 'top' === $edge ? max( 0.0, ( $areaH - $h ) / 2 ) : $size->height - $margins[2] + max( 0.0, ( $areaH - $h ) / 2 );
			$painter->paintFixed( $page, $box, [$margins[3], $y], $pageNo, $total );
		}
	}

	// ------------------------------------------------------------------
	// Metadata & fonts
	// ------------------------------------------------------------------

	private function importMetadata( \DOMDocument $dom, \DOMElement $html ) : void {
		$meta = $this->doc->metadata();
		$title = $dom->getElementsByTagName( 'title' )->item( 0 );
		if ( null !== $title && '' !== trim( $title->textContent ) && null === $meta->title() ) {
			$meta->setTitle( trim( $title->textContent ) );
		}
		if ( $html->hasAttribute( 'lang' ) && null === $meta->language() ) {
			$meta->setLanguage( $html->getAttribute( 'lang' ) );
		}
		foreach ( $dom->getElementsByTagName( 'meta' ) as $m ) {
			$name = strtolower( $m->getAttribute( 'name' ) );
			$content = trim( $m->getAttribute( 'content' ) );
			if ( '' === $content ) {
				continue;
			}
			match ( $name ) {
				'author' => $meta->authors() ?: $meta->setAuthor( ...array_map( 'trim', explode( ',', $content ) ) ),
				'description', 'subject' => $meta->subject() ?? $meta->setSubject( $content ),
				'keywords' => $meta->keywords() ?: $meta->setKeywords( $content ),
				'generator', 'application-name' => $meta->creator() ?? $meta->setCreator( $content ),
				'copyright', 'dcterms.rights' => $meta->setCopyright( $content ),
				default => null,
			};
		}
	}

	private function registerFontFaces( Stylesheet $sheet ) : void {
		foreach ( $sheet->fontFaces as $face ) {
			$family = trim( $face['font-family'] ?? '', " \"'" );
			$src = $face['src'] ?? '';
			if ( '' === $family || '' === $src ) {
				continue;
			}
			$weight = CssParser::splitWhitespace( $face['font-weight'] ?? '400' )[0] ?? '400';
			$style = strtolower( $face['font-style'] ?? 'normal' );
			foreach ( CssParser::splitTopLevel( $src, ',' ) as $entry ) {
				$url = Value::url( $entry );
				if ( null === $url ) {
					if ( preg_match( '/local\(\s*["\']?([^"\')]+)/i', $entry, $m ) && $this->doc->fonts()->has( $m[1] ) ) {
						$this->doc->fonts()->alias( $family, $m[1] );
						break;
					}
					continue;
				}
				if ( preg_match( '/format\(\s*["\']?(embedded-opentype|svg)/i', $entry ) ) {
					continue;
				}
				$data = $this->fetchBinary( $url );
				if ( null === $data ) {
					continue;
				}
				try {
					$font = TrueTypeFont::fromString( $data );
					$this->doc->fonts()->register( $family, $font, $weight, $style );
					break;
				} catch ( PdfException ) {
					continue;
				}
			}
		}
	}

	// ------------------------------------------------------------------
	// Resource loading
	// ------------------------------------------------------------------

	/** @return \Closure(string): (Image|SvgImage|null) */
	private function loader() : \Closure {
		return function ( string $src ) : Image|SvgImage|null {
			$src = trim( $src );
			if ( array_key_exists( $src, $this->images ) ) {
				return $this->images[$src];
			}
			$img = null;
			try {
				if ( str_starts_with( $src, BoxBuilder::INLINE_SVG ) ) {
					$markup = $this->inlineSvgs[substr( $src, strlen( BoxBuilder::INLINE_SVG ) )] ?? null;
					$img = null !== $markup ? SvgImage::fromString( $markup, $this->svgResourceLoader( '' ) ) : null;
				} else {
					$data = $this->fetchBinary( $src );
					if ( null !== $data ) {
						$img = SvgImage::isSvg( $data )
							? SvgImage::fromString( $data, $this->svgResourceLoader( $src ) )
							: Image::fromString( $data );
					}
				}
			} catch ( PdfException ) {
				$img = null;
			}
			return $this->images[$src] = $img;
		};
	}

	/**
	 * Loader for resources an SVG references. Relative references resolve
	 * against the SVG's own location; every load goes through
	 * fetchBinary(), so the renderer's file and network rules apply.
	 *
	 * @return \Closure(string): ?string
	 */
	private function svgResourceLoader( string $svgUrl ) : \Closure {
		$dir = '';
		if ( '' !== $svgUrl && ! str_starts_with( $svgUrl, 'data:' ) ) {
			$path = explode( '?', explode( '#', $svgUrl )[0] )[0];
			$slash = strrpos( $path, '/' );
			$dir = false === $slash ? '' : substr( $path, 0, $slash + 1 );
		}
		return function ( string $href ) use ( $dir ) : ?string {
			$href = trim( $href );
			if ( '' !== $dir && ! preg_match( '#^([a-z][a-z0-9+.-]*:|/)#i', $href ) ) {
				$href = $dir . $href;
			}
			return $this->fetchBinary( $href );
		};
	}

	private function fetch( string $url ) : ?string {
		return $this->fetchBinary( $url );
	}

	/** Load a resource referenced by the document. */
	private function fetchBinary( string $url ) : ?string {
		$url = trim( html_entity_decode( $url ) );
		if ( '' === $url ) {
			return null;
		}
		if ( str_starts_with( $url, 'data:' ) ) {
			if ( ! preg_match( '#^data:[^,]*?(;base64)?,(.*)$#s', $url, $m ) ) {
				return null;
			}
			$d = '' !== $m[1] ? base64_decode( $m[2], true ) : rawurldecode( $m[2] );
			return false === $d ? null : $d;
		}
		$base = $this->options->basePath;
		if ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $url ) && null !== $base && preg_match( '#^https?://#i', $base ) ) {
			$url = rtrim( $base, '/' ) . '/' . ltrim( $url, '/' );
		}
		if ( preg_match( '#^https?://#i', $url ) ) {
			if ( ! $this->options->allowRemote ) {
				return null;
			}
			$ctx = stream_context_create( ['http' => ['timeout' => $this->options->remoteTimeout, 'follow_location' => 1, 'user_agent' => 'php-pdf']] );
			$data = @file_get_contents( $url, false, $ctx, 0, 50 * 1024 * 1024 );
			return false === $data ? null : $data;
		}
		if ( str_starts_with( $url, 'file://' ) ) {
			$url = substr( $url, 7 );
		}
		if ( preg_match( '#^[a-z][a-z0-9+.-]*:#i', $url ) && ! preg_match( '#^[a-z]:[\\\\/]#i', $url ) ) {
			return null; // other schemes
		}
		$path = rawurldecode( explode( '?', explode( '#', $url )[0] )[0] );
		if ( ! str_starts_with( $path, '/' ) && ! preg_match( '#^[a-z]:[\\\\/]#i', $path ) ) {
			$path = rtrim( $base ?? ( getcwd() ?: '.' ), '/\\' ) . DIRECTORY_SEPARATOR . $path;
		}
		$real = realpath( $path );
		if ( false === $real || ! is_file( $real ) || ! is_readable( $real ) ) {
			return null;
		}
		if ( ! $this->pathAllowed( $real ) ) {
			return null;
		}
		$data = @file_get_contents( $real );
		return false === $data ? null : $data;
	}

	/**
	 * Local files are only read from inside the allowed roots: the
	 * directories given to allowPath() plus basePath. With neither set,
	 * the current working directory is the only root.
	 */
	private function pathAllowed( string $real ) : bool {
		$allowed = $this->options->allowedPaths;
		if ( null !== $this->options->basePath && ! preg_match( '#^https?://#i', $this->options->basePath ) ) {
			$allowed[] = $this->options->basePath;
		}
		if ( ! $allowed ) {
			$allowed[] = getcwd() ?: '.';
		}
		foreach ( $allowed as $dir ) {
			$d = realpath( $dir );
			if ( false !== $d && ( $real === $d || str_starts_with( $real, rtrim( $d, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) ) {
				return true;
			}
		}
		return false;
	}
}
