<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Html;

/**
 * Options for HTML rendering.
 */
final class HtmlOptions
{
    /** Directory (or URL prefix) that relative src/href paths resolve against. */
    public ?string $basePath = null;

    /** Allow fetching http(s) resources (images, stylesheets, fonts). Off by default for safety. */
    public bool $allowRemote = false;

    /**
     * Directories local files may be read from, in addition to $basePath.
     * When neither is set, only the current working directory is allowed.
     * data: URIs are always allowed.
     *
     * @var list<string>
     */
    public array $allowedPaths = [];

    /** CSS media type used to evaluate @media rules. */
    public string $media = 'print';

    /** Additional CSS applied after the document's own styles. */
    public string $css = '';

    /** Override the page size ("A4", "Letter landscape"); otherwise @page / document default. */
    public ?string $pageSize = null;

    /** Override page margins (CSS shorthand like "2cm 1.5cm"); otherwise @page / document default. */
    public ?string $margins = null;

    /** Create PDF bookmarks (outline) from h1-h6 headings. */
    public bool $headingBookmarks = true;

    /** Copy <title>, <meta name="author|description|keywords"> and <html lang> into the PDF metadata. */
    public bool $importMetadata = true;

    /** Base font size in pixels (browser default 16px). */
    public float $baseFontSize = 16.0;

    /** Timeout in seconds for remote fetches. */
    public int $remoteTimeout = 10;

    public static function create(): self
    {
        return new self();
    }

    public function basePath(string $path): self
    {
        $this->basePath = $path;
        return $this;
    }

    public function allowRemote(bool $allow = true): self
    {
        $this->allowRemote = $allow;
        return $this;
    }

    public function allowPath(string ...$dirs): self
    {
        foreach ($dirs as $d) {
            $this->allowedPaths[] = $d;
        }
        return $this;
    }

    public function css(string $css): self
    {
        $this->css .= "\n" . $css;
        return $this;
    }

    public function media(string $media): self
    {
        $this->media = $media;
        return $this;
    }

    public function pageSize(string $size): self
    {
        $this->pageSize = $size;
        return $this;
    }

    public function margins(string $margins): self
    {
        $this->margins = $margins;
        return $this;
    }

    public function headingBookmarks(bool $on = true): self
    {
        $this->headingBookmarks = $on;
        return $this;
    }

    public function importMetadata(bool $on = true): self
    {
        $this->importMetadata = $on;
        return $this;
    }
}
