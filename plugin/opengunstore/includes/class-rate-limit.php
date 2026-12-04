<?php
/**
 * One counter for every public endpoint's rate limit.
 *
 * The count is incremented in one SQL statement, so requests arriving at the
 * same moment each see their own number: a read-then-write on a transient let
 * a burst through on a single stale read.
 *
 * Rows are stored in the transient layout (value + timeout) so WordPress's own
 * daily cleanup removes them; purge() covers sites where a persistent object
 * cache makes that cleanup skip the database.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class RateLimit {

	private const PREFIX = 'ffl_core_rl_';

	public static function register(): void {
		add_action( 'delete_expired_transients', array( self::class, 'purge' ) );
	}

	/**
	 * Count this request and return how many the subject has made in the
	 * current window, this one included. Over the limit = the return value is
	 * greater than the limit.
	 *
	 * @param string $bucket  Which limit, e.g. 'ask'.
	 * @param string $subject Who is limited: an IP address, an email address.
	 * @param int    $window  Seconds; windows are fixed, not sliding.
	 */
	public static function hit( string $bucket, string $subject, int $window ): int {
		global $wpdb;
		$key = self::key( $bucket, $subject, $window );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the increment must be one statement; update_option() is a read then a write.
		// LAST_INSERT_ID( expr ) hands this connection the value it just wrote: a
		// separate SELECT would also see what other requests added in between.
		$affected = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = LAST_INSERT_ID(option_value + 1)",
				'_transient_' . $key
			)
		);
		// 1 row = inserted (the first hit), 2 = an existing row updated.
		$count = 1 === $affected ? 1 : ( 2 === $affected ? (int) $wpdb->insert_id : 0 );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'no')",
				'_transient_timeout_' . $key,
				time() + $window
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		return $count > 0 ? $count : self::count( $bucket, $subject, $window );
	}

	/** Give back one hit(): the request was refused for a reason that is not the visitor's doing. */
	public static function undo( string $bucket, string $subject, int $window ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one statement, as in hit().
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value - 1 WHERE option_name = %s AND option_value > 0", '_transient_' . self::key( $bucket, $subject, $window ) ) );
	}

	/** How many requests the subject has made in the current window, without counting one. */
	public static function count( string $bucket, string $subject, int $window ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read back what hit() wrote; get_transient() would go to the object cache, which never saw it.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_' . self::key( $bucket, $subject, $window ) ) );
	}

	/**
	 * The address the request came from. Proxy headers are the client's to set,
	 * so they are not read: behind a reverse proxy the web server has to restore
	 * the address itself (mod_remoteip, real_ip), or every visitor shares one count.
	 */
	public static function ip(): string {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
	}

	/** With a persistent object cache WordPress leaves expired transient rows in the database. */
	public static function purge(): void {
		if ( wp_using_ext_object_cache() ) {
			delete_expired_transients( true );
		}
	}

	private static function key( string $bucket, string $subject, int $window ): string {
		return self::PREFIX . md5( $bucket . '|' . $subject . '|' . intdiv( time(), max( 1, $window ) ) );
	}
}
