<?php
/**
 * The new-subscriber coupon's switch and terms.
 *
 * The offer itself — minting a single-use code per new subscriber, putting it
 * in the welcome email, enforcing the terms at checkout — is the capture
 * module's signupcoupon (includes/growth/signupcoupon.php). This class only
 * answers the one filter that module asks, `osa_signup_coupon_config`, with
 * the switch and the terms saved on the OpenGunstore screen.
 *
 * A filter rather than a direct read because the companion growth plugin asks
 * the same question while it is still active (deploy → deactivate), and must
 * get the same answer.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class SignupCoupon {

	public const OPTION_ENABLED = 'ffl_core_signup_coupon_enabled';

	/** amount (dollars off), minimum (order subtotal), days (calendar days, counting the first). */
	public const OPTION_TERMS = 'ffl_core_signup_coupon_terms';

	/**
	 * Default ON, unlike the C&R lane's switch: the offer was already live in
	 * production before the switch existed, so an absent option has to mean
	 * "carry on". With no terms saved the amount is 0, which is no offer.
	 */
	public static function enabled(): bool {
		return (bool) get_option( self::OPTION_ENABLED, true );
	}

	/** Whether the coupon code is loaded and there is anything to switch. */
	public static function provider_available(): bool {
		return function_exists( 'osa_signupcoupon_issue' );
	}

	/**
	 * The saved terms, or null when none were ever saved (the module's own
	 * defaults then apply).
	 *
	 * @return array{amount:float,minimum:float,days:int}|null
	 */
	public static function saved_terms(): ?array {
		$stored = get_option( self::OPTION_TERMS );
		return is_array( $stored ) ? self::sanitize_terms( $stored ) : null;
	}

	/**
	 * Pure. The terms option after a settings save.
	 *
	 * @param mixed $input What the form posted.
	 * @return array{amount:float,minimum:float,days:int}
	 */
	public static function sanitize_terms( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$num   = static fn( string $key ): float => isset( $input[ $key ] ) && is_numeric( $input[ $key ] ) ? max( 0.0, round( (float) $input[ $key ], 2 ) ) : 0.0;
		return array(
			'amount'  => $num( 'amount' ),
			'minimum' => $num( 'minimum' ),
			'days'    => max( 1, (int) $num( 'days' ) ),
		);
	}

	public function register(): void {
		// Not admin-only: the offer copy on the storefront asks the same
		// question, and it has to get the same answer.
		add_filter( 'osa_signup_coupon_config', array( $this, 'apply_switch' ) );
	}

	/**
	 * @param mixed $config The coupon module's resolved config array.
	 * @return mixed
	 */
	public function apply_switch( $config ) {
		if ( is_array( $config ) ) {
			$config['enabled'] = self::enabled();
			$terms             = self::saved_terms();
			if ( null !== $terms ) {
				$config = array_merge( $config, $terms );
			}
		}
		return $config;
	}
}
