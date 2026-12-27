<?php
/**
 * Growth — Back-in-Stock module
 *
 * Closes the loop the capture module opens: capture.php's out-of-stock form
 * tags contacts "Back-in-Stock Waitlist" and records a SubscriberNote
 * ("Back-in-stock request" / "Asked about: {name} (#{id}) — {url}"), but
 * nothing ever notified them. This module listens for the product's stock
 * status flipping back to "instock" (manual restock, new surplus lot, or a
 * cancelled order releasing the unit) and emails the matching waitlist.
 *
 * Flow: woocommerce_product_set_stock_status → instock → schedule a single
 * WP-Cron event 10 minutes out (lets checkout-hold flapping settle; the
 * callback re-checks stock before sending). Matching is note-based so each
 * contact is only alerted about pieces they actually asked for; sends are
 * idempotent via a "[Notified …]" marker appended to the note.
 *
 * Why not a FluentCRM automation? Same reason as reviews.php — the free
 * tier's WooCommerce/CRM triggers are disabled (handlers live in
 * FluentCampaign/Pro). This is the free, self-contained equivalent.
 *
 * Function prefix: osa_bis_* (no collision with osa_ga4_* / osa_capture_* /
 * osa_review_*).
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'OSA_BIS_DELAY' ) ) {
	define( 'OSA_BIS_DELAY', 10 * MINUTE_IN_SECONDS ); // settle window before notifying.
}
if ( ! defined( 'OSA_BIS_MAX_SENDS' ) ) {
	define( 'OSA_BIS_MAX_SENDS', 50 ); // per-run cap; the next run takes the rest.
}

/* -------------------------------------------------------------------------
 * 1) Watch for products coming back in stock.
 *    Fires only when the stock_status prop actually changes (WC core).
 * ---------------------------------------------------------------------- */
function osa_bis_on_stock_status( $product_id, $stock_status, $product ) {
	if ( 'instock' !== $stock_status ) {
		return;
	}
	$product_id = (int) $product_id;
	if ( 'publish' !== get_post_status( $product_id ) ) {
		return;
	}
	if ( wp_next_scheduled( 'osa_bis_notify', array( $product_id ) ) ) {
		return; // already queued for this product.
	}
	wp_schedule_single_event( time() + OSA_BIS_DELAY, 'osa_bis_notify', array( $product_id ) );
}

/* -------------------------------------------------------------------------
 * 2) Cron callback — re-check stock, find waitlisted contacts, send.
 * ---------------------------------------------------------------------- */
function osa_bis_run( $product_id ) {
	if ( ! function_exists( 'wc_get_product' ) || ! function_exists( 'FluentCrmApi' ) ) {
		return;
	}
	$product = wc_get_product( $product_id );
	if ( ! $product instanceof \WC_Product || ! $product->is_in_stock() ) {
		return; // sold again (or gone) during the settle window — stay quiet.
	}
	if ( 'publish' !== get_post_status( $product->get_id() ) ) {
		return;
	}

	$matches = osa_bis_match_notes( $product );
	if ( ! $matches ) {
		return;
	}

	$sent = 0;
	foreach ( $matches as $subscriber_id => $notes ) {
		if ( $sent >= OSA_BIS_MAX_SENDS ) {
			osa_bis_on_stock_status( $product->get_id(), 'instock', $product ); // the rest of the list
			break;
		}
		try {
			$contact = \FluentCrm\App\Models\Subscriber::find( $subscriber_id );
			if ( ! $contact || ! is_email( $contact->email ) ) {
				continue;
			}
			// Marketing email — subscribed contacts only.
			if ( 'subscribed' !== $contact->status ) {
				continue;
			}

			$subject = 'Back in stock: ' . $product->get_name();
			$body    = osa_bis_email_html( $contact, $product );
			$headers = \FflCore\Growth\Brand::headers();

			if ( wp_mail( $contact->email, $subject, $body, $headers ) ) {
				$sent++;
				// Idempotent — one email answers every request this contact made.
				foreach ( $notes as $note ) {
					$note->description .= "\n[Notified " . current_time( 'Y-m-d H:i' ) . ' — product #' . $product->get_id() . ']';
					$note->save();
				}
			}
		} catch ( \Throwable $e ) { /* non-fatal — keep processing the list. */ }
	}
}

/* -------------------------------------------------------------------------
 * 3) Note-based matching. New notes carry "(#{id})"; legacy notes are
 *    matched by permalink, then by a strict name prefix. Returns
 *    subscriber id => every un-notified match.
 * ---------------------------------------------------------------------- */
function osa_bis_match_notes( $product ) {
	if ( ! class_exists( '\FluentCrm\App\Models\SubscriberNote' ) ) {
		return array();
	}
	$id_marker = '(#' . $product->get_id() . ')';
	$permalink = get_permalink( $product->get_id() );
	$name_re   = '/^Asked about: ' . preg_quote( $product->get_name(), '/' ) . '( \(#| —|$)/m';

	$matches = array();
	try {
		// Answered requests are left out in the query: they only ever accumulate.
		$notes = \FluentCrm\App\Models\SubscriberNote::where( 'title', 'Back-in-stock request' )
			->where( 'description', 'NOT LIKE', '%[Notified %' )
			->get();
		foreach ( $notes as $note ) {
			$desc = (string) $note->description;
			if ( false !== strpos( $desc, '[Notified ' ) ) {
				continue; // already alerted for this request.
			}
			$hit = ( false !== strpos( $desc, $id_marker ) )
				|| ( $permalink && false !== strpos( $desc, $permalink ) )
				|| preg_match( $name_re, $desc );
			if ( ! $hit ) {
				continue;
			}
			$sid = (int) $note->subscriber_id;
			if ( $sid ) {
				$matches[ $sid ][] = $note;
			}
		}
	} catch ( \Throwable $e ) {
		return array();
	}
	return $matches;
}

/* -------------------------------------------------------------------------
 * 4) The email (branded, mobile-first, inline styles — house template).
 * ---------------------------------------------------------------------- */
function osa_bis_email_html( $contact, $product ) {
	$first = ( $contact && ! empty( $contact->first_name ) ) ? ', ' . esc_html( $contact->first_name ) : '';
	$name  = $product->get_name();
	$url   = esc_url( get_permalink( $product->get_id() ) );
	// The digest's label (newarrivals.php): the MAP label when hidden, "Call for
	// price" when unpriced, else "$1,849.00". "at" only goes before an amount.
	$price = osa_na_price_label( $product );
	$at    = ! \FflCore\Catalog\MapPrice::shopper_state( $product ) && null !== osa_na_price_or_null( $product );
	$sales = \FflCore\Growth\Brand::reply_to();
	$addr  = \FflCore\Growth\Brand::field( 'address' );

	// FluentCRM one-click unsubscribe (built manually — smartcodes don't render outside email context).
	$unsub = site_url( '/' );
	if ( $contact && function_exists( 'fluentCrmGetContactManagedHash' ) ) {
		$unsub = add_query_arg(
			array( 'fluentcrm' => 1, 'route' => 'unsubscribe', 'secure_hash' => fluentCrmGetContactManagedHash( $contact->id ) ),
			site_url( '/' )
		);
	}
	$unsub = esc_url( $unsub );

	ob_start();
	?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Back in stock</title>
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
			<p style="margin:0 0 6px 0; font-family:Helvetica,Arial,sans-serif; font-size:11px; letter-spacing:.22em; text-transform:uppercase; color:#a67c2e;">Back in stock</p>
			<p style="margin:0 0 18px 0; font-size:26px; line-height:1.2; font-weight:bold; color:#1c1c1c;">It&rsquo;s back &mdash; and it won&rsquo;t wait.</p>
			<p style="margin:0 0 16px 0; font-family:Helvetica,Arial,sans-serif; font-size:16px; line-height:1.6; color:#3a382f;">
				You asked us to alert you<?php echo $first; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?> when the
				<strong><?php echo esc_html( $name ); ?></strong> was available again &mdash; it&rsquo;s
				on the floor right now<?php echo $at ? ' at ' : ' &mdash; '; ?><strong><?php echo esc_html( $price ); ?></strong>.
			</p>
			<p style="margin:0 0 24px 0; font-family:Helvetica,Arial,sans-serif; font-size:16px; line-height:1.6; color:#3a382f;">
				<?php echo \FflCore\Growth\Copy::html( 'bis_text' ); // phpcs:ignore WordPress.Security.EscapeOutput -- kses'd inside. ?>
			</p>
		</td></tr>

		<tr><td align="center" style="padding:8px 32px 30px 32px;">
			<table role="presentation" cellpadding="0" cellspacing="0"><tr>
			<td align="center" style="background:#a67c2e;">
				<a href="<?php echo $url; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is built. ?>" target="_blank"
				   style="display:inline-block; padding:15px 34px; font-family:Helvetica,Arial,sans-serif; font-size:16px; font-weight:bold; letter-spacing:.04em; color:#ffffff; text-decoration:none; text-transform:uppercase;">
					View &amp; Claim It
				</a>
			</td>
			</tr></table>
		</td></tr>

		<tr><td style="padding:0 32px 34px 32px; font-family:Helvetica,Arial,sans-serif;">
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid #e4e1d8;"><tr>
			<td style="padding-top:20px; font-size:14px; line-height:1.6; color:#6b6759;">
				Questions about this piece? Just reply &mdash; a real person answers &mdash; or email
				<a href="mailto:<?php echo esc_attr( $sales ); ?>" style="color:#a67c2e; text-decoration:underline;"><?php echo esc_html( $sales ); ?></a>.
			</td>
			</tr></table>
		</td></tr>

		<tr><td style="background:#f4f2ec; padding:22px 32px; font-family:Helvetica,Arial,sans-serif; border-top:1px solid #d8d5cd;">
			<p style="margin:0 0 6px 0; font-size:13px; font-weight:bold; color:#3a382f;"><?php echo esc_html( \FflCore\Growth\Brand::name() ); ?></p>
			<p style="margin:0 0 10px 0; font-size:12px; line-height:1.5; color:#8a8676;"><?php echo esc_html( $addr ); ?></p>
			<p style="margin:0; font-size:12px; line-height:1.5; color:#a4a08f;">
				You&rsquo;re getting this because you asked for a back-in-stock alert at <?php echo esc_html( \FflCore\Growth\Brand::host() ); ?>.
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

/** The hooks. Plugin::boot() calls this while the module runs. */
function osa_bis_register() {
	add_action( 'woocommerce_product_set_stock_status', 'osa_bis_on_stock_status', 10, 3 );
	add_action( 'osa_bis_notify', 'osa_bis_run', 10, 1 );
}
