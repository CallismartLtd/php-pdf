<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Writer;

use Callismart\PhpPdf\Exception\PdfException;

/**
 * Collects indirect objects and serializes a complete PDF file
 * (header, body, cross-reference table and trailer).
 */
final class ObjectStore
{
    /** @var array<int,string> */
    private array $objects = [];
    private int $next = 1;

    public function __construct(private readonly bool $compress = true)
    {
    }

    public function reserve(): PdfReference
    {
        return new PdfReference($this->next++);
    }

    /** Store any value as an indirect object. Returns its reference. */
    public function add(mixed $value, ?PdfReference $ref = null): PdfReference
    {
        $ref ??= $this->reserve();
        $this->objects[$ref->id] = Serializer::value($value);
        return $ref;
    }

    /**
     * Store a stream object.
     *
     * @param array<string,mixed> $dict extra dictionary entries
     * @param bool|null $compress override the store-wide compression flag;
     *                            pass false for data that is already encoded
     */
    public function addStream(string $data, array $dict = [], ?PdfReference $ref = null, ?bool $compress = null): PdfReference
    {
        $ref ??= $this->reserve();
        if (($compress ?? $this->compress) && !isset($dict['Filter'])) {
            $z = gzcompress($data, 6);
            if ($z !== false && strlen($z) < strlen($data)) {
                $data = $z;
                $dict['Filter'] = new PdfName('FlateDecode');
            }
        }
        $dict['Length'] = strlen($data);
        $this->objects[$ref->id] = Serializer::dict($dict) . "\nstream\n" . $data . "\nendstream";
        return $ref;
    }

    public function compressionEnabled(): bool
    {
        return $this->compress;
    }

    /**
     * Produce the final file.
     *
     * @param array<string,mixed> $trailerExtra
     */
    public function output(PdfReference $root, ?PdfReference $info, array $trailerExtra = [], string $version = '1.7'): string
    {
        $count = $this->next;
        $out = "%PDF-{$version}\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        for ($i = 1; $i < $count; $i++) {
            if (!isset($this->objects[$i])) {
                throw new PdfException("Object {$i} was reserved but never written");
            }
            $offsets[$i] = strlen($out);
            $out .= $i . " 0 obj\n" . $this->objects[$i] . "\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $out .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $trailer = ['Size' => $count, 'Root' => $root, 'Info' => $info] + $trailerExtra;
        $out .= "trailer\n" . Serializer::dict($trailer) . "\nstartxref\n{$xref}\n%%EOF\n";
        return $out;
    }
}
