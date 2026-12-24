<?php
/**
 * Removes the Activity Log with Undo table, options and scheduled job, on every site.
 *
 * @package ActivityLogWithUndo
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// WP-CLI can uninstall while the plugin is still loaded: nothing may write after this.
defined( 'ACTIVITY_LOG_WITH_UNDO_UNINSTALLED' ) || define( 'ACTIVITY_LOG_WITH_UNDO_UNINSTALLED', true );

/**
 * Removes Activity Log with Undo data from the current site.
 */
function activity_log_with_undo_uninstall_site(): void {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the plugin's own table on uninstall.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'activity_log_with_undo' ) );

	delete_option( 'activity_log_with_undo_settings' );
	delete_option( 'activity_log_with_undo_db_version' );
	delete_option( 'activity_log_with_undo_cleanup' );
	delete_option( 'activity_log_with_undo_scrub' );
	delete_option( 'activity_log_with_undo_rollback_job' );
	delete_option( 'activity_log_with_undo_rollback_lock' );
	delete_option( 'activity_log_with_undo_alert_rules' );
	delete_option( 'activity_log_with_undo_alert_secrets' );
	delete_option( 'activity_log_with_undo_alert_state' );
	wp_unschedule_hook( 'activity_log_with_undo_alert_digest' );
	wp_unschedule_hook( 'activity_log_with_undo_alert_held' );
	wp_unschedule_hook( 'activity_log_with_undo_purge' );
	wp_unschedule_hook( 'activity_log_with_undo_cleanup' );
	// The "Get started" card's dismissal, kept per user.
	delete_metadata( 'user', 0, 'activity_log_with_undo_steps_dismissed', '', true );
	// Results of undos waiting for the next screen.
	delete_metadata( 'user', 0, 'activity_log_with_undo_notice', '', true );

	// Rate-limit counters, the cached table size and the locks of undos that were running.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_activity_log_with_undo_' ) . '%', $wpdb->esc_like( '_transient_timeout_activity_log_with_undo_' ) . '%', $wpdb->esc_like( 'activity_log_with_undo_undo_lock_' ) . '%' ) );
}

if ( is_multisite() ) {
	$activity_log_with_undo_offset = 0;
	do {
		$activity_log_with_undo_sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $activity_log_with_undo_offset,
			)
		);

		foreach ( $activity_log_with_undo_sites as $activity_log_with_undo_site ) {
			switch_to_blog( $activity_log_with_undo_site );
			activity_log_with_undo_uninstall_site();
			restore_current_blog();
		}

		$activity_log_with_undo_offset += 100;
	} while ( $activity_log_with_undo_sites );
} else {
	activity_log_with_undo_uninstall_site();
}

// Tables of sites deleted while the plugin was not loaded.
if ( is_multisite() ) {
	require_once __DIR__ . '/src/SiteTables.php';
	\AryanX\Axle\ActivityLogWithUndo\SiteTables::drop_orphaned();
}
