<?php
/**
 * IndexNow — tell Bing/Yandex/Seznam/Naver a URL changed, the moment it changes.
 *
 * SCOPE, so nobody reads a Google benefit into this: Google does not consume
 * IndexNow. What it buys is same-minute discovery on Bing (and therefore on the
 * assistants that read Bing's index) instead of waiting for a crawl.
 *
 * THE DESIGN CONSTRAINT is that none of this may ever slow down or break saving
 * a product. So: a change only pushes a URL onto an in-memory batch (no DB
 * writes on the hot path), the batch is POSTed non-blocking on `shutdown`, a
 * failure is written to a short log and never retried, and with no key
 * configured the whole module is inert.
 *
 * Two things that look like over-caution and are not:
 * - `shutdown` runs BEFORE the PHP worker is released; WordPress never calls
 *   fastcgi_finish_request(). A blocking POST here is paid for by whatever
 *   request triggered it — including the one placing an order, because reducing
 *   stock at checkout fires woocommerce_product_set_stock_status.
 * - the batch is capped far below the protocol's 10,000: a bulk import fires
 *   these hooks once per row, and 10,000 is a size for a deliberate CLI
 *   submission, not for one page request.
 *
 * @package FflCore\SEO
 */

declare( strict_types=1 );

namespace FflCore\SEO;

defined( 'ABSPATH' ) || exit;

final class IndexNow {

	public const ENDPOINT   = 'https://api.indexnow.org/indexnow';
	public const LOG_OPTION = 'ffl_seo_indexnow_log';

	/** Protocol maximum URLs per submission — a deliberate CLI batch, not a page request. */
	public const MAX_URLS = 10000;

	/** What one request's automatic batch may grow to before it stops collecting. */
	public const AUTO_MAX_URLS = 500;

	/** How many submissions the log remembers. */
	public const LOG_MAX = 20;

	/** Post types whose public URL is worth announcing. */
	public const POST_TYPES = array( 'product', 'page', 'post' );

	/** Seconds to wait — only ever spent on the blocking (WP-CLI) path. */
	private const TIMEOUT = 5;

	/** This request's batch. In memory: it is only ever read by this request. */
	private static array $batch = array();

	/** One `shutdown` listener per request, however many URLs are queued. */
	private static bool $flush_hooked = false;

	/** Test seam: forget this request's batch. */
	public static function reset_batch(): void {
		self::$batch = array();
	}

	public static function register(): void {
		// Priority 0: the key file is a bare text response, ahead of any
		// redirect rule or template resolution.
		add_action( 'template_redirect', array( self::class, 'maybe_serve_key' ), 0 );

		add_action( 'transition_post_status', array( self::class, 'on_transition_post_status' ), 10, 3 );
		add_action( 'woocommerce_product_set_stock_status', array( self::class, 'on_stock_status' ), 10, 3 );
		add_action( 'woocommerce_update_product', array( self::class, 'on_update_product' ), 10, 2 );
	}

	// ── Key ───────────────────────────────────────────────────────────────────

	/** The configured key, or '' when unset or malformed. */
	public static function key(): string {
		$key = trim( (string) ( Store::settings()['indexnow']['key'] ?? '' ) );
		return self::is_valid_key( $key ) ? $key : '';
	}

	/**
	 * Does this look like an IndexNow key? PURE.
	 *
	 * The protocol's own rule (8–128 chars of a–z, A–Z, 0–9 and dashes) rather
	 * than a narrower house rule, so a key generated in Bing Webmaster Tools and
	 * pasted in here is accepted as-is. Ours are 32 lowercase hex.
	 */
	public static function is_valid_key( string $key ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9-]{8,128}$/', $key );
	}

	/** A fresh 32-character key. */
	public static function generate_key(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * The one place the key file's path is spelled. PURE.
	 *
	 * Root-relative on purpose: the key file must sit at the host root for a
	 * host-wide keyLocation. Both the endpoint matcher and keyLocation derive
	 * from here, so a subdirectory install cannot end up serving the file at one
	 * path while advertising another.
	 */
	public static function key_path( string $key ): string {
		return '/' . $key . '.txt';
	}

	/** Where the key file lives, which is what `keyLocation` must point at. */
	public static function key_location( string $key ): string {
		// Host root, not home_url($path): on a subdirectory install home_url()
		// would advertise /blog/{key}.txt while the endpoint answers at /{key}.txt.
		$root = (string) preg_replace( '#^(https?://[^/]+).*$#i', '$1', (string) home_url( '/' ) );
		return $root . self::key_path( $key );
	}

	/**
	 * Serve `/{key}.txt` — the file that proves we own the host.
	 *
	 * Not cached: a stale copy after a key rotation is a verification failure on
	 * every subsequent submission.
	 */
	public static function maybe_serve_key(): void {
		if ( is_admin() ) {
			return;
		}

		$key = self::key();
		if ( '' === $key || ! self::is_key_request( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), $key ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- is_key_request() compares it against the stored key.
			return;
		}

		// nocache_headers() only sets response headers; LiteSpeed Cache decides
		// on its own shutdown pass and reads this constant instead. Without it a
		// full-page cache can serve a stale body — most damagingly the 404 from
		// a request made BEFORE the key was saved, which fails verification
		// while every local test still passes.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		status_header( 200 );
		echo $key; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- is_valid_key() limits this to [A-Za-z0-9-].
		exit;
	}

	/**
	 * Is this request for the key file? PURE. Path from key_path(), same as
	 * keyLocation.
	 */
	public static function is_key_request( string $request_uri, string $key ): bool {
		if ( ! self::is_valid_key( $key ) ) {
			return false;
		}
		$path = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
		return self::key_path( $key ) === $path;
	}

	// ── Queue ─────────────────────────────────────────────────────────────────

	/** This request's batch, in the order it was collected. @return list<string> */
	public static function queue(): array {
		return self::$batch;
	}

	/**
	 * Trim, drop blanks, de-duplicate keeping first-seen order, cap. PURE.
	 *
	 * @param array<int|string,mixed> $urls
	 * @return list<string>
	 */
	public static function normalize_queue( array $urls, int $max = self::MAX_URLS ): array {
		$out = array();
		foreach ( $urls as $url ) {
			if ( ! is_string( $url ) ) {
				continue;
			}
			$url = trim( $url );
			if ( '' === $url || in_array( $url, $out, true ) ) {
				continue;
			}
			$out[] = $url;
			if ( count( $out ) >= $max ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Add a URL to this request's batch. No key configured → no-op.
	 *
	 * In memory, not an option: the batch is written and read within one
	 * request, so an option bought nothing and cost a read-modify-write of a
	 * growing array per URL — which a bulk import performs once per row.
	 */
	public static function enqueue( string $url ): void {
		if ( '' === self::key() ) {
			return;
		}

		$url = trim( $url );
		if ( '' === $url || in_array( $url, self::$batch, true ) ) {
			return;
		}

		if ( count( self::$batch ) >= self::AUTO_MAX_URLS ) {
			return;
		}

		self::$batch[] = $url;
		self::hook_flush();
	}

	private static function hook_flush(): void {
		if ( self::$flush_hooked ) {
			return;
		}
		self::$flush_hooked = true;
		add_action( 'shutdown', array( self::class, 'flush' ), 100 );
	}

	// ── Submission ────────────────────────────────────────────────────────────

	/**
	 * Submit whatever this request collected, once, on `shutdown`.
	 *
	 * NON-BLOCKING. `shutdown` runs before the PHP worker is released —
	 * WordPress never calls fastcgi_finish_request() — so a blocking POST here
	 * holds the connection open for up to the timeout, and one of the hooks
	 * feeding this batch fires inside checkout (reducing stock flips a gun to
	 * outofstock). Fire-and-forget costs the HTTP code in the log, which is
	 * affordable precisely because a failure is never retried anyway: retrying
	 * would replay the same batch on every page view for as long as the endpoint
	 * stayed unhappy.
	 *
	 * The operator's WP-CLI path blocks — see submit()'s $blocking.
	 */
	public static function flush(): void {
		$key = self::key();
		if ( '' === $key ) {
			return;
		}

		$urls        = self::$batch;
		self::$batch = array();

		if ( array() === $urls ) {
			return;
		}

		self::submit( $urls, $key, false );
	}

	/**
	 * POST one batch. Never throws, never returns a WP_Error to a caller that
	 * would have to handle it — the outcome is written to the log and returned
	 * as a plain array for WP-CLI to print.
	 *
	 * @param list<string> $urls
	 * @param bool         $blocking Wait for (and report) the HTTP status.
	 * @return array{status:string,code:int,count:int}
	 */
	public static function submit( array $urls, string $key, bool $blocking = false ): array {
		$urls = self::normalize_queue( $urls );

		if ( array() === $urls || ! self::is_valid_key( $key ) ) {
			return array( 'status' => 'skipped', 'code' => 0, 'count' => count( $urls ) );
		}

		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );

		// A dev copy must not ping a public API with URLs nobody can fetch.
		if ( ! self::is_submittable_host( $host ) ) {
			return self::finish( 'skipped-local', 0, count( $urls ) );
		}

		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout'  => self::TIMEOUT,
				'blocking' => $blocking,
				'headers'  => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'     => wp_json_encode( self::payload( $host, $key, self::key_location( $key ), $urls ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return self::finish( 'transport-error', 0, count( $urls ) );
		}

		// Non-blocking: the response is a stub, there is no status in it. The
		// log records what is actually known — that the batch went out.
		if ( ! $blocking ) {
			return self::finish( 'sent', 0, count( $urls ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		return self::finish( ( $code >= 200 && $code < 300 ) ? 'ok' : 'http-error', $code, count( $urls ) );
	}

	/**
	 * The IndexNow request body. PURE.
	 *
	 * @param list<string> $urls
	 * @return array<string,mixed>
	 */
	public static function payload( string $host, string $key, string $key_location, array $urls ): array {
		return array(
			'host'        => $host,
			'key'         => $key,
			'keyLocation' => $key_location,
			'urlList'     => array_values( array_slice( $urls, 0, self::MAX_URLS ) ),
		);
	}

	/**
	 * Keep only absolute http(s) URLs on the site's own host. PURE.
	 *
	 * The protocol requires every URL in a submission to belong to `host`, and
	 * the endpoint rejects the whole batch when one does not.
	 *
	 * @param list<string> $urls
	 * @return list<string>
	 */
	public static function same_host_urls( array $urls, string $home_url ): array {
		$host = strtolower( (string) wp_parse_url( $home_url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return array();
		}

		$kept = array();
		foreach ( $urls as $url ) {
			$parts = wp_parse_url( $url );
			if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
				continue;
			}
			if ( ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
				continue;
			}
			if ( strtolower( $parts['host'] ) !== $host ) {
				continue;
			}
			$kept[] = $url;
		}

		return $kept;
	}

	/**
	 * Can this host be fetched by a search engine at all? PURE.
	 *
	 * a local copy answers on `localhost`, and the unit suite on a `.test` host;
	 * submitting either would announce URLs that resolve to nothing. This is
	 * also the reason the module can stay switched on in a Docker copy.
	 */
	public static function is_submittable_host( string $host ): bool {
		$host = strtolower( trim( $host ) );

		if ( '' === $host || ! str_contains( $host, '.' ) ) {
			return false; // localhost, and any other single-label name.
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		foreach ( array( '.test', '.local', '.localhost', '.invalid', '.example', '.internal' ) as $suffix ) {
			if ( str_ends_with( $host, $suffix ) ) {
				return false;
			}
		}
		return true;
	}

	// ── Log ───────────────────────────────────────────────────────────────────

	/** @return list<array{time:string,status:string,code:int,count:int}> */
	public static function log(): array {
		$log = get_option( self::LOG_OPTION, array() );
		return is_array( $log ) ? array_values( $log ) : array();
	}

	/**
	 * Prepend an entry and keep only the most recent LOG_MAX. PURE.
	 *
	 * @param list<array<string,mixed>> $log
	 * @return list<array<string,mixed>>
	 */
	public static function log_entry( array $log, string $status, int $code, int $count, string $when ): array {
		array_unshift(
			$log,
			array(
				'time'   => $when,
				'status' => $status,
				'code'   => $code,
				'count'  => $count,
			)
		);
		return array_slice( $log, 0, self::LOG_MAX );
	}

	/** @return array{status:string,code:int,count:int} */
	private static function finish( string $status, int $code, int $count ): array {
		update_option( self::LOG_OPTION, self::log_entry( self::log(), $status, $code, $count, gmdate( 'c' ) ), false );
		return array( 'status' => $status, 'code' => $code, 'count' => $count );
	}

	// ── What counts as a change ───────────────────────────────────────────────

	/**
	 * @param string   $new_status
	 * @param string   $old_status
	 * @param \WP_Post $post
	 */
	public static function on_transition_post_status( $new_status, $old_status, $post ): void {
		if ( ! is_object( $post ) || ! isset( $post->ID, $post->post_type ) ) {
			return;
		}
		$new = (string) $new_status;
		$old = (string) $old_status;

		if ( ! self::should_submit_transition( $new, $old, (string) $post->post_type ) ) {
			return;
		}

		// LEAVING publish. By the time this hook fires WordPress has already
		// demoted the permalink — a draft's degrades to ?p=ID, and for a
		// trashing the post_name row has ALREADY been renamed to `…__trashed`
		// (measured, not assumed). Asking for the permalink now therefore
		// announces a URL that has never been public, while the URL that just
		// became a 404 — the only one worth re-crawling — is never announced.
		//
		// Both halves have to be undone on a clone: the status AND the slug.
		// Restoring only the status still yields `/product/sks__trashed/`.
		if ( 'publish' !== $new && 'publish' === $old ) {
			$as_published              = clone $post;
			$as_published->post_status = 'publish';
			$as_published->post_name   = self::published_post_name(
				(string) ( $post->post_name ?? '' ),
				// WordPress stashes the original here when it renames the slug.
				(string) get_post_meta( (int) $post->ID, '_wp_desired_post_slug', true )
			);

			$permalink = get_permalink( $as_published );
			if ( is_string( $permalink ) && '' !== $permalink ) {
				self::enqueue( $permalink );
			}
			return;
		}

		self::enqueue_post( (int) $post->ID );
	}

	/**
	 * The slug this post had while it was published. PURE.
	 *
	 * wp_trash_post() renames post_name to `<slug>__trashed` and stashes the
	 * original in the `_wp_desired_post_slug` meta. Prefer the stash; fall back
	 * to stripping the suffix, which is what an older trash row will need.
	 */
	public static function published_post_name( string $post_name, string $desired_slug ): string {
		if ( ! str_ends_with( $post_name, '__trashed' ) ) {
			return $post_name;
		}
		if ( '' !== trim( $desired_slug ) ) {
			return $desired_slug;
		}
		return substr( $post_name, 0, -strlen( '__trashed' ) );
	}

	/**
	 * Is this post publicly fetchable right now?
	 *
	 * Both product hooks ask THIS rather than each carrying its own copy —
	 * on_stock_status() went without a status check while its sibling had one,
	 * so a draft product's stock change reached the queue as `?p=123`.
	 */
	private static function is_public_post( int $post_id ): bool {
		return $post_id > 0 && 'publish' === get_post_status( $post_id );
	}

	/**
	 * Is this status change worth announcing? PURE.
	 *
	 * Two cases, and only two: the URL became public, or it stopped being
	 * public (trashed, unpublished) and search engines are still showing it.
	 * A draft that never went live has no URL anyone has seen.
	 */
	public static function should_submit_transition( string $new_status, string $old_status, string $post_type ): bool {
		if ( ! in_array( $post_type, self::POST_TYPES, true ) ) {
			return false;
		}
		if ( 'publish' === $new_status ) {
			return true;
		}
		return 'publish' === $old_status && $new_status !== $old_status;
	}

	/**
	 * A gun going out of stock is the single most time-critical change on this
	 * store: a one-off collectible that sold is the listing people keep landing
	 * on from search.
	 *
	 * @param int    $product_id
	 * @param string $stock_status
	 * @param mixed  $product
	 */
	public static function on_stock_status( $product_id, $stock_status = '', $product = null ): void {
		// WooCommerce fires this from handle_updated_props() without consulting
		// post_status, so drafts arrive here too.
		if ( ! self::is_public_post( (int) $product_id ) ) {
			return;
		}
		self::enqueue_post( (int) $product_id );
	}

	/**
	 * @param int   $product_id
	 * @param mixed $product
	 */
	public static function on_update_product( $product_id, $product = null ): void {
		if ( ! self::is_public_post( (int) $product_id ) ) {
			return;
		}
		self::enqueue_post( (int) $product_id );
	}

	private static function enqueue_post( int $post_id ): void {
		if ( $post_id <= 0 ) {
			return;
		}
		$permalink = get_permalink( $post_id );
		if ( is_string( $permalink ) && '' !== $permalink ) {
			self::enqueue( $permalink );
		}
	}
}
