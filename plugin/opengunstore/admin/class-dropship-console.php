<?php
/**
 * Dropship Console metabox — WooCommerce order edit screen.
 *
 * Renders the shell; the ladder itself is filled in by the console script from
 * the proxy, so the page never blocks on a POS round trip. Registered for both
 * the legacy `shop_order` post screen and the HPOS order screen.
 *
 * Capability: the metabox is not REGISTERED for a user without
 * `manage_woocommerce` — it must be absent, not present-and-disabled, so a
 * lower-privileged user never sees costs or MAP at all (AC-03).
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Dropship;

defined( 'ABSPATH' ) || exit;

final class DropshipConsole {

	public const METABOX_ID = 'ffl-dropship-console';

	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Screen ids the order edit page can appear under — legacy post table and
	 * HPOS. Mirrors OrderScreen so the two metaboxes always appear together.
	 *
	 * @return array<int,string>
	 */
	public static function order_screens(): array {
		$screens = array( 'shop_order' );

		$hpos = '';
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$hpos = (string) wc_get_page_screen_id( 'shop-order' );
		}
		if ( '' === $hpos && class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' ) ) {
			try {
				$hpos = (string) \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_screen();
			} catch ( \Throwable $e ) {
				$hpos = '';
			}
		}
		if ( '' !== $hpos && ! in_array( $hpos, $screens, true ) ) {
			$screens[] = $hpos;
		}
		return $screens;
	}

	public function add_meta_box(): void {
		if ( ! current_user_can( ConsoleProxy::CAPABILITY ) ) {
			return; // absent, not disabled.
		}
		foreach ( self::order_screens() as $screen ) {
			add_meta_box(
				self::METABOX_ID,
				__( 'Dropship', 'opengunstore' ),
				array( $this, 'render' ),
				$screen,
				'normal',
				'high'   // sits under the OpenGunstore metabox, which registers first.
			);
		}
	}

	/**
	 * Inline both assets: no extra request, and nothing from a third-party
	 * origin (AC-04). Only on the order edit screen.
	 */
	public function enqueue( string $hook = '' ): void {
		unset( $hook );
		if ( ! current_user_can( ConsoleProxy::CAPABILITY ) || ! $this->is_order_screen() ) {
			return;
		}

		// Shared tokens/atoms (also loaded by the Dropship Listings page) +
		// the order-metabox components on top (design-spec-p5b §2.2).
		$tokens = $this->asset( 'dropship-tokens.css' );
		if ( '' !== $tokens ) {
			wp_register_style( 'ffl-ds-tokens', false, array(), FFL_CORE_VERSION );
			wp_enqueue_style( 'ffl-ds-tokens' );
			wp_add_inline_style( 'ffl-ds-tokens', $tokens );
		}
		$order = $this->asset( 'dropship-order.css' );
		if ( '' !== $order ) {
			wp_register_style( 'ffl-ds-order', false, array( 'ffl-ds-tokens' ), FFL_CORE_VERSION );
			wp_enqueue_style( 'ffl-ds-order' );
			wp_add_inline_style( 'ffl-ds-order', $order );
		}

		// nit-2: same hard dependency as the console page — the metabox binds
		// window.fflDs.esc at load. Ship both or neither.
		$js      = $this->asset( 'dropship-console.js' );
		$shared  = $this->asset( 'dropship-shared.js' );
		// §33: the restriction panel. Its own file so it can be unit-tested
		// against the shipped asset — the console script is a DOM-bound IIFE
		// that exports nothing. Same hard dependency as `shared`: the metabox
		// calls window.fflDs.restrictionHtml while rendering every line, so a
		// partial set would throw on the first line instead of degrading.
		$restrict = $this->asset( 'dropship-restriction.js' );
		if ( '' !== $js && '' !== $shared && '' !== $restrict ) {
			wp_register_script( 'ffl-ds-js', '', array(), FFL_CORE_VERSION, true );
			wp_enqueue_script( 'ffl-ds-js' );
			wp_add_inline_script(
				'ffl-ds-js',
				'window.fflDropship = ' . wp_json_encode( $this->boot_payload() ) . ';',
				'before'
			);
			// Shared helpers first — the metabox binds window.fflDs.esc at load (B-1),
			// and the restriction renderer calls it too, so order matters.
			wp_add_inline_script( 'ffl-ds-js', $shared );
			wp_add_inline_script( 'ffl-ds-js', $restrict );
			wp_add_inline_script( 'ffl-ds-js', $js );
		}
	}

	/**
	 * What the script needs to start. Deliberately routed through
	 * ConsoleProxy::boot_payload(), which is unit-tested to drop the POS
	 * credentials.
	 *
	 * @return array<string,mixed>
	 */
	private function boot_payload(): array {
		$order_id = $this->current_order_id();
		$payload  = ConsoleProxy::boot_payload(
			$order_id,
			wp_create_nonce( ConsoleProxy::NONCE_ACTION ),
			(array) get_option( ConsoleProxy::OPTION_SETTINGS, array() )
		);
		$payload['ajax_url'] = admin_url( 'admin-ajax.php' );
		// What the customer paid — the numerator of the margin sentence (§5.6).
		$order = ( $order_id && function_exists( 'wc_get_order' ) ) ? wc_get_order( $order_id ) : null;
		$payload['order_total'] = $order instanceof \WC_Order ? (float) $order->get_total() : 0.0;
		return $payload;
	}

	/**
	 * The shell. Rows arrive from the proxy — a POS round trip must not hold up
	 * the order screen, and a POS outage must not stop the page rendering.
	 *
	 * @param mixed $post_or_order WP_Post (legacy) or WC_Order (HPOS).
	 */
	public function render( $post_or_order = null ): void {
		$order_id = $this->order_id_from( $post_or_order );
		?>
		<div class="ffl-ds ffl-ds--box" data-order-id="<?php echo esc_attr( (string) $order_id ); ?>" aria-busy="true">
			<?php // The loading line lives INSIDE the container the script replaces, so the rendered console replaces it rather than stacking below it. ?>
			<div class="ffl-ds__lines" data-ffl-ds-lines>
				<p class="description" role="status"><span class="spinner is-active"></span><?php esc_html_e( 'Loading sourcing options…', 'opengunstore' ); ?></p>
			</div>
			<div data-ffl-ds-do></div>
			<noscript>
				<p class="ffl-ds__empty"><?php esc_html_e( 'The dropship console needs JavaScript.', 'opengunstore' ); ?></p>
			</noscript>
		</div>
		<?php
	}

	// ------------------------------------------------------------- internals

	private function is_order_screen(): bool {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		return $screen && in_array( (string) $screen->id, self::order_screens(), true );
	}

	/** @param mixed $post_or_order */
	private function order_id_from( $post_or_order ): int {
		if ( is_object( $post_or_order ) && method_exists( $post_or_order, 'get_id' ) ) {
			return (int) $post_or_order->get_id();
		}
		if ( is_object( $post_or_order ) && isset( $post_or_order->ID ) ) {
			return (int) $post_or_order->ID;
		}
		return $this->current_order_id();
	}

	private function current_order_id(): int {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen id.
		foreach ( array( 'id', 'post' ) as $key ) {
			if ( isset( $_GET[ $key ] ) ) {
				return (int) $_GET[ $key ];
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return 0;
	}

	private function asset( string $file ): string {
		$path = FFL_CORE_DIR . 'admin/assets/' . $file;
		if ( ! is_readable( $path ) ) {
			return '';
		}
		return (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin asset, inlined on purpose.
	}
}
