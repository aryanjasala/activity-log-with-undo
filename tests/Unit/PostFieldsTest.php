<?php
/**
 * Tests for custom field (post meta) changes: the list, the log and Undo.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit;

use AryanX\Axle\ActivityLogWithUndo\Recorders\MetaKeys;
use AryanX\Axle\ActivityLogWithUndo\Recorders\PostsRecorder;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class PostFieldsTest extends LogTestCase {

	/**
	 * Post meta as the fake database holds it, post ID then key.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $meta = array();

	protected function setUp(): void {
		parent::setUp();
		$this->meta = array();
		Functions\when( 'get_post_types' )->justReturn( array( 'post' => 'post' ) );
		Functions\when( 'get_post' )->justReturn( new Post( array( 'ID' => 7, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Hello' ) ) );
		Functions\when( 'get_post_meta' )->alias(
			function ( $post_id, $key ) {
				return $this->meta[ $post_id ][ $key ] ?? '';
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			function ( $post_id, $key, $value ) {
				$this->meta[ $post_id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			function ( $post_id, $key ) {
				unset( $this->meta[ $post_id ][ $key ] );
				return true;
			}
		);
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'get_post_type_object' )->justReturn( (object) array( 'labels' => (object) array( 'singular_name' => 'Post' ) ) );
	}

	public function test_seo_keys_acf_fields_and_added_keys_are_on_the_list_and_noise_is_not(): void {
		$this->meta[7]['_acf_price'] = 'field_abc';
		$this->meta[7]['_other']     = 'x';

		$this->assertTrue( MetaKeys::allowed( '_yoast_wpseo_title', 7 ) );
		$this->assertTrue( MetaKeys::allowed( 'rank_math_description', 7 ) );
		$this->assertTrue( MetaKeys::allowed( 'acf_price', 7 ) );
		$this->meta[7]['_price'] = 'field_abc';
		$this->assertTrue( MetaKeys::allowed( 'price', 7 ) );
		$this->assertFalse( MetaKeys::allowed( 'other', 7 ) );
		$this->assertFalse( MetaKeys::allowed( '_edit_lock', 7 ) );
		$this->assertFalse( MetaKeys::allowed( '_thumbnail_id', 7 ) );
		$this->assertTrue( MetaKeys::allowed( 'event_date', 7, array( 'event_*' ) ) );
	}

	public function test_the_list_and_the_size_limit_are_filterable(): void {
		Filters\expectApplied( 'activity_log_with_undo_meta_keys' )->once()->andReturn( array( 'my_key' ) );
		$this->assertTrue( MetaKeys::allowed( 'my_key', 7 ) );

		Filters\expectApplied( 'activity_log_with_undo_meta_value_limit' )->once()->andReturn( 1 );
		$this->assertSame( 256, MetaKeys::value_limit() );
	}

	public function test_typed_keys_are_cleaned(): void {
		$this->assertSame( array( 'a_key', 'b*' ), MetaKeys::sanitize( "a_key\r\n  <b>*\n\na_key" ) );
	}

	public function test_a_changed_field_is_logged_with_both_values_and_undo_puts_the_old_one_back(): void {
		$recorder = new PostsRecorder( $this->logger() );
		$this->meta[7]['_yoast_wpseo_title'] = 'Old title';

		$recorder->before_meta( 1, 7, '_yoast_wpseo_title' );
		$this->meta[7]['_yoast_wpseo_title'] = 'New title';
		$recorder->meta_changed( 1, 7, '_yoast_wpseo_title', 'New title' );

		$this->assertSame( array( 'post_meta_changed' ), array_column( $this->rows, 'event' ) );
		$this->assertSame( array( '_yoast_wpseo_title' => 'Old title' ), $this->state( 1, 'before' ) );
		$this->assertSame( array( '_yoast_wpseo_title' => 'New title' ), $this->state( 1, 'after' ) );

		$entry = \AryanX\Axle\ActivityLogWithUndo\Entry::from_row( $this->rows[1] );
		$this->assertSame( array( '_yoast_wpseo_title' => 'New title' ), $recorder->current_state( $entry ) );
		$this->assertTrue( $recorder->undo( $entry ) );
		$this->assertSame( 'Old title', $this->meta[7]['_yoast_wpseo_title'] );
		$this->assertStringContainsString( '_yoast_wpseo_title', $recorder->describe( $entry ) );
	}

	public function test_a_field_that_was_added_is_removed_by_undo(): void {
		$recorder = new PostsRecorder( $this->logger() );

		$this->meta[7]['rank_math_title'] = 'Fresh';
		$recorder->meta_added( 1, 7, 'rank_math_title', 'Fresh' );
		$entry = \AryanX\Axle\ActivityLogWithUndo\Entry::from_row( $this->rows[1] );

		$this->assertTrue( $recorder->undo( $entry ) );
		$this->assertArrayNotHasKey( 'rank_math_title', $this->meta[7] );
	}

	public function test_keys_off_the_list_unchanged_values_and_big_values_are_not_logged(): void {
		$recorder = new PostsRecorder( $this->logger() );

		$recorder->meta_changed( 1, 7, '_edit_lock', '123:1' );
		$recorder->meta_changed( 1, 7, 'some_counter', '5' );
		$recorder->meta_added( 1, 7, 'rank_math_title', '' );
		$recorder->meta_added( 1, 7, 'rank_math_description', str_repeat( 'x', 9000 ) );

		$this->assertSame( array(), $this->rows );
	}
}
