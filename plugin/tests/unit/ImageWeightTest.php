<?php
/**
 * ImageWeight: the scale threshold, the PNG/JPEG → WebP mapping (JPEG full
 * image exempt) and the encoder quality.
 */
declare( strict_types=1 );

namespace {
	if ( ! function_exists( 'wp_image_editor_supports' ) ) {
		function wp_image_editor_supports( $args = array() ) {
			return ! empty( $GLOBALS['ffl_test_webp_supported'] );
		}
	}
	if ( ! function_exists( 'wp_get_upload_dir' ) ) {
		function wp_get_upload_dir() {
			return array( 'error' => 'no uploads in unit tests' );
		}
	}
}

namespace FflCore\Tests {

	use FflCore\ImageWeight;
	use PHPUnit\Framework\TestCase;

	require_once __DIR__ . '/../../opengunstore/includes/class-image-weight.php';

	final class ImageWeightTest extends TestCase {

		protected function setUp(): void {
			( new \ReflectionProperty( ImageWeight::class, 'webp' ) )->setValue( null, null );
			ImageWeight::end_full_image( array() );
		}

		protected function tearDown(): void {
			unset( $GLOBALS['ffl_test_webp_supported'], $GLOBALS['osa_bc'] );
			ImageWeight::end_full_image( array() );
		}

		public function test_threshold_caps_at_max_edge_and_respects_disabled(): void {
			$this->assertSame( 1600, ImageWeight::threshold( 2560 ) );
			$this->assertSame( 1200, ImageWeight::threshold( 1200 ) );
			$this->assertFalse( ImageWeight::threshold( false ) );
		}

		public function test_renditions_map_png_and_jpeg_to_webp(): void {
			$GLOBALS['ffl_test_webp_supported'] = true;
			$this->assertSame(
				array( 'image/png' => 'image/webp', 'image/jpeg' => 'image/webp' ),
				ImageWeight::output_format( array() )
			);
			// A mapping already set for a type wins.
			$this->assertSame(
				array( 'image/png' => 'image/avif', 'image/jpeg' => 'image/webp' ),
				ImageWeight::output_format( array( 'image/png' => 'image/avif' ) )
			);
		}

		public function test_jpeg_full_image_is_not_converted_png_still_is(): void {
			$GLOBALS['ffl_test_webp_supported'] = true;
			// A caller that names no attachment (LiteSpeed's settings screen) does not start the phase.
			$this->assertSame( 1600, ImageWeight::begin_full_image( 1600, array(), '', 0 ) );
			$this->assertArrayHasKey( 'image/jpeg', ImageWeight::output_format( array() ) );
			$this->assertSame( 1600, ImageWeight::begin_full_image( 1600, array(), '/x.jpg', 42 ) );
			$this->assertSame( array( 'image/png' => 'image/webp' ), ImageWeight::output_format( array() ) );
			// Metadata saved: renditions follow and JPEG maps again; data passes through.
			$this->assertSame( array( 'x' => 1 ), ImageWeight::end_full_image( array( 'x' => 1 ) ) );
			$this->assertArrayHasKey( 'image/jpeg', ImageWeight::output_format( array() ) );
		}

		public function test_no_mapping_when_editor_cannot_write_webp(): void {
			$GLOBALS['ffl_test_webp_supported'] = false;
			$this->assertSame( array(), ImageWeight::output_format( array() ) );
		}

		public function test_quality_raised_for_jpeg_and_webp_only(): void {
			$this->assertSame( 90, ImageWeight::quality( 82, 'image/jpeg' ) );
			$this->assertSame( 90, ImageWeight::quality( 86, 'image/webp' ) );
			$this->assertSame( 82, ImageWeight::quality( 82, 'image/avif' ) );
		}

		public function test_mail_clients_get_jpeg_png_gif_as_is(): void {
			$this->assertTrue( ImageWeight::is_compatible( 'https://x/a-600x338.jpg' ) );
			$this->assertTrue( ImageWeight::is_compatible( 'https://x/a.JPEG?ver=2' ) );
			$this->assertTrue( ImageWeight::is_compatible( 'https://x/a.png' ) );
			$this->assertFalse( ImageWeight::is_compatible( 'https://x/a-600x338.webp' ) );
			$this->assertFalse( ImageWeight::is_compatible( 'https://x/a.avif' ) );
			// wp_get_attachment_image_src() is the shared stub (tests/stubs/wp-query-context.php).
			$GLOBALS['osa_bc'] = array( 'attachments' => array( 7 => array( 'url' => 'https://x/a-600x338.jpg', 'width' => 600 ) ) );
			$this->assertSame( 'https://x/a-600x338.jpg', ImageWeight::compatible_url( 7, 'woocommerce_single' ) );
			$this->assertSame( '', ImageWeight::compatible_url( 8, 'woocommerce_single' ) );
		}

		public function test_webp_without_a_jpeg_copy_still_returns_the_picture(): void {
			$GLOBALS['osa_bc'] = array( 'attachments' => array( 7 => array( 'url' => 'https://x/a-600x338.webp', 'width' => 600 ) ) );
			$this->assertSame( 'https://x/a-600x338.webp', ImageWeight::compatible_url( 7, 'woocommerce_single' ) );
		}
	}
}
