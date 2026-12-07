<?php

/**
 * Rendering an HTML document with modern CSS: custom properties, flexbox,
 * grid, tables with repeating headers, @page margin boxes and page counters.
 *
 *   php examples/02-html-invoice.php
 */

declare( strict_types=1 );

require __DIR__ . '/../vendor/autoload.php';

use Callismart\PhpPdf\Document;

@mkdir( __DIR__ . '/output' );

$rows = '';
$total = 0;
for ( $i = 1; $i <= 40; $i++ ) {
	$qty = ( $i % 4 ) + 1;
	$price = 12.5 * ( ( $i % 7 ) + 1 );
	$total += $qty * $price;
	$rows .= sprintf( '<tr><td>%d</td><td>Consulting service #%d</td><td class="num">%d</td><td class="num">€%s</td><td class="num">€%s</td></tr>',
		$i, $i, $qty, number_format( $price, 2 ), number_format( $qty * $price, 2 ) );
}
$totalFmt = number_format( $total, 2 );

$html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <title>Invoice INV-2026-0042</title>
  <meta name="author" content="Callismart Ltd">
  <meta name="keywords" content="invoice, billing">
  <style>
    :root { --brand: #0f766e; --muted: #6b7280; }
    @page {
      size: A4;
      margin: 22mm 18mm 25mm;
      @bottom-center { content: "Page " counter(page) " of " counter(pages); font: 9pt Helvetica; color: #6b7280 }
      @top-right { content: "INV-2026-0042"; font: 9pt Helvetica; color: #6b7280 }
    }
    body { font-family: Helvetica, Arial, sans-serif; font-size: 10pt; color: #1f2937; line-height: 1.4 }
    header { display: flex; justify-content: space-between; align-items: flex-start;
             border-bottom: 3px solid var(--brand); padding-bottom: 12px; margin-bottom: 18px }
    .logo { font-size: 22pt; font-weight: bold; color: var(--brand) }
    .logo small { display: block; font-size: 9pt; color: var(--muted); font-weight: normal }
    .meta { text-align: right }
    .parties { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 18px }
    .card { background: #f0fdfa; border-radius: 6px; padding: 10px 12px; border-left: 4px solid var(--brand) }
    .card h3 { margin: 0 0 4px; font-size: 9pt; text-transform: uppercase; letter-spacing: 1px; color: var(--brand) }
    table { width: 100%; border-collapse: collapse }
    thead th { background: var(--brand); color: white; text-align: left; padding: 6px 8px }
    td { padding: 5px 8px; border-bottom: 1px solid #e5e7eb }
    tbody tr:nth-child(even) td { background: #f9fafb }
    .num { text-align: right }
    .total { margin-top: 14px; margin-left: auto; width: 45%; break-inside: avoid }
    .total div { display: flex; justify-content: space-between; padding: 4px 0 }
    .total .grand { border-top: 2px solid var(--brand); font-weight: bold; font-size: 12pt; color: var(--brand) }
    .note { margin-top: 30px; padding: 10px; border: 1px dashed #9ca3af; border-radius: 4px; color: var(--muted) }
  </style>
</head>
<body>
  <header>
    <div class="logo">Callismart<small>Software &amp; Consulting</small></div>
    <div class="meta"><strong>Invoice</strong> INV-2026-0042<br>Issued 6 Dec 2026<br>Due 5 Jan 2027</div>
  </header>
  <section class="parties">
    <div class="card"><h3>From</h3>Callismart Ltd<br>1 Example Street<br>London</div>
    <div class="card"><h3>Bill to</h3>Acme Corp<br>42 Sample Road<br>Manchester</div>
  </section>
  <table>
    <thead><tr><th>#</th><th>Description</th><th class="num">Qty</th><th class="num">Unit</th><th class="num">Amount</th></tr></thead>
    <tbody>{$rows}</tbody>
  </table>
  <div class="total">
    <div><span>Subtotal</span><span>€{$totalFmt}</span></div>
    <div><span>VAT (0%)</span><span>€0.00</span></div>
    <div class="grand"><span>Total</span><span>€{$totalFmt}</span></div>
  </div>
  <p class="note">Thank you for your business. Payment by bank transfer within 30 days.</p>
</body>
</html>
HTML;

Document::fromHtml( $html )->save( __DIR__ . '/output/02-html-invoice.pdf' );
echo "Wrote examples/output/02-html-invoice.pdf\n";
