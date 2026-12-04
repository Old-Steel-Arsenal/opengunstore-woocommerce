<?php
declare( strict_types=1 );

use FflCore\SettingsPage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../opengunstore/admin/class-settings-page.php';

final class SubmenuOrderTest extends TestCase {

	private static function item( string $slug, string $cap = 'manage_woocommerce' ): array {
		return array( $slug, $cap, $slug );
	}

	private const LABELS = array(
		'ffl-core-filter'   => 'Catalog',
		'seo'               => 'SEO',
		'marketing'         => 'Marketing',
		'ffl-seo-health'    => 'Health',
		'osa-ga4-ecommerce' => 'GA4',
	);

	public function test_known_pages_follow_the_fixed_order_and_unknown_ones_keep_their_place_after_them(): void {
		$registered = array_map(
			array( self::class, 'item' ),
			array( 'ffl-core-settings', 'opengunstore', 'ffl-seo-settings', 'ffl-seo-health', 'ffl-seo-redirects', 'someone-elses', 'osa-heardfrom', 'ffl-core-filter', 'ffl-core-map', 'ffl-dropship', 'opengunstore-features', 'another', 'osa-ga4-ecommerce' )
		);
		$slugs = array_column( SettingsPage::order_submenu( $registered ), 2 );

		$this->assertSame(
			array( 'opengunstore', 'opengunstore-features', 'ffl-core-settings', 'ffl-dropship', 'ffl-core-map', 'ffl-core-filter', 'ffl-seo-settings', 'ffl-seo-health', 'ffl-seo-redirects', 'osa-ga4-ecommerce', 'osa-heardfrom', 'someone-elses', 'another' ),
			$slugs
		);
	}

	public function test_a_switched_off_module_is_simply_absent(): void {
		$slugs = array_column( SettingsPage::order_submenu( array_map( array( self::class, 'item' ), array( 'ffl-seo-health', 'ffl-core-settings' ) ) ), 2 );
		$this->assertSame( array( 'ffl-core-settings', 'ffl-seo-health' ), $slugs );
	}

	public function test_a_group_shows_one_entry_under_its_name_and_hides_the_rest(): void {
		$items = array(
			self::item( 'ffl-core-settings' ),
			self::item( 'ffl-seo-settings', 'manage_options' ),
			self::item( 'ffl-seo-health', 'edit_products' ),
			self::item( 'ffl-seo-redirects', 'manage_options' ),
			self::item( 'ffl-core-filter' ),
			self::item( 'osa-heardfrom' ),
		);
		$admin = SettingsPage::arrange_submenu( $items, static fn() => true, self::LABELS );
		$this->assertSame( array( 'ffl-core-settings', 'ffl-core-filter', 'ffl-seo-settings', 'ffl-seo-health', 'ffl-seo-redirects', 'osa-heardfrom' ), array_column( $admin, 2 ) );
		$this->assertSame( array( 'ffl-core-settings', 'Catalog', 'SEO', 'ffl-seo-health', 'ffl-seo-redirects', 'Marketing' ), array_column( $admin, 0 ) );
		// Hidden, not removed: their URLs and access checks stay WordPress's.
		$this->assertSame( array( '', '', '', 'hidden', 'hidden', '' ), array_map( static fn( $i ) => $i[4] ?? '', $admin ) );
	}

	public function test_a_shop_manager_gets_the_first_group_page_they_may_open(): void {
		$items = array(
			self::item( 'ffl-seo-settings', 'manage_options' ),
			self::item( 'ffl-seo-health', 'edit_products' ),
			self::item( 'ffl-seo-redirects', 'manage_options' ),
		);
		$manager = SettingsPage::arrange_submenu( $items, static fn( string $cap ) => 'manage_options' !== $cap, self::LABELS );
		$this->assertSame( 'SEO', $manager[1][0], 'Health stands for SEO' );
		$this->assertSame( '', $manager[1][4] ?? '' );
		$this->assertSame( 'hidden', $manager[0][4] );
		$this->assertSame( 'hidden', $manager[2][4] );
	}
}
