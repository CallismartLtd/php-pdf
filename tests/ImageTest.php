<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Image\Image;
use Callismart\PhpPdf\Writer\ObjectStore;

final class ImageTest extends TestCase
{
    protected function setUp(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD is required to create test images');
        }
    }

    private function capture(callable $fn): string
    {
        ob_start();
        $fn();
        return (string) ob_get_clean();
    }

    public function testJpeg(): void
    {
        $gd = imagecreatetruecolor(40, 20);
        $data = $this->capture(fn () => imagejpeg($gd));
        $img = Image::fromString($data);
        $this->assertSame(40, $img->width);
        $this->assertSame(20, $img->height);
        $this->assertFalse($img->hasAlpha());
        $store = new ObjectStore();
        $ref = $img->embed($store);
        $this->assertStringContainsString('/DCTDecode', $store->output($ref, null));
    }

    public function testPngWithAlphaGetsSoftMask(): void
    {
        $gd = imagecreatetruecolor(10, 10);
        imagesavealpha($gd, true);
        imagefill($gd, 0, 0, imagecolorallocatealpha($gd, 255, 0, 0, 64));
        $img = Image::fromString($this->capture(fn () => imagepng($gd)));
        $this->assertTrue($img->hasAlpha());
        $store = new ObjectStore();
        $pdf = $store->output($img->embed($store), null);
        $this->assertStringContainsString('/SMask', $pdf);
    }

    public function testOpaquePngPassesThrough(): void
    {
        $gd = imagecreatetruecolor(10, 10);
        $img = Image::fromString($this->capture(fn () => imagepng($gd)));
        $store = new ObjectStore();
        $pdf = $store->output($img->embed($store), null);
        $this->assertStringContainsString('/Predictor 15', $pdf);
    }

    public function testPaletteAndGif(): void
    {
        $gd = imagecreate(8, 8);
        $bg = imagecolorallocate($gd, 255, 255, 255);
        imagecolorallocate($gd, 0, 0, 0);
        imagecolortransparent($gd, $bg);
        $png = Image::fromString($this->capture(fn () => imagepng($gd)));
        $this->assertTrue($png->hasAlpha());
        $gif = Image::fromString($this->capture(fn () => imagegif($gd)));
        $this->assertSame(8, $gif->width);
    }

    public function testDataUri(): void
    {
        $gd = imagecreatetruecolor(3, 2);
        $uri = 'data:image/png;base64,' . base64_encode($this->capture(fn () => imagepng($gd)));
        $this->assertSame(3, Image::fromDataUri($uri)->width);
    }

    public function testUnsupported(): void
    {
        $this->expectException(PdfException::class);
        Image::fromString('not an image');
    }
}
