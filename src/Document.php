<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf;

use Callismart\PhpPdf\Conformance\PdfA;
use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Font\FontInterface;
use Callismart\PhpPdf\Font\FontManager;
use Callismart\PhpPdf\Graphics\Canvas;
use Callismart\PhpPdf\Graphics\Resources;
use Callismart\PhpPdf\Html\HtmlOptions;
use Callismart\PhpPdf\Html\HtmlRenderer;
use Callismart\PhpPdf\Image\Image;
use Callismart\PhpPdf\Svg\SvgImage;
use Callismart\PhpPdf\Security\Encryption;
use Callismart\PhpPdf\Security\Signer;
use Callismart\PhpPdf\Writer\PdfRaw;
use Callismart\PhpPdf\Writer\ObjectStore;
use Callismart\PhpPdf\Writer\PdfName;
use Callismart\PhpPdf\Writer\PdfReference;
use Callismart\PhpPdf\Writer\PdfString;

/**
 * A PDF document: the entry point of the fluent API.
 *
 *   Document::create()
 *       ->setTitle('Invoice #42')->setAuthor('ACME Ltd')
 *       ->registerFont('Inter', __DIR__ . '/Inter-Regular.ttf')
 *       ->addPage()
 *           ->font('Inter', 18, 'bold')->text(20, 20, 'Hello world')
 *       ->end()
 *       ->save('hello.pdf');
 */
final class Document {
	private Unit $unit = Unit::Millimeter;
	private PageSize $pageSize;
	/** @var array{float,float,float,float} top, right, bottom, left in points */
	private array $margins;
	/** @var list<Page> */
	private array $pages = [];
	private FontManager $fonts;
	private Resources $resources;
	private Metadata $metadata;
	/** @var list<Watermark> */
	private array $watermarks = [];
	/** @var list<\Closure> */
	private array $pageDecorators = [];
	/** @var list<array{title:string,page:int,top:float,level:int}> */
	private array $bookmarks = [];
	/** @var array<string,array{int,float}> name => [page index, top] */
	private array $destinations = [];
	/** @var array<string,Image> */
	private array $imageCache = [];
	private bool $compress = true;
	private ?Encryption $encryption = null;
	private ?PdfA $pdfa = null;
	private ?Signer $signer = null;
	/** @var array{page:int,rect:array{float,float,float,float}}|null where a visible signature goes (points) */
	private ?array $signatureSpot = null;
	/** Written in place of the byte ranges until the file is signed (same length as the real value). */
	private const BYTE_RANGE_PLACEHOLDER = '[0 9999999999 9999999999 9999999999]';
	/** @var array<string,Form\Field> form fields by name */
	private array $fields = [];
	/** @var list<array{name:string,data:string,mime:string,description:string,relationship:string,modified:\DateTimeInterface}> */
	private array $attachments = [];
	private ?string $pageLayout = null;
	private ?string $pageMode = null;
	/** @var array<string,mixed> */
	private array $viewerPreferences = ['DisplayDocTitle' => true];

	public function __construct( string|PageSize $pageSize = 'A4', ?string $orientation = null ) {
		$this->pageSize = PageSize::of( $pageSize, $orientation );
		$m = Unit::Millimeter->toPoints( 20 );
		$this->margins = [$m, $m, $m, $m];
		$this->fonts = new FontManager();
		$this->resources = new Resources();
		$this->metadata = new Metadata();
	}

	public static function create( string|PageSize $pageSize = 'A4', ?string $orientation = null ) : self {
		return new self( $pageSize, $orientation );
	}

	/** Create a document from HTML in one call. */
	public static function fromHtml( string $html, ?HtmlOptions $options = null ) : self {
		return ( new self() )->html( $html, $options );
	}

	// ------------------------------------------------------------------
	// Configuration
	// ------------------------------------------------------------------

	/** Unit used by the fluent API (pt, mm, cm, in, px). Default: mm. */
	public function setUnit( Unit|string $unit ) : self {
		$this->unit = Unit::from_( $unit );
		return $this;
	}

	public function unit() : Unit {
		return $this->unit;
	}

	/** Default size for new pages ("A4", "Letter landscape", PageSize). */
	public function setPageSize( string|PageSize $size, ?string $orientation = null ) : self {
		$this->pageSize = PageSize::of( $size, $orientation );
		return $this;
	}

	public function pageSize() : PageSize {
		return $this->pageSize;
	}

	/** Margins in document units, CSS order (top, right, bottom, left). */
	public function setMargins( float $top, ?float $right = null, ?float $bottom = null, ?float $left = null ) : self {
		$right ??= $top;
		$bottom ??= $top;
		$left ??= $right;
		$this->margins = array_map( $this->unit->toPoints( ... ), [$top, $right, $bottom, $left] );
		return $this;
	}

	/** @return array{float,float,float,float} margins in points */
	public function marginsPt() : array {
		return $this->margins;
	}

	/** @param array{float,float,float,float} $margins in points */
	public function setMarginsPt( array $margins ) : self {
		$this->margins = $margins;
		return $this;
	}

	/**
	 * Protect the document with passwords and permissions.
	 *
	 *     $doc->encrypt( 'open-me' );                                 // password to open
	 *     $doc->encrypt( '', 'admin', ['print', 'copy'] );            // anyone opens; only print and copy
	 *     $doc->encrypt( Encryption::aes128( 'x' )->deny( 'modify' ) ); // full control
	 *
	 * @param string|Encryption $userPassword password to open (empty: none), or a configured Encryption
	 * @param string|null $ownerPassword password for full access (default: random, so permissions hold)
	 * @param list<string>|null $permissions allowed actions (default: all), see Encryption::PERMISSIONS
	 */
	public function encrypt( string|Encryption $userPassword = '', ?string $ownerPassword = null, ?array $permissions = null ) : self {
		if ( $userPassword instanceof Encryption ) {
			$this->encryption = $userPassword;
			return $this;
		}
		$enc = Encryption::aes256( $userPassword );
		if ( null !== $ownerPassword ) {
			$enc->ownerPassword( $ownerPassword );
		}
		if ( null !== $permissions ) {
			$enc->allow( ...$permissions );
		}
		$this->encryption = $enc;
		return $this;
	}

	/**
	 * Produce a PDF/A archival file: "2b", "2u", "3b" or "3u".
	 *
	 * B guarantees the appearance, U also guarantees searchable Unicode
	 * text. Part 3 allows any attached file (see attach()). Every font must
	 * be embedded, so register a TrueType/OpenType font and make it the
	 * default; the built-in fonts are refused. Call it before adding
	 * content, so text is set in embeddable fonts. Rendering throws a
	 * PdfException that lists anything not allowed.
	 */
	public function pdfA( string $level = '2b' ) : self {
		$this->pdfa = PdfA::parse( $level );
		// generic families (serif, monospace …) now resolve to the default font
		$this->fonts->embeddedOnly();
		return $this;
	}

	/** The PDF/A level, e.g. "PDF/A-2b", or null. */
	public function conformance() : ?string {
		return $this->pdfa?->name();
	}

	/**
	 * Attach a file to the document (shown in the viewer's attachments
	 * panel). With PDF/A-3, this is how e-invoices carry their XML.
	 *
	 * @param string $relationship how the file relates to the document:
	 *                             Source, Data, Alternative, Supplement or Unspecified
	 */
	public function attach( string $path, ?string $name = null, ?string $mime = null, string $description = '', string $relationship = 'Unspecified' ) : self {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			throw new PdfException( "Attachment '{$path}' not found" );
		}
		$modified = ( new \DateTimeImmutable() )->setTimestamp( (int) filemtime( $path ) );
		return $this->attachData( (string) file_get_contents( $path ), $name ?? basename( $path ), $mime, $description, $relationship, $modified );
	}

	/** Attach file contents given as a string. See attach(). */
	public function attachData( string $data, string $name, ?string $mime = null, string $description = '', string $relationship = 'Unspecified', ?\DateTimeInterface $modified = null ) : self {
		$rel = ucfirst( strtolower( $relationship ) );
		if ( ! in_array( $rel, PdfA::RELATIONSHIPS, true ) ) {
			throw new PdfException( "Unknown attachment relationship '{$relationship}': use " . implode( ', ', PdfA::RELATIONSHIPS ) );
		}
		$this->attachments[] = [
			'name' => '' === $name ? 'attachment' : $name,
			'data' => $data,
			'mime' => $mime ?? self::mimeType( $name ),
			'description' => $description,
			'relationship' => $rel,
			'modified' => $modified ?? new \DateTimeImmutable(),
		];
		return $this;
	}

	private static function mimeType( string $name ) : string {
		return match ( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
			'xml' => 'text/xml', 'pdf' => 'application/pdf', 'txt' => 'text/plain', 'csv' => 'text/csv',
			'json' => 'application/json', 'html', 'htm' => 'text/html', 'png' => 'image/png',
			'jpg', 'jpeg' => 'image/jpeg', 'zip' => 'application/zip',
			'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			default => 'application/octet-stream',
		};
	}

	/**
	 * Digitally sign the document when it is output.
	 *
	 * Without a page the signature is invisible (it still shows in the
	 * viewer's signature panel). With one, a box at (x, y) of size w × h
	 * in document units shows who signed, when, and why.
	 */
	public function sign( Signer $signer, ?int $page = null, float $x = 0, float $y = 0, float $w = 0, float $h = 0 ) : self {
		if ( ! extension_loaded( 'openssl' ) ) {
			throw new PdfException( 'Digital signatures need the openssl extension' );
		}
		$this->signer = $signer;
		$this->signatureSpot = null;
		if ( null !== $page ) {
			if ( $w <= 0 || $h <= 0 ) {
				throw new PdfException( 'A visible signature needs a positive width and height' );
			}
			$pt = $this->unit->toPoints( ... );
			$this->signatureSpot = ['page' => $page - 1, 'rect' => [$pt( $x ), $pt( $y ), $pt( $w ), $pt( $h )]];
		}
		return $this;
	}

	/** @internal register a form field (see Page::textField() and friends) */
	public function addField( Form\Field $field ) : self {
		if ( isset( $this->fields[$field->name] ) ) {
			throw new PdfException( "A form field named '{$field->name}' already exists" );
		}
		$this->fields[$field->name] = $field;
		return $this;
	}

	/** The form field with this name, to read or change it before output. */
	public function field( string $name ) : ?Form\Field {
		return $this->fields[$name] ?? null;
	}

	/** @return array<string,Form\Field> */
	public function fields() : array {
		return $this->fields;
	}

	public function setCompression( bool $compress ) : self {
		$this->compress = $compress;
		return $this;
	}

	/**
	 * How the viewer opens the document.
	 *
	 * @param 'single'|'continuous'|'two-left'|'two-right'|'two-page-left'|'two-page-right'|null $layout
	 * @param 'none'|'outlines'|'thumbs'|'fullscreen'|null $mode
	 */
	public function setDisplay( ?string $layout = null, ?string $mode = null ) : self {
		$this->pageLayout = match ( $layout ) {
			'single' => 'SinglePage', 'continuous' => 'OneColumn', 'two-left' => 'TwoColumnLeft',
			'two-right' => 'TwoColumnRight', 'two-page-left' => 'TwoPageLeft', 'two-page-right' => 'TwoPageRight',
			default => null,
		};
		$this->pageMode = match ( $mode ) {
			'none' => 'UseNone', 'outlines' => 'UseOutlines', 'thumbs' => 'UseThumbs', 'fullscreen' => 'FullScreen',
			default => null,
		};
		return $this;
	}

	/** @param array<string,bool|string> $prefs e.g. ['HideToolbar' => true, 'FitWindow' => true] */
	public function setViewerPreferences( array $prefs ) : self {
		$this->viewerPreferences = array_merge( $this->viewerPreferences, $prefs );
		return $this;
	}

	// ------------------------------------------------------------------
	// Metadata
	// ------------------------------------------------------------------

	public function metadata() : Metadata {
		return $this->metadata;
	}

	public function setTitle( string $title ) : self {
		$this->metadata->setTitle( $title );
		return $this;
	}

	public function setAuthor( string ...$authors ) : self {
		$this->metadata->setAuthor( ...$authors );
		return $this;
	}

	public function setSubject( string $subject ) : self {
		$this->metadata->setSubject( $subject );
		return $this;
	}

	/** @param string|list<string> $keywords */
	public function setKeywords( string|array $keywords ) : self {
		$this->metadata->setKeywords( $keywords );
		return $this;
	}

	public function setCreator( string $creator ) : self {
		$this->metadata->setCreator( $creator );
		return $this;
	}

	public function setProducer( string $producer ) : self {
		$this->metadata->setProducer( $producer );
		return $this;
	}

	public function setLanguage( string $lang ) : self {
		$this->metadata->setLanguage( $lang );
		return $this;
	}

	public function setCopyright( string $notice, ?string $url = null ) : self {
		$this->metadata->setCopyright( $notice, $url );
		return $this;
	}

	public function setCreationDate( \DateTimeInterface|string $date ) : self {
		$this->metadata->setCreationDate( $date );
		return $this;
	}

	/** Custom metadata property. */
	public function setMeta( string $key, string|int|float|bool $value ) : self {
		$this->metadata->set( $key, $value );
		return $this;
	}

	// ------------------------------------------------------------------
	// Fonts & images
	// ------------------------------------------------------------------

	public function fonts() : FontManager {
		return $this->fonts;
	}

	/**
	 * Register a TrueType/OpenType font file under a family name.
	 *
	 * @param int|string $weight 100-900 or "normal"/"bold"
	 */
	public function registerFont( string $family, string|FontInterface $file, int|string $weight = 400, string $style = 'normal' ) : self {
		$this->fonts->register( $family, $file, $weight, $style );
		return $this;
	}

	/**
	 * Register a whole family at once.
	 *
	 * @param array{regular?:string,bold?:string,italic?:string,bolditalic?:string} $files
	 */
	public function registerFontFamily( string $family, array $files ) : self {
		$map = ['regular' => [400, 'normal'], 'bold' => [700, 'normal'], 'italic' => [400, 'italic'], 'bolditalic' => [700, 'italic']];
		foreach ( $files as $variant => $file ) {
			$v = strtolower( str_replace( ['-', '_', ' '], '', $variant ) );
			if ( ! isset( $map[$v] ) ) {
				throw new PdfException( "Unknown font variant '{$variant}'" );
			}
			$this->fonts->register( $family, $file, ...$map[$v] );
		}
		return $this;
	}

	public function registerFontDirectory( string $dir ) : self {
		$this->fonts->registerDirectory( $dir );
		return $this;
	}

	/** Fonts tried, in order, for characters missing from the selected font. */
	public function setFallbackFonts( string ...$families ) : self {
		$this->fonts->setFallbacks( ...$families );
		return $this;
	}

	public function setDefaultFont( string $family ) : self {
		$this->fonts->setDefaultFamily( $family );
		return $this;
	}

	/** Load (and cache) an image from a path, data URI or raw bytes. */
	public function loadImage( string $source ) : Image|SvgImage {
		$key = strlen( $source ) < 4096 ? $source : hash( 'xxh128', $source );
		if ( isset( $this->imageCache[$key] ) ) {
			return $this->imageCache[$key];
		}
		$isFile = strlen( $source ) < 4096 && ! str_starts_with( $source, 'data:' ) && is_file( $source );
		if ( str_starts_with( $source, 'data:image/svg+xml' ) ) {
			$img = SvgImage::fromString( self::dataUriBytes( $source ) );
		} elseif ( $isFile && SvgImage::isSvg( (string) file_get_contents( $source, false, null, 0, 4096 ) ) ) {
			$img = SvgImage::fromFile( $source );
		} elseif ( ! $isFile && ! str_starts_with( $source, 'data:' ) && SvgImage::isSvg( $source ) ) {
			$img = SvgImage::fromString( $source );
		} else {
			$img = match ( true ) {
				str_starts_with( $source, 'data:' ) => Image::fromDataUri( $source ),
				$isFile => Image::fromFile( $source ),
				default => Image::fromString( $source ),
			};
		}
		return $this->imageCache[$key] = $img;
	}

	private static function dataUriBytes( string $uri ) : string {
		if ( ! preg_match( '#^data:[^,]*?(;base64)?,(.*)$#s', $uri, $m ) ) {
			throw new PdfException( 'Invalid data URI' );
		}
		$data = '' !== $m[1] ? base64_decode( $m[2], true ) : rawurldecode( $m[2] );
		if ( false === $data ) {
			throw new PdfException( 'Invalid data URI' );
		}
		return $data;
	}

	/** @internal */
	public function resources() : Resources {
		return $this->resources;
	}

	// ------------------------------------------------------------------
	// Pages
	// ------------------------------------------------------------------

	public function addPage( string|PageSize|null $size = null, ?string $orientation = null ) : Page {
		$ps = null === $size ? ( $orientation ? PageSize::of( $this->pageSize, $orientation ) : $this->pageSize ) : PageSize::of( $size, $orientation );
		$page = new Page( $this, $ps, $this->margins, count( $this->pages ) );
		$this->pages[] = $page;
		return $page;
	}

	/** @internal add a page with explicit margins in points */
	public function addPageWithMargins( PageSize $size, array $margins ) : Page {
		$page = new Page( $this, $size, $margins, count( $this->pages ) );
		$this->pages[] = $page;
		return $page;
	}

	/** Page by 1-based number. */
	public function page( int $number ) : Page {
		return $this->pages[$number - 1] ?? throw new PdfException( "Page {$number} does not exist" );
	}

	/** @return list<Page> */
	public function pages() : array {
		return $this->pages;
	}

	public function pageCount() : int {
		return count( $this->pages );
	}

	public function lastPage() : ?Page {
		return $this->pages[count( $this->pages ) - 1] ?? null;
	}

	/**
	 * Render HTML (with CSS) as flowing content starting on a new page.
	 */
	public function html( string $html, ?HtmlOptions $options = null ) : self {
		( new HtmlRenderer( $this, $options ?? new HtmlOptions() ) )->render( $html );
		return $this;
	}

	/** Render an HTML file; relative resources resolve against its directory. */
	public function htmlFile( string $path, ?HtmlOptions $options = null ) : self {
		if ( ! is_file( $path ) ) {
			throw new PdfException( "HTML file '{$path}' not found" );
		}
		$options ??= new HtmlOptions();
		$options->basePath ??= dirname( (string) realpath( $path ) );
		return $this->html( (string) file_get_contents( $path ), $options );
	}

	// ------------------------------------------------------------------
	// Decorations
	// ------------------------------------------------------------------

	public function watermark( Watermark $watermark ) : self {
		$this->watermarks[] = $watermark;
		return $this;
	}

	/**
	 * Run a callback on every page at render time, e.g. for headers,
	 * footers and page numbers. Drawing happens on top of the content.
	 *
	 * @param \Closure(Page $page, int $number, int $total): mixed $callback
	 */
	public function onEveryPage( \Closure $callback ) : self {
		$this->pageDecorators[] = $callback;
		return $this;
	}

	public function header( \Closure $callback ) : self {
		return $this->onEveryPage( $callback );
	}

	public function footer( \Closure $callback ) : self {
		return $this->onEveryPage( $callback );
	}

	/**
	 * Add "Page X of Y" style numbering.
	 *
	 * @param string $format placeholders {page} and {pages}
	 * @param string $position bottom-center, bottom-right, bottom-left, top-*
	 */
	public function pageNumbers( string $format = 'Page {page} of {pages}', string $position = 'bottom-center', float $fontSize = 9, string|Color $color = '#666666', ?string $font = null, int $startAt = 1 ) : self {
		return $this->onEveryPage( function ( Page $page, int $n, int $total ) use ( $format, $position, $fontSize, $color, $font, $startAt ) {
			if ( $n < $startAt ) {
				return;
			}
			$label = strtr( $format, ['{page}' => (string) $n, '{pages}' => (string) $total] );
			$m = $page->margins();
			$y = str_starts_with( $position, 'top' ) ? $m['top'] / 2 : $page->height() - $m['bottom'] / 2;
			$unitPt = $this->unit->points();
			$y -= ( $fontSize * 1.25 / 2 ) / $unitPt;
			[$x, $align] = match ( true ) {
				str_ends_with( $position, 'left' ) => [$m['left'], 'left'],
				str_ends_with( $position, 'right' ) => [$page->width() - $m['right'], 'right'],
				default => [$page->width() / 2, 'center'],
			};
			$page->font( $font ?? $this->fonts->defaultFamily(), $fontSize )->textColor( $color )->text( $x, $y, $label, $align );
		} );
	}

	/**
	 * Add an outline entry (bookmark).
	 *
	 * @param int $pageIndex 0-based page index
	 * @param float $top position in points from the top of the page
	 */
	public function addBookmark( string $title, int $pageIndex, float $top = 0, int $level = 0 ) : self {
		$this->bookmarks[] = ['title' => $title, 'page' => $pageIndex, 'top' => $top, 'level' => max( 0, $level )];
		return $this;
	}

	/** Bookmark the given 1-based page (fluent helper). */
	public function bookmark( string $title, ?int $page = null, int $level = 0 ) : self {
		return $this->addBookmark( $title, ( $page ?? $this->pageCount() ) - 1, 0, $level );
	}

	/** @internal Register a named destination (used for #anchor links). */
	public function addDestination( string $name, int $pageIndex, float $top ) : self {
		$this->destinations[$name] ??= [$pageIndex, $top];
		return $this;
	}

	// ------------------------------------------------------------------
	// Output
	// ------------------------------------------------------------------

	/** Build the PDF and return its bytes. */
	public function render() : string {
		if ( ! $this->pages ) {
			$this->addPage();
		}
		$store = new ObjectStore( $this->compress );
		$catalogRef = $store->reserve();
		$pagesRef = $store->reserve();
		$pageRefs = [];
		foreach ( $this->pages as $i => $_ ) {
			$pageRefs[$i] = $store->reserve();
		}
		$total = count( $this->pages );
		$forms = new Form\FormWriter( $store, $this->resources, $this->fonts );
		$sigPage = null;
		$sigWidget = null;
		if ( null !== $this->signer ) {
			$sigPage = max( 0, min( $this->signatureSpot['page'] ?? 0, $total - 1 ) );
			$sigWidget = $store->reserve();
		}
		$widgets = [];
		foreach ( $this->fields as $field ) {
			foreach ( $field->widgets as $k => $w ) {
				$widgets[$w['page']][] = [$field, $k];
			}
		}

		foreach ( $this->pages as $i => $page ) {
			$size = $page->size();
			$under = new Canvas( $this->resources, $size->height );
			$over = new Canvas( $this->resources, $size->height );
			foreach ( $this->watermarks as $wm ) {
				if ( $wm->appliesTo( $i + 1, $total ) ) {
					$wm->apply( $wm->isBehind() ? $under : $over, $size->width, $size->height, $this->fonts );
				}
			}
			foreach ( $this->pageDecorators as $decorator ) {
				$page->drawOn( $over, fn ( Page $p ) => $decorator( $p, $i + 1, $total ) );
			}

			$streams = [];
			$used = [];
			foreach ( [$under, $page->mainCanvas(), $over] as $canvas ) {
				if ( $canvas->isEmpty() ) {
					continue;
				}
				$content = "q\n" . $canvas->content() . "Q\n";
				$this->pdfa?->checkContent( $content, 'page ' . ( $i + 1 ) );
				$streams[] = $store->addStream( $content );
				foreach ( $canvas->usedResources() as $name ) {
					$used[$name] = true;
				}
			}
			$res = ['ProcSet' => [new PdfName( 'PDF' ), new PdfName( 'Text' ), new PdfName( 'ImageB' ), new PdfName( 'ImageC' ), new PdfName( 'ImageI' )]];
			foreach ( array_keys( $used ) as $name ) {
				$res[Resources::category( $name )][$name] = $this->resources->ref( $store, $name );
			}

			$annots = [];
			foreach ( $page->annotations() as $a ) {
				[$x, $y, $w, $h] = $a['rect'];
				$rect = [$x, $size->height - $y - $h, $x + $w, $size->height - $y];
				// F 4: printable, as PDF/A asks
				$annot = ['Type' => 'Annot', 'Subtype' => 'Link', 'Rect' => array_map( 'floatval', $rect ), 'Border' => [0, 0, 0], 'F' => 4];
				if ( isset( $a['uri'] ) ) {
					$annot['A'] = ['S' => 'URI', 'URI' => PdfString::text( $a['uri'] )];
				} elseif ( isset( $a['name'] ) ) {
					if ( ! isset( $this->destinations[$a['name']] ) ) {
						continue;
					}
					[$pi, $top] = $this->destinations[$a['name']];
					$annot['Dest'] = $this->dest( $pageRefs, $pi, $top );
				} elseif ( isset( $a['page'] ) ) {
					if ( ! isset( $pageRefs[$a['page']] ) ) {
						continue;
					}
					$annot['Dest'] = $this->dest( $pageRefs, $a['page'], $a['top'] );
				}
				$annots[] = $store->add( $annot );
			}

			foreach ( $widgets[$i] ?? [] as [$field, $k] ) {
				$annots[] = $forms->widget( $field, $k, $pageRefs[$i], $size->height );
			}
			if ( $i === $sigPage && null !== $sigWidget ) {
				$annots[] = $sigWidget;
			}

			$store->add( [
				'Type' => 'Page',
				'Parent' => $pagesRef,
				'MediaBox' => [0, 0, (float) $size->width, (float) $size->height],
				'Resources' => $res,
				'Contents' => 1 === count( $streams ) ? $streams[0] : $streams,
				'Annots' => $annots ?: null,
			], $pageRefs[$i] );
		}

		$store->add( ['Type' => 'Pages', 'Kids' => array_values( $pageRefs ), 'Count' => $total], $pagesRef );
		$sigRef = null;
		if ( null !== $this->signer && null !== $sigWidget && null !== $sigPage ) {
			$sigRef = $this->writeSignatureField( $store, $forms, $sigWidget, $pageRefs[$sigPage], $this->pages[$sigPage]->size()->height );
		}
		if ( null !== $this->pdfa ) {
			$used = $this->resources->used( $store );
			$this->pdfa->checkFonts( $used['fonts'] );
			$this->pdfa->checkImages( $used['images'] );
			$this->pdfa->checkAttachments( $this->attachments );
			if ( null !== $this->encryption ) {
				$this->pdfa->fail( 'PDF/A files cannot be encrypted; remove encrypt()' );
			}
			$this->pdfa->assertValid();
		}
		$this->resources->writeAll( $store );

		$catalog = ['Type' => 'Catalog', 'Pages' => $pagesRef];
		$xmp = $this->metadata->xmp( null !== $this->pdfa ? [$this->pdfa->part, $this->pdfa->level] : null );
		$catalog['Metadata'] = $metadataRef = $store->addStream( $xmp, ['Type' => 'Metadata', 'Subtype' => 'XML'], compress: false );
		if ( null !== $this->metadata->language() ) {
			$catalog['Lang'] = PdfString::text( $this->metadata->language() );
		}
		$catalog['ViewerPreferences'] = $this->viewerPreferences;
		if ( $this->pageLayout ) {
			$catalog['PageLayout'] = $this->pageLayout;
		}
		if ( $this->bookmarks ) {
			$catalog['Outlines'] = $this->writeOutlines( $store, $pageRefs );
			$catalog['PageMode'] = $this->pageMode ?? 'UseOutlines';
		} elseif ( $this->pageMode ) {
			$catalog['PageMode'] = $this->pageMode;
		}
		if ( null !== $this->pdfa ) {
			$catalog['OutputIntents'] = $this->pdfa->outputIntents( $store );
		}
		$catalog['AcroForm'] = $forms->acroForm();
		if ( null !== $sigRef && null !== $this->signer?->certification() ) {
			$catalog['Perms'] = ['DocMDP' => $sigRef];
		}
		if ( $this->attachments ) {
			[$catalog['Names']['EmbeddedFiles'], $catalog['AF']] = $this->writeAttachments( $store );
		}
		if ( $this->destinations ) {
			$names = [];
			$dests = $this->destinations;
			ksort( $dests, SORT_STRING );
			foreach ( $dests as $name => [$pi, $top] ) {
				if ( isset( $pageRefs[$pi] ) ) {
					$names[] = PdfString::text( (string) $name );
					$names[] = $this->dest( $pageRefs, $pi, $top );
				}
			}
			$catalog['Names']['Dests'] = $store->add( ['Names' => $names] );
		}
		if ( 6 === $this->encryption?->revision() ) {
			// AES-256 is PDF 2.0; in a 1.7 file it is Adobe extension level 8
			$catalog['Extensions'] = ['ADBE' => ['BaseVersion' => new PdfName( '1.7' ), 'ExtensionLevel' => 8]];
		}
		$store->add( $catalog, $catalogRef );
		$info = $store->add( $this->metadata->infoDictionary() );

		$idBytes = md5( $this->metadata->documentId(), true );
		$id = PdfString::binary( $idBytes );
		$trailer = ['ID' => [$id, $id]];
		if ( null !== $this->encryption ) {
			$encryptRef = $store->add( $this->encryption->dictionary( $idBytes ) );
			$plain = [$encryptRef->id];
			if ( ! $this->encryption->metadataEncrypted() ) {
				$plain[] = $metadataRef->id;
			}
			// the signature value is never encrypted
			$store->encryptWith( $this->encryption, $plain, null !== $sigRef ? [$sigRef->id] : [] );
			$trailer['Encrypt'] = $encryptRef;
		}
		$pdf = $store->output( $catalogRef, $info, $trailer );
		return null !== $sigRef && null !== $this->signer ? $this->applySignature( $pdf, $this->signer ) : $pdf;
	}

	/**
	 * Write the signature value (with room for the signature), and the
	 * signature field and its widget.
	 */
	private function writeSignatureField( ObjectStore $store, Form\FormWriter $forms, PdfReference $widget, PdfReference $page, float $pageHeight ) : PdfReference {
		$signer = $this->signer;
		$details = $signer->details();
		$value = [
			'Type' => 'Sig',
			'Filter' => 'Adobe.PPKLite',
			'SubFilter' => $signer->subFilter(),
			'ByteRange' => new PdfRaw( self::BYTE_RANGE_PLACEHOLDER ),
			'Contents' => new PdfRaw( '<' . str_repeat( '0', 2 * $signer->estimatedSize() ) . '>' ),
			'M' => PdfString::text( Metadata::pdfDate( $signer->time() ) ),
			'Name' => PdfString::text( (string) $details['name'] ),
			'Reason' => null !== $details['reason'] ? PdfString::text( $details['reason'] ) : null,
			'Location' => null !== $details['location'] ? PdfString::text( $details['location'] ) : null,
			'ContactInfo' => null !== $details['contactInfo'] ? PdfString::text( $details['contactInfo'] ) : null,
		];
		if ( null !== $signer->certification() ) {
			$value['Reference'] = [[
				'Type' => 'SigRef',
				'TransformMethod' => 'DocMDP',
				'TransformParams' => ['Type' => 'TransformParams', 'P' => $signer->certification(), 'V' => new PdfName( '1.2' )],
			]];
		}
		$sigRef = $store->add( $value );

		$name = 'Signature1';
		for ( $n = 2; isset( $this->fields[$name] ); $n++ ) {
			$name = "Signature{$n}";
		}
		[$x, $y, $w, $h] = $this->signatureSpot['rect'] ?? [0.0, 0.0, 0.0, 0.0];
		$store->add( [
			'FT' => 'Sig',
			'T' => PdfString::text( $name ),
			'V' => $sigRef,
			'Type' => 'Annot',
			'Subtype' => 'Widget',
			'Rect' => null === $this->signatureSpot ? [0, 0, 0, 0] : [$x, $pageHeight - $y - $h, $x + $w, $pageHeight - $y],
			'F' => 4 | 128, // printable, locked
			'P' => $page,
			'AP' => ['N' => $this->signatureAppearance( $store, $signer, $w, $h )],
		], $widget );
		$forms->addField( $name, $widget );
		$forms->markSigned();
		return $sigRef;
	}

	/** The visible signature: who signed, when and why. */
	private function signatureAppearance( ObjectStore $store, Signer $signer, float $w, float $h ) : PdfReference {
		$canvas = new Canvas( $this->resources, $h );
		if ( $w > 0 && $h > 0 ) {
			$details = $signer->details();
			$lines = ['Digitally signed by ' . $details['name'], 'Date: ' . self::displayTime( $signer->time() )];
			foreach ( ['reason' => 'Reason', 'location' => 'Location'] as $k => $label ) {
				if ( null !== $details[$k] ) {
					$lines[] = "{$label}: {$details[$k]}";
				}
			}
			$face = $this->fonts->resolve( $this->fonts->defaultFamily() );
			$pad = min( 4.0, $h / 8 );
			$size = min( 10.0, ( $h - 2 * $pad ) / ( count( $lines ) * 1.25 ) );
			foreach ( $lines as $line ) {
				$lw = $face->width( $line, $size );
				if ( $lw > $w - 2 * $pad ) {
					$size *= ( $w - 2 * $pad ) / $lw;
				}
			}
			$canvas->strokeColor( Color::gray( 0.45 ) )->lineWidth( 0.75 )->rect( 0.375, 0.375, $w - 0.75, $h - 0.75 )->stroke();
			$y = $pad + $face->font->ascent() * $size / 1000;
			foreach ( $lines as $line ) {
				$canvas->text( $pad, $y, $line, $face, $size, Color::black() );
				$y += $size * 1.25;
			}
		}
		$res = [];
		foreach ( $canvas->usedResources() as $name ) {
			$res[Resources::category( $name )][$name] = $this->resources->ref( $store, $name );
		}
		return $store->addStream( $canvas->content(), [
			'Type' => 'XObject',
			'Subtype' => 'Form',
			'BBox' => [0, 0, $w, $h],
			'Resources' => $res ?: ['ProcSet' => [new PdfName( 'PDF' )]],
		] );
	}

	private static function displayTime( \DateTimeInterface $t ) : string {
		return $t->format( 'Y-m-d H:i:s' ) . ( '+00:00' === $t->format( 'P' ) ? ' UTC' : ' ' . $t->format( 'P' ) );
	}

	/** Fill in the byte ranges, sign everything around the signature value, and insert it. */
	private function applySignature( string $pdf, Signer $signer ) : string {
		$at = strpos( $pdf, '/ByteRange ' . self::BYTE_RANGE_PLACEHOLDER );
		if ( false === $at ) {
			throw new PdfException( 'Internal error: the signature placeholder is missing' );
		}
		$at += strlen( '/ByteRange ' );
		$contents = strpos( $pdf, '/Contents <', $at );
		if ( false === $contents ) {
			throw new PdfException( 'Internal error: the signature placeholder is missing' );
		}
		$start = $contents + strlen( '/Contents ' );
		$end = (int) strpos( $pdf, '>', $start ) + 1;
		$ranges = sprintf( '[0 %d %d %d]', $start, $end, strlen( $pdf ) - $end );
		$pdf = substr_replace( $pdf, str_pad( $ranges, strlen( self::BYTE_RANGE_PLACEHOLDER ) ), $at, strlen( self::BYTE_RANGE_PLACEHOLDER ) );

		$hex = strtoupper( bin2hex( $signer->sign( substr( $pdf, 0, $start ) . substr( $pdf, $end ) ) ) );
		$room = $end - $start - 2;
		if ( strlen( $hex ) > $room ) {
			throw new PdfException( 'The signature is larger than the space reserved for it' );
		}
		return substr_replace( $pdf, str_pad( $hex, $room, '0' ), $start + 1, $room );
	}

	/**
	 * Embedded files: a name tree for the viewer and the associated-files
	 * array (AF) that PDF/A-3 asks for.
	 *
	 * @return array{PdfReference,list<PdfReference>}
	 */
	private function writeAttachments( ObjectStore $store ) : array {
		$byName = [];
		$af = [];
		foreach ( $this->attachments as $k => $a ) {
			$file = $store->addStream( $a['data'], [
				'Type' => 'EmbeddedFile',
				'Subtype' => new PdfName( $a['mime'] ),
				'Params' => ['Size' => strlen( $a['data'] ), 'ModDate' => PdfString::text( Metadata::pdfDate( $a['modified'] ) ), 'CheckSum' => PdfString::binary( md5( $a['data'], true ) )],
			] );
			$spec = $store->add( [
				'Type' => 'Filespec',
				'F' => PdfString::text( self::asciiName( $a['name'] ) ),
				'UF' => PdfString::text( $a['name'] ),
				'Desc' => '' !== $a['description'] ? PdfString::text( $a['description'] ) : null,
				'AFRelationship' => $a['relationship'],
				'EF' => ['F' => $file, 'UF' => $file],
			] );
			$af[] = $spec;
			// name tree keys must be unique and sorted
			$key = $a['name'];
			while ( isset( $byName[$key] ) ) {
				$key = $a['name'] . ' (' . ( $k + 1 ) . ')';
			}
			$byName[$key] = $spec;
		}
		ksort( $byName, SORT_STRING );
		$names = [];
		foreach ( $byName as $key => $spec ) {
			$names[] = PdfString::text( (string) $key );
			$names[] = $spec;
		}
		return [$store->add( ['Names' => $names] ), $af];
	}

	/** File names in /F should be plain ASCII; /UF has the full name. */
	private static function asciiName( string $name ) : string {
		$ascii = preg_replace( '/[^\x20-\x7E]/', '_', $name ) ?? 'attachment';
		return '' === trim( $ascii, '_ ' ) ? 'attachment' : $ascii;
	}

	/** @param array<int,PdfReference> $pageRefs */
	private function dest( array $pageRefs, int $pageIndex, float $top ) : array {
		$h = $this->pages[$pageIndex]->size()->height;
		return [$pageRefs[$pageIndex], new PdfName( 'XYZ' ), 0, (float) max( 0, $h - $top ), 0];
	}

	/** @param array<int,PdfReference> $pageRefs */
	private function writeOutlines( ObjectStore $store, array $pageRefs ) : PdfReference {
		$root = $store->reserve();
		// Build a tree from the flat (title, level) list.
		$nodes = [];
		$stack = [-1];
		$children = [-1 => []];
		foreach ( $this->bookmarks as $i => $b ) {
			if ( ! isset( $pageRefs[$b['page']] ) ) {
				continue;
			}
			$nodes[$i] = $b + ['ref' => $store->reserve()];
			$children[$i] = [];
			while ( count( $stack ) > 1 && $nodes[$stack[count( $stack ) - 1]]['level'] >= $b['level'] ) {
				array_pop( $stack );
			}
			$parent = $stack[count( $stack ) - 1];
			$nodes[$i]['parent'] = $parent;
			$children[$parent][] = $i;
			$stack[] = $i;
		}
		$countAll = function ( int $id ) use ( &$countAll, $children ) : int {
			$n = 0;
			foreach ( $children[$id] as $c ) {
				$n += 1 + $countAll( $c );
			}
			return $n;
		};
		foreach ( $nodes as $i => $n ) {
			$siblings = $children[$n['parent']];
			$pos = array_search( $i, $siblings, true );
			$kids = $children[$i];
			$store->add( [
				'Title' => PdfString::text( $n['title'] ),
				'Parent' => -1 === $n['parent'] ? $root : $nodes[$n['parent']]['ref'],
				'Prev' => $pos > 0 ? $nodes[$siblings[$pos - 1]]['ref'] : null,
				'Next' => isset( $siblings[$pos + 1] ) ? $nodes[$siblings[$pos + 1]]['ref'] : null,
				'First' => $kids ? $nodes[$kids[0]]['ref'] : null,
				'Last' => $kids ? $nodes[$kids[count( $kids ) - 1]]['ref'] : null,
				'Count' => $kids ? $countAll( $i ) : null,
				'Dest' => $this->dest( $pageRefs, $n['page'], $n['top'] ),
			], $n['ref'] );
		}
		$top = $children[-1];
		return $store->add( [
			'Type' => 'Outlines',
			'First' => $top ? $nodes[$top[0]]['ref'] : null,
			'Last' => $top ? $nodes[$top[count( $top ) - 1]]['ref'] : null,
			'Count' => $countAll( -1 ),
		], $root );
	}

	/** Write the PDF to a file. */
	public function save( string $path ) : self {
		if ( false === file_put_contents( $path, $this->render() ) ) {
			throw new PdfException( "Could not write '{$path}'" );
		}
		return $this;
	}

	/** Return the PDF as a string. */
	public function output() : string {
		return $this->render();
	}

	public function toBase64() : string {
		return base64_encode( $this->render() );
	}

	/**
	 * Send the PDF to the browser.
	 *
	 * @param bool $inline true to display in the browser, false to force download
	 */
	public function stream( string $filename = 'document.pdf', bool $inline = true ) : void {
		$pdf = $this->render();
		if ( ! headers_sent() ) {
			$safe = str_replace( ['"', "\r", "\n"], '', $filename );
			header( 'Content-Type: application/pdf' );
			header( 'Content-Length: ' . strlen( $pdf ) );
			header( sprintf( 'Content-Disposition: %s; filename="%s"; filename*=UTF-8\'\'%s', $inline ? 'inline' : 'attachment', $safe, rawurlencode( $filename ) ) );
			header( 'Cache-Control: private, max-age=0, must-revalidate' );
		}
		echo $pdf;
	}
}
