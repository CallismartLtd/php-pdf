<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html\Layout;

use Callismart\PhpPdf\Font\FontFace;
use Callismart\PhpPdf\Font\FontManager;
use Callismart\PhpPdf\Html\Css\ComputedStyle;
use Callismart\PhpPdf\Html\Css\CssParser;
use Callismart\PhpPdf\Html\Css\StyleResolver;
use Callismart\PhpPdf\Html\Css\Value;
use Callismart\PhpPdf\Image\Image;

/**
 * Builds the box tree from the DOM and computed styles: generates
 * anonymous boxes, flattens inline content into atoms, creates list
 * markers, ::before/::after content and table structures.
 */
final class BoxBuilder
{
    private const BLOCK_DISPLAYS = [
        'block', 'list-item', 'table', 'flex', 'grid', 'flow-root', 'table-caption',
        'table-row-group', 'table-header-group', 'table-footer-group', 'table-row', 'table-cell',
        'table-column', 'table-column-group',
    ];

    /** @var \WeakMap<ComputedStyle,FontFace> */
    private \WeakMap $faces;
    /** @var array<string,list<FontFace>> */
    private array $fallbackCache = [];

    /** @var list<Box> */
    public array $runningElements = [];

    /**
     * @param \Closure(string): ?Image $imageLoader
     */
    public function __construct(
        private readonly StyleResolver $resolver,
        private readonly FontManager $fonts,
        private readonly \Closure $imageLoader,
    ) {
        $this->faces = new \WeakMap();
    }

    public function face(ComputedStyle $style): FontFace
    {
        return $this->faces[$style] ??= $this->fonts->resolve($style->fontFamilies(), $style->fontWeight(), $style->fontStyle());
    }

    /** @return list<FontFace> */
    private function fallbacks(ComputedStyle $style): array
    {
        $key = $style->fontWeight() . $style->fontStyle();
        return $this->fallbackCache[$key] ??= $this->fonts->fallbackFaces($style->fontWeight(), $style->fontStyle());
    }

    /** Build the root box for the <html> element. */
    public function buildRoot(\DOMElement $html): Box
    {
        $style = $this->resolver->compute($html, null, null, []);
        $root = new Box(Box::BLOCK, $style, $html);
        $this->applyCommon($root, $html, $style);
        $this->buildContainer($root, $html, $style);
        return $root;
    }

    /** Build a box for an element; null if it generates none. */
    public function buildElement(\DOMElement $el, ComputedStyle $style): ?Box
    {
        $display = $style->display();
        $tag = strtolower($el->nodeName);
        if ($display === 'none') {
            return null;
        }
        if ($tag === 'img' || $tag === 'image') {
            return $this->buildImage($el, $style);
        }
        if (in_array($tag, ['svg', 'video', 'iframe', 'canvas', 'object', 'embed', 'audio'], true)) {
            return null;
        }
        $kind = match ($display) {
            'flex', 'inline-flex' => Box::FLEX,
            'grid', 'inline-grid' => Box::GRID,
            'table', 'inline-table' => Box::TABLE,
            default => Box::BLOCK,
        };
        $box = new Box($kind, $style, $el);
        $this->applyCommon($box, $el, $style);
        $box->inline = in_array($display, ['inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'inline'], true);
        $box->listItem = $display === 'list-item';

        if ($tag === 'input' || $tag === 'select' || $tag === 'textarea') {
            $this->buildFormControl($box, $el, $style);
            return $box;
        }
        match ($kind) {
            Box::TABLE => $this->buildTable($box, $el, $style),
            Box::FLEX, Box::GRID => $this->buildItems($box, $el, $style),
            default => $this->buildContainer($box, $el, $style),
        };
        return $box;
    }

    private function applyCommon(Box $box, \DOMElement $el, ComputedStyle $style): void
    {
        $pos = strtolower($style->get('position'));
        if (str_starts_with($pos, 'running(')) {
            $box->running = trim(substr($pos, 8, -1));
        } else {
            $box->position = in_array($pos, ['absolute', 'fixed', 'relative', 'sticky'], true) ? ($pos === 'sticky' ? 'relative' : $pos) : 'static';
            $box->fixed = $pos === 'fixed';
        }
        $float = strtolower($style->get('float'));
        $box->float = in_array($float, ['left', 'right', 'inline-start', 'inline-end'], true)
            ? (in_array($float, ['right', 'inline-end'], true) ? 'right' : 'left') : 'none';
        $id = $el->getAttribute('id');
        if ($id === '' && strtolower($el->nodeName) === 'a') {
            $id = $el->getAttribute('name');
        }
        $box->id = $id !== '' ? $id : null;
        if (strtolower($el->nodeName) === 'a' && $el->hasAttribute('href')) {
            $box->href = $el->getAttribute('href');
        }
        if (preg_match('/^h([1-6])$/', strtolower($el->nodeName), $m)) {
            $box->headingLevel = (int) $m[1];
        }
    }

    // ------------------------------------------------------------------
    // Block containers & inline content
    // ------------------------------------------------------------------

    /**
     * Fill a block container with block children or inline atoms.
     */
    private function buildContainer(Box $box, \DOMElement $el, ComputedStyle $style): void
    {
        $acc = (object) ['blocks' => [], 'atoms' => [], 'space' => true, 'counter' => null];
        $tag = strtolower($el->nodeName);
        if ($tag === 'ol' || $tag === 'ul' || $tag === 'menu') {
            $acc->counter = $this->listStart($el);
        }
        if ($box->listItem && strtolower($style->get('list-style-position')) === 'inside') {
            $markerText = $this->markerText($style, $box->marker ?? '1.');
            $this->addText($acc, $markerText . ' ', $style, [], 'pre');
        }
        $this->pseudo($acc, $el, $style, 'before', []);
        $this->walk($acc, $el, $style, []);
        $this->pseudo($acc, $el, $style, 'after', []);

        if (!$acc->blocks) {
            $box->atoms = self::meaningful($acc->atoms) ? $acc->atoms : [];
            return;
        }
        $this->flush($acc, $style);
        $box->children = $acc->blocks;
    }

    private function listStart(\DOMElement $el): array
    {
        $count = 0;
        foreach ($el->childNodes as $c) {
            if ($c instanceof \DOMElement && strtolower($c->nodeName) === 'li') {
                $count++;
            }
        }
        $reversed = $el->hasAttribute('reversed');
        $start = $el->hasAttribute('start') ? (int) $el->getAttribute('start') : ($reversed ? $count : 1);
        return ['next' => $start, 'step' => $reversed ? -1 : 1];
    }

    /** @param list<InlineAtom> $atoms */
    private static function meaningful(array $atoms): bool
    {
        foreach ($atoms as $a) {
            if ($a->type !== InlineAtom::SPACE && $a->type !== InlineAtom::OPEN && $a->type !== InlineAtom::CLOSE) {
                return true;
            }
        }
        return false;
    }

    private function flush(object $acc, ComputedStyle $parentStyle): void
    {
        if (self::meaningful($acc->atoms)) {
            $anon = new Box(Box::BLOCK, $this->resolver->anonymous($parentStyle), null);
            $anon->anonymous = true;
            $anon->atoms = $acc->atoms;
            $acc->blocks[] = $anon;
        }
        $acc->atoms = [];
        $acc->space = true;
    }

    /** @param list<InlineSpan> $spans */
    private function walk(object $acc, \DOMElement $el, ComputedStyle $style, array $spans): void
    {
        foreach ($el->childNodes as $node) {
            if ($node instanceof \DOMText) {
                if ($node instanceof \DOMComment) {
                    continue;
                }
                $this->addText($acc, $node->nodeValue ?? '', $style, $spans, null);
                continue;
            }
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $cs = $this->resolver->compute($node, $style, null, $this->hints($node));
            $display = $cs->display();
            if ($display === 'none') {
                continue;
            }
            $tag = strtolower($node->nodeName);
            if ($tag === 'br') {
                $atom = new InlineAtom(InlineAtom::BREAK, $cs);
                $atom->spans = $spans;
                $this->metrics($atom, $cs);
                $acc->atoms[] = $atom;
                $acc->space = true;
                continue;
            }
            $pos = strtolower($cs->get('position'));
            $outOfFlow = in_array($pos, ['absolute', 'fixed'], true) || str_starts_with($pos, 'running(');
            $floated = !in_array(strtolower($cs->get('float')), ['none', ''], true);
            if ($display === 'contents') {
                $this->walk($acc, $node, $cs, $spans);
                continue;
            }
            if ($outOfFlow || $floated || in_array($display, self::BLOCK_DISPLAYS, true)) {
                $child = $this->buildElement($node, $cs);
                if ($child === null) {
                    continue;
                }
                if ($child->running !== null) {
                    $this->runningElements[] = $child;
                    continue;
                }
                if ($child->listItem) {
                    $acc->counter ??= ['next' => 1, 'step' => 1];
                    if ($node->hasAttribute('value')) {
                        $acc->counter['next'] = (int) $node->getAttribute('value');
                    }
                    $child->marker = $this->formatMarker($cs, $acc->counter['next']);
                    $acc->counter['next'] += $acc->counter['step'];
                    // Inside markers were not known when the children were built; rebuild.
                    if (strtolower($cs->get('list-style-position')) === 'inside' && $child->kind === Box::BLOCK) {
                        $child->children = [];
                        $child->atoms = null;
                        $this->buildContainer($child, $node, $cs);
                    }
                }
                if ($floated || $outOfFlow) {
                    // Floats and positioned boxes are block-level siblings of the inline run.
                    $this->flush($acc, $style);
                    $acc->blocks[] = $child;
                    continue;
                }
                $this->flush($acc, $style);
                $acc->blocks[] = $child;
                continue;
            }
            if ($display === 'inline' && !in_array($tag, ['img', 'input', 'select', 'textarea', 'button'], true)) {
                $span = $this->span($node, $cs);
                if ($span->startWidth() > 0) {
                    $open = new InlineAtom(InlineAtom::OPEN, $cs);
                    $open->span = $span;
                    $open->width = $span->startWidth();
                    $open->spans = [...$spans, $span];
                    $acc->atoms[] = $open;
                }
                $inner = [...$spans, $span];
                $this->pseudo($acc, $node, $cs, 'before', $inner);
                $this->walk($acc, $node, $cs, $inner);
                $this->pseudo($acc, $node, $cs, 'after', $inner);
                if ($span->endWidth() > 0) {
                    $close = new InlineAtom(InlineAtom::CLOSE, $cs);
                    $close->span = $span;
                    $close->width = $span->endWidth();
                    $close->spans = $inner;
                    $acc->atoms[] = $close;
                }
                continue;
            }
            // Atomic inline (inline-block, image, form control ...)
            $child = $this->buildElement($node, $cs);
            if ($child === null) {
                $alt = $node->getAttribute('alt');
                if ($tag === 'img' && $alt !== '') {
                    $this->addText($acc, $alt, $cs, $spans, null);
                }
                continue;
            }
            $child->inline = true;
            $atom = new InlineAtom(InlineAtom::ATOMIC, $cs);
            $atom->box = $child;
            $atom->spans = $spans;
            $atom->breakAfter = true;
            $acc->atoms[] = $atom;
            $acc->space = false;
        }
    }

    private function span(\DOMElement $el, ComputedStyle $cs): InlineSpan
    {
        $span = new InlineSpan($cs, $el);
        if (strtolower($el->nodeName) === 'a' && $el->hasAttribute('href')) {
            $span->href = $el->getAttribute('href');
        }
        $id = $el->getAttribute('id') ?: (strtolower($el->nodeName) === 'a' ? $el->getAttribute('name') : '');
        $span->id = $id !== '' ? $id : null;
        $sides = ['top', 'right', 'bottom', 'left'];
        foreach ($sides as $i => $side) {
            $span->padding[$i] = max(0, $cs->length("padding-{$side}", 0) ?? 0);
            $span->border[$i] = $cs->borderWidth($side);
        }
        $span->margin = [$cs->length('margin-left', 0) ?? 0, $cs->length('margin-right', 0) ?? 0];
        $bg = $cs->color('background-color');
        $span->decorated = ($bg !== null && !$bg->isTransparent()) || array_sum($span->border) > 0 || $cs->get('background-image') !== 'none';
        return $span;
    }

    /** @param list<InlineSpan> $spans */
    private function pseudo(object $acc, \DOMElement $el, ComputedStyle $style, string $which, array $spans): void
    {
        $ps = $this->resolver->compute($el, $style, $which);
        if ($ps === null) {
            return;
        }
        $content = trim($ps->get('content'));
        if ($content === '' || in_array(strtolower($content), ['none', 'normal'], true) || $ps->display() === 'none') {
            return;
        }
        $text = $this->contentText($content, $el);
        if ($text === '') {
            return;
        }
        $display = $ps->display();
        if (in_array($display, self::BLOCK_DISPLAYS, true) || $display === 'inline-block') {
            $box = new Box(Box::BLOCK, $ps, null);
            $box->inline = $display === 'inline-block';
            $inner = (object) ['blocks' => [], 'atoms' => [], 'space' => true, 'counter' => null];
            $this->addText($inner, $text, $ps, [], null);
            $box->atoms = $inner->atoms;
            if ($box->inline) {
                $atom = new InlineAtom(InlineAtom::ATOMIC, $ps);
                $atom->box = $box;
                $atom->spans = $spans;
                $acc->atoms[] = $atom;
                $acc->space = false;
            } else {
                $this->flush($acc, $style);
                $acc->blocks[] = $box;
            }
            return;
        }
        $span = $this->span($el, $ps);
        $span->href = null;
        $span->id = null;
        $inner = [...$spans, $span];
        if ($span->startWidth() > 0) {
            $open = new InlineAtom(InlineAtom::OPEN, $ps);
            $open->span = $span;
            $open->width = $span->startWidth();
            $open->spans = $inner;
            $acc->atoms[] = $open;
        }
        $this->addText($acc, $text, $ps, $inner, null);
        if ($span->endWidth() > 0) {
            $close = new InlineAtom(InlineAtom::CLOSE, $ps);
            $close->span = $span;
            $close->width = $span->endWidth();
            $close->spans = $inner;
            $acc->atoms[] = $close;
        }
    }

    /** Evaluate a CSS content value. */
    public function contentText(string $content, ?\DOMElement $el): string
    {
        $out = '';
        foreach (CssParser::splitWhitespace($content) as $tok) {
            $lt = strtolower($tok);
            if ($tok[0] === '"' || $tok[0] === "'") {
                $out .= Value::unquote($tok);
            } elseif (preg_match('/^attr\(\s*([\w-]+)\s*\)$/i', $tok, $m)) {
                $out .= $el?->getAttribute($m[1]) ?? '';
            } elseif (preg_match('/^counter\(\s*(page|pages)\s*(?:,\s*([\w-]+))?\)$/i', $tok, $m)) {
                $out .= '{{' . strtolower($m[1]) . (isset($m[2]) ? ':' . strtolower($m[2]) : '') . '}}';
            } elseif ($lt === 'open-quote') {
                $out .= "\u{201C}";
            } elseif ($lt === 'close-quote') {
                $out .= "\u{201D}";
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Text atoms
    // ------------------------------------------------------------------

    /**
     * @param list<InlineSpan> $spans
     */
    public function addText(object $acc, string $text, ComputedStyle $style, array $spans, ?string $forceWhiteSpace): void
    {
        $ws = $forceWhiteSpace ?? strtolower($style->get('white-space'));
        $preserveSpaces = in_array($ws, ['pre', 'pre-wrap', 'break-spaces'], true);
        $preserveNewlines = $preserveSpaces || $ws === 'pre-line';
        $wrap = !in_array($ws, ['nowrap', 'pre'], true);

        $text = str_replace(["\r\n", "\r", "\u{00AD}"], ["\n", "\n", ''], $text);
        $transform = strtolower($style->get('text-transform'));
        $text = match ($transform) {
            'uppercase' => mb_strtoupper($text),
            'lowercase' => mb_strtolower($text),
            'capitalize' => preg_replace_callback('/(^|[\s\-"(\[])(\p{Ll})/u', fn ($m) => $m[1] . mb_strtoupper($m[2]), $text) ?? $text,
            default => $text,
        };
        if ($preserveSpaces) {
            $text = str_replace("\t", '    ', $text);
        }

        $face = $this->face($style);
        $size = $style->fontSize;
        $ls = $style->letterSpacing();
        $wsExtra = $style->wordSpacing();
        $fallbacks = $this->fallbacks($style);

        $lines = $preserveNewlines ? explode("\n", $text) : [preg_replace('/\s+/u', ' ', $text) ?? $text];
        foreach ($lines as $li => $line) {
            if ($li > 0) {
                $br = new InlineAtom(InlineAtom::BREAK, $style);
                $br->spans = $spans;
                $this->metrics($br, $style);
                $acc->atoms[] = $br;
                $acc->space = true;
            }
            if (!$preserveSpaces) {
                $line = preg_replace('/[ \t\n\f]+/', ' ', $line) ?? $line;
            }
            // Tokenize into words and spaces
            preg_match_all('/( +)|([^ ]+)/u', $line, $m, PREG_SET_ORDER);
            foreach ($m as $tok) {
                if (($tok[1] ?? '') !== '') {
                    if (!$preserveSpaces) {
                        if ($acc->space) {
                            continue;
                        }
                        $spaces = ' ';
                    } else {
                        $spaces = $tok[1];
                    }
                    $atom = new InlineAtom(InlineAtom::SPACE, $style);
                    $atom->text = $spaces;
                    $atom->runs = [[$spaces, $face]];
                    $atom->width = $face->width($spaces, $size, $ls) + $wsExtra * strlen($spaces);
                    $atom->breakAfter = $wrap;
                    $atom->spans = $spans;
                    $this->metrics($atom, $style);
                    $acc->atoms[] = $atom;
                    $acc->space = !$preserveSpaces;
                    continue;
                }
                foreach ($this->segments($tok[2]) as [$word, $breakAfter]) {
                    $atom = new InlineAtom(InlineAtom::WORD, $style);
                    $atom->text = $word;
                    $atom->runs = $fallbacks ? self::splitRuns($word, $face, $fallbacks) : [[$word, $face]];
                    $w = 0;
                    foreach ($atom->runs as [$t, $f]) {
                        $w += $f->width($t, $size, $ls);
                    }
                    $atom->width = $w;
                    $atom->breakAfter = $breakAfter && $wrap;
                    $atom->spans = $spans;
                    $atom->dynamic = str_contains($word, '{{page');
                    if ($atom->dynamic) {
                        $atom->width = $face->width(preg_replace('/\{\{pages?(:[\w-]+)?\}\}/', '000', $word) ?? $word, $size, $ls);
                    }
                    $this->metrics($atom, $style);
                    $acc->atoms[] = $atom;
                    $acc->space = false;
                }
            }
        }
    }

    /**
     * Split a word at internal break opportunities (CJK characters,
     * hyphens, zero-width spaces).
     *
     * @return list<array{string,bool}> [text, break allowed after]
     */
    private function segments(string $word): array
    {
        if (!preg_match('/[\x{2E80}-\x{9FFF}\x{AC00}-\x{D7AF}\x{F900}-\x{FAFF}\x{FF00}-\x{FFEF}\x{200B}\-\/]/u', $word)) {
            return [[$word, false]];
        }
        $out = [];
        $buf = '';
        $chars = mb_str_split($word);
        $n = count($chars);
        foreach ($chars as $i => $ch) {
            $cp = mb_ord($ch);
            if ($cp === 0x200B) {
                if ($buf !== '') {
                    $out[] = [$buf, true];
                    $buf = '';
                }
                continue;
            }
            $cjk = ($cp >= 0x2E80 && $cp <= 0x9FFF) || ($cp >= 0xAC00 && $cp <= 0xD7AF) || ($cp >= 0xF900 && $cp <= 0xFAFF) || ($cp >= 0xFF00 && $cp <= 0xFFEF);
            if ($cjk) {
                if ($buf !== '') {
                    $out[] = [$buf, true];
                    $buf = '';
                }
                $out[] = [$ch, true];
                continue;
            }
            $buf .= $ch;
            if (($ch === '-' || $ch === '/') && $i > 0 && $i < $n - 1 && mb_strlen($buf) > 1) {
                $out[] = [$buf, true];
                $buf = '';
            }
        }
        if ($buf !== '') {
            $out[] = [$buf, false];
        } elseif ($out) {
            $out[count($out) - 1][1] = false;
        }
        return $out;
    }

    /**
     * @param list<FontFace> $fallbacks
     * @return list<array{string,FontFace}>
     */
    public static function splitRuns(string $text, FontFace $face, array $fallbacks): array
    {
        return \Callismart\PhpPdf\Page::splitByFont($text, $face, $fallbacks);
    }

    private function metrics(InlineAtom $atom, ComputedStyle $style): void
    {
        $face = $this->face($style);
        $size = $style->fontSize;
        $atom->ascent = $face->font->ascent() * $size / 1000;
        $atom->descent = -$face->font->descent() * $size / 1000;
    }

    /**
     * Replace {{page}} / {{pages}} placeholders in a (cloned) box with real
     * numbers and re-measure the affected words.
     */
    public function resolveDynamic(Box $box, int $page, int $total): void
    {
        foreach ($box->atoms ?? [] as $a) {
            if ($a->dynamic) {
                $a->text = self::substituteCounters($a->text, $page, $total);
                $face = $a->runs[0][1];
                $a->runs = [[$a->text, $face]];
                $a->width = $face->width($a->text, $a->style->fontSize, $a->style->letterSpacing());
                $a->dynamic = false;
            }
            if ($a->box !== null) {
                $this->resolveDynamic($a->box, $page, $total);
            }
        }
        foreach ($box->children as $c) {
            $this->resolveDynamic($c, $page, $total);
        }
    }

    public static function substituteCounters(string $text, int $page, int $total): string
    {
        return preg_replace_callback('/\{\{(page|pages)(?::([\w-]+))?\}\}/', function ($m) use ($page, $total) {
            $n = $m[1] === 'page' ? $page : $total;
            return match ($m[2] ?? '') {
                'lower-roman' => strtolower(self::roman($n)),
                'upper-roman' => self::roman($n),
                'lower-alpha', 'lower-latin' => self::alpha($n),
                'upper-alpha', 'upper-latin' => strtoupper(self::alpha($n)),
                'decimal-leading-zero' => sprintf('%02d', $n),
                default => (string) $n,
            };
        }, $text) ?? $text;
    }

    // ------------------------------------------------------------------
    // Lists
    // ------------------------------------------------------------------

    private function formatMarker(ComputedStyle $style, int $n): string
    {
        $type = strtolower($style->get('list-style-type'));
        if (str_starts_with($type, '"') || str_starts_with($type, "'")) {
            return 'text:' . Value::unquote($type);
        }
        return match ($type) {
            'none' => '',
            'disc', 'circle', 'square' => $type,
            'decimal-leading-zero' => sprintf('%02d.', $n),
            'lower-alpha', 'lower-latin' => self::alpha($n) . '.',
            'upper-alpha', 'upper-latin' => strtoupper(self::alpha($n)) . '.',
            'lower-roman' => strtolower(self::roman($n)) . '.',
            'upper-roman' => self::roman($n) . '.',
            'lower-greek' => (mb_chr(0x3B1 + (($n - 1) % 24)) ?: '') . '.',
            default => $n . '.',
        };
    }

    private function markerText(ComputedStyle $style, string $marker): string
    {
        return match ($marker) {
            'disc' => "\u{2022}",
            'circle' => "\u{25E6}",
            'square' => "\u{25AA}",
            '' => '',
            default => str_starts_with($marker, 'text:') ? substr($marker, 5) : $marker,
        };
    }

    private static function alpha(int $n): string
    {
        $s = '';
        while ($n > 0) {
            $n--;
            $s = chr(97 + $n % 26) . $s;
            $n = intdiv($n, 26);
        }
        return $s;
    }

    private static function roman(int $n): string
    {
        if ($n <= 0 || $n >= 4000) {
            return (string) $n;
        }
        $map = ['M' => 1000, 'CM' => 900, 'D' => 500, 'CD' => 400, 'C' => 100, 'XC' => 90, 'L' => 50, 'XL' => 40, 'X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1];
        $s = '';
        foreach ($map as $r => $v) {
            while ($n >= $v) {
                $s .= $r;
                $n -= $v;
            }
        }
        return $s;
    }

    // ------------------------------------------------------------------
    // Replaced elements & form controls
    // ------------------------------------------------------------------

    private function buildImage(\DOMElement $el, ComputedStyle $style): ?Box
    {
        $src = trim($el->getAttribute('src'));
        if ($src === '' && $el->hasAttribute('srcset')) {
            $src = trim(explode(' ', trim(explode(',', $el->getAttribute('srcset'))[0]))[0]);
        }
        $img = $src !== '' ? ($this->imageLoader)($src) : null;
        if ($img === null) {
            return null;
        }
        $box = new Box(Box::IMAGE, $style, $el);
        $this->applyCommon($box, $el, $style);
        $box->image = $img;
        $box->inline = !in_array($style->display(), self::BLOCK_DISPLAYS, true);
        return $box;
    }

    private function buildFormControl(Box $box, \DOMElement $el, ComputedStyle $style): void
    {
        $tag = strtolower($el->nodeName);
        $type = strtolower($el->getAttribute('type'));
        $acc = (object) ['blocks' => [], 'atoms' => [], 'space' => true, 'counter' => null];
        if ($tag === 'input' && in_array($type, ['checkbox', 'radio'], true)) {
            $text = $el->hasAttribute('checked') ? ($type === 'radio' ? "\u{25CF}" : "\u{2713}") : "\u{00A0}";
            $this->addText($acc, $text, $style, [], 'pre');
        } elseif ($tag === 'input' && $type === 'hidden') {
            $box->atoms = [];
            $box->style->props['display'] = 'none';
            return;
        } elseif ($tag === 'select') {
            $label = '';
            foreach ($el->getElementsByTagName('option') as $i => $opt) {
                if ($i === 0 || $opt->hasAttribute('selected')) {
                    $label = $opt->textContent;
                }
            }
            $this->addText($acc, $label . " \u{25BE}", $style, [], null);
        } elseif ($tag === 'textarea') {
            $this->addText($acc, $el->textContent, $style, [], 'pre-wrap');
        } else {
            $value = $el->getAttribute('value');
            if ($value === '' && in_array($type, ['submit', 'button', 'reset'], true)) {
                $value = ucfirst($type ?: 'submit');
            }
            $this->addText($acc, $value !== '' ? $value : ($el->getAttribute('placeholder') ?: "\u{00A0}"), $style, [], 'pre');
        }
        $box->atoms = $acc->atoms;
    }

    // ------------------------------------------------------------------
    // Flex / grid items
    // ------------------------------------------------------------------

    private function buildItems(Box $box, \DOMElement $el, ComputedStyle $style): void
    {
        $acc = (object) ['blocks' => [], 'atoms' => [], 'space' => true, 'counter' => null];
        $this->pseudo($acc, $el, $style, 'before', []);
        foreach ($el->childNodes as $node) {
            if ($node instanceof \DOMText && !$node instanceof \DOMComment) {
                $this->addText($acc, $node->nodeValue ?? '', $style, [], null);
                continue;
            }
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $cs = $this->resolver->compute($node, $style, null, $this->hints($node));
            if ($cs->display() === 'none') {
                continue;
            }
            $this->flush($acc, $style);
            $child = $this->buildElement($node, $cs);
            if ($child === null) {
                continue;
            }
            if ($child->running !== null) {
                $this->runningElements[] = $child;
                continue;
            }
            $child->inline = false; // flex/grid items are blockified
            $acc->blocks[] = $child;
        }
        $this->pseudo($acc, $el, $style, 'after', []);
        $this->flush($acc, $style);
        $box->children = $acc->blocks;
    }

    // ------------------------------------------------------------------
    // Tables
    // ------------------------------------------------------------------

    private function buildTable(Box $table, \DOMElement $el, ComputedStyle $style): void
    {
        $groups = [];
        $captions = [];
        $anon = null;
        foreach ($el->childNodes as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $cs = $this->resolver->compute($node, $style, null, $this->hints($node));
            $display = $cs->display();
            if ($display === 'none') {
                continue;
            }
            switch ($display) {
                case 'table-caption':
                    $cap = new Box(Box::CAPTION, $cs, $node);
                    $this->buildContainer($cap, $node, $cs);
                    $captions[] = $cap;
                    break;
                case 'table-column-group':
                case 'table-column':
                    $this->columnSpecs($table, $node, $cs);
                    break;
                case 'table-row-group':
                case 'table-header-group':
                case 'table-footer-group':
                    $g = new Box(Box::ROW_GROUP, $cs, $node);
                    $g->headerGroup = $display === 'table-header-group';
                    $g->footerGroup = $display === 'table-footer-group';
                    $this->buildRows($g, $node, $cs);
                    $groups[] = $g;
                    $anon = null;
                    break;
                case 'table-row':
                    if ($anon === null) {
                        $anon = new Box(Box::ROW_GROUP, $this->resolver->anonymous($style), null);
                        $anon->anonymous = true;
                        $groups[] = $anon;
                    }
                    $row = $this->buildRow($node, $cs);
                    if ($row !== null) {
                        $anon->children[] = $row;
                    }
                    break;
            }
        }
        // thead first, tfoot last
        usort($groups, fn (Box $a, Box $b) => ($b->headerGroup <=> $a->headerGroup) ?: ($a->footerGroup <=> $b->footerGroup));
        $table->children = [...$captions, ...$groups];
    }

    private function columnSpecs(Box $table, \DOMElement $node, ComputedStyle $cs): void
    {
        if (strtolower($node->nodeName) === 'colgroup') {
            $hasCols = false;
            foreach ($node->childNodes as $c) {
                if ($c instanceof \DOMElement && strtolower($c->nodeName) === 'col') {
                    $hasCols = true;
                    $this->columnSpecs($table, $c, $this->resolver->compute($c, $cs, null, $this->hints($c)));
                }
            }
            if ($hasCols) {
                return;
            }
        }
        $span = max(1, (int) ($node->getAttribute('span') ?: 1));
        $w = $cs->get('width');
        for ($i = 0; $i < $span; $i++) {
            $table->columnSpecs[] = $w === 'auto' ? null : $w;
        }
    }

    private function buildRows(Box $group, \DOMElement $el, ComputedStyle $style): void
    {
        foreach ($el->childNodes as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $cs = $this->resolver->compute($node, $style, null, $this->hints($node));
            if ($cs->display() === 'none') {
                continue;
            }
            $row = $this->buildRow($node, $cs);
            if ($row !== null) {
                $group->children[] = $row;
            }
        }
    }

    private function buildRow(\DOMElement $el, ComputedStyle $style): ?Box
    {
        $row = new Box(Box::ROW, $style, $el);
        foreach ($el->childNodes as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $cs = $this->resolver->compute($node, $style, null, $this->hints($node));
            if ($cs->display() === 'none') {
                continue;
            }
            $cell = new Box(Box::CELL, $cs, $node);
            $this->applyCommon($cell, $node, $cs);
            $cell->colspan = max(1, min(1000, (int) ($node->getAttribute('colspan') ?: 1)));
            $cell->rowspan = max(1, min(65534, (int) ($node->getAttribute('rowspan') ?: 1)));
            $this->buildContainer($cell, $node, $cs);
            $row->children[] = $cell;
        }
        return $row;
    }

    // ------------------------------------------------------------------
    // Presentational hints from legacy HTML attributes
    // ------------------------------------------------------------------

    /** @return list<array{string,string}> */
    public function hints(\DOMElement $el): array
    {
        $tag = strtolower($el->nodeName);
        $h = [];
        $len = function (string $v): ?string {
            $v = trim($v);
            if ($v === '') {
                return null;
            }
            if (preg_match('/^\d+(\.\d+)?$/', $v)) {
                return $v . 'px';
            }
            if (preg_match('/^\d+(\.\d+)?%$/', $v)) {
                return $v;
            }
            return null;
        };
        if (in_array($tag, ['img', 'table', 'td', 'th', 'col', 'colgroup', 'hr', 'canvas', 'video', 'iframe', 'input'], true)) {
            if ($el->hasAttribute('width') && ($w = $len($el->getAttribute('width'))) !== null) {
                $h[] = ['width', $w];
            }
            if ($el->hasAttribute('height') && ($v = $len($el->getAttribute('height'))) !== null && $tag !== 'col') {
                $h[] = ['height', $v];
            }
        }
        if ($el->hasAttribute('bgcolor')) {
            $h[] = ['background-color', $el->getAttribute('bgcolor')];
        }
        if ($el->hasAttribute('align')) {
            $a = strtolower($el->getAttribute('align'));
            if ($tag === 'table' || $tag === 'img') {
                if ($a === 'center' && $tag === 'table') {
                    $h[] = ['margin-left', 'auto'];
                    $h[] = ['margin-right', 'auto'];
                } elseif ($a === 'left' || $a === 'right') {
                    $h[] = ['float', $a];
                }
            } elseif (in_array($a, ['left', 'right', 'center', 'justify'], true)) {
                $h[] = ['text-align', $a];
            }
        }
        if ($el->hasAttribute('valign')) {
            $h[] = ['vertical-align', strtolower($el->getAttribute('valign'))];
        }
        if ($tag === 'table') {
            if ($el->hasAttribute('cellspacing') && ($v = $len($el->getAttribute('cellspacing'))) !== null) {
                $h[] = ['border-spacing', $v];
            }
            $border = $el->getAttribute('border');
            if ($border !== '' && (int) $border > 0) {
                $h[] = ['border', ((int) $border) . 'px outset #808080'];
            }
        }
        if ($tag === 'td' || $tag === 'th') {
            if ($el->hasAttribute('nowrap')) {
                $h[] = ['white-space', 'nowrap'];
            }
            $table = $el->parentNode;
            while ($table !== null && !($table instanceof \DOMElement && strtolower($table->nodeName) === 'table')) {
                $table = $table->parentNode;
            }
            if ($table instanceof \DOMElement) {
                if ($table->hasAttribute('cellpadding') && ($v = $len($table->getAttribute('cellpadding'))) !== null) {
                    $h[] = ['padding', $v];
                }
                $border = $table->getAttribute('border');
                if ($border !== '' && (int) $border > 0) {
                    $h[] = ['border', '1px inset #808080'];
                }
            }
        }
        if ($tag === 'font') {
            if ($el->hasAttribute('color')) {
                $h[] = ['color', $el->getAttribute('color')];
            }
            if ($el->hasAttribute('face')) {
                $h[] = ['font-family', $el->getAttribute('face')];
            }
            if ($el->hasAttribute('size')) {
                $sizes = [1 => 'x-small', 2 => 'small', 3 => 'medium', 4 => 'large', 5 => 'x-large', 6 => 'xx-large', 7 => 'xxx-large'];
                $h[] = ['font-size', $sizes[max(1, min(7, (int) $el->getAttribute('size')))]];
            }
        }
        if ($tag === 'body') {
            if ($el->hasAttribute('text')) {
                $h[] = ['color', $el->getAttribute('text')];
            }
        }
        if ($tag === 'hr') {
            if ($el->hasAttribute('color')) {
                $h[] = ['border-color', $el->getAttribute('color')];
            }
            if ($el->hasAttribute('size') && ($v = $len($el->getAttribute('size'))) !== null) {
                $h[] = ['border-width', '0'];
                $h[] = ['border-top-width', $v];
                $h[] = ['border-top-style', 'solid'];
            }
        }
        return $h;
    }
}
