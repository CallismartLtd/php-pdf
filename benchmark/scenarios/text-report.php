<?php

/** Many pages of wrapped, justified text in a standard font, with the drawing API. */

declare( strict_types=1 );

use Callismart\PhpPdf\Document;

const TEXT_PARAGRAPHS = 400;

return [
	'title' => 'Text report (drawing API)',
	'description' => TEXT_PARAGRAPHS . ' justified paragraphs of Helvetica 10 pt flowing over A4 pages with 20 mm margins, a title and a page number on every page.',
	'expect' => 'Page 2 of',
	'input' => static fn () : array => ['paragraphs' => Fixtures::paragraphs( TEXT_PARAGRAPHS )],
	'libraries' => [
		'php-pdf' => static function ( array $in, string $out ) : void {
			$doc = Document::create()->setMargins( 20 )->pageNumbers( 'Page {page} of {pages}', 'bottom-center', 8 );
			$page = $doc->addPage()->font( 'helvetica', 16, 'bold' )->paragraph( 'Annual report', 'left', 2 )->font( 'helvetica', 10 );
			foreach ( $in['paragraphs'] as $p ) {
				$page = $page->paragraph( $p, 'justify', 2 );
			}
			$doc->save( $out );
		},
		'FPDF' => static function ( array $in, string $out ) : void {
			$pdf = new class( 'P', 'mm', 'A4' ) extends FPDF {
				public function Footer() : void {
					$this->SetY( -15 );
					$this->SetFont( 'Helvetica', '', 8 );
					$this->Cell( 0, 10, 'Page ' . $this->PageNo() . ' of {nb}', 0, 0, 'C' );
				}
			};
			$pdf->AliasNbPages();
			$pdf->SetMargins( 20, 20, 20 );
			$pdf->SetAutoPageBreak( true, 20 );
			$pdf->AddPage();
			$pdf->SetFont( 'Helvetica', 'B', 16 );
			$pdf->Cell( 0, 7, 'Annual report', 0, 1 );
			$pdf->Ln( 2 );
			$pdf->SetFont( 'Helvetica', '', 10 );
			foreach ( $in['paragraphs'] as $p ) {
				$pdf->MultiCell( 0, 4.41, $p, 0, 'J' );
				$pdf->Ln( 2 );
			}
			$pdf->Output( 'F', $out );
		},
		'TCPDF' => static function ( array $in, string $out ) : void {
			$pdf = new class( 'P', 'mm', 'A4', true, 'UTF-8', false ) extends TCPDF {
				public function Footer() : void {
					$this->SetY( -15 );
					$this->SetFont( 'helvetica', '', 8 );
					$this->Cell( 0, 10, 'Page ' . $this->getAliasNumPage() . ' of ' . $this->getAliasNbPages(), 0, 0, 'C' );
				}
			};
			$pdf->setPrintHeader( false );
			$pdf->SetMargins( 20, 20, 20 );
			$pdf->SetAutoPageBreak( true, 20 );
			$pdf->AddPage();
			$pdf->SetFont( 'helvetica', 'B', 16 );
			$pdf->Cell( 0, 7, 'Annual report', 0, 1 );
			$pdf->Ln( 2 );
			$pdf->SetFont( 'helvetica', '', 10 );
			foreach ( $in['paragraphs'] as $p ) {
				$pdf->MultiCell( 0, 4.41, $p, 0, 'J', false, 1 );
				$pdf->Ln( 2 );
			}
			$pdf->Output( $out, 'F' );
		},
	],
];
