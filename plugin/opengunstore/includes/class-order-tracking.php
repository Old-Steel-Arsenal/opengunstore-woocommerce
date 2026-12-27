<?php
/**
 * Track an Order (/order-tracking/): guest order lookup + status board.
 *
 * Renders via the `osa/order-tracking` dynamic block (registered from
 * includes/blocks/order-tracking/, which also carries the feature CSS) or the
 * legacy `[osa_order_tracking]` shortcode. The theme provides the page
 * template (templates/page-order-tracking.html) that places the block.
 *
 * Shipment data, in priority order:
 *   1. ShipStation V1 API  — /shipments?orderNumber= (needs key+secret).
 *   2. `_osa_shipments`    — persisted by our woocommerce_shipstation_shipnotify
 *                            hook (the stock integration only writes an order
 *                            note unless the WC Shipment Tracking plugin exists).
 *   3. Legacy `_tracking_number` / `_tracking_provider` / `_date_shipped` meta.
 *   4. Order-note parsing  — "... shipped via UPS on <date> with tracking
 *                            number X (Shipstation)." for historical orders.
 * Each number is then enriched via the ShipStation V2 API (labels lookup +
 * label track: live status, estimated and actual delivery dates).
 *
 * Credentials: `osa_shipstation_api` option { key, secret, v2_key } and/or
 * constants OSA_SHIPSTATION_API_KEY / OSA_SHIPSTATION_API_SECRET /
 * OSA_SHIPSTATION_V2_KEY.
 *
 * Design source: the "Current Site" design project
 * → editable/Track an Order.dc.html.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class OrderTracking {

	public const PAGE_SLUG = 'order-tracking';
	public const BLOCK     = 'osa/order-tracking';

	public const OPTION_API     = 'osa_shipstation_api';
	/** ShipstationLanes::STATUS, named here because that module can be off. */
	private const STATUS_WAITING = 'awaiting-stock';
	public const META_SHIPMENTS = '_osa_shipments';
	public const META_DELIVERED = '_osa_delivered';

	private const STAGES = 5; // Placed · Paid · Packed · Shipped · Delivered.

	public function register(): void {
		add_shortcode( 'osa_order_tracking', array( self::class, 'render' ) );
		add_action( 'template_redirect', array( self::class, 'nocache' ) );
		add_action( 'woocommerce_shipstation_shipnotify', array( self::class, 'on_shipnotify' ), 10, 2 );
		add_action( 'init', array( self::class, 'register_block' ), 20 );
	}

	/**
	 * Register the dynamic block (skipped while a theme-side copy is still
	 * registered, e.g. mid-deploy).
	 */
	public static function register_block(): void {
		if ( \WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK ) ) {
			return;
		}
		$path = FFL_CORE_DIR . 'includes/blocks/order-tracking';
		if ( file_exists( $path . '/block.json' ) ) {
			register_block_type( $path );
		}
	}

	/**
	 * The lookup form carries a nonce and the result view shows order details,
	 * so the page must never be served from (or stored in) the page cache.
	 */
	public static function nocache(): void {
		if ( ! is_page( self::PAGE_SLUG ) ) {
			return;
		}
		nocache_headers();
		do_action( 'litespeed_control_set_nocache', 'ffl-core order tracking page' );
	}

	/**
	 * ShipStation's ship-notify hook: capture under the order lock the
	 * drop-ship status webhook also takes, so a store parcel and a drop-ship
	 * parcel landing together cannot overwrite each other's number. A lock
	 * still busy after the wait does not drop the notify (ShipStation sends it
	 * once) — it captures unlocked, which the stored-row merge below still
	 * mostly protects.
	 *
	 * @param mixed $order         WC_Order (per the integration's do_action).
	 * @param mixed $tracking_data { tracking_number, carrier, ship_date, xml }.
	 */
	public static function on_shipnotify( $order, $tracking_data ): void {
		$id     = $order instanceof \WC_Order ? (int) $order->get_id() : 0;
		$locked = $id > 0 && self::lock_order( $id );
		try {
			self::capture_shipnotify( $order, $tracking_data );
		} finally {
			if ( $locked ) {
				self::unlock_order( $id );
			}
		}
	}

	/**
	 * Persist a ship-notify payload to order meta. Appends per package (dedup
	 * by tracking number) so split shipments keep every label. Callers hold
	 * the order lock; the list is merged with what is STORED right now, not
	 * only with the copy this order object was loaded with.
	 *
	 * @param mixed $order         WC_Order.
	 * @param mixed $tracking_data { tracking_number, carrier, ship_date, xml }.
	 * @return bool Whether a new number was added.
	 */
	public static function capture_shipnotify( $order, $tracking_data ): bool {
		if ( ! $order instanceof \WC_Order || ! is_array( $tracking_data ) || empty( $tracking_data['tracking_number'] ) ) {
			return false;
		}
		$shipments = self::merge_shipments( self::stored_shipments( $order ), $order->get_meta( self::META_SHIPMENTS ) );
		$entry     = array(
			'number'  => wc_clean( (string) $tracking_data['tracking_number'] ),
			'carrier' => wc_clean( strtolower( (string) ( $tracking_data['carrier'] ?? '' ) ) ),
			'ts'      => absint( $tracking_data['ship_date'] ?? time() ),
		);
		if ( in_array( $entry['number'], array_column( $shipments, 'number' ), true ) ) {
			return false;
		}
		$shipments[] = $entry;
		$order->update_meta_data( self::META_SHIPMENTS, $shipments );
		$order->save_meta_data();
		return true;
	}

	/**
	 * Union of two shipment lists by tracking number, first seen wins.
	 *
	 * @param mixed $a
	 * @param mixed $b
	 * @return array<int,array<string,mixed>>
	 */
	public static function merge_shipments( $a, $b ): array {
		$out  = array();
		$seen = array();
		foreach ( array_merge( is_array( $a ) ? $a : array(), is_array( $b ) ? $b : array() ) as $row ) {
			$number = is_array( $row ) ? (string) ( $row['number'] ?? '' ) : '';
			if ( '' === $number || isset( $seen[ $number ] ) ) {
				continue;
			}
			$seen[ $number ] = true;
			$out[]           = $row;
		}
		return $out;
	}

	/**
	 * `_osa_shipments` as stored in the database now (the data store's own
	 * meta read, which leaves the order object's pending changes alone).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function stored_shipments( \WC_Order $order ): array {
		$store = method_exists( $order, 'get_data_store' ) ? $order->get_data_store() : null;
		if ( ! is_object( $store ) || ! method_exists( $store, 'read_meta' ) ) {
			return array();
		}
		foreach ( (array) $store->read_meta( $order ) as $row ) {
			if ( self::META_SHIPMENTS === ( $row->meta_key ?? '' ) ) {
				$value = maybe_unserialize( $row->meta_value );
				return is_array( $value ) ? $value : array();
			}
		}
		return array();
	}

	/* ---------------------------------------------------------------------
	 * Per-order lock — every writer of an order's whole-array metas
	 * (`_osa_shipments` here; the drop-ship legs/events in StatusWebhook)
	 * read-modify-writes the whole array, so two at once lose one's write.
	 * ------------------------------------------------------------------- */

	public const LOCK_WAIT = 5;

	/** MySQL named lock; no $wpdb (unit tests) → nothing to serialise, proceed. */
	public static function lock_order( int $order_id ): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return true;
		}
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name( $order_id ), self::LOCK_WAIT ) );
	}

	public static function unlock_order( int $order_id ): void {
		global $wpdb;
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'query' ) ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $order_id ) ) );
		}
	}

	/** Server-wide name, scoped to this site's tables (≤ 64 chars). */
	private static function lock_name( int $order_id ): string {
		global $wpdb;
		$site = ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '.' . ( is_object( $wpdb ) ? (string) $wpdb->prefix : '' );
		return 'ffl_ds_' . md5( $site ) . '_' . $order_id;
	}

	/* ---------------------------------------------------------------------
	 * Rendering entry (block render.php + shortcode)
	 * ------------------------------------------------------------------- */

	public static function render(): string {
		$error  = '';
		$order  = null;
		$number = '';
		$email  = '';

		if ( 'POST' === strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) && isset( $_POST['osa_trk_nonce'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared against a literal.
			$number = isset( $_POST['osa_trk_order'] ) ? wc_clean( wp_unslash( $_POST['osa_trk_order'] ) ) : '';
			$email  = isset( $_POST['osa_trk_email'] ) ? sanitize_email( wp_unslash( $_POST['osa_trk_email'] ) ) : '';

			if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['osa_trk_nonce'] ) ), 'osa-order-tracking' ) ) {
				$error = __( 'Your session expired — please submit the form again.', 'opengunstore' );
			} elseif ( '' === $number || '' === $email ) {
				$error = __( 'Enter both your order number and the email used at checkout.', 'opengunstore' );
			} elseif ( self::is_throttled( (string) $email ) ) {
				$error = __( 'Too many lookups. Please wait a few minutes and try again.', 'opengunstore' );
			} else {
				$order = self::find_order( (string) $number, (string) $email );
				if ( $order ) {
					// Found: the lookup was the customer's own, and is not held against the email.
					RateLimit::undo( 'trk_email', strtolower( trim( (string) $email ) ), HOUR_IN_SECONDS );
				} else {
					$error = __( 'No order matches that number and email. Double-check both — the email must match your checkout email.', 'opengunstore' );
				}
			}
		}

		ob_start();
		echo '<div class="trk-order">';
		self::render_masthead( (string) $number, (string) $email );
		if ( $error ) {
			printf(
				'<div class="trk-error" role="alert"><span class="trk-error__mark"></span><span>%s</span></div>',
				esc_html( $error )
			);
		}
		if ( $order ) {
			self::render_board( $order );
		}
		echo '</div>';
		return (string) ob_get_clean();
	}

	/**
	 * Look up an order by customer-typed number + billing email.
	 * Accepts "1234", "#1234", or "WEB-1234" style input.
	 */
	private static function find_order( string $number, string $email ): ?\WC_Order {
		$id = absint( (string) preg_replace( '/\D/', '', $number ) );
		if ( ! $id ) {
			return null;
		}
		$order = wc_get_order( $id );
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		$billing = strtolower( trim( $order->get_billing_email() ) );
		if ( '' === $billing || strtolower( trim( $email ) ) !== $billing ) {
			return null;
		}
		return $order;
	}

	/* ---------------------------------------------------------------------
	 * Throttle: 10 lookups / 10 minutes per address, 10 / hour per email
	 * ------------------------------------------------------------------- */

	/**
	 * Counts this lookup, before the order is read, so lookups sent at the same
	 * moment each get their own number. The email bucket is what stops order
	 * numbers being walked for a known address from many connections at once;
	 * render() gives the count back when the order is found, so only wrong
	 * guesses use it up.
	 *
	 * lazy: ten wrong guesses naming someone's email still stop that email's
	 * lookups for the hour; the way out is a signed link in the order emails.
	 */
	private static function is_throttled( string $email ): bool {
		$by_ip    = RateLimit::hit( 'trk_ip', RateLimit::ip(), 10 * MINUTE_IN_SECONDS );
		$by_email = RateLimit::hit( 'trk_email', strtolower( trim( $email ) ), HOUR_IN_SECONDS );
		return $by_ip > 10 || $by_email > 10;
	}

	/* ---------------------------------------------------------------------
	 * ShipStation V1 API (ssapi.shipstation.com) — shipment discovery
	 * ------------------------------------------------------------------- */

	/** @return array{0:string,1:string}|null */
	private static function api_creds(): ?array {
		if ( defined( 'OSA_SHIPSTATION_API_KEY' ) && defined( 'OSA_SHIPSTATION_API_SECRET' ) && OSA_SHIPSTATION_API_KEY ) {
			return array( OSA_SHIPSTATION_API_KEY, OSA_SHIPSTATION_API_SECRET );
		}
		$opt = get_option( self::OPTION_API );
		if ( is_array( $opt ) && ! empty( $opt['key'] ) && ! empty( $opt['secret'] ) ) {
			return array( (string) $opt['key'], (string) $opt['secret'] );
		}
		return null;
	}

	/**
	 * Live shipments from the V1 API (GET /shipments?orderNumber=), cached.
	 * Same entry shape as get_shipments() plus `service`. Empty array = the
	 * API answered "no live shipments"; null = unavailable/unconfigured.
	 */
	private static function api_shipments( \WC_Order $order ): ?array {
		$creds = self::api_creds();
		if ( ! $creds ) {
			return null;
		}
		if ( ! in_array( $order->get_status(), array( 'processing', self::STATUS_WAITING, 'completed', 'ffl-required' ), true ) ) {
			return null;
		}

		$cache_key = 'osa_trk_ss_' . $order->get_id();
		$cached    = get_transient( $cache_key );
		if ( 'FAIL' === $cached ) {
			return null;
		}
		if ( is_array( $cached ) && array_key_exists( 'shipments', $cached ) ) {
			return $cached['shipments'];
		}

		$response = wp_remote_get(
			add_query_arg(
				array(
					'orderNumber'          => rawurlencode( $order->get_order_number() ),
					'includeShipmentItems' => 'false',
					'pageSize'             => 25,
				),
				'https://ssapi.shipstation.com/shipments'
			),
			array(
				'timeout' => 8,
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $creds[0] . ':' . $creds[1] ),
					'Accept'        => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			set_transient( $cache_key, 'FAIL', 5 * MINUTE_IN_SECONDS );
			return null;
		}

		$body      = json_decode( wp_remote_retrieve_body( $response ), true );
		$shipments = array();
		foreach ( (array) ( $body['shipments'] ?? array() ) as $s ) {
			if ( ! empty( $s['voided'] ) || empty( $s['trackingNumber'] ) ) {
				continue;
			}
			// ShipStation's orderNumber filter is a starts-with match; require exact.
			if ( isset( $s['orderNumber'] ) && (string) $s['orderNumber'] !== (string) $order->get_order_number() ) {
				continue;
			}
			$shipments[] = array(
				'number'  => (string) $s['trackingNumber'],
				'carrier' => strtolower( (string) ( $s['carrierCode'] ?? '' ) ),
				'ts'      => ! empty( $s['shipDate'] ) ? (int) strtotime( (string) $s['shipDate'] ) : 0,
				'service' => self::pretty_service( (string) ( $s['serviceCode'] ?? '' ), (string) ( $s['carrierCode'] ?? '' ) ),
			);
		}
		set_transient( $cache_key, array( 'shipments' => $shipments ), 15 * MINUTE_IN_SECONDS );
		return $shipments;
	}

	/**
	 * "ups_ground" → "Ground"; "fedex_2day" → "2Day".
	 */
	private static function pretty_service( string $service_code, string $carrier_code ): string {
		if ( '' === $service_code ) {
			return '';
		}
		$service = str_replace( '_', ' ', $service_code );
		$carrier = str_replace( '_', ' ', strtolower( $carrier_code ) );
		if ( $carrier && 0 === strpos( $service, $carrier . ' ' ) ) {
			$service = substr( $service, strlen( $carrier ) + 1 );
		}
		return str_ireplace( array( '2day', '3day' ), array( '2Day', '3Day' ), ucwords( trim( $service ) ) );
	}

	/* ---------------------------------------------------------------------
	 * ShipStation V2 API (api.shipstation.com) — live status enrichment
	 * ------------------------------------------------------------------- */

	private static function v2_key(): ?string {
		if ( defined( 'OSA_SHIPSTATION_V2_KEY' ) && OSA_SHIPSTATION_V2_KEY ) {
			return (string) OSA_SHIPSTATION_V2_KEY;
		}
		$opt = get_option( self::OPTION_API );
		if ( is_array( $opt ) && ! empty( $opt['v2_key'] ) ) {
			return (string) $opt['v2_key'];
		}
		return null;
	}

	private static function v2_get( string $path ): ?array {
		$key = self::v2_key();
		if ( ! $key ) {
			return null;
		}
		$response = wp_remote_get(
			'https://api.shipstation.com/v2/' . ltrim( $path, '/' ),
			array(
				'timeout' => 8,
				'headers' => array(
					'API-Key' => $key,
					'Accept'  => 'application/json',
				),
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $body ) ? $body : null;
	}

	/**
	 * Live status for one tracking number via the V2 label endpoints
	 * (/v2/labels?tracking_number= then /v2/labels/{id}/track — the generic
	 * /v2/tracking endpoint is plan-gated).
	 *
	 * @return array|null {carrier, service, ship_ts, status, est_ts, delivered_ts}
	 */
	private static function v2_status( string $tracking_number ): ?array {
		if ( '' === $tracking_number || ! self::v2_key() ) {
			return null;
		}
		$cache_key = 'osa_trk_v2_' . md5( $tracking_number );
		$cached    = get_transient( $cache_key );
		if ( 'FAIL' === $cached ) {
			return null;
		}
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$labels = self::v2_get( 'labels?tracking_number=' . rawurlencode( $tracking_number ) );
		$label  = null;
		foreach ( (array) ( $labels['labels'] ?? array() ) as $l ) {
			if ( (string) ( $l['tracking_number'] ?? '' ) === $tracking_number && empty( $l['voided'] ) ) {
				$label = $l;
				break;
			}
		}
		if ( ! $label ) {
			set_transient( $cache_key, 'FAIL', 5 * MINUTE_IN_SECONDS );
			return null;
		}

		$out = array(
			'carrier'      => strtolower( (string) ( $label['carrier_code'] ?? '' ) ),
			'service'      => self::pretty_service( (string) ( $label['service_code'] ?? '' ), (string) ( $label['carrier_code'] ?? '' ) ),
			'ship_ts'      => ! empty( $label['ship_date'] ) ? (int) strtotime( (string) $label['ship_date'] ) : 0,
			'status'       => strtolower( (string) ( $label['tracking_status'] ?? '' ) ),
			'est_ts'       => 0,
			'delivered_ts' => 0,
		);

		$track = self::v2_get( 'labels/' . rawurlencode( (string) $label['label_id'] ) . '/track' );
		if ( is_array( $track ) ) {
			if ( ! empty( $track['estimated_delivery_date'] ) ) {
				$out['est_ts'] = (int) strtotime( (string) $track['estimated_delivery_date'] );
			}
			if ( ! empty( $track['actual_delivery_date'] ) ) {
				$out['delivered_ts'] = (int) strtotime( (string) $track['actual_delivery_date'] );
				$out['status']       = 'delivered';
			} elseif ( 'DE' === (string) ( $track['status_code'] ?? '' ) ) {
				$out['status'] = 'delivered';
			}
		}

		set_transient( $cache_key, $out, 15 * MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * Merge live V2 status into shipment entries.
	 */
	private static function v2_enrich( array $shipments ): array {
		foreach ( $shipments as &$s ) {
			$v2 = self::v2_status( (string) ( $s['number'] ?? '' ) );
			if ( ! $v2 ) {
				continue;
			}
			if ( ! empty( $v2['carrier'] ) ) {
				$s['carrier'] = $v2['carrier'];
			}
			if ( empty( $s['service'] ) && ! empty( $v2['service'] ) ) {
				$s['service'] = $v2['service'];
			}
			if ( empty( $s['ts'] ) && ! empty( $v2['ship_ts'] ) ) {
				$s['ts'] = $v2['ship_ts'];
			}
			$s['status']       = $v2['status'];
			$s['est_ts']       = $v2['est_ts'];
			$s['delivered_ts'] = $v2['delivered_ts'];
		}
		unset( $s );
		return $shipments;
	}

	/* ---------------------------------------------------------------------
	 * Shipment discovery (V1 API → hook meta → legacy meta → order notes)
	 * ------------------------------------------------------------------- */

	/** @return array<int, array{number:string, carrier:string, ts:int}> */
	private static function get_shipments( \WC_Order $order ): array {
		$api = self::api_shipments( $order );
		if ( is_array( $api ) && $api ) {
			return $api;
		}

		return self::discover_shipments( $order );
	}

	/**
	 * Local discovery only — hook meta, then legacy meta, then order notes.
	 * Makes no HTTP request, so it is safe on the transactional-mail path,
	 * where a network round trip would sit inside wp_mail().
	 *
	 * @return array<int, array{number:string, carrier:string, ts:int}>
	 */
	public static function shipments_for( \WC_Order $order ): array {
		return self::discover_shipments( $order );
	}

	/** @return array<int, array{number:string, carrier:string, ts:int}> */
	private static function discover_shipments( \WC_Order $order ): array {
		$shipments = $order->get_meta( self::META_SHIPMENTS );
		if ( is_array( $shipments ) && $shipments ) {
			return array_values( $shipments );
		}

		$legacy = (string) $order->get_meta( '_tracking_number' );
		if ( $legacy ) {
			$ts = $order->get_meta( '_date_shipped' );
			return array(
				array(
					'number'  => $legacy,
					'carrier' => strtolower( (string) $order->get_meta( '_tracking_provider' ) ),
					'ts'      => is_numeric( $ts ) ? (int) $ts : 0,
				),
			);
		}

		$found = array();
		$notes = wc_get_order_notes(
			array(
				'order_id' => $order->get_id(),
				'limit'    => 50,
			)
		);
		foreach ( array_reverse( $notes ) as $note ) { // Oldest first.
			if ( preg_match( '/shipped via\s+(.+?)\s+on\s+(.+?)\s+with tracking number\s+(\S+?)(?:\s*\(Shipstation\))?\.?\s*$/im', (string) $note->content, $m ) ) {
				$number = rtrim( $m[3], '.' );
				foreach ( $found as $existing ) {
					if ( $existing['number'] === $number ) {
						continue 2;
					}
				}
				$found[] = array(
					'number'  => $number,
					'carrier' => strtolower( trim( $m[1] ) ),
					'ts'      => (int) ( strtotime( $m[2] ) ?: 0 ),
				);
			}
		}
		return $found;
	}

	/* ---------------------------------------------------------------------
	 * Board model
	 * ------------------------------------------------------------------- */

	/**
	 * Map a real order onto the design's board model.
	 * Stage indexes: 0 Placed · 1 Paid · 2 Packed · 3 Shipped · 4 Delivered.
	 */
	private static function board_state( \WC_Order $order, array $shipments ): array {
		$status    = $order->get_status();
		$paid_date = $order->get_date_paid();
		$tracking  = $shipments ? (string) $shipments[ count( $shipments ) - 1 ]['number'] : '';
		$shipped   = $shipments ? (int) $shipments[ count( $shipments ) - 1 ]['ts'] : 0;

		// Delivered: every package reports delivered via the V2 API — or the
		// manual `_osa_delivered` meta (timestamp or date string) forces it.
		$delivered_ts = 0;
		$est_ts       = 0;
		if ( $shipments ) {
			$all_delivered = true;
			foreach ( $shipments as $s ) {
				if ( ! empty( $s['delivered_ts'] ) || 'delivered' === ( $s['status'] ?? '' ) ) {
					$delivered_ts = max( $delivered_ts, (int) ( $s['delivered_ts'] ?? 0 ) );
				} else {
					$all_delivered = false;
					$est_ts        = max( $est_ts, (int) ( $s['est_ts'] ?? 0 ) );
				}
			}
			// Waiting for stock: a distributor's parcel may have arrived, the rest has not shipped.
			if ( ! $all_delivered || self::STATUS_WAITING === $status ) {
				$delivered_ts = 0;
			}
		}
		$delivered = $delivered_ts ?: $order->get_meta( self::META_DELIVERED );

		$shipped_label = '';
		if ( $shipped ) {
			$shipped_label = date_i18n( 'M j, Y', $shipped );
		} elseif ( $order->get_date_completed() ) {
			$shipped_label = $order->get_date_completed()->date_i18n( 'M j, Y' );
		}

		$state = array(
			'current'       => 0,
			'badge'         => __( 'Received', 'opengunstore' ),
			'done'          => false,
			'est'           => '',
			'terminal'      => '',
			'shipped_day'   => $shipped ? date_i18n( 'M j', $shipped ) : ( $order->get_date_completed() ? $order->get_date_completed()->date_i18n( 'M j' ) : '' ),
			'delivered_day' => '',
		);

		if ( in_array( $status, array( 'cancelled', 'refunded', 'failed' ), true ) ) {
			$labels            = array(
				'cancelled' => __( 'This order was cancelled. If that\'s unexpected, contact us and we\'ll sort it out.', 'opengunstore' ),
				'refunded'  => __( 'This order was refunded in full.', 'opengunstore' ),
				'failed'    => __( 'Payment for this order didn\'t go through. No charge was made — try placing it again.', 'opengunstore' ),
			);
			$state['terminal'] = $labels[ $status ];
			$state['badge']    = ucfirst( $status );
			$state['current']  = $paid_date ? 1 : 0;
			return $state;
		}

		if ( $delivered ) {
			$state['current']       = 4;
			$state['badge']         = __( 'Delivered', 'opengunstore' );
			$state['done']          = true;
			$date                   = is_numeric( $delivered ) ? date_i18n( 'M j, Y', (int) $delivered ) : (string) $delivered;
			$state['delivered_day'] = is_numeric( $delivered ) ? date_i18n( 'M j', (int) $delivered ) : (string) $delivered;
			/* translators: %s: delivery date. */
			$state['est'] = sprintf( __( 'Delivered — %s', 'opengunstore' ), $date );
		} elseif ( 'completed' === $status ) {
			$state['current'] = 3;
			$state['badge']   = $tracking ? __( 'In Transit', 'opengunstore' ) : __( 'Shipped', 'opengunstore' );
			if ( $est_ts ) {
				/* translators: %s: estimated delivery date. */
				$state['est'] = sprintf( __( 'Est. Delivery — %s', 'opengunstore' ), date_i18n( 'M j, Y', $est_ts ) );
			} elseif ( $shipped_label ) {
				/* translators: %s: ship date. */
				$state['est'] = sprintf( __( 'Shipped — %s', 'opengunstore' ), $shipped_label );
			}
		} elseif ( 'processing' === $status ) {
			$state['current'] = 2;
			$state['badge']   = __( 'Preparing', 'opengunstore' );
			$state['est']     = __( 'Ships in 1–2 business days', 'opengunstore' );
		} elseif ( self::STATUS_WAITING === $status ) {
			$state['current'] = 2;
			$state['badge']   = __( 'Waiting for Stock', 'opengunstore' );
			$state['est']     = __( 'Ships after your items arrive at our store', 'opengunstore' );
		} elseif ( 'ffl-required' === $status ) {
			$state['current'] = 2;
			$state['badge']   = __( 'Action Needed', 'opengunstore' );
			$state['est']     = __( 'FFL dealer details required — check your email', 'opengunstore' );
		} elseif ( 'on-hold' === $status ) {
			$state['current'] = 1;
			$state['badge']   = __( 'On Hold', 'opengunstore' );
			$state['est']     = __( 'Awaiting payment confirmation', 'opengunstore' );
		} elseif ( $paid_date ) { // A status we do not know, already paid.
			$state['current'] = 1;
		} else { // pending & anything unknown.
			$state['current'] = 1;
			$state['badge']   = __( 'Awaiting Payment', 'opengunstore' );
			$state['est']     = __( 'Complete payment to begin processing', 'opengunstore' );
		}

		return $state;
	}

	/* ---------------------------------------------------------------------
	 * Renderers
	 * ------------------------------------------------------------------- */

	private static function render_masthead( string $number, string $email ): void {
		?>
		<div class="trk-masthead">
			<div class="trk-masthead__intro">
				<p class="trk-masthead__eyebrow"><a href="<?php echo esc_url( home_url( '/' ) ); ?>">Home</a> &rarr; Account &rarr; Track an Order</p>
				<h1 class="trk-masthead__title">Track an Order</h1>
				<p class="trk-masthead__sub">Enter your order number and the email used at checkout to see live status.</p>
			</div>
			<form class="trk-masthead__form" method="post" action="">
				<div class="trk-field">
					<label class="trk-field__label" for="osa-trk-order">Order Number</label>
					<input class="trk-input" id="osa-trk-order" name="osa_trk_order" type="text" inputmode="numeric" autocomplete="off" placeholder="e.g. 2481" value="<?php echo esc_attr( $number ); ?>" />
				</div>
				<div class="trk-field">
					<label class="trk-field__label" for="osa-trk-email">Email Address</label>
					<input class="trk-input" id="osa-trk-email" name="osa_trk_email" type="email" autocomplete="email" placeholder="you@email.com" value="<?php echo esc_attr( $email ); ?>" />
				</div>
				<?php wp_nonce_field( 'osa-order-tracking', 'osa_trk_nonce', false ); ?>
				<button class="osa-btn trk-btn" type="submit">Track &rarr;</button>
			</form>
		</div>
		<?php
	}

	private static function render_board( \WC_Order $order ): void {
		$shipments = self::v2_enrich( self::get_shipments( $order ) );
		$state     = self::board_state( $order, $shipments );

		$count = 0;
		foreach ( $order->get_items() as $item ) {
			$count += $item->get_quantity();
		}
		$placed    = $order->get_date_created() ? $order->get_date_created()->date_i18n( 'M j, Y' ) : '';
		$dest_city = self::dest_city( $order );
		$meta_bits = array_filter(
			array(
				/* translators: %s: order placed date. */
				$placed ? sprintf( __( 'Placed %s', 'opengunstore' ), $placed ) : '',
				/* translators: %d: item count. */
				sprintf( _n( '%d item', '%d items', $count, 'opengunstore' ), $count ),
				/* translators: %s: destination city. */
				$dest_city ? sprintf( __( 'Ships to %s', 'opengunstore' ), $dest_city ) : '',
			)
		);
		?>
		<div class="trk-orderhead">
			<div>
				<p class="trk-orderhead__eyebrow">Order</p>
				<h2 class="trk-orderhead__num">#<?php echo esc_html( $order->get_order_number() ); ?></h2>
				<p class="trk-orderhead__meta"><?php echo esc_html( implode( '   ·   ', $meta_bits ) ); ?></p>
			</div>
			<div class="trk-orderhead__right">
				<span class="trk-badge<?php echo $state['done'] ? ' trk-badge--done' : ''; ?>"><span class="trk-badge__dot"></span><?php echo esc_html( $state['badge'] ); ?></span>
				<?php if ( $state['est'] ) : ?>
					<span class="trk-orderhead__est"><?php echo esc_html( $state['est'] ); ?></span>
				<?php endif; ?>
			</div>
		</div>
		<?php

		if ( $state['terminal'] ) {
			printf(
				'<div class="trk-error" role="status"><span class="trk-error__mark"></span><span>%s</span></div>',
				esc_html( $state['terminal'] )
			);
		} else {
			self::render_stepper( $order, $state );
		}

		echo '<div class="trk-cols">';
		self::render_items( $order );
		echo '<div class="trk-stack">';
		self::render_shipping( $order, $shipments );
		self::render_totals( $order );
		echo '</div></div>';
	}

	private static function render_stepper( \WC_Order $order, array $state ): void {
		$labels = array(
			__( 'Placed', 'opengunstore' ),
			__( 'Paid', 'opengunstore' ),
			__( 'Packed', 'opengunstore' ),
			__( 'Shipped', 'opengunstore' ),
			__( 'Delivered', 'opengunstore' ),
		);

		$dates = array(
			$order->get_date_created() ? $order->get_date_created()->date_i18n( 'M j' ) : '—',
			$order->get_date_paid() ? $order->get_date_paid()->date_i18n( 'M j' ) : '—',
			'—',
			$state['shipped_day'] ?: '—',
			$state['delivered_day'] ?: '—',
		);

		$current = (int) $state['current'];
		$fill    = max( 0, min( 100, ( $current / ( self::STAGES - 1 ) ) * 100 ) );
		?>
		<div class="trk-panel trk-stepper">
			<div class="trk-panel__head"><p class="trk-panel__title">Shipment Progress</p></div>
			<div class="trk-panel__body">
				<div class="trk-steps">
					<div class="trk-steps__rail"><div class="trk-steps__rail-fill" style="width:<?php echo esc_attr( (string) $fill ); ?>%"></div></div>
					<div class="trk-steps__row">
						<?php
						foreach ( $labels as $i => $label ) :
							$cls = $i < $current ? 'is-done' : ( $i === $current ? 'is-current' : 'is-upcoming' );
							if ( $state['done'] && $i === $current ) {
								$cls = 'is-done is-current';
							}
							?>
							<div class="trk-step <?php echo esc_attr( $cls ); ?>">
								<span class="trk-step__node"></span>
								<span class="trk-step__label"><?php echo esc_html( $label ); ?></span>
								<span class="trk-step__date"><?php echo esc_html( $dates[ $i ] ); ?></span>
							</div>
						<?php endforeach; ?>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	private static function render_items( \WC_Order $order ): void {
		?>
		<div class="trk-panel">
			<div class="trk-panel__head"><p class="trk-panel__title">Items in this Order</p></div>
			<div class="trk-panel__body">
				<?php
				foreach ( $order->get_items() as $item ) :
					$product = $item->get_product();
					$img     = $product ? $product->get_image( 'woocommerce_gallery_thumbnail' ) : wc_placeholder_img( 'woocommerce_gallery_thumbnail' );
					$meta    = $product ? self::item_meta_line( $product ) : '';
					$price   = wc_price( (float) $item->get_subtotal(), array( 'currency' => $order->get_currency() ) );
					?>
					<div class="trk-item">
						<span class="trk-item__media"><?php echo wp_kses_post( $img ); ?></span>
						<span>
							<span class="trk-item__name"><?php echo esc_html( $item->get_name() ); ?></span>
							<?php if ( $meta ) : ?>
								<span class="trk-item__meta"><?php echo esc_html( $meta ); ?></span>
							<?php endif; ?>
							<span class="trk-item__qty">Qty <?php echo esc_html( (string) $item->get_quantity() ); ?></span>
						</span>
						<span class="trk-item__price"><?php echo wp_kses_post( $price ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * "7.62×54R · Rifle" style meta line: caliber attribute + primary category.
	 */
	private static function item_meta_line( \WC_Product $product ): string {
		$caliber = $product->get_attribute( 'caliber' );
		$cat     = '';
		$terms   = get_the_terms( $product->get_id(), 'product_cat' );
		if ( $terms && ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				if ( 'uncategorized' !== $term->slug ) {
					$cat = $term->name;
					break;
				}
			}
		}
		return implode( ' · ', array_filter( array( $caliber, $cat ) ) );
	}

	/**
	 * Header meta destination: FFL premise city when shipping to a dealer.
	 */
	private static function dest_city( \WC_Order $order ): string {
		$ffl_city  = (string) $order->get_meta( OrderMeta::KEY_PREMISE_CITY );
		$ffl_state = (string) $order->get_meta( OrderMeta::KEY_PREMISE_STATE );
		if ( $ffl_city ) {
			return trim( $ffl_city . ( $ffl_state ? ', ' . $ffl_state : '' ) );
		}
		$city = $order->get_shipping_city() ?: $order->get_billing_city();
		$st   = $order->get_shipping_state() ?: $order->get_billing_state();
		return trim( implode( ', ', array_filter( array( $city, $st ) ) ) );
	}

	/**
	 * Where the parcel is going. FFL orders name the dealer, because on this
	 * store most parcels do not go to the buyer's own address.
	 *
	 * Shared with the shipment email so the page and the email cannot disagree
	 * about a destination.
	 *
	 * @return array{label:string, name:string, city:string}
	 */
	public static function ship_to( \WC_Order $order ): array {
		$ffl_name = (string) $order->get_meta( OrderMeta::KEY_NAME );
		if ( $ffl_name ) {
			$home = is_array( $order->get_meta( MixedShipping::META ) );
			return array(
				'label' => $home
					? __( 'Ship To — FFL Dealer (firearms; other items ship to you)', 'opengunstore' )
					: __( 'Ship To — FFL Dealer', 'opengunstore' ),
				'name'  => $ffl_name,
				'city'  => trim(
					implode(
						' ',
						array_filter(
							array(
								$order->get_meta( OrderMeta::KEY_PREMISE_CITY ) ? $order->get_meta( OrderMeta::KEY_PREMISE_CITY ) . ',' : '',
								$order->get_meta( OrderMeta::KEY_PREMISE_STATE ),
								$order->get_meta( OrderMeta::KEY_PREMISE_ZIP ),
							)
						)
					)
				),
			);
		}

		return array(
			'label' => __( 'Ship To', 'opengunstore' ),
			'name'  => trim( $order->get_formatted_shipping_full_name() ) ?: trim( $order->get_formatted_billing_full_name() ),
			'city'  => trim(
				implode(
					' ',
					array_filter(
						array(
							$order->get_shipping_city() ? $order->get_shipping_city() . ',' : '',
							$order->get_shipping_state(),
							$order->get_shipping_postcode(),
						)
					)
				)
			),
		);
	}

	private static function render_shipping( \WC_Order $order, array $shipments ): void {
		$to       = self::ship_to( $order );
		$to_label = $to['label'];
		$to_name  = $to['name'];
		$to_city  = $to['city'];
		$ffl_name = (string) $order->get_meta( OrderMeta::KEY_NAME ); // Still used by $is_ffl below.

		$latest  = $shipments ? $shipments[ count( $shipments ) - 1 ] : null;
		$carrier = $latest ? self::carrier_label( (string) $latest['carrier'] ) : '';
		$service = ( $latest && ! empty( $latest['service'] ) ) ? (string) $latest['service'] : $order->get_shipping_method();
		// An order from before the type was recorded goes by its dealer.
		$type    = (string) $order->get_meta( '_order_shipment_type' );
		$is_ffl  = '' === $type ? '' !== $ffl_name : 'regular_only' !== $type;
		if ( $service && $is_ffl ) {
			$service .= ' · Insured · Signature';
		}
		?>
		<div class="trk-panel">
			<div class="trk-panel__head"><p class="trk-panel__title">Shipping &amp; Tracking</p></div>
			<div class="trk-panel__body">
				<div class="trk-kv">
					<span class="trk-kv__k"><?php echo esc_html( $to_label ); ?></span>
					<span class="trk-kv__v"><?php echo esc_html( $to_name ); ?><?php if ( $to_city ) : ?><br /><?php echo esc_html( $to_city ); ?><?php endif; ?></span>
				</div>
				<?php if ( $carrier || $service ) : ?>
					<div class="trk-kv">
						<span class="trk-kv__k">Carrier</span>
						<span class="trk-kv__v"><?php echo esc_html( implode( ' · ', array_filter( array( $carrier, $service ) ) ) ); ?></span>
					</div>
				<?php endif; ?>
				<?php if ( $shipments ) : ?>
					<?php $multi = count( $shipments ) > 1; ?>
					<?php
					foreach ( $shipments as $i => $ship ) :
						$s_carrier = self::carrier_label( (string) $ship['carrier'] );
						$url       = self::carrier_url( (string) $ship['carrier'], (string) $ship['number'] );
						/* translators: %d: package number. */
						$k = $multi ? sprintf( __( 'Tracking Number — Package %d', 'opengunstore' ), $i + 1 ) : __( 'Tracking Number', 'opengunstore' );
						?>
						<div class="trk-kv">
							<span class="trk-kv__k"><?php echo esc_html( $k ); ?></span>
							<span class="trk-kv__v trk-kv__v--mono"><?php echo esc_html( $ship['number'] ); ?></span>
							<?php if ( $url ) : ?>
								<a class="trk-track-link" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener">Track with <?php echo esc_html( $s_carrier ?: 'carrier' ); ?> &nearr;</a>
							<?php endif; ?>
						</div>
						<?php if ( ! empty( $ship['ts'] ) ) : ?>
							<div class="trk-kv">
								<?php /* translators: %d: package number. */ ?>
								<span class="trk-kv__k"><?php echo $multi ? esc_html( sprintf( __( 'Shipped — Package %d', 'opengunstore' ), $i + 1 ) ) : esc_html__( 'Shipped', 'opengunstore' ); ?></span>
								<span class="trk-kv__v"><?php echo esc_html( date_i18n( 'M j, Y', (int) $ship['ts'] ) ); ?></span>
							</div>
						<?php endif; ?>
					<?php endforeach; ?>
				<?php else : ?>
					<div class="trk-kv">
						<span class="trk-kv__k">Tracking Number</span>
						<span class="trk-pending">A tracking number is generated the moment your label is created. It will appear here as soon as the order ships.</span>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	public static function carrier_label( string $provider ): string {
		$provider = strtolower( $provider );
		foreach ( array(
			'usps'  => 'USPS',
			'ups'   => 'UPS',
			'fedex' => 'FedEx',
			'dhl'   => 'DHL',
		) as $slug => $label ) {
			if ( $provider && false !== strpos( $provider, $slug ) ) {
				return $label;
			}
		}
		return $provider ? strtoupper( $provider ) : '';
	}

	public static function carrier_url( string $provider, string $tracking ): string {
		$n = rawurlencode( $tracking );
		if ( false !== strpos( $provider, 'ups' ) && false === strpos( $provider, 'usps' ) ) {
			return 'https://www.ups.com/track?tracknum=' . $n;
		}
		if ( false !== strpos( $provider, 'usps' ) || false !== strpos( $provider, 'stamps' ) ) {
			return 'https://tools.usps.com/go/TrackConfirmAction?tLabels=' . $n;
		}
		if ( false !== strpos( $provider, 'fedex' ) ) {
			return 'https://www.fedex.com/fedextrack/?trknbr=' . $n;
		}
		if ( false !== strpos( $provider, 'dhl' ) ) {
			return 'https://www.dhl.com/us-en/home/tracking.html?tracking-id=' . $n;
		}
		return '';
	}

	private static function render_totals( \WC_Order $order ): void {
		$cur   = array( 'currency' => $order->get_currency() );
		// Tax-included shipping is shown at the price the shopper paid.
		$split = ShippingTaxInclusive::split_for_display( $order );
		$rows  = array(
			array( __( 'Subtotal', 'opengunstore' ), wc_price( (float) $order->get_subtotal(), $cur ) ),
			array( __( 'Shipping', 'opengunstore' ), $split ? ShippingTaxInclusive::shipping_html( $split, $cur ) : wc_price( (float) $order->get_shipping_total(), $cur ) ),
			array( __( 'Tax', 'opengunstore' ), wc_price( $split ? $split['tax'] : (float) $order->get_total_tax(), $cur ) ),
		);
		$discount = (float) $order->get_total_discount();
		if ( $discount > 0 ) {
			$rows[] = array( __( 'Discount', 'opengunstore' ), '-' . wc_price( $discount, $cur ) );
		}
		?>
		<div class="trk-panel">
			<div class="trk-panel__head"><p class="trk-panel__title">Order Summary</p></div>
			<div class="trk-panel__body">
				<?php foreach ( $rows as $row ) : ?>
					<div class="trk-sum__row"><span class="trk-sum__k"><?php echo esc_html( $row[0] ); ?></span><span class="trk-sum__v"><?php echo wp_kses_post( $row[1] ); ?></span></div>
				<?php endforeach; ?>
				<div class="trk-sum__row trk-sum__row--total"><span class="trk-sum__k"><?php esc_html_e( 'Total', 'opengunstore' ); ?></span><span class="trk-sum__v"><?php echo wp_kses_post( wc_price( (float) $order->get_total(), $cur ) ); ?></span></div>
			</div>
		</div>
		<?php
	}
}
