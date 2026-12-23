<?php
/**
 * Tests for --format=csv|json|yaml: nothing but the list on standard output.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use AryanX\Axle\ActivityLogWithUndo\Abilities;
use AryanX\Axle\ActivityLogWithUndo\Cli\Command;
use AryanX\Axle\ActivityLogWithUndo\Entry;
use AryanX\Axle\ActivityLogWithUndo\Logger;
use AryanX\Axle\ActivityLogWithUndo\Recorders\Registry;
use AryanX\Axle\ActivityLogWithUndo\Recorders\RollbackRecorder;
use AryanX\Axle\ActivityLogWithUndo\Retention;
use AryanX\Axle\ActivityLogWithUndo\Rollback;
use AryanX\Axle\ActivityLogWithUndo\Settings;
use AryanX\Axle\ActivityLogWithUndo\Undoer;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/wp-cli.php';

final class Round8ListOutputTest extends LogTestCase {

	private const EDITOR = 7;
	private const AUTHOR = 8;

	/**
	 * Values of "things", as the fake recorder sees them.
	 *
	 * @var array<string, string>
	 */
	private $things = array();

	/**
	 * Fake recorder.
	 *
	 * @var FakeRecorder
	 */
	private $recorder;

	/**
	 * Logger shared by the undoer and the recorder.
	 *
	 * @var Logger
	 */
	private $logger;

	/**
	 * The arguments the store was searched with.
	 *
	 * @var array[]
	 */
	private $searched = array();

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::reset();

		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		$users = array(
			self::EDITOR => new \WP_User(
				array(
					'ID'         => self::EDITOR,
					'user_login' => 'editor',
					'user_email' => 'editor@example.com',
				)
			),
			self::AUTHOR => new \WP_User(
				array(
					'ID'         => self::AUTHOR,
					'user_login' => 'author',
					'user_email' => 'author@example.com',
				)
			),
		);
		Functions\when( 'get_userdata' )->alias(
			static function ( $id ) use ( $users ) {
				return $users[ (int) $id ] ?? false;
			}
		);
		Functions\when( 'get_user_by' )->alias(
			static function ( $field, $value ) use ( $users ) {
				foreach ( $users as $user ) {
					if ( ( 'login' === $field && $user->user_login === $value ) || ( 'email' === $field && $user->user_email === $value ) ) {
						return $user;
					}
				}
				return false;
			}
		);

		$this->things            = array();
		$this->searched          = array();
		$this->logger            = $this->logger();
		$this->recorder          = new FakeRecorder();
		$this->recorder->current = function ( Entry $entry ) {
			return $this->things[ $entry->object_id ] ?? null;
		};
		$this->recorder->on_undo = function ( Entry $entry ) {
			$this->things[ $entry->object_id ] = $entry->before();
			$this->logger->log(
				array(
					'event'       => 'fake_changed',
					'recorder'    => 'fake',
					'object_type' => 'thing',
					'object_id'   => $entry->object_id,
					'before'      => $entry->after(),
					'after'       => $entry->before(),
					'undoable'    => true,
				)
			);
		};
	}

	protected function tearDown(): void {
		\WP_CLI::reset();
		parent::tearDown();
	}

	private function command(): Command {
		$registry = new Registry( array( $this->recorder, new RollbackRecorder( $this->logger ) ), new Settings() );
		$undoer   = new Undoer( $this->store, $this->logger, $registry );
		$rollback = new Rollback( $this->store, $this->logger, $undoer, $registry );

		return new Command( $this->store, $registry, $undoer, new Retention( $this->store, new Settings(), $rollback ), new Settings(), new Abilities( $this->store, $registry, $undoer, $rollback ), null, $rollback );
	}

	/**
	 * An editor's change and an author's change to two things, found the way the database filters them.
	 */
	private function two_people_changed_things(): void {
		$this->things = array(
			'tagline' => 'editor wrote this',
			'title'   => 'author wrote this',
		);
		$entries      = array(
			$this->entry(
				array(
					'object_id'     => 'tagline',
					'before'        => 'old tagline',
					'after'         => 'editor wrote this',
					'actor_user_id' => self::EDITOR,
					'created_gmt'   => '2026-11-13 13:00:00',
				)
			),
			$this->entry(
				array(
					'object_id'     => 'title',
					'before'        => 'old title',
					'after'         => 'author wrote this',
					'actor_user_id' => self::AUTHOR,
					'created_gmt'   => '2026-11-13 13:05:00',
				)
			),
		);
		$this->store->shouldReceive( 'find' )->andReturnUsing(
			function ( array $args ) use ( $entries ) {
				$this->searched[] = $args;
				$found            = array_values(
					array_filter(
						array_reverse( $entries ),
						static function ( Entry $entry ) use ( $args ) {
							return ! isset( $args['user'] ) || '' === $args['user'] || $entry->actor_user_id === (int) $args['user'];
						}
					)
				);
				return array(
					'entries' => $found,
					'total'   => count( $found ),
				);
			}
		);
	}

	public function test_a_json_dry_run_prints_the_list_alone(): void {
		$this->two_people_changed_things();

		$this->command()->rollback(
			array(),
			array(
				'to'      => '2026-01-01 12:00',
				'dry-run' => true,
				'format'  => 'json',
			)
		);

		$this->assertCount( 1, \WP_CLI::$formatted );
		$this->assertSame( array(), \WP_CLI::$lines );
	}

	public function test_a_json_roll_back_prints_the_list_alone(): void {
		$this->two_people_changed_things();

		$this->command()->rollback(
			array(),
			array(
				'to'     => '2026-01-01 12:00',
				'yes'    => true,
				'format' => 'json',
			)
		);

		$this->assertSame( 'old title', $this->things['title'] );
		$this->assertSame( array(), \WP_CLI::$lines );
	}

	public function test_saving_settings_with_json_prints_the_settings_alone(): void {
		\Brain\Monkey\Functions\when( 'update_option' )->justReturn( true );

		$this->command()->settings(
			array(),
			array(
				'retention-days' => '30',
				'format'         => 'json',
			)
		);

		$this->assertCount( 1, \WP_CLI::$formatted );
		$this->assertSame( array(), \WP_CLI::$lines );
	}
}
