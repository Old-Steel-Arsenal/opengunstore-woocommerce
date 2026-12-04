<?php
/**
 * The "OpenGunstore" admin menu: Home, Features and Settings, one React page
 * (admin/app) mounted on each; the order of the module pages under it; the
 * callbacks that validate each setting (AdminRest saves through them).
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class SettingsPage {

	/** The top-level menu and the Settings page (old bookmarks keep working). */
	public const PAGE_SLUG     = 'ffl-core-settings';
	public const HOME_SLUG     = 'opengunstore';
	public const FEATURES_SLUG = 'opengunstore-features';

	/** The retired Dropship Settings page: now Settings › Connection. */
	public const LEGACY_POS_SLUG = 'ffl-dropship-settings';

	/** Set once the first-run guide on Home is finished or skipped. */
	public const ONBOARDING_OPTION = 'ffl_core_onboarding_done';

	public const SCRIPT = 'opengunstore-admin';

	/** The POS guide section on connecting the web store. */
	public const POS_CONNECT_HELP = 'https://opengunstore.com/docs/guide/admin/integrations/#woocommerce-settings';

	/** page slug => app view. */
	private const VIEWS = array(
		self::HOME_SLUG     => 'home',
		self::FEATURES_SLUG => 'features',
		self::PAGE_SLUG     => 'settings',
	);

	/** Admin hook suffix => app view, filled by add_menu(). @var array<string,string> */
	private array $hooks = array();

	public function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_menu', array( $this, 'sort_submenu' ), 999 );
		add_filter( 'submenu_file', array( $this, 'current_submenu' ), 10, 2 );
		add_action( 'all_admin_notices', array( $this, 'render_group_tabs' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_notices', array( $this, 'maybe_warn_insecure_endpoint' ) );
	}

	/**
	 * Warn when the API endpoint is a remote http:// URL: the request signature
	 * and client id then travel unencrypted, and anyone who can read them can
	 * replay that exact request until the timestamp ages out. Loopback /
	 * *.docker.internal / *.local hosts over http are expected in dev and don't warn.
	 */
	public function maybe_warn_insecure_endpoint(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$endpoint = (string) get_option( 'ffl_core_api_endpoint', '' );
		if ( '' === $endpoint || 'http' !== strtolower( (string) wp_parse_url( $endpoint, PHP_URL_SCHEME ) ) ) {
			return;
		}
		$host = strtolower( (string) wp_parse_url( $endpoint, PHP_URL_HOST ) );
		if (
			in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true )
			|| str_ends_with( $host, '.docker.internal' )
			|| str_ends_with( $host, '.local' )
		) {
			return;
		}
		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'OpenGunstore: the API endpoint uses plain http://, so this site\'s client ID and request signature are sent unencrypted and can be replayed. Use an https:// endpoint in production.', 'opengunstore' );
		echo '</p></div>';
	}

	public function add_menu(): void {
		add_menu_page(
			__( 'OpenGunstore', 'opengunstore' ),
			__( 'OpenGunstore', 'opengunstore' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			'dashicons-id-alt',
			56
		);
		// Settings first: it carries the menu's own slug, so WordPress adds no
		// duplicate "OpenGunstore" entry. sort_submenu() puts Home on top.
		$pages = array(
			self::PAGE_SLUG     => __( 'Settings', 'opengunstore' ),
			self::HOME_SLUG     => __( 'Home', 'opengunstore' ),
			self::FEATURES_SLUG => __( 'Features', 'opengunstore' ),
		);
		foreach ( $pages as $slug => $title ) {
			$hook = add_submenu_page( self::PAGE_SLUG, $title, $title, 'manage_woocommerce', $slug, array( $this, 'render_page' ) );
			if ( is_string( $hook ) && '' !== $hook ) {
				$this->hooks[ $hook ] = self::VIEWS[ $slug ];
			}
		}
		// Not in the menu: the old address of the POS keys page forwards to them.
		$legacy = add_submenu_page( '', '', '', 'manage_woocommerce', self::LEGACY_POS_SLUG, '__return_null' );
		if ( is_string( $legacy ) && '' !== $legacy ) {
			add_action( 'load-' . $legacy, array( self::class, 'redirect_legacy_pos_page' ) );
		}
	}

	/** Where the retired Dropship Settings page lives now. */
	public static function connection_url(): string {
		return admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=connection' );
	}

	public static function redirect_legacy_pos_page(): void {
		wp_safe_redirect( self::connection_url() );
		exit;
	}

	/** The app's single mount point; the script picks the view from data-view. */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'forbidden', 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which page is being viewed.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : self::PAGE_SLUG;
		$view = self::VIEWS[ $page ] ?? 'settings';
		?>
		<div class="wrap ogs-wrap">
			<div id="opengunstore-admin" data-view="<?php echo esc_attr( $view ); ?>"></div>
			<noscript><p><?php esc_html_e( 'This page needs JavaScript.', 'opengunstore' ); ?></p></noscript>
		</div>
		<?php
	}

	/** Load the app on its three pages only. */
	public function enqueue( string $hook = '' ): void {
		$view = $this->hooks[ $hook ] ?? '';
		if ( '' === $view ) {
			return;
		}
		$asset_file = FFL_CORE_DIR . 'admin/app/build/index.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;
		wp_enqueue_script( self::SCRIPT, FFL_CORE_URL . 'admin/app/build/index.js', $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( self::SCRIPT, 'opengunstore', FFL_CORE_DIR . 'languages' );
		wp_add_inline_script( self::SCRIPT, 'window.opengunstoreAdmin = ' . wp_json_encode( $this->boot( $view ) ) . ';', 'before' );
		wp_enqueue_style( 'wp-components' );
		if ( is_readable( FFL_CORE_DIR . 'admin/app/build/index.css' ) ) {
			wp_enqueue_style( self::SCRIPT, FFL_CORE_URL . 'admin/app/build/index.css', array( 'wp-components' ), $asset['version'] );
			wp_style_add_data( self::SCRIPT, 'rtl', 'replace' );
		}
		if ( 'settings' === $view && current_user_can( 'upload_files' ) ) {
			wp_enqueue_media(); // the email logo picker
		}
	}

	/**
	 * What the app needs before its first request: which view, where things are,
	 * and the FFL list upload form's nonce. Never a credential.
	 *
	 * @return array<string,mixed>
	 */
	private function boot( string $view ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only flags set by our own redirects.
		$tab    = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';
		$upload = isset( $_GET['ffl_list'] ) ? sanitize_key( wp_unslash( (string) $_GET['ffl_list'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return array(
			'view'           => $view,
			'tab'            => $tab,
			'canCredentials' => current_user_can( AdminRest::CREDENTIALS_CAP ),
			'urls'           => array(
				'home'       => admin_url( 'admin.php?page=' . self::HOME_SLUG ),
				'features'   => admin_url( 'admin.php?page=' . self::FEATURES_SLUG ),
				'settings'   => admin_url( 'admin.php?page=' . self::PAGE_SLUG ),
				'adminPost'  => admin_url( 'admin-post.php' ),
				'posConnect' => self::POS_CONNECT_HELP,
			),
			'upload'         => array(
				'action' => FflDirectory::UPLOAD_ACTION,
				'nonce'  => wp_create_nonce( FflDirectory::UPLOAD_ACTION ),
				'result' => $upload,
				'error'  => 'error' === $upload ? (string) get_transient( 'ffl_core_ffl_list_error' ) : '',
			),
		);
	}

	/** Submenu order by page slug; pages not listed keep their place after these. */
	private const SUBMENU_ORDER = array(
		self::HOME_SLUG,
		self::FEATURES_SLUG,
		self::PAGE_SLUG,
		'ffl-dropship',
		'ffl-core-map',
		'ffl-core-filter',
		'ffl-seo-settings',
		'ffl-seo-health',
		'ffl-seo-redirects',
		'osa-ga4-ecommerce',
		'osa-heardfrom',
	);

	/**
	 * Pages that share one menu entry, shown as tabs on each other. The entry is
	 * the first page the user may open, labelled with the group's name.
	 */
	private const GROUPS = array(
		'seo'       => array( 'ffl-seo-settings', 'ffl-seo-health', 'ffl-seo-redirects' ),
		'marketing' => array( 'osa-ga4-ecommerce', 'osa-heardfrom' ),
	);

	/** @return array<string,string> slug => menu label */
	private static function labels(): array {
		return array(
			'ffl-core-map'      => __( 'MAP pricing', 'opengunstore' ),
			'ffl-core-filter'   => __( 'Catalog', 'opengunstore' ),
			'seo'               => __( 'SEO', 'opengunstore' ),
			'marketing'         => __( 'Marketing', 'opengunstore' ),
			'ffl-seo-settings'  => __( 'Settings', 'opengunstore' ),
			'ffl-seo-health'    => __( 'Health', 'opengunstore' ),
			'ffl-seo-redirects' => __( 'Redirects', 'opengunstore' ),
			'osa-ga4-ecommerce' => __( 'GA4', 'opengunstore' ),
			'osa-heardfrom'     => __( 'Checkout survey', 'opengunstore' ),
		);
	}

	public function sort_submenu(): void {
		global $submenu;
		if ( isset( $submenu[ self::PAGE_SLUG ] ) && is_array( $submenu[ self::PAGE_SLUG ] ) ) {
			$submenu[ self::PAGE_SLUG ] = self::arrange_submenu( $submenu[ self::PAGE_SLUG ], 'current_user_can', self::labels() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- arranging our own submenu.
		}
	}

	/**
	 * Pure. Each item is WordPress's [ title, capability, slug, … ].
	 *
	 * @param array<int,array<int,mixed>> $items
	 * @return array<int,array<int,mixed>>
	 */
	public static function order_submenu( array $items ): array {
		$rank = array_flip( self::SUBMENU_ORDER );
		$keys = array_keys( $items );
		usort(
			$keys,
			static function ( $a, $b ) use ( $items, $rank, $keys ) {
				$ra = $rank[ $items[ $a ][2] ?? '' ] ?? count( $rank ) + array_search( $a, $keys, true );
				$rb = $rank[ $items[ $b ][2] ?? '' ] ?? count( $rank ) + array_search( $b, $keys, true );
				return $ra <=> $rb;
			}
		);
		return array_map( static fn( $k ) => $items[ $k ], $keys );
	}

	/**
	 * Pure. order_submenu(), then the menu labels, and each group folded into its
	 * first page the user may open: that one takes the group's label, the others
	 * stay registered (their URLs and access checks unchanged) but hidden.
	 *
	 * @param array<int,array<int,mixed>> $items
	 * @param callable(string):bool       $can    Does the current user have this capability?
	 * @param array<string,string>        $labels From labels().
	 * @return array<int,array<int,mixed>>
	 */
	public static function arrange_submenu( array $items, callable $can, array $labels ): array {
		$items = self::order_submenu( $items );
		foreach ( $items as $i => $item ) {
			$slug  = (string) ( $item[2] ?? '' );
			$group = self::group_of( $slug );
			if ( '' === $group ) {
				if ( isset( $labels[ $slug ] ) ) {
					$items[ $i ][0] = $labels[ $slug ];
				}
				continue;
			}
			if ( self::group_entry( $group, $items, $can ) === $slug ) {
				$items[ $i ][0] = $labels[ $group ] ?? $items[ $i ][0];
			} else {
				$items[ $i ][4] = trim( ( $item[4] ?? '' ) . ' hidden' );
			}
		}
		return $items;
	}

	/** The group a page belongs to, or ''. */
	private static function group_of( string $slug ): string {
		foreach ( self::GROUPS as $group => $slugs ) {
			if ( in_array( $slug, $slugs, true ) ) {
				return $group;
			}
		}
		return '';
	}

	/**
	 * The slug that stands for a group in the menu: its first registered page the
	 * user may open, or ''.
	 *
	 * @param array<int,array<int,mixed>> $items
	 */
	private static function group_entry( string $group, array $items, callable $can ): string {
		$registered = array();
		foreach ( $items as $item ) {
			$registered[ (string) ( $item[2] ?? '' ) ] = (string) ( $item[1] ?? '' );
		}
		foreach ( self::GROUPS[ $group ] as $slug ) {
			if ( isset( $registered[ $slug ] ) && $can( $registered[ $slug ] ) ) {
				return $slug;
			}
		}
		return '';
	}

	/** On a grouped page, highlight the group's menu entry (the page's own is hidden). */
	public function current_submenu( $submenu_file, $parent_file = '' ) {
		global $plugin_page, $submenu;
		$group = self::group_of( (string) $plugin_page );
		if ( '' === $group || ! isset( $submenu[ self::PAGE_SLUG ] ) ) {
			return $submenu_file;
		}
		$entry = self::group_entry( $group, (array) $submenu[ self::PAGE_SLUG ], 'current_user_can' );
		return '' !== $entry ? $entry : $submenu_file;
	}

	/** Tabs across the top of a grouped page, one per page of the group the user may open. */
	public function render_group_tabs(): void {
		global $plugin_page, $submenu;
		$group = self::group_of( (string) $plugin_page );
		if ( '' === $group || ! isset( $submenu[ self::PAGE_SLUG ] ) ) {
			return;
		}
		$labels = self::labels();
		$tabs   = array();
		foreach ( (array) $submenu[ self::PAGE_SLUG ] as $item ) {
			$slug = (string) ( $item[2] ?? '' );
			if ( in_array( $slug, self::GROUPS[ $group ], true ) && current_user_can( (string) ( $item[1] ?? '' ) ) ) {
				$tabs[ $slug ] = $labels[ $slug ] ?? (string) $item[0];
			}
		}
		if ( count( $tabs ) < 2 ) {
			return;
		}
		echo '<nav class="nav-tab-wrapper ogs-group-tabs" style="margin:12px 20px 0 2px">';
		foreach ( $tabs as $slug => $label ) {
			printf(
				'<a class="nav-tab%1$s" href="%2$s"%3$s>%4$s</a>',
				$slug === $plugin_page ? ' nav-tab-active' : '',
				esc_url( admin_url( 'admin.php?page=' . $slug ) ),
				$slug === $plugin_page ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/** @param array<int,string> $blockers From Plugin::blockers(). */
	public static function blocked_by( array $blockers ): string {
		if ( array( 'companion' ) === $blockers ) {
			return __( 'Runs in the Growth plugin until it is deactivated', 'opengunstore' );
		}
		/* translators: %s: what is missing, e.g. "FluentCRM" */
		return sprintf( __( 'Needs %s', 'opengunstore' ), implode( ', ', $blockers ) );
	}

	// ── Validation (AdminRest saves every setting through these) ────────────

	/**
	 * The Store fields arrive under `_store` and are merged into the stored
	 * option. Any other write to the option (the SEO screen, REST, abilities)
	 * passes through untouched, and a missing value never wipes it.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public function sanitize_store_identity( $value ) {
		$current = get_option( StoreIdentity::OPTION, array() );
		if ( ! is_array( $value ) ) {
			return $current;
		}
		return isset( $value['_store'] ) ? StoreIdentity::merge( $value['_store'], $current ) : $value;
	}

	public function sanitize_override_mode( $value ): string {
		return ( (string) $value === ShippingOverride::MODE_ALWAYS )
			? ShippingOverride::MODE_ALWAYS
			: ShippingOverride::MODE_FFL_ONLY;
	}

	/**
	 * Normalize a checkbox to the canonical '1' / '' pair.
	 *
	 * @param mixed $value Raw input.
	 */
	public function sanitize_checkbox( $value ): string {
		return ( '1' === (string) $value || 1 === $value || true === $value ) ? '1' : '';
	}

	/**
	 * Comma-separated list of notification recipients. Invalid entries are
	 * dropped with a settings error; blank means "use the site admin email".
	 *
	 * @param mixed $value Raw input.
	 */
	public function sanitize_notify_emails( $value ): string {
		$raw = trim( sanitize_text_field( (string) $value ) );
		if ( '' === $raw ) {
			return '';
		}
		$valid   = array();
		$dropped = array();
		foreach ( explode( ',', $raw ) as $email ) {
			$email = trim( $email );
			if ( '' === $email ) {
				continue;
			}
			if ( is_email( $email ) ) {
				$valid[] = $email;
			} else {
				$dropped[] = $email;
			}
		}
		if ( ! empty( $dropped ) ) {
			add_settings_error(
				'ffl_core_sell_notify_email',
				'bad-email',
				sprintf(
					/* translators: %s comma-separated list of rejected addresses */
					__( 'Ignored invalid email address(es): %s', 'opengunstore' ),
					implode( ', ', $dropped )
				)
			);
		}
		return implode( ',', $valid );
	}

	/**
	 * The data service key: paste-only. Keys are issued by the Data Service
	 * console and flow one way, console → here; nothing here mints one or reads
	 * one back. Blank input keeps the current key.
	 *
	 * @param mixed $value Raw input.
	 */
	public function sanitize_hmac_secret( $value ): string {
		$current = (string) get_option( 'ffl_core_api_hmac_secret', '' );
		$v       = trim( sanitize_text_field( (string) $value ) );
		if ( $v === '' ) {
			return $current;
		}
		if ( strlen( $v ) < 16 ) {
			add_settings_error(
				'ffl_core_api_hmac_secret',
				'too-short',
				__( 'The API key must be at least 16 characters — paste the value the Data Service console issued.', 'opengunstore' )
			);
			return $current;
		}
		return $v;
	}

	public function sanitize_ffl_number( $value ): string {
		$v = sanitize_text_field( (string) $value );
		if ( $v === '' ) {
			return '';
		}
		if ( ! preg_match( '/^\d-\d{2}-\d{3}-\d{2}-[0-9A-Za-z]{2}-\d{5}$/', $v ) ) {
			add_settings_error(
				'ffl_core_in_store_pickup_license',
				'bad-format',
				__( 'FFL number must be 1-23-456-78-9A-12345 format.', 'opengunstore' )
			);
			return (string) get_option( 'ffl_core_in_store_pickup_license', '' );
		}
		return $v;
	}

	// ── Data service: Test connection ───────────────────────────────────────

	/**
	 * A server-side probe of GET /v1/sync/status with the saved credentials: one
	 * read-only call, and a verdict that names the next action. The credential is
	 * read here and nowhere else; no verdict ever repeats it or any part of it.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public static function test_data_service(): array {
		// No pre-flight check of its own: ApiClient refuses to sign an incomplete
		// configuration and says which field is missing, so there is one place
		// that decides what "configured" means.
		return self::verdict( ApiClient::from_options()->sync_status() );
	}

	/**
	 * Turn a /v1/sync/status result into one sentence an administrator can act on.
	 *
	 * The four states are deliberately distinct because their fixes have nothing
	 * in common: 401 is "this site's key or client id is not what the console
	 * holds" (fix in the console, paste here), 403 is "the client is right but
	 * lacks the scope" (fix in the console only — a new key changes nothing),
	 * anything else 4xx/5xx is the service's problem, and a transport failure is
	 * the endpoint's. A 404 is the trap case: it means the host answered but this
	 * path is not there, so it must never be reported as connected.
	 *
	 * @param array<string,mixed>|\WP_Error $result Result of ApiClient::sync_status().
	 * @return array{ok:bool,message:string}
	 */
	private static function verdict( $result ): array {
		if ( is_wp_error( $result ) ) {
			$data   = is_array( $result->get_error_data() ) ? $result->get_error_data() : array();
			$status = (int) ( $data['status'] ?? 0 );
			$detail = (string) ( $data['detail'] ?? '' );

			if ( 'ffl_core_not_configured' === $result->get_error_code() ) {
				return array( 'ok' => false, 'message' => self::not_configured_message( (array) ( $data['missing'] ?? array() ) ) );
			}

			if ( 401 === $status ) {
				return array( 'ok' => false, 'message' => self::rejection_message( $detail ) );
			}
			if ( 403 === $status ) {
				return array( 'ok' => false, 'message' => self::forbidden_message( $detail ) );
			}
			if ( $status >= 400 ) {
				return array(
					'ok'      => false,
					/* translators: %d: HTTP status returned by the API */
					'message' => sprintf( __( 'The API answered with an error (%d). The key is not the problem — retry, and if it persists tell whoever runs the API.', 'opengunstore' ), $status ),
				);
			}
			// A 200 whose body is not JSON (a parked domain, a captive portal, an
			// HTML error page) is not a transport failure — something DID answer.
			// Same family as the 404 trap below, so it gets the same verdict.
			if ( 'ffl_core_bad_response' === $result->get_error_code() ) {
				return array( 'ok' => false, 'message' => self::wrong_address_message() );
			}
			return array(
				'ok'      => false,
				/* translators: %s: transport error reported by WordPress */
				'message' => sprintf( __( 'Could not reach the API: %s. Check the Endpoint URL and that this server is allowed to reach it.', 'opengunstore' ), (string) $result->get_error_message() ),
			);
		}

		// 404 (ApiClient returns an empty array) or a body that is not a sync
		// status: something answered, but not this API at this path.
		if ( ! is_array( $result ) || ! array_key_exists( 'stale', $result ) ) {
			return array( 'ok' => false, 'message' => self::wrong_address_message() );
		}

		$message = __( 'Connected — the API accepted this site\'s client ID and key.', 'opengunstore' );
		if ( ! empty( $result['hard_fail'] ) ) {
			$message .= ' ' . __( 'Warning: the API has not completed an FFL listing sync in over 90 days, so licence lookups may be unreliable. Nothing to fix here — report it to whoever runs the API.', 'opengunstore' );
		} elseif ( ! empty( $result['stale'] ) ) {
			$message .= ' ' . __( 'Note: the API\'s FFL listing is more than 60 days old. Nothing to fix here — report it to whoever runs the API.', 'opengunstore' );
		}
		return array( 'ok' => true, 'message' => $message );
	}

	/** Something answered, but it was not this API — one verdict, two ways in. */
	private static function wrong_address_message(): string {
		return __( 'Something answered at that address, but it did not return a sync status. Check the Endpoint URL is the API root with no path after it.', 'opengunstore' );
	}

	/**
	 * Which fields are still empty, and where they come from.
	 *
	 * @param array<int,string> $missing Field keys from ApiClient::request().
	 */
	private static function not_configured_message( array $missing ): string {
		$labels = array(
			'endpoint'  => __( 'the Endpoint URL', 'opengunstore' ),
			'client_id' => __( 'the Client ID', 'opengunstore' ),
			'secret'    => __( 'the key', 'opengunstore' ),
		);
		$names = array();
		foreach ( $missing as $key ) {
			if ( isset( $labels[ $key ] ) ) {
				$names[] = $labels[ $key ];
			}
		}
		if ( array() === $names ) {
			$names = array_values( $labels );
		}
		$message = sprintf(
			/* translators: %s: comma-separated list of settings that are still empty */
			__( 'Nothing to test yet — %s is still empty.', 'opengunstore' ),
			implode( ', ', $names )
		);
		// Point at the console only when what is missing actually comes from it —
		// the endpoint does not.
		if ( in_array( 'client_id', $missing, true ) || in_array( 'secret', $missing, true ) ) {
			$message .= ' ' . __( 'The Client ID and the key are both issued by the Data Service console; fill them in here, save, then test.', 'opengunstore' );
		} else {
			$message .= ' ' . __( 'Fill it in, save, then test.', 'opengunstore' );
		}
		return $message;
	}

	/**
	 * A 401 covers four different accidents, and only one of them is "the key is
	 * wrong". Sending someone to re-paste a key when their tenant is suspended
	 * costs a round of confusion and fixes nothing, so each detail the API
	 * documents gets its own next action. An unmapped detail is QUOTED, never
	 * interpreted — a guess here is worse than an honest "here is what it said".
	 */
	private static function rejection_message( string $detail ): string {
		switch ( $detail ) {
			case 'bad signature':
				return __( 'The API rejected this site\'s signature (401: bad signature). The key saved here is not the key the console holds for this client. Copy it from the Data Service console again and paste it above; if it was never saved anywhere, rotate the key there and paste the new one — the old key still works for 24 hours, so nothing breaks while you do.', 'opengunstore' );
			case 'unknown client':
				return __( 'The API has no client with this Client ID (401: unknown client). Check the Client ID above against the Data Service console — a new key will not help until the Client ID matches.', 'opengunstore' );
			case 'client disabled':
				return __( 'This client exists but is switched off in the Data Service console (401: client disabled). Re-enable it there — a new key will not change this.', 'opengunstore' );
			case 'tenant suspended':
				return __( 'The account this client belongs to is suspended (401: tenant suspended). Restore it in the Data Service console — a new key will not change this.', 'opengunstore' );
		}
		if ( '' !== $detail ) {
			// Unmapped reasons exist and are not all about the key — clock skew
			// and stripped headers both land here. Quote what was said, mark it as
			// a quote, and stop: an instruction that fits none of those causes is
			// how someone ends up re-pasting a key that was always correct.
			return sprintf(
				/* translators: %s: the verbatim reason text the API returned */
				__( 'The API rejected this site (401) and said: "%s". This screen cannot interpret that reason — nothing here needs changing until it is understood. Pass that line to whoever runs the API.', 'opengunstore' ),
				$detail
			);
		}
		// No reason at all is itself the evidence: every 401 the data service raises
		// carries a `detail`, so a rejection without one most likely did not come
		// from the API. Naming the key or the Client ID here would be the same
		// unchecked claim this screen just stopped making about 403.
		return __( 'Something rejected this request (401) without saying why. Every rejection the data service sends names a reason, so a reply without one probably did not come from the API itself — check the Endpoint URL points at the API and not at a proxy, login page or firewall in front of it. If the address is right, pass this result to whoever runs the API.', 'opengunstore' );
	}

	/**
	 * A 403 is only a scope problem when the API says it is.
	 *
	 * The data service sits behind a proxy, and proxies, WAFs and CDNs
	 * answer 403 too. Reporting every one of them as "grant this client
	 * sync:read" sends the operator to a console screen that cannot fix it —
	 * which is precisely the defect this whole change exists to remove. The
	 * scope name comes from the API's own `missing scope <name>`, not from a
	 * constant this page believes in.
	 */
	private static function forbidden_message( string $detail ): string {
		if ( str_starts_with( $detail, 'missing scope' ) ) {
			return sprintf(
				/* translators: %s: the API's reason text, e.g. "missing scope sync:read" */
				__( 'The API recognised this site but the client is missing a scope this check needs (403: %s). Grant it to this client in the Data Service console — pasting a different key here will not change this.', 'opengunstore' ),
				$detail
			);
		}
		if ( '' !== $detail ) {
			return sprintf(
				/* translators: %s: the verbatim reason text returned with the 403 */
				__( 'Something refused this request (403) and said: "%s". That is not the key. This screen cannot tell whether the refusal came from the API or from something in front of it, such as a proxy or firewall — pass that line to whoever runs the API.', 'opengunstore' ),
				$detail
			);
		}
		return __( 'Something refused this request (403), without saying why. That is not the key — a proxy or firewall in front of the API can refuse a request before the API ever sees it. Pass this result to whoever runs the API.', 'opengunstore' );
	}
}
