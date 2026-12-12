<?php

/** HTML in an embedded TrueType font with text in several scripts. */

declare( strict_types=1 );

use Callismart\PhpPdf\Document;

const UNICODE_PARAGRAPHS = 150;

return [
	'title' => 'HTML with an embedded Unicode font',
	'description' => UNICODE_PARAGRAPHS . ' justified paragraphs mixing Latin, Greek, Cyrillic and Vietnamese, with headings, in DejaVu Sans (embedded as a subset). Each library uses the DejaVu Sans it ships with; php-pdf, which ships no fonts, uses the system copy.',
	'expect' => 'здравствуйте',
	'input' => static fn () : array => ['html' => Fixtures::unicodeHtml( UNICODE_PARAGRAPHS ), 'font' => Fixtures::font()],
	'libraries' => [
		'php-pdf' => static function ( array $in, string $out ) : void {
			Document::create()->registerFont( 'DejaVu Sans', $in['font'] )->html( $in['html'] )->save( $out );
		},
		'Dompdf' => static function ( array $in, string $out ) : void {
			$dompdf = new Dompdf\Dompdf();
			$dompdf->setPaper( 'A4' );
			$dompdf->loadHtml( $in['html'] );
			$dompdf->render();
			file_put_contents( $out, $dompdf->output() );
		},
		'mPDF' => static function ( array $in, string $out ) : void {
			$mpdf = new Mpdf\Mpdf( ['tempDir' => Fixtures::DIR . '/mpdf', 'format' => 'A4'] );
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
