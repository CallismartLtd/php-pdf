# Benchmark results

- Date: 2026-12-12
- PHP 8.3.6 (CLI, OPcache off), Linux, Intel(R) Xeon(R) Processor @ 2.30GHz
- callismart/php-pdf dev-benchmark/library-comparison, dompdf/dompdf v3.1.6, mpdf/mpdf v8.3.2, tecnickcom/tcpdf 6.11.4, setasign/fpdf 1.9.0
- 7 fresh processes per library; each makes the document once cold, then 5 times warm. Times are medians.


## Hello world

One A4 page with one line of text in Helvetica. Measures the fixed cost of each library.

| Library | Warm | Cold | vs php-pdf (warm) | Peak memory | File size | Pages | Text found |
|---|---:|---:|---:|---:|---:|---:|:---:|
| **php-pdf** | 0.2 ms | 5.3 ms | 1.00× | 1.7 MB | 2.2 KB | 1 | yes |
| FPDF | 0.2 ms | 1.5 ms | 1.04× | 797.0 KB | 1.3 KB | 1 | yes |
| **php-pdf (HTML)** | 0.7 ms | 15.5 ms | 3.01× | 3.6 MB | 2.3 KB | 1 | yes |
| TCPDF | 0.8 ms | 23.9 ms | 3.29× | 8.6 MB | 6.6 KB | 1 | yes |
| mPDF | 1.6 ms | 43.0 ms | 6.90× | 11.0 MB | 1.4 KB | 1 | yes |
| Dompdf | 3.5 ms | 20.4 ms | 15.16× | 4.5 MB | 1.1 KB | 1 | yes |


## Text report (drawing API)

400 justified paragraphs of Helvetica 10 pt flowing over A4 pages with 20 mm margins, a title and a page number on every page.

| Library | Warm | Cold | vs php-pdf (warm) | Peak memory | File size | Pages | Text found |
|---|---:|---:|---:|---:|---:|---:|:---:|
| FPDF | 11.3 ms | 12.9 ms | 0.46× | 1.2 MB | 79.1 KB | 35 | yes |
| **php-pdf** | 24.5 ms | 30.6 ms | 1.00× | 2.5 MB | 91.1 KB | 35 | yes |
| TCPDF | 209 ms | 235 ms | 8.54× | 8.6 MB | 110.5 KB | 35 | yes |


## HTML invoice

An HTML invoice with a 500-row table styled with a CSS stylesheet (header colours, zebra rows, borders, right-aligned numbers), in Helvetica, over many A4 pages.

| Library | Warm | Cold | vs php-pdf (warm) | Peak memory | File size | Pages | Text found |
|---|---:|---:|---:|---:|---:|---:|:---:|
| **php-pdf** | 252 ms | 275 ms | 1.00× | 28.6 MB | 78.3 KB | 14 | yes |
| mPDF | 534 ms | 583 ms | 2.12× | 31.8 MB | 54.8 KB | 13 | yes |
| TCPDF | 539 ms | 582 ms | 2.14× | 43.7 MB | 70.4 KB | 11 | yes |
| Dompdf | 1,274 ms | 1,099 ms | 5.06× | 63.7 MB | 56.5 KB | 13 | yes |


## HTML with an embedded Unicode font

150 justified paragraphs mixing Latin, Greek, Cyrillic and Vietnamese, with headings, in DejaVu Sans (embedded as a subset). Each library uses the DejaVu Sans it ships with; php-pdf, which ships no fonts, uses the system copy.

| Library | Warm | Cold | vs php-pdf (warm) | Peak memory | File size | Pages | Text found |
|---|---:|---:|---:|---:|---:|---:|:---:|
| **php-pdf** | 113 ms | 142 ms | 1.00× | 28.9 MB | 138.2 KB | 18 | yes |
| TCPDF | 238 ms | 272 ms | 2.11× | 13.2 MB | 166.4 KB | 17 | yes |
| Dompdf | 251 ms | 278 ms | 2.22× | 24.7 MB | 82.8 KB | 20 | yes |
| mPDF | 587 ms | 630 ms | 5.20× | 15.4 MB | 110.0 KB | 16 | yes |


## Images (drawing API)

50 A4 pages, each with an 800 × 600 JPEG photo, an 800 × 600 PNG chart and a caption. 25 distinct files of each kind, so every image is used twice.

| Library | Warm | Cold | vs php-pdf (warm) | Peak memory | File size | Pages | Text found |
|---|---:|---:|---:|---:|---:|---:|:---:|
| FPDF | 5.9 ms | 7.5 ms | 0.66× | 5.7 MB | 4.8 MB | 50 | yes |
| **php-pdf** | 8.8 ms | 17.6 ms | 1.00× | 15.9 MB | 4.8 MB | 50 | yes |
| TCPDF | 11.3 ms | 35.8 ms | 1.28× | 16.1 MB | 4.8 MB | 50 | yes |
