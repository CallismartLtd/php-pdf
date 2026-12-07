<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Html\Layout;

/**
 * Maps the continuous layout flow onto pages whose heights may differ,
 * for example a first page with a taller header area or mirrored
 * left/right pages.
 *
 * Page n (0-based) covers flow y in [start(n), start(n) + height(n)).
 *
 * @internal used by LayoutEngine and HtmlRenderer
 */
final class PageFlow {
	private const EPS = 0.01;

	/** @var list<float> cumulative page starts, starts[n] = start of page n */
	private array $starts = [0.0];

	/** @var array<int,float> */
	private array $heights = [];

	/** @param \Closure(int $index): float $heightOf content height of page $index */
	public function __construct( private readonly \Closure $heightOf ) {}

	/** Pages that all have the same content height. */
	public static function uniform( float $height ) : self {
		return new self( static fn () : float => $height );
	}

	public function height( int $index ) : float {
		return $this->heights[$index] ??= max( 1.0, ( $this->heightOf )( $index ) );
	}

	public function start( int $index ) : float {
		while ( count( $this->starts ) <= $index ) {
			$k = count( $this->starts ) - 1;
			$this->starts[] = $this->starts[$k] + $this->height( $k );
		}
		return $this->starts[$index];
	}

	public function end( int $index ) : float {
		return $this->start( $index + 1 );
	}

	/** Index of the page containing flow position $y. */
	public function index( float $y ) : int {
		if ( $y <= 0 ) {
			return 0;
		}
		while ( end( $this->starts ) <= $y ) {
			$this->start( count( $this->starts ) );
		}
		$lo = 0;
		$hi = count( $this->starts ) - 1;
		while ( $lo < $hi ) {
			$mid = intdiv( $lo + $hi + 1, 2 );
			if ( $this->starts[$mid] <= $y ) {
				$lo = $mid;
			} else {
				$hi = $mid - 1;
			}
		}
		return $lo;
	}

	/** Number of pages needed to show flow content up to $y. */
	public function count( float $y ) : int {
		return $this->index( max( 0.0, $y - self::EPS ) ) + 1;
	}
}
