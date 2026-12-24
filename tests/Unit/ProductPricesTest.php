<?php
/**
 * Tests for WooCommerce price changes: what is logged, and how it is put back.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

// phpcs:ignoreFile -- Tests with a small stand-in for WooCommerce.

namespace AryanX\Axle\ActivityLogWithUndo\Tests\Unit {

	use AryanX\Axle\ActivityLogWithUndo\Entry;
	use AryanX\Axle\ActivityLogWithUndo\Logger;
	use AryanX\Axle\ActivityLogWithUndo\Recorders\ProductPricesRecorder;
	use AryanX\Axle\ActivityLogWithUndo\Recorders\Registry;
	use AryanX\Axle\ActivityLogWithUndo\Rollback;
	use AryanX\Axle\ActivityLogWithUndo\Settings;
	use AryanX\Axle\ActivityLogWithUndo\Undoer;
	use Brain\Monkey\Actions;
	use Brain\Monkey\Filters;
	use Brain\Monkey\Functions;
	use Mockery;

	final class ProductPricesTest extends LogTestCase {

		/** @var array<int, array<string, string>> Post meta. */
		private $meta = array();

		/** @var string[] Actions running. */
		private $doing = array();

		/** @var bool Whether WooCommerce drops a sale price on save. */
		private $drops_sale = false;

		/** @var Logger */
		private $logger;

		/** @var ProductPricesRecorder */
		private $recorder;

		protected function setUp(): void {
			parent::setUp();

			$this->meta       = array();
			$this->doing      = array();
			$this->drops_sale = false;

			Functions\when( 'get_post_meta' )->alias(
				function ( $id, $key = '' ) {
					return $this->meta[ $id ][ $key ] ?? '';
				}
			);
			Functions\when( 'get_post_type' )->justReturn( 'product' );
			Functions\when( 'get_post' )->justReturn( (object) array( 'ID' => 1 ) );
			Functions\when( 'get_current_blog_id' )->justReturn( 1 );
			Functions\when( 'doing_action' )->alias(
				function ( $hook ) {
					return in_array( $hook, $this->doing, true );
				}
			);
			Functions\when( 'wc_get_product' )->alias(
				function ( $id ) {
					return isset( $this->meta[ $id ] ) ? new FakeProduct( $id, $this ) : false;
				}
			);
			Functions\when( 'add_option' )->justReturn( true );
			Functions\when( 'has_filter' )->justReturn( false );
			Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );

			$this->logger   = $this->logger();
			$this->recorder = new ProductPricesRecorder( $this->logger );
		}

		/** A product with these prices. */
		private function product( int $id, string $regular, string $sale = '' ): void {
			$this->meta[ $id ] = array(
				'_regular_price'         => $regular,
				'_sale_price'            => $sale,
				'_sale_price_dates_from' => '',
				'_sale_price_dates_to'   => '',
			);
		}

		/** WooCommerce writes one value. */
		private function write( int $id, string $key, string $value ): void {
			$this->recorder->before_write( 1, $id, $key );
			$this->meta[ $id ][ $key ] = $value;
		}

		/** Called by the fake product on save(). */
		public function save_product( int $id, array $changes ): void {
			foreach ( $changes as $key => $value ) {
				if ( '_sale_price' === $key && $this->drops_sale ) {
					continue;
				}
				$this->write( $id, $key, (string) $value );
			}
			$this->recorder->saved( new FakeProduct( $id, $this ) );
		}

		private function change_price( int $id, string $regular ): int {
			$this->write( $id, '_regular_price', $regular );
			$this->recorder->saved( new FakeProduct( $id, $this ) );

			return count( $this->rows );
		}

		public function test_equal_prices_written_another_way_are_the_same_price(): void {
			$this->assertTrue( ProductPricesRecorder::same( array( '20' ), array( '20.00' ) ) );
			$this->assertTrue( ProductPricesRecorder::same( array( '.5' ), array( '0.50' ) ) );
			$this->assertFalse( ProductPricesRecorder::same( array( '20' ), array( '200' ) ) );
			$this->assertFalse( ProductPricesRecorder::same( array( '10.001' ), array( '10.00' ) ) );
			$this->assertFalse( ProductPricesRecorder::same( array( '' ), array( '0' ) ) );
		}

		public function test_a_save_logs_one_entry_with_all_four_values(): void {
			$this->product( 7, '20.00' );
			$this->write( 7, '_regular_price', '40.00' );
			$this->write( 7, '_sale_price', '30.00' );
			$this->recorder->saved( new FakeProduct( 7, $this ) );
			$this->recorder->flush();

			$this->assertCount( 1, $this->rows );
			$this->assertSame( '20.00', $this->state( 1, 'before' )['_regular_price'] );
			$this->assertSame( '', $this->state( 1, 'before' )['_sale_price'] );
			$this->assertSame( '30.00', $this->state( 1, 'after' )['_sale_price'] );
			$this->assertCount( 4, $this->state( 1, 'after' ) );
		}

		public function test_a_second_save_of_the_same_product_joins_its_entry(): void {
			$this->product( 7, '20' );
			$this->change_price( 7, '30' );
			$this->change_price( 7, '35' );

			$this->assertCount( 1, $this->rows );
			$this->assertSame( '20', $this->state( 1, 'before' )['_regular_price'] );
			$this->assertSame( '35', $this->state( 1, 'after' )['_regular_price'] );
		}

		public function test_a_price_written_straight_to_meta_is_logged_at_the_end_of_the_request(): void {
			$this->product( 7, '20' );
			$this->write( 7, '_regular_price', '25' );
			$this->assertCount( 0, $this->rows );
			$this->recorder->flush();

			$this->assertCount( 1, $this->rows );
		}

		public function test_the_same_price_written_another_way_is_not_a_change(): void {
			$this->product( 7, '20' );
			$this->change_price( 7, '20.00' );

			$this->assertCount( 0, $this->rows );
		}

		public function test_the_first_price_of_a_new_product_is_not_logged(): void {
			$this->product( 7, '' );
			$this->recorder->status_changed( 'publish', 'auto-draft', new \WP_Post( array( 'ID' => 7, 'post_type' => 'product' ) ) );
			$this->change_price( 7, '12' );

			$this->assertCount( 0, $this->rows );
		}

		public function test_the_sale_schedule_is_logged_apart_and_cannot_be_undone(): void {
			$this->product( 8, '30', '25' );
			$this->product( 7, '20' );
			$this->change_price( 7, '21' );
			$this->doing = array( 'woocommerce_scheduled_sales' );
			$this->write( 8, '_sale_price', '' );
			$this->recorder->flush();

			$this->assertSame( 0, $this->rows[2]['undoable'] );
			$this->assertNotSame( $this->rows[1]['change_set'], $this->rows[2]['change_set'] );
			$this->assertSame( 'activity_log_with_undo_cannot_undo', $this->recorder->can_undo( Entry::from_row( $this->rows[2] ) )->get_error_code() );
		}

		public function test_a_bulk_edit_stays_one_change_set_past_the_usual_size(): void {
			for ( $id = 1; $id <= 150; $id++ ) {
				$this->product( $id, '10' );
				$this->change_price( $id, '11' );
			}

			$this->assertCount( 1, array_unique( array_column( $this->rows, 'change_set' ) ) );
		}

		public function test_undo_puts_all_four_values_back_through_woocommerce(): void {
			$this->product( 7, '20.00', '15.50' );
			$this->meta[7]['_sale_price_dates_from'] = '1796063400';
			$this->write( 7, '_regular_price', '22' );
			$this->write( 7, '_sale_price', '' );
			$this->write( 7, '_sale_price_dates_from', '' );
			$this->recorder->saved( new FakeProduct( 7, $this ) );

			$this->assertTrue( $this->recorder->undo( Entry::from_row( $this->rows[1] ) ) );
			$this->assertSame( '20.00', $this->meta[7]['_regular_price'] );
			$this->assertSame( '15.50', $this->meta[7]['_sale_price'] );
			$this->assertSame( '1796063400', $this->meta[7]['_sale_price_dates_from'] );
		}

		public function test_undo_says_so_when_woocommerce_did_not_keep_a_value(): void {
			$this->product( 7, '20', '15' );
			$this->write( 7, '_sale_price', '12' );
			$this->recorder->flush();
			$this->drops_sale = true;

			$this->assertSame( 'activity_log_with_undo_cannot_undo', $this->recorder->undo( Entry::from_row( $this->rows[1] ) )->get_error_code() );
		}

		public function test_undo_refuses_a_sale_price_woocommerce_would_throw_away(): void {
			$entry = $this->entry(
				array(
					'recorder'  => 'product_prices',
					'object_id' => '7',
					'before'    => array(
						'_regular_price' => '10',
						'_sale_price'    => '12',
					),
				)
			);
			$this->product( 7, '20' );

			$this->assertSame( 'activity_log_with_undo_cannot_undo', $this->recorder->can_undo( $entry )->get_error_code() );
		}

		public function test_current_state_matches_after_when_only_the_formatting_differs(): void {
			$this->product( 7, '10' );
			$this->change_price( 7, '20' );
			$entry = Entry::from_row( $this->rows[1] );

			$this->meta[7]['_regular_price'] = '20.00';
			$this->assertSame( $entry->after(), $this->recorder->current_state( $entry ) );

			$this->meta[7]['_regular_price'] = '21';
			$this->assertNotSame( $entry->after(), $this->recorder->current_state( $entry ) );
		}

		/** Three products changed in one set, and the middle one changed again. */
		private function three_with_one_changed(): Undoer {
			foreach ( array( 1, 2, 3 ) as $id ) {
				$this->product( $id, '10' );
				$this->change_price( $id, '20' );
			}
			$this->meta[2]['_regular_price'] = '33';
			$this->store->shouldReceive( 'find' )->andReturn( array( 'entries' => array(), 'total' => 0 ) );

			$registry = new Registry( array( $this->recorder ), new Settings() );

			return new Undoer( $this->store, $this->logger, $registry );
		}

		public function test_undoing_a_bulk_change_leaves_the_product_that_changed_since(): void {
			$undoer = $this->three_with_one_changed();
			Actions\expectDone( 'activity_log_with_undo_prices_restored' )->once()->with( Mockery::type( 'string' ), array( 3, 1 ), array( 2 ) );

			$result = $undoer->undo( 1 );

			$this->assertSame( array( 2 ), $result['left'] );
			$this->assertSame( '10', $this->meta[1]['_regular_price'] );
			$this->assertSame( '33', $this->meta[2]['_regular_price'] );
			$this->assertSame( '10', $this->meta[3]['_regular_price'] );
		}

		public function test_undoing_the_changed_product_itself_is_refused(): void {
			$result = $this->three_with_one_changed()->undo( 2 );

			$this->assertSame( 'activity_log_with_undo_conflict', $result->get_error_code() );
			$this->assertSame( '20', $this->meta[1]['_regular_price'] );
		}

		public function test_a_roll_back_of_many_prices_is_split_into_batches(): void {
			Filters\expectApplied( 'activity_log_with_undo_price_undo_batch' )->andReturn( 2 );
			$entries = array();
			foreach ( array( 1, 2, 3, 4, 5 ) as $id ) {
				$this->product( $id, '10' );
				$this->change_price( $id, '20' );
				$entries[] = Entry::from_row( $this->rows[ $id ] );
			}
			$this->store->shouldReceive( 'find' )->andReturn( array( 'entries' => array_reverse( $entries ), 'total' => 5 ) );
			$registry = new Registry( array( $this->recorder ), new Settings() );
			$rollback = new Rollback( $this->store, $this->logger, new Undoer( $this->store, $this->logger, $registry ), $registry );

			$plan = $rollback->plan( array( 'to' => '2026-01-01 12:00' ) );

			$this->assertCount( 3, $plan['runs'] );
			$this->assertSame( array( 1, 2, 2 ), array_column( $plan['runs'], 'changes' ) );
		}

		public function test_only_the_four_price_fields_can_be_listed(): void {
			Filters\expectApplied( 'activity_log_with_undo_product_fields' )->andReturn( array( '_stock', '_sale_price', 5 ) );

			$this->assertSame( array( '_sale_price' ), ProductPricesRecorder::fields() );
		}

		public function test_a_filter_can_leave_a_product_out(): void {
			Filters\expectApplied( 'activity_log_with_undo_log_product_prices' )->once()->andReturn( false );
			$this->product( 7, '1' );
			$this->change_price( 7, '2' );

			$this->assertCount( 0, $this->rows );
		}
	}

	/** Just enough of WC_Product: setters remember, save() writes. */
	final class FakeProduct {

		private $id;
		private $test;
		private $changes = array();

		public function __construct( $id, ProductPricesTest $test ) {
			$this->id   = (int) $id;
			$this->test = $test;
		}

		public function get_id() {
			return $this->id;
		}

		public function get_name() {
			return 'Product ' . $this->id;
		}

		public function is_type( $type ) {
			return in_array( 'simple', (array) $type, true );
		}

		public function set_regular_price( $value ) {
			$this->changes['_regular_price'] = $value;
		}

		public function set_sale_price( $value ) {
			$this->changes['_sale_price'] = $value;
		}

		public function set_date_on_sale_from( $value ) {
			$this->changes['_sale_price_dates_from'] = $value;
		}

		public function set_date_on_sale_to( $value ) {
			$this->changes['_sale_price_dates_to'] = $value;
		}

		public function save() {
			$this->test->save_product( $this->id, $this->changes );
		}
	}
}
