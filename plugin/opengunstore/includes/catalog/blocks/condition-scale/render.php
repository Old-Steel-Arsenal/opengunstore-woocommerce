<?php
/**
 * Condition Scale — the 5-tier condition standard.
 *
 * Renders the full condition grid with the active grade highlighted (and
 * nothing at all when the product has no grade) and
 * percentage band ranges (osa_grade_pct_min / osa_grade_pct_max) visible
 * in the title attribute of each cell.
 *
 * @var array    $attributes
 * @var string   $content
 * @var WP_Block $block
 *
 * @package FflCore\Catalog
 */
defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'osa_grade_terms_ordered' ) ) {
	return;
}

$attr      = isset( $attributes['active'] ) ? (string) $attributes['active'] : '';
$term_name = null;
if ( '' === trim( $attr ) && isset( $block->context['postId'] ) && function_exists( 'osa_get_product_grade' ) ) {
	$term = osa_get_product_grade( (int) $block->context['postId'] );
	if ( $term ) {
		$term_name = $term->name;
	}
}

$active = \FflCore\Catalog\Condition::resolve_active_grade( $attr, $term_name );

// Ungraded product → no scale at all. An all-unhighlighted 5-tier grid would
// read as a rating the item never got (and a bare scale is meaningless).
if ( '' === $active ) {
	return;
}

$terms = osa_grade_terms_ordered();
if ( empty( $terms ) ) {
	return;
}

// Pass the block class INTO get_block_wrapper_attributes so the element carries a
// single, merged class attribute (a hardcoded class="…" before it would emit a
// second class attribute that the browser ignores, dropping the wrapper classes).
echo '<div ' . get_block_wrapper_attributes( array( 'class' => 'osa-condition-scale' ) ) . '>';
// "Condition · <short name> Standard" when the store has a short name.
$osa_scale_store = class_exists( '\FflCore\StoreIdentity' ) ? \FflCore\StoreIdentity::short_name() : '';
echo '<div class="osa-condition-scale__title">' . esc_html( '' !== $osa_scale_store ? 'Condition · ' . $osa_scale_store . ' Standard' : 'Condition Standard' ) . '</div>';
echo '<div class="osa-condition-scale__grid">';

foreach ( $terms as $term ) {
	$code       = strtoupper( $term->name );
	$full_label = (string) get_term_meta( $term->term_id, 'osa_grade_full_label', true );
	$pct_min    = (int) get_term_meta( $term->term_id, 'osa_grade_pct_min', true );
	$pct_max    = (int) get_term_meta( $term->term_id, 'osa_grade_pct_max', true );
	$is_active  = ( $code === $active );
	$active_cls = $is_active ? ' osa-condition-scale__cell--active' : '';

	// Band label shown in the cell: high→low range "100–90%", and "<40%" for the
	// open-ended lowest band (per the condition standard). This is the whole
	// point of the scale, so it's always visible — not gated on showFinishPct.
	$band_label = ( 0 === $pct_min )
		? sprintf( '<%d%%', $pct_max + 1 )
		: sprintf( '%d–%d%%', $pct_max, $pct_min );

	$title_attr = sprintf( '%s · %s original finish', $full_label ?: $code, $band_label );

	$band_html  = sprintf(
		'<span class="osa-condition-scale__cell-pct">%s</span>',
		esc_html( $band_label )
	);
	$body_class = $is_active ? 'osa-condition-scale__cell-label' : 'osa-condition-scale__cell-code';
	$body_text  = strtoupper( $full_label ?: $code );

	printf(
		'<div class="osa-condition-scale__cell%1$s" title="%2$s">%3$s<span class="%4$s">%5$s</span></div>',
		esc_attr( $active_cls ),
		esc_attr( $title_attr ),
		$band_html, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html() above.
		esc_attr( $body_class ),
		esc_html( $body_text )
	);
}

echo '</div>';
echo '<div class="osa-condition-scale__legend"><span>New</span><span>Well Used</span></div>';
echo '</div>';
