<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Font;

/**
 * Builds a reduced TrueType font program containing only selected glyphs.
 *
 * Glyph ids are preserved (unused glyphs become empty) so the PDF can use
 * an Identity CID-to-GID mapping; only the outline data shrinks.
 */
final class TrueTypeSubsetter
{
    private const KEEP = ['head', 'hhea', 'maxp', 'hmtx', 'cvt ', 'fpgm', 'prep', 'OS/2'];

    /** @param array<string,array{int,int}> $tables */
    public function __construct(
        private readonly BinaryReader $r,
        private readonly array $tables,
        private readonly int $numGlyphs,
        private readonly int $indexToLocFormat,
    ) {
    }

    /** @param list<int> $glyphs */
    public function subset(array $glyphs): string
    {
        $data = $this->r->data();
        $loca = $this->readLoca();
        [$glyfOff] = $this->tables['glyf'];

        $keep = [0 => true];
        $queue = $glyphs;
        while ($queue) {
            $g = array_pop($queue);
            if (isset($keep[$g]) && $g !== 0) {
                continue;
            }
            $keep[$g] = true;
            if ($g >= $this->numGlyphs) {
                continue;
            }
            $start = $loca[$g];
            $len = $loca[$g + 1] - $start;
            if ($len <= 10) {
                continue;
            }
            $p = $glyfOff + $start;
            if ($this->r->i16At($p) >= 0) {
                continue;
            }
            // Composite glyph: queue its components.
            $p += 10;
            do {
                $flags = $this->r->u16At($p);
                $component = $this->r->u16At($p + 2);
                if (!isset($keep[$component])) {
                    $queue[] = $component;
                }
                $p += 4 + (($flags & 0x0001) ? 4 : 2);
                if ($flags & 0x0008) {
                    $p += 2;
                } elseif ($flags & 0x0040) {
                    $p += 4;
                } elseif ($flags & 0x0080) {
                    $p += 8;
                }
            } while ($flags & 0x0020);
        }

        $glyf = '';
        $newLoca = '';
        for ($g = 0; $g < $this->numGlyphs; $g++) {
            $newLoca .= pack('N', strlen($glyf));
            if (isset($keep[$g])) {
                $chunk = substr($data, $glyfOff + $loca[$g], $loca[$g + 1] - $loca[$g]);
                $glyf .= $chunk . str_repeat("\0", (4 - strlen($chunk) % 4) % 4);
            }
        }
        $newLoca .= pack('N', strlen($glyf));

        $out = [];
        foreach (self::KEEP as $tag) {
            if (isset($this->tables[$tag])) {
                [$o, $l] = $this->tables[$tag];
                $out[$tag] = substr($data, $o, $l);
            }
        }
        // head: zero checkSumAdjustment and switch to long loca offsets
        $out['head'] = substr_replace($out['head'], "\0\0\0\0", 8, 4);
        $out['head'] = substr_replace($out['head'], pack('n', 1), 50, 2);
        $out['loca'] = $newLoca;
        $out['glyf'] = $glyf;
        ksort($out, SORT_STRING);

        $font = $this->assemble($out);
        $adjust = (0xB1B0AFBA - self::checksum($font)) & 0xFFFFFFFF;
        $headPos = strpos($font, 'head') ?: 0;
        $headOff = unpack('N', substr($font, $headPos + 8, 4))[1];
        return substr_replace($font, pack('N', $adjust), $headOff + 8, 4);
    }

    /** @return list<int> */
    private function readLoca(): array
    {
        [$o, $l] = $this->tables['loca'];
        $n = $this->numGlyphs + 1;
        if ($this->indexToLocFormat === 0) {
            $vals = array_values(unpack("n{$n}", $this->r->data(), $o));
            return array_map(fn ($v) => $v * 2, $vals);
        }
        return array_values(unpack("N{$n}", $this->r->data(), $o));
    }

    /** @param array<string,string> $tables */
    private function assemble(array $tables): string
    {
        $n = count($tables);
        $entrySelector = (int) floor(log($n, 2));
        $searchRange = (2 ** $entrySelector) * 16;
        $header = pack('Nnnnn', 0x00010000, $n, $searchRange, $entrySelector, $n * 16 - $searchRange);
        $offset = 12 + 16 * $n;
        $dir = '';
        $body = '';
        foreach ($tables as $tag => $content) {
            $dir .= $tag . pack('NNN', self::checksum($content), $offset, strlen($content));
            $padded = $content . str_repeat("\0", (4 - strlen($content) % 4) % 4);
            $body .= $padded;
            $offset += strlen($padded);
        }
        return $header . $dir . $body;
    }

    private static function checksum(string $data): int
    {
        $data .= str_repeat("\0", (4 - strlen($data) % 4) % 4);
        $sum = 0;
        foreach (unpack('N*', $data) as $v) {
            $sum = ($sum + $v) & 0xFFFFFFFF;
        }
        return $sum;
    }
}
