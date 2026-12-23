<?php
/**
 * `wp activity-log-with-undo` commands.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Cli;

use AryanX\Axle\ActivityLogWithUndo\Abilities;
use AryanX\Axle\ActivityLogWithUndo\Cleanup;
use AryanX\Axle\ActivityLogWithUndo\Recorders\Registry;
use AryanX\Axle\ActivityLogWithUndo\Retention;
use AryanX\Axle\ActivityLogWithUndo\Rollback;
use AryanX\Axle\ActivityLogWithUndo\Settings;
use AryanX\Axle\ActivityLogWithUndo\Store;
use AryanX\Axle\ActivityLogWithUndo\Undoer;

defined( 'ABSPATH' ) || exit;

/**
 * Lists, shows and undoes logged changes, deletes old entries and changes settings.
 */
final class Command {

	/**
	 * Entries.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Recorders.
	 *
	 * @var Registry
	 */
	private Registry $registry;

	/**
	 * Reverses changes.
	 *
	 * @var Undoer
	 */
	private Undoer $undoer;

	/**
	 * Deletes old entries.
	 *
	 * @var Retention
	 */
	private Retention $retention;

	/**
	 * Saved settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Entry details, shared with the abilities.
	 *
	 * @var Abilities
	 */
	private Abilities $abilities;

	/**
	 * Deletes entries of options that are not logged any more.
	 *
	 * @var Cleanup|null
	 */
	private ?Cleanup $cleanup;

	/**
	 * Rolls the site back to a moment.
	 *
	 * @var Rollback|null
	 */
	private ?Rollback $rollback;

	/**
	 * Sets up the command.
	 *
	 * @param Store     $store     Entries.
	 * @param Registry  $registry  Recorders.
	 * @param Undoer    $undoer    Reverses changes.
	 * @param Retention $retention Deletes old entries.
	 * @param Settings  $settings  Saved settings.
	 * @param Abilities $abilities Entry details.
	 * @param Cleanup   $cleanup   Deletes entries of options that are not logged any more.
	 * @param Rollback  $rollback  Rolls the site back to a moment.
	 */
	public function __construct( Store $store, Registry $registry, Undoer $undoer, Retention $retention, Settings $settings, Abilities $abilities, ?Cleanup $cleanup = null, ?Rollback $rollback = null ) {
		$this->store     = $store;
		$this->registry  = $registry;
		$this->undoer    = $undoer;
		$this->retention = $retention;
		$this->settings  = $settings;
		$this->abilities = $abilities;
		$this->cleanup   = $cleanup;
		$this->rollback  = $rollback;
	}

	/**
	 * The user ID from --by, or '' for everyone.
	 *
	 * The flag is not called --user: WP-CLI keeps --user for itself, signs that
	 * user in, and never passes it on to the command.
	 *
	 * @param array $assoc_args Named arguments.
	 * @return int|string
	 */
	private function user_filter( array $assoc_args ) {
		if ( ! isset( $assoc_args['by'] ) ) {
			return '';
		}

		$value = (string) $assoc_args['by'];
		$found = is_numeric( $value ) ? get_userdata( (int) $value ) : get_user_by( 'login', $value );
		if ( ! $found && ! is_numeric( $value ) ) {
			$found = get_user_by( 'email', $value );
		}
		if ( ! $found ) {
			\WP_CLI::error( 'No such user.' );
		}

		return $found->ID;
	}

	/**
	 * Lists logged changes, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--event=<event>]
	 * : Only this event, e.g. option_updated, plugin_deactivated, post_trashed.
	 *
	 * [--by=<user>]
	 * : Only changes by this user: ID, login or email.
	 *
	 * [--via=<via>]
	 * : Only changes made through admin, rest, app-password, cli, cron, xmlrpc or ability.
	 *
	 * [--object-type=<type>]
	 * : Only this kind of object, e.g. option, plugin, user, post, page, category, menu.
	 *
	 * [--object=<object>]
	 * : Object ID or name, or part of the name.
	 *
	 * [--since=<date>]
	 * : Only changes on or after this date, e.g. 2026-10-01 or "2 days ago".
	 *
	 * [--until=<date>]
	 * : Only changes on or before this date.
	 *
	 * [--search=<text>]
	 * : Search names and events.
	 *
	 * [--undoable]
	 * : Only changes that can still be undone.
	 *
	 * [--per-page=<number>]
	 * : How many. Default 50, at most 500.
	 *
	 * [--page=<number>]
	 * : Page. Default 1.
	 *
	 * [--fields=<fields>]
	 * : Fields to show. Default id,created,user,via,description,undoable,undone_by.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, count or ids.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp activity-log-with-undo list --since="1 day ago" --undoable
	 *     wp activity-log-with-undo list --event=option_updated --format=json
	 *     wp activity-log-with-undo list --by=editor --since="1 week ago"
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function list_entries( array $args, array $assoc_args ): void {
		$user = $this->user_filter( $assoc_args );

		$found  = $this->store->find(
			array(
				'event'       => (string) ( $assoc_args['event'] ?? '' ),
				'via'         => (string) ( $assoc_args['via'] ?? '' ),
				'object_type' => (string) ( $assoc_args['object-type'] ?? '' ),
				'object'      => (string) ( $assoc_args['object'] ?? '' ),
				'user'        => $user,
				'since'       => Abilities::date( (string) ( $assoc_args['since'] ?? '' ) ),
				'until'       => Abilities::date( (string) ( $assoc_args['until'] ?? '' ), true ),
				'search'      => (string) ( $assoc_args['search'] ?? '' ),
				'undoable'    => \WP_CLI\Utils\get_flag_value( $assoc_args, 'undoable', false ),
				'per_page'    => (int) ( $assoc_args['per-page'] ?? 50 ),
				'page'        => (int) ( $assoc_args['page'] ?? 1 ),
			)
		);
		$format = (string) ( $assoc_args['format'] ?? 'table' );

		if ( 'count' === $format ) {
			\WP_CLI::line( (string) $found['total'] );
			return;
		}
		if ( 'ids' === $format ) {
			\WP_CLI::line(
				implode(
					' ',
					array_map(
						static function ( $entry ) {
							return $entry->id;
						},
						$found['entries']
					)
				)
			);
			return;
		}

		$rows   = array_map( array( $this->abilities, 'summary' ), $found['entries'] );
		$fields = isset( $assoc_args['fields'] ) ? explode( ',', (string) $assoc_args['fields'] ) : array( 'id', 'created', 'user', 'via', 'description', 'undoable', 'undone_by' );
		\WP_CLI\Utils\format_items( $format, $rows, $fields );
	}

	/**
	 * Lists the changes to one post that revisions do not keep.
	 *
	 * Status, slug, author, template, featured image, terms, sticky and
	 * password changes, newest first. The editor panel shows the same list.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : Post ID.
	 *
	 * [--limit=<number>]
	 * : How many. Default 20, at most 100.
	 *
	 * [--fields=<fields>]
	 * : Fields to show. Default id,created,user,via,description,undoable,undone_by.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, count or ids.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp activity-log-with-undo post-activity 42
	 *     wp activity-log-with-undo post-activity 42 --format=json
	 *
	 * @subcommand post-activity
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function post_activity( array $args, array $assoc_args ): void {
		$rows = $this->abilities->list_post_activity(
			array(
				'post_id' => (int) $args[0],
				'limit'   => (int) ( $assoc_args['limit'] ?? 20 ),
			)
		);
		if ( $rows instanceof \WP_Error ) {
			\WP_CLI::error( $rows->get_error_message() );
			return;
		}
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'count' === $format ) {
			\WP_CLI::line( (string) count( $rows ) );
			return;
		}
		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', array_column( $rows, 'id' ) ) );
			return;
		}
		$fields = isset( $assoc_args['fields'] ) ? explode( ',', (string) $assoc_args['fields'] ) : array( 'id', 'created', 'user', 'via', 'description', 'undoable', 'undone_by' );
		\WP_CLI\Utils\format_items( $format, $rows, $fields );
	}

	/**
	 * Shows one change with its before and after state.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Entry ID.
	 *
	 * [--format=<format>]
	 * : table, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function show( array $args, array $assoc_args ): void {
		$entry = $this->store->get( (int) $args[0] );
		if ( ! $entry ) {
			\WP_CLI::error( 'That log entry does not exist.' );
		}

		$data   = $this->abilities->details( $entry, 'cli' );
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'table' !== $format ) {
			\WP_CLI\Utils\format_items( $format, array( $data ), array_keys( $data ) );
			return;
		}

		$rows = array();
		foreach ( $data as $key => $value ) {
			$rows[] = array(
				'field' => $key,
				'value' => is_scalar( $value ) || null === $value ? (string) wp_json_encode( $value ) : (string) wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'field', 'value' ) );
	}

	/**
	 * Undoes changes, each with the rest of its change set.
	 *
	 * Lists the other changes saved together with an entry and asks before
	 * undoing them all. Stops when something changed since the entry was
	 * logged, unless --force.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Entry IDs.
	 *
	 * [--force]
	 * : Undo even when things changed since. That overwrites the later change.
	 *
	 * [--yes]
	 * : Do not ask before undoing the other changes saved together, or deleting a user that an undo would delete.
	 *
	 * ## EXAMPLES
	 *
	 *     wp activity-log-with-undo undo 42
	 *     wp activity-log-with-undo undo 42 --force
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function undo( array $args, array $assoc_args ): void {
		$force  = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'force', false );
		$errors = 0;

		foreach ( array_map( 'intval', $args ) as $id ) {
			$check = $this->undoer->check( $id );
			if ( ! $check instanceof \WP_Error ) {
				$others = array_values(
					array_filter(
						$check['entries'],
						static function ( $entry ) use ( $id ) {
							return $entry->id !== $id;
						}
					)
				);
				if ( $others ) {
					\WP_CLI::line( sprintf( '#%d was saved together with %d other change(s), which are undone with it:', $id, count( $others ) ) );
					foreach ( $others as $other ) {
						\WP_CLI::line( sprintf( '  #%d %s', $other->id, $this->registry->describe( $other ) ) );
					}
					\WP_CLI::confirm( 'Undo all of them?', $assoc_args );
				}
				foreach ( $check['entries'] as $entry ) {
					if ( 'user_created' === $entry->event ) {
						\WP_CLI::confirm( sprintf( 'Undoing #%d deletes the user %s. Continue?', $id, $entry->object_label ), $assoc_args );
					}
				}
			}

			$result = $this->undoer->undo( $id, $force );
			if ( $result instanceof \WP_Error ) {
				++$errors;
				\WP_CLI::warning( sprintf( '#%d: %s', $id, $result->get_error_message() ) );
				foreach ( (array) ( $result->get_error_data()['conflicts'] ?? array() ) as $conflict ) {
					\WP_CLI::line( sprintf( '  #%d expected %s, now %s', (int) $conflict['id'], (string) wp_json_encode( $conflict['expected'] ), (string) wp_json_encode( $conflict['current'] ) ) );
				}
				continue;
			}

			// An entry left as it was fails the command, so a script does not take it for a full undo.
			if ( $result['failed'] ) {
				++$errors;
			}

			foreach ( $result['failed'] as $failed_id => $message ) {
				\WP_CLI::warning( sprintf( '#%d was not undone: %s', $failed_id, $message ) );
			}
			\WP_CLI::success( sprintf( 'Undid #%s. Logged as #%s.', implode( ', #', $result['undone'] ), implode( ', #', $result['entries'] ) ) );
		}

		if ( $errors ) {
			\WP_CLI::halt( 1 );
		}
	}

	/**
	 * Rolls the site back to a moment: undoes every change made since, newest first.
	 *
	 * Lists what would happen, asks, then undoes the changes in batches. The
	 * roll back is logged as one entry; undo that entry to redo everything.
	 * Changes that clash with a later change are skipped and listed, unless
	 * --stop-on-conflict. Changes that cannot be undone stay as they are.
	 *
	 * ## OPTIONS
	 *
	 * --to=<time|id>
	 * : The moment to go back to: a time in the site time zone ("2026-11-13 14:00", "2 hours ago", "yesterday 09:00"), or a log entry number to go back to just before that change, or `point:<id>` for a restore point (see `restore-point list`).
	 *
	 * [--until=<time>]
	 * : Leave changes made after this time alone, to undo only a window. A time in the site time zone, after --to. Default: now.
	 *
	 * [--by=<user>]
	 * : Only undo changes by this user: ID, login or email.
	 *
	 * [--everyone]
	 * : Undo everyone's changes. Only needed with WP-CLI's global --user, which says who runs the roll back, not whose changes it undoes.
	 *
	 * [--area=<area>]
	 * : Only undo changes of one area: options, plugins, themes, users, posts, terms, menus, site_editor or siblings.
	 *
	 * [--stop-on-conflict]
	 * : Stop at the first change that clashes with a later one. Default: skip it and carry on.
	 *
	 * [--dry-run]
	 * : List what would be undone, and stop.
	 *
	 * [--yes]
	 * : Do not ask first.
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml for the list.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp activity-log-with-undo rollback --to="2026-11-13 14:00" --dry-run
	 *     wp activity-log-with-undo rollback --to=1234 --by=editor --yes
	 *     wp activity-log-with-undo rollback --to="2026-11-13 14:00" --until="2026-11-13 15:00" --dry-run
	 *     wp activity-log-with-undo rollback --to="2 hours ago" --user=admin --everyone
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function rollback( array $args, array $assoc_args ): void {
		if ( ! $this->rollback ) {
			\WP_CLI::error( 'Roll backs are not available.' );
		}
		$refusal = self::rollback_refusal( $assoc_args, self::global_user() );
		if ( '' !== $refusal ) {
			\WP_CLI::error( $refusal );
		}

		$plan = $this->rollback->plan(
			array(
				'to'    => (string) ( $assoc_args['to'] ?? '' ),
				'until' => (string) ( $assoc_args['until'] ?? '' ),
				'user'  => $this->user_filter( $assoc_args ),
				'area'  => (string) ( $assoc_args['area'] ?? '' ),
			)
		);
		if ( $plan instanceof \WP_Error ) {
			\WP_CLI::error( $plan->get_error_message() );
		}

		$rows = array();
		foreach ( $plan['items'] as $item ) {
			$rows[] = array(
				'id'          => $item['entry']->id,
				'created'     => gmdate( 'c', $item['entry']->timestamp() ),
				'status'      => $item['status'],
				'description' => $this->registry->describe( $item['entry'] ),
				'reason'      => $item['reason'],
			);
		}
		// A script reading csv, json or yaml gets the list alone on standard output, empty or not.
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$table  = 'table' === $format;
		if ( $rows || ! $table ) {
			\WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'created', 'status', 'description', 'reason' ) );
		}

		$counts = $plan['counts'];
		if ( $table ) {
			\WP_CLI::line( sprintf( '%d to undo, %d that cannot be undone, %d that clash with a later change.', $counts['will'], $counts['blocked'], $counts['conflict'] ) );
		}
		if ( $plan['truncated'] ) {
			\WP_CLI::warning( 'There are more changes since then than the preview reads. Pick a later time to see the rest.' );
		}
		if ( $plan['deferred'] ) {
			\WP_CLI::warning( sprintf( 'One run undoes the newest changes first and stops at a safe size. %d change(s) are left for the next run.', $plan['deferred'] ) );
		}
		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false ) ) {
			return;
		}
		if ( ! $plan['runs'] ) {
			if ( $table ) {
				\WP_CLI::success( 'There is nothing to undo since then.' );
			}
			return;
		}

		\WP_CLI::confirm( sprintf( 'Undo %d change(s)?', $counts['will'] ), $assoc_args );
		$state = $this->rollback->run( $plan, (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'stop-on-conflict', false ) );
		if ( $state instanceof \WP_Error ) {
			\WP_CLI::error( $state->get_error_message() );
		}

		foreach ( $state['skipped'] as $item ) {
			\WP_CLI::warning( sprintf( '#%d was left as it is: %s', $item['id'], $item['reason'] ) );
		}
		if ( $table ) {
			\WP_CLI::success( Rollback::message( $state ) . ( $state['summary'] ? sprintf( ' Logged as #%d: undo it to redo everything.', $state['summary'] ) : '' ) );
		}
	}

	/**
	 * Why a roll back must not start with these flags, or '' when it may.
	 *
	 * WP-CLI keeps --user for itself: it runs the command as that user and does
	 * not pass the value on. Someone who types `rollback --user=editor` to undo
	 * the editor's changes would undo everyone's, so when --user is on the
	 * command line, a roll back needs --by for one person or --everyone for all.
	 *
	 * @param array  $assoc_args Named arguments.
	 * @param string $runs_as    WP-CLI's global --user from the command line, or ''.
	 * @return string
	 */
	private static function rollback_refusal( array $assoc_args, string $runs_as ): string {
		$everyone = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'everyone', false );
		if ( $everyone && isset( $assoc_args['by'] ) ) {
			return 'Use --by or --everyone, not both.';
		}
		if ( '' === $runs_as || $everyone || isset( $assoc_args['by'] ) ) {
			return '';
		}

		return sprintf(
			"--user=%1\$s only says who runs the roll back. It does not choose whose changes are undone, so this would undo everyone's. To undo only the changes by %1\$s, use --by=%1\$s. To undo everyone's changes as %1\$s, add --everyone.",
			$runs_as
		);
	}

	/**
	 * The user WP-CLI's global --user names on the command line, or ''.
	 *
	 * A user set in wp-cli.yml does not count: nobody typed it expecting a filter.
	 *
	 * @return string
	 */
	private static function global_user(): string {
		$runtime = (array) \WP_CLI::get_runner()->runtime_config;

		return isset( $runtime['user'] ) && is_scalar( $runtime['user'] ) ? (string) $runtime['user'] : '';
	}

	/**
	 * Deletes old entries.
	 *
	 * ## OPTIONS
	 *
	 * [--older-than=<days>]
	 * : Delete entries older than this many days. 0 deletes every entry. Default: the retention setting.
	 *
	 * ## EXAMPLES
	 *
	 *     wp activity-log-with-undo purge --older-than=30
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function purge( array $args, array $assoc_args ): void {
		$days   = isset( $assoc_args['older-than'] ) ? max( 0, (int) $assoc_args['older-than'] ) : $this->settings->retention_days();
		$result = $this->retention->purge( $days, PHP_INT_MAX );

		\WP_CLI::success( sprintf( 'Deleted %d entries older than %s UTC.', $result['deleted'], $result['cutoff'] ) );
	}

	/**
	 * Replaces secret values in old entries with a hash.
	 *
	 * Earlier versions stored the old and new value of every setting, including
	 * API keys, licence keys and passwords. This goes through the log and
	 * replaces them. Those entries cannot be undone afterwards. It runs on its
	 * own in wp-admin after the upgrade; use this to finish it from the shell.
	 *
	 * ## EXAMPLES
	 *
	 *     wp activity-log-with-undo scrub
	 */
	public function scrub(): void {
		if ( ! $this->cleanup ) {
			\WP_CLI::error( 'The scrub is not available.' );
		}

		Cleanup::flag_scrub();
		$result = $this->cleanup->scrub( PHP_INT_MAX );

		\WP_CLI::success( sprintf( 'Replaced the secrets in %d entries.', $result['changed'] ) );
	}

	/**
	 * Deletes old entries of options that are not settings.
	 *
	 * Version 1 logged every option, so other plugins' caches, indexes and
	 * counters may fill the log. This lists those options with their number of
	 * entries and deletes the entries, in batches. Settings registered only in
	 * wp-admin are not known to WP-CLI, so check the list before you confirm.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : List what would be deleted, and stop.
	 *
	 * [--yes]
	 * : Do not ask first.
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml for the list.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp activity-log-with-undo cleanup --dry-run
	 *     wp activity-log-with-undo cleanup --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function cleanup( array $args, array $assoc_args ): void {
		if ( ! $this->cleanup ) {
			\WP_CLI::error( 'The clean-up is not available.' );
		}

		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$table  = 'table' === $format;
		$found  = $this->cleanup->scan();
		if ( ! $found ) {
			Cleanup::finish( 0 );
			if ( $table ) {
				\WP_CLI::success( 'Nothing to clean up: every option in the log is a setting.' );
			} else {
				\WP_CLI\Utils\format_items( $format, array(), array( 'option', 'entries' ) );
			}
			return;
		}

		$rows = array();
		foreach ( $found as $name => $count ) {
			$rows[] = array(
				'option'  => $name,
				'entries' => $count,
			);
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'option', 'entries' ) );

		$total = array_sum( $found );
		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false ) ) {
			if ( $table ) {
				\WP_CLI::line( sprintf( '%d entries of %d options would be deleted.', $total, count( $found ) ) );
			}
			return;
		}

		\WP_CLI::confirm( sprintf( 'Delete %d entries of %d options?', $total, count( $found ) ), $assoc_args );
		$result = $this->cleanup->purge( array_keys( $found ), PHP_INT_MAX );
		Cleanup::finish( $result['deleted'] );

		if ( $table ) {
			\WP_CLI::success( sprintf( 'Deleted %d entries.', $result['deleted'] ) );
		}
	}

	/**
	 * Shows or changes the settings.
	 *
	 * ## OPTIONS
	 *
	 * [--retention-days=<days>]
	 * : Keep entries this many days.
	 *
	 * [--ip=<mode>]
	 * : IP addresses: full, masked or off.
	 *
	 * [--payload-kb=<kb>]
	 * : Largest before or after state kept, in KB. Bigger changes are logged but cannot be undone.
	 *
	 * [--admin-bar=<on|off>]
	 * : "Undo last change" in the admin bar.
	 *
	 * [--enable=<recorders>]
	 * : Comma-separated recorders to turn on.
	 *
	 * [--disable=<recorders>]
	 * : Comma-separated recorders to turn off.
	 *
	 * [--format=<format>]
	 * : table, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp activity-log-with-undo settings --retention-days=30 --ip=off
	 *     wp activity-log-with-undo settings --disable=menus,site_editor
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function settings( array $args, array $assoc_args ): void {
		$new = array();
		if ( isset( $assoc_args['retention-days'] ) ) {
			$new['retention_days'] = (int) $assoc_args['retention-days'];
		}
		if ( isset( $assoc_args['ip'] ) ) {
			if ( ! in_array( $assoc_args['ip'], Settings::IP_MODES, true ) ) {
				\WP_CLI::error( '--ip must be full, masked or off.' );
			}
			$new['ip'] = (string) $assoc_args['ip'];
		}
		if ( isset( $assoc_args['payload-kb'] ) ) {
			$new['payload_kb'] = (int) $assoc_args['payload-kb'];
		}
		if ( isset( $assoc_args['admin-bar'] ) ) {
			$new['admin_bar'] = in_array( strtolower( (string) $assoc_args['admin-bar'] ), array( 'on', '1', 'yes', 'true' ), true );
		}
		if ( isset( $assoc_args['enable'] ) || isset( $assoc_args['disable'] ) ) {
			$known    = array_keys( $this->registry->configurable() );
			$enable   = array_filter( array_map( 'trim', explode( ',', (string) ( $assoc_args['enable'] ?? '' ) ) ) );
			$disable  = array_filter( array_map( 'trim', explode( ',', (string) ( $assoc_args['disable'] ?? '' ) ) ) );
			$unknown  = array_diff( array_merge( $enable, $disable ), $known );
			$disabled = array_diff( array_merge( (array) $this->settings->get( 'disabled' ), $disable ), $enable );
			if ( $unknown ) {
				\WP_CLI::error( sprintf( 'Unknown recorder: %s. Recorders: %s.', implode( ', ', $unknown ), implode( ', ', $known ) ) );
			}
			$new['disabled'] = array_values( array_unique( $disabled ) );
		}

		$settings = $new ? $this->settings->save( $new ) : $this->settings->all();
		$format   = (string) ( $assoc_args['format'] ?? 'table' );
		if ( $new && 'table' === $format ) {
			\WP_CLI::success( 'Settings saved.' );
		}

		$row = array(
			'recorders_on'   => implode( ',', array_diff( array_keys( $this->registry->configurable() ), (array) $settings['disabled'] ) ),
			'recorders_off'  => implode( ',', (array) $settings['disabled'] ),
			'retention_days' => $settings['retention_days'],
			'ip'             => $settings['ip'],
			'payload_kb'     => $settings['payload_kb'],
			'admin_bar'      => $settings['admin_bar'] ? 'on' : 'off',
		);
		\WP_CLI\Utils\format_items( $format, array( $row ), array_keys( $row ) );
	}
}
