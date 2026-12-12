<?php

/** Pages of JPEG photos and PNG charts, with the drawing API. */

declare( strict_types=1 );

use Callismart\PhpPdf\Document;

const IMAGE_PAGES = 50;
const IMAGE_FILES = 25; // each image appears on two pages: libraries should embed it once

return [
	'title' => 'Images (drawing API)',
	'description' => IMAGE_PAGES . ' A4 pages, each with an 800 × 600 JPEG photo, an 800 × 600 PNG chart and a caption. ' . IMAGE_FILES . ' distinct files of each kind, so every image is used twice.',
	'expect' => 'Figure ' . IMAGE_PAGES,
	'input' => static fn () : array => Fixtures::images( IMAGE_FILES ),
	'libraries' => [
		'php-pdf' => static function ( array $in, string $out ) : void {
			$doc = Document::create();
			for ( $i = 0; $i < IMAGE_PAGES; $i++ ) {
				$doc->addPage()
					->image( $in['jpeg'][$i % IMAGE_FILES], 20, 20, 170, 127.5 )
					->image( $in['png'][$i % IMAGE_FILES], 20, 152, 170, 127.5 )
					->font( 'helvetica', 10 )->text( 20, 282, 'Figure ' . ( $i + 1 ) );
			}
			$doc->save( $out );
		},
		'FPDF' => static function ( array $in, string $out ) : void {
			$pdf = new FPDF( 'P', 'mm', 'A4' );
			$pdf->SetAutoPageBreak( false );
			$pdf->SetFont( 'Helvetica', '', 10 );
			for ( $i = 0; $i < IMAGE_PAGES; $i++ ) {
				$pdf->AddPage();
				$pdf->Image( $in['jpeg'][$i % IMAGE_FILES], 20, 20, 170, 127.5 );
				$pdf->Image( $in['png'][$i % IMAGE_FILES], 20, 152, 170, 127.5 );
				$pdf->Text( 20, 285, 'Figure ' . ( $i + 1 ) );
			}
			$pdf->Output( 'F', $out );
		},
		'TCPDF' => static function ( array $in, string $out ) : void {
			$pdf = new TCPDF( 'P', 'mm', 'A4', true, 'UTF-8', false );
			$pdf->setPrintHeader( false );
			$pdf->setPrintFooter( false );
			$pdf->SetAutoPageBreak( false );
			$pdf->SetFont( 'helvetica', '', 10 );
			for ( $i = 0; $i < IMAGE_PAGES; $i++ ) {
				$pdf->AddPage();
				$pdf->Image( $in['jpeg'][$i % IMAGE_FILES], 20, 20, 170, 127.5 );
				$pdf->Image( $in['png'][$i % IMAGE_FILES], 20, 152, 170, 127.5 );
				$pdf->Text( 20, 282, 'Figure ' . ( $i + 1 ) );
			}
			$pdf->Output( $out, 'F' );
		},
	],
];
