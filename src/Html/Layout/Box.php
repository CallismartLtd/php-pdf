<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html\Layout;

use Callismart\PhpPdf\Html\Css\ComputedStyle;
use Callismart\PhpPdf\Image\Image;

/**
 * A box in the layout tree. Geometry is in points in "flow" coordinates:
 * x from the left edge of the page content area, y from the top of the
 * first page's content area across all pages.
 */
final class Box
{
    public const BLOCK = 'block';
    public const FLEX = 'flex';
    public const GRID = 'grid';
    public const TABLE = 'table';
    public const ROW_GROUP = 'row-group';
    public const ROW = 'row';
    public const CELL = 'cell';
    public const IMAGE = 'image';
    public const CAPTION = 'caption';

    /** @var list<Box> block-level children (or table parts, flex/grid items) */
    public array $children = [];
    /** @var list<InlineAtom>|null inline content when this box holds an inline formatting context */
    public ?array $atoms = null;
    /** @var list<LineBox> */
    public array $lines = [];

    public ?Image $image = null;
    public bool $inline = false;
    public bool $anonymous = false;
    public bool $listItem = false;
    public ?string $marker = null;
    public string $float = 'none';
    public string $position = 'static';
    public ?string $id = null;
    public ?string $href = null;
    public int $headingLevel = 0;
    public int $colspan = 1;
    public int $rowspan = 1;
    public bool $headerGroup = false;
    public bool $footerGroup = false;
    /** @var list<float|string|null> table column width specs */
    public array $columnSpecs = [];
    /** Repeated table headers placed on later pages. @var list<Box> */
    public array $repeated = [];
    /** Running element name (position: running(name)). */
    public ?string $running = null;
    public bool $fixed = false;

    // Geometry (border box)
    public float $x = 0;
    public float $y = 0;
    public float $w = 0;
    public float $h = 0;
    /** @var array{float,float,float,float} */
    public array $margin = [0, 0, 0, 0];
    /** @var array{float,float,float,float} */
    public array $border = [0, 0, 0, 0];
    /** @var array{float,float,float,float} */
    public array $padding = [0, 0, 0, 0];
    /** Distance from the border-box top to the first / last baseline. */
    public ?float $firstBaseline = null;
    public ?float $lastBaseline = null;
    /** Vertical paint extent including descendants. */
    public float $minY = 0;
    public float $maxY = 0;
    /** Forced height for stretched flex/grid items and table cells. */
    public ?float $forcedHeight = null;
    public ?float $forcedWidth = null;
    public float $offsetX = 0;
    public float $offsetY = 0;
    /** Margins after collapsing with descendants. */
    public float $collapsedTop = 0;
    public float $collapsedBottom = 0;
    /** Static position for absolutely positioned boxes. @var array{float,float}|null */
    public ?array $staticPosition = null;
    /** @var list<Box> absolutely positioned descendants using this box as containing block */
    public array $absolutes = [];

    public function __construct(
        public string $kind,
        public ComputedStyle $style,
        public readonly ?\DOMElement $element = null,
    ) {
    }

    public function tag(): string
    {
        return $this->element !== null ? strtolower($this->element->nodeName) : '';
    }

    public function contentX(): float
    {
        return $this->x + $this->border[3] + $this->padding[3];
    }

    public function contentY(): float
    {
        return $this->y + $this->border[0] + $this->padding[0];
    }

    public function contentWidth(): float
    {
        return max(0, $this->w - $this->border[1] - $this->border[3] - $this->padding[1] - $this->padding[3]);
    }

    public function contentHeight(): float
    {
        return max(0, $this->h - $this->border[0] - $this->border[2] - $this->padding[0] - $this->padding[2]);
    }

    public function horizontalExtras(): float
    {
        return $this->border[1] + $this->border[3] + $this->padding[1] + $this->padding[3];
    }

    public function verticalExtras(): float
    {
        return $this->border[0] + $this->border[2] + $this->padding[0] + $this->padding[2];
    }

    public function isOutOfFlow(): bool
    {
        return $this->position === 'absolute' || $this->position === 'fixed' || $this->running !== null;
    }

    public function isFloat(): bool
    {
        return $this->float !== 'none' && !$this->isOutOfFlow();
    }

    /** Move the box and all its content. */
    public function shift(float $dx, float $dy): void
    {
        $this->x += $dx;
        $this->y += $dy;
        $this->minY += $dy;
        $this->maxY += $dy;
        foreach ($this->lines as $line) {
            $line->x += $dx;
            $line->y += $dy;
            $line->baseline += $dy;
            foreach ($line->fragments as &$f) {
                $f['x'] += $dx;
                if ($f['atom']->box !== null) {
                    $f['atom']->box->shift($dx, $dy);
                }
            }
            unset($f);
        }
        foreach ($this->children as $c) {
            $c->shift($dx, $dy);
        }
        foreach ($this->repeated as $c) {
            $c->shift($dx, $dy);
        }
    }

    /** Deep copy (used to repeat table headers). */
    public function deepClone(): self
    {
        $c = clone $this;
        $c->children = array_map(fn (Box $b) => $b->deepClone(), $this->children);
        if ($this->atoms !== null) {
            $c->atoms = array_map(function (InlineAtom $a) {
                $n = clone $a;
                if ($a->box !== null) {
                    $n->box = $a->box->deepClone();
                }
                return $n;
            }, $this->atoms);
        }
        $c->lines = [];
        $c->repeated = [];
        return $c;
    }
}
