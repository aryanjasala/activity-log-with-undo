<?php
/**
 * Tests for `restore-point list --format=ids`.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use AryanX\Axle\ActivityLogWithUndo\Cli\RestorePointCommand;
use AryanX\Axle\ActivityLogWithUndo\RestorePoints;
use AryanX\Axle\ActivityLogWithUndo\Settings;

require_once dirname( __DIR__ ) . '/Stubs/wp-cli.php';

final class Round8PointIdsTest extends LogTestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::reset();
	}

	protected function tearDown(): void {
		\WP_CLI::reset();
		parent::tearDown();
	}

	public function test_ids_prints_the_ids_on_one_line(): void {
		$points = array(
			$this->entry(
				array(
					'recorder' => RestorePoints::RECORDER,
					'event'    => RestorePoints::EVENT,
				)
			),
			$this->entry(
				array(
					'recorder' => RestorePoints::RECORDER,
					'event'    => RestorePoints::EVENT,
				)
			),
		);
		$this->store->shouldReceive( 'find' )->andReturn(
			array(
				'entries' => $points,
				'total'   => 2,
			)
		);

		$command = new RestorePointCommand( new RestorePoints( $this->store, $this->logger(), new Settings() ) );
		$command->list_points( array(), array( 'format' => 'ids' ) );

		// WP-CLI's own ids format joins the rows themselves, which prints "Array Array".
		$this->assertSame( array(), \WP_CLI::$formatted );
		$this->assertSame( array( $points[0]->id . ' ' . $points[1]->id ), \WP_CLI::$lines );
	}
}
