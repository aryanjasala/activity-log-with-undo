<?php
/**
 * Tests for the notices that wait for the next screen.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use AryanX\Axle\ActivityLogWithUndo\Admin\Notices;
use Brain\Monkey\Functions;

final class NoticesTest extends TestCase {

	/**
	 * User meta rows, in order.
	 *
	 * @var array
	 */
	private $meta = array();

	protected function setUp(): void {
		parent::setUp();

		$this->meta = array();
		Functions\when( 'get_current_user_id' )->justReturn( 4 );
		Functions\when( 'add_user_meta' )->alias(
			function ( $user, $key, $value ) {
				$this->meta[] = $value;
				return true;
			}
		);
		Functions\when( 'get_user_meta' )->alias(
			function () {
				return $this->meta;
			}
		);
		Functions\when( 'delete_user_meta' )->alias(
			function () {
				$this->meta = array();
				return true;
			}
		);
		Functions\when( 'esc_url' )->returnArg();
	}

	public function test_two_notices_added_in_the_same_second_are_both_kept_and_shown_once(): void {
		Notices::add( 'success', 'Undid 1 change.' );
		Notices::add( 'warning', 'Changed again since.' );

		ob_start();
		Notices::render();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Undid 1 change.', $html );
		$this->assertStringContainsString( 'Changed again since.', $html );
		$this->assertStringContainsString( 'is-dismissible', $html );

		ob_start();
		Notices::render();
		$this->assertSame( '', ob_get_clean(), 'A notice is shown once.' );
	}

	public function test_an_old_notice_is_dropped(): void {
		$this->meta[] = array( 'type' => 'info', 'message' => 'Stale', 'link' => null, 'time' => time() - HOUR_IN_SECONDS );

		ob_start();
		Notices::render();

		$this->assertSame( '', ob_get_clean() );
	}
}
