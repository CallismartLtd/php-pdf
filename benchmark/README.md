# Benchmark: php-pdf against other PHP PDF libraries

This directory measures `callismart/php-pdf` against the established PHP
PDF libraries on the same jobs. It is a separate Composer project, so it is
not part of the library: it is left out of the package (`export-ignore`),
and none of the libraries it compares becomes a dependency.

| Library | Version | Kind |
|---|---|---|
| [callismart/php-pdf](https://github.com/CallismartLtd/php-pdf) | this repository | drawing API and HTML/CSS |
| [setasign/fpdf](https://github.com/Setasign/FPDF) | 1.9 | drawing API |
| [tecnickcom/tcpdf](https://github.com/tecnickcom/TCPDF) | 6.11 | drawing API and HTML |
| [dompdf/dompdf](https://github.com/dompdf/dompdf) | 3.1 | HTML/CSS |
| [mpdf/mpdf](https://github.com/mpdf/mpdf) | 8.3 | HTML/CSS |

The latest results are in [RESULTS.md](RESULTS.md). Summary, as warm time per document:

| Scenario | php-pdf | Fastest other | Others |
|---|---:|---|---|
| HTML invoice, 500 rows | **252 ms** | mPDF 534 ms (2.1×) | TCPDF 539 ms, Dompdf 1,274 ms (5.1×) |
| HTML, embedded Unicode font | **113 ms** | TCPDF 238 ms (2.1×) | Dompdf 251 ms, mPDF 587 ms (5.2×) |
| Text report, drawing API | 24.5 ms | **FPDF 11.3 ms (0.46×)** | TCPDF 209 ms (8.5×) |
| Images, drawing API | 8.8 ms | **FPDF 5.9 ms (0.66×)** | TCPDF 11.3 ms (1.3×) |
| Hello world | 0.2 ms | FPDF 0.2 ms | TCPDF 0.8 ms, mPDF 1.6 ms, Dompdf 3.5 ms |

php-pdf is the fastest HTML-to-PDF engine here: about twice as fast as the
next one and five times as fast as the slowest. It also uses the least
memory on the HTML invoice.

With the drawing API it beats TCPDF but not FPDF. FPDF does less work per
call: no Unicode, no font fallback, no bidirectional text. php-pdf's
files are larger in the HTML scenarios: it positions each word on its own,
where the others write a line at a time.

## Running it

```sh
cd benchmark
composer install
php run.php                                  # every scenario and library
php run.php --markdown=RESULTS.md            # also write the tables
php run.php --scenario=html-invoice --library=php-pdf --library=Dompdf --runs=3
```

Options:
- `--runs`: fresh processes per library (default 5).
- `--warm`: warm repeats in each process (default 5).
- `--scenario` and `--library`: run a subset. Both can be repeated.

What it needs:
- PHP 8.1+ with gd, mbstring and zlib.
- DejaVu Sans for the Unicode scenario, from `/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf` or the path in `BENCH_FONT`.
- poppler-utils (`pdfinfo`, `pdftotext`), optionally, for the output checks.

The documents are written to `var/out/`, so you can open them and compare.

## Scenarios

Every library gets the same input: text, table rows and image files made
deterministically by `fixtures.php`. Each library uses its usual API for
the job.

| Scenario | What it makes | Libraries |
|---|---|---|
| `hello` | One page, one line of text: the fixed cost of each library | all |
| `text-report` | 400 justified paragraphs of Helvetica flowing over ~35 pages, with page numbers | drawing APIs: php-pdf, FPDF, TCPDF |
| `html-invoice` | An invoice with a 500-row CSS-styled table (~13 pages) | HTML engines: php-pdf, Dompdf, mPDF, TCPDF |
| `html-unicode` | 150 paragraphs of Latin, Greek, Cyrillic and Vietnamese in embedded DejaVu Sans | HTML engines |
| `images` | 50 pages, each with an 800 × 600 JPEG, an 800 × 600 PNG and a caption | drawing APIs |

## Method

- **Fresh processes.** Every measurement runs `worker.php` in a new PHP process (OPcache off on the CLI), so libraries cannot share state.
- **Input made before timing.** The input is made before the clock starts.
- **Cold:** the first document in the process. This includes loading and compiling the library's code, as in a PHP request without OPcache.
- **Warm:** the same document made again in that process. This is what a long-running worker, or a server with OPcache, pays per document.
- **Medians.** Times are medians: of the cold runs, one per process, and of all the warm runs.
- **Peak memory:** the extra memory the first document needed, above what the process used before. It includes the library's compiled code.
- **File size:** the size of the PDF written.
- **Page count and text check.** `pdfinfo` gives the page count. `pdftotext` checks that a piece of text from the end of the document can be extracted, which shows the whole document was made and is searchable.
- **Priming run.** Before the measured runs, one run fills any cache a library keeps on disk; mPDF, for one, caches font data in `var/mpdf`.

## Fairness notes

- **Fonts in the HTML invoice.** mPDF runs in core-font mode (`'mode' => 'c'`), as the other libraries use Helvetica there. Its default mode would embed DejaVu, which is slower and makes bigger files.
- **Fonts in the Unicode scenario.** Each library embeds the DejaVu Sans it ships with. php-pdf ships no fonts, so it uses the system copy. The versions differ slightly, which affects file size a little.
- **The libraries do not all lay out the same.**
  - Page counts differ slightly between HTML engines, because default margins, line heights and table cell padding are not the same.
  - TCPDF's `writeHTML()` supports far less CSS than the others: it ignores much of the invoice's stylesheet, which makes its job lighter.
  - Dompdf and mPDF support about as much CSS as php-pdf for these documents.
- **FPDF does the least.** FPDF is a small, low-level library: no Unicode, no HTML, no layout beyond `MultiCell`. It is the fastest possible baseline for the drawing-API scenarios, not a like-for-like competitor.
- **Machine noise.** The numbers come from one machine. Run it on yours: shared or virtual machines vary by 10–20% between runs.
