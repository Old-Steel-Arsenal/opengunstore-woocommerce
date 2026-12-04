<?php
/**
 * Dropship console — server-side proxy to the POS.
 *
 * The browser never talks to the POS directly. Metabox JS posts to admin-ajax
 * with a nonce; this class checks the nonce AND `manage_woocommerce`, maps the
 * request onto a fixed allowlist of POS methods, and calls the POS with a
 * scoped Frappe API key that exists only on the server.
 *
 * Two properties this file is responsible for:
 *
 *   1. **The key never reaches the browser.** It is read from options at call
 *      time and never enters the boot payload, a response, or an error message.
 *   2. **The key cannot be aimed anywhere else.** The proxy forwards a fixed set
 *      of console methods, never a method name supplied by the client — the POS
 *      key would otherwise be a general-purpose remote-call credential sitting
 *      behind a wp-admin nonce. The POS enforces the same boundary again with
 *      the `Distributor Console` role (spec §25.3); this is the near half of it.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Dropship;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-pos-client.php';
require_once dirname( __DIR__ ) . '/pos/class-connection.php';

final class ConsoleProxy {

	public const NONCE_ACTION = 'ffl_dropship_console';
	public const CAPABILITY   = 'manage_woocommerce';

	/** Where the POS connection details live. Never rendered. */
	public const OPTION_SETTINGS = \FflCore\Pos\Connection::OPTION;

	/**
	 * The complete console surface. Anything not named here is refused.
	 *
	 * spec §25.3: this panel's read + confirm surface only — never direct
	 * placement, never settings, never anything outside the metabox's own list.
	 *
	 * @var array<string,string>
	 */
	private const POS_METHODS = array(
		'options'    => 'osa_dropship.options.fulfillment_options_for_order',
		// §30: the web-flow create — source-links the Draft DOs to the Woo order
		// and takes the operator's per-line candidate choices. NOT api.create_orders
		// (that is the counter A2 flow, unlinked). Console-gated (#259).
		'create'     => 'osa_dropship.console.create_web_orders',
		'confirm'    => 'ffl_integrations.distributor.api.confirm_order',
		'cancel'     => 'ffl_integrations.distributor.api.cancel_order',
		'update_ffl' => 'ffl_integrations.distributor.router.update_order_ffl',
		// §12.2: the live re-confirm that unlocks a stale-feed line. Read-only
		// availability — it orders nothing, so it belongs on the console surface.
		'check'      => 'ffl_integrations.distributor.api.check_availability',
		// Fill a line from the store's shelf instead of a distributor (the line
		// moves to the store; its not-yet-placed distributor order drops it).
		'use_store'  => 'osa_dropship.console.use_store_stock',
	);

	/**
	 * Whether the request may proceed.
	 *
	 * Returns null when allowed, or the refusal payload. The two failures are
	 * deliberately indistinguishable to the caller: telling someone which half
	 * failed tells them which half to work on.
	 *
	 * @return array{status:int,code:string,message:string}|null
	 */
	public static function authorize( bool $has_capability, bool $nonce_ok ): ?array {
		if ( $has_capability && $nonce_ok ) {
			return null;
		}
		return array(
			'status'  => 403,
			'code'    => 'ffl_dropship_forbidden',
			'message' => __( 'You are not allowed to do that, or the page has been open too long. Reload and try again.', 'opengunstore' ),
		);
	}

	/**
	 * The POS method for a console action, or null when the action is not part
	 * of the console surface.
	 */
	public static function pos_method( string $action ): ?string {
		return self::POS_METHODS[ $action ] ?? null;
	}

	/** @return array<int,string> */
	public static function pos_methods(): array {
		return array_values( self::POS_METHODS );
	}

	/**
	 * The exact arguments a verb sends the POS.
	 *
	 * Pure and per-verb ON PURPOSE: each POS method has its own signature, and
	 * forwarding one shape to all of them is how the wiring silently breaks —
	 * `check` wants `lines`, `create` wants order-scoped `selections`, and they
	 * are NOT interchangeable. Building here (not by forwarding the client's
	 * payload) also means the browser cannot smuggle extra keyword arguments
	 * into a POS method. Values are cast, not HTML-sanitised: they are JSON to
	 * an authenticated server-to-server call, and the POS validates its own args.
	 *
	 * @param string              $verb      Allowlisted console verb.
	 * @param string              $woo_ref   The POS name for this Woo order.
	 * @param array<string,mixed> $input     Decoded client payload.
	 * @param string              $order_ffl The order's canonical FFL, read server-side
	 *                                       (update_ffl) — never taken from $input.
	 * @return array<string,mixed>
	 */
	public static function build_args( string $verb, string $woo_ref, array $input, string $order_ffl = '' ): array {
		switch ( $verb ) {
			case 'options':
				return array( 'woo_online_order' => $woo_ref );

			case 'create':
				// §30: create_web_orders(woo_online_order, selections). The POS
				// derives each line's lane; the operator chooses distributor + qty.
				return array(
					'woo_online_order' => $woo_ref,
					'selections'       => self::selections( $input, false ),
				);

			case 'check':
				// check_availability(lines, distributor=None). A LIVE re-confirm
				// against the distributor — lines carry the sku (which create drops),
				// and a single distributor is passed when the selection is unanimous.
				$lines = self::check_lines( $input );
				$dist  = self::sole_distributor( $input );
				$args  = array( 'lines' => $lines );
				if ( '' !== $dist ) {
					$args['distributor'] = $dist;
				}
				return $args;

			case 'confirm':
			case 'cancel':
				// confirm_order(do_name) / cancel_order(do_name, ...).
				return array( 'do_name' => (string) ( $input['distributor_order'] ?? '' ) );

			case 'use_store':
				return array(
					'woo_online_order' => $woo_ref,
					'woo_line_id'      => (string) ( $input['woo_line_id'] ?? '' ),
				);

			case 'update_ffl':
				// update_order_ffl(do_name, ffl_license): pushes the FFL now on the
				// Woo order (fix it there first) to the held distributor order.
				return array(
					'do_name'     => (string) ( $input['distributor_order'] ?? '' ),
					'ffl_license' => $order_ffl,
				);
		}
		return array();
	}

	/** Verbs that act on one distributor order named by the browser. */
	public static function is_do_verb( string $verb ): bool {
		return in_array( $verb, array( 'confirm', 'cancel', 'update_ffl' ), true );
	}

	/**
	 * Why this Woo order must not send anything more to a distributor, judged
	 * locally before any POS read. Cancel always passes — withdrawing is exactly
	 * what an unpaid or refunded order needs.
	 *
	 * @param bool   $paid     WC_Order::is_paid() — the paid statuses (incl. awaiting-stock).
	 * @param bool   $refunded Any refund on the order; a partial one may be the DO's line.
	 * @param string $ffl      The order's canonical FFL.
	 */
	public static function order_refusal( string $verb, bool $paid, bool $refunded, string $ffl ): ?string {
		if ( 'cancel' === $verb ) {
			return null;
		}
		if ( ! $paid ) {
			return __( 'This order is not paid (or is on hold), so nothing goes to the distributor.', 'opengunstore' );
		}
		if ( $refunded ) {
			return __( 'This order has a refund. Check it in the POS before sending anything to the distributor.', 'opengunstore' );
		}
		if ( 'update_ffl' === $verb && '' === $ffl ) {
			return __( 'This order has no FFL on file. Set it with Change FFL, then try again.', 'opengunstore' );
		}
		return null;
	}

	/**
	 * Why a distributor-order action must not go ahead, or null when it may.
	 *
	 * Judged against the POS's CURRENT view of this Woo order, not the grid the
	 * clerk loaded: the DO named by the browser must belong to this order and
	 * still offer the action (a Queued row can be Placed by the time Cancel is
	 * clicked). An FDS order ships to the FFL it was BUILT with, and the POS
	 * does not carry a later Change FFL onto a Draft — so confirm needs the two
	 * to match, and update_ffl needs them to differ.
	 *
	 * @param array<string,mixed> $pos_order The POS `options` payload for this order.
	 * @param string              $ffl       The order's canonical FFL.
	 */
	public static function do_refusal( string $verb, string $do_name, array $pos_order, string $ffl ): ?string {
		$row = null;
		foreach ( (array) ( $pos_order['distributor_orders'] ?? array() ) as $candidate ) {
			if ( is_array( $candidate ) && '' !== $do_name && $do_name === (string) ( $candidate['name'] ?? '' ) ) {
				$row = $candidate;
				break;
			}
		}
		if ( null === $row ) {
			return __( 'That distributor order is not on this order any more. Reload the panel.', 'opengunstore' );
		}
		$status = (string) ( $row['status'] ?? '' );
		$do_ffl = strtoupper( trim( (string) ( $row['transfer_ffl_license'] ?? '' ) ) );
		$is_fds = '' !== $do_ffl;   // as ConsoleView
		if ( empty( ConsoleData::do_actions( $status, $is_fds )[ $verb ] ) ) {
			return '' === $status
				/* translators: %s: distributor order name */
				? sprintf( __( '%s can no longer do that. Reload the panel.', 'opengunstore' ), $do_name )
				/* translators: 1: distributor order name, 2: its status */
				: sprintf( __( '%1$s is now %2$s. Reload the panel.', 'opengunstore' ), $do_name, $status );
		}
		$ffl = strtoupper( trim( $ffl ) );
		if ( 'confirm' === $verb && $is_fds && $ffl !== $do_ffl ) {
			return sprintf(
				/* translators: 1: distributor order name, 2: its FFL, 3: the order's FFL now */
				__( '%1$s was built for FFL %2$s, but this order\'s FFL is now %3$s. Cancel it and send the order again.', 'opengunstore' ),
				$do_name, $do_ffl, '' === $ffl ? __( '(none)', 'opengunstore' ) : $ffl
			);
		}
		if ( 'update_ffl' === $verb && $ffl === $do_ffl ) {
			/* translators: %s: distributor order name */
			return sprintf( __( 'This order still has the FFL %s is held on. Change it with Change FFL first.', 'opengunstore' ), $do_name );
		}
		return null;
	}

	/**
	 * Clean selection rows for create: woo_line_id + distributor + qty (§30).
	 *
	 * @param array<string,mixed> $input
	 * @return array<int,array<string,mixed>>
	 */
	private static function selections( array $input, bool $with_sku ): array {
		$out = array();
		foreach ( (array) ( $input['selections'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$qty = (int) ( $row['qty'] ?? 0 );
			if ( $qty < 1 ) {
				continue;
			}
			$clean = array(
				'woo_line_id' => (string) ( $row['woo_line_id'] ?? '' ),
				'distributor' => (string) ( $row['distributor'] ?? '' ),
				'qty'         => $qty,
			);
			if ( $with_sku ) {
				$clean['sku'] = (string) ( $row['sku'] ?? '' );
			}
			$out[] = $clean;
		}
		return $out;
	}

	/**
	 * `lines` for check_availability: sku + qty from the selected rows.
	 *
	 * @param array<string,mixed> $input
	 * @return array<int,array{sku:string,qty:int}>
	 */
	private static function check_lines( array $input ): array {
		$out = array();
		foreach ( (array) ( $input['selections'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$qty = (int) ( $row['qty'] ?? 0 );
			$sku = (string) ( $row['sku'] ?? '' );
			if ( $qty < 1 || '' === $sku ) {
				continue;
			}
			$out[] = array( 'sku' => $sku, 'qty' => $qty );
		}
		return $out;
	}

	/**
	 * The one distributor a selection is unanimously for, or '' when mixed/empty.
	 *
	 * @param array<string,mixed> $input
	 */
	private static function sole_distributor( array $input ): string {
		$dists = array();
		foreach ( (array) ( $input['selections'] ?? array() ) as $row ) {
			if ( is_array( $row ) && '' !== (string) ( $row['distributor'] ?? '' ) ) {
				$dists[ (string) $row['distributor'] ] = true;
			}
		}
		return 1 === count( $dists ) ? (string) array_key_first( $dists ) : '';
	}

	/**
	 * What the metabox hands its JavaScript. Of the connection settings only the
	 * POS address leaves (for "View in POS", opened in the user's own POS
	 * session); the key and secret never do.
	 *
	 * @param array<string,mixed> $settings POS connection settings.
	 * @return array<string,mixed>
	 */
	public static function boot_payload( int $order_id, string $nonce, array $settings ): array {
		$pos_url = untrailingslashit( (string) ( $settings['base_url'] ?? '' ) );

		return array(
			'order_id' => $order_id,
			'nonce'    => $nonce,
			'action'   => 'ffl_dropship_console',
			'stale_after' => ConsoleData::STALE_AFTER,
			// Only an http(s) address becomes a link; anything else hides "View in POS".
			'pos_url'  => 1 === preg_match( '#^https?://#i', $pos_url ) ? $pos_url : '',
		);
	}

	/**
	 * Classify a POS failure.
	 *
	 * Frappe masks "record not found" as a 403 PermissionError so an unauthorised
	 * caller cannot enumerate records. That masking is right at the door and
	 * wrong behind it: reporting a missing order as "not allowed" sends staff to
	 * an administrator for something an administrator cannot fix. (It did
	 * exactly that here — a nonexistent order id read as a broken role gate.)
	 * A named DoesNotExistError is honoured whatever the status, so this stays
	 * correct once the POS reports it clearly past the gate.
	 *
	 * @param array<string,mixed> $body Decoded response body.
	 */
	public static function classify( int $status, array $body ): string {
		return PosClient::classify( $status, $body ); // one implementation, shared with the listings surface.
	}

	/**
	 * The HTTP status this failure deserves.
	 *
	 * 502 means "the thing upstream is broken". A brake refusal is the opposite —
	 * the POS worked perfectly and refused — so it answers 409, which keeps policy
	 * refusals out of the infrastructure-error bucket in logs and monitoring.
	 */
	public static function error_status( string $code ): int {
		return 'policy_refused' === $code ? 409 : 502;
	}

	/**
	 * A failure the UI can act on.
	 *
	 * `retryable` drives whether the panel offers "Try again": a timeout is
	 * worth another go, a refused credential needs an administrator. Never
	 * returns a `lines` key — an empty ladder would read as "nothing is
	 * available to order", which is a different and far more dangerous claim
	 * than "we could not ask".
	 *
	 * @return array{code:string,message:string,retryable:bool}
	 */
	public static function error_payload( string $code, string $message ): array {
		// `policy_refused` is not retryable: the POS worked and said no, so a retry
		// produces the same answer (G4-BUG-05).
		$retryable = PosClient::retryable( $code );

		if ( 'not_found' === $code ) {
			$message = __( 'The POS has no record of this order yet. It may not have synced.', 'opengunstore' );
		} elseif ( 'not_deployed' === $code ) {
			$message = __( 'This action isn’t available on the POS yet — its endpoint is pending deployment.', 'opengunstore' );
		} elseif ( 'switched_off' === $code ) {
			$message = __( 'The Drop-ship extension is turned off on the POS. A manager can turn it on under Settings → Extensions.', 'opengunstore' );
		}

		return array(
			'code'      => $code,
			'message'   => self::scrub( $message ),
			'retryable' => $retryable,
		);
	}

	/**
	 * Strip anything credential-shaped out of a message we did not author.
	 *
	 * Frappe error bodies can quote the failing request, headers included. A
	 * relayed secret is just as leaked as a printed one.
	 */
	public static function scrub( string $message ): string {
		return PosClient::scrub( $message ); // one implementation, shared with the listings surface.
	}
}
