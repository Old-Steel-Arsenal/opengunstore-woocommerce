<?php
/**
 * Web inquiry -> POS CRM.
 *
 * Hands a website form submission (email-for-price, sell-your-gun, ask about a
 * gun) to the POS, which files it in its CRM. A thin wrapper over the shared
 * POS Connection: the caller only needs to know whether the POS filed it, because the
 * answer decides whether the staff notification email is still needed.
 *
 * Best effort by design: the visitor is waiting on this request, so a short
 * timeout, and every failure (not configured, unreachable, refused, not filed)
 * is just "false". Nothing here throws or prints.
 *
 * @package FflCore\Crm
 */

declare( strict_types=1 );

namespace FflCore\Crm;

use FflCore\Pos\Connection;

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/pos/class-connection.php';

final class PosInquiry {

	public const METHOD  = 'ffl_woo_sync.woocommerce.client_api.web_inquiry';
	public const TIMEOUT = 8;

	/** Whether the POS connection is set up (the "Ask about this gun" form needs it). */
	public static function configured(): bool {
		return Connection::configured();
	}

	/**
	 * File one submission in the POS CRM.
	 *
	 * @param array<string,mixed> $payload kind, email, and optionally full_name, phone,
	 *                                     message, sku, url, details, photos, event_id.
	 *                                     A missing event_id is generated: the POS files
	 *                                     one record per id, so a repeat of the same id
	 *                                     is harmless.
	 * @return bool True only when the POS answered that it filed the submission.
	 */
	public static function send( array $payload ): bool {
		try {
			if ( ! Connection::configured() ) {
				return false;
			}
			if ( '' === (string) ( $payload['event_id'] ?? '' ) ) {
				$payload['event_id'] = wp_generate_uuid4();
			}
			$result = Connection::call( self::METHOD, $payload, self::TIMEOUT );
			if ( ! is_wp_error( $result ) && true === ( $result['filed'] ?? false ) ) {
				return true;
			}
			$why = is_wp_error( $result ) ? $result->get_error_code() : 'not filed';
		} catch ( \Throwable $e ) {
			$why = get_class( $e );
		}
		// Configured but not filed: the caller falls back to email, and this line is
		// how anyone learns the CRM filing stopped working.
		error_log( sprintf( 'ffl-core: web inquiry (%s) not filed in the POS CRM: %s', (string) ( $payload['kind'] ?? '' ), $why ) );
		return false;
	}
}
