<?php
/**
 * POS client — the one server-to-server transport to Frappe.
 *
 * A leaf utility (depends on nothing else in this plugin) so every caller — the
 * dropship console, the MAP / CRM / sync surfaces, and Pos\Connection — shares
 * ONE transport, ONE error classifier and ONE credential scrubber. The scoped
 * Frappe key is read by the caller and passed in; it never lives here as state
 * and never leaves the server.
 *
 * Moved from FflCore\Dropship\PosClient; that name is still an alias (see
 * dropship/class-pos-client.php), so older callers need no change.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Pos;

defined( 'ABSPATH' ) || exit;

final class Client {

	/**
	 * Call a whitelisted POS method. Settings are handed in (base_url / api_key /
	 * api_secret) so this stays a pure transport with no option coupling.
	 *
	 * @param array<string,mixed>           $settings POS connection settings.
	 * @param array<string,mixed>|\stdClass $args     JSON body for the method — a
	 *                                                 decoded JSON object passes
	 *                                                 through with its `{}` intact.
	 * @param int                 $timeout  Seconds to wait for the POS. Default 20
	 *                                      suits the console's quick verbs; slow
	 *                                      synchronous work (the product-page pull
	 *                                      downloads gallery images inside the POS
	 *                                      request) passes a larger budget.
	 * @return array<string,mixed>|\WP_Error The POS `message` payload, or an error
	 *                                        whose code is the classify() bucket.
	 */
	public static function call( array $settings, string $method, array|\stdClass $args, int $timeout = 20 ) {
		$base   = untrailingslashit( (string) ( $settings['base_url'] ?? '' ) );
		$key    = (string) ( $settings['api_key'] ?? '' );
		$secret = (string) ( $settings['api_secret'] ?? '' );

		if ( '' === $base || '' === $key || '' === $secret ) {
			return new \WP_Error( 'not_configured', __( 'The POS connection is not configured.', 'opengunstore' ) );
		}

		$response = wp_remote_post(
			$base . '/api/method/' . rawurlencode( $method ),
			array(
				'timeout' => max( 1, $timeout ),
				'headers' => array(
					'Authorization' => 'token ' . $key . ':' . $secret,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => wp_json_encode( $args ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'unreachable', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body = is_array( $body ) ? $body : array();

		if ( $code >= 400 ) {
			return new \WP_Error( self::classify( $code, $body, $method ), self::error_message( $body, $code ) );
		}

		$message = array_key_exists( 'message', $body ) ? $body['message'] : $body;
		return is_array( $message ) ? $message : array();
	}

	/**
	 * Classify a POS failure into a stable code.
	 *
	 * Frappe masks "record not found" as a 403 PermissionError so an unauthorised
	 * caller cannot enumerate records. That masking is right at the door and wrong
	 * behind it: reporting a missing record as "not allowed" sends staff to an
	 * administrator for something an administrator cannot fix. A named
	 * DoesNotExistError is honoured whatever the status, so this stays correct
	 * once the POS reports it clearly past the gate. A not-yet-deployed whitelisted
	 * method answers 417 "Failed to get method … has no attribute" — distinct from
	 * a business-validation 417 (a real frappe.throw), which must still surface,
	 * and from a bug inside a deployed method (an AttributeError of its own), whose
	 * real message must reach the operator rather than "update the POS".
	 *
	 * @param array<string,mixed> $body   Decoded response body.
	 * @param string              $method The method called, when known: then only
	 *                                    an answer that names that method (or its
	 *                                    module) as missing is "not deployed".
	 */
	public static function classify( int $status, array $body, string $method = '' ): string {
		$exception = (string) ( $body['exception'] ?? '' );
		if ( self::method_missing( $exception, $method ) ) {
			return 'not_deployed';
		}
		if ( 404 === $status || false !== stripos( $exception, 'DoesNotExistError' ) ) {
			return 'not_found';
		}
		// The POS drop-ship extension (osa_dropship) is installed but switched off:
		// its endpoints refuse with this sentence (ffl_core require_enabled). Not a
		// key problem — a manager turns it back on under Settings → Extensions.
		if ( 403 === $status && false !== stripos( self::error_message( $body, $status ), 'is turned off for this store' ) ) {
			return 'switched_off';
		}
		if ( 401 === $status || 403 === $status ) {
			return 'forbidden';
		}
		// A deliberate `frappe.throw` answers 417 with a frappe.exceptions.* type —
		// verified live. Every one of these is DETERMINISTIC policy: the brake
		// refusals, "No line 999999 on this order", "No lines selected", a rules
		// fingerprint that moved. Folding them into `http_error` marked them
		// retryable, so the UI could offer "Try again" for an answer that will never
		// change, and the logs mixed refusals into infrastructure noise (G4-BUG-05).
		//
		// This test runs AFTER not_deployed on purpose: a missing whitelisted method
		// is also a 417 ValidationError, and it is a different problem with a
		// different fix.
		if ( 417 === $status && false !== stripos( $exception, 'frappe.exceptions.' ) ) {
			return 'policy_refused';
		}
		return 'http_error';
	}

	/**
	 * Whether the POS answered that the called method does not exist there.
	 *
	 * Frappe resolves a command and fails with "Failed to get method for command
	 * <m> with module 'x' has no attribute 'y'" (or "No module named '<path>'"), or
	 * refuses a function that is not whitelisted. With the method known, the
	 * missing name has to be one of its own path segments: anything else is a
	 * fault inside a method that IS there.
	 */
	private static function method_missing( string $exception, string $method ): bool {
		$unresolved = false !== stripos( $exception, 'Failed to get method' );
		$refused    = false !== stripos( $exception, 'is not whitelisted' );
		if ( ! $unresolved && ! $refused ) {
			return false;
		}
		if ( '' === $method ) {
			return $unresolved;
		}
		if ( $refused ) {
			return false !== strpos( $exception, $method );
		}
		foreach ( explode( '.', $method ) as $part ) {
			if ( '' !== $part && false !== strpos( $exception, "has no attribute '" . $part . "'" ) ) {
				return true;
			}
		}
		return (bool) preg_match( "/No module named '([^']+)'/", $exception, $m ) && 0 === strpos( $method, $m[1] );
	}

	/**
	 * Whether "Try again" can help: the POS did not answer, or failed on its side.
	 * A refusal (policy_refused, forbidden), a missing record or method, or a
	 * missing connection gets the same answer on every try.
	 */
	public static function retryable( string $code ): bool {
		return in_array( $code, array( 'unreachable', 'http_error' ), true );
	}

	/**
	 * The most specific message a POS error body offers.
	 *
	 * A frappe.throw does NOT put its text in top-level `message` — it lands in
	 * `_server_messages` (a JSON-encoded list of JSON-encoded {message,title}).
	 * Reading only `message` would reduce a real validation error to a bare "POS
	 * returned 417". Prefer the server message, then the exception line, then the
	 * status. Callers scrub whatever is returned before display.
	 *
	 * @param array<string,mixed> $body
	 */
	public static function error_message( array $body, int $code ): string {
		if ( isset( $body['message'] ) && is_string( $body['message'] ) && '' !== $body['message'] ) {
			return $body['message'];
		}
		$server = json_decode( (string) ( $body['_server_messages'] ?? '' ), true );
		if ( is_array( $server ) ) {
			foreach ( $server as $entry ) {
				$decoded = json_decode( (string) $entry, true );
				$text    = is_array( $decoded ) ? (string) ( $decoded['message'] ?? '' ) : (string) $entry;
				$text    = trim( wp_strip_all_tags( $text ) );
				if ( '' !== $text ) {
					return $text;
				}
			}
		}
		if ( isset( $body['exception'] ) && is_string( $body['exception'] ) && '' !== $body['exception'] ) {
			// Drop the leading "module.Class: " so the operator sees the sentence.
			return (string) preg_replace( '/^[\w.]+(?:Error|Exception):\s*/', '', $body['exception'] );
		}
		return sprintf(
			/* translators: %d: HTTP status code */
			__( 'The POS returned an error (%d).', 'opengunstore' ),
			$code
		);
	}

	/**
	 * Strip anything credential-shaped out of a message we did not author.
	 *
	 * Frappe error bodies can quote the failing request, headers included. A
	 * relayed secret is just as leaked as a printed one.
	 */
	public static function scrub( string $message ): string {
		// The `token key:secret` pair first: the keyword pattern would otherwise take
		// "Authorization: token" and leave the pair itself behind.
		$patterns = array(
			'/\btoken\s+[A-Za-z0-9_\-]+:[A-Za-z0-9_\-]+/i',
			'/\b(api[_-]?key|api[_-]?secret|token|authorization|secret)\b\s*[:=]?\s*\S+/i',
		);
		$scrubbed = (string) preg_replace( $patterns, '[redacted]', $message );

		return '' === trim( $scrubbed ) ? __( 'The POS could not be reached.', 'opengunstore' ) : $scrubbed;
	}
}
