<?php
declare( strict_types=1 );

namespace FflCore\SEO;

/**
 * Redirect engine: normalize_path (PURE) + WP-coupled I/O (find/add/delete/all/log_404/recent_404).
 */
final class Redirects {

	// ─── Pure helper ────────────────────────────────────────────────────────────

	/**
	 * Normalize any URL or path to its path component only.
	 *
	 * Rules:
	 *  - Strip scheme + host + query + fragment (parse_url PATH only).
	 *  - Ensure exactly one leading '/'.
	 *  - Strip a single trailing '/' EXCEPT when the result is just '/'.
	 *  - Empty / blank input → '/'.
	 *
	 * This method is PURE: no wp_* calls, no globals.
	 */
	public static function normalize_path( string $url ): string {
		if ( $url === '' ) {
			return '/';
		}

		// parse_url returns false on seriously malformed input; fall back to raw value.
		$path = parse_url( $url, PHP_URL_PATH );

		if ( $path === false || $path === null || $path === '' ) {
			$path = '/';
		}

		// Ensure exactly one leading slash.
		$path = '/' . ltrim( $path, '/' );

		// Strip trailing slash unless it is the root.
		if ( $path !== '/' ) {
			$path = rtrim( $path, '/' );
		}

		return $path;
	}

	/**
	 * Decide what an AUTOMATIC writer may do to the row currently occupying a
	 * source path. PURE.
	 *
	 * The rule is "a human outranks the machine". add() upserts on source, so
	 * without this an auto-write would silently overwrite a hand-made redirect,
	 * and the matching auto-revoke would later DELETE that human's row outright.
	 *
	 * @param int|null $existing_id      Row id occupying this source, or null/0 if free.
	 * @param bool     $existing_is_auto Whether that row was machine-written.
	 * @return string 'insert' | 'update' | 'skip'
	 */
	public static function auto_write_decision( ?int $existing_id, bool $existing_is_auto ): string {
		if ( null === $existing_id || $existing_id <= 0 ) {
			return 'insert';
		}
		return $existing_is_auto ? 'update' : 'skip';
	}

	// ─── WP-coupled I/O ─────────────────────────────────────────────────────────

	private static function redirects_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ffl_seo_redirects';
	}

	private static function log_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ffl_seo_404_log';
	}

	/**
	 * Return the full redirect map, keyed by normalized source.
	 * Uses a per-request object cache group to avoid repeated DB queries.
	 *
	 * `id` rides along so a resolved hit can be counted — see record_hit().
	 * Callers must tolerate its absence: a persistent object cache may still be
	 * holding a map written before that column was carried.
	 *
	 * @return array<string,array{id:int,target:string,type:int}>
	 */
	private static function get_map(): array {
		$map = wp_cache_get( 'map', 'ffl_seo_redirects' );
		if ( false !== $map ) {
			return (array) $map;
		}

		global $wpdb;
		$table = self::redirects_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT id, source, target, type FROM {$table}", ARRAY_A ) ?? [];

		$map = [];
		foreach ( $rows as $row ) {
			$key       = self::normalize_path( $row['source'] );
			$map[$key] = [
				'id'     => (int) $row['id'],
				'target' => $row['target'],
				'type'   => (int) $row['type'],
			];
		}

		wp_cache_set( 'map', $map, 'ffl_seo_redirects' );
		return $map;
	}

	/**
	 * Find a redirect for the given path/URL.
	 *
	 * @return array{id?:int,target:string,type:int}|null
	 */
	public static function find( string $path ): ?array {
		$norm = self::normalize_path( $path );
		// A persistent object cache holds the whole map across requests. Without
		// one the map would be read from the table on every front-end request,
		// so the one row is asked for instead.
		if ( wp_using_ext_object_cache() ) {
			$map = self::get_map();
			return $map[$norm] ?? null;
		}

		global $wpdb;
		$table = self::redirects_table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT id, source, target, type FROM {$table} WHERE source IN (%s, %s)", $norm, $norm . '/' ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		) ?? [];
		// Oldest first, as the map is built: of two rows for one path the newer
		// wins. Sorted here because ORDER BY id can talk MySQL into walking the
		// primary key instead of using the source index.
		usort( $rows, static fn( array $a, array $b ): int => (int) $a['id'] <=> (int) $b['id'] );
		$hit = null;
		foreach ( $rows as $row ) {
			// The column compares without regard to case; the map never did.
			if ( self::normalize_path( $row['source'] ) === $norm ) {
				$hit = [
					'id'     => (int) $row['id'],
					'target' => $row['target'],
					'type'   => (int) $row['type'],
				];
			}
		}
		return $hit;
	}

	/**
	 * Count one served redirect.
	 *
	 * The `hits` column shipped with the table but nothing ever incremented it
	 * — the only `hits = hits + 1` in this module targets the 404 LOG table, a
	 * different table entirely. So every rule read "Hits 0" in wp-admin forever,
	 * and an inert rule was indistinguishable from a working one. That is why
	 * the 2026-08-06 shadowing outage went unnoticed for seven weeks, and why
	 * "all five rows had hits=0" was worthless as triage evidence.
	 *
	 * Called only after a redirect is actually about to be served, so the count
	 * means "served", not "matched then suppressed by the live-page guard" —
	 * a suppressed row must keep reading 0, otherwise the number would again
	 * fail to distinguish a working rule from a broken one.
	 */
	public static function record_hit( int $id ): void {
		if ( $id <= 0 ) {
			return;
		}

		global $wpdb;
		$table = self::redirects_table();
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "UPDATE {$table} SET hits = hits + 1 WHERE id = %d", $id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/** Transient holding the shadowed-product audit; see Frontend\Redirects. */
	public const AUDIT_CACHE_KEY = 'ffl_seo_shadow_audit';

	/**
	 * Drop every cached view of this table.
	 *
	 * Was five copies of the same `wp_cache_delete()` line, one per write path.
	 * Centralised when the shadow audit gained a cache of its own: a sixth thing
	 * to invalidate is exactly how one write path ends up forgetting one of them
	 * and serving a stale answer that nobody can explain later.
	 */
	private static function flush_cache(): void {
		wp_cache_delete( 'map', 'ffl_seo_redirects' );
		delete_transient( self::AUDIT_CACHE_KEY );
	}

	/**
	 * Every redirect row, oldest first. Diagnostics only — `all()` is the
	 * display query and is windowed; this one deliberately is not.
	 *
	 * Returns null on a DB error so a caller can tell "the check could not run"
	 * from "nothing to report" — for a diagnostic those must never look alike.
	 *
	 * @return array<int,array<string,mixed>>|null
	 */
	public static function all_for_audit(): ?array {
		global $wpdb;
		$table = self::redirects_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT id, source, target, type, hits, auto FROM {$table} ORDER BY id", ARRAY_A );

		if ( null === $rows || '' !== (string) $wpdb->last_error ) {
			return null;
		}

		return $rows;
	}

	/**
	 * Add or update a redirect. Returns the row ID.
	 */
	public static function add( string $source, string $target, int $type = 301 ): int {
		global $wpdb;
		$table = self::redirects_table();
		$norm  = self::normalize_path( $source );

		// Refuse a homepage-source redirect ('/'): it 301s the entire front page
		// and is almost always an accident — e.g. a bare domain pasted into Source,
		// which normalize_path() collapses to '/'. Return 0 so callers can surface
		// it as invalid. (The slug-change path always passes a real path.)
		if ( '/' === $norm ) {
			return 0;
		}

		// Check for existing row.
		$existing_id = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$table} WHERE source = %s LIMIT 1", $norm ) // phpcs:ignore
		);

		// auto = 0 on both paths: add() is the EXPLICIT writer (admin form,
		// slug-change). Writing through it claims the row for humans, so a later
		// lifecycle revoke — which only ever deletes auto rows — cannot take it.
		if ( $existing_id > 0 ) {
			$wpdb->update(
				$table,
				[ 'target' => $target, 'type' => $type, 'auto' => 0 ],
				[ 'id' => $existing_id ],
				[ '%s', '%d', '%d' ],
				[ '%d' ]
			);
			$id = $existing_id;
		} else {
			$wpdb->insert(
				$table,
				[ 'source' => $norm, 'target' => $target, 'type' => $type, 'auto' => 0 ],
				[ '%s', '%s', '%d', '%d' ]
			);
			$id = (int) $wpdb->insert_id;
		}

		self::flush_cache();
		return $id;
	}

	/**
	 * Add or refresh a MACHINE-written 301 (product lifecycle, spec §4.2).
	 *
	 * Unlike add(), this never overwrites a human's redirect for the same
	 * source — see auto_write_decision(). Returns the row id, or 0 when the
	 * write was skipped.
	 */
	public static function add_auto( string $source, string $target ): int {
		global $wpdb;
		$table = self::redirects_table();
		$norm  = self::normalize_path( $source );

		// Same guard as add(): a '/' source 301s the entire front page.
		if ( '/' === $norm ) {
			return 0;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, auto FROM {$table} WHERE source = %s LIMIT 1", $norm ), // phpcs:ignore
			ARRAY_A
		);

		$existing_id = $row ? (int) $row['id'] : null;
		$is_auto     = $row ? ( 1 === (int) ( $row['auto'] ?? 0 ) ) : false;

		switch ( self::auto_write_decision( $existing_id, $is_auto ) ) {
			case 'skip':
				return 0;

			case 'update':
				$wpdb->update(
					$table,
					[ 'target' => $target, 'type' => 301 ],
					[ 'id' => $existing_id ],
					[ '%s', '%d' ],
					[ '%d' ]
				);
				$id = (int) $existing_id;
				break;

			default:
				$wpdb->insert(
					$table,
					[ 'source' => $norm, 'target' => $target, 'type' => 301, 'auto' => 1 ],
					[ '%s', '%s', '%d', '%d' ]
				);
				$id = (int) $wpdb->insert_id;
		}

		self::flush_cache();
		return $id;
	}

	/**
	 * Delete MACHINE-written redirects pointing away from $source, leaving any
	 * human-entered row for the same path untouched.
	 *
	 * This is the load-bearing half of the lifecycle pair: find() is an exact
	 * path lookup resolved at template_redirect priority 1, so an auto row that
	 * outlives its product would shadow that product's page once republished.
	 *
	 * @return int Rows removed.
	 */
	public static function delete_auto_by_source( string $source ): int {
		global $wpdb;
		$norm    = self::normalize_path( $source );
		$deleted = $wpdb->delete( self::redirects_table(), [ 'source' => $norm, 'auto' => 1 ], [ '%s', '%d' ] );
		self::flush_cache();
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Delete a redirect by ID.
	 */
	public static function delete( int $id ): bool {
		global $wpdb;
		$table  = self::redirects_table();
		$result = $wpdb->delete( $table, [ 'id' => $id ], [ '%d' ] );
		self::flush_cache();
		return $result !== false && $result > 0;
	}

	/**
	 * Return all redirect rows, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function all( int $limit = 200 ): array {
		global $wpdb;
		$table = self::redirects_table();
		return $wpdb->get_results( // phpcs:ignore
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ), // phpcs:ignore
			ARRAY_A
		) ?? [];
	}

	// ─── 404 logging ────────────────────────────────────────────────────────────

	/**
	 * Log a 404 hit (upsert: increment hits + update last_seen if the URL exists).
	 */
	public static function log_404( string $url, string $referrer = '' ): void {
		global $wpdb;
		$table = self::log_table();
		$norm  = self::normalize_path( $url );

		$existing_id = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$table} WHERE url = %s LIMIT 1", $norm ) // phpcs:ignore
		);

		if ( $existing_id > 0 ) {
			$wpdb->query( // phpcs:ignore
				$wpdb->prepare(
					"UPDATE {$table} SET hits = hits + 1, last_seen = NOW(), referrer = %s WHERE id = %d", // phpcs:ignore
					$referrer,
					$existing_id
				)
			);
		} else {
			$wpdb->insert(
				$table,
				[
					'url'       => $norm,
					'hits'      => 1,
					'last_seen' => current_time( 'mysql' ),
					'referrer'  => $referrer,
				],
				[ '%s', '%d', '%s', '%s' ]
			);
		}
	}

	/** Forget the 404s not seen for $days days: the log is for fixing links, and it only ever grew. */
	public static function purge_404( int $days = 90 ): void {
		global $wpdb;
		$table = self::log_table();
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "DELETE FROM {$table} WHERE last_seen < %s", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Return recent 404 rows, most recently seen first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function recent_404( int $limit = 100 ): array {
		global $wpdb;
		$table = self::log_table();
		return $wpdb->get_results( // phpcs:ignore
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY last_seen DESC LIMIT %d", $limit ), // phpcs:ignore
			ARRAY_A
		) ?? [];
	}

	/**
	 * Delete any redirect whose source matches $source (normalized).
	 * Used to clear stale redirects pointing FROM a now-live URL (loop prevention).
	 */
	public static function delete_by_source( string $source ): void {
		global $wpdb;
		$normalized = self::normalize_path( $source );
		$wpdb->delete( self::redirects_table(), [ 'source' => $normalized ], [ '%s' ] );
		self::flush_cache();
	}
}
