<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html\Layout;

use Callismart\PhpPdf\Html\Css\ComputedStyle;

/**
 * An inline element (span, a, strong ...) whose box decorations are
 * painted around the fragments it contains on each line.
 */
final class InlineSpan
{
    public ?string $href = null;
    public ?string $id = null;
    public bool $decorated = false;
    /** @var array{float,float,float,float} padding t,r,b,l */
    public array $padding = [0, 0, 0, 0];
    /** @var array{float,float,float,float} border t,r,b,l */
    public array $border = [0, 0, 0, 0];
    /** @var array{float,float} margin left, right */
    public array $margin = [0, 0];

    public function __construct(public readonly ComputedStyle $style, public readonly ?\DOMElement $element = null)
    {
    }

    public function startWidth(): float
    {
        return $this->margin[0] + $this->border[3] + $this->padding[3];
    }

    public function endWidth(): float
    {
        return $this->margin[1] + $this->border[1] + $this->padding[1];
    }
}
