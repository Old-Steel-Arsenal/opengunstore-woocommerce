<?php
/**
 * Drop-ship Center (Dropship → Console) — admin-ajax proxy to the POS.
 *
 * The page manages drop-ship PRODUCTS through the same POS endpoints the POS
 * Drop-ship Center page uses (`distributor.center.*`, plus the few
 * `distributor.console.*` reads and writes it shares). This proxy is only the
 * near half of the boundary (Drop-ship v2, decoupling item 8):
 *
 *   - a nonce and `manage_woocommerce`, checked before anything else;
 *   - a verb whitelist: the browser names a verb, never a POS method, so the
 *     scoped Frappe key cannot be aimed anywhere else;
 *   - the payload is the method's keyword arguments, passed through as JSON.
 *
 * Every argument is validated by the POS, once, for both pages — this file holds
 * no copy of it, so a new POS option needs no PHP change here. Frappe drops any
 * keyword a whitelisted method does not declare, and the POS gates every method
 * on the key's roles (the far half).
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Dropship;

defined( 'ABSPATH' ) || exit;

require_once FFL_CORE_DIR . 'includes/dropship/class-pos-client.php';
require_once FFL_CORE_DIR . 'includes/dropship/class-console-proxy.php';

final class CenterAjax {

	public const ACTION       = 'ffl_dropship_center';
	public const NONCE_ACTION = 'ffl_dropship_center';
	public const CAPABILITY   = 'manage_woocommerce';

	private const CENTER  = 'osa_dropship.center.';
	private const CONSOLE = 'osa_dropship.console.';

	/**
	 * verb => POS method. Anything not named here is refused.
	 *
	 * @var array<string,string>
	 */
	private const VERBS = array(
		'overview'              => self::CENTER . 'overview',
		'sources_status'        => self::CENTER . 'sources_status',
		'products_listed'       => self::CENTER . 'products_listed',
		'products_catalog'      => self::CENTER . 'products_catalog',
		'product_detail'        => self::CENTER . 'product_detail',
		'product_update'        => self::CENTER . 'product_update',
		'product_bulk'          => self::CENTER . 'product_bulk',
		'log'                   => self::CENTER . 'log',
		'rules_get'             => self::CENTER . 'rules_get',
		'rules_save'            => self::CENTER . 'rules_save',
		'rules_delete'          => self::CENTER . 'rules_delete',
		'rules_count'           => self::CENTER . 'rules_count',
		'rules_preview'         => self::CENTER . 'rules_preview',
		'rules_apply'           => self::CENTER . 'rules_apply',
		'stock_settings_save'   => self::CENTER . 'stock_settings_save',
		'rules_apply_status'    => self::CONSOLE . 'rules_apply_status',
		'pricing_settings_get'  => self::CONSOLE . 'pricing_settings_get',
		'pricing_settings_save' => self::CONSOLE . 'pricing_settings_save',
		'catalog_vocab'         => self::CONSOLE . 'catalog_vocab',
	);

	/**
	 * Verbs that read the whole cross-distributor catalog (a rule plan, the
	 * pricing match counts, a bulk action over hundreds of products) and so get a
	 * longer wait than the quick reads.
	 */
	private const SLOW = array( 'rules_preview', 'rules_apply', 'rules_count', 'product_bulk', 'pricing_settings_get', 'pricing_settings_save', 'products_catalog', 'catalog_vocab' );

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified on the next line.
		$nonce   = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['nonce'] ) ) : '';
		$verb    = isset( $_POST['verb'] ) ? sanitize_key( wp_unslash( (string) $_POST['verb'] ) ) : '';
		$payload = isset( $_POST['payload'] ) ? wp_unslash( (string) $_POST['payload'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON; decoded and validated below.
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$denial = ConsoleProxy::authorize(
			current_user_can( self::CAPABILITY ),
			(bool) wp_verify_nonce( $nonce, self::NONCE_ACTION )
		);
		if ( null !== $denial ) {
			wp_send_json_error( array( 'message' => $denial['message'], 'code' => $denial['code'] ), $denial['status'] );
		}

		$method = self::pos_method( $verb );
		if ( null === $method ) {
			wp_send_json_error(
				array( 'message' => __( 'That is not something this page can do.', 'opengunstore' ), 'code' => 'ffl_dropship_bad_verb' ),
				400
			);
		}

		$result = PosClient::call(
			(array) get_option( ConsoleProxy::OPTION_SETTINGS, array() ),
			$method,
			self::args( $payload ),
			self::timeout( $verb )
		);
		if ( is_wp_error( $result ) ) {
			$code = (string) $result->get_error_code();
			wp_send_json_error( self::error_payload( $code, (string) $result->get_error_message() ), ConsoleProxy::error_status( $code ) );
		}
		wp_send_json_success( $result );
	}

	/** The POS method for a verb, or null when the page may not call it. */
	public static function pos_method( string $verb ): ?string {
		return self::VERBS[ $verb ] ?? null;
	}

	/** @return array<int,string> */
	public static function pos_methods(): array {
		return array_values( self::VERBS );
	}

	/**
	 * The method's keyword arguments: the browser's JSON object, as sent. Decoded
	 * as objects, not arrays, so it re-encodes verbatim — `{}` stays `{}` and an
	 * object with keys "0", "1" stays an object (as arrays, both would become
	 * lists and reach the POS as a list where a dict was sent). Anything that is
	 * not a JSON object (a list, a scalar, broken JSON) sends none — the POS then
	 * answers with its own "missing argument" message.
	 */
	public static function args( string $payload ): \stdClass {
		$decoded = json_decode( $payload );
		return $decoded instanceof \stdClass ? $decoded : new \stdClass();
	}

	public static function timeout( string $verb ): int {
		return in_array( $verb, self::SLOW, true ) ? 60 : 20;
	}

	/**
	 * A failure the page can show. The POS's own sentence stands (scrubbed of
	 * anything credential-shaped) — it is written for the operator — except where
	 * there is no sentence to relay. `retryable` says whether "Try again" can help.
	 *
	 * @return array{code:string,message:string,retryable:bool}
	 */
	public static function error_payload( string $code, string $message ): array {
		$retryable = PosClient::retryable( $code );

		if ( 'not_deployed' === $code ) {
			$message = __( 'The POS does not have the Drop-ship Center: install the Drop-ship extension on the POS (Settings → Extensions), then reload this page.', 'opengunstore' );
		} elseif ( 'switched_off' === $code ) {
			$message = __( 'The Drop-ship extension is turned off on the POS. A manager can turn it on under Settings → Extensions.', 'opengunstore' );
		} elseif ( 'not_configured' === $code ) {
			$message = __( 'The POS connection is not set up. An administrator can fill it in under Dropship → Settings.', 'opengunstore' );
		} elseif ( 'forbidden' === $code ) {
			$message = __( 'The POS refused the request: the API key on Dropship → Settings does not have the drop-ship roles. Ask an administrator to check the key.', 'opengunstore' );
		} elseif ( 'unreachable' === $code ) {
			/* translators: %s: the transport's own error, e.g. a timeout. */
			$message = sprintf( __( 'The POS did not answer. Check that it is up, then try again. (%s)', 'opengunstore' ), $message );
		}

		return array(
			'code'      => $code,
			'message'   => PosClient::scrub( $message ),
			'retryable' => $retryable,
		);
	}
}
