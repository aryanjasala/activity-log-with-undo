<?php
/**
 * The restore points on the Roll back tab.
 *
 * @package AryanX\Axle\ActivityLogWithUndo
 */

namespace AryanX\Axle\ActivityLogWithUndo\Admin;

use AryanX\Axle\ActivityLogWithUndo\Access;
use AryanX\Axle\ActivityLogWithUndo\Entry;
use AryanX\Axle\ActivityLogWithUndo\RestorePoints;
use AryanX\Axle\ActivityLogWithUndo\Rollback;
use AryanX\Axle\ActivityLogWithUndo\Service;

defined( 'ABSPATH' ) || exit;

/**
 * A form to mark a restore point, and the list of points with how much changed
 * since each one and a button that previews the roll back to it.
 */
final class PointsCard implements Service {

	public const ACTION = 'activity_log_with_undo_restore_point';

	/**
	 * Restore points.
	 *
	 * @var RestorePoints
	 */
	private RestorePoints $points;

	/**
	 * Sets up the card.
	 *
	 * @param RestorePoints $points Restore points.
	 */
	public function __construct( RestorePoints $points ) {
		$this->points = $points;
	}

	/**
	 * Adds the form handler.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Marks a restore point from the form.
	 */
	public function handle(): void {
		check_admin_referer( self::ACTION );
		if ( ! Rollback::allowed() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to roll the site back.', 'activity-log-with-undo' ), 403 );
		}

		$name = isset( $_POST['point_name'] ) ? sanitize_text_field( wp_unslash( $_POST['point_name'] ) ) : '';
		$id   = $this->points->create( $name );
		if ( $id ) {
			Notices::add( 'success', __( 'Restore point set. Roll back to it from this tab whenever you need to.', 'activity-log-with-undo' ) );
		} else {
			Notices::add( 'error', __( 'The restore point was not saved.', 'activity-log-with-undo' ) );
		}

		wp_safe_redirect( LogPage::url( array( 'tab' => 'rollback' ) ) );
		exit;
	}

	/**
	 * The link that previews the roll back to a restore point.
	 *
	 * @param Entry $point The restore point.
	 * @return string
	 */
	public static function preview_url( Entry $point ): string {
		return LogPage::url(
			array(
				'tab'       => 'rollback',
				'rb_choice' => 'point',
				'rb_point'  => $point->id,
				'rb_go'     => 1,
			)
		);
	}

	/**
	 * The latest restore points the current user may see.
	 *
	 * @return Entry[]
	 */
	public function visible(): array {
		return array_values(
			array_filter(
				$this->points->all( 10 ),
				static function ( Entry $point ): bool {
					return Access::can_view( $point );
				}
			)
		);
	}

	/**
	 * Prints the card.
	 */
	public function render(): void {
		$points = $this->visible();
		?>
		<section class="axle-card">
			<h2 class="axle-card__title"><?php esc_html_e( 'Restore points', 'activity-log-with-undo' ); ?></h2>
			<p><?php esc_html_e( 'Name a moment before you start something risky, such as a redesign, an import or handing the site to a contractor. You can come back to it in one step, with the same preview as any roll back.', 'activity-log-with-undo' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="alu-point-form">
				<?php wp_nonce_field( self::ACTION ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<label for="alu-point-name"><?php esc_html_e( 'Name', 'activity-log-with-undo' ); ?></label>
				<input type="text" id="alu-point-name" name="point_name" class="regular-text" maxlength="100" placeholder="<?php esc_attr_e( 'Before the redesign', 'activity-log-with-undo' ); ?>">
				<?php submit_button( __( 'Set a restore point', 'activity-log-with-undo' ), 'secondary', '', false ); ?>
			</form>
			<?php if ( $points ) : ?>
				<table class="widefat striped alu-points">
					<caption class="screen-reader-text"><?php esc_html_e( 'Restore points, newest first', 'activity-log-with-undo' ); ?></caption>
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Restore point', 'activity-log-with-undo' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Set', 'activity-log-with-undo' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Since then', 'activity-log-with-undo' ); ?></th>
							<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Roll back', 'activity-log-with-undo' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $points as $point ) : ?>
							<?php $since = $this->points->since( $point ); ?>
							<tr>
								<td>
									<strong><?php echo esc_html( $point->object_label ); ?></strong>
									<?php if ( RestorePoints::is_automatic( $point ) ) : ?>
										<span class="axle-muted"><?php esc_html_e( '(set automatically)', 'activity-log-with-undo' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<?php echo AxleUi::relative_time( $point->timestamp() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in relative_time(). ?>
									<span class="axle-muted">
										<?php
										/* translators: %s: user login. */
										echo esc_html( sprintf( __( 'by %s', 'activity-log-with-undo' ), $point->actor_name() ) );
										?>
									</span>
								</td>
								<td>
									<?php
									echo esc_html(
										sprintf(
											/* translators: 1: changes that can still be undone, 2: all changes logged. */
											_n( '%1$s change you can undo (%2$s logged)', '%1$s changes you can undo (%2$s logged)', $since['undoable'], 'activity-log-with-undo' ),
											number_format_i18n( $since['undoable'] ),
											number_format_i18n( $since['total'] )
										)
									);
									?>
								</td>
								<td>
									<a class="button" href="<?php echo esc_url( self::preview_url( $point ) ); ?>">
										<?php
										/* translators: %s: name of a restore point. */
										echo esc_html( sprintf( __( 'Preview roll back to %s', 'activity-log-with-undo' ), $point->object_label ) );
										?>
									</a>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</section>
		<?php
	}
}
