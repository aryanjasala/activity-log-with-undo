<?php
/**
 * Nothing writes after uninstall in the same request.
 *
 * @package ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use Brain\Monkey;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * `wp plugin uninstall --deactivate` runs uninstall.php with the plugin loaded.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class UninstallInProgressTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_nothing_is_written_once_uninstall_has_run(): void {
		define( 'ACTIVITY_LOG_WITH_UNDO_UNINSTALLED', true );

		$settings = new \AryanX\Axle\ActivityLogWithUndo\Settings();
		$logger   = new \AryanX\Axle\ActivityLogWithUndo\Logger( \Mockery::mock( \AryanX\Axle\ActivityLogWithUndo\Store::class ), $settings, new \AryanX\Axle\ActivityLogWithUndo\Context( $settings ) );
		$this->assertSame( 0, $logger->log( array( 'event' => 'plugin_deleted' ) ) );
	}
}
