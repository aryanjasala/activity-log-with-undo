<?php
/**
 * The "By person" tab: what one person changed in a window, in words.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Admin;

use AryanX\Axle\ActivityLogWithUndo\Abilities;
use AryanX\Axle\ActivityLogWithUndo\Report;
use AryanX\Axle\ActivityLogWithUndo\Rollback;
use AryanX\Axle\ActivityLogWithUndo\Service;
use AryanX\Axle\ActivityLogWithUndo\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Pick a person and dates, read what they changed, download it as CSV, or open
 * the roll back preview for just that person and window.
 */
final class PeopleScreen implements Service {

	public const CSV = 'activity_log_with_undo_report_csv';

	/**
	 * Entries.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Builds the report.
	 *
	 * @var Report
	 */
	private Report $report;

	/**
	 * Sets up the screen.
	 *
	 * @param Store  $store  Entries.
	 * @param Report $report Builds the report.
	 */
	public function __construct( Store $store, Report $report ) {
		$this->store  = $store;
		$this->report = $report;
	}

	/**
	 * Registers the CSV download.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::CSV, array( $this, 'handle_csv' ) );
	}

	/**
	 * Help tab text.
	 *
	 * @return array<int, array{id: string, title: string, content: string}>
	 */
	public static function help_tabs(): array {
		return array(
			array(
				'id'      => 'alu-people',
				'title'   => __( 'By person', 'activity-log-with-undo' ),
				'content' => '<p>' . esc_html__( 'Pick a person and, if you like, a start and an end date. The list says what they changed in words: a post saved ten times is one line, and settings saved together are one line. Download it as CSV, or roll back only that person\'s changes in that window, with a preview first.', 'activity-log-with-undo' ) . '</p>',
			),
		);
	}

	/**
	 * Reads the choices from a request.
	 *
	 * @param array $source $_GET, already checked by the caller.
	 * @return array{user: int, from: string, to: string}
	 */
	public static function request( array $source ): array {
		$date = static function ( string $key ) use ( $source ): string {
			$value = isset( $source[ $key ] ) && ! is_array( $source[ $key ] ) ? sanitize_text_field( wp_unslash( $source[ $key ] ) ) : '';

			return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
		};

		return array(
			'user' => isset( $source['pe_user'] ) && ! is_array( $source['pe_user'] ) ? absint( $source['pe_user'] ) : 0,
			'from' => $date( 'pe_from' ),
			'to'   => $date( 'pe_to' ),
		);
	}

	/**
	 * The report for a request.
	 *
	 * @param array $request Result of request().
	 * @return array
	 */
	private function build( array $request ): array {
		return $this->report->build( $request['user'], Abilities::date( $request['from'] ), Abilities::date( $request['to'], true ) );
	}

	/**
	 * Sends the report as a CSV file.
	 */
	public function handle_csv(): void {
		check_admin_referer( self::CSV );
		if ( ! current_user_can( LogPage::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do this.', 'activity-log-with-undo' ), 403 );
		}

		$request = self::request( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked above.
		if ( ! $request['user'] ) {
			wp_die( esc_html__( 'Pick a person first.', 'activity-log-with-undo' ), 400 );
		}

		$rows = Report::csv_rows( $this->build( $request ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="changes-by-user-' . (int) $request['user'] . '.csv"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams the download.
		foreach ( $rows as $row ) {
			fwrite( $out, Report::csv_line( $row ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite -- Streams the download.
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streams the download.
		exit;
	}

	/**
	 * The link that downloads the report.
	 *
	 * @param array $request Result of request().
	 * @return string
	 */
	public static function csv_url( array $request ): string {
		$args = array(
			'action'  => self::CSV,
			'pe_user' => $request['user'],
		);
		foreach ( array(
			'pe_from' => 'from',
			'pe_to'   => 'to',
		) as $key => $field ) {
			if ( '' !== $request[ $field ] ) {
				$args[ $key ] = $request[ $field ];
			}
		}

		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::CSV );
	}

	/**
	 * The link to the roll back preview for this person and window.
	 *
	 * @param array $request Result of request().
	 * @return string
	 */
	public static function rollback_url( array $request ): string {
		$args = array(
			'tab'       => 'rollback',
			'rb_choice' => 'time',
			'rb_time'   => $request['from'] . 'T00:00',
			'rb_user'   => $request['user'],
			'rb_go'     => 1,
		);
		if ( '' !== $request['to'] ) {
			$args['rb_until'] = $request['to'] . 'T23:59';
		}

		return LogPage::url( $args );
	}

	/**
	 * Prints the tab.
	 */
	public function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view.
		$request = self::request( $_GET );
		?>
		<section class="axle-card">
			<h2 class="axle-card__title"><?php esc_html_e( 'What did they change?', 'activity-log-with-undo' ); ?></h2>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( LogPage::SLUG ); ?>">
				<input type="hidden" name="tab" value="people">
				<div class="axle-toolbar">
					<label for="alu-pe-user"><?php esc_html_e( 'Person', 'activity-log-with-undo' ); ?></label>
					<select name="pe_user" id="alu-pe-user">
						<option value=""><?php esc_html_e( 'Pick a person', 'activity-log-with-undo' ); ?></option>
						<?php foreach ( $this->store->actors() as $user_id ) : ?>
							<?php $user = get_userdata( $user_id ); ?>
							<option value="<?php echo esc_attr( (string) $user_id ); ?>" <?php selected( $request['user'], $user_id ); ?>><?php echo esc_html( $user ? $user->user_login : '#' . $user_id ); ?></option>
						<?php endforeach; ?>
					</select>
					<label for="alu-pe-from"><?php esc_html_e( 'From', 'activity-log-with-undo' ); ?></label>
					<input type="date" id="alu-pe-from" name="pe_from" value="<?php echo esc_attr( $request['from'] ); ?>">
					<label for="alu-pe-to"><?php esc_html_e( 'To', 'activity-log-with-undo' ); ?></label>
					<input type="date" id="alu-pe-to" name="pe_to" value="<?php echo esc_attr( $request['to'] ); ?>">
					<span class="axle-toolbar__end"><?php submit_button( __( 'Show changes', 'activity-log-with-undo' ), 'primary', '', false ); ?></span>
				</div>
			</form>
		</section>
		<?php
		if ( $request['user'] ) {
			$this->render_report( $request );
		}
	}

	/**
	 * Prints the list and its buttons.
	 *
	 * @param array $request Result of request().
	 */
	private function render_report( array $request ): void {
		$report = $this->build( $request );
		$user   = get_userdata( $request['user'] );
		$name   = $user ? $user->user_login : '#' . $request['user'];
		?>
		<section class="axle-card">
			<h2 class="axle-card__title">
				<?php
				/* translators: %s: user login. */
				echo esc_html( sprintf( __( 'Changes by %s', 'activity-log-with-undo' ), $name ) );
				?>
			</h2>
			<?php if ( ! $report['lines'] && ! $report['hidden'] ) : ?>
				<p><?php esc_html_e( 'No changes by this person in that window.', 'activity-log-with-undo' ); ?></p>
			<?php else : ?>
				<table class="widefat striped alu-people">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'When', 'activity-log-with-undo' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Change', 'activity-log-with-undo' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $report['lines'] as $line ) : ?>
							<tr>
								<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $line['first'] ) ); ?></td>
								<td><?php echo esc_html( $line['text'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( $report['hidden'] ) : ?>
					<p class="description">
						<?php
						/* translators: %d: number of changes. */
						echo esc_html( sprintf( _n( '%d more change is to something you are not allowed to see.', '%d more changes are to things you are not allowed to see.', $report['hidden'], 'activity-log-with-undo' ), $report['hidden'] ) );
						?>
					</p>
				<?php endif; ?>
				<?php if ( $report['truncated'] ) : ?>
					<p class="description"><?php esc_html_e( 'The window has more changes than one report reads. Pick a shorter window to see the rest.', 'activity-log-with-undo' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
			<p>
				<a class="button" href="<?php echo esc_url( self::csv_url( $request ) ); ?>"><?php esc_html_e( 'Download CSV', 'activity-log-with-undo' ); ?></a>
				<?php if ( $request['from'] && Rollback::allowed() && $report['lines'] ) : ?>
					<a class="button" href="<?php echo esc_url( self::rollback_url( $request ) ); ?>"><?php esc_html_e( 'Preview rolling back these changes', 'activity-log-with-undo' ); ?></a>
				<?php endif; ?>
			</p>
		</section>
		<?php
	}
}
