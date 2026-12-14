<?php
use BulkPasswordReset\Admin;
use BulkPasswordReset\Jobs;
use BulkPasswordReset\Requirements;
use BulkPasswordReset\Service;
use PHPUnit\Framework\TestCase;

/** Real WordPress coverage for durable password-change requirement state and admin clearing. */
final class RequirementsTest extends TestCase
{
    private Service $service;
    private Jobs $jobs;
    private Requirements $requirements;
    private array $users = [];
    private array $blogs = [];
    private array $filters = [];
    private array $mails = [];
    private int $admin;
    private int $target;

    protected function setUp(): void
    {
        delete_option(Jobs::OPTION);
        delete_option(Jobs::LOCK);
        $this->service = new Service();
        $this->jobs = new Jobs($this->service);
        $this->requirements = new Requirements($this->service);
        $this->filter('pre_wp_mail', function ($return, $attributes) {
            $this->mails[] = $attributes;
            return true;
        }, PHP_INT_MAX, 2);
        $this->admin = $this->user('administrator');
        $this->target = $this->user('subscriber');
        wp_set_current_user($this->admin);
        $_POST = $_GET = $_REQUEST = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
    }

    protected function tearDown(): void
    {
        foreach ($this->filters as [$hook, $callback, $priority]) {
            remove_filter($hook, $callback, $priority);
        }
        wp_set_current_user(0);
        foreach ($this->blogs as $blog) {
            if (get_current_blog_id() === $blog) {
                restore_current_blog();
            }
            wpmu_delete_blog($blog, true);
        }
        foreach ($this->users as $id) {
            delete_user_meta($id, Requirements::META_STATE);
            delete_user_meta($id, Requirements::META_DATA);
            if (is_multisite()) {
                revoke_super_admin($id);
                wpmu_delete_user($id);
            } else {
                wp_delete_user($id);
            }
        }
        delete_option(Jobs::OPTION);
        delete_option(Jobs::LOCK);
        $_POST = $_GET = $_REQUEST = [];
    }

    public function testDefaultAndTamperedUsermetaNormalizeSafely(): void
    {
        self::assertSame('none', Requirements::get(0)['status']);
        self::assertSame('none', Requirements::get($this->target)['status']);
        self::assertFalse(Requirements::is_pending(get_userdata($this->target)));
        self::assertFalse($this->requirements->has_any());

        update_user_meta($this->target, Requirements::META_STATE, 'unexpected');
        update_user_meta($this->target, Requirements::META_DATA, 'corrupted');
        self::assertSame('none', Requirements::get($this->target)['status']);

        update_user_meta($this->target, Requirements::META_STATE, 'pending');
        update_user_meta($this->target, Requirements::META_DATA, [
            'req_at' => '-50',
            'done_at' => '999999',
            'done_via' => '<script>alert(1)</script>',
            'actor_id' => '99',
        ]);
        $pending = Requirements::get($this->target);
        self::assertSame('pending', $pending['status']);
        self::assertSame(0, $pending['req_at']);
        self::assertSame(0, $pending['done_at']);
        self::assertSame('', $pending['done_via']);
        self::assertSame(0, $pending['actor_id']);
    }

    public function testProtectedAccountsAndUnauthorizedCallersAreRejectedAndPromotedAdminsBypassPending(): void
    {
        $otherAdmin = $this->user('administrator');
        (new WP_User($otherAdmin))->add_role('subscriber');
        $capUser = $this->user('subscriber');
        (new WP_User($capUser))->add_cap('edit_users');

        foreach ([$this->admin, $otherAdmin, $capUser] as $protectedId) {
            self::assertWPErrorCode('forbidden', $this->requirements->require_for_user($protectedId, 'job-1'));
            self::assertSame('none', Requirements::get($protectedId)['status']);
        }

        // Promoted-administrator lockout failsafe:
        $saved = $this->requirements->require_for_user($this->target, 'job-promote');
        self::assertIsArray($saved);
        self::assertTrue(Requirements::is_pending(get_userdata($this->target)));
        (new WP_User($this->target))->add_role('administrator');
        if (is_multisite()) {
            grant_super_admin($this->target);
        }
        self::assertFalse(Requirements::is_pending(get_userdata($this->target)));
        self::assertWPErrorCode('forbidden', $this->requirements->clear_by_operator($this->target));

        // Low-privilege callers cannot read counts/queries or mutate state:
        $second = $this->user('subscriber');
        wp_set_current_user($second);
        self::assertWPErrorCode('forbidden', $this->requirements->require_for_user($this->target));
        self::assertWPErrorCode('forbidden', $this->requirements->clear_by_operator($this->target));
        self::assertWPErrorCode('forbidden', $this->requirements->query('pending'));
        self::assertSame(['pending' => 0, 'completed' => 0, 'cleared' => 0], $this->requirements->counts());
    }

    public function testStateSurvivesJobExpiryAndReplacementAndDistinguishesCompletionOrigins(): void
    {
        $u1 = $this->target;
        $u2 = $this->user('subscriber');
        $u3 = $this->user('subscriber');
        $untouched = $this->user('subscriber');

        $job = $this->jobs->create([], [$u1, $u2], 'link', '');
        self::assertIsArray($job);
        self::assertIsArray($this->requirements->require_for_user($u1, $job['id']));
        self::assertIsArray($this->requirements->require_for_user($u2, $job['id']));
        self::assertIsArray($this->requirements->require_for_user($u3, $job['id']));

        // Expire and then replace the latest job report; per-user requirements remain intact.
        $job['expires'] = time() - 10;
        update_option(Jobs::OPTION, $job, false);
        $replacement = $this->jobs->create([], [$untouched], 'link', 'Replacement preview');
        self::assertIsArray($replacement);
        self::assertNotSame($job['id'], $replacement['id']);
        self::assertSame(['pending' => 3, 'completed' => 0, 'cleared' => 0], $this->requirements->counts());

        // Ordinary users without a pending state are ignored by completion/system-clear hooks.
        self::assertFalse(Requirements::complete_for_user($untouched, 'recovery'));
        self::assertFalse(Requirements::clear_by_system($untouched, 'admin_password_change', $this->admin));
        self::assertSame('none', Requirements::get($untouched)['status']);

        self::assertTrue(Requirements::complete_for_user($u1, 'recovery'));
        $s1 = Requirements::get($u1);
        self::assertSame('completed', $s1['status']);
        self::assertSame('recovery', $s1['done_via']);
        self::assertSame($job['id'], $s1['job_id']);
        self::assertGreaterThan(0, $s1['done_at']);
        self::assertFalse(Requirements::is_pending(get_userdata($u1)));

        self::assertTrue(Requirements::complete_for_user($u2, 'profile'));
        self::assertSame('profile', Requirements::get($u2)['done_via']);

        self::assertTrue(Requirements::clear_by_system($u3, 'admin_password_change', $this->admin));
        $s3 = Requirements::get($u3);
        self::assertSame('cleared', $s3['status']);
        self::assertSame('admin_password_change', $s3['done_via']);
        self::assertSame($this->admin, $s3['actor_id']);

        self::assertSame(['pending' => 0, 'completed' => 2, 'cleared' => 1], $this->requirements->counts());

        // A newer requirement cleanly resets an older completed record back to pending.
        $reopened = $this->requirements->require_for_user($u1, 'new-job-id');
        self::assertIsArray($reopened);
        self::assertSame('pending', $reopened['status']);
        self::assertSame('new-job-id', $reopened['job_id']);
        self::assertSame(0, $reopened['done_at']);
        self::assertSame('', $reopened['done_via']);
    }

    public function testImmediateInvalidationClearsPendingRequirementAsInvalidated(): void
    {
        $this->requirements->require_for_user($this->target, 'job-before-invalidate');
        self::assertTrue(Requirements::is_pending(get_userdata($this->target)));

        $result = $this->service->reset_user($this->target, 'invalidate');
        self::assertSame('sent', $result['status']);
        self::assertTrue($result['invalidated']);

        $state = Requirements::get($this->target);
        self::assertSame('cleared', $state['status']);
        self::assertSame('invalidated', $state['done_via']);
        self::assertFalse(Requirements::is_pending(get_userdata($this->target)));
    }

    public function testAdminClearRequiresPostNonceConfirmationAndPreservesCredentialsAndSessions(): void
    {
        $this->requirements->require_for_user($this->target, 'job-clear');
        $beforePass = get_userdata($this->target)->user_pass;
        $sessions = WP_Session_Tokens::get_instance($this->target);
        $token = $sessions->create(time() + HOUR_IN_SECONDS);
        $admin = new Admin($this->jobs);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->denied(fn () => $admin->requirement_clear(), 405);
        $_SERVER['REQUEST_METHOD'] = 'POST';

        wp_set_current_user($this->target);
        $_POST = ['user_id' => (string) $this->target, 'confirm_clear' => '1'];
        $_REQUEST['_wpnonce'] = wp_create_nonce('bpr_requirement_clear_' . $this->target);
        $this->denied(fn () => $admin->requirement_clear(), 403);

        wp_set_current_user($this->admin);
        unset($_REQUEST['_wpnonce']);
        $this->denied(fn () => $admin->requirement_clear(), 403);

        $_REQUEST['_wpnonce'] = wp_create_nonce('bpr_requirement_clear_' . $this->target);
        unset($_POST['confirm_clear']);
        $this->denied(fn () => $admin->requirement_clear(), 400);
        self::assertTrue(Requirements::is_pending(get_userdata($this->target)));

        $cleared = $this->requirements->clear_by_operator($this->target);
        self::assertIsArray($cleared);
        self::assertSame('cleared', $cleared['status']);
        self::assertSame('admin_clear', $cleared['done_via']);
        self::assertSame($this->admin, $cleared['actor_id']);
        self::assertSame($beforePass, get_userdata($this->target)->user_pass);
        self::assertTrue($sessions->verify($token));
        self::assertWPErrorCode('not_pending', $this->requirements->clear_by_operator($this->target));
    }

    public function testPartialWriteFailuresAndCompetingTransitionsPreserveConsistentState(): void
    {
        $freshUser = $this->user('subscriber');

        // 1. Forced _bpr_state_meta write failure when creating a requirement leaves no partial record.
        $failMeta = static fn ($check, $objectId, $metaKey) => $metaKey === Requirements::META_DATA ? false : $check;
        $this->filter('add_user_metadata', $failMeta, 10, 3);
        $this->filter('update_user_metadata', $failMeta, 10, 3);

        self::assertWPErrorCode('storage', $this->requirements->require_for_user($freshUser, 'job-meta-blocked'));
        self::assertSame('none', Requirements::get($freshUser)['status']);
        self::assertSame('', get_user_meta($freshUser, Requirements::META_STATE, true));
        self::assertSame('', get_user_meta($freshUser, Requirements::META_DATA, true));

        remove_filter('add_user_metadata', $failMeta, 10);
        remove_filter('update_user_metadata', $failMeta, 10);

        // Seed a known pending requirement.
        $seeded = $this->requirements->require_for_user($this->target, 'job-initial');
        self::assertIsArray($seeded);
        self::assertSame('pending', $seeded['status']);

        // 2. Forced _bpr_state_meta write failure during complete/clear never reports a transition with stale metadata.
        $this->filter('add_user_metadata', $failMeta, 10, 3);
        $this->filter('update_user_metadata', $failMeta, 10, 3);

        self::assertFalse(Requirements::complete_for_user($this->target, 'recovery'));
        self::assertFalse(Requirements::clear_by_system($this->target, 'invalidated', $this->admin));
        self::assertWPErrorCode('storage', $this->requirements->clear_by_operator($this->target));
        self::assertSame($seeded, Requirements::get($this->target));

        remove_filter('add_user_metadata', $failMeta, 10);
        remove_filter('update_user_metadata', $failMeta, 10);

        // 3. Forced _bpr_state write failure rolls _bpr_state_meta back to the prior snapshot.
        $failState = static fn ($check, $objectId, $metaKey) => $metaKey === Requirements::META_STATE ? false : $check;
        $this->filter('add_user_metadata', $failState, 10, 3);
        $this->filter('update_user_metadata', $failState, 10, 3);

        self::assertWPErrorCode('storage', $this->requirements->require_for_user($freshUser, 'job-state-blocked'));
        self::assertSame('none', Requirements::get($freshUser)['status']);
        self::assertSame('', get_user_meta($freshUser, Requirements::META_DATA, true));

        self::assertFalse(Requirements::complete_for_user($this->target, 'recovery'));
        self::assertWPErrorCode('storage', $this->requirements->clear_by_operator($this->target));
        self::assertSame($seeded, Requirements::get($this->target));
        self::assertSame(0, get_user_meta($this->target, Requirements::META_DATA, true)['done_at'] ?? -1);
        self::assertSame('', get_user_meta($this->target, Requirements::META_DATA, true)['done_via'] ?? 'corrupted');

        remove_filter('add_user_metadata', $failState, 10);
        remove_filter('update_user_metadata', $failState, 10);

        // 4. Stale completion/clear based on an older pending record cannot overwrite a newer requirement.
        update_user_meta($this->target, Requirements::META_DATA, array_merge($seeded, ['req_at' => 1700000100]));
        $olderSnapshot = Requirements::get($this->target);
        self::assertSame(1700000100, $olderSnapshot['req_at']);

        $newer = $this->requirements->require_for_user($this->target, 'job-newer');
        self::assertIsArray($newer);
        self::assertGreaterThan($olderSnapshot['req_at'], $newer['req_at']);

        self::assertFalse(Requirements::complete_for_user($this->target, 'recovery', $olderSnapshot['req_at']));
        self::assertFalse(Requirements::complete_for_user($this->target, 'profile', null, 'job-initial'));
        self::assertFalse(Requirements::clear_by_system($this->target, 'invalidated', $this->admin, $olderSnapshot['req_at']));
        self::assertFalse(Requirements::clear_by_system($this->target, 'admin_password_change', $this->admin, null, 'job-initial'));
        self::assertWPErrorCode('not_pending', $this->requirements->clear_by_operator($this->target, $olderSnapshot['req_at']));
        self::assertWPErrorCode('not_pending', $this->requirements->clear_by_operator($this->target, null, 'job-initial'));

        $admin = new Admin($this->jobs);
        $_POST = [
            'user_id' => (string) $this->target,
            'req_at' => (string) $olderSnapshot['req_at'],
            'confirm_clear' => '1',
        ];
        $_REQUEST['_wpnonce'] = wp_create_nonce('bpr_requirement_clear_' . $this->target);
        $this->denied(fn () => $admin->requirement_clear(), 400);

        self::assertSame($newer, Requirements::get($this->target));
        self::assertTrue(Requirements::is_pending(get_userdata($this->target)));
    }

    public function testPaginationAndAdminRequirementsViewHideNavWhenEmptyAndRenderSafelyWhenPopulated(): void
    {
        // Nav link stays hidden on sites with zero recorded requirements.
        $emptyHtml = $this->screen();
        self::assertStringNotContainsString('view=requirements', $emptyHtml);

        for ($i = 0; $i < 22; ++$i) {
            $uid = $this->user('subscriber');
            $this->requirements->require_for_user($uid, 'job-page');
        }
        $page1 = $this->requirements->query('pending', 1, 20);
        self::assertIsArray($page1);
        self::assertSame(22, $page1['total']);
        self::assertSame(2, $page1['pages']);
        self::assertCount(20, $page1['items']);

        $page2 = $this->requirements->query('pending', 2, 20);
        self::assertIsArray($page2);
        self::assertCount(2, $page2['items']);

        // Nav link appears once requirements exist, and view=requirements renders stats and pagination.
        self::assertStringContainsString('view=requirements', $this->screen());
        $_GET = ['view' => 'requirements', 'req_status' => 'pending', 'req_notice' => 'cleared'];
        $reqHtml = $this->screen();
        self::assertStringContainsString('Password-change requirements', $reqHtml);
        self::assertStringContainsString('Password-change requirement cleared.', $reqHtml);
        self::assertStringContainsString('req_page=2', $reqHtml);
        self::assertStringContainsString('Clear requirement', $reqHtml);
    }

    public function testMultisiteScopesQueriesAndClearActionsToCurrentSite(): void
    {
        if (!is_multisite()) {
            self::markTestSkipped('Multisite-only requirement isolation checks.');
        }

        $blogId = wpmu_create_blog('bpr-req-' . wp_rand(10000, 99999) . '.example.test', '/', 'Req Subsite', $this->admin);
        self::assertIsInt($blogId);
        $this->blogs[] = $blogId;

        $subsiteUser = $this->user('subscriber');
        remove_user_from_blog($subsiteUser, get_current_blog_id());
        add_user_to_blog($blogId, $subsiteUser, 'subscriber');

        // Root site cannot target a non-member; subsite can.
        self::assertWPErrorCode('forbidden', $this->requirements->require_for_user($subsiteUser));
        switch_to_blog($blogId);
        self::assertIsArray($this->requirements->require_for_user($subsiteUser, 'subsite-job'));
        self::assertSame(1, $this->requirements->counts()['pending']);
        restore_current_blog();

        // Root site counts exclude non-members, while network-wide is_pending still sees global usermeta.
        self::assertSame(0, $this->requirements->counts()['pending']);
        self::assertTrue(Requirements::is_pending(get_userdata($subsiteUser)));
        self::assertWPErrorCode('forbidden', $this->requirements->clear_by_operator($subsiteUser));
    }

    public function testUninstallDeletesAllRequirementUsermeta(): void
    {
        $second = $this->user('subscriber');
        $this->requirements->require_for_user($this->target, 'job-uninstall');
        $this->requirements->require_for_user($second, 'job-uninstall');
        Requirements::complete_for_user($second, 'recovery');

        if (!defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', true);
        }
        require dirname(__DIR__) . '/uninstall.php';

        wp_cache_flush();
        self::assertSame('none', Requirements::get($this->target)['status']);
        self::assertSame('none', Requirements::get($second)['status']);
        self::assertSame('', get_user_meta($this->target, Requirements::META_STATE, true));
        self::assertSame('', get_user_meta($second, Requirements::META_DATA, true));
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

    private function denied(callable $handler, int $status): void
    {
        $this->filter('wp_die_handler', static fn () => static function ($message, $title, $args) {
            throw new RuntimeException(strip_tags((string) $message), (int) ($args['response'] ?? 500));
        });
        try {
            $handler();
            self::fail('Expected the request to be denied.');
        } catch (RuntimeException $error) {
            self::assertSame($status, $error->getCode(), $error->getMessage());
        }
    }

    private function user(string $role, ?string $login = null): int
    {
        $login ??= 'bpr_req_' . str_replace('-', '', wp_generate_uuid4());
        $id = wp_insert_user([
            'user_login' => $login,
            'user_email' => rtrim($login, '.') . '@example.test',
            'user_pass' => 'Original-req-password-2026!',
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
