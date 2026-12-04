<?php
declare( strict_types=1 );

use FflCore\SEO\Frontend\Head;
use FflCore\SEO\Resolver;
use FflCore\SEO\Store;
use PHPUnit\Framework\TestCase;

/**
 * /shop/ is a post-type archive, so no post or term SEO meta reaches it. Its
 * title and description come from the 'shop' templates in settings; an empty
 * template must leave today's output alone.
 *
 * THE TRAP: on OSA the shop page IS the front page (page_on_front = shop page),
 * so the front-page override must win before the shop template is consulted.
 */
final class ShopArchiveSeoTest extends TestCase {

	private const CTX = array(
		'title'    => 'Shop',
		'sitename' => 'Old Steel Arsenal',
		'sep'      => '|',
		'tagline'  => 'Honest steel.',
	);

	protected function setUp(): void {
		$this->resetSettingsCache();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['osa_bc'], $GLOBALS['__ffl_test_options'], $GLOBALS['ffl_test_post_meta'] );
		$this->resetSettingsCache();
	}

	private function resetSettingsCache(): void {
		( new ReflectionClass( Store::class ) )->getProperty( 'settings_cache' )->setValue( null, null );
	}

	private function stageShop( array $extra = array() ): void {
		$GLOBALS['osa_bc'] = $extra + array(
			'is_shop'       => true,
			'is_front_page' => false,
			'is_home'       => false,
			'archive_title' => 'Shop',
			'bloginfo'      => array( 'name' => 'Old Steel Arsenal' ),
		);
		$GLOBALS['__ffl_test_options']['ffl_seo_settings'] = array(
			'separator'  => '|',
			'title_tmpl' => array( 'shop' => 'Surplus Guns for Sale %sep% %sitename%' ),
		);
	}

	// ─── pure helpers ───────────────────────────────────────────────────────

	public function test_empty_title_template_returns_empty_so_caller_keeps_wp_title(): void {
		$this->assertSame( '', Resolver::shop_archive_title( '', self::CTX ) );
		$this->assertSame( '', Resolver::shop_archive_title( '   ', self::CTX ) );
	}

	public function test_title_token_is_the_archive_title(): void {
		$this->assertSame( 'Shop | Old Steel Arsenal', Resolver::shop_archive_title( '%title% %sep% %sitename%', self::CTX ) );
	}

	public function test_page_number_only_from_page_two(): void {
		$this->assertSame( 'Shop | OSA', Resolver::with_page_number( 'Shop | OSA', '|', 0 ) );
		$this->assertSame( 'Shop | OSA', Resolver::with_page_number( 'Shop | OSA', '|', 1 ) );
		$this->assertSame( 'Shop | OSA | Page 2', Resolver::with_page_number( 'Shop | OSA', '|', 2 ) );
		$this->assertSame( '', Resolver::with_page_number( '', '|', 3 ) );
	}

	public function test_empty_description_template_returns_empty_for_fallback(): void {
		$this->assertSame( '', Resolver::shop_archive_description( '', self::CTX ) );
	}

	public function test_description_template_renders_and_clips_to_160(): void {
		$this->assertSame( 'Shop surplus rifles at Old Steel Arsenal.', Resolver::shop_archive_description( 'Shop surplus rifles at %sitename%.', self::CTX ) );
		$this->assertLessThanOrEqual( 160, mb_strlen( Resolver::shop_archive_description( str_repeat( 'surplus rifle ', 30 ), self::CTX ) ) );
	}

	// ─── archive_title_override(): branch selection ─────────────────────────

	public function test_shop_archive_uses_the_template(): void {
		$this->stageShop();
		$this->assertSame( 'Surplus Guns for Sale | Old Steel Arsenal', Head::archive_title_override() );
	}

	public function test_shop_page_two_gets_the_page_number(): void {
		$this->stageShop( array( 'query_vars' => array( 'paged' => 2 ) ) );
		$this->assertSame( 'Surplus Guns for Sale | Old Steel Arsenal | Page 2', Head::archive_title_override() );
	}

	public function test_front_page_override_wins_when_the_shop_is_the_front_page(): void {
		$this->stageShop( array( 'is_front_page' => true ) );
		$GLOBALS['__ffl_test_options']['page_on_front'] = 6;
		$GLOBALS['ffl_test_post_meta'][6]['_ffl_seo_title'] = 'Old Steel Arsenal | Surplus & Collectible Firearms';
		$this->assertSame( 'Old Steel Arsenal | Surplus & Collectible Firearms', Head::archive_title_override() );
	}

	public function test_product_search_is_not_the_shop(): void {
		$this->stageShop( array( 'is_search' => true ) );
		$this->assertNull( Head::archive_title_override() );
		$this->assertFalse( Resolver::is_shop_archive() );
	}

	public function test_unconfigured_shop_keeps_wordpress_title(): void {
		$this->stageShop();
		$GLOBALS['__ffl_test_options']['ffl_seo_settings']['title_tmpl'] = array();
		$this->assertSame( '', Head::archive_title_override() );
	}
}
