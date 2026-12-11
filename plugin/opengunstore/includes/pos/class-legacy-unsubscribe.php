<?php
/**
 * Unsubscribe links in marketing email the shop already sent point at FluentCRM:
 *
 *   https://<shop>/?fluentcrm=1&route=unsubscribe&secure_hash=<hash>
 *
 * Once the marketing list has moved to the POS and FluentCRM is deactivated,
 * nothing on the shop answers them: WordPress shows an ordinary page and the
 * reader stays subscribed. From that moment this sends them to the POS, which
 * knows the old hashes:
 *
 *   <POS base URL>/unsubscribe?legacy=<hash>
 *
 * A "manage subscription" link (route=manage_subscription, same hash) goes to
 * the same page: the POS has no preferences page, and leaving the list is what
 * such a link was for. A mail client's one-click unsubscribe is a POST to the
 * unsubscribe link; it is redirected with 307, so it arrives at the POS as the
 * POST that takes the reader off the list.
 *
 * There is no switch. While FluentCRM is active it answers its own links and
 * this does nothing; the moment it is gone, this takes over.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Pos;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-connection.php';

final class LegacyUnsubscribe {

	/** FluentCRM's routes that end at the POS's unsubscribe page. */
	private const ROUTES = array( 'unsubscribe', 'manage_subscription' );

	/**
	 * Pure. The redirect's status: 307 keeps a one-click unsubscribe a POST (a
	 * 302 would turn it into a GET, which only shows the page); a link somebody
	 * clicked, and anything on the manage-subscription route, is a plain 302.
	 *
	 * @param array<string,mixed> $query  The request's query arguments.
	 * @param string              $method The request method.
	 */
	public static function status( array $query, string $method ): int {
		return 'POST' === strtoupper( $method ) && 'unsubscribe' === ( $query['route'] ?? null ) ? 307 : 302;
	}

	/** FluentCRM's main file defines this while the plugin is active. */
	private const FLUENTCRM = 'FLUENTCRM';

	/**
	 * `init` runs before WordPress parses the request or picks a template, so
	 * the page the link would otherwise land on is never rendered. Priority 1:
	 * nothing else needs to run for a request that is about to leave.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'maybe_redirect' ), 1 );
	}

	/**
	 * Pure. Where a request should be sent, or '' to leave it to WordPress.
	 *
	 * The POS address comes from the stored connection only; the request
	 * contributes nothing but the hash, and only in FluentCRM's own alphabet.
	 *
	 * @param array<string,mixed> $query            The request's query arguments.
	 * @param bool                $fluentcrm_active FluentCRM is running (it handles the link).
	 * @param string              $pos_base_url     The connected POS, '' when there is none.
	 */
	public static function target( array $query, bool $fluentcrm_active, string $pos_base_url ): string {
		if ( $fluentcrm_active || ! isset( $query['fluentcrm'] ) || ! in_array( $query['route'] ?? null, self::ROUTES, true ) ) {
			return '';
		}
		$hash = $query['secure_hash'] ?? null;
		if ( ! is_string( $hash ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{8,128}\z/', $hash ) ) {
			return '';
		}
		$base = rtrim( trim( $pos_base_url ), '/' );
		if ( 1 !== preg_match( '#^https?://[^/]#i', $base ) ) {
			return '';
		}
		return $base . '/unsubscribe?legacy=' . rawurlencode( $hash );
	}

	/** The `init` callback: redirect and stop, or return and let the page load. */
	public static function maybe_redirect(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a link in an email carries no nonce; target() matches the values against fixed patterns and uses nothing else.
		$query  = (array) wp_unslash( $_GET );
		$target = self::target(
			$query,
			defined( self::FLUENTCRM ),
			Connection::configured() ? (string) Connection::settings()['base_url'] : ''
		);
		if ( '' === $target ) {
			return;
		}
		// wp_safe_redirect() only leaves the site for a host on this list; the
		// POS is another host by design. Added here, for a request that ends
		// two lines down, so nothing else on the site can redirect there.
		$host = (string) wp_parse_url( $target, PHP_URL_HOST );
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $host ) {
				$hosts   = (array) $hosts;
				$hosts[] = $host;
				return $hosts;
			}
		);
		nocache_headers();
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'get';
		if ( wp_safe_redirect( $target, self::status( $query, $method ) ) ) {
			exit;
		}
	}
}
