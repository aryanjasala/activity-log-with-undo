<?php
/**
 * Tests for the "what did they change" report.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use AryanX\Axle\ActivityLogWithUndo\Entry;
use AryanX\Axle\ActivityLogWithUndo\Recorders\Registry;
use AryanX\Axle\ActivityLogWithUndo\Report;
use AryanX\Axle\ActivityLogWithUndo\Settings;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class ReportTest extends LogTestCase {

	private function report( array $entries ): Report {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_post' )->justReturn( null );
		$this->store->shouldReceive( 'find' )->andReturn(
			array(
				'entries' => $entries,
				'total'   => count( $entries ),
			)
		);

		return new Report( $this->store, new Registry( array( new FakeRecorder() ), new Settings() ) );
	}

	private function stamped( array $row ): Entry {
		return $this->entry( $row + array( 'created_gmt' => '2026-12-01 10:00:00' ) );
	}

	public function test_repeated_saves_of_one_thing_are_one_line(): void {
		$entries = array(
			$this->stamped( array( 'object_id' => 'a' ) ),
			$this->stamped( array( 'object_id' => 'a', 'created_gmt' => '2026-12-01 11:00:00' ) ),
			$this->stamped( array( 'object_id' => 'b', 'created_gmt' => '2026-12-01 12:00:00' ) ),
		);

		$report = $this->report( $entries )->build( 5 );

		$this->assertCount( 2, $report['lines'] );
		$this->assertSame( 'Fake a (2 times)', $report['lines'][0]['text'] );
		$this->assertSame( 2, $report['lines'][0]['count'] );
		$this->assertSame( 'Fake b', $report['lines'][1]['text'] );
		$this->assertSame( 3, $report['total'] );
	}

	public function test_settings_saved_together_are_one_line_naming_them(): void {
		$set     = 'abcabcabcabcabcabcabcabcabcabcab';
		$entries = array();
		foreach ( array( 'blogname', 'blogdescription', 'timezone_string' ) as $name ) {
			$entries[] = $this->stamped(
				array(
					'recorder'     => 'options',
					'event'        => 'option_updated',
					'object_type'  => 'option',
					'object_id'    => $name,
					'object_label' => $name,
					'change_set'   => $set,
				)
			);
		}
		Functions\when( '_n' )->alias(
			static function ( $one, $many, $n ) {
				return 1 === $n ? $one : $many;
			}
		);

		$report = $this->report( $entries )->build( 5 );

		$this->assertCount( 1, $report['lines'] );
		$this->assertSame( 'Changed 3 settings: blogname, blogdescription, timezone_string', $report['lines'][0]['text'] );
	}

	public function test_changes_the_reader_may_not_see_are_counted_and_never_named(): void {
		$entries = array( $this->stamped( array( 'object_id' => 'a' ) ), $this->stamped( array( 'object_id' => 'secret' ) ) );
		Filters\expectApplied( 'activity_log_with_undo_can_view_entry' )->andReturnUsing(
			static function ( $allowed, Entry $entry ) {
				return 'secret' !== $entry->object_id;
			}
		);

		$report = $this->report( $entries )->build( 5 );

		$this->assertSame( 1, $report['hidden'] );
		$this->assertCount( 1, $report['lines'] );
		$this->assertStringNotContainsString( 'secret', $report['lines'][0]['text'] );
	}

	public function test_csv_cells_that_start_like_a_formula_are_quoted(): void {
		$this->assertSame( "'=1+1", Report::safe_cell( '=1+1' ) );
		$this->assertSame( "'@SUM(A1)", Report::safe_cell( '@SUM(A1)' ) );
		$this->assertSame( 'Fake a', Report::safe_cell( 'Fake a' ) );

		$rows = Report::csv_rows(
			array(
				'lines' => array(
					array(
						'first'   => 1764583200,
						'last'    => 1764583200,
						'count'   => 1,
						'area'    => 'fake',
						'text'    => '=cmd',
						'entries' => array( 4, 5 ),
					),
				),
			)
		);
		$this->assertSame( array( 'first', 'last', 'area', 'change', 'times', 'entries' ), $rows[0] );
		$this->assertSame( array( '2025-12-01 10:00:00', '2025-12-01 10:00:00', 'fake', "'=cmd", '1', '4 5' ), $rows[1] );
	}

	public function test_a_csv_line_quotes_every_cell(): void {
		$this->assertSame( "\"a\",\"say \"\"hi\"\", ok\"\r\n", Report::csv_line( array( 'a', 'say "hi", ok' ) ) );
	}

	public function test_the_limit_is_filterable_and_clamped(): void {
		Filters\expectApplied( 'activity_log_with_undo_report_limit' )->once()->andReturn( 5 );
		$this->assertSame( 100, Report::limit() );
	}
}
