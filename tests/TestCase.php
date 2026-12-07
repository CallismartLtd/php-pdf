<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Tests;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected const DEJAVU = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';

    protected function requireFont(string $path = self::DEJAVU): string
    {
        if (!is_file($path)) {
            $this->markTestSkipped("Font {$path} not available");
        }
        return $path;
    }

    /**
     * Validate the cross-reference table: every offset must point at the
     * matching "N 0 obj" header.
     */
    protected function assertValidPdf(string $pdf): void
    {
        $this->assertStringStartsWith('%PDF-1.7', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        $this->assertMatchesRegularExpression('/startxref\n(\d+)\n%%EOF\n$/', $pdf);
        preg_match('/startxref\n(\d+)\n%%EOF\n$/', $pdf, $m);
        $xref = (int) $m[1];
        $this->assertSame('xref', substr($pdf, $xref, 4));
        preg_match('/^xref\n0 (\d+)\n/', substr($pdf, $xref), $h);
        $count = (int) $h[1];
        $entries = substr($pdf, $xref + strlen($h[0]), $count * 20);
        for ($i = 1; $i < $count; $i++) {
            $offset = (int) substr($entries, $i * 20, 10);
            $this->assertSame("{$i} 0 obj", substr($pdf, $offset, strlen("{$i} 0 obj")), "xref entry {$i}");
        }
    }

    protected function pdftotext(string $pdf): ?string
    {
        if (trim((string) shell_exec('command -v pdftotext 2>/dev/null')) === '') {
            return null;
        }
        $file = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($file, $pdf);
        $text = shell_exec('pdftotext -layout ' . escapeshellarg($file) . ' - 2>/dev/null');
        unlink($file);
        return $text === null || $text === false ? null : $text;
    }

    /** Decompressed content of all streams, for searching operators. */
    protected function streams(string $pdf): string
    {
        $out = '';
        preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $m);
        foreach ($m[1] as $data) {
            $z = @gzuncompress($data);
            $out .= ($z === false ? $data : $z) . "\n";
        }
        return $out;
    }
}
