<?php
/**
 * Writing the log while sites are created and deleted.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use AryanX\Axle\ActivityLogWithUndo\Schema;
use Brain\Monkey\Functions;

final class MultisiteLogTest extends LogTestCase {

	private int $blog = 1;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_main_site_id' )->justReturn( 1 );
		Functions\when( 'is_main_site' )->alias( fn() => 1 === $this->blog );
		Functions\when( 'switch_to_blog' )->alias(
			function ( int $id ) {
				$this->blog = $id;
				return true;
			}
		);
		Functions\when( 'restore_current_blog' )->alias(
			function () {
				$this->blog = 7;
				return true;
			}
		);
	}

	private function installed( array $blogs ): void {
		Functions\when( 'get_option' )->alias(
			fn( $name, $fallback = false ) => Schema::VERSION_OPTION === $name && in_array( $this->blog, $blogs, true ) ? Schema::DB_VERSION : $fallback
		);
	}

	public function test_nothing_is_written_on_a_site_with_no_log_table_yet(): void {
		$this->blog = 7;
		$this->installed( array( 1 ) );
		$this->store->shouldReceive( 'insert' )->never();

		$this->assertSame( 0, $this->logger()->log( array( 'event' => 'option_added' ) ) );
	}

	public function test_a_network_entry_is_handled_on_the_main_site_from_start_to_end(): void {
		$this->blog = 7;
		$this->installed( array( 1 ) );
		$seen = array();
		$this->store->shouldReceive( 'size' )->andReturnUsing(
			function () use ( &$seen ) {
				$seen[] = $this->blog;
				return 0;
			}
		);

		$id = $this->logger()->log( array( 'event' => 'site_deleted', 'network' => true ) );

		$this->assertGreaterThan( 0, $id );
		$this->assertSame( array( 1 ), $seen );
		$this->assertSame( 7, $this->blog );
	}
}
