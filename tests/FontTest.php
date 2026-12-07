<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Font\CoreFont;
use Callismart\PhpPdf\Font\FontManager;
use Callismart\PhpPdf\Font\TrueTypeFont;
use Callismart\PhpPdf\Writer\ObjectStore;

final class FontTest extends TestCase
{
    public function testCoreFontMetrics(): void
    {
        $f = new CoreFont('Helvetica');
        $this->assertEqualsWithDelta(6.67, $f->stringWidth('A', 10), 0.001);
        $this->assertTrue($f->hasGlyph(0x20AC)); // euro is in cp1252
        $this->assertFalse($f->hasGlyph(0x4E2D));
        $this->assertSame('(\\(\\200\\))', str_replace("\x80", '\\200', $f->encode('(€)')));
    }

    public function testTrueTypeParsingAndSubsetting(): void
    {
        $font = TrueTypeFont::fromFile($this->requireFont());
        $this->assertSame('DejaVuSans', $font->postScriptName());
        $this->assertSame('DejaVu Sans', $font->familyName());
        $this->assertTrue($font->hasGlyph(mb_ord('Ж')));
        $this->assertGreaterThan(0, $font->stringWidth('Hello', 12));
        $font->encode('Hello Ж ✓');
        $store = new ObjectStore(false);
        $ref = $store->reserve();
        $font->embed($store, $ref);
        $pdf = $store->output($ref, null);
        $this->assertStringContainsString('/CIDFontType2', $pdf);
        $this->assertStringContainsString('/FontFile2', $pdf);
        // The embedded program must be a valid, much smaller TrueType font
        preg_match('/\/Length1 (\d+).*?stream\n/s', $pdf, $m, PREG_OFFSET_CAPTURE);
        $len = (int) $m[1][0];
        $data = substr($pdf, $m[0][1] + strlen($m[0][0]), $len);
        $this->assertLessThan(filesize(self::DEJAVU) / 4, $len);
        $numTables = unpack('n', substr($data, 4, 2))[1];
        $tags = [];
        for ($i = 0; $i < $numTables; $i++) {
            $tags[] = substr($data, 12 + 16 * $i, 4);
        }
        foreach (['head', 'hhea', 'hmtx', 'maxp', 'loca', 'glyf'] as $required) {
            $this->assertContains($required, $tags);
        }
    }

    public function testFontManagerResolution(): void
    {
        $fm = new FontManager();
        $this->assertSame('Helvetica-Bold', $fm->resolve('Arial, sans-serif', 700)->font->postScriptName());
        $this->assertSame('Times-Italic', $fm->resolve('"Times New Roman"', 400, 'italic')->font->postScriptName());
        $this->assertSame('Courier', $fm->resolve('monospace')->font->postScriptName());
        $this->assertSame('Helvetica', $fm->resolve('UnknownFamily')->font->postScriptName());
        $fm->register('Deja', $this->requireFont());
        $face = $fm->resolve('Deja', 700, 'italic');
        $this->assertTrue($face->syntheticBold);
        $this->assertTrue($face->syntheticItalic);
    }
}
