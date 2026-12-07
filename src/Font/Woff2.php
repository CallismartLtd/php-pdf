<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Font;

use Callismart\PhpPdf\Compression\Brotli;
use Callismart\PhpPdf\Exception\PdfException;

/**
 * WOFF2 decoder (W3C WOFF File Format 2.0): Brotli-compressed tables with
 * the glyf/loca and hmtx transforms undone.
 */
final class Woff2 {
	private const KNOWN_TAGS = [
		'cmap', 'head', 'hhea', 'hmtx', 'maxp', 'name', 'OS/2', 'post', 'cvt ', 'fpgm', 'glyf', 'loca', 'prep',
		'CFF ', 'VORG', 'EBDT', 'EBLC', 'gasp', 'hdmx', 'kern', 'LTSH', 'PCLT', 'VDMX', 'vhea', 'vmtx', 'BASE',
		'GDEF', 'GPOS', 'GSUB', 'EBSC', 'JSTF', 'MATH', 'CBDT', 'CBLC', 'COLR', 'CPAL', 'SVG ', 'sbix', 'acnt',
		'avar', 'bdat', 'bloc', 'bsln', 'cvar', 'fdsc', 'feat', 'fmtx', 'fvar', 'gvar', 'hsty', 'just', 'lcar',
		'mort', 'morx', 'opbd', 'prop', 'trak', 'Zapf', 'Silf', 'Glat', 'Gloc', 'Feat', 'Sill',
	];

	/** Largest total table size accepted (bytes), to bound memory use. */
	private const MAX_SIZE = 128 * 1024 * 1024;

	// composite glyph flags
	private const ARG_1_AND_2_ARE_WORDS = 0x0001;
	private const WE_HAVE_A_SCALE = 0x0008;
	private const MORE_COMPONENTS = 0x0020;
	private const WE_HAVE_AN_X_AND_Y_SCALE = 0x0040;
	private const WE_HAVE_A_TWO_BY_TWO = 0x0080;
	private const WE_HAVE_INSTRUCTIONS = 0x0100;

	private string $d = '';
	private int $p = 0;

	public static function toSfnt( string $data ) : string {
		return ( new self() )->decode( $data );
	}

	private function decode( string $data ) : string {
		if ( strlen( $data ) < 48 ) {
			throw new PdfException( 'Truncated WOFF2 font' );
		}
		$h = unpack( 'Nflavor/Nlength/nnumTables/nreserved/NtotalSfntSize/NtotalCompressedSize', $data, 4 );
		if ( 0x74746366 === $h['flavor'] ) {
			throw new PdfException( 'WOFF2 font collections are not supported' );
		}
		$this->d = $data;
		$this->p = 48;
		$directory = [];
		for ( $i = 0; $i < $h['numTables']; $i++ ) {
			$flags = $this->u8();
			$tagIndex = $flags & 0x3F;
			$tag = 63 === $tagIndex ? $this->bytes( 4 ) : self::KNOWN_TAGS[$tagIndex];
			$version = $flags >> 6;
			$origLength = $this->base128();
			$transformed = in_array( $tag, ['glyf', 'loca'], true ) ? 3 !== $version : 0 !== $version;
			$length = $transformed ? $this->base128() : $origLength;
			$directory[] = ['tag' => $tag, 'version' => $version, 'transformed' => $transformed, 'origLength' => $origLength, 'length' => $length];
		}
		$compressed = substr( $data, $this->p, $h['totalCompressedSize'] );
		if ( strlen( $compressed ) !== $h['totalCompressedSize'] ) {
			throw new PdfException( 'Truncated WOFF2 font data' );
		}
		$total = array_sum( array_column( $directory, 'length' ) );
		if ( $total > self::MAX_SIZE ) {
			throw new PdfException( 'WOFF2 font is too large' );
		}
		$stream = Brotli::decompress( $compressed, max( $total, 1 ) );
		if ( strlen( $stream ) < $total ) {
			throw new PdfException( 'WOFF2 font data is shorter than its tables' );
		}

		$raw = [];
		$offset = 0;
		foreach ( $directory as $t ) {
			$raw[$t['tag']] = substr( $stream, $offset, $t['length'] );
			$offset += $t['length'];
		}
		$transformed = array_column( $directory, 'transformed', 'tag' );

		$tables = $raw;
		$xMins = null;
		if ( isset( $raw['glyf'] ) && ( $transformed['glyf'] ?? false ) ) {
			[$tables['glyf'], $tables['loca'], $xMins, $indexFormat] = $this->glyf( $raw['glyf'] );
			if ( isset( $tables['head'] ) && strlen( $tables['head'] ) >= 52 ) {
				$tables['head'] = substr_replace( $tables['head'], pack( 'n', $indexFormat ), 50, 2 );
			}
		}
		if ( isset( $raw['hmtx'] ) && ( $transformed['hmtx'] ?? false ) ) {
			$tables['hmtx'] = $this->hmtx( $raw['hmtx'], $tables, $xMins );
		}
		foreach ( $directory as $t ) {
			if ( strlen( $tables[$t['tag']] ) !== $t['origLength'] && 'loca' !== $t['tag'] && 'glyf' !== $t['tag'] ) {
				throw new PdfException( "WOFF2 table '{$t['tag']}' has the wrong length" );
			}
		}
		return Woff::sfnt( $h['flavor'], $tables );
	}

	// ------------------------------------------------------------------
	// glyf / loca
	// ------------------------------------------------------------------

	/**
	 * @return array{string,string,list<int>,int} glyf, loca, xMin per glyph, index format
	 */
	private function glyf( string $data ) : array {
		if ( strlen( $data ) < 36 ) {
			throw new PdfException( 'Truncated WOFF2 glyf table' );
		}
		$h = unpack( 'nreserved/noptions/nnumGlyphs/nindexFormat/NnContour/NnPoints/Nflag/Nglyph/Ncomposite/Nbbox/Ninstruction', $data );
		$numGlyphs = $h['numGlyphs'];
		$offset = 36;
		$streams = [];
		foreach ( ['nContour', 'nPoints', 'flag', 'glyph', 'composite', 'bbox', 'instruction'] as $name ) {
			$streams[$name] = [$offset, $offset + $h[$name]];
			$offset += $h[$name];
		}
		if ( $offset > strlen( $data ) ) {
			throw new PdfException( 'Truncated WOFF2 glyf streams' );
		}
		$overlap = null;
		if ( $h['options'] & 1 ) {
			$overlap = substr( $data, $offset, ( $numGlyphs + 7 ) >> 3 );
		}
		$bitmapLength = 4 * intdiv( $numGlyphs + 31, 32 );
		$bboxBitmap = substr( $data, $streams['bbox'][0], $bitmapLength );
		$bboxPos = $streams['bbox'][0] + $bitmapLength;
		$pos = array_map( static fn ( array $s ) : int => $s[0], $streams );
		$end = array_map( static fn ( array $s ) : int => $s[1], $streams );

		$take = static function ( string $stream, int $n ) use ( &$pos, $end, $data ) : string {
			if ( $pos[$stream] + $n > $end[$stream] ) {
				throw new PdfException( "WOFF2 glyf {$stream} stream overrun" );
			}
			$s = substr( $data, $pos[$stream], $n );
			$pos[$stream] += $n;
			return $s;
		};
		$u16 = static fn ( string $stream ) : int => unpack( 'n', $take( $stream, 2 ) )[1];
		$i16 = static function ( string $stream ) use ( $u16 ) : int {
			$v = $u16( $stream );
			return $v >= 0x8000 ? $v - 0x10000 : $v;
		};
		$u255 = static function ( string $stream ) use ( $take, $u16 ) : int {
			$code = ord( $take( $stream, 1 ) );
			return match ( $code ) {
				253 => $u16( $stream ),
				255 => 253 + ord( $take( $stream, 1 ) ),
				254 => 506 + ord( $take( $stream, 1 ) ),
				default => $code,
			};
		};

		$glyf = '';
		$loca = [];
		$xMins = [];
		$short = 0 === $h['indexFormat'];
		for ( $g = 0; $g < $numGlyphs; $g++ ) {
			$loca[] = strlen( $glyf );
			$hasBbox = 0 !== ( ord( $bboxBitmap[$g >> 3] ?? "\0" ) & ( 0x80 >> ( $g & 7 ) ) );
			$bbox = null;
			if ( $hasBbox ) {
				if ( $bboxPos + 8 > $end['bbox'] ) {
					throw new PdfException( 'WOFF2 bbox stream overrun' );
				}
				$bbox = array_values( unpack( 'n4', $data, $bboxPos ) );
				$bbox = array_map( static fn ( int $v ) : int => $v >= 0x8000 ? $v - 0x10000 : $v, $bbox );
				$bboxPos += 8;
			}
			$contours = $i16( 'nContour' );
			if ( 0 === $contours ) {
				$xMins[] = 0;
				continue;
			}
			if ( -1 === $contours ) {
				if ( null === $bbox ) {
					throw new PdfException( 'WOFF2 composite glyph without a bounding box' );
				}
				// copy the component records
				$start = $pos['composite'];
				$instructions = false;
				do {
					$flags = $u16( 'composite' );
					$size = 2 + ( $flags & self::ARG_1_AND_2_ARE_WORDS ? 4 : 2 );
					if ( $flags & self::WE_HAVE_A_SCALE ) {
						$size += 2;
					} elseif ( $flags & self::WE_HAVE_AN_X_AND_Y_SCALE ) {
						$size += 4;
					} elseif ( $flags & self::WE_HAVE_A_TWO_BY_TWO ) {
						$size += 8;
					}
					$take( 'composite', $size );
					$instructions = $instructions || ( $flags & self::WE_HAVE_INSTRUCTIONS );
				} while ( $flags & self::MORE_COMPONENTS );
				$glyph = pack( 'n5', 0xFFFF, ...array_map( static fn ( int $v ) : int => $v & 0xFFFF, $bbox ) )
					. substr( $data, $start, $pos['composite'] - $start );
				if ( $instructions ) {
					$n = $u255( 'glyph' );
					$glyph .= pack( 'n', $n ) . $take( 'instruction', $n );
				}
				$xMins[] = $bbox[0];
			} else {
				// simple glyph
				$endPts = [];
				$total = 0;
				for ( $c = 0; $c < $contours; $c++ ) {
					$total += $u255( 'nPoints' );
					$endPts[] = $total - 1;
				}
				$flagBytes = $take( 'flag', $total );
				$xs = [];
				$ys = [];
				$on = [];
				$x = 0;
				$y = 0;
				for ( $i = 0; $i < $total; $i++ ) {
					$flag = ord( $flagBytes[$i] );
					$on[] = 0 === ( $flag & 0x80 );
					$flag &= 0x7F;
					$n = $flag < 84 ? 1 : ( $flag < 120 ? 2 : ( $flag < 124 ? 3 : 4 ) );
					$b = array_map( 'ord', str_split( $take( 'glyph', $n ) ) );
					$sx = $flag & 1 ? 1 : -1;
					$sy = ( $flag >> 1 ) & 1 ? 1 : -1;
					if ( $flag < 10 ) {
						$dx = 0;
						$dy = $sx * ( ( ( $flag & 14 ) << 7 ) + $b[0] );
					} elseif ( $flag < 20 ) {
						$dx = $sx * ( ( ( ( $flag - 10 ) & 14 ) << 7 ) + $b[0] );
						$dy = 0;
					} elseif ( $flag < 84 ) {
						$b0 = $flag - 20;
						$dx = $sx * ( 1 + ( $b0 & 0x30 ) + ( $b[0] >> 4 ) );
						$dy = $sy * ( 1 + ( ( $b0 & 0x0C ) << 2 ) + ( $b[0] & 0x0F ) );
					} elseif ( $flag < 120 ) {
						$b0 = $flag - 84;
						$dx = $sx * ( 1 + ( intdiv( $b0, 12 ) << 8 ) + $b[0] );
						$dy = $sy * ( 1 + ( ( ( $b0 % 12 ) >> 2 ) << 8 ) + $b[1] );
					} elseif ( $flag < 124 ) {
						$dx = $sx * ( ( $b[0] << 4 ) + ( $b[1] >> 4 ) );
						$dy = $sy * ( ( ( $b[1] & 0x0F ) << 8 ) + $b[2] );
					} else {
						$dx = $sx * ( ( $b[0] << 8 ) + $b[1] );
						$dy = $sy * ( ( $b[2] << 8 ) + $b[3] );
					}
					$x += $dx;
					$y += $dy;
					$xs[] = $x;
					$ys[] = $y;
				}
				$n = $u255( 'glyph' );
				$instructions = $take( 'instruction', $n );
				$bbox ??= $total > 0 ? [min( $xs ), min( $ys ), max( $xs ), max( $ys )] : [0, 0, 0, 0];
				$overlapFlag = null !== $overlap && 0 !== ( ord( $overlap[$g >> 3] ?? "\0" ) & ( 0x80 >> ( $g & 7 ) ) );
				$glyph = pack( 'n5', $contours, ...array_map( static fn ( int $v ) : int => $v & 0xFFFF, $bbox ) )
					. pack( 'n*', ...$endPts ) . pack( 'n', $n ) . $instructions
					. self::points( $xs, $ys, $on, $overlapFlag );
				$xMins[] = $bbox[0];
			}
			$glyf .= $glyph;
			$align = $short ? 2 : 4;
			$glyf .= str_repeat( "\0", ( $align - strlen( $glyf ) % $align ) % $align );
		}
		$loca[] = strlen( $glyf );
		$locaData = $short
			? pack( 'n*', ...array_map( static fn ( int $o ) : int => $o >> 1, $loca ) )
			: pack( 'N*', ...$loca );
		return [$glyf, $locaData, $xMins, $short ? 0 : 1];
	}

	/**
	 * Encode points as TrueType flags and coordinates.
	 *
	 * @param list<int> $xs
	 * @param list<int> $ys
	 * @param list<bool> $on
	 */
	private static function points( array $xs, array $ys, array $on, bool $overlap ) : string {
		$flags = [];
		$xData = '';
		$yData = '';
		$px = 0;
		$py = 0;
		foreach ( $xs as $i => $x ) {
			$dx = $x - $px;
			$dy = $ys[$i] - $py;
			$px = $x;
			$py = $ys[$i];
			$flag = $on[$i] ? 0x01 : 0;
			if ( 0 === $i && $overlap ) {
				$flag |= 0x40;
			}
			if ( 0 === $dx ) {
				$flag |= 0x10;
			} elseif ( $dx > -256 && $dx < 256 ) {
				$flag |= 0x02 | ( $dx > 0 ? 0x10 : 0 );
				$xData .= chr( abs( $dx ) );
			} else {
				$xData .= pack( 'n', $dx & 0xFFFF );
			}
			if ( 0 === $dy ) {
				$flag |= 0x20;
			} elseif ( $dy > -256 && $dy < 256 ) {
				$flag |= 0x04 | ( $dy > 0 ? 0x20 : 0 );
				$yData .= chr( abs( $dy ) );
			} else {
				$yData .= pack( 'n', $dy & 0xFFFF );
			}
			$flags[] = $flag;
		}
		// run-length encode repeated flags
		$out = '';
		$count = count( $flags );
		for ( $i = 0; $i < $count; ) {
			$run = 1;
			while ( $i + $run < $count && $flags[$i + $run] === $flags[$i] && $run < 256 ) {
				$run++;
			}
			if ( $run > 1 ) {
				$out .= chr( $flags[$i] | 0x08 ) . chr( $run - 1 );
			} else {
				$out .= chr( $flags[$i] );
			}
			$i += $run;
		}
		return $out . $xData . $yData;
	}

	// ------------------------------------------------------------------
	// hmtx
	// ------------------------------------------------------------------

	/**
	 * @param array<string,string> $tables
	 * @param list<int>|null $xMins
	 */
	private function hmtx( string $data, array $tables, ?array $xMins ) : string {
		if ( null === $xMins || ! isset( $tables['hhea'], $tables['maxp'] ) ) {
			throw new PdfException( 'WOFF2 hmtx transform needs the glyf table' );
		}
		$numHMetrics = unpack( 'n', $tables['hhea'], 34 )[1];
		$numGlyphs = unpack( 'n', $tables['maxp'], 4 )[1];
		$flags = ord( $data[0] ?? "\0" );
		$p = 1;
		$read = static function ( int $count ) use ( $data, &$p ) : array {
			if ( $p + 2 * $count > strlen( $data ) ) {
				throw new PdfException( 'Truncated WOFF2 hmtx table' );
			}
			$values = $count > 0 ? array_values( unpack( "n{$count}", $data, $p ) ) : [];
			$p += 2 * $count;
			return $values;
		};
		$advances = $read( $numHMetrics );
		$lsbs = $flags & 1 ? array_slice( $xMins, 0, $numHMetrics ) : $read( $numHMetrics );
		$rest = $flags & 2 ? array_slice( $xMins, $numHMetrics, $numGlyphs - $numHMetrics ) : $read( $numGlyphs - $numHMetrics );
		$out = '';
		foreach ( $advances as $i => $adv ) {
			$out .= pack( 'nn', $adv, ( $lsbs[$i] ?? 0 ) & 0xFFFF );
		}
		foreach ( $rest as $lsb ) {
			$out .= pack( 'n', $lsb & 0xFFFF );
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// Header reading
	// ------------------------------------------------------------------

	private function u8() : int {
		if ( $this->p >= strlen( $this->d ) ) {
			throw new PdfException( 'Truncated WOFF2 table directory' );
		}
		return ord( $this->d[$this->p++] );
	}

	private function bytes( int $n ) : string {
		$s = substr( $this->d, $this->p, $n );
		if ( strlen( $s ) !== $n ) {
			throw new PdfException( 'Truncated WOFF2 table directory' );
		}
		$this->p += $n;
		return $s;
	}

	private function base128() : int {
		$value = 0;
		for ( $i = 0; $i < 5; $i++ ) {
			$byte = $this->u8();
			if ( 0 === $i && 0x80 === $byte ) {
				throw new PdfException( 'Invalid WOFF2 number' );
			}
			$value = ( $value << 7 ) | ( $byte & 0x7F );
			if ( 0 === ( $byte & 0x80 ) ) {
				return $value;
			}
		}
		throw new PdfException( 'Invalid WOFF2 number' );
	}
}
