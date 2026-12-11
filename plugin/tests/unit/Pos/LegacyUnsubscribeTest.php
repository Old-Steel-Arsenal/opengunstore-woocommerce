<?php
/**
 * Pos\LegacyUnsubscribe::target — which requests are FluentCRM unsubscribe links
 * the shop should hand to the POS, and where exactly they go. The decision is
 * pure; the redirect around it is three WordPress calls.
 */

declare( strict_types=1 );

use FflCore\Pos\LegacyUnsubscribe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../opengunstore/includes/pos/class-legacy-unsubscribe.php';

final class LegacyUnsubscribeTest extends TestCase {

	private const POS = 'https://pos.example.com';

	/** The shape FluentCRM mints: 32 hex characters, two underscores, the contact id. */
	private const HASH = '0123456789abcdef0123456789abcdef__4821';

	/** @return array<string,mixed> */
	private static function link( array $over = array() ): array {
		return array_merge( array( 'fluentcrm' => '1', 'route' => 'unsubscribe', 'secure_hash' => self::HASH ), $over );
	}

	public function test_an_old_link_goes_to_the_pos_with_its_hash(): void {
		$this->assertSame(
			'https://pos.example.com/unsubscribe?legacy=0123456789abcdef0123456789abcdef__4821',
			LegacyUnsubscribe::target( self::link(), false, self::POS )
		);
	}

	public function test_a_manage_subscription_link_goes_to_the_same_page(): void {
		$this->assertSame( self::POS . '/unsubscribe?legacy=' . self::HASH, LegacyUnsubscribe::target( self::link( array( 'route' => 'manage_subscription' ) ), false, self::POS ) );
	}

	public function test_a_one_click_post_stays_a_post_and_a_clicked_link_is_a_plain_redirect(): void {
		$this->assertSame( 307, LegacyUnsubscribe::status( self::link(), 'POST' ) );
		$this->assertSame( 307, LegacyUnsubscribe::status( self::link(), 'post' ) );
		$this->assertSame( 302, LegacyUnsubscribe::status( self::link(), 'GET' ) );
		$this->assertSame( 302, LegacyUnsubscribe::status( self::link(), 'HEAD' ) );
		// Nothing posts to the manage-subscription link to leave the list.
		$this->assertSame( 302, LegacyUnsubscribe::status( self::link( array( 'route' => 'manage_subscription' ) ), 'POST' ) );
	}

	public function test_what_else_the_link_carries_is_left_behind(): void {
		$query = self::link( array( 'ce_id' => '77', 'utm_source' => 'x', 'legacy' => 'other', 'redirect_to' => 'https://evil.example.net/' ) );
		$this->assertSame( self::POS . '/unsubscribe?legacy=' . self::HASH, LegacyUnsubscribe::target( $query, false, self::POS ) );
	}

	public function test_every_character_a_hash_may_hold_arrives_unchanged_and_url_encoded(): void {
		// The whole accepted alphabet; `-` and `_` are the only non-alphanumerics,
		// and URL-encoding leaves both as they are.
		$hash = 'AZaz09_-' . str_repeat( 'k', 8 );
		$url  = LegacyUnsubscribe::target( self::link( array( 'secure_hash' => $hash ) ), false, self::POS );
		$this->assertSame( self::POS . '/unsubscribe?legacy=' . rawurlencode( $hash ), $url );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $back );
		$this->assertSame( array( 'legacy' => $hash ), $back );
	}

	public function test_the_fluentcrm_argument_only_has_to_be_there(): void {
		// FluentCRM itself tests isset(), whatever the value.
		foreach ( array( '1', '', '0', 'yes' ) as $value ) {
			$this->assertNotSame( '', LegacyUnsubscribe::target( self::link( array( 'fluentcrm' => $value ) ), false, self::POS ), var_export( $value, true ) );
		}
	}

	public function test_while_fluentcrm_is_active_the_link_is_its_own(): void {
		$this->assertSame( '', LegacyUnsubscribe::target( self::link(), true, self::POS ) );
	}

	/** @return array<string,array{0:array<string,mixed>}> */
	public static function not_ours(): array {
		$link = array( 'fluentcrm' => '1', 'route' => 'unsubscribe', 'secure_hash' => self::HASH );
		return array(
			'an ordinary page'          => array( array() ),
			'no fluentcrm argument'     => array( array_diff_key( $link, array( 'fluentcrm' => 1 ) ) ),
			'no route'                  => array( array_diff_key( $link, array( 'route' => 1 ) ) ),
			'another FluentCRM route'   => array( array_merge( $link, array( 'route' => 'confirmation' ) ) ),
			'the open pixel'            => array( array_merge( $link, array( 'route' => 'open' ) ) ),
			'route in another case'     => array( array_merge( $link, array( 'route' => 'Unsubscribe' ) ) ),
			'route as an array'         => array( array_merge( $link, array( 'route' => array( 'unsubscribe' ) ) ) ),
			'no hash'                   => array( array_diff_key( $link, array( 'secure_hash' => 1 ) ) ),
			'empty hash'                => array( array_merge( $link, array( 'secure_hash' => '' ) ) ),
			'hash too short (7)'        => array( array_merge( $link, array( 'secure_hash' => 'abcdef1' ) ) ),
			'hash too long (129)'       => array( array_merge( $link, array( 'secure_hash' => str_repeat( 'a', 129 ) ) ) ),
			'hash as an array'          => array( array_merge( $link, array( 'secure_hash' => array( self::HASH ) ) ) ),
			'hash with a space'         => array( array_merge( $link, array( 'secure_hash' => 'abcdef12 34567890' ) ) ),
			'hash with a slash'         => array( array_merge( $link, array( 'secure_hash' => 'abcdef12/../admin' ) ) ),
			'hash with a query string'  => array( array_merge( $link, array( 'secure_hash' => 'abcdef12&next=1' ) ) ),
			'hash with a percent sign'  => array( array_merge( $link, array( 'secure_hash' => 'abcdef12%0d%0a' ) ) ),
			'hash with a line break'    => array( array_merge( $link, array( 'secure_hash' => "abcdef123456\r\nLocation: https://evil.example.net" ) ) ),
			'hash with a trailing line' => array( array_merge( $link, array( 'secure_hash' => self::HASH . "\n" ) ) ),
			'hash with a dot'           => array( array_merge( $link, array( 'secure_hash' => 'abcdef12.3456' ) ) ),
			'hash that is not ASCII'    => array( array_merge( $link, array( 'secure_hash' => 'abcdéf123456' ) ) ),
		);
	}

	/** @param array<string,mixed> $query */
	#[DataProvider( 'not_ours' )]
	public function test_anything_else_is_left_to_wordpress( array $query ): void {
		$this->assertSame( '', LegacyUnsubscribe::target( $query, false, self::POS ) );
	}

	public function test_the_shortest_and_longest_hashes_are_taken(): void {
		foreach ( array( 8, 128 ) as $length ) {
			$hash = str_repeat( 'a', $length );
			$this->assertSame( self::POS . '/unsubscribe?legacy=' . $hash, LegacyUnsubscribe::target( self::link( array( 'secure_hash' => $hash ) ), false, self::POS ), "$length characters" );
		}
	}

	public function test_a_shop_without_a_pos_sends_nobody_anywhere(): void {
		foreach ( array( '', '   ', '/' ) as $none ) {
			$this->assertSame( '', LegacyUnsubscribe::target( self::link(), false, $none ), var_export( $none, true ) );
		}
	}

	public function test_a_pos_address_that_is_not_a_web_address_is_refused(): void {
		foreach ( array( 'javascript:alert(1)', 'ftp://pos.example.com', '//pos.example.com', 'pos.example.com', 'https://', 'https:///unsubscribe' ) as $bad ) {
			$this->assertSame( '', LegacyUnsubscribe::target( self::link(), false, $bad ), $bad );
		}
	}

	public function test_a_trailing_slash_on_the_pos_address_changes_nothing(): void {
		$want = 'https://pos.example.com/unsubscribe?legacy=' . self::HASH;
		foreach ( array( 'https://pos.example.com', 'https://pos.example.com/', 'https://pos.example.com//', ' https://pos.example.com/ ' ) as $base ) {
			$this->assertSame( $want, LegacyUnsubscribe::target( self::link(), false, $base ), var_export( $base, true ) );
		}
		// A POS served from a port or under a path keeps both.
		$this->assertSame( 'http://pos.example.com:8000/shop/unsubscribe?legacy=' . self::HASH, LegacyUnsubscribe::target( self::link(), false, 'http://pos.example.com:8000/shop/' ) );
	}

	public function test_it_is_on_init_before_wordpress_picks_a_page(): void {
		ffl_test_reset_hooks();
		LegacyUnsubscribe::register();
		$row = ffl_test_hook( 'init', 'maybe_redirect' );
		$this->assertNotNull( $row );
		$this->assertSame( array( LegacyUnsubscribe::class, 'maybe_redirect' ), $row['callback'] );
		$this->assertSame( array( 'init' ), ffl_test_hooks_for( 'maybe_redirect' ), 'not on a template hook: the page must not be built first' );
		ffl_test_reset_hooks();
	}
}
