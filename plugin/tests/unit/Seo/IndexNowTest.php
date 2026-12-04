<?php
declare( strict_types=1 );

use FflCore\SEO\IndexNow;
use FflCore\SEO\Store;
use FflCore\Tests\HttpRecorder;
use PHPUnit\Framework\TestCase;

/**
 * G14 — IndexNow submission (spec 2026-08-26, P-B).
 *
 * SCOPE NOTE, so nobody reads more into this than it does: IndexNow reaches
 * Bing, Yandex, Seznam and Naver. Google does not consume it. It is a Bing/AI
 * -crawler play, not a Google-ranking one.
 *
 * The two properties that matter most here are both "does nothing" properties:
 * with no key configured the module is completely inert (no option writes, no
 * HTTP), and a batch is never submitted twice.
 */
final class IndexNowTest extends TestCase {

	protected function setUp(): void {
		HttpRecorder::reset();
		$GLOBALS['__ffl_test_options'] = array();
		$GLOBALS['osa_bc']             = array();
		$this->resetSettingsCache();
		IndexNow::reset_batch();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__ffl_test_options'], $GLOBALS['osa_bc'], $GLOBALS['__ffl_test_home'], $GLOBALS['ffl_test_post_meta'] );
		$this->resetSettingsCache();
		IndexNow::reset_batch();
		HttpRecorder::reset();
	}

	/** Store memoises settings for the request; a test is a new "request". */
	private function resetSettingsCache(): void {
		( new ReflectionClass( Store::class ) )->getProperty( 'settings_cache' )->setValue( null, null );
	}

	private function configureKey( string $key = 'abcdef0123456789abcdef0123456789' ): string {
		$GLOBALS['__ffl_test_options'][ Store::OPTION ] = array( 'indexnow' => array( 'key' => $key ) );
		$this->resetSettingsCache();
		return $key;
	}

	// ─── key validation ─────────────────────────────────────────────────────

	public function test_key_shape(): void {
		$this->assertTrue( IndexNow::is_valid_key( 'abcdef0123456789abcdef0123456789' ) );
		$this->assertTrue( IndexNow::is_valid_key( 'A1b2C3d4-e5f6' ), 'the protocol allows dashes and case' );
		$this->assertFalse( IndexNow::is_valid_key( '' ) );
		$this->assertFalse( IndexNow::is_valid_key( 'short' ), 'under 8 characters' );
		$this->assertFalse( IndexNow::is_valid_key( 'has spaces in it' ) );
		$this->assertFalse( IndexNow::is_valid_key( 'punctuation!!!!' ) );
		$this->assertFalse( IndexNow::is_valid_key( str_repeat( 'a', 129 ) ) );
	}

	public function test_generated_key_is_accepted_by_our_own_validator(): void {
		$key = IndexNow::generate_key();
		$this->assertSame( 32, strlen( $key ) );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $key );
		$this->assertTrue( IndexNow::is_valid_key( $key ) );
		$this->assertNotSame( $key, IndexNow::generate_key() );
	}

	public function test_an_invalid_stored_key_reads_as_no_key(): void {
		$this->configureKey( 'nope!' );
		$this->assertSame( '', IndexNow::key() );
	}

	// ─── the key file ───────────────────────────────────────────────────────

	public function test_key_file_path_matching(): void {
		$key = 'abcdef0123456789abcdef0123456789';

		$this->assertTrue( IndexNow::is_key_request( "/{$key}.txt", $key ) );
		$this->assertTrue( IndexNow::is_key_request( "/{$key}.txt?cachebust=1", $key ) );
		$this->assertFalse( IndexNow::is_key_request( "/other/{$key}.txt", $key ) );
		$this->assertFalse( IndexNow::is_key_request( "/{$key}.html", $key ) );
		$this->assertFalse( IndexNow::is_key_request( '/', $key ) );
		$this->assertFalse( IndexNow::is_key_request( "/{$key}.txt", '' ), 'no key configured, no endpoint' );
	}

	// ─── the queue ──────────────────────────────────────────────────────────

	public function test_queue_dedupes_and_keeps_first_seen_order(): void {
		$this->assertSame(
			array( 'https://example.test/a/', 'https://example.test/b/' ),
			IndexNow::normalize_queue( array(
				'https://example.test/a/',
				' https://example.test/b/ ',
				'https://example.test/a/',
				'',
				'   ',
			) )
		);
	}

	public function test_normalize_is_capped_at_the_protocol_maximum(): void {
		$urls = array();
		for ( $i = 0; $i < IndexNow::MAX_URLS + 25; $i++ ) {
			$urls[] = "https://example.test/p/{$i}/";
		}
		$this->assertCount( IndexNow::MAX_URLS, IndexNow::normalize_queue( $urls ) );
	}

	/**
	 * MAJOR-5. The batch a single page request accumulates is capped far below
	 * the protocol maximum: 10,000 is what a deliberate CLI batch submission may
	 * carry, not what one product save should be able to grow to. A bulk import
	 * (Sports South's first load was 58,645 rows) fires this hook once per row.
	 */
	public function test_the_automatic_batch_is_capped_far_below_the_protocol_maximum(): void {
		$this->configureKey();
		$this->assertLessThan( IndexNow::MAX_URLS, IndexNow::AUTO_MAX_URLS );

		for ( $i = 0; $i < IndexNow::AUTO_MAX_URLS + 50; $i++ ) {
			IndexNow::enqueue( "https://example.test/p/{$i}/" );
		}

		$this->assertCount( IndexNow::AUTO_MAX_URLS, IndexNow::queue() );
	}

	/**
	 * MAJOR-5. The batch lives in memory for the length of one request, because
	 * that is the only span in which it is ever read. Writing the whole array to
	 * an option on every enqueue was a read-modify-write of a growing array per
	 * URL — O(n²) against the DB down a bulk-import path, buying a persistence
	 * nobody consumed.
	 */
	public function test_enqueueing_never_touches_the_options_table(): void {
		$this->configureKey();

		IndexNow::enqueue( 'https://example.test/product/sks/' );
		IndexNow::enqueue( 'https://example.test/product/mosin/' );

		$this->assertCount( 2, IndexNow::queue() );
		$this->assertSame(
			array( Store::OPTION ),
			array_keys( $GLOBALS['__ffl_test_options'] ),
			'only the settings option, which the key was written to'
		);
	}

	public function test_enqueue_persists_and_dedupes_across_calls(): void {
		$this->configureKey();

		IndexNow::enqueue( 'https://example.test/product/sks/' );
		IndexNow::enqueue( 'https://example.test/product/sks/' );
		IndexNow::enqueue( 'https://example.test/product/mosin/' );

		$this->assertSame(
			array( 'https://example.test/product/sks/', 'https://example.test/product/mosin/' ),
			IndexNow::queue()
		);
	}

	/**
	 * THE INERTNESS TEST. With no key the module writes nothing at all — not
	 * even an empty queue option. A store that never configures IndexNow must
	 * be byte-identical to one running without this code.
	 */
	public function test_without_a_key_nothing_is_queued_and_nothing_is_sent(): void {
		IndexNow::enqueue( 'https://example.test/product/sks/' );

		$this->assertSame( array(), IndexNow::queue() );
		$this->assertSame( array(), $GLOBALS['__ffl_test_options'], 'no options written at all' );

		IndexNow::flush();
		$this->assertSame( array(), HttpRecorder::$calls, 'no key, no request' );
	}

	// ─── which changes are worth submitting ─────────────────────────────────

	public function test_transitions_worth_submitting(): void {
		// Newly published, and re-published edits.
		$this->assertTrue( IndexNow::should_submit_transition( 'publish', 'draft', 'product' ) );
		$this->assertTrue( IndexNow::should_submit_transition( 'publish', 'publish', 'page' ) );
		$this->assertTrue( IndexNow::should_submit_transition( 'publish', 'new', 'post' ) );
		// Leaving publish matters too: the URL is now a 404/redirect.
		$this->assertTrue( IndexNow::should_submit_transition( 'trash', 'publish', 'product' ) );
		$this->assertTrue( IndexNow::should_submit_transition( 'draft', 'publish', 'page' ) );
	}

	public function test_transitions_not_worth_submitting(): void {
		// Never public in the first place.
		$this->assertFalse( IndexNow::should_submit_transition( 'draft', 'auto-draft', 'post' ) );
		$this->assertFalse( IndexNow::should_submit_transition( 'trash', 'draft', 'page' ) );
		// Post types with no public URL worth pinging.
		$this->assertFalse( IndexNow::should_submit_transition( 'publish', 'draft', 'revision' ) );
		$this->assertFalse( IndexNow::should_submit_transition( 'publish', 'draft', 'shop_order' ) );
		$this->assertFalse( IndexNow::should_submit_transition( 'inherit', 'publish', 'attachment' ) );
	}

	// ─── submission ─────────────────────────────────────────────────────────

	public function test_payload_shape(): void {
		$payload = IndexNow::payload(
			'example.com',
			'abcdef0123456789abcdef0123456789',
			'https://example.com/abcdef0123456789abcdef0123456789.txt',
			array( 'https://example.com/product/sks/' )
		);

		$this->assertSame( 'example.com', $payload['host'] );
		$this->assertSame( 'abcdef0123456789abcdef0123456789', $payload['key'] );
		$this->assertSame(
			'https://example.com/abcdef0123456789abcdef0123456789.txt',
			$payload['keyLocation']
		);
		$this->assertSame( array( 'https://example.com/product/sks/' ), $payload['urlList'] );
		$this->assertTrue( array_is_list( $payload['urlList'] ), 'urlList must serialise as a JSON array' );
	}

	/**
	 * A dev copy of the store must never ping a public API with URLs nobody can
	 * fetch. This is the guard that lets the module stay switched on in
	 * osa-local without reaching the internet.
	 */
	public function test_only_publicly_resolvable_hosts_are_submitted(): void {
		$this->assertTrue( IndexNow::is_submittable_host( 'example.com' ) );
		$this->assertFalse( IndexNow::is_submittable_host( 'localhost' ) );
		$this->assertFalse( IndexNow::is_submittable_host( 'example.test' ) );
		$this->assertFalse( IndexNow::is_submittable_host( 'shop.local' ) );
		$this->assertFalse( IndexNow::is_submittable_host( '127.0.0.1' ) );
		$this->assertFalse( IndexNow::is_submittable_host( '' ) );
	}

	/**
	 * MAJOR-1. `shutdown` runs BEFORE the PHP worker is released — WordPress
	 * never calls fastcgi_finish_request() — so a blocking POST here holds the
	 * connection open for up to the timeout. The hook that feeds this queue
	 * includes `woocommerce_product_set_stock_status`, which fires inside
	 * checkout when stock is reduced; a slow IndexNow endpoint would have been
	 * paid for by the request placing the order.
	 */
	public function test_the_automatic_path_does_not_block_the_request(): void {
		$key = $this->configureKey();
		$GLOBALS['__ffl_test_home'] = 'https://example.com';

		IndexNow::enqueue( 'https://example.com/product/sks/' );
		IndexNow::flush();

		$this->assertFalse( HttpRecorder::$calls[0]['args']['blocking'] );
		$this->assertSame( 'sent', IndexNow::log()[0]['status'], 'fire-and-forget knows only that it went out' );
	}

	/** The operator running it by hand is waiting for an answer, so that path blocks. */
	public function test_the_manual_path_blocks_and_reports_the_code(): void {
		$key = $this->configureKey();
		$GLOBALS['__ffl_test_home'] = 'https://example.com';
		HttpRecorder::stub( IndexNow::ENDPOINT, 202, '' );

		$result = IndexNow::submit( array( 'https://example.com/' ), $key, true );

		$this->assertTrue( HttpRecorder::$calls[0]['args']['blocking'] );
		$this->assertSame( 'ok', $result['status'] );
		$this->assertSame( 202, $result['code'] );
	}

	public function test_flush_sends_one_request_and_empties_the_queue(): void {
		$key = $this->configureKey();
		$GLOBALS['__ffl_test_home'] = 'https://example.com';

		IndexNow::enqueue( 'https://example.com/product/sks/' );
		IndexNow::enqueue( 'https://example.com/product/mosin/' );

		IndexNow::flush();

		$this->assertCount( 1, HttpRecorder::$calls, 'one batch, one POST' );
		$call = HttpRecorder::$calls[0];
		$this->assertSame( 'POST', $call['method'] );
		$this->assertSame( IndexNow::ENDPOINT, $call['url'] );

		$body = json_decode( $call['args']['body'], true );
		$this->assertSame( $key, $body['key'] );
		$this->assertCount( 2, $body['urlList'] );

		$this->assertSame( array(), IndexNow::queue(), 'the batch is not resubmitted' );

		HttpRecorder::reset();
		IndexNow::flush();
		$this->assertSame( array(), HttpRecorder::$calls, 'an empty queue sends nothing' );
	}

	public function test_a_failed_manual_submission_is_logged_with_its_http_code(): void {
		$key = $this->configureKey();
		$GLOBALS['__ffl_test_home'] = 'https://example.com';
		HttpRecorder::stub( IndexNow::ENDPOINT, 422, 'Unprocessable' );

		IndexNow::submit( array( 'https://example.com/product/sks/' ), $key, true );

		$log = IndexNow::log();
		$this->assertCount( 1, $log );
		$this->assertSame( 422, $log[0]['code'] );
		$this->assertSame( 1, $log[0]['count'] );
		$this->assertNotSame( 'ok', $log[0]['status'] );
	}

	public function test_log_keeps_only_the_most_recent_entries_newest_first(): void {
		$log = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$log = IndexNow::log_entry( $log, 'ok', 200, $i, '2026-08-26T00:00:00Z' );
		}

		$this->assertCount( IndexNow::LOG_MAX, $log );
		$this->assertSame( 25, $log[0]['count'], 'newest first' );
		$this->assertSame( 25 - IndexNow::LOG_MAX + 1, $log[ IndexNow::LOG_MAX - 1 ]['count'] );
	}

	// ─── what the CLI will accept (MINOR-5) ─────────────────────────────────

	/**
	 * IndexNow 422s the WHOLE batch if one URL is off-host, and submit() never
	 * retries — so a single mistyped URL would silently take every correct URL
	 * in the batch with it.
	 */
	public function test_only_absolute_urls_on_this_site_are_submittable(): void {
		$kept = IndexNow::same_host_urls(
			array(
				'https://example.com/product/sks/',
				'http://example.com/journal/',
				'https://EXAMPLE.COM/about/',
				'https://other-store.com/product/sks/',
				'/product/sks/',
				'product/sks/',
				'ftp://example.com/x',
				'',
			),
			'https://example.com/'
		);

		$this->assertSame(
			array(
				'https://example.com/product/sks/',
				'http://example.com/journal/',
				'https://EXAMPLE.COM/about/',
			),
			$kept
		);
	}

	// ─── which URL actually gets announced (MAJOR-2) ────────────────────────
	//
	// The reviewer's finding was that these three entry points — the ones that
	// decide WHAT URL is submitted — had no tests at all, only the pure
	// predicate behind them. Both halves of MAJOR-2 lived in exactly that gap.

	/**
	 * MAJOR-2(b). MEASURED, not assumed (WP 6.x + WC 10.9.4 on osa-local): by
	 * the time transition_post_status fires for a trashing, WordPress has
	 * ALREADY renamed post_name to `…__trashed` in the database and stashed the
	 * original in `_wp_desired_post_slug`. So the permalink at that moment is a
	 * URL that has never been public, while the URL that has just become a 404 —
	 * the one that actually needs re-crawling — is never announced at all.
	 *
	 * Flipping post_status back to publish is NOT sufficient on its own: the
	 * clone still carries the trashed slug. The first version of this fix did
	 * exactly that, and shipped `/product/russian-sks-45__trashed/` to the batch
	 * on osa-local while this suite was green — because the stub keyed
	 * permalinks on status alone. It now keys on status AND slug, so a fix that
	 * only flips the status fails here.
	 */
	public function test_trashing_announces_the_url_that_was_public(): void {
		$this->configureKey();
		$GLOBALS['osa_bc']['permalinks'] = array(
			'publish:russian-sks-45'          => 'https://example.test/product/russian-sks-45/',
			'trash:russian-sks-45__trashed'   => 'https://example.test/product/russian-sks-45__trashed/',
			'publish:russian-sks-45__trashed' => 'https://example.test/product/russian-sks-45__trashed/',
		);
		// What WordPress stashes when it renames the slug.
		$GLOBALS['ffl_test_post_meta'][412]['_wp_desired_post_slug'] = 'russian-sks-45';

		IndexNow::on_transition_post_status(
			'trash',
			'publish',
			new WP_Post( 412, 'product', 'trash', 'russian-sks-45__trashed' )
		);

		$this->assertSame( array( 'https://example.test/product/russian-sks-45/' ), IndexNow::queue() );
	}

	/** No stashed slug (an older trash row): strip the suffix instead. */
	public function test_the_trashed_suffix_is_stripped_without_the_stashed_slug(): void {
		$this->configureKey();
		$GLOBALS['osa_bc']['permalinks'] = array(
			'publish:russian-sks-45'          => 'https://example.test/product/russian-sks-45/',
			'publish:russian-sks-45__trashed' => 'https://example.test/product/russian-sks-45__trashed/',
		);

		IndexNow::on_transition_post_status(
			'trash',
			'publish',
			new WP_Post( 412, 'product', 'trash', 'russian-sks-45__trashed' )
		);

		$this->assertSame( array( 'https://example.test/product/russian-sks-45/' ), IndexNow::queue() );
	}

	/** Unpublishing to draft keeps the slug; only the status degrades the permalink. */
	public function test_unpublishing_to_draft_announces_the_public_url(): void {
		$this->configureKey();
		$GLOBALS['osa_bc']['permalinks'] = array(
			'publish:russian-sks-45' => 'https://example.test/product/russian-sks-45/',
			'draft:russian-sks-45'   => 'https://example.test/?p=412',
		);

		IndexNow::on_transition_post_status(
			'draft',
			'publish',
			new WP_Post( 412, 'product', 'draft', 'russian-sks-45' )
		);

		$this->assertSame( array( 'https://example.test/product/russian-sks-45/' ), IndexNow::queue() );
	}

	/** The slug recovery itself, without the WordPress plumbing around it. */
	public function test_published_post_name_recovery(): void {
		$this->assertSame( 'sks', IndexNow::published_post_name( 'sks__trashed', 'sks' ) );
		$this->assertSame( 'sks', IndexNow::published_post_name( 'sks__trashed', '' ) );
		$this->assertSame( 'sks', IndexNow::published_post_name( 'sks', '' ) );
		$this->assertSame( 'sks', IndexNow::published_post_name( 'sks', 'other' ), 'an untrashed name is left alone' );
		$this->assertSame( 'a__trashed-b', IndexNow::published_post_name( 'a__trashed-b', '' ), 'only a SUFFIX counts' );
	}

	public function test_publishing_announces_the_live_permalink(): void {
		$this->configureKey();
		// Once published, the bare-id lookup IS the live permalink, which is why
		// the publish path may simply ask for it by id.
		$GLOBALS['osa_bc']['permalinks'] = array( 412 => 'https://example.test/product/russian-sks-45/' );

		IndexNow::on_transition_post_status( 'publish', 'draft', new WP_Post( 412, 'product', 'publish', 'russian-sks-45' ) );

		$this->assertSame( array( 'https://example.test/product/russian-sks-45/' ), IndexNow::queue() );
	}

	public function test_a_transition_that_was_never_public_announces_nothing(): void {
		$this->configureKey();
		$GLOBALS['osa_bc']['permalinks'] = array( 412 => 'https://example.test/?p=412' );

		IndexNow::on_transition_post_status( 'draft', 'auto-draft', new WP_Post( 412, 'product', 'draft', 'russian-sks-45' ) );

		$this->assertSame( array(), IndexNow::queue() );
	}

	/**
	 * MAJOR-2(a). `woocommerce_product_set_stock_status` fires from
	 * handle_updated_props() without consulting post_status, so a DRAFT product
	 * whose stock changes reached this hook — and a draft's get_permalink() is
	 * `?p=123`, which would have been submitted to Bing as a real URL.
	 *
	 * Its sibling on_update_product() had the guard from the start; that
	 * asymmetry is exactly why both now call the same one.
	 */
	public function test_a_draft_products_stock_change_announces_nothing(): void {
		$this->configureKey();
		$GLOBALS['osa_bc']['post_statuses'] = array( 412 => 'draft' );
		$GLOBALS['osa_bc']['permalinks']    = array( 412 => 'https://example.test/?p=412' );

		IndexNow::on_stock_status( 412, 'outofstock' );
		IndexNow::on_update_product( 412 );

		$this->assertSame( array(), IndexNow::queue() );
	}

	public function test_a_published_products_stock_change_is_announced(): void {
		$this->configureKey();
		$GLOBALS['osa_bc']['post_statuses'] = array( 412 => 'publish' );
		$GLOBALS['osa_bc']['permalinks']    = array( 412 => 'https://example.test/product/russian-sks-45/' );

		IndexNow::on_stock_status( 412, 'outofstock' );

		$this->assertSame( array( 'https://example.test/product/russian-sks-45/' ), IndexNow::queue() );
	}

	/** Both product entry points consult the same guard, so they cannot drift again. */
	public function test_both_product_hooks_agree_on_what_is_public(): void {
		$this->configureKey();
		$GLOBALS['osa_bc']['permalinks'] = array( 412 => 'https://example.test/product/russian-sks-45/' );

		foreach ( array( 'draft', 'pending', 'private', 'trash' ) as $status ) {
			$GLOBALS['osa_bc']['post_statuses'] = array( 412 => $status );
			IndexNow::reset_batch();

			IndexNow::on_stock_status( 412, 'outofstock' );
			$stock = IndexNow::queue();
			IndexNow::reset_batch();

			IndexNow::on_update_product( 412 );
			$update = IndexNow::queue();

			$this->assertSame( $update, $stock, "status {$status}" );
			$this->assertSame( array(), $stock, "status {$status} is not public" );
		}
	}

	// ─── wiring ─────────────────────────────────────────────────────────────

	public function test_register_wires_the_endpoint_and_the_change_hooks(): void {
		ffl_test_reset_hooks();
		IndexNow::register();

		$this->assertNotNull( ffl_test_hook( 'template_redirect', 'maybe_serve_key' ) );

		$transition = ffl_test_hook( 'transition_post_status', 'on_transition_post_status' );
		$this->assertNotNull( $transition );
		$this->assertSame( 3, $transition['accepted_args'] );

		$this->assertNotNull( ffl_test_hook( 'woocommerce_product_set_stock_status', 'on_stock_status' ) );
		$this->assertNotNull( ffl_test_hook( 'woocommerce_update_product', 'on_update_product' ) );

		ffl_test_reset_hooks();
	}
}
