<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html;

use Callismart\PhpPdf\Color;
use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Font\TrueTypeFont;
use Callismart\PhpPdf\Html\Css\ComputedStyle;
use Callismart\PhpPdf\Html\Css\CssParser;
use Callismart\PhpPdf\Html\Css\Shorthands;
use Callismart\PhpPdf\Html\Css\StyleResolver;
use Callismart\PhpPdf\Html\Css\Stylesheet;
use Callismart\PhpPdf\Html\Css\UserAgentStyles;
use Callismart\PhpPdf\Html\Css\Value;
use Callismart\PhpPdf\Html\Layout\Box;
use Callismart\PhpPdf\Html\Layout\BoxBuilder;
use Callismart\PhpPdf\Html\Layout\LayoutEngine;
use Callismart\PhpPdf\Html\Layout\Painter;
use Callismart\PhpPdf\Image\Image;
use Callismart\PhpPdf\Page;
use Callismart\PhpPdf\PageSize;

/**
 * Renders HTML + CSS into a Document.
 */
final class HtmlRenderer
{
    /** @var array<string,?Image> */
    private array $images = [];
    private static ?Stylesheet $uaSheet = null;

    public function __construct(private readonly Document $doc, private readonly HtmlOptions $options)
    {
    }

    /**
     * Render flowing HTML onto new pages appended to the document.
     */
    public function render(string $html): void
    {
        $dom = $this->parse($html);
        $htmlEl = $this->rootElement($dom);
        // Media queries depend on the page area, which @page itself can
        // change: parse with the default geometry, then again if it moved.
        $defaults = $this->pageSetup([]);
        Value::$viewportWidth = $defaults[0]->width - $defaults[1][1] - $defaults[1][3];
        Value::$viewportHeight = $defaults[0]->height - $defaults[1][0] - $defaults[1][2];
        [$author, $pageRule] = $this->collectStyles($dom);

        // Page geometry: options > @page > document defaults
        [$size, $margins, $pageStyle, $marginBoxes] = $this->pageSetup($pageRule);
        $contentW = $size->width - $margins[1] - $margins[3];
        $contentH = $size->height - $margins[0] - $margins[2];
        if (abs($contentW - Value::$viewportWidth) > 0.5 || abs($contentH - Value::$viewportHeight) > 0.5) {
            Value::$viewportWidth = $contentW;
            Value::$viewportHeight = $contentH;
            [$author, $pageRule] = $this->collectStyles($dom);
            [$size, $margins, $pageStyle, $marginBoxes] = $this->pageSetup($pageRule);
            $contentW = $size->width - $margins[1] - $margins[3];
            $contentH = $size->height - $margins[0] - $margins[2];
        }
        if ($contentW <= 10 || $contentH <= 10) {
            throw new PdfException('Page margins leave no room for content');
        }
        Value::$viewportWidth = $contentW;
        Value::$viewportHeight = $contentH;

        if ($this->options->importMetadata) {
            $this->importMetadata($dom, $htmlEl);
        }
        $this->registerFontFaces($author);

        $resolver = new StyleResolver(self::uaSheet(), $author);
        $builder = new BoxBuilder($resolver, $this->doc->fonts(), $this->loader());
        $root = $builder->buildRoot($htmlEl);

        $engine = new LayoutEngine($builder, $contentH, $contentW, true);
        $height = $engine->layoutRoot($root, $contentW);
        $pages = max(1, (int) ceil(($height - 0.01) / $contentH));
        foreach ($engine->forcedBreaks as $b) {
            $pages = max($pages, (int) floor($b / $contentH + 0.001) + 1);
        }

        $painter = new Painter($this->doc, $builder, $this->loader());
        $painter->headingBookmarks = $this->options->headingBookmarks;
        $pageBg = $this->pageBackground($root, $pageStyle);
        $firstIndex = $this->doc->pageCount();
        $running = [];
        foreach ($builder->runningElements as $re) {
            $running[$re->running] ??= $re;
        }

        for ($i = 0; $i < $pages; $i++) {
            $page = $this->doc->addPageWithMargins($size, $margins);
            if ($pageBg !== null) {
                $page->canvas()->save()->fillColor($pageBg)->rect(0, 0, $size->width, $size->height)->fill();
                $page->canvas()->restore();
            }
        }
        $total = $this->doc->pageCount();
        for ($i = 0; $i < $pages; $i++) {
            $page = $this->doc->page($firstIndex + $i + 1);
            $painter->paintSlice(
                $page,
                $root,
                $firstIndex + $i,
                $i * $contentH,
                $contentH,
                [$margins[3], $margins[0]],
                [$margins[3] - 0.5, $margins[0] - 0.5, $contentW + 1, $contentH + 1],
                $firstIndex + $i + 1,
                $total,
            );
            foreach ($engine->fixedBoxes as $fixed) {
                $painter->paintFixed($page, $fixed, [$margins[3], $margins[0]], $firstIndex + $i + 1, $total);
            }
            $this->paintMarginBoxes($page, $marginBoxes, $running, $resolver, $builder, $painter, $root->style, $size, $margins, $firstIndex + $i + 1, $total);
        }
    }

    /**
     * Render HTML into a fixed box on an existing page (no pagination).
     *
     * @return float height used, in points
     */
    public function renderInto(Page $page, string $html, float $x, float $y, float $width): float
    {
        $dom = $this->parse($html);
        $htmlEl = $this->rootElement($dom);
        Value::$viewportWidth = $width;
        Value::$viewportHeight = $page->size()->height;
        [$author] = $this->collectStyles($dom);
        $this->registerFontFaces($author);
        $resolver = new StyleResolver(self::uaSheet(), $author);
        $builder = new BoxBuilder($resolver, $this->doc->fonts(), $this->loader());
        $root = $builder->buildRoot($htmlEl);
        $engine = new LayoutEngine($builder, 0.0, $width, false);
        $height = $engine->layoutRoot($root, $width);
        $painter = new Painter($this->doc, $builder, $this->loader());
        $painter->headingBookmarks = false;
        $painter->paintSlice($page, $root, $page->index(), 0, max($height, 1), [$x, $y], null, $page->number(), $this->doc->pageCount());
        return $height;
    }

    // ------------------------------------------------------------------
    // Parsing
    // ------------------------------------------------------------------

    private function parse(string $html): \DOMDocument
    {
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        if (!preg_match('/<html[\s>]/i', $html) && !preg_match('/<body[\s>]/i', $html)) {
            $html = '<!DOCTYPE html><html><head></head><body>' . $html . '</body></html>';
        }
        // Force UTF-8 decoding in libxml's HTML parser.
        $html = preg_replace('/^\xEF\xBB\xBF/', '', $html) ?? $html;
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        foreach (iterator_to_array($dom->childNodes) as $node) {
            if ($node instanceof \DOMProcessingInstruction) {
                $dom->removeChild($node);
            }
        }
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $dom;
    }

    private function rootElement(\DOMDocument $dom): \DOMElement
    {
        $html = $dom->documentElement;
        if (!$html instanceof \DOMElement) {
            throw new PdfException('Could not parse HTML');
        }
        return $html;
    }

    private static function uaSheet(): Stylesheet
    {
        return self::$uaSheet ??= (new CssParser('print'))->parse(UserAgentStyles::CSS);
    }

    /** @return array{Stylesheet,list<array>} */
    private function collectStyles(\DOMDocument $dom): array
    {
        $parser = new CssParser($this->options->media, function (string $url): ?string {
            return $this->fetch($url);
        }, Value::$viewportWidth / 0.75, Value::$viewportHeight / 0.75);
        $sheet = new Stylesheet();
        $xpath = new \DOMXPath($dom);
        foreach ($xpath->query('//style | //link') ?: [] as $node) {
            /** @var \DOMElement $node */
            $media = $node->getAttribute('media');
            if ($media !== '' && !$parser->mediaMatches($media)) {
                continue;
            }
            if (strtolower($node->nodeName) === 'style') {
                $sheet->merge($parser->parse($node->textContent));
                continue;
            }
            if (!str_contains(strtolower($node->getAttribute('rel')), 'stylesheet')) {
                continue;
            }
            $css = $this->fetch($node->getAttribute('href'));
            if ($css !== null) {
                $sheet->merge($parser->parse($css));
            }
        }
        if (trim($this->options->css) !== '') {
            $sheet->merge($parser->parse($this->options->css));
        }
        return [$sheet, $sheet->pageRules];
    }

    // ------------------------------------------------------------------
    // @page
    // ------------------------------------------------------------------

    /**
     * @param list<array{selector:string,declarations:list<array{string,string,bool}>,margins:array}> $pageRules
     * @return array{PageSize,array{float,float,float,float},array<string,string>,array<string,array<string,string>>}
     */
    private function pageSetup(array $pageRules): array
    {
        $size = $this->doc->pageSize();
        $margins = $this->doc->marginsPt();
        $props = [];
        $boxes = [];
        foreach ($pageRules as $rule) {
            $sel = strtolower($rule['selector']);
            if ($sel !== '' && !str_contains($sel, ':first') && $sel !== ':left' && $sel !== ':right') {
                // named pages are treated like the default page
            }
            if (str_contains($sel, ':first') || str_contains($sel, ':blank')) {
                continue; // first-page specific rules are not supported yet
            }
            foreach ($rule['declarations'] as [$p, $v]) {
                $exp = Shorthands::expand($p, $v) ?? [$p => $v];
                foreach ($exp as $k => $val) {
                    $props[$k] = $val;
                }
            }
            foreach ($rule['margins'] as $name => $decls) {
                foreach ($decls as [$p, $v]) {
                    $boxes[$name][$p] = $v;
                }
            }
        }
        if (isset($props['size'])) {
            $size = $this->parsePageSize($props['size']) ?? $size;
        }
        if ($this->options->pageSize !== null) {
            $size = PageSize::of($this->options->pageSize);
        }
        $sides = ['top', 'right', 'bottom', 'left'];
        foreach ($sides as $i => $side) {
            if (isset($props["margin-{$side}"])) {
                $base = $i % 2 === 0 ? $size->height : $size->width;
                $margins[$i] = Value::toPoints($props["margin-{$side}"], 12, 12, $base) ?? $margins[$i];
            }
        }
        if ($this->options->margins !== null) {
            $exp = Shorthands::expand('margin', $this->options->margins) ?? [];
            foreach ($sides as $i => $side) {
                $margins[$i] = Value::toPoints($exp["margin-{$side}"] ?? '0', 12, 12, $size->width) ?? $margins[$i];
            }
        }
        return [$size, $margins, $props, $boxes];
    }

    private function parsePageSize(string $v): ?PageSize
    {
        $parts = CssParser::splitWhitespace(strtolower(trim($v)));
        $orientation = null;
        $named = null;
        $lengths = [];
        foreach ($parts as $p) {
            if ($p === 'landscape' || $p === 'portrait') {
                $orientation = $p;
            } elseif (PageSize::isNamed($p)) {
                $named = $p;
            } elseif (($pt = Value::toPoints($p, 12, 12)) !== null) {
                $lengths[] = $pt;
            }
        }
        if ($lengths) {
            $ps = new PageSize($lengths[0], $lengths[1] ?? $lengths[0]);
            return PageSize::of($ps, $orientation);
        }
        if ($named !== null) {
            return PageSize::of($named, $orientation);
        }
        if ($orientation !== null) {
            return PageSize::of($this->doc->pageSize(), $orientation);
        }
        return null;
    }

    /** @param array<string,string> $pageStyle */
    private function pageBackground(Box $root, array $pageStyle): ?Color
    {
        if (isset($pageStyle['background-color'])) {
            $c = Color::parse($pageStyle['background-color']);
            if ($c !== null && !$c->isTransparent()) {
                return $c;
            }
        }
        $candidates = [$root];
        foreach ($root->children as $c) {
            if ($c->tag() === 'body') {
                $candidates[] = $c;
            }
        }
        foreach ($candidates as $box) {
            $c = $box->style->color('background-color');
            if ($c !== null && !$c->isTransparent()) {
                // The canvas takes the root/body background; do not paint it twice.
                $box->style->props['background-color'] = 'transparent';
                return $c;
            }
        }
        return null;
    }

    /**
     * @param array<string,array<string,string>> $boxes
     * @param array<string,Box> $running
     * @param array{float,float,float,float} $margins
     */
    private function paintMarginBoxes(Page $page, array $boxes, array $running, StyleResolver $resolver, BoxBuilder $builder, Painter $painter, ComputedStyle $rootStyle, PageSize $size, array $margins, int $pageNo, int $total): void
    {
        $areas = [
            'top-left' => ['top', 'left'], 'top-center' => ['top', 'center'], 'top-right' => ['top', 'right'],
            'bottom-left' => ['bottom', 'left'], 'bottom-center' => ['bottom', 'center'], 'bottom-right' => ['bottom', 'right'],
            'top-left-corner' => null, 'top-right-corner' => null, 'bottom-left-corner' => null, 'bottom-right-corner' => null,
        ];
        $contentW = $size->width - $margins[1] - $margins[3];
        foreach ($boxes as $name => $decls) {
            $area = $areas[$name] ?? null;
            if ($area === null || !isset($decls['content'])) {
                continue;
            }
            [$edge, $hAlign] = $area;
            $content = trim($decls['content']);
            $props = $decls;
            unset($props['content']);
            $expanded = [];
            foreach ($props as $p => $v) {
                foreach (Shorthands::expand($p, $v) ?? [$p => $v] as $k => $val) {
                    $expanded[$k] = $val;
                }
            }
            $expanded['text-align'] ??= $hAlign;
            $style = $resolver->anonymous($rootStyle, $expanded);
            $width = $contentW;
            $engine = new LayoutEngine($builder, 0.0, $width, false);
            if (preg_match('/^element\(\s*([\w-]+)\s*\)$/i', $content, $m)) {
                $source = $running[strtolower($m[1])] ?? null;
                if ($source === null) {
                    continue;
                }
                $box = $source->deepClone();
                $box->running = null;
                $box->position = 'static';
                $builder->resolveDynamic($box, $pageNo, $total);
            } else {
                $text = BoxBuilder::substituteCounters($builder->contentText($content, null), $pageNo, $total);
                if ($text === '') {
                    continue;
                }
                $box = new Box(Box::BLOCK, $style, null);
                $acc = (object) ['blocks' => [], 'atoms' => [], 'space' => true, 'counter' => null];
                $builder->addText($acc, $text, $style, [], null);
                $box->atoms = $acc->atoms;
            }
            $h = $engine->layoutRoot($box, $width);
            $areaH = $edge === 'top' ? $margins[0] : $margins[2];
            $y = $edge === 'top' ? max(0.0, ($areaH - $h) / 2) : $size->height - $margins[2] + max(0.0, ($areaH - $h) / 2);
            $painter->paintFixed($page, $box, [$margins[3], $y], $pageNo, $total);
        }
    }

    // ------------------------------------------------------------------
    // Metadata & fonts
    // ------------------------------------------------------------------

    private function importMetadata(\DOMDocument $dom, \DOMElement $html): void
    {
        $meta = $this->doc->metadata();
        $title = $dom->getElementsByTagName('title')->item(0);
        if ($title !== null && trim($title->textContent) !== '' && $meta->title() === null) {
            $meta->setTitle(trim($title->textContent));
        }
        if ($html->hasAttribute('lang') && $meta->language() === null) {
            $meta->setLanguage($html->getAttribute('lang'));
        }
        foreach ($dom->getElementsByTagName('meta') as $m) {
            $name = strtolower($m->getAttribute('name'));
            $content = trim($m->getAttribute('content'));
            if ($content === '') {
                continue;
            }
            match ($name) {
                'author' => $meta->authors() ?: $meta->setAuthor(...array_map('trim', explode(',', $content))),
                'description', 'subject' => $meta->subject() ?? $meta->setSubject($content),
                'keywords' => $meta->keywords() ?: $meta->setKeywords($content),
                'generator', 'application-name' => $meta->creator() ?? $meta->setCreator($content),
                'copyright', 'dcterms.rights' => $meta->setCopyright($content),
                default => null,
            };
        }
    }

    private function registerFontFaces(Stylesheet $sheet): void
    {
        foreach ($sheet->fontFaces as $face) {
            $family = trim($face['font-family'] ?? '', " \"'");
            $src = $face['src'] ?? '';
            if ($family === '' || $src === '') {
                continue;
            }
            $weight = CssParser::splitWhitespace($face['font-weight'] ?? '400')[0] ?? '400';
            $style = strtolower($face['font-style'] ?? 'normal');
            foreach (CssParser::splitTopLevel($src, ',') as $entry) {
                $url = Value::url($entry);
                if ($url === null) {
                    if (preg_match('/local\(\s*["\']?([^"\')]+)/i', $entry, $m) && $this->doc->fonts()->has($m[1])) {
                        $this->doc->fonts()->alias($family, $m[1]);
                        break;
                    }
                    continue;
                }
                if (preg_match('/format\(\s*["\']?(woff2?|embedded-opentype|svg)/i', $entry)) {
                    continue;
                }
                $data = $this->fetchBinary($url);
                if ($data === null) {
                    continue;
                }
                try {
                    $font = TrueTypeFont::fromString($data);
                    $this->doc->fonts()->register($family, $font, $weight, $style);
                    break;
                } catch (PdfException) {
                    continue;
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // Resource loading
    // ------------------------------------------------------------------

    /** @return \Closure(string): ?Image */
    private function loader(): \Closure
    {
        return function (string $src): ?Image {
            $src = trim($src);
            if (array_key_exists($src, $this->images)) {
                return $this->images[$src];
            }
            $img = null;
            try {
                if (str_starts_with($src, 'data:')) {
                    $img = Image::fromDataUri($src);
                } else {
                    $data = $this->fetchBinary($src);
                    $img = $data !== null ? Image::fromString($data) : null;
                }
            } catch (PdfException) {
                $img = null;
            }
            return $this->images[$src] = $img;
        };
    }

    private function fetch(string $url): ?string
    {
        return $this->fetchBinary($url);
    }

    /** Load a resource referenced by the document. */
    private function fetchBinary(string $url): ?string
    {
        $url = trim(html_entity_decode($url));
        if ($url === '') {
            return null;
        }
        if (str_starts_with($url, 'data:')) {
            if (!preg_match('#^data:[^,]*?(;base64)?,(.*)$#s', $url, $m)) {
                return null;
            }
            $d = $m[1] !== '' ? base64_decode($m[2], true) : rawurldecode($m[2]);
            return $d === false ? null : $d;
        }
        $base = $this->options->basePath;
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) && $base !== null && preg_match('#^https?://#i', $base)) {
            $url = rtrim($base, '/') . '/' . ltrim($url, '/');
        }
        if (preg_match('#^https?://#i', $url)) {
            if (!$this->options->allowRemote) {
                return null;
            }
            $ctx = stream_context_create(['http' => ['timeout' => $this->options->remoteTimeout, 'follow_location' => 1, 'user_agent' => 'php-pdf']]);
            $data = @file_get_contents($url, false, $ctx, 0, 50 * 1024 * 1024);
            return $data === false ? null : $data;
        }
        if (str_starts_with($url, 'file://')) {
            $url = substr($url, 7);
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) && !preg_match('#^[a-z]:[\\\\/]#i', $url)) {
            return null; // other schemes
        }
        $path = rawurldecode(explode('?', explode('#', $url)[0])[0]);
        if (!str_starts_with($path, '/') && !preg_match('#^[a-z]:[\\\\/]#i', $path)) {
            $path = rtrim($base ?? (getcwd() ?: '.'), '/\\') . DIRECTORY_SEPARATOR . $path;
        }
        $real = realpath($path);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            return null;
        }
        if (!$this->pathAllowed($real)) {
            return null;
        }
        $data = @file_get_contents($real);
        return $data === false ? null : $data;
    }

    /**
     * Local files are only read from inside the allowed roots: the
     * directories given to allowPath() plus basePath. With neither set,
     * the current working directory is the only root.
     */
    private function pathAllowed(string $real): bool
    {
        $allowed = $this->options->allowedPaths;
        if ($this->options->basePath !== null && !preg_match('#^https?://#i', $this->options->basePath)) {
            $allowed[] = $this->options->basePath;
        }
        if (!$allowed) {
            $allowed[] = getcwd() ?: '.';
        }
        foreach ($allowed as $dir) {
            $d = realpath($dir);
            if ($d !== false && ($real === $d || str_starts_with($real, rtrim($d, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
                return true;
            }
        }
        return false;
    }
}
