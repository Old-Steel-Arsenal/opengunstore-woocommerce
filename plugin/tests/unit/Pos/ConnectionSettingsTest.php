<?php
/**
 * The POS connection entered by hand (Settings › Connection).
 *
 * The secrets are write-only: a saved key/secret is never returned and an empty
 * submission keeps the stored value. These are the pure decisions behind that;
 * the REST route is thin over them.
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../../../opengunstore/includes/pos/class-connection.php';

use FflCore\Pos\Connection;

final class ConnectionSettingsTest extends TestCase {

	/** @return array<string,mixed> */
	private function stored(): array {
		return array( 'base_url' => 'https://pos.example.test', 'api_key' => 'STORED_KEY', 'api_secret' => 'STORED_SECRET' );
	}

	// -------------------------------------------------------------- sanitize

	public function test_a_new_secret_replaces_the_stored_one(): void {
		$out = Connection::sanitize(
			array( 'base_url' => 'https://pos.example.test', 'api_key' => 'NEW_KEY', 'api_secret' => 'NEW_SECRET' ),
			$this->stored()
		);
		$this->assertSame( 'NEW_KEY', $out['api_key'] );
		$this->assertSame( 'NEW_SECRET', $out['api_secret'] );
	}

	public function test_an_empty_secret_keeps_the_stored_value(): void {
		// The field renders blank (write-only), so a plain save must not wipe it.
		$out = Connection::sanitize(
			array( 'base_url' => 'https://pos.example.test', 'api_key' => '', 'api_secret' => '' ),
			$this->stored()
		);
		$this->assertSame( 'STORED_KEY', $out['api_key'] );
		$this->assertSame( 'STORED_SECRET', $out['api_secret'] );
	}

	public function test_the_webhook_secret_clears_only_on_its_explicit_box(): void {
		$stored = $this->stored() + array( 'webhook_secret' => 'HOOK' );
		// Blank keeps it (the write-only rule)…
		$this->assertSame( 'HOOK', Connection::sanitize( array( 'webhook_secret' => '' ), $stored )['webhook_secret'] );
		// …the Clear box turns status events off, even with a value typed alongside.
		$out = Connection::sanitize( array( 'webhook_secret' => 'NEW', 'webhook_secret_clear' => '1' ), $stored );
		$this->assertSame( '', $out['webhook_secret'] );
		// The API credentials have no Clear box: a forged flag does nothing.
		$this->assertSame( 'STORED_KEY', Connection::sanitize( array( 'api_key_clear' => '1' ), $stored )['api_key'] );
	}

	public function test_the_mask_placeholder_is_not_saved_as_the_value(): void {
		// If the field is pre-filled with a mask and submitted unchanged, the mask
		// must not become the credential.
		$out = Connection::sanitize(
			array( 'api_key' => Connection::MASK, 'api_secret' => Connection::MASK ),
			$this->stored()
		);
		$this->assertSame( 'STORED_KEY', $out['api_key'] );
		$this->assertSame( 'STORED_SECRET', $out['api_secret'] );
	}

	public function test_one_secret_can_be_rotated_without_touching_the_other(): void {
		$out = Connection::sanitize(
			array( 'api_key' => 'ROTATED', 'api_secret' => '' ),
			$this->stored()
		);
		$this->assertSame( 'ROTATED', $out['api_key'] );
		$this->assertSame( 'STORED_SECRET', $out['api_secret'], 'a blank secret is untouched' );
	}

	public function test_the_base_url_is_trimmed_and_de_slashed(): void {
		$out = Connection::sanitize( array( 'base_url' => '  https://pos.example.test/  ' ), $this->stored() );
		$this->assertSame( 'https://pos.example.test', $out['base_url'] );
	}

	public function test_a_non_http_base_url_is_rejected_to_empty(): void {
		// javascript:/ftp:/garbage must never become the endpoint we sign requests to.
		foreach ( array( 'javascript:alert(1)', 'ftp://x', 'not a url' ) as $bad ) {
			$out = Connection::sanitize( array( 'base_url' => $bad ), $this->stored() );
			$this->assertSame( '', $out['base_url'], "{$bad} must be rejected" );
		}
	}

	public function test_secrets_are_trimmed(): void {
		$out = Connection::sanitize( array( 'api_key' => "  spaced_key\n" ), $this->stored() );
		$this->assertSame( 'spaced_key', $out['api_key'] );
	}

	// ----------------------------------------------------------- view (mask)

	public function test_the_view_never_exposes_a_stored_secret(): void {
		$view = Connection::view( $this->stored() );
		$flat = strtolower( (string) wp_json_encode( $view ) );
		$this->assertStringNotContainsString( 'stored_key', $flat );
		$this->assertStringNotContainsString( 'stored_secret', $flat );
	}

	public function test_the_view_shows_whether_a_secret_is_set_not_its_value(): void {
		$view = Connection::view( $this->stored() );
		$this->assertTrue( $view['api_key_set'] );
		$this->assertTrue( $view['api_secret_set'] );
		$this->assertSame( 'https://pos.example.test', $view['base_url'] );
	}

	public function test_the_view_shows_only_the_last_four_of_a_full_length_key(): void {
		$this->assertSame( '9f3c', Connection::view( array( 'api_key' => 'abcdefghijk9f3c' ) )['api_key_last4'] );
		// A short key would be mostly given away by four characters.
		$this->assertSame( '', Connection::view( array( 'api_key' => 'k' ) )['api_key_last4'] );
		$this->assertSame( '', Connection::view( $this->stored() + array( 'api_key' => 'short9f3c' ) )['api_key_last4'] );
	}

	public function test_the_view_reports_an_unset_secret(): void {
		$view = Connection::view( array( 'base_url' => '', 'api_key' => '', 'api_secret' => '' ) );
		$this->assertFalse( $view['api_key_set'] );
		$this->assertFalse( $view['api_secret_set'] );
	}

	// ------------------------------------------------------- configured gate

	public function test_configured_requires_all_three(): void {
		$this->assertTrue( Connection::is_configured( $this->stored() ) );
		$this->assertFalse( Connection::is_configured( array( 'base_url' => 'x', 'api_key' => 'y', 'api_secret' => '' ) ) );
		$this->assertFalse( Connection::is_configured( array() ) );
	}

	public function test_the_webhook_secret_is_a_fourth_write_only_secret(): void {
		$stored = array( 'base_url' => 'https://pos.test', 'api_key' => 'k', 'api_secret' => 's', 'webhook_secret' => 'w1' );
		$kept   = Connection::sanitize( array( 'base_url' => 'https://pos.test', 'webhook_secret' => Connection::MASK ), $stored );
		$this->assertSame( 'w1', $kept['webhook_secret'] );
		$rotated = Connection::sanitize( array( 'webhook_secret' => 'w2' ), $stored );
		$this->assertSame( 'w2', $rotated['webhook_secret'] );
		$this->assertSame( 'k', $rotated['api_key'] );
		$view = Connection::view( $stored );
		$this->assertTrue( $view['webhook_secret_set'] );
		$this->assertArrayNotHasKey( 'webhook_secret', $view );
		// Not part of is_configured: the console proxy works without it.
		$this->assertTrue( Connection::is_configured( array( 'base_url' => 'https://pos.test', 'api_key' => 'k', 'api_secret' => 's' ) ) );
	}
}
