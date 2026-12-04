<?php
/**
 * Updates from GitHub releases: which version counts as newer, which download
 * address is accepted, and that every failure is "no update" (and is cached, so
 * a dead GitHub is not asked again on every check).
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

namespace FflCore\Tests\Unit;

use FflCore\Tests\HttpRecorder;
use FflCore\Updater;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../opengunstore/includes/class-updater.php';

final class UpdaterTest extends TestCase {

	private const ZIP = 'https://github.com/Old-Steel-Arsenal/opengunstore-woocommerce/releases/download/v1.2.0/opengunstore.zip';

	protected function setUp(): void {
		HttpRecorder::reset();
		unset( $GLOBALS['__ffl_test_transients'][ Updater::CACHE ] );
	}

	protected function tearDown(): void {
		$this->setUp();
	}

	/** @param array<string,mixed> $over */
	private static function release( array $over = array() ): string {
		return (string) json_encode(
			array_merge(
				array(
					'tag_name'     => 'v1.2.0',
					'html_url'     => 'https://github.com/Old-Steel-Arsenal/opengunstore-woocommerce/releases/tag/v1.2.0',
					'body'         => "Fixes\n<script>x</script>",
					'published_at' => '2026-12-01T00:00:00Z',
					'draft'        => false,
					'prerelease'   => false,
					'assets'       => array( array( 'browser_download_url' => self::ZIP ) ),
				),
				$over
			)
		);
	}

	/** @return array<string,array{0:string,1:string,2:?string}> */
	public static function versions(): array {
		return array(
			'patch'              => array( 'v1.0.1', '1.0.0', '1.0.1' ),
			'no v'               => array( '1.1.0', '1.0.0', '1.1.0' ),
			'two digits'         => array( 'v1.10.0', '1.9.9', '1.10.0' ),
			'same'               => array( 'v1.0.0', '1.0.0', null ),
			'older'              => array( 'v0.11.0', '1.0.0', null ),
			'pre-release tag'    => array( 'v1.1.0-rc.1', '1.0.0', null ),
			'not a version'      => array( 'latest', '1.0.0', null ),
			'empty'              => array( '', '1.0.0', null ),
		);
	}

	#[DataProvider( 'versions' )]
	public function test_newer( string $tag, string $installed, ?string $expected ): void {
		$this->assertSame( $expected, Updater::newer( $tag, $installed ) );
	}

	/** @return array<string,array{0:mixed,1:?string}> */
	public static function assets(): array {
		$dl = 'https://github.com/Old-Steel-Arsenal/opengunstore-woocommerce/releases/download/';
		return array(
			'release zip'               => array( array( array( 'browser_download_url' => $dl . 'v1.2.0/opengunstore.zip' ) ), $dl . 'v1.2.0/opengunstore.zip' ),
			'first zip wins'            => array( array( array( 'browser_download_url' => $dl . 'v1.2.0/notes.txt' ), array( 'browser_download_url' => $dl . 'v1.2.0/a.ZIP' ) ), $dl . 'v1.2.0/a.ZIP' ),
			'another repository'        => array( array( array( 'browser_download_url' => 'https://github.com/someone/opengunstore-woocommerce/releases/download/v1.2.0/opengunstore.zip' ) ), null ),
			'look-alike repository'     => array( array( array( 'browser_download_url' => 'https://github.com/Old-Steel-Arsenal/opengunstore-woocommerce-x/releases/download/v1/o.zip' ) ), null ),
			'look-alike host'           => array( array( array( 'browser_download_url' => 'https://github.com.evil.test/Old-Steel-Arsenal/opengunstore-woocommerce/releases/download/v1/o.zip' ) ), null ),
			'plain http'                => array( array( array( 'browser_download_url' => 'http://github.com/Old-Steel-Arsenal/opengunstore-woocommerce/releases/download/v1/o.zip' ) ), null ),
			'source archive'            => array( array( array( 'browser_download_url' => 'https://github.com/Old-Steel-Arsenal/opengunstore-woocommerce/archive/refs/tags/v1.2.0.zip' ) ), null ),
			'climbs out of releases'    => array( array( array( 'browser_download_url' => $dl . '../../../../evil/x/releases/download/v1/o.zip' ) ), null ),
			'not a zip'                 => array( array( array( 'browser_download_url' => $dl . 'v1.2.0/opengunstore.tar.gz' ) ), null ),
			'no assets'                 => array( array(), null ),
			'junk'                      => array( 'junk', null ),
			'url not a string'          => array( array( array( 'browser_download_url' => array( 'x' ) ) ), null ),
		);
	}

	/** @param mixed $assets */
	#[DataProvider( 'assets' )]
	public function test_only_a_zip_from_the_repositorys_releases_is_accepted( $assets, ?string $expected ): void {
		$this->assertSame( $expected, Updater::package( $assets ) );
	}

	public function test_a_newer_release_is_offered_for_this_plugin_only(): void {
		HttpRecorder::stub( Updater::API, 200, self::release() );
		$updater = new Updater( 'opengunstore/opengunstore.php', '1.0.0' );

		$this->assertSame(
			array(
				'slug'        => 'opengunstore',
				'version'     => '1.2.0',
				'new_version' => '1.2.0',
				'url'         => 'https://github.com/Old-Steel-Arsenal/opengunstore-woocommerce/releases/tag/v1.2.0',
				'package'     => self::ZIP,
			),
			$updater->update( false, array(), 'opengunstore/opengunstore.php' )
		);
		$this->assertSame( 'kept', $updater->update( 'kept', array(), 'other/other.php' ), "another plugin's answer is left alone" );
		$this->assertCount( 1, HttpRecorder::$calls, 'one request, then the cache' );
		$this->assertSame( array(), HttpRecorder::$calls[0]['args']['headers']['Authorization'] ?? array(), 'no credentials' );

		$this->assertFalse( ( new Updater( 'opengunstore/opengunstore.php', '1.2.0' ) )->update( false, array(), 'opengunstore/opengunstore.php' ), 'already on it' );
	}

	public function test_the_details_popup_shows_the_release_escaped(): void {
		HttpRecorder::stub( Updater::API, 200, self::release() );
		$updater = new Updater( 'opengunstore/opengunstore.php', '1.0.0' );

		$info = $updater->details( false, 'plugin_information', (object) array( 'slug' => 'opengunstore' ) );
		$this->assertSame( '1.2.0', $info->version );
		$this->assertSame( self::ZIP, $info->download_link );
		$this->assertStringNotContainsString( '<script>', $info->sections['changelog'] );

		$this->assertFalse( $updater->details( false, 'plugin_information', (object) array( 'slug' => 'woocommerce' ) ) );
		$this->assertFalse( $updater->details( false, 'query_plugins', (object) array( 'slug' => 'opengunstore' ) ) );
	}

	/** @return array<string,array{0:int,1:string}> */
	public static function failures(): array {
		return array(
			'rate limited'      => array( 403, '{"message":"API rate limit exceeded"}' ),
			'no release'        => array( 404, '{"message":"Not Found"}' ),
			'not json'          => array( 200, '<html>' ),
			'draft'             => array( 200, self::release( array( 'draft' => true ) ) ),
			'pre-release'       => array( 200, self::release( array( 'prerelease' => true ) ) ),
			'bad tag'           => array( 200, self::release( array( 'tag_name' => 'nightly' ) ) ),
			'foreign asset'     => array( 200, self::release( array( 'assets' => array( array( 'browser_download_url' => 'https://evil.test/o.zip' ) ) ) ) ),
		);
	}

	#[DataProvider( 'failures' )]
	public function test_a_failure_is_no_update_and_is_not_retried_until_the_cache_expires( int $code, string $body ): void {
		HttpRecorder::stub( Updater::API, $code, $body );
		$updater = new Updater( 'opengunstore/opengunstore.php', '1.0.0' );

		$this->assertFalse( $updater->update( false, array(), 'opengunstore/opengunstore.php' ) );
		$this->assertFalse( $updater->details( false, 'plugin_information', (object) array( 'slug' => 'opengunstore' ) ) );
		$this->assertCount( 1, HttpRecorder::$calls );
		$this->assertSame( '', $GLOBALS['__ffl_test_transients'][ Updater::CACHE ] );
	}

	public function test_a_cached_release_whose_download_is_not_ours_is_fetched_again(): void {
		$GLOBALS['__ffl_test_transients'][ Updater::CACHE ] = array(
			'version' => '9.9.9',
			'url'     => 'https://example.test',
			'package' => 'https://evil.example.test/opengunstore.zip',
			'notes'   => '',
			'published' => '',
		);
		HttpRecorder::stub( Updater::API, 200, self::release() );

		$release = Updater::release();

		$this->assertSame( self::ZIP, $release['package'] );
		$this->assertSame( '1.2.0', $release['version'] );
		$this->assertCount( 1, HttpRecorder::$calls );

		// A good cached release is still served from the cache.
		Updater::release();
		$this->assertCount( 1, HttpRecorder::$calls );
	}

	public function test_a_network_error_is_no_update(): void {
		HttpRecorder::$responses[ Updater::API ] = new \WP_Error( 'http_request_failed', 'timed out' );
		$this->assertFalse( ( new Updater( 'opengunstore/opengunstore.php', '1.0.0' ) )->update( false, array(), 'opengunstore/opengunstore.php' ) );
	}
}
