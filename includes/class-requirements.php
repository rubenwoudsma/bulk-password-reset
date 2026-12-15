<?php
/**
 * Durable per-user password-change requirement and completion state.
 *
 * @package BulkPasswordReset
 */

namespace BulkPasswordReset;

defined( 'ABSPATH' ) || exit;

/** Tracks pending, completed and cleared password-change states in usermeta. */
final class Requirements {

	const META_STATE = '_bpr_state';
	const META_DATA  = '_bpr_state_meta';

	/**
	 * Recognized state values.
	 *
	 * @var array
	 */
	private static $states = array( 'pending', 'completed', 'cleared' );

	/**
	 * Recognized completion and clearing origins.
	 *
	 * @var array
	 */
	private static $origins = array( '', 'recovery', 'profile', 'admin_clear', 'admin_password_change', 'invalidated' );

	/**
	 * Recipient policy service.
	 *
	 * @var Service
	 */
	private $service;

	/**
	 * Create the requirement state coordinator.
	 *
	 * @param Service $service Recipient policy service.
	 */
	public function __construct( $service ) {
		$this->service = $service;
	}

	/**
	 * Normalize stored scalar state and metadata without side effects.
	 *
	 * @param mixed $state Raw _bpr_state value.
	 * @param mixed $meta Raw _bpr_state_meta value.
	 * @return array Normalized status and timestamp/origin fields.
	 */
	public static function normalize( $state, $meta ) {
		$status = is_string( $state ) && in_array( $state, self::$states, true ) ? $state : 'none';
		if ( 'none' === $status ) {
			return array(
				'status'   => 'none',
				'req_at'   => 0,
				'req_by'   => 0,
				'req_blog' => 0,
				'job_id'   => '',
				'done_at'  => 0,
				'done_via' => '',
				'actor_id' => 0,
			);
		}
		$meta     = is_array( $meta ) ? $meta : array();
		$done_via = isset( $meta['done_via'] ) && is_string( $meta['done_via'] ) && in_array( $meta['done_via'], self::$origins, true )
			? $meta['done_via']
			: '';
		$job_id   = isset( $meta['job_id'] ) && is_string( $meta['job_id'] )
			? substr( sanitize_text_field( $meta['job_id'] ), 0, 64 )
			: '';
		return array(
			'status'   => $status,
			'req_at'   => self::clean_int( $meta, 'req_at' ),
			'req_by'   => self::clean_int( $meta, 'req_by' ),
			'req_blog' => self::clean_int( $meta, 'req_blog' ),
			'job_id'   => $job_id,
			'done_at'  => 'pending' === $status ? 0 : self::clean_int( $meta, 'done_at' ),
			'done_via' => 'pending' === $status ? '' : $done_via,
			'actor_id' => 'pending' === $status ? 0 : self::clean_int( $meta, 'actor_id' ),
		);
	}

	/**
	 * Read the normalized requirement record for an account.
	 *
	 * @param int $user_id Account ID.
	 * @return array Normalized state record.
	 */
	public static function get( $user_id ) {
		$id = absint( $user_id );
		if ( $id < 1 ) {
			return self::normalize( '', array() );
		}
		return self::normalize(
			get_user_meta( $id, self::META_STATE, true ),
			get_user_meta( $id, self::META_DATA, true )
		);
	}

	/**
	 * Check whether an account has an active requirement and is non-privileged.
	 * Promoted administrators are bypassed automatically to prevent lockouts.
	 *
	 * @param \WP_User|mixed $user Candidate user object.
	 * @return bool
	 */
	public static function is_pending( $user ) {
		return $user instanceof \WP_User && $user->exists()
			&& ! Service::is_privileged( $user )
			&& 'pending' === get_user_meta( $user->ID, self::META_STATE, true );
	}

	/**
	 * Record a new pending password-change requirement for an eligible target.
	 *
	 * @param int    $user_id Target account ID.
	 * @param string $job_id Originating bulk-reset job UUID, when applicable.
	 * @return array|\WP_Error Saved state record or error.
	 */
	public function require_for_user( $user_id, $job_id = '' ) {
		if ( ! Service::can_manage() ) {
			return new \WP_Error( 'forbidden', __( 'You cannot perform bulk password resets.', 'bulk-password-reset' ) );
		}
		$user = get_user_by( 'id', (int) $user_id );
		if ( ! $user || ! $this->service->can_target( $user ) ) {
			return new \WP_Error( 'forbidden', __( 'This account is protected or outside the current site.', 'bulk-password-reset' ) );
		}
		$meta = array(
			'req_at'   => time(),
			'req_by'   => get_current_user_id(),
			'req_blog' => get_current_blog_id(),
			'job_id'   => is_string( $job_id ) ? substr( sanitize_text_field( $job_id ), 0, 64 ) : '',
			'done_at'  => 0,
			'done_via' => '',
			'actor_id' => 0,
		);
		if ( ! self::persist_transition( $user->ID, 'pending', $meta ) ) {
			return new \WP_Error( 'storage', __( 'The password-change requirement could not be saved.', 'bulk-password-reset' ) );
		}
		$saved = self::get( $user->ID );
		do_action( 'bulk_password_reset_requirement_pending', $user->ID, $saved );
		return $saved;
	}

	/**
	 * Record a pending password-change requirement from a trusted login-policy integration
	 * (such as breached-password screening) for an eligible non-privileged site member.
	 *
	 * @param int    $user_id Target account ID.
	 * @param string $source Integration identifier slug.
	 * @return array|\WP_Error Saved state record or error.
	 */
	public static function require_for_login_policy( $user_id, $source = '' ) {
		$user = get_user_by( 'id', absint( $user_id ) );
		if ( ! ( $user instanceof \WP_User ) || ! $user->exists()
			|| Service::is_privileged( $user )
			|| ! is_user_member_of_blog( $user->ID, get_current_blog_id() ) ) {
			return new \WP_Error( 'forbidden', __( 'This account is protected or outside the current site.', 'bulk-password-reset' ) );
		}
		$allowed = wp_is_password_reset_allowed_for_user( $user );
		if ( is_wp_error( $allowed ) || ! $allowed ) {
			return new \WP_Error( 'policy_blocked', __( 'Password resets are disabled for this account.', 'bulk-password-reset' ) );
		}
		$slug = is_string( $source ) ? sanitize_key( $source ) : '';
		$meta = array(
			'req_at'   => time(),
			'req_by'   => 0,
			'req_blog' => get_current_blog_id(),
			'job_id'   => '' !== $slug ? substr( 'ext:' . $slug, 0, 64 ) : 'ext:policy',
			'done_at'  => 0,
			'done_via' => '',
			'actor_id' => 0,
		);
		if ( ! self::persist_transition( $user->ID, 'pending', $meta ) ) {
			return new \WP_Error( 'storage', __( 'The password-change requirement could not be saved.', 'bulk-password-reset' ) );
		}
		$saved = self::get( $user->ID );
		do_action( 'bulk_password_reset_requirement_pending', $user->ID, $saved );
		return $saved;
	}

	/**
	 * Record user-completed recovery or self-service profile password change.
	 * Never writes metadata for accounts without an active pending requirement.
	 *
	 * @param int         $user_id Account ID.
	 * @param string      $via Either recovery or profile.
	 * @param int|null    $expected_req_at Optional required req_at from the pending record being completed.
	 * @param string|null $expected_job_id Optional required job_id from the pending record being completed.
	 * @return bool Whether a pending requirement transitioned to completed.
	 */
	public static function complete_for_user( $user_id, $via = 'recovery', $expected_req_at = null, $expected_job_id = null ) {
		$id = absint( $user_id );
		if ( $id < 1 || ! in_array( $via, array( 'recovery', 'profile' ), true ) ) {
			return false;
		}
		if ( 'pending' !== get_user_meta( $id, self::META_STATE, true ) ) {
			return false;
		}
		$current             = self::get( $id );
		$req_at_guard        = null !== $expected_req_at ? (int) $expected_req_at : $current['req_at'];
		$job_id_guard        = null !== $expected_job_id ? (string) $expected_job_id : $current['job_id'];
		$current['done_at']  = time();
		$current['done_via'] = $via;
		$current['actor_id'] = 0;
		unset( $current['status'] );
		if ( ! self::persist_transition( $id, 'completed', $current, $req_at_guard, $job_id_guard ) ) {
			return false;
		}
		do_action( 'bulk_password_reset_requirement_completed', $id, self::get( $id ) );
		return true;
	}

	/**
	 * Clear a pending requirement when an operator or job replaces credentials.
	 * Distinct from user-completed recovery so reports remain accurate.
	 *
	 * @param int         $user_id Account ID.
	 * @param string      $via Either invalidated or admin_password_change.
	 * @param int         $actor_id Acting administrator user ID, when known.
	 * @param int|null    $expected_req_at Optional required req_at from the pending record being cleared.
	 * @param string|null $expected_job_id Optional required job_id from the pending record being cleared.
	 * @return bool Whether a pending requirement transitioned to cleared.
	 */
	public static function clear_by_system( $user_id, $via, $actor_id = 0, $expected_req_at = null, $expected_job_id = null ) {
		$id = absint( $user_id );
		if ( $id < 1 || ! in_array( $via, array( 'invalidated', 'admin_password_change' ), true ) ) {
			return false;
		}
		if ( 'pending' !== get_user_meta( $id, self::META_STATE, true ) ) {
			return false;
		}
		$current             = self::get( $id );
		$req_at_guard        = null !== $expected_req_at ? (int) $expected_req_at : $current['req_at'];
		$job_id_guard        = null !== $expected_job_id ? (string) $expected_job_id : $current['job_id'];
		$current['done_at']  = time();
		$current['done_via'] = $via;
		$current['actor_id'] = absint( $actor_id );
		unset( $current['status'] );
		if ( ! self::persist_transition( $id, 'cleared', $current, $req_at_guard, $job_id_guard ) ) {
			return false;
		}
		do_action( 'bulk_password_reset_requirement_cleared', $id, self::get( $id ) );
		return true;
	}

	/**
	 * Allow an authorized operator to clear a pending requirement without changing passwords.
	 *
	 * @param int         $user_id Target account ID.
	 * @param int|null    $expected_req_at Optional required req_at from the rendered clear form.
	 * @param string|null $expected_job_id Optional required job_id from the pending record being cleared.
	 * @return array|\WP_Error Updated state record or error.
	 */
	public function clear_by_operator( $user_id, $expected_req_at = null, $expected_job_id = null ) {
		if ( ! Service::can_manage() ) {
			return new \WP_Error( 'forbidden', __( 'You cannot perform bulk password resets.', 'bulk-password-reset' ) );
		}
		$user = get_user_by( 'id', (int) $user_id );
		if ( ! $user || ! $this->service->can_target( $user ) ) {
			return new \WP_Error( 'forbidden', __( 'This account is protected or outside the current site.', 'bulk-password-reset' ) );
		}
		if ( 'pending' !== get_user_meta( $user->ID, self::META_STATE, true ) ) {
			return new \WP_Error( 'not_pending', __( 'This account does not have a pending password-change requirement.', 'bulk-password-reset' ) );
		}
		$current = self::get( $user->ID );
		if ( ( null !== $expected_req_at && (int) $expected_req_at !== $current['req_at'] )
			|| ( null !== $expected_job_id && (string) $expected_job_id !== $current['job_id'] ) ) {
			return new \WP_Error( 'not_pending', __( 'This account does not have a pending password-change requirement.', 'bulk-password-reset' ) );
		}
		$req_at_guard        = $current['req_at'];
		$job_id_guard        = $current['job_id'];
		$current['done_at']  = time();
		$current['done_via'] = 'admin_clear';
		$current['actor_id'] = get_current_user_id();
		unset( $current['status'] );
		if ( ! self::persist_transition( $user->ID, 'cleared', $current, $req_at_guard, $job_id_guard ) ) {
			return new \WP_Error( 'storage', __( 'The password-change requirement could not be cleared.', 'bulk-password-reset' ) );
		}
		$saved = self::get( $user->ID );
		do_action( 'bulk_password_reset_requirement_cleared', $user->ID, $saved );
		return $saved;
	}

	/**
	 * Count site members in each state using bounded, indexed equality queries.
	 *
	 * @return array Counts keyed by pending, completed and cleared.
	 */
	public function counts() {
		$result = array(
			'pending'   => 0,
			'completed' => 0,
			'cleared'   => 0,
		);
		if ( ! Service::can_manage() ) {
			return $result;
		}
		foreach ( self::$states as $state ) {
			$query            = new \WP_User_Query(
				array(
					'blog_id'     => get_current_blog_id(),
					'fields'      => 'ID',
					'number'      => 1,
					'count_total' => true,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded indexed scalar key lookup on wp_usermeta.
					'meta_key'    => self::META_STATE,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact scalar state lookup without LIKE scans.
					'meta_value'  => $state,
				)
			);
			$result[ $state ] = (int) $query->get_total();
		}
		return $result;
	}

	/**
	 * Whether any site member currently has a recorded requirement state.
	 *
	 * @return bool
	 */
	public function has_any() {
		$counts = $this->counts();
		return ( $counts['pending'] + $counts['completed'] + $counts['cleared'] ) > 0;
	}

	/**
	 * Query one bounded page of site members for a specific requirement state.
	 *
	 * @param string $status One of pending, completed or cleared.
	 * @param int    $page 1-based page number.
	 * @param int    $per_page Bounded page size (1 to 100).
	 * @return array|\WP_Error Paginated rows and counts, or error.
	 */
	public function query( $status, $page = 1, $per_page = 20 ) {
		if ( ! Service::can_manage() ) {
			return new \WP_Error( 'forbidden', __( 'You cannot perform bulk password resets.', 'bulk-password-reset' ) );
		}
		if ( ! is_string( $status ) || ! in_array( $status, self::$states, true ) ) {
			return new \WP_Error( 'status', __( 'Choose a valid requirement status.', 'bulk-password-reset' ) );
		}
		$size       = max( 1, min( 100, (int) $per_page ) );
		$page_num   = max( 1, (int) $page );
		$user_query = new \WP_User_Query(
			array(
				'blog_id'     => get_current_blog_id(),
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'number'      => $size,
				'paged'       => $page_num,
				'count_total' => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded paginated scalar key lookup on wp_usermeta.
				'meta_key'    => self::META_STATE,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact scalar state lookup without LIKE scans.
				'meta_value'  => $status,
			)
		);
		$total      = (int) $user_query->get_total();
		$items      = array();
		foreach ( $user_query->get_results() as $user ) {
			$privileged = Service::is_privileged( $user );
			$items[]    = array(
				'id'         => (int) $user->ID,
				'login'      => $user->user_login,
				'privileged' => $privileged,
				'can_clear'  => 'pending' === $status && ! $privileged && $this->service->can_target( $user ),
				'state'      => self::get( $user->ID ),
			);
		}
		return array(
			'status' => $status,
			'total'  => $total,
			'page'   => $page_num,
			'pages'  => max( 1, (int) ceil( $total / $size ) ),
			'items'  => $items,
		);
	}

	/**
	 * Persist _bpr_state_meta and _bpr_state consistently, rolling back to the prior snapshot if either write fails.
	 *
	 * @param int         $user_id Account ID.
	 * @param string      $target_state Target state: pending, completed or cleared.
	 * @param array       $target_meta Candidate metadata array.
	 * @param int|null    $expected_req_at Optional required req_at on the current pending record.
	 * @param string|null $expected_job_id Optional required job_id on the current pending record.
	 * @return bool Whether both keys now match the normalized target record.
	 */
	private static function persist_transition( $user_id, $target_state, $target_meta, $expected_req_at = null, $expected_job_id = null ) {
		if ( ! in_array( $target_state, self::$states, true ) ) {
			return false;
		}
		$had_state  = metadata_exists( 'user', $user_id, self::META_STATE );
		$prev_state = $had_state ? get_user_meta( $user_id, self::META_STATE, true ) : null;
		$had_meta   = metadata_exists( 'user', $user_id, self::META_DATA );
		$prev_meta  = $had_meta ? get_user_meta( $user_id, self::META_DATA, true ) : null;

		if ( null !== $expected_req_at || null !== $expected_job_id ) {
			if ( 'pending' !== $prev_state ) {
				return false;
			}
			$current = self::normalize( $prev_state, $prev_meta );
			if ( null !== $expected_req_at && (int) $expected_req_at !== $current['req_at'] ) {
				return false;
			}
			if ( null !== $expected_job_id && (string) $expected_job_id !== $current['job_id'] ) {
				return false;
			}
		}

		$expected   = self::normalize( $target_state, $target_meta );
		$clean_meta = $expected;
		unset( $clean_meta['status'] );

		if ( ! $had_meta || $prev_meta !== $clean_meta ) {
			if ( false === update_user_meta( $user_id, self::META_DATA, $clean_meta ) ) {
				self::restore_snapshot( $user_id, $had_state, $prev_state, $had_meta, $prev_meta );
				return false;
			}
		}
		if ( self::normalize( $target_state, get_user_meta( $user_id, self::META_DATA, true ) ) !== $expected ) {
			self::restore_snapshot( $user_id, $had_state, $prev_state, $had_meta, $prev_meta );
			return false;
		}

		if ( ! $had_state || $prev_state !== $target_state ) {
			if ( false === update_user_meta( $user_id, self::META_STATE, $target_state ) ) {
				self::restore_snapshot( $user_id, $had_state, $prev_state, $had_meta, $prev_meta );
				return false;
			}
		}
		if ( get_user_meta( $user_id, self::META_STATE, true ) !== $target_state || self::get( $user_id ) !== $expected ) {
			self::restore_snapshot( $user_id, $had_state, $prev_state, $had_meta, $prev_meta );
			return false;
		}

		return true;
	}

	/**
	 * Restore prior _bpr_state and _bpr_state_meta values after a partial write failure.
	 *
	 * @param int   $user_id Account ID.
	 * @param bool  $had_state Whether _bpr_state existed prior to the transition.
	 * @param mixed $prev_state Prior _bpr_state value.
	 * @param bool  $had_meta Whether _bpr_state_meta existed prior to the transition.
	 * @param mixed $prev_meta Prior _bpr_state_meta value.
	 * @return void
	 */
	private static function restore_snapshot( $user_id, $had_state, $prev_state, $had_meta, $prev_meta ) {
		if ( $had_state ) {
			update_user_meta( $user_id, self::META_STATE, $prev_state );
		} else {
			delete_user_meta( $user_id, self::META_STATE );
		}
		if ( $had_meta ) {
			update_user_meta( $user_id, self::META_DATA, $prev_meta );
		} else {
			delete_user_meta( $user_id, self::META_DATA );
		}
	}

	/**
	 * Extract a non-negative integer field from untrusted array metadata.
	 *
	 * @param array  $meta Metadata array.
	 * @param string $key Field key.
	 * @return int
	 */
	private static function clean_int( $meta, $key ) {
		return isset( $meta[ $key ] ) && is_scalar( $meta[ $key ] ) && ctype_digit( (string) $meta[ $key ] )
			? absint( $meta[ $key ] )
			: 0;
	}
}
