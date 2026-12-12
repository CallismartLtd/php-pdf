<?php

/** The smallest useful document: start-up cost of each library. */

declare( strict_types=1 );

use Callismart\PhpPdf\Document;

return [
	'title' => 'Hello world',
	'description' => 'One A4 page with one line of text in Helvetica. Measures the fixed cost of each library.',
	'expect' => 'Hello, world!',
	'input' => static fn () : array => ['html' => '<p style="font-family: Helvetica; font-size: 16pt">Hello, world!</p>'],
	'libraries' => [
		'php-pdf' => static function ( array $in, string $out ) : void {
			$doc = Document::create();
			$doc->addPage()->font( 'helvetica', 16 )->text( 20, 20, 'Hello, world!' );
			$doc->save( $out );
		},
		'php-pdf (HTML)' => static function ( array $in, string $out ) : void {
			Document::create()->html( $in['html'] )->save( $out );
		},
		'FPDF' => static function ( array $in, string $out ) : void {
			$pdf = new FPDF( 'P', 'mm', 'A4' );
			$pdf->AddPage();
			$pdf->SetFont( 'Helvetica', '', 16 );
			$pdf->Text( 20, 25, 'Hello, world!' );
			$pdf->Output( 'F', $out );
		},
		'TCPDF' => static function ( array $in, string $out ) : void {
			$pdf = new TCPDF( 'P', 'mm', 'A4', true, 'UTF-8', false );
			$pdf->setPrintHeader( false );
			$pdf->setPrintFooter( false );
			$pdf->AddPage();
			$pdf->SetFont( 'helvetica', '', 16 );
			$pdf->Text( 20, 20, 'Hello, world!' );
			$pdf->Output( $out, 'F' );
		},
		'Dompdf' => static function ( array $in, string $out ) : void {
			$dompdf = new Dompdf\Dompdf();
			$dompdf->setPaper( 'A4' );
			$dompdf->loadHtml( $in['html'] );
			$dompdf->render();
			file_put_contents( $out, $dompdf->output() );
		},
		'mPDF' => static function ( array $in, string $out ) : void {
			$mpdf = new Mpdf\Mpdf( ['tempDir' => Fixtures::DIR . '/mpdf', 'mode' => 'c', 'format' => 'A4'] );
			$mpdf->WriteHTML( $in['html'] );
			$mpdf->Output( $out, 'F' );
		},
	],
];
