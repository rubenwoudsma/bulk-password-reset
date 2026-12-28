=== Bulk Password Reset – Force & Batch Password Resets by Role ===
Contributors: rubenw
Tags: password reset, reset password, users, user role, bulk
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 2.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Reset WordPress passwords in bulk by role or user. Preview first, email reset links, require changes at sign-in, or invalidate sessions. Free.

== Description ==

With Bulk Password Reset, you can reset WordPress user passwords in bulk by role or by selecting individual users. Preview the recipients before sending reset links or changing passwords, then follow progress in the WordPress dashboard.

Send reset links when users can keep their existing passwords until they choose new ones. Require a password change before next sign-in when active users should finish their current session first. Use immediate invalidation when eligible users' passwords and browser sessions need to stop working now.

Every feature is free, with no paid edition or total user limit. Your own account and privileged accounts are protected. No separate registration, telemetry or third-party service is required.

= When to use Bulk Password Reset =

* **After an account import or site migration.** Send links to the users who need to choose a new password.
* **For planned credential rotation without interrupting active work.** Email reset links and require recipients to choose a different password before their next password sign-in, then track pending and completed changes.
* **When you suspect password exposure.** Test outgoing mail, then invalidate the affected users' passwords and browser sessions if access must stop immediately.
* **For a targeted reset on a membership or training site.** Choose the affected roles or users and use the results to see which accounts need follow-up.

= Three reset modes =

* Send reset links: each user receives a WordPress single-use password-reset link. Existing passwords and browser sessions continue working until the user changes their password.
* Require change before next sign-in: each user receives a WordPress single-use password-reset link while their current browser session stays active. Once the email is accepted for sending, their next password sign-in is blocked until they set a different password through the reset link or their profile.
* Invalidate immediately: replace each eligible user's password with a unique, unknown random value, end their browser sessions, and email a link to choose a new password. Passwords are never emailed.

Immediate invalidation cannot be undone. If email fails in immediate mode, the password still changes; in require mode, a failed email leaves the account unblocked and marks it for review. Test outgoing mail before starting. Application passwords, passkeys and external identity-provider sessions are not revoked or blocked by password-sign-in requirements.

= Designed for careful administration =

* Role selection, including custom roles, or individually selected users.
* A preview and explicit confirmation before a reset starts.
* Batches of up to 20 selected users per request, with no total user limit or paid tier. Click Continue to run each next batch; no background worker or cron is required.
* Resume a job for 48 hours. One active job per site; only its originating administrator can run or cancel it.
* Optional plain-text email note and user-locale support.
* Plain-text emails by default, or optional HTML emails with a reset button and your site's logo.
* Safe email previews and a nonfunctional test message sent only to your own profile address.
* Optional WP-CLI commands (`wp bulk-password-reset`) for read-only previews, confirmed resets (`--mode=link`, `--mode=require` or `--mode=invalidate`), status, resume and cancellation.
* Durable per-account requirement tracking (**Pending password change**, **Password changed** and **Requirement cleared**) with current-password reuse prevention and confirmed administrator clear controls.
* A light, responsive admin layout with clear steps, reset-mode cards, and progress reports.
* WordPress reset-key generation, hashing, expiration and single-use validation.
* Per-request operator permissions and per-account edit checks.
* Separate counts for emails accepted for sending, failures, protected accounts, interrupted outcomes, required changes and password invalidations.

Your own account, administrators, super administrators, and accounts that can manage settings or edit users are always excluded, even if they also hold a selected role. Accounts later promoted to an administrative capability automatically bypass any older pending requirement. Use WordPress's individual recovery flow for privileged accounts.

Role-based selections are evaluated again during processing. Accounts registered after the preview are excluded; existing accounts whose roles change may enter or leave the selection. The preview count is a candidate count, not a promise of successful resets.

= Pair with Woudloper Breached Password Check =

Want to ensure users choose a password that has not appeared in public data breaches? Pair Bulk Password Reset with the free [Woudloper Breached Password Check](https://wordpress.org/plugins/woudloper-breached-password-check/) plugin. It screens new, reset, profile and optional sign-in passwords using privacy-preserving Have I Been Pwned `k`-anonymity range checks (`5`-character SHA-1 prefixes only, with response padding and fail-open timeouts), and can delegate breached sign-in resets directly to Bulk Password Reset.

= Multisite =

Only super administrators can use this tool on multisite. Selection is limited to members of the current site. Passwords, browser sessions and pending password-change requirements apply to the shared WordPress user account across the network; activate the plugin network-wide when enforcing sign-in requirements across subsites. This is not a network-wide selection screen.

= Privacy =

WordPress sends mail to the account's existing email address through your site's mail configuration. The plugin stores one site's latest job, its administrator ID, selected roles or user IDs, optional note, confirmed email format/logo ID, progress and aggregate counts in a non-autoloaded database option. When a password change is required, two minimal user-meta keys (`_bpr_state` and `_bpr_state_meta`) record only the status (`pending`, `completed` or `cleared`), timestamps, originating blog/job ID and completion/clear origin—never passwords, password history, reset links, reset keys or email addresses. Site-local email preferences and all requirement user meta are removed on uninstall. WordPress stores the hashed reset key in its own user record. Optional logos use a static Media Library image URL, which an email client may request; no recipient-specific image URL or tracking pixel is added.

An unfinished reset expires after 48 hours and cannot then be resumed. The latest results retain up to 100 user IDs with failed resets and 100 with unknown outcomes for review. Completed and cancelled results keep their status after the resume deadline. Results are replaced by the next preview or deleted on uninstall; opening the chooser does not erase them. Existing log files from older plugin versions are not automatically removed; administrators should inspect and remove them. No data is sent to the plugin author.

== Installation ==

1. Back up your site and verify outgoing email on a staging site.
2. Install the plugin ZIP using Plugins > Add New Plugin > Upload Plugin, or replace the existing bulk-password-reset directory.
3. Activate the plugin and open Users > Bulk Password Reset.
4. Select roles and a reset mode, add an optional note, and review the preview.
5. Confirm and start. Use Continue for each remaining batch, or cancel remaining work.
6. Review the results on step 3. Choose Start a new reset to return to the chooser; the previous results remain available until you create another preview.

Requires WordPress 6.8 or newer and PHP 8.2 or newer.

== Screenshots ==

1. Select recipient roles, choose the reset mode, and add an optional email note.
2. Review candidate accounts and explicitly confirm before starting a reset.
3. Review the completed reset on step 3, then choose Start a new reset when ready.
4. Preview the optional HTML password reset email with your site logo and a clear reset button.
5. Track pending, completed, and cleared password-change requirements with confirmed clear controls.

== Frequently Asked Questions ==

= Is there a user limit or paid version? =

No. All features are free. The 20-candidate batch size bounds each request; it does not limit the total number of users in a job.

= Can I reset WordPress passwords by role or for selected users? =

Yes. Select one or more roles, including custom roles, under Users > Bulk Password Reset, or select individual users on the Users screen and choose Preview password reset. Review the preview, choose a reset mode and confirm before processing. Your own account, administrators and other privileged accounts are excluded.

= What happens when I invalidate passwords immediately? =

Sending reset links leaves existing passwords working. Choose immediate invalidation when eligible users' existing passwords and browser sessions must stop working immediately. The plugin emails a link so each user can choose a new password. Verify outgoing mail first. Invalidation still changes a password if sending the email fails. Application passwords and external identity-provider sessions are not revoked.

= How does requiring a password change before next sign-in work? =

Choose Require change before next sign-in when currently signed-in users should finish their active session, while their next password sign-in requires choosing a new password first. Each eligible recipient is emailed a WordPress single-use reset link; only after WordPress accepts the email is the account marked Pending password change. Existing browser cookies continue working until sign-out or expiry. New password sign-ins are blocked until the user sets a different password (reusing the current password is rejected without storing password history). Administrators can review Pending, Password changed and Requirement cleared counts under Users > Bulk Password Reset > Password requirements, or clear a pending requirement after confirmation. Application passwords, passkeys and external identity-provider sessions are not blocked.

= Can I choose one shared password for everybody? =

No. Shared passwords, configurable reset keys and plaintext password emails from older versions have been removed.

= Can I add my site's logo and use HTML reset emails? =

Yes. Open Users > Bulk Password Reset > Email settings. Plain text remains the default. Choose HTML and optionally use the configured site logo or a public PNG, JPEG or GIF from the Media Library. The site name and reset link remain usable without images. Save, review both mode examples and send a nonfunctional test to your own profile address before creating a real reset preview. Settings are captured when a bulk-reset preview is created; existing jobs, including jobs from older versions, keep their original format.

The plugin uses your existing WordPress mail configuration. Standard PHPMailer/SMTP mail includes HTML and a readable plain-text alternative. API providers that bypass PHPMailer receive the HTML body and content-type header and control their own MIME alternatives. Check delivery and rendering through your provider. Native WordPress retrieve_password_title and retrieve_password_message filters are not called by this plugin; this preserves the existing behaviour. Normal wp_mail and sender/transport hooks remain available.

= Can I run bulk password resets with WP-CLI? =

Yes, when WP-CLI is installed on your server. WP-CLI is completely optional and never required for dashboard use. Run `wp bulk-password-reset` with `preview`, `start`, `status`, `resume` or `cancel`, supplying an authorized `--user` (and an explicit `--url=<site-url>` command-line flag on multisite, using a super administrator; implicit default-site selection and `wp-cli.yml` `url` defaults do not satisfy this). CLI previews are read-only and preserve existing reports; `start` and `cancel` require interactive confirmation or `--yes`.

= What does a successful email count mean? =

It means WordPress accepted the email for sending, not that it arrived. Check your mail provider for delivery problems. A subsequent WordPress password-reset request can supersede an earlier link.

= What if a request stops halfway through? =

Progress is saved before each account is processed. An account with an uncertain outcome is not automatically retried. Review that account separately. Closing the page stops further batches; you can return within 48 hours.

= What changes when upgrading from 1.x? =

The old settings, including stored shared passwords and custom keys, are deleted when an authorized administrator next opens WordPress administration or activates the plugin. New jobs start in link mode. The legacy plugin entry-point filename is retained so existing installations remain activated. Old translation files and the old reset handlers are replaced.

== Changelog ==

= 2.2.1 =
* Place WordPress administration notices cleanly above the plugin header card (`wp-header-end`).
* Add a sidebar companion status card and documentation link for the free Woudloper Breached Password Check plugin.
* Clarify the WordPress.org directory title while keeping `Bulk Password Reset` concise on the installed Plugins screen, and add directory screenshot 5 for password-change requirements.

= 2.2.0 =
* Add Require change before next sign-in mode (`require` in dashboard and WP-CLI), keeping active browser sessions working while blocking new password sign-ins until a different password is set.
* Send the reset email before recording a pending sign-in requirement so failed notifications are flagged for review without locking out the recipient.
* Reject reusing the current password during required resets and self-service profile updates without storing password history.
* Add the Password requirements screen with Pending password change, Password changed and Requirement cleared counts, paginated history, confirmed administrator clear controls, and full uninstall cleanup.
* Keep requirement state and audit metadata consistent across partial database writes or stale requests, and bypass promoted administrators automatically.
* Add lifecycle hooks and a guarded login-policy helper so companion security plugins can record pending password-change requirements for eligible non-privileged accounts.

= 2.1.0 =
* Add optional HTML reset emails with a clear reset button, copyable link and plain-text alternative through standard PHPMailer mail.
* Add site-logo or Media Library image branding, with accessible text when images are unavailable.
* Add protected email settings, nonfunctional previews and test mail restricted to the current administrator's profile address.
* Capture email preferences per job; preserve plain-text formatting for jobs created before this feature.
* Add optional WP-CLI commands (`wp bulk-password-reset`) for read-only previews, confirmed batch execution, status, resume and cancellation.
* Add a Leave a review link to the installed Plugins screen.

= 2.0.2 =
* Preserve usernames ending in a period when reset links are made clickable, in both reset modes.
* Enable and verify WordPress debug logging in CI, retain logs and fail reports on missing or unreviewed diagnostics.

= 2.0.1 =
* Keep completed, cancelled and expired reset results on step 3, with an explicit Start a new reset action and a link back to the previous results.
* Finish exact 20-user batch multiples without an empty Continue request, using bounded look-ahead without changing the next recipient.
* Use the plugin icon in the header and move the Ruben Woudsma logo into the Made by card; both images are bundled locally.
* Clarify selected users, recipients, accounts and administrator terminology, and refresh the translation template.
* Keep completed and cancelled statuses after the 48-hour resume deadline.
* Clarify the directory description, role-based reset FAQs and free feature set, and refresh the listing banner with a visual reset-link workflow.

= 2.0.0 =
* Rebuild the plugin's reset flow with authorization, per-user permissions, nonces, confirmation, and protected accounts.
* Replace the vulnerable legacy bulk-action path associated with CVE-2026-14873.
* Use secure WordPress reset links; remove shared passwords, custom reset keys, and plaintext password emails.
* Add resumable batches, previews, explicit immediate invalidation, session revocation, and honest failure reporting.
* Add automated security regression tests, WordPress coding standards, release checks, and GitHub Actions workflows.
* Introduce a responsive admin interface with locally bundled Ruben Woudsma branding and an author website link.

= 1.3.3 =
* Last historical WordPress.org release. Do not use for new installations.

== Upgrade Notice ==

= 2.2.1 =
Places WordPress admin notices above the plugin header card and adds companion status detection for Woudloper Breached Password Check.

= 2.2.0 =
Adds an optional mode to require a password change before next sign-in, with status tracking and administrator clear controls. Existing reset modes and settings remain unchanged.

= 2.0.2 =
Fixes automatically linked reset URLs for usernames ending in a period. No settings or saved reset jobs need to be migrated.

= 2.0.1 =
Improves completion screens, batch boundaries, branding and wording. No reset settings or stored job data need to be migrated.

= 2.0.0 =
Security rebuild replacing the vulnerable legacy reset path. Requires PHP 8.2 and WordPress 6.8. Old settings are removed; review both reset modes before use.
