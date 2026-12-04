<?php
/**
 * SEO Service — shared operations for REST controllers and WP Abilities.
 *
 * Handles meta read/write, SEO analysis, global settings, and the
 * apply_product_field setter used by Task 5 (update_product) and
 * ChangeLog::revert.
 *
 * @package FflCore\SEO
 */

declare( strict_types=1 );

namespace FflCore\SEO;

defined( 'ABSPATH' ) || exit;

final class Service {

	// -------------------------------------------------------------------------
	// Meta
	// -------------------------------------------------------------------------

	/**
	 * Returns stored SEO meta for a post or term, plus resolved effective
	 * values (post only).
	 *
	 * @param string $kind 'post' or 'term'
	 * @param int    $id   Post or term ID.
	 * @return array<string,mixed>
	 */
	public static function get_meta( string $kind, int $id ): array {
		if ( 'term' === $kind ) {
			$stored = array();
			foreach ( array( 'title', 'description', 'robots_noindex', 'og_image_id' ) as $field ) {
				$stored[ $field ] = Store::get_term_field( $id, $field );
			}
			return array( 'stored' => $stored );
		}

		// Default: 'post'
		$stored = array();
		foreach ( Fields::META_FIELDS as $field ) {
			$stored[ $field ] = Store::get_post_field( $id, $field );
		}

		return array(
			'stored'   => $stored,
			'resolved' => Resolver::for_post( $id ),
		);
	}

	/**
	 * Sanitises and persists post SEO meta fields, recording a ChangeLog row
	 * for every field that actually changed.
	 *
	 * @param int    $post_id Target post ID.
	 * @param array<string,mixed> $fields  Raw field data (any subset of META_FIELDS).
	 * @param string $source  Caller identifier recorded in ChangeLog.
	 * @return array<string,mixed> The new get_meta('post', $post_id) snapshot.
	 */
	public static function set_meta( int $post_id, array $fields, string $source ): array {
		$clean = Fields::sanitize_meta( $fields );

		foreach ( $clean as $key => $new ) {
			$old = Store::get_post_field( $post_id, $key );
			Store::set_post_field( $post_id, $key, $new );
			if ( $old !== $new ) {
				ChangeLog::record( 'post_meta', $post_id, $key, $old, $new, $source );
			}
		}

		return self::get_meta( 'post', $post_id );
	}

	// -------------------------------------------------------------------------
	// Analysis
	// -------------------------------------------------------------------------

	/**
	 * Runs the SEO analyzer for a post and caches the resulting score.
	 *
	 * @param int $id Post ID.
	 * @return array{score:int,checks:array<int,array<string,string>>}
	 */
	/**
	 * Post content as a READER sees it — the basis every content-length check
	 * should measure (§D / D-6).
	 *
	 * Block themes keep most page text inside dynamic blocks, stored as
	 * self-closing block comments whose text lives in JSON attributes
	 * (osa/model-faq's Q&A, osa/catalog-grid's listings). strip_tags() deletes
	 * comments wholesale, so measuring raw post_content counted only the few
	 * static paragraphs. Measured on the SKS hub: 136 words raw vs 309 rendered
	 * — a 2.3x undercount, which is why model landing pages drew false
	 * thin_content flags while reading perfectly substantial.
	 *
	 * do_blocks() costs ~0.8 ms/post here (30 posts: 2ms raw → 23ms rendered),
	 * so ~90ms across the whole catalog — worth it to stop lying about length.
	 * Note it does run dynamic blocks, including their queries; that is the
	 * price of measuring what is actually published.
	 */
	private static function readable_content( string $post_content ): string {
		// do_blocks() executes third-party render callbacks, so one broken block
		// can throw. In audit_site() that runs inside a loop over the whole
		// catalog — an unguarded throw would take down a 100-post scan because of
		// a single bad page. Degrade to the raw strip for that post instead: a
		// slightly low word count is a far better outcome than no audit at all.
		//
		// Any dynamic block reachable from published content must therefore be
		// side-effect free: this runs blocks OUTSIDE a page render, so a block
		// that mutates state or echoes directly would misbehave here.
		try {
			$rendered = do_blocks( $post_content );
		} catch ( \Throwable $e ) {
			$rendered = $post_content;
		}

		return wp_strip_all_tags( strip_shortcodes( $rendered ) );
	}

	public static function analyze_post( int $id ): array {
		$resolved = Resolver::for_post( $id );

		$post    = get_post( $id );
		$content = '';
		if ( $post ) {
			$content = self::readable_content( (string) $post->post_content );
		}

		$input = array(
			'title'         => $resolved['title'],
			'description'   => $resolved['description'],
			'content'       => $content,
			'focus_keyword' => Store::get_post_field( $id, 'focus_keyword' ),
			'url'           => (string) get_permalink( $id ),
		);

		$result = Analyzer::analyze( $input );

		// Cache the score so get_meta() can return it without re-analyzing.
		Store::set_post_field( $id, 'score', (string) $result['score'] );

		return $result;
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	/**
	 * Returns the current global SEO settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function get_settings(): array {
		return Store::settings();
	}

	/**
	 * Merges a patch into global settings, logging one ChangeLog row per
	 * changed top-level key.
	 *
	 * @param array<string,mixed> $patch  Top-level keys to update.
	 * @param string              $source Caller identifier.
	 * @return array<string,mixed> The new settings snapshot.
	 */
	public static function update_settings( array $patch, string $source ): array {
		$current = Store::settings();

		foreach ( $patch as $key => $new ) {
			$old = $current[ $key ] ?? null;
			if ( $old !== $new ) {
				ChangeLog::record(
					'settings',
					0,
					(string) $key,
					json_encode( $old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ?: '',
					json_encode( $new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ?: '',
					$source
				);
			}
		}

		Store::update_settings( $patch );

		return Store::settings();
	}

	// -------------------------------------------------------------------------
	// Product field setter (used by Task 5 update_product + ChangeLog::revert)
	// -------------------------------------------------------------------------

	/**
	 * Applies a single product field by name. Maps:
	 *   Content fields  → WooCommerce CRUD  (name, slug, short_description, description).
	 *   SEO meta fields → Store meta       (seo_title, seo_description, og_title,
	 *                                        og_description, focus_keyword).
	 *   Unknown field   → returns false.
	 *
	 * @param int    $id    WooCommerce product (post) ID.
	 * @param string $field Field name (see Fields::PRODUCT_FIELDS).
	 * @param string $value Sanitized value to write.
	 * @return bool True on success, false when the product is not found or the
	 *              field name is not recognised.
	 */
	public static function apply_product_field( int $id, string $field, string $value ): bool {
		// --- SEO meta fields (no WooCommerce needed) -------------------------
		$seo_map = array(
			'seo_title'       => 'title',
			'seo_description' => 'description',
			'og_title'        => 'og_title',
			'og_description'  => 'og_description',
			'focus_keyword'   => 'focus_keyword',
		);

		if ( isset( $seo_map[ $field ] ) ) {
			Store::set_post_field( $id, $seo_map[ $field ], $value );
			return true;
		}

		// --- WooCommerce content fields --------------------------------------
		$wc_content_fields = array( 'name', 'slug', 'short_description', 'description' );

		if ( ! in_array( $field, $wc_content_fields, true ) ) {
			return false; // unknown field
		}

		if ( ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		$product = wc_get_product( $id );
		if ( ! $product ) {
			return false;
		}

		switch ( $field ) {
			case 'name':
				$product->set_name( $value );
				break;
			case 'slug':
				$product->set_slug( Fields::slugify( $value ) );
				break;
			case 'short_description':
				$product->set_short_description( $value );
				break;
			case 'description':
				$product->set_description( $value );
				break;
		}

		$product->save();

		return true;
	}

	// -------------------------------------------------------------------------
	// Product read
	// -------------------------------------------------------------------------

	/**
	 * Returns a rich snapshot of a WooCommerce product with SEO data.
	 *
	 * @param int $id Product (post) ID.
	 * @return array<string,mixed>|null Null when $id is not a valid product.
	 */
	public static function get_product( int $id ): ?array {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return null;
		}

		$product = wc_get_product( $id );
		if ( ! $product ) {
			return null;
		}

		return array(
			'id'                => $id,
			'title'             => $product->get_name(),
			'slug'              => $product->get_slug(),
			'short_description' => $product->get_short_description(),
			'description'       => $product->get_description(),
			'attributes'        => array(
				'caliber'      => $product->get_attribute( 'pa_caliber' ),
				'manufacturer' => $product->get_attribute( 'pa_manufacturer' ),
				'condition'    => $product->get_attribute( 'pa_condition' ),
				'era'          => $product->get_attribute( 'pa_era' ),
			),
			'price'             => $product->get_price(),
			'seo'               => self::get_meta( 'post', $id )['stored'],
			'focus_keyword'     => Store::get_post_field( $id, 'focus_keyword' ),
			'analysis'          => self::analyze_post( $id ),
		);
	}

	// -------------------------------------------------------------------------
	// Product write
	// -------------------------------------------------------------------------

	/**
	 * Sanitises and writes a subset of product fields, logging each changed
	 * field to ChangeLog exactly once (old read before write, write, then log).
	 *
	 * @param int    $id     Product ID.
	 * @param array<string,mixed> $fields Raw field data.
	 * @param string $source Caller identifier for ChangeLog.
	 * @return array<string,mixed>|null The updated get_product snapshot.
	 */
	public static function update_product( int $id, array $fields, string $source ): ?array {
		$clean = Fields::sanitize_product( $fields );

		// Map from PRODUCT_FIELDS key → how to read the current/old value.
		// Content fields come from WC getters; SEO fields come from Store.
		$seo_map = array(
			'seo_title'       => 'title',
			'seo_description' => 'description',
			'og_title'        => 'og_title',
			'og_description'  => 'og_description',
			'focus_keyword'   => 'focus_keyword',
		);

		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;

		foreach ( $clean as $field => $new ) {
			// Read old value before writing.
			if ( isset( $seo_map[ $field ] ) ) {
				$old = Store::get_post_field( $id, $seo_map[ $field ] );
			} else {
				// WC content field — need the product object.
				if ( ! $product ) {
					continue;
				}
				switch ( $field ) {
					case 'name':
						$old = $product->get_name();
						break;
					case 'slug':
						$old = $product->get_slug();
						break;
					case 'short_description':
						$old = $product->get_short_description();
						break;
					case 'description':
						$old = $product->get_description();
						break;
					default:
						$old = '';
						break;
				}
			}

			$applied = self::apply_product_field( $id, $field, $new );

			if ( $applied && $old !== $new ) {
				ChangeLog::record( 'product', $id, $field, $old, $new, $source );
			}
		}

		return self::get_product( $id );
	}

	// -------------------------------------------------------------------------
	// Bulk product optimisation
	// -------------------------------------------------------------------------

	/**
	 * Applies field updates to a list of products, catching errors per item.
	 *
	 * @param array<int,array{id:int,fields:array}> $items  Per-product update descriptors.
	 * @param string                                $source Caller identifier.
	 * @return array<int,array{id:int,ok:bool,error?:string}>
	 */
	public static function bulk_optimize_products( array $items, string $source ): array {
		$results = array();

		foreach ( $items as $item ) {
			$item_id = isset( $item['id'] ) ? (int) $item['id'] : 0;
			$fields  = isset( $item['fields'] ) && is_array( $item['fields'] ) ? $item['fields'] : array();

			if ( $item_id <= 0 ) {
				$results[] = array( 'id' => $item_id, 'ok' => false, 'error' => 'not_a_product' );
				continue;
			}

			// Guard: verify the ID resolves to a WC product.
			$check = function_exists( 'wc_get_product' ) ? wc_get_product( $item_id ) : false;
			if ( ! $check ) {
				$results[] = array( 'id' => $item_id, 'ok' => false, 'error' => 'not_a_product' );
				continue;
			}
			if ( ! current_user_can( 'edit_post', $item_id ) ) {
				$results[] = array( 'id' => $item_id, 'ok' => false, 'error' => 'forbidden' );
				continue;
			}

			try {
				self::update_product( $item_id, $fields, $source );
				$results[] = array( 'id' => $item_id, 'ok' => true );
			} catch ( \Throwable $e ) {
				$results[] = array( 'id' => $item_id, 'ok' => false, 'error' => $e->getMessage() );
			}
		}

		return $results;
	}

	// -------------------------------------------------------------------------
	// Product list (dashboard / REST GET /products)
	// -------------------------------------------------------------------------

	/**
	 * Returns a paginated list of products with their SEO score and meta status.
	 *
	 * Recognised $args keys:
	 *   - limit        int    Max results (default 20, max 100).
	 *   - page         int    1-based page number (default 1).
	 *   - category     string product_cat slug filter.
	 *   - era          string pa_era attribute slug filter.
	 *   - low_score    bool   When true keep only products with score < 70.
	 *   - missing_meta bool   When true keep only products without seo_description set.
	 *
	 * @param array<string,mixed> $args Query overrides.
	 * @return array{total:int,products:array<int,array<string,mixed>>}
	 */
	public static function list_products( array $args ): array {
		$limit = isset( $args['limit'] ) ? min( 100, max( 1, (int) $args['limit'] ) ) : 20;
		$page  = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;

		$query_args = array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => $limit,
			'paged'          => $page,
			'fields'         => 'ids',
		);

		$tax_query = array();

		if ( isset( $args['category'] ) && '' !== (string) $args['category'] ) {
			$tax_query[] = array(
				'taxonomy' => 'product_cat',
				'field'    => 'slug',
				'terms'    => (string) $args['category'],
			);
		}

		if ( isset( $args['era'] ) && '' !== (string) $args['era'] ) {
			$tax_query[] = array(
				'taxonomy' => 'pa_era',
				'field'    => 'slug',
				'terms'    => (string) $args['era'],
			);
		}

		if ( ! empty( $tax_query ) ) {
			$tax_query['relation']         = 'AND';
			$query_args['tax_query'] = $tax_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		}

		if ( ! empty( $args['missing_meta'] ) ) {
			$query_args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'OR',
				array(
					'key'     => '_ffl_seo_description',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => '_ffl_seo_description',
					'value'   => '',
					'compare' => '=',
				),
			);
		}

		$query    = new \WP_Query( $query_args );
		$post_ids = is_array( $query->posts ) ? $query->posts : array();
		$total    = (int) $query->found_posts;

		// note: low_score is a page-local refinement (scores cached lazily, not reliably queryable).
		$low_score = ! empty( $args['low_score'] );

		$products = array();

		foreach ( $post_ids as $post_id ) {
			$id        = (int) $post_id;
			$raw_score = Store::get_post_field( $id, 'score' );
			$score     = (int) $raw_score;

			$seo_description_set = Store::get_post_field( $id, 'description' ) !== '';
			$focus_keyword_set   = Store::get_post_field( $id, 'focus_keyword' ) !== '';

			// "low score" means analyzed AND below 70. A never-analyzed product has
			// an empty score (not 0), so exclude it rather than mislabel it low.
			if ( $low_score && ( '' === $raw_score || $score >= 70 ) ) {
				continue;
			}

			$products[] = array(
				'id'                  => $id,
				'title'               => get_the_title( $id ),
				'score'               => $score,
				'seo_description_set' => $seo_description_set,
				'focus_keyword_set'   => $focus_keyword_set,
			);
		}

		return array(
			'total'    => $total,
			'products' => $products,
		);
	}

	// -------------------------------------------------------------------------
	// Agent context (read-only)
	// -------------------------------------------------------------------------

	/**
	 * Returns a READONLY context payload suitable for an AI agent to use when
	 * generating SEO suggestions. Does NOT generate or write anything.
	 *
	 * @param int $id Post/product ID.
	 * @return array<string,mixed>
	 */
	public static function suggest_meta( int $id ): array {
		$post    = get_post( $id );
		$content = '';
		if ( $post ) {
			$content = self::readable_content( (string) $post->post_content );
		}
		$excerpt = mb_substr( $content, 0, 400 );

		return array(
			'id'              => $id,
			'title'           => get_the_title( $id ),
			'content_excerpt' => $excerpt,
			'focus_keyword'   => Store::get_post_field( $id, 'focus_keyword' ),
			'current'         => self::get_meta( 'post', $id )['stored'],
			'limits'          => array(
				'title'       => array( 30, 60 ),
				'description' => array( 120, 160 ),
			),
			'note'            => "Match the store's brand voice.",
		);
	}

	// -------------------------------------------------------------------------
	// Site-wide audit
	// -------------------------------------------------------------------------

	/**
	 * Runs Audit::issues on a batch of products or posts and returns an
	 * aggregated report sorted by highest severity first.
	 *
	 * Recognised $args keys:
	 *   - limit     int    (default 50, at most 200; page through the rest)
	 *   - post_type string (default 'product')
	 *   - page      int    (default 1)
	 *   - category  string Term slug for product_cat / category filtering.
	 *
	 * @param array<string,mixed> $args Query overrides.
	 * @return array{scanned:int,issues:array<int,array<string,mixed>>,counts:array{high:int,medium:int,low:int}}
	 */
	public static function audit_site( array $args ): array {
		// Each item renders its blocks: a request for thousands would not finish.
		$limit     = isset( $args['limit'] ) ? min( 200, max( 1, (int) $args['limit'] ) ) : 50;
		$allowed   = array( 'product', 'post', 'page' );
		$req_pt    = isset( $args['post_type'] ) ? (string) $args['post_type'] : 'product';
		$post_type = in_array( $req_pt, $allowed, true ) ? $req_pt : 'product';
		$page      = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;

		$query_args = array(
			'post_type'      => $post_type,
			'post_status'    => 'publish',
			'posts_per_page' => $limit,
			'paged'          => $page,
			'fields'         => 'ids',
		);

		if ( isset( $args['category'] ) && '' !== (string) $args['category'] ) {
			$taxonomy = 'product' === $post_type ? 'product_cat' : 'category';
			$query_args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => $taxonomy,
					'field'    => 'slug',
					'terms'    => (string) $args['category'],
				),
			);
		}

		$query    = new \WP_Query( $query_args );
		$post_ids = is_array( $query->posts ) ? $query->posts : array();

		$scanned     = 0;
		$with_issues = array();
		$counts      = array( 'high' => 0, 'medium' => 0, 'low' => 0 );

		foreach ( $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			++$scanned;

			$post       = get_post( $post_id );
			$raw_content = $post ? self::readable_content( (string) $post->post_content ) : '';
			$resolved   = Resolver::for_post( $post_id );

			$entity = array(
				'id'              => $post_id,
				'title'           => get_the_title( $post_id ),
				'seo_title'       => Store::get_post_field( $post_id, 'title' ),
				'description'     => $resolved['description'],
				'seo_description' => Store::get_post_field( $post_id, 'description' ),
				'focus_keyword'   => Store::get_post_field( $post_id, 'focus_keyword' ),
				'content'         => $raw_content,
				'noindex'         => '1' === Store::get_post_field( $post_id, 'robots_noindex' ),
			);

			$issues = Audit::issues( $entity );
			if ( empty( $issues ) ) {
				continue;
			}

			foreach ( $issues as $issue ) {
				$sev = $issue['severity'] ?? 'low';
				if ( isset( $counts[ $sev ] ) ) {
					++$counts[ $sev ];
				}
			}

			$with_issues[] = array(
				'id'     => $post_id,
				'title'  => $entity['title'],
				'issues' => $issues,
			);
		}

		// Sort: entities with at least one 'high' first, then 'medium', then 'low'.
		usort( $with_issues, static function ( array $a, array $b ): int {
			$severity_rank = static function ( array $item ): int {
				foreach ( $item['issues'] as $issue ) {
					if ( 'high' === ( $issue['severity'] ?? '' ) ) {
						return 0;
					}
				}
				foreach ( $item['issues'] as $issue ) {
					if ( 'medium' === ( $issue['severity'] ?? '' ) ) {
						return 1;
					}
				}
				return 2;
			};
			return $severity_rank( $a ) <=> $severity_rank( $b );
		} );

		return array(
			'scanned' => $scanned,
			'issues'  => $with_issues,
			'counts'  => $counts,
		);
	}
}
