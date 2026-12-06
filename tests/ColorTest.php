<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Color;
use Callismart\PhpPdf\Exception\PdfException;
use PHPUnit\Framework\Attributes\DataProvider;

final class ColorTest extends TestCase
{
    /** @return iterable<array{string,string,float}> */
    public static function colors(): iterable
    {
        yield ['red', '#ff0000', 1.0];
        yield ['#0f0', '#00ff00', 1.0];
        yield ['#00f8', '#0000ff', 0.533];
        yield ['#11223380', '#112233', 0.502];
        yield ['rgb(255, 128, 0)', '#ff8000', 1.0];
        yield ['rgb(255 128 0 / 50%)', '#ff8000', 0.5];
        yield ['rgba(0,0,0,.25)', '#000000', 0.25];
        yield ['hsl(120, 100%, 50%)', '#00ff00', 1.0];
        yield ['hsl(0.5turn 100% 50%)', '#00ffff', 1.0];
        yield ['hwb(240 0% 0%)', '#0000ff', 1.0];
        yield ['rebeccapurple', '#663399', 1.0];
        yield ['transparent', '#000000', 0.0];
    }

    #[DataProvider('colors')]
    public function testParse(string $css, string $hex, float $alpha): void
    {
        $c = Color::parse($css);
        $this->assertNotNull($c);
        $this->assertSame($hex, $c->toHex());
        $this->assertEqualsWithDelta($alpha, $c->alpha, 0.01);
    }

    public function testCmykAndGray(): void
    {
        $this->assertSame('0 1 1 0 k', Color::parse('cmyk(0%, 100%, 100%, 0%)')->operator());
        $this->assertSame('0.5 G', Color::gray(0.5)->operator(true));
    }

    public function testInvalid(): void
    {
        $this->assertNull(Color::parse('notacolor'));
        $this->expectException(PdfException::class);
        Color::of('bogus');
    }
}
