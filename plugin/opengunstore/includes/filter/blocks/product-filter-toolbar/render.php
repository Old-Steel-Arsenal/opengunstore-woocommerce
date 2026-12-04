<?php
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public, read-only catalogue filters and list views.
/**
 * Server-render: fcpf/product-filter-toolbar
 *
 * Renders "Showing X of Y · Filtered: <chips|ALL>" on the left and a
 * row of sort links on the right (Newest, Price ↓, Price ↑, Grade).
 *
 * The block reads $wp_query->found_posts for the filtered count and
 * wp_count_posts() for the catalog total, so the numbers reflect the
 * filters applied by inc/query.php on the same request.
 *
 * @package FFL_Core_Product_Filter
 */
defined( 'ABSPATH' ) || exit;

if ( ! fcpf_is_enabled() ) {
	return;
}

global $wp_query;

$total_pub = wp_count_posts( 'product' );
$total     = $total_pub ? (int) $total_pub->publish : 0;
$shown     = isset( $wp_query->found_posts ) ? (int) $wp_query->found_posts : $total;

$chips = fcpf_active_chips();
$qs    = $_GET;
$base  = fcpf_archive_base_url();

$cur_orderby = isset( $qs['orderby'] ) ? sanitize_key( $qs['orderby'] ) : '';
$cur_order   = isset( $qs['order'] )   ? strtoupper( sanitize_key( $qs['order'] ) ) : '';

// A bare /shop/ URL sorts newest-first (fcpf_default_catalog_orderby), so the
// Newest link must render active even though no ?orderby is present. Not on
// search results: WC sorts those by relevance before consulting the default.
if ( '' === $cur_orderby && ! is_search() ) {
	$cur_orderby = 'date-desc';
}

/*
 * Build a sort link.
 *
 * WooCommerce's WC_Query::get_catalog_ordering_args() reads $_GET['orderby']
 * DIRECTLY and derives the direction ONLY from a "-desc" suffix — it never looks
 * at a separate ?order=. So the WC/WP-native axes (date, price, title) must encode
 * direction in the orderby token itself ("price-desc"); passing $order = null below
 * does exactly that and omits ?order= entirely.
 *
 * "grade" is a custom meta sort handled by includes/filter/query.php, which DOES read
 * ?order= (at priority 20, after WC) — so grade links still pass an explicit $order.
 */
$sort_link = static function ( $label, $orderby, $order = null ) use ( $qs, $base, $cur_orderby, $cur_order ) {
	$new            = $qs;
	$new['orderby'] = $orderby;
	if ( null === $order ) {
		unset( $new['order'] );
	} else {
		$new['order'] = strtolower( $order );
	}
	unset( $new['paged'] );
	$url       = add_query_arg( $new, $base );
	$is_active = ( $cur_orderby === $orderby )
		&& ( null === $order ? ( '' === $cur_order ) : ( $cur_order === strtoupper( $order ) ) );
	printf(
		'<a class="osa-filter-sort__link%3$s" href="%1$s">%2$s</a>',
		esc_url( $url ),
		esc_html( $label ),
		$is_active ? ' is-active' : ''
	);
};

$wrapper = function_exists( 'get_block_wrapper_attributes' )
	? get_block_wrapper_attributes( [ 'class' => 'osa-filter-toolbar' ] )
	: 'class="osa-filter-toolbar"';
?>
<div <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
	<div class="osa-filter-toolbar__left osa-mono-caps">
		<span class="osa-filter-toolbar__count">
			<?php
			printf(
				/* translators: 1: filtered count 2: total catalog count */
				esc_html__( 'Showing %1$s of %2$s', 'opengunstore' ),
				'<strong>' . (int) $shown . '</strong>',
				'<strong>' . (int) $total . '</strong>'
			);
			?>
		</span>
		<span class="osa-filter-toolbar__sep" aria-hidden="true">·</span>
		<span class="osa-filter-toolbar__chips">
			<?php if ( ! $chips ) : ?>
				<span class="osa-filter-toolbar__chips-empty">
					<?php esc_html_e( 'Filtered: ALL', 'opengunstore' ); ?>
				</span>
			<?php else : ?>
				<span class="osa-filter-toolbar__chips-label">
					<?php esc_html_e( 'Filtered:', 'opengunstore' ); ?>
				</span>
				<?php foreach ( $chips as $chip ) : ?>
					<a class="osa-filter-chip" href="<?php echo esc_url( $chip['remove_url'] ); ?>" aria-label="<?php
						printf(
							/* translators: %s: filter chip label, e.g. "Caliber · 9mm" */
							esc_attr__( 'Remove filter %s', 'opengunstore' ),
							esc_attr( $chip['label'] )
						);
					?>">
						<span class="osa-filter-chip__label"><?php echo esc_html( $chip['label'] ); ?></span>
						<span class="osa-filter-chip__close" aria-hidden="true">×</span>
					</a>
				<?php endforeach; ?>
			<?php endif; ?>
		</span>
	</div>

	<div class="osa-filter-toolbar__right osa-mono-caps">
		<span class="osa-filter-toolbar__sort-label"><?php esc_html_e( 'Sort:', 'opengunstore' ); ?></span>
		<?php $sort_link( __( 'Newest',  'opengunstore' ), 'date-desc'  ); ?>
		<?php $sort_link( __( 'Price ↓', 'opengunstore' ), 'price-desc' ); ?>
		<?php $sort_link( __( 'Price ↑', 'opengunstore' ), 'price'      ); ?>
		<?php $sort_link( __( 'A–Z',     'opengunstore' ), 'title'      ); ?>
		<?php $sort_link( __( 'Grade ↓', 'opengunstore' ), 'grade', 'DESC' ); ?>
		<?php $sort_link( __( 'Grade ↑', 'opengunstore' ), 'grade', 'ASC'  ); ?>
	</div>
</div>
