<?php
/**
 * Tests for `alerts add` with a name nothing logs.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use AryanX\Axle\ActivityLogWithUndo\Alerts\Alerts;
use AryanX\Axle\ActivityLogWithUndo\Alerts\Delivery;
use AryanX\Axle\ActivityLogWithUndo\Alerts\Matcher;
use AryanX\Axle\ActivityLogWithUndo\Alerts\Message;
use AryanX\Axle\ActivityLogWithUndo\Alerts\Rules;
use AryanX\Axle\ActivityLogWithUndo\Cli\AlertsCommand;
use AryanX\Axle\ActivityLogWithUndo\Recorders\Registry;

final class AlertsUnknownNameTest extends LogTestCase {

	public function test_adding_a_rule_for_an_event_nothing_logs_fails(): void {
		\WP_CLI::reset();
		$settings = new \AryanX\Axle\ActivityLogWithUndo\Settings();
		$registry = new Registry( array( new FakeRecorder( 'plugins' ) ), $settings );
		$rules    = new Rules();
		$alerts   = new Alerts( $this->store, $settings, $rules, new Matcher( $settings ), new Message( $registry ), new Delivery() );

		try {
			( new AlertsCommand( $rules, $alerts, $registry ) )->add( array( 'Typo' ), array( 'events' => 'post.updated' ) );
			$this->fail( 'The rule was added.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'Unknown events: post.updated.', $e->getMessage() );
		}

		$this->assertSame( array(), $rules->all() );
	}
}
