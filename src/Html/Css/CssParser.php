<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html\Css;

/**
 * A forgiving CSS parser.
 *
 * Supports style rules, @media (evaluated for the "print" medium by
 * default), @supports and @layer (contents always applied), @font-face,
 * @page with margin boxes (@top-center ...), and @import of local files
 * through a callback. Invalid constructs are skipped like browsers do.
 */
final class CssParser
{
    private static int $order = 0;

    /**
     * @param \Closure(string $url): ?string|null $importer returns CSS for an @import url
     */
    public function __construct(
        private readonly string $medium = 'print',
        private readonly ?\Closure $importer = null,
        private readonly float $viewportWidth = 595.0,
        private readonly float $viewportHeight = 842.0,
    ) {
    }

    public function parse(string $css): Stylesheet
    {
        $sheet = new Stylesheet();
        $css = preg_replace('#/\*.*?\*/#s', '', $css) ?? $css;
        $css = str_replace(['<!--', '-->'], '', $css);
        $this->parseBlock($css, $sheet);
        return $sheet;
    }

    private function parseBlock(string $css, Stylesheet $sheet): void
    {
        $len = strlen($css);
        $i = 0;
        while ($i < $len) {
            // Read a prelude up to '{' or ';'
            $start = $i;
            $quote = null;
            $paren = 0;
            while ($i < $len) {
                $c = $css[$i];
                if ($quote !== null) {
                    if ($c === '\\') {
                        $i++;
                    } elseif ($c === $quote) {
                        $quote = null;
                    }
                } elseif ($c === '"' || $c === "'") {
                    $quote = $c;
                } elseif ($c === '(') {
                    $paren++;
                } elseif ($c === ')') {
                    $paren--;
                } elseif (($c === '{' || $c === ';') && $paren <= 0) {
                    break;
                }
                $i++;
            }
            $prelude = trim(substr($css, $start, $i - $start));
            if ($i >= $len) {
                break;
            }
            if ($css[$i] === ';') {
                $i++;
                if (str_starts_with($prelude, '@import')) {
                    $this->import($prelude, $sheet);
                }
                continue;
            }
            // Block: find matching brace
            $depth = 0;
            $bodyStart = $i + 1;
            $quote = null;
            for (; $i < $len; $i++) {
                $c = $css[$i];
                if ($quote !== null) {
                    if ($c === '\\') {
                        $i++;
                    } elseif ($c === $quote) {
                        $quote = null;
                    }
                    continue;
                }
                if ($c === '"' || $c === "'") {
                    $quote = $c;
                } elseif ($c === '{') {
                    $depth++;
                } elseif ($c === '}') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
            }
            $body = substr($css, $bodyStart, $i - $bodyStart);
            $i++;
            $this->handleRule($prelude, $body, $sheet);
        }
    }

    private function handleRule(string $prelude, string $body, Stylesheet $sheet): void
    {
        if ($prelude === '') {
            return;
        }
        if ($prelude[0] === '@') {
            preg_match('/^@([\w-]+)\s*(.*)$/s', $prelude, $m);
            $name = strtolower($m[1] ?? '');
            $rest = trim($m[2] ?? '');
            switch ($name) {
                case 'media':
                    if ($this->mediaMatches($rest)) {
                        $this->parseBlock($body, $sheet);
                    }
                    return;
                case 'supports':
                case 'layer':
                case 'document':
                case 'container':
                    $this->parseBlock($body, $sheet);
                    return;
                case 'font-face':
                    $decls = [];
                    foreach (self::parseDeclarations($body) as [$p, $v]) {
                        $decls[$p] = $v;
                    }
                    $sheet->fontFaces[] = $decls;
                    return;
                case 'page':
                    $this->parsePage($rest, $body, $sheet);
                    return;
                default:
                    return; // @keyframes, @counter-style ... ignored
            }
        }
        $decls = self::parseDeclarations($body);
        if (!$decls) {
            return;
        }
        $order = self::$order++;
        foreach (self::splitTopLevel($prelude, ',') as $sel) {
            $selector = Selector::parse($sel);
            if ($selector !== null) {
                $sheet->rules[] = ['selector' => $selector, 'declarations' => $decls, 'order' => $order];
            }
        }
    }

    private function parsePage(string $selector, string $body, Stylesheet $sheet): void
    {
        $margins = [];
        // Extract nested margin-box rules.
        $flat = preg_replace_callback('/@([\w-]+)\s*\{([^{}]*)\}/', function ($m) use (&$margins) {
            $margins[strtolower($m[1])] = self::parseDeclarations($m[2]);
            return '';
        }, $body) ?? $body;
        $sheet->pageRules[] = ['selector' => trim($selector), 'declarations' => self::parseDeclarations($flat), 'margins' => $margins];
    }

    private function import(string $prelude, Stylesheet $sheet): void
    {
        if ($this->importer === null) {
            return;
        }
        if (!preg_match('/@import\s+(?:url\(\s*)?["\']?([^"\')\s]+)["\']?\s*\)?\s*(.*)$/i', $prelude, $m)) {
            return;
        }
        if (trim($m[2]) !== '' && !$this->mediaMatches($m[2])) {
            return;
        }
        $css = ($this->importer)($m[1]);
        if ($css !== null) {
            $sheet->merge($this->parse($css));
        }
    }

    public function mediaMatches(string $query): bool
    {
        $query = strtolower(trim($query));
        if ($query === '') {
            return true;
        }
        foreach (self::splitTopLevel($query, ',') as $q) {
            $q = trim($q);
            $not = false;
            if (str_starts_with($q, 'not ')) {
                $not = true;
                $q = substr($q, 4);
            }
            $q = preg_replace('/^only\s+/', '', $q) ?? $q;
            $ok = true;
            foreach (preg_split('/\s+and\s+/', $q) ?: [] as $part) {
                $part = trim($part);
                if ($part === '' || $part === 'all') {
                    continue;
                }
                if ($part[0] !== '(') {
                    $ok = $ok && $part === $this->medium;
                    continue;
                }
                $ok = $ok && $this->featureMatches(trim($part, '() '));
            }
            if ($ok !== $not) {
                return true;
            }
        }
        return false;
    }

    private function featureMatches(string $feature): bool
    {
        if (!str_contains($feature, ':')) {
            return in_array($feature, ['color', 'orientation', 'width', 'height'], true);
        }
        [$name, $value] = array_map('trim', explode(':', $feature, 2));
        // The viewport is in CSS px; toPoints() gives pt (1px = 0.75pt).
        $px = (Value::toPoints($value, 12, 12) ?? 0) / 0.75;
        return match ($name) {
            'min-width' => $this->viewportWidth >= $px,
            'max-width' => $this->viewportWidth <= $px,
            'width' => abs($this->viewportWidth - $px) < 0.5,
            'min-height' => $this->viewportHeight >= $px,
            'max-height' => $this->viewportHeight <= $px,
            'height' => abs($this->viewportHeight - $px) < 0.5,
            'orientation' => strtolower($value) === ($this->viewportHeight >= $this->viewportWidth ? 'portrait' : 'landscape'),
            'prefers-color-scheme' => $value === 'light',
            default => false,
        };
    }

    /**
     * Parse "a: b; c: d !important" into [[prop, value, important], ...].
     *
     * @return list<array{string,string,bool}>
     */
    public static function parseDeclarations(string $body): array
    {
        $out = [];
        foreach (self::splitTopLevel($body, ';') as $decl) {
            $pos = strpos($decl, ':');
            if ($pos === false) {
                continue;
            }
            $prop = trim(substr($decl, 0, $pos));
            $value = trim(substr($decl, $pos + 1));
            if ($prop === '' || $value === '') {
                continue;
            }
            if (!str_starts_with($prop, '--')) {
                $prop = strtolower($prop);
            }
            $important = false;
            if (preg_match('/!\s*important\s*$/i', $value)) {
                $important = true;
                $value = trim(preg_replace('/!\s*important\s*$/i', '', $value) ?? $value);
            }
            $out[] = [$prop, $value, $important];
        }
        return $out;
    }

    /**
     * Split on a delimiter outside quotes and parentheses.
     *
     * @return list<string>
     */
    public static function splitTopLevel(string $s, string $delim): array
    {
        $out = [];
        $buf = '';
        $depth = 0;
        $quote = null;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($quote !== null) {
                $buf .= $c;
                if ($c === '\\' && $i + 1 < $len) {
                    $buf .= $s[++$i];
                } elseif ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '(' || $c === '[') {
                $depth++;
            } elseif ($c === ')' || $c === ']') {
                $depth--;
            } elseif ($c === $delim && $depth === 0) {
                $out[] = $buf;
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        if (trim($buf) !== '') {
            $out[] = $buf;
        }
        return $out;
    }

    /**
     * Split a value on whitespace outside parentheses and quotes.
     *
     * @return list<string>
     */
    public static function splitWhitespace(string $s): array
    {
        $out = [];
        $buf = '';
        $depth = 0;
        $quote = null;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($quote !== null) {
                $buf .= $c;
                if ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
            } elseif (ctype_space($c) && $depth === 0) {
                if ($buf !== '') {
                    $out[] = $buf;
                    $buf = '';
                }
                continue;
            }
            $buf .= $c;
        }
        if ($buf !== '') {
            $out[] = $buf;
        }
        return $out;
    }
}
