<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html\Css;

/**
 * Parsed CSS: style rules plus @font-face and @page rules.
 */
final class Stylesheet
{
    /** @var list<array{selector:Selector,declarations:list<array{string,string,bool}>,order:int}> */
    public array $rules = [];
    /** @var list<array<string,string>> */
    public array $fontFaces = [];
    /** @var list<array{selector:string,declarations:list<array{string,string,bool}>,margins:array<string,list<array{string,string,bool}>>}> */
    public array $pageRules = [];

    public function merge(self $other): void
    {
        foreach ($other->rules as $r) {
            $this->rules[] = $r;
        }
        foreach ($other->fontFaces as $f) {
            $this->fontFaces[] = $f;
        }
        foreach ($other->pageRules as $p) {
            $this->pageRules[] = $p;
        }
    }
}
