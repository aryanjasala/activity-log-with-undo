<?php
/**
 * A plain list of what one person changed in a window of time.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo;

use AryanX\Axle\ActivityLogWithUndo\Recorders\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the entries of one person into sentences.
 *
 * A post saved ten times is one line, and the settings saved together on one
 * screen are one line, so the list reads like what the person did and not like
 * the table. Changes the reader may not see are counted, never named.
 */
final class Report {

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
	 * Sets up the report.
	 *
	 * @param Store    $store    Entries.
	 * @param Registry $registry Recorders.
	 */
	public function __construct( Store $store, Registry $registry ) {
		$this->store    = $store;
		$this->registry = $registry;
	}

	/**
	 * Most entries a report reads.
	 *
	 * @return int
	 */
	public static function limit(): int {
		/**
		 * Filters how many log entries a "what did they change" report reads.
		 *
		 * @param int $limit Default 2000, between 100 and 10000.
		 */
		return max( 100, min( 10000, (int) apply_filters( 'activity_log_with_undo_report_limit', 2000 ) ) );
	}

	/**
	 * Builds the report.
	 *
	 * @param int    $user  User ID.
	 * @param string $since Start, UTC `Y-m-d H:i:s`, or '' for no start.
	 * @param string $until End, UTC `Y-m-d H:i:s`, or '' for no end.
	 * @return array{lines: array<int, array{first: int, last: int, count: int, area: string, text: string, entries: int[]}>, total: int, hidden: int, truncated: bool}
	 */
	public function build( int $user, string $since = '', string $until = '' ): array {
		$limit     = self::limit();
		$groups    = array();
		$hidden    = 0;
		$total     = 0;
		$truncated = false;
		$page      = 1;
		do {
			$batch = $this->store->find(
				array(
					'user'     => $user,
					'since'    => $since,
					'until'    => $until,
					'order'    => 'ASC',
					'per_page' => Store::MAX_PER_PAGE,
					'page'     => $page,
				)
			);
			foreach ( $batch['entries'] as $entry ) {
				++$total;
				// A restore point is a bookmark, not something the person did.
				if ( 'restore_points' === $entry->recorder || ! Access::can_view( $entry ) ) {
					if ( 'restore_points' !== $entry->recorder ) {
						++$hidden;
					}
					continue;
				}
				$key = 'options' === $entry->recorder ? 'set:' . $entry->change_set : implode( '|', array( $entry->recorder, $entry->event, $entry->object_type, $entry->object_id ) );
				if ( ! isset( $groups[ $key ] ) ) {
					$groups[ $key ] = array();
				}
				$groups[ $key ][] = $entry;
			}
			++$page;
			if ( $total >= $limit && $total < $batch['total'] ) {
				$truncated = true;
				break;
			}
		} while ( $total < $batch['total'] && $batch['entries'] );

		$lines = array();
		foreach ( $groups as $entries ) {
			$lines[] = $this->line( $entries );
		}
		usort(
			$lines,
			static function ( array $a, array $b ): int {
				return $a['first'] <=> $b['first'];
			}
		);

		return array(
			'lines'     => $lines,
			'total'     => $total,
			'hidden'    => $hidden,
			'truncated' => $truncated,
		);
	}

	/**
	 * One line for a group of entries about the same thing.
	 *
	 * @param Entry[] $entries Entries, oldest first.
	 * @return array{first: int, last: int, count: int, area: string, text: string, entries: int[]}
	 */
	private function line( array $entries ): array {
		$last  = $entries[ count( $entries ) - 1 ];
		$count = count( $entries );
		$ids   = array_map(
			static function ( Entry $entry ): int {
				return $entry->id;
			},
			$entries
		);

		if ( 'options' === $last->recorder && $count > 1 ) {
			$names = array_values(
				array_unique(
					array_map(
						'strval',
						array_map(
							static function ( Entry $entry ): string {
								return $entry->object_label;
							},
							$entries
						) 
					) 
				) 
			);
			$shown = array_slice( $names, 0, 5 );
			/* translators: 1: number of settings, 2: their names. */
			$text = sprintf( _n( 'Changed %1$d setting: %2$s', 'Changed %1$d settings: %2$s', $count, 'activity-log-with-undo' ), $count, implode( ', ', $shown ) );
			if ( count( $names ) > count( $shown ) ) {
				/* translators: %d: number of settings not named. */
				$text .= ' ' . sprintf( __( 'and %d more', 'activity-log-with-undo' ), count( $names ) - count( $shown ) );
			}
		} else {
			$text = $this->registry->describe( $last );
			if ( $count > 1 ) {
				/* translators: 1: what was done, 2: how many times. */
				$text = sprintf( __( '%1$s (%2$d times)', 'activity-log-with-undo' ), $text, $count );
			}
		}

		return array(
			'first'   => $entries[0]->timestamp(),
			'last'    => $last->timestamp(),
			'count'   => $count,
			'area'    => $last->recorder,
			'text'    => $text,
			'entries' => $ids,
		);
	}

	/**
	 * The report as CSV rows, header first.
	 *
	 * @param array $report Result of build().
	 * @return array<int, string[]>
	 */
	public static function csv_rows( array $report ): array {
		$rows = array( array( 'first', 'last', 'area', 'change', 'times', 'entries' ) );
		foreach ( $report['lines'] as $line ) {
			$rows[] = array(
				gmdate( 'Y-m-d H:i:s', $line['first'] ),
				gmdate( 'Y-m-d H:i:s', $line['last'] ),
				$line['area'],
				self::safe_cell( $line['text'] ),
				(string) $line['count'],
				implode( ' ', $line['entries'] ),
			);
		}

		return $rows;
	}

	/**
	 * One CSV line, every cell quoted.
	 *
	 * @param string[] $row Cells.
	 * @return string
	 */
	public static function csv_line( array $row ): string {
		return implode(
			',',
			array_map(
				static function ( string $cell ): string {
					return '"' . str_replace( '"', '""', $cell ) . '"';
				},
				$row
			)
		) . "\r\n";
	}

	/**
	 * Stops a spreadsheet reading a cell as a formula.
	 *
	 * @param string $value Cell text.
	 * @return string
	 */
	public static function safe_cell( string $value ): string {
		return 1 === preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}
}
