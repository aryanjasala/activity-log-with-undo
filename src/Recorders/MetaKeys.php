<?php
/**
 * Which custom fields of a post are logged.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Recorders;

defined( 'ABSPATH' ) || exit;

/**
 * A post has dozens of meta keys that change on every request (edit locks,
 * caches, counters). Only the ones on this list are logged: the title and
 * description of the common SEO plugins, ACF fields, and any keys a site adds.
 */
final class MetaKeys {

	/**
	 * Keys of the common SEO plugins. `*` matches anything.
	 */
	public const DEFAULTS = array(
		'_yoast_wpseo_title',
		'_yoast_wpseo_metadesc',
		'_yoast_wpseo_focuskw',
		'_yoast_wpseo_canonical',
		'_yoast_wpseo_meta-robots-noindex',
		'rank_math_title',
		'rank_math_description',
		'rank_math_focus_keyword',
		'rank_math_canonical_url',
		'rank_math_robots',
		'_aioseo_title',
		'_aioseo_description',
		'_seopress_titles_title',
		'_seopress_titles_desc',
	);

	/**
	 * The patterns in force: the defaults, the keys a person added, and the filter.
	 *
	 * @param string[] $custom Keys added on the settings screen.
	 * @param int      $post_id Post the key belongs to.
	 * @return string[]
	 */
	public static function patterns( array $custom, int $post_id = 0 ): array {
		/**
		 * Filters the post meta keys whose changes are logged, and put back by Undo.
		 *
		 * `*` matches anything. Keys that change on every request, such as edit
		 * locks, caches and counters, should stay out.
		 *
		 * @param string[] $patterns Default: SEO plugin keys, plus the keys added on the settings screen.
		 * @param int      $post_id  The post.
		 */
		$patterns = (array) apply_filters( 'activity_log_with_undo_meta_keys', array_merge( self::DEFAULTS, $custom ), $post_id );

		return array_values(
			array_filter(
				array_map( 'strval', $patterns ),
				static function ( string $pattern ): bool {
					return '' !== $pattern;
				}
			)
		);
	}

	/**
	 * Whether a key is logged.
	 *
	 * @param string   $key     Meta key.
	 * @param int      $post_id Post ID.
	 * @param string[] $custom  Keys added on the settings screen.
	 * @return bool
	 */
	public static function allowed( string $key, int $post_id, array $custom = array() ): bool {
		if ( '' === $key || in_array( $key, array( '_edit_lock', '_edit_last', '_thumbnail_id', '_wp_page_template' ), true ) ) {
			return false;
		}
		if ( OptionsRecorder::matches_any( $key, self::patterns( $custom, $post_id ) ) ) {
			return true;
		}

		/**
		 * Filters whether ACF fields are logged.
		 *
		 * An ACF field is a meta key whose companion key (the same name with a leading underscore) holds a field key starting with `field_`.
		 *
		 * @param bool   $on  Default true.
		 * @param string $key Meta key.
		 */
		if ( '_' !== $key[0] && apply_filters( 'activity_log_with_undo_meta_acf', true, $key ) ) {
			$ref = get_post_meta( $post_id, '_' . $key, true );

			return is_string( $ref ) && 0 === strpos( $ref, 'field_' );
		}

		return false;
	}

	/**
	 * Largest value logged, in bytes once serialized.
	 *
	 * @return int
	 */
	public static function value_limit(): int {
		/**
		 * Filters the largest custom field value that is logged, in bytes.
		 *
		 * A larger value is not logged, so a page builder's blob does not fill the log.
		 *
		 * @param int $bytes Default 8192, between 256 and 262144.
		 */
		return max( 256, min( 262144, (int) apply_filters( 'activity_log_with_undo_meta_value_limit', 8192 ) ) );
	}

	/**
	 * Cleans a list of keys typed on the settings screen.
	 *
	 * @param mixed $raw One key or pattern per line, or an array of them.
	 * @return string[]
	 */
	public static function sanitize( $raw ): array {
		$lines = is_array( $raw ) ? $raw : preg_split( '/[\r\n,]+/', (string) $raw );
		$out   = array();
		foreach ( (array) $lines as $line ) {
			$key = preg_replace( '/[^A-Za-z0-9_\-*:.]/', '', trim( (string) $line ) );
			if ( '' !== $key && strlen( $key ) <= 191 ) {
				$out[ $key ] = $key;
			}
		}

		return array_slice( array_values( $out ), 0, 100 );
	}
}
