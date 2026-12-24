<?php
/**
 * What PHPStan needs to know about. Constants are optional and set in
 * wp-config.php, so the code only reads them behind defined(). The WooCommerce
 * symbols are the few the price recorder calls, behind function_exists().
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

// phpcs:ignoreFile -- Analysis only, never loaded by WordPress.

if ( ! class_exists( 'WC_Product' ) ) {
	class WC_Product {
		public function get_id(): int {
			return 0;
		}
		public function get_name(): string {
			return '';
		}
		/** @param string|string[] $type */
		public function is_type( $type ): bool {
			return false;
		}
		public function get_parent_id(): int {
			return 0;
		}
		/** @param string|int $value */
		public function set_regular_price( $value ): void {
		}
		/** @param string|int $value */
		public function set_sale_price( $value ): void {
		}
		/** @param string|int $value */
		public function set_date_on_sale_from( $value ): void {
		}
		/** @param string|int $value */
		public function set_date_on_sale_to( $value ): void {
		}
		public function save(): int {
			return 0;
		}
	}

	class WC_Product_Variable extends WC_Product {
		/** @param int $product */
		public static function sync( $product ): void {
		}
	}

	/** @return WC_Product|null|false */
	function wc_get_product( $product = false ) {
		return null;
	}

	/** @param array<string, mixed> $args */
	function wc_price( $price, $args = array() ): string {
		return '';
	}

	function wc_get_price_decimals(): int {
		return 2;
	}
}
