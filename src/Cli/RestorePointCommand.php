<?php
/**
 * `wp activity-log-with-undo restore-point` commands.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Cli;

use AryanX\Axle\ActivityLogWithUndo\Entry;
use AryanX\Axle\ActivityLogWithUndo\RestorePoints;

defined( 'ABSPATH' ) || exit;

/**
 * Names a moment to roll back to, and lists them. Roll back to one with
 * `wp activity-log-with-undo rollback --to=point:<id>`.
 */
final class RestorePointCommand {

	/**
	 * Restore points.
	 *
	 * @var RestorePoints
	 */
	private RestorePoints $points;

	/**
	 * Sets up the command.
	 *
	 * @param RestorePoints $points Restore points.
	 */
	public function __construct( RestorePoints $points ) {
		$this->points = $points;
	}

	/**
	 * Sets a restore point.
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : A name, such as "before the redesign".
	 *
	 * [--porcelain]
	 * : Print only the ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp activity-log-with-undo restore-point create "before the redesign"
	 *     wp activity-log-with-undo rollback --to=point:42 --dry-run
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function create( array $args, array $assoc_args ): void {
		$id = $this->points->create( (string) $args[0] );
		if ( ! $id ) {
			\WP_CLI::error( 'The restore point was not saved.' );
		}

		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'porcelain', false ) ) {
			\WP_CLI::line( (string) $id );
			return;
		}

		\WP_CLI::success( sprintf( 'Restore point %d set. Roll back to it with: wp activity-log-with-undo rollback --to=point:%d', $id, $id ) );
	}

	/**
	 * Lists restore points, newest first, with how much changed since.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, count or ids.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp activity-log-with-undo restore-point list
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function list_points( array $args, array $assoc_args ): void {
		$rows = array_map(
			function ( Entry $point ): array {
				$since = $this->points->since( $point );

				return array(
					'id'       => $point->id,
					'name'     => $point->object_label,
					'set'      => gmdate( 'c', $point->timestamp() ),
					'by'       => $point->actor_name(),
					'auto'     => RestorePoints::is_automatic( $point ) ? 'yes' : 'no',
					'changes'  => $since['total'],
					'undoable' => $since['undoable'],
				);
			},
			$this->points->all( 100 )
		);

		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', array_column( $rows, 'id' ) ) );
			return;
		}

		\WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'name', 'set', 'by', 'auto', 'changes', 'undoable' ) );
	}
}
