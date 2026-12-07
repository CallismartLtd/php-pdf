<?php

/**
 * SVG drawn as vectors: on a fluent page, in <img>, as a CSS background
 * and inline <svg> that inherits colour from the surrounding HTML.
 *
 *   php examples/05-svg.php
 */

declare( strict_types=1 );

require __DIR__ . '/../vendor/autoload.php';

use Callismart\PhpPdf\Document;

@mkdir( __DIR__ . '/output' );

$chart = <<<'SVG'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 240">
	<style>
		.bar { fill: url(#bar) }
		.label { font: 12px sans-serif; fill: #475569; text-anchor: middle }
	</style>
	<defs>
		<linearGradient id="bar" x1="0" y1="0" x2="0" y2="1">
			<stop offset="0" stop-color="#60a5fa"/>
			<stop offset="1" stop-color="#1e3a8a"/>
		</linearGradient>
	</defs>
	<rect width="400" height="240" rx="12" fill="#f8fafc" stroke="#cbd5e1"/>
	<g transform="translate(40 30)">
		<rect class="bar" x="0" y="90" width="50" height="90"/>
		<rect class="bar" x="80" y="50" width="50" height="130"/>
		<rect class="bar" x="160" y="20" width="50" height="160"/>
		<rect class="bar" x="240" y="70" width="50" height="110"/>
		<polyline points="25,85 105,45 185,15 265,65" fill="none" stroke="#dc2626" stroke-width="3" stroke-linejoin="round"/>
		<path d="M0 180 H320" stroke="#94a3b8" stroke-dasharray="4 3"/>
		<text class="label" x="25" y="198">Q1</text>
		<text class="label" x="105" y="198">Q2</text>
		<text class="label" x="185" y="198">Q3</text>
		<text class="label" x="265" y="198">Q4</text>
	</g>
</svg>
SVG;

$doc = Document::create( 'A4' );

// 1. Fluent API: SVG markup, a file path or a data: URI all work.
$doc->addPage()
	->font( 'helvetica', 18, 'bold' )->text( 20, 20, 'SVG on a fluent page' )
	->image( $chart, 20, 30, 170 )
	->image( $chart, 20, 140, 60 )
	->end();

// 2. HTML: <img>, backgrounds and inline <svg>.
$dataUri = 'data:image/svg+xml;base64,' . base64_encode( $chart );
$dots = 'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><circle cx="5" cy="5" r="2" fill="#cbd5e1"/></svg>' );
$doc->html( <<<HTML
<style>
	body { font-family: sans-serif; color: #0f172a }
	.banner { padding: 16px; background: url("{$dots}") 0 0 / 12px repeat; border-radius: 8px }
	.icon { width: 1.2em; height: 1.2em; vertical-align: -0.2em; fill: currentColor }
	.ok { color: #16a34a } .warn { color: #d97706 }
</style>
<div class="banner"><h1>SVG in HTML</h1></div>
<p><img src="{$dataUri}" style="width: 60%"></p>
<p class="ok"><svg class="icon" viewBox="0 0 24 24"><path d="M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4z"/></svg> Inline icons inherit the text colour.</p>
<p class="warn"><svg class="icon" viewBox="0 0 24 24"><path d="M1 21h22L12 2 1 21zm12-3h-2v-2h2v2zm0-4h-2v-4h2v4z"/></svg> Same icon markup, different colour.</p>
HTML );

$doc->save( __DIR__ . '/output/05-svg.pdf' );
echo "Wrote examples/output/05-svg.pdf\n";
