<?php
/**
 * REST image reuse: which requests it touches and which images it rewrites.
 */
declare( strict_types=1 );

use FflCore\RestImageReuse;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../opengunstore/includes/class-rest-image-reuse.php';

final class RestImageReuseTest extends TestCase {

	public function test_only_updates_of_one_existing_product(): void {
		$this->assertTrue( RestImageReuse::is_product_update( 'PUT', '/wc/v3/products/10589' ) );
		$this->assertTrue( RestImageReuse::is_product_update( 'post', '/wc/v3/products/10589' ) );
		$this->assertTrue( RestImageReuse::is_product_update( 'PATCH', '/wc/v2/products/7/' ) );
		// A create has no images of its own to keep.
		$this->assertFalse( RestImageReuse::is_product_update( 'POST', '/wc/v3/products' ) );
		$this->assertFalse( RestImageReuse::is_product_update( 'GET', '/wc/v3/products/10589' ) );
		$this->assertFalse( RestImageReuse::is_product_update( 'POST', '/wc/v3/products/batch' ) );
		$this->assertFalse( RestImageReuse::is_product_update( 'PUT', '/wc/v3/products/10589/variations/3' ) );
		$this->assertFalse( RestImageReuse::is_product_update( 'PUT', '/wc/v3/orders/12' ) );
	}

	public function test_known_urls_become_ids_unknown_stay_src(): void {
		$known  = array( 'https://img.example/A_1_HR.jpg' => 13865 );
		$images = array(
			array( 'src' => 'https://img.example/A_1_HR.jpg' ),
			array( 'src' => 'https://img.example/A_2_HR.jpg' ),
			array( 'id' => 42, 'src' => 'https://img.example/A_1_HR.jpg' ),
			array( 'src' => '' ),
			'junk',
		);
		$out = RestImageReuse::resolve( $images, $known );
		$this->assertSame( array( 'src' => 'https://img.example/A_1_HR.jpg', 'id' => 13865 ), $out[0] );
		$this->assertSame( $images[1], $out[1] ); // first sighting downloads as before
		$this->assertSame( $images[2], $out[2] ); // a caller's own id is never replaced
		$this->assertSame( $images[3], $out[3] );
		$this->assertSame( 'junk', $out[4] );
	}

	public function test_src_is_compared_in_its_stored_form(): void {
		// The tag is stored through esc_url_raw(); a raw src with stray whitespace still matches.
		$out = RestImageReuse::resolve( array( array( 'src' => " https://img.example/B.jpg\n" ) ), array( 'https://img.example/B.jpg' => 7 ) );
		$this->assertSame( 7, $out[0]['id'] );
	}

	public function test_nothing_known_leaves_the_list_identical(): void {
		$images = array( array( 'src' => 'https://img.example/B.jpg' ) );
		$this->assertSame( $images, RestImageReuse::resolve( $images, array() ) );
	}
}
