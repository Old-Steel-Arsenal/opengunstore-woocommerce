<?php
declare( strict_types=1 );

namespace FflCore\SEO\Admin;

/**
 * Settings schema + sanitizer for the SEO admin settings page.
 *
 * Depends on WordPress only for its sanitisers (sanitize_text_field,
 * sanitize_textarea_field, sanitize_email), which the unit suite stubs — so it
 * is still testable without a WP runtime. Everything else here is pure.
 */
final class Settings_Fields {

	/**
	 * Returns the canonical list of setting field definitions.
	 *
	 * Each entry is an associative array with at minimum:
	 *   key     – dot-path string  (e.g. 'social.twitter')
	 *   label   – human-readable label string
	 *   type    – one of: text | textarea | number | image
	 *   section – one of: general | templates | social | local | advanced, or
	 *             store: saved here, edited on the OpenGunstore settings screen
	 *
	 * @return list<array{key:string,label:string,type:string,section:string}>
	 */
	public static function schema(): array {
		return array(
			// ── General ──────────────────────────────────────────────────────
			array(
				'key'     => 'separator',
				'label'   => 'Title Separator',
				'type'    => 'text',
				'section' => 'general',
				'default' => '|',
			),

			// ── Templates ────────────────────────────────────────────────────
			array(
				'key'     => 'title_tmpl.product',
				'label'   => 'Product Title Template',
				'type'    => 'text',
				'section' => 'templates',
				'default' => '%title% %sep% %sitename%',
			),
			array(
				'key'     => 'title_tmpl.page',
				'label'   => 'Page Title Template',
				'type'    => 'text',
				'section' => 'templates',
				'default' => '%title% %sep% %sitename%',
			),
			array(
				'key'     => 'title_tmpl.post',
				'label'   => 'Post Title Template',
				'type'    => 'text',
				'section' => 'templates',
				'default' => '%title% %sep% %sitename%',
			),
			array(
				'key'     => 'title_tmpl.shop',
				'label'   => 'Shop Page Title',
				'type'    => 'text',
				'section' => 'templates',
				'default' => '',
			),
			array(
				'key'     => 'desc_tmpl.product',
				'label'   => 'Product Description Template',
				'type'    => 'textarea',
				'section' => 'templates',
				'default' => '',
			),
			array(
				'key'     => 'desc_tmpl.page',
				'label'   => 'Page Description Template',
				'type'    => 'textarea',
				'section' => 'templates',
				'default' => '',
			),
			array(
				'key'     => 'desc_tmpl.shop',
				'label'   => 'Shop Page Description',
				'type'    => 'textarea',
				'section' => 'templates',
				'default' => '',
			),

			// ── Social ───────────────────────────────────────────────────────
			array(
				'key'     => 'social.twitter',
				'label'   => 'Twitter / X Handle',
				'type'    => 'text',
				'section' => 'social',
				'default' => '',
			),
			array(
				'key'     => 'social.og_image_id',
				'label'   => 'Default OG Image',
				'type'    => 'image',
				'section' => 'social',
				'default' => '0',
			),

			// ── Advanced ─────────────────────────────────────────────────────
			array(
				'key'     => 'advanced.robots_txt',
				'label'   => 'Extra robots.txt rules',
				'type'    => 'textarea',
				'section' => 'advanced',
				'default' => '',
			),

			array(
				'key'     => 'indexnow.key',
				'label'   => 'IndexNow Key',
				'type'    => 'text',
				'section' => 'advanced',
				'default' => '',
			),

			// ── Local ────────────────────────────────────────────────────────
			array(
				'key'     => 'profile.name',
				'label'   => 'Business Name',
				'type'    => 'text',
				'section' => 'store',
				'default' => '',
			),
			array(
				'key'     => 'profile.legal_name',
				'label'   => 'Legal Name',
				'type'    => 'text',
				'section' => 'store',
				'default' => '',
			),
			array(
				'key'     => 'profile.alternate_name',
				'label'   => 'Alternate Name',
				'type'    => 'text',
				'section' => 'local',
				'default' => '',
			),
			array(
				'key'     => 'profile.email',
				'label'   => 'Public Contact Email',
				'type'    => 'text',
				'section' => 'store',
				'default' => '',
			),
			array(
				'key'     => 'profile.description',
				'label'   => 'Business Description',
				'type'    => 'textarea',
				'section' => 'local',
				'default' => '',
			),
			array(
				'key'     => 'profile.area_served',
				'label'   => 'Areas Served',
				'type'    => 'text',
				'section' => 'local',
				'default' => '',
			),
			array(
				'key'     => 'profile.phone',
				'label'   => 'Business Phone',
				'type'    => 'text',
				'section' => 'store',
				'default' => '',
			),
			array(
				'key'     => 'profile.hours',
				'label'   => 'Business Hours',
				'type'    => 'textarea',
				'section' => 'local',
				'default' => '',
			),
			array(
				'key'     => 'profile.sameas',
				'label'   => 'sameAs URLs (one per line)',
				'type'    => 'textarea',
				'section' => 'local',
				'default' => '',
			),
		);
	}

	/**
	 * Pure merge of $raw over $current producing the nested settings array.
	 *
	 * Rules:
	 * - Only keys defined in schema() are accepted; unknown keys are dropped.
	 * - $raw keys may be dot-paths ('social.twitter') or nested arrays.
	 * - social.og_image_id is coerced to a digit string via (string)(int).
	 * - profile.sameas (textarea) is split on newlines, trimmed, empties dropped → string[].
	 * - indexnow.key is refused outright when it is not in the protocol's alphabet.
	 * - profile.email keeps an invalid address rather than blanking it.
	 * - text values go through sanitize_text_field(), textareas through
	 *   sanitize_textarea_field() (which keeps newlines).
	 * - Unspecified keys from $current are preserved in the returned array.
	 *
	 * @param array<string,mixed> $raw     Incoming form-posted data.
	 * @param array<string,mixed> $current Existing stored settings.
	 * @return array<string,mixed>         Nested settings array.
	 */
	public static function sanitize( array $raw, array $current ): array {
		// Build a flat dot-path → schema-type map from schema().
		$schema_map = array();
		foreach ( self::schema() as $field ) {
			$schema_map[ $field['key'] ] = $field['type'];
		}

		// Flatten $raw to dot-paths (in case caller passes nested arrays).
		$flat_raw = self::flatten( $raw );

		// Start from $current (deep-clone via serialise is YAGNI; shallow copy fine here).
		$result = $current;

		foreach ( $flat_raw as $dot_key => $value ) {
			if ( ! isset( $schema_map[ $dot_key ] ) ) {
				// Unknown key — drop it.
				continue;
			}

			// A key outside the protocol's alphabet is refused outright:
			// scrubbing the stray characters out produced a DIFFERENT, still
			// well-formed key, so the store believed it was configured and only
			// Bing ever found out otherwise.
			if ( 'indexnow.key' === $dot_key && ! self::is_acceptable_key( (string) $value ) ) {
				continue;
			}

			$type           = $schema_map[ $dot_key ];
			$sanitized      = self::coerce( (string) $value, $type, $dot_key );
			[ $top, $sub ]  = self::split_dot( $dot_key );

			if ( null === $sub ) {
				$result[ $top ] = $sanitized;
			} else {
				if ( ! isset( $result[ $top ] ) || ! is_array( $result[ $top ] ) ) {
					$result[ $top ] = array();
				}
				$result[ $top ][ $sub ] = $sanitized;
			}
		}

		return $result;
	}

	/**
	 * Which submitted values were refused rather than stored. PURE.
	 *
	 * The save handler turns this into a notice; without it a refusal is
	 * indistinguishable from a successful save that changed nothing.
	 *
	 * @param array<string,mixed> $raw Incoming form-posted data.
	 * @return list<string> Dot-path keys.
	 */
	public static function rejected_keys( array $raw ): array {
		$rejected = array();
		foreach ( self::flatten( $raw ) as $dot_key => $value ) {
			if ( 'indexnow.key' === $dot_key && ! self::is_acceptable_key( (string) $value ) ) {
				$rejected[] = $dot_key;
			}
		}
		return $rejected;
	}

	/**
	 * Is this a key we are willing to store? PURE.
	 *
	 * Empty is acceptable — clearing the field is how the feature is switched
	 * off. Anything else must already be in the protocol's alphabet.
	 */
	private static function is_acceptable_key( string $value ): bool {
		$value = trim( $value );
		return '' === $value || 1 === preg_match( '/^[A-Za-z0-9-]+$/', $value );
	}

	// ── Private helpers ───────────────────────────────────────────────────────

	/**
	 * Flatten a potentially nested array into dot-path keys.
	 * Only one level of nesting is needed (top.sub).
	 *
	 * @param array<string,mixed> $arr
	 * @return array<string,string>
	 */
	private static function flatten( array $arr ): array {
		$out = array();
		foreach ( $arr as $k => $v ) {
			$k = (string) $k;
			if ( is_array( $v ) ) {
				foreach ( $v as $sub => $val ) {
					$out[ $k . '.' . $sub ] = (string) $val;
				}
			} else {
				$out[ $k ] = (string) $v;
			}
		}
		return $out;
	}

	/**
	 * Coerce a raw string value according to the field type and dot-path key.
	 *
	 * @return string|string[]
	 */
	private static function coerce( string $value, string $type, string $dot_key ): mixed {
		// profile.sameas: textarea that holds one URL per line → string[].
		if ( 'profile.sameas' === $dot_key ) {
			$urls = array();
			foreach ( explode( "\n", $value ) as $line ) {
				$trimmed = sanitize_text_field( $line );
				if ( '' !== $trimmed ) {
					$urls[] = $trimmed;
				}
			}
			return $urls;
		}

		// profile.email is published verbatim as the store's public contact
		// address. An invalid one is KEPT rather than blanked: blanking reads as
		// "the save failed" and the admin retypes the same typo, where keeping
		// it lets them see the mistake — and Audit::profile_issues() names it.
		if ( 'profile.email' === $dot_key ) {
			$trimmed = sanitize_text_field( $value );
			$clean   = sanitize_email( $trimmed );
			return '' !== $clean ? $clean : $trimmed;
		}

		// indexnow.key: validated, not scrubbed — handled in sanitize(), which
		// is the only place that holds the old value to fall back to.
		if ( 'indexnow.key' === $dot_key ) {
			return trim( $value );
		}

		return match ( $type ) {
			'image' => (string) (int) $value,
			// The newline-PRESERVING variant: sanitize_text_field() folds \n into
			// a space, which would flatten a multi-line opening-hours schedule
			// into a single unparseable line.
			'textarea' => sanitize_textarea_field( $value ),
			default    => sanitize_text_field( $value ),
		};
	}

	/**
	 * Split a dot-path key into [ $top, $sub|null ].
	 *
	 * @return array{0:string, 1:string|null}
	 */
	private static function split_dot( string $dot_key ): array {
		$pos = strpos( $dot_key, '.' );
		if ( false === $pos ) {
			return array( $dot_key, null );
		}
		return array( substr( $dot_key, 0, $pos ), substr( $dot_key, $pos + 1 ) );
	}
}
