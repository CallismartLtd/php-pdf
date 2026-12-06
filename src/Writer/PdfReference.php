<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Writer;

/**
 * An indirect object reference (n 0 R).
 */
final class PdfReference
{
    public function __construct(public readonly int $id)
    {
    }

    public function __toString(): string
    {
        return $this->id . ' 0 R';
    }
}
