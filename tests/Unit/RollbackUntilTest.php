<?php
/**
 * The until window reaches roll backs from WP-CLI and the abilities.
 *
 * @package ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use AryanX\Axle\ActivityLogWithUndo\Abilities;
use AryanX\Axle\ActivityLogWithUndo\Cli\Command;
use AryanX\Axle\ActivityLogWithUndo\Recorders\Registry;
use AryanX\Axle\ActivityLogWithUndo\Retention;
use AryanX\Axle\ActivityLogWithUndo\Rollback;
use AryanX\Axle\ActivityLogWithUndo\Settings;
use AryanX\Axle\ActivityLogWithUndo\Undoer;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/wp-cli.php';

final class RollbackUntilTest extends LogTestCase {

	private $seen = array();

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::reset();
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		$this->seen = array();
		$this->store->shouldReceive( 'find' )->andReturnUsing(
			function ( array $args ) {
				$this->seen = $args;
				return array(
					'entries' => array(),
					'total'   => 0,
				);
			}
		);
	}

	protected function tearDown(): void {
		\WP_CLI::reset();
		parent::tearDown();
	}

	private function rollback(): array {
		$registry = new Registry( array(), new Settings() );
		$undoer   = new Undoer( $this->store, $this->logger(), $registry );
		return array( new Rollback( $this->store, $this->logger(), $undoer, $registry ), $registry, $undoer );
	}

	public function test_the_cli_passes_until_to_the_plan(): void {
		list( $rollback, $registry, $undoer ) = $this->rollback();
		$command                              = new Command( $this->store, $registry, $undoer, new Retention( $this->store, new Settings(), $rollback ), new Settings(), new Abilities( $this->store, $registry, $undoer, $rollback ), null, $rollback );

		try {
			$command->rollback(
				array(),
				array(
					'to'      => '2026-01-01 12:00',
					'until'   => '2026-01-01 13:00',
					'dry-run' => true,
				)
			);
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		$this->assertSame( '2026-01-01 13:00:00', $this->seen['until'] );
	}

	public function test_the_abilities_pass_until_to_the_plan(): void {
		list( $rollback, $registry, $undoer ) = $this->rollback();
		$abilities                            = new Abilities( $this->store, $registry, $undoer, $rollback );

		$abilities->preview_rollback(
			array(
				'to'    => '2026-01-01 12:00',
				'until' => '2026-01-01 14:00',
			)
		);
		$this->assertSame( '2026-01-01 14:00:00', $this->seen['until'] );

		$this->seen = array();
		$abilities->run_rollback(
			array(
				'to'    => '2026-01-01 12:00',
				'until' => '2026-01-01 15:00',
			)
		);
		$this->assertSame( '2026-01-01 15:00:00', $this->seen['until'] );
	}
}
