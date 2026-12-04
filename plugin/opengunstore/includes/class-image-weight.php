<?php
/**
 * Keep uploaded images light and sharp:
 *
 * - PNG images are written as WebP — renditions, and the "full" image too (core
 *   converts a mapped original even under the size threshold, keeping the PNG
 *   as `original_image`).
 * - JPEG renditions (thumbnails, the 600px single image, grids) are written as
 *   WebP; the JPEG "full" image is NOT converted — it is what the zoom/lightbox,
 *   og:image and feeds use, and re-encoding a photo the operator already
 *   prepared would only lose detail.
 * - JPEG and WebP are encoded at QUALITY instead of core's 82.
 * - Any original wider/taller than MAX_EDGE gets a scaled full size.
 * - Email and link-preview images go through compatible_url(): classic Outlook
 *   and some preview crawlers do not read WebP, so they get a JPEG (or, for a
 *   PNG upload, PNG) copy.
 *
 * Distributor product shots arrive as 1–7 MB PNGs; the product gallery linked
 * the untouched original and every rendition was PNG too (Ahrefs 2026-11-12:
 * 355 images over 1 MB). All knobs are WordPress core filters — the original
 * file stays on disk untouched (WP keeps it as `original_image`), only what the
 * site references changes. Existing attachments pick this up on
 * `wp media regenerate`.
 *
 * Telling the full image from renditions: wp_create_image_subsizes() fires
 * `big_image_size_threshold` before it handles the full image and
 * `wp_update_attachment_metadata` once that is saved, before any rendition is
 * made. Between the two the JPEG mapping is withheld.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class ImageWeight {

	/** Longest edge, in px, of the image WordPress treats as the full size. */
	public const MAX_EDGE = 1600;

	/** Encoder quality for JPEG and WebP output (core default 82). */
	public const QUALITY = 90;

	/** Core fires the output-format filter many times per upload: probe the editor once. */
	private static ?bool $webp = null;

	/** True while core is writing an attachment's full image. */
	private static bool $full_image = false;

	public static function register(): void {
		add_filter( 'big_image_size_threshold', array( self::class, 'threshold' ) );
		add_filter( 'big_image_size_threshold', array( self::class, 'begin_full_image' ), PHP_INT_MAX, 4 );
		add_filter( 'wp_update_attachment_metadata', array( self::class, 'end_full_image' ), PHP_INT_MAX );
		add_filter( 'image_editor_output_format', array( self::class, 'output_format' ) );
		add_filter( 'wp_editor_set_quality', array( self::class, 'quality' ), 10, 2 );
	}

	/** Lower core's 2560 default; leave scaling off if something disabled it. */
	public static function threshold( $threshold ) {
		if ( false === $threshold ) {
			return false;
		}
		return min( (int) $threshold, self::MAX_EDGE );
	}

	/**
	 * Pass-through: the full image is being handled from here on. Only core's
	 * call names an attachment; a settings screen asking for the value does not.
	 */
	public static function begin_full_image( $threshold, $imagesize = array(), $file = '', $attachment_id = 0 ) {
		if ( (int) $attachment_id > 0 ) {
			self::$full_image = true;
		}
		return $threshold;
	}

	/** Pass-through: the full image is saved; renditions come next. */
	public static function end_full_image( $data ) {
		self::$full_image = false;
		return $data;
	}

	/**
	 * Write PNG output, and JPEG renditions, as WebP when the server's image
	 * editor can encode WebP; otherwise leave the mapping alone. A mapping
	 * already set for a type wins.
	 *
	 * @param array<string,string> $formats
	 * @return array<string,string>
	 */
	public static function output_format( $formats ): array {
		$formats = is_array( $formats ) ? $formats : array();
		self::$webp ??= (bool) \wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
		if ( ! self::$webp ) {
			return $formats;
		}
		$formats += array( 'image/png' => 'image/webp' );
		if ( ! self::$full_image ) {
			$formats += array( 'image/jpeg' => 'image/webp' );
		}
		return $formats;
	}

	/**
	 * @param int|mixed $quality
	 * @param string    $mime_type
	 * @return int|mixed
	 */
	public static function quality( $quality, $mime_type = '' ) {
		return in_array( $mime_type, array( 'image/jpeg', 'image/webp' ), true ) ? self::QUALITY : $quality;
	}

	/**
	 * URL of the attachment at $size (core falls back to the full image) in a
	 * format every mail client and link-preview crawler reads: the image itself
	 * when it is JPEG/PNG/GIF, else a copy of the same size and crop, made once
	 * from the original upload into uploads/ffl-core-compat/ — PNG when the
	 * upload was a PNG (keeps transparency), JPEG otherwise. When the copy
	 * cannot be made the WebP URL is returned — a picture most clients show
	 * beats none. '' when the attachment has no image.
	 * lazy: copies are never pruned (tens of KB each); delete the folder to rebuild.
	 */
	public static function compatible_url( int $attachment_id, string $size ): string {
		$src = \wp_get_attachment_image_src( $attachment_id, $size );
		if ( ! $src || empty( $src[0] ) ) {
			return '';
		}
		$url = (string) $src[0];
		if ( self::is_compatible( $url ) ) {
			return $url;
		}
		$copy = self::compatible_copy( $attachment_id, (int) $src[1], (int) $src[2] );
		return '' !== $copy ? $copy : $url;
	}

	/** JPEG, PNG and GIF: what every mail client renders. */
	public static function is_compatible( string $url ): bool {
		$ext = strtolower( pathinfo( (string) \wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		return in_array( $ext, array( 'jpg', 'jpeg', 'png', 'gif' ), true );
	}

	private static function compatible_copy( int $attachment_id, int $width, int $height ): string {
		$uploads = \wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) || $width < 1 || $height < 1 ) {
			return '';
		}
		$base = 'ffl-core-compat/' . $attachment_id . '-' . $width . 'x' . $height;
		// Cached copy first: the digest asks once per recipient per tile.
		foreach ( array( '.jpg', '.png' ) as $ext ) {
			if ( file_exists( $uploads['basedir'] . '/' . $base . $ext ) ) {
				return $uploads['baseurl'] . '/' . $base . $ext;
			}
		}
		$original = \wp_get_original_image_path( $attachment_id );
		if ( ! $original || ! file_exists( $original ) ) {
			return '';
		}
		$png  = 'image/png' === \wp_get_image_mime( $original );
		$rel  = $base . ( $png ? '.png' : '.jpg' );
		$path = $uploads['basedir'] . '/' . $rel;
		$tmp  = $uploads['basedir'] . '/' . $base . '-' . \wp_generate_password( 8, false ) . ( $png ? '.png' : '.jpg' );
		if ( ! \wp_mkdir_p( dirname( $path ) ) ) {
			return '';
		}
		// The save names its type explicitly; no output mapping may turn it back into WebP.
		$no_mapping = static fn() => array();
		\add_filter( 'image_editor_output_format', $no_mapping, PHP_INT_MAX );
		$editor = \wp_get_image_editor( $original );
		$saved  = false;
		// Crop: a square shop thumbnail stays square; same-ratio sizes are unaffected.
		// A failed resize must not save the full-resolution original as the copy.
		if ( ! \is_wp_error( $editor ) && ! \is_wp_error( $editor->resize( $width, $height, true ) ) ) {
			$saved = $editor->save( $tmp, $png ? 'image/png' : 'image/jpeg' );
		}
		\remove_filter( 'image_editor_output_format', $no_mapping, PHP_INT_MAX );
		// Written under a temporary name, then moved: a concurrent reader never sees half a file.
		if ( ! is_array( $saved ) || ( $saved['path'] ?? '' ) !== $tmp || ! rename( $tmp, $path ) ) {
			if ( file_exists( $tmp ) ) {
				\wp_delete_file( $tmp );
			}
			return '';
		}
		return $uploads['baseurl'] . '/' . $rel;
	}
}
