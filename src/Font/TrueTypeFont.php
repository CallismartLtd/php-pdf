<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Font;

use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Writer\ObjectStore;
use Callismart\PhpPdf\Writer\PdfName;
use Callismart\PhpPdf\Writer\PdfReference;
use Callismart\PhpPdf\Writer\PdfString;

/**
 * An OpenType/TrueType font (.ttf, .otf, .ttc) embedded as a Unicode
 * (Identity-H) composite font.
 *
 * TrueType-outline fonts are subset to the glyphs actually used, keeping
 * files small. CFF-outline (.otf) fonts are embedded whole.
 */
final class TrueTypeFont implements FontInterface
{
    private BinaryReader $r;
    /** @var array<string,array{int,int}> tag => [offset, length] */
    private array $tables = [];
    private bool $cff = false;

    private int $unitsPerEm = 1000;
    private float $scale = 1.0;
    /** @var array{int,int,int,int} */
    private array $bbox = [0, 0, 0, 0];
    private int $indexToLocFormat = 0;
    private int $numGlyphs = 0;
    private int $numberOfHMetrics = 0;
    private float $ascent = 800;
    private float $descent = -200;
    private float $lineGap = 0;
    private float $capHeight = 700;
    private float $xHeight = 500;
    private float $italicAngle = 0;
    private float $underlinePosition = -100;
    private float $underlineThickness = 50;
    private bool $fixedPitch = false;
    private int $weight = 400;
    private int $macStyle = 0;
    private string $psName = 'Font';
    private string $familyName = '';
    private string $subfamilyName = '';

    /** @var array<int,int> code point => glyph id */
    private array $cmap = [];
    /** @var array<int,int> glyph id => advance width (font units) */
    private array $advances = [];
    /** @var array<int,int> glyph id => code point (glyphs used in the document) */
    private array $used = [];
    /** @var array<int,array<int,int>> left gid => [right gid => kerning (font units)] */
    private array $kerning = [];

    private static int $counter = 0;
    private string $key;

    private function __construct(string $data, int $index, private readonly string $source)
    {
        $this->r = new BinaryReader($data);
        $this->key = 'ttf:' . (++self::$counter) . ':' . md5($source . '#' . $index);
        $this->parseDirectory($index);
        $this->parseHead();
        $this->parseHhea();
        $this->parseMaxp();
        $this->parseOs2();
        $this->parsePost();
        $this->parseName();
        $this->parseCmap();
        $this->parseHmtx();
        $this->parseKern();
    }

    /**
     * Load a font file. For TrueType collections (.ttc) pass the font index.
     */
    public static function fromFile(string $path, int $index = 0): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new PdfException("Font file '{$path}' is not readable");
        }
        $data = file_get_contents($path);
        if ($data === false) {
            throw new PdfException("Could not read font file '{$path}'");
        }
        return new self($data, $index, realpath($path) ?: $path);
    }

    public static function fromString(string $data, int $index = 0): self
    {
        return new self($data, $index, md5($data));
    }

    private function parseDirectory(int $index): void
    {
        $r = $this->r;
        $tag = $r->seek(0)->read(4);
        if ($tag === 'ttcf') {
            $r->skip(4);
            $n = $r->u32();
            if ($index >= $n) {
                throw new PdfException("Font collection has only {$n} fonts");
            }
            $r->skip(4 * $index);
            $r->seek($r->u32());
            $tag = $r->read(4);
        }
        if ($tag === 'wOFF' || $tag === 'wOF2') {
            throw new PdfException('WOFF/WOFF2 fonts are not supported; convert them to TTF/OTF first');
        }
        if ($tag !== "\x00\x01\x00\x00" && $tag !== 'true' && $tag !== 'OTTO') {
            throw new PdfException('Not a TrueType/OpenType font');
        }
        $this->cff = $tag === 'OTTO';
        $numTables = $r->u16();
        $r->skip(6);
        for ($i = 0; $i < $numTables; $i++) {
            $t = $r->read(4);
            $r->skip(4);
            $off = $r->u32();
            $len = $r->u32();
            $this->tables[$t] = [$off, $len];
        }
        foreach (['head', 'hhea', 'maxp', 'hmtx', 'cmap'] as $req) {
            if (!isset($this->tables[$req])) {
                throw new PdfException("Font is missing the required '{$req}' table");
            }
        }
        if (!$this->cff && (!isset($this->tables['glyf']) || !isset($this->tables['loca']))) {
            throw new PdfException('Font has neither TrueType (glyf) nor CFF outlines');
        }
    }

    private function table(string $tag): int
    {
        return $this->tables[$tag][0];
    }

    private function parseHead(): void
    {
        $o = $this->table('head');
        $r = $this->r;
        $this->unitsPerEm = $r->u16At($o + 18) ?: 1000;
        $this->scale = 1000 / $this->unitsPerEm;
        $this->bbox = [$r->i16At($o + 36), $r->i16At($o + 38), $r->i16At($o + 40), $r->i16At($o + 42)];
        $this->macStyle = $r->u16At($o + 44);
        $this->indexToLocFormat = $r->i16At($o + 50);
    }

    private function parseHhea(): void
    {
        $o = $this->table('hhea');
        $this->ascent = $this->r->i16At($o + 4) * $this->scale;
        $this->descent = $this->r->i16At($o + 6) * $this->scale;
        $this->lineGap = $this->r->i16At($o + 8) * $this->scale;
        $this->numberOfHMetrics = $this->r->u16At($o + 34);
    }

    private function parseMaxp(): void
    {
        $this->numGlyphs = $this->r->u16At($this->table('maxp') + 4);
    }

    private function parseOs2(): void
    {
        if (!isset($this->tables['OS/2'])) {
            $this->capHeight = $this->ascent * 0.9;
            $this->xHeight = $this->ascent * 0.65;
            return;
        }
        $o = $this->table('OS/2');
        $r = $this->r;
        $version = $r->u16At($o);
        $this->weight = $r->u16At($o + 4) ?: 400;
        $fsType = $r->u16At($o + 8);
        if (($fsType & 0x000F) === 0x0002) {
            throw new PdfException("The font '{$this->source}' has a restricted license and may not be embedded");
        }
        $fsSelection = $r->u16At($o + 62);
        $typoAsc = $r->i16At($o + 68) * $this->scale;
        $typoDesc = $r->i16At($o + 70) * $this->scale;
        $typoGap = $r->i16At($o + 72) * $this->scale;
        if (($fsSelection & 0x80) || ($this->ascent == 0 && $this->descent == 0)) {
            $this->ascent = $typoAsc;
            $this->descent = $typoDesc;
            $this->lineGap = $typoGap;
        }
        if ($version >= 2 && $this->tables['OS/2'][1] >= 90) {
            $this->xHeight = $r->i16At($o + 86) * $this->scale;
            $this->capHeight = $r->i16At($o + 88) * $this->scale;
        }
        if ($this->capHeight <= 0) {
            $this->capHeight = $this->ascent * 0.9;
        }
        if ($this->xHeight <= 0) {
            $this->xHeight = $this->capHeight * 0.7;
        }
    }

    private function parsePost(): void
    {
        if (!isset($this->tables['post'])) {
            return;
        }
        $o = $this->table('post');
        $r = $this->r;
        $this->italicAngle = $r->seek($o + 4)->fixed();
        $this->underlinePosition = $r->i16At($o + 8) * $this->scale;
        $this->underlineThickness = max(1, $r->i16At($o + 10)) * $this->scale;
        $this->fixedPitch = $r->u32At($o + 12) !== 0;
    }

    private function parseName(): void
    {
        if (!isset($this->tables['name'])) {
            return;
        }
        $o = $this->table('name');
        $r = $this->r->seek($o + 2);
        $count = $r->u16();
        $strOff = $o + $r->u16();
        $names = [];
        for ($i = 0; $i < $count; $i++) {
            $platform = $r->u16();
            $encoding = $r->u16();
            $lang = $r->u16();
            $id = $r->u16();
            $len = $r->u16();
            $off = $r->u16();
            if (!in_array($id, [1, 2, 4, 6, 16, 17], true)) {
                continue;
            }
            $raw = substr($this->r->data(), $strOff + $off, $len);
            if ($platform === 3 || $platform === 0) {
                $score = ($platform === 3 && $lang === 0x409) ? 3 : 2;
                $val = mb_convert_encoding($raw, 'UTF-8', 'UTF-16BE');
            } elseif ($platform === 1 && $encoding === 0) {
                $score = 1;
                $val = mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1');
            } else {
                continue;
            }
            if (!isset($names[$id]) || $names[$id][0] < $score) {
                $names[$id] = [$score, $val];
            }
        }
        $ps = $names[6][1] ?? ($names[4][1] ?? 'EmbeddedFont');
        $this->psName = preg_replace('/[^A-Za-z0-9\-_+.]/', '', $ps) ?: 'EmbeddedFont';
        $this->familyName = $names[16][1] ?? ($names[1][1] ?? $this->psName);
        $this->subfamilyName = $names[17][1] ?? ($names[2][1] ?? 'Regular');
    }

    private function parseCmap(): void
    {
        $o = $this->table('cmap');
        $r = $this->r->seek($o + 2);
        $n = $r->u16();
        $candidates = [];
        for ($i = 0; $i < $n; $i++) {
            $platform = $r->u16();
            $encoding = $r->u16();
            $off = $o + $r->u32();
            $format = $this->r->u16At($off);
            $priority = match (true) {
                $platform === 3 && $encoding === 10 && $format === 12 => 6,
                $platform === 0 && $format === 12 => 5,
                $platform === 3 && $encoding === 1 && $format === 4 => 4,
                $platform === 0 && $format === 4 => 3,
                $platform === 3 && $encoding === 0 && $format === 4 => 2,
                $platform === 1 && $encoding === 0 && $format === 0 => 1,
                default => 0,
            };
            if ($priority > 0) {
                $candidates[$priority] = [$off, $format, $platform === 3 && $encoding === 0];
            }
        }
        if (!$candidates) {
            throw new PdfException('Font has no usable Unicode cmap');
        }
        krsort($candidates);
        [$off, $format, $symbol] = reset($candidates);
        match ($format) {
            12 => $this->parseCmap12($off),
            4 => $this->parseCmap4($off),
            0 => $this->parseCmap0($off),
        };
        if ($symbol) {
            // Symbol fonts map into the U+F000 private area; expose ASCII too.
            foreach ($this->cmap as $cp => $gid) {
                if ($cp >= 0xF000 && $cp <= 0xF0FF) {
                    $this->cmap[$cp - 0xF000] ??= $gid;
                }
            }
        }
    }

    private function parseCmap0(int $off): void
    {
        for ($c = 0; $c < 256; $c++) {
            $g = ord($this->r->data()[$off + 6 + $c]);
            if ($g) {
                $this->cmap[$c] = $g;
            }
        }
    }

    private function parseCmap4(int $off): void
    {
        $r = $this->r;
        $segX2 = $r->u16At($off + 6);
        $seg = $segX2 >> 1;
        $endO = $off + 14;
        $startO = $endO + $segX2 + 2;
        $deltaO = $startO + $segX2;
        $rangeO = $deltaO + $segX2;
        $d = $r->data();
        $ends = unpack("n{$seg}", $d, $endO);
        $starts = unpack("n{$seg}", $d, $startO);
        $deltas = unpack("n{$seg}", $d, $deltaO);
        $ranges = unpack("n{$seg}", $d, $rangeO);
        for ($i = 1; $i <= $seg; $i++) {
            $start = $starts[$i];
            $end = $ends[$i];
            if ($start === 0xFFFF) {
                break;
            }
            $delta = $deltas[$i];
            $range = $ranges[$i];
            for ($c = $start; $c <= $end; $c++) {
                if ($range === 0) {
                    $g = ($c + $delta) & 0xFFFF;
                } else {
                    $addr = $rangeO + ($i - 1) * 2 + $range + ($c - $start) * 2;
                    $g = $r->u16At($addr);
                    if ($g !== 0) {
                        $g = ($g + $delta) & 0xFFFF;
                    }
                }
                if ($g !== 0) {
                    $this->cmap[$c] = $g;
                }
            }
        }
    }

    private function parseCmap12(int $off): void
    {
        $r = $this->r->seek($off + 12);
        $groups = $r->u32();
        for ($i = 0; $i < $groups; $i++) {
            $start = $r->u32();
            $end = $r->u32();
            $gid = $r->u32();
            if ($end - $start > 0x10FFFF) {
                continue;
            }
            for ($c = $start; $c <= $end; $c++, $gid++) {
                $this->cmap[$c] = $gid;
            }
        }
    }

    private function parseHmtx(): void
    {
        $o = $this->table('hmtx');
        $n = max(1, $this->numberOfHMetrics);
        $vals = unpack("n" . ($n * 2), $this->r->data(), $o);
        $last = 0;
        for ($i = 0; $i < $n; $i++) {
            $last = $vals[$i * 2 + 1];
            $this->advances[$i] = $last;
        }
        for ($i = $n; $i < $this->numGlyphs; $i++) {
            $this->advances[$i] = $last;
        }
    }

    /** Read pair kerning from a legacy 'kern' table (format 0). */
    private function parseKern(): void
    {
        if (!isset($this->tables['kern'])) {
            return;
        }
        $o = $this->table('kern');
        $r = $this->r;
        if ($r->u16At($o) !== 0) {
            return; // Apple-style kern tables are not supported
        }
        $nTables = $r->u16At($o + 2);
        $p = $o + 4;
        for ($t = 0; $t < $nTables; $t++) {
            $length = $r->u16At($p + 2);
            $coverage = $r->u16At($p + 4);
            if (($coverage >> 8) === 0 && ($coverage & 0x1) && !($coverage & 0x4)) {
                $nPairs = $r->u16At($p + 6);
                $q = $p + 14;
                for ($i = 0; $i < $nPairs; $i++, $q += 6) {
                    $this->kerning[$r->u16At($q)][$r->u16At($q + 2)] = $r->i16At($q + 4);
                }
            }
            $p += $length;
        }
    }

    // ------------------------------------------------------------------
    // Public metrics API
    // ------------------------------------------------------------------

    public function key(): string
    {
        return $this->key;
    }

    public function postScriptName(): string
    {
        return $this->psName;
    }

    public function familyName(): string
    {
        return $this->familyName;
    }

    public function subfamilyName(): string
    {
        return $this->subfamilyName;
    }

    public function weight(): int
    {
        return $this->weight;
    }

    public function hasGlyph(int $codepoint): bool
    {
        return isset($this->cmap[$codepoint]) || $codepoint === 0x0A;
    }

    public function glyphId(int $codepoint): int
    {
        return $this->cmap[$codepoint] ?? 0;
    }

    public function charWidth(int $codepoint): float
    {
        return ($this->advances[$this->cmap[$codepoint] ?? 0] ?? 0) * $this->scale;
    }

    public function stringWidth(string $text, float $size): float
    {
        $w = 0;
        $prev = null;
        foreach (mb_str_split($text, 1, 'UTF-8') as $ch) {
            $gid = $this->cmap[mb_ord($ch, 'UTF-8')] ?? 0;
            $w += $this->advances[$gid] ?? 0;
            if ($prev !== null && isset($this->kerning[$prev][$gid])) {
                $w += $this->kerning[$prev][$gid];
            }
            $prev = $gid;
        }
        return $w * $this->scale * $size / 1000;
    }

    public function hasKerning(): bool
    {
        return $this->kerning !== [];
    }

    public function encode(string $text): string
    {
        $hex = '';
        $prev = null;
        $parts = [];
        foreach (mb_str_split($text, 1, 'UTF-8') as $ch) {
            $cp = mb_ord($ch, 'UTF-8');
            $gid = $this->cmap[$cp] ?? 0;
            if ($gid !== 0) {
                $this->used[$gid] ??= $cp;
            }
            if ($prev !== null && isset($this->kerning[$prev][$gid])) {
                $parts[] = '<' . $hex . '>';
                $parts[] = (string) round(-$this->kerning[$prev][$gid] * $this->scale);
                $hex = '';
            }
            $hex .= sprintf('%04X', $gid);
            $prev = $gid;
        }
        if (!$parts) {
            return '<' . $hex . '>';
        }
        $parts[] = '<' . $hex . '>';
        return '[' . implode(' ', $parts) . ']';
    }

    public function ascent(): float
    {
        return $this->ascent;
    }

    public function descent(): float
    {
        return $this->descent;
    }

    public function lineGap(): float
    {
        return $this->lineGap;
    }

    public function capHeight(): float
    {
        return $this->capHeight;
    }

    public function xHeight(): float
    {
        return $this->xHeight;
    }

    public function underlinePosition(): float
    {
        return $this->underlinePosition;
    }

    public function underlineThickness(): float
    {
        return $this->underlineThickness;
    }

    public function isBold(): bool
    {
        return $this->weight >= 600 || ($this->macStyle & 1) === 1;
    }

    public function isItalic(): bool
    {
        return $this->italicAngle != 0 || ($this->macStyle & 2) === 2;
    }

    public function isMonospace(): bool
    {
        return $this->fixedPitch;
    }

    // ------------------------------------------------------------------
    // Embedding
    // ------------------------------------------------------------------

    public function embed(ObjectStore $store, ?PdfReference $ref = null): PdfReference
    {
        $used = $this->used;
        ksort($used);
        $tag = '';
        $hash = crc32(implode(',', array_keys($used)) . $this->key);
        for ($i = 0; $i < 6; $i++) {
            $tag .= chr(65 + $hash % 26);
            $hash = intdiv($hash, 26);
        }
        $baseName = $tag . '+' . $this->psName;

        if ($this->cff) {
            $fontFile = $store->addStream($this->r->data(), ['Subtype' => 'OpenType']);
            $fileKey = 'FontFile3';
        } else {
            $program = (new TrueTypeSubsetter($this->r, $this->tables, $this->numGlyphs, $this->indexToLocFormat))
                ->subset(array_keys($used));
            $fontFile = $store->addStream($program, ['Length1' => strlen($program)]);
            $fileKey = 'FontFile2';
        }

        $flags = 4; // symbolic
        if ($this->fixedPitch) {
            $flags |= 1;
        }
        if ($this->isItalic()) {
            $flags |= 64;
        }
        $s = $this->scale;
        $descriptor = $store->add([
            'Type' => 'FontDescriptor',
            'FontName' => $baseName,
            'Flags' => $flags,
            'FontBBox' => [
                (int) round($this->bbox[0] * $s), (int) round($this->bbox[1] * $s),
                (int) round($this->bbox[2] * $s), (int) round($this->bbox[3] * $s),
            ],
            'ItalicAngle' => $this->italicAngle,
            'Ascent' => (int) round($this->ascent),
            'Descent' => (int) round($this->descent),
            'CapHeight' => (int) round($this->capHeight),
            'XHeight' => (int) round($this->xHeight),
            'StemV' => $this->isBold() ? 140 : 80,
            $fileKey => $fontFile,
        ]);

        $w = [];
        $runStart = null;
        $run = [];
        $prev = -2;
        foreach (array_keys($used) as $gid) {
            if ($gid !== $prev + 1 && $run) {
                $w[] = $runStart;
                $w[] = $run;
                $run = [];
            }
            if (!$run) {
                $runStart = $gid;
            }
            $run[] = (int) round(($this->advances[$gid] ?? 0) * $s);
            $prev = $gid;
        }
        if ($run) {
            $w[] = $runStart;
            $w[] = $run;
        }

        $cid = [
            'Type' => 'Font',
            'Subtype' => $this->cff ? 'CIDFontType0' : 'CIDFontType2',
            'BaseFont' => $baseName,
            'CIDSystemInfo' => ['Registry' => PdfString::text('Adobe'), 'Ordering' => PdfString::text('Identity'), 'Supplement' => 0],
            'FontDescriptor' => $descriptor,
            'DW' => (int) round(($this->advances[0] ?? 1000) * $s),
            'W' => $w,
        ];
        if (!$this->cff) {
            $cid['CIDToGIDMap'] = new PdfName('Identity');
        }
        $cidRef = $store->add($cid);
        $toUnicode = $store->addStream($this->toUnicodeCMap($used));

        return $store->add([
            'Type' => 'Font',
            'Subtype' => 'Type0',
            'BaseFont' => $baseName,
            'Encoding' => 'Identity-H',
            'DescendantFonts' => [$cidRef],
            'ToUnicode' => $toUnicode,
        ], $ref);
    }

    /** @param array<int,int> $used gid => code point */
    private function toUnicodeCMap(array $used): string
    {
        $out = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
            . "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            . "/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n"
            . "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
        foreach (array_chunk($used, 100, true) as $chunk) {
            $out .= count($chunk) . " beginbfchar\n";
            foreach ($chunk as $gid => $cp) {
                $out .= sprintf('<%04X> <%s>', $gid, strtoupper(bin2hex(mb_convert_encoding(mb_chr($cp, 'UTF-8'), 'UTF-16BE', 'UTF-8')))) . "\n";
            }
            $out .= "endbfchar\n";
        }
        return $out . "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
    }
}
