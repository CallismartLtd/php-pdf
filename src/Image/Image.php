<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Image;

use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Writer\ObjectStore;
use Callismart\PhpPdf\Writer\PdfName;
use Callismart\PhpPdf\Writer\PdfRaw;
use Callismart\PhpPdf\Writer\PdfReference;
use Callismart\PhpPdf\Writer\PdfString;

/**
 * A raster image ready to be placed into a PDF.
 *
 * JPEG data is embedded untouched (DCTDecode). PNG is parsed natively,
 * including transparency (alpha channel, tRNS and palettes). GIF, WebP and
 * BMP are converted through ext-gd when available.
 */
final class Image
{
    /** @var array<string,mixed> */
    private array $dict = [];
    private string $data = '';
    private ?string $smask = null;
    /** @var array<string,mixed> */
    private array $smaskDict = [];
    private bool $compressData = false;

    private function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly string $hash,
    ) {
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new PdfException("Image '{$path}' is not readable");
        }
        return self::fromString((string) file_get_contents($path));
    }

    /** Decode a data: URI (base64 or percent-encoded). */
    public static function fromDataUri(string $uri): self
    {
        if (!preg_match('#^data:([^;,]*)((?:;[^;,]*)*),(.*)$#s', $uri, $m)) {
            throw new PdfException('Malformed data URI');
        }
        $data = str_contains($m[2], ';base64') ? base64_decode(preg_replace('/\s+/', '', $m[3]) ?? '', true) : rawurldecode($m[3]);
        if ($data === false) {
            throw new PdfException('Invalid base64 data in data URI');
        }
        return self::fromString($data);
    }

    public static function fromString(string $data): self
    {
        return match (true) {
            str_starts_with($data, "\xFF\xD8") => self::jpeg($data),
            str_starts_with($data, "\x89PNG\r\n\x1A\n") => self::png($data),
            str_starts_with($data, 'GIF8'), str_starts_with($data, 'BM'),
            str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP' => self::viaGd($data),
            str_contains(substr($data, 0, 512), '<svg') => throw new PdfException('SVG images are not supported yet; rasterize them to PNG first'),
            default => throw new PdfException('Unsupported image format'),
        };
    }

    // ------------------------------------------------------------------
    // JPEG
    // ------------------------------------------------------------------

    private static function jpeg(string $data): self
    {
        $len = strlen($data);
        $pos = 2;
        $adobe = false;
        $info = null;
        while ($pos + 4 <= $len) {
            if ($data[$pos] !== "\xFF") {
                $pos++;
                continue;
            }
            $marker = ord($data[$pos + 1]);
            if ($marker === 0xD8 || ($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01 || $marker === 0xFF) {
                $pos += $marker === 0xFF ? 1 : 2;
                continue;
            }
            $segLen = unpack('n', substr($data, $pos + 2, 2))[1];
            if ($marker === 0xEE && substr($data, $pos + 4, 5) === 'Adobe') {
                $adobe = true;
            }
            if (in_array($marker, [0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF], true)) {
                $bits = ord($data[$pos + 4]);
                $h = unpack('n', substr($data, $pos + 5, 2))[1];
                $w = unpack('n', substr($data, $pos + 7, 2))[1];
                $comps = ord($data[$pos + 9]);
                $info = [$w, $h, $bits, $comps];
            }
            if ($marker === 0xDA) {
                break;
            }
            $pos += 2 + $segLen;
        }
        if ($info === null) {
            throw new PdfException('Invalid JPEG: no frame header found');
        }
        [$w, $h, $bits, $comps] = $info;
        $img = new self($w, $h, md5($data));
        $img->data = $data;
        $img->dict = [
            'Type' => 'XObject', 'Subtype' => 'Image', 'Width' => $w, 'Height' => $h,
            'ColorSpace' => match ($comps) { 1 => 'DeviceGray', 4 => 'DeviceCMYK', default => 'DeviceRGB' },
            'BitsPerComponent' => $bits, 'Filter' => 'DCTDecode',
        ];
        if ($comps === 4 && $adobe) {
            $img->dict['Decode'] = [1, 0, 1, 0, 1, 0, 1, 0];
        }
        return $img;
    }

    // ------------------------------------------------------------------
    // PNG
    // ------------------------------------------------------------------

    private static function png(string $data): self
    {
        $pos = 8;
        $len = strlen($data);
        $ihdr = null;
        $idat = '';
        $palette = '';
        $trns = null;
        while ($pos + 8 <= $len) {
            $clen = unpack('N', substr($data, $pos, 4))[1];
            $type = substr($data, $pos + 4, 4);
            $chunk = substr($data, $pos + 8, $clen);
            $pos += 12 + $clen;
            switch ($type) {
                case 'IHDR':
                    $ihdr = unpack('Nwidth/Nheight/Cdepth/Ccolor/Ccompression/Cfilter/Cinterlace', $chunk);
                    break;
                case 'PLTE':
                    $palette = $chunk;
                    break;
                case 'tRNS':
                    $trns = $chunk;
                    break;
                case 'IDAT':
                    $idat .= $chunk;
                    break;
                case 'IEND':
                    break 2;
            }
        }
        if ($ihdr === null || $idat === '') {
            throw new PdfException('Invalid PNG image');
        }
        if ($ihdr['interlace'] !== 0) {
            return self::viaGd($data);
        }
        $w = $ihdr['width'];
        $h = $ihdr['height'];
        $depth = $ihdr['depth'];
        $color = $ihdr['color'];
        $img = new self($w, $h, md5($data));
        $channels = match ($color) { 0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4, default => throw new PdfException('Unknown PNG colour type') };
        $cs = match ($color) {
            0, 4 => new PdfName('DeviceGray'),
            3 => [new PdfName('Indexed'), new PdfName('DeviceRGB'), intdiv(strlen($palette), 3) - 1, PdfString::binary($palette)],
            default => new PdfName('DeviceRGB'),
        };
        $base = ['Type' => 'XObject', 'Subtype' => 'Image', 'Width' => $w, 'Height' => $h, 'ColorSpace' => $cs, 'BitsPerComponent' => $depth];

        $hasAlphaChannel = $color === 4 || $color === 6;
        $paletteAlpha = $color === 3 && $trns !== null && trim($trns, "\xFF") !== '';

        if (!$hasAlphaChannel && !$paletteAlpha) {
            // Pass the compressed data straight through using PNG predictors.
            $img->data = $idat;
            $img->dict = $base + [
                'Filter' => 'FlateDecode',
                'DecodeParms' => ['Predictor' => 15, 'Colors' => $channels, 'BitsPerComponent' => $depth, 'Columns' => $w],
            ];
            if ($trns !== null && $color === 0 && strlen($trns) >= 2) {
                $g = unpack('n', $trns)[1];
                $img->dict['Mask'] = [$g, $g];
            } elseif ($trns !== null && $color === 2 && strlen($trns) >= 6) {
                $v = unpack('n3', $trns);
                $img->dict['Mask'] = [$v[1], $v[1], $v[2], $v[2], $v[3], $v[3]];
            }
            return $img;
        }

        $raw = @gzuncompress($idat);
        if ($raw === false) {
            throw new PdfException('Corrupt PNG image data');
        }
        $bitsPerPixel = $channels * $depth;
        $rowBytes = (int) ceil($w * $bitsPerPixel / 8);
        $bpp = max(1, intdiv($bitsPerPixel, 8));
        $rows = self::unfilter($raw, $h, $rowBytes, $bpp);

        if ($paletteAlpha) {
            $alphaTable = array_values(unpack('C*', $trns));
            $alpha = '';
            $perByte = intdiv(8, $depth);
            $mask = (1 << $depth) - 1;
            foreach ($rows as $row) {
                for ($x = 0; $x < $w; $x++) {
                    $byte = ord($row[intdiv($x, $perByte)]);
                    $shift = 8 - $depth * (($x % $perByte) + 1);
                    $idx = ($byte >> $shift) & $mask;
                    $alpha .= chr($alphaTable[$idx] ?? 255);
                }
            }
            $img->data = implode('', $rows);
            $img->compressData = true;
            $img->dict = $base;
            $img->smask = $alpha;
            $img->smaskDict = ['BitsPerComponent' => 8];
            return $img;
        }

        // Split colour and alpha samples.
        $sample = intdiv($depth, 8);
        $colorBytes = ($channels - 1) * $sample;
        $pixelBytes = $channels * $sample;
        $colorData = '';
        $alphaData = '';
        foreach ($rows as $row) {
            if ($sample === 1 && $channels === 4) {
                // Fast path for 8-bit RGBA
                $c = '';
                $a = '';
                for ($i = 0, $n = strlen($row); $i < $n; $i += 4) {
                    $c .= substr($row, $i, 3);
                    $a .= $row[$i + 3];
                }
                $colorData .= $c;
                $alphaData .= $a;
                continue;
            }
            for ($i = 0, $n = strlen($row); $i < $n; $i += $pixelBytes) {
                $colorData .= substr($row, $i, $colorBytes);
                $alphaData .= substr($row, $i + $colorBytes, $sample);
            }
        }
        $img->data = $colorData;
        $img->compressData = true;
        $img->dict = $base;
        $img->smask = $alphaData;
        $img->smaskDict = ['BitsPerComponent' => $depth];
        return $img;
    }

    /** @return list<string> unfiltered scanlines */
    private static function unfilter(string $raw, int $h, int $rowBytes, int $bpp): array
    {
        $rows = [];
        $prev = array_fill(0, $rowBytes, 0);
        $pos = 0;
        for ($y = 0; $y < $h; $y++) {
            $filter = ord($raw[$pos]);
            $line = array_values(unpack('C*', substr($raw, $pos + 1, $rowBytes)) ?: []);
            $pos += $rowBytes + 1;
            switch ($filter) {
                case 1:
                    for ($i = $bpp; $i < $rowBytes; $i++) {
                        $line[$i] = ($line[$i] + $line[$i - $bpp]) & 0xFF;
                    }
                    break;
                case 2:
                    for ($i = 0; $i < $rowBytes; $i++) {
                        $line[$i] = ($line[$i] + $prev[$i]) & 0xFF;
                    }
                    break;
                case 3:
                    for ($i = 0; $i < $rowBytes; $i++) {
                        $left = $i >= $bpp ? $line[$i - $bpp] : 0;
                        $line[$i] = ($line[$i] + (($left + $prev[$i]) >> 1)) & 0xFF;
                    }
                    break;
                case 4:
                    for ($i = 0; $i < $rowBytes; $i++) {
                        $a = $i >= $bpp ? $line[$i - $bpp] : 0;
                        $b = $prev[$i];
                        $c = $i >= $bpp ? $prev[$i - $bpp] : 0;
                        $p = $a + $b - $c;
                        $pa = abs($p - $a);
                        $pb = abs($p - $b);
                        $pc = abs($p - $c);
                        $pred = ($pa <= $pb && $pa <= $pc) ? $a : ($pb <= $pc ? $b : $c);
                        $line[$i] = ($line[$i] + $pred) & 0xFF;
                    }
                    break;
            }
            $rows[] = pack('C*', ...$line);
            $prev = $line;
        }
        return $rows;
    }

    private static function viaGd(string $data): self
    {
        if (!function_exists('imagecreatefromstring')) {
            throw new PdfException('This image format requires the GD extension');
        }
        $gd = @imagecreatefromstring($data);
        if ($gd === false) {
            throw new PdfException('Could not decode image');
        }
        imagesavealpha($gd, true);
        imageinterlace($gd, false);
        ob_start();
        imagepng($gd);
        $png = (string) ob_get_clean();
        imagedestroy($gd);
        return self::png($png);
    }

    // ------------------------------------------------------------------

    public function hasAlpha(): bool
    {
        return $this->smask !== null;
    }

    public function embed(ObjectStore $store, ?PdfReference $ref = null): PdfReference
    {
        $dict = $this->dict;
        if ($this->smask !== null) {
            $dict['SMask'] = $store->addStream($this->smask, [
                'Type' => 'XObject', 'Subtype' => 'Image', 'Width' => $this->width, 'Height' => $this->height,
                'ColorSpace' => 'DeviceGray',
            ] + $this->smaskDict, compress: true);
        }
        if ($this->compressData) {
            return $store->addStream($this->data, $dict, $ref, compress: true);
        }
        return $store->addStream($this->data, $dict, $ref, compress: false);
    }
}
