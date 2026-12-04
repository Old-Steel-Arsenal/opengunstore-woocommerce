<?php
/**
 * The FFL list that ships with the plugin: ATF's public monthly listing of
 * licensees, imported into a local table, so checkout can search and verify a
 * dealer without the data service.
 *
 * The bundled copy is the October 2026 listing. Keeping it current is the
 * store's job: an admin uploads a newer ATF listing CSV on the settings page.
 * Search by ZIP measures from ZIP centroids (US Census ZCTA gazetteer, also
 * bundled), so a distance is ZIP to ZIP, not to the dealer's door.
 *
 * Records come back in the data service's shape (FflResult), so the checkout
 * widget and OrderMeta cannot tell which source answered.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class FflDirectory {

	public const TABLE         = 'ffl_core_ffl_directory';
	public const OPTION        = 'ffl_core_ffl_directory';
	public const IMPORT_HOOK   = 'ffl_core_ffl_directory_import';
	public const UPLOAD_ACTION = 'ffl_core_ffl_list_upload';

	/** One import at a time: they share the side table. Value is the start time. */
	public const LOCK_OPTION = 'ffl_core_ffl_directory_lock';

	/** The last failed bundled import, {at, error}; holds off the next try for a day. */
	public const FAILED_OPTION = 'ffl_core_ffl_directory_failed';

	/** A lock older than this belongs to a run that died; it may be taken over. */
	private const LOCK_TTL = 15 * MINUTE_IN_SECONDS;

	public const BUNDLED_FILE  = 'data/ffl-list-2026-10.csv.gz';
	public const BUNDLED_MONTH = '2026-10';
	public const ZIP_FILE      = 'data/zip-centroids.csv.gz';

	/** The data service's default type filter for searches: dealers, not collectors. */
	public const DEALER_TYPES = array( '01', '02', '07', '08', '09', '10', '11' );

	/** ATF listing columns the import reads. */
	public const COLUMNS = array( 'LIC_REGN', 'LIC_DIST', 'LIC_CNTY', 'LIC_TYPE', 'LIC_XPRDTE', 'LIC_SEQN', 'LICENSE_NAME', 'BUSINESS_NAME', 'PREMISE_STREET', 'PREMISE_CITY', 'PREMISE_STATE', 'PREMISE_ZIP_CODE', 'VOICE_PHONE' );

	/** A listing smaller than this is a truncated download, not a month of licensees. */
	public const MIN_ROWS = 50000;

	/** More rows than this share without a well-formed license number: the layout changed. */
	public const MAX_BAD_RATIO = 0.01;

	private const LICENSE_RE = '/^(\d-\d{2}-\d{3}-\d{2})-[0-9A-Z]{2}-(\d{5})$/';
	private const BATCH      = 500;

	public function register(): void {
		add_action( self::IMPORT_HOOK, array( self::class, 'import_bundled' ) );
		add_action( 'admin_post_' . self::UPLOAD_ACTION, array( $this, 'handle_upload' ) );
		// A file deploy never runs activate(): queue the first import from wp-admin.
		add_action( 'admin_init', array( self::class, 'schedule_first_import' ) );
	}

	/**
	 * Queue the bundled import when nothing has been imported yet, at most once
	 * a day after a failure (a host that cannot run it should not re-run 77k
	 * rows on every admin page).
	 */
	public static function schedule_first_import(): void {
		if ( false !== get_option( self::OPTION ) || wp_next_scheduled( self::IMPORT_HOOK ) ) {
			return;
		}
		$failed = get_option( self::FAILED_OPTION );
		if ( is_array( $failed ) && time() - (int) ( $failed['at'] ?? 0 ) < DAY_IN_SECONDS ) {
			return;
		}
		wp_schedule_single_event( time(), self::IMPORT_HOOK );
	}

	/** Import the bundled listing unless one is already in place. */
	public static function import_bundled(): void {
		if ( false !== get_option( self::OPTION ) ) {
			return;
		}
		$result = self::import( FFL_CORE_DIR . self::BUNDLED_FILE, self::BUNDLED_MONTH );
		if ( is_wp_error( $result ) && 'ffl_list_busy' !== $result->get_error_code() ) {
			update_option( self::FAILED_OPTION, array( 'at' => time(), 'error' => $result->get_error_message() ), false );
			error_log( 'ffl-core: bundled FFL list import failed: ' . $result->get_error_message() );
		}
	}

	/** @return array{month:string,rows:int,imported_at:int}|null */
	public static function status(): ?array {
		$s = get_option( self::OPTION );
		return is_array( $s ) && ! empty( $s['rows'] ) ? $s : null;
	}

	// ── Pure helpers ────────────────────────────────────────────────────────

	/**
	 * The canonical license number for one listing row, or '' when a segment is
	 * not the shape ATF publishes.
	 *
	 * @param array<string,string> $row Listing row keyed by column name.
	 */
	public static function license_number( array $row ): string {
		$segments = array();
		foreach ( array( 'LIC_REGN' => 1, 'LIC_DIST' => 2, 'LIC_CNTY' => 3, 'LIC_TYPE' => 2, 'LIC_SEQN' => 5 ) as $col => $width ) {
			$value = trim( (string) ( $row[ $col ] ?? '' ) );
			// Padding is for ATF dropping leading zeros, not for a missing segment.
			if ( ! preg_match( '/^\d{1,' . $width . '}$/', $value ) ) {
				return '';
			}
			$segments[ $col ] = str_pad( $value, $width, '0', STR_PAD_LEFT );
		}
		$number = sprintf(
			'%s-%s-%s-%s-%s-%s',
			$segments['LIC_REGN'],
			$segments['LIC_DIST'],
			$segments['LIC_CNTY'],
			$segments['LIC_TYPE'],
			strtoupper( trim( (string) ( $row['LIC_XPRDTE'] ?? '' ) ) ),
			$segments['LIC_SEQN']
		);
		return preg_match( self::LICENSE_RE, $number ) ? $number : '';
	}

	/**
	 * A license's identity: every segment but the expiration code, which
	 * changes on renewal. '' for a malformed number.
	 */
	public static function identity( string $license_number ): string {
		return preg_match( self::LICENSE_RE, strtoupper( trim( $license_number ) ), $m ) ? $m[1] . '-' . $m[2] : '';
	}

	/**
	 * Great-circle distance in miles.
	 *
	 * lazy: ZIP search measures ZIP centroid to ZIP centroid, not to the
	 * dealer's door; geocode premises (as the data service does) if shoppers
	 * need closer ordering.
	 */
	public static function miles( float $lat1, float $lng1, float $lat2, float $lng2 ): float {
		$r  = 3958.7613;
		$dl = deg2rad( $lat2 - $lat1 );
		$dg = deg2rad( $lng2 - $lng1 );
		$a  = sin( $dl / 2 ) ** 2 + cos( deg2rad( $lat1 ) ) * cos( deg2rad( $lat2 ) ) * sin( $dg / 2 ) ** 2;
		return 2 * $r * asin( min( 1.0, sqrt( $a ) ) );
	}

	/**
	 * The lat/lng box that holds every point within $miles of a centre.
	 *
	 * @return array{0:float,1:float,2:float,3:float} min lat, max lat, min lng, max lng
	 */
	public static function box( float $lat, float $lng, float $miles ): array {
		$dlat = $miles / 69.0;
		$dlng = $miles / max( 1.0, 69.17 * cos( deg2rad( $lat ) ) );
		return array( $lat - $dlat, $lat + $dlat, $lng - $dlng, $lng + $dlng );
	}

	/**
	 * A listing cell as UTF-8. ATF's files are Latin-1 in places; without
	 * mbstring (WordPress does not require it), each high byte is its own code
	 * point in Latin-1, so it maps straight across.
	 */
	public static function utf8( string $value ): string {
		if ( 1 === preg_match( '//u', $value ) ) {
			return $value;
		}
		return (string) preg_replace_callback( '/[\x80-\xFF]/', static fn( $m ) => chr( 0xC0 | ( ord( $m[0] ) >> 6 ) ) . chr( 0x80 | ( ord( $m[0] ) & 0x3F ) ), $value );
	}

	/**
	 * The month a listing covers, from ATF's file name (`1026-ffl-list.csv` is
	 * October 2026), or '' when the name does not say.
	 */
	public static function month_from_filename( string $name ): string {
		return preg_match( '/(?:^|[^0-9])(0[1-9]|1[0-2])(\d{2})-ffl-list/i', basename( $name ), $m ) ? '20' . $m[2] . '-' . $m[1] : '';
	}

	/**
	 * Read an ATF listing CSV and hand each well-formed record to $sink.
	 *
	 * Streams: a month of licensees does not fit in a cron request's memory as
	 * arrays. The verdict is decided after the last row, so $sink must be
	 * something the caller can throw away (the import writes to a new table).
	 *
	 * @param resource                            $handle Open CSV stream.
	 * @param callable(array<string,string>):void $sink   Receives one record.
	 * @return array{rows:int,bad:int}|\WP_Error
	 */
	public static function read_listing( $handle, callable $sink ) {
		$header = fgetcsv( $handle, 0, ',', '"', '' );
		if ( ! is_array( $header ) ) {
			return new \WP_Error( 'ffl_list_empty', __( 'The file is empty.', 'opengunstore' ) );
		}
		$header  = array_map( static fn( $h ) => strtoupper( trim( (string) $h, " \t\n\r\0\x0B\xEF\xBB\xBF" ) ), $header );
		$missing = array_diff( self::COLUMNS, $header );
		if ( array() !== $missing ) {
			/* translators: %s: comma-separated column names */
			return new \WP_Error( 'ffl_list_columns', sprintf( __( 'This is not an ATF FFL listing. Missing columns: %s', 'opengunstore' ), implode( ', ', $missing ) ) );
		}
		$index = array_flip( $header );
		$rows  = 0;
		$bad   = 0;
		while ( false !== ( $cells = fgetcsv( $handle, 0, ',', '"', '' ) ) ) {
			if ( array( null ) === $cells ) {
				continue; // blank line
			}
			++$rows;
			$row = array();
			foreach ( self::COLUMNS as $col ) {
				$value       = (string) ( $cells[ $index[ $col ] ] ?? '' );
				$row[ $col ] = trim( self::utf8( $value ) );
			}
			$number = self::license_number( $row );
			if ( '' === $number || '' === $row['LICENSE_NAME'] ) {
				++$bad;
				continue;
			}
			$sink(
				array(
					'license_number'  => $number,
					'identity'        => self::identity( $number ),
					'type_code'       => substr( $number, 9, 2 ),
					'expiration_date' => strtoupper( $row['LIC_XPRDTE'] ),
					'license_name'    => $row['LICENSE_NAME'],
					'trade_name'      => $row['BUSINESS_NAME'],
					'premise_street'  => $row['PREMISE_STREET'],
					'premise_city'    => $row['PREMISE_CITY'],
					'premise_state'   => strtoupper( $row['PREMISE_STATE'] ),
					'premise_zip'     => substr( preg_replace( '/\D/', '', $row['PREMISE_ZIP_CODE'] ), 0, 5 ),
					'voice_phone'     => $row['VOICE_PHONE'],
				)
			);
		}
		if ( $rows < self::MIN_ROWS ) {
			/* translators: 1: rows found, 2: minimum */
			return new \WP_Error( 'ffl_list_short', sprintf( __( 'The file has %1$s licenses; a full ATF listing has more than %2$s. It may be cut off.', 'opengunstore' ), number_format_i18n( $rows ), number_format_i18n( self::MIN_ROWS ) ) );
		}
		if ( $bad > $rows * self::MAX_BAD_RATIO ) {
			/* translators: %s: number of rows */
			return new \WP_Error( 'ffl_list_layout', sprintf( __( '%s rows have no valid license number. The file layout may have changed.', 'opengunstore' ), number_format_i18n( $bad ) ) );
		}
		return array(
			'rows' => $rows - $bad,
			'bad'  => $bad,
		);
	}

	// ── Import ──────────────────────────────────────────────────────────────

	/**
	 * Replace the listing with the one in $path (plain or gzipped CSV). The new
	 * rows go into a side table that is swapped in only once the whole file
	 * has passed; a failed import leaves the current listing in place.
	 *
	 * @return array{rows:int,bad:int}|\WP_Error
	 */
	public static function import( string $path, string $month ) {
		if ( ! self::lock() ) {
			return new \WP_Error( 'ffl_list_busy', __( 'Another FFL list import is running. Try again in a few minutes.', 'opengunstore' ) );
		}
		try {
			$result = self::import_locked( $path, $month );
		} finally {
			delete_option( self::LOCK_OPTION );
		}
		if ( ! is_wp_error( $result ) ) {
			delete_option( self::FAILED_OPTION );
		}
		return $result;
	}

	/** Take the import lock; a lock left by a run that died is taken over. */
	private static function lock(): bool {
		if ( add_option( self::LOCK_OPTION, time(), '', false ) ) {
			return true;
		}
		$held = (int) get_option( self::LOCK_OPTION );
		if ( time() - $held < self::LOCK_TTL ) {
			return false;
		}
		update_option( self::LOCK_OPTION, time(), false );
		return true;
	}

	/** @return array{rows:int,bad:int}|\WP_Error */
	private static function import_locked( string $path, string $month ) {
		global $wpdb;
		$handle = ! is_readable( $path ) ? false : ( str_ends_with( $path, '.gz' ) ? gzopen( $path, 'rb' ) : fopen( $path, 'rb' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streamed, not loaded whole.
		if ( false === $handle ) {
			return new \WP_Error( 'ffl_list_unreadable', __( 'The file could not be read.', 'opengunstore' ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a month of licensees takes a while to write.
		}

		$zips = self::ensure_zip_table();
		if ( is_wp_error( $zips ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return $zips;
		}

		$live = $wpdb->prefix . 'ffl_core_ffl_directory';
		$next = $live . '_next';
		$old  = $live . '_old';
		$wpdb->query( "DROP TABLE IF EXISTS {$next}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are ours.
		if ( false === $wpdb->query( self::create_sql( $next ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- schema, no input.
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return new \WP_Error( 'ffl_list_db', __( 'The database refused the import.', 'opengunstore' ) . ' ' . $wpdb->last_error );
		}

		$batch  = array();
		$failed = false;
		$flush  = static function () use ( &$batch, &$failed, $next, $wpdb ): void {
			if ( array() === $batch || $failed ) {
				$batch = array();
				return;
			}
			$place  = implode( ',', array_fill( 0, count( $batch ), '(%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)' ) );
			$values = array_merge( ...array_map( 'array_values', $batch ) );
			// INSERT IGNORE: ATF lists a few licenses twice; the first row wins.
			$ok     = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$next} (license_number, identity, type_code, expiration_date, license_name, trade_name, premise_street, premise_city, premise_state, premise_zip, voice_phone) VALUES {$place}", $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is ours, placeholders built above.
			$failed = false === $ok;
			$batch  = array();
		};
		$result = self::read_listing(
			$handle,
			static function ( array $record ) use ( &$batch, $flush ): void {
				$batch[] = $record;
				if ( count( $batch ) >= self::BATCH ) {
					$flush();
				}
			}
		);
		$flush();
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( ! is_wp_error( $result ) && $failed ) {
			$result = new \WP_Error( 'ffl_list_db', __( 'The database refused the import.', 'opengunstore' ) . ' ' . $wpdb->last_error );
		}
		if ( is_wp_error( $result ) ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$next}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return $result;
		}

		$wpdb->query( "DROP TABLE IF EXISTS {$old}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$exists = $live === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $live ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// One RENAME swaps both names at once: no request sees a missing table.
		$swapped = $wpdb->query( $exists ? "RENAME TABLE {$live} TO {$old}, {$next} TO {$live}" : "RENAME TABLE {$next} TO {$live}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
		if ( false === $swapped ) {
			$error = $wpdb->last_error;
			$wpdb->query( "DROP TABLE IF EXISTS {$next}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return new \WP_Error( 'ffl_list_db', __( 'The database refused the import.', 'opengunstore' ) . ' ' . $error );
		}
		$wpdb->query( "DROP TABLE IF EXISTS {$old}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		update_option(
			self::OPTION,
			array(
				'month'       => $month,
				'rows'        => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$live}" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'imported_at' => time(),
			),
			false
		);
		return $result;
	}

	private static function create_sql( string $table ): string {
		global $wpdb;
		return "CREATE TABLE {$table} (
			license_number varchar(20) NOT NULL,
			identity varchar(20) NOT NULL,
			type_code char(2) NOT NULL,
			expiration_date char(2) NOT NULL,
			license_name varchar(255) NOT NULL,
			trade_name varchar(255) NOT NULL DEFAULT '',
			premise_street varchar(255) NOT NULL DEFAULT '',
			premise_city varchar(100) NOT NULL DEFAULT '',
			premise_state char(2) NOT NULL DEFAULT '',
			premise_zip char(5) NOT NULL DEFAULT '',
			voice_phone varchar(20) NOT NULL DEFAULT '',
			PRIMARY KEY  (license_number),
			KEY identity (identity),
			KEY premise_zip (premise_zip)
		) " . $wpdb->get_charset_collate();
	}

	/** Load the bundled ZIP centroids once. They do not change with the listing. */
	private static function ensure_zip_table() {
		global $wpdb;
		$table = $wpdb->prefix . 'ffl_core_zip_centroids';
		$have  = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $have && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) > 30000 ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return true;
		}
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "CREATE TABLE {$table} ( zip char(5) NOT NULL, lat decimal(8,5) NOT NULL, lng decimal(8,5) NOT NULL, PRIMARY KEY  (zip), KEY lat (lat) ) " . $wpdb->get_charset_collate() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$handle = gzopen( FFL_CORE_DIR . self::ZIP_FILE, 'rb' );
		if ( false === $handle ) {
			return new \WP_Error( 'ffl_list_zips', __( 'The bundled ZIP code table is missing.', 'opengunstore' ) );
		}
		fgetcsv( $handle, 0, ',', '"', '' ); // header
		$batch = array();
		$write = static function () use ( &$batch, $table, $wpdb ): void {
			if ( array() !== $batch ) {
				$place = implode( ',', array_fill( 0, count( $batch ), '(%s,%f,%f)' ) );
				$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (zip, lat, lng) VALUES {$place}", array_merge( ...$batch ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
			}
			$batch = array();
		};
		while ( false !== ( $cells = fgetcsv( $handle, 0, ',', '"', '' ) ) ) {
			if ( 3 === count( $cells ) && preg_match( '/^\d{5}$/', (string) $cells[0] ) ) {
				$batch[] = array( (string) $cells[0], (float) $cells[1], (float) $cells[2] );
				if ( count( $batch ) >= 1000 ) {
					$write();
				}
			}
		}
		$write();
		gzclose( $handle );
		return true;
	}

	// ── Lookups (FflResult shape) ───────────────────────────────────────────

	/** Has a listing been imported? */
	public static function ready(): bool {
		return null !== self::status();
	}

	private const COLS = 'license_number, type_code, expiration_date, license_name, trade_name, premise_street, premise_city, premise_state, premise_zip, voice_phone';

	/**
	 * Dealers within $radius miles of a ZIP, nearest first; or by name alone.
	 *
	 * @return array{results:array<int,array<string,mixed>>}|\WP_Error
	 */
	public static function search( ?string $zip, float $radius, ?string $name = null, ?string $license = null, int $limit = 50 ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return new \WP_Error( 'ffl_core_directory_empty', 'No FFL list has been imported.' );
		}
		$table = $wpdb->prefix . self::TABLE;
		$types = "'" . implode( "','", self::DEALER_TYPES ) . "'"; // constants, not input
		$where = "f.type_code IN ({$types})";
		$args  = array();
		if ( null !== $name && '' !== $name ) {
			// lazy: plain substring match, none of the data service's fuzzy matching; add a FULLTEXT index if name search proves too strict.
			$where .= ' AND (f.license_name LIKE %s OR f.trade_name LIKE %s)';
			$like   = '%' . $wpdb->esc_like( $name ) . '%';
			array_push( $args, $like, $like );
		}
		if ( null !== $license && '' !== $license ) {
			$where .= ' AND f.identity = %s';
			$args[] = self::identity( $license );
		}

		if ( null === $zip || '' === $zip ) {
			$args[] = $limit;
			$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::COLS . " FROM {$table} f WHERE {$where} ORDER BY f.license_name LIMIT %d", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
			return array( 'results' => array_map( static fn( $r ) => $r + array( 'distance_miles' => 0.0 ), (array) $rows ) );
		}

		$zips   = $wpdb->prefix . 'ffl_core_zip_centroids';
		$centre = $wpdb->get_row( $wpdb->prepare( "SELECT lat, lng FROM {$zips} WHERE zip = %s", $zip ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_array( $centre ) ) {
			return array( 'results' => array() );
		}
		$lat                       = (float) $centre['lat'];
		$lng                       = (float) $centre['lng'];
		list( $la1, $la2, $lo1, $lo2 ) = self::box( $lat, $lng, $radius );
		$args                      = array_merge( array( $la1, $la2, $lo1, $lo2 ), $args );
		$rows                      = $wpdb->get_results( $wpdb->prepare( 'SELECT f.' . str_replace( ', ', ', f.', self::COLS ) . ", z.lat, z.lng FROM {$table} f JOIN {$zips} z ON z.zip = f.premise_zip WHERE z.lat BETWEEN %f AND %f AND z.lng BETWEEN %f AND %f AND {$where}", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the box and the filters, merged into one array above.

		$out = array();
		foreach ( (array) $rows as $r ) {
			$d = self::miles( $lat, $lng, (float) $r['lat'], (float) $r['lng'] );
			if ( $d <= $radius ) {
				unset( $r['lat'], $r['lng'] );
				$out[] = $r + array( 'distance_miles' => round( $d, 2 ) );
			}
		}
		usort( $out, static fn( $a, $b ) => $a['distance_miles'] <=> $b['distance_miles'] ?: strcmp( $a['license_name'], $b['license_name'] ) );
		return array( 'results' => array_slice( $out, 0, $limit ) );
	}

	/**
	 * One license by number, on its identity (a renewed license's new
	 * expiration code still finds the row); exact number first. Any type.
	 *
	 * @return array<string,mixed>|\WP_Error The record, array() when not listed.
	 */
	public static function get( string $license ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return new \WP_Error( 'ffl_core_directory_empty', 'No FFL list has been imported.' );
		}
		$identity = self::identity( $license );
		if ( '' === $identity ) {
			return array();
		}
		$table = $wpdb->prefix . self::TABLE;
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT ' . self::COLS . " FROM {$table} WHERE identity = %s ORDER BY (license_number = %s) DESC LIMIT 1", $identity, strtoupper( trim( $license ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
		return is_array( $row ) ? $row + array( 'distance_miles' => 0.0 ) : array();
	}

	// ── Upload (the FFL list card on Home) ─────────────────────────────────

	public function handle_upload(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'forbidden', 403 );
		}
		check_admin_referer( self::UPLOAD_ACTION );
		$back = admin_url( 'admin.php?page=' . SettingsPage::HOME_SLUG );
		$file = $_FILES['ffl_list'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- the upload array; only tmp_name and name are read, checked below.
		if ( ! is_array( $file ) || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
			$result = new \WP_Error( 'ffl_list_upload', __( 'The file did not upload.', 'opengunstore' ) );
		} else {
			$result = self::import( (string) $file['tmp_name'], self::month_from_filename( sanitize_file_name( (string) $file['name'] ) ) );
		}
		if ( is_wp_error( $result ) ) {
			set_transient( 'ffl_core_ffl_list_error', $result->get_error_message(), 5 * MINUTE_IN_SECONDS );
			wp_safe_redirect( add_query_arg( 'ffl_list', 'error', $back ) );
		} else {
			wp_safe_redirect( add_query_arg( 'ffl_list', 'ok', $back ) );
		}
		exit;
	}
}
