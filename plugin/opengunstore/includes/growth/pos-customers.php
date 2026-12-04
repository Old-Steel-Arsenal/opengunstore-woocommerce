<?php
/**
 * Growth — POS customers module (POS customer batches → FluentCRM)
 *
 * Receiver for the gunstore POS: it posts batches of in-store customers and
 * this puts them in FluentCRM so the shop can email people who bought at the
 * counter, not just online.
 *
 *   POST /wp-json/opengunstore/v1/customers
 *   x-osa-timestamp: <unix seconds>
 *   x-osa-signature: hex(HMAC-SHA256(secret, "<timestamp>.<raw body>"))
 *   {"event_id": "...", "site": "retail",
 *    "customers": [{"customer": "...", "email": "...", "first_name": "...",
 *                   "last_name": "...", "modified": "..."}]}
 *
 * Auth is ffl-core's drop-ship status webhook scheme, reused as-is: the same
 * `StatusWebhook::verify()` over the RAW body in the permission callback, the
 * same secret (`webhook_secret` in ffl-core's `ffl_core_dropship_pos` option).
 * Without ffl-core, or with no secret set, the route refuses everything.
 *
 * Per row (max 500 rows per batch):
 *   - existing contact (by email): ONLY the `in-store` tag is attached. Status
 *     (unsubscribed/bounced stay so), lists, names and type are never touched.
 *   - new contact: created `subscribed` / type customer / source `pos-sync`
 *     with its names, list `customers`, tags `in-store` + `new-arrivals`.
 *   Sends NO email: createOrUpdate with status `subscribed` skips double
 *     opt-in, and the welcome email + signup coupon (capture.php /
 *     signupcoupon.php) are triggered only by capture.php's own AJAX handler,
 *     never by a FluentCRM hook. (A FluentCRM automation keyed on a tag we
 *     attach would still run — that is the tag doing it, not this module.)
 *
 * Tags and the list are looked up by slug and never created here (they exist
 * on prod); if one is missing the whole batch answers 503 so the POS keeps it
 * and resends once the tag/list is back (a 200 would move its watermark on).
 *
 * Function prefix: osa_poscust_*.
 */

defined( 'ABSPATH' ) || exit;

define( 'OSA_POSCUST_MAX_ROWS', 500 );
define( 'OSA_POSCUST_NAME_MAX', 192 ); // FluentCRM first_name/last_name column width.

function osa_poscust_register_route() {
	register_rest_route( 'opengunstore/v1', '/customers', array(
		'methods'             => 'POST',
		'callback'            => 'osa_poscust_handle',
		'permission_callback' => 'osa_poscust_permit',
	) );
}

/**
 * Pure: batch rows → rows worth sending to FluentCRM.
 *
 * Skips (and counts) anything that is not an array, has no valid email, or
 * repeats an email already seen in this batch (case-insensitive) — a repeat
 * would otherwise be created and then "tagged" in the same request. The POS
 * `customer` id and `modified` are not used (see the lazy note in the handler).
 *
 * @param mixed $customers Decoded `customers` value from the body.
 * @return array{rows: array<int,array{email:string,first_name:string,last_name:string}>, skipped:int}
 */
function osa_poscust_normalize( $customers ) {
	$rows    = array();
	$skipped = 0;
	$seen    = array();
	foreach ( (array) $customers as $c ) {
		$email = is_array( $c ) && isset( $c['email'] ) && is_string( $c['email'] ) ? sanitize_email( $c['email'] ) : '';
		if ( '' === $email || ! is_email( $email ) || isset( $seen[ strtolower( $email ) ] ) ) {
			++$skipped;
			continue;
		}
		$seen[ strtolower( $email ) ] = true;
		$rows[]                       = array(
			'email'      => $email,
			'first_name' => osa_poscust_name( isset( $c['first_name'] ) ? $c['first_name'] : '' ),
			'last_name'  => osa_poscust_name( isset( $c['last_name'] ) ? $c['last_name'] : '' ),
		);
	}
	return array( 'rows' => $rows, 'skipped' => $skipped );
}

/** Pure: a name field → trimmed plain text capped at the column width. */
function osa_poscust_name( $v ) {
	$v = is_string( $v ) ? sanitize_text_field( $v ) : '';
	return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, OSA_POSCUST_NAME_MAX ) : substr( $v, 0, OSA_POSCUST_NAME_MAX );
}

/**
 * Signature check over the raw body. 503 when ffl-core / FluentCRM are not
 * there to do the job, 401 for anything the verifier rejects.
 *
 * @param \WP_REST_Request $request
 * @return true|\WP_Error
 */
function osa_poscust_permit( $request ) {
	if (
		! class_exists( '\FflCore\Dropship\StatusWebhook' ) || ! class_exists( '\FflCore\Dropship\ConsoleProxy' )
		|| ! function_exists( 'FluentCrmApi' ) || ! function_exists( 'osa_capture_find_tag' ) || ! class_exists( '\FluentCrm\App\Models\Tag' ) || ! class_exists( '\FluentCrm\App\Models\Lists' )
	) {
		return new \WP_Error( 'osa_poscust_unavailable', 'Dependencies unavailable.', array( 'status' => 503 ) );
	}
	$settings = (array) get_option( \FflCore\Dropship\ConsoleProxy::OPTION_SETTINGS, array() );
	$secret   = (string) ( $settings['webhook_secret'] ?? '' );
	$ok       = \FflCore\Dropship\StatusWebhook::verify(
		$secret,
		(string) $request->get_header( \FflCore\Dropship\StatusWebhook::HEADER_TS ),
		(string) $request->get_header( \FflCore\Dropship\StatusWebhook::HEADER_SIG ),
		(string) $request->get_body(),
		time()
	);
	if ( ! $ok ) {
		return new \WP_Error( 'osa_poscust_bad_signature', 'Signature rejected.', array( 'status' => 401 ) );
	}
	return true;
}

/**
 * @param \WP_REST_Request $request
 * @return array|\WP_Error
 */
function osa_poscust_handle( $request ) {
	$body = json_decode( (string) $request->get_body(), true );
	if ( ! is_array( $body ) || ! isset( $body['customers'] ) || ! is_array( $body['customers'] ) ) {
		return new \WP_Error( 'osa_poscust_bad_body', 'Body needs a customers array.', array( 'status' => 400 ) );
	}
	if ( count( $body['customers'] ) > OSA_POSCUST_MAX_ROWS ) {
		return new \WP_Error( 'osa_poscust_too_many', 'At most ' . OSA_POSCUST_MAX_ROWS . ' customers per batch.', array( 'status' => 400 ) );
	}

	$norm    = osa_poscust_normalize( $body['customers'] );
	$skipped = $norm['skipped'];
	$created = 0;
	$tagged  = 0;
	$failed  = 0;
	$missing = array();

	// Lookups by slug, once per batch; never created here.
	$in_store = osa_capture_find_tag( 'in-store' );
	$new_arr  = osa_capture_find_tag( 'new-arrivals' );
	$list     = \FluentCrm\App\Models\Lists::where( 'slug', 'customers' )->first();
	if ( ! $in_store ) { $missing[] = 'tag:in-store'; }
	if ( ! $new_arr ) { $missing[] = 'tag:new-arrivals'; }
	if ( ! $list ) { $missing[] = 'list:customers'; }
	if ( $missing ) {
		return new \WP_Error( 'osa_poscust_missing_segment', 'Missing in FluentCRM: ' . implode( ', ', $missing ), array( 'status' => 503 ) );
	}

	foreach ( $norm['rows'] as $row ) {
		try {
			$existing = FluentCrmApi( 'contacts' )->getContact( $row['email'] );
			if ( $existing ) {
				// Existing contact: the tag and nothing else (status/lists/names/type stay).
				$existing->attachTags( array( $in_store->id ) );
				++$tagged;
				continue;
			}

			// lazy: a POS email change arrives as a brand-new email, so it becomes a new
			// contact and the old one is left as is; fix = store the POS `customer` id on the
			// contact (custom field) and look up by it first, then update the email.
			$payload = array(
				'email'        => $row['email'],
				'status'       => 'subscribed',
				'contact_type' => 'customer',
				'source'       => 'pos-sync',
			);
			if ( '' !== $row['first_name'] ) { $payload['first_name'] = $row['first_name']; }
			if ( '' !== $row['last_name'] ) { $payload['last_name'] = $row['last_name']; }
			$contact = FluentCrmApi( 'contacts' )->createOrUpdate( $payload );
			if ( ! $contact ) {
				++$failed;
				continue;
			}
			$contact->attachTags( array( $in_store->id, $new_arr->id ) );
			$contact->attachLists( array( $list->id ) );
			++$created;
		} catch ( \Throwable $e ) {
			++$failed;
			error_log( 'osa-growth pos-customers: ' . $e->getMessage() );
		}
	}

	// A failed row means the POS should resend the batch (re-sending is harmless:
	// created contacts just become "tagged" the second time).
	if ( $failed ) {
		return new \WP_Error( 'osa_poscust_partial', sprintf( '%d row(s) failed; created %d, tagged %d.', $failed, $created, $tagged ), array( 'status' => 500 ) );
	}
	return array( 'created' => $created, 'tagged' => $tagged, 'skipped' => $skipped );
}

/** The hooks. Plugin::boot() calls this while the module runs. */
function osa_poscust_register() {
	add_action( 'rest_api_init', 'osa_poscust_register_route' );
}
