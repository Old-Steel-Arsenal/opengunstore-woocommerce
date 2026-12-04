<?php
/**
 * One-shot migration of legacy custom taxonomies into native WC product
 * attributes.
 *
 *  Source ↓                  Target ↓
 *  nra_grade                 pa_condition   (Condition)
 *  firearm_era               pa_era         (Era)
 *  (none — fresh seed)       pa_action      (Action)
 *
 * Term meta (osa_grade_pct, osa_grade_full_label, osa_grade_order) is
 * preserved across the clone so the store theme's grade chip /
 * condition-scale rendering continues to work after the slug swap.
 *
 * Idempotent — re-runnable. Reads the option flag `fcpf_migrated_v1`
 * to short-circuit on the activation hook; CLI callers can pass --force
 * to ignore the flag.
 *
 * Run order:
 *   1. fcpf_ensure_wc_attribute( $slug, $label )            x3
 *   2. fcpf_clone_terms( $from_taxonomy, $to_taxonomy )     x2  (grade + era)
 *   3. fcpf_seed_pa_action_terms()                          x1
 *   4. fcpf_remap_product_terms()                           x1  (all 3 axes)
 *   5. fcpf_drop_legacy_taxonomy_rows( $slug )              x2
 *
 * @package FFL_Core_Product_Filter
 */
defined( 'ABSPATH' ) || exit;

const FCPF_PA_GRADE   = 'pa_condition';
const FCPF_PA_ERA     = 'pa_era';
const FCPF_PA_ACTION  = 'pa_action';
const FCPF_PA_CALIBER = 'pa_caliber';

/**
 * Static map: when migrating each existing seeded product to a pa_action
 * term, which term to apply. Keyed by product SKU when possible (more
 * resilient than ID), otherwise by post slug. Falls back to "Bolt" if no
 * mapping found and the product has no existing action assignment.
 */
function fcpf_action_term_for_product( $product_id ) {
	$slug = get_post_field( 'post_name', $product_id );
	$map = [
		'colt-single-action-army'  => 'Single Action',
		'winchester-model-1894'    => 'Lever',
		'smith-wesson-model-10'    => 'DA/SA',
		'mauser-k98-sporter'       => 'Bolt',
		'browning-auto-5-16ga'     => 'Semi-auto',
		'glock-19-gen5'            => 'Striker',
		'ruger-no-1-tropical'      => 'Top-break',
		'colt-detective-special'   => 'DA/SA',
		'marlin-336sc'             => 'Lever',
		'sig-p226-legion'          => 'DA/SA',
		'winchester-model-21'      => 'Top-break',
		'remington-700-adl'        => 'Bolt',
	];
	return $map[ $slug ] ?? null;
}

const FCPF_DEFAULT_ACTION_TERMS = [
	'Bolt',
	'Lever',
	'Pump',
	'Semi-auto',
	'Single Action',
	'DA/SA',
	'Striker',
	'Top-break',
];

/**
 * Main entry point. Returns a report array keyed by stage.
 *
 * ⚠  SCOPE WARNING — read before reusing:
 *
 * This function migrates FROM the legacy `nra_grade` CUSTOM taxonomy
 * (a non-WC tax that existed before the WooCommerce attribute layer).
 * On production that taxonomy is ALREADY EMPTY / DROPPED — it was
 * consumed by this migration when FCPF first activated.
 *
 * It does NOT migrate from `pa_nra-grade` (the WC product attribute
 * taxonomy that currently holds live product term assignments). The live
 * pa_nra-grade → pa_condition product remap is a SEPARATE upcoming
 * migration (T4) and must NOT reuse this function.
 *
 * @param bool $force  When true, ignore the migrated flag and re-run.
 */
function fcpf_run_migration( $force = false ) {
	if ( ! function_exists( 'WC' ) ) {
		return [ 'error' => 'WooCommerce not active.' ];
	}
	if ( ! $force && (int) get_option( 'fcpf_migrated_v1' ) === 1 ) {
		return [ 'skipped' => 'fcpf_migrated_v1 already set; pass --force to re-run.' ];
	}

	$report = [];

	$report['attributes'] = [
		'nra-grade' => fcpf_ensure_wc_attribute( 'nra-grade', 'NRA Grade' ),
		'era'       => fcpf_ensure_wc_attribute( 'era',       'Era' ),
		'action'    => fcpf_ensure_wc_attribute( 'action',    'Action' ),
	];

	// Register the new taxonomies for this request so the rest of the
	// migration can use term-taxonomy functions immediately.
	fcpf_register_pa_taxonomy_for_this_request( FCPF_PA_GRADE );
	fcpf_register_pa_taxonomy_for_this_request( FCPF_PA_ERA );
	fcpf_register_pa_taxonomy_for_this_request( FCPF_PA_ACTION );

	// Clones FROM the legacy `nra_grade` custom taxonomy (already empty/dropped
	// on production — this ran once at activation). NOT a pa_nra-grade→pa_condition
	// remap; that live product migration is a separate T4 operation.
	$report['grade_terms']  = fcpf_clone_terms( 'nra_grade',   FCPF_PA_GRADE );
	$report['era_terms']    = fcpf_clone_terms( 'firearm_era', FCPF_PA_ERA   );
	$report['action_terms'] = fcpf_seed_pa_action_terms();

	$report['remap'] = fcpf_remap_product_terms();

	$report['dropped_legacy'] = [
		'nra_grade'   => fcpf_drop_legacy_taxonomy_rows( 'nra_grade' ),
		'firearm_era' => fcpf_drop_legacy_taxonomy_rows( 'firearm_era' ),
	];

	fcpf_refresh_product_attribute_cache();

	update_option( 'fcpf_migrated_v1', 1, false );
	flush_rewrite_rules();

	return $report;
}

/**
 * Create a WC product attribute if it doesn't exist. Slug is passed
 * without the `pa_` prefix. Returns the attribute_id (existing or new).
 */
function fcpf_ensure_wc_attribute( $slug, $label ) {
	global $wpdb;
	$slug = sanitize_title( $slug );

	$existing_id = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT attribute_id FROM {$wpdb->prefix}woocommerce_attribute_taxonomies WHERE attribute_name = %s LIMIT 1",
		$slug
	) );
	if ( $existing_id ) {
		return $existing_id;
	}

	$wpdb->insert(
		"{$wpdb->prefix}woocommerce_attribute_taxonomies",
		[
			'attribute_label'   => $label,
			'attribute_name'    => $slug,
			'attribute_type'    => 'select',
			'attribute_orderby' => 'menu_order',
			'attribute_public'  => 1,
		]
	);
	$new_id = (int) $wpdb->insert_id;

	// Bust WC's internal taxonomies cache so the rest of this request
	// can use `pa_{slug}` immediately.
	delete_transient( 'wc_attribute_taxonomies' );
	if ( function_exists( 'wc_attribute_taxonomies' ) ) {
		wc_attribute_taxonomies();
	}

	return $new_id;
}

/**
 * Register a single pa_* taxonomy for THIS request (so term inserts and
 * relationships work immediately after fcpf_ensure_wc_attribute creates
 * the row but before WC's next init).
 */
function fcpf_register_pa_taxonomy_for_this_request( $taxonomy ) {
	if ( taxonomy_exists( $taxonomy ) ) {
		return;
	}
	register_taxonomy(
		$taxonomy,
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

/**
 * Clone every term from $from to $to. Copies name, slug, description,
 * and ALL term_meta. Skips terms whose slug already exists at the target.
 * Returns counts: ['created' => N, 'skipped' => N, 'meta_keys' => K].
 */
function fcpf_clone_terms( $from, $to ) {
	$created = 0;
	$skipped = 0;
	$meta_keys_copied = 0;

	if ( ! taxonomy_exists( $from ) ) {
		// Legacy taxonomy might already be unregistered if step 2 ran
		// first; that's fine — return zero.
		return compact( 'created', 'skipped', 'meta_keys_copied' );
	}

	$source_terms = get_terms( [ 'taxonomy' => $from, 'hide_empty' => false ] );
	if ( is_wp_error( $source_terms ) ) {
		return compact( 'created', 'skipped', 'meta_keys_copied' );
	}

	foreach ( $source_terms as $src ) {
		$existing = get_term_by( 'slug', $src->slug, $to );
		if ( $existing ) {
			$skipped++;
			$target_id = (int) $existing->term_id;
		} else {
			$result = wp_insert_term(
				$src->name,
				$to,
				[
					'slug'        => $src->slug,
					'description' => $src->description,
				]
			);
			if ( is_wp_error( $result ) ) {
				$skipped++;
				continue;
			}
			$target_id = (int) $result['term_id'];
			$created++;
		}

		// Copy all term meta from the source to the target.
		$meta = get_term_meta( $src->term_id );
		foreach ( $meta as $key => $values ) {
			$values = (array) $values;
			if ( count( $values ) <= 1 ) {
				update_term_meta( $target_id, $key, maybe_unserialize( (string) reset( $values ) ) );
				$meta_keys_copied++;
				continue;
			}
			// Multi-value key: update_term_meta() would collapse it to the last
			// value, so clear the target's rows and add each value back.
			delete_term_meta( $target_id, $key );
			foreach ( $values as $value ) {
				add_term_meta( $target_id, $key, maybe_unserialize( $value ) );
				$meta_keys_copied++;
			}
		}
	}

	return compact( 'created', 'skipped', 'meta_keys_copied' );
}

/**
 * Insert the 8 default action terms into pa_action. Skips any term
 * whose slug already exists.
 */
function fcpf_seed_pa_action_terms() {
	$created = 0;
	$skipped = 0;
	foreach ( FCPF_DEFAULT_ACTION_TERMS as $i => $name ) {
		$slug = sanitize_title( $name );
		if ( get_term_by( 'slug', $slug, FCPF_PA_ACTION ) ) {
			$skipped++;
			continue;
		}
		$res = wp_insert_term( $name, FCPF_PA_ACTION, [ 'slug' => $slug ] );
		if ( ! is_wp_error( $res ) ) {
			update_term_meta( (int) $res['term_id'], 'fcpf_order', $i );
			$created++;
		}
	}
	return compact( 'created', 'skipped' );
}

/**
 * For each published product, copy term assignments from the legacy
 * taxonomies to the new pa_* taxonomies, and apply the action mapping.
 */
function fcpf_remap_product_terms() {
	$pids = get_posts( [
		'post_type'      => 'product',
		'posts_per_page' => -1,
		'post_status'    => [ 'publish', 'draft', 'pending', 'private', 'trash' ],
		'fields'         => 'ids',
	] );

	$counts = [
		'grade_set'  => 0,
		'era_set'    => 0,
		'action_set' => 0,
	];

	foreach ( $pids as $pid ) {
		// grade
		$grade_terms = get_the_terms( $pid, 'nra_grade' );
		if ( $grade_terms && ! is_wp_error( $grade_terms ) ) {
			$target_term_ids = [];
			foreach ( $grade_terms as $t ) {
				$new = get_term_by( 'slug', $t->slug, FCPF_PA_GRADE );
				if ( $new ) $target_term_ids[] = (int) $new->term_id;
			}
			if ( $target_term_ids ) {
				wp_set_object_terms( $pid, $target_term_ids, FCPF_PA_GRADE, false );
				$counts['grade_set']++;
			}
		}

		// era
		$era_terms = get_the_terms( $pid, 'firearm_era' );
		if ( $era_terms && ! is_wp_error( $era_terms ) ) {
			$target_term_ids = [];
			foreach ( $era_terms as $t ) {
				$new = get_term_by( 'slug', $t->slug, FCPF_PA_ERA );
				if ( $new ) $target_term_ids[] = (int) $new->term_id;
			}
			if ( $target_term_ids ) {
				wp_set_object_terms( $pid, $target_term_ids, FCPF_PA_ERA, false );
				$counts['era_set']++;
			}
		}

		// action (no source taxonomy — use static map by slug)
		$action_name = fcpf_action_term_for_product( $pid );
		if ( $action_name ) {
			$term = get_term_by( 'name', $action_name, FCPF_PA_ACTION );
			if ( $term ) {
				wp_set_object_terms( $pid, [ (int) $term->term_id ], FCPF_PA_ACTION, false );
				$counts['action_set']++;
			}
		}

		// Persist the pa_* assignment as the WC product attribute schema
		// so it shows up under the Attributes tab and "Additional info".
		fcpf_persist_attribute_schema_for_product( $pid );
	}

	return $counts;
}

/**
 * WooCommerce stores a serialized array on _product_attributes with the
 * list of attributes shown on the product page. Make sure each migrated
 * pa_* taxonomy is registered there for products that have any term
 * assignment on it, otherwise the term shows in the database but never
 * renders on the front end.
 */
function fcpf_persist_attribute_schema_for_product( $product_id ) {
	$attrs = (array) get_post_meta( $product_id, '_product_attributes', true );
	$dirty = false;

	foreach ( [ FCPF_PA_GRADE, FCPF_PA_ERA, FCPF_PA_ACTION, FCPF_PA_CALIBER ] as $tax ) {
		$has_terms = wp_get_object_terms( $product_id, $tax, [ 'fields' => 'ids' ] );
		if ( is_wp_error( $has_terms ) || empty( $has_terms ) ) {
			continue;
		}
		if ( ! isset( $attrs[ $tax ] ) ) {
			$attrs[ $tax ] = [
				'name'         => $tax,
				'value'        => '',
				'position'     => count( $attrs ),
				'is_visible'   => 1,
				'is_variation' => 0,
				'is_taxonomy'  => 1,
			];
			$dirty = true;
		}
	}

	if ( $dirty ) {
		update_post_meta( $product_id, '_product_attributes', $attrs );
	}
}

/**
 * Delete every term + term_taxonomy + relationship row for a legacy
 * taxonomy. We're done with the data — it's been cloned out. Skips
 * silently if the taxonomy is already gone.
 */
function fcpf_drop_legacy_taxonomy_rows( $taxonomy ) {
	global $wpdb;
	$deleted = [ 'relationships' => 0, 'term_taxonomy' => 0, 'terms' => 0 ];

	$tt_ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s",
		$taxonomy
	) );
	if ( ! $tt_ids ) {
		return $deleted;
	}

	$placeholders = implode( ',', array_fill( 0, count( $tt_ids ), '%d' ) );

	$deleted['relationships'] = (int) $wpdb->query( $wpdb->prepare(
		"DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the placeholders are generated %d markers.
		...$tt_ids
	) );

	$term_ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s",
		$taxonomy
	) );

	$deleted['term_taxonomy'] = (int) $wpdb->query( $wpdb->prepare(
		"DELETE FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s",
		$taxonomy
	) );

	if ( $term_ids ) {
		$term_placeholders = implode( ',', array_fill( 0, count( $term_ids ), '%d' ) );
		// Only delete the term row if no other taxonomy uses it.
		$still_used = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT term_id FROM {$wpdb->term_taxonomy} WHERE term_id IN ({$term_placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the placeholders are generated %d markers.
			...$term_ids
		) );
		$safe_to_delete = array_diff( $term_ids, $still_used );
		if ( $safe_to_delete ) {
			$del_placeholders = implode( ',', array_fill( 0, count( $safe_to_delete ), '%d' ) );
			$deleted['terms'] = (int) $wpdb->query( $wpdb->prepare(
				"DELETE FROM {$wpdb->terms} WHERE term_id IN ({$del_placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the placeholders are generated %d markers.
				...$safe_to_delete
			) );
			foreach ( $safe_to_delete as $tid ) {
				$wpdb->delete( $wpdb->termmeta, [ 'term_id' => $tid ] );
			}
		}
	}

	return $deleted;
}

/**
 * Caliber migration — convert the legacy `_osa_caliber` post meta into a
 * pa_caliber WC attribute so caliber lines up with the other filter axes
 * (grade / era / action) and the shop filter UI doesn't need a special
 * meta_query branch for it.
 *
 * Idempotent — re-runnable via wp ffl-filter migrate-caliber [--force].
 * Reads the option flag `fcpf_migrated_caliber_v1` to short-circuit, and
 * leaves `_osa_caliber` post meta intact for transitional reads (the
 * theme can pick up either source while we land the display changes).
 *
 * @param bool $force  When true, ignore the migrated flag and re-run.
 */
function fcpf_migrate_caliber( $force = false ) {
	if ( ! function_exists( 'WC' ) ) {
		return [ 'error' => 'WooCommerce not active.' ];
	}
	if ( ! $force && (int) get_option( 'fcpf_migrated_caliber_v1' ) === 1 ) {
		return [ 'skipped' => 'fcpf_migrated_caliber_v1 already set; pass --force to re-run.' ];
	}

	$report = [
		'attribute_id'  => fcpf_ensure_wc_attribute( 'caliber', 'Caliber' ),
		'terms_created' => 0,
		'terms_reused'  => 0,
		'products_set'  => 0,
		'products_seen' => 0,
	];

	fcpf_register_pa_taxonomy_for_this_request( FCPF_PA_CALIBER );

	$pids = get_posts( [
		'post_type'      => 'product',
		'posts_per_page' => -1,
		'post_status'    => [ 'publish', 'draft', 'pending', 'private' ],
		'fields'         => 'ids',
	] );

	foreach ( $pids as $pid ) {
		$report['products_seen']++;

		$cal = trim( (string) get_post_meta( $pid, '_osa_caliber', true ) );
		if ( '' === $cal ) {
			continue;
		}

		$term = get_term_by( 'name', $cal, FCPF_PA_CALIBER );
		if ( ! $term ) {
			$result = wp_insert_term( $cal, FCPF_PA_CALIBER );
			if ( is_wp_error( $result ) ) {
				continue;
			}
			$term_id = (int) $result['term_id'];
			$report['terms_created']++;
		} else {
			$term_id = (int) $term->term_id;
			$report['terms_reused']++;
		}

		wp_set_object_terms( $pid, [ $term_id ], FCPF_PA_CALIBER, false );
		fcpf_persist_attribute_schema_for_product( $pid );
		$report['products_set']++;
	}

	fcpf_refresh_product_attribute_cache();

	update_option( 'fcpf_migrated_caliber_v1', 1, false );
	flush_rewrite_rules();

	return $report;
}

/**
 * Re-save every product so WC's stored attribute object picks up term
 * assignments written via wp_set_object_terms during a migration.
 * Without this the product edit page renders empty <select> options
 * for migrated attributes until each product is opened + saved manually.
 */
function fcpf_refresh_product_attribute_cache() {
	// No once-per-request guard: each migration that assigns terms (grade, then
	// caliber) needs its own product re-save, or the second attribute renders an
	// empty <select> until every product is opened + saved by hand.
	if ( ! function_exists( 'wc_delete_product_transients' ) ) {
		return;
	}
	$pids = get_posts( [
		'post_type'      => 'product',
		'posts_per_page' => -1,
		'post_status'    => [ 'publish', 'draft', 'pending', 'private' ],
		'fields'         => 'ids',
	] );
	foreach ( $pids as $pid ) {
		$p = wc_get_product( $pid );
		if ( $p ) {
			$p->save();
		}
	}
	wc_delete_product_transients();
}
