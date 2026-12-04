<?php
/**
 * Dropship Console — admin-ajax endpoint.
 *
 * One action, dispatched on an allowlisted console verb. Every request is
 * gated on `manage_woocommerce` + nonce before anything else happens, and the
 * POS is reached with a scoped Frappe key that never leaves the server.
 *
 * The response is a VIEW MODEL, not the POS payload: the ladder, the badges,
 * the pills and the action matrix are all resolved here by ConsoleData. The
 * design is explicit that the browser must not re-implement those rules
 * (§5.4) — a second copy in JavaScript is how a UI drifts away from the
 * backend that will actually run.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Dropship;

defined( 'ABSPATH' ) || exit;

final class ConsoleAjax {

	public const ACTION = 'ffl_dropship_console';

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified on the next line.
		$nonce   = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['nonce'] ) ) : '';
		$verb    = isset( $_POST['verb'] ) ? sanitize_key( wp_unslash( (string) $_POST['verb'] ) ) : '';
		$order   = isset( $_POST['order_id'] ) ? (int) $_POST['order_id'] : 0;
		$payload = isset( $_POST['payload'] ) ? wp_unslash( (string) $_POST['payload'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON; decoded and validated below.
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$denial = ConsoleProxy::authorize(
			current_user_can( ConsoleProxy::CAPABILITY ),
			(bool) wp_verify_nonce( $nonce, ConsoleProxy::NONCE_ACTION )
		);
		if ( null !== $denial ) {
			wp_send_json_error( array( 'message' => $denial['message'], 'code' => $denial['code'] ), $denial['status'] );
		}

		$method = ConsoleProxy::pos_method( $verb );
		if ( null === $method ) {
			wp_send_json_error(
				array( 'message' => __( 'Unsupported console action.', 'opengunstore' ), 'code' => 'ffl_dropship_bad_verb' ),
				400
			);
		}

		$args = json_decode( $payload, true );
		$args = is_array( $args ) ? $args : array();

		$woo_ref = $this->woo_order_ref( $order );
		$ffl     = '';
		if ( ConsoleProxy::is_do_verb( $verb ) ) {
			$wc      = function_exists( 'wc_get_order' ) ? wc_get_order( $order ) : null;
			$wc      = $wc instanceof \WC_Order ? $wc : null;
			$ffl     = $wc ? \FflCore\OrderMeta::canonical_license(
				(string) $wc->get_meta( \FflCore\OrderMeta::KEY_LICENSE ),
				(string) $wc->get_meta( \FflCore\OrderMeta::KEY_EXPIRATION )
			) : '';
			$refusal = ConsoleProxy::order_refusal(
				$verb, $wc && $wc->is_paid(), $wc && (float) $wc->get_total_refunded() > 0, $ffl
			);
			if ( null === $refusal ) {
				// lazy: a full `options` read per click just for this order's DOs, and a
				// ~1s gap before the POS acts (its cancel/update_ffl don't re-check the
				// status) — upgrade: a POS-side expected_status on those calls.
				$pos_order = $this->call_pos(
					(string) ConsoleProxy::pos_method( 'options' ),
					ConsoleProxy::build_args( 'options', $woo_ref, array() )
				);
				if ( is_wp_error( $pos_order ) ) {
					$code = (string) $pos_order->get_error_code();
					wp_send_json_error( ConsoleProxy::error_payload( $code, (string) $pos_order->get_error_message() ), ConsoleProxy::error_status( $code ) );
				}
				$refusal = ConsoleProxy::do_refusal( $verb, (string) ( $args['distributor_order'] ?? '' ), $pos_order, $ffl );
			}
			if ( null !== $refusal ) {
				wp_send_json_error( array( 'message' => $refusal, 'code' => 'ffl_dropship_refused', 'retryable' => false ), 409 );
			}
		}

		$result = $this->call_pos( $method, ConsoleProxy::build_args( $verb, $woo_ref, $args, $ffl ) );
		if ( is_wp_error( $result ) ) {
			$error = ConsoleProxy::error_payload(
				(string) $result->get_error_code(),
				(string) $result->get_error_message()
			);
			if ( 'options' === $verb ) {
				// The POS is unreachable or unconfigured: hand the metabox what
				// the status webhook has recorded so far, so the clerk still
				// sees each leg's last known state. Read-only by construction —
				// there is no POS to act against.
				$error['legs'] = $this->recorded_legs( $order );
			}
			wp_send_json_error( $error, ConsoleProxy::error_status( (string) $result->get_error_code() ) );
		}

		wp_send_json_success( 'options' === $verb ? ConsoleView::build( $result, $order, null, $this->customer_paid_map( $order ) ) : $result );
	}

	/**
	 * `_osa_dropship_legs` for the order, in the SAME shape as the live
	 * `distributor_orders` grid rows — so the metabox renders them through
	 * the one grid it already has, minus every action (there is no POS to act
	 * against; the row says so instead of showing dead buttons).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function recorded_legs( int $order_id ): array {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return array();
		}
		return self::legs_as_grid_rows( StatusWebhook::legs_for( $order ) );
	}

	/**
	 * Pure: webhook legs → grid rows.
	 *
	 * @param array<string,array<string,mixed>> $legs StatusWebhook::legs_for() output.
	 * @return array<int,array<string,mixed>>
	 */
	public static function legs_as_grid_rows( array $legs ): array {
		$out = array();
		foreach ( $legs as $name => $leg ) {
			$leg   = (array) $leg;
			$lines = array();
			foreach ( (array) ( $leg['lines'] ?? array() ) as $line ) {
				$line    = (array) $line;
				$lines[] = array(
					'sku'              => '' !== (string) ( $line['sku'] ?? '' ) ? (string) $line['sku'] : (string) ( $line['item_code'] ?? '' ),
					'item_code'        => (string) ( $line['item_code'] ?? '' ),
					'wish_qty'         => (int) ( $line['qty'] ?? 0 ),
					'ack_qty'          => '',
					'line_status'      => (string) ( $line['line_status'] ?? '' ),
					'tracking_numbers' => implode( ',', array_map( 'strval', (array) ( $line['tracking'] ?? array() ) ) ),
				);
			}
			$out[] = array(
				'name'        => (string) $name,
				'distributor' => (string) ( $leg['distributor'] ?? '' ),
				'status'      => (string) ( $leg['status'] ?? '' ),
				'hold_reason' => (string) ( $leg['hold_reason'] ?? '' ),
				'web_ref'     => (string) ( $leg['web_ref'] ?? '' ),
				'placed_at'   => (string) ( $leg['placed_at'] ?? '' ),
				'lines'       => $lines,
				'progress'    => '',
				'actions'     => array( 'note' => __( 'Last reported by the POS — reconnect to act on it.', 'opengunstore' ) ),
				'recorded_at' => (int) ( $leg['updated'] ?? 0 ),
			);
		}
		return $out;
	}

	/**
	 * woo_line_id → what the customer paid for that line, from the WC order.
	 *
	 * The margin is per selected line (AC-42), so the console needs each line's
	 * own customer price — not the whole-order total, which would over-count a
	 * partial selection.
	 *
	 * @return array<string,float>
	 */
	private function customer_paid_map( int $order_id ): array {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return array();
		}
		$map = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$map[ (string) $item_id ] = (float) $item->get_total();
			}
		}
		return $map;
	}

	/**
	 * The POS's name for this Woo order. Stored on the order when the POS
	 * acknowledges it; falls back to the conventional reference.
	 */
	private function woo_order_ref( int $order_id ): string {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( $order && method_exists( $order, 'get_meta' ) ) {
			$ref = (string) $order->get_meta( '_ffl_woo_online_order' );
			if ( '' !== $ref ) {
				return $ref;
			}
		}
		return 'WOO-' . $order_id;
	}

	/**
	 * Server-to-server call. The key is read here (and only here for this surface)
	 * and handed to the shared transport, which never keeps it as state.
	 *
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>|\WP_Error
	 */
	private function call_pos( string $method, array $args ) {
		$settings = (array) get_option( ConsoleProxy::OPTION_SETTINGS, array() );
		return PosClient::call( $settings, $method, $args );
	}
}
