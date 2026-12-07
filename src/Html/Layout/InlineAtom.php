<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Html\Layout;

use Callismart\PhpPdf\Font\FontFace;
use Callismart\PhpPdf\Html\Css\ComputedStyle;

/**
 * The smallest unit of inline layout: a word, a space, a forced break,
 * an atomic inline box, or the start/end edge of an inline element.
 */
final class InlineAtom {
	public const WORD = 1;
	public const SPACE = 2;
	public const BREAK = 3;
	public const ATOMIC = 4;
	public const OPEN = 5;
	public const CLOSE = 6;

	public string $text = '';
	/** @var list<array{string,FontFace}> text runs split by font */
	public array $runs = [];
	public float $width = 0;
	/** Break opportunity after this atom. */
	public bool $breakAfter = false;
	/** @var list<InlineSpan> enclosing inline elements, outermost first */
	public array $spans = [];
	public ?Box $box = null;
	public ?InlineSpan $span = null;
	/** Vertical metrics (points) relative to the baseline. */
	public float $ascent = 0;
	public float $descent = 0;
	/** Placeholder like {{page}} to replace at paint time. */
	public bool $dynamic = false;
	/** Bidi embedding level: odd levels are drawn right to left. */
	public int $level = 0;
	/** Directional formatting characters an inline element opens or closes (unicode-bidi). */
	public string $bidi = '';

	public function __construct( public readonly int $type, public readonly ComputedStyle $style ) {}
}
