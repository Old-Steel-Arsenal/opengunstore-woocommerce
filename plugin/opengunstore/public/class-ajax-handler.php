<?php
/**
 * AJAX handler that proxies frontend FFL search requests to the backend.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class AjaxHandler {

	public const ACTION_SEARCH        = 'ffl_core_search';
	public const ACTION_UPLOAD_DOC    = 'ffl_core_upload_document';
	public const ACTION_DOWNLOAD_DOC  = 'ffl_core_download_document';
	public const ACTION_UPLOAD_FFL    = 'ffl_core_upload_ffl_copy';
	public const ACTION_SAVE_SERIALS  = 'ffl_core_save_serials';
	public const NONCE_ACTION         = 'ffl_core_checkout';
	public const NONCE_ADMIN          = 'ffl_core_admin';

	/** Max customer document uploads per IP per rolling hour. */
	public const UPLOAD_RL_HOUR_MAX = 15;

	/** Max FFL searches (each a backend round-trip) per IP per rolling hour. */
	public const SEARCH_RL_HOUR_MAX = 60;

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION_SEARCH, array( $this, 'handle_search' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION_SEARCH, array( $this, 'handle_search' ) );
		add_action( 'wp_ajax_' . self::ACTION_UPLOAD_DOC, array( $this, 'handle_upload_doc' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION_UPLOAD_DOC, array( $this, 'handle_upload_doc' ) );
		add_action( 'wp_ajax_' . self::ACTION_DOWNLOAD_DOC, array( $this, 'handle_download_doc' ) );
		add_action( 'wp_ajax_' . self::ACTION_UPLOAD_FFL, array( $this, 'handle_upload_ffl_copy' ) );
		add_action( 'wp_ajax_' . self::ACTION_SAVE_SERIALS, array( $this, 'handle_save_serials' ) );
	}

	/**
	 * Build a nonce that the frontend script can submit back to us.
	 */
	public static function build_nonce(): string {
		return wp_create_nonce( self::NONCE_ACTION );
	}

	/**
	 * Handle an FFL search AJAX request.
	 *
	 * Method-only checks happen first so that bad clients fail fast before we
	 * even look at the nonce. After that we sanitize/validate the inputs and
	 * proxy to the backend via ApiClient.
	 */
	public function handle_search(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared against a literal.
			wp_send_json_error(
				array( 'message' => 'Method not allowed' ),
				405
			);
		}

		$nonce = isset( $_POST['_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_send_json_error(
				array( 'message' => 'Invalid or expired nonce' ),
				403
			);
		}

		// A license number is an exact lookup: ZIP, radius and name do not apply.
		// Not sanitize_text_field: it would delete a number pasted as "<…>".
		// Only the extracted, LICENSE_REGEX-checked number is ever used.
		$typed   = isset( $_POST['license_number'] )
			? trim( (string) wp_unslash( (string) $_POST['license_number'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalize_license() extracts and validates the number.
			: '';
		$license = '' === $typed ? '' : self::normalize_license( $typed );
		if ( '' !== $typed ) {
			if ( '' === $license ) {
				wp_send_json_error(
					array( 'message' => __( 'Enter the full 15-character FFL number, or clear it to search by ZIP.', 'opengunstore' ) ),
					422
				);
			}
			// The search only returns dealer types, so a collector's own Type 03
			// number would come back "not found" — say what it actually is.
			if ( preg_match( OrderMeta::CR_LICENSE_REGEX, $license ) ) {
				$message = __( "That is a Curio & Relic (Type 03) license, not a dealer's. Enter your dealer's FFL number.", 'opengunstore' );
				if ( OrderMeta::cr_enabled() ) {
					$message .= ' ' . __( 'To ship to your own licensed premises, choose C&R above.', 'opengunstore' );
				}
				wp_send_json_error( array( 'message' => $message ), 422 );
			}
		} else {
			$zip_raw = isset( $_POST['zip'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['zip'] ) ) : '';
			$zip     = trim( $zip_raw );
			if ( ! preg_match( '/^\d{5}$/', $zip ) ) {
				wp_send_json_error(
					array( 'message' => 'zip must be 5 digits' ),
					422
				);
			}

			$radius_raw = isset( $_POST['radius_miles'] ) ? (string) wp_unslash( (string) $_POST['radius_miles'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked with is_numeric() below.
			if ( '' === $radius_raw || ! is_numeric( $radius_raw ) ) {
				wp_send_json_error(
					array( 'message' => 'radius_miles must be a number between 0 and 500' ),
					422
				);
			}
			$radius = (float) $radius_raw;
			if ( $radius <= 0 || $radius > 500 ) {
				wp_send_json_error(
					array( 'message' => 'radius_miles must be a number between 0 and 500' ),
					422
				);
			}

			$name = null;
			if ( isset( $_POST['name'] ) ) {
				$name_clean = sanitize_text_field( wp_unslash( (string) $_POST['name'] ) );
				if ( '' !== $name_clean ) {
					$name = $name_clean;
				}
			}
		}

		// nopriv + shared anonymous nonce, and each call is a 10s backend
		// round-trip — throttle per IP so it can't be flooded to exhaust PHP
		// workers or amplify load on the FFL backend. Recorded here (after input
		// validation) so only backend-bound requests count.
		if ( RateLimit::hit( 'search', RateLimit::ip(), HOUR_IN_SECONDS ) > self::SEARCH_RL_HOUR_MAX ) {
			wp_send_json_error( array( 'message' => __( 'Too many searches from your connection — please wait a moment and try again.', 'opengunstore' ) ), 429 );
		}

		$result = '' !== $license
			? FflLookup::search_by_license( $license )
			: FflLookup::search( $zip, $radius, $name );

		if ( is_wp_error( $result ) ) {
			// This route is nopriv: the audience is an anonymous shopper at
			// checkout, so the reply says only that the lookup is unavailable and
			// what they can do. The WP_Error itself is internal — "OpenGunstore API is
			// not configured: endpoint, client_id, secret" enumerates which of our
			// settings are empty, and "Backend returned 401" narrates our auth
			// state. Both go to the error log, where staff can read them and a
			// visitor cannot. The admin-side callers keep the detailed message.
			error_log(
				'ffl-core: FFL search failed (' . $result->get_error_code() . '): ' . $result->get_error_message()
			);
			wp_send_json_error(
				array(
					'message' => __( 'FFL dealer lookup is temporarily unavailable. Please try again in a moment, or contact us and we will help you complete your order.', 'opengunstore' ),
					'code'    => 'unavailable',
				),
				502
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * The FFL number in what a shopper typed, in canonical dashed form, or ''
	 * when there is no whole license number in it.
	 *
	 * Lenient about everything around the 15 characters — any separator (ASCII
	 * or Unicode dashes, spaces), case, a label before or after ("FFL 01:",
	 * "exp 2027") — because shoppers copy it off emails, PDFs and photos of a
	 * license. Strict about the characters themselves: all 15, not run into
	 * other letters or digits, and LICENSE_REGEX is the final gate.
	 */
	public static function normalize_license( string $typed ): string {
		// Byte-wise on purpose: a multibyte dash is just more separator bytes.
		$sep = '[^0-9A-Z]*';
		$re  = '/(?<![0-9A-Z])'
			. implode( $sep, array( '(\d)', '(\d{2})', '(\d{3})', '(\d{2})', '([0-9A-Z]{2})', '(\d{5})' ) )
			. '(?![0-9A-Z])/';
		if ( ! preg_match( $re, strtoupper( substr( $typed, 0, 200 ) ), $m ) ) {
			return '';
		}
		$license = implode( '-', array_slice( $m, 1 ) );
		return preg_match( OrderMeta::LICENSE_REGEX, $license ) ? $license : '';
	}

	public function handle_upload_doc(): void {
		if ( ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) !== 'POST' ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared against a literal.
			wp_send_json_error( array( 'message' => __( 'POST only', 'opengunstore' ) ), 405 );
		}
		$nonce = isset( $_POST['_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'message' => __( 'Bad nonce', 'opengunstore' ) ), 403 );
		}

		// This endpoint is nopriv and the checkout nonce is the same for every
		// anonymous visitor, so it's not an access barrier. Throttle per IP and
		// cap the whole documents dir so it can't be looped to exhaust disk.
		$ip = RateLimit::ip();
		if ( RateLimit::count( 'docupload', $ip, HOUR_IN_SECONDS ) >= self::UPLOAD_RL_HOUR_MAX ) {
			wp_send_json_error( array( 'message' => __( 'Too many uploads from your connection — please wait a few minutes and try again.', 'opengunstore' ) ), 429 );
		}

		$doc_type = isset( $_POST['doc_type'] ) ? sanitize_key( wp_unslash( (string) $_POST['doc_type'] ) ) : 'other';
		$file     = isset( $_FILES['file'] ) && is_array( $_FILES['file'] ) ? $_FILES['file'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- DocumentStorage validates the upload.
		if ( ! is_array( $file ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing file', 'opengunstore' ) ), 422 );
		}

		$store = new DocumentStorage();
		$cap   = (int) apply_filters( 'ffl_core_documents_dir_max_bytes', DocumentStorage::DIR_MAX_BYTES );
		if ( $cap > 0 && $store->dir_total_bytes() > $cap ) {
			error_log( 'ffl-core: documents dir over cap; rejecting upload' );
			wp_send_json_error( array( 'message' => __( 'Uploads are temporarily unavailable. Please try again later.', 'opengunstore' ) ), 503 );
		}
		if ( ! $store->pending_has_room() ) {
			error_log( 'ffl-core: uploads waiting for an order are over the cap; rejecting upload' );
			wp_send_json_error( array( 'message' => __( 'Uploads are temporarily unavailable. Please try again later.', 'opengunstore' ) ), 503 );
		}
		// Counted before the file is stored, in one statement: uploads sent at the
		// same moment each get their own number.
		if ( RateLimit::hit( 'docupload', $ip, HOUR_IN_SECONDS ) > self::UPLOAD_RL_HOUR_MAX ) {
			wp_send_json_error( array( 'message' => __( 'Too many uploads from your connection — please wait a few minutes and try again.', 'opengunstore' ) ), 429 );
		}

		$result = $store->store_upload( $file, $doc_type );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array( 'message' => $result->get_error_message(), 'code' => $result->get_error_code() ),
				422
			);
		}

		// Stash in WC session so the order-create hooks can pull it off.
		if ( function_exists( 'WC' ) && WC()->session ) {
			$current   = (array) WC()->session->get( 'ffl_core_documents', array() );
			$current[] = $result;
			WC()->session->set( 'ffl_core_documents', $current );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Admin uploads a signed FFL copy. Keyed by license number so future orders
	 * to the same FFL automatically pick it up.
	 */
	public function handle_upload_ffl_copy(): void {
		if ( ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'opengunstore' ) ), 403 );
		}
		$nonce = isset( $_POST['_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ADMIN ) ) {
			wp_send_json_error( array( 'message' => __( 'Bad nonce', 'opengunstore' ) ), 403 );
		}
		$license = isset( $_POST['license_number'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['license_number'] ) ) : '';
		$file    = isset( $_FILES['file'] ) && is_array( $_FILES['file'] ) ? $_FILES['file'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- DocumentStorage validates the upload.
		if ( ! is_array( $file ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing file', 'opengunstore' ) ), 422 );
		}
		$store  = new DocumentStorage();
		$result = $store->store_ffl_copy( $file, $license );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array( 'message' => $result->get_error_message(), 'code' => $result->get_error_code() ),
				422
			);
		}
		// Optional: write an order note if order_id is provided
		$order_id = isset( $_POST['order_id'] ) ? (int) $_POST['order_id'] : 0;
		if ( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof \WC_Order ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s license number */
						__( 'Signed FFL copy uploaded for %s.', 'opengunstore' ),
						$license
					)
				);
			}
		}
		wp_send_json_success( $result );
	}

	/**
	 * Save firearm serial numbers per order item. Payload:
	 *   action=ffl_core_save_serials, _nonce, order_id, serials={item_id: ["SN1","SN2"], ...},
	 *   before={item_id: [what the screen loaded]} (optional: only changed units are written)
	 */
	public function handle_save_serials(): void {
		if ( ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'opengunstore' ) ), 403 );
		}
		$nonce = isset( $_POST['_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ADMIN ) ) {
			wp_send_json_error( array( 'message' => __( 'Bad nonce', 'opengunstore' ) ), 403 );
		}
		$order_id = isset( $_POST['order_id'] ) ? (int) $_POST['order_id'] : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found', 'opengunstore' ) ), 404 );
		}
		$serials_raw = isset( $_POST['serials'] ) ? wp_unslash( (string) $_POST['serials'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON; decoded and validated below.
		$decoded     = json_decode( $serials_raw, true );
		if ( ! is_array( $decoded ) ) {
			wp_send_json_error( array( 'message' => __( 'Bad payload', 'opengunstore' ) ), 422 );
		}
		// What the screen showed when it loaded, per item (optional; older pages
		// send none and replace the whole line as before).
		$before_raw = isset( $_POST['before'] ) ? wp_unslash( (string) $_POST['before'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON; each value goes through Serials::slots().
		$before     = json_decode( $before_raw, true );
		$before     = is_array( $before ) ? $before : array();
		$valid_item_ids = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$valid_item_ids[ (int) $item_id ] = true;
		}
		$saved = 0;
		foreach ( $decoded as $item_id => $serials ) {
			$item_id = (int) $item_id;
			if ( ! isset( $valid_item_ids[ $item_id ] ) ) {
				continue;
			}
			if ( ! is_array( $serials ) ) {
				continue;
			}
			$clean = \FflCore\Serials::slots( $serials );
			// A unit this screen did not change keeps what is stored now: the POS
			// may have named its gun since the page was loaded.
			if ( isset( $before[ $item_id ] ) && is_array( $before[ $item_id ] ) ) {
				$clean = \FflCore\Serials::merge_edits(
					\FflCore\Serials::stored_slots( wc_get_order_item_meta( $item_id, \FflCore\Serials::META_KEY, true ) ),
					\FflCore\Serials::slots( $before[ $item_id ] ),
					$clean
				);
			}
			wc_update_order_item_meta( $item_id, \FflCore\Serials::META_KEY, $clean );
			$saved++;
		}
		$order->add_order_note( sprintf(
			/* translators: %d number of items updated */
			__( 'Firearm serial numbers updated (%d item(s)).', 'opengunstore' ),
			$saved
		) );
		// Bump the order so WooCommerce fires its "Order updated" webhook — the
		// POS (ffl_woo_sync) reads the newly-entered serial from that delivery and
		// applies it to the matching Pending Order. wc_update_order_item_meta alone
		// does not trigger the webhook; WC_Order::save() fires woocommerce_update_order.
		$order->save();
		wp_send_json_success( array( 'updated' => $saved ) );
	}

	public function handle_download_doc(): void {
		if ( ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Forbidden', 'opengunstore' ), 403 );
		}
		$nonce = isset( $_GET['_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION . '_dl' ) ) {
			wp_die( esc_html__( 'Bad nonce', 'opengunstore' ), 403 );
		}
		$filename = isset( $_GET['filename'] ) ? sanitize_file_name( wp_unslash( (string) $_GET['filename'] ) ) : '';
		if ( $filename === '' ) {
			wp_die( esc_html__( 'No filename', 'opengunstore' ), 422 );
		}
		$store  = new DocumentStorage();
		$result = $store->locate( $filename );
		if ( isset( $result['error'] ) ) {
			wp_die( esc_html__( 'Not found', 'opengunstore' ), 404 );
		}
		DocumentStorage::stream( $result );
	}
}
