<?php
/**
 * Growth — POS events (dual reporting during the FluentCRM -> POS move)
 *
 * The marketing CRM is moving into the POS. Until FluentCRM is switched off the
 * site "reports twice": every FluentCRM write the site already does stays exactly
 * as it was, and the same fact is also handed to ffl-core's website -> POS event
 * queue (\FflCore\Pos\Events). Once FluentCRM is gone the events are all there
 * is. This module is only the hand-off: a guarded emit, four pure payload
 * builders, and the switch that says which emails the POS sends instead of the
 * site. It changes nothing a visitor can see and sends nothing itself (emit()
 * only enqueues; the HTTP happens in an Action Scheduler job).
 *
 * Neither the emit nor the listeners depend on a module's switch:
 * the plugin loads this file at every boot and registers the listeners whenever
 * FluentCRM is there (Plugin::boot_pos_reports()). The emit needs the POS connection only. ffl-core
 * absent, too old (no Events class) or not connected to a POS = the call returns
 * false and the request carries on. The class is probed with class_exists and the
 * type strings are literals, so no ffl-core file is loaded and no ffl-core
 * constant is required.
 *
 * Callers: capture.php (contact.subscribed, alert.requested back_in_stock),
 * modelalerts' branch of the same AJAX handler (contact.subscribed and
 * alert.requested model), newarrivals.php (product.listed), and the two FluentCRM
 * listeners at the end of this file: Fluent Forms sign-ups (contact.subscribed for
 * every sign-up a Fluent Forms -> FluentCRM feed puts on the list) and contacts
 * FluentCRM stops mailing (contact.unsubscribed).
 *
 * Function prefix: osa_pos_*.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queue one event for the POS. Never throws, never blocks the caller's request.
 *
 * @param string              $type 'contact.subscribed' | 'contact.unsubscribed' | 'alert.requested' | 'product.listed'.
 * @param array<string,mixed> $data Payload from the builders below; empty = nothing to say.
 * @return bool True only when ffl-core queued it.
 */
function osa_pos_emit( $type, array $data ) {
	if ( ! $data || ! class_exists( '\FflCore\Pos\Events' ) ) {
		return false;
	}
	try {
		return (bool) \FflCore\Pos\Events::emit( (string) $type, $data );
	} catch ( \Throwable $e ) {
		return false;
	}
}

/**
 * The emails the POS can send instead of the site. An email listed here that the
 * store switched to the POS is not sent, nor scheduled, by the site. Reviews and
 * back-in-stock need no switch of their own: their modules only send, so
 * switching the module off hands them over.
 */
const OSA_POS_SENDS = array(
	'welcome'      => 'ffl_core_pos_sends_welcome',      // the welcome email and the coupon's last-day reminder
	'new_arrivals' => 'ffl_core_pos_sends_new_arrivals', // the digest, model-alert versions included
);

/**
 * Does the site send this email itself? Not once the store has switched it to
 * the POS, and never without FluentCRM: its suppression list is the only one the
 * site can read, so without it the site cannot tell who must not be mailed. A
 * switch counts only while a POS is connected: with none, nobody else would send.
 *
 * @param string $email A key of OSA_POS_SENDS.
 */
function osa_pos_site_sends( $email ) {
	if ( ! function_exists( 'FluentCrmApi' ) || ! isset( OSA_POS_SENDS[ $email ] ) ) {
		return false;
	}
	return ! get_option( OSA_POS_SENDS[ $email ], false ) || ! osa_pos_connected();
}

/** Is the shop connected to a POS? False when ffl-core's connection class is not there. */
function osa_pos_connected() {
	return class_exists( '\FflCore\Pos\Connection' ) && \FflCore\Pos\Connection::configured();
}

/** Trim + cut to $max characters (multibyte-safe where mbstring exists). */
function osa_pos_clip( $value, $max ) {
	$value = trim( (string) $value );
	if ( function_exists( 'mb_substr' ) ) {
		return mb_substr( $value, 0, $max );
	}
	return substr( $value, 0, $max );
}

/** http(s) URLs only (no javascript:, data:, relative); '' otherwise. Cut to 500. */
function osa_pos_clean_url( $url ) {
	$url = trim( (string) $url );
	return preg_match( '#^https?://#i', $url ) ? osa_pos_clip( $url, 500 ) : '';
}

/** The unique [a-z0-9-]{1,$max} strings among $values, in order; anything else dropped. */
function osa_pos_slugs( $values, $max ) {
	$out = array();
	foreach ( (array) $values as $slug ) {
		$slug = (string) $slug;
		if ( preg_match( '/^[a-z0-9-]{1,' . (int) $max . '}$/', $slug ) && ! in_array( $slug, $out, true ) ) {
			$out[] = $slug;
		}
	}
	return $out;
}

/** Drop '' / null / 0 / empty-array entries; keeps the insertion order. */
function osa_pos_compact( array $data ) {
	return array_filter(
		$data,
		function ( $v ) {
			return ! ( '' === $v || null === $v || 0 === $v || array() === $v );
		}
	);
}

/**
 * Payload of `contact.subscribed`.
 *
 * @param array $in email, source, tags (slugs), interests (slugs), first_name, last_name,
 *                  page_url, ip.
 * @return array<string,mixed> empty when there is no email.
 */
function osa_pos_subscribed_payload( array $in ) {
	$email = strtolower( trim( isset( $in['email'] ) ? (string) $in['email'] : '' ) );
	if ( '' === $email ) {
		return array();
	}
	return osa_pos_compact(
		array(
			'email'      => $email,
			'first_name' => osa_pos_clip( isset( $in['first_name'] ) ? $in['first_name'] : '', 140 ),
			'last_name'  => osa_pos_clip( isset( $in['last_name'] ) ? $in['last_name'] : '', 140 ),
			'source'     => osa_pos_clip( isset( $in['source'] ) ? $in['source'] : '', 140 ),
			'page_url'   => osa_pos_clean_url( isset( $in['page_url'] ) ? $in['page_url'] : '' ),
			'ip'         => osa_pos_clip( isset( $in['ip'] ) ? $in['ip'] : '', 45 ),
			'tags'       => osa_pos_slugs( isset( $in['tags'] ) ? $in['tags'] : array(), 60 ),
			// The POS tags these interest-<slug>; 50 keeps that inside its 60-character slug.
			'interests'  => osa_pos_slugs( isset( $in['interests'] ) ? $in['interests'] : array(), 50 ),
		)
	);
}

/**
 * Payload of `contact.unsubscribed`.
 *
 * @param array $in email, status (FluentCRM's: unsubscribed, bounced, complained or
 *                  spammed, which the POS knows as complained), reason.
 * @return array<string,mixed> empty when there is no email or the contact is still mailable.
 */
function osa_pos_unsubscribed_payload( array $in ) {
	$email  = strtolower( trim( isset( $in['email'] ) ? (string) $in['email'] : '' ) );
	$status = isset( $in['status'] ) ? (string) $in['status'] : '';
	$status = 'spammed' === $status ? 'complained' : $status;
	if ( '' === $email || ! in_array( $status, array( 'unsubscribed', 'bounced', 'complained' ), true ) ) {
		return array();
	}
	return osa_pos_compact(
		array(
			'email'  => $email,
			'status' => $status,
			'reason' => osa_pos_clip( isset( $in['reason'] ) && is_scalar( $in['reason'] ) ? $in['reason'] : '', 140 ),
		)
	);
}

/**
 * Payload of `product.listed`. Only what exists the moment a product is
 * published: WooCommerce writes the rest of its data afterwards.
 *
 * @return array<string,mixed> empty without a product id.
 */
function osa_pos_listed_payload( $product_id, $sku ) {
	$product_id = max( 0, (int) $product_id );
	if ( ! $product_id ) {
		return array();
	}
	return osa_pos_compact(
		array(
			'product_id' => $product_id,
			'sku'        => osa_pos_clip( is_scalar( $sku ) ? $sku : '', 140 ),
		)
	);
}

/**
 * Payload of `alert.requested`.
 *
 * @param array $in email, kind ('back_in_stock'|'model'), sku, product_id, product_name,
 *                  url, model_key, model_label.
 * @return array<string,mixed> empty when there is no email or the kind is unknown.
 */
function osa_pos_alert_payload( array $in ) {
	$email = strtolower( trim( isset( $in['email'] ) ? (string) $in['email'] : '' ) );
	$kind  = isset( $in['kind'] ) ? (string) $in['kind'] : '';
	if ( '' === $email || ! in_array( $kind, array( 'back_in_stock', 'model' ), true ) ) {
		return array();
	}
	return osa_pos_compact(
		array(
			'email'        => $email,
			'kind'         => $kind,
			'sku'          => osa_pos_clip( isset( $in['sku'] ) ? $in['sku'] : '', 140 ),
			'product_id'   => isset( $in['product_id'] ) ? max( 0, (int) $in['product_id'] ) : 0,
			'product_name' => osa_pos_clip( isset( $in['product_name'] ) ? $in['product_name'] : '', 140 ),
			'url'          => osa_pos_clean_url( isset( $in['url'] ) ? $in['url'] : '' ),
			'model_key'    => osa_pos_clip( isset( $in['model_key'] ) ? $in['model_key'] : '', 140 ),
			'model_label'  => osa_pos_clip( isset( $in['model_label'] ) ? $in['model_label'] : '', 140 ),
		)
	);
}

/**
 * The visitor's IP, resolved the way modelalerts.php resolves it for its rate
 * limit (WooCommerce reads the proxy headers before REMOTE_ADDR).
 */
function osa_pos_client_ip() {
	if ( class_exists( 'WC_Geolocation' ) ) {
		return (string) WC_Geolocation::get_ip_address();
	}
	return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
}

/*
 * Fluent Forms sign-ups (a store's Insider form). A Fluent Forms feed writes straight
 * into FluentCRM, past capture.php, so without this listener those people reach
 * the POS only when the FluentCRM import is re-run. FluentCRM fires these two
 * actions once its feed has created or updated the contact; reporting from here
 * means the POS hears exactly what FluentCRM accepted (status, tags, lists).
 *
 * lazy: hangs off FluentCRM's own actions, so it goes when FluentCRM goes; by then
 * the form needs a new destination anyway (its feed points at FluentCRM tag and
 * list ids). A double opt-in feed's later confirmation is not seen here (none of
 * the live feeds uses double opt-in).
 */

/**
 * Report one Fluent Forms sign-up. Never throws into the form submission.
 *
 * @param object $subscriber FluentCRM Subscriber, after the feed wrote it.
 * @param object $entry      Fluent Forms submission (ip, source_url).
 * @param object $form       Fluent Forms form (title).
 */
function osa_pos_fluentform_signup( $subscriber, $entry = null, $form = null ) {
	try {
		if ( ! is_object( $subscriber ) || 'subscribed' !== (string) $subscriber->status ) {
			return; // pending (double opt-in) or still suppressed: nothing was subscribed
		}
		$tags = array();
		foreach ( array( 'tags', 'lists' ) as $relation ) { // the POS keeps a list as a tag of the same slug, like the import
			foreach ( $subscriber->$relation()->get() as $row ) {
				$slug = (string) $row->slug;
				if ( 0 !== strpos( $slug, 'sent-' ) && 0 !== strpos( $slug, 'opened-' ) ) { // campaign tracking, not tags (the importer skips them too)
					$tags[] = $slug;
				}
			}
		}
		$custom = (array) $subscriber->custom_fields();
		osa_pos_emit( 'contact.subscribed', osa_pos_subscribed_payload( array(
			'email'      => $subscriber->email,
			'first_name' => $subscriber->first_name,
			'last_name'  => $subscriber->last_name,
			'source'     => 'Fluent Forms: ' . ( is_object( $form ) ? (string) $form->title : '' ),
			'page_url'   => is_object( $entry ) ? (string) $entry->source_url : '',
			'ip'         => is_object( $entry ) ? (string) $entry->ip : '',
			'tags'       => $tags,
			'interests'  => osa_pos_interest_slugs( isset( $custom['interests'] ) ? $custom['interests'] : array() ),
		) ) );
	} catch ( \Throwable $e ) {
		error_log( 'osa-growth: Fluent Forms sign-up not reported to the POS: ' . get_class( $e ) );
	}
}

/**
 * A FluentCRM `interests` value (checkbox list, or one string) as slugs, split and
 * slugged exactly as the POS importer does (so "Vintage & collectible" is
 * vintage-collectible on both paths).
 */
function osa_pos_interest_slugs( $value ) {
	$values = is_array( $value ) ? $value : preg_split( '/[,;|\n]+/', (string) $value );
	$out    = array();
	foreach ( $values as $v ) {
		$slug = trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $v ) ), '-' );
		if ( '' !== $slug ) {
			$out[] = $slug;
		}
	}
	return $out;
}

/*
 * Contacts FluentCRM stops mailing: unsubscribed (the link in an email, the
 * List-Unsubscribe header, an admin), bounced or complained (the mail service's
 * webhook), or imported that way. Without this the POS keeps mailing them.
 *
 * FluentCRM fires its status actions the moment the status is saved and writes
 * the reason (contact meta) a few lines later, so the listener only takes note
 * and the report goes out at `shutdown`, when the reason is there. One report
 * per contact and request, for the status the request ended on.
 *
 * lazy: a bounce or complaint for an address FluentCRM has no contact for is
 * stored without any action firing (ExternalPages::recordUnsubscribe ->
 * Subscriber::store), so it goes unreported; closing that needs the POS to take
 * the mail service's webhook itself.
 */

/** FluentCRM's statuses that mean "do not mail". */
const OSA_POS_SUPPRESSED = array( 'unsubscribed', 'bounced', 'complained', 'spammed' );

/**
 * Take note of a contact FluentCRM just created or moved to another status.
 * Never throws into FluentCRM; sends nothing itself.
 *
 * @param object $subscriber FluentCRM Subscriber, after the status was saved.
 */
function osa_pos_contact_status( $subscriber ) {
	try {
		$email = is_object( $subscriber ) ? strtolower( trim( (string) $subscriber->email ) ) : '';
		if ( '' === $email ) {
			return;
		}
		if ( in_array( (string) $subscriber->status, OSA_POS_SUPPRESSED, true ) ) {
			$GLOBALS['osa_pos_suppressed'][ $email ] = array( (int) $subscriber->id, (string) $subscriber->status );
		} else {
			unset( $GLOBALS['osa_pos_suppressed'][ $email ] ); // mailable again before the request ended: nothing to report
		}
	} catch ( \Throwable $e ) {
		error_log( 'osa-growth: contact status change not noted for the POS: ' . get_class( $e ) );
	}
}

/**
 * The contacts an import created. A silent import fires no per-contact action.
 *
 * @param mixed $subscribers FluentCRM Subscriber models; the model itself when the
 *                           import created exactly one (do_action() unwraps a
 *                           one-element array that holds an object).
 */
function osa_pos_contacts_imported( $subscribers ) {
	if ( is_object( $subscribers ) && ! empty( $subscribers->email ) ) {
		$subscribers = array( $subscribers );
	}
	if ( is_iterable( $subscribers ) ) {
		foreach ( $subscribers as $subscriber ) {
			osa_pos_contact_status( $subscriber );
		}
	}
}

/** Report the contacts noted above, each with the reason FluentCRM stored. Runs at `shutdown`; never throws. */
function osa_pos_report_suppressed() {
	$noted                         = isset( $GLOBALS['osa_pos_suppressed'] ) ? (array) $GLOBALS['osa_pos_suppressed'] : array();
	$GLOBALS['osa_pos_suppressed'] = array();
	foreach ( $noted as $email => $contact ) {
		try {
			list( $id, $status ) = $contact;
			// Where FluentCRM keeps it: the visitor's answer for an unsubscribe, the mail service's diagnostic otherwise.
			$key = 'unsubscribed' === $status ? 'unsubscribe_reason' : 'reason';
			osa_pos_emit(
				'contact.unsubscribed',
				osa_pos_unsubscribed_payload(
					array(
						'email'  => $email,
						'status' => $status,
						'reason' => $id && function_exists( 'fluentcrm_get_subscriber_meta' ) ? fluentcrm_get_subscriber_meta( $id, $key, '' ) : '',
					)
				)
			);
		} catch ( \Throwable $e ) {
			error_log( 'osa-growth: unsubscribe not reported to the POS: ' . get_class( $e ) );
		}
	}
}

/** The hooks. Plugin::boot_pos_reports() calls this whenever FluentCRM is there, whatever the modules' switches. */
function osa_pos_register() {
	add_action( 'fluent_crm/contact_added_by_fluentform', 'osa_pos_fluentform_signup', 20, 4 );
	add_action( 'fluent_crm/contact_updated_by_fluentform', 'osa_pos_fluentform_signup', 20, 4 );

	// A status change fires both of FluentCRM's actions; listening to both costs
	// nothing (one note per contact) and survives a version that fires only one.
	add_action( 'fluent_crm/subscriber_status_changed', 'osa_pos_contact_status', 20, 1 );
	foreach ( OSA_POS_SUPPRESSED as $status ) {
		add_action( 'fluentcrm_subscriber_status_to_' . $status, 'osa_pos_contact_status', 20, 1 );
	}
	// A contact created already suppressed changes no status, so fires neither.
	add_action( 'fluent_crm/contact_created', 'osa_pos_contact_status', 20, 1 );
	add_action( 'fluentcrm_contacts_imported_bulk', 'osa_pos_contacts_imported', 20, 1 );
	add_action( 'shutdown', 'osa_pos_report_suppressed' );
}
