# Ethioware Journal: production launch runbook

Deploy the journal at `https://ethioware.org/ethioware-journal` using this sequence. Start with the shared hosting, access, backup and CI steps in [DEPLOY.md](DEPLOY.md). The web deploy alone does not install the schema, private worker scripts, storage, staff grants or secrets.

**Initial state:** all journal feature flags in `api/config.example.php` are false. Production collection and publication require the approvals and staging acceptance below. This guide does not assert that any credentials, reviewer identity, policies or external-service tests have already been provisioned.

## 1. Record launch inputs and approvals

Assign a deployment operator and Anteneh Yimmam, Education Lead, as editorial owner. Record the following in the private release ticket before opening intake:

| Input | Required decision or evidence |
| --- | --- |
| Reviewer | Confirmed staff email, restricted Clerk issuer and verified `user_…` subject; private invitation completed; MFA tested |
| Student policy | Approved `journal-2026-12-25` privacy wording and consent notice, or a reviewed code/content update establishing a different revision |
| Eligibility | High-school students, self-declared on submission; no enrollment verification (changed 2026-12-25) |
| Retention | Decision-based expiry no later than 30 days; maximum pending-file lifetime 90 days; approved abandoned-upload expiry of 1–90 days |
| Guardian process | Approved contact address/process, owner and identity-verification procedure |
| Publishing terms | Supported languages and approval of CC BY 4.0, currently the only implemented submission license |
| Uploads | Acceptance of the implemented formats/limits, quota plan and private-storage backup/retention policy |
| Zenodo | Ethioware-controlled account, production token and separate sandbox rehearsal credentials |
| Operations | Mail delivery owner, cron monitoring, reconciliation owner, backup restore evidence and incident contact |

Keep secrets and single-use invitations in the approved secret/identity-management systems. If a decision changes an implemented policy, update and retest the code and public policy before setting the approval flag. A different license cannot be enabled by changing configuration alone.

The four existing homepage manuscripts remain pending individual rights/status/identifier checks in [JOURNAL_EXISTING_PUBLICATIONS.md](JOURNAL_EXISTING_PUBLICATIONS.md). Do not bulk import or deposit them as part of installation.

**Completion condition:** every launch decision has an owner and recorded approval; unresolved items keep production intake closed.

## 2. Prepare isolated staging and server paths

Use a separate staging document root, database, private storage, staff Clerk test credentials and Zenodo sandbox token. Use synthetic transcripts and manuscripts. Production and staging must never share journal tables or uploaded files.

Reuse the server variables from [DEPLOY.md](DEPLOY.md), adjusted to the environment being provisioned:

```sh
# Server shell; replace all placeholders and repeat in each new SSH session.
EW_ACCOUNT_HOME='/home/ACCOUNT'
EW_DOCROOT="$EW_ACCOUNT_HOME/public_html"
EW_PRIVATE="$EW_ACCOUNT_HOME/ethioware-private"
EW_RELEASE="$EW_PRIVATE/releases/RELEASE_SHA"
EW_PHP='/absolute/path/to/hosting/php'
EW_DB_NAME='ACCOUNT_DATABASE'
EW_DB_CLIENT="$EW_PRIVATE/mysql-client.cnf"
```

For staging, set `EW_DOCROOT` to its own domain root and `EW_PRIVATE`/database variables to staging-only values. Use the hosting PHP CLI selected in cPanel, not an assumed system default. The journal requires PHP 8.1+, mysqli/mysqlnd, mbstring, OpenSSL, cURL and fileinfo, plus MySQL 8+ or MariaDB 10.6+ and Apache-compatible `.htaccess` routing.

**Completion condition:** staging and production resources are separate and each runtime meets the main deployment prerequisites.

## 3. Back up and install the schema

Complete the main runbook’s backup/restore checks before a production migration. Obtain the exact release source in the private `EW_RELEASE` directory. Database SQL is excluded from the web deployment.

1. Confirm the existing database helper points to the intended environment.
2. Confirm the base site schema is installed. Review the migration order and the non-replayable chatbot `ALTER TABLE` in [DEPLOY.md](DEPLOY.md).
3. If missing, apply the shared additive migration, followed by the journal migration:

```sh
mysql --defaults-extra-file="$EW_DB_CLIENT" "$EW_DB_NAME" \
  < "$EW_RELEASE/db/reliability-auth.sql"
mysql --defaults-extra-file="$EW_DB_CLIENT" "$EW_DB_NAME" \
  < "$EW_RELEASE/db/journal.sql"
```

Use a private client option file with mode `0600` for migration credentials. Do not pass a database password on the command line. Both files use `CREATE TABLE IF NOT EXISTS`: a replay creates missing tables but does not repair older table definitions.

4. In the selected database, verify the journal tables and important columns:

```sql
SELECT COUNT(*) AS journal_tables
FROM information_schema.tables
WHERE table_schema = DATABASE() AND table_name IN (
  'journal_accounts', 'journal_grants', 'journal_files', 'journal_verifications',
  'journal_manuscripts', 'journal_versions', 'journal_confirmations',
  'journal_decisions', 'journal_jobs', 'journal_audit', 'journal_notifications'
);
SHOW COLUMNS FROM journal_versions;
SHOW INDEX FROM journal_jobs;
SHOW COLUMNS FROM journal_notifications;
```

Expect **11 tables**, `journal_versions.corresponding_email`, the unique `journal_jobs.one_job` index on `(manuscript_id, version)`, and `journal_notifications.next_attempt_at`. Compare the full schema with the release if any journal tables existed before this installation.

**Completion condition:** all required tables, columns and indexes are present in the correct database, with no unresolved migration errors.

## 4. Provision private storage and upload limits

Create private directories outside **every** hosted domain’s document root:

```sh
umask 077
install -d -m 700 "$EW_PRIVATE/journal-files" "$EW_PRIVATE/workers" "$EW_PRIVATE/logs"
```

The web PHP process and cron user must both be able to access this directory. If their identities differ, resolve ownership/access with the hosting operator. Do not make the directory world-readable. Each saved file is opaque-named and mode `0600`; do not put transcripts under `public_html`, a publicly mapped subdomain or a symlink exposed by the web server.

Configure web PHP in cPanel/MultiPHP INI Editor or the host’s supported interface:

```ini
upload_max_filesize = 20M
post_max_size = 21M
max_file_uploads = 1
```

Confirm these are the **web** values, not only CLI values. Allow the same request sizes through Apache, proxy and WAF limits. Set upload timeouts and disk quotas appropriate to the hosting plan, then test the size boundaries on staging.

| Purpose | Implemented limits |
| --- | --- |
| Manuscript | One PDF; at most 20 MiB |
| Supplements | Up to five selected files; each at most 20 MiB; PDF, CSV, TXT, PNG or JPG |
| Multipart request | One file per request; body bounded to 21 MiB |
| JSON request | Existing shared 65,536-byte boundary remains in effect |

The application checks extension, detected MIME type, file size and PDF signature. This is not an antivirus service; apply the organization’s approved file-handling policy. Private file delivery is authenticated, audited, attachment-only and no-store. Confirm `api/journal/.htaccess` deploys so private responses override default PDF caching.

**Completion condition:** web PHP and CLI can use the private directory, and permitted/oversized/unsupported uploads behave correctly on staging.

## 5. Configure author sign-in

1. Apply `db/journal-auth.sql` to the same database after `db/reliability-auth.sql` and `db/journal.sql`. Then apply `db/journal-admin.sql` (administrator reviewer sessions). Verify `journal_signin_codes`, `journal_sessions`, `journal_admin_sessions` and `journal_admin_totp` exist.
2. Verify PHP mail delivery from `info@ethioware.org` to a test mailbox, and install the maintenance cron from step 8. Configure the exact HTTPS site origin in `PUBLIC_ALLOWED_ORIGINS` if using a staging domain.
3. Set `JOURNAL_LOCAL_AUTH_ENABLED=true` in the server's `api/config.php`. Check syntax with the hosting PHP binary.
4. Open **Submit** over HTTPS. Request and enter the emailed code. Verify that a used or expired code fails, a second address cannot see the first account's drafts, and signing out ends the session.
5. If migrating existing Clerk authors, inventory them before switching providers. Local author accounts use a separate identity namespace. Resolve any existing ownership mapping through a reviewed migration before switching an active journal.

Codes expire in 15 minutes. The browser receives a secure session cookie after verification. Authors can sign in again by requesting another code, and can request private account cleanup in the workspace. Restricted reviewer Clerk sign-in and MFA remain required.

## 6. Configure the journal with writes disabled

Merge this block into server-only `api/config.php`, replacing placeholders with the approved values. Keep intake, publication and notifications off during provisioning:

```php
define('JOURNAL_READ_ENABLED', true); // Only after the migration.
define('JOURNAL_INTAKE_ENABLED', false);
define('JOURNAL_POLICY_APPROVED', false);
define('JOURNAL_PUBLISH_ENABLED', false);
define('JOURNAL_NOTIFICATIONS_ENABLED', false);
define('JOURNAL_PRIVATE_STORAGE', '/home/ACCOUNT/ethioware-private/journal-files');
define('JOURNAL_ABANDONED_DAYS', 'APPROVED_INTEGER_1_TO_90');
define('JOURNAL_GUARDIAN_CONTACT', 'APPROVED_CONTACT_OR_PROCESS');
define('JOURNAL_LANGUAGES', 'APPROVED_LANGUAGE_LIST');
define('JOURNAL_LICENSE', 'cc-by-4.0');
define('JOURNAL_EDITOR_EMAIL', 'CONFIRMED_EDITOR_EMAIL');
define('JOURNAL_ZENODO_ENV', 'production');
define('JOURNAL_ZENODO_PRODUCTION_TOKEN', 'PRODUCTION_TOKEN');
define('JOURNAL_ZENODO_SANDBOX_TOKEN', '');
```

Create the account’s tokens with deposition write and publication-action permissions (`deposit:write` and `deposit:actions`), and verify them in the sandbox rehearsal. Keep tokens server-side; do not put them in URLs, example files or release tickets.

On staging, set `JOURNAL_ZENODO_ENV='sandbox'`, populate only `JOURNAL_ZENODO_SANDBOX_TOKEN`, and keep the production token empty. Production uses its independently controlled account/token. An approval job stores the environment at enqueue time; changing configuration does not convert existing jobs.

| Gate | What it controls |
| --- | --- |
| `JOURNAL_READ_ENABLED` | Database-backed public archive, posted articles, citation exports, sitemap and downloads; leave on during normal incidents |
| `JOURNAL_INTAKE_ENABLED` | New onboarding, draft saves, uploads, invitations, submissions and author maintenance requests |
| `JOURNAL_POLICY_APPROVED` | Additional collection prerequisite; set true only after the recorded policy decision |
| `JOURNAL_PUBLISH_ENABLED` | Whether a newly started publication worker processes jobs |
| `JOURNAL_NOTIFICATIONS_ENABLED` | Whether maintenance sends queued mail |

Intake also requires a valid 1–90-day abandoned period, nonempty guardian contact and language list, and exactly `cc-by-4.0`. The read flag is not an authentication switch. Turning intake off does not revoke staff permissions, remove existing drafts or cancel a running worker.

Before collection, confirm the configured values shown in the workspace match the approved public policy and the editor’s operational process.

**Completion condition:** the public reading experience works, configuration passes PHP syntax checks, and new writes/publication remain paused.

## 7. Provision the journal administrator (single reviewer)

The journal has one administrator who holds every reviewer permission (`verify`, `review`, `publish`, `maintain`). Reviewer access lives in the normal journal app at `/ethioware-journal/reviewer` and needs **two factors**: a one-time code emailed to the administrator address, then a 6-digit authenticator-app code. No separate Clerk instance, `journal_grants` row or hosting-shell reviewer tool is involved.

1. Choose the administrator mailbox privately. Run `php scripts/journal-admin-totp.php ADMIN_EMAIL` on a trusted computer. It prints a 32-character secret and an `otpauth://` link. Add the secret to the authenticator app (enter it manually, or use the link). Do not paste either into a ticket, chat or the repository.
2. In the private `api/config.php` (never committed) set:

```php
define('JOURNAL_LOCAL_AUTH_ENABLED', true);          // requires db/journal-auth.sql and working mail
define('JOURNAL_ADMIN_EMAIL', 'ADMIN_EMAIL');
define('JOURNAL_ADMIN_TOTP_SECRET', 'SECRET_FROM_STEP_1');
```

   Administrator mode is on only when all three are set and valid. While it is on, the Clerk staff path is disabled, so there is one reviewer identity path only.
3. Open `/ethioware-journal/reviewer`, request the email code, enter it, then enter the authenticator code. The reviewer session lasts 4 hours, each authenticator code works once, and attempts are rate-limited. Every reviewer action and document access is written to `journal_audit` under issuer `ethioware-journal-admin`.
4. Test **Student verification** and **Manuscript review** end to end. Then confirm a separate student email session and a signed-out browser both get 401/403 from `/api/journal/reviewer.php`.
5. To rotate or revoke: generate a new secret and replace the config value (this invalidates the old authenticator), or empty `JOURNAL_ADMIN_EMAIL` to turn reviewer access off.

Note: administrator mode treats a compromised administrator mailbox **and** authenticator device as the trust boundary. If the administrator also submits a paper, the same person can decide on it; record a second editor's review for any such paper.

If administrator mode is not configured, the earlier restricted-Clerk path still applies (restricted issuer, exact `user_…` subject in `journal_grants`, MFA). See [the staff Clerk setup](chatbot-admin-clerk.md).

**Completion condition:** the administrator completes both review workflows with email code plus authenticator code, and unrelated accounts are denied.

## 8. Install matching private workers and cron

Install both workers from the **same release commit** as the web code. These scripts are excluded from web rsync and must be updated separately on every compatible release:

```sh
"$EW_PHP" -l "$EW_RELEASE/scripts/journal-worker.php"
"$EW_PHP" -l "$EW_RELEASE/scripts/journal-maintenance.php"
install -m 600 "$EW_RELEASE/scripts/journal-worker.php" "$EW_PRIVATE/workers/journal-worker.php.new"
install -m 600 "$EW_RELEASE/scripts/journal-maintenance.php" "$EW_PRIVATE/workers/journal-maintenance.php.new"
mv "$EW_PRIVATE/workers/journal-worker.php.new" "$EW_PRIVATE/workers/journal-worker.php"
mv "$EW_PRIVATE/workers/journal-maintenance.php.new" "$EW_PRIVATE/workers/journal-maintenance.php"
```

Stop/disable publication scheduling and allow an existing publication run to finish before replacing a worker during an active upgrade. Setting a flag changes subsequent processes, not the one already running.

Before first intake, run a private preflight from the server shell:

```sh
EW_SITE_ROOT="$EW_DOCROOT" "$EW_PHP" <<'PHP'
<?php
require getenv('EW_SITE_ROOT') . '/api/lib/journal.php';
$dbo = ew_db();
j_one($dbo, 'SELECT 1 AS ok');
$path = j_storage();
$probe = tempnam($path, 'preflight-');
if ($probe === false || file_put_contents($probe, 'storage preflight') === false) {
    throw new RuntimeException('Private storage preflight failed');
}
unlink($probe);
echo "Database connection and private-storage write/delete passed.\n";
PHP
```

Run maintenance manually **before production collection**, when there are no real expired files and notifications are disabled:

```sh
ETHIOWARE_SITE_ROOT="$EW_DOCROOT" "$EW_PHP" "$EW_PRIVATE/workers/journal-maintenance.php"
```

After collection begins, maintenance is an operational cleanup action that deletes eligible expired files; do not describe it as a dry run. The publisher has no dry-run option either: with its gate true, it can create public Zenodo records.

In cPanel → Cron Jobs, install these entries with the actual absolute paths. The examples run every minute; monitor resource usage and adjust only while maintaining the approved deletion and delivery service levels:

```cron
* * * * * ETHIOWARE_SITE_ROOT=/home/ACCOUNT/public_html /absolute/path/to/hosting/php /home/ACCOUNT/ethioware-private/workers/journal-worker.php >> /home/ACCOUNT/ethioware-private/logs/journal-publisher.log 2>&1
* * * * * ETHIOWARE_SITE_ROOT=/home/ACCOUNT/public_html /absolute/path/to/hosting/php /home/ACCOUNT/ethioware-private/workers/journal-maintenance.php >> /home/ACCOUNT/ethioware-private/logs/journal-maintenance.log 2>&1
```

Choose the actual cPanel schedule timezone and record it. Application database timestamps and cron scheduling must be interpreted consistently. Advisory database locks prevent overlapping copies of each worker from processing simultaneously. A skipped overlapping process is not proof the active one is healthy.

Monitor execution through the hosting scheduler or approved monitoring system; configure a missed-run alert and private log rotation. Successful workers may emit no output. The publisher can also exit successfully while a job needs reconciliation, so check database state rather than relying only on exit status. Maintenance processes at most 100 expired file rows and 20 due notifications per invocation; publishing processes at most five pending jobs per invocation. Alert on backlog growth and insufficient cleanup throughput.

**Completion condition:** matching workers are installed privately, the cron environment is correct and execution/backlog monitoring is assigned.

## 9. Verify mail before relying on coauthor invitations

1. Configure the hosting account’s approved PHP `mail()` transport and sender authorization for `info@ethioware.org`. Check delivery, sender identity and bounce handling through the mail operator.
2. Confirm `JOURNAL_EDITOR_EMAIL` is Anteneh’s approved recipient and use controlled addresses for staging participants.
3. Before enabling `JOURNAL_NOTIFICATIONS_ENABLED`, inspect the queued notification recipients in the private administrator interface. Enabling this flag can send **previously queued** messages as well as new ones. Do not send obsolete staging/test invitations to real users.
4. Enable notifications in the rehearsal environment and test enrollment/decision notices and a coauthor invitation. Confirm receipt in the controlled mailbox and its link behavior.

**Current staging limitation:** notification messages and coauthor invitation links are hard-coded to `https://ethioware.org`. On staging, use controlled test mailboxes and manually navigate to the staging dashboard with the same invitation fragment. Do not authenticate to production or create production records to complete a staging invitation. Public canonical/citation URLs also use the production domain. A separate staging configuration value does not rewrite these links.

**Coauthor invitations** are emailed as soon as the author selects Invite coauthors; `JOURNAL_NOTIFICATIONS_ENABLED` does not gate them. They are not queued or retried. A refused one is withdrawn and the author is told to send it again. Sending is limited per connection, account and recipient.

**Submission receipt.** Each successful submission emails the submitting author as soon as it is saved, in the same way sign-in codes are sent. `JOURNAL_NOTIFICATIONS_ENABLED` does not gate that first attempt. If the mail transport refuses it, the submission stays saved, the author is shown the manuscript ID, and the receipt waits in `journal_notifications` for the maintenance job to retry when the flag is on. After deploying, submit from a controlled author mailbox and confirm the receipt arrives; `delivered_at` alone does not prove it did.

Notifications are at-least-once. A false `mail()` result retries approximately hourly, up to five attempts. `delivered_at` records acceptance by the local mail transport, not inbox delivery; inspect bounces separately. After five failed attempts, the row remains for operational review. There is no journal notification replay CLI. If a retry is appropriate after fixing delivery, an operator may reset **only the reviewed row’s** attempts/next-attempt time through the private database interface; expect possible duplicate messages and check invitation expiry first. Authenticated dashboards remain the source for decisions.

**Completion condition:** controlled delivery and bounce handling work and the editor receives queue notices. Coauthor confirmation must not depend on an untested mail configuration.

## 10. Complete the staging acceptance sequence

Enable the staging policy/intake gates only after setting the approved configuration. Enable sandbox publishing and notifications only for the controlled rehearsal. Keep production intake/publishing false.

| Step | Action | Expected result |
| --- | --- | --- |
| 1 | Open root, archive, policies and guidelines directly; search/filter; test keyboard, mobile and both themes | Usable pages, shareable filter URLs and clear empty results |
| 2 | Request the root with trailing slash and an unknown article | 301 to slashless root; real 404 for unknown article |
| 3 | Sign up a synthetic student, verify email and test recovery | Verified identity; no mandatory general-preferences enrollment |
| 4 | Open the submission page signed out and signed in | No transcript or enrollment step; FAQ and template link visible |
| 5 | Save a complete draft and submit it | Submission accepted without enrollment verification; policy revision/time recorded |
| 6 | Try another student’s files/draft and staff actions | Access denied; no private content exposed |
| 7 | As Anteneh, open the manuscript in Manuscript review | Private no-store delivery and access audit |
| 8 | Upload wrong type/oversized files; omit declarations or coauthor approval | Actionable rejection; no successful submission receipt |
| 9 | Invite controlled coauthor; inspect all selected content; confirm; edit the draft | Confirmation works for the exact draft; edit requires a fresh confirmation |
| 10 | Submit → request revisions → save response/new revision → resubmit → approve | Immutable numbered snapshots and one publication job for the approved version |
| 11 | Run sandbox publication and inspect Zenodo | Actual sandbox DOI starts `10.5072/`; version state is `sandbox_posted`; no public Ethioware article/download/sitemap entry |
| 12 | Save and approve a subsequent revision, then publish in sandbox | Zenodo version relationship; distinct version identifier; earlier record preserved |
| 13 | Exercise recovery in the disposable integration suite | Timeout after remote commit recovers without a second create; do not induce ambiguous writes against production |
| 14 | Delete synthetic account; run scheduled maintenance | Private data redacted, expired files removed, minimum audit/approved scholarly obligations preserved |
| 15 | Confirm staging headers and private response caching | Staging noindex; private no-store; no private offline cache or analytics capture |

Without a staging server, rehearse the publisher itself from any computer with PHP and MariaDB:

```sh
python3 scripts/journal-zenodo-rehearsal.py
```

It asks for a sandbox token, publishes two versions of a made-up paper to `sandbox.zenodo.org` with the real worker and a throwaway database, and reports `PASSED` or the job's error. It reads no server configuration and does not cover cPanel, cron or the public article page.

The publisher prints the DOI at the foot of every manuscript page before depositing it. The approved file is kept unchanged; readers download the copy with the DOI. Supplements are not altered. If a PDF cannot be read, it is published as approved and the editor is notified.

Sandbox versions are intentionally private on Ethioware. Validate public article rendering, production-prefix citation exports, old-version downloads and verified publisher buttons using the disposable database/transport suite; verify the real production behavior with the **first genuinely approved production paper**, rather than creating a dummy production DOI.

From the release checkout, run:

```sh
npm test
npm run check:js
npm run lint:html
php ci/journal-test.php
python3 ci/check-assets.py
python3 ci/htaccess-route-check.py
```

For integration tests, use a disposable database account/server, never production:

```sh
TEST_MYSQL_HOST=127.0.0.1 TEST_MYSQL_PORT=3306 TEST_MYSQL_USER=DISPOSABLE_TEST_USER \
  python3 ci/journal-database-test.py
```

Supply any test password through the approved test environment rather than adding it to this command or committing it. The test creates/drops a random database and substitutes identity/Zenodo transport only inside a temporary copy. CI also runs it with MariaDB. This does not replace live email delivery, staff MFA, actual sandbox API, or cPanel acceptance.

**Completion condition:** all acceptance steps and required CI checks pass; record evidence and any remaining launch blockers.

## 11. Activate production in a controlled order

Repeat the provisioning steps against production without copying staging data. Confirm the web deploy and private workers are from the intended release, production backups are restorable, production secrets are configured and no synthetic jobs/recipients are queued.

1. Set `JOURNAL_READ_ENABLED=true` after schema installation. Keep intake/publishing false. Complete the main runbook’s GET-based routing, private-path and certificate checks.
2. Confirm production author email sign-in, restricted Clerk and MFA, named grants, and maintenance scheduling.
3. After editorial approval of the wording and operational values, set `JOURNAL_POLICY_APPROVED=true`. Recheck the transcript consent notice, guardian contact, supported languages, expiry and license in the workspace.
4. Confirm `JOURNAL_ZENODO_ENV='production'`, the production token belongs to the controlled account and pending jobs have the correct environment. Do not change sandbox jobs into production jobs. Keep `JOURNAL_PUBLISH_ENABLED=false` until an actual paper is ready.
5. After inspecting queued recipients and confirming production mail, set `JOURNAL_NOTIFICATIONS_ENABLED=true`. Confirm the editor can receive notices.
6. Confirm Anteneh is available to handle both queues and the incident owner can pause intake. Set `JOURNAL_INTAKE_ENABLED=true`. Verify the first real student can save/verify/submit; do not create artificial public manuscripts for a smoke test.
7. Review the first genuinely approved manuscript’s files, public metadata, rights and license. Confirm the production job is tied to its exact version/checksum. Set `JOURNAL_PUBLISH_ENABLED=true` when the editorial owner authorizes posting; the next worker run may publish **all pending jobs within its batch**, so inspect the whole pending queue first.
8. After confirmed publication, verify the returned production DOI starts `10.5281/` and resolves to Zenodo. Check the anonymous Ethioware article, version URL, citation metadata, BibTeX/RIS, manuscript and supplement downloads, and dynamic sitemap. Confirm no author email or transcript appears in public output.
9. When real external acceptance/publication is reported, have the reviewer verify the journal name, HTTPS paper link and separate publisher citation. Confirm **Read published paper** appears while **Download preprint** and earlier version URLs still work.

Do not announce successful DOI publication while a job is pending or in reconciliation. A sandbox rehearsal, an approved editorial decision or a successful cron exit is not confirmation of production posting.

**Completion condition:** the release record contains the production gate state, responsible owners, successful first-publication checks when applicable and the handoff time.

## 12. Monitor queues and retention

Run these read-only queries in the correct database through the private administrator connection. Avoid selecting transcripts, payloads, email addresses or tokens for monitoring output.

```sql
-- Publication backlog and uncertainty.
SELECT state, environment, COUNT(*) AS jobs, MIN(updated_at) AS oldest_update
FROM journal_jobs GROUP BY state, environment;
SELECT id, manuscript_id, version, environment, state, draft_id, last_error, updated_at
FROM journal_jobs WHERE state <> 'done' ORDER BY updated_at LIMIT 50;

-- Mail backlog and exhausted retries (local transport acceptance only).
SELECT COUNT(*) AS awaiting_mail, MIN(created_at) AS oldest
FROM journal_notifications WHERE delivered_at IS NULL;
SELECT COUNT(*) AS exhausted_mail
FROM journal_notifications WHERE delivered_at IS NULL AND attempts >= 5;

-- Private cleanup backlog; due rows should drain on scheduled runs.
SELECT COUNT(*) AS expired_files, MIN(expires_at) AS oldest_expiry
FROM journal_files WHERE removed_at IS NULL AND expires_at <= NOW();

-- Work awaiting editorial attention.
SELECT state, COUNT(*) AS cases FROM journal_verifications GROUP BY state;
SELECT state, COUNT(*) AS manuscripts FROM journal_manuscripts GROUP BY state;
```

Recommended operational triggers to adopt or replace with a documented service level: investigate any `reconcile` job immediately; alert on missed cron runs, exhausted mail retries, growing expired-file backlog, or a pending publication waiting more than 15 minutes while publishing is enabled. Editorial queue response targets belong to the editorial team. Record accepted thresholds and owners before launch.

Transcripts expire at the configured abandoned-upload deadline until attached; pending attachments receive a maximum 90-day file lifetime, and a decision shortens expiry to no later than 30 days. Account deletion schedules private-file cleanup. The maintenance job must actually run for bytes to be removed. Decision/minimum audit retention and backup expiry require the approved organizational process; there is no automatic purge of every journal database row or every backup in this implementation.

## 13. Reconcile an uncertain Zenodo operation

A worker durably sets the job to `reconcile` before remote writes. A crash or uncertain response leaves that state to prevent automatic duplicate creation. A stored draft ID may exist even when local publication is not confirmed.

1. Set `JOURNAL_PUBLISH_ENABLED=false`, allow or inspect any already running worker, and record the affected job ID, environment, manuscript/version/checksum and `draft_id`. Do not reset every job or enqueue another version to bypass the problem.
2. Open the matching controlled Zenodo account: sandbox for sandbox jobs, production for production jobs. Inspect the recorded deposit ID, or search recent deposits if no ID was persisted.
3. Match the immutable approved version and its marker: `ethioware:MANUSCRIPT:vN:SHA256` in the deposit’s `metadata.notes`. Verify actual files/checksums, title, ordered authors, affiliations, abstract, license and article relationship. Do not use a concept record ID, another version’s deposit, or a deposit from the other environment.
4. If the matching deposit exists, use the reviewer workspace’s reconciliation action to enter its **deposition ID** and evidence/reason. This changes that job back to pending with the existing ID. Re-enable publishing and inspect its next result. The worker re-reads the deposit, verifies the marker/files and confirms publication before exposing it.
5. If a timed-out create/versioning operation produced a draft before the marker was written, have the responsible operator reconcile its metadata to the approved snapshot and marker through the controlled Zenodo account. Verify the match independently before providing the ID. Do not publish or modify an unrelated deposit merely to satisfy a marker check.
6. If it is impossible to establish whether a remote operation succeeded, leave the job in reconciliation and involve the editorial/Zenodo account owner. Uncertainty is not evidence that a second create is safe.
7. Only after the operator establishes **no remote draft or publication exists**, with evidence recorded and no active worker, may an administrator reset that one reviewed job. In the private SQL console, substitute the actual numeric ID and execute in a transaction:

```sql
START TRANSACTION;
SELECT id, manuscript_id, version, environment, state, draft_id, checksum
FROM journal_jobs WHERE id = REVIEWED_JOB_ID FOR UPDATE;
-- Proceed only after confirming the exact job and the absence of a remote record.
UPDATE journal_jobs
SET state = 'pending', draft_id = NULL, last_error = NULL
WHERE id = REVIEWED_JOB_ID AND state = 'reconcile';
COMMIT;
```

Before committing, verify exactly one intended row changed; otherwise roll back. This reset authorizes a new remote create on the next enabled run. Never perform it for a published or ambiguous deposit. Preserve the evidence in the private incident record; this manual SQL path does not automatically create a reviewer audit event.

If recovery still fails, inspect `last_error`, server connectivity and token scopes without logging tokens or raw provider payloads. Keep posted papers readable while resolving the new job.

## 14. Pause, roll back and resume

| Need | Action |
| --- | --- |
| Stop new author work | Set `JOURNAL_INTAKE_ENABLED=false`; author maintenance requests are also paused |
| Stop new remote writes | Set `JOURNAL_PUBLISH_ENABLED=false`; inspect/wait for already running workers |
| Stop queued mail delivery | Set `JOURNAL_NOTIFICATIONS_ENABLED=false`; pending rows remain queued. Sign-in codes and submission receipts are still sent |
| Keep reading available | Keep `JOURNAL_READ_ENABLED=true`, the database healthy and approved/posted file bytes available |
| Continue private cleanup | Keep maintenance scheduled, even while publishing or mail is paused |
| Revoke reviewer access | Remove that exact issuer/subject’s grants and revoke the restricted Clerk session as appropriate |

Use the reviewed code rollback procedure in [DEPLOY.md](DEPLOY.md), restoring compatible private worker scripts as well as web code. Preserve additive tables, server configuration and private storage. A code rollback does not withdraw a public DOI, undo mail or remove copies of published scholarly material.

Before resuming, fix the incident cause, reconcile uncertain remote writes, inspect pending jobs/recipients, repeat the affected acceptance checks and record the new gate state. Resume notifications, intake and publication deliberately; their queues can contain work created before the pause.
