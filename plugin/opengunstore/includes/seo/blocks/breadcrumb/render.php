<?php
/**
 * SEO Breadcrumb — accessible breadcrumb nav + BreadcrumbList JSON-LD.
 *
 * Builds a context-aware breadcrumb trail for the current request and renders:
 *  1. An accessible <nav class="osa-breadcrumb"> ordered list.
 *  2. A <script type="application/ld+json"> BreadcrumbList block.
 *
 * @var array    $attributes
 * @var string   $content
 * @var WP_Block $block
 *
 * @package FflCore\SEO
 */
defined( 'ABSPATH' ) || exit;

/**
 * Build the breadcrumb trail as an array of ['name' => string, 'url' => string|''].
 * The last entry's url is intentionally empty (current page — no self-link).
 *
 * @return array<int, array{name: string, url: string}>
 */
$trail = [];

// 1. Home is always first.
$trail[] = [ 'name' => __( 'Home', 'opengunstore' ), 'url' => home_url( '/' ) ];

if ( function_exists( 'is_product' ) && ( is_product() || is_singular( 'product' ) ) ) {
	// WooCommerce product: primary category → product title.
	$post_id = get_queried_object_id();
	$terms   = function_exists( 'get_the_terms' ) ? get_the_terms( $post_id, 'product_cat' ) : false;
	if ( ! empty( $terms ) && ! is_wp_error( $terms ) ) {
		$cat     = reset( $terms );
		$cat_url = function_exists( 'get_term_link' ) ? get_term_link( $cat ) : '';
		if ( ! is_wp_error( $cat_url ) ) {
			$trail[] = [ 'name' => $cat->name, 'url' => (string) $cat_url ];
		}
	}
	$trail[] = [ 'name' => get_the_title( $post_id ), 'url' => '' ];

} elseif ( is_singular() ) {
	// Page / post: walk ancestors from root → current.
	$post_id   = get_queried_object_id();
	$ancestors = array_reverse( get_post_ancestors( $post_id ) );
	foreach ( $ancestors as $ancestor_id ) {
		$trail[] = [ 'name' => get_the_title( $ancestor_id ), 'url' => (string) get_permalink( $ancestor_id ) ];
	}
	$trail[] = [ 'name' => get_the_title( $post_id ), 'url' => '' ];

} elseif ( is_tax() || is_category() || is_tag() ) {
	// Taxonomy / term archive.
	$term    = get_queried_object();
	$term_url = function_exists( 'get_term_link' ) ? get_term_link( $term ) : '';
	if ( $term instanceof WP_Term && ! is_wp_error( $term_url ) ) {
		$trail[] = [ 'name' => $term->name, 'url' => '' ];
	}
} elseif ( function_exists( 'is_shop' ) && is_shop() ) {
	// WooCommerce shop archive.
	$shop_id  = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'shop' ) : 0;
	$shop_url = $shop_id > 0 ? (string) get_permalink( $shop_id ) : home_url( '/shop/' );
	$trail[]  = [ 'name' => __( 'Shop', 'opengunstore' ), 'url' => '' ];
	// Correct: shop is the current page so no url.
	unset( $shop_url, $shop_id ); // suppress unused-variable noise
} else {
	// Fallback: document title as final segment.
	$doc_title = function_exists( 'wp_get_document_title' ) ? wp_get_document_title() : '';
	if ( '' !== $doc_title ) {
		$trail[] = [ 'name' => $doc_title, 'url' => '' ];
	}
}

// If we have fewer than 2 entries (e.g. on the front page), render nothing.
if ( count( $trail ) < 2 ) {
	return;
}

// ── Markup ────────────────────────────────────────────────────────────────── //

$items_html = '';
$last_index = count( $trail ) - 1;

foreach ( $trail as $index => $crumb ) {
	$name = esc_html( $crumb['name'] );
	if ( $index < $last_index ) {
		$items_html .= sprintf(
			'<li><a href="%s">%s</a></li>',
			esc_url( $crumb['url'] ),
			$name
		);
	} else {
		$items_html .= sprintf(
			'<li><span aria-current="page">%s</span></li>',
			$name
		);
	}
}

$nav_html = sprintf(
	'<nav class="osa-breadcrumb" aria-label="%s"><ol>%s</ol></nav>',
	esc_attr__( 'Breadcrumb', 'opengunstore' ),
	$items_html
);

// ── JSON-LD ───────────────────────────────────────────────────────────────── //

$list_items = [];
foreach ( $trail as $index => $crumb ) {
	$entry = [
		'@type'    => 'ListItem',
		'position' => $index + 1,
		'name'     => $crumb['name'],
	];
	// Omit 'item' (URL) for the last/current crumb per schema.org best practice.
	if ( $index < $last_index && '' !== $crumb['url'] ) {
		$entry['item'] = $crumb['url'];
	}
	$list_items[] = $entry;
}

$schema = [
	'@context'        => 'https://schema.org',
	'@type'           => 'BreadcrumbList',
	'itemListElement' => $list_items,
];

$json_ld = sprintf(
	'<script type="application/ld+json">%s</script>',
	wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
);

echo $nav_html . "\n" . $json_ld . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both are built from escaped parts.
