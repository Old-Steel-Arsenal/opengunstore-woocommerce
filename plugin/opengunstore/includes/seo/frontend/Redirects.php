<?php
declare( strict_types=1 );

namespace FflCore\SEO\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Front-end redirect resolution, 404 logging, and automatic 301 on slug change.
 *
 * @package FflCore\SEO\Frontend
 */
final class Redirects {

	/** schema.org-style sentinel for "no target could be resolved". */
	private const NO_TARGET = '';

	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_redirect' ), 1 );
		add_action( 'template_redirect', array( self::class, 'maybe_log_404' ), 99 );
		add_action( 'post_updated', array( self::class, 'on_slug_change' ), 10, 3 );
		add_action( 'transition_post_status', array( self::class, 'on_status_transition' ), 10, 3 );
		add_action( 'wp_scheduled_delete', array( \FflCore\SEO\Redirects::class, 'purge_404' ), 10, 0 );
	}

	// ─── Product lifecycle 301s (spec §4.2) ─────────────────────────────────────
	//
	// A per-serial gun that is removed rather than sold gets drafted, and its URL
	// — often carrying months of accrued rankings and backlinks — becomes a 404
	// at an unpredictable moment. These hooks turn that into a deterministic 301
	// toward the most specific surviving page.
	//
	// The revoke half is not housekeeping, it is load-bearing: maybe_redirect()
	// resolves at template_redirect priority 1, BEFORE WordPress picks a
	// template, and find() is an exact normalized-path match. An auto row that
	// outlived its product would therefore shadow that product's own page the
	// moment it is republished, and the loop guard would not catch it (the
	// target is a hub or category, never the product itself).

	/**
	 * Should a de-publish transition create a 301? PURE.
	 *
	 * Deliberately narrow — only the transition §4.2 names. The asymmetry with
	 * should_revoke_auto() is intentional: creating a redirect wrongly HIDES a
	 * live page, while revoking one wrongly merely restores the 404 behavior
	 * that existed before this feature. Expensive mistakes get the strict test.
	 */
	public static function should_auto_redirect( string $old_status, string $new_status, string $post_type ): bool {
		return 'product' === $post_type && 'publish' === $old_status && 'draft' === $new_status;
	}

	/**
	 * Should a transition revoke the machine-written 301 for this URL? PURE.
	 *
	 * Deliberately broad — ANY entry into publish clears the row, not just
	 * draft→publish. A brand-new product can be created on a slug an older
	 * drafted product's redirect still points away from; that transition is
	 * new/auto-draft→publish, and without this breadth the new product would
	 * 301 away on its very first request.
	 *
	 * publish→publish is excluded so the ordinary save path — which the Frappe
	 * sync exercises constantly — does not issue a DELETE on every push.
	 */
	public static function should_revoke_auto( string $old_status, string $new_status, string $post_type ): bool {
		return 'product' === $post_type && 'publish' === $new_status && 'publish' !== $old_status;
	}

	/**
	 * Does a live page outrank a matching redirect row? PURE.
	 *
	 * The backstop for what should_revoke_auto() cannot reach. Revocation only
	 * clears rows this module wrote; a hand-written row (auto=0) sitting on a
	 * slug WordPress later hands to a new product is invisible to it, and the
	 * product is then unreachable from the day it is created. Five in-stock guns
	 * were in that state in production on 2026-08-06.
	 *
	 * Scoped to products on purpose — and the reason is sharper than "products
	 * earn the money". Products are the only post type CREATED BY MACHINE (the
	 * Frappe sync), on slugs no human picks and no human ever visits on the day
	 * they are minted. A collision on a hand-made page is caught in minutes by
	 * whoever made it; a collision on a product can sit unnoticed for weeks —
	 * this one sat for seven. That asymmetry, not revenue, is what justifies
	 * spending an automatic guard here and leaving other post types to their
	 * admin's word. It is also the fact to re-read before widening the scope.
	 *
	 * An admin who genuinely means to redirect a product drafts it first — that
	 * is the auto-301 path above, and drafting turns the URL into a 404, at
	 * which point this guard stops applying and the redirect resumes.
	 *
	 * `private` counts as live: it renders a normal 200 for a shop manager. It
	 * is strictly safe to include — an unauthorized visitor gets a 404, and a
	 * 404 means nothing singular resolved, so the guard is already off for them.
	 *
	 * @param string $post_type   Queried singular post type; '' when not singular.
	 * @param string $post_status Queried singular post status; '' when unknown.
	 * @param int    $post_id     Resolved post ID; 0 when nothing resolved.
	 */
	public static function yields_to_live_page( string $post_type, string $post_status, int $post_id = 0 ): bool {
		$yields = 'product' === $post_type
			&& in_array( $post_status, array( 'publish', 'private' ), true );

		/**
		 * Filters whether a live page suppresses a matching redirect row.
		 *
		 * The escape hatch for the one realistic false positive: a product that
		 * is catalog-visibility HIDDEN is still `publish`, so an admin who hides
		 * a discontinued gun and redirects its URL gets a rule that silently
		 * no-ops. Returning false here restores the redirect without a deploy.
		 *
		 * $post_id is passed because that use case cannot be decided without it —
		 * catalog visibility is a term on the product, not a post status. Both
		 * call sites supply it (the request-time guard and the admin audit), so a
		 * filter written once behaves the same in both; without it the audit
		 * would keep reporting a product the guard had been filtered off, which
		 * is the guard/reporter divergence this parameter exists to prevent.
		 *
		 * @param bool   $yields      Whether the live page wins.
		 * @param string $post_type   Queried singular post type.
		 * @param string $post_status Queried singular post status.
		 * @param int    $post_id     Resolved post ID; 0 when nothing resolved.
		 */
		return (bool) apply_filters( 'ffl_core_seo_yields_to_live_page', $yields, $post_type, $post_status, $post_id );
	}

	/**
	 * Is this row shadowing the product its source resolves to? PURE.
	 *
	 * The predicate R2 found wrong, now isolated so it can be pinned. The bug
	 * was matching the source's trailing segment against a slug, which made
	 * `/old-shop/type-53` — an ordinary migration redirect — look like it owned
	 * product `type-53`'s URL. Equality against the product's real permalink is
	 * the whole correction, and it belongs in a function a test can reach rather
	 * than inline in a method that needs a database to call.
	 *
	 * Both paths must be non-empty: `normalize_path()` yields '' for a root or
	 * malformed source, and '' === '' would otherwise report every such row.
	 *
	 * @param string $source         Normalized source path of the redirect row.
	 * @param string $permalink_path Normalized permalink of the resolved post.
	 * @param string $post_type      Resolved post type.
	 * @param string $post_status    Resolved post status.
	 * @param int    $post_id        Resolved post ID.
	 */
	public static function is_shadowing_row( string $source, string $permalink_path, string $post_type, string $post_status, int $post_id = 0 ): bool {
		if ( '' === $source || '' === $permalink_path ) {
			return false;
		}

		if ( $source !== $permalink_path ) {
			return false;
		}

		return self::yields_to_live_page( $post_type, $post_status, $post_id );
	}

	/**
	 * Redirect rows sitting on a live product's OWN canonical URL.
	 *
	 * Such a row can only take visitors away from that product. The guard above
	 * neutralises it at request time, but neutralising is not fixing: the row
	 * survives, and the day the product is drafted the guard stands aside and it
	 * starts firing for real — while `auto_write_decision()` refuses to overwrite
	 * a hand-written row, so §4.2's own target never gets written either. This is
	 * what makes that state visible to a human.
	 *
	 * Reporting, never deleting: hand-written rows outrank the machine in this
	 * module, an invariant pinned by
	 * RedirectsAutoTransitionTest::test_manual_row_is_never_touched.
	 *
	 * It lives next to the guard, not in the engine, for one reason: it must
	 * answer "is this page live?" with the SAME function the guard uses, filter
	 * included. Otherwise an admin who filters the guard off for one product
	 * would still be told visitors are being held on it — a warning asserting
	 * something that is no longer true.
	 *
	 * MATCHING IS DONE IN PHP, ON PERMALINKS — not by comparing the source's
	 * last path segment to `post_name` in SQL. That shortcut answers a different
	 * question ("does any live product share this trailing slug?") and would
	 * flag `/old-shop/type-53`, an ordinary migration redirect that touches no
	 * product URL at all, while telling the admin it "is the URL of" that
	 * product and inviting them to delete it. Resolving the path instead also
	 * handles custom `product_base` / `%product_cat%` permalinks, sources with a
	 * query string, and removes the cross-collation join entirely.
	 *
	 * Costs a couple of queries per row on an admin-only screen with rows in the
	 * tens. Returns null when the underlying read failed, so "could not check"
	 * never renders as "nothing wrong".
	 *
	 * @return array<int,array<string,mixed>>|null
	 */
	public static function shadowed_by_live_product(): ?array {
		$cached = get_transient( \FflCore\SEO\Redirects::AUDIT_CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$rows = \FflCore\SEO\Redirects::all_for_audit();
		if ( null === $rows ) {
			// NOT cached: a failed read must be retried on the next page load,
			// never frozen into a 10-minute "nothing found".
			return null;
		}

		$out = array();

		foreach ( $rows as $row ) {
			$source = \FflCore\SEO\Redirects::normalize_path( (string) ( $row['source'] ?? '' ) );
			if ( '' === $source ) {
				continue;
			}

			// url_to_postid() also resolves paths that are not a post's own
			// canonical URL, so its answer is a candidate, not a verdict.
			$post_id = (int) url_to_postid( home_url( $source ) );
			if ( $post_id <= 0 ) {
				continue;
			}

			$status    = (string) get_post_status( $post_id );
			$permalink = \FflCore\SEO\Redirects::normalize_path( (string) get_permalink( $post_id ) );

			if ( ! self::is_shadowing_row( $source, $permalink, (string) get_post_type( $post_id ), $status, $post_id ) ) {
				continue;
			}

			$row['product_id']     = $post_id;
			$row['product_title']  = (string) get_the_title( $post_id );
			$row['product_status'] = $status;
			$out[]                 = $row;
		}

		// Every row costs a url_to_postid() (a full WP_Query) plus a permalink
		// lookup. Fine at today's ~38 rows, but the 404 log's one-click "Create
		// redirect" makes the table easy to grow, and this runs on every render
		// of the settings screen. Cached rather than capped: a cap would have to
		// stop checking somewhere, and a diagnostic that silently skips rows is
		// the failure this whole feature exists to end. Invalidated by
		// Redirects::flush_cache() on every write path, so the only staleness
		// window is a product published or drafted with no redirect edit — hence
		// the short TTL as a backstop.
		set_transient( \FflCore\SEO\Redirects::AUDIT_CACHE_KEY, $out, 10 * MINUTE_IN_SECONDS );

		return $out;
	}

	/**
	 * The queried singular's [ type, status ], or [ '', '' ] when none resolved.
	 *
	 * THE LOAD-BEARING FACT OF THIS GUARD, written down because everything else
	 * here depends on it: a drafted product's URL really does yield [ '', '' ].
	 * WordPress reaches `template_redirect` via `WP::handle_404()`, which calls
	 * `WP_Query::set_404()`, which calls `init_query_flags()` and resets
	 * `is_singular` to false. All of that is settled BEFORE our priority-1 hook
	 * runs, so §4.2's auto-301 for a de-published product is untouched by the
	 * guard — it is not a happy accident, it is ordering guaranteed by core.
	 *
	 * Deliberately one call returning both halves rather than two: a single
	 * `is_singular()` + `get_post()` cache lookup, and no way for a type and a
	 * status describing DIFFERENT objects to ever be compared together.
	 *
	 * Public, not private, so RedirectsLivePageGuardTest can drive it through
	 * the same `$GLOBALS` stubs tests/bootstrap.php already uses for
	 * `current_user_can()` and friends — otherwise the only thing this guard
	 * actually promises would sit untested behind a `private`.
	 *
	 * @return array{0:string,1:string,2:int}
	 */
	public static function queried_singular(): array {
		if ( ! is_singular() ) {
			return array( '', '', 0 );
		}

		$id = (int) get_queried_object_id();
		if ( $id <= 0 ) {
			return array( '', '', 0 );
		}

		return array( (string) get_post_type( $id ), (string) get_post_status( $id ), $id );
	}

	/**
	 * Classify a transition, taking arguments in WORDPRESS'S OWN ORDER
	 * (new, old, …) so the hook body stays a trivial dispatch and the ordering
	 * is pinned by tests rather than by reviewer attention. PURE.
	 *
	 * @return string 'create' | 'revoke' | 'none'
	 */
	public static function transition_action( string $new_status, string $old_status, string $post_type ): string {
		if ( self::should_revoke_auto( $old_status, $new_status, $post_type ) ) {
			return 'revoke';
		}
		if ( self::should_auto_redirect( $old_status, $new_status, $post_type ) ) {
			return 'create';
		}
		return 'none';
	}

	/**
	 * First non-blank candidate of the §4.2 chain: model hub → primary category
	 * archive → /shop/. PURE.
	 *
	 * Blank-but-present candidates are skipped rather than accepted: a term meta
	 * saved as " " would otherwise become the redirect target and send every sold
	 * gun to the site root via wp_safe_redirect — quietly worse than the 404.
	 */
	public static function pick_target( string $hub_url, string $category_url, string $shop_url ): string {
		foreach ( array( $hub_url, $category_url, $shop_url ) as $candidate ) {
			$trimmed = trim( $candidate );
			if ( '' !== $trimmed ) {
				return $trimmed;
			}
		}
		return self::NO_TARGET;
	}

	/**
	 * Is this source/target pair safe to persist? PURE.
	 *
	 * Refuses blanks, a '/' source (which would 301 the whole front page — the
	 * reason Redirects::add() guards it too) and any pair whose target
	 * normalizes back to its own source, which is a redirect loop.
	 */
	public static function is_storable_redirect( string $source, string $target ): bool {
		if ( '' === trim( $source ) || '' === trim( $target ) ) {
			return false;
		}

		$source_path = \FflCore\SEO\Redirects::normalize_path( $source );

		if ( '/' === $source_path ) {
			return false;
		}

		return \FflCore\SEO\Redirects::normalize_path( $target ) !== $source_path;
	}

	/**
	 * Interpret an _osa_hub_page term-meta value. PURE.
	 *
	 * This meta is hand-authored per pa_model term (§4.5), so both shapes a
	 * human would plausibly store are accepted: a page ID, or a path/full URL.
	 * Anything else — a slug, a title, a stray note — resolves to 'none' and
	 * falls through to the category link rather than producing a broken target.
	 *
	 * @param mixed $value Raw term meta.
	 * @return string 'id' | 'url' | 'none'
	 */
	public static function hub_meta_kind( $value ): string {
		if ( is_int( $value ) ) {
			return $value > 0 ? 'id' : 'none';
		}

		if ( ! is_string( $value ) ) {
			return 'none';
		}

		$trimmed = trim( $value );

		if ( '' === $trimmed ) {
			return 'none';
		}

		if ( ctype_digit( $trimmed ) ) {
			return (int) $trimmed > 0 ? 'id' : 'none';
		}

		foreach ( array( '/', 'http://', 'https://' ) as $prefix ) {
			if ( str_starts_with( $trimmed, $prefix ) ) {
				return 'url';
			}
		}

		return 'none';
	}

	/**
	 * transition_post_status handler. Thin by design: every decision above is
	 * pure and unit-tested, this only performs the I/O.
	 *
	 * @param string   $new_status Status the post is moving TO.
	 * @param string   $old_status Status the post is moving FROM.
	 * @param \WP_Post $post       The post, already carrying $new_status.
	 */
	public static function on_status_transition( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		$action = self::transition_action( (string) $new_status, (string) $old_status, (string) $post->post_type );

		if ( 'none' === $action ) {
			return;
		}

		$source = self::public_path( $post );

		if ( '' === $source ) {
			return;
		}

		if ( 'revoke' === $action ) {
			\FflCore\SEO\Redirects::delete_auto_by_source( $source );
			return;
		}

		$target = self::pick_target(
			self::hub_url( (int) $post->ID ),
			self::primary_category_url( (int) $post->ID ),
			self::shop_url()
		);

		if ( ! self::is_storable_redirect( $source, $target ) ) {
			return;
		}

		\FflCore\SEO\Redirects::add_auto( $source, $target );
	}

	/**
	 * The path this post has when it is PUBLIC.
	 *
	 * By the time transition_post_status fires, $post already carries its new
	 * status, and get_permalink() hands back an ugly ?post_type=…&p=ID URL for
	 * anything unpublished. Probing with a publish-status clone yields the
	 * pretty permalink — which is the URL whose rankings we are preserving, and
	 * the only sensible redirect source.
	 */
	private static function public_path( \WP_Post $post ): string {
		$probe              = clone $post;
		$probe->post_status = 'publish';

		$permalink = get_permalink( $probe );

		return is_string( $permalink ) && '' !== $permalink
			? \FflCore\SEO\Redirects::normalize_path( $permalink )
			: '';
	}

	/**
	 * Model-hub permalink for this product, via pa_model term meta _osa_hub_page.
	 * Empty when the model has no hub (the common case until §4.5 ships).
	 */
	private static function hub_url( int $post_id ): string {
		$terms = get_the_terms( $post_id, 'pa_model' );

		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			return '';
		}

		foreach ( $terms as $term ) {
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}

			$meta = get_term_meta( $term->term_id, '_osa_hub_page', true );

			switch ( self::hub_meta_kind( $meta ) ) {
				case 'id':
					$link = get_permalink( (int) $meta );
					if ( is_string( $link ) && '' !== $link ) {
						return $link;
					}
					break;

				case 'url':
					return trim( (string) $meta );
			}
		}

		return '';
	}

	/**
	 * Primary product_cat archive URL. "Primary" is the first assigned term —
	 * the same rule the osa/seo-breadcrumb block uses, so a sold gun's redirect
	 * lands where its own breadcrumb pointed.
	 */
	private static function primary_category_url( int $post_id ): string {
		$terms = get_the_terms( $post_id, 'product_cat' );

		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			return '';
		}

		$term = reset( $terms );

		if ( ! $term instanceof \WP_Term ) {
			return '';
		}

		$link = get_term_link( $term );

		return is_string( $link ) ? $link : '';
	}

	/** Shop archive URL, the last resort of the chain. */
	private static function shop_url(): string {
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			$url = wc_get_page_permalink( 'shop' );
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}

		return home_url( '/shop/' );
	}

	/**
	 * Check the current request path against the redirect table and issue the
	 * appropriate HTTP redirect when a match is found.
	 *
	 * Runs at template_redirect priority 1 (before WordPress resolves a template).
	 * Only fires on front-end GET requests.
	 */
	public static function maybe_redirect(): void {
		if ( is_admin() ) {
			return;
		}

		if ( ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) !== 'GET' ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared against a literal.
			return;
		}

		$path = \FflCore\SEO\Redirects::normalize_path( $_SERVER['REQUEST_URI'] ?? '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- normalize_path() validates it.
		$hit  = \FflCore\SEO\Redirects::find( $path );

		if ( ! $hit || ( $hit['target'] ?? '' ) === '' ) {
			return;
		}

		// Guard against redirect loops: skip if the target normalizes to the same path.
		if ( \FflCore\SEO\Redirects::normalize_path( $hit['target'] ) === $path ) {
			return;
		}

		// A live product always outranks a redirect row pointing away from it.
		//
		// should_revoke_auto() only clears rows this module wrote (auto=1).
		// HAND-WRITTEN rows (auto=0) were never covered, and on 2026-08-06 five
		// in-stock guns were unreachable in production because of exactly that:
		// 38 manual rules were imported on 2026-06-18, and products created days
		// later were handed the very slugs those rules sat on (/product/type-53
		// among them). Because this runs at template_redirect priority 1, each
		// product's own page never got to render — the visitor landed on a
		// different gun, at a different price, sometimes already sold.
		//
		// The loop guard cannot catch this: it only fires when the target
		// normalizes back to the same path, and these targets are other products.
		list( $queried_type, $queried_status, $queried_id ) = self::queried_singular();
		if ( self::yields_to_live_page( $queried_type, $queried_status, $queried_id ) ) {
			return;
		}

		$status = in_array( (int) $hit['type'], array( 301, 302, 307 ), true )
			? (int) $hit['type']
			: 301;

		// Redirect targets are admin-configured (trusted), and the UI explicitly
		// offers a full external URL. Whitelist the target's host so wp_safe_redirect
		// actually sends the visitor there instead of bouncing to wp-admin, while
		// still going through wp_validate_redirect.
		$target = (string) $hit['target'];
		$host   = (string) wp_parse_url( $target, PHP_URL_HOST );
		if ( '' !== $host ) {
			add_filter(
				'allowed_redirect_hosts',
				static function ( $hosts ) use ( $host ) {
					$hosts[] = $host;
					return $hosts;
				}
			);
		}
		// Count it only here — past every guard, actually being served. A row the
		// live-page guard suppressed must keep reading 0, or "Hits" would again
		// fail to tell a working rule from a broken one.
		//
		// Caveat worth knowing before reading anything into the number: this site
		// runs LiteSpeed full-page cache. A 3xx served from cache never reaches
		// PHP, so Hits counts redirects RESOLVED BY PHP, not every visitor sent.
		// It is a "this rule is alive" signal, not traffic analytics — which is
		// all the shadowing diagnostic needs it to be.
		\FflCore\SEO\Redirects::record_hit( (int) ( $hit['id'] ?? 0 ) );

		wp_safe_redirect( $target, $status );
		exit;
	}

	/**
	 * Log 404 responses for front-end GET requests, skipping static asset paths.
	 *
	 * Runs at template_redirect priority 99 (after WP has determined the 404 state).
	 */
	public static function maybe_log_404(): void {
		if ( ! is_404() ) {
			return;
		}

		if ( ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) !== 'GET' ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared against a literal.
			return;
		}

		$path = \FflCore\SEO\Redirects::normalize_path( $_SERVER['REQUEST_URI'] ?? '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- normalize_path() validates it.

		// Skip anything with a file extension: this site's own addresses have
		// none, so these are missing assets and scanners probing for .php, .env,
		// .sql — a database write each, for nothing a person could fix. Pages
		// of an older site (.html, .htm, .asp, .aspx) are links worth redirecting.
		if ( preg_match( '/\.(?!html?$|aspx?$)[a-z0-9]{2,5}$/i', $path ) ) {
			return;
		}

		$referrer = isset( $_SERVER['HTTP_REFERER'] ) ? (string) $_SERVER['HTTP_REFERER'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- stored through $wpdb->prepare(), escaped where shown.

		\FflCore\SEO\Redirects::log_404( $_SERVER['REQUEST_URI'] ?? '', $referrer ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- log_404() normalises the path.
	}

	/**
	 * Automatically create a 301 redirect when a published post's slug changes.
	 *
	 * Only covers post types that use a /%postname%/ tail in the permalink structure
	 * (product, post, page). The slug replacement is best-effort: it replaces the last
	 * path segment in the new permalink with the old slug to derive the old URL.
	 *
	 * @param int      $post_id    Post ID (unused; kept for action signature).
	 * @param \WP_Post $post_after  Post object after the update.
	 * @param \WP_Post $post_before Post object before the update.
	 */
	public static function on_slug_change( int $post_id, \WP_Post $post_after, \WP_Post $post_before ): void {
		// Only handle published posts of the supported types.
		if ( $post_after->post_status !== 'publish' ) {
			return;
		}

		if ( ! in_array( $post_after->post_type, array( 'product', 'post', 'page' ), true ) ) {
			return;
		}

		// Bail if the slug did not change or the old slug is unknown.
		if ( $post_before->post_name === '' || $post_before->post_name === $post_after->post_name ) {
			return;
		}

		$new_permalink = get_permalink( $post_after );

		if ( ! is_string( $new_permalink ) || $new_permalink === '' ) {
			return;
		}

		$new_path = \FflCore\SEO\Redirects::normalize_path( $new_permalink );

		// Replace the last path segment (the new slug) with the old slug.
		$old_path = preg_replace(
			'~/' . preg_quote( $post_after->post_name, '~' ) . '/?$~',
			'/' . $post_before->post_name,
			$new_path
		);

		// Only add a redirect when the paths are actually different.
		if ( ! is_string( $old_path ) || $old_path === $new_path ) {
			return;
		}

		// The old address already belongs to something else that is live (a post
		// that shared a page's slug): redirecting it would take that page away.
		$owner = url_to_postid( home_url( $old_path ) );
		if ( $owner && $owner !== $post_id ) {
			return;
		}

		// Remove any stale redirect FROM the now-live URL to prevent A↔B loops.
		\FflCore\SEO\Redirects::delete_by_source( $new_path );

		\FflCore\SEO\Redirects::add( $old_path, $new_permalink, 301 );
	}
}
