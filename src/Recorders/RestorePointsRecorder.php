<?php
/**
 * The entry a restore point leaves in the log.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Recorders;

use AryanX\Axle\ActivityLogWithUndo\Entry;

defined( 'ABSPATH' ) || exit;

/**
 * A restore point is a named marker in the log: "before the redesign", or
 * "before the import" when the plugin set it. It changes nothing, so it has no
 * Undo. Rolling back to it goes through the Roll back tab. This recorder hooks
 * into nothing; it gives the entry a name and a description.
 */
final class RestorePointsRecorder extends BaseRecorder {

	/**
	 * Recorder ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'restore_points';
	}

	/**
	 * Name on the settings screen.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Restore points', 'activity-log-with-undo' );
	}

	/**
	 * Restore points are always logged, so there is no switch for them.
	 *
	 * @return bool
	 */
	public function hidden(): bool {
		return true;
	}

	/**
	 * Events it logs, event => label.
	 *
	 * @return array<string, string>
	 */
	public function events(): array {
		return array( 'restore_point' => __( 'Restore point', 'activity-log-with-undo' ) );
	}

	/**
	 * Nothing to hook into.
	 */
	public function register(): void {
	}

	/**
	 * A marker cannot be undone.
	 *
	 * @param Entry $entry Entry.
	 * @return \WP_Error
	 */
	public function can_undo( Entry $entry ) {
		return self::refuse( __( 'A restore point is a marker, not a change. Roll back to it from the Roll back tab.', 'activity-log-with-undo' ) );
	}

	/**
	 * The entry itself changes nothing, so it always matches.
	 *
	 * @param Entry $entry Entry.
	 * @return mixed
	 */
	public function current_state( Entry $entry ) {
		return $entry->after();
	}

	/**
	 * Nothing to write.
	 *
	 * @param Entry $entry Entry.
	 * @return \WP_Error
	 */
	public function undo( Entry $entry ) {
		return $this->can_undo( $entry );
	}

	/**
	 * One line about the restore point.
	 *
	 * @param Entry $entry Entry.
	 * @return string
	 */
	public function describe( Entry $entry ): string {
		$after = (array) $entry->after();
		$name  = '' !== $entry->object_label ? $entry->object_label : (string) ( $after['name'] ?? '' );

		if ( ! empty( $after['auto'] ) ) {
			/* translators: %s: what the plugin saw coming, e.g. "an import". */
			return sprintf( __( 'Restore point set before %s', 'activity-log-with-undo' ), $name );
		}

		/* translators: %s: name of the restore point. */
		return sprintf( __( 'Restore point "%s"', 'activity-log-with-undo' ), $name );
	}
}
