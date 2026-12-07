<?php
defined( 'ABSPATH' ) || exit;

/**
 * Matches receipt text against the store's products.
 *
 * The receipt layout is never assumed. Every line (and every run of 2-3
 * lines, since long titles wrap) is compared to every product title, and
 * the best non-overlapping matches win. Lines that match nothing (other
 * sellers' items, totals, addresses) simply drop out.
 */
class KDPPT_Matcher {

	const STOPWORDS = array( 'a', 'an', 'the', 'and', 'or', 'for', 'of', 'to', 'in', 'with', 'on', 'by', 'at', 'from', 'your', 'my' );

	/** @var array product_id => array( 'title' => string, 'sku' => string, 'tokens' => string[], 'flat' => string ) */
	protected $catalog = array();

	/** @var array token => product_id[] */
	protected $index = array();

	public function __construct( array $products ) {
		foreach ( $products as $id => $p ) {
			$tokens = self::tokens( $p['title'] );
			if ( ! $tokens ) {
				continue;
			}
			$this->catalog[ $id ] = array(
				'title'  => $p['title'],
				'sku'    => isset( $p['sku'] ) ? strtolower( trim( (string) $p['sku'] ) ) : '',
				'tokens' => $tokens,
				'flat'   => implode( '', $tokens ),
			);
			foreach ( $tokens as $t ) {
				$this->index[ $t ][] = $id;
			}
		}
	}

	/**
	 * Load published, downloadable simple products and downloadable variations' parents.
	 */
	public static function from_store() {
		$ids = get_posts( array(
			'post_type'      => 'product',
			'post_status'    => array( 'publish', 'private' ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) );
		$products = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product || ! $product->is_downloadable() ) {
				continue;
			}
			$products[ $id ] = array(
				'title' => $product->get_name(),
				'sku'   => $product->get_sku(),
			);
		}
		return new self( apply_filters( 'kdppt_match_catalog', $products ) );
	}

	public static function normalize( $text ) {
		$text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		$text = str_replace( array( '&', '+' ), ' and ', $text );
		$text = preg_replace( "/['\x{2018}\x{2019}`]/u", '', $text );          // don't -> dont
		$text = preg_replace( '/\$\s?\d[\d,]*(?:\.\d{1,2})?/', ' ', $text );   // prices
		$text = preg_replace( '/\b\d+\.\d{2}\b/', ' ', $text );                // bare amounts like 4.50
		$text = preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text );
		return trim( preg_replace( '/\s+/', ' ', $text ) );
	}

	public static function tokens( $text ) {
		$norm = self::normalize( $text );
		if ( '' === $norm ) {
			return array();
		}
		$out = array();
		foreach ( explode( ' ', $norm ) as $t ) {
			if ( '' !== $t && ! in_array( $t, self::STOPWORDS, true ) ) {
				$out[ $t ] = true;
			}
		}
		return array_map( 'strval', array_keys( $out ) ); // array_keys turns "2" into int 2.
	}

	/**
	 * Score one product against one chunk of receipt text. 0-100.
	 */
	public function score( $product_id, array $w_tokens, $truncated = false, array $noise = array() ) {
		$p        = $this->catalog[ $product_id ];
		$p_tokens = $p['tokens'];
		$flat     = $p['flat'];
		if ( $noise ) {
			$p_tokens = array_values( array_diff( $p_tokens, $noise ) );
			$flat     = implode( '', $p_tokens );
			if ( ! $p_tokens ) {
				return 0;
			}
		}
		$inter = count( array_intersect( $p_tokens, $w_tokens ) );
		if ( ! $inter ) {
			return 0;
		}
		$p_count = count( $p_tokens );
		$w_count = count( $w_tokens );
		$dice    = ( 2 * $inter ) / ( $p_count + $w_count );

		// A receipt may cut long titles off with "...". Then only the visible part has to match.
		if ( $truncated && $w_count >= 4 ) {
			$dice = max( $dice, 0.9 * ( $inter / $w_count ) );
		}

		// Character-level check catches spacing/spelling variants (PreK vs Pre-K, 2nd vs 2 nd).
		if ( $dice >= 0.35 ) {
			similar_text( $flat, implode( '', $w_tokens ), $pct );
			$dice = max( $dice, 0.95 * ( $pct / 100 ) );
		}

		// Different numbers usually mean a different product (Set 1 vs Set 2, Unit 3 vs Unit 4).
		$p_nums = array_filter( $p_tokens, 'ctype_digit' );
		$w_nums = array_filter( $w_tokens, 'ctype_digit' );
		if ( $p_nums && $w_nums && ! array_intersect( $p_nums, $w_nums ) ) {
			$dice *= 0.8;
		}

		return (int) round( min( 1, $dice ) * 100 );
	}

	/**
	 * @param string $text      Text pulled from the receipt.
	 * @param int    $min_score Lowest score worth returning.
	 * @return array[] Each: product_id, score, source, alternatives (product_id => score).
	 */
	public function match( $text, $min_score = 55, array $ignore_words = array() ) {
		$lines = array();
		foreach ( preg_split( '/\R/u', (string) $text ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line ) {
				$lines[] = $line;
			}
		}

		// Noise words: anything the store says to ignore (like the shop name), plus words
		// that repeat on several receipt lines but rarely show up in product titles
		// (a seller-name column, "Digital", "Qty"). They're dropped from both sides.
		$noise = array();
		foreach ( $ignore_words as $w ) {
			foreach ( self::tokens( $w ) as $t ) {
				$noise[ $t ] = true;
			}
		}
		$line_counts = array();
		foreach ( $lines as $line ) {
			foreach ( self::tokens( $line ) as $t ) {
				$line_counts[ $t ] = isset( $line_counts[ $t ] ) ? $line_counts[ $t ] + 1 : 1;
			}
		}
		$catalog_size = max( 1, count( $this->catalog ) );
		foreach ( $line_counts as $t => $count ) {
			$df = isset( $this->index[ $t ] ) ? count( $this->index[ $t ] ) : 0;
			if ( $count >= 3 && $df / $catalog_size < 0.05 && ! ctype_digit( (string) $t ) ) {
				$noise[ $t ] = true;
			}
		}
		$noise = array_map( 'strval', array_keys( $noise ) );

		$candidates = array();

		// 1. Exact SKU hits (SKU holds the original marketplace product ID).
		$sku_map = array();
		foreach ( $this->catalog as $id => $p ) {
			if ( '' !== $p['sku'] ) {
				$sku_map[ $p['sku'] ] = $id;
			}
		}
		if ( $sku_map ) {
			foreach ( $lines as $i => $line ) {
				if ( preg_match_all( '/[A-Za-z0-9\-]{4,}/', $line, $m ) ) {
					foreach ( $m[0] as $code ) {
						$code = strtolower( $code );
						if ( isset( $sku_map[ $code ] ) ) {
							$candidates[] = array( $sku_map[ $code ], 100, $i, $i, $line, array() );
						}
					}
				}
			}
		}

		// 2. Title similarity over 1-3 line windows.
		$n = count( $lines );
		for ( $i = 0; $i < $n; $i++ ) {
			for ( $k = 1; $k <= 3 && $i + $k <= $n; $k++ ) {
				$chunk    = implode( ' ', array_slice( $lines, $i, $k ) );
				$w_tokens = array_values( array_diff( self::tokens( $chunk ), $noise ) );
				if ( count( $w_tokens ) < 2 ) {
					continue;
				}
				$truncated = (bool) preg_match( '/(\.\.\.|\x{2026})\s*$/u', $chunk );

				// Only score products that share enough words with this chunk.
				$shared = array();
				foreach ( $w_tokens as $t ) {
					if ( isset( $this->index[ $t ] ) ) {
						foreach ( $this->index[ $t ] as $pid ) {
							$shared[ $pid ] = isset( $shared[ $pid ] ) ? $shared[ $pid ] + 1 : 1;
						}
					}
				}
				$scored = array();
				foreach ( $shared as $pid => $count ) {
					if ( $count / count( $this->catalog[ $pid ]['tokens'] ) < 0.3 && $count / count( $w_tokens ) < 0.5 ) {
						continue;
					}
					$s = $this->score( $pid, $w_tokens, $truncated, $noise );
					if ( $s >= $min_score ) {
						$scored[ $pid ] = $s;
					}
				}
				arsort( $scored );
				foreach ( $scored as $pid => $s ) {
					$alts = $scored;
					unset( $alts[ $pid ] );
					$candidates[] = array( $pid, $s, $i, $i + $k - 1, $chunk, array_slice( $alts, 0, 3, true ) );
				}
			}
		}

		// 3. Best matches first; each product and each receipt line used once.
		usort( $candidates, function ( $a, $b ) {
			if ( $a[1] !== $b[1] ) {
				return $b[1] - $a[1];
			}
			return ( $a[3] - $a[2] ) - ( $b[3] - $b[2] ); // Prefer tighter text spans on ties.
		} );

		$used_products = array();
		$used_lines    = array();
		$results       = array();
		foreach ( $candidates as $c ) {
			list( $pid, $score, $from, $to, $source, $alts ) = $c;
			if ( isset( $used_products[ $pid ] ) ) {
				continue;
			}
			$overlap = false;
			for ( $l = $from; $l <= $to; $l++ ) {
				if ( isset( $used_lines[ $l ] ) ) {
					$overlap = true;
					break;
				}
			}
			if ( $overlap ) {
				continue;
			}
			$used_products[ $pid ] = true;
			for ( $l = $from; $l <= $to; $l++ ) {
				$used_lines[ $l ] = true;
			}
			$results[] = array(
				'product_id'   => $pid,
				'score'        => $score,
				'source'       => $source,
				'line'         => $from,
				'alternatives' => array_diff_key( $alts, $used_products ),
			);
		}

		usort( $results, function ( $a, $b ) {
			return $a['line'] - $b['line'];
		} );
		return $results;
	}

	public function title( $product_id ) {
		return isset( $this->catalog[ $product_id ] ) ? $this->catalog[ $product_id ]['title'] : '';
	}

	/**
	 * Pull an order number out of receipt text.
	 */
	public static function find_order_number( $text, $regex ) {
		if ( $regex && @preg_match( $regex, (string) $text, $m ) && ! empty( $m[1] ) ) {
			return $m[1];
		}
		return '';
	}
}
