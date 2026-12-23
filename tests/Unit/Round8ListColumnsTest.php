<?php
/**
 * The log list is read without the two states until something asks for one.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use AryanX\Axle\ActivityLogWithUndo\Store;
use Brain\Monkey\Functions;

/**
 * Round 8, issue 174 (B6).
 */
final class Round8ListColumnsTest extends LogTestCase {

	public function test_the_list_query_leaves_the_states_out_and_reads_a_page_of_them_once(): void {
		global $wpdb;

		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_get_last_changed' )->justReturn( '1' );

		$wpdb = new class() {
			/**
			 * Prefix.
			 *
			 * @var string
			 */
			public $prefix = 'wp_';

			/**
			 * Queries run.
			 *
			 * @var string[]
			 */
			public $queries = array();

			public function prepare( $query ) {
				return $query;
			}

			public function get_var() {
				return '2';
			}

			public function get_results( $query ) {
				$this->queries[] = $query;
				if ( false !== strpos( $query, 'before_state' ) && false !== strpos( $query, ' IN (' ) ) {
					return array(
						array(
							'id'           => '2',
							'before_state' => '"old"',
							'after_state'  => '"new"',
						),
						array(
							'id'           => '1',
							'before_state' => null,
							'after_state'  => null,
						),
					);
				}
				return array( array( 'id' => '2' ), array( 'id' => '1' ) );
			}
		};

		$entries = ( new Store() )->find()['entries'];

		$this->assertStringNotContainsString( '*', $wpdb->queries[0] );
		$this->assertStringNotContainsString( '_state', $wpdb->queries[0] );
		$this->assertCount( 1, $wpdb->queries );

		$this->assertSame( '"old"', $entries[0]->before );
		$this->assertSame( '"new"', $entries[0]->after );
		$this->assertNull( $entries[1]->before );
		$this->assertCount( 2, $wpdb->queries );
	}
}
