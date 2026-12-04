<?php
/**
 * Per-product add-ons: an Edit Product "Add-ons" tab where the store owner
 * configures a list of optional paid extras (name + price). Each add-on is
 * offered as a checkbox on the single product page; selecting it raises the
 * cart line price (see ProductAddonCart for the front-end / cart / order side).
 *
 * Scoped to simple products. Storage is a single serialized product-meta list.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class ProductAddon {

	/** Product-meta key holding the ordered add-on list (array of name/price rows). */
	public const META_ADDONS = '_ffl_addons';

	/** POST field name for the repeatable admin rows. */
	public const POST_FIELD = 'ffl_addons';

	public function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 10, 1 );
	}

	/**
	 * Add an "Add-ons" product-data tab. `show_if_simple` lets WC's product-type
	 * JS reveal it only for simple products.
	 *
	 * @param array<string,array> $tabs
	 * @return array<string,array>
	 */
	public function add_tab( array $tabs ): array {
		$tabs['ffl_addons'] = array(
			'label'    => __( 'Add-ons', 'opengunstore' ),
			'target'   => 'ffl_addons_data',
			'class'    => array( 'show_if_simple' ),
			'priority' => 65,
		);
		return $tabs;
	}

	public function render_panel(): void {
		global $post;
		$product = ( $post && isset( $post->ID ) ) ? wc_get_product( $post->ID ) : null;
		$rows    = $product instanceof \WC_Product ? self::for_product( $product ) : array();

		echo '<div id="ffl_addons_data" class="panel woocommerce_options_panel">';
		echo '<div class="options_group">';
		echo '<p class="form-field"><label>' . esc_html__( 'Product add-ons', 'opengunstore' ) . '</label> ';
		echo '<span class="description">' . esc_html__( 'Optional paid extras shown as checkboxes on the product page. Each selected add-on increases the line price.', 'opengunstore' ) . '</span></p>';

		echo '<table class="widefat striped ffl-addons-table" id="ffl-addons-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Name', 'opengunstore' ) . '</th>';
		echo '<th>' . esc_html__( 'Price', 'opengunstore' ) . '</th>';
		echo '<th class="ffl-addon-remove-col"></th>';
		echo '</tr></thead><tbody>';
		$i = 0;
		foreach ( $rows as $row ) {
			$price = isset( $row['price'] ) ? (float) $row['price'] : 0.0;
			$this->render_row( (string) $i, (string) ( $row['name'] ?? '' ), (string) $price );
			++$i;
		}
		echo '</tbody></table>';

		// JS row template (placeholder replaced client-side).
		echo '<template id="ffl-addon-row-tmpl">';
		$this->render_row( '__INDEX__', '', '' );
		echo '</template>';

		printf(
			'<p><button type="button" class="button" id="ffl-addon-add-btn">%s</button></p>',
			esc_html__( 'Add add-on', 'opengunstore' )
		);
		echo '</div></div>';
	}

	/** One editable row. $index is the POST array index (or '__INDEX__' in the template). */
	private function render_row( string $index, string $name, string $price ): void {
		$base = self::POST_FIELD . '[' . $index . ']';
		echo '<tr class="ffl-addon-row">';
		printf(
			'<td><input type="text" class="regular-text" name="%s[name]" value="%s" placeholder="%s" /></td>',
			esc_attr( $base ),
			esc_attr( $name ),
			esc_attr__( 'e.g. Handpick', 'opengunstore' )
		);
		printf(
			'<td><input type="number" step="0.01" min="0" class="ffl-addon-price" name="%s[price]" value="%s" placeholder="0.00" /></td>',
			esc_attr( $base ),
			esc_attr( $price )
		);
		printf(
			'<td><button type="button" class="button-link ffl-addon-remove" aria-label="%s" title="%s">&times;</button></td>',
			esc_attr__( 'Remove', 'opengunstore' ),
			esc_attr__( 'Remove', 'opengunstore' )
		);
		echo '</tr>';
	}

	/**
	 * Persist the posted rows onto the WC_Product.
	 *
	 * WooCommerce core handles the product-edit nonce; we field-sanitize then
	 * delegate the structural cleanup to the pure sanitize_rows().
	 */
	public function save( \WC_Product $product ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WC core handles nonce.
		$raw = ( isset( $_POST[ self::POST_FIELD ] ) && is_array( $_POST[ self::POST_FIELD ] ) )
			? wp_unslash( $_POST[ self::POST_FIELD ] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- rows are sanitized field by field below.
			: array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		foreach ( $raw as &$row ) {
			if ( is_array( $row ) && isset( $row['name'] ) ) {
				$row['name'] = sanitize_text_field( (string) $row['name'] );
			}
		}
		unset( $row );

		$product->update_meta_data( self::META_ADDONS, self::sanitize_rows( $raw ) );
	}

	public function enqueue( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'product' !== $screen->post_type ) {
			return;
		}
		wp_enqueue_style(
			'ffl-core-product-addon-admin',
			FFL_CORE_URL . 'public/assets/css/product-addon-admin.css',
			array(),
			FFL_CORE_VERSION
		);
		wp_enqueue_script(
			'ffl-core-product-addon-admin',
			FFL_CORE_URL . 'public/assets/js/product-addon-admin.js',
			array( 'jquery' ),
			FFL_CORE_VERSION,
			true
		);
	}

	/**
	 * Validate + clean raw posted rows into a stored list. Pure (no WP/WC calls)
	 * so it is unit-testable. Field-level string sanitization happens upstream in
	 * save(); here we only enforce structure: drop nameless rows, clamp price >= 0.
	 *
	 * @param array $raw Posted rows, each ['name' => string, 'price' => mixed].
	 * @return array<int, array{name:string, price:float}>
	 */
	public static function sanitize_rows( array $raw ): array {
		$out = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$name = isset( $row['name'] ) ? trim( (string) $row['name'] ) : '';
			if ( '' === $name ) {
				continue;
			}
			$price = isset( $row['price'] ) ? max( 0.0, (float) $row['price'] ) : 0.0;
			$out[] = array(
				'name'  => $name,
				'price' => $price,
			);
		}
		return $out;
	}

	/**
	 * The configured add-on list for a product (empty when none). Static reader,
	 * analogue of ProductMeta::is_firearm().
	 *
	 * @return array<int, array{name:string, price:float}>
	 */
	public static function for_product( \WC_Product $product ): array {
		$value = $product->get_meta( self::META_ADDONS );
		return is_array( $value ) ? $value : array();
	}
}
