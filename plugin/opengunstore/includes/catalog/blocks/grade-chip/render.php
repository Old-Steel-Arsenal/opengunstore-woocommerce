<?php
/**
 * Grade Chip — renders a single condition grade pill.
 *
 * @var array    $attributes
 * @var string   $content
 * @var WP_Block $block
 *
 * @package FflCore\Catalog
 */
defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'osa_grade_chip' ) ) {
	return;
}

$grade = isset( $attributes['grade'] ) ? trim( $attributes['grade'] ) : '';

if ( '' === $grade && isset( $block->context['postId'] ) ) {
	$term = function_exists( 'osa_get_product_grade' )
		? osa_get_product_grade( (int) $block->context['postId'] )
		: null;
	if ( $term ) {
		$grade = $term->name;
	}
}

if ( '' === $grade ) {
	return;
}

echo osa_grade_chip( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper escapes what it interpolates.
	$grade,
	$attributes['size']    ?? 'sm',
	! empty( $attributes['overlay'] )
);
