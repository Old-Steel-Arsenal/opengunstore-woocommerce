<?php
/**
 * BUG-R2-2 — the C&R licence-copy card must not contradict the screen it is on.
 *
 * `render_ffl_copy()` answers one question for staff: "do we have this order's
 * licence copy?" It answered it by searching the STAFF ARCHIVE only — one file per
 * licence number (`ffl_<number>.ext`), deliberately reused across every order to
 * that dealer. A customer's checkout upload lands somewhere else: the order's own
 * `ffl_core_uploaded_documents`, named `cr_license_<uuid>.ext`.
 *
 * On a dealer order that separation is CORRECT and these tests pin it in place: the
 * signed FFL copy is a document the dealer signs and returns, not the customer's
 * attachment. On a C&R order the two are the same piece of paper — the collector's
 * own Type 03 licence — so the card printed "No signed copy on file" in red while
 * the licence sat downloadable a few inches below in Customer Documents.
 *
 * Why this is weighted as compliance and not cosmetics: a Type 03 cannot be
 * verified automatically (ATF's dealer file does not list collectors), so the whole
 * C&R lane rests on a human reading that upload. A card claiming it is missing
 * attacks precisely that step.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use FflCore\OrderMeta;
use FflCore\OrderScreen;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'FFL_CORE_VERSION' ) ) { define( 'FFL_CORE_VERSION', 'test' ); }

require_once __DIR__ . '/../HookStubs.php';
require_once __DIR__ . '/../WcStubs.php';
require_once __DIR__ . '/../../opengunstore/includes/class-api-client.php';
require_once __DIR__ . '/../../opengunstore/includes/class-product-meta.php';
require_once __DIR__ . '/../../opengunstore/includes/class-cart-classifier.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states-guard.php';
require_once __DIR__ . '/../../opengunstore/includes/class-shipping-override.php';
require_once __DIR__ . '/../../opengunstore/includes/class-document-storage.php';
require_once __DIR__ . '/../../opengunstore/includes/class-order-meta.php';
require_once __DIR__ . '/../../opengunstore/includes/class-serials.php';
require_once __DIR__ . '/../../opengunstore/public/class-ajax-handler.php';
require_once __DIR__ . '/../../opengunstore/admin/class-order-screen.php';

final class OrderScreenCrCopyCardTest extends TestCase {

	private const CR_NUMBER     = '1-23-456-03-7C-89012';
	private const DEALER_NUMBER = '1-22-061-01-00-12345';

	/** Files this test created in the (otherwise absent) archive dir. */
	private array $made = array();

	protected function tearDown(): void {
		foreach ( $this->made as $path ) {
			if ( is_file( $path ) ) {
				@unlink( $path );
			}
		}
		$this->made = array();
		parent::tearDown();
	}

	private function order( bool $is_cr, string $license, array $docs = array() ): \WC_Order {
		$order = new \WC_Order();
		$order->update_meta_data( OrderMeta::KEY_LICENSE, $license );
		$order->update_meta_data( OrderMeta::KEY_IS_CR, $is_cr ? 'yes' : 'no' );
		if ( $docs ) {
			$order->update_meta_data( 'ffl_core_uploaded_documents', $docs );
		}
		return $order;
	}

	private function doc( string $doc_type, string $filename, int $size = 2048 ): array {
		return array(
			'id'       => 'uuid-' . $filename,
			'doc_type' => $doc_type,
			'filename' => $filename,
			'mime'     => 'application/pdf',
			'size'     => $size,
		);
	}

	/** Render the card and return its HTML. */
	private function render( \WC_Order $order ): string {
		$screen = new OrderScreen();
		// No setAccessible(): a no-op since PHP 8.1 and deprecated in 8.5, and the
		// suite runs with deprecations surfaced.
		$method = new \ReflectionMethod( OrderScreen::class, 'render_ffl_copy' );
		ob_start();
		$method->invoke( $screen, $order );
		return (string) ob_get_clean();
	}

	/** Put a real file where the STAFF ARCHIVE looks for this licence. */
	private function seed_archive( string $license ): void {
		$store = new \FflCore\DocumentStorage();
		$dir   = $store->dir();
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}
		$path = rtrim( $dir, '/' ) . '/ffl_' . str_replace( '-', '', $license ) . '.pdf';
		file_put_contents( $path, '%PDF-1.4 test' );
		$this->made[] = $path;
	}

	// -------------------------------------------------------------- the fix

	public function test_a_cr_order_shows_the_customer_uploaded_license(): void {
		$html = $this->render(
			$this->order( true, self::CR_NUMBER, array( $this->doc( 'cr_license', 'cr_license_abc.pdf' ) ) )
		);
		$this->assertStringNotContainsString(
			'No license copy',
			$html,
			'THE bug: the licence is attached to this very order, so the card must not claim it is missing'
		);
		$this->assertStringContainsString( 'License attached at checkout', $html );
		$this->assertStringContainsString( 'cr_license_abc.pdf', $html, 'the download link must point at that file' );
		$this->assertStringContainsString( '>Download</a>', $html );
	}

	public function test_the_card_tells_staff_what_to_verify_against_it(): void {
		/* The whole lane rests on this manual check, so the card is the right place
		   to name it — a Type 03 cannot be verified automatically. */
		$html = $this->render(
			$this->order( true, self::CR_NUMBER, array( $this->doc( 'cr_license', 'cr_license_abc.pdf' ) ) )
		);
		foreach ( array( 'license number', 'expiry', 'premises address' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html );
		}
	}

	public function test_the_newest_upload_is_the_one_shown(): void {
		/* A customer who attached a corrected licence after a first attempt: staff
		   must verify against the LATER file, not the superseded one. */
		$html = $this->render(
			$this->order(
				true,
				self::CR_NUMBER,
				array(
					$this->doc( 'cr_license', 'cr_license_first.pdf' ),
					$this->doc( 'cr_license', 'cr_license_second.pdf' ),
				)
			)
		);
		$this->assertStringContainsString( 'cr_license_second.pdf', $html );
		$this->assertStringNotContainsString( 'cr_license_first.pdf', $html );
	}

	// ------------------------------------------------- boundaries that must hold

	public function test_a_dealer_order_is_not_touched_by_the_fallback(): void {
		/* NEGATIVE CONTROL, and the reason the fallback is gated on is_cr at all. On a
		   dealer order the "signed FFL copy" is a document the DEALER signs and
		   returns — genuinely not whatever the customer attached. Presenting a
		   customer file as that copy would launder a missing dealer document. */
		$html = $this->render(
			$this->order( false, self::DEALER_NUMBER, array( $this->doc( 'cr_license', 'cr_license_abc.pdf' ) ) )
		);
		$this->assertStringContainsString( 'No signed copy', $html );
		$this->assertStringNotContainsString( 'cr_license_abc.pdf', $html );
	}

	public function test_a_cr_order_with_no_upload_still_warns(): void {
		/* The red warning is CORRECT when there really is nothing — the fix must not
		   silence it, only stop it lying. */
		$html = $this->render( $this->order( true, self::CR_NUMBER ) );
		$this->assertStringContainsString( 'ffl-panel__missing', $html );
		$this->assertStringContainsString( 'No license copy', $html );
	}

	public function test_an_unrelated_customer_document_is_not_mistaken_for_the_license(): void {
		/* Real shape from prod order #4201: the customer attached files under doc_type
		   "other". Those are not a licence, and treating any attachment as one would
		   tell staff a licence is on hand when none is. */
		$html = $this->render(
			$this->order( true, self::CR_NUMBER, array( $this->doc( 'other', 'other_abc.pdf' ) ) )
		);
		$this->assertStringContainsString( 'No license copy', $html );
		$this->assertStringNotContainsString( 'other_abc.pdf', $html );
	}

	public function test_the_staff_archive_still_wins_when_it_has_the_copy(): void {
		/* The archive is the reusable, staff-curated copy; when it exists it stays the
		   answer, and the Replace affordance with it. */
		$this->seed_archive( self::CR_NUMBER );
		$html = $this->render(
			$this->order( true, self::CR_NUMBER, array( $this->doc( 'cr_license', 'cr_license_abc.pdf' ) ) )
		);
		$this->assertStringContainsString( 'License copy on file', $html );
		$this->assertStringContainsString( 'ffl_123456037C89012.pdf', $html, 'the download link points at the archive file' );
		$this->assertStringContainsString( '>Replace</button>', $html );
		$this->assertStringNotContainsString( 'No license copy', $html );
		$this->assertStringNotContainsString( 'License attached at checkout', $html );
	}

	public function test_the_archive_upload_box_stays_available_on_the_fallback(): void {
		/* Nothing is in the archive yet, so archiving the customer's copy for reuse is
		   still a real action — the fix must not hide the form the way an
		   already-archived copy does. */
		$html = $this->render(
			$this->order( true, self::CR_NUMBER, array( $this->doc( 'cr_license', 'cr_license_abc.pdf' ) ) )
		);
		$this->assertStringContainsString( 'ffl-core-copy-upload', $html );
		$this->assertStringContainsString( '>Upload</button>', $html );
		$this->assertStringNotContainsString( 'display:none;', $html );
	}

	public function test_no_card_at_all_without_a_license(): void {
		$this->assertSame( '', $this->render( $this->order( true, '' ) ) );
	}
}
