<?php
/**
 * We Buy Guns submission: field validation and notification
 * email composition. Pure functions — no hooks, no I/O — so SellAjax stays a
 * thin transport layer and this logic is unit-testable without WordPress.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class SellSubmission {

	/**
	 * Firearm types the seller can pick. Keys are the submitted values,
	 * values are the display labels (form options + email body).
	 */
	public const TYPES = array(
		'pistol'         => 'Pistol',
		'revolver'       => 'Revolver',
		'rifle'          => 'Rifle',
		'shotgun'        => 'Shotgun',
		'receiver_frame' => 'Receiver / Frame',
		'other'          => 'Other',
	);

	/**
	 * Seller-facing condition scale — the six grades a seller picks from, each
	 * with the plain-English explanation shown beside it.
	 *
	 * DELIBERATELY NOT derived from the catalog's Condition::TERMS (user
	 * decision, 2026-08-29): the catalog grades a firearm we have in hand on a
	 * five-step scale, while a seller describing a gun sight-unseen needs the
	 * wider vocabulary — a "Poor" step below our lowest catalog grade and an
	 * explicit "Unknown" escape hatch. The two scales are therefore independent
	 * and a seller's grade is a claim to verify on arrival, never a catalog
	 * value: mapping one to the other is a human judgement, so do not wire this
	 * list back into pa_condition without a fresh decision.
	 *
	 * @var array<string,array{label:string,help:string}>
	 */
	public const SELLER_CONDITIONS = array(
		'excellent' => array(
			'label' => 'Excellent',
			'help'  => 'The firearm is in near-new condition, with 95% or higher of its original finish remaining. It shows minimal to no wear and functions flawlessly. Only about 3% of used firearms fall into this category.',
		),
		'very-good' => array(
			'label' => 'Very good',
			'help'  => 'The firearm retains 90%–94% of its original condition. It may have slight cosmetic blemishes but remains fully functional with no mechanical issues. Roughly 10% of used firearms meet this standard.',
		),
		'good'      => array(
			'label' => 'Good',
			'help'  => 'This condition reflects 80%–90% overall quality. The firearm may have minor wear such as light scratches, dings, or some finish loss. Wood should be free of cracks, and metal surfaces should not show rust or pitting.',
		),
		'fair'      => array(
			'label' => 'Fair',
			'help'  => 'With 60%–79% of its original condition, the firearm shows heavy cosmetic wear such as rust, pitting, or cracked wood components (if applicable). Despite its appearance, it remains mechanically sound. Around 30% of used firearms fall into this category.',
		),
		'poor'      => array(
			'label' => 'Poor',
			'help'  => 'Condition is below 60%. The firearm has significant cosmetic damage, is not operational, and/or is missing components. Approximately 7% of used firearms fall into this group.',
		),
		'unknown'   => array(
			'label' => 'Unknown',
			'help'  => 'The condition either cannot be determined or doesn’t fit into the above categories. Please provide a detailed explanation in the additional details field.',
		),
	);

	/**
	 * How the seller wants to hear back.
	 *
	 * @var array<string,array{label:string}>
	 */
	public const CONTACT_METHODS = array(
		'email' => array( 'label' => 'Email' ),
		'phone' => array( 'label' => 'Phone call' ),
		'text'  => array( 'label' => 'Text message' ),
	);

	/**
	 * US ZIP, 5 or 9 digit. Body only (no delimiters, no anchors) so PHP and
	 * JavaScript can both build their own matcher from this one string.
	 */
	public const ZIP_PATTERN = '\d{5}(-\d{4})?';

	public const MAX_MANUFACTURER = 80;
	public const MAX_MODEL        = 80;
	public const MAX_CALIBER      = 40;
	public const MAX_ACCESSORIES  = 1000;
	public const MAX_SERIAL       = 50;
	public const MAX_EMAIL        = 100;
	public const MAX_PHONE        = 30;
	public const MAX_NAME         = 100;
	public const MAX_ADDRESS      = 120;
	public const MAX_ADDRESS2     = 60;
	public const MAX_CITY         = 60;
	public const MAX_ZIP          = 10;
	public const MAX_DETAILS      = 2000;

	/**
	 * Contact methods as slug => label, for rendering a picker.
	 *
	 * @return array<string,string>
	 */
	public static function contact_method_options(): array {
		return array_map(
			static fn( array $spec ): string => $spec['label'],
			self::CONTACT_METHODS
		);
	}

	/**
	 * Condition options, slug => display name, from the seller-facing scale.
	 * See SELLER_CONDITIONS for why this is not the catalog's grade list.
	 *
	 * @return array<string,string>
	 */
	public static function condition_options(): array {
		// Compile-time constant, so the map is stable for the process — build it
		// once (called twice per submit plus once per form render).
		static $out = null;
		if ( null === $out ) {
			$out = array();
			foreach ( self::SELLER_CONDITIONS as $slug => $spec ) {
				$out[ $slug ] = (string) $spec['label'];
			}
		}
		return $out;
	}

	/**
	 * Validate + sanitize the submitted fields ($_POST shape, slashed).
	 *
	 * @return array{data: array<string,string>, errors: array<string,string>}
	 */
	public static function from_post( array $post ): array {
		$errors = array();
		$data   = array();

		$text = static function ( string $key ) use ( $post ): string {
			return isset( $post[ $key ] )
				? trim( sanitize_text_field( wp_unslash( (string) $post[ $key ] ) ) )
				: '';
		};

		$type = $text( 'firearm_type' );
		if ( ! isset( self::TYPES[ $type ] ) ) {
			$errors['firearm_type'] = __( 'Please choose a firearm type.', 'opengunstore' );
		}
		$data['firearm_type'] = isset( self::TYPES[ $type ] ) ? $type : '';

		foreach ( array(
			'manufacturer' => self::MAX_MANUFACTURER,
			'model'        => self::MAX_MODEL,
			'caliber'      => self::MAX_CALIBER,
		) as $field => $max ) {
			$v = $text( $field );
			if ( '' === $v ) {
				$errors[ $field ] = __( 'Required.', 'opengunstore' );
			} elseif ( mb_strlen( $v ) > $max ) {
				/* translators: %d: maximum number of characters. */
				$errors[ $field ] = sprintf( __( 'Too long (%d characters max).', 'opengunstore' ), $max );
			}
			$data[ $field ] = $v;
		}

		$condition  = $text( 'condition' );
		$conditions = self::condition_options();
		if ( ! isset( $conditions[ $condition ] ) ) {
			$errors['condition'] = __( 'Please choose a condition.', 'opengunstore' );
		}
		$data['condition'] = isset( $conditions[ $condition ] ) ? $condition : '';

		$accessories = isset( $post['accessories'] )
			? trim( sanitize_textarea_field( wp_unslash( (string) $post['accessories'] ) ) )
			: '';
		if ( mb_strlen( $accessories ) > self::MAX_ACCESSORIES ) {
			/* translators: %d: maximum number of characters. */
			$errors['accessories'] = sprintf( __( 'Too long (%d characters max).', 'opengunstore' ), self::MAX_ACCESSORIES );
		}
		$data['accessories'] = $accessories;

		$serial = $text( 'serial' );
		if ( mb_strlen( $serial ) > self::MAX_SERIAL ) {
			/* translators: %d: maximum number of characters. */
			$errors['serial'] = sprintf( __( 'Too long (%d characters max).', 'opengunstore' ), self::MAX_SERIAL );
		}
		$data['serial'] = $serial;

		$box = $text( 'original_box' );
		if ( 'yes' !== $box && 'no' !== $box ) {
			$errors['original_box'] = __( 'Please tell us if the original box is included.', 'opengunstore' );
		}
		$data['original_box'] = $box;

		$details = isset( $post['details'] )
			? trim( sanitize_textarea_field( wp_unslash( (string) $post['details'] ) ) )
			: '';
		if ( mb_strlen( $details ) > self::MAX_DETAILS ) {
			/* translators: %d: maximum number of characters. */
			$errors['details'] = sprintf( __( 'Too long (%d characters max).', 'opengunstore' ), self::MAX_DETAILS );
		}
		$data['details'] = $details;

		// Seller identity + where the firearm is. Required so an offer can be
		// quoted against the seller's state (shipping and transfer rules differ)
		// without a follow-up email.
		foreach ( array(
			'name'      => self::MAX_NAME,
			'address_1' => self::MAX_ADDRESS,
			'city'      => self::MAX_CITY,
		) as $field => $max ) {
			$v = $text( $field );
			if ( '' === $v ) {
				$errors[ $field ] = __( 'Required.', 'opengunstore' );
			} elseif ( mb_strlen( $v ) > $max ) {
				/* translators: %d: maximum number of characters. */
				$errors[ $field ] = sprintf( __( 'Too long (%d characters max).', 'opengunstore' ), $max );
			}
			$data[ $field ] = $v;
		}

		$address_2 = $text( 'address_2' );
		if ( mb_strlen( $address_2 ) > self::MAX_ADDRESS2 ) {
			/* translators: %d: maximum number of characters. */
			$errors['address_2'] = sprintf( __( 'Too long (%d characters max).', 'opengunstore' ), self::MAX_ADDRESS2 );
		}
		$data['address_2'] = $address_2;

		// Normalized through the same canonical helper the ship-restriction
		// check uses, so a state that passes here is one that code can read.
		$state = RestrictedStates::normalize_state( $text( 'state' ) );
		if ( '' === $state ) {
			$errors['state'] = __( 'Please choose your state.', 'opengunstore' );
		}
		$data['state'] = $state;

		$zip = $text( 'zip' );
		if ( '' === $zip ) {
			$errors['zip'] = __( 'Required.', 'opengunstore' );
		} elseif ( ! preg_match( '/^' . self::ZIP_PATTERN . '$/', $zip ) ) {
			$errors['zip'] = __( 'Please enter a 5- or 9-digit US ZIP code.', 'opengunstore' );
		}
		$data['zip'] = $zip;

		$contact_method = $text( 'preferred_contact' );
		if ( ! isset( self::CONTACT_METHODS[ $contact_method ] ) ) {
			$errors['preferred_contact'] = __( 'Please choose how we should reach you.', 'opengunstore' );
			$contact_method             = '';
		}
		$data['preferred_contact'] = $contact_method;

		$email = $text( 'email' );
		if ( '' === $email || ! is_email( $email ) ) {
			$errors['email'] = __( 'Please enter a valid email address.', 'opengunstore' );
		} elseif ( mb_strlen( $email ) > self::MAX_EMAIL ) {
			/* translators: %d: maximum number of characters. */
			$errors['email'] = sprintf( __( 'Too long (%d characters max).', 'opengunstore' ), self::MAX_EMAIL );
		}
		$data['email'] = $email;

		$phone = $text( 'phone' );
		if ( '' === $phone ) {
			$errors['phone'] = __( 'Required.', 'opengunstore' );
		} elseif ( mb_strlen( $phone ) > self::MAX_PHONE ) {
			/* translators: %d: maximum number of characters. */
			$errors['phone'] = sprintf( __( 'Too long (%d characters max).', 'opengunstore' ), self::MAX_PHONE );
		} elseif ( ! preg_match( '/^[0-9+()\-. ]*$/', $phone ) ) {
			$errors['phone'] = __( 'Please use digits, spaces, and + ( ) - . only.', 'opengunstore' );
		}
		$data['phone'] = $phone;

		$ack = isset( $post['acknowledge'] ) ? trim( (string) wp_unslash( (string) $post['acknowledge'] ) ) : '';
		if ( '1' !== $ack ) {
			$errors['acknowledge'] = __( 'Please confirm the information is accurate and you are the lawful owner.', 'opengunstore' );
		}

		return array(
			'data'   => $data,
			'errors' => $errors,
		);
	}

	/**
	 * Compose the staff notification email. Pure string building — the caller
	 * supplies everything environment-derived (recipient, photo URLs, date,
	 * IP) so this stays testable.
	 *
	 * @param array<string,string> $data       Clean data from from_post().
	 * @param string[]             $photo_urls Capability-gated download URLs.
	 * @param string               $ref        Reference code (make_ref()).
	 * @param array                $meta       {recipient, store, date, ip, page, retention_days}.
	 *
	 * @return array{to:string,subject:string,body:string,headers:string[]}
	 */
	public static function compose_email( array $data, array $photo_urls, string $ref, array $meta ): array {
		// One line: a newline in a subject would start a new mail header.
		$store = trim( str_replace( array( "\r", "\n" ), ' ', (string) ( $meta['store'] ?? '' ) ) );
		$conditions      = self::condition_options();
		$type_label      = self::TYPES[ $data['firearm_type'] ] ?? $data['firearm_type'];
		$condition_label = $conditions[ $data['condition'] ] ?? $data['condition'];
		$retention_days  = (int) ( $meta['retention_days'] ?? 0 );

		$lines   = array();
		$lines[] = sprintf( 'New "We Buy Guns" submission %s — %s', $ref, (string) ( $meta['date'] ?? '' ) );
		$lines[] = '';
		$lines[] = 'FIREARM';
		$lines[] = '  Type:          ' . $type_label;
		$lines[] = '  Condition:     ' . $condition_label;
		$lines[] = '  Manufacturer:  ' . $data['manufacturer'];
		$lines[] = '  Model:         ' . $data['model'];
		$lines[] = '  Caliber:       ' . $data['caliber'];
		$lines[] = '  Original box:  ' . ( 'yes' === $data['original_box'] ? 'Yes' : 'No' );
		$lines[] = '  Serial number: ' . ( '' !== $data['serial'] ? $data['serial'] : '(not provided)' );
		if ( '' !== $data['accessories'] ) {
			$lines[] = '  Accessories:';
			foreach ( explode( "\n", $data['accessories'] ) as $row ) {
				$lines[] = '    ' . rtrim( $row );
			}
		} else {
			$lines[] = '  Accessories:   (none listed)';
		}
		if ( '' !== $data['details'] ) {
			$lines[] = '  Seller notes:';
			foreach ( explode( "\n", $data['details'] ) as $row ) {
				$lines[] = '    ' . rtrim( $row );
			}
		} else {
			$lines[] = '  Seller notes:  (none)';
		}
		$lines[] = '';
		$lines[] = 'CONTACT';
		$lines[] = '  Name:  ' . $data['name'];
		$lines[] = '  Email: ' . $data['email'] . '  (reply to this message to respond)';
		$lines[] = '  Phone: ' . ( '' !== $data['phone'] ? $data['phone'] : '(not provided)' );
		$lines[] = '  Prefers: ' . ( self::CONTACT_METHODS[ $data['preferred_contact'] ]['label'] ?? $data['preferred_contact'] );
		$lines[] = '  Address:';
		$lines[] = '    ' . $data['address_1'];
		if ( '' !== $data['address_2'] ) {
			$lines[] = '    ' . $data['address_2'];
		}
		$lines[] = sprintf( '    %s, %s %s', $data['city'], $data['state'], $data['zip'] );
		$lines[] = '';
		$retention_note = $retention_days > 0
			? sprintf( 'links stop working after %d days', $retention_days )
			: 'links do not expire';
		$lines[] = sprintf( 'PHOTOS (%d) — staff login required; %s', count( $photo_urls ), $retention_note );
		$i       = 0;
		foreach ( $photo_urls as $url ) {
			++$i;
			$lines[] = sprintf( '  %d. %s', $i, $url );
		}
		$lines[] = '';
		$lines[] = 'META';
		$lines[] = sprintf( '  Submitted from IP %s via %s', (string) ( $meta['ip'] ?? '' ), (string) ( $meta['page'] ?? '' ) );

		return array(
			'to'      => (string) ( $meta['recipient'] ?? '' ),
			'subject' => sprintf( '%sWe Buy Guns: %s %s · %s', '' !== $store ? '[' . $store . '] ' : '', $data['manufacturer'], $data['model'], $ref ),
			'body'    => implode( "\n", $lines ) . "\n",
			'headers' => array(
				'Content-Type: text/plain; charset=UTF-8',
				'Reply-To: ' . $data['email'],
			),
		);
	}

	/**
	 * The submission as the POS CRM files it (PosInquiry kind `sell_gun`): the
	 * contact fields at the top level, the seller's notes as the message, and every
	 * other field as label => value (labels as in the staff email). The address and
	 * contact preference travel too: once the CRM holds the lead there is no email
	 * to read them from.
	 *
	 * @param array<string,string> $data       Clean data from from_post().
	 * @param string[]             $photo_urls Capability-gated download URLs.
	 * @param string               $ref        Reference code shown to the seller.
	 * @return array<string,mixed>
	 */
	public static function pos_payload( array $data, array $photo_urls, string $ref = '' ): array {
		$address = trim( $data['address_1'] . ( '' !== $data['address_2'] ? ', ' . $data['address_2'] : '' ) );
		// The code the seller was shown: how staff find the lead when they quote it.
		$details = ( '' !== $ref ? array( 'Reference' => $ref ) : array() ) + array(
			'Type'          => self::TYPES[ $data['firearm_type'] ] ?? $data['firearm_type'],
			'Condition'     => self::condition_options()[ $data['condition'] ] ?? $data['condition'],
			'Manufacturer'  => $data['manufacturer'],
			'Model'         => $data['model'],
			'Caliber'       => $data['caliber'],
			'Original box'  => 'yes' === $data['original_box'] ? 'Yes' : 'No',
			'Serial number' => '' !== $data['serial'] ? $data['serial'] : '(not provided)',
			'Accessories'   => '' !== $data['accessories'] ? $data['accessories'] : '(none listed)',
			'Prefers'       => self::CONTACT_METHODS[ $data['preferred_contact'] ]['label'] ?? $data['preferred_contact'],
			'Address'       => sprintf( '%s, %s %s %s', $address, $data['city'], $data['state'], $data['zip'] ),
		);
		return array(
			'kind'      => 'sell_gun',
			'full_name' => $data['name'],
			'email'     => $data['email'],
			'phone'     => $data['phone'],
			'message'   => $data['details'],
			'details'   => $details,
			'photos'    => array_values( $photo_urls ),
		);
	}

	/**
	 * Short reference code shown to the seller and echoed in the email
	 * subject so a reply thread can be matched to a submission.
	 */
	public static function make_ref(): string {
		return 'REF-' . strtoupper( substr( md5( wp_generate_uuid4() ), 0, 6 ) );
	}
}
