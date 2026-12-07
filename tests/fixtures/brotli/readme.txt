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
6. [Images](#images)
7. [Barcodes and QR codes](#barcodes-and-qr-codes)
8. [Watermarks](#watermarks)
9. [Headers, footers and page numbers](#headers-footers-and-page-numbers)
10. [Metadata](#metadata)
11. [Bookmarks and links](#bookmarks-and-links)
12. [Output](#output)
13. [Security](#security)
14. [CSS support reference](#css-support-reference)
15. [Limitations](#limitations)
16. [Development](#development)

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
| `ext-curl` or `allow_url_fopen` *(optional)* | remote resources, only when you enable them |

Runnable examples are in [`examples/`](examples). Each one writes its PDF
to `examples/output/`:

```bash
php examples/01-fluent-api.php          # shapes, text, gradients, links
php examples/02-html-invoice.php        # multi-page HTML invoice
php examples/03-custom-fonts.php        # TrueType fonts, Unicode, fallback
php examples/04-watermarks-metadata.php # watermarks and rich metadata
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
and `paragraph()` advance the cursor past what they wrote.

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
| `<meta name="copyright">` | Copyrigh