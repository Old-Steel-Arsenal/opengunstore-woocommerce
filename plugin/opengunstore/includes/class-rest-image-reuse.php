<?php
/**
 * Keep a product's own images when a REST update sends them again by URL.
 *
 * The POS sends a product's images as `{"src": url}` on every full push, and the
 * v3 products controller downloads every `src` it is given as a new attachment —
 * so the drop-ship sync's daily full re-push grew the media library by one copy
 * of each listing's photos a day (~620 files/day from 2026-09-25; the product
 * itself only ever shows the newest set).
 *
 * Two halves, one meta key:
 *   - every image the REST API downloads is tagged with the URL it came from,
 *     under WooCommerce's own `_wc_attachment_source` (the key its CSV importer
 *     and v2 controller already use for the same purpose; v3 does not write it);
 *   - on an authorised update of an existing product, each `src` equal to the
 *     source of an image already downloaded FOR THAT PRODUCT — parented to it
 *     (every update's downloads are) or one of its current images (a create's
 *     downloads are parented to 0) — with its file still on disk is sent on as
 *     that attachment's `id`, so WooCommerce reuses it instead of downloading it.
 *
 * Only the product's own downloads are candidates, so an attachment is never
 * shared with another product; one query per request however many images it
 * carries. Anything else — a create, a URL new to this product — downloads
 * exactly as before.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class RestImageReuse {

	public const SOURCE_META = '_wc_attachment_source';

	/** @var array<string,string> Downloaded file path => the URL it came from. */
	private array $downloads = array();

	public function register(): void {
		// rest_dispatch_request runs after the route's permission check.
		add_filter( 'rest_dispatch_request', array( $this, 'reuse_own_images' ), 10, 2 );
		add_action( 'woocommerce_rest_api_uploaded_image_from_url', array( $this, 'remember_download' ), 10, 2 );
		add_action( 'add_attachment', array( $this, 'tag_download' ) );
	}

	/**
	 * An update of one existing product.
	 * # lazy: /products/batch and /products/<id>/variations are not covered (the POS
	 * pushes neither), widen the route match / hook the batch callback if one does.
	 */
	public static function is_product_update( string $method, string $route ): bool {
		return in_array( strtoupper( $method ), array( 'POST', 'PUT', 'PATCH' ), true )
			&& 1 === preg_match( '#^/wc/v[123]/products/\d+/?$#', $route );
	}

	/**
	 * Give each `src`-only image the id `$known` maps its URL to.
	 *
	 * @param array              $images Request `images` param.
	 * @param array<string, int> $known  esc_url_raw( source URL ) => attachment id.
	 */
	public static function resolve( array $images, array $known ): array {
		foreach ( $images as $key => $image ) {
			if ( ! is_array( $image ) || ! empty( $image['id'] ) || empty( $image['src'] ) ) {
				continue;
			}
			$id = (int) ( $known[ esc_url_raw( (string) $image['src'] ) ] ?? 0 );
			if ( $id > 0 ) {
				$images[ $key ]['id'] = $id;
			}
		}
		return $images;
	}

	/**
	 * @param mixed $result  Pass-through (null = let the route's callback run).
	 * @param mixed $request WP_REST_Request.
	 * @return mixed
	 */
	public function reuse_own_images( $result, $request ) {
		if ( null !== $result || ! $request instanceof \WP_REST_Request
			|| ! self::is_product_update( $request->get_method(), $request->get_route() ) ) {
			return $result;
		}
		$images = $request->get_param( 'images' );
		if ( ! is_array( $images ) || ! $images ) {
			return $result;
		}
		$srcs = array();
		foreach ( $images as $image ) {
			if ( is_array( $image ) && empty( $image['id'] ) && ! empty( $image['src'] ) ) {
				$srcs[] = esc_url_raw( (string) $image['src'] );
			}
		}
		$known = $srcs ? $this->own_sources( (int) $request->get_param( 'id' ), $srcs ) : array();
		if ( $known ) {
			$resolved = self::resolve( $images, $known );
			if ( $resolved !== $images ) {
				$request->set_param( 'images', $resolved );
			}
		}
		return $result;
	}

	/**
	 * Of `$srcs`, those already downloaded for this product: URL => the newest such
	 * attachment whose file is still there.
	 * # lazy: same URL = same picture; a source that replaces the file behind an
	 * unchanged URL keeps the old copy, compare ETag/Content-Length if one does.
	 *
	 * @param string[] $srcs esc_url_raw()'d URLs.
	 * @return array<string, int>
	 */
	public function own_sources( int $product_id, array $srcs ): array {
		global $wpdb;
		if ( $product_id <= 0 || ! $srcs ) {
			return array();
		}
		$srcs    = array_values( array_unique( $srcs ) );
		$current = array_values( array_filter( wp_parse_id_list( array_merge(
			array( get_post_meta( $product_id, '_thumbnail_id', true ) ),
			explode( ',', (string) get_post_meta( $product_id, '_product_image_gallery', true ) )
		) ) ) );
		$own     = 'p.post_parent = %d' . ( $current ? ' OR p.ID IN (' . implode( ',', array_fill( 0, count( $current ), '%d' ) ) . ')' : '' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $own holds generated placeholders only.
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, m.meta_value AS src FROM {$wpdb->posts} p
				 JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				 WHERE p.post_type = 'attachment' AND ( {$own} )
				   AND m.meta_value IN (" . implode( ',', array_fill( 0, count( $srcs ), '%s' ) ) . ')
				 ORDER BY p.ID DESC',
				array_merge( array( self::SOURCE_META, $product_id ), $current, $srcs )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$known = array();
		foreach ( (array) $rows as $row ) {
			if ( isset( $known[ $row->src ] ) ) {
				continue;
			}
			$file = get_attached_file( (int) $row->ID );
			if ( $file && file_exists( $file ) ) {
				$known[ $row->src ] = (int) $row->ID;
			}
		}
		return $known;
	}

	/**
	 * @param mixed $file wp_handle_sideload() result.
	 * @param mixed $url  The URL it was downloaded from.
	 */
	public function remember_download( $file, $url ): void {
		if ( is_array( $file ) && ! empty( $file['file'] ) && is_string( $url ) && '' !== $url ) {
			$this->downloads[ wp_normalize_path( (string) $file['file'] ) ] = esc_url_raw( $url );
		}
	}

	/** Runs as WooCommerce inserts the attachment for a file it just downloaded. */
	public function tag_download( $attachment_id ): void {
		if ( ! $this->downloads ) {
			return;
		}
		$file = wp_normalize_path( (string) get_attached_file( (int) $attachment_id ) );
		if ( isset( $this->downloads[ $file ] ) ) {
			update_post_meta( (int) $attachment_id, self::SOURCE_META, $this->downloads[ $file ] );
			unset( $this->downloads[ $file ] );
		}
	}
}
