<?php
declare( strict_types=1 );

use FflCore\SEO\Admin\Settings_Fields;
use PHPUnit\Framework\TestCase;

final class SettingsFieldsTest extends TestCase {

	// ── schema() ──────────────────────────────────────────────────────────────

	public function test_schema_returns_non_empty_array(): void {
		$schema = Settings_Fields::schema();
		$this->assertIsArray( $schema );
		$this->assertNotEmpty( $schema );
	}

	public function test_schema_every_entry_has_required_keys(): void {
		foreach ( Settings_Fields::schema() as $field ) {
			$this->assertArrayHasKey( 'key', $field );
			$this->assertArrayHasKey( 'label', $field );
			$this->assertArrayHasKey( 'type', $field );
			$this->assertArrayHasKey( 'section', $field );
		}
	}

	public function test_schema_sections_are_valid(): void {
		$valid = array( 'general', 'templates', 'social', 'local', 'advanced', 'store' );
		foreach ( Settings_Fields::schema() as $field ) {
			$this->assertContains( $field['section'], $valid, "Invalid section '{$field['section']}' for key '{$field['key']}'" );
		}
	}

	public function test_schema_types_are_valid(): void {
		$valid = array( 'text', 'textarea', 'number', 'image' );
		foreach ( Settings_Fields::schema() as $field ) {
			$this->assertContains( $field['type'], $valid, "Invalid type '{$field['type']}' for key '{$field['key']}'" );
		}
	}

	public function test_schema_contains_required_keys(): void {
		$keys = array_column( Settings_Fields::schema(), 'key' );
		$required = array(
			'separator',
			'social.twitter',
			'social.og_image_id',
			'profile.phone',
			'profile.hours',
			'profile.sameas',
			'title_tmpl.product',
			'title_tmpl.page',
			'title_tmpl.post',
			'desc_tmpl.product',
			'desc_tmpl.page',
			'title_tmpl.shop',
			'desc_tmpl.shop',
		);
		foreach ( $required as $k ) {
			$this->assertContains( $k, $keys, "Missing required schema key: {$k}" );
		}
	}

	// ── sanitize(): unknown keys dropped ──────────────────────────────────────

	public function test_sanitize_drops_unknown_keys(): void {
		$result = Settings_Fields::sanitize(
			array( 'social.og_image_id' => '42x', 'unknown.k' => 'v' ),
			array()
		);
		$this->assertSame( '42', $result['social']['og_image_id'] );
		$this->assertArrayNotHasKey( 'unknown', $result );
	}

	// ── sanitize(): og_image_id coerced to digit string ───────────────────────

	public function test_sanitize_og_image_id_coerced_to_digit_string(): void {
		$result = Settings_Fields::sanitize( array( 'social.og_image_id' => '42x' ), array() );
		$this->assertSame( '42', $result['social']['og_image_id'] );
		$this->assertIsString( $result['social']['og_image_id'] );
	}

	public function test_sanitize_og_image_id_zero_for_non_numeric(): void {
		$result = Settings_Fields::sanitize( array( 'social.og_image_id' => 'nope' ), array() );
		$this->assertSame( '0', $result['social']['og_image_id'] );
	}

	// ── sanitize(): profile.sameas split on newlines ──────────────────────────

	public function test_sanitize_sameas_splits_newlines(): void {
		$result = Settings_Fields::sanitize(
			array( 'profile.sameas' => "https://a.com\n\nhttps://b.com\n" ),
			array()
		);
		$this->assertSame( array( 'https://a.com', 'https://b.com' ), $result['profile']['sameas'] );
	}

	public function test_sanitize_sameas_trims_whitespace_and_drops_empties(): void {
		$result = Settings_Fields::sanitize(
			array( 'profile.sameas' => "  https://a.com  \n   \nhttps://b.com" ),
			array()
		);
		$this->assertSame( array( 'https://a.com', 'https://b.com' ), $result['profile']['sameas'] );
	}

	public function test_sanitize_sameas_empty_string_gives_empty_array(): void {
		$result = Settings_Fields::sanitize( array( 'profile.sameas' => '' ), array() );
		$this->assertSame( array(), $result['profile']['sameas'] );
	}

	// ── sanitize(): merge over $current (existing keys preserved) ─────────────

	public function test_sanitize_merges_over_current(): void {
		$result = Settings_Fields::sanitize(
			array( 'separator' => ' — ' ),
			array( 'separator' => '·', 'social' => array( 'twitter' => '@x' ) )
		);
		$this->assertSame( '—', $result['separator'], 'separator should be trimmed and overwritten' );
		$this->assertSame( '@x', $result['social']['twitter'], 'twitter from $current should be preserved' );
	}

	// ── sanitize(): text/textarea fields are trimmed ──────────────────────────

	public function test_sanitize_text_field_is_trimmed(): void {
		$result = Settings_Fields::sanitize( array( 'separator' => '  |  ' ), array() );
		$this->assertSame( '|', $result['separator'] );
	}

	public function test_sanitize_textarea_field_is_trimmed(): void {
		$result = Settings_Fields::sanitize( array( 'profile.hours' => '  Mon–Fri  ' ), array() );
		$this->assertSame( 'Mon–Fri', $result['profile']['hours'] );
	}

	// ── The 2026-08-26 GEO fields ─────────────────────────────────────────────

	public function test_geo_round2_fields_are_in_the_schema(): void {
		$keys = array_column( Settings_Fields::schema(), 'key' );

		$expected = array(
			'profile.name',
			'profile.legal_name',
			'profile.alternate_name',
			'profile.email',
			'profile.description',
			'profile.area_served',
			'indexnow.key',
		);

		foreach ( $expected as $key ) {
			$this->assertContains( $key, $keys );
		}
	}

	/**
	 * QA INFO-4: a key with characters outside the protocol's alphabet is
	 * REJECTED, not scrubbed into a different key.
	 *
	 * Scrubbing turned `0f1e<script>2d3c/../4b5a…` into a 38-character string
	 * that `is_valid_key()` happily accepted — so the store believed it was
	 * configured, served that key at /{key}.txt, and only Bing ever found out it
	 * was not the key anybody meant. The old value survives; the admin is told.
	 */
	public function test_sanitize_indexnow_key_rejects_rather_than_scrubs(): void {
		$current = array( 'indexnow' => array( 'key' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' ) );

		$result = Settings_Fields::sanitize( array( 'indexnow.key' => '  abc<script>123-XYZ/../  ' ), $current );

		$this->assertSame( 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', $result['indexnow']['key'], 'the old key survives' );
		$this->assertSame( array( 'indexnow.key' ), Settings_Fields::rejected_keys( array( 'indexnow.key' => 'abc<script>' ) ) );
	}

	/** Clearing the field is legitimate — that is how the feature is switched off. */
	public function test_sanitize_indexnow_key_can_be_cleared(): void {
		$current = array( 'indexnow' => array( 'key' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' ) );

		$result = Settings_Fields::sanitize( array( 'indexnow.key' => '   ' ), $current );

		$this->assertSame( '', $result['indexnow']['key'] );
		$this->assertSame( array(), Settings_Fields::rejected_keys( array( 'indexnow.key' => '  ' ) ) );
	}

	// ── QA BUG-2 / MINOR-3: the profile fields are sanitised ──────────────────

	/**
	 * QA BUG-2. These values are published verbatim into structured data. The
	 * output side already escapes (JSON_HEX_TAG blocks `</script>`), so this is
	 * not an XSS fix — it is a dirty-data fix: a literal `<b>` in the business
	 * name is read by a search engine as part of the name.
	 */
	public function test_sanitize_strips_markup_from_profile_text_fields(): void {
		$result = Settings_Fields::sanitize(
			array(
				'profile.alternate_name' => 'OSA"><script>alert(1)</script>',
				'profile.name'           => '<b>Old Steel Arsenal</b>',
			),
			array()
		);

		// Verified against real WordPress on osa-local: wp_strip_all_tags() drops
		// the <script> element AND its contents, so "alert(1)" does not survive.
		$this->assertSame( 'OSA">', $result['profile']['alternate_name'] );
		$this->assertSame( 'Old Steel Arsenal', $result['profile']['name'] );
	}

	/**
	 * …but NOT with the newline-collapsing variant. Opening hours are one
	 * schedule per line, and sanitize_text_field() would fold them into a single
	 * unparseable line — turning a hygiene fix into a silent feature regression.
	 */
	public function test_multi_line_profile_fields_keep_their_lines(): void {
		$result = Settings_Fields::sanitize(
			array( 'profile.hours' => "Tu-Sa 10:30-18:30\nSu 12:00-16:00" ),
			array()
		);

		$this->assertSame( "Tu-Sa 10:30-18:30\nSu 12:00-16:00", $result['profile']['hours'] );
	}

	/** MINOR-3: a valid address is kept as typed. */
	public function test_sanitize_keeps_a_valid_email(): void {
		$result = Settings_Fields::sanitize( array( 'profile.email' => ' info@example.com ' ), array() );
		$this->assertSame( 'info@example.com', $result['profile']['email'] );
	}

	/**
	 * MINOR-3: an invalid address is KEPT, not silently blanked. Blanking reads
	 * as "the save failed" and the admin retypes the same typo; keeping it means
	 * they can see what is wrong, and the Audit tells them it is wrong.
	 */
	public function test_sanitize_keeps_an_invalid_email_for_the_admin_to_see(): void {
		$result = Settings_Fields::sanitize( array( 'profile.email' => 'info@example,com' ), array() );
		$this->assertSame( 'info@example,com', $result['profile']['email'] );
	}

	public function test_sanitize_indexnow_key_accepts_a_generated_key(): void {
		$key    = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
		$result = Settings_Fields::sanitize( array( 'indexnow.key' => $key ), array() );

		$this->assertSame( $key, $result['indexnow']['key'] );
	}
}
