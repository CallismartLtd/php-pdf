<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html\Layout;

/**
 * A laid out line: fragments positioned in flow coordinates.
 */
final class LineBox
{
    /** @var list<array{atom:InlineAtom,x:float,w:float,shift:float}> */
    public array $fragments = [];
    public float $height = 0;
    public float $baseline = 0;

    public function __construct(public float $x, public float $y, public float $width)
    {
    }
}
