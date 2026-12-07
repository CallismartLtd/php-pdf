<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Html\Css;

/**
 * Default HTML styles (close to the WHATWG rendering section), adjusted
 * for paged media: the body has no margin because @page margins apply.
 */
final class UserAgentStyles {
	public const CSS = <<<'CSS'
html, address, blockquote, body, dd, div, dl, dt, fieldset, form, h1, h2, h3, h4, h5, h6,
header, footer, section, article, aside, nav, main, figure, figcaption, hgroup, details, summary,
ol, ul, menu, dir, p, pre, center, hr, legend, search, dialog { display: block; }
head, script, style, title, meta, link, template, base, noscript, datalist, param, source, track { display: none; }
[hidden] { display: none; }
li { display: list-item; }
table { display: table; border-collapse: separate; border-spacing: 2px; box-sizing: border-box; text-indent: 0; }
caption { display: table-caption; text-align: center; }
thead { display: table-header-group; vertical-align: middle; }
tbody { display: table-row-group; vertical-align: middle; }
tfoot { display: table-footer-group; vertical-align: middle; }
tr { display: table-row; vertical-align: inherit; }
td, th { display: table-cell; padding: 1px; vertical-align: inherit; }
th { font-weight: bold; text-align: center; }
col { display: table-column; }
colgroup { display: table-column-group; }
html { color: #000; font-size: 16px; line-height: normal; }
body { margin: 0; }
h1 { font-size: 2em; margin: 0.67em 0; font-weight: bold; break-after: avoid; }
h2 { font-size: 1.5em; margin: 0.83em 0; font-weight: bold; break-after: avoid; }
h3 { font-size: 1.17em; margin: 1em 0; font-weight: bold; break-after: avoid; }
h4 { font-size: 1em; margin: 1.33em 0; font-weight: bold; break-after: avoid; }
h5 { font-size: 0.83em; margin: 1.67em 0; font-weight: bold; break-after: avoid; }
h6 { font-size: 0.67em; margin: 2.33em 0; font-weight: bold; break-after: avoid; }
p, dl, multicol { margin: 1em 0; }
blockquote, figure { margin: 1em 40px; }
dd { margin-inline-start: 40px; }
ul, ol, menu, dir { margin: 1em 0; padding-inline-start: 40px; }
ul, menu, dir { list-style-type: disc; }
ol { list-style-type: decimal; }
ul ul, ol ul, ul ol, ol ol { margin-top: 0; margin-bottom: 0; }
ul ul, ol ul { list-style-type: circle; }
ul ul ul, ul ol ul, ol ul ul, ol ol ul { list-style-type: square; }
b, strong, th { font-weight: bold; }
i, em, cite, var, dfn, address { font-style: italic; }
u, ins { text-decoration: underline; }
s, strike, del { text-decoration: line-through; }
small { font-size: smaller; }
big { font-size: larger; }
sub { vertical-align: sub; font-size: smaller; }
sup { vertical-align: super; font-size: smaller; }
code, kbd, samp, tt, pre, listing, xmp, plaintext { font-family: monospace; }
pre, listing, xmp, plaintext { white-space: pre; margin: 1em 0; }
a:any-link { color: #0000ee; text-decoration: underline; }
mark { background-color: yellow; color: black; }
center { text-align: center; }
hr { border-style: inset; border-width: 1px; border-color: #999; margin: 0.5em 0; height: 0; }
fieldset { margin: 0 2px; padding: 0.35em 0.75em 0.625em; border: 2px groove #ccc; }
legend { padding: 0 2px; }
abbr[title] { text-decoration: underline dotted; }
img, svg, video, canvas, iframe { display: inline-block; }
input, button, select, textarea { display: inline-block; border: 1px solid #767676; padding: 1px 2px; }
input[type="checkbox" i], input[type="radio" i] { width: 12px; height: 12px; padding: 0; margin: 0 3px; vertical-align: middle; font-size: 9px; line-height: 12px; text-align: center; }
input[type="radio" i] { border-radius: 50%; }
button { padding: 1px 6px; background-color: #efefef; }
q::before { content: "\201C"; }
q::after { content: "\201D"; }
br { display: inline; }
[dir="rtl" i] { direction: rtl; unicode-bidi: isolate; }
[dir="ltr" i] { direction: ltr; unicode-bidi: isolate; }
[dir="auto" i], bdi { unicode-bidi: isolate; }
bdo { unicode-bidi: isolate-override; }
CSS;
}
