<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Writer;

/**
 * A PDF name object (/Name).
 */
final class PdfName
{
    public function __construct(public readonly string $name)
    {
    }

    public function __toString(): string
    {
        $out = '/';
        $len = strlen($this->name);
        for ($i = 0; $i < $len; $i++) {
            $c = $this->name[$i];
            $o = ord($c);
            if ($o < 33 || $o > 126 || strpbrk($c, '#()<>[]{}/%') !== false) {
                $out .= sprintf('#%02X', $o);
            } else {
                $out .= $c;
            }
        }
        return $out;
    }
}
