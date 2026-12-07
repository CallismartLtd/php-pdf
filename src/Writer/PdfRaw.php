<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Writer;

/**
 * Pre-serialized PDF syntax, written verbatim.
 */
final class PdfRaw
{
    public function __construct(public readonly string $value)
    {
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
