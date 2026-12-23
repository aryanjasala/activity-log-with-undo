<?php
/**
 * Tests for `alerts digest` when the mail or webhook fails.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use AryanX\Axle\ActivityLogWithUndo\Alerts\Alerts;
use AryanX\Axle\ActivityLogWithUndo\Alerts\Delivery;
use AryanX\Axle\ActivityLogWithUndo\Alerts\Matcher;
use AryanX\Axle\ActivityLogWithUndo\Alerts\Message;
use AryanX\Axle\ActivityLogWithUndo\Alerts\Rules;
use AryanX\Axle\ActivityLogWithUndo\Entry;
use AryanX\Axle\ActivityLogWithUndo\Recorders\Registry;
use AryanX\Axle\ActivityLogWithUndo\Settings;
use Brain\Monkey\Functions;
use AryanX\Axle\ActivityLogWithUndo\Cli\AlertsCommand;

require_once dirname( __DIR__ ) . '/Stubs/wp-cli.php';

final class Round8DigestTest extends LogTestCase {

	private const HOOK_URL = 'https://hooks.example.com/services/T000/B000/SECRETSECRET';

	/**
	 * Emails sent, as [to, subject, body].
	 *
	 * @var array
	 */
	private array $mails = array();

	/**
	 * Single events scheduled.
	 *
	 * @var int
	 */
	private int $scheduled = 0;

	/**
	 * Webhook bodies posted, as [url, body].
	 *
	 * @var array
	 */
	private array $posts = array();

	/**
	 * Users by ID, as objects.
	 *
	 * @var array<int, object>
	 */
	private array $users = array();

	/**
	 * User IDs who may edit things, so entries show to them.
	 *
	 * @var int[]
	 */
	private array $editors = array();

	protected function setUp(): void {
		parent::setUp();

		$this->mails     = array();
		$this->scheduled = 0;
		$this->posts   = array();
		$this->editors = array( 1 );
		$this->users   = array(
			1 => (object) array(
				'ID'         => 1,
				'user_login' => 'admin',
				'roles'      => array( 'administrator' ),
				'user_email' => 'admin@example.com',
			),
			2 => (object) array(
				'ID'         => 2,
				'user_login' => 'sam',
				'roles'      => array( 'editor' ),
				'user_email' => 'sam@example.com',
			),
		);

		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'sanitize_email' )->alias( 'trim' );
		Functions\when( 'is_email' )->alias(
			static function ( $email ) {
				return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
			}
		);
		Functions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		Functions\when( 'get_bloginfo' )->justReturn( 'Test site' );
		Functions\when( 'home_url' )->justReturn( 'https://example.test' );
		Functions\when( 'admin_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.test/wp-admin/' . $path;
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '&' . http_build_query( $args );
			}
		);
		Functions\when( 'wp_date' )->alias(
			static function ( $format, $timestamp = null ) {
				return gmdate( $format, $timestamp ?? time() );
			}
		);
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_http_validate_url' )->justReturn( true );
		Functions\when( '_n' )->alias(
			static function ( $one, $many, $count ) {
				return 1 === (int) $count ? $one : $many;
			}
		);
		Functions\when( 'get_userdata' )->alias(
			function ( $id ) {
				return $this->users[ (int) $id ] ?? false;
			}
		);
		Functions\when( 'get_user_by' )->alias(
			function ( $field, $value ) {
				foreach ( $this->users as $user ) {
					if ( 'email' === $field && $user->user_email === $value ) {
						return $user;
					}
				}
				return false;
			}
		);
		Functions\when( 'user_can' )->alias(
			function ( $user, $cap ) {
				return in_array( (int) $user->ID, $this->editors, true );
			}
		);
		Functions\when( 'wp_set_current_user' )->alias(
			function ( $id ) {
				$GLOBALS['alu_test_user'] = (int) $id;
			}
		);
		Functions\when( 'get_current_user_id' )->alias(
			static function () {
				return $GLOBALS['alu_test_user'] ?? 1;
			}
		);
		Functions\when( 'current_user_can' )->alias(
			function () {
				return in_array( $GLOBALS['alu_test_user'] ?? 1, $this->editors, true );
			}
		);
		Functions\when( 'wp_get_current_user' )->alias(
			function () {
				return new class() {
					public $user_login = 'admin';

					public function exists() {
						return true;
					}
				};
			}
		);
		Functions\when( 'wp_mail' )->alias(
			function ( $to, $subject, $body ) {
				$this->mails[] = array( $to, $subject, $body );
				return true;
			}
		);
		Functions\when( 'wp_safe_remote_post' )->alias(
			function ( $url, $args ) {
				$this->posts[] = array( $url, $args['body'] );
				return array( 'response' => array( 'code' => 200 ) );
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return $response['response']['code'];
			}
		);
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->alias(
			function () {
				++$this->scheduled;
				return true;
			}
		);
		defined( 'AryanX\\Axle\\ActivityLogWithUndo\\VERSION' ) || define( 'AryanX\\Axle\\ActivityLogWithUndo\\VERSION', '0.0.0-test' );
		unset( $GLOBALS['alu_test_user'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['alu_test_user'] );
		parent::tearDown();
	}

	private function settings(): Settings {
		return new Settings();
	}

	private function make_entry( array $fields = array() ): Entry {
		$id                = count( $this->rows ) + 1;
		$row               = $fields + array(
			'id'            => $id,
			'created_gmt'   => '2026-11-14 03:00:00',
			'event'         => 'plugin_deactivated',
			'recorder'      => 'plugins',
			'object_type'   => 'plugin',
			'object_id'     => 'hello.php',
			'object_label'  => 'Hello Dolly',
			'actor_user_id' => 2,
			'before_state'  => wp_json_encode_stub( 'active' ),
			'after_state'   => wp_json_encode_stub( 'inactive' ),
		);
		$this->rows[ $id ] = $row;

		return Entry::from_row( $row );
	}

	private function rule( array $fields = array() ): array {
		return Rules::sanitize( $fields + array( 'id' => 'r1', 'name' => 'Plugins', 'enabled' => true ) );
	}

	private function alerts( ?Rules $rules = null ): Alerts {
		$settings = $this->settings();
		$registry = new Registry( array( new FakeRecorder( 'plugins' ) ), $settings );

		return new Alerts( $this->store, $settings, $rules ?? new Rules(), new Matcher( $settings ), new Message( $registry ), new Delivery() );
	}

	public function test_the_digest_command_fails_when_the_mail_does_not_go(): void {
		\WP_CLI::reset();
		Functions\when( 'wp_mail' )->justReturn( false );
		$rules = new Rules();
		$rules->save( array( 'id' => 'r1', 'name' => 'Plugins', 'enabled' => true, 'mode' => 'daily', 'email' => true, 'emails' => 'admin@example.com' ) );
		$alerts = $this->alerts( $rules );
		$alerts->collect( $this->make_entry() );
		$alerts->process();

		try {
			( new AlertsCommand( $rules, $alerts ) )->digest();
			$this->fail( 'The command ended as a success.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'Sent 0 digest(s). Some did not go through.', $error->getMessage() );
		}
		$this->assertStringStartsWith( 'Warning: admin@example.com (email): ', \WP_CLI::$lines[0] );
	}
}
