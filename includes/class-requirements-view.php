<?php
/**
 * Authorized status and clear controls for per-user password requirements.
 *
 * @package BulkPasswordReset
 */

namespace BulkPasswordReset;

defined( 'ABSPATH' ) || exit;

/** Displays pending, completed and cleared requirement states without secrets. */
final class Requirements_View {

	/**
	 * Requirement state service.
	 *
	 * @var Requirements
	 */
	private $requirements;

	/**
	 * Create the requirements view.
	 *
	 * @param Requirements $requirements Requirement state service.
	 */
	public function __construct( $requirements ) {
		$this->requirements = $requirements;
	}

	/**
	 * Render counts, state filters, bounded account rows and clear forms.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! Service::can_manage() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only status filter, page number and fixed notice key on the authorized screen.
		$status   = isset( $_GET['req_status'] ) && is_string( $_GET['req_status'] ) ? sanitize_key( wp_unslash( $_GET['req_status'] ) ) : 'pending';
		$raw_page = isset( $_GET['req_page'] ) && is_string( $_GET['req_page'] ) ? sanitize_text_field( wp_unslash( $_GET['req_page'] ) ) : '';
		$page     = ctype_digit( $raw_page ) ? max( 1, absint( $raw_page ) ) : 1;
		$notice   = isset( $_GET['req_notice'] ) && is_string( $_GET['req_notice'] ) ? sanitize_key( wp_unslash( $_GET['req_notice'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $status, array( 'pending', 'completed', 'cleared' ), true ) ) {
			$status = 'pending';
		}

		$counts = $this->requirements->counts();
		$result = $this->requirements->query( $status, $page, 20 );
		if ( is_wp_error( $result ) ) {
			return;
		}
		if ( 'cleared' === $notice ) {
			?>
			<div class="notice notice-success inline"><p><?php esc_html_e( 'Password-change requirement cleared. The account\'s existing password and sessions were not changed.', 'bulk-password-reset' ); ?></p></div>
			<?php
		}

		$tabs = array(
			'pending'   => __( 'Pending change', 'bulk-password-reset' ),
			'completed' => __( 'Password changed', 'bulk-password-reset' ),
			'cleared'   => __( 'Requirement cleared', 'bulk-password-reset' ),
		);
		?>
		<section class="bpr-card bpr-report">
			<div class="bpr-report-heading">
				<h2><?php esc_html_e( 'Password-change requirements', 'bulk-password-reset' ); ?></h2>
			</div>
			<dl class="bpr-stats">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<div class="bpr-stat" data-bpr-req-stat="<?php echo esc_attr( $key ); ?>">
						<dt><?php echo esc_html( $label ); ?></dt>
						<dd><?php echo esc_html( number_format_i18n( $counts[ $key ] ) ); ?></dd>
					</div>
				<?php endforeach; ?>
			</dl>
			<div class="bpr-report-footnote">
				<p><?php esc_html_e( 'Requirement status is stored per account and survives 48-hour job expiration or new reset previews. Email acceptance is tracked separately from confirmed password changes.', 'bulk-password-reset' ); ?></p>
			</div>
		</section>

		<section class="bpr-card bpr-card-body">
			<nav class="bpr-navigation bpr-req-tabs" aria-label="<?php esc_attr_e( 'Requirement status filter', 'bulk-password-reset' ); ?>">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<?php
					$tab_url = add_query_arg(
						array(
							'view'       => 'requirements',
							'req_status' => $key,
						),
						Admin::url()
					);
					?>
					<a href="<?php echo esc_url( $tab_url ); ?>" <?php echo $key === $status ? 'aria-current="page"' : ''; ?>>
						<?php echo esc_html( $label . ' (' . number_format_i18n( $counts[ $key ] ) . ')' ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<table class="widefat bpr-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Username', 'bulk-password-reset' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Requested', 'bulk-password-reset' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'bulk-password-reset' ); ?></th>
						<?php if ( 'pending' === $status ) : ?>
							<th scope="col"><?php esc_html_e( 'Actions', 'bulk-password-reset' ); ?></th>
						<?php endif; ?>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $result['items'] ) ) : ?>
						<tr>
							<td colspan="<?php echo 'pending' === $status ? '4' : '3'; ?>"><?php esc_html_e( 'No accounts on this site match this requirement status.', 'bulk-password-reset' ); ?></td>
						</tr>
					<?php endif; ?>
					<?php foreach ( $result['items'] as $item ) : ?>
						<?php $edit_link = get_edit_user_link( $item['id'] ); ?>
						<tr>
							<td>
								<?php if ( $edit_link ) : ?>
									<a href="<?php echo esc_url( $edit_link ); ?>"><?php echo esc_html( $item['login'] ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $item['login'] ); ?>
								<?php endif; ?>
								(<?php echo esc_html( (string) $item['id'] ); ?>)
							</td>
							<td><?php echo esc_html( $this->format_time( $item['state']['req_at'] ) ); ?></td>
							<td><?php echo esc_html( $this->describe_state( $item ) ); ?></td>
							<?php if ( 'pending' === $status ) : ?>
								<td>
									<?php if ( $item['can_clear'] ) : ?>
										<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="bpr-req-clear-form">
											<input type="hidden" name="action" value="bpr_requirement_clear">
											<input type="hidden" name="user_id" value="<?php echo esc_attr( (string) $item['id'] ); ?>">
											<input type="hidden" name="req_at" value="<?php echo esc_attr( (string) $item['state']['req_at'] ); ?>">
											<?php wp_nonce_field( 'bpr_requirement_clear_' . $item['id'] ); ?>
											<label class="bpr-req-confirm">
												<input type="checkbox" name="confirm_clear" value="1">
												<span><?php esc_html_e( 'Confirm clear', 'bulk-password-reset' ); ?></span>
											</label>
											<?php submit_button( __( 'Clear requirement', 'bulk-password-reset' ), 'secondary bpr-button-secondary', 'submit', false ); ?>
										</form>
									<?php else : ?>
										<span><?php esc_html_e( 'Protected account', 'bulk-password-reset' ); ?></span>
									<?php endif; ?>
								</td>
							<?php endif; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( $result['pages'] > 1 ) : ?>
				<nav class="bpr-navigation bpr-req-pagination" aria-label="<?php esc_attr_e( 'Requirement pages', 'bulk-password-reset' ); ?>">
					<?php for ( $num = 1; $num <= $result['pages']; ++$num ) : ?>
						<?php
						$page_url = add_query_arg(
							array(
								'view'       => 'requirements',
								'req_status' => $status,
								'req_page'   => $num,
							),
							Admin::url()
						);
						?>
						<a href="<?php echo esc_url( $page_url ); ?>" <?php echo $num === $result['page'] ? 'aria-current="page"' : ''; ?>><?php echo esc_html( number_format_i18n( $num ) ); ?></a>
					<?php endfor; ?>
				</nav>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Format a Unix timestamp in UTC without exposing raw internal state.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	private function format_time( $timestamp ) {
		return $timestamp > 0 ? wp_date( 'Y-m-d H:i \U\T\C', $timestamp, new \DateTimeZone( 'UTC' ) ) : '—';
	}

	/**
	 * Describe an item's pending, completed or cleared origin accurately.
	 *
	 * @param array $item Query row item.
	 * @return string
	 */
	private function describe_state( $item ) {
		$state = $item['state'];
		if ( 'pending' === $state['status'] ) {
			return $item['privileged']
				? __( 'Protected; requirement bypassed', 'bulk-password-reset' )
				: __( 'Pending password change', 'bulk-password-reset' );
		}
		$when = $this->format_time( $state['done_at'] );
		if ( 'completed' === $state['status'] ) {
			return 'profile' === $state['done_via']
				? sprintf(
					/* translators: %s: UTC completion timestamp. */
					__( 'Changed in profile (%s)', 'bulk-password-reset' ),
					$when
				)
				: sprintf(
					/* translators: %s: UTC completion timestamp. */
					__( 'Changed via reset link (%s)', 'bulk-password-reset' ),
					$when
				);
		}
		if ( 'invalidated' === $state['done_via'] ) {
			return sprintf(
				/* translators: %s: UTC clear timestamp. */
				__( 'Cleared by immediate invalidation (%s)', 'bulk-password-reset' ),
				$when
			);
		}
		if ( 'admin_password_change' === $state['done_via'] ) {
			return sprintf(
				/* translators: %s: UTC clear timestamp. */
				__( 'Cleared by administrator password edit (%s)', 'bulk-password-reset' ),
				$when
			);
		}
		return sprintf(
			/* translators: %s: UTC clear timestamp. */
			__( 'Cleared by administrator (%s)', 'bulk-password-reset' ),
			$when
		);
	}
}
