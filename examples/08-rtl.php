<?php

/**
 * Right-to-left text: Arabic shaping, Hebrew and mixed-direction text, with
 * the fluent API and with HTML.
 *
 *   php examples/08-rtl.php [arabic-font.ttf] [latin-font.ttf]
 *
 * Without arguments it looks for Noto Naskh Arabic and DejaVu Sans in the
 * usual Linux font folders, then falls back to the small Arabic subset in
 * the test fixtures.
 */

declare( strict_types=1 );

require __DIR__ . '/../vendor/autoload.php';

use Callismart\PhpPdf\Document;

@mkdir( __DIR__ . '/output' );

$find = static function ( array $candidates ) : ?string {
	foreach ( $candidates as $path ) {
		if ( null !== $path && is_file( $path ) ) {
			return $path;
		}
	}
	return null;
};
$arabic = $find( [
	$argv[1] ?? null,
	'/usr/share/fonts/truetype/noto/NotoNaskhArabic-Regular.ttf',
	'/usr/share/fonts/opentype/fonts-hosny-amiri/Amiri-Regular.ttf',
	__DIR__ . '/../tests/fixtures/fonts/NotoNaskhArabic-subset.ttf',
] );
$latin = $find( [$argv[2] ?? null, '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf'] );

$doc = Document::create()->setTitle( 'Right-to-left text' );
$doc->registerFont( 'Arabic', $arabic );
$families = 'Arabic';
if ( null !== $latin ) {
	// Latin words and Hebrew in the Arabic text fall back to this font
	$doc->registerFont( 'Latin', $latin );
	$doc->setFallbackFonts( 'Latin' );
	$families = 'Arabic, Latin';
}

// 1. The fluent API: direction('rtl') makes 'start' alignment the right edge.
$doc->addPage()
	->font( 'Arabic', 24 )
	->direction( 'rtl' )
	->text( 190, 25, 'مرحبا بالعالم', 'start' ) // in RTL, x is the right edge
	->fontSize( 13 )
	->textBox( 20, 45, 170, 'يدعم المحرك تشكيل النصوص العربية: الحروف المتصلة، والحركات مثل بِسْمِ اللَّهِ، وربط لا، والأرقام ١٢٣ و 2026 داخل النص.', 'justify' )
	->direction( 'auto' )
	->text( 20, 90, 'Mixed: the word سلام means peace.' );

// 2. HTML: dir="rtl", logical CSS properties and lists all follow the direction.
$doc->html( <<<HTML
<html dir="rtl">
<body style="font-family: {$families}; font-size: 13pt">
<h1>فاتورة رقم 1024</h1>
<p style="border-inline-start: 4px solid #0a7; padding-inline-start: 10px">
	شكراً لتعاملكم معنا. المبلغ المستحق هو <b>250 دولار</b> ويجب دفعه قبل نهاية الشهر.
</p>
<ol>
	<li>تصميم الشعار</li>
	<li>تطوير الموقع</li>
</ol>
<p dir="ltr">An English paragraph keeps its direction: <span dir="rtl">نص عربي</span> inside.</p>
</body>
</html>
HTML );

$doc->save( __DIR__ . '/output/08-rtl.pdf' );
echo "Wrote examples/output/08-rtl.pdf\n";
