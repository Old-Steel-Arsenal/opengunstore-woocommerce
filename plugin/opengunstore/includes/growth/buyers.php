<?php
/**
 * Growth — Buyers module (order → FluentCRM buyer segment)
 *
 * Keeps the buyer segment fresh forever: the 2026-07-01 import tagged the
 * launch-week buyers by hand (Buyer + Customers list + interest/model tags,
 * type customer, status subscribed on a CAN-SPAM existing-business-relationship
 * basis), but nothing did it for NEW orders — later buyers only trickled in as
 * `transactional` via the +7d review module. This module applies the exact
 * import scheme the moment an order is paid.
 *
 * Flow: order hits processing/completed → upsert the FluentCRM contact
 * (names filled if empty; NEW contacts subscribed; existing `transactional`
 * buyers upgraded to subscribed; unsubscribed/bounced/complained left alone)
 * → Buyer tag + Customers list + per-category interest tags + model tag
 * (SIG P226/P228) + High Value ($1500+) → typed customer → an order note.
 * Idempotent via order meta `_osa_buyer_synced`. Sends NO email.
 *
 * Function prefix: osa_buyer_* (no collision with the other modules).
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'OSA_BUYER_HIGH_VALUE' ) ) {
	define( 'OSA_BUYER_HIGH_VALUE', 1500 ); // High Value ($1500+) tag threshold.
}
define( 'OSA_BUYER_SYNCED_META', '_osa_buyer_synced' );

function osa_buyer_sync( $order_id ) {
	if ( ! function_exists( 'FluentCrmApi' ) || ! function_exists( 'wc_get_order' ) ) {
		return;
	}
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof \WC_Order ) {
		return;
	}
	if ( $order->get_meta( OSA_BUYER_SYNCED_META ) ) {
		return; // processing → completed double-fire guard.
	}
	$email = sanitize_email( (string) $order->get_billing_email() );
	if ( ! $email || ! is_email( $email ) ) {
		return;
	}

	try {
		$existing = FluentCrmApi( 'contacts' )->getContact( $email );

		$payload = array( 'email' => $email );
		if ( ! $existing ) {
			// Purchase = existing business relationship (matches the 7/1 import basis).
			$payload['status'] = 'subscribed';
			$payload['source'] = 'WooCommerce order #' . $order->get_order_number();
		} elseif ( 'transactional' === $existing->status ) {
			$payload['status'] = 'subscribed'; // buyer upgrade; never touch unsubscribed/bounced/complained.
		}
		$first = trim( (string) $order->get_billing_first_name() );
		$last  = trim( (string) $order->get_billing_last_name() );
		if ( $first && ( ! $existing || empty( $existing->first_name ) ) ) {
			$payload['first_name'] = $first;
		}
		if ( $last && ( ! $existing || empty( $existing->last_name ) ) ) {
			$payload['last_name'] = $last;
		}
		$payload['contact_type'] = 'customer';

		$contact = FluentCrmApi( 'contacts' )->createOrUpdate( $payload );
		if ( ! $contact ) {
			return;
		}

		// Tags — same scheme as the import.
		$tag_ids = array();
		$want    = array( array( 'buyer', 'Buyer' ) );
		if ( (float) $order->get_total() >= OSA_BUYER_HIGH_VALUE ) {
			$want[] = array( 'high-value', 'High Value ($1500+)' );
		}
		foreach ( osa_buyer_interest_slugs( $order ) as $pair ) {
			$want[] = $pair;
		}
		$heard = function_exists( 'osa_heardfrom_tag_pair' ) ? osa_heardfrom_tag_pair( $order ) : null;
		// "How did you hear about us?" checkout answer (heardfrom.php). First answer wins:
		// a repeat buyer is asked again, but the source they first named stays the only one.
		$has_heard = false;
		foreach ( $contact->tags as $t ) {
			$has_heard = $has_heard || 0 === strpos( $t->slug, 'heard-' );
		}
		if ( $heard && ! $has_heard ) {
			$want[] = $heard;
		}
		if ( function_exists( 'osa_capture_get_tag' ) ) {
			foreach ( $want as $pair ) {
				$tag = osa_capture_get_tag( $pair[0], $pair[1] );
				if ( $tag ) {
					$tag_ids[] = $tag->id;
				}
			}
		}
		if ( $tag_ids ) {
			$contact->attachTags( array_unique( $tag_ids ) );
		}

		$list = \FluentCrm\App\Models\Lists::where( 'slug', 'customers' )->first();
		if ( $list ) {
			$contact->attachLists( array( $list->id ) );
		}

		if ( class_exists( '\FluentCrm\App\Models\SubscriberNote' ) ) {
			$items = array();
			foreach ( $order->get_items() as $item ) {
				$items[] = $item->get_name();
			}
			\FluentCrm\App\Models\SubscriberNote::create( array(
				'subscriber_id' => $contact->id,
				'type'          => 'note',
				'title'         => 'Buyer sync',
				'description'   => 'Order #' . $order->get_order_number() . ' ($' . number_format( (float) $order->get_total(), 2 ) . ') — ' . implode( ', ', $items ),
			) );
		}

		$order->update_meta_data( OSA_BUYER_SYNCED_META, current_time( 'mysql' ) );
		$order->save();
	} catch ( \Throwable $e ) { /* non-fatal — never break order processing. */ }
}

/**
 * Interest/model tag pairs for an order's items: product_cat slug → interest
 * tag (handgun counts as Pistol, per the import), plus the P226/P228 model tag.
 */
function osa_buyer_interest_slugs( $order ) {
	$map = array(
		'pistol'   => array( 'interest-pistol', 'Interest: Pistol' ),
		'handgun'  => array( 'interest-pistol', 'Interest: Pistol' ),
		'rifle'    => array( 'interest-rifle', 'Interest: Rifle' ),
		'shotgun'  => array( 'interest-shotgun', 'Interest: Shotgun' ),
		'revolver' => array( 'interest-revolver', 'Interest: Revolver' ),
		'optic'    => array( 'interest-optic', 'Interest: Optic' ),
		'optics'   => array( 'interest-optic', 'Interest: Optic' ),
	);
	$pairs = array();
	foreach ( $order->get_items() as $item ) {
		$pid = $item->get_product_id();
		if ( $pid ) {
			$terms = get_the_terms( $pid, 'product_cat' );
			if ( $terms && ! is_wp_error( $terms ) ) {
				foreach ( $terms as $t ) {
					if ( isset( $map[ $t->slug ] ) ) {
						$pairs[ $map[ $t->slug ][0] ] = $map[ $t->slug ];
					}
				}
			}
		}
		if ( preg_match( '/\bP22[68]\b/i', (string) $item->get_name() ) ) {
			$pairs['model-sig-p226'] = array( 'model-sig-p226', 'Model: SIG P226/P228' );
		}
	}
	return array_values( $pairs );
}

/** The hooks. Plugin::boot() calls this while the module runs. */
function osa_buyer_register() {
	add_action( 'woocommerce_order_status_processing', 'osa_buyer_sync', 20, 1 );
	add_action( 'woocommerce_order_status_completed', 'osa_buyer_sync', 20, 1 );
}
