<?php
/**
 * Price filters, price sorting and price ranges over advertised prices.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce filters, sorts and sums up prices in its product lookup table, which
 * holds the real ones: narrowing a price filter, or sorting next to a product of
 * known price, would tell a price the storefront hides.
 *
 * Its product queries (shop, search, shortcodes, the Product Collection block, the
 * Store API and the AI shopping catalog) name the table's min_price and max_price columns
 * in posts_clauses. There, for shoppers, each column is replaced by the advertised
 * price of the products that have a MAP. WooCommerce's own conditions stay, so its
 * tax adjustment applies to them too.
 *
 * lazy: the old Products (Beta) block filters on the _price meta instead and is not
 * covered; Product Collection replaced it. If a store uses it, rewrite that clause too.
 */
final class MapPriceQuery {

	/** The table alias WooCommerce uses in every product query, column backticked or not. */
	private const COLUMN = '/(?<![\w.])wc_product_meta_lookup\.`?(min|max)_price\b`?/';

	/** Loading products to build the SQL: that query is not a shopper's, and must not start over. */
	private static bool $loading = false;

	/** @var callable():bool */
	private $is_staff;

	/** @param callable|null $is_staff Staff-context probe; injectable for tests. */
	public function __construct( ?callable $is_staff = null ) {
		$this->is_staff = $is_staff ?? array( MapPrice::class, 'is_staff_request' );
	}

	public function register(): void {
		add_filter( 'posts_clauses', array( $this, 'filter_clauses' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_price_filter_sql', array( $this, 'filter_widget_sql' ) );
		add_filter( 'woocommerce_pre_product_filter_data', array( $this, 'filter_block_range' ), 10, 3 );
		add_filter( 'woocommerce_shortcode_products_query', array( $this, 'filter_shortcode_query' ) );
	}

	/**
	 * `woocommerce_shortcode_products_query`: WooCommerce caches a shortcode's products
	 * under its query, so one rendered for staff, on real prices, needs a key of its own.
	 *
	 * @param mixed $args
	 * @return mixed
	 */
	public function filter_shortcode_query( $args ) {
		if ( is_array( $args ) && ( $this->is_staff )() ) {
			$args['ffl_core_staff'] = 1;
		}
		return $args;
	}

	/**
	 * `posts_clauses`, after WooCommerce has added its own.
	 *
	 * @param mixed $clauses
	 * @param mixed $query WP_Query.
	 * @return mixed
	 */
	public function filter_clauses( $clauses, $query = null ) {
		if ( self::$loading || ! is_array( $clauses ) || 1 !== preg_match( self::COLUMN, ( $clauses['where'] ?? '' ) . ' ' . ( $clauses['orderby'] ?? '' ) ) || ( $this->is_staff )() ) {
			return $clauses;
		}
		// No quotes in the replacement: a search for the column's name is a string in this SQL.
		foreach ( array( 'where', 'orderby' ) as $clause ) {
			$clauses[ $clause ] = preg_replace_callback(
				self::COLUMN,
				static fn( array $m ): string => self::column_sql( 'wc_product_meta_lookup', $m[1] ),
				(string) ( $clauses[ $clause ] ?? '' )
			);
		}
		$any_stock        = $query instanceof \WP_Query && $query->get( 'stock_status' );
		$clauses['join'] .= ' LEFT JOIN ( ' . self::table_sql( ! $any_stock ) . " ) ffl_map ON ffl_map.product_id = {$GLOBALS['wpdb']->posts}.ID ";
		return $clauses;
	}

	/**
	 * `woocommerce_price_filter_sql`: the classic price filter widget's slider range.
	 *
	 * @param mixed $sql
	 * @return mixed
	 */
	public function filter_widget_sql( $sql ) {
		if ( ! is_string( $sql ) || ( $this->is_staff )() || 1 !== preg_match( '/\bproduct_id IN \((.+)\)\s*$/s', $sql, $m ) ) {
			return $sql;
		}
		return self::range_sql( $m[1], true );
	}

	/**
	 * `woocommerce_pre_product_filter_data`: the price filter block's slider range.
	 *
	 * @param mixed $results    Null, or another plugin's results.
	 * @param mixed $type       price, stock, rating or attribute.
	 * @param mixed $query_vars WP_Query arguments.
	 * @return mixed
	 */
	public function filter_block_range( $results, $type = '', $query_vars = array() ) {
		if ( null !== $results || 'price' !== $type || ! is_array( $query_vars ) || ( $this->is_staff )() ) {
			return $results;
		}
		$clauses = wc_get_container()->get( \Automattic\WooCommerce\Internal\ProductFilters\QueryClauses::class );
		return self::range( self::ids_sql( $query_vars, array( $clauses, 'add_query_clauses' ) ) ) ?? array();
	}

	/** The SQL WP_Query builds for these arguments and WooCommerce's clauses, unlimited and not run. */
	public static function ids_sql( array $query_vars, callable $clauses ): string {
		$query = new \WP_Query();
		add_filter( 'posts_clauses', $clauses, 10, 2 );
		add_filter( 'posts_pre_query', '__return_empty_array' );
		$query->query(
			array(
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'posts_per_page' => -1,
			) + $query_vars
		);
		remove_filter( 'posts_clauses', $clauses, 10 );
		remove_filter( 'posts_pre_query', '__return_empty_array' );
		return (string) $query->request;
	}

	/**
	 * The lowest and highest advertised price of the products a subquery selects.
	 *
	 * @param bool $shop_stock_rule Leave out variations the shop hides as out of stock.
	 * @return array{min_price:string,max_price:string}|null
	 */
	public static function range( string $ids_sql, bool $shop_stock_rule = true ): ?array {
		$row = '' === $ids_sql ? null : $GLOBALS['wpdb']->get_row( self::range_sql( $ids_sql, $shop_stock_rule ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- Table names and WP_Query's own SQL.
		return isset( $row['min_price'], $row['max_price'] ) ? $row : null;
	}

	private static function range_sql( string $ids_sql, bool $shop_stock_rule ): string {
		return 'SELECT MIN( ' . self::column_sql( 'l', 'min' ) . ' ) AS min_price, MAX( ' . self::column_sql( 'l', 'max' ) . " ) AS max_price
			FROM {$GLOBALS['wpdb']->wc_product_meta_lookup} l LEFT JOIN ( " . self::table_sql( $shop_stock_rule ) . " ) ffl_map ON ffl_map.product_id = l.product_id
			WHERE l.product_id IN ( $ids_sql ) AND ( ffl_map.product_id IS NOT NULL OR " . self::priced_sql( 'l.product_id' ) . ' )';
	}

	/** WooCommerce's table says 0 for a product without a price. */
	private static function priced_sql( string $id ): string {
		return "EXISTS ( SELECT 1 FROM {$GLOBALS['wpdb']->postmeta} pm WHERE pm.post_id = $id AND pm.meta_key = '_price' AND pm.meta_value <> '' )";
	}

	/** The advertised price when the product is in table_sql(), else WooCommerce's column. */
	private static function column_sql( string $lookup, string $bound ): string {
		return "IF( ffl_map.product_id IS NULL, $lookup.{$bound}_price, ffl_map.{$bound}_price )";
	}

	/**
	 * MapPrice::state()'s advertised range (product_id, min_price, max_price) of every
	 * product with a MAP: its own, a variation's, or a grouped product's child's. A
	 * product none of whose prices is shown has a row of NULLs, which matches no
	 * filter; without a row its real prices would answer.
	 */
	private static function table_sql( bool $shop_stock_rule ): string {
		global $wpdb;
		$owner  = "FROM {$wpdb->postmeta} mm JOIN {$wpdb->posts} mp ON mp.ID = mm.post_id
			WHERE mm.meta_key = '" . MapPrice::META_PRICE . "' AND CAST( mm.meta_value AS DECIMAL(19,4) ) > 0";
		$from   = "FROM {$wpdb->posts} p JOIN {$wpdb->wc_product_meta_lookup} l ON l.product_id = p.ID";
		$family = "p.post_type = 'product_variation' AND p.post_parent IN ( SELECT IF( mp.post_type = 'product_variation', mp.post_parent, mp.ID ) $owner )";
		$priced = self::priced_sql( 'p.ID' );
		$shown  = "$priced AND p.post_status = 'publish'" . ( $shop_stock_rule && 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ? " AND l.stock_status <> 'outofstock'" : '' );
		$select = static fn( string $id, string $when, string $parent ): string => "SELECT $id AS product_id,
			CASE WHEN $when THEN " . self::advertised_sql( 'l.min_price', $parent ) . " END AS min_price,
			CASE WHEN $when THEN " . self::advertised_sql( 'l.max_price', $parent ) . ' END AS max_price';

		$rows = array(
			// A product without variations. A grouped product's own MAP says nothing: hidden_grouped() has those.
			$select( 'p.ID', $priced, '' ) . " $from WHERE p.ID IN ( SELECT mp.ID $owner ) AND p.post_type = 'product'
				AND p.ID NOT IN ( SELECT tr.object_id FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt USING ( term_taxonomy_id ) JOIN {$wpdb->terms} t USING ( term_id ) WHERE tt.taxonomy = 'product_type' AND t.slug = 'grouped' )
				AND NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} c WHERE c.post_parent = p.ID AND c.post_type = 'product_variation' )",
			// A variable product, from the variations the shop shows. Its own row holds their real prices.
			$select( 'p.post_parent', $shown, 'p.post_parent' ) . " $from WHERE $family",
			// Variations, which the Store API also lists on their own.
			$select( 'p.ID', $priced, 'p.post_parent' ) . " $from WHERE $family",
		);
		foreach ( self::hidden_grouped() as $id => $state ) {
			$rows[] = sprintf( 'SELECT %d, %.2F, %.2F', $id, $state['low'] / 100, ( $state['high'] ?? $state['low'] ) / 100 );
		}
		return 'SELECT product_id, MIN( min_price ) AS min_price, MAX( max_price ) AS max_price FROM ( ' . implode( ' UNION ALL ', $rows ) . ' ) ffl_map_rows GROUP BY product_id';
	}

	/**
	 * Grouped products with a hidden child, id => state: SQL cannot reach their children.
	 *
	 * lazy: loads every grouped product; fine for the few a gun store sells.
	 *
	 * @return array<int,array>
	 */
	private static function hidden_grouped(): array {
		// WooCommerce builds some queries while this filter empties every other one.
		$emptied       = remove_filter( 'posts_pre_query', '__return_empty_array' );
		$hidden        = array();
		self::$loading = true;
		try {
			// By term, not with a product query: the clauses of the query being built would apply to it.
			$type = get_term_by( 'slug', 'grouped', 'product_type' );
			$ids  = $type ? get_objects_in_term( $type->term_id, 'product_type' ) : array();
			foreach ( is_array( $ids ) ? $ids : array() as $id ) {
				$product = wc_get_product( $id );
				if ( ! $product instanceof \WC_Product || 'publish' !== $product->get_status() ) {
					continue;
				}
				$state = MapCatalogApi::real_state( $product );
				if ( $state['hidden'] && null !== $state['low'] ) {
					$hidden[ $product->get_id() ] = $state;
				}
			}
		} finally {
			self::$loading = false;
			if ( $emptied ) {
				add_filter( 'posts_pre_query', '__return_empty_array' );
			}
		}
		return $hidden;
	}

	/**
	 * The higher of price and MAP, in every mode but Ignore (a price at or above its
	 * MAP is itself the higher).
	 */
	private static function advertised_sql( string $column, string $parent ): string {
		$map  = self::meta_sql( MapPrice::META_PRICE, $parent );
		$mode = self::meta_sql( MapPrice::META_MODE, $parent );
		return "IF( LOWER( $mode ) = '" . strtolower( MapPrice::MODE_IGNORE ) . "', $column, GREATEST( $column, CAST( $map AS DECIMAL(19,4) ) ) )";
	}

	/** The meta of product p, else its parent's, else ''. */
	private static function meta_sql( string $key, string $parent ): string {
		global $wpdb;
		$read = static fn( string $post ): string => "NULLIF( ( SELECT TRIM( m.meta_value ) FROM {$wpdb->postmeta} m WHERE m.post_id = $post AND m.meta_key = '$key' ORDER BY m.meta_id LIMIT 1 ), '' )";
		return 'COALESCE( ' . $read( 'p.ID' ) . ', ' . ( '' !== $parent ? $read( $parent ) . ', ' : '' ) . "'' )";
	}
}
