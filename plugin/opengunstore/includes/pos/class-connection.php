<?php
/**
 * The shop's connection to its POS (Frappe): where the credentials live and the
 * two things the shop does with them — call a whitelisted POS method, and verify
 * a request the POS signed.
 *
 * The option key is `ffl_core_dropship_pos` for historical reasons (the drop-ship
 * console was the first user); stored data is unchanged. Every surface that talks
 * to the POS (CRM inquiries, events, the console) goes through here, so nothing
 * else needs to know where the credentials are kept.
 *
 * Dependency rule: this directory depends on nothing else in the plugin; the
 * dropship / crm / catalog code may depend on it.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Pos;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-client.php';
require_once __DIR__ . '/class-signature.php';

final class Connection {

	/** The stored connection: base_url, api_key, api_secret, webhook_secret. Never rendered. */
	public const OPTION = 'ffl_core_dropship_pos';

	/** @return array<string,mixed> */
	public static function settings(): array {
		return (array) get_option( self::OPTION, array() );
	}

	/** Is this POS connection array complete — base URL, key and secret all present? */
	public static function is_configured( array $settings ): bool {
		return '' !== (string) ( $settings['base_url'] ?? '' )
			&& '' !== (string) ( $settings['api_key'] ?? '' )
			&& '' !== (string) ( $settings['api_secret'] ?? '' );
	}

	/** Is this site connected to a POS? */
	public static function configured(): bool {
		return self::is_configured( self::settings() );
	}

	/** Shown in a secret field that already has a stored value; never stored. */
	public const MASK = '••••••••';

	/** @var array<int,string> */
	private const SECRETS = array( 'api_key', 'api_secret', 'webhook_secret' );

	/** Secrets whose blank state means something (status events off), so they can be cleared. */
	public const CLEARABLE = array( 'webhook_secret' );

	/**
	 * Pure. The option after a manual save: posted values merged over the stored
	 * ones, secrets write-only.
	 *
	 *   - a secret left blank, absent, or posted as the mask keeps its stored value,
	 *     so a save that only changes the base URL does not wipe the key;
	 *   - a clearable secret is wiped only by its explicit `<key>_clear` flag.
	 *
	 * @param array<string,mixed> $input  Posted values.
	 * @param array<string,mixed> $stored Currently saved values.
	 * @return array<string,string>
	 */
	public static function sanitize( array $input, array $stored ): array {
		$out = array(
			'base_url'       => self::clean_url( (string) ( $input['base_url'] ?? ( $stored['base_url'] ?? '' ) ) ),
			'api_key'        => (string) ( $stored['api_key'] ?? '' ),
			'api_secret'     => (string) ( $stored['api_secret'] ?? '' ),
			// Shared with the POS (WooCommerce Settings → Outbound status webhook
			// secret); signs the drop-ship status events StatusWebhook accepts.
			'webhook_secret' => (string) ( $stored['webhook_secret'] ?? '' ),
		);
		foreach ( self::SECRETS as $key ) {
			if ( in_array( $key, self::CLEARABLE, true ) && ! empty( $input[ $key . '_clear' ] ) ) {
				$out[ $key ] = '';
				continue;
			}
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$value = trim( (string) $input[ $key ] );
			if ( '' === $value || self::MASK === $value ) {
				continue;
			}
			$out[ $key ] = $value;
		}
		return $out;
	}

	/**
	 * Pure. What a screen may show: the base URL, whether each secret is set,
	 * and the API key's last four characters — never a secret's value.
	 *
	 * @param array<string,mixed> $stored
	 * @return array{base_url:string,api_key_set:bool,api_key_last4:string,api_secret_set:bool,webhook_secret_set:bool}
	 */
	public static function view( array $stored ): array {
		$key = (string) ( $stored['api_key'] ?? '' );
		return array(
			'base_url'           => (string) ( $stored['base_url'] ?? '' ),
			'api_key_set'        => '' !== $key,
			// Only when the key is long enough that four characters leave most of it unknown.
			'api_key_last4'      => strlen( $key ) >= 12 ? substr( $key, -4 ) : '',
			'api_secret_set'     => '' !== (string) ( $stored['api_secret'] ?? '' ),
			'webhook_secret_set' => '' !== (string) ( $stored['webhook_secret'] ?? '' ),
		);
	}

	/**
	 * Try the stored connection on a read-only POS method any signed-in user may
	 * call. The verdict never repeats a credential.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public static function probe(): array {
		$settings = self::settings();
		if ( ! self::is_configured( $settings ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Set the base URL, API key, and API secret first, then save.', 'opengunstore' ),
			);
		}
		$result = Client::call( $settings, ConnectionRoute::PROBE, new \stdClass(), 15 );
		if ( is_wp_error( $result ) ) {
			return array(
				'ok'      => false,
				'message' => Client::scrub( (string) $result->get_error_message() ),
			);
		}
		return array(
			'ok'      => true,
			'message' => __( 'Connected.', 'opengunstore' ),
		);
	}

	/**
	 * Trim, drop a trailing slash, and reject anything that is not http(s): the
	 * base URL is where signed requests go, so javascript:/ftp:/junk never survives.
	 */
	private static function clean_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return '';
		}
		if ( ! wp_parse_url( $url, PHP_URL_HOST ) ) {
			return '';
		}
		return untrailingslashit( esc_url_raw( $url ) );
	}

	/**
	 * Call a whitelisted POS method with the stored connection.
	 *
	 * @param array<string,mixed>|\stdClass $args JSON body for the method.
	 * @return array<string,mixed>|\WP_Error The POS `message` payload, or an error
	 *                                        whose code is Client::classify()'s bucket.
	 */
	public static function call( string $method, array|\stdClass $args, int $timeout = 20 ) {
		return Client::call( self::settings(), $method, $args, $timeout );
	}

	/**
	 * Did the POS sign this inbound request? Uses the stored `webhook_secret`
	 * (blank means inbound events are off, so everything is refused).
	 */
	public static function verify_inbound( string $timestamp, string $signature, string $raw_body, ?int $now = null ): bool {
		$secret = (string) ( self::settings()['webhook_secret'] ?? '' );
		return Signature::verify( $secret, $timestamp, $signature, $raw_body, $now ?? time() );
	}
}
