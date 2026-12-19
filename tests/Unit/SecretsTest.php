<?php
/**
 * Tests for keeping secrets out of the log.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use AryanX\Axle\ActivityLogWithUndo\Cleanup;
use AryanX\Axle\ActivityLogWithUndo\Recorders\OptionsRecorder;
use AryanX\Axle\ActivityLogWithUndo\Secrets;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class SecretsTest extends LogTestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_hash' )->alias(
			static function ( $data ) {
				return hash_hmac( 'sha256', (string) $data, 'salt' );
			}
		);
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'did_action' )->justReturn( 1 );
		Functions\when( 'get_registered_settings' )->justReturn( array( 'my_plugin_api_key' => array() ) );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
	}

	public function test_names_that_hold_secrets_are_recognised_whatever_the_case(): void {
		foreach ( array( 'mailserver_pass', 'my_plugin_API_KEY', 'stripe_secret', 'github_token', 'pro_license_key', 'site_private_key', 'mailer_salt' ) as $name ) {
			$this->assertTrue( Secrets::is_secret( $name ), $name );
		}
		foreach ( array( 'blogname', 'mailserver_login', 'posts_per_page' ) as $name ) {
			$this->assertFalse( Secrets::is_secret( $name ), $name );
		}
	}

	public function test_the_filter_adds_names(): void {
		Filters\expectApplied( 'activity_log_with_undo_secret_options' )->once()->andReturn( array( 'my_webhook_url' ) );

		$this->assertTrue( Secrets::is_secret( 'my_webhook_url' ) );
	}

	public function test_a_secret_option_is_logged_as_a_hash_and_cannot_be_undone(): void {
		$recorder = new OptionsRecorder( $this->logger() );

		$recorder->updated( 'my_plugin_api_key', 'sk-old-123', 'sk-new-456' );

		$this->assertCount( 1, $this->rows );
		$row  = $this->rows[1];
		$json = $row['before_state'] . $row['after_state'];
		$this->assertStringNotContainsString( 'sk-old-123', $json );
		$this->assertStringNotContainsString( 'sk-new-456', $json );
		$this->assertTrue( Secrets::is_marker( $this->state( 1, 'before' ) ) );
		$this->assertNotSame( $this->state( 1, 'before' ), $this->state( 1, 'after' ), 'The change is visible.' );
		$this->assertSame( 0, $row['undoable'] );
	}

	public function test_the_same_secret_gives_the_same_hash(): void {
		$this->assertSame( Secrets::marker( 'abc' ), Secrets::marker( 'abc' ) );
		$this->assertNotSame( Secrets::marker( 'abc' ), Secrets::marker( 'abd' ) );
	}

	public function test_the_mail_server_password_is_a_setting_that_is_logged_without_its_value(): void {
		$recorder = new OptionsRecorder( $this->logger() );

		$recorder->updated( 'mailserver_pass', 'hunter2', 'hunter3' );

		$this->assertStringNotContainsString( 'hunter', $this->rows[1]['before_state'] . $this->rows[1]['after_state'] );
	}

	public function test_secret_keys_inside_an_array_option_are_replaced(): void {
		Functions\when( 'get_registered_settings' )->justReturn( array( 'my_plugin_options' => array() ) );
		$recorder = new OptionsRecorder( $this->logger() );
		$before   = array( 'mode' => 'live', 'gateway' => array( 'client' => 'a', 'client_secret' => 'one' ) );
		$after    = array( 'mode' => 'live', 'gateway' => array( 'client' => 'a', 'client_secret' => 'two' ) );

		$recorder->updated( 'my_plugin_options', $before, $after );

		$stored = $this->rows[1]['after_state'];
		$this->assertStringNotContainsString( '"two"', $stored );
		$this->assertStringContainsString( 'live', $stored );
		$this->assertSame( 0, $this->rows[1]['undoable'] );
	}

	public function test_a_secret_is_shown_as_a_word_never_as_a_value(): void {
		$entry = $this->entry(
			array(
				'before' => Secrets::marker( 'x' ),
				'after'  => array( 'client_secret' => Secrets::marker( 'y' ), 'mode' => 'live' ),
			)
		);

		$this->assertStringContainsString( 'hidden secret', $entry->shown_before() );
		$this->assertStringContainsString( 'hidden secret', $entry->shown_after()['client_secret'] );
		$this->assertSame( 'live', $entry->shown_after()['mode'] );
	}

	public function test_the_scrub_replaces_secrets_stored_by_earlier_versions(): void {
		$plain = $this->entry( array( 'object_type' => 'option', 'object_id' => 'my_api_key', 'before' => 'old-secret', 'after' => 'new-secret' ) );
		$other = $this->entry( array( 'object_type' => 'option', 'object_id' => 'blogname', 'before' => 'A', 'after' => 'B' ) );
		$this->store->shouldReceive( 'option_entries_after' )->with( 0, 200 )->andReturn( array( $plain, $other ) );
		$this->store->shouldReceive( 'update' )->once()->andReturnUsing(
			function ( $id, $fields ) {
				$this->rows[ $id ] = $fields + $this->rows[ $id ];
				return true;
			}
		);
		$cleanup = new Cleanup( $this->store, new OptionsRecorder( $this->logger() ) );
		Cleanup::flag_scrub();

		$this->assertTrue( Cleanup::scrub_pending() );
		$result = $cleanup->scrub( 1 );

		$this->assertSame( 1, $result['changed'] );
		$this->assertTrue( $result['done'] );
		$this->assertFalse( Cleanup::scrub_pending() );
		$this->assertStringNotContainsString( '-secret', $this->rows[ $plain->id ]['before_state'] . $this->rows[ $plain->id ]['after_state'] );
		$this->assertSame( 0, $this->rows[ $plain->id ]['undoable'] );
		$this->assertSame( 1, $this->rows[ $other->id ]['undoable'] );
	}
}
