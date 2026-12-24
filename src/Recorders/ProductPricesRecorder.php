<?php
/**
 * WooCommerce product prices.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Recorders;

use AryanX\Axle\ActivityLogWithUndo\Entry;
use AryanX\Axle\ActivityLogWithUndo\Logger;
use AryanX\Axle\ActivityLogWithUndo\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Logs changes to the regular price, sale price and sale dates of products and
 * variations, one entry per product.
 *
 * It watches the post meta, which every route writes: the product screen, quick
 * and bulk edit, the REST API, importers that use WooCommerce and importers
 * that write meta on their own. The values from before the first write are kept,
 * and compared with the values after the product was saved, or at the end of
 * the request.
 *
 * Undo goes through WooCommerce (set, then save()), so the active price, the
 * product lookup table and the caches follow.
 */
final class ProductPricesRecorder extends BaseRecorder {

	public const EVENT = 'product_price_changed';

	/**
	 * Meta keys watched, with the WC_Product property each one is.
	 */
	public const FIELDS = array(
		'_regular_price'         => 'regular_price',
		'_sale_price'            => 'sale_price',
		'_sale_price_dates_from' => 'date_on_sale_from',
		'_sale_price_dates_to'   => 'date_on_sale_to',
	);

	/**
	 * Post types that have prices.
	 */
	private const TYPES = array( 'product', 'product_variation' );

	/**
	 * Actions of WooCommerce's sale schedule.
	 */
	private const SCHEDULE_HOOKS = array( 'woocommerce_scheduled_sales', 'wc_product_start_scheduled_sale', 'wc_product_end_scheduled_sale' );

	/**
	 * Most products held before the finished ones are written, so an import of many rows stays small in memory.
	 */
	private const HOLD = 200;

	/**
	 * Products whose prices are being written: the values from before, keyed by `blog:post ID`.
	 *
	 * @var array<string, array{blog: int, id: int, before: array<string, string>, schedule: bool}>
	 */
	private array $pending = array();

	/**
	 * Entries written in this request, so a product saved twice is one entry.
	 *
	 * @var array<string, array{entry: int, set: string, before: array<string, string>}>
	 */
	private array $written = array();

	/**
	 * Products created in this request. Their first price is part of creating them.
	 *
	 * @var array<string, bool>
	 */
	private array $created = array();

	/**
	 * Recorder ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'product_prices';
	}

	/**
	 * Name on the settings screen.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Product prices', 'activity-log-with-undo' );
	}

	/**
	 * Without WooCommerce there is nothing to switch on.
	 *
	 * @return bool
	 */
	public function hidden(): bool {
		return ! self::woocommerce();
	}

	/**
	 * Events it logs, event => label.
	 *
	 * @return array<string, string>
	 */
	public function events(): array {
		return array( self::EVENT => __( 'Product price changed', 'activity-log-with-undo' ) );
	}

	/**
	 * Hooks into price writes, only with WooCommerce.
	 */
	public function register(): void {
		if ( ! self::woocommerce() ) {
			return;
		}

		add_action( 'add_post_meta', array( $this, 'before_add' ), 1, 2 );
		add_action( 'update_post_meta', array( $this, 'before_write' ), 1, 3 );
		add_action( 'delete_post_meta', array( $this, 'before_write' ), 1, 3 );
		add_action( 'transition_post_status', array( $this, 'status_changed' ), 10, 3 );
		add_action( 'woocommerce_after_product_object_save', array( $this, 'saved' ), 100 );
		add_action( 'shutdown', array( $this, 'flush' ) );
	}

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public static function woocommerce(): bool {
		return function_exists( 'wc_get_product' );
	}

	/**
	 * The meta keys watched.
	 *
	 * @return string[]
	 */
	public static function fields(): array {
		$all = array_keys( self::FIELDS );

		/**
		 * Filters which price fields are logged, by meta key. Only regular price,
		 * sale price and the two sale dates can be listed; anything else is dropped,
		 * and an empty list means all four.
		 *
		 * @param string[] $fields Default: _regular_price, _sale_price, _sale_price_dates_from, _sale_price_dates_to.
		 */
		$fields = (array) apply_filters( 'activity_log_with_undo_product_fields', $all );
		$fields = array_values( array_intersect( $all, array_map( 'strval', array_filter( $fields, 'is_string' ) ) ) );

		return $fields ? $fields : $all;
	}

	/**
	 * Most prices one request of a roll back puts back.
	 *
	 * @return int
	 */
	public static function undo_batch(): int {
		/**
		 * Filters how many prices one request of a roll back puts back, and past how
		 * many prices an Undo opens the roll back preview instead of running at once.
		 *
		 * @param int $size Default 50, between 1 and 200.
		 */
		return max( 1, min( 200, (int) apply_filters( 'activity_log_with_undo_price_undo_batch', 50 ) ) );
	}

	/**
	 * A meta value is about to be added.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 */
	public function before_add( $post_id, $meta_key ): void {
		$this->before_write( 0, $post_id, $meta_key );
	}

	/**
	 * A meta value is about to change: keeps the prices as they are now.
	 *
	 * @param mixed  $meta_id  Meta ID or IDs.
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 */
	public function before_write( $meta_id, $post_id, $meta_key ): void {
		if ( ! isset( self::FIELDS[ (string) $meta_key ] ) ) {
			return;
		}
		$post_id = (int) $post_id;
		$key     = get_current_blog_id() . ':' . $post_id;
		if ( $post_id <= 0 || isset( $this->pending[ $key ] ) || ! in_array( get_post_type( $post_id ), self::TYPES, true ) ) {
			return;
		}
		if ( count( $this->pending ) >= self::HOLD ) {
			$this->flush();
		}

		$this->pending[ $key ] = array(
			'blog'     => get_current_blog_id(),
			'id'       => $post_id,
			'before'   => self::read( $post_id, self::fields() ),
			'schedule' => self::by_schedule(),
		);
	}

	/**
	 * A product left the draft a new one starts as, so its prices are new too.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 */
	public function status_changed( $new_status, $old_status, $post ): void {
		if ( in_array( $old_status, array( 'new', 'auto-draft', 'importing' ), true ) && $post instanceof \WP_Post && in_array( $post->post_type, self::TYPES, true ) ) {
			$this->created[ get_current_blog_id() . ':' . $post->ID ] = true;
		}
	}

	/**
	 * WooCommerce saved a product: its prices are final.
	 *
	 * @param mixed $product Product.
	 */
	public function saved( $product ): void {
		if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
			$this->write( get_current_blog_id() . ':' . (int) $product->get_id() );
		}
	}

	/**
	 * Writes the changes still held.
	 */
	public function flush(): void {
		foreach ( array_keys( $this->pending ) as $key ) {
			$this->write( (string) $key );
		}
	}

	/**
	 * Logs the change of one product, if its prices differ from before.
	 *
	 * @param string $key `blog:post ID`.
	 */
	private function write( string $key ): void {
		if ( ! isset( $this->pending[ $key ] ) ) {
			return;
		}
		$held = $this->pending[ $key ];
		unset( $this->pending[ $key ] );
		if ( isset( $this->created[ $key ] ) ) {
			return;
		}

		$switched = is_multisite() && get_current_blog_id() !== $held['blog'];
		if ( $switched ) {
			switch_to_blog( $held['blog'] );
		}
		$this->write_here( $key, $held );
		if ( $switched ) {
			restore_current_blog();
		}
	}

	/**
	 * Logs a held change on the current site.
	 *
	 * @param string $key  `blog:post ID`.
	 * @param array  $held The held change.
	 */
	private function write_here( string $key, array $held ): void {
		$product = wc_get_product( $held['id'] );
		if ( ! $product || $product->is_type( array( 'variable', 'grouped' ) ) ) {
			return;
		}

		// A second save of the same product belongs to the entry of the first.
		$earlier = $this->written[ $key ] ?? null;
		if ( $earlier && ( $this->logger->undoing() || $this->logger->current_change_set() !== $earlier['set'] || $held['schedule'] ) ) {
			$earlier = null;
		}
		$before = $earlier ? $earlier['before'] : $held['before'];
		$after  = self::read( $held['id'], array_keys( $before ) );
		if ( self::same( $before, $after ) && ! $earlier ) {
			return;
		}
		if ( $earlier ) {
			$this->logger->update_after( $earlier['entry'], $after );
			return;
		}

		/**
		 * Filters whether a price change is logged.
		 *
		 * @param bool        $log     Default true.
		 * @param \WC_Product $product The product or variation.
		 */
		if ( ! apply_filters( 'activity_log_with_undo_log_product_prices', true, $product ) ) {
			return;
		}

		$data = array(
			'event'        => self::EVENT,
			'recorder'     => $this->id(),
			'object_type'  => $product->is_type( 'variation' ) ? 'product_variation' : 'product',
			'object_id'    => (string) $held['id'],
			'object_label' => $product->get_name(),
			'before'       => $before,
			'after'        => $after,
			'undoable'     => ! $held['schedule'],
			// A bulk edit of 400 products stays one change set.
			'set_size'     => Store::MAX_PER_PAGE,
		);
		if ( $held['schedule'] ) {
			$data['change_set'] = str_replace( '-', '', wp_generate_uuid4() );
		}

		$id = $this->logger->log( $data );
		if ( $id && ! $held['schedule'] && ! $this->logger->undoing() ) {
			$this->written[ $key ] = array(
				'entry'  => $id,
				'set'    => $this->logger->current_change_set(),
				'before' => $before,
			);
		}
	}

	/**
	 * Whether WooCommerce's sale schedule is writing.
	 *
	 * @return bool
	 */
	private static function by_schedule(): bool {
		foreach ( self::SCHEDULE_HOOKS as $hook ) {
			if ( doing_action( $hook ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The stored values, as they are in post meta ('' when there is none).
	 *
	 * @param int      $post_id Post ID.
	 * @param string[] $keys    Meta keys.
	 * @return array<string, string>
	 */
	private static function read( int $post_id, array $keys ): array {
		$state = array();
		foreach ( $keys as $key ) {
			$state[ $key ] = (string) get_post_meta( $post_id, $key, true );
		}

		return $state;
	}

	/**
	 * Whether two states mean the same prices: 20 and 20.00 do. Compared as text, never as floats.
	 *
	 * @param array $a One state.
	 * @param array $b The other.
	 * @return bool
	 */
	public static function same( array $a, array $b ): bool {
		$plain = static function ( array $state ): array {
			foreach ( $state as $key => $value ) {
				$value = (string) $value;
				if ( preg_match( '/^-?\d*\.\d+$/', $value ) || preg_match( '/^-?\d+\.$/', $value ) ) {
					$value = rtrim( rtrim( $value, '0' ), '.' );
				}
				$state[ $key ] = '' !== $value && '.' === $value[0] ? '0' . $value : $value;
			}
			ksort( $state );

			return $state;
		};

		return $plain( $a ) === $plain( $b );
	}

	/**
	 * Prices changed by the sale schedule are left as they are.
	 *
	 * @param Entry $entry Entry.
	 * @return true|\WP_Error
	 */
	public function can_undo( Entry $entry ) {
		if ( ! $entry->undoable ) {
			return self::refuse( __( 'The sale schedule made this change, so it is left as it is.', 'activity-log-with-undo' ) );
		}
		if ( ! self::woocommerce() ) {
			return self::refuse( __( 'WooCommerce is not active, so the price cannot be put back.', 'activity-log-with-undo' ) );
		}
		$product = wc_get_product( (int) $entry->object_id );
		if ( ! $product ) {
			return self::refuse( __( 'The product has been deleted.', 'activity-log-with-undo' ) );
		}
		if ( $product->is_type( array( 'variable', 'grouped' ) ) ) {
			return self::refuse( __( 'The product type changed, and it has no price of its own now.', 'activity-log-with-undo' ) );
		}

		$before  = (array) $entry->before();
		$current = self::read( $product->get_id(), array_keys( self::FIELDS ) );
		$target  = array_intersect_key( $before, self::FIELDS ) + $current;
		if ( '' !== $target['_sale_price'] && ( '' === $target['_regular_price'] || (float) $target['_sale_price'] >= (float) $target['_regular_price'] ) ) {
			return self::refuse( __( 'WooCommerce does not keep a sale price that is not below the regular price, so these prices cannot be put back.', 'activity-log-with-undo' ) );
		}

		return true;
	}

	/**
	 * A roll back or a bulk undo leaves a product whose price changed since, and puts back the rest.
	 *
	 * @param Entry $entry Entry.
	 * @return bool
	 */
	public function leaves_changed( Entry $entry ): bool {
		return true;
	}

	/**
	 * The stored prices now. Equal prices written another way (20 and 20.00) count as unchanged.
	 *
	 * @param Entry $entry Entry.
	 * @return mixed
	 */
	public function current_state( Entry $entry ) {
		$after = (array) $entry->after();
		if ( ! self::woocommerce() || ! get_post( (int) $entry->object_id ) ) {
			return null;
		}
		$current = self::read( (int) $entry->object_id, array_keys( array_intersect_key( $after, self::FIELDS ) ) );

		return self::same( $current, $after ) ? $after : $current;
	}

	/**
	 * Puts the four values back through WooCommerce.
	 *
	 * @param Entry $entry Entry.
	 * @return true|\WP_Error
	 */
	public function undo( Entry $entry ) {
		$can = $this->can_undo( $entry );
		if ( true !== $can ) {
			return $can;
		}

		$product = wc_get_product( (int) $entry->object_id );
		if ( ! $product ) {
			return self::refuse( __( 'The product has been deleted.', 'activity-log-with-undo' ) );
		}
		$before = array_intersect_key( (array) $entry->before(), self::FIELDS );
		foreach ( $before as $key => $value ) {
			$prop  = self::FIELDS[ $key ];
			$value = (string) $value;
			// The sale dates are timestamps: a number is read as UTC, so the second stays the same.
			if ( 0 === strpos( $prop, 'date_' ) && ctype_digit( $value ) ) {
				$value = (int) $value;
			}
			$product->{"set_$prop"}( $value );
		}
		$product->save();

		$parent = $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : 0;
		if ( $parent ) {
			\WC_Product_Variable::sync( $parent );
		}

		if ( ! self::same( self::read( $product->get_id(), array_keys( $before ) ), $before ) ) {
			return self::refuse( __( 'WooCommerce did not keep the old prices. Check the product.', 'activity-log-with-undo' ) );
		}

		return true;
	}

	/**
	 * One line: "Blue shirt: price $20.00 to $40.00".
	 *
	 * @param Entry $entry Entry.
	 * @return string
	 */
	public function describe( Entry $entry ): string {
		$before = (array) $entry->before();
		$after  = (array) $entry->after();
		$parts  = array();
		$names  = array(
			/* translators: 1: old value, 2: new value. */
			'_regular_price'         => __( 'price %1$s to %2$s', 'activity-log-with-undo' ),
			/* translators: 1: old value, 2: new value. */
			'_sale_price'            => __( 'sale price %1$s to %2$s', 'activity-log-with-undo' ),
			/* translators: 1: old value, 2: new value. */
			'_sale_price_dates_from' => __( 'sale start %1$s to %2$s', 'activity-log-with-undo' ),
			/* translators: 1: old value, 2: new value. */
			'_sale_price_dates_to'   => __( 'sale end %1$s to %2$s', 'activity-log-with-undo' ),
		);
		foreach ( $names as $key => $text ) {
			if ( isset( $before[ $key ], $after[ $key ] ) && ! self::same( array( $before[ $key ] ), array( $after[ $key ] ) ) ) {
				$parts[] = sprintf( $text, self::format( $key, (string) $before[ $key ] ), self::format( $key, (string) $after[ $key ] ) );
			}
		}
		if ( ! $parts ) {
			$parts[] = __( 'prices saved, no difference', 'activity-log-with-undo' );
		}
		$line = $entry->object_label . ': ' . implode( ', ', $parts );

		/* translators: %s: what changed. */
		return $entry->undoable ? $line : sprintf( __( '%s (by the sale schedule)', 'activity-log-with-undo' ), $line );
	}

	/**
	 * A stored value for people: money in the shop's currency format, a date in the site's.
	 *
	 * Money keeps every decimal that is stored, even more than the shop shows.
	 *
	 * @param string $key   Meta key.
	 * @param string $value Stored value.
	 * @return string Plain text.
	 */
	public static function format( string $key, string $value ): string {
		if ( '' === $value ) {
			return __( 'none', 'activity-log-with-undo' );
		}
		if ( 0 === strpos( $key, '_sale_price_dates' ) ) {
			return ctype_digit( $value ) ? (string) wp_date( (string) get_option( 'date_format' ), (int) $value ) : $value;
		}
		if ( ! function_exists( 'wc_price' ) || ! is_numeric( $value ) ) {
			return $value;
		}
		$point = strpos( $value, '.' );
		$held  = false === $point ? 0 : strlen( rtrim( substr( $value, $point + 1 ), '0' ) );

		return trim( html_entity_decode( wp_strip_all_tags( wc_price( (float) $value, array( 'decimals' => max( wc_get_price_decimals(), $held ) ) ) ), ENT_QUOTES, 'UTF-8' ) );
	}
}
