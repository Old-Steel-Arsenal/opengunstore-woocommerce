<?php
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public, read-only catalogue filters and list views.
/**
 * Admin display enhancements for pa_condition (terms list + product edit
 * Attributes meta box) and pa_caliber (product edit two-way sync).
 *
 * @package FFL_Core_Product_Filter
 */
defined( 'ABSPATH' ) || exit;

/**
 * Memoized term_id → grade % map for pa_condition. Loaded with one
 * get_terms() + bulk update_termmeta_cache() so subsequent lookups in
 * the term_name filter hot path are O(1) array reads.
 *
 * @return array<string,int>
 */
function fcpf_grade_pct_map() {
	static $map = null;
	if ( null !== $map ) {
		return $map;
	}
	$map   = [];
	$terms = get_terms( [ 'taxonomy' => \FflCore\Catalog\Condition::TAXONOMY, 'hide_empty' => false ] );
	if ( is_wp_error( $terms ) || ! $terms ) {
		return $map;
	}
	update_termmeta_cache( wp_list_pluck( $terms, 'term_id' ) );
	foreach ( $terms as $t ) {
		$pct = (int) get_term_meta( $t->term_id, 'osa_grade_pct', true );
		if ( $pct ) {
			$map[ (string) $t->term_id ] = $pct;
		}
	}
	return $map;
}

/**
 * term_name fires for display / attribute / js contexts (never edit/db),
 * so this annotation never reaches save-path code paths.
 */
add_filter( 'term_name', 'fcpf_grade_display_name', 10, 2 );
function fcpf_grade_display_name( $name, $term ) {
	if ( ! is_admin() ) {
		return $name;
	}
	if ( ! is_object( $term ) || empty( $term->taxonomy ) || \FflCore\Catalog\Condition::TAXONOMY !== $term->taxonomy ) {
		return $name;
	}
	if ( false !== strpos( $name, '(' ) ) {
		return $name;
	}
	$map = fcpf_grade_pct_map();
	$pct = $map[ (string) $term->term_id ] ?? 0;
	if ( ! $pct ) {
		return $name;
	}
	return trim( $name ) . ' (' . $pct . '%)';
}

add_filter( 'manage_edit-pa_condition_columns', 'fcpf_grade_columns' );
function fcpf_grade_columns( $columns ) {
	$out = [];
	foreach ( $columns as $key => $label ) {
		$out[ $key ] = $label;
		if ( 'name' === $key ) {
			$out['fcpf_grade_label'] = __( 'Label', 'opengunstore' );
		}
	}
	return $out;
}

add_filter( 'manage_pa_condition_custom_column', 'fcpf_grade_column_content', 10, 3 );
function fcpf_grade_column_content( $content, $column, $term_id ) {
	if ( 'fcpf_grade_label' === $column ) {
		$label = (string) get_term_meta( $term_id, 'osa_grade_full_label', true );
		return $label ? esc_html( $label ) : '—';
	}
	return $content;
}

/**
 * Build a {term_id: field} map for a taxonomy. $field is a term property
 * name ('name', 'slug') or the special string 'meta:<key>' to read termmeta.
 *
 * @return array<string,string|int>
 */
function fcpf_term_map( $taxonomy, $field ) {
	$terms = get_terms( [ 'taxonomy' => $taxonomy, 'hide_empty' => false ] );
	if ( is_wp_error( $terms ) || ! $terms ) {
		return [];
	}
	$out      = [];
	$is_meta  = 0 === strpos( $field, 'meta:' );
	$meta_key = $is_meta ? substr( $field, 5 ) : '';
	if ( $is_meta ) {
		update_termmeta_cache( wp_list_pluck( $terms, 'term_id' ) );
	}
	foreach ( $terms as $t ) {
		$out[ (string) $t->term_id ] = $is_meta
			? get_term_meta( $t->term_id, $meta_key, true )
			: $t->{$field};
	}
	return $out;
}

add_action( 'admin_enqueue_scripts', 'fcpf_enqueue_admin_grade_display' );
function fcpf_enqueue_admin_grade_display( $hook ) {
	if ( ! in_array( $hook, [ 'post.php', 'post-new.php' ], true ) ) {
		return;
	}
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'product' !== $screen->id ) {
		return;
	}

	// term_id → value maps. Keys cast to strings so JSON encodes as a JS
	// object whose keys match HTMLOptionElement.value (which is a string).
	$pcts          = fcpf_grade_pct_map();
	$codes         = fcpf_term_map( \FflCore\Catalog\Condition::TAXONOMY, 'name' );
	$caliber_names = fcpf_term_map( 'pa_caliber',   'name' );

	$script_path = FCPF_DIR . 'assets/js/admin-grade-display.js';
	$ver         = file_exists( $script_path ) ? (string) filemtime( $script_path ) : FCPF_VERSION;

	wp_register_script(
		'fcpf-admin-grade-display',
		FCPF_URL . 'assets/js/admin-grade-display.js',
		[ 'jquery' ],
		$ver,
		true
	);
	wp_add_inline_script(
		'fcpf-admin-grade-display',
		'window.fcpfGradePcts = ' . wp_json_encode( (object) $pcts ) . ';'
			. 'window.fcpfGradeCodes = ' . wp_json_encode( (object) $codes ) . ';'
			. 'window.fcpfCaliberNames = ' . wp_json_encode( (object) $caliber_names ) . ';',
		'before'
	);
	wp_enqueue_script( 'fcpf-admin-grade-display' );
}

/**
 * Default the pa_condition terms list to "Grade % desc" on first visit so
 * the scale reads FN → P top-down. Explicit column clicks override it via
 * the ?orderby query var.
 */
add_action( 'pre_get_terms', 'fcpf_grade_pre_get_terms' );
function fcpf_grade_pre_get_terms( WP_Term_Query $query ) {
	if ( ! is_admin() ) {
		return;
	}
	// Scope strictly to the pa_condition TERM LIST TABLE (edit-tags.php). Without
	// this gate the forced meta_value_num orderby below was applied to EVERY admin
	// get_terms( pa_condition ) call — including the product-edit "Condition"
	// dropdown and the product-list grade column — leaving those queries empty
	// and the dropdown unusable.
	if ( ( $GLOBALS['pagenow'] ?? '' ) !== 'edit-tags.php'
		|| sanitize_key( wp_unslash( $_GET['taxonomy'] ?? '' ) ) !== \FflCore\Catalog\Condition::TAXONOMY ) {
		return;
	}
	$taxonomies = (array) ( $query->query_vars['taxonomy'] ?? [] );
	if ( ! in_array( \FflCore\Catalog\Condition::TAXONOMY, $taxonomies, true ) ) {
		return;
	}
	if ( isset( $_GET['orderby'] ) ) {
		return;
	}
	$query->query_vars['orderby']  = 'meta_value_num';
	$query->query_vars['meta_key'] = 'osa_grade_pct';
	$query->query_vars['order']    = 'DESC';
}
