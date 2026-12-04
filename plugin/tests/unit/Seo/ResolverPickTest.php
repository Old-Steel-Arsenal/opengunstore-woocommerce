<?php
declare( strict_types=1 );

use FflCore\SEO\Resolver;
use PHPUnit\Framework\TestCase;

final class ResolverPickTest extends TestCase {

	public function test_first_non_empty_wins(): void {
		$this->assertSame( 'override', Resolver::pick( array( 'override', 'template', 'auto' ) ) );
	}

	public function test_skips_empty_and_whitespace(): void {
		$this->assertSame( 'template', Resolver::pick( array( '', '   ', 'template', 'auto' ) ) );
	}

	public function test_empty_when_all_blank(): void {
		$this->assertSame( '', Resolver::pick( array( '', null, '  ' ) ) );
	}
}
