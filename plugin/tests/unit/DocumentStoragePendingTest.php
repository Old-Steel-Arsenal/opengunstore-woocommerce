<?php
/**
 * Uploaded documents wait in a side directory until an order takes them, and
 * the ones no order took are deleted. Also: which stored FFL copy is "the" copy.
 */
declare( strict_types=1 );

use FflCore\DocumentStorage;
use PHPUnit\Framework\TestCase;

final class DocumentStoragePendingTest extends TestCase {

	private string $base = '';

	protected function setUp(): void {
		// bootstrap.php's wp_upload_dir() names this directory and other tests
		// rely on it not existing, so it lives only for the length of one test.
		$this->base = wp_upload_dir()['basedir'];
		mkdir( $this->base . '/' . DocumentStorage::SUBDIR . '/' . DocumentStorage::PENDING_SUBDIR, 0777, true );
	}

	protected function tearDown(): void {
		$all = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->base, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $all as $entry ) {
			$entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
		}
		rmdir( $this->base );
	}

	private function put( string $relative, int $age = 0 ): string {
		$path = $this->base . '/' . DocumentStorage::SUBDIR . '/' . $relative;
		file_put_contents( $path, 'x' );
		touch( $path, time() - $age );
		return $path;
	}

	public function test_only_uploads_nobody_took_in_time_are_deleted(): void {
		$old   = $this->put( 'pending/id_aaaaaaaaaaaaaaaa.pdf', 8 * DAY_IN_SECONDS );
		$fresh = $this->put( 'pending/id_bbbbbbbbbbbbbbbb.pdf', DAY_IN_SECONDS );
		$kept  = $this->put( 'id_cccccccccccccccc.pdf', 400 * DAY_IN_SECONDS );

		DocumentStorage::purge_pending_daily();

		$this->assertFileDoesNotExist( $old );
		$this->assertFileExists( $fresh );
		$this->assertFileExists( $kept, 'A document an order holds is never aged out.' );
	}

	public function test_an_order_takes_its_uploads_out_of_the_waiting_dir(): void {
		$mine   = $this->put( 'pending/id_aaaaaaaaaaaaaaaa.pdf', 8 * DAY_IN_SECONDS );
		$legacy = $this->put( 'ccw_dddddddddddddddd.png' );
		$storage = new DocumentStorage();

		$kept = $storage->keep(
			array(
				array( 'filename' => 'id_eeeeeeeeeeeeeeee.pdf' ),
				array( 'filename' => 'id_aaaaaaaaaaaaaaaa.pdf' ),
				array( 'filename' => 'ccw_dddddddddddddddd.png' ),
				array( 'filename' => '../../wp-config.php' ),
				'not a record',
			)
		);

		// The upload that was dropped before checkout finished is not on the order.
		$this->assertSame( array( 'id_aaaaaaaaaaaaaaaa.pdf', 'ccw_dddddddddddddddd.png' ), array_column( $kept, 'filename' ) );
		$this->assertFileDoesNotExist( $mine );
		$this->assertFileExists( $storage->dir() . '/id_aaaaaaaaaaaaaaaa.pdf' );
		$this->assertFileExists( $legacy );

		DocumentStorage::purge_pending_daily();
		$this->assertFileExists( $storage->dir() . '/id_aaaaaaaaaaaaaaaa.pdf' );
	}

	public function test_the_waiting_dir_has_room_until_it_is_full(): void {
		$this->put( 'pending/id_aaaaaaaaaaaaaaaa.pdf' );
		$this->assertTrue( ( new DocumentStorage() )->pending_has_room() );
	}

	public function test_the_newest_ffl_copy_is_the_one_on_file_and_old_names_still_count(): void {
		$storage = new DocumentStorage();
		$license = '5-75-003-01-8C-00042';
		$this->assertNull( $storage->find_ffl_copy( $license ) );

		$this->put( 'ffl_57500301' . '8C00042.pdf', 3 * DAY_IN_SECONDS );
		$this->assertSame( 'ffl_575003018C00042.pdf', $storage->find_ffl_copy( $license )['filename'] );

		$this->put( 'ffl_575003018C00042_0123456789abcdef.png', DAY_IN_SECONDS );
		$this->assertSame( 'ffl_575003018C00042_0123456789abcdef.png', $storage->find_ffl_copy( $license )['filename'] );

		// Another license that starts with the same digits is not this one's copy.
		$this->put( 'ffl_575003018C000421.pdf' );
		$this->put( 'ffl_575003018C00042_evil.php' );
		$this->assertSame( 'ffl_575003018C00042_0123456789abcdef.png', $storage->find_ffl_copy( $license )['filename'] );
	}
}
