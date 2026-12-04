<?php
/**
 * Registers per-post SEO meta so it is REST-exposed and capability-guarded.
 * Term meta resolution reads directly via Store (no registration needed in P1).
 *
 * @package FflCore\SEO
 */

declare( strict_types=1 );

namespace FflCore\SEO;

defined( 'ABSPATH' ) || exit;

final class Meta {

	public static function register(): void {
		$auth = static fn(): bool => current_user_can( 'edit_posts' );

		foreach ( self::post_types() as $pt ) {
			foreach ( Store::META as $logical => $key ) {
				register_post_meta( $pt, $key, array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'auth_callback'     => $auth,
					'sanitize_callback' => 'sanitize_text_field',
				) );
			}
		}
	}

	/** @return string[] */
	private static function post_types(): array {
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );
		return array_values( $types );
	}
}
