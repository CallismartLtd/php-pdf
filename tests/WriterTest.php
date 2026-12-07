<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Writer\ObjectStore;
use Callismart\PhpPdf\Writer\PdfName;
use Callismart\PhpPdf\Writer\PdfReference;
use Callismart\PhpPdf\Writer\PdfString;
use Callismart\PhpPdf\Writer\Serializer;

final class WriterTest extends TestCase
{
    public function testNumbers(): void
    {
        $this->assertSame('1.5', Serializer::number(1.5));
        $this->assertSame('0', Serializer::number(-0.00001));
        $this->assertSame('12', Serializer::number(12.0));
        $this->assertSame('0.3333', Serializer::number(1 / 3));
        $this->assertSame('7', Serializer::number(7));
    }

    public function testNamesAreEscaped(): void
    {
        $this->assertSame('/A#20B', (string) new PdfName('A B'));
        $this->assertSame('/Type', (string) new PdfName('Type'));
        $this->assertSame('/a#2Fb', (string) new PdfName('a/b'));
    }

    public function testStrings(): void
    {
        $this->assertSame('(a\\(b\\)c)', (string) PdfString::text('a(b)c'));
        $this->assertSame('<FEFF00E9>', (string) PdfString::text('é'));
        $this->assertSame('<00FF>', (string) PdfString::binary("\x00\xFF"));
    }

    public function testDictionariesAndArrays(): void
    {
        $out = Serializer::value(['Type' => 'Page', 'Kids' => [new PdfReference(3), 1, 2.5, true], 'Skip' => null]);
        $this->assertSame('<</Type /Page/Kids [3 0 R 1 2.5 true]>>', $out);
    }

    public function testObjectStoreOutput(): void
    {
        $store = new ObjectStore(true);
        $root = $store->reserve();
        $stream = $store->addStream(str_repeat('0 0 m 10 10 l S ', 50));
        $store->add(['Type' => 'Catalog', 'S' => $stream], $root);
        $pdf = $store->output($root, null);
        $this->assertValidPdf($pdf);
        $this->assertStringContainsString('/Filter /FlateDecode', $pdf);
    }
}
