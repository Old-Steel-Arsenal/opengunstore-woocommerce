<?php
/**
 * Products-list "Fulfilment" column — the drop-ship badge (spec §34).
 *
 * The POS listing push stamps every dropship product with
 * `_osa_fulfillment_mode` ("Direct" / "To Store", ffl_woo_sync mapping §34);
 * this column makes that visible where buying decisions are made: wp-admin's
 * product list. A product with no meta is not a dropship listing and shows a
 * dash — "not a listing" and "listing that ships from the store" must never
 * look alike.
 *
 * Display only. The judgement itself lives in the POS (policy chain §7/§34);
 * this class renders whatever the push materialised and never re-derives it.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Dropship;

defined( 'ABSPATH' ) || exit;

final class ListingColumn {

	public const META_KEY = '_osa_fulfillment_mode';
	public const COLUMN   = 'ffl_core_fulfillment';

	public function register(): void {
		add_filter( 'manage_edit-product_columns', array( $this, 'add_column' ) );
		add_action( 'manage_product_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
	}

	/**
	 * Insert "Fulfilment" right after ffl-core's own FFL/Ammo column (falling
	 * back to the Name column when that one is filtered away), so the two
	 * ffl-core columns read as one group.
	 *
	 * @param array<string,string> $columns
	 * @return array<string,string>
	 */
	public function add_column( array $columns ): array {
		$anchor = isset( $columns['ffl_core_flags'] ) ? 'ffl_core_flags' : 'name';
		$new    = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( $anchor === $key ) {
				$new[ self::COLUMN ] = __( 'Fulfilment', 'opengunstore' );
			}
		}
		if ( ! isset( $new[ self::COLUMN ] ) ) {
			$new[ self::COLUMN ] = __( 'Fulfilment', 'opengunstore' );
		}
		return $new;
	}

	public function render_column( string $column, int $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$mode = (string) get_post_meta( $post_id, self::META_KEY, true );
		echo self::markup_for( $mode ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup_for() escapes.
	}

	/**
	 * Badge markup for one mode value. Pure (and escaped) so it unit-tests
	 * without a post.
	 *
	 * Three honest states plus one: "" = not a dropship listing (dash);
	 * "Direct" = the distributor ships it to the buyer; "To Store" = procured
	 * into the shop first. Anything ELSE renders verbatim in the To-Store
	 * colour — an unknown mode is a contract drift that should be seen, not
	 * normalised away.
	 */
	public static function markup_for( string $mode ): string {
		$mode = trim( $mode );
		if ( '' === $mode ) {
			return '<span aria-hidden="true">—</span>';
		}

		// One parser for the POS enum (FulfillmentProfile::parse_mode) so the
		// badge and the storefront never disagree about what a value means.
		// A value it does not recognise is still shown verbatim below.
		$parsed = \FflCore\FulfillmentProfile::parse_mode( $mode );
		if ( \FflCore\FulfillmentProfile::MODE_DIRECT === $parsed ) {
			$label = __( 'Drop-ship', 'opengunstore' );
			$color = '#1d7d33'; // green: leaves from the distributor.
			$bg    = '#e6f4ea';
			$title = __( 'Drop-shipped by the distributor', 'opengunstore' );
		} else {
			$label = \FflCore\FulfillmentProfile::MODE_TO_STORE === $parsed ? __( 'To Store', 'opengunstore' ) : $mode;
			$color = '#8a6d1a'; // amber: comes through the shop first.
			$bg    = '#fdf3d7';
			$title = __( 'Procured into the store, ships from the store', 'opengunstore' );
		}

		return sprintf(
			'<span title="%s" style="display:inline-block;padding:1px 8px;border-radius:10px;font-size:11px;font-weight:600;color:%s;background:%s">%s</span>',
			esc_attr( $title ),
			esc_attr( $color ),
			esc_attr( $bg ),
			esc_html( $label )
		);
	}
}
