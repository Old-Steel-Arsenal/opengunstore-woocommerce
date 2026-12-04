<?php
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public, read-only catalogue filters and list views.
/**
 * Server-render: fcpf/product-filter-sidebar
 *
 * Emits the filter form (one section per enabled axis). Class names follow the
 * "osa-filter-*" / "osa-price-slider" contract that the store
 * theme styles. If the theme is swapped out the form still functions,
 * it just renders unstyled.
 *
 * @package FFL_Core_Product_Filter
 */
defined( 'ABSPATH' ) || exit;

if ( ! fcpf_is_enabled() ) {
	return;
}
$visible = fcpf_visible_sections();

// Checked values per axis. Built for every axis, not just the taxonomy ones:
// the In Stock axis is a checkbox too (value "1"), it just has no taxonomy.
$current = [];
foreach ( fcpf_axes() as $param => $axis ) {
	$current[ $param ] = fcpf_normalize_param_values( $_GET[ $param ] ?? '' );
}
// In Stock is on unless the request turned it off (fcpf_instock_requested).
$current[ FCPF_AXIS_IN_STOCK ] = fcpf_instock_requested() ? [ '1' ] : [];

// Category scope (fcpf_cat_scope): the current category's subtree, or on a
// leaf its siblings with the current one pre-checked. The form submits to the
// scope root's page — the current category normally, the parent on a leaf —
// so filtering stays on /product-category/…/; /shop/ and other pages submit
// to the shop as before.
//
// Sibling mode is only safe when the pre-checked filter_cat[]=<current> is
// actually rendered: that checkbox is what pins the parent-page results back
// to the current category. So it needs a visible product_cat axis
// ($cat_param); with that axis disabled or deleted the page keeps its own
// scope and submits to itself (the archive term does the pinning).
$cat_param = null;
foreach ( fcpf_axes() as $param => $axis ) {
	if ( 'product_cat' === $axis['taxonomy'] && in_array( $param, $visible, true ) ) {
		$cat_param = $param;
		break;
	}
}
$cat_terms  = null;
$cat_scope  = [ 'root' => 0, 'implied' => '' ];
$action_url = fcpf_archive_base_url();
if ( null !== $cat_param && is_tax( 'product_cat' ) ) {
	$cat_terms = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false ] );
	$cat_scope = fcpf_cat_scope( $cat_terms, (int) get_queried_object_id() );
	if ( '' !== $cat_scope['implied'] ) {
		$action_url = fcpf_archive_base_url( $cat_scope['root'] );
		if ( ! in_array( $cat_scope['implied'], $current[ $cat_param ], true ) ) {
			$current[ $cat_param ][] = $cat_scope['implied'];
		}
	}
}

$bounds  = fcpf_price_bounds();
$cur_min = isset( $_GET['min_price'] ) ? (int) $_GET['min_price'] : (int) $bounds['min'];
$cur_max = isset( $_GET['max_price'] ) ? (int) $_GET['max_price'] : (int) $bounds['max'];
// Clamp to the catalog bounds (and keep min <= max) so a hostile/stale URL can't
// render an off-track slider or contradictory ARIA values.
$cur_min = min( max( $cur_min, (int) $bounds['min'] ), (int) $bounds['max'] );
$cur_max = min( max( $cur_max, (int) $bounds['min'] ), (int) $bounds['max'] );
if ( $cur_min > $cur_max ) {
	$cur_min = (int) $bounds['min'];
	$cur_max = (int) $bounds['max'];
}

$orderby = isset( $_GET['orderby'] ) ? sanitize_text_field( wp_unslash( $_GET['orderby'] ) ) : '';
// Preserve the sort direction too — without it, toggling a filter drops ?order=
// and the grade sort silently reverts to its default direction.
$order   = isset( $_GET['order'] ) ? ( 'asc' === strtolower( (string) wp_unslash( $_GET['order'] ) ) ? 'asc' : 'desc' ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared against a literal.

$render_section = function ( string $label, string $param, array $items ) use ( $current, $visible, $cat_param, $cat_scope ): void {
	if ( ! $items || ! in_array( $param, $visible, true ) ) {
		return;
	}
	echo '<div class="osa-filter-section">';
	printf(
		'<h3 class="osa-filter-section__heading osa-mono-caps">%s</h3>',
		esc_html( $label )
	);
	echo '<ul class="osa-filter-list">';
	$checked_set = array_map( 'strval', $current[ $param ] );
	foreach ( $items as $item ) {
		$value   = (string) $item['value'];
		$checked = in_array( $value, $checked_set, true );
		// Category tree rows (fcpf_term_tree_items) carry a depth: indent the row.
		$depth = (int) ( $item['depth'] ?? 0 );
		echo $depth > 0 ? '<li style="padding-left:' . absint( 14 * $depth ) . 'px">' : '<li>';
		// The pre-checked current category on a leaf page is the page, not a
		// filter: data-fcpf-implied lets the theme leave it out of "Filters (n)".
		$implied = $param === $cat_param && '' !== $cat_scope['implied'] && $value === $cat_scope['implied'];
		printf(
			'<label class="osa-filter-checkbox%6$s">'
			. '<input type="checkbox" name="%1$s[]" value="%2$s"%3$s%7$s>'
			. '<span class="osa-filter-checkbox__box" aria-hidden="true"></span>'
			. '<span class="osa-filter-checkbox__name">%4$s</span>'
			. '<span class="osa-filter-count">%5$d</span>'
			. '</label>',
			esc_attr( $param ),
			esc_attr( $value ),
			$checked ? ' checked' : '',
			esc_html( $item['label'] ),
			(int) $item['count'],
			$checked ? ' is-checked' : '',
			$implied ? ' data-fcpf-implied' : ''
		);
		echo '</li>';
	}
	echo '</ul></div>';
};

// Query every term (hide_empty => false) then drop count == 0 in PHP, so the
// visibility decision uses the exact count each row renders. Empty caliber
// shells and 0-count categories (Handgun/Uncategorized/Other Firearm) are
// filtered out by fcpf_term_filter_items(). Taxonomy axes only — the price
// axis renders separately below and is unaffected.
//
// product_cat renders as an indented tree (fcpf_term_tree_items) scoped by
// $cat_scope above; elsewhere the whole tree. Checked values stay listed even
// outside the scope so they can be unticked.
$tax_items = function ( string $taxonomy, string $param ) use ( $current, $cat_terms, $cat_scope ): array {
	$terms = ( 'product_cat' === $taxonomy && null !== $cat_terms ) ? $cat_terms : get_terms( [
		'taxonomy'   => $taxonomy,
		'hide_empty' => false,
	] );
	if ( 'product_cat' === $taxonomy ) {
		return fcpf_term_tree_items( $terms, $cat_scope['root'], $current[ $param ] ?? [] );
	}
	return fcpf_term_filter_items( $terms );
};

$wrapper = function_exists( 'get_block_wrapper_attributes' )
	? get_block_wrapper_attributes( [ 'class' => 'osa-filter-sidebar' ] )
	: 'class="osa-filter-sidebar"';
?>
<aside <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WP API returns escaped HTML. ?>>
	<form
		class="osa-filter-form"
		action="<?php echo esc_url( $action_url ); ?>"
		method="get"
		data-fcpf-filter
	>
		<?php if ( $orderby ) : ?>
			<input type="hidden" name="orderby" value="<?php echo esc_attr( $orderby ); ?>">
		<?php endif; ?>
		<?php if ( $order ) : ?>
			<input type="hidden" name="order" value="<?php echo esc_attr( $order ); ?>">
		<?php endif; ?>

		<?php
		foreach ( fcpf_axes() as $param => $axis ) {
			if ( FCPF_AXIS_IN_STOCK === $param ) {
				// Single-checkbox axis; same row markup as a term row. An empty
				// item list (axis unusable) hides the section. The hidden 0 comes
				// first: ticked, the checkbox's filter_instock[]=1 replaces it;
				// unticked, the 0 turns the default-on filter off.
				$instock_items = fcpf_instock_items();
				if ( $instock_items && in_array( $param, $visible, true ) ) {
					printf( '<input type="hidden" name="%s" value="0">', esc_attr( $param ) );
				}
				$render_section( $axis['label'], $param, $instock_items );
				continue;
			}
			if ( null === $axis['taxonomy'] || ! in_array( $param, $visible, true ) ) {
				continue; // price (non-taxonomy) renders below; hidden axes skip the term query.
			}
			$render_section( $axis['label'], $param, $tax_items( $axis['taxonomy'], $param ) );
		}
		?>

		<?php if ( in_array( 'price', $visible, true ) ) : ?>
		<div class="osa-filter-section osa-filter-section--price">
			<h3 class="osa-filter-section__heading osa-mono-caps">Price</h3>
			<div
				class="osa-price-slider"
				data-fcpf-price
				data-min="<?php echo (int) $bounds['min']; ?>"
				data-max="<?php echo (int) $bounds['max']; ?>"
			>
				<div class="osa-price-slider__track" data-fcpf-price-track>
					<div class="osa-price-slider__fill" data-fcpf-price-fill></div>
					<button
						type="button"
						class="osa-price-slider__handle osa-price-slider__handle--min"
						data-fcpf-price-handle="min"
						aria-label="<?php esc_attr_e( 'Minimum price', 'opengunstore' ); ?>"
						aria-valuemin="<?php echo (int) $bounds['min']; ?>"
						aria-valuemax="<?php echo (int) $bounds['max']; ?>"
						aria-valuenow="<?php echo (int) $cur_min; ?>"
					></button>
					<button
						type="button"
						class="osa-price-slider__handle osa-price-slider__handle--max"
						data-fcpf-price-handle="max"
						aria-label="<?php esc_attr_e( 'Maximum price', 'opengunstore' ); ?>"
						aria-valuemin="<?php echo (int) $bounds['min']; ?>"
						aria-valuemax="<?php echo (int) $bounds['max']; ?>"
						aria-valuenow="<?php echo (int) $cur_max; ?>"
					></button>
				</div>
				<div class="osa-price-slider__labels">
					<span data-fcpf-price-label="min">$<?php echo esc_html( number_format( $cur_min ) ); ?></span>
					<span data-fcpf-price-label="max">$<?php echo esc_html( number_format( $cur_max ) ); ?></span>
				</div>
				<input
					type="hidden"
					name="min_price"
					value="<?php echo (int) $cur_min; ?>"
					data-fcpf-price-input="min"
				>
				<input
					type="hidden"
					name="max_price"
					value="<?php echo (int) $cur_max; ?>"
					data-fcpf-price-input="max"
				>
				<noscript>
					<div class="osa-price-slider__nojs">
						<label>Min $<input type="number" name="min_price" value="<?php echo (int) $cur_min; ?>" min="<?php echo (int) $bounds['min']; ?>" max="<?php echo (int) $bounds['max']; ?>"></label>
						<label>Max $<input type="number" name="max_price" value="<?php echo (int) $cur_max; ?>" min="<?php echo (int) $bounds['min']; ?>" max="<?php echo (int) $bounds['max']; ?>"></label>
					</div>
				</noscript>
			</div>
		</div>
		<?php endif; ?>

		<noscript>
			<button type="submit" class="osa-filter-form__submit">Apply Filters</button>
		</noscript>
	</form>
</aside>
