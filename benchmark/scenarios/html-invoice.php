<?php

/** A long styled HTML table: the typical invoice or report job. */

declare( strict_types=1 );

use Callismart\PhpPdf\Document;

const INVOICE_ROWS = 500;

return [
	'title' => 'HTML invoice',
	'description' => 'An HTML invoice with a ' . INVOICE_ROWS . '-row table styled with a CSS stylesheet (header colours, zebra rows, borders, right-aligned numbers), in Helvetica, over many A4 pages.',
	'expect' => sprintf( 'SKU-%05d', INVOICE_ROWS ),
	'input' => static fn () : array => ['html' => Fixtures::invoiceHtml( INVOICE_ROWS )],
	'libraries' => [
		'php-pdf' => static function ( array $in, string $out ) : void {
			Document::create()->html( $in['html'] )->save( $out );
		},
		'Dompdf' => static function ( array $in, string $out ) : void {
			$dompdf = new Dompdf\Dompdf();
			$dompdf->setPaper( 'A4' );
			$dompdf->loadHtml( $in['html'] );
			$dompdf->render();
			file_put_contents( $out, $dompdf->output() );
		},
		'mPDF' => static function ( array $in, string $out ) : void {
			// core fonts, as the others use: mPDF's default would embed DejaVu
			$mpdf = new Mpdf\Mpdf( ['tempDir' => Fixtures::DIR . '/mpdf', 'mode' => 'c', 'format' => 'A4'] );
			$mpdf->WriteHTML( $in['html'] );
			$mpdf->Output( $out, 'F' );
		},
		'TCPDF' => static function ( array $in, string $out ) : void {
			$pdf = new TCPDF( 'P', 'mm', 'A4', true, 'UTF-8', false );
			$pdf->setPrintHeader( false );
			$pdf->setPrintFooter( false );
			$pdf->AddPage();
			$pdf->writeHTML( $in['html'] );
			$pdf->Output( $out, 'F' );
		},
	],
];
