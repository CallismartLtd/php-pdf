# Callismart PHP-PDF

A PDF engine for PHP 8.1+, written from scratch with no runtime dependencies
beyond common PHP extensions. It has two ways in:

- **A fluent, object-oriented drawing API** for when you want exact control
  over every page.
- **An HTML + CSS renderer** with a real cascade, custom properties, flexbox,
  grid, tables that paginate, `@page` rules with margin boxes, and
  `@font-face`.
- **SVG as vectors**, on a page, in `<img>`, as a CSS background or inline
  `<svg>`, so logos and charts stay sharp at any zoom.
- **Barcodes and QR codes** built in (QR, Code 128, Code 39, EAN-13, EAN-8,
  UPC-A), from PHP or with a `<barcode>` tag in HTML.
- **Documents for business workflows:** fillable form fields, digital
  signatures (PAdES, with timestamps), PDF/A-2/3 archiving with attached
  files (e-invoices), and password protection.
- **Right-to-left text and Arabic shaping**, with the full Unicode
  bidirectional algorithm.

Both write the same PDF, so you can mix them: draw a letterhead with the
fluent API and flow an HTML body underneath it.

```php
use Callismart\PhpPdf\Document;

Document::fromHtml( '<h1>Hello</h1><p>From <b>HTML</b>.</p>' )->save( 'hello.pdf' );

Document::create( 'A4' )
	->addPage()
	->font( 'helvetica', 24, 'bold' )->text( 20, 20, 'Hello' )
	->fillColor( '#3b82f6' )->rect( 20, 30, 60, 10, 'F', 2 )
	->end()
	->save( 'fluent.pdf' );
```

---

## Contents

1. [Installation](#installation)
2. [Concepts](#concepts)
3. [The fluent API](#the-fluent-api)
4. [HTML and CSS](#html-and-css)
5. [Fonts](#fonts)
6. [Right-to-left text and Arabic](#right-to-left-text-and-arabic)
7. [Images](#images)
8. [Barcodes and QR codes](#barcodes-and-qr-codes)
9. [Watermarks](#watermarks)
10. [Headers, footers and page numbers](#headers-footers-and-page-numbers)
11. [Metadata](#metadata)
12. [Bookmarks and links](#bookmarks-and-links)
13. [Passwords and permissions](#passwords-and-permissions)
14. [Form fields](#form-fields)
15. [Digital signatures](#digital-signatures)
16. [PDF/A and attachments](#pdfa-and-attachments)
17. [Output](#output)
18. [Security](#security)
19. [CSS support reference](#css-support-reference)
20. [Limitations](#limitations)
21. [Development](#development)

---

## Installation

```bash
composer require callismart/php-pdf
```

| Requirement | Why |
|---|---|
| PHP ≥ 8.1 | enums, readonly properties, first-class callables |
| `ext-mbstring` | Unicode text |
| `ext-zlib` | stream compression, PNG decoding |
| `ext-dom` | HTML parsing |
| `ext-gd` *(optional)* | GIF, BMP, WebP and interlaced PNG images |
| `ext-openssl` *(optional)* | password protection (`encrypt()`) |
| `ext-brotli` *(optional)* | faster WOFF2 fonts (a pure-PHP decoder is built in) |
| `ext-curl` or `allow_url_fopen` *(optional)* | remote resources, only when you enable them |

Runnable examples are in [`examples/`](examples). Each one writes its PDF
to `examples/output/`:

```bash
php examples/01-fluent-api.php          # shapes, text, gradients, links
php examples/02-html-invoice.php        # multi-page HTML invoice
php examples/03-custom-fonts.php        # TrueType fonts, Unicode, fallback
php examples/04-watermarks-metadata.php # watermarks and rich metadata
php examples/05-svg.php                 # SVG on pages, in <img>, backgrounds, inline
php examples/06-barcodes.php            # QR codes, Code 128/39, EAN/UPC
php examples/07-encryption.php          # passwords and permissions
```

---

## Concepts

**Document → Page.** A `Document` owns pages, fonts, images, metadata and
decorations such as watermarks. `addPage()` returns a `Page`, and `end()`
returns you to the document so chains can continue.

**Units.** Fluent coordinates use the document unit, which is millimetres by
default. Change it with `setUnit('pt' | 'mm' | 'cm' | 'in' | 'px')` or
`Unit::Inch`. Font sizes are always points.

**Coordinates.** The origin is the **top-left** corner of the page and *y*
grows downwards, as in HTML and most design tools. Text `y` is the top of the
line box, not the baseline.

**Lazy rendering.** Nothing is serialised until `output()`, `save()`,
`stream()` or `toBase64()`. Callbacks such as page numbers therefore know the
final page count. Rendering is repeatable: calling `output()` twice gives
the same document.

---

## The fluent API

### Documents and pages

```php
$doc = Document::create( 'A4' );  // or 'Letter', 'A5 landscape', PageSize::custom(100, 150)
$doc = Document::create( 'Letter', 'landscape' );

$doc->setUnit( 'mm' )
	->setMargins( 20 )                         // CSS-style: 1–4 values (top, right, bottom, left)
	->setCompression( true )                   // on by default
	// layout: single|continuous|two-left|two-right|two-page-left|two-page-right
	// mode:   none|outlines|thumbs|fullscreen
	->setDisplay( 'continuous', 'outlines' );

$page = $doc->addPage();             // uses the document size
$doc->addPage( 'A5', 'landscape' );  // per-page size
$doc->page( 1 );                     // 1-based access
$doc->pageCount();
```

Named sizes are `A0`–`A7`, `B4`–`B6`, `C4`–`C6`, `DL`, `Letter`, `Legal`,
`Tabloid`, `Ledger`, `Executive` and `Statement`.

### Text

```php
$page
	->font( 'helvetica', 12 )             // family, size in pt, optional style
	->font( 'times', 14, 'bold italic' )  // style: bold, italic, or a weight like "600"
	->fontSize( 10 )->bold()->italic( false )
	->textColor( '#1f2937' )              // any CSS colour, [r,g,b], or a Color
	->letterSpacing( 0.5 )                // pt
	->lineHeight( 1.4 )                   // multiple of the font size

	->text( 20, 20, 'Single line' )                // align: left|center|right
	->text( 105, 30, 'Centred on x', 'center' )
	->textBox( 20, 40, 80, $longText, 'justify' )  // wraps to 80 units; left|center|right|justify
	->paragraph( 'Flows from the cursor and moves it down', 'left', spaceAfter: 4 );

$page->textWidth( 'How wide?' );           // in document units
$page->cursor(); $page->setCursor( 100 );  // where paragraph() writes next
```

`textBox()` accepts `null` as `y` to start at the cursor. Both `textBox()`
and `paragraph()` advance the cursor past what they wrote. `paragraph()`
also breaks pages: text that does not fit above the bottom margin goes on
to the next page (added when needed, with the same text settings), and it
returns the page it ended on:

```php
foreach ( $paragraphs as $text ) {
	$page = $page->paragraph( $text, 'justify', spaceAfter: 3 );
}
```

### Shapes and colour

```php
$page
	->fillColor( '#fde68a' )->strokeColor( 'rgb(180 83 9)' )
	->lineWidth( 0.5 )->dash( [2, 1] )  // dash() with no arguments resets
	->line( 10, 10, 100, 10 )
	->rect( 10, 20, 50, 30, 'FS', 3 )   // style: S stroke, F fill, FS both; radius or [tl,tr,br,bl]
	->circle( 80, 35, 10, 'F' )
	->ellipse( 120, 35, 20, 10 )
	->polygon( [[150, 50], [170, 20], [190, 50]], 'FS' );
```

Colours accept everything CSS does (hex, `rgb()`, `hsl()`, `hwb()` and named
colours) plus print colours `cmyk(0, 0.5, 1, 0)` and `gray(0.4)`. CMYK is
written as real DeviceCMYK, not converted to RGB.

### Gradients, opacity and transforms

```php
use Callismart\PhpPdf\Graphics\Gradient;

$page->gradient( 10, 10, 100, 30, ['#1e3a8a', '#3b82f6'], 90 );  // linear, angle in degrees
$page->gradient( 10, 50, 100, 30, [[0, 'red'], [0.3, 'gold'], [1, 'blue']] );
$page->gradient( 10, 90, 60, 60, Gradient::radial( ['white', 'navy'] ), radius: 30 );

$page->withOpacity( 0.4, fn ( Page $p ) => $p->fillColor( 'blue' )->circle( 50, 50, 20, 'F' ) );
$page->rotated( -30, 100, 100, fn ( Page $p ) => $p->text( 100, 100, 'Tilted', 'center' ) );
```

Opacity nests: a 50% group inside a 50% group renders at 25%.

### Images on a page

```php
$page->image( 'photo.jpg', 10, 10, 80 );                 // height from aspect ratio
$page->image( 'logo.png', 10, 10, null, 15 );            // width from aspect ratio
$page->image( 'chart.png', 10, 10, 80, 40, fit: true );  // contain within box, centred
$page->image( 'data:image/png;base64,...', 10, 10, 20 );
$page->image( 'chart.svg', 10, 60, 120 );                // SVG, drawn as vectors
```

### HTML inside a fluent page

```php
$page->html( '<p style="color:red">Rich <b>text</b> here</p>', x: 20, y: 60, width: 120 );
```

The fragment is laid out into that box and the page cursor moves below it.
Use `$doc->html()` to paginate a whole document instead.

### Low-level canvas

`$page->canvas()` exposes the `Graphics\Canvas` in points, with raw path
operators (`moveTo`, `lineTo`, `curveTo`, `closePath`, `fill`, `stroke`,
`clip`), `save`/`restore` and transforms. Use it for custom graphics such as
charts.

---

## HTML and CSS

```php
use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Html\HtmlOptions;

// One call
Document::fromHtml( $html )->save( 'out.pdf' );

// With options and an existing document
$doc = Document::create( 'A4' )->setTitle( 'Report' );
$doc->html( $html, HtmlOptions::create()
	->basePath( __DIR__ . '/templates' )  // resolve relative src/href here
	->css( 'body { font-size: 11pt }' )   // extra CSS applied after the document's own
	->media( 'print' )                    // @media evaluation (default: print)
	->pageSize( 'A4 landscape' )          // overrides @page size
	->margins( '2cm 1.5cm' )              // overrides @page margin
	->headingBookmarks( true )            // h1–h6 become PDF bookmarks (default on)
	->importMetadata( true ) );           // <title>, <meta>, <html lang> → PDF metadata (default on)

$doc->htmlFile( 'templates/invoice.html' );  // basePath defaults to the file's directory
```

HTML can be called more than once. Each call starts on a new page.

### Pagination

Content is laid out as one continuous flow and then split into pages.
- Lines, table rows, images and other unbreakable boxes are never cut in half.
  They move to the next page.
- A table row taller than a whole page is split, with its cells continuing
  on the next page.
- Table `<thead>` rows repeat at the top of every page the table spans, and
  `<tfoot>` rows at the bottom.
- `break-before`, `break-after` and the legacy `page-break-*` properties force
  page breaks. `left`, `right`, `recto` and `verso` start the content on that
  side, inserting a blank page when needed. Page 1 is a right-hand page.
- `orphans` and `widows` (default 2) control how many lines of a paragraph
  may be left alone at the bottom or top of a page.
- `break-inside: avoid` keeps a block together when it fits on a page.
- Headings are kept with the content that follows them.
- `position: fixed` elements repeat on every page, which suits letterheads
  and backgrounds.

### `@page` and margin boxes

```css
@page {
  size: A4 portrait;              /* or Letter, 210mm 297mm, landscape */
  margin: 25mm 20mm;
  @top-left     { content: "ACME Corp"; font: 9pt Helvetica; color: #666 }
  @top-right    { content: element(doc-title) }               /* running element */
  @bottom-center{ content: "Page " counter(page) " of " counter(pages) }
}
h1.title { position: running(doc-title) }
```

All 16 margin boxes are supported (`@top-left-corner` … `@bottom-right-corner`,
`@left-top` … `@right-bottom`). Running elements (`position: running(name)`
plus `element(name)`) let a margin box show styled HTML that is defined in the
document, including images.

Page selectors give some pages their own size, margins, background and
margin boxes:

```css
@page :first { margin-top: 60mm; @top-left { content: none } }   /* a cover page */
@page :left  { margin-left: 25mm; margin-right: 15mm }           /* mirrored for binding */
@page :right { margin-left: 15mm; margin-right: 25mm }
@page :blank { @top-center { content: "This page is intentionally left blank" } }
h1 { break-before: right }                                       /* chapters start on the right */
```

`:first` is the first page of each `html()` call. `:blank` applies to pages
left empty by a `left`/`right` break. Precedence follows the spec:
`:first`/`:blank` override `:left`/`:right`, which override a plain `@page`.
The content keeps one width on every page: the narrowest of the page
variants.

### Counters

Number headings, figures and nested lists with CSS counters:

```css
body      { counter-reset: chapter }
h1        { counter-increment: chapter; counter-reset: section }
h1::before{ content: "Chapter " counter(chapter, upper-roman) ". " }
h2        { counter-increment: section }
h2::before{ content: counter(chapter) "." counter(section) " " }
ol        { counter-reset: item; list-style: none }
li        { counter-increment: item }
li::before{ content: counters(item, ".") " " }                   /* 1, 1.1, 1.2, 2 … */
```

`counter-reset`, `counter-set` and `counter-increment` are supported. Values
can be formatted with any `list-style-type`. In margin boxes only
`counter(page)` and `counter(pages)` are available.

### Metadata from HTML

With `importMetadata` on (the default), these map to PDF metadata:

| HTML | PDF |
|---|---|
| `<title>` | Title |
| `<meta name="author">` (comma-separated) | Author(s) |
| `<meta name="description">` | Subject |
| `<meta name="keywords">` | Keywords |
| `<meta name="generator">` | Creator |
| `<meta name="copyright">` | Copyright |
| `<html lang>` | Lang |

Values you set on the `Document` before calling `html()` take precedence.

---

## Fonts

### Built-in fonts

The 14 standard PDF fonts are always available and need no embedding:
`helvetica`, `times`, `courier`, `symbol` and `zapfdingbats`, each with
bold/italic variants where they exist. Common CSS family names map onto them:

| You write | You get |
|---|---|
| `Arial`, `sans-serif`, `system-ui`, `Roboto`, `Inter`, `Open Sans`, `Verdana`… | Helvetica |
| `serif`, `Times New Roman`, `Georgia`, `Garamond`… | Times |
| `monospace`, `Courier New`, `Consolas`, `Menlo`… | Courier |

Built-in fonts only cover Windows-1252 characters (Western European). For
anything else, such as Cyrillic, Greek, CJK, arrows or emoji symbols,
register a TrueType/OpenType font.

### Custom fonts

```php
$doc->registerFont( 'Inter', 'fonts/Inter-Regular.ttf' );
$doc->registerFont( 'Inter', 'fonts/Inter-Bold.ttf', 700 );
$doc->registerFont( 'Inter', 'fonts/Inter-Italic.ttf', 400, 'italic' );

$doc->registerFontFamily( 'Lora', [
	'regular'    => 'fonts/Lora-Regular.ttf',
	'bold'       => 'fonts/Lora-Bold.ttf',
	'italic'     => 'fonts/Lora-Italic.ttf',
	'bolditalic' => 'fonts/Lora-BoldItalic.ttf',
] );

$doc->registerFont( 'Inter', 'fonts/Inter-Medium.woff2', 500 );  // web fonts work too
$doc->registerFontDirectory( 'fonts/' );   // reads family/weight/style from each file
$doc->setDefaultFont( 'Inter' );           // used when nothing else is specified
$doc->fonts()->alias( 'Brand', 'Inter' );  // extra names for a family
```

In HTML you can use `@font-face`:

```css
@font-face { font-family: "Brand"; src: url("fonts/Brand.woff2") format("woff2"), url("fonts/Brand.ttf"); font-weight: 400 }
@font-face { font-family: "Brand"; src: url("fonts/Brand-Bold.ttf"); font-weight: 700 }
body { font-family: Brand, sans-serif }
```

Sources the engine can't read (EOT and SVG fonts) are skipped, and the next
`src` entry is tried.

**WOFF and WOFF2** web fonts work everywhere a `.ttf` does: in
`registerFont()`, `registerFontDirectory()` and `@font-face`. So you can
point the PDF at the same font files your website serves. They are unpacked
in memory, with a pure-PHP Brotli decoder for WOFF2 (or the `brotli`
extension when it is installed, which is faster), then subset like any other
TrueType font. Unpacking a WOFF2 takes about 0.1–0.3 s for a typical
100–700 KB font, once per document.

**How fonts are embedded:**
- `.ttf` fonts and TrueType-outline `.otf` fonts are **subset**, so only the
  glyphs you use are embedded. A 700 KB font typically adds a few kilobytes.
- Text stays selectable and searchable, because a ToUnicode map is written
  for every font.
- CFF-outline `.otf` fonts are embedded whole.
- `.ttc` collections are supported.
- `.woff` and `.woff2` files are unpacked to TrueType/OpenType first
  (WOFF2 font collections are not supported).
- Fonts whose licence forbids embedding (`fsType` restricted) are rejected
  with a `PdfException`, so you never ship a licence violation by accident.

**Font selection** follows CSS: the nearest available weight is chosen, and
italic falls back to oblique and then normal. If a family has no bold or
italic file, bold and italic are synthesised (stroke-emboldening and skew).

**Fallback fonts** handle characters the chosen font lacks:

```php
$doc->registerFont( 'Noto', 'NotoSans-Regular.ttf' )
	->registerFont( 'NotoCJK', 'NotoSansCJK-Regular.ttc' )
	->setFallbackFonts( 'Noto', 'NotoCJK' );
```

Text is split per character into runs of the first font that has each glyph.
This applies to both the fluent API and HTML. In HTML, the other families of
a `font-family` list are tried first, as in browsers: with
`font-family: "Noto Naskh Arabic", "Noto Sans"`, Latin words in Arabic text
come from Noto Sans. Kerning from the font's `kern` table is applied
automatically.

---

## Right-to-left text and Arabic

Arabic-script text (Arabic, Persian, Urdu …) and Hebrew are laid out right
to left and shaped with the font's OpenType tables, in pure PHP. Other
joining scripts (Syriac, N'Ko) use the same rules but have not been checked
as thoroughly.

- **Bidirectional text** follows the Unicode Bidirectional Algorithm
  (UAX #9, Unicode 16) in full: embeddings, overrides, isolates, bracket
  pairs and mirrored characters such as `(`. It passes all of the Unicode
  conformance tests (about 860,000 cases). Mixed text such as
  `"the word سلام means peace"` or `"سعر 250 دولار"` comes out in the right
  order.
- **Shaping** applies the font's GSUB and GPOS features as HarfBuzz does:
  joining forms (initial, medial, final, isolated), required ligatures such
  as lam-alef, mark positioning for harakat, cursive attachment and kerning.
  The engine was checked glyph for glyph against HarfBuzz with Noto Naskh,
  Noto Sans and Noto Kufi Arabic, Amiri, Scheherazade, Noto Sans Hebrew and
  DejaVu Sans. Fonts without OpenType Arabic features fall back to the
  Unicode presentation forms.
- **Text stays searchable:** copying from the PDF gives the text in logical
  order.

Use a font that has the script, such as
[Noto Naskh Arabic](https://fonts.google.com/noto/specimen/Noto+Naskh+Arabic),
Amiri or Noto Sans Hebrew. The built-in fonts have no Arabic or Hebrew.

**Fluent API:** direction comes from the text (the first strong character),
or set it with `direction()`. `'start'` and `'end'` alignment follow it.

```php
$doc->registerFont( 'Naskh', 'NotoNaskhArabic-Regular.ttf' )
	->registerFont( 'Sans', 'NotoSans-Regular.ttf' )
	->setFallbackFonts( 'Sans' );                     // for Latin words in Arabic text

$doc->addPage()
	->font( 'Naskh', 14 )
	->direction( 'rtl' )                              // 'ltr', 'rtl' or 'auto' (the default)
	->text( 190, 20, 'مرحبا بالعالم', 'start' )         // in RTL, x is the right edge
	->textBox( 20, 30, 170, $arabicParagraph, 'justify' );
```

**HTML:** use `dir` and `direction` as in a browser. `dir="rtl"` on `<html>`
makes the whole document right to left: text aligns right, list markers move
to the right, and logical properties follow the direction.

```html
<html dir="rtl">
<body style="font-family: 'Noto Naskh Arabic', 'Noto Sans'">
	<p style="border-inline-start: 3px solid teal; padding-inline-start: 8px">نص عربي</p>
	<p dir="ltr">An English paragraph with <bdi>عربي</bdi> inside.</p>
</body>
</html>
```

Supported: the `dir` attribute (`ltr`, `rtl`, `auto`), `<bdi>`, `<bdo>`,
`direction`, `unicode-bidi` (`normal`, `embed`, `isolate`, `bidi-override`,
`isolate-override`, `plaintext`), `text-align: start | end`, and the
logical properties `margin-inline(-start|-end)`, `padding-inline(…)`,
`border-inline(-start|-end)(-width|-style|-color)` and `inset-inline(…)`.

See [`examples/08-rtl.php`](examples/08-rtl.php).

---

## Images

| Format | Handling |
|---|---|
| JPEG (RGB, greyscale, CMYK) | embedded as-is (DCTDecode) with no recompression |
| PNG (all colour types, 8/16-bit, palette, alpha, tRNS) | decoded natively; alpha becomes a soft mask |
| GIF, BMP, WebP, interlaced PNG | converted through GD (when installed) |
| SVG | drawn as vector graphics, see [SVG](#svg) |

Images used more than once, whether on many pages or in many `<img>` tags,
are embedded only once. Load an image explicitly to reuse it or to read its
size:

```php
$logo = $doc->loadImage( 'logo.png' );  // path, data: URI or raw bytes
$logo->width; $logo->height;            // pixels
$page->image( $logo, 10, 10, 30 );
```

In HTML, `<img>` supports `width`/`height` attributes and CSS, `object-fit`
and `object-position`. CSS `background-image` supports `url()`,
`linear-gradient()`, `radial-gradient()` and multiple layers with
`background-size`, `background-position` and `background-repeat`. A missing
image renders its `alt` text.

### SVG

SVG is never rasterised. It becomes PDF paths, text and shadings, so it
stays sharp and text stays selectable. It works everywhere images do:

```php
$page->image( 'logo.svg', 10, 10, 40 );                   // file
$page->image( '<svg viewBox="0 0 10 10">…</svg>', 10, 10, 40 ); // markup
$svg = $doc->loadImage( 'chart.svg' );                     // SvgImage
$svg->width; $svg->height;                                 // intrinsic size in px
```

```html
<img src="chart.svg" style="width: 100%">
<div style="background: url(pattern.svg) 0 0 / 20px repeat"></div>
<h2>Status <svg class="icon" viewBox="0 0 24 24"><path d="…"/></svg></h2>
```

Inline `<svg>` is a real part of the page: it is sized and styled by the
HTML's CSS (`width`, `vertical-align` and so on), and it inherits `color`,
the font and the SVG paint properties (`fill`, `stroke`, …), so
`fill: currentColor` icons pick up the text colour. An SVG loaded through
`<img>` or `background` is self-contained, as in browsers.

Supported:

- shapes (`rect` with rounded corners, `circle`, `ellipse`, `line`,
  `polyline`, `polygon`) and the full `path` syntax, arcs included;
- `g`, nested `svg`, `defs`, `symbol`, `use`, `switch`, `a`;
- `viewBox` and every `preserveAspectRatio` mode;
- styling through presentation attributes, `style` attributes and `<style>`
  sheets with selectors and `!important`;
- fill and stroke with opacity, `fill-rule`, dashes, caps, joins and miter
  limits;
- linear and radial gradients with `href` inheritance, `gradientUnits`,
  `gradientTransform` and focal points (`spreadMethod` is treated as `pad`);
- `clipPath` in user space or `objectBoundingBox` units;
- `opacity` on any element, and all `transform` functions;
- `text` and `tspan` with `text-anchor`, `dominant-baseline`, `dx`/`dy`
  and font fallback;
- `image` with PNG, JPEG or nested SVG, from `data:` URIs or files.

Not supported: `mask`, `pattern`, `marker`, `filter`, `textPath`,
`foreignObject`, animation and scripts. Those elements are skipped and the
rest of the drawing still renders. Gradient stop opacity is ignored, and a
gradient on a stroke uses its first stop colour.

External references follow the same rules as the rest of the document. A
file loaded with `$page->image()` may reference images only from its own
directory. In HTML, references go through the renderer's `basePath` and
`allowPath()` roots. External entities and network access are disabled in
the XML parser.

---

## Barcodes and QR codes

Codes are drawn as vector rectangles, so they scan at any size and print
crisply at any resolution. No extension or library is needed.

| Type | Factory | Data |
|---|---|---|
| QR Code | `Barcode::qr( $data, 'M' )` | any text (UTF-8), up to 2,953 bytes; error correction L, M, Q or H |
| Code 128 | `Barcode::code128( $data )` | any ASCII; switches code sets A/B/C automatically for the shortest code |
| Code 39 | `Barcode::code39( $data, checksum: true )` | 0-9, A-Z, `- . $ / + %` and space |
| EAN-13 | `Barcode::ean13( '400638133393' )` | 12 digits (check digit added) or 13 (verified) |
| EAN-8 | `Barcode::ean8( '9638507' )` | 7 or 8 digits |
| UPC-A | `Barcode::upca( '03600029145' )` | 11 or 12 digits |

```php
use Callismart\PhpPdf\Barcode\Barcode;

$page->qrCode( 'https://example.com/invoice/42', 10, 10, 30 );      // 30 units square
$page->barcode( Barcode::ean13( '400638133393' ), 50, 10, 40 );    // height from proportions
$page->barcode( Barcode::code128( 'ZX81-2026' ), 10, 50, 70, 18 );  // explicit box

Barcode::qr( 'Hello', 'H' )
	->color( '#1e3a8a' )        // bars or modules (default black)
	->background( '#ffffff' )   // fill behind the code, quiet zone included (default none)
	->quietZone( false );       // drop the blank margin scanners need (default on)

Barcode::code128( 'ABC' )->showText( false );  // hide the human-readable line
Barcode::qr( 'x' )->toSvg();                   // standalone SVG markup
```

The size you give includes the quiet zone. A QR code stays square and is
centred in a box that isn't. Invalid data, such as a wrong EAN check digit
or text too long for a QR code, throws a `PdfException`.

In HTML, use a `<barcode>` element. CSS sets its size and its colour:

```html
<barcode type="qr" value="https://example.com/track/ZX81" ec="Q" style="width: 25mm; height: 25mm"></barcode>
<barcode type="code128" style="width: 60mm; height: 15mm">ZX81-2026-000417</barcode>
<barcode type="ean13" value="400638133393" text="no" style="color: #1d4ed8"></barcode>
```

| Attribute | Meaning |
|---|---|
| `type` | `qr` (default), `code128`, `code39`, `ean13`, `ean8`, `upca` |
| `value` | the data; without it, the element's text is used |
| `ec` | QR error correction: `L`, `M` (default), `Q` or `H` |
| `text` | `no` hides the human-readable line under linear codes |
| `quiet-zone` | `no` drops the blank margin |
| `checksum` | `yes` adds the optional Code 39 check character |

The element is an inline replaced element like `<img>`, so `display`,
`vertical-align`, margins, borders and flex/grid placement all apply.

---

## Watermarks

```php
use Callismart\PhpPdf\Watermark;

$doc->watermark(
	Watermark::text( 'CONFIDENTIAL' )
		->font( 'helvetica', 700 )  // family, weight, style
		->fontSize( 72 )            // pt
		->color( '#dc2626' )
		->opacity( 0.15 )
		->rotate( 45 )              // degrees, counter-clockwise
);

$doc->watermark( Watermark::image( 'logo.png' )->width( 0.5 )->opacity( 0.1 ) );  // width as a fraction of the page

$doc->watermark( Watermark::text( 'DRAFT' )->outlined()->position( 'top-right', -30, 30 )->onPages( 'first' ) );

$doc->watermark( Watermark::text( '© ACME' )->tiled( gap: 60 )->fontSize( 10 )->opacity( 0.05 )->behindContent() );
```

| Option | Values |
|---|---|
| `position()` | `center` (default), `top`, `bottom`, `left`, `right`, `top-left`, `top-right`, `bottom-left`, `bottom-right`, plus x/y offsets in pt |
| `onPages()` | `'all'`, `'first'`, `'odd'`, `'even'`, `[1, 3, 5]`, or `fn (int $page, int $total): bool` |
| `behindContent()` | draw under the page content instead of over it |
| `tiled()` | repeat across the page with the given gap (pt) |
| `outlined()` | stroke the text instead of filling it |

Any number of watermarks can be combined.

---

## Headers, footers and page numbers

```php
$doc->pageNumbers();  // "Page 1 of 3", bottom centre
$doc->pageNumbers( '{page} / {pages}', 'bottom-right', fontSize: 8, color: '#999', startAt: 2 );

$doc->header( function ( Page $page, int $number, int $total ) {
	$page->font( 'helvetica', 9 )->textColor( '#666' )->text( 20, 10, 'ACME Corp — Annual report' );
	$page->strokeColor( '#ddd' )->line( 20, 15, $page->width() - 20, 15 );
} );

$doc->footer( fn ( Page $p, int $n ) => $n > 1 ? $p->text( 20, $p->height() - 10, 'Continued' ) : null );
```

Callbacks run at render time on every page, so `$total` is always correct.
For HTML documents, `@page` margin boxes are often the more natural choice
(see above).

---

## Metadata

Metadata is written to both the classic **Info dictionary** and an **XMP
metadata stream** (Dublin Core, XMP, PDF and XMP Rights schemas). Tools
that read either one see the same values.

```php
$doc
	->setTitle( 'Quarterly report' )             // Unicode-safe
	->setAuthor( 'Jane Doe', 'John Roe' )        // multiple authors stay separate in XMP
	->setSubject( 'Financial results' )
	->setKeywords( ['finance', 'Q4'] )           // or 'finance, Q4'
	->setCreator( 'Reporting service v3' )       // the application that made the content
	->setProducer( 'My App' )                    // default: "Callismart PHP-PDF"
	->setLanguage( 'en-GB' )                     // document /Lang, also used by screen readers
	->setCopyright( '© 2026 ACME Ltd', 'https://acme.example/terms' )  // XMP rights + Marked=true
	->setCreationDate( '2026-01-15T09:00:00Z' )  // defaults to now
	->setMeta( 'Department', 'Finance' )         // custom fields: Info dict + XMP pdfx namespace
	->setMeta( 'Classification', 'Internal' );

$m = $doc->metadata();  // the Metadata object for less common fields
$m
	->setModificationDate( new DateTimeImmutable() )
	->setTrapped( false )
	->setDocumentId( '3f2b…' )  // stable xmpMM:DocumentID across versions
	->addKeyword( 'audited' );
$m->fill( ['title' => '…', 'author' => '…', 'Custom' => '…'] );  // bulk set from an array
```

---

## Bookmarks and links

```php
// Bookmarks (document outline)
$doc->addPage()->bookmark( 'Chapter 1' );
$doc->addPage()->bookmark( 'Section 1.1', level: 1 );
$doc->bookmark( 'Appendix', page: 5 );

// Links on a page
$page->link( 20, 50, 40, 6, 'https://example.com' );  // external URL
$page->linkToPage( 20, 60, 40, 6, page: 3, top: 0 );  // internal page
$page->link( 20, 70, 40, 6, '#totals' );              // named destination (an HTML id)
```

In HTML:
- `<a href="https://…">` becomes a URI link.
- `<a href="#id">` jumps to the element with that `id`.
- `h1`–`h6` become a nested bookmark tree. Turn this off with
  `headingBookmarks(false)`.

---

## Passwords and permissions

```php
$doc->encrypt( 'open-sesame' );                          // a password is needed to open it
$doc->encrypt( '', 'admin-secret', ['print', 'copy'] );  // anyone can open it; printing and copying only
$doc->encrypt( 'reader', 'admin', [] );                  // view only
```

The arguments are:
1. **User password**, needed to open the document. Leave it empty to let
   anyone open the file, and use only permissions.
2. **Owner password**, which grants full access whatever the permissions.
   If you leave it out, a random one is generated, so nobody can lift the
   restrictions.
3. **Allowed actions**. The default is all of them.

| Permission | Allows |
|---|---|
| `print` | printing at full quality |
| `print-low` | low-resolution printing only |
| `copy` | copying or extracting text and images |
| `modify` | changing the document |
| `annotate` | adding comments and filling in forms |
| `fill-forms` | filling in existing form fields |
| `assemble` | inserting, rotating or deleting pages, and adding bookmarks |
| `accessibility` | text extraction for screen readers (kept by `allow()` unless denied) |

For more control, pass an `Encryption` object:

```php
use Callismart\PhpPdf\Security\Encryption;

$doc->encrypt(
	Encryption::aes256( 'reader' )   // or ::aes128() for older readers
		->ownerPassword( 'admin' )
		->deny( 'modify', 'copy' )   // allow everything else
		->encryptMetadata( false )   // keep XMP readable by search tools
);
```

| Method | Algorithm | Opens in |
|---|---|---|
| `aes256()` (default) | AES-256, revision 6 (PDF 2.0) | Acrobat/Reader X+, Chrome, Edge, Firefox, macOS/iOS Preview, poppler, pdf.js, qpdf |
| `aes128()` | AES-128, revision 4 (PDF 1.6) | the above, plus Acrobat 7–9 and other older readers |

Every string and stream is encrypted, so text, links, metadata, fonts and
images can't be read without the key. Each `output()` uses fresh random
keys. RC4, which is broken, is not offered. This needs the `openssl`
extension.

Permissions are enforced by the reader application. They are not
cryptographic: anyone who can open the file can, with the right tools,
ignore them. A user password is real protection. Choose a strong one if the
content matters.

---

## Form fields

Fillable fields that readers can type into, tick and choose from in any PDF
viewer:

```php
$doc->addPage()
	->textField( 'name', 50, 30, 100, 8, '', ['tooltip' => 'Full name', 'required' => true] )
	->textField( 'notes', 50, 42, 100, 25, '', ['multiline' => true] )
	->textField( 'pin', 50, 70, 40, 8, '', ['password' => true, 'maxLength' => 4] )
	->checkbox( 'terms', 50, 82, 5, checked: true )
	->radio( 'plan', 'basic', 50, 92, 5, checked: true )   // buttons of a group share the name
	->radio( 'plan', 'pro', 70, 92, 5 )
	->select( 'country', 50, 102, 60, 8, ['gb' => 'United Kingdom', 'ng' => 'Nigeria'], 'ng' )
	->select( 'skills', 50, 114, 60, 20, ['PHP', 'SQL', 'Rust'], ['PHP'], ['list' => true, 'multiple' => true] );

$doc->field( 'name' )->value = 'Ada Lovelace';   // fill in before output
```

Positions and sizes use the document unit. Options for every field:
- `tooltip`, `required`, `readOnly`;
- `font` (a family; default Helvetica, or the default font in PDF/A) and
  `fontSize` (0 fits the box);
- `color`, `background` and `border` (colours; `null` for none),
  `borderWidth`, and `align` (`left`, `center`, `right`).

Some options belong to one kind of field:
- text fields: `multiline`, `password`, `maxLength`, `spellCheck`;
- check boxes and radio buttons: `style` (`check`, `cross`, `circle`,
  `square` or `diamond`);
- check boxes: `exportValue`;
- radio groups: `allowNone`;
- choice fields: `list`, `multiple`, `editable`, `sort`.

**From HTML**, `<input>`, `<select>` and `<textarea>` become fields with
`HtmlOptions::forms()`. The field sits over the control's CSS box, so your
styling stays. `name`, `value`, `checked`, `selected`, `multiple`,
`maxlength`, `required`, `readonly`/`disabled`, `title` and `placeholder` (as
the tooltip) are used. Buttons and file inputs stay static.

```php
$doc->html( $formHtml, HtmlOptions::create()->forms() );
```

Without `forms()`, controls are drawn as a static picture of the form.

Every field carries its own appearance, so the values show and print the
same everywhere, and fields work in PDF/A files.

---

## Digital signatures

Sign with a certificate and its private key, from a `.p12`/`.pfx` bundle or
PEM files:

```php
use Callismart\PhpPdf\Security\Signer;

$signer = Signer::fromPkcs12( 'company.p12', 'password' )
	->reason( 'Contract approved' )
	->location( 'London' )
	->contactInfo( 'legal@example.com' );

$doc->sign( $signer );                        // invisible: shows in the signature panel
$doc->sign( $signer, page: 1, x: 20, y: 250, w: 80, h: 20 );  // a visible box on page 1
```

The signature covers the whole file: any later change shows as tampering.
The supported signatures are:
- **PAdES baseline B-B** (`ETSI.CAdES.detached`) by default, as EU validators
  expect. Use `->format( 'pkcs7' )` for the older `adbe.pkcs7.detached`
  format.
- **SHA-256** with RSA or ECDSA keys. Issuer certificates from the `.p12`
  are included, or pass them to `Signer::fromPem( $cert, $key, $passphrase,
  [$intermediate] )`.
- **Timestamps** from a time-stamping authority (RFC 3161), so the signing
  time is trusted (PAdES B-T):
  `->timestamp( 'https://freetsa.org/tsr' )`. The request is an HTTP POST at
  output time.
- **Certification signatures**: `->certify( 2 )`. They say what may change
  afterwards: 1 nothing, 2 filling in forms and signing, 3 also annotations.
- **Encrypted and PDF/A files**: signatures work with both.

The signatures were checked with OpenSSL (`cms -verify`) and pyHanko (valid,
covers the entire file, timestamp valid). Viewers show a signature as
trusted when its certificate chains to a root they trust. A self-signed
certificate is reported as untrusted, even though the signature is valid.
Signing needs the `openssl` extension.

---

## PDF/A and attachments

PDF/A is the ISO standard for long-term archiving. Many archives, public
bodies and e-invoicing schemes require it.

```php
$doc = Document::create()
	->pdfA( '3b' )                                 // 2b, 2u, 3b or 3u
	->registerFont( 'Noto', 'NotoSans-Regular.ttf' )
	->setDefaultFont( 'Noto' );
$doc->html( $invoiceHtml );
$doc->attach( 'invoice.xml', description: 'Invoice data', relationship: 'Data' );
$doc->save( 'invoice.pdf' );
```

- **Levels:** `b` guarantees the appearance. `u` also guarantees the text
  can be searched and copied as Unicode. Part 3 lets you attach any file,
  such as the XML of a ZUGFeRD/Factur-X invoice. Part 2 only allows PDF/A
  attachments.
- **What is added for you:**
  - an sRGB output intent (a compact ICC profile built in code);
  - the PDF/A identification in the XMP metadata, with schemas for your
    custom properties;
  - Info and XMP metadata that agree;
  - printable annotations;
  - field appearances.
- **What must come from you:**
  - **Embedded fonts.** The built-in fonts can't be embedded. Register a
    TrueType/OpenType font and make it the default. In PDF/A mode, `serif`,
    `monospace` and the other generic families fall back to it.
  - **A glyph for every character.** If a font lacks one, add a fallback
    font.
  - **RGB or gray colours and images, no CMYK**, and **no encryption**.

  When something isn't allowed, `output()` throws a `PdfException` that
  lists every problem.
- **Attachments** also work without PDF/A:
  `attach( $path )` or `attachData( $contents, 'name.csv' )`. They appear in
  the viewer's attachments panel.

Files were checked against the PDF/A-2/3 rules that apply to what the
library writes: output intent, metadata, fonts, annotations, actions and
attachments. A full veraPDF validation was not part of these checks.

---

## Output

```php
$doc->save( '/path/out.pdf' );                 // write a file
$bytes = $doc->output();                       // the PDF as a string
$b64 = $doc->toBase64();                       // e.g. for JSON APIs or email attachments
$doc->stream( 'invoice.pdf' );                 // send headers + body, inline in the browser
$doc->stream( 'invoice.pdf', inline: false );  // force a download
```

With a PSR-7 or framework response, use `output()`:

```php
return new Response( $doc->output(), 200, ['Content-Type' => 'application/pdf'] );
```

The output is PDF 1.7 with a cross-reference table. Content streams, fonts
and images are compressed with Flate unless you call `setCompression(false)`
(useful for debugging).

---

## Security

HTML often comes from templates that include user data, so resource loading
is **locked down by default**:

- **Remote URLs are not fetched** unless you call `allowRemote()`. When it is
  on, only `http`/`https` are used, with a timeout (`remoteTimeout`, default
  10 s).
- **Local files** are read only from inside `basePath` and any directories
  you add with `allowPath()`. With neither set, the current working
  directory is the only root. Paths are canonicalised, so `../` and symlinks
  don't escape. `data:` URIs always work.
- Stream wrappers such as `php://`, `phar://` and `ftp://` are never
  followed. `file://` URLs go through the same path check as plain paths.
- Scripts, forms and external entities are not executed or resolved. This
  includes SVG, whose own references follow the same roots.

```php
HtmlOptions::create()
	->basePath( '/app/templates' )  // relative URLs resolve here; also an allowed root
	->allowPath( '/app/public/images', '/app/storage/fonts' )
	->allowRemote( false );
```

Escape user content before putting it into HTML (`htmlspecialchars`), just
as you would for a browser.

---

## CSS support reference

### Selectors

Type, class, ID, universal, attribute (`[a]`, `=`, `~=`, `|=`, `^=`, `$=`,
`*=`, `i` flag), descendant, child (`>`), adjacent (`+`) and sibling (`~`)
selectors are supported.

Pseudo-classes: `:root`, `:first-child`, `:last-child`, `:only-child`,
`:first-of-type`, `:last-of-type`, `:only-of-type`, `:nth-child()`,
`:nth-last-child()`, `:nth-of-type()`, `:nth-last-of-type()` (with `An+B`,
`odd` and `even`), `:empty`, `:not()`, `:is()`, `:where()`, `:has()`,
`:link`, `:any-link`, `:checked`, `:disabled`, `:enabled` and `:lang()`.

Pseudo-elements: `::before`, `::after` and `::marker`.

Specificity, `!important`, source order and the user-agent/author origins
follow the cascade specification.

### At-rules

| Rule | Support |
|---|---|
| `@media` | `print`, `screen`, `all`, `and`/`not`/`only`, comma lists; `width`, `height` (with `min-`/`max-`) and `orientation`, evaluated against the page content area |
| `@page` | `size`, `margin`, `background`, 16 margin boxes, `:first`, `:left`, `:right`, `:blank` |
| `@font-face` | `font-family`, `src` (`url()`, `local()`, `format()`), `font-weight`, `font-style` |
| `@import` | local and (if allowed) remote, with media queries |
| `@supports` | evaluated against supported properties |
| `@layer` | layers flattened in order |

### Values

- **Units:** `px`, `pt`, `pc`, `in`, `cm`, `mm`, `Q`, `em`, `rem`, `ex`,
  `ch`, `%`, `vw`, `vh`, `vmin`, `vmax`. 1px = 0.75pt (96 dpi).
- **Math:** `calc()`, `min()`, `max()` and `clamp()`, nested and mixing units.
- **Custom properties:** `--x: …` with `var(--x, fallback)`; inherited and
  resolved recursively.
- **Colours:** hex (3/4/6/8 digits), `rgb()`/`rgba()`, `hsl()`/`hsla()`
  (comma and space syntax), `hwb()`, the 148 named colours, `transparent`,
  `currentColor`, `cmyk()` and `gray()`.
- **Keywords:** `inherit`, `initial`, `unset`.

### Properties

| Area | Properties |
|---|---|
| Box model | `margin-*`, `padding-*`, `border-*` (solid, dashed, dotted, double), `border-radius` (elliptical), `box-sizing`, `width`, `height`, `min-*`, `max-*`, `aspect-ratio`, `overflow` (hidden clips) |
| Display | `block`, `inline`, `inline-block`, `flex`, `inline-flex`, `grid`, `inline-grid`, `table` and all `table-*`, `list-item`, `none`, `contents` |
| Positioning | `position: static / relative / absolute / fixed / running()`, `top/right/bottom/left`, `z-index`, `float`, `clear` |
| Flexbox | `flex-direction`, `flex-wrap`, `flex-grow/shrink/basis`, `flex`, `order`, `justify-content`, `align-items`, `align-self`, `align-content`, `gap` |
| Grid | `grid-template-columns/rows` (`px`, `%`, `fr`, `auto`, `min-content`, `max-content`, `minmax()`, `repeat()`), `grid-column`, `grid-row` (line numbers and `span`), `grid-auto-rows`, `gap`, `justify-items`, `align-items` |
| Tables | `border-collapse`, `border-spacing`, `table-layout` (auto, fixed), `caption-side`, `vertical-align`, `colspan`, `rowspan`, `<col>` widths |
| Text | `font-*`, `font` shorthand, `line-height`, `color`, `text-align` (incl. `justify`), `text-align-last`, `text-indent`, `text-transform`, `text-decoration` (line, style, colour, thickness), `text-shadow`, `letter-spacing`, `word-spacing`, `white-space` (all values), `word-break`, `overflow-wrap`, `vertical-align` (sub, super, top, middle, bottom, lengths) |
| Backgrounds | `background` shorthand, `background-color`, `background-image` (`url()`, `linear-gradient()`, `radial-gradient()`, multiple layers), `background-size` (`cover`, `contain`, lengths), `background-position`, `background-repeat` |
| Effects | `opacity`, `box-shadow` (offset, blur approximated, spread, multiple), `visibility`, `transform` (2D: `translate`, `scale`, `rotate`, `skew`, `matrix`) with `transform-origin` |
| Lists | `list-style-type` (disc, circle, square, decimal, decimal-leading-zero, lower/upper-alpha, lower/upper-roman, lower-greek, none), `list-style-position`, `<ol start>`, `<li value>`, `reversed` |
| Generated content | `content` with strings, `attr()`, `open-quote`/`close-quote`, `counter()`, `counters()`, `counter(page)`, `counter(pages)`; `counter-reset`, `counter-set`, `counter-increment` |
| Paged media | `break-before/after/inside` (incl. `left`/`right`/`recto`/`verso`), `page-break-*`, `orphans`, `widows`, `@page` with page selectors, margin boxes, running elements |
| Images | `object-fit`, `object-position` |

### HTML elements

All HTML5 block and inline elements have browser-like default styles,
including `<table>` with `<thead>`/`<tbody>`/`<tfoot>`/`<caption>`/`<colgroup>`,
lists, `<pre>`, `<code>`, `<blockquote>`, `<hr>`, `<sub>`/`<sup>`, `<mark>`,
`<small>`, `<figure>`, `<details>`, `<img>`, inline `<svg>` and
`<barcode>`. Form controls (`input`,
`checkbox`, `radio`, `select`, `textarea`, `button`) render as static boxes
showing their values.

---

## Limitations

These are the honest gaps, so you can decide before you build on it:

- **Complex scripts:** Arabic-type and Hebrew scripts are shaped (see
  [Right-to-left text](#right-to-left-text-and-arabic)). Indic, Southeast
  Asian and other scripts that need their own shaping rules are not, and
  Latin ligatures (`fi`, `fl`) are not applied.
- **Right to left:** Arabic letters do not join across inline element
  boundaries (`<b>` in the middle of a word). Flex rows, grid columns and
  table columns are not mirrored by `direction: rtl`; their content is.
  Some PDF viewers split heavily vocalised text into several lines when
  copying it, because the marks are raised with text rise.
- **SVG** covers static drawings, not `mask`, `pattern`, `marker`, `filter`
  or `textPath` (see [SVG](#svg)).
- **Not yet supported in CSS:** multi-column layout (`column-count`), 3D
  transforms, named pages (`page: chapter`), page-based counters in margin
  boxes such as `string-set` or `counter(chapter)`, `:nth-child(… of S)`,
  `hyphens: auto`, `text-overflow`, `outline`, `filter`, and blend modes.
- **Transforms** affect painting only, as in browsers: link areas are not
  transformed with their content.
- **Grid:** explicit placement and spans work. Named areas
  (`grid-template-areas`) and dense auto-placement do not.
- **Tables:** while a single row is split across pages, the header is not
  repeated on the pages it continues onto.
- **PDF/A** levels a (accessible, tagged PDF) and PDF/A-1 and -4 are not
  supported; use 2b, 2u, 3b or 3u.
- **Forms:** no push buttons, actions or JavaScript (calculations,
  validation). Viewers redraw a text field in their own style once it is
  edited.
- **Signatures:** one signature per document, written when it is created
  (no incremental updates to add signatures later). Revocation data
  (PAdES B-LT/LTA) is not embedded.

---

## Development

```bash
composer install
composer test        # PHPUnit
composer cs:check    # coding standard, report only
composer cs          # coding standard, fix in place
```

The coding standard lives in `.php-cs-fixer.dist.php`:
- tabs for indentation, braces on the same line;
- spaces inside parentheses (`foo( $a )`), `function foo() : string`;
- Yoda comparisons (`null === $x`) and `! $x`.

It only changes formatting, never behaviour, so no risky rules are enabled.

The suite checks that every PDF's cross-reference table points at real
objects. When `pdftotext` (poppler-utils) is installed, it also extracts the
text to confirm what a reader actually sees. Font tests use DejaVu Sans
from `/usr/share/fonts/truetype/dejavu/` and are skipped if it is missing.

The Unicode tables in `src/Text/Data/unicode.php` are generated from the
Unicode Character Database:

```bash
php tools/unicode-data.php path/to/ucd   # writes src/Text/Data/unicode.php
```

### Architecture

```
src/
├── Document.php, Page.php        Fluent API
├── Metadata.php, Watermark.php   Info/XMP metadata, watermarks
├── Color.php, PageSize.php, Unit.php
├── Writer/                       PDF objects, serialiser, xref, compression
├── Font/                         Core-14 metrics, TrueType parser, subsetter, WOFF/WOFF2, font matching
│   └── OpenType/                 GSUB/GPOS engine and shaper (Arabic joining, marks, ligatures)
├── Text/                         Unicode bidi algorithm and character data (generated by tools/)
├── Compression/                  Pure-PHP Brotli decoder (for WOFF2)
├── Image/                        JPEG/PNG decoding, alpha masks, GD conversion
├── Graphics/                     Canvas (content stream builder), gradients, resources
├── Svg/                          SVG parser and renderer (paths, styles, gradients, clipping)
├── Security/                     Encryption (AES-256/128, permissions), signatures (CMS, PAdES, timestamps)
├── Form/                         Form fields and their appearances (AcroForm)
├── Conformance/                  PDF/A checks and the sRGB ICC profile
├── Barcode/                      QR encoder (Reed-Solomon, masking), Code 128/39, EAN/UPC
└── Html/
    ├── HtmlRenderer.php          Entry point: parse, cascade, layout, paint, paginate
    ├── HtmlOptions.php
    ├── Css/                      Tokeniser/parser, selectors, cascade, computed values
    └── Layout/                   Box tree, block/inline/flex/grid/table layout, painter
```

## License

MIT. See [LICENSE](LICENSE).
