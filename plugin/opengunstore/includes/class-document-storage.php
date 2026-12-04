<?php
/**
 * Customer-uploaded state documents (FOID/FSC/FID/etc.).
 *
 * Stores files under wp-content/uploads/ffl-core-documents/ with .htaccess +
 * web.config + index.php silence to block direct web access. Admin downloads
 * via a capability-gated AJAX handler.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class DocumentStorage {

	public const SUBDIR        = 'ffl-core-documents';
	public const MAX_BYTES     = 10 * 1024 * 1024;
	public const ALLOWED_MIMES = array( 'application/pdf', 'image/jpeg', 'image/png' );

	// Backstop cap on the whole documents dir so the unauthenticated upload
	// endpoint can't be used to exhaust disk (belt-and-suspenders with the
	// per-IP upload rate limit). Filterable at the call site.
	public const DIR_MAX_BYTES = 4 * 1024 * 1024 * 1024;

	// A shopper's upload waits here until an order takes it (keep()). What no
	// order took is deleted, so the public upload endpoint cannot fill the disk
	// for good: after PENDING_DAYS by the daily cleanup, and after PENDING_HOURS
	// when the waiting files pass PENDING_MAX_BYTES.
	public const PENDING_SUBDIR    = 'pending';
	public const PENDING_DAYS      = 7;
	public const PENDING_HOURS     = 2;
	public const PENDING_MAX_BYTES = 1024 * 1024 * 1024;

	public const SELL_SUBDIR        = 'sell-submissions';
	public const SELL_MAX_BYTES     = 8 * 1024 * 1024;
	public const SELL_ALLOWED_MIMES = array( 'image/jpeg', 'image/png', 'image/webp' );

	// Global cap on the pending sell-photo dir so the public upload endpoint
	// can't be used to exhaust disk. Reject new submissions past this until the
	// retention cron frees space.
	public const SELL_DIR_MAX_BYTES = 4 * 1024 * 1024 * 1024;

	// Per-request memo: the guard/dir checks are stable within a request, so
	// running them once (not per stored file) avoids a stat storm on multi-photo
	// submits. Reset every request since these are process-lifetime statics.
	private static bool $dir_ensured      = false;
	private static bool $sell_dir_ensured = false;

	public function dir(): string {
		$up = wp_upload_dir( null, false );
		return trailingslashit( $up['basedir'] ) . self::SUBDIR;
	}

	public function sell_dir(): string {
		return trailingslashit( $this->dir() ) . self::SELL_SUBDIR;
	}

	public function pending_dir(): string {
		return trailingslashit( $this->dir() ) . self::PENDING_SUBDIR;
	}

	public static function register(): void {
		add_action( 'wp_scheduled_delete', array( self::class, 'purge_pending_daily' ) );
	}

	public static function purge_pending_daily(): void {
		( new self() )->purge_pending( self::PENDING_DAYS * DAY_IN_SECONDS );
	}

	/** Delete the uploads no order took in $age seconds. */
	public function purge_pending( int $age ): void {
		$cutoff = time() - $age;
		foreach ( (array) glob( trailingslashit( $this->pending_dir() ) . '*_*' ) as $path ) {
			if ( is_string( $path ) && is_file( $path ) && (int) filemtime( $path ) < $cutoff ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.unlink_unlink -- best effort; the next run retries.
			}
		}
	}

	/** Whether the waiting uploads fit, after dropping the old ones if they do not. */
	public function pending_has_room(): bool {
		if ( $this->bytes_in( $this->pending_dir() ) <= self::PENDING_MAX_BYTES ) {
			return true;
		}
		$this->purge_pending( self::PENDING_HOURS * HOUR_IN_SECONDS );
		return $this->bytes_in( $this->pending_dir() ) <= self::PENDING_MAX_BYTES;
	}

	/**
	 * An order took these uploads: move them out of the waiting dir. A record
	 * whose file is already kept (stored before the waiting dir existed) is
	 * left. A record whose file is in neither place (the waiting dir was over
	 * its cap and the file was dropped) is left out of what is returned, so
	 * the order does not list a document nobody can open.
	 *
	 * @param array<int,mixed> $docs store_upload() records.
	 * @return array<int,mixed> The records whose files exist.
	 */
	public function keep( array $docs ): array {
		$kept = array();
		foreach ( $docs as $doc ) {
			$name = is_array( $doc ) ? basename( (string) ( $doc['filename'] ?? '' ) ) : '';
			$from = trailingslashit( $this->pending_dir() ) . $name;
			if ( '' === $name ) {
				continue;
			}
			if ( ! is_file( $from ) ) {
				if ( is_file( trailingslashit( $this->dir() ) . $name ) ) {
					$kept[] = $doc;
				} else {
					error_log( 'ffl-core: the customer document ' . $name . ' was gone before its order was placed; left off the order' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				}
				continue;
			}
			$kept[] = $doc;
			if ( ! @rename( $from, trailingslashit( $this->dir() ) . $name ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.rename_rename -- logged below.
				error_log( 'ffl-core: could not move the customer document ' . $name . ' out of the pending dir; it will be deleted in ' . self::PENDING_DAYS . ' days' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
		}		return $kept;
	}

	public function ensure_dir(): void {
		if ( self::$dir_ensured ) {
			return;
		}
		$d = $this->dir();
		if ( ! file_exists( $d ) ) {
			wp_mkdir_p( $d );
		}
		$this->write_guards( $d );
		self::$dir_ensured = true;
	}

	public function ensure_sell_dir(): void {
		if ( self::$sell_dir_ensured ) {
			return;
		}
		$this->ensure_dir();
		$d = $this->sell_dir();
		if ( ! file_exists( $d ) ) {
			wp_mkdir_p( $d );
		}
		// The parent dir's .htaccess already covers subdirs on Apache/LiteSpeed;
		// guard the subdir too in case it's ever moved or the parent is wiped.
		$this->write_guards( $d );
		self::$sell_dir_ensured = true;
	}

	// (Re-)write guard files each call — cheap, defensive against accidental wipe.
	private function write_guards( string $d ): void {
		$htaccess = $d . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "Deny from all\n" );
		}
		$webconfig = $d . '/web.config';
		if ( ! file_exists( $webconfig ) ) {
			file_put_contents( $webconfig, '<configuration><system.webServer><authorization><deny users="*"/></authorization></system.webServer></configuration>' );
		}
		$indexphp = $d . '/index.php';
		if ( ! file_exists( $indexphp ) ) {
			file_put_contents( $indexphp, "<?php // silence\n" );
		}
	}

	/**
	 * Store an uploaded file. Returns the record on success or WP_Error.
	 *
	 * @param array  $file     Element of $_FILES.
	 * @param string $doc_type Slug (fsc/foid/fid/pistol_permit/other).
	 *
	 * @return array{id:string,doc_type:string,filename:string,mime:string,size:int}|\WP_Error
	 */
	public function store_upload( array $file, string $doc_type ) {
		$this->ensure_dir();
		if ( empty( $file['tmp_name'] ) || empty( $file['name'] ) || ! isset( $file['size'] ) ) {
			return new \WP_Error( 'ffl_core_no_file', __( 'No file uploaded.', 'opengunstore' ) );
		}
		if ( ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
			return new \WP_Error( 'ffl_core_not_uploaded', __( 'Invalid upload.', 'opengunstore' ) );
		}
		$size = (int) $file['size'];
		if ( $size <= 0 || $size > self::MAX_BYTES ) {
			return new \WP_Error( 'ffl_core_too_big', __( 'File too large (10 MB max).', 'opengunstore' ) );
		}
		$check = wp_check_filetype_and_ext( (string) $file['tmp_name'], (string) $file['name'] );
		if ( empty( $check['type'] ) || ! in_array( (string) $check['type'], self::ALLOWED_MIMES, true ) ) {
			return new \WP_Error( 'ffl_core_bad_type', __( 'Only PDF, JPEG, or PNG allowed.', 'opengunstore' ) );
		}
		$id      = wp_generate_uuid4();
		$source  = (string) ( $check['proper_filename'] ?: $file['name'] );
		$ext     = strtolower( (string) pathinfo( $source, PATHINFO_EXTENSION ) );
		if ( $ext === '' ) {
			$ext = self::ext_for_mime( (string) $check['type'] );
		}
		$safe_doc = preg_replace( '/[^a-z0-9_]/', '', strtolower( $doc_type ) );
		$filename = sanitize_file_name( $safe_doc . '_' . $id . '.' . $ext );
		$pending  = $this->pending_dir();
		if ( ! file_exists( $pending ) ) {
			wp_mkdir_p( $pending );
		}
		$this->write_guards( $pending );
		$dest = trailingslashit( $pending ) . $filename;
		if ( ! @move_uploaded_file( (string) $file['tmp_name'], $dest ) ) {
			return new \WP_Error( 'ffl_core_move_failed', __( 'Could not save file.', 'opengunstore' ) );
		}
		@chmod( $dest, 0640 );
		return array(
			'id'       => $id,
			'doc_type' => $safe_doc,
			'filename' => $filename,
			'mime'     => (string) $check['type'],
			'size'     => $size,
		);
	}

	/**
	 * Store an admin-uploaded signed FFL copy. Keyed by license number so future
	 * orders shipping to the same FFL can reuse the same file (one upload covers
	 * all orders for that dealer).
	 *
	 * @param array  $file           Element of $_FILES.
	 * @param string $license_number Format 1-22-061-01-00-12345.
	 *
	 * @return array|\WP_Error
	 */
	public function store_ffl_copy( array $file, string $license_number ) {
		$this->ensure_dir();
		if ( ! preg_match( '/^\d-\d{2}-\d{3}-\d{2}-[0-9A-Za-z]{2}-\d{5}$/D', $license_number ) ) {
			return new \WP_Error( 'ffl_core_bad_license', __( 'Invalid FFL license format.', 'opengunstore' ) );
		}
		if ( empty( $file['tmp_name'] ) || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
			return new \WP_Error( 'ffl_core_not_uploaded', __( 'Invalid upload.', 'opengunstore' ) );
		}
		$size = (int) ( $file['size'] ?? 0 );
		if ( $size <= 0 || $size > self::MAX_BYTES ) {
			return new \WP_Error( 'ffl_core_too_big', __( 'File too large (10 MB max).', 'opengunstore' ) );
		}
		$check = wp_check_filetype_and_ext( (string) $file['tmp_name'], (string) ( $file['name'] ?? '' ) );
		if ( empty( $check['type'] ) || ! in_array( (string) $check['type'], self::ALLOWED_MIMES, true ) ) {
			return new \WP_Error( 'ffl_core_bad_type', __( 'Only PDF, JPEG, or PNG allowed.', 'opengunstore' ) );
		}
		$ext = strtolower( (string) pathinfo( (string) ( $check['proper_filename'] ?: $file['name'] ), PATHINFO_EXTENSION ) );
		if ( $ext === '' ) {
			$ext = self::ext_for_mime( (string) $check['type'] );
		}
		// Keyed by license, so a re-upload (e.g. after FFL renewal) replaces the
		// previous file. The random part is there because license numbers are
		// public: on a server that ignores the dir's .htaccess the name alone
		// must not be enough to fetch a signed copy.
		$previous = $this->ffl_copy_paths( $license_number );
		$filename = sanitize_file_name( 'ffl_' . str_replace( '-', '', $license_number ) . '_' . bin2hex( random_bytes( 8 ) ) . '.' . $ext );
		$dest     = trailingslashit( $this->dir() ) . $filename;
		if ( ! @move_uploaded_file( (string) $file['tmp_name'], $dest ) ) {
			return new \WP_Error( 'ffl_core_move_failed', __( 'Could not save file.', 'opengunstore' ) );
		}
		foreach ( $previous as $old ) {
			@unlink( $old ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.unlink_unlink -- the new copy is stored; a leftover is only a stale file.
		}
		@chmod( $dest, 0640 );
		return array(
			'filename'       => $filename,
			'mime'           => (string) $check['type'],
			'size'           => $size,
			'license_number' => $license_number,
			'uploaded_at'    => time(),
		);
	}

	/**
	 * Look up a previously-stored signed FFL copy by license number.
	 * Returns the file record if present, or null if no copy is on file.
	 */
	public function find_ffl_copy( string $license_number ): ?array {
		if ( ! preg_match( '/^\d-\d{2}-\d{3}-\d{2}-[0-9A-Za-z]{2}-\d{5}$/D', $license_number ) ) {
			return null;
		}
		foreach ( $this->ffl_copy_paths( $license_number ) as $path ) {
			return array(
				'filename'       => basename( $path ),
				'mime'           => function_exists( 'mime_content_type' ) ? mime_content_type( $path ) : '',
				'size'           => (int) filesize( $path ),
				'license_number' => $license_number,
				'uploaded_at'    => (int) filemtime( $path ),
			);
		}
		return null;
	}

	/**
	 * The stored copies for a license, newest first: `ffl_<digits>_<random>.ext`,
	 * and `ffl_<digits>.ext` from before the name carried a random part.
	 *
	 * @return array<int,string>
	 */
	private function ffl_copy_paths( string $license_number ): array {
		$stem  = 'ffl_' . str_replace( '-', '', $license_number );
		$paths = array();
		foreach ( (array) glob( trailingslashit( $this->dir() ) . $stem . '*' ) as $path ) {
			if ( is_string( $path ) && is_file( $path ) && preg_match( '/^' . preg_quote( $stem, '/' ) . '(_[0-9a-f]{16})?\.(pdf|jpe?g|png)$/D', basename( $path ) ) ) {
				$paths[ $path ] = (int) filemtime( $path );
			}
		}
		arsort( $paths );
		return array_keys( $paths );
	}

	/**
	 * Return [path, mime] for admin streaming, or ['error' => msg].
	 */
	public function locate( string $filename ): array {
		return $this->locate_in( $this->dir(), $filename );
	}

	/**
	 * Best-effort file extension for a detected MIME type — used only as a
	 * fallback when the uploaded name carries no usable extension.
	 */
	private static function ext_for_mime( string $mime ): string {
		$map = array(
			'application/pdf' => 'pdf',
			'image/png'       => 'png',
			'image/jpeg'      => 'jpg',
			'image/webp'      => 'webp',
		);
		return $map[ $mime ] ?? 'jpg';
	}

	/**
	 * Resolve $filename inside $base for staff streaming, or ['error' => msg].
	 * basename() strips any directory components and the realpath boundary
	 * check rejects anything that escapes $base (including via symlink).
	 */
	private function locate_in( string $base, string $filename ): array {
		$path = trailingslashit( $base ) . basename( $filename );
		if ( ! file_exists( $path ) ) {
			return array( 'error' => 'not_found' );
		}
		$realbase = realpath( $base );
		$realpath = realpath( $path );
		if ( false === $realbase || false === $realpath ) {
			return array( 'error' => 'outside_base' );
		}
		// Boundary-aware containment: $realpath must be $realbase itself or sit
		// strictly beneath it. A bare strpos()===0 prefix test would also accept
		// a sibling like "<base>-evil", so compare against "<base>/".
		if ( $realpath !== $realbase && strpos( $realpath, $realbase . DIRECTORY_SEPARATOR ) !== 0 ) {
			return array( 'error' => 'outside_base' );
		}
		$mime = function_exists( 'mime_content_type' ) ? mime_content_type( $path ) : '';
		if ( ! $mime ) {
			$mime = 'application/octet-stream';
		}
		return array( 'path' => $path, 'mime' => $mime );
	}

	/**
	 * Stream a located private file to the current staff user. Callers MUST
	 * perform the capability/authorization check first — this only emits the
	 * headers and bytes, then exits. Sends X-Content-Type-Options: nosniff so a
	 * browser can't reinterpret the declared type.
	 *
	 * @param array{path:string,mime:string} $located Result of locate()/locate_sell_photo().
	 */
	public static function stream( array $located ): void {
		nocache_headers();
		header( 'Content-Type: ' . (string) $located['mime'] );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: inline; filename="' . basename( (string) $located['path'] ) . '"' );
		header( 'Content-Length: ' . (string) filesize( (string) $located['path'] ) );
		readfile( (string) $located['path'] );
		exit;
	}

	/**
	 * Store a We Buy Guns submission photo. Images only — beyond the MIME
	 * sniff, getimagesize() must parse the file, so a renamed non-image is
	 * rejected even if its extension/type header looks right.
	 *
	 * @param array $file Element of $_FILES.
	 *
	 * @return array{id:string,filename:string,mime:string,size:int}|\WP_Error
	 */
	public function store_sell_photo( array $file ) {
		$this->ensure_sell_dir();
		if ( empty( $file['tmp_name'] ) || empty( $file['name'] ) || ! isset( $file['size'] ) ) {
			return new \WP_Error( 'ffl_core_no_file', __( 'No file uploaded.', 'opengunstore' ) );
		}
		if ( ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
			return new \WP_Error( 'ffl_core_not_uploaded', __( 'Invalid upload.', 'opengunstore' ) );
		}
		$size = (int) $file['size'];
		if ( $size <= 0 || $size > self::SELL_MAX_BYTES ) {
			return new \WP_Error( 'ffl_core_too_big', __( 'Each photo must be 8 MB or smaller.', 'opengunstore' ) );
		}
		$check = wp_check_filetype_and_ext( (string) $file['tmp_name'], (string) $file['name'] );
		if ( empty( $check['type'] ) || ! in_array( (string) $check['type'], self::SELL_ALLOWED_MIMES, true ) ) {
			return new \WP_Error( 'ffl_core_bad_type', __( 'Photos must be JPG, PNG, or WebP.', 'opengunstore' ) );
		}
		if ( false === @getimagesize( (string) $file['tmp_name'] ) ) {
			return new \WP_Error( 'ffl_core_bad_type', __( 'Photos must be JPG, PNG, or WebP.', 'opengunstore' ) );
		}
		$id  = wp_generate_uuid4();
		$ext = strtolower( (string) pathinfo( (string) ( $check['proper_filename'] ?: $file['name'] ), PATHINFO_EXTENSION ) );
		if ( $ext === '' ) {
			$ext = self::ext_for_mime( (string) $check['type'] );
		}
		$filename = sanitize_file_name( 'photo_' . $id . '.' . $ext );
		$dest     = trailingslashit( $this->sell_dir() ) . $filename;
		if ( ! @move_uploaded_file( (string) $file['tmp_name'], $dest ) ) {
			return new \WP_Error( 'ffl_core_move_failed', __( 'Could not save file.', 'opengunstore' ) );
		}
		@chmod( $dest, 0640 );
		return array(
			'id'       => $id,
			'filename' => $filename,
			'mime'     => (string) $check['type'],
			'size'     => $size,
		);
	}

	/**
	 * Return [path, mime] for a stored sell photo, or ['error' => msg].
	 */
	public function locate_sell_photo( string $filename ): array {
		return $this->locate_in( $this->sell_dir(), $filename );
	}

	/**
	 * Total bytes currently stored in the sell-photo dir (photo_* files only,
	 * excludes guard files). Used to enforce SELL_DIR_MAX_BYTES so the public
	 * upload endpoint can't exhaust disk.
	 */
	public function sell_dir_total_bytes(): int {
		$total = 0;
		foreach ( (array) glob( trailingslashit( $this->sell_dir() ) . 'photo_*' ) as $path ) {
			if ( is_string( $path ) && is_file( $path ) ) {
				$total += (int) filesize( $path );
			}
		}
		return $total;
	}

	/**
	 * Total bytes of the files stored directly in the documents dir (customer
	 * uploads + signed FFL copies). Non-recursive, so the sell-submissions
	 * subdir is not counted here. Used to enforce DIR_MAX_BYTES.
	 */
	public function dir_total_bytes(): int {
		return $this->bytes_in( $this->dir() );
	}

	private function bytes_in( string $dir ): int {
		$total = 0;
		foreach ( (array) glob( trailingslashit( $dir ) . '*' ) as $path ) {
			if ( is_string( $path ) && is_file( $path ) ) {
				$total += (int) filesize( $path );
			}
		}
		return $total;
	}
}
