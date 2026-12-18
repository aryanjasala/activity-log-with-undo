<?php
/**
 * One-time notices after an action.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Admin;

use AryanX\Axle\ActivityLogWithUndo\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the result of an undo for the next screen the user sees, so the
 * message can say exactly what happened without putting it in the URL.
 * The result of an undo from the admin bar waits for whatever screen loads
 * next; every other notice shows on the plugin's own screens.
 */
final class Notices implements Service {

	/**
	 * Shows waiting notices on other admin screens (after an undo from the admin bar).
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render_elsewhere' ) );
	}

	/**
	 * User meta key that holds a user's waiting notices, one row per notice.
	 */
	public const META_KEY = 'activity_log_with_undo_notice';

	/**
	 * How long a notice waits for the next screen, in seconds.
	 */
	private const LIFETIME = 300;

	/**
	 * Adds a notice for the current user.
	 *
	 * Each notice is its own row, added in one step, so two undos in the same second keep both messages.
	 *
	 * @param string                                 $type    success, warning, error or info.
	 * @param string                                 $message Message.
	 * @param array{label: string, url: string}|null $link  A link after the message, such as Redo.
	 */
	public static function add( string $type, string $message, ?array $link = null ): void {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}
		add_user_meta(
			$user_id,
			self::META_KEY,
			array(
				'type'    => in_array( $type, array( 'success', 'warning', 'error', 'info' ), true ) ? $type : 'info',
				'message' => $message,
				'link'    => $link && ! empty( $link['label'] ) && ! empty( $link['url'] ) ? array(
					'label' => (string) $link['label'],
					'url'   => (string) $link['url'],
				) : null,
				'time'    => time(),
			)
		);
	}

	/**
	 * Prints and clears the current user's notices.
	 */
	public static function render(): void {
		$user_id = get_current_user_id();
		$notices = $user_id ? get_user_meta( $user_id, self::META_KEY, false ) : array();
		if ( ! is_array( $notices ) || ! $notices ) {
			return;
		}
		delete_user_meta( $user_id, self::META_KEY );

		foreach ( $notices as $notice ) {
			if ( is_array( $notice ) && isset( $notice['message'] ) && (int) ( $notice['time'] ?? 0 ) + self::LIFETIME >= time() ) {
				$link = ! empty( $notice['link']['url'] ) ? sprintf( ' <a href="%1$s" class="alu-notice-link">%2$s</a>', esc_url( (string) $notice['link']['url'] ), esc_html( (string) $notice['link']['label'] ) ) : '';
				printf(
					'<div class="notice notice-%1$s is-dismissible alu-notice"><p>%2$s%3$s</p></div>',
					esc_attr( (string) $notice['type'] ),
					esc_html( (string) $notice['message'] ),
					$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
				);
			}
		}
	}

	/**
	 * Whether the current admin screen belongs to this plugin.
	 *
	 * @return bool
	 */
	public static function on_own_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen && false !== strpos( (string) $screen->id, LogPage::SLUG );
	}

	/**
	 * Prints waiting notices on any admin screen but the log, which prints its own.
	 */
	public function render_elsewhere(): void {
		if ( self::on_own_screen() ) {
			return;
		}
		self::render();
	}
}
