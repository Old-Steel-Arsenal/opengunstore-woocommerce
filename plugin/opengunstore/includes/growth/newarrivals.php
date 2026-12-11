<?php
/**
 * Growth — New Arrivals module
 *
 * Delivers what the capture module promises ("first look at new arrivals is
 * on its way"): subscribers tagged "New Arrivals Interest" get a digest of
 * recently listed pieces.
 *
 * Flow: transition_post_status (→ publish, post_type=product) queues the
 * product ID; drop-ship listings never ride (osa_na_is_drop_ship). **Sending is manual** — nothing leaves on its own. A human
 * (in practice the firearm-listing-import skill, right after it pushes guns
 * to Woo) runs `wp osa-growth new-arrivals send`, having looked at
 * `preview` or a `test` copy first.
 *
 * Why manual: the queue fills from a listing run whose contents, photos,
 * pricing and titles are all still being corrected minutes later. An hour
 * later a timer would mail 150 people whatever state the shop happened to
 * be in — including half-priced typos and pieces the operator meant to
 * unpublish. The listing operator is the only one who knows a batch is
 * actually finished, so the trigger belongs to them. Queueing stays
 * automatic: it is the record of what is new, and it is cheap and harmless.
 *
 * The automatic path is not deleted, only switched off — flip the
 * `osa_na_auto_send` filter to true to get the old timer back.
 *
 * Why not a FluentCRM campaign? Broadcast campaigns need FluentCampaign
 * (Pro, not installed) — same constraint documented in reviews.php. This is
 * the free, self-contained equivalent (wp_mail via FluentSMTP).
 *
 * MODEL ALERTS. Contacts who asked to hear about a model (modelalerts.php, tag
 * `model-alert-<hub>`) get a variant of the SAME digest with the pieces of that
 * model pinned first and the model named in the subject. Still one email per
 * contact per run: contacts are grouped by the set of hubs that matched, one
 * variant is rendered per group, and a contact in no matched group gets the
 * normal digest (or nothing, if they are on the alert list but not the digest
 * list). Everything else — the 8-piece cap, drop-ship exclusion, queue removal,
 * campaign id, open tracking, unsubscribe — is the one path below.
 *
 * THE POS. Every piece that enters the queue is also reported to the POS
 * (product.listed), which builds its own digest from the cards the
 * ffl-core/v1/digest-cards route returns. A store that switched this email to the
 * POS (osa_pos_site_sends()) keeps queueing and reporting; the site just never
 * sends the digest live or arms its timer. Preview and test copies still work.
 * Nothing drains the queue then, so it keeps the latest OSA_NA_UNSENT_KEEP only.
 *
 * Function prefix: osa_na_* (no collision with the other modules).
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'OSA_NA_DIGEST_DELAY' ) ) {
	define( 'OSA_NA_DIGEST_DELAY', HOUR_IN_SECONDS ); // batching window after the first publish.
}
if ( ! defined( 'OSA_NA_MIN_GAP' ) ) {
	define( 'OSA_NA_MIN_GAP', 20 * HOUR_IN_SECONDS ); // frequency cap between digests.
}
if ( ! defined( 'OSA_NA_MAX_LISTED' ) ) {
	define( 'OSA_NA_MAX_LISTED', 8 ); // products listed per email; the rest roll into "…and N more".
}
if ( ! defined( 'OSA_NA_UNSENT_KEEP' ) ) {
	define( 'OSA_NA_UNSENT_KEEP', 50 ); // queue entries kept while the site does not send the digest (nothing drains it then).
}
if ( ! defined( 'OSA_NA_MAX_RECIPIENTS' ) ) {
	define( 'OSA_NA_MAX_RECIPIENTS', 0 ); // per-run recipient cap; 0 = no cap (owner decision 2026-09-18). Set it in wp-config.php to re-arm one.
}
if ( ! defined( 'OSA_NA_LOCK_TTL' ) ) {
	define( 'OSA_NA_LOCK_TTL', 10 * MINUTE_IN_SECONDS ); // a send that has not mailed anyone for this long is taken for dead.
}
if ( ! defined( 'OSA_NA_MAX_RETRIES' ) ) {
	define( 'OSA_NA_MAX_RETRIES', 3 ); // failed runs before the queue gets parked.
}
if ( ! defined( 'OSA_NA_MAX_PARKED_BATCHES' ) ) {
	define( 'OSA_NA_MAX_PARKED_BATCHES', 10 ); // parked batches kept for manual follow-up.
}
if ( ! defined( 'OSA_NA_EMAIL_WIDTH' ) ) {
	define( 'OSA_NA_EMAIL_WIDTH', 560 ); // outer card width.
}
if ( ! defined( 'OSA_NA_TILE_WIDTH' ) ) {
	// (560 - 26*2 outer padding) / 2 columns - 6*2 cell padding = 242. The
	// earlier 248 subtracted the cell padding on one side only, which made the
	// centred odd-row tile 6px wider than the tiles above it.
	define( 'OSA_NA_TILE_WIDTH', 242 );
}

/**
 * Is the timer allowed to mail on its own?
 *
 * False since 1.10.0 — see the file header. Kept as a switch rather than a
 * deletion so the behaviour is one filter away, and so the cron callback has
 * something to check when a pre-1.10.0 event fires after the upgrade.
 */
function osa_na_auto_send() {
	$auto = defined( 'OSA_NA_AUTO_SEND' ) ? (bool) OSA_NA_AUTO_SEND : false;
	return (bool) apply_filters( 'osa_na_auto_send', $auto );
}

/**
 * The queue as a clean list of ints. Read in five places; one reader.
 */
function osa_na_queue() {
	$queue = get_option( 'osa_na_queue', array() );
	// wp_parse_id_list also drops non-scalars, which a corrupted option can hold.
	return is_array( $queue ) ? array_values( wp_parse_id_list( $queue ) ) : array();
}

/**
 * Appends one product id. Kept next to the readers so `osa_na_queue` the
 * option name lives in this section and nowhere else — the point of having
 * accessors at all, which the publish hook was quietly bypassing.
 */
function osa_na_queue_add( $id ) {
	$queue = osa_na_queue();
	if ( in_array( (int) $id, $queue, true ) ) {
		return $queue;
	}
	$queue[] = (int) $id;
	update_option( 'osa_na_queue', $queue, false );
	return $queue;
}

/**
 * Drops the queue whole, plus the retry budget that belongs to it (a fresh
 * batch must never inherit the previous payload's). Four hand-written copies
 * of this pair had accumulated; one of them was reached by re-entering the
 * whole send path just to trigger it.
 */
function osa_na_queue_drop() {
	delete_option( 'osa_na_queue' );
	delete_option( 'osa_na_retry_count' );
}

/**
 * Removes ids from the queue, keeping the rest.
 *
 * Replaces the old delete-the-whole-thing: a send announces at most
 * OSA_NA_MAX_LISTED pieces, so wiping the queue destroyed everything past the
 * eighth — a 27-piece import announced 8 and silently lost 19. Now only what
 * was actually announced (plus ids that resolved to nothing) is consumed, and
 * the remainder rides the operator's next send.
 */
function osa_na_queue_remove( $ids ) {
	$ids  = array_map( 'intval', (array) $ids );
	$rest = array_values( array_diff( osa_na_queue(), $ids ) );
	if ( $rest ) {
		update_option( 'osa_na_queue', $rest, false );
	} else {
		delete_option( 'osa_na_queue' );
	}
	return $rest;
}

/* -------------------------------------------------------------------------
 * 1) Queue newly published products. Sending is a separate, human decision.
 * ---------------------------------------------------------------------- */
function osa_na_on_publish( $new_status, $old_status, $post ) {
	if ( 'publish' !== $new_status || 'publish' === $old_status ) {
		return;
	}
	if ( ! $post instanceof \WP_Post || 'product' !== $post->post_type ) {
		return;
	}
	if ( osa_na_is_drop_ship( $post->ID ) ) {
		return;
	}
	$queue = osa_na_queue_add( $post->ID );
	if ( ! osa_pos_site_sends( 'new_arrivals' ) && count( $queue ) > OSA_NA_UNSENT_KEEP ) {
		update_option( 'osa_na_queue', array_slice( $queue, -OSA_NA_UNSENT_KEEP ), false );
	}
	// Id and SKU only: the rest of the product is written after this hook, and a
	// piece that turns out to be drop-ship is filtered out when its card is read.
	osa_pos_emit( 'product.listed', osa_pos_listed_payload( $post->ID, get_post_meta( $post->ID, '_sku', true ) ) );
	// With auto-send off this only ever tidies up; the queue just grows until
	// someone sends it, which is the point.
	osa_na_sync_schedule();
}

/**
 * Drop-ship listings are the distributor's catalog, not arrivals: the digest
 * announces what came into the shop. The POS stamps `_osa_fulfillment_mode`
 * "Direct" / "To Store" on them (ffl-core FulfillmentProfile); no key, or ""
 * (automatic sourcing selling our own unit), is store stock.
 */
function osa_na_is_drop_ship( $pid ) {
	return in_array( trim( (string) get_post_meta( (int) $pid, '_osa_fulfillment_mode', true ) ), array( 'Direct', 'To Store' ), true );
}

// WooCommerce writes a new product's meta after wp_insert_post, so a listing
// pushed straight to publish is queued before its mode lands; the mode arriving
// takes it back off.
function osa_na_on_mode_meta( $meta_id, $pid, $key ) {
	if ( '_osa_fulfillment_mode' === $key && in_array( (int) $pid, osa_na_queue(), true ) && osa_na_is_drop_ship( $pid ) ) {
		osa_na_queue_remove( array( $pid ) );
	}
}

/* -------------------------------------------------------------------------
 * 2) Cron callback — only ever fires in auto mode (or as a leftover event
 *    scheduled before the upgrade, which is exactly what the gate is for).
 * ---------------------------------------------------------------------- */
function osa_na_run_digest() {
	if ( ! osa_na_auto_send() ) {
		// A pre-1.10.0 event that survived the upgrade. Sending here would be
		// precisely the unattended send that was switched off, so don't — and
		// don't touch the queue either; it is the operator's to send.
		osa_na_log( sprintf(
			'automatic sending is off — ignoring a scheduled digest and leaving %d queued product(s) for a manual send.',
			count( osa_na_queue() )
		) );
		return;
	}
	osa_na_dispatch( array( 'auto' => true ) );
}

/**
 * Makes the scheduled event agree with the mode, in both directions:
 * auto and unarmed -> arm; manual and armed -> clear. Idempotent, and
 * deliberately does NOT touch the queue — those products are still
 * unannounced, only the timer changes.
 *
 * One reconciler rather than an arm-half in the publish hook and a clear-half
 * on admin_init. The clear-half was hooked to a request type the SSH-only
 * operator this feature was built for never makes, so it also ran on every
 * single wp-admin request forever to undo a one-time upgrade artefact.
 */
function osa_na_sync_schedule() {
	$armed = (bool) wp_next_scheduled( 'osa_na_digest' );
	if ( osa_na_auto_send() && osa_pos_site_sends( 'new_arrivals' ) ) {
		if ( ! $armed ) {
			wp_schedule_single_event( time() + OSA_NA_DIGEST_DELAY, 'osa_na_digest' );
		}
		return;
	}
	if ( $armed ) {
		wp_clear_scheduled_hook( 'osa_na_digest' );
		osa_na_log( 'automatic sending is off — cleared the leftover osa_na_digest event (queue untouched).' );
	}
}

/* -------------------------------------------------------------------------
 * 2b) The one place a digest is actually assembled and sent. Reached from the
 *     cron callback (auto mode) and from WP-CLI (manual mode) so the mail a
 *     `preview`/`test` shows is byte-for-byte the mail `send` delivers.
 * ---------------------------------------------------------------------- */
/**
 * @param array $opts
 *     only    array|null Announce these product IDs instead of the queue.
 *     auto    bool       This is the timer, not a person. Enforces the frequency
 *                        cap, and lets failures re-arm/park. A human typing
 *                        `send` has already made that judgement, so the CLI
 *                        leaves it false. (Previously two flags, `force` and
 *                        `reschedule`, which were always exact opposites.)
 *     dry_run bool       Resolve everything, send nothing, change nothing.
 *     test_to string     Mail exactly one copy here; queue and stats untouched.
 *     subject string     Override the generated subject line.
 *     coupon  string     A WooCommerce coupon code to feature. Resolved against
 *                        the live coupon; a code that does not exist or has
 *                        already expired aborts the run rather than mailing a
 *                        dead code to the whole list.
 *     alert_hubs array   (test only) Render the variant a contact with these
 *                        hub alerts would get, instead of the plain digest.
 *     confirm callable   Called once with the resolved plan after the audience
 *                        is known and before anything is written or sent;
 *                        returning false aborts. This is how the CLI asks "mail
 *                        151 people?" without resolving the whole digest twice —
 *                        the numbers it quotes are the ones about to be used,
 *                        not a second resolution that can have drifted.
 * @return array Always an array; `status` says what happened.
 */
function osa_na_dispatch( $opts = array() ) {
	try {
		return osa_na_dispatch_run( $opts );
	} finally {
		osa_na_lock( false );
	}
}

/**
 * One live send at a time. true takes the lock (false when another run holds
 * it), false gives back a lock this process took, null keeps it alive.
 *
 * A run that died never gives its lock back, so one not kept alive for
 * OSA_NA_LOCK_TTL is taken over; the send loop keeps it alive.
 */
function osa_na_lock( $take ) {
	static $mine = false;
	if ( true !== $take ) {
		if ( $mine && false === $take ) {
			delete_option( 'osa_na_lock' );
			$mine = false;
		} elseif ( $mine ) {
			update_option( 'osa_na_lock', time(), false );
		}
		return $mine;
	}
	if ( ! add_option( 'osa_na_lock', time(), '', false ) ) {
		$held = get_option( 'osa_na_lock' );
		if ( time() - (int) $held < OSA_NA_LOCK_TTL ) {
			return false;
		}
		// Take over only if it is still the stale lock that was just read: of two
		// runs that both found it stale, one changes the row and the other does not.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- compare-and-swap; update_option() cannot say whether the value was still the old one.
		$swapped = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'osa_na_lock' AND option_value = %s", (string) time(), (string) $held ) );
		wp_cache_delete( 'osa_na_lock', 'options' );
		if ( 1 !== $swapped ) {
			return false;
		}
	}
	$mine = true;
	return true;
}

function osa_na_dispatch_run( $opts ) {
	$opts = array_merge(
		array(
			'only'    => null,
			'auto'    => false,
			'dry_run' => false,
			'test_to' => '',
			'subject' => '',
			'coupon'  => '',
			'confirm' => null,
			'alert_hubs' => null,
		),
		$opts
	);

	if ( ! function_exists( 'wc_get_product' ) || ! function_exists( 'FluentCrmApi' ) || ! function_exists( 'fluentCrmDb' ) ) {
		return array( 'status' => 'dependencies_missing' );
	}

	$is_live = ! $opts['dry_run'] && '' === $opts['test_to'];

	// Switched to the POS: nothing goes to the list from here (the queue is kept).
	if ( $is_live && ! osa_pos_site_sends( 'new_arrivals' ) ) {
		return array( 'status' => 'sent_by_pos' );
	}

	// Frequency cap. It exists to stop a timer from mailing twice in a day, so
	// it applies to the timer; a human who typed `send` has already made that
	// judgement and gets the gap as a warning on the confirmation instead.
	$last = (int) get_option( 'osa_na_last_sent', 0 );
	if ( $is_live && $opts['auto'] && $last && ( time() - $last ) < OSA_NA_MIN_GAP ) {
		if ( ! wp_next_scheduled( 'osa_na_digest' ) ) {
			wp_schedule_single_event( $last + OSA_NA_MIN_GAP + 300, 'osa_na_digest' );
		}
		return array( 'status' => 'frequency_capped', 'next_allowed' => $last + OSA_NA_MIN_GAP );
	}

	// `only` names pieces directly and is NOT intersected with the queue: the
	// operator may well want to re-announce something listed last week.
	$scope = ( null === $opts['only'] )
		? osa_na_queue()
		: array_values( wp_parse_id_list( (array) $opts['only'] ) );

	$products = osa_na_collect_products( $scope );

	if ( ! $products ) {
		// Nothing announceable — the IDs are genuinely stale. Drop them, but only
		// when they came from the queue: wiping the queue because a hand-picked
		// `--only` list turned out to be sold would destroy unrelated arrivals.
		// `queued` keeps "the queue was empty" distinguishable from "all 27 sold".
		// Retry budget is per-payload, so a fresh batch must not inherit it.
		if ( $is_live && null === $opts['only'] ) {
			osa_na_queue_drop();
			osa_na_record_result( array( 'queued' => count( $scope ), 'products' => 0 ) );
		}
		return array( 'status' => 'nothing_to_announce', 'queued' => count( $scope ), 'products' => 0 );
	}

	// Resolve the coupon before anything else commits: an unusable code has to
	// stop the run, not surface as a dead code in 154 inboxes.
	$coupon = null;
	if ( '' !== $opts['coupon'] ) {
		$coupon = osa_na_coupon_info( $opts['coupon'] );
		if ( null === $coupon ) {
			return array( 'status' => 'coupon_not_found', 'coupon_code' => $opts['coupon'] );
		}
		if ( $coupon['expired'] ) {
			return array( 'status' => 'coupon_expired', 'coupon_code' => $coupon['code'], 'expires' => $coupon['expires'] );
		}
	}

	$count   = count( $products );
	$listed  = osa_na_listed_slice( $products );
	$subject = ( '' !== $opts['subject'] ) ? $opts['subject'] : osa_na_subject( $products );
	$headers = osa_na_headers();

	// One campaign date for the whole run: computing it per tile would split a
	// send that straddles midnight across two GA4 campaigns.
	$campaign_date = osa_na_campaign_date();
	$campaign      = osa_na_campaign( $campaign_date );

	// A test copy renders the real email — same subject, same UTM links, same
	// tiles — but goes nowhere near the queue, the send tags or last_sent. The
	// open pixel and the unsubscribe hash are the two things it can't carry
	// (both need a real contact id), so it deliberately has neither.
	if ( '' !== $opts['test_to'] ) {
		// The send loop catches per contact and carries on; these one-shot paths
		// have no loop to carry on into, so an uncaught throw here would surface
		// as a bare WP-CLI stack trace with no diagnosis — from the very command
		// whose job is to de-risk the blast.
		$t_listed   = $listed;
		$t_subject  = $subject;
		$t_pin      = null;
		if ( $opts['alert_hubs'] ) {
			// Review the model-alert variant before the blast: render what a contact
			// holding exactly these alerts would receive.
			$variant = osa_na_variant_for_hubs( $products, (array) $opts['alert_hubs'], '' !== $opts['subject'] ? $opts['subject'] : '' );
			if ( ! $variant['pinned'] ) {
				return array( 'status' => 'alert_no_match', 'hubs' => (array) $opts['alert_hubs'] );
			}
			$t_listed  = $variant['listed'];
			$t_subject = $variant['subject'];
			$t_pin     = $variant['pin'];
		}
		try {
			$body = osa_na_email_html( null, $t_listed, $count - count( $t_listed ), $campaign_date, osa_na_greeting_for( $opts['test_to'] ), $coupon, $t_pin );
		} catch ( \Throwable $e ) {
			osa_na_log( 'test copy failed to render: ' . get_class( $e ) );
			return array( 'status' => 'render_failed', 'error_class' => get_class( $e ) );
		}
		$sent = wp_mail( $opts['test_to'], $t_subject, $body, $headers );
		return array(
			'status'   => $sent ? 'test_sent' : 'test_failed',
			'to'       => $opts['test_to'],
			'products' => $count,
			'listed'   => count( $t_listed ),
			'subject'  => $t_subject,
		);
	}

	$audience = osa_na_recipients();

	// Who gets which version. null = the model-alert lookup failed (as opposed to
	// "nobody asked", which is a plain base-only plan), handled like a failed
	// recipient lookup below: the queue survives.
	$variants     = null;
	$alerts_error = false;
	if ( null !== $audience ) {
		$variants = osa_na_build_variants( $products, $listed, $subject, '' !== $opts['subject'], $audience['contacts'] );
		if ( null === $variants ) {
			$alerts_error = true;
			$variants     = osa_na_build_variants( $products, $listed, $subject, '' !== $opts['subject'], $audience['contacts'], false );
		}
	}
	$total_recipients = $variants ? osa_na_variants_recipients( $variants ) : 0;

	// A dry run reports BEFORE the audience exits below, not after. Ordering it
	// last meant an empty or broken recipient list aborted `preview` with no
	// product table at all — leaving the operator no way to see what the email
	// would contain, which is the one thing preview exists for (and the first
	// step the listing runbook mandates). The audience trouble is reported as a
	// field so the caller can still refuse to send on it.
	if ( $opts['dry_run'] ) {
		$contacts = ( null === $audience ) ? array() : $audience['contacts'];
		return array(
			'status'         => 'dry_run',
			'queued'         => count( $scope ),
			'products'       => $count,
			'listed'         => $listed, // the pieces that get a tile, in email order.
			'pieces'         => $products, // every announceable piece (model-alert variants draw on these).
			'overflow'       => $count - count( $listed ),
			'recipients'     => $total_recipients,
			'variants'       => $variants ? osa_na_variant_summary( $variants ) : array(),
			'audience'       => ( null === $audience ) ? 0 : $audience['total'],
			'audience_error' => ( null === $audience ) ? 'recipient_lookup_failed' : ( $alerts_error ? 'alert_lookup_failed' : ( $total_recipients ? '' : 'no_recipients' ) ),
			'truncated'      => ( null !== $audience ) && $audience['total'] > count( $contacts ),
			'subject'        => $subject,
			'campaign'       => $campaign,
			'campaign_date'  => $campaign_date,
			'coupon'         => $coupon,
			// The pieces this email announces that the coupon would refuse at
			// checkout (or discount below MAP). The last promo shipped this
			// mismatch silently.
			'coupon_skips'   => osa_na_coupon_exclusions( $coupon, osa_na_variants_all_listed( $variants, $listed ) ),
		);
	}

	// The queue is the payload, and nothing but a delivered digest earns its
	// destruction. Consuming it before knowing there is an audience — let alone
	// before the mail goes out — is exactly how 26 days of new arrivals went
	// unannounced: the ambiguous-column bug was only the trigger, this ordering
	// was the shredder. Every failure exit below therefore keeps the queue.
	if ( null === $audience ) {
		if ( $is_live ) {
			osa_na_record_result(
				array(
					'queued'     => count( $scope ),
					'products'   => $count,
					'error'      => 'recipient_lookup_failed',
					'queued_ids' => $scope,
				)
			);
			// Manual mode has a human watching the exit code; an auto retry loop
			// (and the parking that bounds it) is only needed for the timer.
			if ( $opts['auto'] ) {
				osa_na_retry_later( $scope, 'recipient_lookup_failed' );
			}
		}
		return array( 'status' => 'recipient_lookup_failed', 'products' => $count );
	}

	if ( $alerts_error ) {
		// Same rule as a failed recipient lookup: people who asked about a model
		// would silently get the plain digest (or nothing), and the pieces they
		// wanted would leave the queue. Fail and keep it.
		if ( $is_live ) {
			osa_na_record_result(
				array(
					'queued'     => count( $scope ),
					'products'   => $count,
					'error'      => 'alert_lookup_failed',
					'queued_ids' => $scope,
				)
			);
			if ( $opts['auto'] ) {
				osa_na_retry_later( $scope, 'alert_lookup_failed' );
			}
		}
		return array( 'status' => 'alert_lookup_failed', 'products' => $count );
	}

	$contacts = $audience['contacts'];
	if ( ! $total_recipients ) {
		// The tag exists and the lookup worked — genuinely nobody to mail. The
		// payload has nowhere to go, so retrying it would never help; drop it.
		if ( $is_live && null === $opts['only'] ) {
			osa_na_queue_drop();
		}
		if ( $is_live ) {
			osa_na_record_result( array( 'queued' => count( $scope ), 'products' => $count ) );
		}
		return array( 'status' => 'no_recipients', 'products' => $count, 'audience' => 0 );
	}

	// Last gate before a few hundred mailboxes. It sits here, after the audience
	// is known and before the first write, so whatever the caller shows a human
	// describes exactly this run — the alternative (resolve once to ask, resolve
	// again to send) leaves a window where a piece sells between the two and the
	// operator approved a digest that never existed.
	if ( is_callable( $opts['confirm'] ) ) {
		$proceed = call_user_func(
			$opts['confirm'],
			array(
				'products'   => $count,
				'listed'     => $listed,
				'overflow'   => $count - count( $listed ),
				'recipients' => $total_recipients,
				'variants'   => osa_na_variant_summary( $variants ),
				'audience'   => $audience['total'],
				'truncated'  => $audience['total'] > count( $contacts ),
				'subject'      => $subject,
				'campaign'     => $campaign,
				'last_sent'    => $last,
				'coupon'       => $coupon,
				'coupon_skips' => osa_na_coupon_exclusions( $coupon, osa_na_variants_all_listed( $variants, $listed ) ),
			)
		);
		if ( false === $proceed ) {
			return array( 'status' => 'cancelled', 'products' => $count );
		}
	}

	// From here on mail goes out. Two sends at once (two operators, or a
	// person and the timer) would mail everyone twice.
	if ( ! osa_na_lock( true ) ) {
		// The timer's event is spent: without this nothing would try again
		// until the next product is published. Not osa_na_retry_later(): nothing
		// failed, so it does not count toward parking the queue.
		if ( $opts['auto'] && ! wp_next_scheduled( 'osa_na_digest' ) ) {
			wp_schedule_single_event( time() + OSA_NA_DIGEST_DELAY, 'osa_na_digest' );
		}
		return array( 'status' => 'already_running', 'products' => $count );
	}

	// The same digest was started today and never finished (the process died):
	// carry on with the contacts it had not reached. Who was reached is the
	// sent- tag, so this needs the email-opens module.
	$run_key = md5( $campaign . '|' . implode( ',', $scope ) );
	$resumed = 0;
	if ( get_option( 'osa_na_run' ) === $run_key && \FflCore\Plugin::runs( 'email_opens' ) && function_exists( 'osa_open_sent_ids' ) ) {
		$done = array_flip( osa_open_sent_ids( $campaign ) );
		foreach ( $variants as $i => $variant ) {
			$left = array();
			foreach ( $variant['contacts'] as $contact ) {
				if ( isset( $done[ (int) $contact->id ] ) ) {
					++$resumed;
				} else {
					$left[] = $contact;
				}
			}
			$variants[ $i ]['contacts'] = $left;
		}
		osa_na_log( sprintf( 'resuming an unfinished send of %s: %d contact(s) already mailed', $campaign, $resumed ) );
	}
	update_option( 'osa_na_run', $run_key, false );

	// Create the sent-/opened- tags here, where execution is serial. fc_tags.slug
	// has no unique key, so leaving creation to concurrent open-pixel hits
	// produced duplicate tag rows and an under-counted open rate.
	if ( \FflCore\Plugin::runs( 'email_opens' ) && function_exists( 'osa_open_prepare_campaign' ) ) {
		osa_open_prepare_campaign( $campaign );
	}

	// A few hundred serial SMTP round-trips outlive the default execution cap, and
	// a mid-loop fatal is the worst case here: the queue survives (good) but the
	// cron event is already consumed, so nothing reschedules and the contacts
	// already mailed get a second copy on the next publish. Verified on the
	// one-shot blast script before being brought back here.
	@set_time_limit( 0 );
	ignore_user_abort( true );

	// One pass per variant; a contact is in exactly one, so nobody is mailed twice.
	$sent = $failed = $skipped = 0;
	$cap  = (int) OSA_NA_MAX_RECIPIENTS;
	foreach ( $variants as $i => $variant ) {
		$left = $cap > 0 ? $cap - $sent : null;
		if ( null !== $left && $left <= 0 ) {
			break;
		}
		$tally = osa_na_send_to_contacts( $variant['contacts'], $variant['listed'], $variant['overflow'], $variant['subject'], $headers, $campaign_date, $coupon, $variant['pin'], $left );
		$sent    += $tally['sent'];
		$failed  += $tally['failed'];
		$skipped += $tally['skipped'];
		$variants[ $i ]['sent'] = $tally['sent'];
	}
	delete_option( 'osa_na_run' );

	$result = array(
		'queued'     => count( $scope ),
		'products'   => $count,
		'recipients' => $total_recipients,
		'variants'   => osa_na_variant_summary( $variants ),
		'audience'   => $audience['total'], // pre-LIMIT, so truncation is visible.
		'truncated'  => $audience['total'] > count( $contacts ),
		'sent'       => $sent,
		'failed'     => $failed,
		'skipped'    => $skipped,
		'resumed'    => $resumed,
	);

	// Not one email got out (SMTP down, credentials expired, provider throttling):
	// nobody received anything, so re-sending carries no duplicate risk — keep the
	// payload and retry. Anything partially delivered is consumed instead: mailing
	// the same digest twice to the contacts who did get it is worse than the gap,
	// but queued_ids is recorded so the shortfall can still be made good by hand.
	if ( 0 === $sent && 0 === $resumed ) {
		$result['error']      = 'delivery_failed';
		$result['queued_ids'] = $scope;
		osa_na_record_result( $result );
		if ( $opts['auto'] ) {
			osa_na_retry_later( $scope, 'delivery_failed' );
		}
		$result['status'] = 'delivery_failed';
		return $result;
	}

	if ( $failed || $skipped ) {
		$result['queued_ids'] = $scope;
	}

	// Consume only what this send actually accounted for: the pieces that got a
	// tile, plus the ids that resolved to nothing announceable. Anything past
	// OSA_NA_MAX_LISTED stays queued and goes out in the next send instead of
	// being destroyed unannounced.
	// Only the base digest's pieces leave the queue. A model-alert variant can
	// pin a piece from past the base cap; that piece has reached only the few who
	// asked about its model, so it stays queued for the next digest to everyone
	// (those few may see it once more — cheaper than the main list never seeing it).
	$announced = osa_na_ids( $listed );
	$resolved  = osa_na_ids( $products );
	// Dead ids are swept only when the scope WAS the queue. With `--only` the
	// scope is a hand-picked list, and the all-dead case one screen up already
	// refuses to touch the queue for exactly this reason — sweeping here would
	// have made the partly-dead case behave differently from the all-dead one.
	$stale     = ( null === $opts['only'] ) ? array_diff( $scope, $resolved ) : array();
	$remaining = osa_na_queue_remove( array_merge( $announced, $stale ) );

	delete_option( 'osa_na_retry_count' );
	$result['listed']    = count( $listed );
	$result['remaining'] = count( $remaining );
	osa_na_record_result( $result );
	update_option( 'osa_na_last_sent', time(), false );

	$result['status']   = 'sent';
	$result['campaign'] = $campaign;
	return $result;
}

/**
 * Queue ids → the pieces worth announcing: still published, not a drop-ship
 * listing, still in stock.
 * Order is preserved, i.e. the order they were listed — which is what decides
 * WHICH pieces make the cut when there are more than OSA_NA_MAX_LISTED.
 */
function osa_na_collect_products( $ids ) {
	$products = array();
	foreach ( (array) $ids as $pid ) {
		$product = wc_get_product( (int) $pid );
		if ( 'announce' === osa_na_product_state( (int) $pid, $product ) ) {
			$products[] = $product;
		}
	}
	return $products;
}

/**
 * Why a queued id will or will not appear in the next email: 'announce', or a
 * 'skip: …' string naming the reason.
 *
 * One predicate, two consumers — osa_na_collect_products() filters on it and
 * the CLI's `status` prints it. They used to be separate copies of the same
 * three conditions, which meant a later change to what counts as announceable
 * would land in one and not the other, and `status` would confidently list
 * pieces the next `send` silently skipped. That is the operator's only
 * pre-flight check.
 *
 * @param int              $pid
 * @param \WC_Product|null $product Pass one if already loaded, to avoid a second construction.
 */
function osa_na_product_state( $pid, $product = null ) {
	if ( null === $product ) {
		$product = wc_get_product( (int) $pid );
	}
	if ( ! $product instanceof \WC_Product ) {
		return 'skip: gone';
	}
	$status = get_post_status( (int) $pid );
	if ( 'publish' !== $status ) {
		return 'skip: ' . $status;
	}
	if ( osa_na_is_drop_ship( $pid ) ) {
		return 'skip: drop-ship';
	}
	if ( ! $product->is_in_stock() ) {
		return 'skip: sold/out of stock';
	}
	return 'announce';
}

/**
 * Product IDs or SKUs -> ids, plus whatever did not resolve. The CALLER decides
 * what an unresolvable ref means (the CLI treats it as fatal); this only maps.
 *
 * @return array array( 'ids' => int[], 'unknown' => string[] )
 */
function osa_na_resolve_refs( $refs ) {
	$ids     = array();
	$unknown = array();
	foreach ( (array) $refs as $ref ) {
		$ref = trim( (string) $ref );
		if ( '' === $ref ) {
			continue;
		}
		$id = 0;
		if ( ctype_digit( $ref ) && wc_get_product( (int) $ref ) instanceof \WC_Product ) {
			$id = (int) $ref;
		} elseif ( function_exists( 'wc_get_product_id_by_sku' ) ) {
			$id = (int) wc_get_product_id_by_sku( $ref );
		}
		if ( $id ) {
			$ids[] = $id;
		} else {
			$unknown[] = $ref;
		}
	}
	return array( 'ids' => $ids, 'unknown' => $unknown );
}

/**
 * Product objects -> their ids. WC_Product::get_id() is a method, so
 * wp_list_pluck() would fall through to the deprecated magic getter.
 */
function osa_na_ids( $products ) {
	return array_map(
		function ( $product ) {
			return $product->get_id();
		},
		$products
	);
}

/**
 * The price exactly as the email prints it. `preview` exists to tell the
 * operator what the email will say, so it has to read this from the same
 * place the tile does — a second copy is a preview that can lie.
 *
 * Under MAP the tile prints the product page's label, never the price.
 * $for_staff (the CLI) prints the real price and then that label,
 * "$184.90 (hidden: Add to cart to see price)", so a price typo cannot hide
 * behind the label.
 */
function osa_na_price_label( $product, $for_staff = false ) {
	$map = \FflCore\Catalog\MapPrice::shopper_state( $product );
	if ( $map && ! $for_staff ) {
		return $map['label'];
	}
	$price = osa_na_price_or_null( $product );
	$label = ( null === $price ) ? 'Call for price' : '$' . number_format( $price, 2 );
	return $map ? $label . ' (hidden: ' . $map['label'] . ')' : $label;
}

/**
 * The pieces that get their own tile, in the order they appear in the email.
 *
 * Slice FIRST, sort SECOND. Sorting before the slice would make price decide
 * *which* pieces get announced, not just how they're ordered. Shared by the
 * email builder and the caller that decides what to consume from the queue, so
 * the two can never disagree about what was announced.
 */
function osa_na_listed_slice( $products ) {
	return osa_na_sort_by_price( array_slice( $products, 0, OSA_NA_MAX_LISTED ) );
}

/* -------------------------------------------------------------------------
 * 2c) Model-alert variants. Pure planning first (selfcheck.php covers it),
 *     FluentCRM lookups after.
 * ---------------------------------------------------------------------- */

/**
 * Group contacts by which of the announced models they asked about.
 *
 * A contact's key is the sorted set of their alert hubs that at least one
 * announced piece belongs to. '' = no match: that contact is on the normal
 * digest if they are on the digest list, and not mailed if they only hold an
 * alert. Every contact lands in at most one group, which is what keeps this
 * "one email per contact per run".
 *
 * @param object[]             $products     Announceable pieces (get_id()).
 * @param array<int,string[]>  $product_hubs Piece id => hub slugs it belongs to.
 * @param int[]                $base_ids     Contacts on the digest list, in send order.
 * @param array<int,string[]>  $alert_map    Contact id => hub slugs they asked about.
 * @return array<string,array{hubs:string[],ids:int[]}> '' first, then by key.
 */
function osa_na_plan_variants( array $products, array $product_hubs, array $base_ids, array $alert_map ) {
	$announced = array();
	foreach ( $products as $p ) {
		$announced = array_merge( $announced, isset( $product_hubs[ $p->get_id() ] ) ? $product_hubs[ $p->get_id() ] : array() );
	}
	$announced = array_unique( $announced );

	$match = function ( $id ) use ( $alert_map, $announced ) {
		$hubs = array_values( array_intersect( isset( $alert_map[ $id ] ) ? $alert_map[ $id ] : array(), $announced ) );
		sort( $hubs );
		return $hubs;
	};

	$groups = array( '' => array( 'hubs' => array(), 'ids' => array() ) );
	$put    = function ( $id ) use ( &$groups, $match ) {
		$hubs = $match( $id );
		$key  = implode( ',', $hubs );
		if ( ! isset( $groups[ $key ] ) ) {
			$groups[ $key ] = array( 'hubs' => $hubs, 'ids' => array() );
		}
		$groups[ $key ]['ids'][] = $id;
	};

	$in_base = array();
	foreach ( $base_ids as $id ) {
		$in_base[ (int) $id ] = true;
		$put( (int) $id );
	}
	$extra = array_diff( array_keys( $alert_map ), array_keys( $in_base ) );
	sort( $extra );
	foreach ( $extra as $id ) {
		if ( $match( $id ) ) { // alert-only with nothing listed for them: not mailed.
			$put( (int) $id );
		}
	}

	ksort( $groups );
	return $groups;
}

/**
 * The pieces a contact with these alerts sees: their models first (cheapest
 * first, capped at the digest size), then the usual digest fills the rest.
 *
 * Pinned pieces are drawn from ALL announceable pieces, not just the first
 * OSA_NA_MAX_LISTED — a match listed ninth is exactly the one worth showing.
 * The filler is the base slice (first N in listing order) so the variant
 * stays the same digest with the person's models moved to the front.
 *
 * @param object[]            $products     Announceable pieces, listing order.
 * @param string[]            $hubs         Matched hub slugs (sorted).
 * @param array<int,string[]> $product_hubs Piece id => hub slugs.
 * @return array{listed:object[],pinned:object[]}
 */
function osa_na_pin_pieces( array $products, array $hubs, array $product_hubs ) {
	$pinned = array();
	foreach ( $products as $p ) {
		if ( array_intersect( isset( $product_hubs[ $p->get_id() ] ) ? $product_hubs[ $p->get_id() ] : array(), $hubs ) ) {
			$pinned[] = $p;
		}
	}
	$pinned     = osa_na_sort_by_price( array_slice( $pinned, 0, OSA_NA_MAX_LISTED ) );
	$pinned_ids = osa_na_ids( $pinned );

	$rest = array();
	foreach ( array_slice( $products, 0, OSA_NA_MAX_LISTED ) as $p ) {
		if ( ! in_array( $p->get_id(), $pinned_ids, true ) ) {
			$rest[] = $p;
		}
	}
	$rest = osa_na_sort_by_price( array_slice( $rest, 0, max( 0, OSA_NA_MAX_LISTED - count( $pinned ) ) ) );

	return array( 'listed' => array_merge( $pinned, $rest ), 'pinned' => $pinned );
}

/** A piece name short enough for a subject line, cut at a word. */
function osa_na_short_name( $name, $max = 60 ) {
	$name = trim( preg_replace( '/\s+/', ' ', (string) $name ) );
	if ( strlen( $name ) <= $max ) {
		return $name;
	}
	$cut = substr( $name, 0, $max );
	$sp  = strrpos( $cut, ' ' );
	return rtrim( false !== $sp && $sp > $max / 2 ? substr( $cut, 0, $sp ) : $cut, ' ,-' ) . '…';
}

/**
 * Subject for a model-alert variant. Names the piece when there is one, else the
 * model (or models), and says how much else is in the email:
 *   "New Finnish M39 Mosin-Nagant just listed + 5 more"
 *   "3 new Mosin-Nagant Rifles just listed + 2 more"
 *
 * @param object[] $pinned The pinned pieces.
 * @param string[] $labels Labels of the hubs those pieces belong to.
 * @param int      $total  Announceable pieces in this send.
 */
function osa_na_variant_subject( array $pinned, array $labels, $total ) {
	if ( 1 === count( $pinned ) ) {
		$head = 'New ' . osa_na_short_name( $pinned[0]->get_name() ) . ' just listed';
	} elseif ( 1 === count( $labels ) ) {
		$head = count( $pinned ) . ' new ' . $labels[0] . ' just listed';
	} elseif ( 2 === count( $labels ) ) {
		$head = 'New ' . $labels[0] . ' & ' . $labels[1] . ' just listed';
	} else {
		$head = 'New pieces for your model alerts';
	}
	$more = max( 0, (int) $total - count( $pinned ) );
	return $head . ( $more ? ' + ' . $more . ' more' : '' );
}

/** piece id => hub slugs, for the live hub list. */
function osa_na_product_hub_map( array $products, array $hubs ) {
	$map = array();
	foreach ( $products as $p ) {
		$map[ $p->get_id() ] = osa_ma_product_hubs( $p->get_id(), $hubs );
	}
	return $map;
}

/**
 * One variant for a set of matched hubs (what a contact holding exactly these
 * alerts receives). `pin` is what the email needs to word its intro and tag the
 * pinned tiles.
 *
 * @param string $subject_override Operator's --subject; applies to every variant.
 */
function osa_na_variant_from( array $products, array $hub_slugs, array $product_hubs, array $hubs, $subject_override = '' ) {
	$pick   = osa_na_pin_pieces( $products, $hub_slugs, $product_hubs );
	$labels = array();
	foreach ( $hub_slugs as $slug ) {
		foreach ( $pick['pinned'] as $p ) {
			if ( in_array( $slug, isset( $product_hubs[ $p->get_id() ] ) ? $product_hubs[ $p->get_id() ] : array(), true ) ) {
				$labels[] = isset( $hubs[ $slug ] ) ? $hubs[ $slug ]['label'] : $slug;
				break;
			}
		}
	}
	return array(
		'hubs'       => $hub_slugs,
		'contacts'   => array(),
		'alert_only' => 0,
		'pinned'     => $pick['pinned'],
		'listed'     => $pick['listed'],
		'overflow'   => count( $products ) - count( $pick['listed'] ),
		'subject'    => '' !== $subject_override ? $subject_override : osa_na_variant_subject( $pick['pinned'], $labels, count( $products ) ),
		'pin'        => array( 'count' => count( $pick['pinned'] ), 'labels' => $labels ),
	);
}

/** The variant for `test --alert=…`, built from the live hub list. */
function osa_na_variant_for_hubs( array $products, array $hub_slugs, $subject_override = '' ) {
	$hubs = osa_ma_hubs();
	return osa_na_variant_from( $products, array_values( $hub_slugs ), osa_na_product_hub_map( $products, $hubs ), $hubs, $subject_override );
}

/**
 * The send plan: one variant per group of contacts, base (plain digest) first.
 * Without any model-alert tags this is exactly one variant holding the whole
 * audience, i.e. the digest as it was before model alerts existed.
 *
 * @param bool $with_alerts false = skip the alert lookup (base only).
 * @return array[]|null null = the alert lookup failed.
 */
function osa_na_build_variants( array $products, array $listed, $subject, $subject_overridden, array $contacts, $with_alerts = true ) {
	$base = array(
		'hubs'       => array(),
		'contacts'   => $contacts,
		'alert_only' => 0,
		'pinned'     => array(),
		'listed'     => $listed,
		'overflow'   => count( $products ) - count( $listed ),
		'subject'    => $subject,
		'pin'        => null,
	);
	$alerts = $with_alerts ? osa_ma_alert_map() : array();
	if ( null === $alerts ) {
		return null;
	}
	if ( ! $alerts ) {
		return array( $base );
	}

	$hubs         = osa_ma_hubs();
	$product_hubs = osa_na_product_hub_map( $products, $hubs );
	$by_id        = array();
	foreach ( $contacts as $c ) {
		$by_id[ (int) $c->id ] = $c;
	}
	$base_ids = array_keys( $by_id );
	$groups   = osa_na_plan_variants( $products, $product_hubs, $base_ids, $alerts );

	// Alert-only contacts are not in the digest audience: load them (subscribed
	// only; anyone the CRM no longer has as subscribed simply drops out).
	$need = array();
	foreach ( $groups as $g ) {
		foreach ( $g['ids'] as $id ) {
			if ( ! isset( $by_id[ $id ] ) ) {
				$need[] = $id;
			}
		}
	}
	$loaded = osa_ma_subscribed_contacts( $need );
	if ( null === $loaded ) {
		return null;
	}
	foreach ( $loaded as $c ) {
		$by_id[ (int) $c->id ] = $c;
	}

	$out = array();
	foreach ( $groups as $key => $g ) {
		$mine = array();
		$only = 0;
		foreach ( $g['ids'] as $id ) {
			if ( isset( $by_id[ $id ] ) ) {
				$mine[] = $by_id[ $id ];
				if ( ! in_array( $id, $base_ids, true ) ) {
					$only++;
				}
			}
		}
		if ( ! $mine ) {
			continue;
		}
		$v               = ( '' === $key ) ? $base : osa_na_variant_from( $products, $g['hubs'], $product_hubs, $hubs, $subject_overridden ? $subject : '' );
		$v['contacts']   = $mine;
		$v['alert_only'] = $only;
		$out[]           = $v;
	}
	return $out ? $out : array( $base );
}

function osa_na_variants_recipients( array $variants ) {
	$n = 0;
	foreach ( $variants as $v ) {
		$n += count( $v['contacts'] );
	}
	return $n;
}

/** Every piece any variant prints, once — what the coupon check must cover. */
function osa_na_variants_all_listed( $variants, array $fallback ) {
	if ( ! $variants ) {
		return $fallback;
	}
	$seen = array();
	$all  = array();
	foreach ( $variants as $v ) {
		foreach ( $v['listed'] as $p ) {
			if ( ! isset( $seen[ $p->get_id() ] ) ) {
				$seen[ $p->get_id() ] = true;
				$all[]                = $p;
			}
		}
	}
	return $all;
}

/** Plain-data view of the plan, for dry-run / confirm / the recorded result. */
function osa_na_variant_summary( array $variants ) {
	$out = array();
	foreach ( $variants as $v ) {
		$row = array(
			'hubs'       => $v['hubs'],
			'recipients' => count( $v['contacts'] ),
			'alert_only' => (int) $v['alert_only'],
			'pinned'     => osa_na_ids( $v['pinned'] ),
			'subject'    => $v['subject'],
		);
		if ( isset( $v['sent'] ) ) {
			$row['sent'] = (int) $v['sent'];
		}
		$out[] = $row;
	}
	return $out;
}

function osa_na_subject( $products ) {
	$count = count( $products );
	return ( 1 === $count )
		? 'New arrival: ' . $products[0]->get_name()
		: $count . ' new arrivals just hit the floor';
}

function osa_na_headers() {
	return \FflCore\Growth\Brand::headers();
}

/**
 * The greeting name to use for a copy that has no CRM identity (preview, test).
 * Borrowed from the real contact when the address happens to belong to one, so
 * the greeting renders the way a subscriber will see it.
 *
 * Returns a plain string, deliberately NOT a contact object. The previous
 * version fabricated a Subscriber-shaped object with id 0 and relied on that
 * zero to suppress the open pixel and the unsubscribe hash — an unwritten
 * convention two consumers 400 lines apart each had to remember. One of them
 * forgot: fluentCrmGetContactManagedHash() is a get-or-create, so `preview`
 * and `test` wrote orphan _secure_managed_hash rows to the production CRM
 * while reporting "nothing was changed". A duck-typed stand-in is also one
 * $contact->getMeta() away from a fatal. Pass null for the contact instead.
 */
function osa_na_greeting_for( $email ) {
	if ( ! is_email( $email ) || ! function_exists( 'FluentCrmApi' ) ) {
		return '';
	}
	try {
		// The canonical lookup in this plugin — capture, reviews, crm-sync and
		// buyers all resolve contacts through it.
		$contact = FluentCrmApi( 'contacts' )->getContact( $email );
		return ( $contact && ! empty( $contact->first_name ) ) ? $contact->first_name : '';
	} catch ( \Throwable $e ) {
		osa_na_log( 'test-copy contact lookup failed: ' . get_class( $e ), true );
		return '';
	}
}

/**
 * Mails one digest per contact. Split out of osa_na_dispatch() because it is
 * the only part of that function with real nesting, and because the tiles are
 * now built once by the caller rather than per recipient.
 *
 * @param array|null $pin   Model-alert variant info (see osa_na_variant_from()), or null.
 * @param int|null   $max   Recipient cap for this call; null = OSA_NA_MAX_RECIPIENTS.
 * @return array sent/failed/skipped counts.
 */
function osa_na_send_to_contacts( $contacts, $listed, $overflow, $subject, $headers, $campaign_date, $coupon = null, $pin = null, $max = null ) {
	// A few hundred serial SMTP round-trips outlive the default execution cap, and
	// a mid-loop fatal is the worst case here: the queue survives (good) but the
	// cron event is already consumed, so nothing reschedules and the contacts
	// already mailed get a second copy on the next publish. Verified on the
	// one-shot blast script before being brought back here.
	@set_time_limit( 0 );
	ignore_user_abort( true );

	$campaign = osa_na_campaign( $campaign_date );
	$sent     = 0;
	$failed   = 0;
	$skipped  = 0;

	foreach ( $contacts as $contact ) {
		osa_na_lock( null );
		$cap = ( null === $max ) ? (int) OSA_NA_MAX_RECIPIENTS : (int) $max; // dispatch passes what is left of the run's cap.
		if ( $cap > 0 && $sent >= $cap ) {
			break;
		}
		if ( ! is_email( $contact->email ) ) {
			$skipped++;
			continue;
		}
		try {
			$body = osa_na_email_html( $contact, $listed, $overflow, $campaign_date, '', $coupon, $pin );
			// wp_mail() swallows PHPMailer exceptions internally and reports
			// failure by returning false — count that, don't wait for a throw.
			if ( wp_mail( $contact->email, $subject, $body, $headers ) ) {
				$sent++;
				// Record WHO was mailed. Without this, "did not open" is
				// interest-tag minus openers, which silently includes people the
				// send skipped (invalid address, wp_mail failure, past the cap).
				if ( \FflCore\Plugin::runs( 'email_opens' ) && function_exists( 'osa_open_mark_sent' ) ) {
					osa_open_mark_sent( $contact, $campaign );
				}
			} else {
				$failed++;
			}
		} catch ( \Throwable $e ) {
			$failed++;
			// Class name + contact id only: mailer exception messages routinely
			// quote the recipient address ("The following recipients failed: …"),
			// and this lands in the server error log.
			osa_na_log( sprintf( 'digest email threw for contact #%d: %s', (int) $contact->id, get_class( $e ) ), true );
		}
	}

	return array( 'sent' => $sent, 'failed' => $failed, 'skipped' => $skipped );
}

/**
 * A run failed with the payload still undelivered — keep the queue and try
 * again, but not forever. After OSA_NA_MAX_RETRIES the batch is parked in
 * `osa_na_queue_failed` so a human can announce those pieces by hand instead
 * of discovering the loss weeks later.
 *
 * DEAD IN THE DEFAULT CONFIGURATION. Reached only via the `auto` opt, which only
 * osa_na_run_digest() sets, which returns early unless osa_na_auto_send() — off
 * since 1.10.0. This and osa_na_park_queue(), OSA_NA_MAX_RETRIES,
 * OSA_NA_MAX_PARKED_BATCHES and the osa_na_retry_count option therefore only
 * run when the auto filter is switched back on. Kept, not deleted, because that
 * filter is the supported way back to the timer — but a manual send is bounded
 * by the human who typed it, so do NOT assume manual failures are retry-limited
 * or ever parked. They are reported by exit code and left in the queue.
 */
function osa_na_retry_later( $queue, $reason ) {
	$tries = (int) get_option( 'osa_na_retry_count', 0 ) + 1;

	if ( $tries >= OSA_NA_MAX_RETRIES ) {
		osa_na_park_queue( $queue, $reason, $tries );
		osa_na_queue_drop();
		return;
	}

	update_option( 'osa_na_retry_count', $tries, false );
	osa_na_log( sprintf(
		'%s (attempt %d/%d) — keeping %d queued product(s) for the next run.',
		$reason,
		$tries,
		OSA_NA_MAX_RETRIES,
		count( $queue )
	) );
	if ( ! wp_next_scheduled( 'osa_na_digest' ) ) {
		wp_schedule_single_event( time() + OSA_NA_DIGEST_DELAY, 'osa_na_digest' );
	}
}

/**
 * Parks a batch for manual follow-up. Appends — a persistent failure parks
 * every few hours, and a single-slot option would quietly overwrite the older
 * batches, i.e. destroy the last remaining record of what never got announced.
 * Keeps the most recent OSA_NA_MAX_PARKED_BATCHES so it cannot grow unbounded.
 */
function osa_na_park_queue( $queue, $reason, $tries ) {
	$parked  = get_option( 'osa_na_queue_failed', array() );
	$batches = ( is_array( $parked ) && isset( $parked['batches'] ) && is_array( $parked['batches'] ) )
		? $parked['batches']
		: array();

	// Carry over the pre-1.7.3 single-slot shape instead of dropping it.
	if ( is_array( $parked ) && isset( $parked['ids'] ) && is_array( $parked['ids'] ) ) {
		$batches[] = array(
			'time'   => isset( $parked['time'] ) ? (int) $parked['time'] : 0,
			'ids'    => array_map( 'intval', $parked['ids'] ),
			'reason' => 'legacy',
		);
	}

	$ids       = array_values( $queue );
	$batches[] = array( 'time' => time(), 'ids' => $ids, 'reason' => $reason );
	$batches   = array_slice( $batches, -OSA_NA_MAX_PARKED_BATCHES );

	update_option( 'osa_na_queue_failed', array( 'batches' => $batches ), false );

	// The id list goes in the log too: options get overwritten, logs accumulate.
	osa_na_log( sprintf(
		'%s %d times — parked %d product id(s) [%s] in osa_na_queue_failed (%d batch(es) retained) for manual follow-up.',
		$reason,
		$tries,
		count( $ids ),
		implode( ',', $ids ),
		count( $batches )
	) );
}

/* -------------------------------------------------------------------------
 * 3) Recipients — "New Arrivals Interest" tag, subscribed only.
 *
 * Two single-table queries, not $tag->subscribers()->where('status', …).
 * That relation is a belongsToMany, so it JOINs fc_subscribers with
 * fc_subscriber_pivot — and BOTH tables carry a `status` column. wpfluent's
 * Orm\Builder::where() passes the column through verbatim (no table
 * qualification), so the JOIN dies on MySQL 1052 "Column 'status' in WHERE
 * is ambiguous", the QueryException gets swallowed here, and the digest
 * silently concludes nobody is subscribed. That cost 26 days of zero
 * emails. FluentCRM's own Tag::countByStatus() queries the pivot directly
 * for the same reason — follow that pattern.
 * ---------------------------------------------------------------------- */
/**
 * @return array|null  null means the lookup FAILED (caller must keep the
 *                     queue); otherwise array( contacts, total ) where total
 *                     is the pre-LIMIT audience size. "Failed" and "nobody
 *                     is subscribed" have to be distinguishable at the call
 *                     site — collapsing them is what made this silent.
 */
function osa_na_recipients() {
	try {
		// Read-only tag lookup: if the tag is missing, the capture funnel never
		// ran, and creating one here (as osa_capture_get_tag would) hides that.
		$tag = function_exists( 'osa_capture_find_tag' )
			? osa_capture_find_tag( 'new-arrivals' )
			: \FluentCrm\App\Models\Tag::where( 'slug', 'new-arrivals' )->first();
		if ( ! $tag ) {
			// Broken configuration, NOT an empty audience: the tag can be deleted
			// or renamed in the FluentCRM UI while 150 contacts still carry it.
			// Reporting "success, nobody subscribed" here would let the caller
			// shred the queue — the very outcome this module is being fixed for.
			osa_na_log( 'tag "new-arrivals" not found — treating as failure so the queue survives.' );
			return null;
		}

		$ids = fluentCrmDb()->table( 'fc_subscriber_pivot' )
			->where( 'object_type', 'FluentCrm\App\Models\Tag' )
			->where( 'object_id', $tag->id )
			->pluck( 'subscriber_id' );
		// pluck() hands back a Framework Collection, not an array (verified on
		// FluentCRM 3.1.10) — unwrap without hard-coding the class.
		if ( is_object( $ids ) && method_exists( $ids, 'all' ) ) {
			$ids = $ids->all();
		}
		$ids = is_array( $ids ) ? array_unique( array_map( 'intval', $ids ) ) : array();
		if ( ! $ids ) {
			return array( 'contacts' => array(), 'total' => 0 );
		}

		$total = (int) \FluentCrm\App\Models\Subscriber::whereIn( 'id', $ids )
			->where( 'status', 'subscribed' )
			->count();

		// LIMIT mirrors the send-loop cap — no point hydrating 5k contacts to
		// mail 500. orderBy makes any truncated set predictable rather than
		// whatever the storage engine felt like returning. With the cap off
		// (0) there is no LIMIT, so the whole audience is hydrated and mailed;
		// `truncated` is computed from the row counts, so it stays correct
		// either way.
		$query = \FluentCrm\App\Models\Subscriber::whereIn( 'id', $ids )
			->where( 'status', 'subscribed' )
			->orderBy( 'id', 'asc' );
		if ( OSA_NA_MAX_RECIPIENTS > 0 ) {
			$query->limit( OSA_NA_MAX_RECIPIENTS );
		}
		$subs = $query->get();

		return array(
			'contacts' => $subs ? $subs->all() : array(),
			'total'    => $total,
		);
	} catch ( \Throwable $e ) {
		// Never silent again — and never mistaken for "nobody subscribed".
		osa_na_log( 'recipient lookup failed: ' . $e->getMessage() );
		return null;
	}
}

/* -------------------------------------------------------------------------
 * 3b) Observability — the digest is a cron path nobody watches.
 * ---------------------------------------------------------------------- */
/**
 * One summary line per run stays unconditional (a digest runs ~1×/day, so the
 * log stays quiet); per-contact noise is gated behind WP_DEBUG.
 */
function osa_na_log( $message, $debug_only = false ) {
	if ( $debug_only && ! ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
		return;
	}
	error_log( '[osa-growth/newarrivals] ' . $message );
}

/**
 * Records the outcome of every run (including the zero-sent ones) so the state
 * is inspectable with `wp option get osa_na_last_result`.
 */
function osa_na_record_result( $result ) {
	$result = array_merge(
		array(
			'time'       => time(),
			'queued'     => 0,
			'products'   => 0,
			'recipients' => 0,
			'audience'   => 0,
			'truncated'  => false,
			'sent'       => 0,
			'failed'     => 0,
			'skipped'    => 0,
		),
		$result
	);
	update_option( 'osa_na_last_result', $result, false );

	// Anything short of "every recipient got mailed" is worth a line — a run
	// that mails 3 of 150 used to look exactly like a healthy one.
	if ( $result['products'] > 0 && empty( $result['error'] )
		&& ( 0 === $result['sent'] || $result['failed'] > 0 || $result['skipped'] > 0 ) ) {
		osa_na_log( sprintf(
			'digest incomplete: %d product(s), %d recipient(s), sent %d, failed %d, skipped %d.',
			$result['products'],
			$result['recipients'],
			$result['sent'],
			$result['failed'],
			$result['skipped']
		) );
	}
	if ( ! empty( $result['truncated'] ) ) {
		osa_na_log( sprintf(
			'audience truncated: %d subscribed contact(s), capped at %d.',
			$result['audience'],
			OSA_NA_MAX_RECIPIENTS
		) );
	}
}

/* -------------------------------------------------------------------------
 * 3c) Presentation helpers for the email grid.
 * ---------------------------------------------------------------------- */

/**
 * Cheapest first. The low anchor is the hook, and it lets a reader scan upward
 * into pieces they didn't think they could afford rather than bouncing off the
 * $1,849 at the top. Pieces with no price sink to the bottom instead of
 * pretending to be free.
 */
/**
 * The real price as a float, or null when none is set. One definition for both the
 * comparator and the tile — two copies would eventually disagree and produce a
 * piece sorted as $0 but labelled "Call for price". is_numeric also rejects
 * strings like "1,849.00", which a bare (float) cast would silently read as 1.
 */
function osa_na_price_or_null( $product ) {
	$raw = $product->get_price();
	return is_numeric( $raw ) ? (float) $raw : null;
}

/**
 * Where a piece sorts: the price it is advertised at. Under MAP that is the
 * MAP; hidden with no MAP to advertise is "no price" (last), never $0.
 */
function osa_na_advertised_price( $product ) {
	$map = \FflCore\Catalog\MapPrice::shopper_state( $product );
	if ( ! $map ) {
		return osa_na_price_or_null( $product );
	}
	return null === $map['low'] ? null : $map['low'] / 100;
}

function osa_na_sort_by_price( $products ) {
	usort(
		$products,
		function ( $a, $b ) {
			// A genuine $0.00 piece has a price and belongs at the front; only
			// "no price set" sinks to the bottom.
			$pa = osa_na_advertised_price( $a );
			$pb = osa_na_advertised_price( $b );
			if ( null === $pa || null === $pb ) {
				if ( ( null === $pa ) !== ( null === $pb ) ) {
					return ( null === $pa ) ? 1 : -1;
				}
				return $a->get_id() <=> $b->get_id();
			}
			// Tie-break on id rather than returning 0. usort is only stable from
			// PHP 8.0 and this plugin declares 7.4, so equal-priced pieces would
			// otherwise land in an implementation-defined order — and this runs
			// once per recipient, so three $599 guns could occupy different
			// utm_term tile positions in different people's copies of the same
			// email, quietly turning that GA4 dimension into noise.
			return ( $pa <=> $pb ) ?: ( $a->get_id() <=> $b->get_id() );
		}
	);
	return $products;
}

/* -------------------------------------------------------------------------
 * 3d) Coupon. The email never states a discount of its own — every number and
 *     date it prints is read back off the live WC_Coupon, so the copy cannot
 *     promise something the coupon will not honour at checkout.
 *
 *     That is not defensive programming for its own sake: the last promo went
 *     out saying "full collection" while nine pieces were silently excluded at
 *     checkout, and the exclusion list is hand-curated and changes without
 *     notice. So the sender also checks the announced pieces AGAINST the
 *     coupon and reports any that would not take it.
 * ---------------------------------------------------------------------- */
/**
 * @return array|null null when there is no such coupon (the caller must refuse
 *                    to send rather than mail a dead code to the whole list).
 */
function osa_na_coupon_info( $code ) {
	$code = trim( (string) $code );
	if ( '' === $code || ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
		return null;
	}
	$id = wc_get_coupon_id_by_code( $code );
	if ( ! $id ) {
		return null;
	}
	try {
		$coupon = new \WC_Coupon( $id );
	} catch ( \Throwable $e ) {
		osa_na_log( 'coupon lookup failed for ' . $code . ': ' . get_class( $e ) );
		return null;
	}

	$expires = $coupon->get_date_expires();
	$amount  = (float) $coupon->get_amount();
	$type    = $coupon->get_discount_type();

	return array(
		// get_code() is the stored form, which WooCommerce lower-cases on save.
		// Redemption is case-insensitive (wc_get_coupon_id_by_code formats the
		// input the same way), so the email prints the upper-case form — a
		// coupon rendered "firstlook20" reads like a typo, not an offer.
		'code'       => $coupon->get_code(),
		'display'    => strtoupper( $coupon->get_code() ),
		'id'         => $id,
		'type'       => $type,
		'amount'     => $amount,
		// What the email prints. percent and fixed read differently and getting
		// this wrong is a promise to 150 people.
		'label'      => ( 'percent' === $type )
			? rtrim( rtrim( number_format( $amount, 2 ), '0' ), '.' ) . '% off'
			: '$' . number_format( $amount, ( floor( $amount ) === $amount ) ? 0 : 2 ) . ' off',
		'expires'    => $expires ? $expires->getTimestamp() : 0,
		// WC_Discounts::validate_coupon_expiry_date() is `time() > timestamp`,
		// i.e. the coupon dies AT the stored moment, not at the end of that day.
		'expired'    => $expires && time() > $expires->getTimestamp(),
		'minimum'    => (float) $coupon->get_minimum_amount(),
		'excluded'   => array_map( 'intval', $coupon->get_excluded_product_ids() ),
		'excl_sale'  => (bool) $coupon->get_exclude_sale_items(),
		'excl_cats'  => array_map( 'intval', $coupon->get_excluded_product_categories() ),
		'usage_left' => $coupon->get_usage_limit() ? max( 0, $coupon->get_usage_limit() - $coupon->get_usage_count() ) : null,
	);
}

/**
 * Which of these pieces would NOT take the coupon at checkout — or would take
 * it while its price is hidden under MAP, where the panel's "$X off" would
 * advertise a price below MAP. Only reported; the coupon itself is untouched.
 *
 * Mirrors WC_Discounts::validate_coupon_excluded_items(): the excluded-product
 * list, excluded categories, and — the one that bites — exclude_sale_items,
 * which silently drops anything carrying a sale price.
 *
 * @return array product id => reason
 */
function osa_na_coupon_exclusions( $coupon, $products ) {
	$out = array();
	if ( ! $coupon ) {
		return $out;
	}
	foreach ( $products as $product ) {
		$id = $product->get_id();
		if ( in_array( $id, $coupon['excluded'], true ) ) {
			$out[ $id ] = 'excluded product';
			continue;
		}
		if ( $coupon['excl_sale'] && $product->is_on_sale() ) {
			$out[ $id ] = 'sale-priced';
			continue;
		}
		if ( $coupon['excl_cats'] ) {
			$cats = wc_get_product_term_ids( $id, 'product_cat' );
			if ( array_intersect( $cats, $coupon['excl_cats'] ) ) {
				$out[ $id ] = 'excluded category';
				continue;
			}
		}
		if ( \FflCore\Catalog\MapPrice::shopper_state( $product ) ) {
			$out[ $id ] = sprintf( 'MAP-hidden: "%s" would advertise a price below MAP', $coupon['label'] );
		}
	}
	return $out;
}

/**
 * The coupon panel. Sits above the CTA so the reader meets the offer before
 * the button, and states the deadline in the shop's timezone because that is
 * the clock the coupon actually expires on.
 */
function osa_na_coupon_html( $coupon ) {
	$deadline = $coupon['expires']
		? wp_date( 'l, M j', $coupon['expires'] ) . ' at ' . wp_date( 'g:ia T', $coupon['expires'] )
		: '';
	$minimum  = ( $coupon['minimum'] > 0 ) ? ' on orders over $' . number_format( $coupon['minimum'], 0 ) : '';

	return sprintf(
		'<tr><td align="center" style="padding:6px 26px 22px 26px;">'
			. '<table role="presentation" width="100%%" cellpadding="0" cellspacing="0" style="border:2px dashed #a67c2e; background:#fbf8f1;">'
			. '<tr><td align="center" style="padding:18px 18px 16px 18px; font-family:Helvetica,Arial,sans-serif;">'
			. '<div style="font-size:11px; letter-spacing:.22em; text-transform:uppercase; color:#a67c2e; padding-bottom:8px;">Limited time</div>'
			. '<div style="font-size:22px; line-height:1.25; font-weight:bold; color:#1c1c1c; padding-bottom:10px;">%1$s your order%2$s</div>'
			. '<div style="font-size:13px; color:#3a382f; padding-bottom:6px;">Use code</div>'
			. '<div style="font-size:26px; line-height:1.1; font-weight:bold; letter-spacing:.08em; color:#1c1c1c; font-family:Courier,monospace; padding-bottom:10px;">%3$s</div>'
			. '%4$s'
			. '</td></tr></table></td></tr>',
		esc_html( $coupon['label'] ),
		esc_html( $minimum ),
		esc_html( $coupon['display'] ),
		$deadline
			? '<div style="font-size:13px; color:#6b6759;">Expires ' . esc_html( $deadline ) . '</div>'
			: ''
	);
}

/**
 * Site timezone, not UTC: an evening send would otherwise be stamped with
 * tomorrow's date, and the shop owner reads local dates in FluentSMTP/SES.
 */
function osa_na_campaign_date() {
	return function_exists( 'wp_date' ) ? wp_date( 'Ymd' ) : gmdate( 'Ymd' );
}

/**
 * The campaign name. It is a GA4 dimension AND the stem of the sent-/opened-
 * tag slugs, so it gets one definition rather than six concatenations —
 * emailopens.php normalises its own campaign strings in one place for exactly
 * this reason (osa_open_campaign()).
 */
function osa_na_campaign( $campaign_date = '' ) {
	return 'new-arrivals-' . ( '' !== $campaign_date ? $campaign_date : osa_na_campaign_date() );
}

/**
 * Campaign tagging so the digest stops being invisible in GA4: medium=email puts
 * the session in the Email channel group.
 *
 * The campaign carries the send date so consecutive digests stay separable —
 * a single fixed campaign name would pile every send into one bucket and make
 * "did that one work?" unanswerable. Product and position go in separate
 * dimensions (content = product id, term = tile position) so each aggregates
 * cleanly instead of needing to be parsed apart.
 *
 * Never applied to the unsubscribe URL — that one carries FluentCRM's
 * secure_hash and route params, and nothing rides along with an opt-out.
 */
function osa_na_utm( $url, $content, $term = '', $campaign_date = '' ) {
	// Site timezone, not UTC: an evening send would otherwise be stamped with
	// tomorrow's date, and the shop owner reads local dates in FluentSMTP/SES.
	// The date is computed once per digest and passed down so a send that
	// straddles midnight doesn't split itself across two campaigns.
	if ( '' === $campaign_date ) {
		$campaign_date = osa_na_campaign_date();
	}
	$args = array(
		'utm_source'   => 'osa-email',
		'utm_medium'   => 'email',
		'utm_campaign' => osa_na_campaign( $campaign_date ),
		'utm_content'  => $content,
	);
	if ( '' !== $term ) {
		$args['utm_term'] = $term;
	}
	return add_query_arg( $args, $url );
}

/**
 * One tile's inner markup, shared by the normal cell and the centred odd-row
 * cell so the two can't drift apart.
 *
 * Built with sprintf rather than an output buffer: the caller already holds one
 * ob_start(), and a Throwable escaping a nested buffer would leak it — the send
 * loop catches per contact and keeps going, so 150 recipients could strand
 * hundreds of unclosed buffers.
 */
function osa_na_tile_html( $product, $slot, $campaign_date = '', $term = 'tile' ) {
	$purl   = esc_url( osa_na_utm( get_permalink( $product->get_id() ), $product->get_id(), sprintf( '%s%02d', $term, $slot ), $campaign_date ) );
	$pname  = esc_html( $product->get_name() );
	$pimg   = esc_url( osa_na_product_image( $product ) );
	$pprice = osa_na_price_label( $product );

	return sprintf(
		'<a href="%1$s" target="_blank" style="text-decoration:none; color:#1c1c1c;">'
			. '<img src="%2$s" width="%3$d" alt="" style="display:block; width:100%%; max-width:%3$dpx; height:auto; border:1px solid #d8d5cd;">'
			. '<div class="osa-name" style="font-family:Helvetica,Arial,sans-serif; font-size:14px; line-height:1.35; font-weight:bold; color:#1c1c1c; text-decoration:none; word-break:break-word; padding:9px 0 3px 0;">%4$s</div>'
			. '<div style="font-family:Helvetica,Arial,sans-serif; font-size:14px; color:#a67c2e; text-decoration:none;">%5$s</div>'
			. '</a>',
		$purl,
		$pimg,
		OSA_NA_TILE_WIDTH,
		$pname,
		esc_html( $pprice )
	);
	// alt is intentionally empty: the piece's name sits directly beneath the
	// image, so alt text would just repeat it — loudly, in the Outlook desktop
	// default of blocked images.
}

/**
 * A mid-size crop, with the full-size original as a last resort only.
 * `wp_get_attachment_image_url()`
 * alone is not enough: when the requested crop doesn't exist, image_downsize()
 * quietly hands back the full-size original instead of failing, so the fallback
 * chain below would never run and the promise would be silently broken. Ask for
 * a real intermediate size and only then fall back.
 */
function osa_na_product_image( $product ) {
	$image_id = $product->get_image_id();
	if ( $image_id ) {
		foreach ( array( 'woocommerce_single', 'large', 'medium_large', 'medium', 'thumbnail' ) as $size ) {
			$intermediate = image_get_intermediate_size( $image_id, $size );
			if ( ! empty( $intermediate['url'] ) ) {
				// Renditions may be WebP; classic Outlook needs JPEG.
				return \FflCore\ImageWeight::compatible_url( (int) $image_id, $size );
			}
		}
		// No crop exists (attachment predates the size, or thumbnails were never
		// regenerated). The original is worse than nothing only in weight, so
		// take it — a real photo beats a placeholder.
		$full = wp_get_attachment_image_url( $image_id, 'full' );
		if ( $full ) {
			return $full;
		}
	}
	return function_exists( 'wc_placeholder_img_src' ) ? wc_placeholder_img_src( 'woocommerce_single' ) : '';
}

/* -------------------------------------------------------------------------
 * 4) The email (branded, mobile-first, inline styles — house template).
 * ---------------------------------------------------------------------- */
/**
 * @param object|null $contact  A FluentCRM Subscriber, or null for a copy with no
 *                              CRM identity (preview/test) — null is what
 *                              suppresses the open pixel and the personal
 *                              unsubscribe hash. Never pass a fabricated object.
 * @param array       $listed   The pieces that get a tile, already sliced and
 *                              sorted by the caller. Passing the full set and
 *                              re-slicing here ran array_slice + usort once per
 *                              recipient — ~40 filtered get_price() calls each,
 *                              20k+ on a 500-recipient send, for a result that
 *                              is identical every time. It also made "what the
 *                              email showed" and "what the send consumed from
 *                              the queue" two computations that had to agree.
 * @param int         $overflow How many announceable pieces did not get a tile.
 * @param string      $greeting First name for the greeting when $contact is null.
 * @param array|null  $coupon   osa_na_coupon_info() output, or null for no offer.
 * @param array|null  $pin      Model-alert variant: array( count => n pinned tiles
 *                              at the front, labels => model names ). Their tiles
 *                              carry utm_term alertNN so the alert CTR is its own
 *                              GA4 slice.
 */
function osa_na_email_html( $contact, $listed, $overflow = 0, $campaign_date = '', $greeting = '', $coupon = null, $pin = null ) {
	$name  = ( $contact && ! empty( $contact->first_name ) ) ? $contact->first_name : $greeting;
	$hi    = ( '' !== $name ) ? ', ' . esc_html( $name ) : '';
	$addr  = \FflCore\Growth\Brand::field( 'address' );
	$shop  = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : '';
	$shop  = add_query_arg( 'orderby', 'date', $shop ? $shop : home_url( '/' ) );
	$shop  = esc_url( osa_na_utm( $shop, 'cta-shop-new-arrivals', '', $campaign_date ) );

	// FluentCRM one-click unsubscribe (built manually — smartcodes don't render outside email context).
	//
	// The id check is not belt-and-braces: fluentCrmGetContactManagedHash() is a
	// get-or-create, so calling it for the id-0 stand-in that preview/test use
	// INSERTs an orphan `_secure_managed_hash` row into fc_subscriber_meta —
	// from two commands that report "nothing was changed", against prod. It also
	// produced an unsubscribe link ending `__0`, which resolves to no contact.
	// osa_open_pixel_tag() already guards on the id; this is the other half.
	$unsub = site_url( '/' );
	if ( $contact && ! empty( $contact->id ) && function_exists( 'fluentCrmGetContactManagedHash' ) ) {
		$unsub = add_query_arg(
			array( 'fluentcrm' => 1, 'route' => 'unsubscribe', 'secure_hash' => fluentCrmGetContactManagedHash( $contact->id ) ),
			site_url( '/' )
		);
	}
	$unsub = esc_url( $unsub );

	$overflow = (int) $overflow;
	// Two per row, except a lone piece which gets the full width — a single tile
	// beside an empty cell reads like something failed to load.
	$rows     = array_chunk( $listed, ( 1 === count( $listed ) ) ? 1 : 2 );
	$slot     = 0;
	$pin_n    = $pin ? (int) $pin['count'] : 0;
	$pin_line = '';
	if ( $pin_n ) {
		$pin_line = sprintf(
			' You asked us to tell you when we list more %s &mdash; %s first below.',
			esc_html( implode( ' / ', $pin['labels'] ) ),
			1 === $pin_n ? 'it&rsquo;s' : 'they&rsquo;re'
		);
	}

	ob_start();
	try {
		?>
<!DOCTYPE html>
<html lang="en" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>New arrivals</title>
<!--[if mso]>
<xml><o:OfficeDocumentSettings><o:AllowPNG/><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml>
<![endif]-->
<style>
	/* Word's engine ignores max-width, so the card is pinned by a ghost table
	   below; these rules are for everything else. */
	@media only screen and (max-width: 480px) {
		/* Two 242px tiles inside a ~350px phone viewport leave ~137px photos and
		   titles wrapping five or six lines — on a layout whose entire premise is
		   selling by photo. Stack to one full-width tile instead. */
		.osa-tile { display: block !important; width: 100% !important; max-width: 100% !important; padding: 0 0 22px 0 !important; }
		.osa-tile img { width: 100% !important; max-width: 100% !important; }
		.osa-row, .osa-grid, .osa-grid tbody, .osa-grid tr { display: block !important; width: 100% !important; }
		.osa-centre { width: 100% !important; max-width: 100% !important; }
		.osa-name { font-size: 15px !important; }
		/* 26px of gutter on a 375px screen costs about a quarter of the photo. */
		.osa-gutter { padding-left: 14px !important; padding-right: 14px !important; }
	}
</style>
</head>
<body style="margin:0; padding:0; background:#e9e7e2; -webkit-text-size-adjust:100%;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#e9e7e2;">
<tr><td align="center" style="padding:24px 12px;">
	<!--[if mso]><table role="presentation" width="<?php echo (int) OSA_NA_EMAIL_WIDTH; ?>" cellpadding="0" cellspacing="0" align="center"><tr><td><![endif]-->
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:<?php echo (int) OSA_NA_EMAIL_WIDTH; ?>px; background:#ffffff; border:1px solid #d8d5cd;">

		<tr><td align="center" style="background:#1c1c1c; padding:26px 24px;">
			<?php echo \FflCore\Growth\Brand::logo_html() . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?>
		</td></tr>
		<tr><td style="height:4px; background:#a67c2e; line-height:4px; font-size:0;">&nbsp;</td></tr>

		<tr><td style="padding:34px 32px 8px 32px; font-family:Georgia,'Times New Roman',serif; color:#26241f;">
			<p style="margin:0 0 6px 0; font-family:Helvetica,Arial,sans-serif; font-size:11px; letter-spacing:.22em; text-transform:uppercase; color:#a67c2e;">First look</p>
			<p style="margin:0 0 18px 0; font-size:26px; line-height:1.2; font-weight:bold; color:#1c1c1c;"><?php echo \FflCore\Growth\Copy::html( 'na_head' ); // phpcs:ignore WordPress.Security.EscapeOutput -- kses'd inside. ?></p>
			<p style="margin:0 0 20px 0; font-family:Helvetica,Arial,sans-serif; font-size:16px; line-height:1.6; color:#3a382f;">
				<?php echo \FflCore\Growth\Copy::html( 'na_intro', array( '{name}' => $hi ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- kses'd inside, $hi escaped where it is built. ?><?php
					echo $pin_line; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts above.
				echo $coupon ? ' There&rsquo;s ' . esc_html( $coupon['label'] ) . ' on it below, but not for long.' : ''; ?>
			</p>
		</td></tr>

		<tr><td class="osa-gutter" style="padding:0 26px 4px 26px;">
			<table role="presentation" class="osa-grid" width="100%" cellpadding="0" cellspacing="0">
			<?php foreach ( $rows as $row ) : ?>
				<tr class="osa-row">
				<?php if ( 1 === count( $row ) && count( $listed ) > 1 ) :
					// Odd final row: centre the lone tile. Leaving the right half
					// empty reads as "an image failed to load"; widening it to
					// full width reads as "this one is the featured piece", which
					// it isn't — it's just whatever sorted last by price.
					$slot++;
					?>
					<td colspan="2" align="center" class="osa-tile" style="padding:0 6px 22px 6px;">
						<table role="presentation" class="osa-centre" width="<?php echo (int) OSA_NA_TILE_WIDTH; ?>" cellpadding="0" cellspacing="0" align="center" style="width:<?php echo (int) OSA_NA_TILE_WIDTH; ?>px; max-width:<?php echo (int) OSA_NA_TILE_WIDTH; ?>px; margin:0 auto;">
							<tr><td valign="top"><?php echo osa_na_tile_html( $row[0], $slot, $campaign_date, $slot <= $pin_n ? 'alert' : 'tile' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?></td></tr>
						</table>
					</td>
				<?php else : ?>
					<?php
					foreach ( $row as $product ) :
						$slot++;
						$width = ( 1 === count( $listed ) ) ? '100%' : '50%';
						?>
						<td width="<?php echo esc_attr( $width ); ?>" valign="top" class="osa-tile" style="padding:0 6px 22px 6px;">
							<?php echo osa_na_tile_html( $product, $slot, $campaign_date, $slot <= $pin_n ? 'alert' : 'tile' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?>
						</td>
					<?php endforeach; ?>
				<?php endif; ?>
				</tr>
			<?php endforeach; ?>
			<?php if ( $overflow > 0 ) : ?>
				<tr class="osa-row"><td colspan="2" class="osa-overflow" style="padding:2px 6px 14px 6px; font-family:Helvetica,Arial,sans-serif; font-size:13px; color:#6b6759;">
					&hellip;plus <?php echo (int) $overflow; ?> more new arrival<?php echo 1 === $overflow ? '' : 's'; ?> on the floor.
				</td></tr>
			<?php endif; ?>
			</table>
		</td></tr>

		<?php echo $coupon ? osa_na_coupon_html( $coupon ) : ''; // phpcs:ignore ?>

		<tr><td align="center" style="padding:4px 32px 32px 32px;">
			<table role="presentation" cellpadding="0" cellspacing="0"><tr>
			<td align="center" style="background:#a67c2e;">
				<a href="<?php echo $shop; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?>" target="_blank"
				   style="display:inline-block; padding:15px 34px; font-family:Helvetica,Arial,sans-serif; font-size:16px; font-weight:bold; letter-spacing:.04em; color:#ffffff; text-decoration:none; text-transform:uppercase;">
					Shop New Arrivals
				</a>
			</td>
			</tr></table>
		</td></tr>

		<tr><td style="background:#f4f2ec; padding:22px 32px; font-family:Helvetica,Arial,sans-serif; border-top:1px solid #d8d5cd;">
			<?php
			// Open pixel inside the footer cell. Not for clipping reasons — the
			// rendered digest measures ~6 KB against Gmail's ~102 KB clip
			// threshold — simply so it sits in a cell that always renders.
			if ( \FflCore\Plugin::runs( 'email_opens' ) && function_exists( 'osa_open_pixel_tag' ) ) {
				echo osa_open_pixel_tag( $contact, osa_na_campaign( $campaign_date ) ); // phpcs:ignore
			}
			?>
			<p style="margin:0 0 6px 0; font-size:13px; font-weight:bold; color:#3a382f;"><?php echo esc_html( \FflCore\Growth\Brand::name() ); ?></p>
			<p style="margin:0 0 10px 0; font-size:12px; line-height:1.5; color:#8a8676;"><?php echo esc_html( $addr ); ?></p>
			<p style="margin:0; font-size:12px; line-height:1.5; color:#a4a08f;">
				You&rsquo;re getting first-look alerts because you signed up at <?php echo esc_html( \FflCore\Growth\Brand::host() ); ?>.
				<a href="<?php echo $unsub; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?>" style="color:#8a8676; text-decoration:underline;">Unsubscribe</a> anytime.
			</p>
		</td></tr>

	</table>
	<!--[if mso]></td></tr></table><![endif]-->
</td></tr>
</table>
</body>
</html>
		<?php
	} catch ( \Throwable $e ) {
		// Don't strand the buffer: the send loop catches per contact and keeps
		// going, so a leak here would compound once per failing recipient.
		ob_end_clean();
		throw $e;
	}
	return ob_get_clean();
}

/** The hooks. Plugin::boot() calls this while the module runs. */
function osa_na_register() {
	add_action( 'transition_post_status', 'osa_na_on_publish', 10, 3 );
	add_action( 'added_post_meta', 'osa_na_on_mode_meta', 10, 3 );
	add_action( 'updated_post_meta', 'osa_na_on_mode_meta', 10, 3 );
	add_action( 'osa_na_digest', 'osa_na_run_digest' );
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once __DIR__ . '/newarrivals-cli.php'; // the manual trigger: `wp osa-growth new-arrivals`.
	}
}
