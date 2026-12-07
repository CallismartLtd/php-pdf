<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Font\OpenType;

use Callismart\PhpPdf\Text\Bidi;
use Callismart\PhpPdf\Text\Unicode;

/**
 * Shapes a run of text with the OpenType tables of a font: cursive
 * joining (Arabic, Syriac, NKo, Mongolian), ligatures, contextual forms,
 * kerning and mark positioning.
 *
 * The features are applied in the stages used by HarfBuzz, so results
 * match mainstream renderers. Fonts without OpenType forms for Arabic
 * fall back to the Unicode presentation forms when their cmap has them.
 *
 * @internal used by TrueTypeFont
 */
final class Shaper {
	private const JOINING_SCRIPTS = ['arab' => true, 'syrc' => true, 'nko ' => true, 'mong' => true];

	/** Masks: bit 0 for global features, then one bit per positional form. */
	private const GLOBAL = 1;
	private const FORMS = ['isol' => 2, 'fina' => 4, 'fin2' => 8, 'fin3' => 16, 'medi' => 32, 'med2' => 64, 'init' => 128];

	/** HarfBuzz's reordering of Arabic and Hebrew combining classes. */
	private const MODIFIED_CCC = [
		27 => 28, 28 => 29, 29 => 30, 30 => 31, 31 => 32, 32 => 33, 33 => 27, 34 => 34, 35 => 35,
		10 => 22, 11 => 15, 12 => 16, 13 => 17, 14 => 23, 15 => 18, 16 => 19, 17 => 20, 18 => 21,
		19 => 14, 20 => 24, 21 => 12, 22 => 25, 23 => 13, 24 => 10, 25 => 11, 26 => 26,
	];

	/** Arabic modifier combining marks, moved before other marks of their class. */
	private const MODIFIER_MARKS = [
		0x0654 => true, 0x0655 => true, 0x0658 => true, 0x06DC => true, 0x06E3 => true, 0x06E7 => true,
		0x06E8 => true, 0x08CA => true, 0x08CB => true, 0x08CD => true, 0x08CE => true, 0x08CF => true,
		0x08D3 => true, 0x08F3 => true,
	];

	private ?Layout $gsub = null;
	private ?Layout $gpos = null;
	private Gdef $gdef;

	/**
	 * @param array<int,int> $cmap code point => glyph
	 * @param array<int,int> $advances glyph => advance in font units
	 * @param array<string,array{int,int}> $tables tag => offset, length
	 */
	public function __construct(
		string $data,
		array $tables,
		private readonly array $cmap,
		private readonly array $advances,
	) {
		$this->gdef = new Gdef( $data, isset( $tables['GDEF'] ) ? $tables['GDEF'][0] : null );
		if ( isset( $tables['GSUB'] ) ) {
			$this->gsub = new Layout( $data, $tables['GSUB'][0], false, $this->gdef );
		}
		if ( isset( $tables['GPOS'] ) ) {
			$this->gpos = new Layout( $data, $tables['GPOS'][0], true, $this->gdef );
		}
	}

	/**
	 * Shape text given in logical order.
	 *
	 * @return GlyphBuffer glyphs in display order (reversed for right-to-left text)
	 */
	public function shape( string $text, bool $rtl ) : GlyphBuffer {
		// characters and the index of the source character each comes from
		$cps = [];
		$clusters = [];
		$decompose = Bidi::data()['decompose'];
		$chars = mb_str_split( $text, 1, 'UTF-8' );
		foreach ( $chars as $index => $ch ) {
			$cp = mb_ord( $ch, 'UTF-8' );
			// decompose characters the font lacks, and those followed by
			// marks (they may recompose differently once marks are sorted)
			$split = isset( $decompose[$cp] ) && ( ! isset( $this->cmap[$cp] ) || ( isset( $chars[$index + 1] ) && 'NSM' === Bidi::classOf( mb_ord( $chars[$index + 1], 'UTF-8' ) ) ) );
			foreach ( $split ? $this->decompose( $cp, $decompose ) : [$cp] as $part ) {
				$cps[] = $part;
				$clusters[] = $index;
			}
		}
		// Arabic marks have the inherited script: a right-to-left run
		// without letters is most likely Arabic
		$script = $rtl ? 'arab' : 'latn';
		foreach ( $cps as $cp ) {
			$s = Unicode::script( $cp );
			if ( 'zyyy' !== $s && 'zinh' !== $s ) {
				$script = $s;
				break;
			}
		}
		$scripts = 'nko ' === $script ? ['nko '] : [$script];

		$order = $this->reorderMarks( $cps, 'arab' === $script );
		$cps = array_map( static fn ( int $i ) : int => $cps[$i], $order );
		$clusters = array_map( static fn ( int $i ) : int => $clusters[$i], $order );
		$this->compose( $cps, $clusters );

		$b = new GlyphBuffer();
		$hidden = [];
		foreach ( $cps as $k => $cp ) {
			$i = $clusters[$k];
			if ( $rtl ) {
				$m = Bidi::mirror( $cp );
				if ( $m !== $cp && isset( $this->cmap[$m] ) ) {
					$cp = $m;
				}
			}
			$glyph = $this->cmap[$cp] ?? 0;
			$fallback = 'NSM' === Bidi::classOf( $cp ) ? GlyphBuffer::MARK : GlyphBuffer::BASE;
			$ignorable = 0;
			if ( Unicode::isDefaultIgnorable( $cp ) ) {
				$hidden[$i] = $glyph;
				$ignorable = match ( $cp ) {
					0x200C => GlyphBuffer::ZWNJ,
					0x200D => GlyphBuffer::ZWJ,
					default => GlyphBuffer::OTHER_IGNORABLE,
				};
			}
			$b->add( $glyph, $i, self::GLOBAL, $this->gdef->glyphClass( $glyph, $fallback ), $ignorable );
		}

		$joining = isset( self::JOINING_SCRIPTS[$script] );
		$forms = $joining ? $this->joiningForms( $cps ) : [];
		foreach ( $forms as $k => $form ) {
			$b->masks[$k] |= self::FORMS[$form];
		}

		if ( null !== $this->gsub ) {
			$hasForms = false;
			foreach ( ['isol', 'fina', 'medi', 'init'] as $f ) {
				$hasForms = $hasForms || $this->gsub->hasFeature( $scripts, $f );
			}
			if ( $joining && ! $hasForms && 'arab' === $script ) {
				$this->presentationForms( $b, $cps, $forms );
			}
			foreach ( $this->stages( $joining ) as $stage ) {
				$features = [];
				foreach ( $stage as $tag ) {
					$features[$tag] = self::FORMS[$tag] ?? self::GLOBAL;
				}
				// features that handle joiners themselves (Arabic shaping)
				$manual = $joining ? $this->gsub->lookupsFor( $scripts, array_intersect_key( $features, ['ccmp' => 1, 'locl' => 1, 'rlig' => 1, 'rclt' => 1, 'calt' => 1] ) ) : [];
				foreach ( $this->gsub->lookupsFor( $scripts, $features ) as $lookup => $mask ) {
					$this->gsub->apply( $b, $lookup, $mask, ! isset( $manual[$lookup] ) );
				}
			}
		} elseif ( $joining && 'arab' === $script ) {
			$this->presentationForms( $b, $cps, $forms );
		}

		$b->initPositions( $this->advances );
		if ( null !== $this->gpos ) {
			$this->gpos->rtlRun = $rtl;
			$features = ['abvm' => self::GLOBAL, 'blwm' => self::GLOBAL, 'mark' => self::GLOBAL, 'mkmk' => self::GLOBAL, 'curs' => self::GLOBAL, 'dist' => self::GLOBAL, 'kern' => self::GLOBAL];
			// mark positioning handles joiners itself
			$manual = $this->gpos->lookupsFor( $scripts, ['mark' => self::GLOBAL, 'mkmk' => self::GLOBAL] );
			foreach ( $this->gpos->lookupsFor( $scripts, $features ) as $lookup => $mask ) {
				$this->gpos->apply( $b, $lookup, $mask, ! isset( $manual[$lookup] ) );
			}
		}
		$b->finishPositions( $rtl );

		// drop joiners and other invisible controls
		for ( $k = $b->count() - 1; $k >= 0; $k-- ) {
			if ( ( $hidden[$b->clusters[$k]] ?? -1 ) === $b->glyphs[$k] ) {
				self::remove( $b, $k );
			}
		}
		if ( $rtl ) {
			self::reverse( $b );
		}
		return $b;
	}

	/**
	 * Canonical decomposition of a character the font lacks, when the
	 * font has every part.
	 *
	 * @param array<int,list<int>> $table
	 * @return list<int>
	 */
	private function decompose( int $cp, array $table ) : array {
		$out = [];
		foreach ( $table[$cp] as $part ) {
			if ( ! isset( $this->cmap[$part] ) && isset( $table[$part] ) ) {
				array_push( $out, ...$this->decompose( $part, $table ) );
			} else {
				$out[] = $part;
			}
		}
		foreach ( $out as $part ) {
			if ( ! isset( $this->cmap[$part] ) ) {
				return [$cp];
			}
		}
		return $out;
	}

	/**
	 * Feature stages of GSUB, in order. Lookups of the features of one
	 * stage are applied together in lookup order.
	 *
	 * @return list<list<string>>
	 */
	private function stages( bool $joining ) : array {
		if ( ! $joining ) {
			return [['ccmp', 'locl', 'rlig', 'rclt', 'calt', 'liga', 'clig']];
		}
		return [
			['ccmp', 'locl'],
			['isol'], ['fina'], ['fin2'], ['fin3'], ['medi'], ['med2'], ['init'],
			['rlig'],
			['rclt', 'calt'],
			['mset', 'liga', 'clig'],
		];
	}

	/**
	 * Canonical composition of base + mark pairs into the precomposed
	 * character when the font has it (alef + hamza = أ ...).
	 *
	 * @param list<int> $cps
	 * @param list<int> $clusters
	 */
	private function compose( array &$cps, array &$clusters ) : void {
		$table = Bidi::data()['compose'];
		$class = static function ( int $cp ) : int {
			$c = Unicode::combiningClass( $cp );
			return self::MODIFIED_CCC[$c] ?? $c;
		};
		$starter = -1;
		$n = count( $cps );
		$outCps = [];
		$outClusters = [];
		for ( $k = 0; $k < $n; $k++ ) {
			$cp = $cps[$k];
			$last = count( $outCps ) - 1;
			// a mark composes with the starter unless a mark between them has a class as high
			if ( $starter >= 0 && 'NSM' === Bidi::classOf( $cp ) && ( $starter === $last || $class( $outCps[$last] ) < $class( $cp ) ) ) {
				$composite = $table[$outCps[$starter]][$cp] ?? null;
				if ( null !== $composite && isset( $this->cmap[$composite] ) ) {
					$outCps[$starter] = $composite;
					continue;
				}
			}
			$outCps[] = $cp;
			$outClusters[] = $clusters[$k];
			if ( 0 === $class( $cp ) ) {
				$starter = count( $outCps ) - 1;
			}
		}
		$cps = $outCps;
		$clusters = $outClusters;
	}

	/**
	 * Positional form of each joining character (rule R1 to R7 of the
	 * Arabic shaping model), keyed by buffer index.
	 *
	 * @param list<int> $cps characters in buffer order
	 * @return array<int,string>
	 */
	private function joiningForms( array $cps ) : array {
		$types = [];
		foreach ( $cps as $k => $cp ) {
			$types[$k] = Unicode::joiningType( $cp );
		}
		$n = count( $types );
		$forms = [];
		$prev = -1; // previous non-transparent character
		for ( $k = 0; $k < $n; $k++ ) {
			$t = $types[$k];
			if ( 'T' === $t ) {
				continue;
			}
			$next = -1;
			for ( $j = $k + 1; $j < $n; $j++ ) {
				if ( 'T' !== $types[$j] ) {
					$next = $j;
					break;
				}
			}
			$joinsPrev = ( 'D' === $t || 'R' === $t || 'C' === $t ) && $prev >= 0 && in_array( $types[$prev], ['D', 'L', 'C'], true );
			$joinsNext = ( 'D' === $t || 'L' === $t || 'C' === $t ) && $next >= 0 && in_array( $types[$next], ['D', 'R', 'C'], true );
			if ( 'D' === $t || 'R' === $t || 'L' === $t ) {
				$forms[$k] = $joinsPrev ? ( $joinsNext ? 'medi' : 'fina' ) : ( $joinsNext ? 'init' : 'isol' );
			}
			$prev = $k;
		}
		return $forms;
	}

	/**
	 * Arabic shaping without OpenType forms: map letters to the Unicode
	 * presentation forms and lam + alef to their ligatures.
	 *
	 * @param list<int> $cps
	 * @param array<int,string> $forms
	 */
	private function presentationForms( GlyphBuffer $b, array $cps, array $forms ) : void {
		$data = Bidi::data();
		$slot = ['isol' => 0, 'fina' => 1, 'init' => 2, 'medi' => 3];
		$cpAt = $cps;
		for ( $k = $b->count() - 1; $k >= 0; $k-- ) {
			$form = $forms[$k] ?? null;
			if ( null === $form ) {
				continue;
			}
			// lam (initial or medial) followed by alef (final)
			if ( 0x0644 === $cpAt[$k] && ( 'init' === $form || 'medi' === $form ) ) {
				$j = $k + 1;
				while ( $j < $b->count() && GlyphBuffer::MARK === $b->classes[$j] ) {
					$j++;
				}
				$lig = $data['lamAlef'][$cpAt[$j] ?? 0][ 'init' === $form ? 0 : 1 ] ?? 0;
				if ( $lig && isset( $this->cmap[$lig] ) && $j < $b->count() && $j === $k + 1 ) {
					$b->glyphs[$k] = $this->cmap[$lig];
					$b->mergeClusters( $k, $j );
					$b->delete( $j );
					continue;
				}
			}
			$pf = $data['forms'][$cpAt[$k]][$slot[$form]] ?? 0;
			if ( 0 === $pf && 'medi' === $form ) {
				$pf = $data['forms'][$cpAt[$k]][1] ?? 0; // no medial form: use the final one
			}
			if ( 0 !== $pf && isset( $this->cmap[$pf] ) ) {
				$b->glyphs[$k] = $this->cmap[$pf];
			}
		}
	}

	/**
	 * Canonical ordering of combining marks (with HarfBuzz's modified
	 * classes), then Arabic modifier marks first.
	 *
	 * @param list<int> $cps
	 * @return list<int> character indexes in buffer order
	 */
	private function reorderMarks( array $cps, bool $arabic ) : array {
		$n = count( $cps );
		$order = range( 0, max( 0, $n - 1 ) );
		if ( 0 === $n ) {
			return [];
		}
		$ccc = [];
		foreach ( $cps as $i => $cp ) {
			$c = Unicode::combiningClass( $cp );
			$ccc[$i] = self::MODIFIED_CCC[$c] ?? $c;
		}
		for ( $i = 0; $i < $n; $i++ ) {
			if ( 0 === $ccc[$order[$i]] ) {
				continue;
			}
			$j = $i;
			while ( $j + 1 < $n && 0 !== $ccc[$order[$j + 1]] ) {
				$j++;
			}
			if ( $j > $i ) {
				$run = array_slice( $order, $i, $j - $i + 1 );
				// stable sort by class
				$keyed = [];
				foreach ( $run as $pos => $idx ) {
					$keyed[] = [$ccc[$idx], $pos, $idx];
				}
				sort( $keyed );
				$run = array_column( $keyed, 2 );
				if ( $arabic ) {
					$run = self::modifierMarksFirst( $run, $cps, $ccc );
				}
				array_splice( $order, $i, $j - $i + 1, $run );
			}
			$i = $j;
		}
		return $order;
	}

	/**
	 * @param list<int> $run
	 * @param list<int> $cps
	 * @param array<int,int> $ccc
	 * @return list<int>
	 */
	private static function modifierMarksFirst( array $run, array $cps, array $ccc ) : array {
		$start = 0;
		foreach ( [220, 230] as $class ) {
			$i = $start;
			$n = count( $run );
			while ( $i < $n && $ccc[$run[$i]] < $class ) {
				$i++;
			}
			if ( $i === $n || $ccc[$run[$i]] > $class ) {
				continue;
			}
			$j = $i;
			while ( $j < $n && $ccc[$run[$j]] === $class && isset( self::MODIFIER_MARKS[$cps[$run[$j]]] ) ) {
				$j++;
			}
			if ( $i === $j ) {
				continue;
			}
			$moved = array_splice( $run, $i, $j - $i );
			array_splice( $run, $start, 0, $moved );
			$start += $j - $i;
		}
		return $run;
	}

	private static function remove( GlyphBuffer $b, int $k ) : void {
		$b->delete( $k );
		array_splice( $b->xAdvance, $k, 1 );
		array_splice( $b->xOffset, $k, 1 );
		array_splice( $b->yOffset, $k, 1 );
		array_splice( $b->chain, $k, 1 );
		array_splice( $b->attachType, $k, 1 );
	}

	private static function reverse( GlyphBuffer $b ) : void {
		foreach ( ['glyphs', 'clusters', 'masks', 'classes', 'ligIds', 'ligComps', 'xAdvance', 'xOffset', 'yOffset'] as $p ) {
			$b->$p = array_reverse( $b->$p );
		}
	}
}
