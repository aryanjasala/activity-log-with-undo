<?php
/**
 * Named moments to roll back to.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo;

defined( 'ABSPATH' ) || exit;

/**
 * A restore point is an entry in the log with a name. Rolling back to it is a
 * roll back to the moment it was set, with the same preview, conflict check
 * and one Redo. A person sets one by hand ("before the redesign"). The plugin
 * sets one on its own, at most one per hour, just before an import, a plugin or
 * theme update, or a bulk edit, so there is a line to come back to.
 */
final class RestorePoints implements Service {

	public const RECORDER = 'restore_points';
	public const EVENT    = 'restore_point';
	public const GUARD    = 'activity_log_with_undo_point_auto';

	/**
	 * Entries.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Writes entries.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Saved settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Sets up restore points.
	 *
	 * @param Store    $store    Entries.
	 * @param Logger   $logger   Writes entries.
	 * @param Settings $settings Saved settings.
	 */
	public function __construct( Store $store, Logger $logger, Settings $settings ) {
		$this->store    = $store;
		$this->logger   = $logger;
		$this->settings = $settings;
	}

	/**
	 * Hooks the moments before a risky job.
	 */
	public function register(): void {
		add_filter( 'upgrader_pre_install', array( $this, 'before_update' ), 1 );
		add_action( 'check_admin_referer', array( $this, 'before_bulk_action' ), 1, 2 );
		// The labels are translated, which must wait for init.
		add_action( 'init', array( $this, 'hook_triggers' ), 1 );
	}

	/**
	 * Hooks the actions that announce an import.
	 */
	public function hook_triggers(): void {
		/**
		 * Filters the actions that make the plugin set a restore point before the job they announce.
		 *
		 * The plugin sets at most one per hour, so a long import does not fill the log. Add
		 * the action your importer fires before it writes anything.
		 *
		 * @param array $triggers Action name => what is about to happen, e.g. "an import".
		 */
		$triggers = (array) apply_filters(
			'activity_log_with_undo_restore_point_triggers',
			array(
				'import_start'                             => __( 'an import', 'activity-log-with-undo' ),
				'pmxi_before_xml_import'                   => __( 'an import', 'activity-log-with-undo' ),
				'woocommerce_product_import_before_import' => __( 'a product import', 'activity-log-with-undo' ),
			)
		);
		foreach ( $triggers as $hook => $label ) {
			if ( is_string( $hook ) && '' !== $hook && is_scalar( $label ) ) {
				add_action(
					$hook,
					function () use ( $label ): void {
						$this->automatic( (string) $label );
					},
					1,
					0
				);
			}
		}
	}

	/**
	 * Before a plugin or theme update.
	 *
	 * @param mixed $response Result so far; returned untouched.
	 * @return mixed
	 */
	public function before_update( $response ) {
		$this->automatic( __( 'an update', 'activity-log-with-undo' ) );

		return $response;
	}

	/**
	 * Before a bulk action on a list of posts.
	 *
	 * @param mixed $action WordPress nonce action.
	 * @param mixed $result Whether the check passed.
	 */
	public function before_bulk_action( $action, $result ): void {
		if ( ! $result || ! is_string( $action ) ) {
			return;
		}

		/**
		 * Filters the bulk actions on the core list screens that make the plugin set a restore point first.
		 *
		 * Each item is the nonce action of the screen's bulk form. Bulk actions on
		 * this plugin's own screens never set one.
		 *
		 * @param string[] $actions Default: bulk-posts, bulk-plugins, bulk-users, bulk-media, bulk-comments.
		 */
		$actions = (array) apply_filters( 'activity_log_with_undo_restore_point_bulk_actions', array( 'bulk-posts', 'bulk-plugins', 'bulk-users', 'bulk-media', 'bulk-comments' ) );
		if ( in_array( $action, $actions, true ) ) {
			$this->automatic( __( 'a bulk action', 'activity-log-with-undo' ) );
		}
	}

	/**
	 * Whether the plugin sets restore points on its own.
	 *
	 * @return bool
	 */
	public function automatic_on(): bool {
		/**
		 * Filters whether the plugin sets restore points before imports, updates and bulk edits.
		 *
		 * @param bool $on Default true, or the saved setting.
		 */
		return (bool) apply_filters( 'activity_log_with_undo_restore_points_auto', (bool) $this->settings->get( 'restore_points' ) );
	}

	/**
	 * Seconds between two restore points the plugin sets on its own.
	 *
	 * @return int
	 */
	public static function interval(): int {
		/**
		 * Filters how many seconds pass between two restore points the plugin sets on its own.
		 *
		 * Only one is set in that time, however many imports, updates and bulk edits run.
		 *
		 * @param int $seconds Default 3600.
		 */
		return max( MINUTE_IN_SECONDS, (int) apply_filters( 'activity_log_with_undo_restore_point_interval', HOUR_IN_SECONDS ) );
	}

	/**
	 * Sets a restore point before a risky job, unless one was set lately.
	 *
	 * @param string $what What is about to happen, e.g. "an import".
	 * @return int Entry ID, or 0 when none was set.
	 */
	public function automatic( string $what ): int {
		if ( ! $this->automatic_on() || false !== get_transient( self::GUARD ) ) {
			return 0;
		}
		set_transient( self::GUARD, time(), self::interval() );

		return $this->create( $what, true );
	}

	/**
	 * Sets a restore point.
	 *
	 * @param string $name Name, such as "before the redesign". For an automatic point, what is about to happen.
	 * @param bool   $auto Whether the plugin set it.
	 * @return int Entry ID, or 0 when nothing was logged.
	 */
	public function create( string $name, bool $auto = false ): int {
		$name = trim( wp_html_excerpt( sanitize_text_field( $name ), 100 ) );
		if ( '' === $name ) {
			$name = wp_date( 'j M Y H:i' );
		}

		$id = $this->logger->log(
			array(
				'event'        => self::EVENT,
				'recorder'     => self::RECORDER,
				'object_type'  => 'restore_point',
				'object_id'    => $name,
				'object_label' => $name,
				'before'       => null,
				'after'        => array(
					'name' => $name,
					'auto' => $auto,
				),
				'undoable'     => false,
				// A point is not part of the change set of the job after it, which an undo would otherwise touch.
				'change_set'   => str_replace( '-', '', wp_generate_uuid4() ),
			)
		);

		if ( $id ) {
			/**
			 * Fires after a restore point is set.
			 *
			 * @param int    $entry_id Entry ID of the point.
			 * @param string $name     Its name.
			 * @param bool   $auto     Whether the plugin set it before a job, and not a person.
			 */
			do_action( 'activity_log_with_undo_restore_point_created', $id, $name, $auto );
		}

		return $id;
	}

	/**
	 * Restore points, newest first.
	 *
	 * @param int $limit Most to return.
	 * @return Entry[]
	 */
	public function all( int $limit = 20 ): array {
		return $this->store->find(
			array(
				'recorder' => self::RECORDER,
				'event'    => self::EVENT,
				'per_page' => max( 1, min( Store::MAX_PER_PAGE, $limit ) ),
			)
		)['entries'];
	}

	/**
	 * One restore point.
	 *
	 * @param int $id Entry ID.
	 * @return Entry|null
	 */
	public function get( int $id ): ?Entry {
		$entry = $this->store->get( $id );

		return $entry && self::RECORDER === $entry->recorder && self::EVENT === $entry->event ? $entry : null;
	}

	/**
	 * How much changed since a restore point.
	 *
	 * @param Entry $point The restore point.
	 * @return array{total: int, undoable: int}
	 */
	public function since( Entry $point ): array {
		$args = array(
			'min_id'   => $point->id + 1,
			'per_page' => 1,
		);

		return array(
			'total'    => $this->store->find( $args )['total'],
			'undoable' => $this->store->find( $args + array( 'undoable' => true ) )['total'],
		);
	}

	/**
	 * Whether the entry says the plugin set the point, and not a person.
	 *
	 * @param Entry $point The restore point.
	 * @return bool
	 */
	public static function is_automatic( Entry $point ): bool {
		return ! empty( ( (array) $point->after() )['auto'] );
	}
}
