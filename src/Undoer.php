<?php
/**
 * Reverses logged changes.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo;

use AryanX\Axle\ActivityLogWithUndo\Recorders\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Undoes the change set an entry belongs to.
 *
 * Before anything runs, every entry in the set is compared with how things
 * are now. When something changed since, the undo stops and reports what is
 * different, unless it is forced. The undo is logged like any other change,
 * pointing back at what it reversed, so it can be undone too (redo).
 */
final class Undoer {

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
	 * Recorders.
	 *
	 * @var Registry
	 */
	private Registry $registry;

	/**
	 * Sets up the undoer.
	 *
	 * @param Store    $store    Entries.
	 * @param Logger   $logger   Writes entries.
	 * @param Registry $registry Recorders.
	 */
	public function __construct( Store $store, Logger $logger, Registry $registry ) {
		$this->store    = $store;
		$this->logger   = $logger;
		$this->registry = $registry;
	}

	/**
	 * Whether one entry can be undone right now, before any conflict check.
	 *
	 * @param Entry $entry Entry.
	 * @return true|\WP_Error
	 */
	public function can_undo( Entry $entry ) {
		if ( $entry->is_undone() ) {
			/* translators: %d: entry number. */
			return new \WP_Error( 'activity_log_with_undo_already_undone', sprintf( __( 'This change was already undone (see #%d).', 'activity-log-with-undo' ), (int) $entry->undone_by ) );
		}

		$recorder = $this->registry->get( $entry->recorder );
		$refusal  = Access::refusal( $entry );
		if ( $refusal ) {
			return $refusal;
		}
		$can = $recorder ? $recorder->can_undo( $entry ) : new \WP_Error( 'activity_log_with_undo_cannot_undo', __( 'The part of the plugin that logged this change is not loaded, so it cannot be undone.', 'activity-log-with-undo' ) );
		if ( true === $can && ! $entry->undoable ) {
			$can = new \WP_Error( 'activity_log_with_undo_cannot_undo', __( 'This change cannot be undone.', 'activity-log-with-undo' ) );
		}

		/**
		 * Filters whether an entry can be undone.
		 *
		 * Return a WP_Error to refuse with your own reason. Entries logged
		 * without their before state can never be undone, whatever this returns.
		 *
		 * @param true|\WP_Error $can   True, or the reason it cannot.
		 * @param Entry          $entry The entry.
		 */
		$filtered = apply_filters( 'activity_log_with_undo_can_undo', $can, $entry );

		if ( true === $filtered && $entry->undoable && $recorder ) {
			return true;
		}
		if ( $filtered instanceof \WP_Error ) {
			return $filtered;
		}

		return $can instanceof \WP_Error ? $can : new \WP_Error( 'activity_log_with_undo_cannot_undo', __( 'This change cannot be undone.', 'activity-log-with-undo' ) );
	}

	/**
	 * The entries an undo of this entry reverses: the entry, and the other
	 * changes saved in the same request that can still be undone.
	 *
	 * @param Entry $entry Entry.
	 * @return Entry[] Oldest first.
	 */
	public function members( Entry $entry ): array {
		return $this->members_of( $entry, $this->store->change_set( $entry->change_set ) );
	}

	/**
	 * The entries of a change set that an undo of one of them reverses.
	 *
	 * Entries that cannot be undone or were undone already are left out, and
	 * so are entries a recorder says do not belong with the rest: options that
	 * are not logged any more, such as another plugin's cache that version 1
	 * logged next to a person's change. Such an entry, undone directly, is
	 * undone on its own.
	 *
	 * @param Entry   $entry The entry being undone.
	 * @param Entry[] $set   Every entry of its change set.
	 * @return Entry[] Oldest first.
	 */
	public function members_of( Entry $entry, array $set ): array {
		// An entry that does not belong with the rest (another plugin's option) is undone on its own.
		$set     = $this->belongs( $entry ) ? $set : array();
		$members = array();
		foreach ( $set as $item ) {
			if ( $item->change_set !== $entry->change_set || ! $item->undoable || $item->is_undone() ) {
				continue;
			}
			if ( $item->id === $entry->id || $this->belongs( $item ) ) {
				$members[ $item->id ] = $item;
			}
		}
		if ( $entry->undoable && ! $entry->is_undone() ) {
			$members[ $entry->id ] = $entry;
		}

		/**
		 * Filters the entries undone together with an entry.
		 *
		 * Remove entries to leave them alone. Only entries of the same change
		 * set count, and the entry itself is always undone.
		 *
		 * @param Entry[] $members The entries, keyed by ID.
		 * @param Entry   $entry   The entry being undone.
		 */
		/**
		 * Whatever the filter returned.
		 *
		 * @var array<mixed> $filtered
		 */
		$filtered = (array) apply_filters( 'activity_log_with_undo_change_set_entries', $members, $entry );

		$out = array();
		foreach ( $filtered as $item ) {
			if ( $item instanceof Entry && isset( $members[ $item->id ] ) ) {
				$out[ $item->id ] = $item;
			}
		}
		if ( isset( $members[ $entry->id ] ) ) {
			$out[ $entry->id ] = $members[ $entry->id ];
		}
		ksort( $out );

		return array_values( $out );
	}

	/**
	 * Whether another entry of the change set is undone together with the one asked for.
	 *
	 * @param Entry $item Entry.
	 * @return bool
	 */
	private function belongs( Entry $item ): bool {
		$recorder = $this->registry->get( $item->recorder );
		if ( $recorder && method_exists( $recorder, 'in_change_set' ) ) {
			return (bool) $recorder->in_change_set( $item );
		}

		return true;
	}

	/**
	 * What undoing an entry would do: the entries in its change set, the ones
	 * that cannot be undone, and the ones that changed since.
	 *
	 * @param int        $entry_id Entry ID.
	 * @param int[]|null $only     Undo only these entries of the change set (a roll back narrowed by user or area). The entry itself must be one of them.
	 * @return array{entry: Entry, entries: Entry[], blocked: array<int, \WP_Error>, conflicts: array[]}|\WP_Error
	 */
	public function check( int $entry_id, ?array $only = null ) {
		$entry = $this->store->get( $entry_id );
		if ( ! $entry ) {
			return new \WP_Error( 'activity_log_with_undo_not_found', __( 'That log entry does not exist.', 'activity-log-with-undo' ), array( 'status' => 404 ) );
		}
		if ( $entry->is_undone() || ! $entry->undoable ) {
			$can = $this->can_undo( $entry );
			return $can instanceof \WP_Error ? $can : new \WP_Error( 'activity_log_with_undo_cannot_undo', __( 'This change cannot be undone.', 'activity-log-with-undo' ) );
		}

		$entries = $this->members( $entry );
		if ( null !== $only ) {
			$only    = array_map( 'intval', $only );
			$entries = array_values(
				array_filter(
					$entries,
					static function ( Entry $item ) use ( $only ) {
						return in_array( $item->id, $only, true );
					}
				)
			);
		}

		$blocked = array();
		foreach ( $entries as $item ) {
			$can = $this->can_undo( $item );
			if ( $can instanceof \WP_Error ) {
				$blocked[ $item->id ] = $can;
			}
		}

		// When one change set touched the same thing twice, only its last state can be compared with now.
		$latest = array();
		foreach ( $entries as $item ) {
			if ( ! isset( $blocked[ $item->id ] ) ) {
				$latest[ $item->recorder . '|' . $item->event . '|' . $item->object_type . '|' . $item->object_id ] = $item;
			}
		}

		$conflicts = array();
		foreach ( $latest as $item ) {
			$recorder = $this->registry->get( $item->recorder );
			$current  = $recorder ? $recorder->current_state( $item ) : null;
			if ( ! Payload::same( $current, $item->after() ) ) {
				$conflicts[] = array(
					'id'       => $item->id,
					'expected' => $item->after(),
					'current'  => $current,
				);
			}
		}

		return array(
			'entry'     => $entry,
			'entries'   => $entries,
			'blocked'   => $blocked,
			'conflicts' => $conflicts,
		);
	}

	/**
	 * Undoes an entry and the rest of its change set.
	 *
	 * @param int        $entry_id Entry ID.
	 * @param bool       $force    Undo even when things changed since.
	 * @param int[]|null $only     Undo only these entries of the change set. Used by roll backs.
	 * @return array{undone: int[], failed: array<int, string>, entries: int[], forced: bool, left: int[]}|\WP_Error
	 */
	public function undo( int $entry_id, bool $force = false, ?array $only = null ) {
		$locked = $this->lock( $entry_id );
		if ( $locked instanceof \WP_Error ) {
			return $locked;
		}

		try {
			return $this->undo_locked( $entry_id, $force, $only );
		} finally {
			delete_option( self::lock_name( $entry_id ) );
		}
	}

	/**
	 * Option that holds the lock of an entry's undo.
	 *
	 * @param int $entry_id Entry ID.
	 * @return string
	 */
	private static function lock_name( int $entry_id ): string {
		return 'activity_log_with_undo_undo_lock_' . $entry_id;
	}

	/**
	 * Takes a short lock on an entry, so two clicks, or a person and an agent in the same second, do not both undo it.
	 *
	 * The lock is an option added in one step, so only one request can create it. A lock left behind by a request that died expires.
	 *
	 * @param int $entry_id Entry ID.
	 * @return true|\WP_Error
	 */
	private function lock( int $entry_id ) {
		/**
		 * Filters how many seconds an undo holds its lock on an entry.
		 *
		 * A lock older than this is taken as left behind and replaced.
		 *
		 * @param int $seconds Default 60.
		 */
		$seconds = max( 1, (int) apply_filters( 'activity_log_with_undo_undo_lock_seconds', MINUTE_IN_SECONDS ) );
		$name    = self::lock_name( $entry_id );

		if ( ! add_option( $name, time(), '', false ) ) {
			$held = (int) get_option( $name, 0 );
			if ( $held > 0 && $held + $seconds > time() ) {
				return new \WP_Error( 'activity_log_with_undo_busy', __( 'This change is being undone right now. Reload the log in a moment.', 'activity-log-with-undo' ), array( 'status' => 409 ) );
			}
			update_option( $name, time(), false );
		}

		return true;
	}

	/**
	 * Undoes an entry once the lock is held.
	 *
	 * @param int        $entry_id Entry ID.
	 * @param bool       $force    Undo even when things changed since.
	 * @param int[]|null $only     Undo only these entries of the change set.
	 * @return array{undone: int[], failed: array<int, string>, entries: int[], forced: bool, left: int[]}|\WP_Error
	 */
	private function undo_locked( int $entry_id, bool $force, ?array $only ) {
		$check = $this->check( $entry_id, $only );
		if ( $check instanceof \WP_Error ) {
			return $check;
		}

		$left = $force ? array() : $this->left_alone( $check, $entry_id, null !== $only );
		if ( $check['conflicts'] && ! $force && ! $left ) {
			/**
			 * Filters the message shown when something changed since the entry was logged.
			 *
			 * @param string $message Message.
			 * @param Entry  $entry   The entry.
			 */
			$message = (string) apply_filters( 'activity_log_with_undo_conflict_message', __( 'This changed again since. Look at the differences, then use Undo anyway to put the old version back.', 'activity-log-with-undo' ), $check['entry'] );

			return new \WP_Error(
				'activity_log_with_undo_conflict',
				$message,
				array(
					'status'    => 409,
					'conflicts' => $check['conflicts'],
				)
			);
		}

		if ( count( $check['blocked'] ) === count( $check['entries'] ) ) {
			$first = reset( $check['blocked'] );
			return $first instanceof \WP_Error ? $first : new \WP_Error( 'activity_log_with_undo_cannot_undo', __( 'This change cannot be undone.', 'activity-log-with-undo' ) );
		}

		$undone  = array();
		$failed  = array();
		$written = array();

		$this->logger->start_undo_run();
		foreach ( array_reverse( $check['entries'] ) as $entry ) {
			if ( isset( $left[ $entry->id ] ) ) {
				$failed[ $entry->id ] = __( 'Changed again since, so it is left as it is.', 'activity-log-with-undo' );
				continue;
			}
			if ( isset( $check['blocked'][ $entry->id ] ) ) {
				$failed[ $entry->id ] = $check['blocked'][ $entry->id ]->get_error_message();
				continue;
			}

			/**
			 * Fires before an entry is undone.
			 *
			 * @param Entry $entry The entry.
			 * @param bool  $force Whether the undo was forced past a conflict.
			 */
			do_action( 'activity_log_with_undo_before_undo', $entry, $force );

			$result = $this->run( $entry );
			$ids    = $this->logger->end_undo();

			if ( $result instanceof \WP_Error ) {
				$failed[ $entry->id ] = $result->get_error_message();

				/**
				 * Fires when undoing an entry failed.
				 *
				 * @param Entry     $entry The entry.
				 * @param \WP_Error $error What went wrong.
				 */
				do_action( 'activity_log_with_undo_undo_failed', $entry, $result );
				continue;
			}

			if ( ! $ids ) {
				// The recorder that would log the reversal is off: write the undo down here.
				$this->logger->begin_undo( $entry->id );
				$this->logger->log(
					array(
						'event'        => 'undo',
						'recorder'     => $entry->recorder,
						'object_type'  => $entry->object_type,
						'object_id'    => $entry->object_id,
						'object_label' => $entry->object_label,
						'before'       => $entry->after(),
						'after'        => $entry->before(),
						'undoable'     => false,
					)
				);
				$ids = $this->logger->end_undo();
			}

			if ( $ids ) {
				$this->store->mark_undone( $entry->id, (int) $ids[0] );
			}
			$undone[] = $entry->id;
			$written  = array_merge( $written, $ids );

			/**
			 * Fires after an entry is undone.
			 *
			 * @param Entry $entry   The entry that was undone.
			 * @param int[] $entries Entries that logged the reversal.
			 */
			do_action( 'activity_log_with_undo_undone', $entry, $ids );
		}
		$this->logger->finish_undo_run();

		$this->prices_restored( $check, $undone, array_keys( $failed ) );

		if ( ! $undone ) {
			return new \WP_Error( 'activity_log_with_undo_failed', implode( ' ', array_unique( $failed ) ), array( 'failed' => $failed ) );
		}

		return array(
			'undone'  => $undone,
			'failed'  => $failed,
			'entries' => $written,
			'forced'  => $force && (bool) $check['conflicts'],
			'left'    => array_keys( $left ),
		);
	}

	/**
	 * The entries that changed since and can be left as they are while the rest of the set is undone.
	 *
	 * Only when every change that clashes belongs to a recorder that allows it, and something is
	 * left to undo. A person who undoes one changed entry is told it changed instead.
	 *
	 * @param array $check     Result of check().
	 * @param int   $entry_id  The entry asked for.
	 * @param bool  $rollback  Whether a roll back is asking, which picks any entry of the set.
	 * @return array<int, bool> Entry ID => true, or empty when the undo must stop.
	 */
	private function left_alone( array $check, int $entry_id, bool $rollback ): array {
		$by_id = array();
		foreach ( $check['entries'] as $entry ) {
			$by_id[ $entry->id ] = $entry;
		}

		$left = array();
		foreach ( $check['conflicts'] as $conflict ) {
			$entry    = $by_id[ (int) $conflict['id'] ] ?? null;
			$recorder = $entry ? $this->registry->get( $entry->recorder ) : null;
			if ( ! $recorder || ! method_exists( $recorder, 'leaves_changed' ) || ! $recorder->leaves_changed( $entry ) || ( ! $rollback && $entry->id === $entry_id ) ) {
				return array();
			}
			$left[ $entry->id ] = true;
		}

		return count( $left ) + count( array_diff_key( $check['blocked'], $left ) ) < count( $by_id ) ? $left : array();
	}

	/**
	 * Tells other code which prices an undo put back and which it left.
	 *
	 * @param array $check   Result of check().
	 * @param int[] $undone  Entries undone.
	 * @param int[] $skipped Entries not undone.
	 */
	private function prices_restored( array $check, array $undone, array $skipped ): void {
		$prices = array();
		foreach ( $check['entries'] as $entry ) {
			if ( 'product_prices' === $entry->recorder ) {
				$prices[ $entry->id ] = true;
			}
		}
		if ( ! $prices ) {
			return;
		}

		/**
		 * Fires after an undo or a roll back step put product prices back.
		 *
		 * A roll back fires it once per batch.
		 *
		 * @param string $change_set The change set the prices belonged to.
		 * @param int[]  $done       Entries put back.
		 * @param int[]  $skipped    Entries left as they are.
		 */
		do_action(
			'activity_log_with_undo_prices_restored',
			$check['entry']->change_set,
			array_values( array_filter( $undone, static fn( $id ) => isset( $prices[ $id ] ) ) ),
			array_values( array_filter( $skipped, static fn( $id ) => isset( $prices[ $id ] ) ) )
		);
	}

	/**
	 * Runs one recorder's undo, and writes what the recorders collected.
	 *
	 * @param Entry $entry Entry.
	 * @return true|\WP_Error
	 */
	private function run( Entry $entry ) {
		$recorder = $this->registry->get( $entry->recorder );
		if ( ! $recorder ) {
			return new \WP_Error( 'activity_log_with_undo_cannot_undo', __( 'This change cannot be undone.', 'activity-log-with-undo' ) );
		}

		// WP-CLI without --user has nobody signed in, so WordPress filters every post it saves as
		// that of an untrusted writer. An undo puts stored content back and must not rewrite it.
		$kses = 0 === get_current_user_id() && false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses ) {
			kses_remove_filters();
		}

		$this->logger->begin_undo( $entry->id );
		try {
			$result = $recorder->undo( $entry );
		} catch ( \Throwable $error ) {
			$result = new \WP_Error( 'activity_log_with_undo_error', $error->getMessage() );
		} finally {
			if ( $kses ) {
				kses_init_filters();
			}
		}
		$this->registry->flush();

		return $result instanceof \WP_Error ? $result : true;
	}
}
