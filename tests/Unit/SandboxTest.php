<?php
/**
 * Tests for undoing a deactivation or a theme switch to something that no longer loads.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use AryanX\Axle\ActivityLogWithUndo\Recorders\PluginsRecorder;
use AryanX\Axle\ActivityLogWithUndo\Recorders\ThemesRecorder;
use Brain\Monkey\Functions;

final class SandboxTest extends LogTestCase {

	private function deactivated() {
		return $this->entry(
			array(
				'recorder'    => 'plugins',
				'event'       => 'plugin_deactivated',
				'object_type' => 'plugin',
				'object_id'   => 'shop/shop.php',
				'before'      => array( 'active' => true ),
				'after'       => array( 'active' => false ),
			)
		);
	}

	public function test_a_plugin_that_needs_newer_php_is_not_switched_on(): void {
		Functions\when( 'validate_plugin_requirements' )->justReturn( new \WP_Error( 'plugin_php_incompatible', 'Requires PHP 9.' ) );
		Functions\expect( 'activate_plugin' )->never();
		Functions\when( 'plugin_sandbox_scrape' )->justReturn( null );

		$result = ( new PluginsRecorder( $this->logger() ) )->undo( $this->deactivated() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'Requires PHP 9', $result->get_error_message() );
	}

	public function test_code_that_throws_when_the_plugin_loads_becomes_a_message(): void {
		Functions\when( 'validate_plugin_requirements' )->justReturn( true );
		Functions\when( 'plugin_sandbox_scrape' )->alias(
			static function () {
				throw new \Error( 'Call to undefined function shop_boot()' );
			}
		);
		Functions\expect( 'activate_plugin' )->never();

		$result = ( new PluginsRecorder( $this->logger() ) )->undo( $this->deactivated() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'shop_boot', $result->get_error_message() );
	}

	public function test_a_plugin_that_loads_is_switched_on(): void {
		Functions\when( 'validate_plugin_requirements' )->justReturn( true );
		Functions\when( 'plugin_sandbox_scrape' )->justReturn( null );
		Functions\expect( 'activate_plugin' )->once()->andReturn( null );

		$this->assertTrue( ( new PluginsRecorder( $this->logger() ) )->undo( $this->deactivated() ) );
	}

	public function test_a_theme_with_errors_is_not_switched_back_to(): void {
		$theme = new class() {
			public function exists() {
				return true;
			}

			public function errors() {
				return new \WP_Error( 'theme_no_parent', 'Its parent theme is missing.' );
			}
		};
		Functions\when( 'wp_get_theme' )->justReturn( $theme );
		Functions\expect( 'switch_theme' )->never();
		$entry = $this->entry(
			array(
				'recorder'    => 'themes',
				'event'       => 'theme_switched',
				'object_type' => 'theme',
				'object_id'   => 'new',
				'before'      => array( 'stylesheet' => 'old' ),
				'after'       => array( 'stylesheet' => 'new' ),
			)
		);
		$recorder = new ThemesRecorder( $this->logger() );

		$this->assertInstanceOf( \WP_Error::class, $recorder->can_undo( $entry ) );
		$result = $recorder->undo( $entry );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'parent theme', $result->get_error_message() );
	}
}
