<?php

/**
 * Barcodes and QR codes from the fluent API and from HTML: a shipping
 * label and a product sheet.
 *
 *   php examples/06-barcodes.php
 */

declare( strict_types=1 );

require __DIR__ . '/../vendor/autoload.php';

use Callismart\PhpPdf\Barcode\Barcode;
use Callismart\PhpPdf\Document;

@mkdir( __DIR__ . '/output' );

$doc = Document::create( 'A4' );

// 1. Fluent API: every symbology, sized in document units (mm).
$doc->addPage()
	->font( 'helvetica', 16, 'bold' )->text( 20, 20, 'Barcodes on a fluent page' )
	->font( 'helvetica', 9 )
	->text( 20, 29, 'EAN-13' )->barcode( Barcode::ean13( '400638133393' ), 20, 35, 45 )
	->text( 80, 29, 'EAN-8' )->barcode( Barcode::ean8( '9638507' ), 80, 35, 32 )
	->text( 130, 29, 'UPC-A' )->barcode( Barcode::upca( '03600029145' ), 130, 35, 45 )
	->text( 20, 79, 'Code 128' )->barcode( Barcode::code128( 'ZX81-2026-000417' ), 20, 85, 80, 20 )
	->text( 120, 79, 'Code 39 with check character' )->barcode( Barcode::code39( 'PDF-39', true ), 120, 85, 60, 20 )
	->text( 20, 119, 'QR, level M' )->qrCode( 'https://example.com/invoice/2026-0042', 20, 125, 40 )
	->text( 70, 119, 'QR, level H, coloured' )
	->barcode( Barcode::qr( 'Colours and backgrounds work too', 'H' )->color( '#1e3a8a' )->background( '#fef3c7' ), 70, 125, 40 )
	->end();

// 2. HTML: <barcode> elements sized and coloured with CSS.
$doc->html( <<<'HTML'
<style>
	@page { margin: 15mm }
	body { font-family: sans-serif; font-size: 10pt }
	.label { width: 100mm; border: 2px solid #111; padding: 4mm; display: grid; grid-template-columns: 30mm 1fr; gap: 4mm }
	.label barcode[type=qr] { width: 30mm; height: 30mm }
	.label .track { grid-column: 1 / 3; width: 100%; height: 18mm; display: block }
	h2 { margin: 0 0 2mm; font-size: 13pt }
	table { border-collapse: collapse; margin-top: 10mm }
	td, th { border: 1px solid #ccc; padding: 2mm 3mm; text-align: left }
	td barcode { width: 38mm; height: 14mm }
</style>
<div class="label">
	<barcode type="qr" value="https://example.com/track/ZX81-2026-000417" ec="Q"></barcode>
	<div>
		<h2>Parcel ZX81-2026</h2>
		Ada Lovelace<br>12 Analytical Way<br>London NW1 2DB
	</div>
	<barcode class="track" type="code128">ZX81-2026-000417</barcode>
</div>

<table>
	<tr><th>Product</th><th>SKU</th><th>Barcode</th></tr>
	<tr><td>Notebook</td><td>NB-A5</td><td><barcode type="ean13" value="590123412345"></barcode></td></tr>
	<tr><td>Pencil</td><td>PC-HB</td><td><barcode type="ean8" value="9638507" style="color:#1d4ed8"></barcode></td></tr>
</table>
HTML );

$doc->save( __DIR__ . '/output/06-barcodes.pdf' );
echo "Wrote examples/output/06-barcodes.pdf\n";
