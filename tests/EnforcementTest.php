<?php
use BulkPasswordReset\Admin;
use BulkPasswordReset\Jobs;
use BulkPasswordReset\Requirements;
use BulkPasswordReset\Service;
use PHPUnit\Framework\TestCase;

/** Phase 2 integration coverage for require mode, login gating, reuse prevention and completion hooks. */
final class EnforcementTest extends TestCase
{
    private const INITIAL_PASS = 'Original-enforce-password-2026!';

    private Service $service;
    private Jobs $jobs;
    private Requirements $requirements;
    private array $users = [];
    private array $blogs = [];
    private array $filters = [];
    private array $mails = [];
    private array $options = [];
    private int $admin;
    private int $target;

    protected function setUp(): void
    {
        foreach ([Jobs::OPTION, Jobs::LOCK] as $name) {
            $this->options[$name] = get_option($name);
            delete_option($name);
        }
        $this->service = new Service();
        $this->jobs = new Jobs($this->service);
        $this->requirements = new Requirements($this->service);
        $this->admin = $this->user('administrator');
        $this->target = $this->user('subscriber');
        wp_set_current_user($this->admin);
        $this->filter('pre_wp_mail', function ($value, $attributes) {
            $this->mails[] = $attributes;
            return true;
        }, PHP_INT_MAX, 2);
        $_POST = $_GET = $_REQUEST = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
    }

    protected function tearDown(): void
    {
        foreach ($this->filters as [$hook, $callback, $priority]) {
            remove_filter($hook, $callback, $priority);
        }
        foreach ($this->blogs as $blogId) {
            if (is_multisite()) {
                if (get_current_blog_id() === $blogId) {
                    restore_current_blog();
                }
                wpmu_delete_blog($blogId, true);
            }
        }
        foreach ($this->users as $id) {
            if (is_multisite()) {
                revoke_super_admin($id);
                wpmu_delete_user($id);
            } else {
                wp_delete_user($id);
            }
        }
        foreach ($this->options as $name => $value) {
            if ($value === false) {
                delete_option($name);
            } else {
                update_option($name, $value);
            }
        }
        wp_set_current_user(0);
        $_POST = $_GET = $_REQUEST = [];
    }

    public function testRequireModeMailFirstOrderingPreservesActiveSessionAndSkipsRequirementOnMailOrStorageFailure(): void
    {
        $freshFail = $this->user('subscriber');
        $alreadyPending = $this->user('subscriber');
        $storageFail = $this->user('subscriber');

        // Pre-existing pending requirement must survive if a new notification fails to send.
        $existingPending = $this->requirements->require_for_user($alreadyPending, 'older-job');
        self::assertIsArray($existingPending);

        $targetUser = get_userdata($this->target);
        $beforeHash = $targetUser->user_pass;
        $sessions = WP_Session_Tokens::get_instance($this->target);
        $token = $sessions->create(time() + HOUR_IN_SECONDS);
        $cookie = wp_generate_auth_cookie($this->target, time() + HOUR_IN_SECONDS, 'logged_in', $token);

        $failEmails = [
            get_userdata($freshFail)->user_email,
            get_userdata($alreadyPending)->user_email,
        ];
        $this->filter('pre_wp_mail', function ($value, $attributes) use ($failEmails) {
            $this->mails[] = $attributes;
            return !in_array($attributes['to'], $failEmails, true);
        }, PHP_INT_MAX, 2);

        $failStorageForOne = static fn ($check, $objectId, $metaKey) => ((int) $objectId === $storageFail && $metaKey === Requirements::META_DATA) ? false : $check;
        $this->filter('add_user_metadata', $failStorageForOne, 10, 3);
        $this->filter('update_user_metadata', $failStorageForOne, 10, 3);

        // Verify chooser UI exposes require mode, preview shows require summary/callout, and report shows Changes required.
        $chooserHtml = $this->screen();
        self::assertStringContainsString('value="require"', $chooserHtml);
        self::assertStringContainsString('Require change before next sign-in', $chooserHtml);

        $job = $this->jobs->create([], [$this->target, $freshFail, $alreadyPending, $storageFail, $this->admin], 'require', 'Please rotate your password.');
        self::assertIsArray($job);
        self::assertSame(0, $job['required']);

        $previewHtml = $this->screen();
        self::assertStringContainsString('require a password change before next sign-in', $previewHtml);
        self::assertStringContainsString('Current browser sessions continue working', $previewHtml);

        $done = $this->jobs->process($job['id'], true);
        self::assertIsArray($done);
        self::assertSame('complete', $done['status']);
        self::assertSame(1, $done['sent']);
        self::assertSame(1, $done['required']);
        self::assertSame(0, $done['invalidated']);
        self::assertSame(3, $done['failed']);
        self::assertSame(1, $done['skipped']);
        self::assertEqualsCanonicalizing([$freshFail, $alreadyPending, $storageFail], $done['failed_ids']);

        $reportHtml = $this->screen();
        self::assertStringContainsString('data-bpr-stat="required"', $reportHtml);
        self::assertStringContainsString('View password-change requirement statuses.', $reportHtml);

        // Target received mail and pending requirement while keeping existing password hash and active session cookie.
        self::assertSame($beforeHash, get_userdata($this->target)->user_pass);
        self::assertTrue($sessions->verify($token));
        self::assertSame($this->target, wp_validate_auth_cookie($cookie, 'logged_in'));
        $targetState = Requirements::get($this->target);
        self::assertSame('pending', $targetState['status']);
        self::assertSame($job['id'], $targetState['job_id']);

        // Failed fresh mail neither locks out the user nor creates state; prior pending state stays pending; storage failure leaves none.
        self::assertSame('none', Requirements::get($freshFail)['status']);
        self::assertInstanceOf(WP_User::class, wp_authenticate(get_userdata($freshFail)->user_login, self::INITIAL_PASS));
        self::assertSame($existingPending, Requirements::get($alreadyPending));
        self::assertSame('none', Requirements::get($storageFail)['status']);
        self::assertSame('none', Requirements::get($this->admin)['status']);
    }

    public function testAuthenticateGatePriority25PreventsEnumerationRunsBefore2faAndSupportsExemptions(): void
    {
        $user = get_userdata($this->target);
        $this->service->reset_user($this->target, 'require');
        self::assertTrue(Requirements::is_pending(get_userdata($this->target)));

        // Wrong password and unknown login return standard core errors (never leaking bpr_password_change_required).
        $wrongPass = wp_authenticate($user->user_login, 'Wrong-password-attempt!');
        self::assertWPErrorCode('incorrect_password', $wrongPass);
        $unknownUser = wp_authenticate('nonexistent_bpr_user_' . wp_generate_uuid4(), self::INITIAL_PASS);
        self::assertWPErrorCode('invalid_username', $unknownUser);

        // Priority-30 2FA spy sees WP_Error('bpr_password_change_required'), proving no 2FA prompt is reached.
        $seenAtPriority30 = null;
        $this->filter('authenticate', static function ($candidate) use (&$seenAtPriority30) {
            $seenAtPriority30 = $candidate;
            return $candidate;
        }, 30, 1);

        $blockedByLogin = wp_authenticate($user->user_login, self::INITIAL_PASS);
        self::assertWPErrorCode('bpr_password_change_required', $blockedByLogin);
        self::assertWPErrorCode('bpr_password_change_required', $seenAtPriority30);

        $blockedByEmail = wp_authenticate($user->user_email, self::INITIAL_PASS);
        self::assertWPErrorCode('bpr_password_change_required', $blockedByEmail);

        $signon = wp_signon([
            'user_login' => $user->user_login,
            'user_password' => self::INITIAL_PASS,
            'remember' => true,
        ], false);
        self::assertWPErrorCode('bpr_password_change_required', $signon);

        // Transparent rehash of a legacy MD5 hash during authenticate upgrades the hash without clearing pending.
        global $wpdb;
        $wpdb->update($wpdb->users, ['user_pass' => md5(self::INITIAL_PASS)], ['ID' => $this->target]);
        clean_user_cache($this->target);
        $rehashedAttempt = wp_authenticate($user->user_login, self::INITIAL_PASS);
        self::assertWPErrorCode('bpr_password_change_required', $rehashedAttempt);
        self::assertNotSame(md5(self::INITIAL_PASS), get_userdata($this->target)->user_pass);
        self::assertTrue(Requirements::is_pending(get_userdata($this->target)));

        // Application Passwords succeed on API requests, while the very next main-password call remains blocked.
        $this->filter('wp_is_application_passwords_available', '__return_true');
        $this->filter('application_password_is_api_request', '__return_true');
        $createdApp = WP_Application_Passwords::create_new_application_password($this->target, ['name' => 'CLI Sync']);
        self::assertIsArray($createdApp);
        $appAuth = wp_authenticate($user->user_login, $createdApp[0]);
        self::assertInstanceOf(WP_User::class, $appAuth);
        self::assertSame($this->target, $appAuth->ID);

        $stillBlockedMain = wp_authenticate($user->user_login, self::INITIAL_PASS);
        self::assertWPErrorCode('bpr_password_change_required', $stillBlockedMain);

        // Promoted administrators automatically bypass any stale pending requirement.
        $promoted = new WP_User($this->target);
        $promoted->set_role('administrator');
        if (is_multisite()) {
            grant_super_admin($this->target);
        }
        clean_user_cache($this->target);
        $bypassed = wp_authenticate($user->user_login, self::INITIAL_PASS);
        self::assertInstanceOf(WP_User::class, $bypassed);
        self::assertSame($this->target, $bypassed->ID);
    }

    public function testRecoveryFlowRejectsCurrentPasswordReusePreservesKeyAndCompletesOnNewPassword(): void
    {
        $completedEvents = [];
        $this->filter('bulk_password_reset_requirement_completed', static function ($userId, $record) use (&$completedEvents) {
            $completedEvents[] = [$userId, $record];
        }, 10, 2);

        $this->service->reset_user($this->target, 'require');
        $link = $this->extractResetLink($this->mails[0]['message']);
        $checked = check_password_reset_key($link['key'], $link['login']);
        self::assertInstanceOf(WP_User::class, $checked);

        // Core wp-login.php pass1 reuse is rejected; single-use key remains valid.
        $_POST = ['pass1' => self::INITIAL_PASS, 'pass2' => self::INITIAL_PASS];
        $coreErrors = new WP_Error();
        do_action('validate_password_reset', $coreErrors, $checked);
        self::assertSame(['bpr_password_reused'], $coreErrors->get_error_codes());
        self::assertInstanceOf(WP_User::class, check_password_reset_key($link['key'], $link['login']));
        self::assertTrue(Requirements::is_pending(get_userdata($this->target)));

        // WooCommerce password_1 reuse is also rejected.
        $_POST = ['password_1' => self::INITIAL_PASS, 'password_2' => self::INITIAL_PASS];
        $wcErrors = new WP_Error();
        do_action('validate_password_reset', $wcErrors, $checked);
        self::assertSame(['bpr_password_reused'], $wcErrors->get_error_codes());

        // Direct programmatic reset_password() with the same password does not mark completed.
        reset_password(get_userdata($this->target), self::INITIAL_PASS);
        self::assertTrue(Requirements::is_pending(get_userdata($this->target)));
        self::assertSame([], $completedEvents);

        // Generating a fresh reset link and choosing a genuinely new password completes recovery and unlocks sign-in.
        $freshKey = get_password_reset_key(get_userdata($this->target));
        self::assertIsString($freshKey);
        $validUser = check_password_reset_key($freshKey, $link['login']);
        self::assertInstanceOf(WP_User::class, $validUser);

        $newPass = 'Brand-new-recovered-password-2026!';
        $_POST = ['pass1' => $newPass, 'pass2' => $newPass];
        $okErrors = new WP_Error();
        do_action('validate_password_reset', $okErrors, $validUser);
        self::assertFalse($okErrors->has_errors());

        reset_password($validUser, $newPass);
        self::assertWPErrorCode('invalid_key', check_password_reset_key($freshKey, $link['login']));
        $state = Requirements::get($this->target);
        self::assertSame('completed', $state['status']);
        self::assertSame('recovery', $state['done_via']);
        self::assertCount(1, $completedEvents);
        self::assertSame($this->target, $completedEvents[0][0]);

        $signedIn = wp_authenticate($link['login'], $newPass);
        self::assertInstanceOf(WP_User::class, $signedIn);
        self::assertSame($this->target, $signedIn->ID);
    }

    public function testSelfServiceProfileRestAndAdminPasswordChangesDistinguishCompletedFromCleared(): void
    {
        $other = $this->user('subscriber');
        $this->service->reset_user($this->target, 'require');
        $this->service->reset_user($other, 'require');

        // Signed-in target: profile & REST reuse checks reject current password.
        wp_set_current_user($this->target);

        $profileErrors = new WP_Error();
        $candidate = (object) ['ID' => $this->target, 'user_pass' => self::INITIAL_PASS];
        do_action_ref_array('user_profile_update_errors', [&$profileErrors, true, &$candidate]);
        self::assertSame(['bpr_password_reused'], $profileErrors->get_error_codes());

        $wcAccountErrors = new WP_Error();
        $wcCandidate = (object) ['ID' => $this->target, 'user_pass' => self::INITIAL_PASS];
        do_action_ref_array('woocommerce_save_account_details_errors', [&$wcAccountErrors, &$wcCandidate]);
        self::assertSame(['bpr_password_reused'], $wcAccountErrors->get_error_codes());

        $restReq = new WP_REST_Request('POST', '/wp/v2/users/me');
        $restReq->set_param('password', self::INITIAL_PASS);
        $restCheck = apply_filters('rest_pre_insert_user', (object) ['ID' => $this->target], $restReq);
        self::assertWPErrorCode('bpr_password_reused', $restCheck);

        // Real core edit_user() submission with reused password fails validation across WordPress 6.8+.
        require_once ABSPATH . 'wp-admin/includes/user.php';
        $targetObj = get_userdata($this->target);
        $_POST = [
            'user_id' => (string) $this->target,
            'nickname' => $targetObj->nickname ?: $targetObj->user_login,
            'email' => $targetObj->user_email,
            'pass1' => self::INITIAL_PASS,
            'pass2' => self::INITIAL_PASS,
        ];
        self::assertWPErrorCode('bpr_password_reused', edit_user($this->target));
        $_POST = [];
        self::assertTrue(Requirements::is_pending(get_userdata($this->target)));

        // Non-password profile edit and rejected update keep pending intact; WordPress 6.9+ also catches raw wp_update_user() reuse via wp_set_password.
        self::assertSame($this->target, wp_update_user(['ID' => $this->target, 'display_name' => 'Still Pending']));
        self::assertTrue(Requirements::is_pending(get_userdata($this->target)));

        $rejected = wp_update_user([
            'ID' => $this->target,
            'user_email' => get_userdata($other)->user_email,
            'user_pass' => 'Rejected-update-new-pass-2026!',
        ]);
        self::assertWPErrorCode('existing_user_email', $rejected);
        self::assertTrue(Requirements::is_pending(get_userdata($this->target)));

        if (version_compare((string) get_bloginfo('version'), '6.9', '>=')) {
            self::assertSame($this->target, wp_update_user(['ID' => $this->target, 'user_pass' => self::INITIAL_PASS]));
            self::assertTrue(Requirements::is_pending(get_userdata($this->target)));
        }

        // Valid self-service password change marks completed via profile.
        $selfNewPass = 'Self-service-updated-pass-2026!';
        self::assertSame($this->target, wp_update_user(['ID' => $this->target, 'user_pass' => $selfNewPass]));
        $selfState = Requirements::get($this->target);
        self::assertSame('completed', $selfState['status']);
        self::assertSame('profile', $selfState['done_via']);
        self::assertInstanceOf(WP_User::class, wp_authenticate(get_userdata($this->target)->user_login, $selfNewPass));

        // Administrator password edit on another pending user marks cleared via admin_password_change.
        wp_set_current_user($this->admin);
        self::assertSame($other, wp_update_user(['ID' => $other, 'user_pass' => 'Admin-assigned-pass-2026!']));
        $adminCleared = Requirements::get($other);
        self::assertSame('cleared', $adminCleared['status']);
        self::assertSame('admin_password_change', $adminCleared['done_via']);
        self::assertSame($this->admin, $adminCleared['actor_id']);
        self::assertInstanceOf(WP_User::class, wp_authenticate(get_userdata($other)->user_login, 'Admin-assigned-pass-2026!'));
    }

    public function testCompanionLoginPolicyHelperEnforcesPrivilegedPolicyAndMultisiteBoundaries(): void
    {
        $pendingEvents = [];
        $this->filter('bulk_password_reset_requirement_pending', static function ($userId, $record) use (&$pendingEvents) {
            $pendingEvents[] = [$userId, $record];
        }, 10, 2);

        // Protected accounts and reset-policy-blocked accounts cannot be gated by companion integrations.
        wp_set_current_user(0);
        self::assertWPErrorCode('forbidden', Requirements::require_for_login_policy($this->admin, 'breached-password-check'));

        $targetId = $this->target;
        $denyReset = static fn ($allow, $userId) => (int) $userId === $targetId ? false : $allow;
        $this->filter('allow_password_reset', $denyReset, 10, 2);
        self::assertWPErrorCode('policy_blocked', Requirements::require_for_login_policy($this->target, 'breached-password-check'));
        remove_filter('allow_password_reset', $denyReset, 10);

        // Companion plugin running at authenticate priority 22 flags breached password -> priority 25 blocks sign-in immediately.
        $this->filter('authenticate', function ($user) {
            if ($user instanceof WP_User && $user->ID === $this->target) {
                $recorded = Requirements::require_for_login_policy($user->ID, 'breached-password-check');
                self::assertIsArray($recorded);
            }
            return $user;
        }, 22, 1);

        $loginAttempt = wp_authenticate(get_userdata($this->target)->user_login, self::INITIAL_PASS);
        self::assertWPErrorCode('bpr_password_change_required', $loginAttempt);
        $state = Requirements::get($this->target);
        self::assertSame('pending', $state['status']);
        self::assertSame(0, $state['req_by']);
        self::assertSame('ext:breached-password-check', $state['job_id']);
        self::assertCount(1, $pendingEvents);

        if (is_multisite()) {
            wp_set_current_user($this->admin);
            $blogId = wpmu_create_blog('bpr-enf-' . wp_rand(10000, 99999) . '.example.test', '/', 'Enforce Subsite', $this->admin);
            self::assertIsInt($blogId);
            $this->blogs[] = $blogId;

            $subUser = $this->user('subscriber');
            remove_user_from_blog($subUser, get_current_blog_id());
            add_user_to_blog($blogId, $subUser, 'subscriber');

            // Root site rejects non-member; subsite sets pending; shared network login blocks sign-in on root site too.
            self::assertWPErrorCode('forbidden', Requirements::require_for_login_policy($subUser, 'breached-password-check'));
            switch_to_blog($blogId);
            self::assertSame('sent', $this->service->reset_user($subUser, 'require')['status']);
            restore_current_blog();

            $crossSiteLogin = wp_authenticate(get_userdata($subUser)->user_login, self::INITIAL_PASS);
            self::assertWPErrorCode('bpr_password_change_required', $crossSiteLogin);
        }
    }

    private function screen(): string
    {
        ob_start();
        try {
            (new Admin($this->jobs))->render();
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function extractResetLink(string $body): array
    {
        self::assertSame(1, preg_match('~https?://[^\s"]+/wp-login\.php\?[^\s"]+~', $body, $matches));
        $url = html_entity_decode($matches[0], ENT_QUOTES, 'UTF-8');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        return $query;
    }

    private function user(string $role, ?string $login = null): int
    {
        $login ??= 'bpr_enf_' . str_replace('-', '', wp_generate_uuid4());
        $id = wp_insert_user([
            'user_login' => $login,
            'user_email' => rtrim($login, '.') . '@example.test',
            'user_pass' => self::INITIAL_PASS,
            'role' => $role,
        ]);
        self::assertIsInt($id);
        $this->users[] = $id;
        if (is_multisite() && $role === 'administrator') {
            grant_super_admin($id);
        }
        return $id;
    }

    private function filter(string $hook, callable $callback, int $priority = 10, int $args = 1): void
    {
        add_filter($hook, $callback, $priority, $args);
        $this->filters[] = [$hook, $callback, $priority];
    }

    private static function assertWPErrorCode(string $code, mixed $value): void
    {
        self::assertInstanceOf(WP_Error::class, $value);
        self::assertSame($code, $value->get_error_code());
    }
}
