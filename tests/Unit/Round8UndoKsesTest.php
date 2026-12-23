<?php
/**
 * Tests for undo with nobody signed in: the stored content must not be filtered.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use AryanX\Axle\ActivityLogWithUndo\Recorders\Registry;
use AryanX\Axle\ActivityLogWithUndo\Settings;
use AryanX\Axle\ActivityLogWithUndo\Undoer;
use Brain\Monkey\Functions;

final class Round8UndoKsesTest extends LogTestCase {

	/**
	 * Whether the content filters are on, as they are for a visitor or WP-CLI without --user.
	 *
	 * @var bool
	 */
	private $filtering = true;

	/**
	 * Whether they were on while the recorder saved.
	 *
	 * @var bool|null
	 */
	private $filtered_on_save;

	private function undo_as( int $user_id ): void {
		Functions\when( 'get_current_user_id' )->justReturn( $user_id );
		Functions\when( 'kses_remove_filters' )->alias(
			function () {
				$this->filtering = false;
			}
		);
		Functions\when( 'kses_init_filters' )->alias(
			function () {
				$this->filtering = true;
			}
		);
		add_filter( 'content_save_pre', 'wp_filter_post_kses' );

		$recorder          = new FakeRecorder();
		$recorder->current = 'new';
		$recorder->on_undo = function () {
			$this->filtered_on_save = $this->filtering;
		};
		$this->entry(
			array(
				'before' => 'old',
				'after'  => 'new',
			)
		);

		( new Undoer( $this->store, $this->logger(), new Registry( array( $recorder ), new Settings() ) ) )->undo( 1 );
	}

	public function test_with_nobody_signed_in_the_content_goes_back_unfiltered(): void {
		$this->undo_as( 0 );

		$this->assertFalse( $this->filtered_on_save );
		$this->assertTrue( $this->filtering, 'The filters are back afterwards.' );
	}

	public function test_a_signed_in_user_keeps_the_filters_wordpress_set(): void {
		$this->undo_as( 5 );

		$this->assertTrue( $this->filtered_on_save );
	}
}
