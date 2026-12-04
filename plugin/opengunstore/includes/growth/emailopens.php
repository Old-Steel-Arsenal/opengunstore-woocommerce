<?php
/**
 * Growth — Email open tracking
 *
 * A signed 1×1 pixel in outgoing marketing email. Loading it tags the contact
 * `opened-<campaign>`; the send loop tags `sent-<campaign>` for every contact it
 * actually mailed. "Who did not open this send" is then the difference between
 * those two tags — which is the query a follow-up send needs, and it is only
 * correct because BOTH sides are recorded. An earlier version compared the
 * interest tag against openers, which silently included people who never
 * received the email at all (skipped invalid addresses, wp_mail failures, and
 * anyone past the recipient cap).
 *
 * HOW MUCH TO TRUST THIS. Open tracking is a soft signal:
 *
 *  - Apple Mail Privacy Protection (iOS 15+) fetches images at DELIVERY time,
 *    before anyone reads anything, so those opens are machines. This is a
 *    property of the Apple Mail client, not of iOS — an iPhone running the Gmail
 *    app is unaffected. Gmail is different again: its proxy fetches when the
 *    message is rendered (a real open) and then caches, which is why repeat
 *    opens by the same person are invisible to us.
 *  - Outlook desktop blocks external images by default, so someone can read the
 *    whole email and never trip the pixel.
 *
 * So the opened-tag is over-inclusive (machine prefetches) and the did-not-open
 * list is over-inclusive too (image blockers), in opposite directions. For scale:
 * 46% of the clicks on the 2026-07-29 blast came from iOS devices — that is
 * self-selected clickers, not the list's device mix, so treat it as an order of
 * magnitude, not a bound. CLICKS (the UTM data already in GA4) remain the
 * reliable interest signal.
 *
 * WHY NOT FLUENTCRM'S BUILT-IN OPEN TRACKING. FluentCRM has one
 * (`ExternalPages::trackEmailOpen()`, routed via `?fluentcrm=1&route=open`), and
 * it is better instrumented than this — it even has an anonymous-open variant
 * aimed at MPP prefetching. It cannot be used here: it flips `is_open` on a
 * `fc_campaign_emails` row, and those rows only exist for FluentCRM campaigns.
 * The digest sends through `wp_mail()` because broadcast campaigns need
 * FluentCampaign (Pro, not installed) — the same constraint documented in
 * reviews.php and newarrivals.php. Migrating the digest onto FluentCRM
 * campaigns would let us delete this module and inherit per-send records for
 * free; that is a real option, not a rejected one, and it is parked as a
 * follow-up decision rather than settled here.
 *
 * DELIBERATELY NOT INCLUDED
 *  - Per-recipient click attribution: needs an identifier on product links, and
 *    LiteSpeed would either fragment the cache per contact or (with the param
 *    dropped from the cache key) serve a cached page without running the PHP
 *    that records the click, losing every click after the first.
 *  - A GA4 `email_open` event: an earlier version sent one and it was a bad
 *    trade. There is no browser client_id for an email open, so it invented one
 *    with no session_id and no page_view — GA4 would mint a new user and a new
 *    zero-engagement session per opener, inflating Users/Sessions and diluting
 *    engagement and conversion rates in the same property whose click data is
 *    the reliable signal here. Sending email events to a separate property is
 *    the clean version of that idea; parked as a follow-up.
 *
 * Function prefix: osa_open_*
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'OSA_OPEN_NS' ) ) {
	define( 'OSA_OPEN_NS', 'osa-growth/v1' );
}
if ( ! defined( 'OSA_OPEN_CAMPAIGN_MAX' ) ) {
	// MySQL silently truncates the tag slug at 192 chars while a longer campaign
	// key would live on elsewhere, so two campaigns sharing a prefix would
	// collapse into one tag. Cap it well short of that.
	define( 'OSA_OPEN_CAMPAIGN_MAX', 60 );
}

/* -------------------------------------------------------------------------
 * 1) Campaign names: normalised in exactly ONE place.
 *
 * The first version normalised on the receiving side only, so a campaign with a
 * capital letter, a dot or a space produced a pixel whose token its own handler
 * rejected — no tag, no log, indistinguishable from "nobody opened".
 * ---------------------------------------------------------------------- */
function osa_open_campaign( $campaign ) {
	return substr( sanitize_key( (string) $campaign ), 0, OSA_OPEN_CAMPAIGN_MAX );
}

/**
 * Signed so a third party can't mark arbitrary contacts as having opened. Not a
 * secret — a recipient can replay their own pixel.
 *
 * Keyed on a dedicated option rather than wp_hash()'s auth salt: rotating auth
 * salts is the standard "log everyone out" incident response, and it would
 * otherwise invalidate every pixel already sitting in inboxes, silently.
 */
function osa_open_secret( $create = false ) {
	$secret = get_option( 'osa_open_secret', '' );
	if ( is_string( $secret ) && strlen( $secret ) >= 32 ) {
		return $secret;
	}
	// Only the sending side may mint it. If an unauthenticated GET could, then
	// deleting the option and firing one junk request would forge a new key and
	// silently invalidate every pixel already sitting in inboxes.
	if ( ! $create ) {
		return '';
	}
	$secret = wp_generate_password( 64, false, false );
	update_option( 'osa_open_secret', $secret, false );
	return $secret;
}

function osa_open_token( $contact_id, $campaign, $create_secret = false ) {
	$campaign = osa_open_campaign( $campaign );
	$secret   = osa_open_secret( $create_secret );
	if ( '' === $secret ) {
		return ''; // no key yet: verification must fail closed, not match ''.
	}
	return substr( hash_hmac( 'sha256', (int) $contact_id . '|' . $campaign, $secret ), 0, 24 );
}

function osa_open_pixel_url( $contact_id, $campaign ) {
	$campaign = osa_open_campaign( $campaign );
	return add_query_arg(
		array(
			'c' => (int) $contact_id,
			'e' => $campaign,
			't' => osa_open_token( $contact_id, $campaign, true ), // sender mints the key
		),
		rest_url( OSA_OPEN_NS . '/o' )
	);
}

/**
 * The <img> tag for a sender to drop into an email body. Returns '' without a
 * contact id — no pixel beats an unattributable one.
 */
function osa_open_pixel_tag( $contact, $campaign ) {
	$cid = ( is_object( $contact ) && ! empty( $contact->id ) ) ? (int) $contact->id : 0;
	if ( ! $cid || '' === osa_open_campaign( $campaign ) ) {
		return '';
	}
	return sprintf(
		'<img src="%s" width="1" height="1" alt="" style="display:block; width:1px; height:1px; border:0; max-height:1px;">',
		esc_url( osa_open_pixel_url( $cid, $campaign ) )
	);
}

/* -------------------------------------------------------------------------
 * 2) The endpoint. REST rather than admin-ajax (capture.php's choice for its
 *    form POST): this is a public GET of an image, REST paths are not
 *    page-cached, and a /wp-admin/ URL inside marketing email invites both
 *    client-side blocking and security-gateway suspicion.
 *
 *    Note for anyone adding response middleware later: this handler exits, so
 *    `rest_post_dispatch` never fires for it. WP's `shutdown` action still does.
 * ---------------------------------------------------------------------- */
function osa_open_register_route() {
	register_rest_route(
		OSA_OPEN_NS,
		'/o',
		array(
			'methods'             => 'GET',
			'callback'            => 'osa_open_handle',
			'permission_callback' => '__return_true', // a tracking pixel is public by nature.
		)
	);
}

function osa_open_handle( $request ) {
	$raw_c = $request->get_param( 'c' );
	$raw_e = $request->get_param( 'e' );
	$raw_t = $request->get_param( 't' );

	// Array-shaped params ( ?t[]=x ) would raise "Array to string conversion",
	// and on a host with display_errors that warning text lands in front of the
	// image bytes.
	$valid = is_scalar( $raw_c ) && is_scalar( $raw_e ) && is_scalar( $raw_t );

	$cid      = $valid ? (int) $raw_c : 0;
	$campaign = $valid ? osa_open_campaign( $raw_e ) : '';
	$token    = $valid ? (string) $raw_t : '';
	$expected = ( $cid && '' !== $campaign ) ? osa_open_token( $cid, $campaign ) : '';
	$ok       = ( '' !== $expected && '' !== $token && hash_equals( $expected, $token ) );

	// Serve the image FIRST and close the connection. The normal load here is a
	// prefetch storm — Apple Mail fetches at delivery, so a 300-recipient send
	// produces hundreds of near-simultaneous hits — and anything slow happening
	// before the bytes go out holds a PHP worker per open.
	osa_open_serve_gif();

	if ( $ok ) {
		osa_open_record( $cid, $campaign );
	} else {
		// This path used to be entirely silent, which made a large-scale token
		// mismatch look exactly like "nobody opened". Sampled so a hostile or
		// crawling client can't fill the log.
		if ( 0 === wp_rand( 0, 49 ) ) {
			osa_open_log( sprintf( 'rejected pixel (sampled 1/50): c=%d e=%s', $cid, $campaign ) );
		}
	}
	exit;
}

/**
 * 1×1 transparent GIF, then flush and let PHP get on with recording.
 *
 * No Content-Length: declaring it bought one bug already (43 declared vs 42
 * actual) and it fights with any front-end compression that touches the body.
 */
function osa_open_serve_gif() {
	$gif = base64_decode( 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' );

	// Drop whatever REST buffered so the binary isn't appended to JSON. Bounded:
	// a non-removable buffer (zlib.output_compression, some profilers) makes
	// ob_end_clean() return false forever, and an unbounded loop would spin.
	$guard = 0;
	while ( ob_get_level() > 0 && $guard++ < 10 ) {
		if ( ! @ob_end_clean() ) {
			break;
		}
	}

	if ( headers_sent( $file, $line ) ) {
		// Output already started: the image will be corrupt and the reader will
		// see a broken image, so say so instead of failing mutely.
		osa_open_log( sprintf( 'headers already sent by %s:%d — pixel will be malformed', $file, (int) $line ) );
	} else {
		header( 'Content-Type: image/gif' );
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
		header( 'Pragma: no-cache' );
		header( 'X-Robots-Tag: noindex, nofollow' );
	}

	echo $gif; // phpcs:ignore

	// Release the client before doing DB work.
	ignore_user_abort( true );
	if ( function_exists( 'fastcgi_finish_request' ) ) {
		fastcgi_finish_request();          // php-fpm
	} elseif ( function_exists( 'litespeed_finish_request' ) ) {
		litespeed_finish_request();        // prod runs LiteSpeed/lsapi
	} else {
		flush();                           // mod_php: client waits, work still runs
	}
}

/* -------------------------------------------------------------------------
 * 3) Recording. The tag IS the record — there is no second counter to keep in
 *    step. An earlier version kept per-campaign counts in an option via
 *    get/+1/update, and a 20-contact concurrent prefetch lost 60% of them.
 *    Counts now come from the pivot table, which is where the truth is.
 * ---------------------------------------------------------------------- */
function osa_open_record( $contact_id, $campaign ) {
	if ( ! function_exists( 'FluentCrmApi' ) || ! function_exists( 'osa_capture_get_tag' ) ) {
		return;
	}
	try {
		$contact = \FluentCrm\App\Models\Subscriber::find( (int) $contact_id );
		if ( ! $contact ) {
			return; // before creating any tag, so a valid token for a dead id leaves no litter.
		}

		// Read-only: never create from the pixel path. Concurrent prefetches
		// would otherwise each insert their own duplicate tag row (no unique key
		// on fc_tags.slug). The sender pre-creates it; a missing tag here means
		// the send didn't prepare, so fail closed and say so.
		$tag = function_exists( 'osa_capture_find_tag' ) ? osa_capture_find_tag( 'opened-' . $campaign ) : null;
		if ( ! $tag ) {
			// Sampled like the rejected-pixel path: deleting an old opened- tag in
			// the FluentCRM UI would otherwise put one line per straggling open in
			// the log, hundreds for a large send.
			if ( 0 === wp_rand( 0, 49 ) ) {
				osa_open_log( sprintf( 'no opened- tag for %s (sampled 1/50) — send did not prepare', $campaign ) );
			}
			return;
		}

		// attachTags() is INSERT IGNORE against a unique key, so this is safe to
		// call twice and concurrent prefetches cannot double-insert. Note the tag
		// records the open regardless of the contact's CURRENT status: someone can
		// open and then unsubscribe. Any segment built from these tags must filter
		// status at query time — see osa_open_non_openers().
		$contact->attachTags( array( $tag->id ) );
	} catch ( \Throwable $e ) {
		// Never silent: a broken recorder looks exactly like "nobody opened".
		osa_open_log( 'record failed for contact #' . (int) $contact_id . ': ' . get_class( $e ) );
	}
}

function osa_open_log( $message ) {
	error_log( '[osa-growth/emailopens] ' . $message );
}

/* -------------------------------------------------------------------------
 * 4) Reading the results. Counts and segments both derive from the tags.
 * ---------------------------------------------------------------------- */

/**
 * Every tag id sharing a slug. Plural on purpose: fc_tags.slug has no unique
 * key, so duplicates can pre-exist (and did, before the pixel path stopped
 * creating tags). Reading only the first row under-counts silently.
 */
function osa_open_tag_ids( $slug ) {
	if ( ! function_exists( 'fluentCrmDb' ) ) {
		return array();
	}
	$ids = fluentCrmDb()->table( 'fc_tags' )->where( 'slug', $slug )->pluck( 'id' );
	if ( is_object( $ids ) && method_exists( $ids, 'all' ) ) {
		$ids = $ids->all();
	}
	return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
}

/** Distinct contacts carrying a tag slug (0 if no such tag). */
function osa_open_tag_count( $slug ) {
	if ( ! function_exists( 'fluentCrmDb' ) ) {
		return 0;
	}
	try {
		$ids = osa_open_tag_ids( $slug );
		if ( ! $ids ) {
			return 0;
		}
		// Single-table pivot count, never $tag->subscribers()->where('status', …):
		// both tables carry a `status` column and that unqualified where is what
		// silently killed the new-arrivals digest for 26 days. DISTINCT because a
		// duplicated tag would otherwise count the same contact twice.
		return (int) fluentCrmDb()->table( 'fc_subscriber_pivot' )
			->where( 'object_type', 'FluentCrm\App\Models\Tag' )
			->whereIn( 'object_id', $ids )
			->distinct()
			->count( 'subscriber_id' );
	} catch ( \Throwable $e ) {
		osa_open_log( 'tag count failed for ' . $slug . ': ' . get_class( $e ) );
		return 0;
	}
}

/**
 * Open rate for one campaign as sent/opened counts.
 * `wp eval 'print_r( osa_open_stats( "new-arrivals-20260730" ) );'`
 */
function osa_open_stats( $campaign ) {
	$campaign = osa_open_campaign( $campaign );
	$sent     = osa_open_tag_count( 'sent-' . $campaign );
	$opened   = osa_open_tag_count( 'opened-' . $campaign );
	// `armed` separates "tracking was never set up for this campaign" from "it was
	// set up and nobody opened" — both read 0 opened, and only one is a problem.
	$armed = function_exists( 'osa_capture_find_tag' ) && (bool) osa_capture_find_tag( 'opened-' . $campaign );
	return array(
		'campaign' => $campaign,
		'sent'     => $sent,
		'opened'   => $opened,
		'rate'     => $sent ? round( $opened / $sent * 100, 1 ) : 0.0,
		'armed'    => $armed,
	);
}

/**
 * Contacts that were mailed this campaign but never tripped the pixel, still
 * subscribed — i.e. the audience a follow-up send would target.
 *
 * @return array<int,object> Subscriber models.
 */
function osa_open_non_openers( $campaign ) {
	if ( ! function_exists( 'fluentCrmDb' ) || ! function_exists( 'osa_capture_find_tag' ) ) {
		return array();
	}
	try {
		$campaign  = osa_open_campaign( $campaign );
		$sent_tags = osa_open_tag_ids( 'sent-' . $campaign );
		if ( ! $sent_tags ) {
			return array(); // nothing recorded as sent — refuse to guess.
		}
		$sent_ids = osa_open_pluck_ids( $sent_tags );
		if ( ! $sent_ids ) {
			return array();
		}

		$opened_ids = osa_open_pluck_ids( osa_open_tag_ids( 'opened-' . $campaign ) );

		$ids = array_values( array_diff( $sent_ids, $opened_ids ) );
		if ( ! $ids ) {
			return array();
		}

		// Status filtered here, not at record time: the tags are history, the
		// segment is a decision. Someone who unsubscribed after the first send
		// must not be in a follow-up.
		$subs = \FluentCrm\App\Models\Subscriber::whereIn( 'id', $ids )
			->where( 'status', 'subscribed' )
			->orderBy( 'id', 'asc' )
			->get();
		return $subs ? $subs->all() : array();
	} catch ( \Throwable $e ) {
		osa_open_log( 'non-opener query failed for ' . $campaign . ': ' . get_class( $e ) );
		return array();
	}
}

/** Subscriber ids carrying any of these tag ids. */
function osa_open_pluck_ids( $tag_ids ) {
	$tag_ids = array_map( 'intval', (array) $tag_ids );
	if ( ! $tag_ids ) {
		return array();
	}
	$ids = fluentCrmDb()->table( 'fc_subscriber_pivot' )
		->where( 'object_type', 'FluentCrm\App\Models\Tag' )
		->whereIn( 'object_id', $tag_ids )
		->pluck( 'subscriber_id' );
	if ( is_object( $ids ) && method_exists( $ids, 'all' ) ) {
		$ids = $ids->all(); // pluck() returns a Framework Collection, not an array.
	}
	return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
}

/** The contacts osa_open_mark_sent() recorded for a campaign. */
function osa_open_sent_ids( $campaign ) {
	return osa_open_pluck_ids( osa_open_tag_ids( 'sent-' . osa_open_campaign( $campaign ) ) );
}

/**
 * Create both campaign tags ONCE, from the serial send path, before any pixel can
 * be fetched.
 *
 * This matters more than it looks: `wp_fc_tags.slug` has no unique key and
 * osa_capture_get_tag() is find-then-create, so concurrent pixel hits on a
 * not-yet-existing tag each create their own row — 16 concurrent prefetches
 * measured 11 duplicate `opened-` rows, which made the open count read 6/16 and
 * put ten people who HAD opened into the follow-up audience. Pre-creating here
 * (where execution is serial) plus a read-only pixel path removes the race
 * rather than mitigating it.
 */
function osa_open_prepare_campaign( $campaign ) {
	if ( ! function_exists( 'osa_capture_get_tag' ) ) {
		return;
	}
	$campaign = osa_open_campaign( $campaign );
	if ( '' === $campaign ) {
		return;
	}
	try {
		// opened- FIRST, because it is the one that cannot heal itself: the pixel
		// path is read-only now, so a missing opened- tag means the whole send
		// reads 0% opened and every recipient lands in the non-opener list.
		// sent- is recreated by osa_open_mark_sent() on the next contact, so
		// losing it to a partial failure is recoverable.
		$opened = osa_capture_get_tag( 'opened-' . $campaign, 'Opened: ' . $campaign );
		if ( ! $opened ) {
			osa_open_log( 'prepare could not create opened- tag for ' . $campaign . ' — opens will not be recorded' );
		}
		osa_capture_get_tag( 'sent-' . $campaign, 'Sent: ' . $campaign );
	} catch ( \Throwable $e ) {
		osa_open_log( 'prepare failed for ' . $campaign . ': ' . get_class( $e ) );
	}
}

/**
 * Called by senders for each contact actually mailed. Without this the
 * "did not open" set would silently include people who never received it.
 */
function osa_open_mark_sent( $contact, $campaign ) {
	if ( ! function_exists( 'osa_capture_get_tag' ) ) {
		return;
	}
	$cid      = ( is_object( $contact ) && ! empty( $contact->id ) ) ? (int) $contact->id : 0;
	$campaign = osa_open_campaign( $campaign );
	if ( ! $cid || '' === $campaign ) {
		return;
	}
	try {
		$tag = osa_capture_get_tag( 'sent-' . $campaign, 'Sent: ' . $campaign );
		if ( $tag ) {
			$contact->attachTags( array( $tag->id ) );
		}
	} catch ( \Throwable $e ) {
		osa_open_log( 'mark-sent failed for contact #' . $cid . ': ' . get_class( $e ) );
	}
}

/** The hooks. Plugin::boot() calls this while the module runs. */
function osa_open_register() {
	add_action( 'rest_api_init', 'osa_open_register_route' );
}
