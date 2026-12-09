<?php
/**
 * Website → POS events: the one way the shop tells the POS what visitors did
 * (subscribed, unsubscribed, asked to be alerted, progressed through checkout)
 * and what it listed, so the POS can send the marketing email from one place.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Pos;

defined( 'ABSPATH' ) || exit;

/*
 * This docblock is the contract the POS endpoint is built against.
 *
 * REQUEST. Frappe method `ffl_woo_sync.woocommerce.client_api.web_events`, called
 * through Connection::call (POST /api/method/<method>, token auth, JSON body):
 *
 *   { "events": [ { "id": "<uuid4>", "type": "contact.subscribed",
 *                   "occurred_at": "2026-11-13T18:04:05+00:00", "data": { … } } ] }
 *
 * - `id` is unique per event and is the idempotency key: the shop re-sends the
 *   same id until it is acknowledged, so the POS MUST treat a repeated id as
 *   already processed (and still acknowledge it as accepted).
 * - `type` is `<noun>.<verb>` (^[a-z_]+\.[a-z_]+$); the shop's types are the
 *   constants below. `data` is type-specific and never goes to `error_log` (it
 *   carries email addresses). It does sit in the database, as part of the Action
 *   Scheduler action's arguments, until Action Scheduler purges finished actions
 *   (30 days by default).
 * - One event per request today (lazy: the array shape is the batch contract; the
 *   shop sends a single element until volume justifies batching).
 *
 * TYPES. `contact.unsubscribed`: a contact stopped being mailable on the shop's
 * side (asked to be taken off, bounced, or complained). Its `data`:
 *
 *   { "email": "pat@example.com", "status": "unsubscribed", "reason": "Too many emails" }
 *
 * - `email` is lower-cased and always present.
 * - `status` is one of `unsubscribed`, `bounced`, `complained`.
 * - `reason` is optional free text, 140 characters at most: what the reader
 *   answered when unsubscribing, or the mail service's diagnostic for a bounce
 *   or complaint. The key is absent when the shop has none.
 *
 * `contact.subscribed` from a model-alert form ("tell me when the next <model>
 * lists"): asking for an alert is subscribing. `source` is "Model alert: <hub
 * slug>", `tags` is [ "model-alert-<hub slug>" ], and an `alert.requested` with
 * kind `model` for the same address follows it.
 *
 * `product.listed`: a product was published on the shop and is not a drop-ship
 * listing at that moment (the shop's own new-arrivals rule). Its `data`:
 *
 *   { "product_id": 123, "sku": "ABC::SN1" }
 *
 * - Sent once per publish (a product unpublished and published again is sent
 *   again). Nothing else: the hook fires before WooCommerce has written the
 *   product's attributes and meta, so `sku` is absent when it was not written
 *   yet, and a listing marked drop-ship a moment later is still sent. Read the
 *   product through GET ffl-core/v1/digest-cards (class-marketing-route.php):
 *   its `state` says whether it is still worth announcing.
 *
 * RESPONSE. The method's `message` is:
 *
 *   { "accepted": [ "<id>", … ], "rejected": [ { "id": "<id>", "reason": "<short code>" }, … ] }
 *
 * - id in `accepted` → done.
 * - id in `rejected` → the POS will never take it (invalid data): logged once
 *   (id, type, reason; never data) and dropped, no retry. `reason` is a short
 *   machine code and must not echo event data; the shop keeps only [a-z0-9_] of
 *   it (40 characters at most) before logging, as a second guard.
 * - rejected with `unknown_type` → retried like an unanswered event: a POS one
 *   release behind does not know a type the shop already sends, and dropping
 *   an unsubscribe for that would keep the reader on the list.
 * - id in neither (or any HTTP error, timeout, malformed body) → retried.
 *
 * DELIVERY. emit() only enqueues an Action Scheduler async action (no HTTP in the
 * visitor's request). The action first schedules its own retry (the next attempt,
 * after the delay in BACKOFF: 60s, 5m, 30m, 2h, 12h, 1d, 1d), then POSTs the
 * event; if the POS settles it (accepted or rejected) the pre-scheduled retry is
 * unscheduled again. Retry-first is deliberate: if the PHP process is killed
 * inside the HTTP call (fatal, memory, host timeout) Action Scheduler marks this
 * action failed and never re-runs it, so a retry queued only after the call
 * returns would be lost with the event. An event is tried 8 times over about two
 * and a half days before it is given up on and logged (id, type, last error
 * code); the last attempt schedules nothing. If the retry cannot be scheduled the
 * attempt is still made (logged: id, type). If the unschedule fails the retry runs
 * once more, which is harmless because the POS dedupes on `id`. The POS endpoint
 * ships a phase after this code: a POS that has not been upgraded answers
 * `not_deployed`, which is treated as retryable on purpose so events queued before
 * the upgrade land once it arrives. Retry state lives in the Action Scheduler
 * action's arguments (the database), never in a cache that a deploy would flush.
 *
 * A site with no POS connection configured emits nothing.
 */

require_once __DIR__ . '/class-connection.php';

final class Events {

	public const HOOK    = 'ffl_core_pos_event';
	public const GROUP   = 'ffl-core-pos';
	public const METHOD  = 'ffl_woo_sync.woocommerce.client_api.web_events';
	public const TIMEOUT = 15;

	public const CONTACT_SUBSCRIBED   = 'contact.subscribed';
	public const CONTACT_UNSUBSCRIBED = 'contact.unsubscribed';
	public const ALERT_REQUESTED      = 'alert.requested';
	public const CHECKOUT_UPDATED     = 'checkout.updated';
	public const PRODUCT_LISTED       = 'product.listed';

	/** The rejection reason of a POS that does not know the event's type yet. */
	private const NOT_YET = 'unknown_type';

	/** Seconds to wait before retry N (0-based): 1m, 5m, 30m, 2h, 12h, 1d, 1d. */
	public const BACKOFF = array( 60, 300, 1800, 7200, 43200, 86400, 86400 );

	/**
	 * Queue one event for delivery. Safe to call from a visitor request: it never
	 * makes an HTTP call and never throws.
	 *
	 * @param array<string,mixed> $data Type-specific payload.
	 * @return bool True when the event was queued; false when it was not (bad type,
	 *              no POS connection on this site, or no Action Scheduler).
	 */
	public static function emit( string $type, array $data ): bool {
		try {
			if ( 1 !== preg_match( '/^[a-z_]+\.[a-z_]+\z/', $type ) || ! Connection::configured() ) {
				return false;
			}
			if ( ! function_exists( 'as_enqueue_async_action' ) ) {
				error_log( sprintf( 'ffl-core: POS event %s dropped: Action Scheduler is not available.', $type ) );
				return false;
			}
			$event = array(
				'id'          => wp_generate_uuid4(),
				'type'        => $type,
				'occurred_at' => gmdate( 'c' ),
				'data'        => $data,
			);
			if ( ! as_enqueue_async_action( self::HOOK, array( $event, 0 ), self::GROUP ) ) {
				error_log( sprintf( 'ffl-core: POS event %s (%s) could not be queued.', $event['id'], $type ) );
				return false;
			}
			return true;
		} catch ( \Throwable $e ) {
			error_log( sprintf( 'ffl-core: POS event %s dropped: %s', $type, get_class( $e ) ) );
			return false;
		}
	}

	/**
	 * Deliver one queued event (the Action Scheduler callback). Never throws.
	 *
	 * The next attempt is scheduled BEFORE the POS call (see DELIVERY above), and
	 * cancelled once the POS has a definite answer.
	 *
	 * @param array<string,mixed> $event   {id, type, occurred_at, data}.
	 * @param int                 $attempt 0 for the first try.
	 */
	public static function deliver( array $event, int $attempt = 0 ): void {
		$id           = (string) ( $event['id'] ?? '' );
		$type         = (string) ( $event['type'] ?? '' );
		$retry_args   = array( $event, $attempt + 1 );
		$prescheduled = false;
		$why          = null;

		if ( $attempt < count( self::BACKOFF ) ) {
			try {
				if ( ! function_exists( 'as_schedule_single_action' ) ) {
					throw new \RuntimeException( 'no_action_scheduler' );
				}
				if ( ! as_schedule_single_action( time() + self::BACKOFF[ $attempt ], self::HOOK, $retry_args, self::GROUP ) ) {
					throw new \RuntimeException( 'not_scheduled' );
				}
				$prescheduled = true;
			} catch ( \Throwable $e ) {
				error_log( sprintf( 'ffl-core: POS event %s (%s): retry could not be scheduled (%s); sending without one.', $id, $type, get_class( $e ) ) );
			}
		}

		try {
			$result = Connection::call( self::METHOD, array( 'events' => array( $event ) ), self::TIMEOUT );
			if ( is_array( $result ) ) {
				if ( in_array( $id, self::ids( $result['accepted'] ?? null ), true ) ) {
					self::settle( $prescheduled, $retry_args, $id, $type );
					return;
				}
				foreach ( (array) ( $result['rejected'] ?? array() ) as $row ) {
					if ( is_array( $row ) && $id === (string) ( $row['id'] ?? '' ) ) {
						if ( self::NOT_YET === self::reason_code( $row['reason'] ?? null ) ) {
							$why = self::NOT_YET;
							break; // the pre-scheduled retry stays (see RESPONSE above)
						}
						// Id, type and a sanitized reason only: `data` holds the visitor's email.
						error_log( sprintf( 'ffl-core: POS event %s (%s) rejected by the POS: %s', $id, $type, self::reason_code( $row['reason'] ?? null ) ) );
						self::settle( $prescheduled, $retry_args, $id, $type );
						return;
					}
				}
				$why = $why ?? 'not_acknowledged';
			} else {
				$why = is_wp_error( $result ) ? (string) $result->get_error_code() : 'unexpected_response';
			}
		} catch ( \Throwable $e ) {
			$why = get_class( $e );
		}

		// Not confirmed: the retry scheduled above, if any, stays.
		if ( $attempt >= count( self::BACKOFF ) ) {
			error_log( sprintf( 'ffl-core: POS event %s (%s) given up after %d attempts: %s', $id, $type, $attempt + 1, $why ) );
		}
	}

	/** The POS has a definite answer: cancel the retry scheduled before the call. Never throws. */
	private static function settle( bool $prescheduled, array $retry_args, string $id, string $type ): void {
		if ( ! $prescheduled ) {
			return;
		}
		try {
			if ( ! function_exists( 'as_unschedule_action' ) ) {
				throw new \RuntimeException( 'no_action_scheduler' );
			}
			as_unschedule_action( self::HOOK, $retry_args, self::GROUP );
		} catch ( \Throwable $e ) {
			// Harmless: the extra run is deduped by the POS on the event id.
			error_log( sprintf( 'ffl-core: POS event %s (%s): pre-scheduled retry could not be cancelled (%s).', $id, $type, get_class( $e ) ) );
		}
	}

	/** A POS rejection reason is a short code by contract; keep it that way before it reaches the log. */
	private static function reason_code( $reason ): string {
		$code = is_string( $reason ) ? substr( (string) preg_replace( '/[^a-z0-9_]/', '', $reason ), 0, 40 ) : '';
		return '' === $code ? 'unspecified' : $code;
	}

	/**
	 * @param mixed $list
	 * @return array<int,string>
	 */
	private static function ids( $list ): array {
		return array_values( array_map( 'strval', array_filter( (array) $list, 'is_scalar' ) ) );
	}
}
