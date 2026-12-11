<?php
/**
 * Growth — Capture module
 *
 * Branded email capture -> FluentCRM (Newsletter list + interest tag) and the POS
 * (contact.subscribed / alert.requested events); without FluentCRM, the POS only
 * (osa_capture_to_pos()). Cache-safe
 * (honeypot, not a page-cached nonce). Three surfaces share one AJAX endpoint,
 * one stylesheet, and one delegated submit handler (`.osa-cap-form`):
 *   1. Scroll-triggered dismissible slide-in (mobile = bottom bar)  [src=slidein]
 *   2. Out-of-stock product pages — "notify me about the next one"  [src=oos]
 *   3. Footer signup band via [osa_capture_footer]                  [src=footer]
 * Plus the inline [osa_capture] shortcode                          [src=shortcode]
 *   4. Per-model "tell me when the next X lists" (modelalerts.php)   [src=model_alert]
 *
 * Function prefix: osa_capture_*.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! defined( 'OSA_CAPTURE_RATE_LIMIT' ) ) {
	define( 'OSA_CAPTURE_RATE_LIMIT', 6 ); // submissions per address per hour.
}
if ( ! defined( 'OSA_CAPTURE_NEW_PER_HOUR' ) ) {
	define( 'OSA_CAPTURE_NEW_PER_HOUR', 100 ); // first-time subscribers per hour, whole site.
}

/* ------------------------------------------------------------------ *
 * AJAX handler. The pages are page-cached, so a nonce printed into the
 * markup would be stale for every cached copy: the form fetches a fresh
 * one when it is submitted (data-nonce-url).
 * ------------------------------------------------------------------ */
function osa_capture_send_nonce() {
	nocache_headers();
	wp_send_json_success( array( 'nonce' => wp_create_nonce( 'osa_capture' ) ) );
}

/**
 * Nonce and per-address limit, for every form. Sends the JSON error and exits
 * when either refuses; nothing it refuses reaches FluentCRM.
 */
function osa_capture_guard() {
	$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified on the next line.
	if ( ! wp_verify_nonce( $nonce, 'osa_capture' ) ) {
		wp_send_json_error( array( 'msg' => 'Please reload the page and try again.' ), 403 );
	}
	if ( \FflCore\RateLimit::hit( 'capture', \FflCore\RateLimit::ip(), HOUR_IN_SECONDS ) > OSA_CAPTURE_RATE_LIMIT ) {
		wp_send_json_error( array( 'msg' => 'Too many requests — please try again later.' ), 429 );
	}
}

function osa_capture_handle() {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- osa_capture_guard() verifies it.
	// Honeypot: real users leave "company" empty; bots fill it.
	if ( ! empty( $_POST['company'] ) ) { wp_send_json_success( array( 'msg' => "You're on the list." ) ); }

	$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
	if ( ! $email || ! is_email( $email ) ) { wp_send_json_error( array( 'msg' => 'Please enter a valid email.' ), 400 ); }

	osa_capture_guard();

	$crm = function_exists( 'FluentCrmApi' );

	$src     = isset( $_POST['src'] ) ? sanitize_text_field( wp_unslash( $_POST['src'] ) ) : 'site';
	$product = isset( $_POST['product'] ) ? sanitize_text_field( wp_unslash( $_POST['product'] ) ) : '';
	$purl    = isset( $_POST['purl'] ) ? esc_url_raw( wp_unslash( $_POST['purl'] ) ) : '';
	$pid     = isset( $_POST['pid'] ) ? absint( $_POST['pid'] ) : 0;
	$is_oos  = ( 'oos' === $src );
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	// Model-alert forms add a hub check (modelalerts.php); anything it refuses
	// never reaches FluentCRM.
	$hub     = ( 'model_alert' === $src ) ? osa_ma_request_hub() : null;

	// Detect first-time subscribers (checked BEFORE createOrUpdate) so only they
	// get the welcome email — existing/returning contacts don't get re-welcomed.
	// Without FluentCRM: an address not seen here today (osa_capture_first_seen()).
	$is_new = $crm ? ! FluentCrmApi( 'contacts' )->getContact( $email ) : osa_capture_first_seen( $email );
	// Each new address costs a welcome email: a whole-site ceiling bounds what a
	// run of submissions from many connections can send.
	if ( $is_new && \FflCore\RateLimit::hit( 'capture_new', 'site', HOUR_IN_SECONDS ) > OSA_CAPTURE_NEW_PER_HOUR ) {
		if ( ! $crm ) {
			osa_capture_forget_seen( $email ); // refused: still new on the next try, as a contact never created is
		}
		wp_send_json_error( array( 'msg' => 'Signup temporarily unavailable — please try later.' ), 429 );
	}

	$source  = ( $is_oos && $product ) ? 'Back-in-stock: ' . $product : 'New Arrivals capture (' . $src . ')';
	if ( $hub ) {
		$source = 'Model alert: ' . $hub['slug'];
	}
	if ( ! $crm ) {
		osa_capture_to_pos( $email, $src, $source, $is_new, $hub, $product, $pid, $purl );
		return;
	}
	$contact = FluentCrmApi( 'contacts' )->createOrUpdate( array(
		'email'  => $email,
		'status' => 'subscribed',
		'source' => $source,
	) );
	if ( ! $contact ) { wp_send_json_error( array( 'msg' => 'Something went wrong — please try again.' ), 500 ); }

	$list = \FluentCrm\App\Models\Lists::where( 'slug', 'newsletter' )->first();
	if ( $list ) { $contact->attachLists( array( $list->id ) ); }

	// First-time subscriber → queue a one-time welcome email (WP-Cron, ~1 min out),
	// unless the store has the POS send it.
	if ( $is_new && osa_pos_site_sends( 'welcome' ) && ! wp_next_scheduled( 'osa_capture_welcome', array( $email ) ) ) {
		wp_schedule_single_event( time() + 45, 'osa_capture_welcome', array( $email ) );
	}

	// Same first-time line the welcome/coupon path draws; sent from this AJAX
	// request rather than the cron because only here do the visitor's _ga
	// cookies exist to tie the event into their GA4 session.
	if ( $is_new && ! $hub ) {
		osa_capture_send_ga4_signup( $src );
	}

	// Model alert: tagged for the hub only. Deliberately NOT given `new-arrivals`
	// — that tag is the full-digest audience, and these people asked about one
	// model. The manual new-arrivals send mails them when a match is listed.
	// Asking for an alert is subscribing (owner decision): the POS hears both.
	if ( $hub ) {
		osa_capture_emit_subscribed( $email, $source, array( osa_ma_tag_slug( $hub['slug'] ) ) );
		$fresh = osa_ma_tag_contact( $contact, $hub );
		// A returning subscriber adding a second alert is still a conversion.
		if ( $is_new || $fresh ) {
			osa_capture_send_ga4_signup( $src );
		}
		$msg = sprintf( "You're on the list — we'll email you when we list more %s.", $hub['label'] );
		if ( '' !== osa_capture_success_msg( $is_new, '' ) ) {
			$msg .= ' Your welcome code is on its way.';
		}
		wp_send_json_success( array( 'msg' => $msg ) );
	}

	if ( $is_oos ) {
		$tag = osa_capture_get_tag( 'back-in-stock', 'Back-in-Stock Waitlist' );
		if ( $tag ) { $contact->attachTags( array( $tag->id ) ); }
		// Best-effort: record which piece they asked about.
		if ( $product ) {
			try {
				if ( class_exists( '\FluentCrm\App\Models\SubscriberNote' ) ) {
					\FluentCrm\App\Models\SubscriberNote::create( array(
						'subscriber_id' => $contact->id,
						'type'          => 'note',
						'title'         => 'Back-in-stock request',
						// "(#id)" is the reliable marker the backinstock module matches on.
						'description'   => 'Asked about: ' . $product . ( $pid ? ' (#' . $pid . ')' : '' ) . ( $purl ? ' — ' . $purl : '' ),
					) );
				}
			} catch ( \Throwable $e ) { /* non-fatal */ }
		}
		// Dual-report to the POS (pos-events.php): the subscription, plus the
		// product-specific request when the form named a piece.
		osa_capture_emit_subscribed( $email, $source, $tag ? array( 'back-in-stock' ) : array() );
		if ( $product ) {
			osa_capture_emit_back_in_stock( $email, $product, $pid, $purl );
		}
		wp_send_json_success( array( 'msg' => osa_capture_success_msg( $is_new, "You're on the list — we'll alert you the moment a comparable piece lands." ) ) );
	}

	$tag = osa_capture_get_tag( 'new-arrivals', 'New Arrivals Interest' );
	if ( $tag ) { $contact->attachTags( array( $tag->id ) ); }
	osa_capture_emit_subscribed( $email, $source, $tag ? array( 'new-arrivals' ) : array() ); // POS dual-report (pos-events.php)
	wp_send_json_success( array( 'msg' => osa_capture_success_msg( $is_new, "You're on the list — first look at new arrivals is on its way." ) ) );
}

/**
 * A submission on a site without FluentCRM: the POS gets the same events, and
 * sends the welcome itself. The site cannot tell whether the POS will send a
 * code (the POS decides who is new), so no message promises one. Sends the JSON
 * response; an event that could not be queued is an error, never a "you're on
 * the list" for an address that went nowhere.
 *
 * @param array|null $hub The model-alert hub, or null.
 */
function osa_capture_to_pos( $email, $src, $source, $is_new, $hub, $product, $pid, $purl ) {
	$tags = $hub ? array( osa_ma_tag_slug( $hub['slug'] ) ) : array( ( 'oos' === $src ) ? 'back-in-stock' : 'new-arrivals' );
	if ( ! osa_capture_emit_subscribed( $email, $source, $tags ) ) {
		if ( $is_new ) {
			osa_capture_forget_seen( $email );
		}
		wp_send_json_error( array( 'msg' => 'Signup temporarily unavailable — please try later.' ), 503 );
	}
	if ( $is_new ) {
		osa_capture_send_ga4_signup( $src );
	}
	if ( $hub ) {
		osa_ma_emit_alert( $email, $hub );
		wp_send_json_success( array( 'msg' => sprintf( "You're on the list — we'll email you when we list more %s.", $hub['label'] ) ) );
	}
	if ( 'oos' === $src ) {
		if ( $product ) {
			osa_capture_emit_back_in_stock( $email, $product, $pid, $purl );
		}
		wp_send_json_success( array( 'msg' => "You're on the list — we'll alert you the moment a comparable piece lands." ) );
	}
	wp_send_json_success( array( 'msg' => "You're on the list — first look at new arrivals is on its way." ) );
}

/**
 * Without FluentCRM, "new" is an address this site has not seen today. Bounded:
 * one rate-limit row per address and day (a hash, never the address), which
 * WordPress's transient cleanup removes. Only the hourly ceiling on new
 * addresses and the GA4 signup event read it; the POS decides who gets a welcome.
 */
function osa_capture_first_seen( $email ) {
	return 1 === \FflCore\RateLimit::hit( 'capture_seen', strtolower( (string) $email ), DAY_IN_SECONDS );
}

/** Undo osa_capture_first_seen() for a submission that was refused. */
function osa_capture_forget_seen( $email ) {
	\FflCore\RateLimit::undo( 'capture_seen', strtolower( (string) $email ), DAY_IN_SECONDS );
}

/**
 * Dual-report a successful subscription to the POS, after FluentCRM took it.
 * Every successful submit reports (not only the first): the POS dedupes by state.
 * `$source` is the exact string FluentCRM got; `$tags` the slugs just attached.
 */
function osa_capture_emit_subscribed( $email, $source, array $tags ) {
	return osa_pos_emit( 'contact.subscribed', osa_pos_subscribed_payload( array(
		'email'    => $email,
		'source'   => $source,
		'tags'     => $tags,
		'page_url' => wp_get_referer(),
		'ip'       => osa_pos_client_ip(),
	) ) );
}

/**
 * Dual-report a back-in-stock request for a named piece. The site's own product
 * record wins over what the (public) form posted; an unknown id falls back to
 * the posted name/url and carries no product_id/sku.
 */
function osa_capture_emit_back_in_stock( $email, $name, $pid, $purl ) {
	$wc = ( $pid && function_exists( 'wc_get_product' ) ) ? wc_get_product( $pid ) : null;
	if ( $wc instanceof \WC_Product ) {
		$in = array(
			'product_id'   => $wc->get_id(),
			'sku'          => $wc->get_sku(),
			'product_name' => $wc->get_name(),
			'url'          => get_permalink( $wc->get_id() ),
		);
	} else {
		$in = array( 'product_name' => $name, 'url' => $purl );
	}
	osa_pos_emit( 'alert.requested', osa_pos_alert_payload( array_merge( $in, array( 'email' => $email, 'kind' => 'back_in_stock' ) ) ) );
}

/**
 * Only a first-time address earns a code, so only a first-time address is told
 * about one. Someone re-submitting an address that already subscribed gets the
 * plain confirmation — promising them a code the welcome path will not mint
 * (it is gated on the same $is_new) is how you manufacture a support ticket.
 */
function osa_capture_success_msg( $is_new, $fallback ) {
	// Nor when the POS sends the welcome: it decides who is new and who gets a code.
	if ( ! $is_new || ! osa_pos_site_sends( 'welcome' ) || ! function_exists( 'osa_signupcoupon_enabled' ) || ! osa_signupcoupon_enabled() ) {
		return $fallback;
	}
	$config = osa_signupcoupon_config();
	return sprintf(
		"You're on the list — your $%s code is on its way to your inbox.",
		number_format( $config['amount'], ( floor( $config['amount'] ) === $config['amount'] ) ? 0 : 2 )
	);
}

/**
 * Params for the `newsletter_signup` Measurement Protocol event.
 *
 * Kept separate and free of side effects so selfcheck.php can assert the one
 * thing that actually went wrong here: `source`, `medium` and `campaign` are
 * GA4's reserved traffic-source params, and putting the form name in `source`
 * told GA4 the visitor had arrived from "slidein"/"oos"/"footer", replacing the
 * google / reddit / direct they really came from (131 sessions over 90 days
 * landed under Unassigned). Which form drove the signup is `method`, which
 * carries no attribution meaning.
 *
 * @param string $src        Capture form the signup came from (slidein|oos|footer|site).
 * @param string $session_id GA4 session id, or '' when the cookie was unreadable.
 * @return array<string,mixed>
 */
function osa_capture_ga4_signup_params( $src, $session_id = '' ) {
	$params = array(
		'method'               => (string) $src,
		'engagement_time_msec' => 100,
	);
	if ( '' !== (string) $session_id ) {
		$params['session_id'] = (string) $session_id;
	}
	return $params;
}

/* ------------------------------------------------------------------ *
 * GA4 `newsletter_signup` (Measurement Protocol, via analytics.php).
 * ------------------------------------------------------------------ */
function osa_capture_send_ga4_signup( $src ) {
	if ( ! \FflCore\Plugin::runs( 'ga4' ) || ! function_exists( 'osa_ga4_post_mp' ) || ! function_exists( 'osa_ga4_api_secret' ) || '' === osa_ga4_api_secret() ) {
		return;
	}

	$client_id = '';
	if ( ! empty( $_COOKIE['_ga'] ) ) {
		$parts = explode( '.', sanitize_text_field( wp_unslash( $_COOKIE['_ga'] ) ) );
		if ( count( $parts ) >= 4 ) {
			$client_id = $parts[2] . '.' . $parts[3];
		}
	}
	if ( '' === $client_id ) {
		/*
		 * No GA cookie means GA4 has never seen this visitor, so a minted client_id
		 * opens a brand-new session with no traffic source — the same "Unassigned"
		 * pollution the `method` change below removes. FluentCRM holds the
		 * authoritative signup record (with its own source string), so drop the GA4
		 * event rather than fabricate a session to carry it.
		 */
		return;
	}

	$session_id = '';
	if ( function_exists( 'osa_ga4_session_cookie_name' ) && function_exists( 'osa_ga4_parse_session_id' ) ) {
		$sc = osa_ga4_session_cookie_name();
		if ( ! empty( $_COOKIE[ $sc ] ) ) {
			$session_id = osa_ga4_parse_session_id( sanitize_text_field( wp_unslash( $_COOKIE[ $sc ] ) ) );
		}
	}

	$params = osa_capture_ga4_signup_params( $src, $session_id );

	$resp = osa_ga4_post_mp(
		array(
			'client_id' => $client_id,
			'events'    => array(
				array(
					'name'   => 'newsletter_signup',
					'params' => $params,
				),
			),
		),
		false
	);

	if ( is_wp_error( $resp ) ) {
		error_log( '[osa-growth/capture] GA4 newsletter_signup send failed: ' . $resp->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}

function osa_capture_get_tag( $slug, $title ) {
	$tag = osa_capture_find_tag( $slug );
	if ( ! $tag ) { $tag = \FluentCrm\App\Models\Tag::create( array( 'slug' => $slug, 'title' => $title ) ); }
	return $tag;
}

/** Read-only sibling: for paths that must not conjure a tag (e.g. sending). */
function osa_capture_find_tag( $slug ) {
	return \FluentCrm\App\Models\Tag::where( 'slug', $slug )->first();
}

/* ------------------------------------------------------------------ *
 * Welcome email — sent once to each first-time subscriber (WP-Cron).
 * FluentCRM's free tier can't fire a funnel on "list/tag applied"
 * (those triggers are Pro/FluentCampaign), so we send it ourselves.
 * ------------------------------------------------------------------ */
function osa_capture_send_welcome( $email ) {
	// Also stops a welcome queued before the store switched it to the POS.
	if ( ! osa_pos_site_sends( 'welcome' ) || ! is_email( $email ) ) { return; }
	$contact = FluentCrmApi( 'contacts' )->getContact( $email );
	if ( ! $contact ) { return; }
	if ( in_array( $contact->status, array( 'unsubscribed', 'bounced', 'complained', 'spammed' ), true ) ) { return; }
	// Idempotent — never welcome the same contact twice.
	if ( $contact->tags && $contact->tags->pluck( 'slug' )->contains( 'welcomed' ) ) { return; }

	// The signup gift. Minted here rather than at submit time so a bot that
	// hammers the endpoint burns nothing: this runs once, for an address that
	// reached the welcome path. A failure to mint is not a reason to withhold
	// the welcome — the subscriber still gets the email, just without an offer
	// in it, and the copy adapts.
	$coupon = function_exists( 'osa_signupcoupon_issue' ) ? osa_signupcoupon_issue( $email ) : null;

	$subject = $coupon
		? sprintf( 'Welcome to %s — %s inside', \FflCore\Growth\Brand::name(), $coupon['label'] )
		: sprintf( 'Welcome to %s — first look starts now', \FflCore\Growth\Brand::name() );
	$body    = osa_capture_welcome_html( $contact, $coupon );
	$headers = \FflCore\Growth\Brand::headers();
	$sent = wp_mail( $email, $subject, $body, $headers );
	if ( $sent ) {
		$tag = osa_capture_get_tag( 'welcomed', 'Welcomed' );
		if ( $tag ) { $contact->attachTags( array( $tag->id ) ); }
	}
}

/** FluentCRM one-click unsubscribe URL (built manually — smartcodes don't render outside email context). */
function osa_capture_unsub_url( $contact ) {
	$unsub = site_url( '/' );
	if ( $contact && function_exists( 'fluentCrmGetContactManagedHash' ) ) {
		$unsub = add_query_arg(
			array( 'fluentcrm' => 1, 'route' => 'unsubscribe', 'secure_hash' => fluentCrmGetContactManagedHash( $contact->id ) ),
			site_url( '/' )
		);
	}
	return $unsub;
}

function osa_capture_welcome_html( $contact, $coupon = null ) {
	$hi    = ( $contact && ! empty( $contact->first_name ) ) ? ', ' . esc_html( $contact->first_name ) : '';
	$shop  = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : '';
	$shop  = esc_url( $shop ? $shop : home_url( '/' ) );
	$sales = \FflCore\Growth\Brand::reply_to();
	$addr  = \FflCore\Growth\Brand::field( 'address' );
	$store = esc_html( \FflCore\Growth\Brand::name() );

	$unsub = esc_url( osa_capture_unsub_url( $contact ) );

	ob_start();
	?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Welcome to <?php echo $store; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above. ?></title>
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
			<p style="margin:0 0 6px 0; font-family:Helvetica,Arial,sans-serif; font-size:11px; letter-spacing:.22em; text-transform:uppercase; color:#a67c2e;">You're on the list</p>
			<p style="margin:0 0 18px 0; font-size:26px; line-height:1.2; font-weight:bold; color:#1c1c1c;">First look. First dibs.</p>
			<p style="margin:0 0 16px 0; font-family:Helvetica,Arial,sans-serif; font-size:16px; line-height:1.6; color:#3a382f;">
				Thanks for joining us<?php echo $hi; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above. ?>. <?php echo \FflCore\Growth\Copy::html( 'welcome_intro', array( '{store}' => $store ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- kses'd inside, $store escaped above. ?>
			</p>
			<p style="margin:0 0 24px 0; font-family:Helvetica,Arial,sans-serif; font-size:16px; line-height:1.6; color:#3a382f;">
				<?php echo \FflCore\Growth\Copy::html( 'welcome_more', array( '{store}' => $store ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- kses'd inside, $store escaped above. ?>
			</p>
		</td></tr>

<?php echo $coupon && function_exists( 'osa_signupcoupon_email_html' ) ? osa_signupcoupon_email_html( $coupon ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?>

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
			<p style="margin:0 0 6px 0; font-size:13px; font-weight:bold; color:#3a382f;"><?php echo $store; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above. ?></p>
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

/* ------------------------------------------------------------------ *
 * Shared form markup. $extra: product, purl, pid, btn, remember, hub.
 * `src` rides as a hidden field so FormData() carries it.
 * ------------------------------------------------------------------ */
function osa_capture_form_html( $src = 'site', $extra = array() ) {
	$ajax     = esc_url( admin_url( 'admin-ajax.php' ) );
	$btn      = isset( $extra['btn'] ) ? $extra['btn'] : 'Notify me &rarr;';
	$remember = isset( $extra['remember'] ) ? $extra['remember'] : '';
	$product  = isset( $extra['product'] ) ? $extra['product'] : '';
	$purl     = isset( $extra['purl'] ) ? $extra['purl'] : '';
	$pid      = isset( $extra['pid'] ) ? absint( $extra['pid'] ) : 0;
	$hub      = isset( $extra['hub'] ) ? (string) $extra['hub'] : '';
	$nonce_url = add_query_arg( 'action', 'osa_capture_nonce', admin_url( 'admin-ajax.php' ) );

	ob_start(); ?>
	<form class="osa-cap-form" data-ajax="<?php echo $ajax; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?>"<?php echo $remember ? ' data-remember="' . esc_attr( $remember ) . '"' : ''; ?><?php echo ' data-nonce-url="' . esc_url( $nonce_url ) . '"'; ?> novalidate>
	  <input type="hidden" name="src" value="<?php echo esc_attr( $src ); ?>">
	  <?php if ( $hub ) : ?><input type="hidden" name="hub" value="<?php echo esc_attr( $hub ); ?>"><?php endif; ?>
	  <?php if ( $product ) : ?>
	  <input type="hidden" name="product" value="<?php echo esc_attr( $product ); ?>">
	  <input type="hidden" name="purl" value="<?php echo esc_attr( $purl ); ?>">
	  <?php if ( $pid ) : ?><input type="hidden" name="pid" value="<?php echo esc_attr( $pid ); ?>"><?php endif; ?>
	  <?php endif; ?>
	  <input type="email" name="email" required placeholder="you@email.com" autocomplete="email" class="osa-cap-email">
	  <input type="text" name="company" value="" tabindex="-1" autocomplete="off" class="osa-cap-hp" aria-hidden="true">
	  <button type="submit" class="osa-cap-btn"><?php echo wp_kses_post( $btn ); ?></button>
	  <div class="osa-cap-msg" role="status" aria-live="polite"></div>
	</form>
	<?php return ob_get_clean();
}

/* Inline shortcode (light context). */

/* ------------------------------------------------------------------ *
 * A3 — Footer signup band: [osa_capture_footer]
 * ------------------------------------------------------------------ */

/* ------------------------------------------------------------------ *
 * A2 — Out-of-stock product pages: "notify me about the next one".
 * Rides the classic woocommerce_single_product_summary hook (live in
 * this block theme — the specs table uses it at priority 27).
 * ------------------------------------------------------------------ */
function osa_capture_oos() {
	global $product;
	if ( ! $product instanceof \WC_Product ) {
		$product = wc_get_product( get_the_ID() );
	}
	if ( ! $product instanceof \WC_Product || $product->is_in_stock() ) {
		return;
	}
	$name = $product->get_name();
	$url  = get_permalink( $product->get_id() );
	?>
	<div class="osa-oos">
	  <div class="osa-oos__eyebrow"><?php echo \FflCore\Growth\Copy::html( 'oos_label' ); // phpcs:ignore WordPress.Security.EscapeOutput -- kses'd inside. ?></div>
	  <div class="osa-oos__head">Want first shot at the next one?</div>
	  <p class="osa-oos__sub"><?php echo \FflCore\Growth\Copy::html( 'oos_text' ); // phpcs:ignore WordPress.Security.EscapeOutput -- kses'd inside. ?></p>
	  <?php $offer = function_exists( 'osa_signupcoupon_offer_line' ) ? osa_signupcoupon_offer_line() : ''; ?>
	  <?php if ( $offer ) : ?>
	  <div class="osa-oos__offer"><?php echo esc_html( $offer ); ?></div>
	  <?php endif; ?>
	  <div class="osa-cap-inline"><?php echo osa_capture_form_html( 'oos', array( 'btn' => 'Alert me &rarr;', 'product' => $name, 'purl' => $url, 'pid' => $product->get_id() ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?></div>
	</div>
	<?php
}

/* ------------------------------------------------------------------ *
 * Shared assets — one stylesheet + one delegated submit handler for
 * every .osa-cap-form on the page. Always output on the frontend.
 * ------------------------------------------------------------------ */
function osa_capture_assets() {
	if ( is_admin() ) { return; }
	static $done = false;
	if ( $done ) { return; }
	$done = true;
	?>
	<style>
	  .osa-cap-form{display:flex;flex-wrap:wrap;gap:8px;}
	  .osa-cap-email{flex:1 1 100%;padding:12px;border:1px solid #3a3a3a;background:#1b1b1b;color:#fff;font-size:15px;outline:none;font-family:inherit;}
	  .osa-cap-email:focus{border-color:#fff;}
	  .osa-cap-hp{position:absolute;left:-9999px;width:1px;height:1px;opacity:0;}
	  .osa-cap-btn{flex:1 1 100%;padding:13px 16px;background:#fff;color:#111;border:0;font-size:12px;font-weight:700;letter-spacing:2px;text-transform:uppercase;cursor:pointer;font-family:inherit;}
	  .osa-cap-btn:hover{background:#e9e6df;}
	  .osa-cap-btn[disabled]{opacity:.6;cursor:default;}
	  .osa-cap-msg{flex:1 1 100%;font-size:12.5px;line-height:1.5;color:#e6c98a;min-height:0;}
	  .osa-cap-msg.ok{color:#8fd0a0;}
	  /* light context (inline shortcode + OOS product page) */
	  .osa-cap-inline .osa-cap-email{color:#111;background:#fff;border:1px solid #bbb;}
	  .osa-cap-inline .osa-cap-btn{background:#111;color:#fff;}
	  .osa-cap-inline .osa-cap-btn:hover{background:#333;}
	  .osa-cap-inline .osa-cap-msg{color:#8a6d1f;}
	  .osa-cap-inline .osa-cap-msg.ok{color:#2f7d4f;}
	  /* Signup offer badge — one rule, three surfaces. Gold on dark for the
	     slide-in/footer band, gold on cream for the light OOS block. */
	  .osa-cap-offer,.osa-foot-signup__offer,.osa-oos__offer{display:inline-block;font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;font-size:12px;font-weight:700;letter-spacing:.09em;text-transform:uppercase;color:#e6c98a;border:1px solid #a67c2e;padding:6px 11px;margin:0 0 12px;}
	  .osa-foot-signup__offer{margin:10px 0 0;}
	  .osa-oos__offer{color:#8a6d1f;background:#fbf8f1;margin:0 0 14px;}
	  /* A2 — OOS product block */
	  .osa-oos{border:1px solid #1a1a1a;padding:18px;margin-top:24px;}
	  .osa-oos__eyebrow{font-family:inherit;font-size:10px;letter-spacing:.22em;text-transform:uppercase;color:#8a8676;margin-bottom:8px;}
	  .osa-oos__head{font-size:17px;font-weight:800;line-height:1.2;text-transform:uppercase;letter-spacing:.02em;margin:0 0 8px;}
	  .osa-oos__sub{font-family:Georgia,serif;font-size:13.5px;line-height:1.55;color:#3a382f;margin:0 0 14px;}
	  .osa-oos .osa-cap-email{flex:1 1 60%;}
	  .osa-oos .osa-cap-btn{flex:1 1 30%;}
	  /* Model alert (modelalerts.php): hub pages and articles */
	  .osa-ma{border:1px solid #1a1a1a;padding:18px;margin:28px 0;}
	  .osa-ma__head{font-size:17px;font-weight:800;line-height:1.2;text-transform:uppercase;letter-spacing:.02em;margin:0 0 12px;}
	  .osa-ma__fine{flex:1 1 100%;margin:0;font-size:12px;line-height:1.5;color:#6b6759;}
	  .osa-ma .osa-cap-email{flex:1 1 60%;}
	  .osa-ma .osa-cap-btn{flex:1 1 30%;}
	  /* A3 — footer signup band */
	  .osa-foot-signup{background:#141414;border-top:1px solid #2a2a2a;border-bottom:1px solid #2a2a2a;color:#fff;padding:26px 24px;}
	  .osa-foot-signup__inner{max-width:1200px;margin:0 auto;display:flex;align-items:center;justify-content:space-between;gap:28px;flex-wrap:wrap;}
	  .osa-foot-signup__eyebrow{font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;font-size:10px;letter-spacing:3px;text-transform:uppercase;color:#8f8f8f;margin-bottom:6px;}
	  .osa-foot-signup__head{font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;font-size:19px;font-weight:800;line-height:1.2;text-transform:uppercase;letter-spacing:.3px;}
	  .osa-foot-signup__form{flex:1 1 360px;max-width:440px;}
	  .osa-foot-signup .osa-cap-form{flex-wrap:nowrap;}
	  .osa-foot-signup .osa-cap-email{flex:1 1 auto;}
	  .osa-foot-signup .osa-cap-btn{flex:0 0 auto;white-space:nowrap;}
	  @media (max-width:640px){
	    .osa-foot-signup__inner{flex-direction:column;align-items:stretch;gap:14px;}
	    .osa-foot-signup .osa-cap-form{flex-wrap:wrap;}
	    .osa-foot-signup .osa-cap-btn{flex:1 1 100%;}
	    .osa-oos .osa-cap-email,.osa-oos .osa-cap-btn,.osa-ma .osa-cap-email,.osa-ma .osa-cap-btn{flex:1 1 100%;}
	  }
	</style>
	<script>
	(function(){
	  document.addEventListener('submit', function(ev){
	    var form = ev.target;
	    if (!form || !form.classList || !form.classList.contains('osa-cap-form')) return;
	    ev.preventDefault();
	    var msg = form.querySelector('.osa-cap-msg');
	    var btn = form.querySelector('.osa-cap-btn');
	    var emailEl = form.querySelector('.osa-cap-email');
	    var email = (emailEl && emailEl.value ? emailEl.value : '').trim();
	    if (!email || email.indexOf('@') < 1){ if(msg){ msg.className='osa-cap-msg'; msg.textContent='Please enter a valid email.'; } return; }
	    if (btn) btn.disabled = true;
	    if (msg){ msg.className='osa-cap-msg'; msg.textContent='Adding you…'; }
	    var fd = new FormData(form); fd.append('action','osa_capture');
	    var send = function(){ return fetch(form.getAttribute('data-ajax'), {method:'POST', body:fd}); };
	    // Page-cached forms can't carry a nonce: it is fetched at submit time.
	    var nu = form.getAttribute('data-nonce-url');
	    (nu ? fetch(nu, {credentials:'same-origin'}).then(function(r){ return r.json(); }).then(function(j){ if (j && j.success && j.data) fd.append('nonce', j.data.nonce); }).then(send) : send())
	      .then(function(r){ return r.json(); })
	      .then(function(j){
	        if (j && j.success){
	          if (msg){ msg.className='osa-cap-msg ok'; msg.textContent=(j.data&&j.data.msg)||"You're on the list."; }
	          if (emailEl) emailEl.style.display='none';
	          if (btn) btn.style.display='none';
	          var rem = form.getAttribute('data-remember');
	          if (rem){ try{ localStorage.setItem(rem,'ok'); }catch(e){} }
	        } else {
	          if (btn) btn.disabled=false;
	          if (msg){ msg.className='osa-cap-msg'; msg.textContent=(j&&j.data&&j.data.msg)||'Something went wrong — try again.'; }
	        }
	      })
	      .catch(function(){ if(btn) btn.disabled=false; if(msg){ msg.className='osa-cap-msg'; msg.textContent='Network error — try again.'; } });
	  }, false);
	})();
	</script>
	<?php
}

/* ------------------------------------------------------------------ *
 * Slide-in widget (scroll-triggered, dismissible). Uses the shared
 * assets above for styling + submit; only owns show/dismiss logic.
 *
 * Suppression states in localStorage['osa_cap_v1']:
 *   'ok'         subscribed (set by the shared submit handler) — permanent.
 *   'x:<ms>'     dismissed at that timestamp — re-eligible after 14 days.
 *   'x'          legacy dismissal from before the cooldown existed — the
 *                clock restarts from first sight, then behaves like x:<ms>.
 * ------------------------------------------------------------------ */
function osa_capture_widget() {
	if ( is_admin() ) { return; }
	if ( function_exists( 'is_checkout' ) && ( is_checkout() || is_cart() ) ) { return; } // don't distract at checkout
	?>
	<div id="osa-cap" class="osa-cap" hidden>
	  <button type="button" class="osa-cap-x" aria-label="Close">&times;</button>
	  <div class="osa-cap-eyebrow">First look</div>
	  <div class="osa-cap-head"><?php echo \FflCore\Growth\Copy::html( 'signup_head' ); // phpcs:ignore WordPress.Security.EscapeOutput -- kses'd inside. ?></div>
	  <?php $offer = function_exists( 'osa_signupcoupon_offer_line' ) ? osa_signupcoupon_offer_line() : ''; ?>
	  <?php if ( $offer ) : ?>
	  <div class="osa-cap-offer"><?php echo esc_html( $offer ); ?></div>
	  <?php endif; ?>
	  <p class="osa-cap-sub"><?php echo \FflCore\Growth\Copy::html( 'signup_text' ); // phpcs:ignore WordPress.Security.EscapeOutput -- kses'd inside. ?></p>
	  <?php echo osa_capture_form_html( 'slidein', array( 'remember' => 'osa_cap_v1' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?>
	  <div class="osa-cap-fine">No spam. Unsubscribe anytime.</div>
	</div>
	<style>
	  .osa-cap{position:fixed;z-index:99998;right:22px;bottom:22px;width:340px;max-width:calc(100vw - 28px);background:#111;color:#fff;padding:22px 22px 18px;border:1px solid #2a2a2a;box-shadow:0 18px 50px rgba(0,0,0,.45);font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;}
	  .osa-cap-x{position:absolute;top:0;right:0;width:44px;height:44px;display:flex;align-items:center;justify-content:center;background:none;border:0;color:#9a9a9a;font-size:22px;line-height:1;cursor:pointer;padding:0;}
	  .osa-cap-x:hover{color:#fff;}
	  .osa-cap-eyebrow{font-size:10px;letter-spacing:3px;text-transform:uppercase;color:#8f8f8f;margin-bottom:8px;}
	  .osa-cap-head{font-size:21px;font-weight:800;line-height:1.15;letter-spacing:.3px;text-transform:uppercase;margin:0 0 8px;}
	  .osa-cap-sub{font-family:Georgia,serif;font-size:13.5px;line-height:1.55;color:#c9c7c2;margin:0 0 14px;}
	  .osa-cap-fine{font-size:10.5px;color:#6f6f6f;margin-top:10px;letter-spacing:.4px;}
	  @media (max-width:600px){
	    .osa-cap{right:0;left:0;bottom:0;width:100%;max-width:100%;padding:18px 18px 16px;border-left:0;border-right:0;border-bottom:0;}
	    .osa-cap-head{font-size:19px;}
	  }
	</style>
	<script>
	(function(){
	  var KEY='osa_cap_v1', DISMISS_DAYS=14, now=Date.now();
	  try{
	    var v=localStorage.getItem(KEY);
	    if(v==='ok'){ return; }                                          // subscribed — never re-show
	    if(v){
	      var ts=(v.indexOf('x:')===0) ? parseInt(v.slice(2),10) : NaN;
	      if(isNaN(ts)){ localStorage.setItem(KEY,'x:'+now); return; }   // legacy/malformed dismissal — restart the clock
	      if(now-ts < DISMISS_DAYS*86400000){ return; }                  // still cooling down
	      localStorage.removeItem(KEY);                                  // cooldown over — eligible again
	    }
	  }catch(e){}
	  var box=document.getElementById('osa-cap'); if(!box) return;
	  var shown=false;
	  function show(){ if(shown) return; shown=true; box.hidden=false; }
	  function maybe(){ var h=document.documentElement; var p=(h.scrollTop||document.body.scrollTop)/((h.scrollHeight-h.clientHeight)||1); if(p>0.45) show(); }
	  function start(){
	    window.addEventListener('scroll',maybe,{passive:true});
	    setTimeout(show, 22000);
	  }
	  box.querySelector('.osa-cap-x').addEventListener('click',function(){ box.hidden=true; try{localStorage.setItem(KEY,'x:'+Date.now());}catch(e){} });
	  // The theme's age gate (#osa-age-gate, both stores) is a full-screen modal:
	  // start the clock only once it is gone. No gate on the page, or a visitor
	  // who already confirmed (gate rendered but display:none) = start now.
	  function gateUp(){ var g=document.getElementById('osa-age-gate'); return !!g && !g.hidden && getComputedStyle(g).display!=='none'; }
	  function begin(){
	    if(!gateUp()){ start(); return; }
	    var mo=new MutationObserver(function(){ if(!gateUp()){ mo.disconnect(); start(); } });
	    mo.observe(document.documentElement,{subtree:true,childList:true,attributes:true,attributeFilter:['style','class','hidden']});
	  }
	  if(document.readyState==='loading'){ document.addEventListener('DOMContentLoaded',begin); } else { begin(); }
	})();
	</script>
	<?php
}

/** The hooks. Plugin::boot() calls this while the module runs. */
function osa_capture_register() {
	add_action( 'wp_ajax_osa_capture', 'osa_capture_handle' );
	add_action( 'wp_ajax_nopriv_osa_capture', 'osa_capture_handle' );
	add_action( 'wp_ajax_osa_capture_nonce', 'osa_capture_send_nonce' );
	add_action( 'wp_ajax_nopriv_osa_capture_nonce', 'osa_capture_send_nonce' );
	add_action( 'osa_capture_welcome', 'osa_capture_send_welcome', 10, 1 );
	add_shortcode( 'osa_capture', function () {
		return '<div class="osa-cap-inline">' . osa_capture_form_html( 'shortcode' ) . '</div>';
	} );
	add_shortcode( 'osa_capture_footer', function () {
	ob_start(); ?>
	<?php $offer = function_exists( 'osa_signupcoupon_offer_line' ) ? osa_signupcoupon_offer_line() : ''; ?>
	<div class="osa-foot-signup">
	  <div class="osa-foot-signup__inner">
	    <div class="osa-foot-signup__copy">
	      <div class="osa-foot-signup__eyebrow">First look</div>
	      <div class="osa-foot-signup__head"><?php echo \FflCore\Growth\Copy::html( 'footer_head' ); // phpcs:ignore WordPress.Security.EscapeOutput -- kses'd inside. ?></div>
	      <?php if ( $offer ) : ?>
	      <div class="osa-foot-signup__offer"><?php echo esc_html( $offer ); ?></div>
	      <?php endif; ?>
	    </div>
	    <div class="osa-foot-signup__form"><?php echo osa_capture_form_html( 'footer', array( 'btn' => 'Subscribe &rarr;' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?></div>
	  </div>
	</div>
	<?php return ob_get_clean();
	} );
	add_action( 'woocommerce_single_product_summary', 'osa_capture_oos', 31 );
	add_action( 'wp_footer', 'osa_capture_assets', 5 );
	add_action( 'wp_footer', 'osa_capture_widget', 20 );
}
