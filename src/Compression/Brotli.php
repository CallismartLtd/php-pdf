<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Compression;

use Callismart\PhpPdf\Exception\PdfException;

/**
 * Brotli decompressor (RFC 7932) in plain PHP, used for WOFF2 fonts.
 * Uses the brotli extension when it is installed.
 *
 * The static dictionary and the transform and context tables come from
 * the reference implementation: Copyright (c) 2009-2016 the Brotli
 * Authors, MIT licence (see LICENSE-BROTLI in this directory).
 */
final class Brotli {
	/** Bit lengths of dictionary word counts, by word length. */
	private const NDBITS = [0, 0, 0, 0, 10, 10, 11, 11, 10, 10, 10, 10, 10, 9, 9, 8, 7, 7, 8, 7, 7, 6, 6, 5, 5];

	/** Offsets of each word length in the dictionary. */
	private const DICT_OFFSETS = [0, 0, 0, 0, 0, 4096, 9216, 21504, 35840, 44032, 53248, 63488, 74752, 87040, 93696, 100864, 104704, 106752, 108928, 113536, 115968, 118528, 119872, 121280, 122016];

	/** Word transforms: prefix, type, suffix (RFC 7932, appendix B). */
	private const TRANSFORMS = [
		["", 0, ""], ["", 0, " "], [" ", 0, " "], ["", 12, ""],
		["", 10, " "], ["", 0, " the "], [" ", 0, ""], ["s ", 0, " "],
		["", 0, " of "], ["", 10, ""], ["", 0, " and "], ["", 13, ""],
		["", 1, ""], [", ", 0, " "], ["", 0, ", "], [" ", 10, " "],
		["", 0, " in "], ["", 0, " to "], ["e ", 0, " "], ["", 0, "\x22"],
		["", 0, "."], ["", 0, "\x22>"], ["", 0, "\n"], ["", 3, ""],
		["", 0, "]"], ["", 0, " for "], ["", 14, ""], ["", 2, ""],
		["", 0, " a "], ["", 0, " that "], [" ", 10, ""], ["", 0, ". "],
		[".", 0, ""], [" ", 0, ", "], ["", 15, ""], ["", 0, " with "],
		["", 0, "'"], ["", 0, " from "], ["", 0, " by "], ["", 16, ""],
		["", 17, ""], [" the ", 0, ""], ["", 4, ""], ["", 0, ". The "],
		["", 11, ""], ["", 0, " on "], ["", 0, " as "], ["", 0, " is "],
		["", 7, ""], ["", 1, "ing "], ["", 0, "\n\t"], ["", 0, ":"],
		[" ", 0, ". "], ["", 0, "ed "], ["", 20, ""], ["", 18, ""],
		["", 6, ""], ["", 0, "("], ["", 10, ", "], ["", 8, ""],
		["", 0, " at "], ["", 0, "ly "], [" the ", 0, " of "], ["", 5, ""],
		["", 9, ""], [" ", 10, ", "], ["", 10, "\x22"], [".", 0, "("],
		["", 11, " "], ["", 10, "\x22>"], ["", 0, "=\x22"], [" ", 0, "."],
		[".com/", 0, ""], [" the ", 0, " of the "], ["", 10, "'"], ["", 0, ". This "],
		["", 0, ","], [".", 0, " "], ["", 10, "("], ["", 10, "."],
		["", 0, " not "], [" ", 0, "=\x22"], ["", 0, "er "], [" ", 11, " "],
		["", 0, "al "], [" ", 11, ""], ["", 0, "='"], ["", 11, "\x22"],
		["", 10, ". "], [" ", 0, "("], ["", 0, "ful "], [" ", 10, ". "],
		["", 0, "ive "], ["", 0, "less "], ["", 11, "'"], ["", 0, "est "],
		[" ", 10, "."], ["", 11, "\x22>"], [" ", 0, "='"], ["", 10, ","],
		["", 0, "ize "], ["", 11, "."], ["\xc2\xa0", 0, ""], [" ", 0, ","],
		["", 10, "=\x22"], ["", 11, "=\x22"], ["", 0, "ous "], ["", 11, ", "],
		["", 10, "='"], [" ", 10, ","], [" ", 11, "=\x22"], [" ", 11, ", "],
		["", 11, ","], ["", 11, "("], ["", 11, ". "], [" ", 11, "."],
		["", 11, "='"], [" ", 11, ". "], [" ", 10, "=\x22"], [" ", 11, "='"],
		[" ", 10, "='"],
	];

	/** Literal context lookup tables, 512 bytes per context mode (base64). */
	private const CONTEXT_LUT =
		'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8gISIjJCUmJygpKissLS4vMDEyMzQ1Njc4OTo7PD0+PwABAgMEBQYHCAkK'
		. 'CwwNDg8QERITFBUWFxgZGhscHR4fICEiIyQlJicoKSorLC0uLzAxMjM0NTY3ODk6Ozw9Pj8AAQIDBAUGBwgJCgsMDQ4PEBESExQV'
		. 'FhcYGRobHB0eHyAhIiMkJSYnKCkqKywtLi8wMTIzNDU2Nzg5Ojs8PT4/AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8g'
		. 'ISIjJCUmJygpKissLS4vMDEyMzQ1Njc4OTo7PD0+PwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'
		. 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'
		. 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'
		. 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAQEBAQICAgID'
		. 'AwMDBAQEBAUFBQUGBgYGBwcHBwgICAgJCQkJCgoKCgsLCwsMDAwMDQ0NDQ4ODg4PDw8PEBAQEBERERESEhISExMTExQUFBQVFRUV'
		. 'FhYWFhcXFxcYGBgYGRkZGRoaGhobGxsbHBwcHB0dHR0eHh4eHx8fHyAgICAhISEhIiIiIiMjIyMkJCQkJSUlJSYmJiYnJycnKCgo'
		. 'KCkpKSkqKioqKysrKywsLCwtLS0tLi4uLi8vLy8wMDAwMTExMTIyMjIzMzMzNDQ0NDU1NTU2NjY2Nzc3Nzg4ODg5OTk5Ojo6Ojs7'
		. 'Ozs8PDw8PT09PT4+Pj4/Pz8/AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'
		. 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'
		. 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'
		. 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAQEAAAEAAAAAAAAAAAAAAAA'
		. 'AAAAAAAACAwQDAwUDBAYHAwMIAwkDCwsLCwsLCwsLCwgIBgoHAwMMDQ0NDA0NDQwNDQ0NDQwNDQ0NDQwNDQ0NDQYDBwMDAw4PDw8'
		. 'ODw8PDg8PDw8PDg8PDw8PDg8PDw8PBgMHAwAAAEAAQABAAEAAQABAAEAAQABAAEAAQABAAEAAQABAAEAAQABAAEAAQABAAEAAQAB'
		. 'AAEAAQABAAEAAQABAAEAAQIDAgMCAwIDAgMCAwIDAgMCAwIDAgMCAwIDAgMCAwIDAgMCAwIDAgMCAwIDAgMCAwIDAgMCAwIDAgMC'
		. 'AwIDAgMAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAABAQEBAQEBAQEBAQEBAQECAgICAgICAgICAQEBAQEBAQICAgIC'
		. 'AgICAgICAgICAgICAgICAgICAgICAQEBAQEBAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMBAQEBAAAAAAAAAAAAAAAAAAAAAAAA'
		. 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'
		. 'AAAAAAICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAAgICAgICAgICAgICAgICBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQ'
		. 'EBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBgYGBgYGBgYGBgYGBgYGBgYGBgYGBgYGBgYGBgYGBgYGBgYGBgYGBgYGBgYGBgYGBgY'
		. 'GBgYGBgYGBgYGBgYGBggICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAg'
		. 'ICAgKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoMDAwMDAwMDAwMDAwMDAwOAABAQEBAQEB'
		. 'AQEBAQEBAQECAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgIDAwMDAwMDAwMDAwMDAwMDAwMD'
		. 'AwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQE'
		. 'BAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUF'
		. 'BQUFBQUFBQYGBgYGBgYGBgYGBgYGBgc=';

	/** [base, extra bits] of insert length codes. */
	private const INSERT_LENGTHS = [
		[0, 0], [1, 0], [2, 0], [3, 0], [4, 0], [5, 0], [6, 1], [8, 1], [10, 2], [14, 2], [18, 3], [26, 3],
		[34, 4], [50, 4], [66, 5], [98, 5], [130, 6], [194, 7], [322, 8], [578, 9], [1090, 10], [2114, 12],
		[6210, 14], [22594, 24],
	];

	/** [base, extra bits] of copy length codes. */
	private const COPY_LENGTHS = [
		[2, 0], [3, 0], [4, 0], [5, 0], [6, 0], [7, 0], [8, 0], [9, 0], [10, 1], [12, 1], [14, 2], [18, 2],
		[22, 3], [30, 3], [38, 4], [54, 4], [70, 5], [102, 5], [134, 6], [198, 7], [326, 8], [582, 9],
		[1094, 10], [2118, 24],
	];

	/** [base, extra bits] of block count codes. */
	private const BLOCK_COUNTS = [
		[1, 2], [5, 2], [9, 2], [13, 2], [17, 3], [25, 3], [33, 3], [41, 3], [49, 4], [65, 4], [81, 4], [97, 4],
		[113, 5], [145, 5], [177, 5], [209, 5], [241, 6], [305, 6], [369, 7], [497, 8], [753, 9], [1265, 10],
		[2289, 11], [4337, 12], [8433, 13], [16625, 24],
	];

	/** Insert and copy code bases for each 64-symbol cell of the command alphabet. */
	private const CELLS = [[0, 0], [0, 8], [0, 0], [0, 8], [8, 0], [8, 8], [0, 16], [16, 0], [8, 16], [16, 8], [16, 16]];

	/** Order in which code length code lengths are stored. */
	private const CODE_LENGTH_ORDER = [1, 2, 3, 4, 0, 5, 17, 6, 16, 7, 8, 9, 10, 11, 12, 13, 14, 15];

	/** Fixed code for code length code lengths, indexed by four peeked bits. */
	private const CL_CL_LENGTH = [2, 2, 2, 3, 2, 2, 2, 4, 2, 2, 2, 3, 2, 2, 2, 4];
	private const CL_CL_VALUE = [0, 4, 3, 2, 0, 4, 3, 1, 0, 4, 3, 2, 0, 4, 3, 5];

	/** Bits of the root lookup table of each prefix code. */
	private const ROOT_BITS = 9;

	private static ?string $dictionary = null;
	private static ?string $lut = null;

	private string $in;
	private int $inLength;
	private int $pos = 0;
	private int $acc = 0;
	private int $bits = 0;

	private function __construct( string $data ) {
		$this->in = $data;
		$this->inLength = strlen( $data );
	}

	/**
	 * Decompress a Brotli stream.
	 *
	 * @param int $maxLength refuse output larger than this (bytes)
	 */
	public static function decompress( string $data, int $maxLength = 256 * 1024 * 1024 ) : string {
		if ( function_exists( 'brotli_uncompress' ) ) {
			$out = @brotli_uncompress( $data, $maxLength );
			if ( false === $out ) {
				throw new PdfException( 'Invalid Brotli data' );
			}
			return $out;
		}
		return ( new self( $data ) )->run( $maxLength );
	}

	// ------------------------------------------------------------------
	// Bit reader (least significant bit first)
	// ------------------------------------------------------------------

	private function fill( int $n ) : void {
		while ( $this->bits < $n ) {
			$byte = $this->pos < $this->inLength ? ord( $this->in[$this->pos] ) : 0;
			if ( $this->pos >= $this->inLength + 8 ) {
				throw new PdfException( 'Truncated Brotli data' );
			}
			$this->pos++;
			$this->acc |= $byte << $this->bits;
			$this->bits += 8;
		}
	}

	private function read( int $n ) : int {
		if ( 0 === $n ) {
			return 0;
		}
		if ( $this->bits < $n ) {
			$this->fill( $n );
		}
		$v = $this->acc & ( ( 1 << $n ) - 1 );
		$this->acc >>= $n;
		$this->bits -= $n;
		return $v;
	}

	/** Skip to the next byte boundary; the skipped bits must be zero. */
	private function align() : void {
		if ( 0 !== $this->read( $this->bits & 7 ) ) {
			throw new PdfException( 'Invalid Brotli padding' );
		}
	}

	/** Read whole bytes after align(). */
	private function bytes( int $n ) : string {
		$out = '';
		while ( $n > 0 && $this->bits >= 8 ) {
			$out .= chr( $this->read( 8 ) );
			$n--;
		}
		if ( $n > 0 ) {
			if ( $this->pos + $n > $this->inLength ) {
				throw new PdfException( 'Truncated Brotli data' );
			}
			$out .= substr( $this->in, $this->pos, $n );
			$this->pos += $n;
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// Prefix codes
	// ------------------------------------------------------------------

	/**
	 * A decoding table for canonical code lengths: a root table indexed by
	 * the next ROOT_BITS bits, and the canonical code for longer codes.
	 *
	 * @param array<int,int> $lengths symbol => code length (0 = unused)
	 * @return array{list<int>,int,array<int,int>,list<int>,int} root entries (symbol << 4 | length, or -1),
	 *         root bits, counts per length, symbols in canonical order, max length
	 */
	private static function buildCode( array $lengths ) : array {
		$counts = array_fill( 0, 16, 0 );
		$max = 0;
		$used = [];
		foreach ( $lengths as $sym => $len ) {
			if ( $len > 0 ) {
				$counts[$len]++;
				$max = max( $max, $len );
				$used[] = $sym;
			}
		}
		if ( 1 === count( $used ) ) {
			// a single symbol is coded with zero bits
			return [[$used[0] << 4], 0, $counts, $used, 0];
		}
		if ( ! $used ) {
			throw new PdfException( 'Invalid Brotli prefix code' );
		}
		// canonical codes
		$next = [];
		$code = 0;
		for ( $len = 1; $len <= 15; $len++ ) {
			$next[$len] = $code;
			$code = ( $code + $counts[$len] ) << 1;
		}
		$sorted = [];
		for ( $len = 1; $len <= $max; $len++ ) {
			foreach ( $lengths as $sym => $l ) {
				if ( $l === $len ) {
					$sorted[] = $sym;
				}
			}
		}
		$rootBits = min( $max, self::ROOT_BITS );
		$root = array_fill( 0, 1 << $rootBits, -1 );
		foreach ( $sorted as $sym ) {
			$len = $lengths[$sym];
			$c = $next[$len]++;
			if ( $len > $rootBits ) {
				continue;
			}
			// bits arrive most significant first: index by the reversed code
			$rev = 0;
			for ( $i = 0; $i < $len; $i++ ) {
				$rev = ( $rev << 1 ) | ( ( $c >> $i ) & 1 );
			}
			for ( $j = $rev; $j < ( 1 << $rootBits ); $j += 1 << $len ) {
				$root[$j] = ( $sym << 4 ) | $len;
			}
		}
		return [$root, $rootBits, $counts, $sorted, $max];
	}

	/** @param array{list<int>,int,array<int,int>,list<int>,int} $code */
	private function symbol( array $code ) : int {
		[$root, $rootBits] = $code;
		if ( 0 === $rootBits ) {
			return $root[0] >> 4;
		}
		if ( $this->bits < 15 ) {
			$this->fill( 15 );
		}
		$entry = $root[$this->acc & ( ( 1 << $rootBits ) - 1 )];
		if ( $entry >= 0 ) {
			$len = $entry & 15;
			$this->acc >>= $len;
			$this->bits -= $len;
			return $entry >> 4;
		}
		// longer code: walk the canonical code bit by bit
		[, , $counts, $sorted, $max] = $code;
		$c = 0;
		$first = 0;
		$index = 0;
		for ( $len = 1; $len <= $max; $len++ ) {
			$c |= $this->read( 1 );
			$count = $counts[$len];
			if ( $c - $first < $count ) {
				return $sorted[$index + $c - $first];
			}
			$index += $count;
			$first = ( $first + $count ) << 1;
			$c <<= 1;
		}
		throw new PdfException( 'Invalid Brotli code' );
	}

	/** @return array{list<int>,int,array<int,int>,list<int>,int} */
	private function readCode( int $alphabetSize ) : array {
		$hskip = $this->read( 2 );
		$lengths = [];
		if ( 1 === $hskip ) {
			// simple prefix code
			$alphabetBits = 0;
			while ( ( 1 << $alphabetBits ) < $alphabetSize ) {
				$alphabetBits++;
			}
			$nsym = $this->read( 2 ) + 1;
			$symbols = [];
			for ( $i = 0; $i < $nsym; $i++ ) {
				$s = $this->read( $alphabetBits );
				if ( $s >= $alphabetSize || in_array( $s, $symbols, true ) ) {
					throw new PdfException( 'Invalid Brotli simple prefix code' );
				}
				$symbols[] = $s;
			}
			$shape = match ( $nsym ) {
				1 => [0],
				2 => [1, 1],
				3 => [1, 2, 2],
				default => 1 === $this->read( 1 ) ? [1, 2, 3, 3] : [2, 2, 2, 2],
			};
			foreach ( $symbols as $i => $s ) {
				$lengths[$s] = $shape[$i];
			}
			if ( 1 === $nsym ) {
				return [[$symbols[0] << 4], 0, [], $symbols, 0];
			}
			ksort( $lengths );
			return self::buildCode( $lengths );
		}

		// complex prefix code: first the code length code
		$clLengths = array_fill( 0, 18, 0 );
		$space = 32;
		$nonZero = 0;
		for ( $i = $hskip; $i < 18; $i++ ) {
			$this->fill( 4 );
			$peek = $this->acc & 15;
			$this->read( self::CL_CL_LENGTH[$peek] );
			$v = self::CL_CL_VALUE[$peek];
			$clLengths[self::CODE_LENGTH_ORDER[$i]] = $v;
			if ( 0 !== $v ) {
				$space -= 32 >> $v;
				$nonZero++;
				if ( $space <= 0 ) {
					break;
				}
			}
		}
		if ( 1 !== $nonZero && 0 !== $space ) {
			throw new PdfException( 'Invalid Brotli code length code' );
		}
		$clCode = self::buildCode( $clLengths );

		// then the symbol code lengths
		$symbol = 0;
		$prevLen = 8;
		$repeat = 0;
		$repeatLen = 0;
		$space = 32768;
		while ( $symbol < $alphabetSize && $space > 0 ) {
			$len = $this->symbol( $clCode );
			if ( $len < 16 ) {
				$repeat = 0;
				if ( 0 !== $len ) {
					$lengths[$symbol] = $len;
					$prevLen = $len;
					$space -= 32768 >> $len;
				}
				$symbol++;
				continue;
			}
			$extraBits = 16 === $len ? 2 : 3;
			$newLen = 16 === $len ? $prevLen : 0;
			if ( $repeatLen !== $newLen ) {
				$repeat = 0;
				$repeatLen = $newLen;
			}
			$old = $repeat;
			if ( $repeat > 0 ) {
				$repeat = ( $repeat - 2 ) << $extraBits;
			}
			$repeat += $this->read( $extraBits ) + 3;
			$delta = $repeat - $old;
			if ( $symbol + $delta > $alphabetSize ) {
				throw new PdfException( 'Invalid Brotli code lengths' );
			}
			for ( $k = 0; $k < $delta; $k++ ) {
				if ( 0 !== $repeatLen ) {
					$lengths[$symbol] = $repeatLen;
				}
				$symbol++;
			}
			if ( 0 !== $repeatLen ) {
				$space -= $delta << ( 15 - $repeatLen );
			}
		}
		if ( 0 !== $space && count( $lengths ) > 1 ) {
			throw new PdfException( 'Invalid Brotli prefix code' );
		}
		return self::buildCode( $lengths );
	}

	/** Variable-length value 1..256 (NBLTYPES, NTREES). */
	private function readCount() : int {
		if ( 0 === $this->read( 1 ) ) {
			return 1;
		}
		$n = $this->read( 3 );
		return ( 1 << $n ) + $this->read( $n ) + 1;
	}

	/** @param array{list<int>,int,array<int,int>,list<int>,int} $code */
	private function blockCount( array $code ) : int {
		[$base, $extra] = self::BLOCK_COUNTS[$this->symbol( $code )];
		return $base + $this->read( $extra );
	}

	/** @return list<int> */
	private function readContextMap( int $size, int $trees ) : array {
		$map = array_fill( 0, $size, 0 );
		if ( $trees < 2 ) {
			return $map;
		}
		$rleMax = 1 === $this->read( 1 ) ? $this->read( 4 ) + 1 : 0;
		$code = $this->readCode( $trees + $rleMax );
		for ( $i = 0; $i < $size; ) {
			$sym = $this->symbol( $code );
			if ( 0 === $sym ) {
				$map[$i++] = 0;
			} elseif ( $sym <= $rleMax ) {
				$reps = ( 1 << $sym ) + $this->read( $sym );
				if ( $i + $reps > $size ) {
					throw new PdfException( 'Invalid Brotli context map' );
				}
				$i += $reps; // already zero
			} else {
				$map[$i++] = $sym - $rleMax;
			}
		}
		if ( 1 === $this->read( 1 ) ) {
			// inverse move-to-front
			$mtf = range( 0, 255 );
			foreach ( $map as $i => $v ) {
				$value = $mtf[$v];
				$map[$i] = $value;
				if ( $v > 0 ) {
					array_splice( $mtf, $v, 1 );
					array_unshift( $mtf, $value );
				}
			}
		}
		return $map;
	}

	// ------------------------------------------------------------------
	// Stream
	// ------------------------------------------------------------------

	private function run( int $maxLength ) : string {
		// window size
		if ( 0 === $this->read( 1 ) ) {
			$wbits = 16;
		} elseif ( 0 !== ( $n = $this->read( 3 ) ) ) {
			$wbits = 17 + $n;
		} elseif ( 0 !== ( $n = $this->read( 3 ) ) ) {
			if ( 1 === $n ) {
				throw new PdfException( 'Large-window Brotli streams are not supported' );
			}
			$wbits = 8 + $n;
		} else {
			$wbits = 17;
		}
		$maxBackward = ( 1 << $wbits ) - 16;
		$lut = self::$lut ??= (string) base64_decode( self::CONTEXT_LUT, true );

		$out = '';
		$outLen = 0;
		$dist = [16, 15, 11, 4]; // ring buffer of last distances, last at index 3
		$p1 = 0;
		$p2 = 0;

		while ( true ) {
			$isLast = 1 === $this->read( 1 );
			if ( $isLast && 1 === $this->read( 1 ) ) {
				break; // last and empty
			}
			$nibbles = $this->read( 2 );
			if ( 3 === $nibbles ) {
				// metadata block: skip it
				if ( 0 !== $this->read( 1 ) ) {
					throw new PdfException( 'Invalid Brotli metadata block' );
				}
				$skipBytes = $this->read( 2 );
				$skip = 0;
				for ( $i = 0; $i < $skipBytes; $i++ ) {
					$skip |= $this->read( 8 ) << ( 8 * $i );
				}
				if ( $skipBytes > 0 ) {
					$skip++;
				}
				$this->align();
				$this->bytes( $skip );
				if ( $isLast ) {
					break;
				}
				continue;
			}
			$mlen = $this->read( 4 * ( $nibbles + 4 ) ) + 1;
			if ( $outLen + $mlen > $maxLength ) {
				throw new PdfException( 'Brotli output exceeds the allowed size' );
			}
			if ( ! $isLast && 1 === $this->read( 1 ) ) {
				// uncompressed
				$this->align();
				$chunk = $this->bytes( $mlen );
				$out .= $chunk;
				$outLen += $mlen;
				$p1 = ord( $out[$outLen - 1] );
				$p2 = $outLen > 1 ? ord( $out[$outLen - 2] ) : 0;
				continue;
			}

			// block type and count codes for literals (0), commands (1), distances (2)
			$nTypes = [];
			$typeCode = [];
			$countCode = [];
			$blockLeft = [];
			$blockType = [0, 0, 0];
			$prevType = [1, 1, 1];
			for ( $k = 0; $k < 3; $k++ ) {
				$nTypes[$k] = $this->readCount();
				if ( $nTypes[$k] >= 2 ) {
					$typeCode[$k] = $this->readCode( $nTypes[$k] + 2 );
					$countCode[$k] = $this->readCode( 26 );
					$blockLeft[$k] = $this->blockCount( $countCode[$k] );
				} else {
					$typeCode[$k] = $countCode[$k] = null;
					$blockLeft[$k] = 1 << 28;
				}
			}
			$npostfix = $this->read( 2 );
			$ndirect = $this->read( 4 ) << $npostfix;
			$postfixMask = ( 1 << $npostfix ) - 1;
			$modes = [];
			for ( $i = 0; $i < $nTypes[0]; $i++ ) {
				$modes[] = $this->read( 2 );
			}
			$treesL = $this->readCount();
			$cmapL = $this->readContextMap( 64 * $nTypes[0], $treesL );
			$treesD = $this->readCount();
			$cmapD = $this->readContextMap( 4 * $nTypes[2], $treesD );
			$codesL = [];
			for ( $i = 0; $i < $treesL; $i++ ) {
				$codesL[] = $this->readCode( 256 );
			}
			$codesI = [];
			for ( $i = 0; $i < $nTypes[1]; $i++ ) {
				$codesI[] = $this->readCode( 704 );
			}
			$codesD = [];
			$distAlphabet = 16 + $ndirect + ( 48 << $npostfix );
			for ( $i = 0; $i < $treesD; $i++ ) {
				$codesD[] = $this->readCode( $distAlphabet );
			}

			$switch = function ( int $k ) use ( &$blockType, &$prevType, &$blockLeft, $nTypes, $typeCode, $countCode ) : void {
				$sym = $this->symbol( $typeCode[$k] );
				$type = match ( $sym ) {
					0 => $prevType[$k],
					1 => $blockType[$k] + 1,
					default => $sym - 2,
				};
				if ( $type >= $nTypes[$k] ) {
					$type -= $nTypes[$k];
				}
				$prevType[$k] = $blockType[$k];
				$blockType[$k] = $type;
				$blockLeft[$k] = $this->blockCount( $countCode[$k] );
			};

			$lutBase = 512 * $modes[0];
			$cmapBase = 0;
			$end = $outLen + $mlen;
			while ( $outLen < $end ) {
				if ( 0 === $blockLeft[1] ) {
					$switch( 1 );
				}
				$blockLeft[1]--;
				$cmd = $this->symbol( $codesI[$blockType[1]] );
				[$insBase, $copyBase] = self::CELLS[$cmd >> 6];
				[$ib, $ie] = self::INSERT_LENGTHS[$insBase + ( ( $cmd >> 3 ) & 7 )];
				[$cb, $ce] = self::COPY_LENGTHS[$copyBase + ( $cmd & 7 )];
				$insert = $ib + $this->read( $ie );
				$copy = $cb + $this->read( $ce );

				// literals
				if ( $insert > 0 ) {
					if ( $outLen + $insert > $end ) {
						throw new PdfException( 'Invalid Brotli insert length' );
					}
					$literals = '';
					for ( $i = 0; $i < $insert; $i++ ) {
						if ( 0 === $blockLeft[0] ) {
							$switch( 0 );
							$lutBase = 512 * $modes[$blockType[0]];
							$cmapBase = 64 * $blockType[0];
						}
						$blockLeft[0]--;
						$ctx = ord( $lut[$lutBase + $p1] ) | ord( $lut[$lutBase + 256 + $p2] );
						$byte = $this->symbol( $codesL[$cmapL[$cmapBase + $ctx]] );
						$literals .= chr( $byte );
						$p2 = $p1;
						$p1 = $byte;
					}
					$out .= $literals;
					$outLen += $insert;
					if ( $outLen >= $end ) {
						break;
					}
				}

				// distance
				if ( $cmd < 128 ) {
					$distance = $dist[3];
					$code = 0;
				} else {
					if ( 0 === $blockLeft[2] ) {
						$switch( 2 );
					}
					$blockLeft[2]--;
					$dctx = $copy > 4 ? 3 : $copy - 2;
					$code = $this->symbol( $codesD[$cmapD[4 * $blockType[2] + $dctx]] );
					if ( $code < 16 ) {
						$distance = match ( $code ) {
							0 => $dist[3],
							1 => $dist[2],
							2 => $dist[1],
							3 => $dist[0],
							default => ( $code < 10 ? $dist[3] : $dist[2] ) + [-1, 1, -2, 2, -3, 3][( $code - 4 ) % 6],
						};
						if ( $distance <= 0 ) {
							throw new PdfException( 'Invalid Brotli distance' );
						}
					} elseif ( $code < 16 + $ndirect ) {
						$distance = $code - 15;
					} else {
						$c = $code - $ndirect - 16;
						$nbits = 1 + ( $c >> ( $npostfix + 1 ) );
						$offset = ( ( 2 + ( ( $c >> $npostfix ) & 1 ) ) << $nbits ) - 4;
						$distance = ( ( $offset + $this->read( $nbits ) ) << $npostfix ) + ( $c & $postfixMask ) + $ndirect + 1;
					}
				}

				$maxDistance = min( $outLen, $maxBackward );
				if ( $distance > $maxDistance ) {
					// static dictionary reference
					if ( $copy < 4 || $copy > 24 ) {
						throw new PdfException( 'Invalid Brotli dictionary reference' );
					}
					$wordId = $distance - $maxDistance - 1;
					$nbits = self::NDBITS[$copy];
					$transform = $wordId >> $nbits;
					if ( $transform >= 121 ) {
						throw new PdfException( 'Invalid Brotli dictionary transform' );
					}
					$dict = self::$dictionary ??= self::loadDictionary();
					$word = substr( $dict, self::DICT_OFFSETS[$copy] + ( $wordId & ( ( 1 << $nbits ) - 1 ) ) * $copy, $copy );
					$word = self::transform( $word, $transform );
					$len = strlen( $word );
					if ( $outLen + $len > $end ) {
						throw new PdfException( 'Invalid Brotli dictionary word length' );
					}
					$out .= $word;
					$outLen += $len;
				} else {
					if ( 0 !== $code ) {
						array_shift( $dist );
						$dist[] = $distance;
					}
					if ( $outLen + $copy > $end ) {
						throw new PdfException( 'Invalid Brotli copy length' );
					}
					if ( $distance >= $copy ) {
						$out .= substr( $out, $outLen - $distance, $copy );
					} else {
						$pattern = substr( $out, $outLen - $distance );
						$out .= substr( str_repeat( $pattern, intdiv( $copy, $distance ) + 1 ), 0, $copy );
					}
					$outLen += $copy;
				}
				if ( $outLen > 0 ) {
					$p1 = ord( $out[$outLen - 1] );
					$p2 = $outLen > 1 ? ord( $out[$outLen - 2] ) : 0;
				}
			}
			if ( $outLen !== $end ) {
				throw new PdfException( 'Invalid Brotli meta-block length' );
			}
			if ( $isLast ) {
				break;
			}
		}
		return $out;
	}

	private static function transform( string $word, int $id ) : string {
		[$prefix, $type, $suffix] = self::TRANSFORMS[$id];
		if ( $type >= 1 && $type <= 9 ) {
			$word = (string) substr( $word, 0, max( 0, strlen( $word ) - $type ) );
		} elseif ( $type >= 12 && $type <= 20 ) {
			$word = (string) substr( $word, $type - 11 );
		} elseif ( 10 === $type || 11 === $type ) {
			$i = 0;
			$n = strlen( $word );
			while ( $i < $n ) {
				$c = ord( $word[$i] );
				if ( $c < 0xC0 ) {
					if ( $c >= 0x61 && $c <= 0x7A ) {
						$word[$i] = chr( $c ^ 32 );
					}
					$step = 1;
				} elseif ( $c < 0xE0 ) {
					if ( $i + 1 < $n ) {
						$word[$i + 1] = chr( ord( $word[$i + 1] ) ^ 32 );
					}
					$step = 2;
				} else {
					if ( $i + 2 < $n ) {
						$word[$i + 2] = chr( ord( $word[$i + 2] ) ^ 5 );
					}
					$step = 3;
				}
				if ( 10 === $type ) {
					break;
				}
				$i += $step;
			}
		}
		return $prefix . $word . $suffix;
	}

	private static function loadDictionary() : string {
		$data = @file_get_contents( __DIR__ . '/brotli-dictionary.bin' );
		$dict = false === $data ? false : @gzuncompress( $data );
		if ( false === $dict || 122784 !== strlen( $dict ) ) {
			throw new PdfException( 'The Brotli dictionary is missing or damaged' );
		}
		return $dict;
	}
}
