<?php

/**
 * Compare callismart/php-pdf with other PHP PDF libraries.
 *
 *   composer install
 *   php run.php                         # every scenario, every library
 *   php run.php --scenario=html-invoice --library=Dompdf --runs=3 --warm=3
 *   php run.php --markdown=RESULTS.md   # also write the tables to a file
 *
 * Every measurement is taken in a fresh PHP process (see worker.php).
 */

declare( strict_types=1 );

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/fixtures.php';

$opts = getopt( '', ['scenario:', 'library:', 'runs:', 'warm:', 'markdown:'] );
$runs = max( 1, (int) ( $opts['runs'] ?? 5 ) );
$warm = max( 0, (int) ( $opts['warm'] ?? 5 ) );
$only = isset( $opts['scenario'] ) ? (array) $opts['scenario'] : null;
$libraries = isset( $opts['library'] ) ? (array) $opts['library'] : null;

$scenarios = ['hello', 'text-report', 'html-invoice', 'html-unicode', 'images'];
$outDir = Fixtures::DIR . '/out';
@mkdir( $outDir, 0777, true );
$hasPoppler = '' !== trim( (string) shell_exec( 'command -v pdftotext 2>/dev/null' ) );

$markdown = [header_markdown( $runs, $warm )];
foreach ( $scenarios as $name ) {
	if ( null !== $only && ! in_array( $name, $only, true ) ) {
		continue;
	}
	$scenario = require __DIR__ . "/scenarios/{$name}.php";
	echo "\n== {$scenario['title']} ==\n";
	$rows = [];
	foreach ( array_keys( $scenario['libraries'] ) as $library ) {
		if ( null !== $libraries && ! in_array( $library, $libraries, true ) ) {
			continue;
		}
		$out = $outDir . '/' . $name . '-' . preg_replace( '/[^a-z0-9]+/i', '-', $library ) . '.pdf';
		echo str_pad( $library, 16 ), ' ';
		worker( $name, $library, $out, 0 ); // a first run fills any font or image caches the library keeps on disk
		$colds = $warms = $memory = [];
		$result = null;
		for ( $r = 0; $r < $runs; $r++ ) {
			$result = worker( $name, $library, $out, $warm );
			if ( null === $result ) {
				break;
			}
			$colds[] = $result['cold_ms'];
			$memory[] = $result['memory'];
			array_push( $warms, ...$result['warm_ms'] );
			echo '.';
		}
		if ( null === $result ) {
			echo " failed\n";
			$rows[] = ['library' => $library, 'failed' => true];
			continue;
		}
		$row = [
			'library' => $library,
			'cold' => median( $colds ),
			'warm' => $warms ? median( $warms ) : null,
			'memory' => median( $memory ),
			'size' => $result['size'],
		] + check( $out, $scenario['expect'], $hasPoppler );
		$rows[] = $row;
		printf( " cold %s ms, warm %s ms, %s, %s, %s pages\n", ms( $row['cold'] ), ms( $row['warm'] ), bytes( $row['memory'] ), bytes( $row['size'] ), $row['pages'] ?? '?' );
	}
	$markdown[] = scenario_markdown( $scenario, $rows, $warm > 0 );
}

if ( isset( $opts['markdown'] ) ) {
	file_put_contents( $opts['markdown'], implode( "\n", $markdown ) );
	echo "\nWrote {$opts['markdown']}\n";
}

/** @return array{cold_ms:float,warm_ms:list<float>,memory:int,size:int}|null */
function worker( string $scenario, string $library, string $out, int $warm ) : ?array {
	@unlink( $out );
	$cmd = sprintf(
		'%s -d memory_limit=-1 %s %s %s %s %d 2>&1',
		escapeshellarg( PHP_BINARY ), escapeshellarg( __DIR__ . '/worker.php' ),
		escapeshellarg( $scenario ), escapeshellarg( $library ), escapeshellarg( $out ), $warm
	);
	$output = (string) shell_exec( $cmd );
	$lines = array_filter( explode( "\n", trim( $output ) ) );
	$data = json_decode( (string) end( $lines ), true );
	if ( ! is_array( $data ) ) {
		fwrite( STDERR, "\n{$library} failed:\n" . substr( $output, 0, 2000 ) . "\n" );
		return null;
	}
	return $data;
}

/** Page count, and whether the expected text can be extracted (needs poppler-utils). */
function check( string $pdf, string $expect, bool $poppler ) : array {
	if ( ! $poppler ) {
		return ['pages' => null, 'text' => null];
	}
	$info = (string) shell_exec( 'pdfinfo ' . escapeshellarg( $pdf ) . ' 2>/dev/null' );
	$text = (string) shell_exec( 'pdftotext -q ' . escapeshellarg( $pdf ) . ' - 2>/dev/null' );
	return [
		'pages' => preg_match( '/^Pages:\s+(\d+)/m', $info, $m ) ? (int) $m[1] : null,
		'text' => str_contains( $text, $expect ),
	];
}

function median( array $values ) : float {
	sort( $values );
	$n = count( $values );
	return 1 === $n % 2 ? (float) $values[intdiv( $n, 2 )] : ( $values[$n / 2 - 1] + $values[$n / 2] ) / 2;
}

function ms( ?float $ms ) : string {
	return null === $ms ? '–' : ( $ms >= 100 ? number_format( $ms, 0 ) : number_format( $ms, 1 ) );
}

function bytes( float|int $n ) : string {
	return $n >= 1048576 ? number_format( $n / 1048576, 1 ) . ' MB' : number_format( $n / 1024, 1 ) . ' KB';
}

function header_markdown( int $runs, int $warm ) : string {
	$cpu = is_readable( '/proc/cpuinfo' ) && preg_match( '/^model name\s*:\s*(.+)$/m', (string) file_get_contents( '/proc/cpuinfo' ), $m ) ? trim( $m[1] ) : php_uname( 'm' );
	$versions = [];
	foreach ( ['callismart/php-pdf', 'dompdf/dompdf', 'mpdf/mpdf', 'tecnickcom/tcpdf', 'setasign/fpdf'] as $package ) {
		$versions[] = "{$package} " . Composer\InstalledVersions::getPrettyVersion( $package );
	}
	$opcache = ini_get( 'opcache.enable_cli' ) ? 'on' : 'off';
	return "# Benchmark results\n\n"
		. '- Date: ' . date( 'Y-m-d' ) . "\n"
		. '- PHP ' . PHP_VERSION . " (CLI, OPcache {$opcache}), " . PHP_OS . ", {$cpu}\n"
		. '- ' . implode( ', ', $versions ) . "\n"
		. "- {$runs} fresh processes per library; each makes the document once cold, then {$warm} times warm. Times are medians.\n";
}

function scenario_markdown( array $scenario, array $rows, bool $warm ) : string {
	$ok = array_filter( $rows, static fn ( $r ) => ! isset( $r['failed'] ) );
	$key = $warm ? 'warm' : 'cold';
	usort( $ok, static fn ( $a, $b ) => $a[$key] <=> $b[$key] );
	$ours = null;
	foreach ( $ok as $r ) {
		if ( 'php-pdf' === $r['library'] ) {
			$ours = $r;
		}
	}
	$md = "\n## {$scenario['title']}\n\n{$scenario['description']}\n\n"
		. "| Library | Warm | Cold | vs php-pdf (warm) | Peak memory | File size | Pages | Text found |\n"
		. "|---|---:|---:|---:|---:|---:|---:|:---:|\n";
	foreach ( $ok as $r ) {
		$ratio = null !== $ours && $warm && 'php-pdf' !== $r['library'] ? sprintf( '%.2f×', $r['warm'] / $ours['warm'] ) : ( 'php-pdf' === $r['library'] ? '1.00×' : '–' );
		$name = str_starts_with( $r['library'], 'php-pdf' ) ? "**{$r['library']}**" : $r['library'];
		$md .= sprintf(
			"| %s | %s ms | %s ms | %s | %s | %s | %s | %s |\n",
			$name, ms( $r['warm'] ), ms( $r['cold'] ), $ratio, bytes( $r['memory'] ), bytes( $r['size'] ),
			$r['pages'] ?? '?', null === $r['text'] ? '?' : ( $r['text'] ? 'yes' : 'no' )
		);
	}
	foreach ( $rows as $r ) {
		if ( isset( $r['failed'] ) ) {
			$md .= "| {$r['library']} | failed | | | | | | |\n";
		}
	}
	return $md;
}
