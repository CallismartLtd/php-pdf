<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html\Css;

/**
 * A complex CSS selector (Selectors Level 4 subset) and its matcher.
 *
 * Supported: type, universal, #id, .class, attribute selectors
 * ([a], =, ~=, |=, ^=, $=, *=, with the "i" flag), combinators
 * (descendant, >, +, ~), structural pseudo-classes (:first-child,
 * :last-child, :only-child, :nth-child(), :nth-last-child(), the *-of-type
 * variants, :root, :empty), logical pseudo-classes (:not(), :is(),
 * :where(), :has() with simple arguments), :link/:any-link, :checked,
 * :disabled, :lang() and the ::before / ::after pseudo-elements.
 */
final class Selector
{
    /**
     * @param list<array{string,array<string,mixed>}> $parts [combinator, compound]
     */
    private function __construct(
        public readonly array $parts,
        public readonly int $specificity,
        public readonly ?string $pseudoElement,
        public readonly string $text,
    ) {
    }

    public static function parse(string $selector): ?self
    {
        $s = trim($selector);
        if ($s === '') {
            return null;
        }
        $parts = [];
        $len = strlen($s);
        $i = 0;
        $combinator = '';
        $pseudoElement = null;
        while ($i < $len) {
            // combinator / whitespace
            $ws = false;
            while ($i < $len && ctype_space($s[$i])) {
                $ws = true;
                $i++;
            }
            if ($i >= $len) {
                break;
            }
            if (in_array($s[$i], ['>', '+', '~'], true)) {
                $combinator = $s[$i];
                $i++;
                while ($i < $len && ctype_space($s[$i])) {
                    $i++;
                }
            } elseif ($ws && $parts) {
                $combinator = ' ';
            }
            if ($pseudoElement !== null) {
                return null; // nothing may follow a pseudo-element
            }
            $compound = ['tag' => null, 'id' => null, 'classes' => [], 'attrs' => [], 'pseudos' => []];
            $start = $i;
            while ($i < $len && !ctype_space($s[$i]) && !in_array($s[$i], ['>', '+', '~'], true)) {
                $c = $s[$i];
                if ($c === '*') {
                    $i++;
                } elseif ($c === '#' || $c === '.') {
                    $i++;
                    $name = self::ident($s, $i);
                    if ($name === '') {
                        return null;
                    }
                    if ($c === '#') {
                        $compound['id'] = $name;
                    } else {
                        $compound['classes'][] = $name;
                    }
                } elseif ($c === '[') {
                    $end = strpos($s, ']', $i);
                    if ($end === false) {
                        return null;
                    }
                    $attr = self::parseAttr(substr($s, $i + 1, $end - $i - 1));
                    if ($attr === null) {
                        return null;
                    }
                    $compound['attrs'][] = $attr;
                    $i = $end + 1;
                } elseif ($c === ':') {
                    $i++;
                    $isElement = false;
                    if ($i < $len && $s[$i] === ':') {
                        $isElement = true;
                        $i++;
                    }
                    $name = strtolower(self::ident($s, $i));
                    $arg = null;
                    if ($i < $len && $s[$i] === '(') {
                        $depth = 0;
                        $argStart = $i + 1;
                        for (; $i < $len; $i++) {
                            if ($s[$i] === '(') {
                                $depth++;
                            } elseif ($s[$i] === ')' && --$depth === 0) {
                                break;
                            }
                        }
                        $arg = trim(substr($s, $argStart, $i - $argStart));
                        $i++;
                    }
                    if ($isElement || in_array($name, ['before', 'after'], true)) {
                        if (!in_array($name, ['before', 'after', 'marker'], true)) {
                            return null;
                        }
                        $pseudoElement = $name;
                        continue;
                    }
                    if (in_array($name, ['not', 'is', 'where', 'matches', 'any', 'has'], true)) {
                        $list = [];
                        foreach (CssParser::splitTopLevel((string) $arg, ',') as $sub) {
                            $sub = trim($sub);
                            if ($name === 'has') {
                                $sub = ltrim($sub, '> ');
                            }
                            $sel = self::parse($sub);
                            if ($sel !== null) {
                                $list[] = $sel;
                            }
                        }
                        $compound['pseudos'][] = [$name, $list];
                    } else {
                        $compound['pseudos'][] = [$name, $arg];
                    }
                } else {
                    $name = self::ident($s, $i);
                    if ($name === '') {
                        return null;
                    }
                    $compound['tag'] = strtolower($name);
                }
            }
            if ($i === $start) {
                return null;
            }
            $parts[] = [$parts ? $combinator : '', $compound];
            $combinator = '';
        }
        if (!$parts) {
            return null;
        }
        return new self($parts, self::computeSpecificity($parts, $pseudoElement), $pseudoElement, $s);
    }

    private static function ident(string $s, int &$i): string
    {
        $start = $i;
        $len = strlen($s);
        while ($i < $len) {
            $c = $s[$i];
            if (ctype_alnum($c) || $c === '-' || $c === '_' || ord($c) > 127) {
                $i++;
            } elseif ($c === '\\' && $i + 1 < $len) {
                $i += 2;
            } else {
                break;
            }
        }
        return stripslashes(substr($s, $start, $i - $start));
    }

    /** @return array{string,?string,?string,bool}|null */
    private static function parseAttr(string $a): ?array
    {
        if (!preg_match('/^\s*([\w:-]+)\s*(?:([~|^$*]?=)\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s\]]+)))?\s*(i|s)?\s*$/i', $a, $m)) {
            return null;
        }
        $value = null;
        if (isset($m[2]) && $m[2] !== '') {
            $value = ($m[3] ?? '') !== '' ? $m[3] : ((($m[4] ?? '') !== '') ? $m[4] : ($m[5] ?? ''));
        }
        return [strtolower($m[1]), ($m[2] ?? '') ?: null, $value, strtolower($m[6] ?? '') === 'i'];
    }

    /** @param list<array{string,array<string,mixed>}> $parts */
    private static function computeSpecificity(array $parts, ?string $pseudoElement): int
    {
        $a = $b = $c = 0;
        foreach ($parts as [, $cp]) {
            if ($cp['id'] !== null) {
                $a++;
            }
            $b += count($cp['classes']) + count($cp['attrs']);
            if ($cp['tag'] !== null) {
                $c++;
            }
            foreach ($cp['pseudos'] as [$name, $arg]) {
                if ($name === 'where') {
                    continue;
                }
                if (in_array($name, ['not', 'is', 'matches', 'any', 'has'], true)) {
                    $max = 0;
                    foreach ($arg as $sel) {
                        $max = max($max, $sel->specificity);
                    }
                    $a += intdiv($max, 1000000);
                    $b += intdiv($max % 1000000, 1000);
                    $c += $max % 1000;
                    continue;
                }
                $b++;
            }
        }
        if ($pseudoElement !== null) {
            $c++;
        }
        return $a * 1000000 + $b * 1000 + $c;
    }

    /** Key used to index rules: "#id", ".class", "tag" or "*". */
    public function indexKey(): string
    {
        $cp = $this->parts[count($this->parts) - 1][1];
        if ($cp['id'] !== null) {
            return '#' . $cp['id'];
        }
        if ($cp['classes']) {
            return '.' . $cp['classes'][0];
        }
        return $cp['tag'] ?? '*';
    }

    public function matches(\DOMElement $el): bool
    {
        return $this->matchFrom($el, count($this->parts) - 1);
    }

    private function matchFrom(\DOMElement $el, int $idx): bool
    {
        [$combinator, $compound] = $this->parts[$idx];
        if (!self::matchCompound($el, $compound)) {
            return false;
        }
        if ($idx === 0) {
            return true;
        }
        switch ($combinator) {
            case '>':
                $p = $el->parentNode;
                return $p instanceof \DOMElement && $this->matchFrom($p, $idx - 1);
            case ' ':
                for ($p = $el->parentNode; $p instanceof \DOMElement; $p = $p->parentNode) {
                    if ($this->matchFrom($p, $idx - 1)) {
                        return true;
                    }
                }
                return false;
            case '+':
                $s = self::prevElement($el);
                return $s !== null && $this->matchFrom($s, $idx - 1);
            case '~':
                for ($s = self::prevElement($el); $s !== null; $s = self::prevElement($s)) {
                    if ($this->matchFrom($s, $idx - 1)) {
                        return true;
                    }
                }
                return false;
        }
        return false;
    }

    /** @param array<string,mixed> $cp */
    private static function matchCompound(\DOMElement $el, array $cp): bool
    {
        if ($cp['tag'] !== null && strtolower($el->localName ?? $el->nodeName) !== $cp['tag']) {
            return false;
        }
        if ($cp['id'] !== null && $el->getAttribute('id') !== $cp['id']) {
            return false;
        }
        if ($cp['classes']) {
            $classes = preg_split('/\s+/', trim($el->getAttribute('class'))) ?: [];
            foreach ($cp['classes'] as $c) {
                if (!in_array($c, $classes, true)) {
                    return false;
                }
            }
        }
        foreach ($cp['attrs'] as [$name, $op, $value, $ci]) {
            if (!$el->hasAttribute($name)) {
                return false;
            }
            if ($op === null) {
                continue;
            }
            $actual = $el->getAttribute($name);
            if ($ci) {
                $actual = strtolower($actual);
                $value = strtolower((string) $value);
            }
            $ok = match ($op) {
                '=' => $actual === $value,
                '~=' => in_array($value, preg_split('/\s+/', $actual) ?: [], true),
                '|=' => $actual === $value || str_starts_with($actual, $value . '-'),
                '^=' => $value !== '' && str_starts_with($actual, (string) $value),
                '$=' => $value !== '' && str_ends_with($actual, (string) $value),
                '*=' => $value !== '' && str_contains($actual, (string) $value),
                default => false,
            };
            if (!$ok) {
                return false;
            }
        }
        foreach ($cp['pseudos'] as [$name, $arg]) {
            if (!self::matchPseudo($el, $name, $arg)) {
                return false;
            }
        }
        return true;
    }

    private static function matchPseudo(\DOMElement $el, string $name, mixed $arg): bool
    {
        switch ($name) {
            case 'root':
                return !($el->parentNode instanceof \DOMElement);
            case 'first-child':
                return self::prevElement($el) === null;
            case 'last-child':
                return self::nextElement($el) === null;
            case 'only-child':
                return self::prevElement($el) === null && self::nextElement($el) === null;
            case 'first-of-type':
                return self::indexOf($el, true, false) === 1;
            case 'last-of-type':
                return self::indexOf($el, true, true) === 1;
            case 'only-of-type':
                return self::indexOf($el, true, false) === 1 && self::indexOf($el, true, true) === 1;
            case 'nth-child':
                return self::nth((string) $arg, self::indexOf($el, false, false));
            case 'nth-last-child':
                return self::nth((string) $arg, self::indexOf($el, false, true));
            case 'nth-of-type':
                return self::nth((string) $arg, self::indexOf($el, true, false));
            case 'nth-last-of-type':
                return self::nth((string) $arg, self::indexOf($el, true, true));
            case 'empty':
                foreach ($el->childNodes as $c) {
                    if ($c instanceof \DOMElement || ($c instanceof \DOMText && $c->nodeValue !== '')) {
                        return false;
                    }
                }
                return true;
            case 'not':
                foreach ($arg as $sel) {
                    if ($sel->matches($el)) {
                        return false;
                    }
                }
                return true;
            case 'is':
            case 'where':
            case 'matches':
            case 'any':
                foreach ($arg as $sel) {
                    if ($sel->matches($el)) {
                        return true;
                    }
                }
                return false;
            case 'has':
                foreach ($arg as $sel) {
                    foreach ($el->getElementsByTagName('*') as $d) {
                        if ($sel->matches($d)) {
                            return true;
                        }
                    }
                }
                return false;
            case 'link':
            case 'any-link':
                return strtolower($el->nodeName) === 'a' && $el->hasAttribute('href');
            case 'checked':
                return $el->hasAttribute('checked') || $el->hasAttribute('selected');
            case 'disabled':
                return $el->hasAttribute('disabled');
            case 'enabled':
                return !$el->hasAttribute('disabled');
            case 'lang':
                for ($n = $el; $n instanceof \DOMElement; $n = $n->parentNode) {
                    if ($n->hasAttribute('lang')) {
                        $l = strtolower($n->getAttribute('lang'));
                        $want = strtolower(trim((string) $arg, '"\' '));
                        return $l === $want || str_starts_with($l, $want . '-');
                    }
                }
                return false;
            default:
                return false; // :hover, :focus, :visited ... never match in print
        }
    }

    private static function nth(string $expr, int $index): bool
    {
        $expr = strtolower(str_replace(' ', '', $expr));
        if ($expr === 'odd') {
            return $index % 2 === 1;
        }
        if ($expr === 'even') {
            return $index % 2 === 0;
        }
        if (preg_match('/^([+-]?\d*)n([+-]\d+)?$/', $expr, $m)) {
            $a = $m[1] === '' || $m[1] === '+' ? 1 : ($m[1] === '-' ? -1 : (int) $m[1]);
            $b = (int) ($m[2] ?? 0);
            if ($a === 0) {
                return $index === $b;
            }
            $n = ($index - $b) / $a;
            return $n >= 0 && floor($n) == $n;
        }
        return is_numeric($expr) && (int) $expr === $index;
    }

    private static function indexOf(\DOMElement $el, bool $ofType, bool $fromEnd): int
    {
        $i = 1;
        $name = $el->nodeName;
        for ($s = $fromEnd ? self::nextElement($el) : self::prevElement($el); $s !== null; $s = $fromEnd ? self::nextElement($s) : self::prevElement($s)) {
            if (!$ofType || $s->nodeName === $name) {
                $i++;
            }
        }
        return $i;
    }

    public static function prevElement(\DOMNode $n): ?\DOMElement
    {
        for ($s = $n->previousSibling; $s !== null; $s = $s->previousSibling) {
            if ($s instanceof \DOMElement) {
                return $s;
            }
        }
        return null;
    }

    public static function nextElement(\DOMNode $n): ?\DOMElement
    {
        for ($s = $n->nextSibling; $s !== null; $s = $s->nextSibling) {
            if ($s instanceof \DOMElement) {
                return $s;
            }
        }
        return null;
    }
}
