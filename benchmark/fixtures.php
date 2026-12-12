<?php

/**
 * Shared, deterministic input for every library: the same text, rows and
 * images, made once and cached under var/.
 */

declare( strict_types=1 );

final class Fixtures {
	public const DIR = __DIR__ . '/var';

	private const WORDS = [
		'lorem', 'ipsum', 'dolor', 'sit', 'amet', 'consectetur', 'adipiscing', 'elit', 'sed', 'do',
		'eiusmod', 'tempor', 'incididunt', 'ut', 'labore', 'et', 'dolore', 'magna', 'aliqua', 'enim',
		'ad', 'minim', 'veniam', 'quis', 'nostrud', 'exercitation', 'ullamco', 'laboris', 'nisi',
		'aliquip', 'ex', 'ea', 'commodo', 'consequat', 'duis', 'aute', 'irure', 'in', 'reprehenderit',
		'voluptate', 'velit', 'esse', 'cillum', 'fugiat', 'nulla', 'pariatur', 'excepteur', 'sint',
		'occaecat', 'cupidatat', 'non', 'proident', 'sunt', 'culpa', 'qui', 'officia', 'deserunt',
		'mollit', 'anim', 'id', 'est', 'laborum',
	];

	/** Words from other scripts, for the Unicode scenario. */
	private const UNICODE_WORDS = [
		'Grüße', 'façade', 'naïve', 'smörgåsbord', 'Ærøskøbing', 'żółć', 'čeština', 'Ελληνικά',
		'καλημέρα', 'αλφάβητο', 'Русский', 'здравствуйте', 'алфавит', 'Українська', 'Ђурђевдан',
		'Tiếng', 'Việt', 'Türkçe', 'ağaç', 'Română', 'Ūdens', '€', '£', '±', '→', '½',
	];

	/** @return list<string> paragraphs of 40–90 words */
	public static function paragraphs( int $count, bool $unicode = false ) : array {
		mt_srand( 42 );
		$out = [];
		for ( $p = 0; $p < $count; $p++ ) {
			$words = [];
			$n = mt_rand( 40, 90 );
			for ( $i = 0; $i < $n; $i++ ) {
				$words[] = $unicode && 0 === mt_rand( 0, 3 )
					? self::UNICODE_WORDS[mt_rand( 0, count( self::UNICODE_WORDS ) - 1 )]
					: self::WORDS[mt_rand( 0, count( self::WORDS ) - 1 )];
			}
			$out[] = ucfirst( implode( ' ', $words ) ) . '.';
		}
		return $out;
	}

	/** @return list<array{sku:string,description:string,qty:int,price:float}> */
	public static function invoiceRows( int $count ) : array {
		mt_srand( 7 );
		$rows = [];
		for ( $i = 1; $i <= $count; $i++ ) {
			$rows[] = [
				'sku' => sprintf( 'SKU-%05d', $i ),
				'description' => ucfirst( self::WORDS[mt_rand( 0, 61 )] . ' ' . self::WORDS[mt_rand( 0, 61 )] . ' ' . self::WORDS[mt_rand( 0, 61 )] ),
				'qty' => mt_rand( 1, 20 ),
				'price' => mt_rand( 100, 99999 ) / 100,
			];
		}
		return $rows;
	}

	/** The invoice as HTML, the same markup for every HTML engine. */
	public static function invoiceHtml( int $rows ) : string {
		$body = '';
		$total = 0.0;
		foreach ( self::invoiceRows( $rows ) as $i => $r ) {
			$line = $r['qty'] * $r['price'];
			$total += $line;
			$class = 0 === $i % 2 ? 'even' : 'odd';
			$body .= sprintf(
				'<tr class="%s"><td>%s</td><td>%s</td><td class="num">%d</td><td class="num">%s</td><td class="num">%s</td></tr>',
				$class, $r['sku'], htmlspecialchars( $r['description'] ), $r['qty'], number_format( $r['price'], 2 ), number_format( $line, 2 )
			);
		}
		$total = number_format( $total, 2 );
		return <<<HTML
<!DOCTYPE html>
<html><head><meta charset="utf-8"><style>
body { font-family: Helvetica, Arial, sans-serif; font-size: 10pt; color: #222; }
h1 { font-size: 20pt; color: #1a4f8b; margin: 0 0 4pt 0; }
.meta { color: #666; margin-bottom: 12pt; }
table { width: 100%; border-collapse: collapse; }
th { background: #1a4f8b; color: #fff; text-align: left; padding: 4pt 6pt; }
td { padding: 3pt 6pt; border-bottom: 0.5pt solid #ccc; }
tr.odd td { background: #f3f6fa; }
.num { text-align: right; }
.total { font-weight: bold; font-size: 12pt; text-align: right; margin-top: 10pt; }
</style></head><body>
<h1>Invoice INV-2026-0042</h1>
<p class="meta">ACME Ltd · 1 Example Street, London · Issued 7 December 2026</p>
<table>
<thead><tr><th>SKU</th><th>Description</th><th class="num">Qty</th><th class="num">Price</th><th class="num">Amount</th></tr></thead>
<tbody>{$body}</tbody>
</table>
<p class="total">Total due: {$total} GBP</p>
</body></html>
HTML;
	}

	/** An article in DejaVu Sans with text in several scripts. */
	public static function unicodeHtml( int $paragraphs ) : string {
		$html = '';
		foreach ( self::paragraphs( $paragraphs, true ) as $i => $p ) {
			if ( 0 === $i % 10 ) {
				$html .= '<h2>Section ' . ( $i / 10 + 1 ) . ' — Ελληνικά, Русский, Tiếng Việt</h2>';
			}
			$html .= '<p>' . htmlspecialchars( $p ) . '</p>';
		}
		return <<<HTML
<!DOCTYPE html>
<html><head><meta charset="utf-8"><style>
body { font-family: "DejaVu Sans"; font-size: 10pt; line-height: 1.4; }
h2 { font-size: 14pt; color: #333; }
p { text-align: justify; margin: 0 0 6pt 0; }
</style></head><body>{$html}</body></html>
HTML;
	}

	public static function font() : string {
		$path = getenv( 'BENCH_FONT' ) ?: '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
		if ( ! is_file( $path ) ) {
			throw new RuntimeException( "DejaVu Sans not found at {$path}; set BENCH_FONT to its path" );
		}
		return $path;
	}

	/**
	 * Distinct photos-like JPEGs and flat-colour PNGs, 800 × 600.
	 *
	 * @return array{jpeg:list<string>,png:list<string>}
	 */
	public static function images( int $count ) : array {
		$dir = self::DIR . '/images';
		@mkdir( $dir, 0777, true );
		$out = ['jpeg' => [], 'png' => []];
		for ( $i = 0; $i < $count; $i++ ) {
			$jpeg = "{$dir}/photo-{$i}.jpg";
			$png = "{$dir}/chart-{$i}.png";
			if ( ! is_file( $jpeg ) || ! is_file( $png ) ) {
				self::makeImages( $i, $jpeg, $png );
			}
			$out['jpeg'][] = $jpeg;
			$out['png'][] = $png;
		}
		return $out;
	}

	private static function makeImages( int $seed, string $jpeg, string $png ) : void {
		if ( ! extension_loaded( 'gd' ) ) {
			throw new RuntimeException( 'The gd extension is needed to make the image fixtures' );
		}
		mt_srand( 1000 + $seed );
		// a noisy gradient compresses like a photo
		$im = imagecreatetruecolor( 800, 600 );
		for ( $y = 0; $y < 600; $y += 2 ) {
			for ( $x = 0; $x < 800; $x += 2 ) {
				$c = imagecolorallocate( $im, ( $x * 255 / 800 + mt_rand( 0, 40 ) ) % 256, ( $y * 255 / 600 + mt_rand( 0, 40 ) ) % 256, ( $seed * 37 + mt_rand( 0, 40 ) ) % 256 );
				imagefilledrectangle( $im, $x, $y, $x + 1, $y + 1, $c );
			}
		}
		imagejpeg( $im, $jpeg, 85 );
		imagedestroy( $im );

		// a bar chart: large flat areas, as PNGs usually are (RGB, no alpha, so FPDF can read it)
		$im = imagecreatetruecolor( 800, 600 );
		imagefill( $im, 0, 0, imagecolorallocate( $im, 255, 255, 255 ) );
		for ( $b = 0; $b < 12; $b++ ) {
			$h = mt_rand( 50, 550 );
			$c = imagecolorallocate( $im, mt_rand( 0, 200 ), mt_rand( 0, 200 ), mt_rand( 0, 200 ) );
			imagefilledrectangle( $im, 20 + $b * 64, 580 - $h, 70 + $b * 64, 580, $c );
		}
		imagepng( $im, $png, 6 );
		imagedestroy( $im );
	}
}
