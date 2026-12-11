<?php
/**
 * Main plugin controller (singleton).
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/** Option: module id => 0|1. A missing option, or a missing id, means on. */
	public const OPTION = 'ffl_core_modules';

	/**
	 * The parts of the plugin a store can switch off. Everything else is core.
	 */
	// lazy: English names only, not in languages/opengunstore.pot (a constant cannot call __()); give them a label map of __() calls when the first translation arrives.
	public const MODULES = array(
		'hardening'  => 'Site hardening',
		'seo'        => 'SEO',
		'filter'     => 'Catalog filters',
		'sell'       => 'We Buy Guns form',
		'tracking'   => 'Order tracking',
		'emails'     => 'Email styles',
		'dropship'   => 'Drop-ship',
		'map'        => 'MAP pricing',
		// Marketing: the former companion growth plugin, folded in (includes/growth/).
		'ga4'           => 'GA4 ecommerce',
		'heard_from'    => 'Checkout survey',
		'reviews'       => 'Review requests',
		'capture'       => 'Email signup',
		'back_in_stock' => 'Back-in-stock alerts',
		'new_arrivals'  => 'New arrivals email',
		'crm_buyers'    => 'CRM buyers and POS customers',
		'cart_sync'     => 'CRM abandoned carts',
		'email_opens'   => 'Email open tracking',
	);

	/**
	 * Modules that need another plugin, by its name; each is detected by a
	 * constant its main file defines. Without it they stay off, whatever the switch says.
	 */
	public const NEEDS = array(
		'reviews'       => array( 'FluentCRM' ),
		'back_in_stock' => array( 'FluentCRM' ),
		'crm_buyers'    => array( 'FluentCRM' ),
		'cart_sync'     => array( 'FluentCRM', 'Cart Abandonment Recovery' ),
		'email_opens'   => array( 'FluentCRM' ),
	);

	/**
	 * Modules that need FluentCRM or a POS connection: the signup forms and the
	 * new-arrivals queue hand what they collect to whichever is there.
	 */
	public const NEEDS_CRM_OR_POS = array( 'capture', 'new_arrivals' );

	/** Plugin name => the constant its main file defines. */
	private const DETECT = array(
		'FluentCRM'                 => 'FLUENTCRM',
		'Cart Abandonment Recovery' => 'CARTFLOWS_CA_FILE',
	);

	/**
	 * The marketing modules. While the companion plugin they came from is still
	 * active (it defines this constant) its copy runs and these are not even
	 * loaded: same function names, and the same hooks must not fire twice.
	 */
	public const GROWTH    = array( 'ga4', 'heard_from', 'reviews', 'capture', 'back_in_stock', 'new_arrivals', 'crm_buyers', 'cart_sync', 'email_opens' );
	public const COMPANION = 'OSA_GROWTH_VERSION';

	/**
	 * What a new install starts with (module id => 0|1); a module not listed is
	 * on. Off: what a store must decide to want (site-wide security headers and
	 * login changes, search-engine output, the distributor and MAP tools, which
	 * need the POS). The marketing modules follow their dependencies instead.
	 */
	public const FRESH = array(
		'hardening' => 0,
		'seo'       => 0,
		'dropship'  => 0,
		'map'       => 0,
	);

	/**
	 * These two mix loading and hooking in their bootstrap files, so off means
	 * not loaded. Every other module's files are always loaded and only its
	 * register() is skipped: its classes exist either way.
	 */
	private const NOT_LOADED_WHEN_OFF = array( 'seo', 'filter' );

	/** What missing() reports while GA4 has no measurement ID. */
	public const MISSING_GA4_ID = 'GA4 measurement ID';

	/**
	 * boot(), in order: [ module ('' = core), file to require ('' = none), what
	 * to run ('' = nothing) ]. The third is a class under \FflCore — instantiated
	 * and register()ed —, a `Class::method` to call statically, or a global
	 * `\function` (the procedural marketing files).
	 *
	 * Order matters twice: later files use classes from earlier ones, and
	 * callbacks on the same hook and priority run in registration order.
	 */
	private const STEPS = array(
		// Marketing modules (GA4, email capture, CRM), folded in from the companion
		// growth plugin in its load order, and first: that plugin hooked in when
		// it was included, before any callback below. Procedural: each file only
		// defines, and its \osa_*_register() adds the hooks. Off = not registered,
		// still loaded, so one module may call another's helpers.
		// Core: what the modules send from, and the coupon terms. Before the
		// modules, because blockers() reads both to decide whether they run.
		array( '', 'includes/class-rate-limit.php', 'RateLimit::register' ),
		array( '', 'includes/growth/class-brand.php', '' ),
		array( '', 'includes/growth/class-copy.php', '' ),
		array( '', 'includes/class-signup-coupon.php', 'SignupCoupon' ),
		array( '', 'includes/growth/class-doctor.php', 'Growth\\Doctor::register' ),
		array( 'ga4', 'includes/growth/analytics.php', '\\osa_ga4_register' ),
		// What FluentCRM stops mailing is reported to the POS whatever the modules'
		// switches say: the POS must not keep mailing someone who unsubscribed.
		array( '', '', 'Plugin::boot_pos_reports' ),
		array( 'capture', 'includes/growth/capture.php', '\\osa_capture_register' ),
		array( 'new_arrivals', 'includes/growth/modelalerts.php', '\\osa_ma_register' ),
		array( 'reviews', 'includes/growth/reviews.php', '\\osa_review_register' ),
		array( 'back_in_stock', 'includes/growth/backinstock.php', '\\osa_bis_register' ),
		array( 'email_opens', 'includes/growth/emailopens.php', '\\osa_open_register' ),
		array( 'new_arrivals', 'includes/growth/newarrivals.php', '\\osa_na_register' ),
		array( 'capture', 'includes/growth/signupcoupon.php', '\\osa_signupcoupon_register' ),
		array( 'cart_sync', 'includes/growth/crm-sync.php', '\\osa_ca_register' ),
		array( 'heard_from', 'includes/growth/heardfrom.php', '\\osa_heardfrom_register_hooks' ),
		array( 'crm_buyers', 'includes/growth/buyers.php', '\\osa_buyer_register' ),
		array( 'crm_buyers', 'includes/growth/pos-customers.php', '\\osa_poscust_register' ),
		array( '', '', 'Plugin::boot_pos_customers_unavailable' ),
		array( '', '', 'Plugin::boot_ga4_settings_page' ),

		array( '', 'includes/class-api-client.php', '' ),
		// The bundled ATF listing, and the lookup that falls back to it when the
		// data service does not answer.
		array( '', 'includes/class-ffl-directory.php', 'FflDirectory' ),
		array( '', 'includes/class-ffl-lookup.php', '' ),
		// The store's name, phone and contact email, read in one place.
		array( '', 'includes/class-store-identity.php', '' ),

		// Anonymous user enumeration (REST users routes, ?author=N) and XML-RPC off.
		array( 'hardening', 'includes/class-site-hardening.php', 'SiteHardening' ),

		array( '', 'includes/class-product-meta.php', 'ProductMeta' ),
		array( '', 'includes/class-product-addon.php', 'ProductAddon' ),
		array( '', 'includes/class-serials.php', '' ),
		array( '', 'includes/class-cart-classifier.php', '' ),
		// A failed checkout payment cancels the order at once, so its stock is not held.
		array( '', 'includes/class-failed-checkout.php', 'FailedCheckout' ),

		// Distributor ship restrictions (`_osa_restricted_states`, RSR Direct
		// Connect P5). The guard object only owns the fail-safe order hold; the
		// blocking decisions are called inline from Validator / OrderMeta.
		array( '', 'includes/class-restricted-states.php', '' ),
		array( '', 'includes/class-restricted-states-guard.php', 'RestrictedStatesGuard' ),

		array( '', 'includes/class-shipping-override.php', '' ),
		// Mixed cart: all to the FFL (cheaper drop-ship rate) or non-firearms home.
		array( '', 'includes/class-mixed-shipping.php', 'MixedShipping' ),
		// Taxed shipping is priced tax-included (CPA ruling 2026-09-26).
		array( '', 'includes/class-shipping-tax-inclusive.php', 'ShippingTaxInclusive' ),
		// "No location by default" keeps the base country (no state, so no tax).
		array( '', 'includes/class-default-location.php', 'DefaultLocation' ),

		array( '', 'includes/class-document-storage.php', 'DocumentStorage::register' ),
		array( '', 'includes/class-order-meta.php', 'Plugin::boot_order_meta' ),
		array( '', 'includes/class-validator.php', 'Validator' ),

		array( '', 'admin/class-settings-page.php', 'SettingsPage' ),
		// Home / Features / Settings read and write through these routes.
		array( '', 'admin/class-attention.php', 'Attention' ),
		array( '', 'admin/class-admin-rest.php', 'AdminRest' ),
		array( 'filter', 'admin/class-filter-settings-page.php', 'FilterSettingsPage' ),
		array( '', 'admin/class-order-screen.php', 'OrderScreen' ),

		// POS channel: connection, signed-request check, and events to the POS.
		// dropship / crm / catalog code depends on it, never the reverse.
		array( '', 'includes/pos/class-client.php', '' ),
		array( '', 'includes/pos/class-signature.php', '' ),
		array( '', 'includes/pos/class-connection.php', '' ),
		array( '', 'includes/pos/class-events.php', 'Plugin::boot_pos_events' ),
		// Unsubscribe links in email already sent go to the POS once FluentCRM is gone.
		array( '', 'includes/pos/class-legacy-unsubscribe.php', 'Pos\LegacyUnsubscribe::register' ),
		// The POS's one-click connect hands the shop its connection here.
		array( '', 'includes/pos/class-connection-route.php', 'Pos\ConnectionRoute' ),
		// The POS writes the serial it picked for a web order's unit back here.
		array( '', 'includes/pos/class-serials-route.php', 'Pos\SerialsRoute' ),
		// The POS asks for a subscriber's signup coupon and for new-arrival cards here.
		array( '', 'includes/pos/class-marketing-route.php', 'Pos\MarketingRoute' ),

		// Dropship Console metabox (RSR Direct Connect P5, spec §20 v2). The
		// browser never reaches the POS: metabox JS → ConsoleAjax (capability +
		// nonce) → scoped Frappe key held server-side only.
		array( 'dropship', 'includes/dropship/class-console-data.php', '' ),
		array( 'dropship', 'includes/dropship/class-console-view.php', '' ),
		array( 'dropship', 'includes/dropship/class-console-proxy.php', '' ),
		array( 'dropship', 'admin/class-dropship-console.php', '' ),
		array( 'dropship', 'admin/class-console-ajax.php', '' ),
		array( 'dropship', 'admin/class-dropship-menu.php', '' ),
		// Drop-ship Center (Dropship → Console): products managed per product
		// through the POS center.* endpoints (CenterAjax → shared PosClient).
		array( 'dropship', 'admin/class-center-ajax.php', '' ),
		// §34: the products-list "Fulfilment" badge — renders the
		// `_osa_fulfillment_mode` meta the POS listing push stamps.
		array( 'dropship', 'includes/dropship/class-listing-column.php', '' ),
		array( 'dropship', '', 'Dropship\DropshipConsole' ),
		array( 'dropship', '', 'Dropship\ConsoleAjax' ),
		array( 'dropship', '', 'Dropship\DropshipMenu' ),
		array( 'dropship', '', 'Dropship\CenterAjax' ),
		array( 'dropship', '', 'Dropship\ListingColumn' ),
		// Inbound drop-ship status events from the POS (signed REST route).
		// Needs OrderTracking (required below) only at request time, so the
		// order of the two does not matter.
		array( 'dropship', 'includes/dropship/class-status-webhook.php', 'Dropship\StatusWebhook' ),
		// ShipStation sees only what the store ships: the POS stamps who ships
		// each line; distributor lines stay out, ship-to-store waits On Hold.
		array( 'dropship', 'includes/dropship/class-shipstation-lanes.php', 'Dropship\ShipstationLanes' ),
		// Product-page POS Sync metabox: operator-confirmed overwrite in either
		// direction (POS→Woo full push / Woo→POS content pull). Shares the
		// Dropship Console's PosClient + stored connection (required above).
		array( 'dropship', 'admin/class-pos-sync-metabox.php', 'PosSyncMetabox' ),

		// POS pushes images as URLs on every full push: reuse the copy already downloaded.
		array( '', 'includes/class-rest-image-reuse.php', 'RestImageReuse' ),
		// Uploaded images: PNG renditions as WebP, originals over 1600px get a scaled full size.
		array( '', 'includes/class-image-weight.php', 'ImageWeight::register' ),
		// Payroc declines crash the Blocks checkout (vendor returns null): show a readable notice.
		array( '', 'includes/class-payroc-decline-notice.php', 'PayrocDeclineNotice' ),
		array( '', 'public/class-ajax-handler.php', 'AjaxHandler' ),

		// We Buy Guns submission form: [osa_sell_form] shortcode, public AJAX
		// endpoints, staff photo streaming, retention cron. SellSubmission calls
		// RestrictedStates::normalize_state() at submit time — required above.
		array( 'sell', 'includes/class-sell-submission.php', '' ),
		array( 'sell', 'public/class-sell-ajax.php', 'SellAjax' ),
		array( '', '', 'Plugin::boot_sell_retention' ),
		array( 'sell', 'public/class-sell-form.php', 'SellForm' ),

		array( '', 'includes/class-serial-prefill.php', 'SerialPrefill' ),
		array( '', 'public/class-ffl-widget.php', 'FflWidget' ),

		// Storefront fulfillment promises (drop-ship lead time, restricted states)
		// read from the meta the POS listing push stamps.
		array( '', 'includes/class-fulfillment-profile.php', '' ),
		array( '', 'public/class-fulfillment-notice.php', 'FulfillmentNotice' ),
		// Drop-ship lines to the customer's address cannot go to a PO Box
		// (distributors ship by carrier and refuse them) — stopped at checkout.
		array( '', 'includes/class-po-box-guard.php', 'PoBoxGuard' ),

		array( '', 'public/class-product-addon-cart.php', 'ProductAddonCart' ),
		array( '', 'public/class-cart-addon-services.php', 'CartAddonServices' ),

		// Email design system: one filtered stylesheet that WooCommerce inlines
		// over every transactional email. No template overrides.
		array( 'emails', 'includes/class-email-styles.php', 'EmailStyles' ),

		// Track an Order (/order-tracking/): guest lookup + ShipStation-backed
		// status board. Registers the osa/order-tracking block, the
		// [osa_order_tracking] shortcode, and the shipnotify capture hook.
		array( 'tracking', 'includes/class-order-tracking.php', 'OrderTracking' ),
		// One email per shipment: suppress ShipStation's duplicate note email
		// and render the tracking into the completed-order email instead.
		array( 'tracking', 'includes/class-shipment-email.php', 'ShipmentEmail' ),

		array( '', '', 'Plugin::boot_checkout_block' ),

		// Catalog filter module (sidebar + toolbar blocks, pa_* attribute
		// migration, Catalog Details admin sync). Self-contained — uses the
		// fcpf_* / FCPF_* prefix and registers its own hooks.
		array( 'filter', 'includes/filter/bootstrap.php', '' ),

		// Catalog Details metabox (product admin) + REST meta exposure.
		array( '', 'includes/catalog/class-catalog-details.php', 'Catalog\CatalogDetails' ),
		// Condition taxonomy (pa_condition) + idempotent init-guard seeder.
		array( '', 'includes/catalog/class-condition.php', 'Catalog\Condition' ),
		// Condition grade helpers (global functions: osa_grade_chip,
		// osa_get_product_grade, osa_grade_terms_ordered, osa_grade_info_map).
		array( '', 'includes/catalog/condition-helpers.php', '' ),
		// Free Shipping badge (detection + catalog-card corner tag).
		array( '', 'includes/catalog/class-free-shipping-badge.php', 'Catalog\FreeShippingBadge' ),
		array( '', 'includes/catalog/free-shipping-helpers.php', '' ),
		// Related guides: posts that link a product are listed on its page.
		array( '', 'includes/catalog/class-related-guides.php', 'Catalog\RelatedGuides' ),
		// Price-area chips on the single product page (free shipping + tax notice).
		array( '', 'includes/catalog/class-price-badges.php', 'Catalog\PriceBadges' ),

		// MAP price control (Drop-ship Center P3b): hides sub-MAP prices per the
		// POS-pushed _osa_map_price / _osa_map_mode meta. Inert without that meta.
		array( 'map', 'includes/catalog/class-map-price.php', 'Catalog\MapPrice' ),

		// "Ask about this gun" on single-gun product pages: files the question in
		// the POS CRM (email fallback). Needs PriceBadges + MapSettings (above).
		array( '', 'includes/crm/class-ask-about-gun.php', 'Crm\AskAboutGun' ),

		// SEO module: meta description, Open Graph/Twitter, archive canonicals,
		// GunStore + enriched product schema, author-archive noindex.
		// Self-contained (ffl_seo_* prefix), registers its own hooks.
		array( 'seo', 'includes/seo/bootstrap.php', '' ),


		array( '', '', 'Plugin::boot_condition_blocks' ),
		array( '', '', 'Plugin::boot_strip_ai_editor_assets' ),
		array( '', 'includes/class-block-integration.php', 'Plugin::boot_block_integration' ),
	);

	private static ?Plugin $instance = null;
	private bool $booted = false;

	public static function instance(): Plugin {
		return self::$instance ??= new self();
	}

	/** Is this module switched on? Anything that is not a module id is on. */
	public static function on( string $id ): bool {
		$stored = get_option( self::OPTION, array() );
		return ! is_array( $stored ) || ! isset( $stored[ $id ] ) || (bool) $stored[ $id ];
	}

	/**
	 * Pure. The module option after a settings save: known ids only, each 0 or
	 * 1. An id the form did not post keeps its stored value.
	 *
	 * @param mixed               $input   What was posted.
	 * @param array<string,mixed> $current The stored option.
	 * @return array<string,int>
	 */
	/**
	 * What keeps a module from running even when it is switched on: the plugins
	 * it needs that are missing, or the companion plugin still running its own
	 * copy. Empty = it can run.
	 *
	 * @return array<int,string>
	 */
	public static function blockers( string $id ): array {
		if ( in_array( $id, self::GROWTH, true ) && defined( self::COMPANION ) ) {
			return array( 'companion' );
		}
		return self::missing( $id );
	}

	/**
	 * The plugins a module needs that are not installed, then the store values
	 * it cannot run without that are still empty (it would otherwise run and
	 * quietly do something else: send from wordpress@, stop asking for reviews,
	 * drop the offer, track nothing). Ignores the companion plugin, so the
	 * doctor can check before the switch.
	 *
	 * @return array<int,string>
	 */
	public static function missing( string $id ): array {
		$missing = array();
		foreach ( self::NEEDS[ $id ] ?? array() as $name ) {
			if ( ! defined( self::DETECT[ $name ] ) ) {
				$missing[] = $name;
			}
		}
		if ( in_array( $id, self::NEEDS_CRM_OR_POS, true ) && ! defined( self::DETECT['FluentCRM'] ) ) {
			require_once __DIR__ . '/pos/class-connection.php';
			if ( ! Pos\Connection::configured() ) {
				$missing[] = 'FluentCRM';
			}
		}
		// The From address of what the site sends. Without FluentCRM the signup
		// forms and the new-arrivals queue only report to the POS: nothing to send from.
		$sends = defined( self::DETECT['FluentCRM'] ) ? array( 'reviews', 'capture', 'back_in_stock', 'new_arrivals' ) : array( 'reviews', 'back_in_stock' );
		if ( in_array( $id, $sends, true ) && '' === Growth\Brand::field( 'from' ) ) {
			$missing[] = 'From address';
		}
		if ( 'reviews' === $id && '' === Growth\Brand::field( 'review_url' ) ) {
			$missing[] = 'Google review link';
		}
		if ( 'capture' === $id && SignupCoupon::enabled() && ( SignupCoupon::saved_terms()['amount'] ?? 0.0 ) <= 0 ) {
			$missing[] = 'coupon amount';
		}
		if ( 'ga4' === $id ) {
			// The same two places osa_ga4_measurement_id() reads, which is not loaded yet here.
			$settings = get_option( 'osa_ga4_settings', array() );
			if ( empty( $settings['measurement_id'] ) && ! ( defined( 'OSA_GA4_MEASUREMENT_ID' ) && OSA_GA4_MEASUREMENT_ID ) ) {
				$missing[] = self::MISSING_GA4_ID;
			}
		}
		return $missing;
	}

	/** Switched on and nothing blocks it: the test boot() registers by. */
	public static function runs( string $id ): bool {
		return self::on( $id ) && array() === self::blockers( $id );
	}

	public static function sanitize_modules( $input, array $current ): array {
		$input = is_array( $input ) ? $input : array();
		$out   = array();
		foreach ( array_keys( self::MODULES ) as $id ) {
			$from = array_key_exists( $id, $input ) ? $input : $current;
			if ( isset( $from[ $id ] ) ) {
				$out[ $id ] = empty( $from[ $id ] ) ? 0 : 1;
			}
		}
		return $out;
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		// WooCommerce deactivated after this plugin was activated (the header's
		// Requires Plugins only stops the activation). Almost every step needs it.
		// lazy: without WooCommerce nothing boots, not even the modules that could run alone (hardening, SEO); boot those alone if a store ever runs without it.
		if ( ! class_exists( 'WooCommerce', false ) ) {
			add_action( 'admin_notices', array( self::class, 'notice_woocommerce_missing' ) );
			return;
		}

		$companion = defined( self::COMPANION );
		foreach ( self::STEPS as list( $module, $file, $run ) ) {
			if ( $companion && in_array( $module, self::GROWTH, true ) ) {
				continue;
			}
			$on = self::runs( $module );
			if ( ! $on && in_array( $module, self::NOT_LOADED_WHEN_OFF, true ) ) {
				continue;
			}
			if ( '' !== $file ) {
				require_once FFL_CORE_DIR . $file;
			}
			if ( '' === $run || ! $on ) {
				continue;
			}
			if ( str_starts_with( $run, '\\' ) ) {
				$run();
				continue;
			}
			$run = __NAMESPACE__ . '\\' . $run;
			if ( str_contains( $run, '::' ) ) {
				$run();
			} else {
				( new $run() )->register();
			}
		}
	}

	public static function notice_woocommerce_missing(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'OpenGunstore is not running: WooCommerce is not active.', 'opengunstore' ) . '</p></div>';
	}

	private static function boot_order_meta(): void {
		$order_meta = new OrderMeta();
		$order_meta->register();
		$order_meta->register_store_api();
		// woocommerce_blocks_loaded fires very early (during WC's own plugins_loaded
		// at priority ~10). By the time we boot at plugins_loaded(20) it's already
		// fired, so add_action() would be a no-op. If WC already loaded its blocks,
		// just call the registration directly.
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$order_meta->register_store_api_extensions();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( $order_meta, 'register_store_api_extensions' ) );
		}
	}

	/**
	 * The one thing an off module keeps: sell stops taking submissions, but the
	 * photos it already holds are still deleted when their retention runs out.
	 */
	private static function boot_sell_retention(): void {
		if ( ! self::on( 'sell' ) ) {
			( new SellAjax() )->register_retention();
		}
	}

	/**
	 * The POS pushes in-store customers whatever this site's state. While the
	 * customers module is switched on but blocked (FluentCRM missing), its route
	 * stays up and answers 503 from its own dependency check, as it always did,
	 * so the POS keeps its watermark and retries instead of meeting a 404.
	 */
	private static function boot_pos_customers_unavailable(): void {
		if ( self::on( 'crm_buyers' ) && ! defined( self::COMPANION ) && ! self::runs( 'crm_buyers' ) ) {
			add_action( 'rest_api_init', 'osa_poscust_register_route' );
		}
	}

	/**
	 * GA4 is blocked until its measurement ID is set, and the ID is set on the
	 * module's own page, which a blocked module never registered: the page
	 * answered "not allowed". While the ID is all that is missing, the page and
	 * its form are there.
	 */
	private static function boot_ga4_settings_page(): void {
		if ( is_admin() && self::on( 'ga4' ) && ! defined( self::COMPANION ) && array( self::MISSING_GA4_ID ) === self::blockers( 'ga4' ) ) {
			add_action( 'admin_menu', 'osa_ga4_admin_menu', 11 );
			add_action( 'admin_init', 'osa_ga4_register_settings' );
			add_filter( 'option_page_capability_osa_ga4_group', 'osa_ga4_option_page_capability' );
		}
	}

	/**
	 * The hand-off to the POS (growth/pos-events.php): loaded for every module
	 * that reports through it, and its FluentCRM listeners registered while
	 * FluentCRM is there. Not while the companion growth plugin runs its own copy.
	 */
	private static function boot_pos_reports(): void {
		if ( defined( self::COMPANION ) ) {
			return;
		}
		require_once FFL_CORE_DIR . 'includes/growth/pos-events.php';
		if ( defined( self::DETECT['FluentCRM'] ) ) {
			\osa_pos_register();
		}
	}

	private static function boot_pos_events(): void {
		add_action( \FflCore\Pos\Events::HOOK, array( \FflCore\Pos\Events::class, 'deliver' ), 10, 2 );
	}

	/** Register the checkout block type so the editor can place it. */
	private static function boot_checkout_block(): void {
		add_action(
			'init',
			static function () {
				if ( file_exists( FFL_CORE_DIR . 'block/build/block.json' ) ) {
					register_block_type( FFL_CORE_DIR . 'block/build' );
					// block.json cannot ask for the footer; the view script needs
					// nothing in the head, and the runtime config prints at wp_footer 5.
					wp_script_add_data( 'ffl-core-checkout-widget-view-script', 'group', 1 );
				}
			}
		);
	}

	private static function boot_condition_blocks(): void {
		// Condition blocks (osa/condition-scale, osa/grade-chip).
		// These blocks now live exclusively in the plugin; the theme block
		// directories have been deleted. Priority 20 is kept for ordering
		// hygiene (runs after taxonomy registration at priority 5/10).
		add_action(
			'init',
			static function () {
				foreach ( [ 'condition-scale', 'grade-chip' ] as $block ) {
					$path = FFL_CORE_DIR . 'includes/catalog/blocks/' . $block;
					if ( is_dir( $path ) && file_exists( $path . '/block.json' ) ) {
						register_block_type( $path );
					}
				}
			},
			20
		);

		// Editor script for the condition blocks: provides edit()/ServerSideRender
		// wrappers for osa/condition-scale and osa/grade-chip.
		add_action(
			'enqueue_block_editor_assets',
			static function () {
				$js_path = FFL_CORE_DIR . 'includes/catalog/blocks/block-editor.js';
				if ( ! file_exists( $js_path ) ) {
					return;
				}
				wp_register_script(
					'ffl-core-condition-blocks-editor',
					FFL_CORE_URL . 'includes/catalog/blocks/block-editor.js',
					[ 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ],
					(string) filemtime( $js_path ),
					true
				);
				wp_enqueue_script( 'ffl-core-condition-blocks-editor' );
			}
		);
	}

	private static function boot_strip_ai_editor_assets(): void {
		// The WordPress.org "AI" plugin (v1.1.0) enqueues its editor-only
		// Type-Ahead experiment on `enqueue_block_assets`, which ALSO fires on
		// the front end. That script depends on `wp-editor`, so every front-end
		// page loads the block-editor stack and registers the `core/editor`
		// data store. WooCommerce's cart resolver treats a registered
		// `core/editor` store as "we are in the editor" (isEditor()) and seeds
		// the cart with hard-coded PREVIEW data (Beanie/Cap sample products)
		// instead of fetching the real cart — intermittently corrupting the
		// block checkout's Order Summary (race between editor.min.js executing
		// and the checkout block mounting). Strip the editor-only AI assets
		// from the front end; the plugin keeps working normally in wp-admin.
		$strip_ai_editor_assets = static function (): void {
			if ( is_admin() ) {
				return;
			}
			wp_dequeue_script( 'ai_type_ahead' );
			wp_deregister_script( 'ai_type_ahead' );
			wp_dequeue_style( 'ai_type_ahead' );
		};
		// enqueue_block_assets: runs right after the AI plugin's own callback
		// (nested inside wp_enqueue_scripts@10); wp_enqueue_scripts@1000 is a
		// second pass in case another actor enqueues it later.
		add_action( 'enqueue_block_assets', $strip_ai_editor_assets, 1000 );
		add_action( 'wp_enqueue_scripts', $strip_ai_editor_assets, 1000 );
	}

	/** Register the WC Block checkout integration. */
	private static function boot_block_integration(): void {
		$block_integration = new BlockIntegration();
		$register          = static function () use ( $block_integration ) {
			if ( ! class_exists( '\\Automattic\\WooCommerce\\Blocks\\Package' ) ) {
				return;
			}
			add_action(
				'woocommerce_blocks_checkout_block_registration',
				static function ( $registry ) use ( $block_integration ) {
					$registry->register( $block_integration );
				}
			);
		};
		// woocommerce_blocks_loaded has already fired by the time boot() runs
		// (see boot_order_meta()), so waiting for it never registered the
		// integration: the selector only loaded on checkout pages that held the
		// widget block itself, as a block view script.
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$register();
		} else {
			add_action( 'woocommerce_blocks_loaded', $register );
		}
		// Also bind the runtime-config printer directly to wp_footer — independent
		// of WC's IntegrationRegistry timing. Guarantees the inline <script>
		// lands before our frontend.js executes.
		add_action( 'wp_footer', array( $block_integration, 'print_runtime_config' ), 5 );
		add_action( 'admin_print_footer_scripts', array( $block_integration, 'print_runtime_config' ), 5 );
	}

	public static function activate(): void {
		self::migrate_legacy_data();

		self::seed_modules();

		// Run the filter module's one-shot attribute migrations (idempotent —
		// gated by fcpf_migrated_v1 / fcpf_migrated_caliber_v1 option flags).
		if ( self::on( 'filter' ) ) {
			require_once FFL_CORE_DIR . 'includes/filter/bootstrap.php';
			if ( function_exists( 'fcpf_on_activate' ) ) {
				fcpf_on_activate();
			}
		}

		// Seed the pa_condition taxonomy and its 5 condition terms.
		require_once FFL_CORE_DIR . 'includes/catalog/class-condition.php';
		\FflCore\Catalog\Condition::seed();

		if ( false === get_option( 'ffl_core_api_endpoint' ) ) {
			update_option( 'ffl_core_api_endpoint', '' );
		}
		// The client id and the key are NOT seeded, deliberately. Both are issued
		// by the data service's console, per store, and travel one way — console → here.
		// Seeding them meant every fresh install started life holding one shop's
		// identity and a locally generated 48-character value that the API has
		// never heard of: the settings screen said "A key is stored" and the first
		// real call came back 401 'bad signature'. Absent is the honest state, and
		// the screen now says so.
		//
		// Existing sites are untouched: this only ever ran when the option row was
		// missing, and it never overwrote a saved value.
	}

	/**
	 * Decided once, on the first activation that finds no module option: a site
	 * that already has the plugin's settings keeps every module on, a new install
	 * starts from FRESH. Never re-decided afterwards.
	 */
	public static function seed_modules(): void {
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, false === get_option( 'ffl_core_api_endpoint' ) ? self::FRESH : array() );
		}
	}

	/**
	 * Migrate option + order-meta keys from the legacy 'osa_ffl_*' / '_osa_ffl_*'
	 * prefix to 'ffl_core_*' / '_ffl_core_*'. Idempotent — only copies when the
	 * new key isn't already set.
	 */
	private static function migrate_legacy_data(): void {
		global $wpdb;

		$option_map = array(
			'osa_ffl_api_endpoint'                 => 'ffl_core_api_endpoint',
			'osa_ffl_api_client_id'                => 'ffl_core_api_client_id',
			'osa_ffl_api_hmac_secret'              => 'ffl_core_api_hmac_secret',
			'osa_ffl_in_store_pickup_license'      => 'ffl_core_in_store_pickup_license',
			'osa_ffl_storeapi_last_register_ts'    => 'ffl_core_storeapi_last_register_ts',
			'osa_ffl_storeapi_last_register_status'=> 'ffl_core_storeapi_last_register_status',
		);
		foreach ( $option_map as $old => $new ) {
			if ( false === get_option( $new ) ) {
				$value = get_option( $old );
				if ( false !== $value ) {
					update_option( $new, $value, false );
				}
			}
		}

		$meta_map = array(
			'osa_ffl_uploaded_documents' => 'ffl_core_uploaded_documents',
			'osa_ffl_cr_review_id'       => 'ffl_core_cr_review_id',
		);
		foreach ( $meta_map as $old => $new ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->postmeta} SET meta_key = %s WHERE meta_key = %s",
					$new,
					$old
				)
			);
			$ot = $wpdb->prefix . 'wc_orders_meta';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $ot ) ) === $ot ) {
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$ot} SET meta_key = %s WHERE meta_key = %s", // phpcs:ignore WordPress.DB.PreparedSQL -- the table name comes from $wpdb.
						$new,
						$old
					)
				);
			}
		}

		// Rename legacy serial itemmeta keys. Before each rename, drop any legacy
		// row whose item ALREADY carries the target key, so the rename can't create
		// a duplicate row (a single get_post_meta read would then return the wrong
		// one). The native/newer key is kept; the legacy duplicate is removed.
		$wpdb->query(
			"DELETE m FROM {$wpdb->prefix}woocommerce_order_itemmeta m
			 INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta t
			   ON t.order_item_id = m.order_item_id AND t.meta_key = '_ffl_core_serials'
			 WHERE m.meta_key = '_osa_ffl_serials'"
		);
		$wpdb->query(
			"UPDATE {$wpdb->prefix}woocommerce_order_itemmeta
			 SET meta_key = '_ffl_core_serials' WHERE meta_key = '_osa_ffl_serials'"
		);

		$wpdb->query(
			"DELETE m FROM {$wpdb->prefix}woocommerce_order_itemmeta m
			 INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta t
			   ON t.order_item_id = m.order_item_id AND t.meta_key = 'firearm_serials'
			 WHERE m.meta_key = '_ffl_core_serials'"
		);
		$wpdb->query(
			"UPDATE {$wpdb->prefix}woocommerce_order_itemmeta
			 SET meta_key = 'firearm_serials' WHERE meta_key = '_ffl_core_serials'"
		);

		// Rewrite legacy block-name references in post content. The Checkout
		// page (or any other page that placed the block before the rename)
		// still carries <!-- wp:osa-ffl/checkout-widget --> markers which
		// WC's block parser can't match against the renamed block. Safe to
		// run repeatedly — REPLACE() is a no-op once the strings are gone.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->posts}
				 SET post_content = REPLACE(REPLACE(post_content, %s, %s), %s, %s)
				 WHERE post_content LIKE %s",
				'wp:osa-ffl/checkout-widget',
				'wp:ffl-core/checkout-widget',
				'wp-block-osa-ffl-checkout-widget',
				'wp-block-ffl-core-checkout-widget',
				'%osa-ffl/checkout-widget%'
			)
		);

		// Schedule the daily sell-photo retention cleanup (paired with the
		// wp_clear_scheduled_hook in deactivate()). Literal hook string — SellAjax
		// may not be loaded in this activation code path. SellAjax also re-checks
		// this on admin_init so sites updated (not reactivated) into this version
		// still get it.
		if ( ! wp_next_scheduled( 'ffl_core_sell_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'ffl_core_sell_cleanup' );
		}

		// Import the bundled FFL list in the background (FflDirectory::IMPORT_HOOK;
		// the class is not loaded during activation). It skips itself once a
		// list is in place.
		if ( ! wp_next_scheduled( 'ffl_core_ffl_directory_import' ) ) {
			wp_schedule_single_event( time(), 'ffl_core_ffl_directory_import' );
		}
	}

	public static function deactivate(): void {
		if ( function_exists( 'fcpf_on_deactivate' ) ) {
			fcpf_on_deactivate();
		}
		// Literal hook string — SellAjax may not be loaded in this code path.
		wp_clear_scheduled_hook( 'ffl_core_sell_cleanup' );
		wp_clear_scheduled_hook( 'ffl_core_ffl_directory_import' );
	}
}
