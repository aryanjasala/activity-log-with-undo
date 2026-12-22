<?php
/**
 * Keeps secrets out of the log.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo;

defined( 'ABSPATH' ) || exit;

/**
 * API keys, licence keys, passwords and webhook secrets live in options. The
 * log keeps a hash of such a value, never the value: the change is visible and
 * two states can be compared, but nobody who reads the log, an alert or a
 * database backup gets the secret. A change that held a secret cannot be undone.
 */
final class Secrets {

	/**
	 * Key of the marker stored in place of a secret value.
	 */
	public const MARKER = '__alu_secret';

	/**
	 * Option names and array keys that hold secrets. `*` matches anything, the match ignores case.
	 *
	 * @return string[]
	 */
	public static function patterns(): array {
		$defaults = array(
			'*pass*',
			'*secret*',
			'*token*',
			'*api_key*',
			'*apikey*',
			'*license*',
			'*licence*',
			'*salt*',
			'*private*',
			'*credential*',
			'mailserver_pass',
		);

		/**
		 * Filters the option names and array keys whose values are kept out of the log.
		 *
		 * A value under a matching name is stored as a hash. The entry says the value
		 * changed but not what it was, and it cannot be undone. Each item is a name,
		 * `*` matches anything, the match ignores case.
		 *
		 * @param string[] $patterns Default: pass, secret, token, api_key, license, salt and private names.
		 */
		$patterns = (array) apply_filters( 'activity_log_with_undo_secret_options', $defaults );

		return array_values(
			array_filter(
				array_map( 'strval', array_filter( $patterns, 'is_scalar' ) ),
				static function ( string $pattern ): bool {
					return '' !== $pattern;
				}
			)
		);
	}

	/**
	 * Whether a name holds a secret.
	 *
	 * @param string $name Option name or array key.
	 * @return bool
	 */
	public static function is_secret( string $name ): bool {
		$name = strtolower( $name );
		foreach ( self::patterns() as $pattern ) {
			$pattern = strtolower( $pattern );
			if ( $pattern === $name || ( false !== strpos( $pattern, '*' ) && preg_match( '/^' . str_replace( '\*', '.*', preg_quote( $pattern, '/' ) ) . '$/', $name ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The marker that stands in for a secret value.
	 *
	 * @param mixed $value The secret.
	 * @return array<string, string>
	 */
	public static function marker( $value ): array {
		return array( self::MARKER => substr( wp_hash( (string) maybe_serialize( $value ) ), 0, 12 ) );
	}

	/**
	 * Whether a value is a marker.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_marker( $value ): bool {
		return is_array( $value ) && isset( $value[ self::MARKER ] ) && 1 === count( $value );
	}

	/**
	 * Replaces the secrets in an option value.
	 *
	 * The whole value goes when the option's name is secret. Otherwise values
	 * under secret keys inside arrays go, at any depth.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 * @return array{0: mixed, 1: bool} The value to log, and whether anything was replaced.
	 */
	public static function redact( string $name, $value ): array {
		if ( self::is_empty( $value ) ) {
			return array( $value, false );
		}
		if ( self::is_secret( $name ) ) {
			return array( self::marker( $value ), true );
		}

		return self::walk( $value );
	}

	/**
	 * Replaces secrets under array keys, at any depth.
	 *
	 * @param mixed $value Value.
	 * @return array{0: mixed, 1: bool}
	 */
	private static function walk( $value ): array {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return array( $value, false );
		}

		$changed = false;
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && ! self::is_empty( $item ) && self::is_secret( $key ) ) {
				$value[ $key ] = self::marker( $item );
				$changed       = true;
				continue;
			}
			if ( is_array( $item ) || is_object( $item ) ) {
				list( $item, $inner ) = self::walk( $item );
				if ( $inner ) {
					$value[ $key ] = $item;
					$changed       = true;
				}
			}
		}

		return array( $value, $changed );
	}

	/**
	 * Nothing to hide in an empty value.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_empty( $value ): bool {
		return null === $value || false === $value || '' === $value || array() === $value;
	}

	/**
	 * A state with its markers replaced by a word, for screens, abilities and messages.
	 *
	 * @param mixed $state Decoded state.
	 * @return mixed
	 */
	public static function display( $state ) {
		if ( self::is_marker( $state ) ) {
			/* translators: %s: the last characters of a hash, so two values can be told apart. */
			return sprintf( __( '(hidden secret %s)', 'activity-log-with-undo' ), substr( (string) $state[ self::MARKER ], 0, 6 ) );
		}
		if ( is_array( $state ) ) {
			foreach ( $state as $key => $item ) {
				if ( is_array( $item ) ) {
					$state[ $key ] = self::display( $item );
				}
			}
		}

		return $state;
	}

	/**
	 * Whether a stored state holds a secret marker, for the one-time scrub and Site Health.
	 *
	 * @param string|null $stored Stored JSON.
	 * @return bool
	 */
	public static function stored_has_marker( ?string $stored ): bool {
		return null !== $stored && false !== strpos( $stored, self::MARKER );
	}
}
