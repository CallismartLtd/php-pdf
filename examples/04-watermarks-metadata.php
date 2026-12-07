<?php

/**
 * Watermarks (text, image, tiled, page-restricted) and rich metadata
 * (Info dictionary + XMP: authors, keywords, copyright, custom fields).
 *
 *   php examples/04-watermarks-metadata.php
 */

declare( strict_types=1 );

require __DIR__ . '/../vendor/autoload.php';

use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Watermark;

@mkdir( __DIR__ . '/output' );

$doc = Document::create( 'A4' )
	// Metadata: written to both the Info dictionary and an XMP stream
	->setTitle( 'Quarterly report Q4 2026' )
	->setAuthor( 'Jane Doe', 'John Roe' )
	->setSubject( 'Financial results' )
	->setKeywords( ['finance', 'quarterly', 'confidential'] )
	->setCreator( 'Reporting service v3' )
	->setLanguage( 'en-GB' )
	->setCopyright( '© 2026 Callismart Ltd. All rights reserved.', 'https://example.com/terms' )
	->setMeta( 'Department', 'Finance' )
	->setMeta( 'Classification', 'Internal' )
	->setDisplay( 'continuous', 'outlines' )

	// A large diagonal stamp on every page, drawn over the content
	->watermark( Watermark::text( 'CONFIDENTIAL' )->color( '#dc2626' )->opacity( 0.15 )->rotate( 45 )->fontSize( 72 ) )
	// A faint tiled pattern behind the content
	->watermark( Watermark::text( 'Callismart' )->tiled( gap: 60 )->fontSize( 12 )->opacity( 0.06 )->behindContent() )
	// An outlined "DRAFT" only on the first page
	->watermark( Watermark::text( 'DRAFT' )->outlined()->color( '#2563eb' )->opacity( 0.4 )->rotate( 0 )
		->fontSize( 36 )->position( 'top-right', -30, 30 )->onPages( 'first' ) )

	->pageNumbers( '{page} / {pages}', 'bottom-center' );

$doc->html( <<<'HTML'
    <h1>Quarterly report</h1>
    <p>This document shows the watermark options and the metadata written to the file.
       Open <em>File &gt; Properties</em> in your PDF viewer to see the metadata.</p>
    <h2>Highlights</h2>
    <ul><li>Revenue up 12%</li><li>Two new markets</li><li>Headcount stable</li></ul>
    <h2 style="break-before: page">Appendix</h2>
    <p>A second page, so you can see the first-page-only watermark disappear.</p>
    HTML );

$doc->save( __DIR__ . '/output/04-watermarks-metadata.pdf' );
echo "Wrote examples/output/04-watermarks-metadata.pdf\n";
