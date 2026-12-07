<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Font;

use Callismart\PhpPdf\Exception\PdfException;

/**
 * Registry of font families and their faces (weight + style variants).
 *
 * The standard PDF fonts are pre-registered under the families
 * "helvetica", "times" and "courier" plus the CSS generic names
 * (sans-serif, serif, monospace) and common aliases (Arial, Times New Roman,
 * Courier New ...). Register TrueType/OpenType fonts to get full Unicode.
 */
final class FontManager
{
    /** @var array<string,array<string,FontInterface|string|array{string,int}>> family => "weight|style" => font or path */
    private array $families = [];
    /** @var array<string,string> alias => family */
    private array $aliases = [];
    /** @var list<string> families tried for characters missing in the primary font */
    private array $fallbacks = [];
    /** @var array<string,FontFace> */
    private array $cache = [];
    private string $defaultFamily = 'helvetica';

    public function __construct()
    {
        $core = [
            'helvetica' => ['Helvetica', 'Helvetica-Bold', 'Helvetica-Oblique', 'Helvetica-BoldOblique'],
            'times' => ['Times-Roman', 'Times-Bold', 'Times-Italic', 'Times-BoldItalic'],
            'courier' => ['Courier', 'Courier-Bold', 'Courier-Oblique', 'Courier-BoldOblique'],
        ];
        foreach ($core as $family => [$r, $b, $i, $bi]) {
            $this->families[$family] = [
                '400|normal' => 'core:' . $r,
                '700|normal' => 'core:' . $b,
                '400|italic' => 'core:' . $i,
                '700|italic' => 'core:' . $bi,
            ];
        }
        foreach ([
            'sans-serif' => 'helvetica', 'arial' => 'helvetica', 'helvetica neue' => 'helvetica', 'system-ui' => 'helvetica',
            'ui-sans-serif' => 'helvetica', '-apple-system' => 'helvetica', 'segoe ui' => 'helvetica', 'verdana' => 'helvetica',
            'tahoma' => 'helvetica', 'roboto' => 'helvetica', 'inter' => 'helvetica', 'open sans' => 'helvetica',
            'serif' => 'times', 'times new roman' => 'times', 'times-roman' => 'times', 'georgia' => 'times',
            'ui-serif' => 'times', 'cambria' => 'times', 'garamond' => 'times',
            'monospace' => 'courier', 'courier new' => 'courier', 'ui-monospace' => 'courier', 'consolas' => 'courier',
            'menlo' => 'courier', 'monaco' => 'courier', 'sfmono-regular' => 'courier',
        ] as $alias => $family) {
            $this->aliases[$alias] = $family;
        }
    }

    /**
     * Register a font file (or loaded font) as a face of a family.
     *
     * @param int|string $weight 100-900, or "normal"/"bold"
     * @param string $style "normal" or "italic"
     */
    public function register(string $family, string|FontInterface $font, int|string $weight = 400, string $style = 'normal'): self
    {
        $family = self::normalize($family);
        $w = self::weight($weight);
        $style = in_array(strtolower($style), ['italic', 'oblique'], true) ? 'italic' : 'normal';
        if (is_string($font) && !is_file($font)) {
            throw new PdfException("Font file '{$font}' does not exist");
        }
        // A registered family shadows a built-in alias of the same name.
        unset($this->aliases[$family]);
        $this->families[$family]["{$w}|{$style}"] = $font;
        $this->cache = [];
        return $this;
    }

    /**
     * Register every .ttf/.otf file in a directory. The family, weight and
     * style are read from the font's own name table.
     */
    public function registerDirectory(string $dir, bool $recursive = true): self
    {
        $it = $recursive
            ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS))
            : new \IteratorIterator(new \FilesystemIterator($dir));
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if (!preg_match('/\.(ttf|otf)$/i', $file->getFilename())) {
                continue;
            }
            try {
                $font = TrueTypeFont::fromFile($file->getPathname());
            } catch (PdfException) {
                continue;
            }
            $this->register($font->familyName(), $font, $font->weight(), $font->isItalic() ? 'italic' : 'normal');
        }
        return $this;
    }

    public function alias(string $alias, string $family): self
    {
        $this->aliases[self::normalize($alias)] = self::normalize($family);
        $this->cache = [];
        return $this;
    }

    /** Families consulted for characters the chosen font cannot render. */
    public function setFallbacks(string ...$families): self
    {
        $this->fallbacks = array_map(self::normalize(...), $families);
        $this->cache = [];
        return $this;
    }

    public function addFallback(string $family): self
    {
        $this->fallbacks[] = self::normalize($family);
        return $this;
    }

    /** @return list<string> */
    public function fallbacks(): array
    {
        return $this->fallbacks;
    }

    public function setDefaultFamily(string $family): self
    {
        $this->defaultFamily = self::normalize($family);
        return $this;
    }

    public function defaultFamily(): string
    {
        return $this->defaultFamily;
    }

    public function has(string $family): bool
    {
        $f = self::normalize($family);
        return isset($this->families[$f]) || isset($this->aliases[$f]);
    }

    /**
     * Resolve a face from a CSS-style family list.
     *
     * @param string|list<string> $families
     */
    public function resolve(string|array $families, int|string $weight = 400, string $style = 'normal'): FontFace
    {
        $list = is_array($families) ? $families : self::parseFamilyList($families);
        $w = self::weight($weight);
        $italic = in_array(strtolower($style), ['italic', 'oblique'], true);
        $cacheKey = implode(',', $list) . "|{$w}|" . ($italic ? 'i' : 'n');
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }
        foreach ($list as $name) {
            $family = $this->familyName($name);
            if ($family !== null) {
                return $this->cache[$cacheKey] = $this->match($family, $w, $italic);
            }
        }
        return $this->cache[$cacheKey] = $this->match($this->familyName($this->defaultFamily) ?? 'helvetica', $w, $italic);
    }

    /**
     * Return faces to try for a character, in order: the primary face then
     * the configured fallbacks.
     *
     * @return list<FontFace>
     */
    public function fallbackFaces(int|string $weight, string $style): array
    {
        $out = [];
        foreach ($this->fallbacks as $f) {
            $family = $this->familyName($f);
            if ($family !== null) {
                $out[] = $this->match($family, self::weight($weight), in_array($style, ['italic', 'oblique'], true));
            }
        }
        return $out;
    }

    private function familyName(string $name): ?string
    {
        $n = self::normalize($name);
        if (isset($this->families[$n])) {
            return $n;
        }
        if (isset($this->aliases[$n]) && isset($this->families[$this->aliases[$n]])) {
            return $this->aliases[$n];
        }
        return null;
    }

    private function match(string $family, int $weight, bool $italic): FontFace
    {
        $faces = $this->families[$family];
        $wantStyle = $italic ? 'italic' : 'normal';
        $best = null;
        $bestScore = PHP_INT_MAX;
        foreach ($faces as $key => $_) {
            [$fw, $fs] = explode('|', $key);
            $fw = (int) $fw;
            $score = ($fs === $wantStyle ? 0 : 10000);
            // CSS-like weight matching: prefer heavier faces for bold requests.
            $diff = $fw - $weight;
            $score += $weight >= 500 ? ($diff >= 0 ? $diff : 1000 - $diff) : ($diff <= 0 ? -$diff : 1000 + $diff);
            if ($score < $bestScore) {
                $bestScore = $score;
                $best = $key;
            }
        }
        [$fw, $fs] = explode('|', (string) $best);
        $font = $this->load($family, (string) $best);
        return new FontFace(
            $font,
            syntheticBold: $weight >= 600 && (int) $fw < 600,
            syntheticItalic: $italic && $fs !== 'italic',
        );
    }

    private function load(string $family, string $key): FontInterface
    {
        $entry = $this->families[$family][$key];
        if ($entry instanceof FontInterface) {
            return $entry;
        }
        $font = str_starts_with($entry, 'core:')
            ? new CoreFont(substr($entry, 5))
            : TrueTypeFont::fromFile($entry);
        $this->families[$family][$key] = $font;
        return $font;
    }

    /** @return list<string> */
    public static function parseFamilyList(string $css): array
    {
        $out = [];
        preg_match_all('/"([^"]*)"|\'([^\']*)\'|([^,]+)/', $css, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $name = trim($match[1] !== '' ? $match[1] : (($match[2] ?? '') !== '' ? $match[2] : ($match[3] ?? '')));
            if ($name !== '') {
                $out[] = $name;
            }
        }
        return $out;
    }

    public static function normalize(string $family): string
    {
        return strtolower(trim($family, " \t\n\r\"'"));
    }

    public static function weight(int|string $weight): int
    {
        if (is_int($weight)) {
            return max(1, min(1000, $weight));
        }
        return match (strtolower(trim($weight))) {
            'bold', 'bolder' => 700,
            'normal', 'regular', '' => 400,
            'lighter', 'light' => 300,
            'thin' => 100,
            'medium' => 500,
            'semibold' => 600,
            'extrabold' => 800,
            'black' => 900,
            default => is_numeric($weight) ? max(1, min(1000, (int) $weight)) : 400,
        };
    }
}
