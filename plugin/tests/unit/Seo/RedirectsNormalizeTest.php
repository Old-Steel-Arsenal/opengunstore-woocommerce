<?php
declare( strict_types=1 );

use FflCore\SEO\Redirects;
use PHPUnit\Framework\TestCase;

/**
 * Pure unit tests for Redirects::normalize_path.
 * No WordPress runtime required.
 */
final class RedirectsNormalizeTest extends TestCase {

	/** @dataProvider path_provider */
	public function test_normalize_path( string $input, string $expected ): void {
		$this->assertSame( $expected, Redirects::normalize_path( $input ) );
	}

	public static function path_provider(): array {
		return [
			'full URL with query strips to path, trailing slash removed' => [
				'https://x.com/Shop/?a=1',
				'/Shop',
			],
			'trailing slash stripped on multi-segment path' => [
				'/a/b/',
				'/a/b',
			],
			'empty string returns root' => [
				'',
				'/',
			],
			'bare root slash preserved' => [
				'/',
				'/',
			],
			'bare path without host preserved' => [
				'/foo',
				'/foo',
			],
		];
	}
}
