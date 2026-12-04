<?php
/**
 * POS → shop request signature check.
 *
 *   x-osa-timestamp: <unix seconds>
 *   x-osa-signature: hex(HMAC-SHA256(secret, "<timestamp>.<raw body>"))
 *
 * A pure function over the RAW body with a five-minute clock window and a
 * constant-time compare. Shared by every inbound POS route; moved here from
 * Dropship\StatusWebhook, which keeps its constants and `verify()` as
 * delegates (osa-growth calls them).
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Pos;

defined( 'ABSPATH' ) || exit;

final class Signature {

	public const MAX_SKEW   = 300;
	public const HEADER_TS  = 'x-osa-timestamp';
	public const HEADER_SIG = 'x-osa-signature';

	/**
	 * Is this request genuinely from the POS?
	 *
	 * Fails closed on every missing piece — no secret configured, no headers, a
	 * timestamp outside the window — and compares in constant time.
	 */
	public static function verify( string $secret, string $timestamp, string $signature, string $raw_body, int $now ): bool {
		if ( '' === $secret || '' === $timestamp || '' === $signature ) {
			return false;
		}
		if ( ! ctype_digit( $timestamp ) || abs( $now - (int) $timestamp ) > self::MAX_SKEW ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $secret );
		return hash_equals( $expected, strtolower( trim( $signature ) ) );
	}
}
