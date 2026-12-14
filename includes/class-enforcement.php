<?php
/**
 * Authentication gate, password-reuse validation and completion lifecycle hooks.
 *
 * @package BulkPasswordReset
 */

namespace BulkPasswordReset;

defined( 'ABSPATH' ) || exit;

/** Enforces pending password-change requirements without storing passwords or history. */
final class Enforcement {

	/**
	 * User ID authenticated via a WordPress Application Password in the active authenticate call.
	 *
	 * @var int
	 */
	private $app_password_user_id = 0;

	/**
	 * Pre-persistence snapshots keyed by user ID during core reset_password() execution.
	 *
	 * @var array<int, array{old_hash: string, reused: bool, req_at: int, job_id: string}>
	 */
	private $reset_snapshots = array();

	/**
	 * Old password hashes keyed by user ID when wp_set_password saw current-password reuse.
	 *
	 * @var array<int, string>
	 */
	private $profile_reused = array();

	/**
	 * Register login-gate, password-reuse and completion hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'authenticate', array( $this, 'reset_auth_context' ), 19, 1 );
		add_action( 'application_password_did_authenticate', array( $this, 'mark_application_password' ), 10, 1 );
		add_filter( 'authenticate', array( $this, 'enforce_login_gate' ), 25, 1 );
		add_action( 'validate_password_reset', array( $this, 'validate_reset_password' ), 10, 2 );
		add_action( 'password_reset', array( $this, 'capture_reset_context' ), 10, 2 );
		add_action( 'after_password_reset', array( $this, 'complete_reset_password' ), 10, 1 );
		add_action( 'user_profile_update_errors', array( $this, 'validate_profile_password' ), 10, 3 );
		add_action( 'woocommerce_save_account_details_errors', array( $this, 'validate_account_details_password' ), 10, 2 );
		add_filter( 'rest_pre_insert_user', array( $this, 'validate_rest_password' ), 10, 2 );
		add_action( 'wp_set_password', array( $this, 'capture_password_candidate' ), 10, 3 );
		add_action( 'profile_update', array( $this, 'handle_profile_update' ), 10, 3 );
	}

	/**
	 * Clear per-call Application Password state immediately before core priority-20 authenticators run.
	 *
	 * @param null|\WP_User|\WP_Error $user Current authentication result.
	 * @return null|\WP_User|\WP_Error
	 */
	public function reset_auth_context( $user ) {
		$this->app_password_user_id = 0;
		return $user;
	}

	/**
	 * Record that the current authentication succeeded through a WordPress Application Password.
	 *
	 * @param \WP_User|mixed $user Authenticated user object.
	 * @return void
	 */
	public function mark_application_password( $user ) {
		$this->app_password_user_id = $user instanceof \WP_User ? (int) $user->ID : 0;
	}

	/**
	 * Block new password-based sign-ins for non-privileged accounts with a pending requirement.
	 * Runs at priority 25: after core password verification (20) so invalid passwords never reveal
	 * requirement state, and before 2FA interstitial prompts (30+).
	 *
	 * @param null|\WP_User|\WP_Error $user Result from core authenticators.
	 * @return null|\WP_User|\WP_Error
	 */
	public function enforce_login_gate( $user ) {
		$app_user_id                = $this->app_password_user_id;
		$this->app_password_user_id = 0;
		if ( ! ( $user instanceof \WP_User ) || (int) $user->ID === $app_user_id ) {
			return $user;
		}
		if ( ! Requirements::is_pending( $user ) ) {
			return $user;
		}
		return new \WP_Error(
			'bpr_password_change_required',
			__( 'You must choose a new password before signing in. Open the password-reset link sent to your email address, or use Lost your password to request a new link.', 'bulk-password-reset' )
		);
	}

	/**
	 * Reject reusing the current password on WordPress and WooCommerce password-reset forms.
	 * Preserves the single-use reset key so the user can immediately enter a new password.
	 *
	 * @param \WP_Error|mixed $errors Validation error bag.
	 * @param \WP_User|mixed  $user Target account.
	 * @return void
	 */
	public function validate_reset_password( $errors, $user ) {
		if ( ! ( $errors instanceof \WP_Error ) || ! ( $user instanceof \WP_User ) || ! Requirements::is_pending( $user ) ) {
			return;
		}
		$candidate = $this->submitted_reset_password();
		if ( '' !== $candidate && wp_check_password( $candidate, $user->user_pass, $user->ID ) ) {
			$errors->add(
				'bpr_password_reused',
				__( 'Choose a different password from your current password to complete this required change.', 'bulk-password-reset' )
			);
		}
	}

	/**
	 * Snapshot the pending requirement and check reuse before core reset_password() updates user_pass.
	 *
	 * @param \WP_User|mixed $user Account being reset.
	 * @param string|mixed   $new_pass New plaintext password.
	 * @return void
	 */
	public function capture_reset_context( $user, $new_pass ) {
		if ( ! ( $user instanceof \WP_User ) ) {
			return;
		}
		$id = (int) $user->ID;
		unset( $this->reset_snapshots[ $id ] );
		if ( ! Requirements::is_pending( $user ) ) {
			return;
		}
		$state                        = Requirements::get( $id );
		$this->reset_snapshots[ $id ] = array(
			'old_hash' => (string) $user->user_pass,
			'reused'   => is_string( $new_pass ) && '' !== $new_pass && wp_check_password( $new_pass, $user->user_pass, $id ),
			'req_at'   => $state['req_at'],
			'job_id'   => $state['job_id'],
		);
	}

	/**
	 * Mark a pending requirement completed after core reset_password() confirms persistence.
	 *
	 * @param \WP_User|mixed $user Account whose password was reset.
	 * @return void
	 */
	public function complete_reset_password( $user ) {
		if ( ! ( $user instanceof \WP_User ) ) {
			return;
		}
		$id       = (int) $user->ID;
		$snapshot = isset( $this->reset_snapshots[ $id ] ) ? $this->reset_snapshots[ $id ] : null;
		unset( $this->reset_snapshots[ $id ] );
		if ( null === $snapshot || $snapshot['reused'] ) {
			return;
		}
		$fresh = get_userdata( $id );
		if ( ! ( $fresh instanceof \WP_User ) || $fresh->user_pass === $snapshot['old_hash'] ) {
			return;
		}
		Requirements::complete_for_user( $id, 'recovery', $snapshot['req_at'], $snapshot['job_id'] );
	}

	/**
	 * Reject reusing the current password when a signed-in pending user edits their profile.
	 *
	 * @param \WP_Error|mixed $errors Validation error bag.
	 * @param bool|mixed      $update Whether an existing user is being updated.
	 * @param object|mixed    $user Candidate user object prepared by edit_user().
	 * @return void
	 */
	public function validate_profile_password( $errors, $update, $user ) {
		if ( ! $update || ! ( $errors instanceof \WP_Error ) || ! is_object( $user ) || empty( $user->ID ) ) {
			return;
		}
		if ( ! isset( $user->user_pass ) || ! is_string( $user->user_pass ) || '' === $user->user_pass ) {
			return;
		}
		$existing = get_userdata( (int) $user->ID );
		if ( ! ( $existing instanceof \WP_User ) || ! Requirements::is_pending( $existing ) ) {
			return;
		}
		if ( get_current_user_id() === (int) $existing->ID && wp_check_password( $user->user_pass, $existing->user_pass, $existing->ID ) ) {
			$errors->add(
				'bpr_password_reused',
				__( 'Choose a different password from your current password to complete this required change.', 'bulk-password-reset' )
			);
		}
	}

	/**
	 * Reject reusing the current password on WooCommerce front-end account details forms.
	 *
	 * @param \WP_Error|mixed $errors Validation error bag.
	 * @param object|mixed    $user Candidate user object prepared by WooCommerce.
	 * @return void
	 */
	public function validate_account_details_password( $errors, $user ) {
		$this->validate_profile_password( $errors, true, $user );
	}

	/**
	 * Reject reusing the current password when a signed-in pending user updates via the REST API.
	 *
	 * @param object|mixed           $prepared_user Prepared user data for wp_insert_user().
	 * @param \WP_REST_Request|mixed $request Current REST request.
	 * @return object|\WP_Error
	 */
	public function validate_rest_password( $prepared_user, $request ) {
		if ( ! is_object( $prepared_user ) || empty( $prepared_user->ID ) || ! ( $request instanceof \WP_REST_Request ) ) {
			return $prepared_user;
		}
		$password = $request->get_param( 'password' );
		if ( ! is_string( $password ) || '' === $password ) {
			return $prepared_user;
		}
		$existing = get_userdata( (int) $prepared_user->ID );
		if ( $existing instanceof \WP_User && Requirements::is_pending( $existing )
			&& get_current_user_id() === (int) $existing->ID
			&& wp_check_password( $password, $existing->user_pass, $existing->ID ) ) {
			return new \WP_Error(
				'bpr_password_reused',
				__( 'Choose a different password from your current password to complete this required change.', 'bulk-password-reset' ),
				array( 'status' => 400 )
			);
		}
		return $prepared_user;
	}

	/**
	 * Detect current-password reuse inside wp_update_user() before user_pass is hashed.
	 * Never mutates persistent requirement state prior to database update.
	 *
	 * @param string|mixed   $password New plaintext password.
	 * @param int|mixed      $user_id Account ID.
	 * @param \WP_User|mixed $old_user_data Existing user object when supplied by wp_update_user().
	 * @return void
	 */
	public function capture_password_candidate( $password, $user_id, $old_user_data = null ) {
		$id = absint( $user_id );
		if ( $id < 1 ) {
			return;
		}
		unset( $this->profile_reused[ $id ] );
		if ( $old_user_data instanceof \WP_User && is_string( $password ) && '' !== $password
			&& wp_check_password( $password, $old_user_data->user_pass, $id ) ) {
			$this->profile_reused[ $id ] = (string) $old_user_data->user_pass;
		}
	}

	/**
	 * Record self-service completion or administrative password replacement after wp_insert_user() persists.
	 *
	 * @param int|mixed      $user_id Updated account ID.
	 * @param \WP_User|mixed $old_user_data User snapshot captured before database update.
	 * @param array|mixed    $userdata Raw userdata array passed to wp_insert_user().
	 * @return void
	 */
	public function handle_profile_update( $user_id, $old_user_data, $userdata = array() ) {
		$id = absint( $user_id );
		if ( $id < 1 || ! ( $old_user_data instanceof \WP_User ) ) {
			return;
		}
		$reused_hash = isset( $this->profile_reused[ $id ] ) ? $this->profile_reused[ $id ] : null;
		unset( $this->profile_reused[ $id ] );
		if ( 'pending' !== get_user_meta( $id, Requirements::META_STATE, true ) ) {
			return;
		}
		$updated = get_userdata( $id );
		if ( ! ( $updated instanceof \WP_User ) || $updated->user_pass === $old_user_data->user_pass ) {
			return;
		}
		if ( (string) $old_user_data->user_pass === $reused_hash ) {
			return;
		}
		$raw_pass = is_array( $userdata ) && isset( $userdata['user_pass'] ) && is_string( $userdata['user_pass'] )
			? $userdata['user_pass']
			: '';
		if ( '' !== $raw_pass && wp_check_password( $raw_pass, $old_user_data->user_pass, $id ) ) {
			return;
		}
		if ( get_current_user_id() === $id ) {
			if ( ! Service::is_privileged( $updated ) ) {
				Requirements::complete_for_user( $id, 'profile' );
			}
			return;
		}
		Requirements::clear_by_system( $id, 'admin_password_change', get_current_user_id() );
	}

	/**
	 * Read the submitted new password from core or WooCommerce reset forms without altering characters.
	 *
	 * @return string
	 */
	private function submitted_reset_password() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reset-key ownership is verified before validate_password_reset; passwords must not be stripped before wp_check_password().
		if ( isset( $_POST['pass1'] ) && is_string( $_POST['pass1'] ) && '' !== $_POST['pass1'] ) {
			return wp_unslash( $_POST['pass1'] );
		}
		if ( isset( $_POST['password_1'] ) && is_string( $_POST['password_1'] ) && '' !== $_POST['password_1'] ) {
			return wp_unslash( $_POST['password_1'] );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return '';
	}
}
