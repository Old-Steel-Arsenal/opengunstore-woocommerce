<?php
/**
 * The "Drop-ship" page under the plugin's admin menu (spec §29): the Drop-ship
 * Center, drop-ship products managed per product through the POS `center.*`
 * endpoints (CenterAjax), the same ones the POS Drop-ship Center page uses.
 *
 * The POS connection it runs on is set under Settings › Connection.
 *
 * Capability: manage_woocommerce.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Dropship;

defined( 'ABSPATH' ) || exit;

final class DropshipMenu {

	public const MENU_SLUG = 'ffl-dropship';

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_console' ) );
	}

	/**
	 * Load the shared tokens + the Drop-ship Center CSS and script on the Console
	 * screen only. The page reuses ffl-ds-tokens rather than redefining the design
	 * system.
	 */
	public function enqueue_console( string $hook = '' ): void {
		// m-12: an exact hook match, not strpos: a prefix test loaded the console
		// JS — and a fresh console nonce — onto other pages whose slug starts the same.
		if ( '' === $hook || self::console_hook() !== $hook || ! current_user_can( CenterAjax::CAPABILITY ) ) {
			return;
		}
		foreach ( array( 'dropship-tokens.css' => 'ffl-ds-tokens', 'center-console.css' => 'ffl-ds-center' ) as $file => $handle ) {
			$path = FFL_CORE_DIR . 'admin/assets/' . $file;
			if ( ! is_readable( $path ) ) {
				continue;
			}
			$deps = 'ffl-ds-center' === $handle ? array( 'ffl-ds-tokens' ) : array();
			wp_register_style( $handle, false, $deps, FFL_CORE_VERSION );
			wp_enqueue_style( $handle );
			wp_add_inline_style( $handle, (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin asset.
		}

		// nit-2: the shared helpers are a HARD dependency — the console binds
		// window.fflDs.esc at load, so without them the very first statement throws.
		// This plugin deploys by file sync and a partial sync is a real event, so the
		// two are enqueued together or not at all: "the script did not load" is
		// diagnosable, "the script died on line 1" is not.
		$shared = FFL_CORE_DIR . 'admin/assets/dropship-shared.js';
		$js     = FFL_CORE_DIR . 'admin/assets/center-console.js';
		if ( is_readable( $js ) && is_readable( $shared ) ) {
			wp_register_script( 'ffl-ds-center-js', '', array(), FFL_CORE_VERSION, true );
			wp_enqueue_script( 'ffl-ds-center-js' );
			wp_add_inline_script(
				'ffl-ds-center-js',
				'window.fflCenter = ' . wp_json_encode( $this->boot_payload() ) . ';',
				'before'
			);
			// Helpers first: the console binds them at load.
			wp_add_inline_script( 'ffl-ds-center-js', (string) file_get_contents( $shared ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin asset.
			wp_add_inline_script( 'ffl-ds-center-js', (string) file_get_contents( $js ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin asset.
		}
	}

	/** The hook suffix WordPress gave the console page; '' before admin_menu. */
	private static string $console_hook = '';

	/** The one admin hook the console page renders on. */
	public static function console_hook(): string {
		return self::$console_hook;
	}

	/**
	 * What the console script needs to start. No credential ever appears here —
	 * the scoped key stays server-side (CenterAjax holds it), and the page only
	 * gets a nonce.
	 *
	 * @return array<string,string>
	 */
	private function boot_payload(): array {
		return array(
			'ajax_url' => admin_url( 'admin-ajax.php' ),
			'action'   => CenterAjax::ACTION,
			'nonce'    => wp_create_nonce( CenterAjax::NONCE_ACTION ),
		);
	}

	public function add_menu(): void {
		self::$console_hook = (string) add_submenu_page(
			\FflCore\SettingsPage::PAGE_SLUG,
			__( 'Drop-ship Center', 'opengunstore' ),
			__( 'Drop-ship', 'opengunstore' ),
			'manage_woocommerce',
			self::MENU_SLUG,
			array( $this, 'render_console' )
		);
	}

	/** The console's tabs, in order: slug => label. */
	public static function tabs(): array {
		return array(
			'overview' => __( 'Overview', 'opengunstore' ),
			'products' => __( 'Products', 'opengunstore' ),
			'rules'    => __( 'Listing rules', 'opengunstore' ),
			'pricing'  => __( 'Pricing', 'opengunstore' ),
			'stock'    => __( 'Stock', 'opengunstore' ),
			'log'      => __( 'Log', 'opengunstore' ),
		);
	}

	/** The tab a request asks for, or the first one. */
	public static function active_tab( string $asked ): string {
		return array_key_exists( $asked, self::tabs() ) ? $asked : 'overview';
	}

	public function render_console(): void {
		if ( ! current_user_can( CenterAjax::CAPABILITY ) ) {
			return;
		}
		// The tab comes from the URL so a view is linkable and survives a reload; it
		// is stamped here so the first paint is already the right tab. The script
		// fills the pane from the POS.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
		$active = self::active_tab( isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '' );
		$base   = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Drop-ship Center', 'opengunstore' ); ?></h1>
			<div class="ffl-ds ffl-ds--page" data-ffl-dc data-dc-tab="<?php echo esc_attr( $active ); ?>">
				<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Drop-ship Center', 'opengunstore' ); ?>">
					<?php foreach ( self::tabs() as $slug => $label ) : ?>
						<a class="nav-tab<?php echo $slug === $active ? ' nav-tab-active' : ''; ?>"
							href="<?php echo esc_url( $base . '&tab=' . $slug ); ?>"
							data-dc-tab-link="<?php echo esc_attr( $slug ); ?>"<?php echo $slug === $active ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
					<?php endforeach; ?>
				</nav>
				<div class="ffl-dc-flash" data-dc-flash role="status" aria-live="polite"></div>
				<div class="ffl-dc-pane" data-dc-pane aria-busy="true">
					<div class="ffl-ds-skel ffl-ds-skel--wide" aria-hidden="true"></div>
				</div>
				<noscript><p><?php esc_html_e( 'The Drop-ship Center needs JavaScript.', 'opengunstore' ); ?></p></noscript>
			</div>
		</div>
		<?php
	}
}
