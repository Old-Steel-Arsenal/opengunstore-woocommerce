<?php
/**
 * Condition grade helpers — global render/query functions.
 *
 * These functions were previously defined in the store's theme
 * (inc/helpers.php) and have been moved here so the data layer is owned
 * entirely by ffl-core. The theme's block renderers (grade-chip,
 * condition-scale) call these functions and resolve to these definitions
 * because plugins load before themes.
 *
 * All 4 functions are wrapped in if(!function_exists()) so the file is
 * safe to load multiple times and cannot cause a PHP "cannot redeclare"
 * fatal if stale theme code is still present during a deploy rollout.
 *
 * Taxonomy: pa_condition (FflCore\Catalog\Condition::TAXONOMY, 5-tier
 * standard). Short-code abbreviations (≤4-char "VG", "G+") are retired;
 * the full term name ("Very Good") is now the identity key.
 *
 * @package FflCore\Catalog
 */

defined( 'ABSPATH' ) || exit;

/**
 * Get the primary pa_condition term assigned to a product.
 *
 * Returns the first WP_Term from the pa_condition taxonomy or null when
 * the product has no condition assigned.
 *
 * @param int $product_id  Post ID; defaults to get_the_ID() in the loop.
 * @return WP_Term|null
 */
if ( ! function_exists( 'osa_get_product_grade' ) ) {
	function osa_get_product_grade( $product_id = 0 ) {
		$product_id = $product_id ?: get_the_ID();
		$terms      = get_the_terms( $product_id, \FflCore\Catalog\Condition::TAXONOMY );
		if ( ! $terms || is_wp_error( $terms ) ) {
			return null;
		}
		return $terms[0];
	}
}

/**
 * Return all pa_condition terms sorted by osa_grade_order ascending
 * (0 = best, 4 = lowest). Memoized per request.
 *
 * @return WP_Term[]
 */
if ( ! function_exists( 'osa_grade_terms_ordered' ) ) {
	function osa_grade_terms_ordered() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$terms = get_terms(
			[
				'taxonomy'   => \FflCore\Catalog\Condition::TAXONOMY,
				'hide_empty' => false,
			]
		);
		if ( is_wp_error( $terms ) || ! $terms ) {
			// Do NOT memoize an empty/error result. This function can be called
			// early in a request — e.g. on admin product screens before the
			// pa_condition taxonomy is registered on `init` — and caching [] here
			// would poison every later call (notably the Catalog Details
			// Condition dropdown, which then renders with no options). Returning
			// without setting $cache lets a later call re-query once the taxonomy
			// exists.
			return [];
		}
		// Prime termmeta in one pass to avoid a query per term inside usort.
		update_termmeta_cache( wp_list_pluck( $terms, 'term_id' ) );
		usort(
			$terms,
			static function ( $a, $b ) {
				$oa = (int) get_term_meta( $a->term_id, 'osa_grade_order', true );
				$ob = (int) get_term_meta( $b->term_id, 'osa_grade_order', true );
				return $oa <=> $ob;
			}
		);
		$cache = $terms;
		return $cache;
	}
}

/**
 * Return a lookup map of all condition terms, keyed by uppercase term name
 * (e.g. 'VERY GOOD' => [ 'term' => WP_Term, 'pct' => 67, 'label' => 'Very Good' ]).
 *
 * Memoized per request so rendering a grid of cards pays one query,
 * not one per card.
 *
 * @return array<string, array{term: WP_Term, pct: int, label: string}>
 */
if ( ! function_exists( 'osa_grade_info_map' ) ) {
	function osa_grade_info_map() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$map = [];
		foreach ( osa_grade_terms_ordered() as $term ) {
			$map[ strtoupper( $term->name ) ] = [
				'term'  => $term,
				'pct'   => (int) get_term_meta( $term->term_id, 'osa_grade_pct', true ),
				'label' => (string) get_term_meta( $term->term_id, 'osa_grade_full_label', true ),
			];
		}
		// Don't memoize an empty map — terms may not be queryable yet this early in
		// the request (see osa_grade_terms_ordered); caching [] would poison every
		// later grade-chip lookup. Only cache once we actually have terms.
		if ( ! empty( $map ) ) {
			$cache = $map;
		}
		return $map;
	}
}

/**
 * Render a condition grade chip from a term name (e.g. 'Excellent').
 *
 * Short-code abbreviations (≤4-char "VG", "G+") are retired. The $code
 * parameter accepts the full term name; it is uppercased for the
 * osa_grade_info_map() lookup.
 *
 * Visual hierarchy:
 *   sm  — percentage only ("82%")
 *   md  — percentage + full label ("82% · Excellent")
 *   lg  — stacked: percentage / FULL LABEL
 *
 * @param string $code     Condition term name (e.g. 'Excellent', 'Very Good').
 * @param string $size     sm | md | lg.
 * @param bool   $overlay  When true, position the chip absolutely over the image.
 * @return string  HTML string; empty string if $code is blank.
 */
if ( ! function_exists( 'osa_grade_chip' ) ) {
	function osa_grade_chip( $code, $size = 'sm', $overlay = false ) {
		$code = strtoupper( trim( (string) $code ) );
		if ( '' === $code ) {
			return '';
		}

		$info       = osa_grade_info_map()[ $code ] ?? null;
		$pct        = $info ? $info['pct']   : 0;
		$full_label = $info ? $info['label'] : ucwords( strtolower( $code ) );

		$class = 'osa-grade-chip osa-grade-chip--' . sanitize_html_class( $size );
		if ( $overlay ) {
			$class .= ' osa-grade-chip--overlay';
		}

		switch ( $size ) {
			case 'lg':
				$body = sprintf(
					'<span class="osa-grade-chip__pct">%d%%</span><span class="osa-grade-chip__name">%s</span>',
					$pct,
					esc_html( strtoupper( $full_label ) )
				);
				break;
			case 'md':
				// Full label replaces the retired short code ("VG" → "Excellent").
				$body = sprintf(
					'<span class="osa-grade-chip__pct">%d%%</span><span class="osa-grade-chip__sep">·</span><span class="osa-grade-chip__label">%s</span>',
					$pct,
					esc_html( $full_label )
				);
				break;
			case 'sm':
			default:
				$body = $pct
					? sprintf( '<span class="osa-grade-chip__pct">%d%%</span>', $pct )
					: esc_html( $full_label );
				break;
		}

		$title = $full_label
			? sprintf( '%s · %d%% original finish', $full_label, $pct )
			: ucwords( strtolower( $code ) );

		return sprintf(
			'<span class="%s" title="%s">%s</span>',
			esc_attr( $class ),
			esc_attr( $title ),
			$body
		);
	}
}
