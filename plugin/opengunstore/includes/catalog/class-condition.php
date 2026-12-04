<?php
/**
 * condition feature — data layer.
 *
 * Registers the pa_condition WC product attribute taxonomy and provides an
 * idempotent seeder for the 5 condition grade terms.
 *
 * Consumers MUST reference Condition::TAXONOMY rather than the bare string
 * 'pa_condition' so slug changes are a one-line edit.
 *
 * @package FflCore\Catalog
 */

declare( strict_types=1 );

namespace FflCore\Catalog;

defined( 'ABSPATH' ) || exit;

final class Condition {

	/**
	 * WooCommerce product-attribute taxonomy slug.
	 *
	 * Single source of truth — every consumer MUST reference this constant
	 * instead of the bare string 'pa_condition'.
	 */
	public const TAXONOMY = 'pa_condition';

	/**
	 * Canonical definition of all 5 condition grade terms.
	 *
	 * 'name' — the term display name; WP derives the slug automatically via
	 *           sanitize_title() (e.g. 'very-good' for 'Very Good').
	 * 'meta' — term-meta written (or re-written) on every seed run.
	 *
	 * Inclusive % bands per the plugin's standard:
	 *   New 100–90 · Excellent 89–75 · Very Good 74–60 · Good 60–40 · Fair <40
	 * (Good and Very Good share the 60% boundary — this is intentional per spec.)
	 */
	public const TERMS = [
		[
			'name' => 'New',
			'meta' => [
				'osa_grade_full_label' => 'New',
				'osa_grade_pct'        => 95,
				'osa_grade_pct_min'    => 90,
				'osa_grade_pct_max'    => 100,
				'osa_grade_order'      => 0,
			],
		],
		[
			'name' => 'Excellent',
			'meta' => [
				'osa_grade_full_label' => 'Excellent',
				'osa_grade_pct'        => 82,
				'osa_grade_pct_min'    => 75,
				'osa_grade_pct_max'    => 89,
				'osa_grade_order'      => 1,
			],
		],
		[
			'name' => 'Very Good',
			'meta' => [
				'osa_grade_full_label' => 'Very Good',
				'osa_grade_pct'        => 67,
				'osa_grade_pct_min'    => 60,
				'osa_grade_pct_max'    => 74,
				'osa_grade_order'      => 2,
			],
		],
		[
			'name' => 'Good',
			'meta' => [
				'osa_grade_full_label' => 'Good',
				'osa_grade_pct'        => 50,
				'osa_grade_pct_min'    => 40,
				'osa_grade_pct_max'    => 60,
				'osa_grade_order'      => 3,
			],
		],
		[
			'name' => 'Fair',
			'meta' => [
				'osa_grade_full_label' => 'Fair',
				'osa_grade_pct'        => 30,
				'osa_grade_pct_min'    => 0,
				'osa_grade_pct_max'    => 39,
				'osa_grade_order'      => 4,
			],
		],
	];

	/**
	 * Wire up WordPress hooks.
	 *
	 * Called from FflCore\Plugin::boot(). Registers the taxonomy early on
	 * `init` (priority 5) and attaches the idempotent seeder to `admin_init`,
	 * after WooCommerce has initialised its own attribute taxonomies. Admin
	 * requests only: its two flags are not autoloaded, and a shopper's request
	 * should not pay two queries to learn the seed already ran.
	 */
	public function register(): void {
		add_action( 'init', [ $this, 'register_taxonomy' ], 5 );
		add_action( 'admin_init', [ self::class, 'maybe_seed' ], 10 );
		// A store run from the POS and WP-CLI may never open wp-admin; products
		// arrive over REST.
		add_action( 'rest_api_init', [ self::class, 'maybe_seed' ], 10 );
	}

	/**
	 * Which grade the condition-scale block highlights. PURE.
	 *
	 * An explicit block attribute wins, else the product's pa_condition term
	 * name. Only the five built-in tiers (self::TERMS) count: anything else — a stray
	 * term/attribute, a typo — resolves to '' too. Empty string = ungraded → the
	 * block must render nothing (an all-unhighlighted grid would read as a rating
	 * the gun never got).
	 *
	 * @param string      $attr      Block `active` attribute (may be blank).
	 * @param string|null $term_name pa_condition term name of the product, if any.
	 * @return string Upper-cased grade code, or '' when ungraded.
	 */
	public static function resolve_active_grade( string $attr, ?string $term_name ): string {
		$active = strtoupper( trim( $attr ) );
		if ( '' === $active && null !== $term_name ) {
			$active = strtoupper( trim( $term_name ) );
		}
		foreach ( self::TERMS as $tier ) {
			if ( strtoupper( $tier['name'] ) === $active ) {
				return $active;
			}
		}
		return '';
	}

	/**
	 * Register the pa_condition taxonomy for the current request.
	 *
	 * WooCommerce will register it properly once the attribute row exists;
	 * this early registration allows term queries to work before WC's next
	 * `init` pass (e.g. immediately after the first activation).
	 *
	 * Delegates to the private static implementation to avoid duplicating
	 * the registration logic that seed() also needs.
	 */
	public function register_taxonomy(): void {
		self::register_taxonomy_for_request();
	}

	/**
	 * Idempotent init guard.
	 *
	 * Called on every `admin_init` but short-circuits after the first successful
	 * seed via the `ffl_condition_seeded_v1` option flag. Handles the case
	 * where activation runs before WooCommerce is available — the seeder
	 * will self-heal on the first request where WC is loaded.
	 */
	public static function maybe_seed(): void {
		if ( (int) get_option( 'ffl_condition_seeded_v1' ) === 1 ) {
			// Already seeded — but re-sync term-meta if TERMS changed since (e.g. a
			// plugin update tweaked a band %), without re-running the full seed/flush.
			self::maybe_resync_meta();
			return;
		}
		if ( ! function_exists( 'WC' ) ) {
			return;
		}
		// Back off: if a seed attempt just ran without completing (e.g. a term
		// insert keeps failing), don't retry — and re-run flush_rewrite_rules() —
		// on every request. Try again after the window; a successful seed sets the
		// option flag above so this path is never taken again.
		if ( get_transient( 'ffl_condition_seed_attempt' ) ) {
			return;
		}
		set_transient( 'ffl_condition_seed_attempt', 1, 10 * MINUTE_IN_SECONDS );
		// Soft flush — avoid writing incomplete rewrite rules mid-init.
		self::seed( false );
	}

	/**
	 * Re-write term-meta when the TERMS definition changed since the last seed,
	 * so a plugin update that tweaks a grade band propagates without a full
	 * re-seed. Cheap + idempotent: gated on a hash of TERMS, no rewrite flush.
	 */
	private static function maybe_resync_meta(): void {
		$hash = md5( (string) wp_json_encode( self::TERMS ) );
		if ( (string) get_option( 'ffl_condition_meta_hash' ) === $hash ) {
			return;
		}
		if ( ! function_exists( 'WC' ) || ! taxonomy_exists( self::TAXONOMY ) ) {
			return; // Not ready to sync yet; retry next request.
		}
		self::ensure_wc_attribute(); // also self-heals any duplicate attribute rows.
		foreach ( self::TERMS as $term_def ) {
			$term = get_term_by( 'slug', sanitize_title( $term_def['name'] ), self::TAXONOMY );
			if ( $term && ! is_wp_error( $term ) ) {
				foreach ( $term_def['meta'] as $key => $value ) {
					update_term_meta( (int) $term->term_id, $key, $value );
				}
			}
		}
		update_option( 'ffl_condition_meta_hash', $hash, false );
	}

	/**
	 * Create the 'condition' WC product attribute and insert/update the 5
	 * condition terms with their term-meta.
	 *
	 * Idempotent contract:
	 *  - The WC attribute row is inserted only if absent.
	 *  - Each term is inserted only if its slug is missing.
	 *  - Term-meta is (re)written on every call so values stay in sync with
	 *    this file's TERMS constant.
	 *  - The seeded option flag is set only when ALL 5 terms are present so a
	 *    partial failure leaves the init-guard free to retry on the next request.
	 *
	 * @param bool $hard_flush  Pass false when called on the init path to avoid
	 *                          writing incomplete rewrite rules mid-request.
	 *                          Defaults to true for the activation path.
	 *
	 * Called from FflCore\Plugin::activate() (hard flush) and from
	 * maybe_seed() on `init` (soft flush).
	 */
	public static function seed( bool $hard_flush = true ): void {
		if ( ! function_exists( 'WC' ) ) {
			return;
		}

		self::ensure_wc_attribute();
		self::register_taxonomy_for_request();

		$all_ok = true;

		foreach ( self::TERMS as $term_def ) {
			$slug     = sanitize_title( $term_def['name'] );
			$existing = get_term_by( 'slug', $slug, self::TAXONOMY );

			if ( $existing ) {
				$term_id = (int) $existing->term_id;
			} else {
				$result = wp_insert_term(
					$term_def['name'],
					self::TAXONOMY,
					[ 'slug' => $slug ]
				);
				if ( is_wp_error( $result ) ) {
					$all_ok = false;
					continue;
				}
				$term_id = (int) $result['term_id'];
			}

			// Always (re)write term-meta so values stay in sync with TERMS.
			foreach ( $term_def['meta'] as $key => $value ) {
				update_term_meta( $term_id, $key, $value );
			}
		}

		delete_transient( 'wc_attribute_taxonomies' );

		// Only mark seeding complete when every term is confirmed present so
		// a partial insert failure leaves the init-guard free to retry.
		if ( $all_ok ) {
			update_option( 'ffl_condition_seeded_v1', 1, false );
			// Record the TERMS fingerprint so maybe_resync_meta() only re-writes
			// term-meta after a genuine TERMS change, not on the next request.
			update_option( 'ffl_condition_meta_hash', md5( (string) wp_json_encode( self::TERMS ) ), false );
		}

		flush_rewrite_rules( $hard_flush );
	}

	/**
	 * Ensure the 'condition' WC attribute row exists in
	 * {prefix}woocommerce_attribute_taxonomies.
	 *
	 * Mirrors fcpf_ensure_wc_attribute() from the filter module.
	 */
	private static function ensure_wc_attribute(): void {
		global $wpdb;
		$slug = 'condition';

		$ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT attribute_id FROM {$wpdb->prefix}woocommerce_attribute_taxonomies WHERE attribute_name = %s ORDER BY attribute_id ASC",
					$slug
				)
			)
		);
		if ( $ids ) {
			// Self-heal a concurrent-seed race: WP has no cross-request lock, so two
			// requests could both pass the "not exists" check and insert. Keep the
			// first row and drop any duplicates so WC shows one Condition attribute.
			if ( count( $ids ) > 1 ) {
				foreach ( array_slice( $ids, 1 ) as $dup_id ) {
					$wpdb->delete( "{$wpdb->prefix}woocommerce_attribute_taxonomies", array( 'attribute_id' => $dup_id ), array( '%d' ) );
				}
				delete_transient( 'wc_attribute_taxonomies' );
				if ( function_exists( 'wc_attribute_taxonomies' ) ) {
					wc_attribute_taxonomies();
				}
			}
			return;
		}

		$wpdb->insert(
			"{$wpdb->prefix}woocommerce_attribute_taxonomies",
			[
				'attribute_label'   => 'Condition',
				'attribute_name'    => $slug,
				'attribute_type'    => 'select',
				'attribute_orderby' => 'menu_order',
				'attribute_public'  => 1,
			]
		);

		// Bust WC's transient cache and re-prime the in-memory list so
		// pa_condition is usable this request without a full WC re-init.
		// Mirrors fcpf_ensure_wc_attribute() from the filter module.
		delete_transient( 'wc_attribute_taxonomies' );
		if ( function_exists( 'wc_attribute_taxonomies' ) ) {
			wc_attribute_taxonomies();
		}
	}

	/**
	 * Register pa_condition for THIS request only.
	 *
	 * Needed so wp_insert_term / get_term_by calls work immediately after
	 * ensure_wc_attribute() creates the attribute row, before WC's own init
	 * has run again. Mirrors fcpf_register_pa_taxonomy_for_this_request().
	 */
	private static function register_taxonomy_for_request(): void {
		if ( taxonomy_exists( self::TAXONOMY ) ) {
			return;
		}
		register_taxonomy(
			self::TAXONOMY,
			'product',
			[
				'hierarchical'      => false,
				'show_ui'           => false,
				'show_in_nav_menus' => false,
				'query_var'         => true,
				'rewrite'           => false,
			]
		);
	}
}
