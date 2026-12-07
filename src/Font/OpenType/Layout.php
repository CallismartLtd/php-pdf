<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Font\OpenType;

/**
 * Reads and applies an OpenType GSUB or GPOS table.
 *
 * Supported lookups:
 * - GSUB: single, multiple, ligature, contextual, chained contextual and extension.
 * - GPOS: single, pair, cursive, mark-to-base, mark-to-ligature, mark-to-mark,
 *   contextual, chained contextual and extension.
 *
 * Alternate and reverse chaining substitutions are not applied: no
 * default feature uses them.
 *
 * @internal used by the shaper
 */
final class Layout {
	private const IGNORE_BASE = 2;
	private const IGNORE_LIGATURES = 4;
	private const IGNORE_MARKS = 8;
	private const USE_MARK_FILTERING_SET = 0x10;

	/** @var array<int,array{int,int,list<int>,int}> lookup index => type, flag, subtable offsets, mark filtering set */
	private array $lookups = [];
	/** @var array<int,array<int,int>> */
	private array $coverages = [];
	/** @var array<int,array<int,int>> */
	private array $classDefs = [];
	/** @var array<int,array<int,int>|null> lookup index => glyphs it can start at */
	private array $firstGlyphs = [];
	/** @var array<string,array<string,list<int>>> script => feature => lookups */
	private array $features = [];

	/** Direction of the run being positioned (for cursive attachment). */
	public bool $rtlRun = false;

	private bool $autoZwj = true;
	/** Mask of the features being applied: glyphs of an input sequence must carry it. */
	private int $mask = -1;

	/** Lookup flag and mark filtering set of the lookup being applied. */
	private int $flag = 0;
	private int $filterSet = -1;

	public function __construct(
		private readonly string $d,
		private readonly int $base,
		private readonly bool $gpos,
		private readonly Gdef $gdef,
	) {}

	/**
	 * The lookups of the requested features for a script, in lookup list
	 * order, each with the mask bits of the features that use it.
	 *
	 * @param list<string> $scripts script tags in order of preference
	 * @param array<string,int> $features feature tag => mask
	 * @return array<int,int> lookup index => mask
	 */
	public function lookupsFor( array $scripts, array $features ) : array {
		$byFeature = $this->scriptFeatures( $scripts );
		$out = [];
		foreach ( $features as $tag => $mask ) {
			foreach ( $byFeature[$tag] ?? [] as $lookup ) {
				$out[$lookup] = ( $out[$lookup] ?? 0 ) | $mask;
			}
		}
		ksort( $out );
		return $out;
	}

	/** @param list<string> $scripts */
	public function hasFeature( array $scripts, string $tag ) : bool {
		return [] !== ( $this->scriptFeatures( $scripts )[$tag] ?? [] );
	}

	/**
	 * Feature tag => lookup indexes for the default language system of
	 * the first script the table supports.
	 *
	 * @param list<string> $scripts
	 * @return array<string,list<int>>
	 */
	private function scriptFeatures( array $scripts ) : array {
		$key = implode( ',', $scripts );
		if ( isset( $this->features[$key] ) ) {
			return $this->features[$key];
		}
		$scriptList = $this->base + $this->u16( $this->base + 4 );
		$featureList = $this->base + $this->u16( $this->base + 6 );
		$records = [];
		$n = $this->u16( $scriptList );
		for ( $i = 0; $i < $n; $i++ ) {
			$records[substr( $this->d, $scriptList + 2 + 6 * $i, 4 )] = $scriptList + $this->u16( $scriptList + 6 + 6 * $i );
		}
		$script = null;
		foreach ( [...$scripts, 'DFLT', 'dflt', 'latn'] as $tag ) {
			if ( isset( $records[$tag] ) ) {
				$script = $records[$tag];
				break;
			}
		}
		$out = [];
		if ( null !== $script ) {
			$langSys = $this->u16( $script );
			if ( 0 === $langSys && $this->u16( $script + 2 ) > 0 ) {
				$langSys = $this->u16( $script + 8 ); // no default: use the first language
			}
			if ( 0 !== $langSys ) {
				$ls = $script + $langSys;
				$indexes = [];
				$required = $this->u16( $ls + 2 );
				if ( 0xFFFF !== $required ) {
					$indexes[] = $required;
				}
				$count = $this->u16( $ls + 4 );
				for ( $i = 0; $i < $count; $i++ ) {
					$indexes[] = $this->u16( $ls + 6 + 2 * $i );
				}
				$numFeatures = $this->u16( $featureList );
				foreach ( $indexes as $fi ) {
					if ( $fi >= $numFeatures ) {
						continue;
					}
					$tag = substr( $this->d, $featureList + 2 + 6 * $fi, 4 );
					$feature = $featureList + $this->u16( $featureList + 6 + 6 * $fi );
					$lookups = $this->u16( $feature + 2 );
					for ( $i = 0; $i < $lookups; $i++ ) {
						$out[$tag][] = $this->u16( $feature + 4 + 2 * $i );
					}
				}
			}
		}
		return $this->features[$key] = $out;
	}

	/**
	 * Apply one lookup to every glyph whose mask matches.
	 *
	 * @param bool $autoZwj whether input sequences may skip zero width joiners
	 *                      (false for features that handle joiners themselves)
	 */
	public function apply( GlyphBuffer $b, int $lookupIndex, int $mask, bool $autoZwj = true ) : void {
		$this->autoZwj = $autoZwj;
		$this->mask = $mask;
		$lookup = $this->lookup( $lookupIndex );
		if ( null === $lookup ) {
			return;
		}
		$first = $this->firstGlyphs( $lookupIndex, $lookup );
		$i = 0;
		while ( $i < $b->count() ) {
			if ( 0 === ( $b->masks[$i] & $mask ) || ( null !== $first && ! isset( $first[$b->glyphs[$i]] ) ) ) {
				$i++;
				continue;
			}
			$next = $this->applyAt( $b, $lookup, $i );
			$i = null === $next ? $i + 1 : max( $next, $i + 1 );
		}
	}

	/**
	 * Apply a lookup at one position.
	 *
	 * @param array{int,int,list<int>,int} $lookup
	 * @return int|null where to continue, or null when nothing applied
	 */
	private function applyAt( GlyphBuffer $b, array $lookup, int $i ) : ?int {
		[$type, $flag, $subtables, $filterSet] = $lookup;
		$saved = [$this->flag, $this->filterSet];
		$this->flag = $flag;
		$this->filterSet = $filterSet;
		try {
			if ( $this->ignored( $b, $i ) ) {
				return null;
			}
			foreach ( $subtables as $st ) {
				$next = $this->gpos ? $this->position( $b, $type, $st, $i ) : $this->substitute( $b, $type, $st, $i );
				if ( null !== $next ) {
					return $next;
				}
			}
			return null;
		} finally {
			[$this->flag, $this->filterSet] = $saved;
		}
	}

	/**
	 * Glyphs a lookup can start at (the union of its subtables' first
	 * coverage), to skip the others quickly; null when unknown.
	 *
	 * @param array{int,int,list<int>,int} $lookup
	 * @return array<int,int>|null
	 */
	private function firstGlyphs( int $index, array $lookup ) : ?array {
		if ( array_key_exists( $index, $this->firstGlyphs ) ) {
			return $this->firstGlyphs[$index];
		}
		[$type, , $subtables] = $lookup;
		$contextual = $this->gpos ? [7 => false, 8 => true] : [5 => false, 6 => true];
		$union = [];
		foreach ( $subtables as $st ) {
			if ( isset( $contextual[$type] ) && 3 === $this->u16( $st ) ) {
				if ( $contextual[$type] ) {
					$backtrack = $this->u16( $st + 2 );
					$at = $st + 4 + 2 * $backtrack;
					if ( 0 === $this->u16( $at ) ) {
						return $this->firstGlyphs[$index] = null;
					}
					$cov = $st + $this->u16( $at + 2 );
				} else {
					$cov = $st + $this->u16( $st + 6 );
				}
			} elseif ( $this->gpos ? $type >= 1 && $type <= 8 : in_array( $type, [1, 2, 4, 5, 6], true ) ) {
				$cov = $st + $this->u16( $st + 2 );
			} else {
				return $this->firstGlyphs[$index] = null;
			}
			$union += $this->coverages[$cov] ??= self::readCoverage( $this->d, $cov );
		}
		return $this->firstGlyphs[$index] = $union;
	}

	/** @return array{int,int,list<int>,int}|null */
	private function lookup( int $index ) : ?array {
		if ( array_key_exists( $index, $this->lookups ) ) {
			return $this->lookups[$index];
		}
		$list = $this->base + $this->u16( $this->base + 8 );
		if ( $index >= $this->u16( $list ) ) {
			return $this->lookups[$index] = null;
		}
		$l = $list + $this->u16( $list + 2 + 2 * $index );
		$type = $this->u16( $l );
		$flag = $this->u16( $l + 2 );
		$count = $this->u16( $l + 4 );
		$subtables = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$st = $l + $this->u16( $l + 6 + 2 * $i );
			if ( ( $this->gpos ? 9 : 7 ) === $type ) {
				$type = $this->u16( $st + 2 );
				$st += $this->u32( $st + 4 );
			}
			$subtables[] = $st;
		}
		$filterSet = $flag & self::USE_MARK_FILTERING_SET ? $this->u16( $l + 6 + 2 * $count ) : -1;
		return $this->lookups[$index] = [$type, $flag, $subtables, $filterSet];
	}

	// ------------------------------------------------------------------
	// Glyph skipping
	// ------------------------------------------------------------------

	/** Whether the current lookup flag skips the glyph at $i. */
	private function ignored( GlyphBuffer $b, int $i ) : bool {
		$class = $b->classes[$i];
		$flag = $this->flag;
		if ( GlyphBuffer::MARK === $class ) {
			if ( $flag & self::IGNORE_MARKS ) {
				return true;
			}
			if ( $this->filterSet >= 0 ) {
				return ! $this->gdef->inMarkSet( $this->filterSet, $b->glyphs[$i] );
			}
			if ( $flag & 0xFF00 ) {
				return $this->gdef->markAttachClass( $b->glyphs[$i] ) !== $flag >> 8;
			}
			return false;
		}
		if ( GlyphBuffer::BASE === $class ) {
			return 0 !== ( $flag & self::IGNORE_BASE );
		}
		if ( GlyphBuffer::LIGATURE === $class ) {
			return 0 !== ( $flag & self::IGNORE_LIGATURES );
		}
		return false;
	}

	/**
	 * Whether matching steps over a default ignorable glyph (as HarfBuzz
	 * does): zero width non-joiners in GPOS and around the input;
	 * zero width joiners around the input and, unless the feature
	 * handles joiners itself, inside it; other ignorables always.
	 */
	private function skipsIgnorable( GlyphBuffer $b, int $i, bool $context ) : bool {
		return match ( $b->ignorable[$i] ) {
			0 => false,
			GlyphBuffer::ZWNJ => $this->gpos || $context,
			GlyphBuffer::ZWJ => $context || $this->autoZwj,
			default => true,
		};
	}

	/**
	 * Next glyph after $i not skipped by the lookup flag, or -1. Inside
	 * the input sequence a glyph without the feature mask stops the match.
	 */
	private function next( GlyphBuffer $b, int $i, bool $context = false ) : int {
		$n = $b->count();
		for ( $j = $i + 1; $j < $n; $j++ ) {
			if ( ! $this->ignored( $b, $j ) && ! $this->skipsIgnorable( $b, $j, $context ) ) {
				return $context || 0 !== ( $b->masks[$j] & $this->mask ) ? $j : -1;
			}
		}
		return -1;
	}

	/** Previous glyph before $i not skipped by the lookup flag, or -1. */
	private function prev( GlyphBuffer $b, int $i, bool $context = false ) : int {
		for ( $j = $i - 1; $j >= 0; $j-- ) {
			if ( ! $this->ignored( $b, $j ) && ! $this->skipsIgnorable( $b, $j, $context ) ) {
				return $context || 0 !== ( $b->masks[$j] & $this->mask ) ? $j : -1;
			}
		}
		return -1;
	}

	// ------------------------------------------------------------------
	// GSUB
	// ------------------------------------------------------------------

	private function substitute( GlyphBuffer $b, int $type, int $st, int $i ) : ?int {
		$g = $b->glyphs[$i];
		switch ( $type ) {
			case 1: // single
				$ci = $this->coverage( $st + $this->u16( $st + 2 ), $g );
				if ( null === $ci ) {
					return null;
				}
				$new = 1 === $this->u16( $st )
					? ( $g + $this->i16( $st + 4 ) ) & 0xFFFF
					: $this->u16( $st + 6 + 2 * $ci );
				$b->glyphs[$i] = $new;
				$b->classes[$i] = $this->gdef->glyphClass( $new, $b->classes[$i] );
				return $i + 1;
			case 2: // multiple
				$ci = $this->coverage( $st + $this->u16( $st + 2 ), $g );
				if ( null === $ci ) {
					return null;
				}
				$seq = $st + $this->u16( $st + 6 + 2 * $ci );
				$count = $this->u16( $seq );
				$glyphs = [];
				$classes = [];
				for ( $k = 0; $k < $count; $k++ ) {
					$glyphs[] = $this->u16( $seq + 2 + 2 * $k );
					$classes[] = $this->gdef->glyphClass( end( $glyphs ), $b->classes[$i] );
				}
				$b->replace( $i, 1, $glyphs, $classes );
				return $i + $count;
			case 4: // ligature
				return $this->ligature( $b, $st, $i );
			case 5:
				return $this->context( $b, $st, $i, false );
			case 6:
				return $this->context( $b, $st, $i, true );
		}
		return null;
	}

	private function ligature( GlyphBuffer $b, int $st, int $i ) : ?int {
		$ci = $this->coverage( $st + $this->u16( $st + 2 ), $b->glyphs[$i] );
		if ( null === $ci ) {
			return null;
		}
		$set = $st + $this->u16( $st + 6 + 2 * $ci );
		$count = $this->u16( $set );
		for ( $k = 0; $k < $count; $k++ ) {
			$lig = $set + $this->u16( $set + 2 + 2 * $k );
			$comps = $this->u16( $lig + 2 );
			$positions = [$i];
			$j = $i;
			for ( $c = 1; $c < $comps; $c++ ) {
				$j = $this->next( $b, $j );
				if ( $j < 0 || $b->glyphs[$j] !== $this->u16( $lig + 2 + 2 * $c ) ) {
					continue 2;
				}
				$positions[] = $j;
			}
			$glyph = $this->u16( $lig );
			$last = end( $positions );
			$b->mergeClusters( $i, $last );
			$isMarkLigature = true;
			foreach ( $positions as $p ) {
				$isMarkLigature = $isMarkLigature && GlyphBuffer::MARK === $b->classes[$p];
			}
			$ligId = $isMarkLigature ? 0 : $b->newLigatureId();
			// marks skipped between the components remember which component they follow
			$component = 0;
			for ( $p = $i + 1; $p <= $last; $p++ ) {
				if ( in_array( $p, $positions, true ) ) {
					$component++;
				} elseif ( $ligId > 0 ) {
					$b->ligIds[$p] = $ligId;
					$b->ligComps[$p] = $component + 1;
				}
			}
			for ( $p = count( $positions ) - 1; $p >= 1; $p-- ) {
				$b->delete( $positions[$p] );
			}
			$b->glyphs[$i] = $glyph;
			$b->classes[$i] = $this->gdef->glyphClass( $glyph, $isMarkLigature ? GlyphBuffer::MARK : GlyphBuffer::LIGATURE );
			$b->ligIds[$i] = $ligId;
			$b->ligComps[$i] = 0;
			return $i + 1;
		}
		return null;
	}

	// ------------------------------------------------------------------
	// Contextual lookups (GSUB 5/6, GPOS 7/8)
	// ------------------------------------------------------------------

	private function context( GlyphBuffer $b, int $st, int $i, bool $chained ) : ?int {
		$format = $this->u16( $st );
		$g = $b->glyphs[$i];
		if ( 3 === $format ) {
			if ( $chained ) {
				$p = $st + 2;
				$backtrack = $this->offsets( $p, $st );
				$p += 2 + 2 * count( $backtrack );
				$input = $this->offsets( $p, $st );
				$p += 2 + 2 * count( $input );
				$lookahead = $this->offsets( $p, $st );
				$p += 2 + 2 * count( $lookahead );
			} else {
				$inputCount = $this->u16( $st + 2 );
				$recordCount = $this->u16( $st + 4 );
				$input = [];
				for ( $k = 0; $k < $inputCount; $k++ ) {
					$input[] = $st + $this->u16( $st + 6 + 2 * $k );
				}
				$backtrack = [];
				$lookahead = [];
				$p = $st + 4 + 2 * $inputCount; // records follow the coverages; count is at st + 4
			}
			if ( ! $input || null === $this->coverage( $input[0], $g ) ) {
				return null;
			}
			$test = fn ( int $cov ) : \Closure => fn ( int $glyph ) : bool => null !== $this->coverage( $cov, $glyph );
			$count = $chained ? $this->u16( $p ) : $this->u16( $st + 4 );
			return $this->matchRule(
				$b,
				$i,
				array_map( $test, array_slice( $input, 1 ) ),
				array_map( $test, $backtrack ),
				array_map( $test, $lookahead ),
				$count,
				$p + 2,
			);
		}

		$ci = $this->coverage( $st + $this->u16( $st + 2 ), $g );
		if ( null === $ci ) {
			return null;
		}
		if ( 1 === $format ) {
			$count = $this->u16( $st + 4 );
			if ( $ci >= $count ) {
				return null;
			}
			$set = $this->u16( $st + 6 + 2 * $ci );
			$value = static fn ( int $expected ) : \Closure => static fn ( int $glyph ) : bool => $glyph === $expected;
			return 0 === $set ? null : $this->ruleSet( $b, $i, $st + $set, $chained, $value, $value, $value );
		}
		if ( 2 === $format ) {
			if ( $chained ) {
				$backDef = $st + $this->u16( $st + 4 );
				$inputDef = $st + $this->u16( $st + 6 );
				$aheadDef = $st + $this->u16( $st + 8 );
				$countAt = $st + 10;
			} else {
				$inputDef = $backDef = $aheadDef = $st + $this->u16( $st + 4 );
				$countAt = $st + 6;
			}
			$class = $this->classOf( $inputDef, $g );
			if ( $class >= $this->u16( $countAt ) ) {
				return null;
			}
			$set = $this->u16( $countAt + 2 + 2 * $class );
			$by = fn ( int $def ) : \Closure => fn ( int $expected ) : \Closure => fn ( int $glyph ) : bool => $this->classOf( $def, $glyph ) === $expected;
			return 0 === $set ? null : $this->ruleSet( $b, $i, $st + $set, $chained, $by( $backDef ), $by( $inputDef ), $by( $aheadDef ) );
		}
		return null;
	}

	/** @return list<int> absolute offsets of a counted list of Offset16 */
	private function offsets( int $at, int $base ) : array {
		$out = [];
		$n = $this->u16( $at );
		for ( $k = 0; $k < $n; $k++ ) {
			$out[] = $base + $this->u16( $at + 2 + 2 * $k );
		}
		return $out;
	}

	/**
	 * Try the rules of a rule set (formats 1 and 2) in order.
	 *
	 * @param \Closure(int):\Closure(int):bool $back
	 * @param \Closure(int):\Closure(int):bool $input
	 * @param \Closure(int):\Closure(int):bool $ahead
	 */
	private function ruleSet( GlyphBuffer $b, int $i, int $set, bool $chained, \Closure $back, \Closure $input, \Closure $ahead ) : ?int {
		$rules = $this->u16( $set );
		for ( $r = 0; $r < $rules; $r++ ) {
			$rule = $set + $this->u16( $set + 2 + 2 * $r );
			$backtrack = [];
			$lookahead = [];
			if ( $chained ) {
				$p = $rule;
				$n = $this->u16( $p );
				for ( $k = 0; $k < $n; $k++ ) {
					$backtrack[] = $back( $this->u16( $p + 2 + 2 * $k ) );
				}
				$p += 2 + 2 * $n;
				$n = $this->u16( $p );
				$inputs = [];
				for ( $k = 1; $k < $n; $k++ ) {
					$inputs[] = $input( $this->u16( $p + 2 * $k ) );
				}
				$p += 2 * max( 1, $n );
				$n = $this->u16( $p );
				for ( $k = 0; $k < $n; $k++ ) {
					$lookahead[] = $ahead( $this->u16( $p + 2 + 2 * $k ) );
				}
				$p += 2 + 2 * $n;
				$count = $this->u16( $p );
				$records = $p + 2;
			} else {
				// glyphCount, seqLookupCount, input[glyphCount - 1], records
				$n = $this->u16( $rule );
				$inputs = [];
				for ( $k = 1; $k < $n; $k++ ) {
					$inputs[] = $input( $this->u16( $rule + 2 + 2 * $k ) );
				}
				$count = $this->u16( $rule + 2 );
				$records = $rule + 2 + 2 * max( 1, $n );
			}
			$next = $this->matchRule( $b, $i, $inputs, $backtrack, $lookahead, $count, $records );
			if ( null !== $next ) {
				return $next;
			}
		}
		return null;
	}

	/**
	 * Match the input, backtrack and lookahead sequences around $i and
	 * apply the nested lookups.
	 *
	 * @param list<\Closure(int):bool> $inputs tests for the input glyphs after the first
	 * @param list<\Closure(int):bool> $backtrack nearest first
	 * @param list<\Closure(int):bool> $lookahead
	 * @param int $count number of SeqLookupRecords
	 * @param int $records offset of the first SeqLookupRecord
	 */
	private function matchRule( GlyphBuffer $b, int $i, array $inputs, array $backtrack, array $lookahead, int $count, int $records ) : ?int {
		$positions = [$i];
		$j = $i;
		foreach ( $inputs as $test ) {
			$j = $this->next( $b, $j );
			if ( $j < 0 || ! $test( $b->glyphs[$j] ) ) {
				return null;
			}
			$positions[] = $j;
		}
		$k = $i;
		foreach ( $backtrack as $test ) {
			$k = $this->prev( $b, $k, true );
			if ( $k < 0 || ! $test( $b->glyphs[$k] ) ) {
				return null;
			}
		}
		$k = $j;
		foreach ( $lookahead as $test ) {
			$k = $this->next( $b, $k, true );
			if ( $k < 0 || ! $test( $b->glyphs[$k] ) ) {
				return null;
			}
		}

		$end = $j + 1;
		for ( $r = 0; $r < $count; $r++ ) {
			$seqIndex = $this->u16( $records + 4 * $r );
			$lookupIndex = $this->u16( $records + 2 + 4 * $r );
			if ( ! isset( $positions[$seqIndex] ) ) {
				continue;
			}
			$lookup = $this->lookup( $lookupIndex );
			if ( null === $lookup ) {
				continue;
			}
			$at = $positions[$seqIndex];
			$before = $b->count();
			$this->applyAt( $b, $lookup, $at );
			$delta = $b->count() - $before;
			if ( 0 !== $delta ) {
				$end += $delta;
				foreach ( $positions as $p => $pos ) {
					if ( $pos > $at ) {
						$positions[$p] = max( $at, $pos + $delta );
					}
				}
			}
		}
		return max( $i + 1, $end );
	}

	// ------------------------------------------------------------------
	// GPOS
	// ------------------------------------------------------------------

	private function position( GlyphBuffer $b, int $type, int $st, int $i ) : ?int {
		$g = $b->glyphs[$i];
		switch ( $type ) {
			case 1: // single adjustment
				$ci = $this->coverage( $st + $this->u16( $st + 2 ), $g );
				if ( null === $ci ) {
					return null;
				}
				$format = $this->u16( $st + 4 );
				$size = self::valueSize( $format );
				$this->applyValue( $b, $i, $format, 1 === $this->u16( $st ) ? $st + 6 : $st + 8 + $ci * $size );
				return $i + 1;
			case 2:
				return $this->pair( $b, $st, $i );
			case 3:
				return $this->cursive( $b, $st, $i );
			case 4:
			case 5:
			case 6:
				return $this->mark( $b, $type, $st, $i );
			case 7:
				return $this->context( $b, $st, $i, false );
			case 8:
				return $this->context( $b, $st, $i, true );
		}
		return null;
	}

	private function pair( GlyphBuffer $b, int $st, int $i ) : ?int {
		if ( null === $this->coverage( $st + $this->u16( $st + 2 ), $b->glyphs[$i] ) ) {
			return null;
		}
		$j = $this->next( $b, $i );
		if ( $j < 0 ) {
			return null;
		}
		$f1 = $this->u16( $st + 4 );
		$f2 = $this->u16( $st + 6 );
		$s1 = self::valueSize( $f1 );
		$s2 = self::valueSize( $f2 );
		if ( 1 === $this->u16( $st ) ) {
			$ci = $this->coverage( $st + $this->u16( $st + 2 ), $b->glyphs[$i] );
			$set = $st + $this->u16( $st + 10 + 2 * $ci );
			$count = $this->u16( $set );
			$record = 2 + $s1 + $s2;
			$second = $b->glyphs[$j];
			$lo = 0;
			$hi = $count - 1;
			$found = null;
			while ( $lo <= $hi ) {
				$mid = ( $lo + $hi ) >> 1;
				$gid = $this->u16( $set + 2 + $mid * $record );
				if ( $gid < $second ) {
					$lo = $mid + 1;
				} elseif ( $gid > $second ) {
					$hi = $mid - 1;
				} else {
					$found = $set + 2 + $mid * $record + 2;
					break;
				}
			}
			if ( null === $found ) {
				return null;
			}
		} else {
			$c1 = $this->classOf( $st + $this->u16( $st + 8 ), $b->glyphs[$i] );
			$c2 = $this->classOf( $st + $this->u16( $st + 10 ), $b->glyphs[$j] );
			$n1 = $this->u16( $st + 12 );
			$n2 = $this->u16( $st + 14 );
			if ( $c1 >= $n1 || $c2 >= $n2 ) {
				return null;
			}
			$found = $st + 16 + ( $c1 * $n2 + $c2 ) * ( $s1 + $s2 );
		}
		$this->applyValue( $b, $i, $f1, $found );
		$this->applyValue( $b, $j, $f2, $found + $s1 );
		return 0 !== $f2 ? $j + 1 : $j;
	}

	private function cursive( GlyphBuffer $b, int $st, int $i ) : ?int {
		$cov = $st + $this->u16( $st + 2 );
		$ci = $this->coverage( $cov, $b->glyphs[$i] );
		if ( null === $ci ) {
			return null;
		}
		$entry = $this->u16( $st + 6 + 4 * $ci );
		if ( 0 === $entry ) {
			return null;
		}
		$p = $this->prev( $b, $i );
		if ( $p < 0 ) {
			return null;
		}
		$pi = $this->coverage( $cov, $b->glyphs[$p] );
		if ( null === $pi ) {
			return null;
		}
		$exit = $this->u16( $st + 8 + 4 * $pi );
		if ( 0 === $exit ) {
			return null;
		}
		[$exitX, $exitY] = $this->anchor( $st + $exit );
		[$entryX, $entryY] = $this->anchor( $st + $entry );
		$j = $i;
		$i = $p;
		$rtl = 0 !== ( $this->flag & 1 );
		// the glyphs are in logical order; right-to-left text joins
		// the exit of a glyph to the entry of the next one on its left
		if ( $this->rtlRun ) {
			$d = $exitX + $b->xOffset[$i];
			$b->xAdvance[$i] -= $d;
			$b->xOffset[$i] -= $d;
			$b->xAdvance[$j] = $entryX + $b->xOffset[$j];
		} else {
			$b->xAdvance[$i] = $exitX + $b->xOffset[$i];
			$d = $entryX + $b->xOffset[$j];
			$b->xAdvance[$j] -= $d;
			$b->xOffset[$j] -= $d;
		}
		$child = $i;
		$parent = $j;
		$y = $entryY - $exitY;
		if ( ! $rtl ) {
			[$child, $parent] = [$parent, $child];
			$y = -$y;
		}
		$this->reverseCursiveChain( $b, $child, $parent );
		$b->attachType[$child] = GlyphBuffer::ATTACH_CURSIVE;
		$b->chain[$child] = $parent - $child;
		$b->yOffset[$child] = $y;
		if ( $b->chain[$parent] === -$b->chain[$child] ) {
			$b->chain[$parent] = 0; // the parent was attached to the child: separate them
			$b->yOffset[$parent] = 0;
		}
		return $j + 1;
	}

	/** Reverse an existing cursive chain from $i so that $i can get a new parent. */
	private function reverseCursiveChain( GlyphBuffer $b, int $i, int $newParent ) : void {
		$chain = $b->chain[$i];
		if ( 0 === $chain || GlyphBuffer::ATTACH_CURSIVE !== $b->attachType[$i] ) {
			return;
		}
		$b->chain[$i] = 0;
		$j = $i + $chain;
		if ( $j === $newParent ) {
			return;
		}
		$this->reverseCursiveChain( $b, $j, $newParent );
		$b->yOffset[$j] = -$b->yOffset[$i];
		$b->chain[$j] = -$chain;
		$b->attachType[$j] = GlyphBuffer::ATTACH_CURSIVE;
	}

	private function mark( GlyphBuffer $b, int $type, int $st, int $i ) : ?int {
		$markCov = $st + $this->u16( $st + 2 );
		$mi = $this->coverage( $markCov, $b->glyphs[$i] );
		if ( null === $mi ) {
			return null;
		}
		// the glyph the mark attaches to
		if ( 6 === $type ) {
			$saved = $this->flag;
			$this->flag &= ~( self::IGNORE_BASE | self::IGNORE_LIGATURES | self::IGNORE_MARKS );
			$j = $this->prev( $b, $i );
			$this->flag = $saved;
			if ( $j < 0 || GlyphBuffer::MARK !== $b->classes[$j] ) {
				return null;
			}
			$id1 = $b->ligIds[$i];
			$id2 = $b->ligIds[$j];
			$c1 = $b->ligComps[$i];
			$c2 = $b->ligComps[$j];
			$good = $id1 === $id2
				? 0 === $id1 || $c1 === $c2              // same base, or same ligature component
				: ( $id1 > 0 && 0 === $c1 ) || ( $id2 > 0 && 0 === $c2 ); // one of the marks is a ligature
			if ( ! $good ) {
				return null;
			}
		} else {
			$j = -1;
			for ( $k = $i - 1; $k >= 0; $k-- ) {
				if ( GlyphBuffer::MARK !== $b->classes[$k] && ! $this->skipsIgnorable( $b, $k, false ) ) {
					$j = $k;
					break;
				}
			}
			if ( $j < 0 ) {
				return null;
			}
		}
		$baseCov = $st + $this->u16( $st + 4 );
		$bi = $this->coverage( $baseCov, $b->glyphs[$j] );
		if ( null === $bi ) {
			return null;
		}
		$classCount = $this->u16( $st + 6 );
		$markArray = $st + $this->u16( $st + 8 );
		$baseArray = $st + $this->u16( $st + 10 );
		$class = $this->u16( $markArray + 2 + 4 * $mi );
		$markAnchor = $markArray + $this->u16( $markArray + 4 + 4 * $mi );
		if ( $class >= $classCount ) {
			return null;
		}
		if ( 5 === $type ) {
			$lig = $baseArray + $this->u16( $baseArray + 2 + 2 * $bi );
			$comps = $this->u16( $lig );
			if ( 0 === $comps ) {
				return null;
			}
			$comp = $b->ligIds[$j] > 0 && $b->ligIds[$j] === $b->ligIds[$i] && $b->ligComps[$i] > 0
				? min( $comps, $b->ligComps[$i] ) - 1
				: $comps - 1;
			$off = $this->u16( $lig + 2 + 2 * ( $comp * $classCount + $class ) );
			$anchorBase = $lig;
		} else {
			$off = $this->u16( $baseArray + 2 + 2 * ( $bi * $classCount + $class ) );
			$anchorBase = $baseArray;
		}
		if ( 0 === $off ) {
			return null;
		}
		[$bx, $by] = $this->anchor( $anchorBase + $off );
		[$mx, $my] = $this->anchor( $markAnchor );
		$b->xOffset[$i] = $bx - $mx;
		$b->yOffset[$i] = $by - $my;
		$b->attachType[$i] = GlyphBuffer::ATTACH_MARK;
		$b->chain[$i] = $j - $i;
		return $i + 1;
	}

	/** @return array{int,int} */
	private function anchor( int $at ) : array {
		return [$this->i16( $at + 2 ), $this->i16( $at + 4 )];
	}

	private static function valueSize( int $format ) : int {
		$n = 0;
		for ( $f = $format & 0xFF; $f; $f >>= 1 ) {
			$n += $f & 1;
		}
		return 2 * $n;
	}

	private function applyValue( GlyphBuffer $b, int $i, int $format, int $at ) : void {
		if ( $format & 1 ) {
			$b->xOffset[$i] += $this->i16( $at );
			$at += 2;
		}
		if ( $format & 2 ) {
			$b->yOffset[$i] += $this->i16( $at );
			$at += 2;
		}
		if ( $format & 4 ) {
			$b->xAdvance[$i] += $this->i16( $at );
		}
	}

	// ------------------------------------------------------------------
	// Shared tables
	// ------------------------------------------------------------------

	/** Coverage index of a glyph, or null. */
	private function coverage( int $at, int $glyph ) : ?int {
		return ( $this->coverages[$at] ??= self::readCoverage( $this->d, $at ) )[$glyph] ?? null;
	}

	/** @return array<int,int> glyph => coverage index */
	public static function readCoverage( string $d, int $at ) : array {
		$u16 = static fn ( int $o ) : int => ( ord( $d[$o] ) << 8 ) | ord( $d[$o + 1] );
		$out = [];
		$n = $u16( $at + 2 );
		if ( 1 === $u16( $at ) ) {
			for ( $k = 0; $k < $n; $k++ ) {
				$out[$u16( $at + 4 + 2 * $k )] = $k;
			}
		} elseif ( 2 === $u16( $at ) ) {
			for ( $k = 0; $k < $n; $k++ ) {
				$r = $at + 4 + 6 * $k;
				$start = $u16( $r );
				$index = $u16( $r + 4 );
				for ( $g = $start, $end = $u16( $r + 2 ); $g <= $end; $g++ ) {
					$out[$g] = $index + $g - $start;
				}
			}
		}
		return $out;
	}

	private function classOf( int $at, int $glyph ) : int {
		return ( $this->classDefs[$at] ??= self::readClassDef( $this->d, $at ) )[$glyph] ?? 0;
	}

	/** @return array<int,int> glyph => class */
	public static function readClassDef( string $d, int $at ) : array {
		$u16 = static fn ( int $o ) : int => ( ord( $d[$o] ) << 8 ) | ord( $d[$o + 1] );
		$out = [];
		if ( 1 === $u16( $at ) ) {
			$start = $u16( $at + 2 );
			$n = $u16( $at + 4 );
			for ( $k = 0; $k < $n; $k++ ) {
				$c = $u16( $at + 6 + 2 * $k );
				if ( 0 !== $c ) {
					$out[$start + $k] = $c;
				}
			}
		} elseif ( 2 === $u16( $at ) ) {
			$n = $u16( $at + 2 );
			for ( $k = 0; $k < $n; $k++ ) {
				$r = $at + 4 + 6 * $k;
				$c = $u16( $r + 4 );
				for ( $g = $u16( $r ), $end = $u16( $r + 2 ); $g <= $end; $g++ ) {
					$out[$g] = $c;
				}
			}
		}
		return $out;
	}

	private function u16( int $o ) : int {
		return ( ord( $this->d[$o] ) << 8 ) | ord( $this->d[$o + 1] );
	}

	private function i16( int $o ) : int {
		$v = ( ord( $this->d[$o] ) << 8 ) | ord( $this->d[$o + 1] );
		return $v >= 0x8000 ? $v - 0x10000 : $v;
	}

	private function u32( int $o ) : int {
		return unpack( 'N', $this->d, $o )[1];
	}
}
