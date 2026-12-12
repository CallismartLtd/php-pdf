<?php

/**
 * Runs one library on one scenario in a fresh process and prints the
 * measurements as JSON. Called by run.php; not meant to be run by hand.
 *
 *   php worker.php <scenario> <library> <output.pdf> <warm runs>
 */

declare( strict_types=1 );

error_reporting( E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED );

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/fixtures.php';

[, $scenarioName, $library, $out, $warm] = $argv + [null, null, null, null, '0'];
$scenario = require __DIR__ . "/scenarios/{$scenarioName}.php";
$run = $scenario['libraries'][$library] ?? null;
if ( null === $run ) {
	fwrite( STDERR, "Unknown library '{$library}' for scenario '{$scenarioName}'\n" );
	exit( 2 );
}
@mkdir( Fixtures::DIR . '/mpdf', 0777, true );

// The input (text, rows, image files) is made before the clock starts.
$input = $scenario['input']();
gc_collect_cycles();

// Cold: the first run in a fresh process, which also loads and compiles the library's code.
$base = memory_get_usage();
memory_reset_peak_usage();
$t = hrtime( true );
$run( $input, $out );
$cold = ( hrtime( true ) - $t ) / 1e6;
$memory = memory_get_peak_usage() - $base;
clearstatcache();
$size = filesize( $out );

// Warm: further runs in the same process, as in a long-running worker or with OPcache.
$times = [];
for ( $i = 0; $i < (int) $warm; $i++ ) {
	gc_collect_cycles();
	$t = hrtime( true );
	$run( $input, $out );
	$times[] = ( hrtime( true ) - $t ) / 1e6;
}

echo json_encode( ['cold_ms' => $cold, 'warm_ms' => $times, 'memory' => $memory, 'size' => $size] ), "\n";
