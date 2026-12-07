<?php

/**
 * Drawing a page with the fluent API: text, shapes, gradients, links,
 * bookmarks and page numbers. Uses only the built-in fonts.
 *
 *   php examples/01-fluent-api.php
 */

declare( strict_types=1 );

require __DIR__ . '/../vendor/autoload.php';

use Callismart\PhpPdf\Document;

@mkdir( __DIR__ . '/output' );

$doc = Document::create( 'A4' )
	->setUnit( 'mm' )
	->setMargins( 20 )
	->setTitle( 'Fluent API tour' )
	->setAuthor( 'Callismart' )
	->pageNumbers( 'Page {page} of {pages}', 'bottom-right' );

$doc->addPage()
	->bookmark( 'Shapes and text' )
	// Heading band with a gradient and rounded corners
	->gradient( 20, 20, 170, 28, ['#1e3a8a', '#3b82f6'], 90, 4 )
	->font( 'helvetica', 22, 'bold' )->textColor( 'white' )->text( 28, 30, 'Fluent API tour' )
	->font( 'helvetica', 10 )->text( 28, 39, 'Every call returns the page, so drawing reads top to bottom.' )

	// Shapes
	->fillColor( '#fde68a' )->strokeColor( '#b45309' )->lineWidth( 0.6 )
	->rect( 20, 60, 50, 30, 'FS', 3 )
	->fillColor( '#bbf7d0' )->strokeColor( '#15803d' )->circle( 105, 75, 15, 'FS' )
	->fillColor( '#fecaca' )->strokeColor( '#b91c1c' )->polygon( [[150, 90], [170, 60], [190, 90]], 'FS' )
	->strokeColor( '#6b7280' )->dash( [2, 1] )->line( 20, 100, 190, 100 )->dash()

	// Text: single line, wrapped box and flowing paragraphs
	->font( 'times', 12 )->textColor( '#111827' )
	->textBox( 20, 108, 80, 'A justified text box wraps at the width you give it and keeps the '
		. 'baseline grid of the selected font. Long words are broken when they do not fit.', 'justify' )
	->rotated( -8, 150, 125, fn ( $p ) => $p->font( 'helvetica', 16, 'bold' )->textColor( '#7c3aed' )->text( 150, 125, 'Rotated!', 'center' ) )
	->withOpacity( 0.35, fn ( $p ) => $p->fillColor( '#2563eb' )->circle( 170, 140, 12, 'F' ) )

	->setCursor( 150 )
	->font( 'helvetica', 11 )->textColor( '#374151' )
	->paragraph( 'paragraph() flows text from the page cursor and moves the cursor down, '
		. 'which is handy for simple reports.', 'left', 4 )
	->paragraph( 'Links can point at URLs or other pages:' )
	->textColor( '#2563eb' )->text( 20, 175, 'Visit example.com' )
	->link( 20, 175, 35, 5, 'https://example.com' )
	->text( 80, 175, 'Go to page 2' )
	->linkToPage( 80, 175, 25, 5, 2 );

$doc->addPage()
	->bookmark( 'Second page' )
	->font( 'helvetica', 18, 'bold' )->text( 20, 20, 'Second page' )
	->font( 'helvetica', 11 )->text( 20, 32, 'Reached through the internal link or the bookmark panel.' );

$doc->save( __DIR__ . '/output/01-fluent-api.pdf' );
echo "Wrote examples/output/01-fluent-api.pdf\n";
