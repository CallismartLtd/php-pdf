<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Font;

use Callismart\PhpPdf\Exception\PdfException;

/**
 * Big-endian reader over a binary string (as used by OpenType).
 */
final class BinaryReader
{
    private int $length;

    public function __construct(private readonly string $data, public int $pos = 0)
    {
        $this->length = strlen($data);
    }

    public function data(): string
    {
        return $this->data;
    }

    public function seek(int $pos): self
    {
        $this->pos = $pos;
        return $this;
    }

    public function skip(int $n): self
    {
        $this->pos += $n;
        return $this;
    }

    public function read(int $n): string
    {
        if ($this->pos + $n > $this->length) {
            throw new PdfException('Unexpected end of font data');
        }
        $s = substr($this->data, $this->pos, $n);
        $this->pos += $n;
        return $s;
    }

    public function u8(): int
    {
        return ord($this->read(1));
    }

    public function u16(): int
    {
        return unpack('n', $this->read(2))[1];
    }

    public function i16(): int
    {
        $v = $this->u16();
        return $v >= 0x8000 ? $v - 0x10000 : $v;
    }

    public function u32(): int
    {
        return unpack('N', $this->read(4))[1];
    }

    public function i32(): int
    {
        $v = $this->u32();
        return $v >= 0x80000000 ? $v - 0x100000000 : $v;
    }

    public function fixed(): float
    {
        return $this->i32() / 65536;
    }

    public function u16At(int $pos): int
    {
        return unpack('n', substr($this->data, $pos, 2))[1];
    }

    public function i16At(int $pos): int
    {
        $v = $this->u16At($pos);
        return $v >= 0x8000 ? $v - 0x10000 : $v;
    }

    public function u32At(int $pos): int
    {
        return unpack('N', substr($this->data, $pos, 4))[1];
    }
}
