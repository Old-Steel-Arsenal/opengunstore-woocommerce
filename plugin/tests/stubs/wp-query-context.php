<?php
/**
 * WP query-context stubs, shared by the SEO unit tests.
 *
 * WHY THIS FILE EXISTS RATHER THAN A BLOCK IN EACH TEST:
 * PHPUnit shares one process across the suite, so a `function_exists()`-guarded
 * stub block is really "whichever file PHPUnit loads first wins". That is safe
 * only while every declaring file guards on the SAME symbol. It stopped being
 * safe when a second SEO test needed `is_singular()`: BreadcrumbJsonLdTest
 * guarded its whole block on `osa_bc_state`, the newer file guarded on
 * `is_singular` itself, and the two only coexisted because path-sort happens to
 * load `Breadcrumb…` before `Redirects…`. Renaming either file — or PHPUnit
 * ordering differently — produced a hard `Cannot redeclare is_singular()`.
 *
 * Loading them from tests/bootstrap.php removes the ordering dependency: these
 * are defined before any test file is read, so every guarded block downstream
 * simply skips.
 *
 * Scenario state lives in $GLOBALS['osa_bc'] so each test stages its own
 * request context; tests are expected to unset it in setUp/tearDown.
 *
 * @package FflCore\Tests
 */

if ( ! function_exists( 'osa_bc_state' ) ) {
	function osa_bc_state(): array {
		return $GLOBALS['osa_bc'] ?? array();
	}
	function esc_attr__( $t, $d = null ) { return (string) $t; }
	function is_product() { return ! empty( osa_bc_state()['is_product'] ); }
	function is_singular( $type = null ) { return ! empty( osa_bc_state()['is_singular'] ); }
	function is_tax() { return ! empty( osa_bc_state()['is_tax'] ); }
	function is_category() { return false; }
	function is_tag() { return false; }
	function is_shop() { return ! empty( osa_bc_state()['is_shop'] ); }
	function wc_get_page_id( $p ) { return 0; }
	function get_queried_object_id() { return (int) ( osa_bc_state()['queried_id'] ?? 0 ); }
	function get_queried_object() { return osa_bc_state()['queried_object'] ?? null; }
	function get_the_terms( $id, $tax ) { return osa_bc_state()['terms'] ?? false; }
	// term_links (id => url) lets a test tell categories apart; term_link is the catch-all.
	function get_term_link( $term, $taxonomy = '' ) {
		$id = (int) ( is_object( $term ) ? ( $term->term_id ?? 0 ) : $term );
		return osa_bc_state()['term_links'][ $id ] ?? osa_bc_state()['term_link'] ?? 'https://example.test/product-category/rifle/';
	}
	function get_the_title( $id = 0 ) { return (string) ( osa_bc_state()['title'] ?? '' ); }
	function get_post_ancestors( $id ) { return osa_bc_state()['ancestors'] ?? array(); }
	/**
	 * Real get_permalink() reads BOTH the status and the slug off the post it is
	 * handed: a draft degrades to `?p=ID`, and a trashed post's slug has already
	 * been renamed to `…__trashed` in the database before transition_post_status
	 * fires (measured on WP 6.x + WC 10.9.4, not assumed).
	 *
	 * The stub therefore keys an OBJECT on "status:post_name", which is what
	 * makes it able to fail: an implementation that flips post_status back to
	 * publish but leaves the trashed slug alone gets a DIFFERENT, wrong URL out
	 * of it rather than the right one. An earlier version of this stub keyed on
	 * "status:id" and passed exactly that broken implementation.
	 */
	function get_permalink( $post = 0 ) {
		$links = osa_bc_state()['permalinks'] ?? array();
		if ( is_object( $post ) ) {
			$key = ( $post->post_status ?? '' ) . ':' . ( $post->post_name ?? '' );
			return (string) ( $links[ $key ] ?? '' );
		}
		return (string) ( $links[ $post ] ?? '' );
	}
	function wp_get_document_title() { return (string) ( osa_bc_state()['doc_title'] ?? '' ); }

	// Added for the posts-page canonical (G15). is_home() is the blog index;
	// is_front_page() is the site root — they are BOTH true when the blog is the
	// front page, which is exactly the case the canonical branch must not claim.
	function is_home() { return ! empty( osa_bc_state()['is_home'] ); }
	function is_front_page() { return ! empty( osa_bc_state()['is_front_page'] ); }
	function get_query_var( $var, $default = '' ) { return osa_bc_state()['query_vars'][ $var ] ?? $default; }
	function is_post_type_archive( $types = '' ) { return ! empty( osa_bc_state()['is_post_type_archive'] ); }
	function is_author() { return ! empty( osa_bc_state()['is_author'] ); }

	// Added for the /shop/ title (ffl-core 0.19.1): product search must not take
	// the shop template, and %title% on the shop is the post-type archive title.
	function is_search() { return ! empty( osa_bc_state()['is_search'] ); }
	function post_type_archive_title( $prefix = '', $display = true ) { return (string) ( osa_bc_state()['archive_title'] ?? '' ); }

	// Added so Schema::org() can be RENDERED in a test rather than only having
	// its pure helpers exercised — the GunStore node now goes out on every page,
	// and "how many of it are on this page" is not a question a pure function
	// can answer.
	function get_bloginfo( $show = '', $filter = 'raw' ) { return (string) ( osa_bc_state()['bloginfo'][ $show ] ?? '' ); }
	function get_theme_mod( $name, $default_value = false ) { return osa_bc_state()['theme_mods'][ $name ] ?? $default_value; }
	function wp_get_attachment_image_url( $id, $size = 'thumbnail', $icon = false ) {
		return osa_bc_state()['attachments'][ (int) $id ]['url'] ?? false;
	}
	function wp_get_attachment_image_src( $id, $size = 'thumbnail', $icon = false ) {
		$a = osa_bc_state()['attachments'][ (int) $id ] ?? null;
		return $a ? array( $a['url'], $a['width'] ?? 1200, $a['height'] ?? 630 ) : false;
	}
	function get_post_type_archive_link( $type ) { return osa_bc_state()['post_type_archive_link'] ?? false; }

	// Added for the redirect live-page guard: the pair it reads off the queried
	// object. Same bag, same semantics as the rest — `false` when unset, which is
	// what WordPress itself returns for an unknown post.
	function get_post_type( $post = null ) { return osa_bc_state()['post_type'] ?? false; }
	// Per-id first (IndexNow asks "is THIS product published?"), then the single
	// shared value the redirect guard suite has always staged.
	function get_post_status( $post = null ) {
		$state = osa_bc_state();
		if ( is_int( $post ) && isset( $state['post_statuses'][ $post ] ) ) {
			return $state['post_statuses'][ $post ];
		}
		return $state['post_status'] ?? false;
	}
}
