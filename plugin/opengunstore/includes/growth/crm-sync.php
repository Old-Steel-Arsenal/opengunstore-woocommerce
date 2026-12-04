<?php
/**
 * Growth — CRM Sync module (CartFlows ↔ FluentCRM)
 *
 * The Cart Abandonment plugin (woo-cart-abandonment-recovery) owns capture +
 * recovery emails and keeps its own table; FluentCRM never hears about any
 * of it (the July "Abandoned Checkout" contacts were a one-off CSV import).
 * This module bridges the two, hourly and idempotently:
 *
 *   abandoned/lost cart → upsert FluentCRM contact (names from checkout
 *     fields) + Newsletter list + "Abandoned Checkout" tag + a note with the
 *     cart value/items. NO email is sent from here — CartFlows already runs
 *     the recovery sequence; this is segmentation for long-term nurture.
 *   completed (recovered) cart → detach the "Abandoned Checkout" tag + note.
 *   any WooCommerce order reaching processing/completed → detach the tag
 *     (catches recoveries CartFlows misses, keeps segments honest).
 *
 * Traffic source: CartFlows' row has no attribution, so while the visitor is
 *   on checkout we copy WooCommerce's own Order Attribution cookie
 *   (`sbjs_current`, e.g. "ig / social" — the LAST NON-DIRECT touch, which can
 *   be weeks old) into option `osa_ca_sources` keyed by the CartFlows session
 *   id. Needs CartFlows' `wcf_ca_after_save_abandonment_data` action (present
 *   in 2.2.2); without it nothing is recorded. The push writes it into the
 *   note and, for IG/YouTube, an "Abandoned from: …" tag that recovery detaches.
 *
 * Idempotency: option `osa_ca_synced` maps cart id → last synced status, so
 * each state transition is processed exactly once, and CartFlows' own
 * abandoned → lost aging is not mistaken for a new abandonment
 * (osa_ca_next_action). Respects the table's
 * `unsubscribed` flag (those carts are never pushed into the CRM).
 *
 * Function prefix: osa_ca_* (no collision with the other modules).
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'OSA_CA_SYNC_LIMIT' ) ) {
	define( 'OSA_CA_SYNC_LIMIT', 200 ); // newest carts scanned per run.
}
if ( ! defined( 'OSA_CA_MAP_KEEP' ) ) {
	define( 'OSA_CA_MAP_KEEP', 500 ); // synced-state map entries kept.
}

/* -------------------------------------------------------------------------
 * 0) Remember the visitor's traffic source per CartFlows session. Runs inside
 *    CartFlows' checkout AJAX, the only moment the browser's cookies are here.
 * ---------------------------------------------------------------------- */
function osa_ca_remember_source( $session_id ) {
	$session_id = sanitize_key( (string) $session_id );
	$source     = osa_ca_parse_sbjs( isset( $_COOKIE['sbjs_current'] ) ? wp_unslash( $_COOKIE['sbjs_current'] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed + sanitized below.
	if ( ! $session_id || ! $source ) {
		return;
	}
	// lazy: unlocked read-modify-write — two checkouts saving in the same instant can drop one entry (~1–2 abandonments/day); upgrade = own table / row meta.
	$map = get_option( 'osa_ca_sources', array() );
	$map = is_array( $map ) ? $map : array();
	if ( ( $map[ $session_id ] ?? '' ) === $source ) {
		return; // CartFlows saves on every field blur — don't rewrite the option each time.
	}
	unset( $map[ $session_id ] );
	$map[ $session_id ] = $source; // newest last.
	if ( count( $map ) > OSA_CA_MAP_KEEP ) {
		$map = array_slice( $map, -OSA_CA_MAP_KEEP, null, true );
	}
	update_option( 'osa_ca_sources', $map, false );
}

/* -------------------------------------------------------------------------
 * 1) Hourly schedule (self-healing — reschedules if ever cleared).
 * ---------------------------------------------------------------------- */
function osa_ca_sync_schedule() {
	if ( ! wp_next_scheduled( 'osa_ca_sync_cron' ) ) {
		wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', 'osa_ca_sync_cron' );
	}
}

/* -------------------------------------------------------------------------
 * 2) The sync pass.
 * ---------------------------------------------------------------------- */
function osa_ca_sync() {
	global $wpdb;
	if ( ! function_exists( 'FluentCrmApi' ) ) {
		return;
	}
	$table = $wpdb->prefix . 'cartflows_ca_cart_abandonment';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
		return; // plugin removed — nothing to sync.
	}

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is $wpdb->prefix plus a literal.
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT id, session_id, email, cart_total, cart_contents, other_fields, order_status, unsubscribed
		 FROM {$table}
		 WHERE order_status IN ('abandoned','lost','completed')
		 ORDER BY id DESC LIMIT %d",
		OSA_CA_SYNC_LIMIT
	) );
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( ! $rows ) {
		return;
	}

	$map     = get_option( 'osa_ca_synced', array() );
	$map     = is_array( $map ) ? $map : array();
	$changed = false;

	foreach ( $rows as $row ) {
		$key    = (string) (int) $row->id;
		$state  = (string) $row->order_status;
		$action = osa_ca_next_action( $map[ $key ] ?? null, $state );
		if ( 'skip' === $action ) {
			continue;
		}

		try {
			if ( 'recover' === $action ) {
				osa_ca_mark_recovered( (string) $row->email, (float) $row->cart_total );
			} elseif ( 'push' === $action ) {
				osa_ca_push_abandoner( $row );
			}
			$map[ $key ] = $state;
			$changed     = true;
		} catch ( \Throwable $e ) { /* non-fatal — retry on the next pass. */ }
	}

	if ( $changed ) {
		// Prune to the newest N cart ids so the option stays small.
		if ( count( $map ) > OSA_CA_MAP_KEEP ) {
			krsort( $map, SORT_NUMERIC );
			$map = array_slice( $map, 0, OSA_CA_MAP_KEEP, true );
		}
		update_option( 'osa_ca_synced', $map, false );
	}
}

/**
 * What a cart's state change means for the CRM: skip | recover | push | record.
 *
 * CartFlows ages an `abandoned` cart to `lost` once its recovery emails are
 * all sent and `wcf_ca_cart_lost_time` days (default 30) have passed. That is
 * the SAME abandonment, already pushed — pushing again wrote a duplicate note
 * and re-attached the tag to contacts who had bought in the meantime. So
 * abandoned → lost only records the new state. A cart first seen as `lost`
 * (map pruned / never synced) has never been pushed, so it still is.
 */
function osa_ca_next_action( $prev, $state ) {
	if ( $prev === $state ) {
		return 'skip';
	}
	if ( 'completed' === $state ) {
		return 'recover';
	}
	if ( 'lost' === $state && 'abandoned' === $prev ) {
		return 'record';
	}
	return 'push';
}

/* -------------------------------------------------------------------------
 * 3) Abandoned/lost → contact + list + tag + note. Never sends email.
 * ---------------------------------------------------------------------- */
function osa_ca_push_abandoner( $row ) {
	$email = sanitize_email( (string) $row->email );
	if ( ! $email || ! is_email( $email ) ) {
		return;
	}
	if ( ! empty( $row->unsubscribed ) ) {
		return; // they opted out of recovery — don't push them into the CRM.
	}

	list( $first, $last ) = osa_ca_names( $row->other_fields );

	$existing = FluentCrmApi( 'contacts' )->getContact( $email );
	$payload  = array( 'email' => $email );
	if ( ! $existing ) {
		// New contact: checkout-form email = legitimate interest (matches the
		// established import behavior). Existing contacts keep their status.
		$payload['status'] = 'subscribed';
		$payload['source'] = 'Cart abandonment (CartFlows)';
	}
	if ( $first && ( ! $existing || empty( $existing->first_name ) ) ) {
		$payload['first_name'] = $first;
	}
	if ( $last && ( ! $existing || empty( $existing->last_name ) ) ) {
		$payload['last_name'] = $last;
	}
	$contact = FluentCrmApi( 'contacts' )->createOrUpdate( $payload );
	if ( ! $contact ) {
		return;
	}

	$list = \FluentCrm\App\Models\Lists::where( 'slug', 'newsletter' )->first();
	if ( $list ) {
		$contact->attachLists( array( $list->id ) );
	}
	$sources = get_option( 'osa_ca_sources', array() );
	$source  = is_array( $sources ) ? (string) ( $sources[ sanitize_key( (string) ( $row->session_id ?? '' ) ) ] ?? '' ) : '';

	if ( function_exists( 'osa_capture_get_tag' ) ) {
		$tags = array( array( 'abandoned-checkout', 'Abandoned Checkout' ) );
		$st   = osa_ca_source_tag( $source );
		if ( $st ) {
			$tags[] = $st;
		}
		$ids = array();
		foreach ( $tags as $t ) {
			$tag = osa_capture_get_tag( $t[0], $t[1] );
			if ( $tag ) {
				$ids[] = $tag->id;
			}
		}
		if ( $ids ) {
			$contact->attachTags( $ids );
		}
	}

	if ( class_exists( '\FluentCrm\App\Models\SubscriberNote' ) ) {
		\FluentCrm\App\Models\SubscriberNote::create( array(
			'subscriber_id' => $contact->id,
			'type'          => 'note',
			'title'         => 'Abandoned checkout',
			'description'   => 'Cart $' . number_format( (float) $row->cart_total, 2 )
				. ' — ' . osa_ca_items_text( $row->cart_contents )
				. ( $source ? ' — last non-direct source: ' . $source : '' )
				. ' [cart #' . (int) $row->id . ']',
		) );
	}
}

/* -------------------------------------------------------------------------
 * 4) Recovered → detach the tag + note (cart-table path and live-order path).
 * ---------------------------------------------------------------------- */
function osa_ca_mark_recovered( $email, $total = 0 ) {
	$email = sanitize_email( $email );
	if ( ! $email || ! is_email( $email ) || ! function_exists( 'FluentCrmApi' ) ) {
		return;
	}
	$contact = FluentCrmApi( 'contacts' )->getContact( $email );
	if ( ! $contact || ! $contact->tags || ! $contact->tags->pluck( 'slug' )->contains( 'abandoned-checkout' ) ) {
		return;
	}
	$ids = \FluentCrm\App\Models\Tag::whereIn( 'slug', array( 'abandoned-checkout', 'abandoned-src-instagram', 'abandoned-src-youtube' ) )->pluck( 'id' )->all();
	if ( $ids ) {
		$contact->detachTags( $ids );
	}
	if ( class_exists( '\FluentCrm\App\Models\SubscriberNote' ) ) {
		\FluentCrm\App\Models\SubscriberNote::create( array(
			'subscriber_id' => $contact->id,
			'type'          => 'note',
			'title'         => 'Checkout recovered',
			'description'   => 'Completed checkout' . ( $total ? ' ($' . number_format( (float) $total, 2 ) . ')' : '' ) . ' — Abandoned Checkout tag removed.',
		) );
	}
}

function osa_ca_order_recovered( $order_id ) {
	if ( ! function_exists( 'wc_get_order' ) ) {
		return;
	}
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof \WC_Order ) {
		return;
	}
	try {
		osa_ca_mark_recovered( (string) $order->get_billing_email(), (float) $order->get_total() );
	} catch ( \Throwable $e ) { /* non-fatal. */ }
}

/* -------------------------------------------------------------------------
 * 5) Helpers — defensive parsing of CartFlows' serialized columns.
 * ---------------------------------------------------------------------- */
/**
 * WooCommerce Order Attribution's sourcebuster cookie → "source / medium".
 * Cookie looks like "typ=utm|||src=ig|||mdm=social|||cmp=…". Direct / unknown
 * visits return '' (nothing worth recording).
 */
function osa_ca_parse_sbjs( $raw ) {
	$f = array();
	foreach ( explode( '|||', (string) $raw ) as $pair ) {
		$kv = explode( '=', $pair, 2 );
		if ( 2 === count( $kv ) ) {
			$f[ $kv[0] ] = trim( $kv[1] );
		}
	}
	$src = strtolower( $f['src'] ?? '' );
	if ( '' === $src || '(direct)' === $src || '(none)' === $src ) {
		return '';
	}
	$mdm = strtolower( $f['mdm'] ?? '' );
	$out = $src . ( '' !== $mdm && '(none)' !== $mdm ? ' / ' . $mdm : '' );
	return substr( preg_replace( '/[^a-z0-9 .\/_-]/', '', $out ), 0, 80 );
}

/** Source → [slug, title] of the FluentCRM tag to attach, or null. */
function osa_ca_source_tag( $source ) {
	$src = strtok( (string) $source, ' ' );
	if ( 'ig' === $src || false !== strpos( (string) $src, 'instagram.com' ) ) {
		return array( 'abandoned-src-instagram', 'Abandoned from: Instagram' );
	}
	if ( false !== strpos( (string) $src, 'youtube.com' ) || 'youtu.be' === $src || 'youtube' === $src || 'yt' === $src ) {
		return array( 'abandoned-src-youtube', 'Abandoned from: YouTube' );
	}
	return null;
}

function osa_ca_names( $other_fields ) {
	$d = is_string( $other_fields ) ? @unserialize( $other_fields, array( 'allowed_classes' => false ) ) : null;
	if ( ! is_array( $d ) ) {
		return array( '', '' );
	}
	$first = $d['wcf_shipping_first_name'] ?? $d['wcf_first_name'] ?? $d['wcf_billing_first_name'] ?? '';
	$last  = $d['wcf_shipping_last_name'] ?? $d['wcf_last_name'] ?? $d['wcf_billing_last_name'] ?? '';
	return array( sanitize_text_field( (string) $first ), sanitize_text_field( (string) $last ) );
}

function osa_ca_items_text( $cart_contents ) {
	$d = is_string( $cart_contents ) ? @unserialize( $cart_contents, array( 'allowed_classes' => false ) ) : null;
	if ( ! is_array( $d ) || ! $d ) {
		return '(cart contents unavailable)';
	}
	$parts = array();
	foreach ( $d as $item ) {
		if ( ! is_array( $item ) || empty( $item['product_id'] ) ) {
			continue;
		}
		$title = get_the_title( (int) $item['product_id'] );
		$title = $title ? $title : 'Product #' . (int) $item['product_id'];
		$qty   = isset( $item['quantity'] ) ? (int) $item['quantity'] : 1;
		$parts[] = $title . ( $qty > 1 ? ' ×' . $qty : '' );
	}
	return $parts ? implode( ', ', $parts ) : '(cart contents unavailable)';
}

/** The hooks. Plugin::boot() calls this while the module runs. */
function osa_ca_register() {
	add_action( 'wcf_ca_after_save_abandonment_data', 'osa_ca_remember_source', 10, 1 );
	add_action( 'init', 'osa_ca_sync_schedule' );
	add_action( 'osa_ca_sync_cron', 'osa_ca_sync' );
	add_action( 'woocommerce_order_status_processing', 'osa_ca_order_recovered', 30, 1 );
	add_action( 'woocommerce_order_status_completed', 'osa_ca_order_recovered', 30, 1 );
}
