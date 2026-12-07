<?php

/**
 * Fillable forms, PDF/A archiving with an attached file, and digital
 * signatures.
 *
 *   php examples/09-forms-signatures-pdfa.php
 *
 * The signature uses a throwaway self-signed certificate made on the
 * spot, so viewers will say the signer is not trusted. Sign with a
 * certificate from a certificate authority (a .p12 file) for real use.
 */

declare( strict_types=1 );

require __DIR__ . '/../vendor/autoload.php';

use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Html\HtmlOptions;
use Callismart\PhpPdf\Security\Signer;

@mkdir( __DIR__ . '/output' );

// PDF/A needs embedded fonts: use DejaVu Sans if installed, else the test subset.
$font = is_file( '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf' )
	? '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf'
	: __DIR__ . '/../tests/fixtures/fonts/DejaVuSans-subset.ttf';

// 1. A fillable form, with the fluent API.
$doc = Document::create()->setTitle( 'Membership form' );
$page = $doc->addPage()->font( 'helvetica', 18 )->text( 20, 20, 'Membership form' )->fontSize( 11 );
$page->text( 20, 33.5, 'Full name' )->textField( 'name', 55, 32, 100, 8, '', ['tooltip' => 'Your full name', 'required' => true] )
	->text( 20, 45.5, 'Email' )->textField( 'email', 55, 44, 100, 8 )
	->text( 20, 57.2, 'Plan' )
	->radio( 'plan', 'basic', 55, 57, 5, true )->text( 62, 57.2, 'Basic' )
	->radio( 'plan', 'pro', 85, 57, 5 )->text( 92, 57.2, 'Pro' )
	->text( 20, 69.5, 'Country' )->select( 'country', 55, 68, 60, 8, ['gb' => 'United Kingdom', 'ng' => 'Nigeria', 'us' => 'United States'], 'gb' )
	->text( 20, 81, 'Comments' )->textField( 'comments', 55, 80, 100, 25, '', ['multiline' => true] )
	->checkbox( 'terms', 55, 110, 5 )->text( 62, 110.2, 'I accept the terms' );
$doc->save( __DIR__ . '/output/09-form.pdf' );

// 2. The same from HTML: HtmlOptions::forms() makes the controls fillable.
Document::create()->html( <<<'HTML'
<h1>Feedback</h1>
<p><label>Name <input type="text" name="name" style="width: 200px"></label></p>
<p><label>Rating <select name="rating"><option>5</option><option>4</option><option>3</option></select></label></p>
<p><textarea name="comments" rows="4" style="width: 300px"></textarea></p>
<p><label><input type="checkbox" name="contact" checked> You may contact me</label></p>
HTML, HtmlOptions::create()->forms() )->save( __DIR__ . '/output/09-html-form.pdf' );

// 3. A PDF/A-3 invoice carrying its data as an attached XML file.
$invoice = Document::create()->pdfA( '3b' )
	->registerFont( 'DejaVu', $font )->setDefaultFont( 'DejaVu' )
	->setTitle( 'Invoice 2026-001' )->setAuthor( 'ACME Ltd' );
$invoice->html( '<h1>Invoice 2026-001</h1><p>Total due: 1,250.00 EUR</p>' );
$invoice->attachData( '<Invoice><ID>2026-001</ID><Total currency="EUR">1250.00</Total></Invoice>', 'invoice.xml', 'text/xml', 'Invoice data', 'Data' );
$invoice->save( __DIR__ . '/output/09-invoice-pdfa3.pdf' );

// 4. A signed document (needs the openssl extension).
if ( extension_loaded( 'openssl' ) ) {
	$key = openssl_pkey_new( ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048] );
	$csr = openssl_csr_new( ['commonName' => 'Example Signer', 'organizationName' => 'ACME Ltd'], $key, ['digest_alg' => 'sha256'] );
	$cert = openssl_csr_sign( $csr, null, $key, 365, ['digest_alg' => 'sha256'] );
	openssl_x509_export( $cert, $certPem );
	openssl_pkey_export( $key, $keyPem );

	$signer = Signer::fromPem( $certPem, $keyPem )->reason( 'Contract approved' )->location( 'London' );
	$signed = Document::create()->registerFont( 'DejaVu', $font )->setDefaultFont( 'DejaVu' );
	$signed->addPage()->font( 'DejaVu', 16 )->text( 20, 20, 'Service agreement' )
		->fontSize( 11 )->textBox( 20, 32, 170, 'The parties agree to the terms set out in this document.' );
	$signed->sign( $signer, 1, 20, 60, 80, 20 ); // a visible signature box on page 1
	$signed->save( __DIR__ . '/output/09-signed.pdf' );
}

echo "Wrote examples/output/09-*.pdf\n";
