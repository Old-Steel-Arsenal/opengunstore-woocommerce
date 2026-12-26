<?php
/**
 * Product meta: firearm / ammunition checkboxes + admin column indicator.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class ProductMeta {

	public const KEY_FIREARM    = '_firearm_product';
	public const KEY_AMMUNITION = '_ammunition_product';
	/** Pushed by the POS on per-serial (one gun) listings; also the hand-editable Catalog Details "Serial #". */
	public const KEY_SERIAL     = '_osa_serial';

	public function register(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'render_fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_fields' ) );
		add_filter( 'manage_edit-product_columns', array( $this, 'add_column' ) );
		add_action( 'manage_product_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
	}

	public function render_fields(): void {
		woocommerce_wp_checkbox(
			array(
				'id'          => self::KEY_FIREARM,
				'label'       => __( 'Requires FFL Shipment', 'opengunstore' ),
				'description' => __( 'Check if this product requires shipping to an FFL dealer.', 'opengunstore' ),
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'          => self::KEY_AMMUNITION,
				'label'       => __( 'Is Ammunition', 'opengunstore' ),
				'description' => __( 'Check if this is ammunition. Used for the shipping rate only: it does not limit or reroute a sale by state.', 'opengunstore' ),
			)
		);
	}

	/**
	 * Save the two checkbox fields onto the WC_Product.
	 *
	 * WooCommerce core handles its own nonce check for the product edit screen,
	 * so we only sanitize input here.
	 */
	public function save_fields( \WC_Product $product ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WC core handles nonce.
		$firearm = isset( $_POST[ self::KEY_FIREARM ] ) ? 'yes' : 'no';
		$ammo    = isset( $_POST[ self::KEY_AMMUNITION ] ) ? 'yes' : 'no';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$product->update_meta_data( self::KEY_FIREARM, $firearm );
		$product->update_meta_data( self::KEY_AMMUNITION, $ammo );
	}

	/**
	 * Insert "FFL/Ammo" column after the Name column.
	 *
	 * @param array<string,string> $columns
	 * @return array<string,string>
	 */
	public function add_column( array $columns ): array {
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'name' === $key ) {
				$new['ffl_core_flags'] = __( 'FFL/Ammo', 'opengunstore' );
			}
		}
		return $new;
	}

	public function render_column( string $column, int $post_id ): void {
		if ( 'ffl_core_flags' !== $column ) {
			return;
		}
		$firearm = get_post_meta( $post_id, self::KEY_FIREARM, true );
		$ammo    = get_post_meta( $post_id, self::KEY_AMMUNITION, true );
		$parts   = array();
		if ( 'yes' === $firearm ) {
			$parts[] = '<span title="' . esc_attr__( 'Requires FFL', 'opengunstore' ) . '">🔫</span>';
		}
		if ( 'yes' === $ammo ) {
			$parts[] = '<span title="' . esc_attr__( 'Ammunition', 'opengunstore' ) . '">📦</span>';
		}
		echo $parts ? implode( ' ', $parts ) : '<span aria-hidden="true">—</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup with escaped attrs.
	}

	public static function is_firearm( \WC_Product $product ): bool {
		return self::has_flag( $product, self::KEY_FIREARM );
	}

	/**
	 * A gun for shipping purposes, FFL or not: a flagged firearm, or a per-serial
	 * POS listing. The POS pushes pre-1899 antiques with `_firearm_product=no`
	 * (no FFL needed), but they still ship — and are charged — as guns.
	 * lazy: infers "antique" from the serial (on prod 10-10 every non-FFL product
	 * with one is an antique); misses a uniform-price antique Item and trusts a
	 * hand-typed Serial #. Upgrade: the POS pushes an explicit antique flag.
	 */
	public static function is_gun( \WC_Product $product ): bool {
		return self::is_firearm( $product ) || '' !== trim( (string) $product->get_meta( self::KEY_SERIAL ) );
	}

	public static function is_ammunition( \WC_Product $product ): bool {
		return self::has_flag( $product, self::KEY_AMMUNITION );
	}

	/**
	 * Is this product a SOLD archive rather than merely out of stock? PURE.
	 *
	 * CROSS-SYSTEM CONTRACT — read from ffl_woo_sync, not assumed: the relist
	 * path does NOT delete the meta, it writes an EMPTY STRING (mapping.py:378,
	 * `_osa_sold_at = ""`). The test is therefore for a NON-EMPTY value. An
	 * exists()/isset() check would leave every relisted gun permanently marked
	 * SoldOut — purchasable on the page, SoldOut in the structured data.
	 *
	 * The in-stock clause is the second half of the guarantee: whatever the meta
	 * claims, a product that can be bought right now never advertises SoldOut.
	 *
	 * @param string $sold_at     Raw _osa_sold_at meta (ISO date, or '' once relisted).
	 * @param bool   $is_in_stock WC_Product::is_in_stock().
	 */
	public static function is_sold_archived( string $sold_at, bool $is_in_stock ): bool {
		return '' !== trim( $sold_at ) && ! $is_in_stock;
	}

	/**
	 * Read a yes/no product flag, falling back to the parent for variations.
	 *
	 * The "Requires FFL Shipment" / "Is Ammunition" checkboxes are saved on the
	 * parent product only; a WC_Product_Variation does NOT inherit the parent's
	 * custom meta, so without this fallback a firearm sold as a variation would
	 * be treated as a regular product (no FFL required, no address override).
	 */
	private static function has_flag( \WC_Product $product, string $key ): bool {
		if ( 'yes' === $product->get_meta( $key ) ) {
			return true;
		}
		// A WC_Product_Variation does not inherit the parent's custom meta, and the
		// firearm/ammunition flags live on the parent — so fall back to it. A
		// non-zero parent id identifies a variation. (Guarded so a partial
		// product object can't fatal a compliance check.)
		if ( ! method_exists( $product, 'get_parent_id' ) || ! function_exists( 'wc_get_product' ) ) {
			return false;
		}
		$parent_id = (int) $product->get_parent_id();
		if ( $parent_id > 0 ) {
			$parent = wc_get_product( $parent_id );
			if ( $parent instanceof \WC_Product && 'yes' === $parent->get_meta( $key ) ) {
				return true;
			}
		}
		return false;
	}
}
