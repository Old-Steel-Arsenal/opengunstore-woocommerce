<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

// --- WP stubs (guarded; approximate real WP closely enough for these tests).
// Do NOT assert on sanitizer edge cases — only on validation logic we own.
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ): string {
		$str = strip_tags( (string) $str );
		$str = preg_replace( '/[\r\n\t ]+/', ' ', $str );
		return trim( (string) $str );
	}
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $str ): string {
		return trim( strip_tags( (string) $str ) );
	}
}
if ( ! function_exists( 'is_email' ) ) {
	function is_email( $email ) {
		return filter_var( (string) $email, FILTER_VALIDATE_EMAIL ) !== false ? (string) $email : false;
	}
}
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $title ): string {
		return strtolower( trim( (string) preg_replace( '/[^a-zA-Z0-9]+/', '-', (string) $title ), '-' ) );
	}
}
if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4(): string {
		return sprintf( '%08x-%04x-%04x-%04x-%012x', mt_rand(), mt_rand( 0, 0xffff ), mt_rand( 0, 0xffff ), mt_rand( 0, 0xffff ), mt_rand() );
	}
}

// SellSubmission no longer reads the catalog grade list (seller scale is its
// own, see SELLER_CONDITIONS) but does normalize the state through the same
// canonical helper the ship-restriction check uses. WcStubs gives that helper
// a real states table — without it normalize_state() falls back to "any two
// alpha characters" and the whitelist these tests exist to prove is never run.
require_once __DIR__ . '/../WcStubs.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states.php';
require_once __DIR__ . '/../../opengunstore/includes/class-sell-submission.php';

use FflCore\RestrictedStates;
use FflCore\SellSubmission;

final class SellSubmissionTest extends TestCase {

	protected function setUp(): void {
		FflCoreTestWc::install(
			array(
				'US' => array(
					'CA' => 'California',
					'NY' => 'New York',
					'TX' => 'Texas',
				),
			)
		);
	}

	protected function tearDown(): void {
		FflCoreTestWc::uninstall();
	}

	private function valid_post(): array {
		return array(
			'firearm_type' => 'pistol',
			'manufacturer' => 'Smith & Wesson',
			'model'        => '686',
			'caliber'      => '.357 Magnum',
			'condition'    => 'very-good',
			'accessories'  => "Original grips\nTwo speedloaders",
			'serial'       => 'ABC1234',
			'original_box' => 'yes',
			'details'      => "Bought it at an estate sale.\nNever fired since.",
			'name'         => 'Dana Reyes',
			'email'        => 'seller@example.com',
			'phone'        => '+1 (972) 555-0101',
			'preferred_contact' => 'email',
			'address_1'    => '1200 Main St',
			'address_2'    => 'Apt 4B',
			'city'         => 'Dallas',
			'state'        => 'TX',
			'zip'          => '75201',
			'acknowledge'  => '1',
		);
	}

	// ---- from_post: happy path ----

	public function test_valid_post_has_no_errors_and_clean_data(): void {
		$r = SellSubmission::from_post( $this->valid_post() );
		$this->assertSame( array(), $r['errors'] );
		$this->assertSame( 'pistol', $r['data']['firearm_type'] );
		$this->assertSame( 'Smith & Wesson', $r['data']['manufacturer'] );
		$this->assertSame( 'very-good', $r['data']['condition'] );
		$this->assertSame( 'yes', $r['data']['original_box'] );
		$this->assertSame( 'seller@example.com', $r['data']['email'] );
	}

	public function test_optional_fields_may_be_empty(): void {
		$post = $this->valid_post();
		unset( $post['accessories'], $post['serial'], $post['details'], $post['address_2'] );
		$r = SellSubmission::from_post( $post );
		$this->assertSame( array(), $r['errors'] );
		$this->assertSame( '', $r['data']['serial'] );
		$this->assertSame( '', $r['data']['accessories'] );
		$this->assertSame( '', $r['data']['details'] );
		$this->assertSame( '', $r['data']['address_2'] );
	}

	// ---- from_post: required / whitelists ----

	/**
	 * @dataProvider required_fields
	 */
	public function test_missing_required_field_errors( string $field ): void {
		$post = $this->valid_post();
		unset( $post[ $field ] );
		$r = SellSubmission::from_post( $post );
		$this->assertArrayHasKey( $field, $r['errors'] );
	}

	public static function required_fields(): array {
		return array(
			array( 'firearm_type' ),
			array( 'manufacturer' ),
			array( 'model' ),
			array( 'caliber' ),
			array( 'condition' ),
			array( 'original_box' ),
			array( 'email' ),
			array( 'acknowledge' ),
			array( 'name' ),
			array( 'address_1' ),
			array( 'city' ),
			array( 'state' ),
			array( 'zip' ),
			array( 'preferred_contact' ),
		);
	}

	// ---- from_post: seller identity, address, contact preference ----

	public function test_state_is_normalized_to_a_two_letter_code(): void {
		$post          = $this->valid_post();
		$post['state'] = 'tx';
		$r             = SellSubmission::from_post( $post );
		$this->assertArrayNotHasKey( 'state', $r['errors'] );
		$this->assertSame( 'TX', $r['data']['state'] );
	}

	public function test_full_state_name_accepted_and_coded(): void {
		$post          = $this->valid_post();
		$post['state'] = 'Texas';
		$r             = SellSubmission::from_post( $post );
		$this->assertArrayNotHasKey( 'state', $r['errors'] );
		$this->assertSame( 'TX', $r['data']['state'] );
	}

	/**
	 * @dataProvider rejected_states
	 */
	public function test_unrecognized_state_rejected( string $state ): void {
		$post          = $this->valid_post();
		$post['state'] = $state;
		$r             = SellSubmission::from_post( $post );
		$this->assertArrayHasKey( 'state', $r['errors'], "state: $state" );
	}

	public static function rejected_states(): array {
		return array(
			// Two alpha chars, so it survives the no-table fallback — only the
			// real whitelist rejects it. This is the case the suite was missing.
			'well-formed but not a state' => array( 'ZZ' ),
			'a country, not a state'      => array( 'Freedonia' ),
			'empty'                       => array( '' ),
		);
	}

	public function test_state_whitelist_is_actually_in_play(): void {
		// Guards the guard: if WcStubs ever stops loading, normalize_state()
		// silently degrades to "any two letters" and the case above goes green
		// for the wrong reason.
		$this->assertNotSame( array(), RestrictedStates::states_table( 'US' ) );
	}

	/**
	 * @dataProvider zip_cases
	 */
	public function test_zip_format( string $zip, bool $ok ): void {
		$post        = $this->valid_post();
		$post['zip'] = $zip;
		$r           = SellSubmission::from_post( $post );
		$this->assertSame( $ok, ! isset( $r['errors']['zip'] ), "zip: $zip" );
	}

	public static function zip_cases(): array {
		return array(
			'five digits'  => array( '75201', true ),
			'zip plus 4'   => array( '75201-1234', true ),
			'too short'    => array( '752', false ),
			'letters'      => array( 'ABCDE', false ),
		);
	}

	public function test_unknown_contact_method_rejected(): void {
		$post                      = $this->valid_post();
		$post['preferred_contact'] = 'carrier-pigeon';
		$r                         = SellSubmission::from_post( $post );
		$this->assertArrayHasKey( 'preferred_contact', $r['errors'] );
	}

	/**
	 * @dataProvider contact_methods
	 */
	public function test_phone_is_required_for_every_contact_method( string $method ): void {
		$post                      = $this->valid_post();
		$post['preferred_contact'] = $method;
		unset( $post['phone'] );
		$r = SellSubmission::from_post( $post );
		$this->assertArrayHasKey( 'phone', $r['errors'] );
	}

	public static function contact_methods(): array {
		return array( array( 'email' ), array( 'phone' ), array( 'text' ) );
	}

	public function test_contact_method_options_are_slug_to_label(): void {
		$options = SellSubmission::contact_method_options();
		$this->assertSame( array_keys( SellSubmission::CONTACT_METHODS ), array_keys( $options ) );
		$this->assertSame( 'Phone call', $options['phone'] );
	}

	public function test_zip_pattern_is_shareable_with_javascript(): void {
		// Body only: no delimiters and no anchors, so JS can wrap it itself.
		$p = SellSubmission::ZIP_PATTERN;
		$this->assertStringStartsNotWith( '^', $p );
		$this->assertStringEndsNotWith( '$', $p );
		$this->assertSame( 1, preg_match( '/^' . $p . '$/', '75201-1234' ) );
		$this->assertSame( 0, preg_match( '/^' . $p . '$/', '752' ) );
	}

	public function test_details_over_max_rejected(): void {
		$post            = $this->valid_post();
		$post['details'] = str_repeat( 'x', SellSubmission::MAX_DETAILS + 1 );
		$r               = SellSubmission::from_post( $post );
		$this->assertArrayHasKey( 'details', $r['errors'] );
	}

	public function test_unknown_firearm_type_rejected(): void {
		$post                 = $this->valid_post();
		$post['firearm_type'] = 'bazooka';
		$r                    = SellSubmission::from_post( $post );
		$this->assertArrayHasKey( 'firearm_type', $r['errors'] );
	}

	public function test_unknown_condition_rejected(): void {
		$post              = $this->valid_post();
		$post['condition'] = 'mint';
		$r                 = SellSubmission::from_post( $post );
		$this->assertArrayHasKey( 'condition', $r['errors'] );
	}

	/**
	 * The seller scale is deliberately its own list (user decision 2026-08-29):
	 * six grades including a Poor step below the catalog's lowest and an
	 * explicit Unknown, and NO 'new' — a seller grading a used gun does not
	 * pick from the catalog's terms. See SellSubmission::SELLER_CONDITIONS.
	 */
	public function test_condition_whitelist_is_the_seller_scale(): void {
		$expected = array( 'excellent', 'very-good', 'good', 'fair', 'poor', 'unknown' );
		$this->assertSame( $expected, array_keys( SellSubmission::condition_options() ) );
		foreach ( $expected as $slug ) {
			$post              = $this->valid_post();
			$post['condition'] = $slug;
			$r                 = SellSubmission::from_post( $post );
			$this->assertArrayNotHasKey( 'condition', $r['errors'], "slug: $slug" );
		}
	}

	public function test_catalog_only_grade_is_not_a_seller_option(): void {
		$post              = $this->valid_post();
		$post['condition'] = 'new';
		$r                 = SellSubmission::from_post( $post );
		$this->assertArrayHasKey( 'condition', $r['errors'] );
	}

	public function test_every_seller_condition_carries_an_explanation(): void {
		foreach ( SellSubmission::SELLER_CONDITIONS as $slug => $spec ) {
			$this->assertNotSame( '', trim( $spec['label'] ), "label for $slug" );
			$this->assertGreaterThan( 40, strlen( $spec['help'] ), "help text for $slug" );
		}
	}

	public function test_original_box_only_yes_or_no(): void {
		$post                 = $this->valid_post();
		$post['original_box'] = 'maybe';
		$r                    = SellSubmission::from_post( $post );
		$this->assertArrayHasKey( 'original_box', $r['errors'] );
	}

	public function test_acknowledge_must_be_1(): void {
		$post                = $this->valid_post();
		$post['acknowledge'] = '0';
		$r                   = SellSubmission::from_post( $post );
		$this->assertArrayHasKey( 'acknowledge', $r['errors'] );
	}

	// ---- from_post: lengths & formats ----

	public function test_overlong_fields_rejected(): void {
		$post                 = $this->valid_post();
		$post['manufacturer'] = str_repeat( 'M', 81 );
		$post['model']        = str_repeat( 'M', 81 );
		$post['caliber']      = str_repeat( 'C', 41 );
		$post['serial']       = str_repeat( 'S', 51 );
		$post['accessories']  = str_repeat( 'a', 1001 );
		$post['phone']        = str_repeat( '9', 31 );
		$r                    = SellSubmission::from_post( $post );
		foreach ( array( 'manufacturer', 'model', 'caliber', 'serial', 'accessories', 'phone' ) as $f ) {
			$this->assertArrayHasKey( $f, $r['errors'], "field: $f" );
		}
	}

	public function test_length_limits_count_characters_not_bytes(): void {
		// 80 multibyte chars (240 UTF-8 bytes) is at the 80-char manufacturer
		// limit and must be accepted; byte-counting would wrongly reject it.
		$post                 = $this->valid_post();
		$post['manufacturer'] = str_repeat( '式', self::MAX_LEN_MANUFACTURER );
		$r                    = SellSubmission::from_post( $post );
		$this->assertArrayNotHasKey( 'manufacturer', $r['errors'] );

		$post['manufacturer'] = str_repeat( '式', self::MAX_LEN_MANUFACTURER + 1 );
		$r                    = SellSubmission::from_post( $post );
		$this->assertArrayHasKey( 'manufacturer', $r['errors'] );
	}

	private const MAX_LEN_MANUFACTURER = 80;

	public function test_bad_email_rejected(): void {
		$post          = $this->valid_post();
		$post['email'] = 'not-an-email';
		$r             = SellSubmission::from_post( $post );
		$this->assertArrayHasKey( 'email', $r['errors'] );
	}

	public function test_phone_rejects_letters(): void {
		$post          = $this->valid_post();
		$post['phone'] = 'call me maybe';
		$r             = SellSubmission::from_post( $post );
		$this->assertArrayHasKey( 'phone', $r['errors'] );
	}

	public function test_phone_accepts_common_punctuation(): void {
		$post          = $this->valid_post();
		$post['phone'] = '+1 (972) 555-01.01';
		$r             = SellSubmission::from_post( $post );
		$this->assertArrayNotHasKey( 'phone', $r['errors'] );
	}

	public function test_html_is_stripped_from_text_fields(): void {
		$post                 = $this->valid_post();
		$post['manufacturer'] = '<script>alert(1)</script>Colt';
		$r                    = SellSubmission::from_post( $post );
		$this->assertStringNotContainsString( '<', $r['data']['manufacturer'] );
		$this->assertStringContainsString( 'Colt', $r['data']['manufacturer'] );
	}

	// ---- compose_email ----

	private function meta(): array {
		return array(
			'recipient'      => 'buying@example.com',
			'store'          => "Acme Arms\r\nBcc: x@y.test",
			'date'           => 'July 2, 2026 1:23 pm',
			'ip'             => '203.0.113.7',
			'page'           => '/we-buy-guns/',
			'retention_days' => 90,
		);
	}

	public function test_compose_email_shape(): void {
		$r     = SellSubmission::from_post( $this->valid_post() );
		$mail  = SellSubmission::compose_email(
			$r['data'],
			array( 'https://x.test/p1', 'https://x.test/p2' ),
			'REF-AB12CD',
			$this->meta()
		);
		$this->assertSame( 'buying@example.com', $mail['to'] );
		$this->assertSame( '[Acme Arms  Bcc: x@y.test] We Buy Guns: Smith & Wesson 686 · REF-AB12CD', $mail['subject'], 'one line, whatever the store name holds' );
		$this->assertStringStartsWith( 'We Buy Guns: ', SellSubmission::compose_email( $r['data'], array(), 'REF-AB12CD', array( 'store' => '' ) + $this->meta() )['subject'] );
		$this->assertContains( 'Reply-To: seller@example.com', $mail['headers'] );
		$this->assertContains( 'Content-Type: text/plain; charset=UTF-8', $mail['headers'] );
	}

	public function test_compose_email_body_content(): void {
		$r    = SellSubmission::from_post( $this->valid_post() );
		$mail = SellSubmission::compose_email( $r['data'], array( 'https://x.test/p1', 'https://x.test/p2' ), 'REF-AB12CD', $this->meta() );
		$body = $mail['body'];
		$this->assertStringContainsString( 'Pistol', $body );          // type label, not slug
		$this->assertStringContainsString( 'Very good', $body );       // seller-scale label, not slug
		$this->assertStringContainsString( '.357 Magnum', $body );
		$this->assertStringContainsString( 'Yes', $body );             // original box
		$this->assertStringContainsString( 'ABC1234', $body );
		$this->assertStringContainsString( 'Two speedloaders', $body );
		$this->assertStringContainsString( '1. https://x.test/p1', $body );
		$this->assertStringContainsString( '2. https://x.test/p2', $body );
		$this->assertStringContainsString( 'PHOTOS (2)', $body );
		$this->assertStringContainsString( '90 days', $body );
		$this->assertStringContainsString( '203.0.113.7', $body );
		$this->assertStringContainsString( '/we-buy-guns/', $body );
	}

	public function test_compose_email_carries_seller_identity_and_address(): void {
		$r    = SellSubmission::from_post( $this->valid_post() );
		$body = SellSubmission::compose_email( $r['data'], array( 'https://x.test/p1' ), 'REF-AB12CD', $this->meta() )['body'];
		$this->assertStringContainsString( 'Dana Reyes', $body );
		$this->assertStringContainsString( '1200 Main St', $body );
		$this->assertStringContainsString( 'Apt 4B', $body );
		$this->assertStringContainsString( 'Dallas, TX 75201', $body );
		$this->assertStringContainsString( 'Prefers: Email', $body );   // label, not slug
		$this->assertStringContainsString( 'Never fired since.', $body ); // seller notes
	}

	public function test_compose_email_omits_empty_address_line_two(): void {
		$post = $this->valid_post();
		unset( $post['address_2'] );
		$r    = SellSubmission::from_post( $post );
		$body = SellSubmission::compose_email( $r['data'], array( 'https://x.test/p1' ), 'REF-AB12CD', $this->meta() )['body'];
		$this->assertStringNotContainsString( "\n    \n", $body );
		$this->assertStringContainsString( 'Dallas, TX 75201', $body );
	}

	public function test_compose_email_fallbacks(): void {
		$post = $this->valid_post();
		unset( $post['serial'], $post['phone'], $post['accessories'] );
		$r    = SellSubmission::from_post( $post );
		$mail = SellSubmission::compose_email( $r['data'], array( 'https://x.test/p1' ), 'REF-AB12CD', $this->meta() );
		$this->assertStringContainsString( '(not provided)', $mail['body'] );
		$this->assertStringContainsString( '(none listed)', $mail['body'] );
	}

	public function test_compose_email_keep_forever_retention(): void {
		$meta                   = $this->meta();
		$meta['retention_days'] = 0;
		$r    = SellSubmission::from_post( $this->valid_post() );
		$mail = SellSubmission::compose_email( $r['data'], array( 'https://x.test/p1' ), 'REF-AB12CD', $meta );
		$this->assertStringNotContainsString( ' days', $mail['body'] );
	}

	// ---- pos_payload ----

	public function test_pos_payload_is_the_crm_shape_with_the_email_labels(): void {
		$r       = SellSubmission::from_post( $this->valid_post() );
		$payload = SellSubmission::pos_payload( $r['data'], array( 'https://x.test/p1', 'https://x.test/p2' ) );
		$this->assertSame( 'sell_gun', $payload['kind'] );
		$this->assertSame( 'Dana Reyes', $payload['full_name'] );
		$this->assertSame( 'seller@example.com', $payload['email'] );
		$this->assertSame( '+1 (972) 555-0101', $payload['phone'] );
		$this->assertSame( "Bought it at an estate sale.\nNever fired since.", $payload['message'] );
		$this->assertSame( array( 'https://x.test/p1', 'https://x.test/p2' ), $payload['photos'] );
		$this->assertSame(
			array(
				'Type'          => 'Pistol',
				'Condition'     => 'Very good',
				'Manufacturer'  => 'Smith & Wesson',
				'Model'         => '686',
				'Caliber'       => '.357 Magnum',
				'Original box'  => 'Yes',
				'Serial number' => 'ABC1234',
				'Accessories'   => "Original grips\nTwo speedloaders",
				'Prefers'       => 'Email',
				'Address'       => '1200 Main St, Apt 4B, Dallas TX 75201',
			),
			$payload['details']
		);
		foreach ( $payload['details'] as $value ) {
			$this->assertIsString( $value, 'details is a flat label => value object' );
		}
	}

	public function test_pos_payload_empty_optionals_read_like_the_email(): void {
		$post = $this->valid_post();
		unset( $post['serial'], $post['accessories'], $post['address_2'], $post['details'] );
		$r       = SellSubmission::from_post( $post );
		$payload = SellSubmission::pos_payload( $r['data'], array() );
		$this->assertSame( '(not provided)', $payload['details']['Serial number'] );
		$this->assertSame( '(none listed)', $payload['details']['Accessories'] );
		$this->assertSame( '1200 Main St, Dallas TX 75201', $payload['details']['Address'] );
		$this->assertSame( '', $payload['message'] );
		$this->assertSame( array(), $payload['photos'] );
	}

	// ---- make_ref ----

	public function test_make_ref_format(): void {
		$ref = SellSubmission::make_ref();
		$this->assertMatchesRegularExpression( '/^REF-[0-9A-F]{6}$/', $ref );
	}
}
