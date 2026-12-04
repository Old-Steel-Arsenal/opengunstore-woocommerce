<?php
/**
 * AJAX endpoints for the We Buy Guns form.
 *
 * Three actions:
 *  - token  (nopriv): fresh nonce + signed timestamp. The form page itself is
 *    LiteSpeed-cacheable, so no nonce is ever embedded in page HTML — the JS
 *    fetches this instead (admin-ajax responses are never page-cached).
 *  - submit (nopriv): multipart POST with fields + photos. Validates, stores
 *    photos in the private DocumentStorage sell dir, files the lead in the POS
 *    CRM (PosInquiry) or, when the POS does not take it, emails staff.
 *  - photo  (staff or POS): streams a stored photo to logged-in staff, or to
 *    the store's POS when the request carries a fresh POS signature (the POS
 *    copies the photos into its own files from a background job, with no
 *    WordPress session). Links in the notification email must keep working for
 *    days, so they carry an HMAC of the filename instead of an expiring nonce;
 *    the capability check or the POS signature is the real gate.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

use FflCore\Crm\PosInquiry;
use FflCore\Pos\Connection;
use FflCore\Pos\Signature;

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/includes/crm/class-pos-inquiry.php';
require_once dirname( __DIR__ ) . '/includes/pos/class-connection.php';

final class SellAjax {

	public const ACTION_TOKEN  = 'ffl_core_sell_token';
	public const ACTION_SUBMIT = 'ffl_core_sell_submit';
	public const ACTION_PHOTO  = 'ffl_core_sell_photo';
	public const NONCE_ACTION  = 'ffl_core_sell';
	public const CRON_HOOK     = 'ffl_core_sell_cleanup';

	// Default photo-retention window (days) when the option is unset — single
	// source of truth for the settings default and the cleanup/compose reads.
	public const DEFAULT_RETENTION_DAYS = 90;

	public const MIN_FILL_SECONDS = 5;
	public const MAX_FILL_SECONDS = 12 * HOUR_IN_SECONDS;
	public const RL_SHORT_WINDOW  = 120;  // 1 attempt per 2 minutes…
	public const RL_HOUR_MAX      = 3;    // …and at most 3 per hour per IP.
	public const MAX_PHOTOS       = 10;

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION_TOKEN, array( $this, 'handle_token' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION_TOKEN, array( $this, 'handle_token' ) );
		add_action( 'wp_ajax_' . self::ACTION_SUBMIT, array( $this, 'handle_submit' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION_SUBMIT, array( $this, 'handle_submit' ) );
		add_action( 'wp_ajax_' . self::ACTION_PHOTO, array( $this, 'handle_photo' ) );
		// No WordPress session on the POS's server-to-server fetch; the handler
		// refuses an anonymous request unless the POS signed it.
		add_action( 'wp_ajax_nopriv_' . self::ACTION_PHOTO, array( $this, 'handle_photo' ) );
		$this->register_retention();
	}

	/**
	 * The photo retention cleanup on its own. Plugin::boot() registers just this
	 * while the sell module is off: photos sent in while the form was on are
	 * still deleted on schedule.
	 */
	public function register_retention(): void {
		add_action( self::CRON_HOOK, array( $this, 'run_cleanup' ) );
		// Self-heal the schedule on admin page loads only (admin_init does not
		// fire for front-end or admin-ajax requests), so this stays off the hot
		// path; fresh installs also schedule it at activation.
		add_action( 'admin_init', array( $this, 'maybe_schedule_cleanup' ) );
	}

	public function handle_token(): void {
		$ts = time();
		wp_send_json_success(
			array(
				'nonce' => wp_create_nonce( self::NONCE_ACTION ),
				'ts'    => $ts,
				'sig'   => hash_hmac( 'sha256', (string) $ts, wp_salt( 'nonce' ) ),
			)
		);
	}

	public function handle_submit(): void {
		if ( ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) !== 'POST' ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared against a literal.
			wp_send_json_error( array( 'message' => __( 'POST only', 'opengunstore' ) ), 405 );
		}

		// When the request body exceeds post_max_size PHP silently drops the
		// whole payload — $_POST arrives empty while Content-Length is large.
		// Must be detected before the nonce check or the user sees a baffling
		// "invalid nonce" instead of the real problem.
		if ( empty( $_POST ) && ( isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0 ) > 0 ) {
			wp_send_json_error(
				array( 'message' => __( 'Your photos are too large to send together. Remove one and try again.', 'opengunstore' ) ),
				413
			);
		}

		// Honeypot: pretend it worked so bots don't learn what tripped them.
		$honeypot = isset( $_POST['contact_website'] ) ? trim( (string) wp_unslash( (string) $_POST['contact_website'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- honeypot; only tested for emptiness.
		if ( '' !== $honeypot ) {
			wp_send_json_success( array( 'ref' => SellSubmission::make_ref() ) );
		}

		$nonce = isset( $_POST['_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Your session expired — please try again.', 'opengunstore' ),
					'code'    => 'bad_nonce',
				),
				403
			);
		}

		// Signed timestamp from handle_token(): humans need a few seconds to
		// fill a form this size; bots submit instantly.
		$ts  = isset( $_POST['ts'] ) ? (int) $_POST['ts'] : 0;
		$sig = isset( $_POST['sig'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['sig'] ) ) : '';
		$age = time() - $ts;
		if (
			$ts <= 0
			|| ! hash_equals( hash_hmac( 'sha256', (string) $ts, wp_salt( 'nonce' ) ), $sig )
			|| $age < self::MIN_FILL_SECONDS
			|| $age > self::MAX_FILL_SECONDS
		) {
			wp_send_json_error( array( 'message' => __( 'Something went wrong — please try again.', 'opengunstore' ) ), 422 );
		}

		$ip = RateLimit::ip();
		if ( RateLimit::count( 'sell', $ip, HOUR_IN_SECONDS ) >= self::RL_HOUR_MAX || RateLimit::count( 'sell_short', $ip, self::RL_SHORT_WINDOW ) >= 1 ) {
			wp_send_json_error(
				array( 'message' => __( 'Too many submissions from your connection — please wait a few minutes and try again.', 'opengunstore' ) ),
				429
			);
		}
		// NB: the attempt is counted only once the submission is well-formed
		// (below), and given back when a photo is rejected, so a validation typo
		// or a rejected photo never consumes the seller's rate-limit budget.

		$result = SellSubmission::from_post( $_POST );
		if ( ! empty( $result['errors'] ) ) {
			wp_send_json_error( array( 'errors' => $result['errors'] ), 422 );
		}
		$data = $result['data'];

		$files = isset( $_FILES['photos'] ) && is_array( $_FILES['photos'] )
			? $this->normalize_files_array( $_FILES['photos'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalize_files_array() validates each file.
			: array();
		if ( count( $files ) < 1 || count( $files ) > self::MAX_PHOTOS ) {
			wp_send_json_error(
				array(
					'errors' => array(
						/* translators: %d max number of photos */
						'photos' => sprintf( __( 'Please add 1–%d photos.', 'opengunstore' ), self::MAX_PHOTOS ),
					),
				),
				422
			);
		}

		$store = new DocumentStorage();
		if ( $store->sell_dir_total_bytes() > DocumentStorage::SELL_DIR_MAX_BYTES ) {
			error_log( 'ffl-core: sell-photo dir over SELL_DIR_MAX_BYTES; rejecting submission' );
			wp_send_json_error(
				array( 'message' => __( 'We are temporarily unable to accept photo submissions. Please email us and we will help you directly.', 'opengunstore' ) ),
				503
			);
		}
		// Counted before the photos are stored, in one statement: submissions sent
		// at the same moment each get their own number.
		$hour  = RateLimit::hit( 'sell', $ip, HOUR_IN_SECONDS );
		$short = RateLimit::hit( 'sell_short', $ip, self::RL_SHORT_WINDOW );
		if ( $hour > self::RL_HOUR_MAX || $short > 1 ) {
			wp_send_json_error(
				array( 'message' => __( 'Too many submissions from your connection — please wait a few minutes and try again.', 'opengunstore' ) ),
				429
			);
		}
		$stored = array();
		foreach ( $files as $file ) {
			if ( (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_OK ) {
				$this->unlink_stored( $store, $stored );
				RateLimit::undo( 'sell', $ip, HOUR_IN_SECONDS );
				RateLimit::undo( 'sell_short', $ip, self::RL_SHORT_WINDOW );
				wp_send_json_error(
					array( 'errors' => array( 'photos' => __( 'A photo failed to upload — please try again.', 'opengunstore' ) ) ),
					422
				);
			}
			$saved = $store->store_sell_photo( $file );
			if ( is_wp_error( $saved ) ) {
				$this->unlink_stored( $store, $stored );
				RateLimit::undo( 'sell', $ip, HOUR_IN_SECONDS );
				RateLimit::undo( 'sell_short', $ip, self::RL_SHORT_WINDOW );
				wp_send_json_error(
					array( 'errors' => array( 'photos' => $saved->get_error_message() ) ),
					422
				);
			}
			$stored[] = $saved;
		}

		$ref        = SellSubmission::make_ref();
		$photo_urls = array();
		foreach ( $stored as $rec ) {
			$photo_urls[] = self::photo_url( (string) $rec['filename'] );
		}
		if ( ! $this->notify_staff( $data, $photo_urls, $ref, $ip ) ) {
			// The POS CRM or the email is the ONLY record of a submission — if
			// neither took it, keeping the photos would strand them with no pointer.
			// Fail loud.
			$this->unlink_stored( $store, $stored );
			wp_send_json_error(
				array( 'message' => __( 'We could not send your submission right now. Please try again in a few minutes.', 'opengunstore' ) ),
				500
			);
		}

		wp_send_json_success( array( 'ref' => $ref ) );
	}

	/**
	 * Tell staff about a stored submission: file it in the POS CRM and, when the
	 * POS did not take it, email it. Filed => no email (the team mailbox feeds the
	 * CRM, so the email would come back as a duplicate).
	 *
	 * @param array<string,string> $data       Clean data from SellSubmission::from_post().
	 * @param string[]             $photo_urls Staff-only photo links.
	 * @return bool False when neither the POS nor the email took it.
	 */
	public function notify_staff( array $data, array $photo_urls, string $ref, string $ip ): bool {
		if ( PosInquiry::send( SellSubmission::pos_payload( $data, $photo_urls, $ref ) ) ) {
			return true;
		}
		$mail = SellSubmission::compose_email(
			$data,
			$photo_urls,
			$ref,
			array(
				'recipient'      => self::recipient(),
				'store'          => wp_specialchars_decode( StoreIdentity::name(), ENT_QUOTES ),
				'date'           => date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
				'ip'             => $ip,
				'page'           => wp_parse_url( (string) wp_get_referer(), PHP_URL_PATH ) ?: '(unknown page)',
				'retention_days' => (int) get_option( 'ffl_core_sell_retention_days', self::DEFAULT_RETENTION_DAYS ),
			)
		);
		if ( wp_mail( $mail['to'], $mail['subject'], $mail['body'], $mail['headers'] ) ) {
			return true;
		}
		// Do not echo $mail['to'] back to the public — that leaks the internal
		// notification address; it is logged server-side only.
		error_log( sprintf( 'ffl-core: sell submission %s email failed (to: %s)', $ref, $mail['to'] ) );
		return false;
	}

	/**
	 * Stream a stored sell photo to logged-in staff or to the POS. See
	 * resolve_photo() for who gets in. No nonce by design — these links live
	 * in emails and must outlast nonce lifetime.
	 */
	public function handle_photo(): void {
		// Never let a page cache keep a copy, whichever way the caller got in.
		do_action( 'litespeed_control_set_nocache', 'ffl-core sell photo' );
		$result = self::resolve_photo( $_GET, $_SERVER, new DocumentStorage() ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- resolve_photo() verifies the request signature.
		if ( isset( $result['status'] ) ) {
			wp_die( esc_html( (string) $result['message'] ), (int) $result['status'] );
		}
		DocumentStorage::stream( $result );
	}

	/**
	 * Which stored photo this request may read, or why not.
	 *
	 * Two ways in, both still bound to the link's filename HMAC (`sig`), which
	 * stops filename guessing:
	 *  - a logged-in user who can edit orders or manage WooCommerce;
	 *  - the store's POS, which signs the request (see pos_signed()).
	 * Either way the file comes from the same sell-photo lookup, so neither
	 * widens which files can be read.
	 *
	 * @param array<string,mixed> $get    Request query ($_GET).
	 * @param array<string,mixed> $server Request environment ($_SERVER) — method and POS headers.
	 * @return array{path:string,mime:string}|array{status:int,message:string}
	 */
	public static function resolve_photo( array $get, array $server, DocumentStorage $store, ?int $now = null ): array {
		$filename = isset( $get['filename'] ) ? sanitize_file_name( wp_unslash( (string) $get['filename'] ) ) : '';
		$sig      = isset( $get['sig'] ) ? sanitize_text_field( wp_unslash( (string) $get['sig'] ) ) : '';
		$staff    = current_user_can( 'edit_shop_orders' ) || current_user_can( 'manage_woocommerce' );
		if ( ! $staff && ! self::pos_signed( $filename, $server, $now ?? time() ) ) {
			return array( 'status' => 403, 'message' => __( 'Forbidden', 'opengunstore' ) );
		}
		if ( '' === $filename || ! hash_equals( self::photo_sig( $filename ), $sig ) ) {
			return array( 'status' => 403, 'message' => __( 'Bad link', 'opengunstore' ) );
		}
		$result = $store->locate_sell_photo( $filename );
		if ( isset( $result['error'] ) ) {
			return array( 'status' => 404, 'message' => __( 'Not found — the photo may have been removed by the retention cleanup.', 'opengunstore' ) );
		}
		return $result;
	}

	/**
	 * Did the store's POS sign this photo request?
	 *
	 *   x-osa-timestamp: <unix seconds>
	 *   x-osa-signature: hex(HMAC-SHA256(webhook_secret,
	 *                        "<timestamp>.<METHOD>\n" . ACTION_PHOTO . "\n<filename>"))
	 *
	 * The same headers, secret, five-minute window and constant-time check as
	 * every other POS → shop request (Pos\Signature); the "body" is the method,
	 * action and filename joined by newlines, so a signature is good for one
	 * photo only. Blank secret = refused.
	 *
	 * @param array<string,mixed> $server Request environment ($_SERVER).
	 */
	public static function pos_signed( string $filename, array $server, int $now ): bool {
		if ( '' === $filename ) {
			return false;
		}
		$header = static fn( string $name ): string => trim( (string) ( $server[ 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) ) ] ?? '' ) );
		$method = strtoupper( (string) ( $server['REQUEST_METHOD'] ?? '' ) );
		return Connection::verify_inbound(
			$header( Signature::HEADER_TS ),
			$header( Signature::HEADER_SIG ),
			self::pos_photo_message( $method, $filename ),
			$now
		);
	}

	/** What the POS signs (after "<timestamp>.") to fetch $filename. */
	public static function pos_photo_message( string $method, string $filename ): string {
		return $method . "\n" . self::ACTION_PHOTO . "\n" . $filename;
	}

	public static function photo_url( string $filename ): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION_PHOTO,
				'filename' => rawurlencode( $filename ),
				'sig'      => self::photo_sig( $filename ),
			),
			admin_url( 'admin-ajax.php' )
		);
	}

	private static function photo_sig( string $filename ): string {
		return hash_hmac( 'sha256', $filename, wp_salt( 'auth' ) );
	}

	/**
	 * Notification recipient(s): the option (comma-separated, validated on
	 * save) or the site admin email. Returned as a comma-joined string —
	 * wp_mail accepts that directly.
	 */
	public static function recipient(): string {
		$raw    = (string) get_option( 'ffl_core_sell_notify_email', '' );
		$emails = array_filter( array_map( 'trim', explode( ',', $raw ) ), 'is_email' );
		if ( empty( $emails ) ) {
			return (string) get_option( 'admin_email' );
		}
		return implode( ',', $emails );
	}

	// ---- Spam / abuse helpers -------------------------------------------

	/**
	 * Transpose PHP's multi-file $_FILES shape (photos[] → arrays keyed by
	 * attribute) into a list of per-file arrays shaped like single uploads.
	 */
	private function normalize_files_array( array $files ): array {
		if ( ! isset( $files['name'] ) ) {
			return array();
		}
		if ( ! is_array( $files['name'] ) ) {
			return array( $files ); // Single file submitted without [].
		}
		$out = array();
		foreach ( array_keys( $files['name'] ) as $i ) {
			$out[] = array(
				'name'     => $files['name'][ $i ] ?? '',
				'type'     => $files['type'][ $i ] ?? '',
				'tmp_name' => $files['tmp_name'][ $i ] ?? '',
				'error'    => $files['error'][ $i ] ?? UPLOAD_ERR_NO_FILE,
				'size'     => $files['size'][ $i ] ?? 0,
			);
		}
		return $out;
	}

	private function unlink_stored( DocumentStorage $store, array $stored ): void {
		foreach ( $stored as $rec ) {
			$located = $store->locate_sell_photo( (string) $rec['filename'] );
			if ( isset( $located['path'] ) ) {
				@unlink( (string) $located['path'] );
			}
		}
	}

	// ---- Retention cleanup ----------------------------------------------

	public function maybe_schedule_cleanup(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public function run_cleanup(): void {
		$days = (int) get_option( 'ffl_core_sell_retention_days', self::DEFAULT_RETENTION_DAYS );
		if ( $days <= 0 ) {
			return;
		}
		$store  = new DocumentStorage();
		$dir    = $store->sell_dir();
		$cutoff = time() - $days * DAY_IN_SECONDS;
		$keep   = array( '.htaccess', 'web.config', 'index.php' );
		foreach ( (array) glob( trailingslashit( $dir ) . '*' ) as $path ) {
			if ( ! is_string( $path ) || ! is_file( $path ) || in_array( basename( $path ), $keep, true ) ) {
				continue;
			}
			if ( (int) filemtime( $path ) < $cutoff ) {
				@unlink( $path );
			}
		}
	}
}
