<?php
declare( strict_types=1 );

use FflCore\SEO\Audit;
use PHPUnit\Framework\TestCase;

/**
 * Settings-level audit for the local-business profile.
 *
 * WHY THIS EXISTS: three of the fixes in this round are deliberately
 * fail-closed — unparseable hours emit no hours at all, an unresolvable phone
 * emits no telephone, an invalid e-mail is stored but not published. Silence is
 * the right OUTPUT, and exactly the wrong feedback: the admin typed something,
 * the save succeeded, and the only symptom is a key missing from JSON-LD they
 * will never look at. Every value this module refuses to publish is named here
 * instead, on the page where it was typed.
 */
final class AuditProfileTest extends TestCase {

	/** @return array<string,mixed> */
	private function settings( array $profile = array(), array $indexnow = array() ): array {
		return array(
			'profile'  => array_merge(
				array(
					'email' => 'info@example.com',
					'phone' => '254-555-0100',
					'hours' => 'Tu-Sa 10:30-18:30',
				),
				$profile
			),
			'indexnow' => array_merge( array( 'key' => '' ), $indexnow ),
		);
	}

	/** @return list<string> */
	private function codes( array $settings ): array {
		return array_column( Audit::profile_issues( $settings ), 'code' );
	}

	public function test_a_well_formed_profile_reports_nothing(): void {
		$this->assertSame( array(), Audit::profile_issues( $this->settings() ) );
	}

	/** An unset field is not a mistake — most stores never fill these in. */
	public function test_empty_fields_are_not_issues(): void {
		$this->assertSame(
			array(),
			Audit::profile_issues( array( 'profile' => array(), 'indexnow' => array() ) )
		);
	}

	// ─── the fail-closed fields ─────────────────────────────────────────────

	public function test_unparseable_hours_are_reported(): void {
		$issues = Audit::profile_issues( $this->settings( array( 'hours' => 'Tue-Sat 10:30 AM-6:30 PM' ) ) );

		$this->assertSame( array( 'unparsed_hours' ), array_column( $issues, 'code' ) );
		$this->assertSame( 'medium', $issues[0]['severity'] );
		$this->assertStringContainsString( 'Tu-Sa 10:30-18:30', $issues[0]['message'], 'the message shows the accepted form' );
	}

	public function test_en_dash_hours_are_accepted_and_not_reported(): void {
		$this->assertSame( array(), $this->codes( $this->settings( array( 'hours' => 'Tu–Sa 10:30-18:30' ) ) ) );
	}

	public function test_unresolvable_phone_is_reported(): void {
		$this->assertSame( array( 'unparsed_phone' ), $this->codes( $this->settings( array( 'phone' => 'call the shop' ) ) ) );
	}

	public function test_international_phone_is_not_reported(): void {
		$this->assertSame( array(), $this->codes( $this->settings( array( 'phone' => '+44 20 7946 0958' ) ) ) );
	}

	public function test_invalid_email_is_reported_as_an_error(): void {
		$issues = Audit::profile_issues( $this->settings( array( 'email' => 'info@example,com' ) ) );

		$this->assertSame( array( 'invalid_email' ), array_column( $issues, 'code' ) );
		$this->assertSame( 'high', $issues[0]['severity'] );
	}

	/**
	 * MAJOR-R1: the warning and the omission must be the same decision. QA found
	 * Audit saying "stored but not published" about a value the schema was in
	 * fact publishing.
	 */
	public function test_audit_warns_exactly_when_the_schema_withholds(): void {
		foreach ( array( 'info@example.com', 'info@example,com', 'not an email', 'a@b.co' ) as $candidate ) {
			$published = array_key_exists(
				'email',
				\FflCore\SEO\Frontend\Schema::org_profile_fields( array( 'email' => $candidate ), '', '' )
			);
			$warned = in_array( 'invalid_email', $this->codes( $this->settings( array( 'email' => $candidate ) ) ), true );

			$this->assertSame( $published, ! $warned, "disagreement on: {$candidate}" );
		}
	}

	// ─── the IndexNow key ───────────────────────────────────────────────────

	/**
	 * A stored key of the right alphabet but the wrong length is the shape a
	 * half-pasted key takes, and it is inert: IndexNow::key() rejects it, so the
	 * feature is quietly off while the field looks filled in.
	 */
	public function test_a_malformed_stored_key_is_reported(): void {
		$this->assertSame( array( 'invalid_indexnow_key' ), $this->codes( $this->settings( array(), array( 'key' => 'short' ) ) ) );
	}

	public function test_a_valid_stored_key_is_not_reported(): void {
		$this->assertSame(
			array(),
			$this->codes( $this->settings( array(), array( 'key' => 'abcdef0123456789abcdef0123456789' ) ) )
		);
	}

	// ─── shape ──────────────────────────────────────────────────────────────

	public function test_issues_use_the_shape_the_dashboard_already_renders(): void {
		$issues = Audit::profile_issues( $this->settings( array( 'phone' => 'nope', 'email' => 'nope' ) ) );

		$this->assertCount( 2, $issues );
		foreach ( $issues as $issue ) {
			$this->assertArrayHasKey( 'code', $issue );
			$this->assertContains( $issue['severity'], array( 'high', 'medium', 'low' ) );
			$this->assertNotSame( '', $issue['message'] );
		}
	}
}
