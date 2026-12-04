<?php
declare( strict_types=1 );

use FflCore\SEO\Frontend\Schema;
use PHPUnit\Framework\TestCase;

/**
 * G9 — the GunStore entity's profile-derived fields (spec 2026-08-26, P-B).
 *
 * The claude-seo schema audit (runs/2026-08-26-geo-round2/claude-seo-schema.md
 * §A.1/§B) found three concrete defects on the front-page node, and all three
 * are asserted here rather than eyeballed on the rendered page:
 *
 *   1. `email` came from `woocommerce_email_from_address`, which on this store
 *      is `noreply@` — an address a human is told not to write to, published as
 *      the business contact. The source is now an explicit SEO setting, and an
 *      unset setting emits NO email at all rather than falling back.
 *   2. The node had no `@id`, so the hand-written node on /plano-gun-store/ was
 *      a second, drifting record of the same business.
 *   3. Hours were a bare `openingHours` string while /plano-gun-store/ used a
 *      structured `openingHoursSpecification` — same fact, two formats.
 *
 * The parser is deliberately all-or-nothing (see test_unparseable_*): half a
 * schedule is worse than none, because a consumer cannot tell that the missing
 * days are missing rather than closed.
 */
final class SchemaOrgProfileTest extends TestCase {

	// ─── Hours → openingHoursSpecification ──────────────────────────────────

	public function test_day_range_expands_to_every_day_it_covers(): void {
		$spec = Schema::opening_hours_spec( 'Tu-Sa 10:30-18:30' );

		$this->assertCount( 1, $spec, 'one time range in, one specification out' );
		$this->assertSame( 'OpeningHoursSpecification', $spec[0]['@type'] );
		$this->assertSame(
			array( 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' ),
			$spec[0]['dayOfWeek'],
			'Tu-Sa is five days, spelled the way schema.org spells them'
		);
		$this->assertSame( '10:30', $spec[0]['opens'] );
		$this->assertSame( '18:30', $spec[0]['closes'] );
	}

	public function test_single_day_and_comma_list(): void {
		$spec = Schema::opening_hours_spec( 'Mo,We,Fr 09:00-17:00' );
		$this->assertSame( array( 'Monday', 'Wednesday', 'Friday' ), $spec[0]['dayOfWeek'] );

		$spec = Schema::opening_hours_spec( 'Su 12:00-16:00' );
		$this->assertSame( array( 'Sunday' ), $spec[0]['dayOfWeek'] );
	}

	/** Two lines = two specifications, e.g. a shorter Sunday. */
	public function test_multiple_lines_produce_multiple_specifications(): void {
		$spec = Schema::opening_hours_spec( "Tu-Sa 10:30-18:30\nSu 12:00-16:00" );

		$this->assertCount( 2, $spec );
		$this->assertSame( '18:30', $spec[0]['closes'] );
		$this->assertSame( array( 'Sunday' ), $spec[1]['dayOfWeek'] );
		$this->assertSame( '16:00', $spec[1]['closes'] );
	}

	public function test_full_and_three_letter_day_names_are_accepted(): void {
		$this->assertSame(
			array( 'Thursday' ),
			Schema::opening_hours_spec( 'Thursday 10:00-18:00' )[0]['dayOfWeek'],
			'Thursday must not be read as Tuesday'
		);
		$this->assertSame(
			array( 'Saturday', 'Sunday' ),
			Schema::opening_hours_spec( 'Sat-Sun 10:00-18:00' )[0]['dayOfWeek']
		);
	}

	/**
	 * QA BUG-1: the time range already accepted en/em dashes, the DAY range did
	 * not — so `Tu–Sa 10:30-18:30`, which is what macOS smart punctuation
	 * produces when you type a hyphen, silently threw the whole schedule away.
	 * The asymmetry was the bug: one field, two separator rules.
	 */
	public function test_day_range_accepts_en_and_em_dashes(): void {
		foreach ( array( 'Tu–Sa 10:30-18:30', 'Tu—Sa 10:30-18:30', 'Tu — Sa 10:30-18:30' ) as $input ) {
			$spec = Schema::opening_hours_spec( $input );
			$this->assertCount( 1, $spec, $input );
			$this->assertSame(
				array( 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' ),
				$spec[0]['dayOfWeek'],
				$input
			);
		}
	}

	public function test_single_digit_hours_are_zero_padded(): void {
		$spec = Schema::opening_hours_spec( 'Mo 9:00-17:05' );
		$this->assertSame( '09:00', $spec[0]['opens'] );
		$this->assertSame( '17:05', $spec[0]['closes'] );
	}

	/**
	 * Anything the parser does not fully understand yields NO specification —
	 * the `openingHours` string is still emitted, so nothing is lost, but no
	 * invented schedule is published.
	 */
	public function test_unparseable_string_yields_no_specification(): void {
		$this->assertSame( array(), Schema::opening_hours_spec( 'By appointment only' ) );
		$this->assertSame( array(), Schema::opening_hours_spec( 'Tu-Sa' ) );
		$this->assertSame( array(), Schema::opening_hours_spec( 'Xx-Zz 10:30-18:30' ) );
		$this->assertSame( array(), Schema::opening_hours_spec( 'Tu-Sa 10:30' ) );
		$this->assertSame( array(), Schema::opening_hours_spec( 'Tu-Sa 25:30-18:30' ) );
		$this->assertSame( array(), Schema::opening_hours_spec( '' ) );
	}

	/** One bad line poisons the whole set: a partial schedule reads as "closed". */
	public function test_one_bad_line_discards_the_whole_schedule(): void {
		$this->assertSame(
			array(),
			Schema::opening_hours_spec( "Tu-Sa 10:30-18:30\nSundays by appointment" )
		);
	}

	// ─── Phone → E.164 ──────────────────────────────────────────────────────

	/**
	 * STRICT E.164: a leading + and digits, nothing else. The dashed form the
	 * site used to print (`+1-254-555-0100`) is a display convention, not E.164,
	 * and the schema audit flagged it on both GunStore nodes.
	 */
	public function test_ten_digit_us_number_gains_a_country_code(): void {
		$this->assertSame( '+12545550100', Schema::e164( '254-555-0100' ) );
		$this->assertSame( '+12545550100', Schema::e164( '(254) 555-0100' ) );
		$this->assertSame( '+12545550100', Schema::e164( '254.555.0100' ) );
		$this->assertSame( '+12545550100', Schema::e164( '+1-254-555-0100' ), 'the old dashed form normalises in' );
	}

	public function test_normalisation_is_idempotent(): void {
		$once = Schema::e164( '254-555-0100' );
		$this->assertSame( $once, Schema::e164( $once ) );
		$this->assertSame( '+12545550100', Schema::e164( '1-254-555-0100' ) );
	}

	/** An international number already carries its country code — keep it, normalise it. */
	public function test_international_numbers_normalise_rather_than_guess(): void {
		$this->assertSame( '+442079460958', Schema::e164( '+44 20 7946 0958' ) );
		$this->assertSame( '+442079460958', Schema::e164( '+44-20-7946-0958' ) );
	}

	/**
	 * QA BUG-3, fail-closed: anything that cannot be resolved to a real E.164
	 * number yields '' and the caller omits `telephone` entirely. Publishing
	 * `"telephone": "not a phone"` on a licensed dealer's structured data is
	 * worse than publishing no phone number — a consumer has no way to tell it
	 * is not a number, and no country code can be guessed for it honestly.
	 */
	public function test_unparseable_numbers_yield_nothing(): void {
		$this->assertSame( '', Schema::e164( 'not a phone' ) );
		$this->assertSame( '', Schema::e164( '911' ) );
		$this->assertSame( '', Schema::e164( '2545550100x22' ) );
		$this->assertSame( '', Schema::e164( '   ' ) );
		$this->assertSame( '', Schema::e164( '+1' ) );
	}

	// ─── The profile-derived field set ──────────────────────────────────────

	/** @return array<string,mixed> */
	private function profile(): array {
		return array(
			'email'       => 'info@example.com',
			'description' => 'Collector-grade surplus firearms in Plano, TX.',
			'area_served' => 'Plano TX, Dallas-Fort Worth',
			'phone'       => '254-555-0100',
			'hours'       => 'Tu-Sa 10:30-18:30',
			'sameas'      => array( 'https://www.instagram.com/examplestore/' ),
			'geo_lat'     => '33.0391678',
			'geo_lng'     => '-96.7087047',
		);
	}

	public function test_every_profile_field_reaches_the_node(): void {
		$f = Schema::org_profile_fields( $this->profile(), '', 'site tagline' );

		$this->assertSame( 'info@example.com', $f['email'] );
		$this->assertSame( 'Collector-grade surplus firearms in Plano, TX.', $f['description'] );
		$this->assertSame(
			array(
				array( '@type' => 'City', 'name' => 'Plano TX' ),
				array( '@type' => 'City', 'name' => 'Dallas-Fort Worth' ),
			),
			$f['areaServed']
		);
		$this->assertSame( '+12545550100', $f['telephone'] );
		$this->assertSame( array( 'https://www.instagram.com/examplestore/' ), $f['sameAs'] );
		$this->assertSame(
			array( '@type' => 'GeoCoordinates', 'latitude' => '33.0391678', 'longitude' => '-96.7087047' ),
			$f['geo']
		);
	}

	/**
	 * Both hour forms ship together: the structured one is what the audit asked
	 * for, the string one is what the node has emitted since launch and what
	 * any consumer already reading it expects.
	 */
	public function test_both_hour_forms_are_emitted(): void {
		$f = Schema::org_profile_fields( $this->profile(), '', '' );

		$this->assertSame( 'Tu-Sa 10:30-18:30', $f['openingHours'] );
		$this->assertCount( 5, $f['openingHoursSpecification'][0]['dayOfWeek'] );
	}

	/**
	 * QA BUG-3: unparseable hours drop BOTH keys, not just the structured one.
	 * Dropping only the specification while still emitting
	 * `"openingHours": "Tu-Sa 25:99 to whenever"` was the worst of both worlds —
	 * fail-closed on the field a machine validates, fail-open on the field it
	 * actually reads.
	 */
	public function test_unparseable_hours_emit_nothing_at_all(): void {
		$p          = $this->profile();
		$p['hours'] = 'By appointment only';

		$f = Schema::org_profile_fields( $p, '', '' );

		$this->assertArrayNotHasKey( 'openingHours', $f );
		$this->assertArrayNotHasKey( 'openingHoursSpecification', $f );
	}

	public function test_unparseable_phone_emits_no_telephone(): void {
		$p          = $this->profile();
		$p['phone'] = 'call the shop';

		$this->assertArrayNotHasKey( 'telephone', Schema::org_profile_fields( $p, '', '' ) );
	}

	/**
	 * THE noreply REGRESSION TEST. An unset profile email emits no email key at
	 * all — there is no fallback to any WooCommerce address, which is how
	 * `noreply@example.com` became the business contact in the first
	 * place.
	 */
	public function test_missing_email_emits_no_email_at_all(): void {
		$p = $this->profile();
		unset( $p['email'] );

		$this->assertArrayNotHasKey( 'email', Schema::org_profile_fields( $p, '', '' ) );
		$this->assertArrayNotHasKey( 'email', Schema::org_profile_fields( array( 'email' => '  ' ), '', '' ) );
	}

	/**
	 * MAJOR-R1. BUG-3's "fail closed everywhere" reached hours and phone but not
	 * email: the field only checked for emptiness, so `not an email` — which
	 * MINOR-3 deliberately STORES rather than blanking, so the admin can see
	 * their typo — was published verbatim as the gun store's public contact
	 * address on every page.
	 *
	 * Worse than the bad value itself: Audit's red banner told the admin it was
	 * "stored but not published" while it was being published. The two now share
	 * one predicate so they cannot disagree again.
	 */
	public function test_an_invalid_email_is_never_published(): void {
		foreach ( array( 'not an email', 'info@example,com', 'info@', '@example.com', 'info at osa dot com' ) as $bad ) {
			$p          = $this->profile();
			$p['email'] = $bad;

			$this->assertArrayNotHasKey( 'email', Schema::org_profile_fields( $p, '', '' ), $bad );
		}
	}

	public function test_a_valid_email_is_published(): void {
		$p          = $this->profile();
		$p['email'] = 'info@example.com';

		$this->assertSame( 'info@example.com', Schema::org_profile_fields( $p, '', '' )['email'] );
	}

	/**
	 * ONE predicate, two callers. Schema decides whether to publish and Audit
	 * decides whether to warn; when those were separate checks they drifted, and
	 * the admin was told the opposite of what shipped.
	 */
	public function test_the_publishable_predicate_is_shared(): void {
		$this->assertTrue( Schema::is_publishable_email( 'info@example.com' ) );
		$this->assertFalse( Schema::is_publishable_email( 'info@example,com' ) );
		$this->assertFalse( Schema::is_publishable_email( '' ) );
		$this->assertFalse( Schema::is_publishable_email( '   ' ) );
		// Not yet sanitised: a value that would CHANGE under sanitize_email() is
		// not the value we would be publishing, so it does not qualify either.
		$this->assertFalse( Schema::is_publishable_email( ' info@example.com ' ) );
	}

	public function test_description_falls_back_to_the_site_tagline(): void {
		$p = $this->profile();
		unset( $p['description'] );

		$this->assertSame( 'site tagline', Schema::org_profile_fields( $p, '', 'site tagline' )['description'] );
		$this->assertArrayNotHasKey( 'description', Schema::org_profile_fields( array(), '', '' ) );
	}

	public function test_empty_profile_emits_nothing(): void {
		$this->assertSame( array(), Schema::org_profile_fields( array(), '', '' ) );
	}

	public function test_area_served_splits_trims_and_dedupes(): void {
		$f = Schema::org_profile_fields( array( 'area_served' => ' Plano TX , , Plano TX ,Frisco ' ), '', '' );

		$this->assertSame(
			array(
				array( '@type' => 'City', 'name' => 'Plano TX' ),
				array( '@type' => 'City', 'name' => 'Frisco' ),
			),
			$f['areaServed']
		);

		$this->assertArrayNotHasKey( 'areaServed', Schema::org_profile_fields( array( 'area_served' => ' , ' ), '', '' ) );
	}

	// ─── Business name ──────────────────────────────────────────────────────

	/**
	 * The site title is "OSA · Old Steel Arsenal" — an initialism glued to the
	 * brand name with a separator, which is a title, not a business name. The
	 * profile field lets the entity carry the real one without renaming the site.
	 */
	public function test_name_overrides_the_site_title(): void {
		$f = Schema::org_profile_fields(
			array( 'name' => 'Old Steel Arsenal' ),
			'OSA · Old Steel Arsenal',
			''
		);
		$this->assertSame( 'Old Steel Arsenal', $f['name'] );
	}

	public function test_name_falls_back_to_the_site_title(): void {
		$f = Schema::org_profile_fields( array(), 'OSA · Old Steel Arsenal', '' );
		$this->assertSame( 'OSA · Old Steel Arsenal', $f['name'] );

		$this->assertArrayNotHasKey( 'name', Schema::org_profile_fields( array(), '', '' ) );
	}

	public function test_legal_and_alternate_names_are_optional(): void {
		$f = Schema::org_profile_fields(
			array( 'legal_name' => 'Old Steel Arsenal Inc', 'alternate_name' => 'OSA' ),
			'site',
			''
		);
		$this->assertSame( 'Old Steel Arsenal Inc', $f['legalName'] );
		$this->assertSame( 'OSA', $f['alternateName'] );

		$bare = Schema::org_profile_fields( array(), 'site', '' );
		$this->assertArrayNotHasKey( 'legalName', $bare );
		$this->assertArrayNotHasKey( 'alternateName', $bare );
	}

	/** sameAs is stored as an array today but was a textarea string historically. */
	public function test_sameas_accepts_the_legacy_newline_string(): void {
		$f = Schema::org_profile_fields(
			array( 'sameas' => "https://example.com/a\n\n  https://example.com/b  " ),
			'',
			''
		);
		$this->assertSame( array( 'https://example.com/a', 'https://example.com/b' ), $f['sameAs'] );
	}
}
