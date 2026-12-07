<?php

/**
 * Password protection and permissions.
 *
 *   php examples/07-encryption.php
 *
 * Open the results with the passwords below.
 */

declare( strict_types=1 );

require __DIR__ . '/../vendor/autoload.php';

use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Security\Encryption;

@mkdir( __DIR__ . '/output' );

$html = '<h1>Salary review 2026</h1><p>Confidential: for the board only.</p>'
	. '<table border="1" cellpadding="6"><tr><th>Name</th><th>Salary</th></tr><tr><td>Ada</td><td>£98,000</td></tr></table>';

// 1. A password is needed to open the file ("board"); "admin" grants full access.
Document::fromHtml( $html )
	->encrypt( 'board', 'admin' )
	->save( __DIR__ . '/output/07-password.pdf' );

// 2. Anyone can open it; printing is allowed, copying and editing are not.
Document::fromHtml( $html )
	->encrypt( '', 'admin', ['print'] )
	->save( __DIR__ . '/output/07-print-only.pdf' );

// 3. AES-128 for older readers, everything allowed except changes, metadata left readable.
Document::fromHtml( $html )
	->encrypt( Encryption::aes128( 'board' )->ownerPassword( 'admin' )->deny( 'modify' )->encryptMetadata( false ) )
	->save( __DIR__ . '/output/07-aes128.pdf' );

echo "Wrote examples/output/07-password.pdf (password: board), 07-print-only.pdf and 07-aes128.pdf (password: board)\n";
