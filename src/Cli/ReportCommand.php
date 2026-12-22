<?php
/**
 * `wp activity-log-with-undo report` command.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Cli;

use AryanX\Axle\ActivityLogWithUndo\Abilities;
use AryanX\Axle\ActivityLogWithUndo\Report;

defined( 'ABSPATH' ) || exit;

/**
 * Lists what one person changed, in words.
 */
final class ReportCommand {

	/**
	 * Builds the report.
	 *
	 * @var Report
	 */
	private Report $report;

	/**
	 * Sets up the command.
	 *
	 * @param Report $report Builds the report.
	 */
	public function __construct( Report $report ) {
		$this->report = $report;
	}

	/**
	 * Lists what one person changed, one line per thing, in words.
	 *
	 * A post saved ten times is one line, and settings saved together are one line.
	 *
	 * ## OPTIONS
	 *
	 * --by=<user>
	 * : The person: ID, login or email.
	 *
	 * [--since=<date>]
	 * : Start, e.g. 2026-10-01 or "7 days ago".
	 *
	 * [--until=<date>]
	 * : End. A plain date includes the whole day.
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp activity-log-with-undo report --by=freelancer --since="7 days ago"
	 *     wp activity-log-with-undo report --by=freelancer --since=2026-12-01 --until=2026-12-07 --format=csv
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$value = (string) ( $assoc_args['by'] ?? '' );
		$found = is_numeric( $value ) ? get_userdata( (int) $value ) : get_user_by( 'login', $value );
		if ( ! $found && '' !== $value && ! is_numeric( $value ) ) {
			$found = get_user_by( 'email', $value );
		}
		if ( ! $found ) {
			\WP_CLI::error( 'No such user.' );
		}

		$report = $this->report->build(
			(int) $found->ID,
			Abilities::date( (string) ( $assoc_args['since'] ?? '' ) ),
			Abilities::date( (string) ( $assoc_args['until'] ?? '' ), true )
		);

		$items = array();
		foreach ( $report['lines'] as $line ) {
			$items[] = array(
				'first'   => gmdate( 'Y-m-d H:i:s', $line['first'] ),
				'last'    => gmdate( 'Y-m-d H:i:s', $line['last'] ),
				'area'    => $line['area'],
				'change'  => Report::safe_cell( $line['text'] ),
				'times'   => $line['count'],
				'entries' => implode( ' ', $line['entries'] ),
			);
		}

		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $items, array( 'first', 'last', 'area', 'change', 'times', 'entries' ) );
		if ( $report['hidden'] ) {
			\WP_CLI::warning( sprintf( '%d more changes are to things this shell may not see.', $report['hidden'] ) );
		}
		if ( $report['truncated'] ) {
			\WP_CLI::warning( 'The window has more changes than one report reads. Use a shorter window.' );
		}
	}
}
