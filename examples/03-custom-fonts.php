<?php

/**
 * Custom TrueType/OpenType fonts: registering families, Unicode text,
 * per-character fallback and @font-face in HTML.
 *
 *   php examples/03-custom-fonts.php [/path/to/Font.ttf]
 *
 * Defaults to DejaVu Sans, which most Linux systems ship with.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Html\HtmlOptions;

@mkdir(__DIR__ . '/output');

$regular = $argv[1] ?? '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
$bold = dirname($regular) . '/DejaVuSans-Bold.ttf';
if (!is_file($regular)) {
    fwrite(STDERR, "Font not found: {$regular}\nPass the path to a .ttf/.otf file as the first argument.\n");
    exit(1);
}

$doc = Document::create()
    ->setUnit('pt')
    ->registerFontFamily('Body', array_filter([
        'regular' => $regular,
        'bold' => is_file($bold) ? $bold : null,
    ]))
    // Characters missing from Helvetica (Cyrillic, arrows, check marks…)
    // are drawn with Body automatically.
    ->setFallbackFonts('Body');

$doc->addPage()
    ->font('Body', 20, 'bold')->text(50, 50, 'Custom fonts')
    ->font('Body', 12)
    ->text(50, 80, 'Ünïcödé: Привет мир · Γειά σου κόσμε · ✓ → ★ ∑')
    ->textBox(50, 100, 400, 'Only the glyphs you use are embedded, so a 700 KB font adds a few '
        . 'kilobytes to the PDF. Text stays selectable and searchable because a ToUnicode map is '
        . 'written for every subset.')
    ->font('helvetica', 12)
    ->text(50, 170, 'Helvetica with fallback: Price 10 € → ✓ done, Ж missing from WinAnsi')
    ->html(<<<HTML
        <style>
          @font-face { font-family: "Brand"; src: url("{$regular}"); }
          .demo { font-family: Brand; border: 1px solid #ddd; padding: 8px; border-radius: 4px }
          .demo b { color: #b45309 }
        </style>
        <div class="demo">The same font through <b>@font-face</b> in an HTML fragment: Ελληνικά, Русский.</div>
        HTML, 50, 200, 450, HtmlOptions::create()->allowPath(dirname($regular)));

$doc->save(__DIR__ . '/output/03-custom-fonts.pdf');
echo "Wrote examples/output/03-custom-fonts.pdf\n";
