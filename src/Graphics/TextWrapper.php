<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Graphics;

use Callismart\PhpPdf\Font\FontFace;

/**
 * Greedy word wrapping for plain text.
 */
final class TextWrapper
{
    /**
     * @return list<string> lines
     */
    public static function wrap(string $text, FontFace $face, float $size, float $maxWidth, float $letterSpacing = 0.0): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $paragraph) {
            $words = preg_split('/[ \t]+/', $paragraph) ?: [];
            $line = '';
            foreach ($words as $word) {
                $candidate = $line === '' ? $word : $line . ' ' . $word;
                if ($line !== '' && $face->width($candidate, $size, $letterSpacing) > $maxWidth) {
                    $out[] = $line;
                    $line = $word;
                } else {
                    $line = $candidate;
                }
                // Break words that are longer than a full line.
                while ($face->width($line, $size, $letterSpacing) > $maxWidth && mb_strlen($line) > 1) {
                    $chars = mb_str_split($line);
                    $part = '';
                    foreach ($chars as $i => $ch) {
                        if ($part !== '' && $face->width($part . $ch, $size, $letterSpacing) > $maxWidth) {
                            break;
                        }
                        $part .= $ch;
                    }
                    $out[] = $part;
                    $line = mb_substr($line, mb_strlen($part));
                }
            }
            $out[] = $line;
        }
        return $out;
    }
}
