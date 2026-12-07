<?php

/**
 * Regenerates src/Text/Data/unicode.php from the Unicode Character
 * Database. Usage:
 *
 *   php tools/unicode-data.php /path/to/ucd
 *
 * The directory must contain UnicodeData.txt, CompositionExclusions.txt, DerivedBidiClass.txt,
 * DerivedJoiningType.txt, BidiMirroring.txt, BidiBrackets.txt and Scripts.txt (from
 * https://www.unicode.org/Public/<version>/ucd/ and its extracted/ folder).
 */

declare( strict_types=1 );

$dir = rtrim( $argv[1] ?? '', '/' );
if ( '' === $dir || ! is_dir( $dir ) ) {
	fwrite( STDERR, "Usage: php tools/unicode-data.php <ucd directory>\n" );
	exit( 1 );
}

/**
 * Per code point values of a UCD property file, starting from the
 * defaults given by its @missing lines.
 *
 * @return array<int,string>
 */
function property( string $file, string $default, array $aliases = [] ) : array {
	$values = [];
	$lines = file( $file, FILE_IGNORE_NEW_LINES ) ?: [];
	foreach ( [true, false] as $missing ) {
		foreach ( $lines as $line ) {
			if ( $missing ) {
				if ( ! preg_match( '/^# @missing: ([0-9A-F]+)\.\.([0-9A-F]+); (\w+)/', $line, $m ) ) {
					continue;
				}
			} elseif ( ! preg_match( '/^([0-9A-F]+)(?:\.\.([0-9A-F]+))?\s*;\s*(\w+)/', $line, $m ) ) {
				continue;
			}
			$value = $aliases[$m[3]] ?? $m[3];
			$end = hexdec( '' !== $m[2] ? $m[2] : $m[1] );
			for ( $cp = hexdec( $m[1] ); $cp <= $end; $cp++ ) {
				if ( $value === $default ) {
					unset( $values[$cp] );
				} else {
					$values[$cp] = $value;
				}
			}
		}
	}
	ksort( $values );
	return $values;
}

/**
 * Collapse code point values into ranges: [[start, end, value], ...].
 *
 * @param array<int,string> $values
 * @return list<array{int,int,string}>
 */
function ranges( array $values ) : array {
	$out = [];
	foreach ( $values as $cp => $v ) {
		$last = count( $out ) - 1;
		if ( $last >= 0 && $out[$last][1] === $cp - 1 && $out[$last][2] === $v ) {
			$out[$last][1] = $cp;
		} else {
			$out[] = [$cp, $cp, $v];
		}
	}
	return $out;
}

$bidiNames = [
	'Left_To_Right' => 'L', 'Right_To_Left' => 'R', 'Arabic_Letter' => 'AL', 'European_Number' => 'EN',
	'European_Separator' => 'ES', 'European_Terminator' => 'ET', 'Arabic_Number' => 'AN', 'Common_Separator' => 'CS',
	'Nonspacing_Mark' => 'NSM', 'Boundary_Neutral' => 'BN', 'Paragraph_Separator' => 'B', 'Segment_Separator' => 'S',
	'White_Space' => 'WS', 'Other_Neutral' => 'ON', 'Left_To_Right_Embedding' => 'LRE', 'Left_To_Right_Override' => 'LRO',
	'Right_To_Left_Embedding' => 'RLE', 'Right_To_Left_Override' => 'RLO', 'Pop_Directional_Format' => 'PDF',
	'Left_To_Right_Isolate' => 'LRI', 'Right_To_Left_Isolate' => 'RLI', 'First_Strong_Isolate' => 'FSI',
	'Pop_Directional_Isolate' => 'PDI',
];
$bidi = ranges( property( "{$dir}/DerivedBidiClass.txt", 'L', $bidiNames ) );
$joining = ranges( property( "{$dir}/DerivedJoiningType.txt", 'U', [
	'Non_Joining' => 'U', 'Join_Causing' => 'C', 'Dual_Joining' => 'D', 'Left_Joining' => 'L',
	'Right_Joining' => 'R', 'Transparent' => 'T',
] ) );

// Scripts the shaper treats specially; everything else is shaped as is.
$wanted = ['Arabic' => 'arab', 'Syriac' => 'syrc', 'Nko' => 'nko ', 'Hebrew' => 'hebr', 'Thaana' => 'thaa', 'Mongolian' => 'mong', 'Inherited' => 'zinh', 'Common' => 'zyyy'];
$scripts = [];
foreach ( property( "{$dir}/Scripts.txt", 'Unknown' ) as $cp => $name ) {
	$scripts[$cp] = $wanted[$name] ?? 'latn';
}
$scripts = ranges( $scripts );

$mirror = [];
foreach ( file( "{$dir}/BidiMirroring.txt", FILE_IGNORE_NEW_LINES ) ?: [] as $line ) {
	if ( preg_match( '/^([0-9A-F]+);\s*([0-9A-F]+)/', $line, $m ) ) {
		$mirror[hexdec( $m[1] )] = hexdec( $m[2] );
	}
}
$brackets = [];
foreach ( file( "{$dir}/BidiBrackets.txt", FILE_IGNORE_NEW_LINES ) ?: [] as $line ) {
	if ( preg_match( '/^([0-9A-F]+);\s*([0-9A-F]+);\s*([oc])/', $line, $m ) ) {
		$brackets[hexdec( $m[1] )] = [hexdec( $m[2] ), 'o' === $m[3] ? 1 : -1];
	}
}

// Canonical combining classes, and Arabic presentation forms for fonts without GSUB
$ccc = [];
$decomp = [];
$forms = [];
$lamAlef = [];
$slot = ['isolated' => 0, 'final' => 1, 'initial' => 2, 'medial' => 3];
foreach ( file( "{$dir}/UnicodeData.txt", FILE_IGNORE_NEW_LINES ) ?: [] as $line ) {
	$f = explode( ';', $line );
	$cp = hexdec( $f[0] );
	if ( '0' !== $f[3] ) {
		$ccc[$cp] = (int) $f[3];
	}
	// canonical decompositions in the right-to-left scripts, used when a font lacks the precomposed character
	if ( preg_match( '/^[0-9A-F ]+$/', $f[5] ) && ( ( $cp >= 0x0590 && $cp <= 0x08FF ) || ( $cp >= 0xFB1D && $cp <= 0xFB4F ) ) ) {
		$decomp[$cp] = array_map( 'hexdec', explode( ' ', $f[5] ) );
	}
	if ( ( $cp >= 0xFB50 && $cp <= 0xFDFF ) || ( $cp >= 0xFE70 && $cp <= 0xFEFF ) ) {
		if ( preg_match( '/^<(isolated|final|initial|medial)> ([0-9A-F]+)$/', $f[5], $m ) ) {
			$base = hexdec( $m[2] );
			$forms[$base] ??= [0, 0, 0, 0];
			if ( 0 === $forms[$base][$slot[$m[1]]] ) {
				$forms[$base][$slot[$m[1]]] = $cp;
			}
		} elseif ( preg_match( '/^<(isolated|final)> 0644 (062[2357])$/', $f[5], $m ) ) {
			$alef = hexdec( $m[2] );
			$lamAlef[$alef] ??= [0, 0];
			$lamAlef[$alef][$slot[$m[1]]] = $cp;
		}
	}
}
ksort( $forms );
$excluded = [];
foreach ( file( "{$dir}/CompositionExclusions.txt", FILE_IGNORE_NEW_LINES ) ?: [] as $line ) {
	if ( preg_match( '/^([0-9A-F]+)/', $line, $m ) ) {
		$excluded[hexdec( $m[1] )] = true;
	}
}
$compose = [];
foreach ( $decomp as $cp => $parts ) {
	if ( 2 === count( $parts ) && ! isset( $excluded[$cp] ) ) {
		$compose[$parts[0]][$parts[1]] = $cp;
	}
}
$compose = array_map( static function ( array $seconds ) : string {
	$items = [];
	foreach ( $seconds as $second => $composite ) {
		$items[] = $second . '=>' . $composite;
	}
	return implode( ',', $items );
}, $compose );

preg_match( '/(\d+\.\d+\.\d+)/', (string) fgets( fopen( "{$dir}/DerivedBidiClass.txt", 'r' ) ), $version );

$export = static function ( array $rows ) : string {
	$parts = [];
	foreach ( $rows as $r ) {
		$parts[] = '[' . $r[0] . ',' . $r[1] . ",'" . $r[2] . "']";
	}
	return "[\n\t\t" . implode( ",\n\t\t", array_map( static fn ( array $c ) : string => implode( ',', $c ), array_chunk( $parts, 8 ) ) ) . ",\n\t]";
};
$pairs = static function ( array $map ) : string {
	$parts = [];
	foreach ( $map as $k => $v ) {
		$parts[] = $k . '=>' . ( is_array( $v ) || is_string( $v ) ? '[' . ( is_array( $v ) ? implode( ',', $v ) : $v ) . ']' : $v );
	}
	return "[\n\t\t" . implode( ",\n\t\t", array_map( static fn ( array $c ) : string => implode( ',', $c ), array_chunk( $parts, 10 ) ) ) . ",\n\t]";
};

$php = "<?php\n\n// Generated by tools/unicode-data.php from the Unicode Character Database "
	. ( $version[1] ?? '' ) . ".\n// Do not edit. Unicode data license: https://www.unicode.org/license.txt\n\nreturn [\n"
	. "\t// [first, last, Bidi_Class]; code points not listed are L\n\t'bidi' => " . $export( $bidi ) . ",\n"
	. "\t// [first, last, Joining_Type]; code points not listed are U\n\t'joining' => " . $export( $joining ) . ",\n"
	. "\t// [first, last, OpenType script tag]; zinh = inherited, zyyy = common\n\t'scripts' => " . $export( $scripts ) . ",\n"
	. "\t'mirror' => " . $pairs( $mirror ) . ",\n"
	. "\t// code point => [paired bracket, 1 opening / -1 closing]\n\t'brackets' => " . $pairs( $brackets ) . ",\n"
	. "\t// code point => canonical combining class (non-zero only)\n\t'ccc' => " . $pairs( $ccc ) . ",\n"
	. "\t// code point => canonical decomposition (right-to-left scripts only)\n\t'decompose' => " . $pairs( $decomp ) . ",\n"
	. "\t// first => [second => canonical composite] (right-to-left scripts, without composition exclusions)\n\t'compose' => " . $pairs( $compose ) . ",\n"
	. "\t// Arabic letter => presentation forms [isolated, final, initial, medial]\n\t'forms' => " . $pairs( $forms ) . ",\n"
	. "\t// alef after lam => lam-alef ligature [isolated, final]\n\t'lamAlef' => " . $pairs( $lamAlef ) . ",\n];\n";
file_put_contents( __DIR__ . '/../src/Text/Data/unicode.php', $php );
printf( "bidi %d, joining %d, scripts %d ranges; mirror %d, brackets %d, ccc %d, forms %d\n", count( $bidi ), count( $joining ), count( $scripts ), count( $mirror ), count( $brackets ), count( $ccc ), count( $forms ) );
