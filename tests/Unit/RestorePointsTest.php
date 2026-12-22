<?php
/**
 * Tests for restore points: setting one, the automatic ones, and rolling back to one.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use AryanX\Axle\ActivityLogWithUndo\Recorders\Registry;
use AryanX\Axle\ActivityLogWithUndo\Recorders\RestorePointsRecorder;
use AryanX\Axle\ActivityLogWithUndo\RestorePoints;
use AryanX\Axle\ActivityLogWithUndo\Rollback;
use AryanX\Axle\ActivityLogWithUndo\Settings;
use AryanX\Axle\ActivityLogWithUndo\Undoer;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

final class RestorePointsTest extends LogTestCase {

	/**
	 * Transients, keyed by name.
	 *
	 * @var array<string, mixed>
	 */
	private $transients = array();

	protected function setUp(): void {
		parent::setUp();

		$this->transients = array();
		Functions\when( 'get_transient' )->alias(
			function ( $key ) {
				return $this->transients[ $key ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_date' )->justReturn( '19 Dec 2026 10:00' );
	}

	private function points(): RestorePoints {
		return new RestorePoints( $this->store, $this->logger(), new Settings() );
	}

	public function test_a_named_point_is_one_entry_in_a_change_set_of_its_own_and_cannot_be_undone(): void {
		Actions\expectDone( 'activity_log_with_undo_restore_point_created' )->once()->with( 1, 'Before the redesign', false );

		$id = $this->points()->create( 'Before the redesign' );

		$this->assertSame( 1, $id );
		$row = $this->rows[1];
		$this->assertSame( 'restore_point', $row['event'] );
		$this->assertSame( 'restore_points', $row['recorder'] );
		$this->assertSame( 'Before the redesign', $row['object_label'] );
		$this->assertSame( 0, $row['undoable'] );
		$this->assertSame( array( 'name' => 'Before the redesign', 'auto' => false ), $this->state( 1, 'after' ) );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $row['change_set'] );
	}

	public function test_a_point_never_shares_a_change_set_with_the_job_after_it(): void {
		$logger = $this->logger();
		$logger->log( array( 'event' => 'fake_changed', 'recorder' => 'fake', 'object_type' => 'thing', 'object_id' => 'a', 'before' => 1, 'after' => 2, 'undoable' => true ) );
		( new RestorePoints( $this->store, $logger, new Settings() ) )->create( 'Marker' );
		$logger->log( array( 'event' => 'fake_changed', 'recorder' => 'fake', 'object_type' => 'thing', 'object_id' => 'a', 'before' => 2, 'after' => 3, 'undoable' => true ) );

		$this->assertSame( $this->rows[1]['change_set'], $this->rows[3]['change_set'] );
		$this->assertNotSame( $this->rows[1]['change_set'], $this->rows[2]['change_set'] );
	}

	public function test_an_empty_name_becomes_the_time(): void {
		$this->points()->create( '   ' );

		$this->assertSame( '19 Dec 2026 10:00', $this->rows[1]['object_label'] );
	}

	public function test_the_plugin_sets_only_one_point_an_hour_before_risky_jobs(): void {
		$points = $this->points();

		$first  = $points->automatic( 'an import' );
		$second = $points->automatic( 'an update' );

		$this->assertSame( 1, $first );
		$this->assertSame( 0, $second );
		$this->assertCount( 1, $this->rows );
		$this->assertSame( array( 'name' => 'an import', 'auto' => true ), $this->state( 1, 'after' ) );
		$this->assertArrayHasKey( RestorePoints::GUARD, $this->transients );
	}

	public function test_automatic_points_can_be_switched_off(): void {
		$this->options[ Settings::OPTION ] = array( 'restore_points' => false );

		$this->assertSame( 0, $this->points()->automatic( 'an import' ) );
		$this->assertSame( array(), $this->rows );
	}

	public function test_a_bulk_action_sets_a_point_only_when_the_nonce_passed(): void {
		$points = $this->points();

		$points->before_bulk_action( 'bulk-posts', false );
		$this->assertSame( array(), $this->rows );

		$points->before_bulk_action( 'update-core', true );
		$this->assertSame( array(), $this->rows );

		$points->before_bulk_action( 'bulk-posts', true );
		$this->assertCount( 1, $this->rows );
	}

	public function test_an_update_passes_the_upgrader_response_through(): void {
		$this->assertSame( 'untouched', $this->points()->before_update( 'untouched' ) );
		$this->assertCount( 1, $this->rows );
	}

	public function test_rolling_back_to_a_point_starts_after_the_point(): void {
		$point    = $this->entry(
			array(
				'recorder'     => 'restore_points',
				'event'        => 'restore_point',
				'object_type'  => 'restore_point',
				'object_label' => 'Before the redesign',
				'created_gmt'  => '2026-12-19 08:00:00',
				'undoable'     => 0,
			)
		);
		$registry = new Registry( array( new RestorePointsRecorder( $this->logger() ) ), new Settings() );
		$logger   = $this->logger();
		$rollback = new Rollback( $this->store, $logger, new Undoer( $this->store, $logger, $registry ), $registry );

		$when = $rollback->resolve( 'point:' . $point->id );

		$this->assertSame( '2026-12-19 08:00:00', $when['since'] );
		$this->assertSame( $point->id + 1, $when['min_id'] );
		$this->assertStringContainsString( 'Before the redesign', $when['label'] );
	}

	public function test_a_point_that_is_not_one_is_refused(): void {
		$other    = $this->entry( array( 'recorder' => 'fake' ) );
		$registry = new Registry( array( new RestorePointsRecorder( $this->logger() ) ), new Settings() );
		$logger   = $this->logger();
		$rollback = new Rollback( $this->store, $logger, new Undoer( $this->store, $logger, $registry ), $registry );

		$this->assertInstanceOf( \WP_Error::class, $rollback->resolve( 'point:' . $other->id ) );
		$this->assertInstanceOf( \WP_Error::class, $rollback->resolve( 'point:999' ) );
	}

	public function test_the_entry_reads_as_a_marker(): void {
		$recorder = new RestorePointsRecorder( $this->logger() );
		$named    = $this->entry( array( 'recorder' => 'restore_points', 'event' => 'restore_point', 'object_label' => 'Before the redesign', 'after' => array( 'name' => 'Before the redesign', 'auto' => false ), 'undoable' => 0 ) );
		$auto     = $this->entry( array( 'recorder' => 'restore_points', 'event' => 'restore_point', 'object_label' => 'an import', 'after' => array( 'name' => 'an import', 'auto' => true ), 'undoable' => 0 ) );

		$this->assertSame( 'Restore point "Before the redesign"', $recorder->describe( $named ) );
		$this->assertSame( 'Restore point set before an import', $recorder->describe( $auto ) );
		$this->assertInstanceOf( \WP_Error::class, $recorder->can_undo( $named ) );
		$this->assertTrue( RestorePoints::is_automatic( $auto ) );
	}

	public function test_labels_are_translated_on_init_and_not_when_the_plugin_loads(): void {
		Actions\expectAdded( 'init' )->once();
		Actions\expectAdded( 'import_start' )->never();
		$points = $this->points();
		$points->register();

		Actions\expectAdded( 'import_start' )->once();
		Actions\expectAdded( 'pmxi_before_xml_import' )->once();
		Actions\expectAdded( 'woocommerce_product_import_before_import' )->once();
		$points->hook_triggers();
	}
}
