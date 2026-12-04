<?php
/**
 * Pos\Signature — the POS → shop request check — and StatusWebhook's delegate to it.
 */

declare( strict_types=1 );

use FflCore\Dropship\StatusWebhook;
use FflCore\Pos\Signature;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../opengunstore/includes/pos/class-signature.php';
require_once __DIR__ . '/../../../opengunstore/includes/class-order-tracking.php';
require_once __DIR__ . '/../../../opengunstore/includes/dropship/class-console-proxy.php';
require_once __DIR__ . '/../../../opengunstore/includes/dropship/class-status-webhook.php';

final class SignatureTest extends TestCase {

	private const NOW  = 1_800_000_000;
	private const BODY = '{"event_id":"e1"}';

	private static function sign( string $secret, int $ts, string $body = self::BODY ): string {
		return hash_hmac( 'sha256', $ts . '.' . $body, $secret );
	}

	public function test_a_correct_signature_passes_whatever_its_case_or_padding(): void {
		$sig = self::sign( 'sh', self::NOW );
		$this->assertTrue( Signature::verify( 'sh', (string) self::NOW, $sig, self::BODY, self::NOW ) );
		$this->assertTrue( Signature::verify( 'sh', (string) self::NOW, '  ' . strtoupper( $sig ) . ' ', self::BODY, self::NOW ) );
	}

	public function test_every_missing_piece_is_refused(): void {
		$sig = self::sign( 'sh', self::NOW );
		$ts  = (string) self::NOW;
		$this->assertFalse( Signature::verify( '', $ts, $sig, self::BODY, self::NOW ), 'no secret configured' );
		$this->assertFalse( Signature::verify( 'sh', '', $sig, self::BODY, self::NOW ), 'no timestamp' );
		$this->assertFalse( Signature::verify( 'sh', $ts, '', self::BODY, self::NOW ), 'no signature' );
	}

	public function test_the_clock_window_is_five_minutes_either_way(): void {
		$at = static fn( int $ts ) => Signature::verify( 'sh', (string) $ts, self::sign( 'sh', $ts ), self::BODY, self::NOW );
		$this->assertTrue( $at( self::NOW - Signature::MAX_SKEW ) );
		$this->assertTrue( $at( self::NOW + Signature::MAX_SKEW ) );
		$this->assertFalse( $at( self::NOW - Signature::MAX_SKEW - 1 ) );
		$this->assertFalse( $at( self::NOW + Signature::MAX_SKEW + 1 ) );
	}

	public function test_a_wrong_secret_body_or_timestamp_shape_is_refused(): void {
		$ts  = (string) self::NOW;
		$sig = self::sign( 'sh', self::NOW );
		$this->assertFalse( Signature::verify( 'other', $ts, $sig, self::BODY, self::NOW ) );
		$this->assertFalse( Signature::verify( 'sh', $ts, $sig, self::BODY . ' ', self::NOW ), 'body is compared raw' );
		$this->assertFalse( Signature::verify( 'sh', $ts . '.0', $sig, self::BODY, self::NOW ), 'timestamp must be digits' );
		$this->assertFalse( Signature::verify( 'sh', $ts, 'deadbeef', self::BODY, self::NOW ) );
	}

	public function test_status_webhook_keeps_its_public_surface_and_agrees_with_signature(): void {
		$this->assertSame( Signature::HEADER_TS, StatusWebhook::HEADER_TS );
		$this->assertSame( Signature::HEADER_SIG, StatusWebhook::HEADER_SIG );
		$this->assertSame( Signature::MAX_SKEW, StatusWebhook::MAX_SKEW );
		$this->assertSame( 'x-osa-timestamp', StatusWebhook::HEADER_TS );
		$this->assertSame( 'x-osa-signature', StatusWebhook::HEADER_SIG );

		$ts    = (string) self::NOW;
		$cases = array(
			array( 'sh', $ts, self::sign( 'sh', self::NOW ), self::BODY ),
			array( 'sh', $ts, 'bad', self::BODY ),
			array( '', $ts, self::sign( '', self::NOW ), self::BODY ),
			array( 'sh', (string) ( self::NOW - 301 ), self::sign( 'sh', self::NOW - 301 ), self::BODY ),
		);
		foreach ( $cases as $i => $c ) {
			$this->assertSame(
				Signature::verify( $c[0], $c[1], $c[2], $c[3], self::NOW ),
				StatusWebhook::verify( $c[0], $c[1], $c[2], $c[3], self::NOW ),
				"case $i"
			);
		}
	}
}
