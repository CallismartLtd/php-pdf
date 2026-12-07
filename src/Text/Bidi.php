<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Text;

/**
 * The Unicode Bidirectional Algorithm (UAX #9): resolves the embedding
 * level of every character of a paragraph and reorders lines for display.
 *
 * Implements the full algorithm, including explicit embeddings,
 * overrides and isolates (X1-X10), bracket pairs (N0) and line
 * reordering (L1-L2). Mirroring of characters in right-to-left runs
 * (L4) is available through {@see mirror()}.
 */
final class Bidi {
	private const MAX_DEPTH = 125;

	/** Characters removed by rule X9; they keep no level of their own. */
	public const REMOVED = -1;

	/** @var array<string,mixed>|null */
	private static ?array $data = null;
	/** @var array<int,string> */
	private static array $classCache = [];

	/** Bidi_Class of a code point (L, R, AL, EN, ...). */
	public static function classOf( int $cp ) : string {
		if ( $cp < 0x41 ) {
			return self::$classCache[$cp] ??= self::lookup( $cp );
		}
		if ( $cp < 0x5B || ( $cp > 0x60 && $cp < 0x7B ) ) {
			return 'L';
		}
		return self::$classCache[$cp] ??= self::lookup( $cp );
	}

	private static function lookup( int $cp ) : string {
		$ranges = self::data()['bidi'];
		$lo = 0;
		$hi = count( $ranges ) - 1;
		while ( $lo <= $hi ) {
			$mid = ( $lo + $hi ) >> 1;
			if ( $cp < $ranges[$mid][0] ) {
				$hi = $mid - 1;
			} elseif ( $cp > $ranges[$mid][1] ) {
				$lo = $mid + 1;
			} else {
				return $ranges[$mid][2];
			}
		}
		return 'L';
	}

	/** @return array<string,mixed> */
	public static function data() : array {
		return self::$data ??= require __DIR__ . '/Data/unicode.php';
	}

	/** Whether the text contains right-to-left characters (a quick test for the common case). */
	public static function hasRtl( string $text ) : bool {
		// Hebrew, Arabic, Syriac, Thaana, NKo, Samaritan, Mandaic ...; presentation forms; RTL scripts beyond the BMP; RLE/RLO/RLI/RLM
		return 1 === preg_match( '/[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFF}\x{10800}-\x{10FFF}\x{1E800}-\x{1EFFF}\x{200F}\x{202B}\x{202E}\x{2067}\x{2068}]/u', $text );
	}

	/** The mirrored counterpart of a character, or the character itself. */
	public static function mirror( int $cp ) : int {
		return self::data()['mirror'][$cp] ?? $cp;
	}

	/** Mirror every mirrorable character of a string (for right-to-left runs). */
	public static function mirrorString( string $text ) : string {
		if ( ! preg_match( '/[()<>\[\]{}\x{00AB}\x{00BB}\x{2039}\x{203A}\x{2045}\x{2046}\x{207D}\x{207E}\x{208D}\x{208E}\x{2208}-\x{2BFE}\x{2E02}-\x{2E5C}\x{3008}-\x{301B}\x{FE59}-\x{FE5E}\x{FE64}\x{FE65}\x{FF08}\x{FF09}\x{FF1C}\x{FF1E}\x{FF3B}\x{FF3D}\x{FF5B}\x{FF5D}\x{FF5F}\x{FF60}\x{FF62}\x{FF63}\x{1D6DB}\x{1D715}\x{1D74F}\x{1D789}\x{1D7C3}]/u', $text ) ) {
			return $text;
		}
		$mirror = self::data()['mirror'];
		$out = '';
		foreach ( mb_str_split( $text, 1, 'UTF-8' ) as $ch ) {
			$cp = mb_ord( $ch, 'UTF-8' );
			$out .= isset( $mirror[$cp] ) ? mb_chr( $mirror[$cp], 'UTF-8' ) : $ch;
		}
		return $out;
	}

	/**
	 * Paragraph embedding level from the first strong character (P2, P3):
	 * 1 for right-to-left text, else 0 (or $default when there is none).
	 *
	 * @param list<int> $cps
	 */
	public static function paragraphLevel( array $cps, int $default = 0 ) : int {
		$classes = array_map( self::classOf( ... ), $cps );
		return self::firstStrong( $classes, 0, count( $classes ), $default );
	}

	/**
	 * Split one line of text into directional runs in display order.
	 *
	 * Each run keeps its characters in logical order: draw the runs from
	 * left to right and reverse (shape) the glyphs of odd-level runs.
	 * Explicit directional formatting characters are dropped.
	 *
	 * @param int|null $paragraphLevel 0 = left-to-right, 1 = right-to-left, null = from the text
	 * @return list<array{text:string,level:int}>
	 */
	public static function visualRuns( string $text, ?int $paragraphLevel = null ) : array {
		if ( '' === $text ) {
			return [];
		}
		$cps = array_map( static fn ( string $c ) : int => mb_ord( $c, 'UTF-8' ), mb_str_split( $text, 1, 'UTF-8' ) );
		[$level, $levels] = self::resolve( $cps, $paragraphLevel );
		$levels = self::lineLevels( $cps, $levels, $level );

		$runs = [];
		$cur = '';
		$curLevel = -1;
		foreach ( $cps as $i => $cp ) {
			$l = $levels[$i];
			if ( self::REMOVED === $l && 0x200C !== $cp && 0x200D !== $cp ) {
				continue;
			}
			if ( self::REMOVED === $l ) {
				$l = $curLevel >= 0 ? $curLevel : $level; // ZWJ/ZWNJ stay with their neighbours for shaping
			}
			if ( $l !== $curLevel && '' !== $cur ) {
				$runs[] = ['text' => $cur, 'level' => $curLevel];
				$cur = '';
			}
			$curLevel = $l;
			$cur .= mb_chr( $cp, 'UTF-8' );
		}
		if ( '' !== $cur ) {
			$runs[] = ['text' => $cur, 'level' => $curLevel];
		}
		$order = self::reorder( array_column( $runs, 'level' ) );
		return array_map( static fn ( int $i ) : array => $runs[$i], $order );
	}

	/**
	 * Resolve the embedding levels of a paragraph (rules P2 to I2).
	 *
	 * Characters removed by X9 get {@see REMOVED}. A paragraph separator
	 * (class B) inside the text ends a paragraph; the next one starts at
	 * the same paragraph level.
	 *
	 * @param list<int> $cps code points
	 * @param int|null $paragraphLevel 0, 1 or null for auto (P2, P3)
	 * @return array{int,list<int>} paragraph level and per-character levels
	 */
	public static function resolve( array $cps, ?int $paragraphLevel = null ) : array {
		return self::resolveClasses( array_map( self::classOf( ... ), $cps ), $cps, $paragraphLevel );
	}

	/**
	 * Resolve levels from Bidi_Class values; $cps (when given) supplies
	 * the bracket pairs for rule N0.
	 *
	 * @param list<string> $classes
	 * @param list<int>|null $cps
	 * @return array{int,list<int>}
	 */
	public static function resolveClasses( array $classes, ?array $cps = null, ?int $paragraphLevel = null ) : array {
		$n = count( $classes );
		$level = $paragraphLevel ?? self::firstStrong( $classes, 0, $n, 0 );
		$levels = [];
		$start = 0;
		for ( $i = 0; $i <= $n; $i++ ) {
			if ( $i === $n || 'B' === $classes[$i] ) {
				$end = $i < $n ? $i + 1 : $n;
				if ( $end > $start ) {
					$pLevel = $paragraphLevel ?? ( 0 === $start ? $level : self::firstStrong( $classes, $start, $end, 0 ) );
					array_push( $levels, ...self::paragraph( array_slice( $classes, $start, $end - $start ), null === $cps ? null : array_slice( $cps, $start, $end - $start ), $pLevel ) );
				}
				$start = $end;
			}
		}
		return [$level, $levels];
	}

	/**
	 * Apply rule L1 for one line: separators, and whitespace before them
	 * or at the end of the line, return to the paragraph level.
	 *
	 * @param list<int> $cps
	 * @param list<int> $levels
	 * @return list<int>
	 */
	public static function lineLevels( array $cps, array $levels, int $paragraphLevel ) : array {
		$trailing = true;
		for ( $i = count( $cps ) - 1; $i >= 0; $i-- ) {
			$c = self::classOf( $cps[$i] );
			if ( 'S' === $c || 'B' === $c ) {
				$levels[$i] = $paragraphLevel;
				$trailing = true;
			} elseif ( $trailing && in_array( $c, ['WS', 'FSI', 'LRI', 'RLI', 'PDI'], true ) ) {
				$levels[$i] = $paragraphLevel;
			} elseif ( ! $trailing || self::REMOVED !== $levels[$i] ) {
				$trailing = false;
			}
		}
		return $levels;
	}

	/**
	 * Display order of a line (rule L2): the logical indexes from left to
	 * right. Removed characters ({@see REMOVED}) are left out.
	 *
	 * @param list<int> $levels
	 * @return list<int>
	 */
	public static function reorder( array $levels ) : array {
		$index = [];
		$lv = [];
		foreach ( $levels as $i => $l ) {
			if ( self::REMOVED !== $l ) {
				$index[] = $i;
				$lv[] = $l;
			}
		}
		if ( ! $lv ) {
			return [];
		}
		$max = max( $lv );
		$minOdd = PHP_INT_MAX;
		foreach ( $lv as $l ) {
			if ( 1 === $l % 2 && $l < $minOdd ) {
				$minOdd = $l;
			}
		}
		$n = count( $lv );
		for ( $level = $max; $level >= $minOdd; $level-- ) {
			for ( $i = 0; $i < $n; $i++ ) {
				if ( $lv[$i] < $level ) {
					continue;
				}
				$j = $i;
				while ( $j + 1 < $n && $lv[$j + 1] >= $level ) {
					$j++;
				}
				for ( $a = $i, $b = $j; $a < $b; $a++, $b-- ) {
					[$index[$a], $index[$b]] = [$index[$b], $index[$a]];
					[$lv[$a], $lv[$b]] = [$lv[$b], $lv[$a]];
				}
				$i = $j;
			}
		}
		return $index;
	}

	/**
	 * P2/P3: 1 when the first strong character (skipping isolates) is R or
	 * AL, 0 when it is L, $default when there is none.
	 *
	 * @param list<string> $classes
	 */
	private static function firstStrong( array $classes, int $from, int $to, int $default ) : int {
		$depth = 0;
		for ( $i = $from; $i < $to; $i++ ) {
			$c = $classes[$i];
			if ( 'LRI' === $c || 'RLI' === $c || 'FSI' === $c ) {
				$depth++;
			} elseif ( 'PDI' === $c ) {
				if ( $depth > 0 ) {
					$depth--;
				}
			} elseif ( 'B' === $c ) {
				break;
			} elseif ( 0 === $depth ) {
				if ( 'L' === $c ) {
					return 0;
				}
				if ( 'R' === $c || 'AL' === $c ) {
					return 1;
				}
			}
		}
		return $default;
	}

	/**
	 * Resolve one paragraph.
	 *
	 * @param list<string> $classes
	 * @param list<int>|null $cps
	 * @return list<int>
	 */
	private static function paragraph( array $classes, ?array $cps, int $paragraphLevel ) : array {
		$n = count( $classes );
		$original = $classes;

		// BD9: matching PDI of each isolate initiator
		$matchingPdi = [];
		$matchingInitiator = [];
		$open = [];
		for ( $i = 0; $i < $n; $i++ ) {
			$c = $classes[$i];
			if ( 'LRI' === $c || 'RLI' === $c || 'FSI' === $c ) {
				$open[] = $i;
			} elseif ( 'PDI' === $c && $open ) {
				$init = array_pop( $open );
				$matchingPdi[$init] = $i;
				$matchingInitiator[$i] = $init;
			}
		}

		// X1-X8: explicit levels and directions
		$levels = array_fill( 0, $n, $paragraphLevel );
		$stack = [[$paragraphLevel, '', false]]; // level, override (L/R/''), isolate
		$overflowIsolates = 0;
		$overflowEmbeddings = 0;
		$validIsolates = 0;
		for ( $i = 0; $i < $n; $i++ ) {
			$c = $classes[$i];
			[$curLevel, $override] = end( $stack );
			switch ( $c ) {
				case 'RLE':
				case 'LRE':
				case 'RLO':
				case 'LRO':
					$rtl = 'RLE' === $c || 'RLO' === $c;
					$new = $rtl ? ( $curLevel + 1 ) | 1 : ( $curLevel + 2 ) & ~1;
					if ( $new <= self::MAX_DEPTH && 0 === $overflowIsolates && 0 === $overflowEmbeddings ) {
						$stack[] = [$new, 'RLO' === $c ? 'R' : ( 'LRO' === $c ? 'L' : '' ), false];
					} elseif ( 0 === $overflowIsolates ) {
						$overflowEmbeddings++;
					}
					$levels[$i] = $curLevel;
					break;
				case 'RLI':
				case 'LRI':
				case 'FSI':
					$levels[$i] = $curLevel;
					if ( '' !== $override ) {
						$classes[$i] = $override;
					}
					if ( 'FSI' === $c ) {
						$rtl = 1 === self::firstStrong( $classes, $i + 1, $matchingPdi[$i] ?? $n, 0 );
					} else {
						$rtl = 'RLI' === $c;
					}
					$new = $rtl ? ( $curLevel + 1 ) | 1 : ( $curLevel + 2 ) & ~1;
					if ( $new <= self::MAX_DEPTH && 0 === $overflowIsolates && 0 === $overflowEmbeddings ) {
						$validIsolates++;
						$stack[] = [$new, '', true];
					} else {
						$overflowIsolates++;
					}
					break;
				case 'PDI':
					if ( $overflowIsolates > 0 ) {
						$overflowIsolates--;
					} elseif ( $validIsolates > 0 ) {
						$overflowEmbeddings = 0;
						while ( ! end( $stack )[2] ) {
							array_pop( $stack );
						}
						array_pop( $stack );
						$validIsolates--;
					}
					[$curLevel, $override] = end( $stack );
					$levels[$i] = $curLevel;
					if ( '' !== $override ) {
						$classes[$i] = $override;
					}
					break;
				case 'PDF':
					if ( 0 === $overflowIsolates ) {
						if ( $overflowEmbeddings > 0 ) {
							$overflowEmbeddings--;
						} elseif ( ! end( $stack )[2] && count( $stack ) >= 2 ) {
							array_pop( $stack );
						}
					}
					$levels[$i] = $curLevel;
					break;
				case 'B':
					$levels[$i] = $paragraphLevel;
					break;
				case 'BN':
					$levels[$i] = $curLevel;
					break;
				default:
					$levels[$i] = $curLevel;
					if ( '' !== $override ) {
						$classes[$i] = $override;
					}
			}
		}

		// X9: removed characters
		$removed = [];
		for ( $i = 0; $i < $n; $i++ ) {
			$c = $original[$i];
			if ( 'RLE' === $c || 'LRE' === $c || 'RLO' === $c || 'LRO' === $c || 'PDF' === $c || 'BN' === $c ) {
				$removed[$i] = true;
			}
		}

		// X10: level runs, then isolating run sequences
		$runs = [];
		$runStart = -1;
		$runLevel = -1;
		$prev = -1;
		for ( $i = 0; $i < $n; $i++ ) {
			if ( isset( $removed[$i] ) ) {
				continue;
			}
			if ( $runStart < 0 || $levels[$i] !== $runLevel ) {
				if ( $runStart >= 0 ) {
					$runs[] = [$runStart, $prev];
				}
				$runStart = $i;
				$runLevel = $levels[$i];
			}
			$prev = $i;
		}
		if ( $runStart >= 0 ) {
			$runs[] = [$runStart, $prev];
		}
		$runOf = [];
		foreach ( $runs as $r => [$s] ) {
			$runOf[$s] = $r;
		}
		$sequences = [];
		foreach ( $runs as $r => [$s, $e] ) {
			if ( 'PDI' === $original[$s] && isset( $matchingInitiator[$s] ) ) {
				continue; // continues the sequence of its initiator
			}
			$seq = [];
			while ( true ) {
				[$s, $e] = $runs[$r];
				for ( $i = $s; $i <= $e; $i++ ) {
					if ( ! isset( $removed[$i] ) ) {
						$seq[] = $i;
					}
				}
				$last = $original[$e];
				if ( ( 'LRI' === $last || 'RLI' === $last || 'FSI' === $last ) && isset( $matchingPdi[$e], $runOf[$matchingPdi[$e]] ) ) {
					$r = $runOf[$matchingPdi[$e]];
					continue;
				}
				break;
			}
			$sequences[] = $seq;
		}

		$explicit = $levels;
		foreach ( $sequences as $seq ) {
			self::resolveSequence( $seq, $classes, $original, $levels, $explicit, $cps, $removed, $paragraphLevel, $n );
		}

		foreach ( $removed as $i => $_ ) {
			$levels[$i] = self::REMOVED;
		}
		return $levels;
	}

	/**
	 * W1-W7, N0-N2 and I1-I2 for one isolating run sequence.
	 *
	 * @param list<int> $seq indexes in the paragraph
	 * @param list<string> $classes
	 * @param list<string> $original
	 * @param list<int> $levels resolved levels (output)
	 * @param list<int> $explicit embedding levels from X1-X8
	 * @param list<int>|null $cps
	 * @param array<int,true> $removed
	 */
	private static function resolveSequence( array $seq, array &$classes, array $original, array &$levels, array $explicit, ?array $cps, array $removed, int $paragraphLevel, int $n ) : void {
		$first = $seq[0];
		$last = end( $seq );
		$level = $explicit[$first];

		$before = $paragraphLevel;
		for ( $i = $first - 1; $i >= 0; $i-- ) {
			if ( ! isset( $removed[$i] ) ) {
				$before = $explicit[$i];
				break;
			}
		}
		$after = $paragraphLevel;
		$lastClass = $original[$last];
		if ( ! ( 'LRI' === $lastClass || 'RLI' === $lastClass || 'FSI' === $lastClass ) ) {
			for ( $i = $last + 1; $i < $n; $i++ ) {
				if ( ! isset( $removed[$i] ) ) {
					$after = $explicit[$i];
					break;
				}
			}
		}
		$sos = 1 === max( $before, $level ) % 2 ? 'R' : 'L';
		$eos = 1 === max( $after, $level ) % 2 ? 'R' : 'L';

		$t = [];
		foreach ( $seq as $k => $i ) {
			$t[$k] = $classes[$i];
		}
		$m = count( $t );
		$isolate = static fn ( string $c ) : bool => 'LRI' === $c || 'RLI' === $c || 'FSI' === $c || 'PDI' === $c;

		// W1
		for ( $k = 0; $k < $m; $k++ ) {
			if ( 'NSM' === $t[$k] ) {
				$t[$k] = 0 === $k ? $sos : ( $isolate( $t[$k - 1] ) ? 'ON' : $t[$k - 1] );
			}
		}
		// W2, W3
		$strong = $sos;
		for ( $k = 0; $k < $m; $k++ ) {
			$c = $t[$k];
			if ( 'L' === $c || 'R' === $c || 'AL' === $c ) {
				$strong = $c;
			}
			if ( 'EN' === $c && 'AL' === $strong ) {
				$t[$k] = 'AN';
			}
		}
		for ( $k = 0; $k < $m; $k++ ) {
			if ( 'AL' === $t[$k] ) {
				$t[$k] = 'R';
			}
		}
		// W4
		for ( $k = 1; $k < $m - 1; $k++ ) {
			if ( 'ES' === $t[$k] && 'EN' === $t[$k - 1] && 'EN' === $t[$k + 1] ) {
				$t[$k] = 'EN';
			} elseif ( 'CS' === $t[$k] && ( 'EN' === $t[$k - 1] || 'AN' === $t[$k - 1] ) && $t[$k - 1] === $t[$k + 1] ) {
				$t[$k] = $t[$k - 1];
			}
		}
		// W5
		for ( $k = 0; $k < $m; $k++ ) {
			if ( 'ET' !== $t[$k] ) {
				continue;
			}
			$e = $k;
			while ( $e + 1 < $m && 'ET' === $t[$e + 1] ) {
				$e++;
			}
			if ( ( $k > 0 && 'EN' === $t[$k - 1] ) || ( $e + 1 < $m && 'EN' === $t[$e + 1] ) ) {
				for ( $j = $k; $j <= $e; $j++ ) {
					$t[$j] = 'EN';
				}
			}
			$k = $e;
		}
		// W6
		for ( $k = 0; $k < $m; $k++ ) {
			if ( 'ES' === $t[$k] || 'ET' === $t[$k] || 'CS' === $t[$k] ) {
				$t[$k] = 'ON';
			}
		}
		// W7
		$strong = $sos;
		for ( $k = 0; $k < $m; $k++ ) {
			$c = $t[$k];
			if ( 'L' === $c || 'R' === $c ) {
				$strong = $c;
			} elseif ( 'EN' === $c && 'L' === $strong ) {
				$t[$k] = 'L';
			}
		}

		$embedding = 1 === $level % 2 ? 'R' : 'L';
		$dir = static fn ( string $c ) : ?string => 'L' === $c ? 'L' : ( 'R' === $c || 'EN' === $c || 'AN' === $c ? 'R' : null );

		// N0: bracket pairs
		if ( null !== $cps ) {
			$brackets = self::data()['brackets'];
			$pairs = [];
			$stack = [];
			for ( $k = 0; $k < $m; $k++ ) {
				if ( 'ON' !== $t[$k] ) {
					continue;
				}
				$cp = $cps[$seq[$k]];
				if ( ! isset( $brackets[$cp] ) ) {
					continue;
				}
				[$pair, $type] = $brackets[$cp];
				if ( 1 === $type ) {
					if ( count( $stack ) >= 63 ) {
						break;
					}
					$stack[] = [self::canonicalBracket( $pair ), $k];
					continue;
				}
				$cp = self::canonicalBracket( $cp );
				for ( $s = count( $stack ) - 1; $s >= 0; $s-- ) {
					if ( $stack[$s][0] === $cp ) {
						$pairs[] = [$stack[$s][1], $k];
						array_splice( $stack, $s );
						break;
					}
				}
			}
			usort( $pairs, static fn ( array $a, array $b ) : int => $a[0] <=> $b[0] );
			foreach ( $pairs as [$o, $c] ) {
				$found = null;
				for ( $k = $o + 1; $k < $c; $k++ ) {
					$d = $dir( $t[$k] );
					if ( null === $d ) {
						continue;
					}
					if ( $d === $embedding ) {
						$found = $embedding;
						break;
					}
					$found = $d;
				}
				if ( null === $found ) {
					continue;
				}
				if ( $found !== $embedding ) {
					$context = $sos;
					for ( $k = $o - 1; $k >= 0; $k-- ) {
						$d = $dir( $t[$k] );
						if ( null !== $d ) {
							$context = $d;
							break;
						}
					}
					$found = $context === $found ? $found : $embedding;
				}
				$t[$o] = $found;
				$t[$c] = $found;
				foreach ( [$o, $c] as $b ) {
					for ( $k = $b + 1; $k < $m && 'NSM' === $original[$seq[$k]]; $k++ ) {
						$t[$k] = $found;
					}
				}
			}
		}

		// N1, N2
		for ( $k = 0; $k < $m; $k++ ) {
			if ( null !== $dir( $t[$k] ) ) {
				continue;
			}
			$e = $k;
			while ( $e + 1 < $m && null === $dir( $t[$e + 1] ) ) {
				$e++;
			}
			$prev = 0 === $k ? $sos : $dir( $t[$k - 1] );
			$next = $e + 1 >= $m ? $eos : $dir( $t[$e + 1] );
			$set = $prev === $next ? $prev : $embedding;
			for ( $j = $k; $j <= $e; $j++ ) {
				$t[$j] = $set;
			}
			$k = $e;
		}

		// I1, I2
		foreach ( $seq as $k => $i ) {
			$c = $t[$k];
			if ( 0 === $level % 2 ) {
				$levels[$i] = $level + ( 'R' === $c ? 1 : ( 'AN' === $c || 'EN' === $c ? 2 : 0 ) );
			} else {
				$levels[$i] = $level + ( 'L' === $c || 'EN' === $c || 'AN' === $c ? 1 : 0 );
			}
			$classes[$i] = $c;
		}
	}

	/** Canonical equivalents of the angle brackets (U+2329/U+232A). */
	private static function canonicalBracket( int $cp ) : int {
		return match ( $cp ) {
			0x2329 => 0x3008,
			0x232A => 0x3009,
			default => $cp,
		};
	}
}
