# Development and verification

Runtime PHP is in `bulk_password_reset.php`, `includes/`, and `uninstall.php`. Development dependencies are never shipped. Keep the entry-point filename stable for existing installations.

## Local checks

Use PHP 8.2+ with mysqli, mbstring, DOM/XML and zip, plus Composer 2:

```sh
composer install
composer validate --strict
composer lint
composer standards
composer compatibility
composer audit --locked
composer metadata
composer package
```

The package script includes only explicitly listed runtime files, the plugin readme, license, and translations. It fails on inconsistent release metadata. Build output is `dist/bulk-password-reset-VERSION.zip`.

WordPress Coding Standards applies to all shipped PHP. A single filename exception preserves the historical `bulk_password_reset.php` activation basename. Tests and build scripts use ordinary PHP style and are syntax-checked separately. The PHP tools in `scripts/` have file DocBlocks describing their purpose, usage, outputs and package boundary; they do not need WordPress plugin activation headers. PHPCompatibilityWP supplements syntax tests; it is not proof of compatibility with every future PHP version.

Composer resolves development dependencies for PHP 8.2.0 through `config.platform.php`, including when updating the lock file on a newer interpreter. Keep that target aligned with the plugin's minimum supported PHP version. CI also runs `composer check-platform-reqs` against each actual interpreter, so the resolution target does not replace runtime verification.

PHPUnit remains on the PHP 8.2-compatible 11.x line. Dependabot still proposes compatible minor/patch updates, while PHPUnit major upgrades require a deliberate compatibility review. Do not raise the plugin's PHP minimum just to accommodate a test-tool update. CI installs WP-CLI 2.12.0 from its official release asset with a fixed SHA256 and bounded download retries; update both version and checksum when changing that tool.

Core installation loads `.github/scripts/wp-cli-logger.php` to format messages as plain text, avoiding the pinned color helper's null-offset deprecation on PHP 8.5+. Success, warning, error and debug messages remain visible; PHP error reporting and failure exit codes are unchanged. Raw setup diagnostics remain in the debug log and job output, and every non-probe debug line still fails the report. Remove this adapter when a verified WP-CLI release fixes the helper.

## Integration tests

Tests run against **real WordPress**, using a disposable installed site rather than mocked WordPress functions. They create and delete users and change their passwords. Never point them at a production site.

1. Create a fresh WordPress database and installation using WP-CLI or your local environment.
2. Add `define( 'BPR_TESTING', true );` to that disposable site's `wp-config.php`. The test bootstrap refuses to run without this marker.
3. Set `BPR_WP_ROOT` to the absolute WordPress directory and run `composer test`.

```sh
export BPR_WP_ROOT=/tmp/bpr-wordpress
composer test
```

The test suite intercepts WordPress mail in memory. Its fixtures use `.test` addresses. It covers permission denial, per-user policy, privileged accounts, CSRF protection, POST-only mutation, job ownership, confirmation, reset-key hashing/single use/expiry, both modes, sessions, mail failures, durable progress, interrupted work, locks, cancellation, role changes, custom roles, and more than 100 users. `CliTest.php` exercises both in-process fault injection and real `wp bulk-password-reset` subprocess runs (using `tests/cli-harness.php` and `.github/scripts/wp-cli-logger.php`) across exit codes, JSON/stderr separation, read-only previews, multi-batch resume/cancel and multisite. Multisite-specific tests run in the multisite matrix entry.

Both CI matrices explicitly set `WP_DEBUG=true`, `WP_DEBUG_DISPLAY=false` and an absolute `WP_DEBUG_LOG` outside the WordPress installation and packaged plugin, in the environment's `reports/` directory. The PHPUnit bootstrap records the actual PHP/WordPress logging settings and writes one probe. The collector requires that proof, preserves the raw log/settings and fails on missing capture or any other nonempty log line; it does not suppress core, dependency or fixture warnings. Review unexpected lines before changing any classification. PHPUnit separately reports diagnostics intercepted by its error handler and fails on warnings, notices and deprecations. This only configures disposable CI sites, not installed plugins or production logging.

CI installs WordPress with MySQL 8.0. The matrix covers minimum WordPress 6.8/PHP 8.2, latest WordPress on PHP 8.2–8.6, and latest WordPress multisite on PHP 8.4. Inspect each run's generated report for what actually ran; a workflow definition alone is not a completed GitHub run. [Verification and reports](docs/VERIFICATION.md) describes the evidence and manual acceptance process without requiring a new document per release.

## WordPress pre-release testing

The separate **WordPress pre-release compatibility** workflow resolves the active WordPress Beta/RC tag from `api.wordpress.org` once per run (falling back to `nightly` between Beta/RC cycles, or accepting an explicit `X.Y-betaN` / `X.Y-RCN` / `nightly` override on manual dispatch), and runs the suite across PHP **8.2, 8.4 and 8.6** on single sites and PHP **8.4** on multisite. Both the stable and pre-release workflows run on pull requests, master pushes, Monday and Thursday mornings (catching mid-week WordPress `x.y.z` point releases and PHP security patches promptly), and manual dispatch. `latest` in the stable matrix continues to mean the latest stable WordPress; it is not an RC selector. The shared `.github/actions/wordpress-tests` action keeps installation, safety markers, pinned WP-CLI, mail interception, test execution and evidence collection consistent between workflows.

These pre-release jobs are independent of the release workflow and are not added to required branch checks. Failures still fail their jobs and overview; there is no `continue-on-error`. The **Pre-release results overview** and **prerelease-report** artifact show the resolved target and only that run's compatibility results. They do not certify the separate quality/security checks, manual acceptance or compatibility with a future final release. Both collectors verify requested versus installed WordPress/PHP versions and reject reports from another profile or run.

No manual workflow edit is needed when WordPress advances across Beta, RC, point-release RC or nightly builds. On WordPress.org, `Tested up to: X.Y` covers all `X.Y.Z` maintenance releases without republishing; update `Tested up to` only after testing a new major `X.Y` release, and graduate new PHP minors (such as PHP 8.6) into the stable `ci.yml` matrix once `latest` stable WordPress officially supports them (updating master branch-protection required checks to match). Keep the minimum-version coverage and PHP 8.2 Composer resolution target, and never raise the plugin's minimum PHP requirement just to accommodate a dev-tool update.

Use only a disposable localhost site for manual RC testing. For example, on an existing disposable installation: `wp core update --version=7.2-RC3 --path=/absolute/path/to/test-site`, followed by `wp core update-db` and the usual marked-site integration tests. The [official RC announcement](https://wordpress.org/news/2026/11/wordpress-7-2-release-candidate-3/) also describes WordPress Beta Tester. RC tests do not verify external mail delivery or replace browser checks. [Issue #14](https://github.com/rubenwoudsma/bulk-password-reset/issues/14) tracks those checks, the core-upgrade scenario, development-note triage and the later compatibility declaration. This CI change does not change `Tested up to`, publish a version or enable SVN uploads.

## GitHub Actions results overview

Open a **Quality and security** run in GitHub Actions and select **Summary**. The **CI results overview** job publishes one overview after the other jobs finish, including failed runs where reporting can still execute. It lists the seven test environments, installed WordPress/PHP versions, passed/failed/error/skipped test executions, assertions, coding standards, PHP compatibility, dependency audit, release metadata, and official Plugin Check result. Totals count executions across the matrix, rather than unique tests.

Download **ci-report** from the run's **Artifacts** section for `overview.md`, `overview.json`, the per-environment PHPUnit JUnit XML, Composer audit JSON, and available Plugin Check output. The overview links to the installable **plugin-package** artifact and records its ZIP checksum. Artifacts require GitHub sign-in and expire after 14 days. A generated package does not imply that checks passed or that WordPress.org approved or published it.

The stable and pre-release overviews also show verified debug capture and unreviewed log-line counts for each environment. Each integration artifact includes `wordpress-debug.log` and `wordpress-debug.json` when the bootstrap ran; early setup failures retain whatever evidence is available and cannot be reported as a clean log. These files use synthetic CI data, not live-site logs.

Reporting uses Python 3's standard library, available on the Ubuntu CI runner, with no Python packages to install. Run its regression checks locally with `python3 -m unittest discover -s tests/reporting -v`. The collector rejects missing, duplicate, or foreign-run reports and distinguishes skipped checks and unavailable test results from passes. It also checks GitHub's job outcomes independently of the report data and fails the overview job when evidence is incomplete or checks failed. Original check failures remain failures; no `continue-on-error` is used. A cancelled run, unavailable runner, or checkout failure can prevent a report from being published; the run and job logs remain authoritative.

## Manual acceptance checks

On staging, test the complete admin forms and Users bulk action, mail delivery to a controlled address, the recipient's reset link, and browser-session revocation. Include a custom role, an account with multiple roles, and a multisite network if applicable. Screen-reader labels and native WordPress controls are used; a formal accessibility audit has not been performed.

The recipient count is a preview of candidates. Role membership is evaluated on each page, with an upper account-ID bound captured at preview. Previously existing users can enter or leave selected roles; users created later are excluded. This avoids loading all matching account IDs into memory.

## Interrupted jobs and locks

Progress is checkpointed before each account. If a request is interrupted after that checkpoint, the account's outcome is uncertain and it is not replayed. The next batch records its ID for review. The latest job retains up to 100 failed IDs and 100 uncertain IDs; aggregate counts continue without that reporting bound.

A unique database option serializes mutation requests. Normal completion, exceptions, and ordinary PHP fatal shutdown release the lock. A forcibly killed PHP process can leave a lock. **Only after verifying that no reset request remains running**, an administrator can clear that site's lock using:

```sh
wp option delete bpr_job_lock --url=https://the-affected-site.example
```

The plugin never automatically steals a lock from a possibly active sender. Completed resets cannot be rolled back. A mail failure after immediate invalidation leaves the password changed; use the account's normal WordPress recovery flow after fixing mail.

## Email templates and transport checks

Email preferences are site-local in `bpr_email_settings`. `Email_Settings` validates the format and public Media Library image, `Email` renders/sends, and `Email_View` provides protected preferences and fictional examples. `Service` retains all recipient authorization and native reset-key operations. `Jobs` snapshots format/image ID at preview; older stored jobs without that field remain plain text. Uninstall removes the preferences on each network site.

`EmailTest.php` covers settings validation, POST/nonce/permission checks, safe examples, image validation, job snapshots, locales, multisite and actual core recovery in both formats and modes. `EmailTransportTest.php` builds real PHPMailer MIME with a transport that never delivers, checks multipart alternatives and sender/SMTP hooks, and checks HTML → plain → unrelated mail plus failure/short-circuit cleanup. Tests and fixtures must use synthetic addresses and must never retain real reset URLs from production.

HTML uses per-message Content-Type headers and a temporary, message-matched `phpmailer_init` callback for the plain alternative, without adding custom headers. The callback and `AltBody` are cleaned up in `finally`, including failures and API short circuits. API adapters that bypass PHPMailer own MIME alternatives. No transport, From address or SMTP credential is configured by this plugin. The existing absence of native `retrieve_password_title` / `retrieve_password_message` calls is intentional; use the ordinary WordPress mail/sender/transport hooks. Arbitrary template editing is outside the feature.

Before publication, inspect the saved previews and send samples through the site's actual mail provider. Check HTML/plain text, both reset modes, a trailing-period username, note escaping/Unicode, missing/blocked images, narrow screens and RTL. Exercise Outlook, Gmail and Apple Mail where available; browser screenshots and a local SMTP sink verify structure/MIME, not every client's rendering or real-world inbox placement.

## Translations

Use consistent user-facing terms: **user** for a WordPress user (Dutch: gebruiker), **account** for credentials and access (gebruikersaccount), **recipient** for someone selected to receive a reset email (ontvanger), and **administrator** for the person operating the tool (beheerder). Preview counts include protected users, so label them as selected users rather than promising a recipient count. Keep `owner` as an internal job field; on screen, say the administrator who started the reset.

Preserve unchanged gettext strings and add translator context where necessary. Changed 2.0.1 phrases need corresponding translation updates on translate.wordpress.org; regenerating the POT does not approve or publish Dutch translations.

The text domain is `bulk-password-reset`. New translations can be managed through WordPress.org. To regenerate the source catalog, run `wp i18n make-pot . languages/bulk-password-reset.pot --slug=bulk-password-reset --domain=bulk-password-reset --exclude=vendor,tests,scripts,dist,build`. Legacy underscored-domain catalogs were removed because they describe a different interface.
