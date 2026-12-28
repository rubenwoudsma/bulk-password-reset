# Bulk Password Reset

A free WordPress plugin for bulk password resets by role or selected users. No premium edition, user cap, runtime Composer dependency, telemetry, or external account is required.

Download the [latest stable GitHub Release](https://github.com/rubenwoudsma/bulk-password-reset/releases/latest), including release notes, the installable ZIP and checksum, or install from [WordPress.org](https://wordpress.org/plugins/bulk-password-reset/). Pair with the free companion plugin [Woudloper Breached Password Check](https://wordpress.org/plugins/woudloper-breached-password-check/) to screen new, reset and optional sign-in passwords against Have I Been Pwned `k`-anonymity range checks. See the [security policy](SECURITY.md) for supported versions and the historical vulnerability boundary.

## What administrators can do

Open **Users → Bulk Password Reset**, select roles, choose a reset mode, and preview the candidates. Alternatively, select accounts on the Users screen and choose **Preview password reset**.

The responsive admin screen uses a three-step workflow, clear reset-mode cards, and a separate progress report. Ruben Woudsma's logo and author link appear only on this plugin's screen. The logo and styles are bundled locally; displaying the page makes no request to the author's website and adds no credits to public-facing pages or user emails.

Confirm the preview to begin. Each request handles up to 20 candidates. Use **Continue next batch** until the job finishes; there is no total user limit. Progress is saved, and the originating administrator can resume for 48 hours or cancel remaining work. No background worker or cron is required.

| Mode | Existing password | Browser sessions | Email |
| --- | --- | --- | --- |
| Send reset links (default) | Remains valid until the user resets it | Left intact by this plugin | WordPress single-use reset link |
| Require change before next sign-in | Blocked for new password sign-ins once email is accepted; reusing current password rejected | Existing sessions stay active until sign-out or expiry | WordPress single-use reset link |
| Invalidate immediately | Replaced with a unique unknown random password | Explicitly revoked | Link to choose a new password |

Immediate invalidation cannot be reversed, including if email fails. In `require` mode, mail is sent before storing the pending requirement so mail failures do not lock out the recipient; authorized operators can track **Pending password change**, **Password changed** and **Requirement cleared** under **Users → Bulk Password Reset → Password requirements** and clear individual pending requirements with confirmation. Application passwords, passkeys and external sign-in providers are unaffected. Core or another plugin may apply additional policies when the recipient completes a reset.

The operator needs both `manage_options` and `edit_users`. Every target also requires `edit_user`. Own accounts, administrators, super administrators, and accounts with `manage_options` or `edit_users` are always protected, including accounts with multiple roles, and bypass any older pending requirement if promoted later.

On multisite, only super administrators may operate the plugin. Selection is site-scoped; password, browser-session and pending-requirement changes affect the shared account throughout the network (network-activate the plugin when enforcing `require` mode across all subsites). There is no network-wide recipient selector.

## Optional HTML reset emails

Under **Users → Bulk Password Reset → Email settings**, keep the default plain-text messages or opt into a simple HTML layout. HTML adds a clear reset button and copyable link, with optional branding from the site's configured logo or a public PNG/JPEG/GIF in its Media Library. No author branding or tracking is inserted into users' mail. The site name and recovery instructions remain readable with images blocked.

Save settings, inspect both example modes, and send a nonfunctional test to your own WordPress profile address. These controls do not generate a real key, reset an account, alter a session or replace the latest job report. New bulk-job previews capture the chosen format and image ID; later settings changes do not alter that job. Jobs created before this feature continue using plain text.

The site's configured `wp_mail` transport and sender hooks remain in control. Standard PHPMailer/SMTP delivery includes a readable plain-text alternative. API providers that short-circuit `wp_mail` receive normal HTML and Content-Type headers and control their own MIME alternatives; test them with your provider. Native `retrieve_password_title` and `retrieve_password_message` filters remain unused, as in the existing reset service. This is one controlled template, not a general HTML editor.

See the [email settings screen](docs/email-settings.png) and a [fictional HTML test email](docs/html-reset-email.png). Both use synthetic site details and a nonfunctional link.

## Optional WP-CLI commands

When WP-CLI is available, `wp bulk-password-reset` exposes the same recipient protections, localized plain-text/HTML email snapshots, bounded 20-user batches, checkpoints and ownership rules without keeping a browser tab open. WP-CLI is optional; the command class is not loaded during web requests.

Always pass an explicit authorized WordPress operator with `--user=<id|login>` (and an explicit `--url=<site-url>` command-line flag on multisite, using a super administrator; implicit default-site selection and `wp-cli.yml` `url` defaults are rejected):

```sh
wp bulk-password-reset preview --roles=subscriber --user=admin
wp bulk-password-reset start --roles=subscriber --mode=link --yes --user=admin
wp bulk-password-reset start --roles=subscriber --mode=require --yes --user=admin
wp bulk-password-reset status --format=json --user=admin
wp bulk-password-reset resume <job-id> --max-batches=5 --user=admin
wp bulk-password-reset cancel <job-id> --yes --user=admin
```

- `preview` is strictly read-only and preserves any existing `bpr_job` report.
- `start` and `resume` run sequential 20-user batches to completion by default, flushing the in-process runtime cache between batches, or pause cleanly after `--max-batches=<n>`.
- Output includes only job IDs, timestamps, aggregate counts and bounded failed/unknown user IDs—never passwords, reset keys/URLs, email bodies or recipient addresses. When `--format=json` is selected, warnings go to `stderr` and `stdout` emits a single JSON object.
- Exit codes: `0` clean success, `1` invalid input/unauthorized/missing or expired job/storage failure, `2` confirmation required or declined, `3` active job or lock conflict, `4` completed (or paused at `--max-batches`) with one or more failed or unknown-outcome accounts.

## Requirements and installation

WordPress 6.8+, PHP 8.2+, and working WordPress email. Upload the installable ZIP through Plugins, or replace `wp-content/plugins/bulk-password-reset`. The existing `bulk_password_reset.php` filename is retained to preserve the plugin's activation identity.

Before enabling immediate invalidation, test mail and both modes on a staging copy. The old `bpr_options` settings, including shared passwords and custom reset keys, are discarded on the next authorized admin initialization or activation. Legacy files in uploads or logs are not automatically deleted.

## Maintenance automation

| Workflow | Trigger | Purpose |
| --- | --- | --- |
| Quality and security | Pull requests, master pushes, weekly, manual, release prerequisite | PHP lint, WordPress coding standards, PHP compatibility, dependency audit, metadata consistency, package build, real WordPress integration tests, official Plugin Check |
| WordPress pre-release compatibility | Pull requests, master pushes, weekly, manual | Security/integration suite against an explicitly pinned WordPress RC, including PHP 8.6 and multisite, with its own results overview; independent of release publication |
| Dependency updates | Weekly through Dependabot | Composer and pinned GitHub Actions updates |
| Plugin readme preview | Public pull requests | Joost de Valk's listing preview and preflight comment; no PR checkout or code execution |
| Release plugin | Numeric `MAJOR.MINOR.PATCH` Git tag; manual preview | Reruns CI and verifies reviewed source. Tags publish a GitHub Release with changelog notes, the tested plugin ZIP and checksum. SVN uploads run only when enabled; manual runs preview both destinations. |
| Sync published readme | Manual, master only; dry run by default | Updates only the readme in trunk and the existing stable tag; refuses missing or mismatched stable releases |

All referenced actions are pinned to commit SHAs, with Dependabot tracking updates. General CI has read-only repository permissions and no deployment secrets. The readme-preview workflow has narrowly scoped comment permission and intentionally never checks out pull-request code. No Node build is needed; the small Media Library picker uses WordPress's existing media interface.

The GitHub Release publishing job uses the built-in Actions token with repository-content write permission. SVN upload credentials and its enable setting are handled separately: a disabled SVN upload is skipped successfully. Only push a version tag when public GitHub publication is intended.

See [release setup](docs/RELEASING.md), [development and tests](CONTRIBUTING.md), [verification and reports](docs/VERIFICATION.md), and the [security review](docs/SECURITY-REVIEW.md).

## License

GPL-2.0-or-later. Original plugin by Ruben Woudsma; historical inspiration included Joost de Valk and Pressography. The WordPress.org banner illustrates the current reset-link workflow; its design brief is in `docs/banner-design.txt`. The plugin icon source is in `docs/icon-source.svg`; author-logo attribution is in `assets/README.md`. See `LICENSE` and the historical attribution in Git history.
