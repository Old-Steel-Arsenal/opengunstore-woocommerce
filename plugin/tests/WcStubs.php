<?php
/**
 * Shared WooCommerce runtime stubs for the pure-PHP unit suite.
 *
 * Only what the tests actually need: the `WC()` accessor and its
 * `->countries->get_states()` table, which the restricted-states normalizer
 * consults to turn a full state name ("California") into a code ("CA").
 *
 * Kept OUT of tests/bootstrap.php so `WC()` is not defined for suites that
 * never need it. Be honest about how weak that is: PHP cannot undefine a
 * function, and PHPUnit loads every test file into one process, so as soon as
 * ANY file requires this one, `function_exists( 'WC' )` is true for the whole
 * run. This moves the definition point from "always" to "from the first
 * requiring file onward" — it is not isolation.
 *
 * Consequence: a test that depends on WooCommerce being ABSENT (several
 * branches in Validator / OrderMeta read `function_exists( 'WC' )`) must not
 * rely on load order. Either assert the precondition explicitly, or mark the
 * case `@runInSeparateProcess`.
 *
 * `FflCoreTestWc::uninstall()` covers the common case instead: `WC()` stays
 * defined but returns null, which is the "WooCommerce not booted" shape the
 * production guards actually check for.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

if ( ! class_exists( 'FflCoreTestCountries' ) ) {
	/** Stand-in for WC_Countries — just the states table. */
	final class FflCoreTestCountries {
		/** @var array<string,array<string,string>> country code => (state code => state name) */
		public array $tables = array();

		/**
		 * @param string|null $cc Country code.
		 * @return array<string,string>
		 */
		public function get_states( $cc = null ): array {
			return $this->tables[ strtoupper( (string) $cc ) ] ?? array();
		}
	}
}

if ( ! class_exists( 'FflCoreTestSession' ) ) {
	/** Stand-in for WC_Session: the two calls production code makes. */
	final class FflCoreTestSession {
		/** @var array<string,mixed> */
		public array $data = array();
		public function get( $key, $default = null ) { return $this->data[ $key ] ?? $default; }
		public function set( $key, $value ): void { $this->data[ $key ] = $value; }
	}
}

if ( ! class_exists( 'FflCoreTestWc' ) ) {
	/** Stand-in for the WooCommerce singleton returned by `WC()`. */
	final class FflCoreTestWc {
		public ?FflCoreTestCountries $countries = null;

		/**
		 * Declared (as null) rather than left undefined because production code
		 * probes `WC()->session` directly — an undefined property would raise a
		 * PHP warning that PHPUnit turns into a failure, hiding the branch the
		 * test is actually about. Null is the honest "no session" shape.
		 */
		public $session = null;
		/** Same reasoning as $session — WC()->cart is probed by BlockIntegration. */
		public $cart = null;
		/** Same reasoning — WC()->customer is probed by the cart pre-check. */
		public $customer = null;

		/**
		 * Make `WC()` return a live stub carrying the given states tables.
		 *
		 * @param array<string,array<string,string>> $tables country code => (state code => name).
		 */
		public static function install( array $tables ): void {
			$countries         = new FflCoreTestCountries();
			$countries->tables = $tables;
			$wc                = new self();
			$wc->countries     = $countries;

			$GLOBALS['__ffl_test_wc'] = $wc;
		}

		/** Make `WC()` return null again (WooCommerce not booted). */
		public static function uninstall(): void {
			$GLOBALS['__ffl_test_wc'] = null;
		}
	}
}

if ( ! function_exists( 'WC' ) ) {
	/**
	 * @return FflCoreTestWc|null
	 */
	function WC() {
		return $GLOBALS['__ffl_test_wc'] ?? null;
	}
}

if ( ! class_exists( 'FflCoreCrFakeProduct' ) ) {
	/**
	 * Product double with the getters CartClassifier / ProductMeta /
	 * RestrictedStatesGuard actually call.
	 *
	 * Lives here rather than in one test file because two suites now build real
	 * orders with it — the order-screen suite needs it to reproduce a
	 * checkout-created C&R order end to end. Subclasses the deliberately-empty
	 * WC_Product marker from bootstrap.php (see the note there).
	 */
	final class FflCoreCrFakeProduct extends \WC_Product {
		public function __construct(
			private array $product_meta = array(),
			private int $product_id = 1,
			private string $product_name = 'Test Product'
		) {}
		public function get_id(): int { return $this->product_id; }
		public function get_parent_id(): int { return 0; }
		public function get_name(): string { return $this->product_name; }
		public function get_sku(): string { return 'SKU-' . $this->product_id; }
		public function get_meta( $key, $single = true ) { return $this->product_meta[ $key ] ?? ''; }
	}
}
