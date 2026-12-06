<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Writer;

/**
 * A PDF string object.
 *
 * Text strings (the default) are encoded as PDFDocEncoding-compatible
 * literals when they are pure ASCII, and as UTF-16BE with a byte order
 * mark otherwise. Binary strings are written as hexadecimal.
 */
final class PdfString
{
    private function __construct(private readonly string $value, private readonly bool $binary)
    {
    }

    /** A human readable text string (UTF-8 input). */
    public static function text(string $utf8): self
    {
        return new self($utf8, false);
    }

    /** A byte string written as hex. */
    public static function binary(string $bytes): self
    {
        return new self($bytes, true);
    }

    public function __toString(): string
    {
        if ($this->binary) {
            return '<' . strtoupper(bin2hex($this->value)) . '>';
        }
        if (preg_match('/^[\x20-\x7E\r\n\t]*$/', $this->value)) {
            return '(' . self::escape($this->value) . ')';
        }
        $utf16 = mb_convert_encoding($this->value, 'UTF-16BE', 'UTF-8');
        return '<FEFF' . strtoupper(bin2hex($utf16)) . '>';
    }

    /** Escape bytes for use inside a literal string. */
    public static function escape(string $s): string
    {
        return strtr($s, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '\\r']);
    }
}
