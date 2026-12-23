<?php
/**
 * Tests for undoing a profile change that holds a backslash.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use AryanX\Axle\ActivityLogWithUndo\Recorders\UsersRecorder;
use Brain\Monkey\Functions;

final class Round8ProfileSlashTest extends LogTestCase {

	public function test_a_backslash_in_a_display_name_comes_back(): void {
		$saved = array();
		Functions\when( 'get_userdata' )->justReturn( new \WP_User( array( 'ID' => 5 ) ) );
		Functions\when( 'wp_slash' )->alias(
			static function ( $value ) {
				return array_map(
					static function ( $item ) {
						return is_string( $item ) ? addslashes( $item ) : $item;
					},
					$value
				);
			}
		);
		// Like WordPress, which unslashes the fields before it saves them.
		Functions\when( 'wp_update_user' )->alias(
			static function ( $data ) use ( &$saved ) {
				$saved = array_map(
					static function ( $item ) {
						return is_string( $item ) ? stripslashes( $item ) : $item;
					},
					$data
				);
				return 5;
			}
		);

		( new UsersRecorder( $this->logger() ) )->undo(
			$this->entry(
				array(
					'event'       => 'user_updated',
					'object_type' => 'user',
					'object_id'   => '5',
					'before'      => array( 'display_name' => 'Sam \\ Jo' ),
					'after'       => array( 'display_name' => 'Sam' ),
				)
			)
		);

		$this->assertSame( 'Sam \\ Jo', $saved['display_name'] );
	}
}
