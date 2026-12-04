<?php
declare( strict_types=1 );
namespace FflCore\SEO\Frontend;

defined( 'ABSPATH' ) || exit;

final class Robots {
	public static function register(): void {
		add_filter( 'robots_txt', array( self::class, 'append' ), 10, 2 );
	}

	/**
	 * Append extra robots.txt rules from settings when the site is public.
	 *
	 * @param string $output  Existing robots.txt content.
	 * @param mixed  $public  Whether the site discourages search engines (0 = discouraged).
	 * @return string
	 */
	public static function append( string $output, $public ): string {
		if ( ! $public ) {
			return $output;
		}

		$extra = (string) ( \FflCore\SEO\Store::settings()['advanced']['robots_txt'] ?? '' );

		if ( trim( $extra ) !== '' ) {
			return $output . "\n" . $extra . "\n";
		}

		return $output;
	}
}
