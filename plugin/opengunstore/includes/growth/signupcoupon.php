<?php
/**
 * Growth — Signup coupon module
 *
 * One single-use code per NEW subscriber (amount, minimum order and lifetime
 * are settings: FflCore\SignupCoupon), dead at the end of its last calendar day. It rides the welcome email (capture.php) because that path is
 * already once-per-contact and already only fires for first-time addresses —
 * bolting a second "have we done this yet?" mechanism onto signup would give
 * the two a chance to disagree.
 *
 * Why a code per person rather than one shared code: ~55% of this shop's
 * traffic comes from Reddit, and a shared code posted in a thread is a
 * permanent $20 discount for everyone who reads it. Each code here is capped
 * at one use AND restricted to the address that earned it, so a reposted code
 * is worth nothing to the person who reposts it.
 *
 * The copy never states terms of its own. Every number the subscriber reads —
 * amount, minimum, deadline — is read back off the saved WC_Coupon, the same
 * discipline newarrivals.php adopted after a promo announced "full collection"
 * while nine pieces were silently excluded at checkout.
 *
 * Function prefix: osa_signupcoupon_*.
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'OSA_SIGNUP_COUPON_AMOUNT' ) ) {
	define( 'OSA_SIGNUP_COUPON_AMOUNT', 0.0 ); // fixed_cart dollars off; 0 = no offer until the store sets one.
}
if ( ! defined( 'OSA_SIGNUP_COUPON_MINIMUM' ) ) {
	define( 'OSA_SIGNUP_COUPON_MINIMUM', 0.0 ); // cart subtotal floor.
}
if ( ! defined( 'OSA_SIGNUP_COUPON_DAYS' ) ) {
	define( 'OSA_SIGNUP_COUPON_DAYS', 3 ); // calendar days, counting the day it was issued.
}
if ( ! defined( 'OSA_SIGNUP_COUPON_LENGTH' ) ) {
	define( 'OSA_SIGNUP_COUPON_LENGTH', 8 );
}
/**
 * No I, L, O, 0 or 1. These codes get read off a phone screen and typed into a
 * checkout field by hand; the same confusion that makes serial numbers come
 * back wrong from the counter would land here as "my code doesn't work".
 */
if ( ! defined( 'OSA_SIGNUP_COUPON_ALPHABET' ) ) {
	define( 'OSA_SIGNUP_COUPON_ALPHABET', 'ABCDEFGHJKMNPQRSTUVWXYZ23456789' );
}
/** Spent codes are kept for the books; unspent ones are swept this long after they die. */
if ( ! defined( 'OSA_SIGNUP_COUPON_KEEP_DAYS' ) ) {
	define( 'OSA_SIGNUP_COUPON_KEEP_DAYS', 30 );
}

const OSA_SIGNUP_COUPON_META_EMAIL    = '_osa_signup_email';
const OSA_SIGNUP_COUPON_META_MAILBOX     = '_osa_signup_email_key';
const OSA_SIGNUP_COUPON_META_ISSUED   = '_osa_signup_issued';
const OSA_SIGNUP_COUPON_META_REMINDED = '_osa_signup_reminded';
const OSA_SIGNUP_COUPON_EXCL_OPTION   = 'osa_signup_coupon_excluded';

/* -------------------------------------------------------------------------
 * 1) Configuration. One resolved array, so the form copy, the email and the
 *    saved coupon cannot drift apart — they all read this.
 * ---------------------------------------------------------------------- */
function osa_signupcoupon_config() {
	$config = array(
		'enabled'  => true,
		'amount'   => (float) OSA_SIGNUP_COUPON_AMOUNT,
		'minimum'  => (float) OSA_SIGNUP_COUPON_MINIMUM,
		'days'     => (int) OSA_SIGNUP_COUPON_DAYS,
		'excluded' => osa_signupcoupon_excluded_ids(),
	);
	$config = apply_filters( 'osa_signup_coupon_config', $config );

	$config['amount']   = max( 0, (float) $config['amount'] );
	$config['minimum']  = max( 0, (float) $config['minimum'] );
	$config['days']     = max( 1, (int) $config['days'] );
	$config['excluded'] = array_values( array_unique( array_map( 'absint', (array) $config['excluded'] ) ) );

	return $config;
}

/**
 * Live when WooCommerce can actually mint a coupon. Everything user-facing —
 * the offer in the slide-in, the panel in the welcome email — is gated on this
 * so switching the module off silently reverts the copy instead of leaving the
 * site advertising a code nothing issues.
 */
function osa_signupcoupon_enabled() {
	$config = osa_signupcoupon_config();
	return ! empty( $config['enabled'] )
		&& $config['amount'] > 0
		&& class_exists( 'WC_Coupon' )
		&& function_exists( 'wc_get_coupon_id_by_code' );
}

/**
 * Products the coupon refuses.
 *
 * Consignment guns are the reason this exists: the shop only books a
 * commission on them, so a flat $20 comes off a much thinner margin than it
 * does on owned stock. There is no consignment flag on the Woo side of the
 * fence — it lives on the POS Serial No record — so this is a list someone
 * maintains, and `wp osa-growth signup-coupon status` nags when it goes stale.
 * A hard-coded list is exactly how the JULY4 exclusions rotted; the option and
 * the filter both exist so it can be repointed without a deploy.
 */
function osa_signupcoupon_excluded_ids() {
	$stored = get_option( OSA_SIGNUP_COUPON_EXCL_OPTION, array() );
	$ids    = isset( $stored['ids'] ) ? (array) $stored['ids'] : (array) $stored;
	$ids    = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );

	return array_values( array_unique( array_map( 'absint', (array) apply_filters( 'osa_signup_coupon_excluded_ids', $ids ) ) ) );
}

/** When the exclusion list was last confirmed — surfaced by the CLI, not enforced. */
function osa_signupcoupon_exclusions_updated() {
	$stored = get_option( OSA_SIGNUP_COUPON_EXCL_OPTION, array() );
	return isset( $stored['updated'] ) ? (int) $stored['updated'] : 0;
}

function osa_signupcoupon_set_exclusions( $ids ) {
	$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
	update_option(
		OSA_SIGNUP_COUPON_EXCL_OPTION,
		array( 'ids' => $ids, 'updated' => time() ),
		false
	);
	return $ids;
}

/* -------------------------------------------------------------------------
 * 2) Issuing.
 * ---------------------------------------------------------------------- */
/**
 * Mints (or re-finds) this address's code.
 *
 * Idempotent by lookup, not by trust: capture.php's `welcomed` tag already
 * stops a second welcome email, but a retried cron or a hand-run CLI must not
 * be able to hand one person two live codes.
 *
 * @return array|null Coupon info (see osa_signupcoupon_info) or null when
 *                    nothing was issued. Callers must treat null as "send the
 *                    email without an offer", never as a reason not to send.
 */
function osa_signupcoupon_issue( $email ) {
	return osa_signupcoupon_issue_result( $email )['coupon'];
}

/**
 * osa_signupcoupon_issue(), saying why when there is no coupon (the POS's
 * signup-coupon route reports it).
 *
 * @return array{coupon:array|null,reason:string} reason '' with a coupon, else
 *         invalid_email | disabled | no_amount | unavailable | already_issued | failed.
 */
function osa_signupcoupon_issue_result( $email ) {
	$none  = function ( $reason ) {
		return array( 'coupon' => null, 'reason' => $reason );
	};
	$email = sanitize_email( (string) $email );
	if ( ! $email || ! is_email( $email ) ) {
		return $none( 'invalid_email' );
	}
	if ( ! osa_signupcoupon_enabled() ) {
		$config = osa_signupcoupon_config();
		return $none( empty( $config['enabled'] ) ? 'disabled' : ( $config['amount'] > 0 ? 'unavailable' : 'no_amount' ) );
	}

	$existing = osa_signupcoupon_find_for( $email );
	if ( $existing ) {
		// Already has one. Hand back the live one; a dead one is not reissued,
		// because the offer is for signing up and they already did.
		return $existing['expired'] ? $none( 'already_issued' ) : array( 'coupon' => $existing, 'reason' => '' );
	}
	// The same mailbox under another spelling (me+2@, m.e@gmail.com) already
	// took the offer.
	$mailbox = osa_signupcoupon_mailbox( $email );
	osa_signupcoupon_backfill_mailboxes();
	$taken   = get_posts( array(
		'post_type'   => 'shop_coupon',
		'post_status' => array( 'publish', 'draft', 'pending' ),
		'numberposts' => 1,
		'fields'      => 'ids',
		'meta_query'  => array( array( 'key' => OSA_SIGNUP_COUPON_META_MAILBOX, 'value' => $mailbox ) ), // phpcs:ignore WordPress.DB.SlowDBQuery -- one lookup per new subscriber.
	) );
	if ( $taken ) {
		return $none( 'already_issued' );
	}

	$config = osa_signupcoupon_config();
	$code   = osa_signupcoupon_code();
	if ( ! $code ) {
		osa_signupcoupon_log( 'could not find a free coupon code for ' . $email );
		return $none( 'failed' );
	}

	try {
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( $config['amount'] );
		$coupon->set_minimum_amount( $config['minimum'] );
		$coupon->set_individual_use( true );
		$coupon->set_usage_limit( 1 );
		$coupon->set_usage_limit_per_user( 1 );
		// The half of the anti-resale story that survives the code being posted
		// publicly: WC_Discounts checks this against the billing address.
		$coupon->set_email_restrictions( array( $email ) );
		if ( $config['excluded'] ) {
			$coupon->set_excluded_product_ids( $config['excluded'] );
		}
		$coupon->set_date_expires( osa_signupcoupon_expiry_ts( $config['days'] ) );
		$coupon->set_description( sprintf(
			'Signup gift for %s — issued %s by osa-growth. Single use, restricted to that address.',
			$email,
			wp_date( 'Y-m-d H:i T' )
		) );
		$id = $coupon->save();
	} catch ( \Throwable $e ) {
		osa_signupcoupon_log( 'coupon creation failed for ' . $email . ': ' . get_class( $e ) . ' ' . $e->getMessage() );
		return $none( 'failed' );
	}

	if ( ! $id ) {
		osa_signupcoupon_log( 'coupon creation returned no id for ' . $email );
		return $none( 'failed' );
	}

	update_post_meta( $id, OSA_SIGNUP_COUPON_META_EMAIL, $email );
	update_post_meta( $id, OSA_SIGNUP_COUPON_META_MAILBOX, $mailbox );
	update_post_meta( $id, OSA_SIGNUP_COUPON_META_ISSUED, time() );

	$info = osa_signupcoupon_info( $code );
	return $info ? array( 'coupon' => $info, 'reason' => '' ) : $none( 'failed' );
}

/**
 * Coupons issued before the mailbox was recorded get it now, once, from the
 * address they were issued to: without it someone who already took the offer
 * could take it again under another spelling.
 */
function osa_signupcoupon_backfill_mailboxes() {
	if ( get_option( 'osa_signup_coupon_mailboxes' ) ) {
		return;
	}
	$ids = get_posts( array(
		'post_type'   => 'shop_coupon',
		'post_status' => 'any',
		'numberposts' => -1,
		'fields'      => 'ids',
		'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- runs once.
			array( 'key' => OSA_SIGNUP_COUPON_META_EMAIL, 'compare' => 'EXISTS' ),
			array( 'key' => OSA_SIGNUP_COUPON_META_MAILBOX, 'compare' => 'NOT EXISTS' ),
		),
	) );
	foreach ( $ids as $id ) {
		update_post_meta( $id, OSA_SIGNUP_COUPON_META_MAILBOX, osa_signupcoupon_mailbox( get_post_meta( $id, OSA_SIGNUP_COUPON_META_EMAIL, true ) ) );
	}
	update_option( 'osa_signup_coupon_mailboxes', 1, false );
}

/**
 * The mailbox an address delivers to: lower case, without a +tag, and for
 * Gmail without the dots it ignores. Only for telling two spellings of one
 * mailbox apart; mail is always sent to the address as typed.
 */
function osa_signupcoupon_mailbox( $email ) {
	$email = strtolower( trim( (string) $email ) );
	$at    = strrpos( $email, '@' );
	if ( false === $at ) {
		return $email;
	}
	$local  = explode( '+', substr( $email, 0, $at ), 2 )[0];
	$domain = substr( $email, $at + 1 );
	if ( 'googlemail.com' === $domain ) {
		$domain = 'gmail.com';
	}
	if ( 'gmail.com' === $domain ) {
		$local = str_replace( '.', '', $local );
	}
	return $local . '@' . $domain;
}

/**
 * The end of the Nth calendar day, counting today as the first.
 *
 * WC_Discounts::validate_coupon_expiry_date() is `time() > timestamp`, so the
 * coupon dies AT the stored moment: midnight opening day N+1 is the last
 * instant of day N. Built in the shop's timezone because that is the clock the
 * customer is reading the deadline on.
 */
function osa_signupcoupon_expiry_ts( $days ) {
	$days = max( 1, (int) $days );
	try {
		$midnight = new DateTimeImmutable( 'today', wp_timezone() );
	} catch ( \Throwable $e ) {
		return time() + $days * DAY_IN_SECONDS;
	}
	return $midnight->modify( '+' . $days . ' days' )->getTimestamp();
}

/**
 * A code no one has to squint at. random_int is the CSPRNG on purpose: a
 * guessable code is a $20 hole that does not need an email address.
 */
function osa_signupcoupon_code() {
	$alphabet = OSA_SIGNUP_COUPON_ALPHABET;
	$max      = strlen( $alphabet ) - 1;
	$length   = max( 6, (int) OSA_SIGNUP_COUPON_LENGTH );

	for ( $attempt = 0; $attempt < 8; $attempt++ ) {
		$code = '';
		try {
			for ( $i = 0; $i < $length; $i++ ) {
				$code .= $alphabet[ random_int( 0, $max ) ];
			}
		} catch ( \Throwable $e ) {
			osa_signupcoupon_log( 'random_int failed: ' . $e->getMessage() );
			return null;
		}
		if ( ! wc_get_coupon_id_by_code( $code ) ) {
			return $code;
		}
	}
	return null;
}

/** This address's coupon, live or dead, or null. */
function osa_signupcoupon_find_for( $email ) {
	$email = sanitize_email( (string) $email );
	if ( ! $email ) {
		return null;
	}
	$ids = get_posts( array(
		'post_type'        => 'shop_coupon',
		'post_status'      => array( 'publish', 'draft', 'pending' ),
		'numberposts'      => 1,
		'fields'           => 'ids',
		'orderby'          => 'ID',
		'order'            => 'DESC',
		'suppress_filters' => false,
		'meta_query'       => array(
			array(
				'key'   => OSA_SIGNUP_COUPON_META_EMAIL,
				'value' => $email,
			),
		),
	) );
	if ( ! $ids ) {
		return null;
	}
	return osa_signupcoupon_info( get_post_field( 'post_title', $ids[0] ) );
}

/**
 * Read a coupon back. Delegates to newarrivals.php, which already does exactly
 * this and is always loaded beside us; the local fallback is there so this
 * module still functions if that one is ever pulled out.
 */
function osa_signupcoupon_info( $code ) {
	if ( function_exists( 'osa_na_coupon_info' ) ) {
		$info = osa_na_coupon_info( $code );
		if ( $info ) {
			$info['used'] = osa_signupcoupon_usage_count( $info['id'] );
		}
		return $info;
	}

	$code = trim( (string) $code );
	if ( '' === $code || ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
		return null;
	}
	$id = wc_get_coupon_id_by_code( $code );
	if ( ! $id ) {
		return null;
	}
	try {
		$coupon = new WC_Coupon( $id );
	} catch ( \Throwable $e ) {
		return null;
	}
	$expires = $coupon->get_date_expires();
	$amount  = (float) $coupon->get_amount();

	return array(
		'code'     => $coupon->get_code(),
		'display'  => strtoupper( $coupon->get_code() ),
		'id'       => $id,
		'type'     => $coupon->get_discount_type(),
		'amount'   => $amount,
		'label'    => '$' . number_format( $amount, ( floor( $amount ) === $amount ) ? 0 : 2 ) . ' off',
		'expires'  => $expires ? $expires->getTimestamp() : 0,
		'expired'  => $expires && time() > $expires->getTimestamp(),
		'minimum'  => (float) $coupon->get_minimum_amount(),
		'excluded' => array_map( 'intval', $coupon->get_excluded_product_ids() ),
		'used'     => (int) $coupon->get_usage_count(),
	);
}

function osa_signupcoupon_usage_count( $id ) {
	try {
		$coupon = new WC_Coupon( $id );
		return (int) $coupon->get_usage_count();
	} catch ( \Throwable $e ) {
		return 0;
	}
}

/* -------------------------------------------------------------------------
 * 3) The panel that goes in the welcome email.
 *
 *    Deliberately not newarrivals.php's osa_na_coupon_html(): that one sells a
 *    time-limited promo to a list, this one hands one person their own code
 *    and has to carry the two things a personal code needs and a promo does
 *    not — that it only works from this address, and what it will not discount.
 * ---------------------------------------------------------------------- */
function osa_signupcoupon_email_html( $coupon ) {
	if ( ! $coupon || empty( $coupon['display'] ) ) {
		return '';
	}

	// The stored moment is midnight opening the day AFTER the last usable one,
	// so the date a customer must read is one second earlier. Printing the
	// stored date would sell them a day they do not have.
	$deadline = $coupon['expires'] ? wp_date( 'l, F j', $coupon['expires'] - 1 ) : '';
	$minimum  = ( $coupon['minimum'] > 0 )
		? sprintf( 'Valid on orders over $%s.', number_format( $coupon['minimum'], 0 ) )
		: '';
	// The JULY4 lesson: an exclusion the copy does not mention is a support
	// ticket at checkout. It says the shape of the exclusion, not 31 SKUs.
	$excluded = ! empty( $coupon['excluded'] )
		? ' A small number of consignment pieces are excluded.'
		: '';

	$terms = trim( $minimum . $excluded );

	ob_start();
	?>
		<tr><td align="center" style="padding:4px 32px 26px 32px;">
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:2px dashed #a67c2e; background:#fbf8f1;">
			<tr><td align="center" style="padding:20px 18px 18px 18px; font-family:Helvetica,Arial,sans-serif;">
				<div style="font-size:11px; letter-spacing:.22em; text-transform:uppercase; color:#a67c2e; padding-bottom:9px;">Your signup gift</div>
				<div style="font-size:23px; line-height:1.25; font-weight:bold; color:#1c1c1c; padding-bottom:12px;"><?php echo esc_html( $coupon['label'] ); ?> your first order</div>
				<div style="font-size:26px; line-height:1.1; font-weight:bold; letter-spacing:.08em; color:#1c1c1c; font-family:Courier,monospace; background:#ffffff; border:1px solid #e0dbcd; padding:12px 16px;"><?php echo esc_html( $coupon['display'] ); ?></div>
				<?php if ( $deadline ) : ?>
				<div style="font-size:14px; font-weight:bold; color:#8a2e2e; padding-top:12px;">Expires <?php echo esc_html( $deadline ); ?></div>
				<?php endif; ?>
				<?php if ( $terms ) : ?>
				<div style="font-size:12px; line-height:1.5; color:#6b6759; padding-top:8px;"><?php echo esc_html( $terms ); ?></div>
				<?php endif; ?>
				<div style="font-size:12px; line-height:1.5; color:#6b6759; padding-top:4px;">Single use, tied to this email address.</div>
			</td></tr></table>
		</td></tr>
	<?php
	return ob_get_clean();
}

/**
 * The one-line offer the signup forms advertise. Empty when the module is off,
 * which is what keeps the forms from promising a code nothing will mint.
 */
function osa_signupcoupon_offer_line() {
	if ( ! osa_signupcoupon_enabled() ) {
		return '';
	}
	$config = osa_signupcoupon_config();
	$amount = '$' . number_format( $config['amount'], ( floor( $config['amount'] ) === $config['amount'] ) ? 0 : 2 );
	$over   = $config['minimum'] > 0 ? ' over $' . number_format( $config['minimum'], 0 ) : '';

	return sprintf( '%s off your first order%s', $amount, $over );
}

/* -------------------------------------------------------------------------
 * 4) Housekeeping. One code per signup means the coupon list grows forever;
 *    spent codes stay (the books reference them), dead unspent ones go.
 * ---------------------------------------------------------------------- */
function osa_signupcoupon_schedule_cleanup() {
	if ( ! wp_next_scheduled( 'osa_signupcoupon_cleanup' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'osa_signupcoupon_cleanup' );
	}
}

/**
 * @param bool $dry_run When true nothing is deleted; the ids are just returned.
 * @return array Deleted (or deletable) coupon ids.
 */
function osa_signupcoupon_run_cleanup( $dry_run = false ) {
	$cutoff = time() - ( max( 1, (int) OSA_SIGNUP_COUPON_KEEP_DAYS ) * DAY_IN_SECONDS );
	$ids    = get_posts( array(
		'post_type'        => 'shop_coupon',
		'post_status'      => 'any',
		'numberposts'      => 200,
		'fields'           => 'ids',
		'suppress_filters' => false,
		'meta_query'       => array(
			array(
				'key'     => OSA_SIGNUP_COUPON_META_ISSUED,
				'value'   => $cutoff,
				'compare' => '<',
				'type'    => 'NUMERIC',
			),
		),
	) );

	$deleted = array();
	foreach ( $ids as $id ) {
		try {
			$coupon = new WC_Coupon( $id );
		} catch ( \Throwable $e ) {
			continue;
		}
		// Redeemed codes are evidence for an order that exists. Never sweep them.
		if ( $coupon->get_usage_count() > 0 ) {
			continue;
		}
		$expires = $coupon->get_date_expires();
		if ( ! $expires || time() <= $expires->getTimestamp() ) {
			continue;
		}
		$deleted[] = $id;
		if ( ! $dry_run ) {
			wp_delete_post( $id, true );
		}
	}

	if ( $deleted && ! $dry_run ) {
		osa_signupcoupon_log( sprintf( 'swept %d expired unused signup coupon(s)', count( $deleted ) ), true );
	}
	return $deleted;
}

/* -------------------------------------------------------------------------
 * 5) Last-day reminder. 15 of the first 33 codes died unread, so the day a
 *    code enters its final 24 hours its owner hears about it — once.
 * ---------------------------------------------------------------------- */
function osa_signupcoupon_schedule_reminder() {
	// Part of the welcome: once the POS sends that, the POS reminds too.
	if ( ! osa_pos_site_sends( 'welcome' ) ) {
		if ( wp_next_scheduled( 'osa_signupcoupon_reminder' ) ) {
			wp_clear_scheduled_hook( 'osa_signupcoupon_reminder' );
		}
		return;
	}
	if ( ! wp_next_scheduled( 'osa_signupcoupon_reminder' ) ) {
		wp_schedule_event( time() + 2 * HOUR_IN_SECONDS, 'daily', 'osa_signupcoupon_reminder' );
	}
}

/**
 * One daily run over a sliding [now, now+24h] expiry window puts each code in
 * exactly one run; the REMINDED meta is the belt to that brace, so a hand-run
 * `wp cron event run` the same day cannot double-send. A failed send leaves no
 * mark and may retry within the same day's window — by the next run the code
 * is already dead, which is the correct give-up.
 *
 * @param bool $dry_run List what would be sent; send nothing, mark nothing.
 * @return array<int,array<string,string>> One row per candidate: code, email, action.
 */
function osa_signupcoupon_run_reminder( $dry_run = false ) {
	$out = array();
	if ( ! osa_signupcoupon_enabled() || ! osa_pos_site_sends( 'welcome' ) ) {
		return $out;
	}

	$now = time();
	$ids = get_posts( array(
		'post_type'        => 'shop_coupon',
		'post_status'      => 'any',
		'numberposts'      => 100,
		'fields'           => 'ids',
		'suppress_filters' => false,
		'meta_query'       => array(
			array( 'key' => OSA_SIGNUP_COUPON_META_ISSUED, 'compare' => 'EXISTS' ),
			array( 'key' => OSA_SIGNUP_COUPON_META_REMINDED, 'compare' => 'NOT EXISTS' ),
			array(
				'key'     => 'date_expires',
				'value'   => array( $now, $now + DAY_IN_SECONDS ),
				'compare' => 'BETWEEN',
				'type'    => 'NUMERIC',
			),
		),
	) );

	foreach ( $ids as $id ) {
		$info = osa_signupcoupon_info( get_post_field( 'post_title', $id ) );
		if ( ! $info || $info['used'] > 0 || $info['expired'] ) {
			continue;
		}
		$email = sanitize_email( (string) get_post_meta( $id, OSA_SIGNUP_COUPON_META_EMAIL, true ) );
		if ( ! $email || ! is_email( $email ) ) {
			continue;
		}
		// The unsubscribe link needs a contact, and a suppressed contact must
		// not be mailed at all — the same line the welcome path draws.
		if ( ! function_exists( 'FluentCrmApi' ) ) {
			continue;
		}
		$contact = FluentCrmApi( 'contacts' )->getContact( $email );
		if ( ! $contact || in_array( $contact->status, array( 'unsubscribed', 'bounced', 'complained', 'spammed' ), true ) ) {
			$out[] = array( 'code' => $info['display'], 'email' => $email, 'action' => 'skipped (no contact / suppressed)' );
			continue;
		}

		if ( $dry_run ) {
			$out[] = array( 'code' => $info['display'], 'email' => $email, 'action' => 'would send' );
			continue;
		}

		// Deadline copy reads expires−1s: the stored moment is midnight opening
		// the day after the last usable one.
		$deadline = wp_date( 'l, F j', $info['expires'] - 1 );
		$subject  = sprintf( 'Your %s code expires %s', $info['label'], $deadline );
		$headers  = \FflCore\Growth\Brand::headers();

		$sent = wp_mail( $email, $subject, osa_signupcoupon_reminder_html( $contact, $info ), $headers );
		if ( $sent ) {
			update_post_meta( $id, OSA_SIGNUP_COUPON_META_REMINDED, time() );
			$out[] = array( 'code' => $info['display'], 'email' => $email, 'action' => 'sent' );
		} else {
			osa_signupcoupon_log( 'reminder send failed for ' . $email . ' (code ' . $info['display'] . ')' );
			$out[] = array( 'code' => $info['display'], 'email' => $email, 'action' => 'send FAILED' );
		}
	}

	return $out;
}

/**
 * Same shell as the welcome email so the two read as one conversation; the
 * coupon panel is the shared osa_signupcoupon_email_html() so the terms the
 * subscriber re-reads here are read back off the same saved WC_Coupon.
 */
function osa_signupcoupon_reminder_html( $contact, $coupon ) {
	$hi       = ( $contact && ! empty( $contact->first_name ) ) ? ', ' . esc_html( $contact->first_name ) : '';
	$shop     = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : '';
	$shop     = esc_url( $shop ? $shop : home_url( '/' ) );
	$sales    = \FflCore\Growth\Brand::reply_to();
	$addr     = \FflCore\Growth\Brand::field( 'address' );
	$deadline = $coupon['expires'] ? wp_date( 'l, F j', $coupon['expires'] - 1 ) : '';
	$unsub    = esc_url( function_exists( 'osa_capture_unsub_url' ) ? osa_capture_unsub_url( $contact ) : site_url( '/' ) );

	ob_start();
	?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Your code is about to expire</title>
</head>
<body style="margin:0; padding:0; background:#e9e7e2; -webkit-text-size-adjust:100%;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#e9e7e2;">
<tr><td align="center" style="padding:24px 12px;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px; background:#ffffff; border:1px solid #d8d5cd;">

		<tr><td align="center" style="background:#1c1c1c; padding:26px 24px;">
			<?php echo \FflCore\Growth\Brand::logo_html() . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?>
		</td></tr>
		<tr><td style="height:4px; background:#a67c2e; line-height:4px; font-size:0;">&nbsp;</td></tr>

		<tr><td style="padding:34px 32px 8px 32px; font-family:Georgia,'Times New Roman',serif; color:#26241f;">
			<p style="margin:0 0 6px 0; font-family:Helvetica,Arial,sans-serif; font-size:11px; letter-spacing:.22em; text-transform:uppercase; color:#a67c2e;">Last call</p>
			<p style="margin:0 0 18px 0; font-size:26px; line-height:1.2; font-weight:bold; color:#1c1c1c;">Your signup gift is about to expire.</p>
			<p style="margin:0 0 16px 0; font-family:Helvetica,Arial,sans-serif; font-size:16px; line-height:1.6; color:#3a382f;">
				Quick heads-up<?php echo $hi; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?> &mdash; the code we sent when you joined is good
				<strong>through <?php echo esc_html( $deadline ); ?></strong>, then it&rsquo;s gone for good.
				<?php echo \FflCore\Growth\Copy::html( 'reminder_text' ); // phpcs:ignore WordPress.Security.EscapeOutput -- kses'd inside. ?>
			</p>
		</td></tr>

<?php echo osa_signupcoupon_email_html( $coupon ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?>

		<tr><td align="center" style="padding:8px 32px 30px 32px;">
			<table role="presentation" cellpadding="0" cellspacing="0"><tr>
			<td align="center" style="background:#a67c2e;">
				<a href="<?php echo $shop; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?>" target="_blank"
				   style="display:inline-block; padding:15px 34px; font-family:Helvetica,Arial,sans-serif; font-size:16px; font-weight:bold; letter-spacing:.04em; color:#ffffff; text-decoration:none; text-transform:uppercase;">
					<?php echo \FflCore\Growth\Copy::html( 'shop_button' ); // phpcs:ignore WordPress.Security.EscapeOutput -- kses'd inside. ?>
				</a>
			</td>
			</tr></table>
		</td></tr>

		<tr><td style="padding:0 32px 34px 32px; font-family:Helvetica,Arial,sans-serif;">
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid #e4e1d8;"><tr>
			<td style="padding-top:20px; font-size:14px; line-height:1.6; color:#6b6759;">
				<?php echo \FflCore\Growth\Copy::html( 'questions' ); // phpcs:ignore WordPress.Security.EscapeOutput -- kses'd inside. ?>
				<a href="mailto:<?php echo esc_attr( $sales ); ?>" style="color:#a67c2e; text-decoration:underline;"><?php echo esc_html( $sales ); ?></a>.
			</td>
			</tr></table>
		</td></tr>

		<tr><td style="background:#f4f2ec; padding:22px 32px; font-family:Helvetica,Arial,sans-serif; border-top:1px solid #d8d5cd;">
			<p style="margin:0 0 6px 0; font-size:13px; font-weight:bold; color:#3a382f;"><?php echo esc_html( \FflCore\Growth\Brand::name() ); ?></p>
			<p style="margin:0 0 10px 0; font-size:12px; line-height:1.5; color:#8a8676;"><?php echo esc_html( $addr ); ?></p>
			<p style="margin:0; font-size:12px; line-height:1.5; color:#a4a08f;">
				You&rsquo;re getting this because you signed up at <?php echo esc_html( \FflCore\Growth\Brand::host() ); ?>.
				<a href="<?php echo $unsub; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?>" style="color:#8a8676; text-decoration:underline;">Unsubscribe</a> anytime.
			</p>
		</td></tr>

	</table>
</td></tr>
</table>
</body>
</html>
	<?php
	return ob_get_clean();
}

function osa_signupcoupon_log( $message, $debug_only = false ) {
	if ( $debug_only && ! ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
		return;
	}
	error_log( '[osa-growth/signupcoupon] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

/** The hooks. Plugin::boot() calls this while the module runs. */
function osa_signupcoupon_register() {
	add_action( 'init', 'osa_signupcoupon_schedule_cleanup' );
	add_action( 'osa_signupcoupon_cleanup', 'osa_signupcoupon_run_cleanup' );
	add_action( 'init', 'osa_signupcoupon_schedule_reminder' );
	add_action( 'osa_signupcoupon_reminder', 'osa_signupcoupon_run_reminder' );
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once __DIR__ . '/signupcoupon-cli.php'; // `wp osa-growth signup-coupon`.
	}
}
