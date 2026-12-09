<?php
/**
 * Tests for the WP-CLI command's user filter: --by, and the guard against WP-CLI's global --user.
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

final class CliTest extends LogTestCase {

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

	public function test_rollback_by_one_user_only_undoes_that_users_changes(): void {
		$this->two_people_changed_things();

		$this->command()->rollback(
			array(),
			array(
				'to'  => '2026-01-01 12:00',
				'by'  => 'editor',
				'yes' => true,
			)
		);

		$this->assertSame( self::EDITOR, $this->searched[0]['user'] );
		$this->assertSame( 'old tagline', $this->things['tagline'] );
		$this->assertSame( 'author wrote this', $this->things['title'], "The author's change is left alone." );
		$this->assertCount( 1, $this->recorder->undone );
		$this->assertContains( 'Success: Rolled back 1 change. Logged as #3: undo it to redo everything.', \WP_CLI::$lines );
	}

	public function test_by_takes_an_id_a_login_or_an_email(): void {
		$this->two_people_changed_things();

		foreach ( array( '8', 'author', 'author@example.com' ) as $who ) {
			$this->command()->rollback(
				array(),
				array(
					'to'      => '2026-01-01 12:00',
					'by'      => $who,
					'dry-run' => true,
				)
			);
			$this->assertSame( self::AUTHOR, end( $this->searched )['user'], $who );
		}
		$this->assertSame( array(), $this->recorder->undone, 'A dry run changes nothing.' );
	}

	public function test_an_unknown_user_is_refused(): void {
		$this->two_people_changed_things();

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'No such user.' );
		$this->command()->rollback(
			array(),
			array(
				'to'  => '2026-01-01 12:00',
				'by'  => 'nobody',
				'yes' => true,
			)
		);
	}

	public function test_the_global_user_flag_alone_is_refused_instead_of_undoing_everyone(): void {
		$this->two_people_changed_things();
		// What `wp activity-log-with-undo rollback --to=... --user=editor --yes` gives the command:
		// WP-CLI takes --user for itself and the command never sees it.
		\WP_CLI::$runtime = array( 'user' => 'editor' );

		try {
			$this->command()->rollback(
				array(),
				array(
					'to'  => '2026-01-01 12:00',
					'yes' => true,
				)
			);
			$this->fail( 'The roll back ran.' );
		} catch ( \RuntimeException $error ) {
			$this->assertStringContainsString( '--by=editor', $error->getMessage() );
			$this->assertStringContainsString( '--everyone', $error->getMessage() );
		}

		$this->assertSame( array(), $this->searched );
		$this->assertSame( array(), $this->recorder->undone );
		$this->assertSame( 'editor wrote this', $this->things['tagline'] );
		$this->assertSame( 'author wrote this', $this->things['title'] );
	}

	public function test_the_global_user_with_by_or_everyone_runs(): void {
		$this->two_people_changed_things();
		\WP_CLI::$runtime = array( 'user' => 'admin' );

		$this->command()->rollback(
			array(),
			array(
				'to'  => '2026-01-01 12:00',
				'by'  => 'author',
				'yes' => true,
			)
		);
		$this->assertSame( 'old title', $this->things['title'] );
		$this->assertSame( 'editor wrote this', $this->things['tagline'] );

		$this->command()->rollback(
			array(),
			array(
				'to'       => '2026-01-01 12:00',
				'everyone' => true,
				'dry-run'  => true,
			)
		);
		$this->assertSame( '', end( $this->searched )['user'] );
	}

	public function test_by_and_everyone_together_are_refused(): void {
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Use --by or --everyone, not both.' );
		$this->command()->rollback(
			array(),
			array(
				'to'       => '2026-01-01 12:00',
				'by'       => 'editor',
				'everyone' => true,
			)
		);
	}

	public function test_without_the_global_user_a_roll_back_still_undoes_everyone(): void {
		$this->two_people_changed_things();

		$this->command()->rollback(
			array(),
			array(
				'to'  => '2026-01-01 12:00',
				'yes' => true,
			)
		);

		$this->assertSame( 'old tagline', $this->things['tagline'] );
		$this->assertSame( 'old title', $this->things['title'] );
	}

	public function test_list_by_one_user_only_lists_their_changes(): void {
		$this->two_people_changed_things();

		$this->command()->list_entries(
			array(),
			array(
				'by'     => 'editor',
				'format' => 'count',
			)
		);

		$this->assertSame( self::EDITOR, $this->searched[0]['user'] );
		$this->assertSame( array( '1' ), \WP_CLI::$lines );
	}

	public function test_no_command_declares_a_flag_wp_cli_keeps_for_itself(): void {
		// WP-CLI's global parameters: it takes these flags itself and never passes them to a command.
		$global = array( 'path', 'url', 'ssh', 'ssh-args', 'http', 'blog', 'user', 'skip-plugins', 'skip-themes', 'skip-packages', 'require', 'exec', 'context', 'color', 'debug', 'prompt', 'quiet', 'allow-root', 'alias', 'assume-https' );
		$clashes = array();
		foreach ( (array) glob( dirname( __DIR__, 2 ) . '/src/Cli/*.php' ) as $file ) {
			preg_match_all( '/^\s*\*\s\[?--(?:no-)?([a-z][a-z0-9-]*)/m', (string) file_get_contents( (string) $file ), $flags );
			foreach ( array_intersect( $flags[1], $global ) as $flag ) {
				$clashes[] = basename( (string) $file ) . ': --' . $flag;
			}
		}

		$this->assertSame( array(), $clashes );
	}
}
