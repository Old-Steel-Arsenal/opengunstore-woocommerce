<?php
/**
 * Growth — Reviews module
 *
 * Post-purchase Google review request.
 *
 * Flow: when a WooCommerce order transitions to "completed", schedule a single
 * WP-Cron event 7 days out. The callback emails the customer a branded invite to
 * leave a Google review, then tags the FluentCRM contact "Review Requested" for
 * reporting. Sent through wp_mail (routed via FluentSMTP → Amazon SES).
 *
 * Why not a FluentCRM automation? FluentCRM's free tier ships the automation
 * builder UI, but every WooCommerce/CRM trigger (order completed, tag applied, …)
 * is `disabled => true` and its handler lives in FluentCampaign (Pro, not
 * installed). A free funnel with those triggers would never fire. This module is
 * the free, self-contained equivalent. If FluentCampaign is added later, this can
 * move into a visual funnel.
 *
 * Function prefix: osa_review_* (no collision with osa_ga4_* / osa_capture_*).
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'OSA_REVIEW_DELAY' ) ) {
	define( 'OSA_REVIEW_DELAY', 7 * DAY_IN_SECONDS ); // 7 days after order completion.
}
define( 'OSA_REVIEW_SENT_META', '_osa_review_request_sent' );

/**
 * Google "write a review" destination: the Review Link setting (a g.page/r/<hash>/review
 * short link opens the star dialog directly). Still filterable. Empty = no
 * requests are scheduled or sent.
 */
function osa_review_google_url() {
	return (string) apply_filters( 'osa_review_google_url', \FflCore\Growth\Brand::field( 'review_url' ) );
}

/* -------------------------------------------------------------------------
 * 1) Schedule the request when an order is completed.
 * ---------------------------------------------------------------------- */
function osa_review_schedule( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof \WC_Order ) {
		return;
	}
	if ( $order->get_meta( OSA_REVIEW_SENT_META ) ) {
		return; // already sent / skipped for this order.
	}
	if ( ! is_email( $order->get_billing_email() ) || '' === osa_review_google_url() ) {
		return;
	}
	// Don't double-schedule if this order somehow re-completes.
	if ( wp_next_scheduled( 'osa_review_send', array( (int) $order_id ) ) ) {
		return;
	}
	wp_schedule_single_event( time() + OSA_REVIEW_DELAY, 'osa_review_send', array( (int) $order_id ) );
}

/* -------------------------------------------------------------------------
 * 2) Cron callback — send the review invite.
 * ---------------------------------------------------------------------- */
function osa_review_send_email( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof \WC_Order ) {
		return;
	}
	if ( $order->get_meta( OSA_REVIEW_SENT_META ) ) {
		return; // idempotent guard.
	}
	// Refunded, cancelled or reopened since: completing it again schedules a new request.
	if ( ! $order->has_status( 'completed' ) ) {
		return;
	}

	$email = $order->get_billing_email();
	if ( ! is_email( $email ) || '' === osa_review_google_url() ) {
		return;
	}

	// Respect FluentCRM opt-out state if the contact already exists.
	if ( function_exists( 'FluentCrmApi' ) ) {
		try {
			$contact = FluentCrmApi( 'contacts' )->getContact( $email );
			if ( $contact && in_array( $contact->status, array( 'unsubscribed', 'bounced', 'complained', 'spammed' ), true ) ) {
				$order->update_meta_data( OSA_REVIEW_SENT_META, 'skipped_' . $contact->status );
				$order->save();
				return;
			}
		} catch ( \Throwable $e ) {
			// non-fatal; continue to send.
		}
	}

	$first   = trim( $order->get_billing_first_name() );
	$subject = 'How did we do' . ( $first ? ', ' . $first : '' ) . '?';
	$body    = osa_review_email_html( $order, $first );

	$headers = \FflCore\Growth\Brand::headers();

	$sent = wp_mail( $email, $subject, $body, $headers );

	$order->update_meta_data( OSA_REVIEW_SENT_META, $sent ? current_time( 'mysql' ) : 'failed' );
	$order->save();

	if ( $sent ) {
		osa_review_tag_contact( $order, $first );
	}
}

/* -------------------------------------------------------------------------
 * 3) Tag the FluentCRM contact "Review Requested" (best-effort, reporting).
 * ---------------------------------------------------------------------- */
function osa_review_tag_contact( $order, $first ) {
	if ( ! function_exists( 'FluentCrmApi' ) ) {
		return;
	}
	try {
		$email   = $order->get_billing_email();
		$contact = FluentCrmApi( 'contacts' )->getContact( $email );

		if ( ! $contact ) {
			// Create as "transactional" — they're a customer, but we're not
			// asserting marketing consent here.
			$contact = FluentCrmApi( 'contacts' )->createOrUpdate(
				array(
					'email'      => $email,
					'first_name' => $first,
					'last_name'  => trim( $order->get_billing_last_name() ),
					'status'     => 'transactional',
				)
			);
		}
		if ( ! $contact ) {
			return;
		}

		$tag = \FluentCrm\App\Models\Tag::where( 'slug', 'review-requested' )->first();
		if ( ! $tag ) {
			$tag = \FluentCrm\App\Models\Tag::create(
				array(
					'title' => 'Review Requested',
					'slug'  => 'review-requested',
				)
			);
		}
		if ( $tag ) {
			$contact->attachTags( array( $tag->id ) );
		}
	} catch ( \Throwable $e ) {
		// non-fatal.
	}
}

/* -------------------------------------------------------------------------
 * 4) The email (branded, mobile-first, inline styles).
 * ---------------------------------------------------------------------- */
function osa_review_email_html( $order, $first ) {
	$url        = esc_url( osa_review_google_url() );
	$hello      = $first ? esc_html( $first ) : 'friend';
	$sales_mail = \FflCore\Growth\Brand::reply_to();
	$address    = \FflCore\Growth\Brand::field( 'address' );
	$tagline    = \FflCore\Growth\Brand::field( 'tagline' );

	// Name the piece they bought.
	$item_name = '';
	foreach ( $order->get_items() as $item ) {
		$item_name = $item->get_name();
		break;
	}
	$got_line = \FflCore\Growth\Copy::html( 'review_thanks', array( '{item}' => $item_name ? 'the <strong>' . esc_html( $item_name ) . '</strong>' : 'your piece' ) );

	ob_start();
	?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>How did we do?</title>
</head>
<body style="margin:0; padding:0; background:#e9e7e2; -webkit-text-size-adjust:100%;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#e9e7e2;">
<tr><td align="center" style="padding:24px 12px;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px; background:#ffffff; border:1px solid #d8d5cd;">

		<!-- Header -->
		<tr><td align="center" style="background:#1c1c1c; padding:26px 24px;">
			<?php echo \FflCore\Growth\Brand::logo_html() . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?>
		</td></tr>

		<!-- Accent rule -->
		<tr><td style="height:4px; background:#a67c2e; line-height:4px; font-size:0;">&nbsp;</td></tr>

		<!-- Body -->
		<tr><td style="padding:34px 32px 8px 32px; font-family:Georgia,'Times New Roman',serif; color:#26241f;">
			<p style="margin:0 0 18px 0; font-size:22px; line-height:1.3; font-weight:bold; color:#1c1c1c;">
				Thanks for trusting us, <?php echo $hello; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?>.
			</p>
			<p style="margin:0 0 16px 0; font-family:Helvetica,Arial,sans-serif; font-size:16px; line-height:1.6; color:#3a382f;">
				<?php echo $got_line; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?>
			</p>
			<p style="margin:0 0 24px 0; font-family:Helvetica,Arial,sans-serif; font-size:16px; line-height:1.6; color:#3a382f;">
				<?php echo \FflCore\Growth\Copy::html( 'review_text', array( '{tagline}' => '' !== $tagline ? ' to <em>' . esc_html( $tagline ) . '</em>' : '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- kses'd inside, the tagline escaped here. ?>
			</p>
		</td></tr>

		<!-- CTA -->
		<tr><td align="center" style="padding:8px 32px 30px 32px;">
			<table role="presentation" cellpadding="0" cellspacing="0"><tr>
			<td align="center" style="background:#a67c2e;">
				<a href="<?php echo $url; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?>" target="_blank"
				   style="display:inline-block; padding:15px 34px; font-family:Helvetica,Arial,sans-serif; font-size:16px; font-weight:bold; letter-spacing:.04em; color:#ffffff; text-decoration:none; text-transform:uppercase;">
					Leave a Google Review
				</a>
			</td>
			</tr></table>
		</td></tr>

		<!-- Deflect / service -->
		<tr><td style="padding:0 32px 34px 32px; font-family:Helvetica,Arial,sans-serif;">
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid #e4e1d8;"><tr>
			<td style="padding-top:20px; font-size:14px; line-height:1.6; color:#6b6759;">
				Something not right? Please don't leave it there — just reply to this note or email
				<a href="mailto:<?php echo esc_attr( $sales_mail ); ?>" style="color:#a67c2e; text-decoration:underline;"><?php echo esc_html( $sales_mail ); ?></a>
				and we'll make it right.
			</td>
			</tr></table>
		</td></tr>

		<!-- Footer -->
		<tr><td style="background:#f4f2ec; padding:22px 32px; font-family:Helvetica,Arial,sans-serif; border-top:1px solid #d8d5cd;">
			<p style="margin:0 0 6px 0; font-size:13px; font-weight:bold; color:#3a382f;"><?php echo esc_html( \FflCore\Growth\Brand::name() ); ?></p>
			<p style="margin:0 0 10px 0; font-size:12px; line-height:1.5; color:#8a8676;">
				<?php echo esc_html( $address ); ?>
			</p>
			<p style="margin:0; font-size:12px; line-height:1.5; color:#a4a08f;">
				You're getting this because you completed a purchase with us. Prefer not to receive
				these? Just reply and let us know &mdash; we'll take you off the list.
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

/** The hooks. Plugin::boot() calls this while the module runs. */
function osa_review_register() {
	add_action( 'woocommerce_order_status_completed', 'osa_review_schedule', 20, 1 );
	add_action( 'osa_review_send', 'osa_review_send_email', 10, 1 );
}
