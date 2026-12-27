# Production deployment: Ethioware on cPanel

Use this runbook to deploy this repository to `https://ethioware.org` through GitHub Actions and cPanel. It covers the website and shared backend; follow [the journal launch runbook](JOURNAL_ROLLOUT.md) for journal provisioning and activation.

**Changing this document does not deploy the website.** A merge or push to `master`, or a manual CI run on `master`, can deploy it. Server configuration, database migrations, private storage and cron jobs are separate operator steps. Record the release commit, operator, backup locations, checks and activation times in the release ticket. Keep credentials and activation invitations out of that ticket.

## 1. Establish the deployment target

Complete this worksheet before running commands. Obtain paths from cPanel → Domains and the hosting account; do not infer the document root from the domain name.

| Item | Production value to record privately |
| --- | --- |
| Release | Exact Git commit SHA that passed CI |
| SSH | Host, port, account, verified server host-key fingerprint |
| Document root | Absolute directory serving `ethioware.org` |
| PHP | Absolute CLI binary; web PHP version and extensions |
| Database | Database name, host, application user and migration/backup user |
| Private directories | Worker, upload, backup and log directories outside every domain’s document root |
| Staging | Separate subdomain, document root, database, private files and credentials |
| Owners | Deployment operator, editorial lead, backup owner and incident contact |

The commands below use these **example placeholders**. Replace every value before use. Run local commands from the repository root. Run server commands after connecting over SSH.

```sh
# Server shell: replace these values for this hosting account.
EW_ACCOUNT_HOME='/home/ACCOUNT'
EW_DOCROOT="$EW_ACCOUNT_HOME/public_html"
EW_PRIVATE="$EW_ACCOUNT_HOME/ethioware-private"
EW_RELEASE="$EW_PRIVATE/releases/RELEASE_SHA"
EW_PHP='/absolute/path/to/hosting/php'
EW_DB_NAME='ACCOUNT_DATABASE'
EW_DB_CLIENT="$EW_PRIVATE/mysql-client.cnf"
EW_BACKUP_ID='YYYYMMDDTHHMMSSZ-RELEASE_SHA'
```

`EW_RELEASE` is a private source checkout or upload of the exact release commit, used for migrations and workers. It is **not** the public document root. These shell variables do not persist between SSH sessions; set them again when reconnecting. cPanel cron uses its own environment and needs absolute paths.

**Completion condition:** the production and staging targets are unambiguous, and an operator can SSH to the correct account.

## 2. Check hosting prerequisites

1. Confirm valid HTTPS for the production host and any `www` host in use. Test staging with its own hostname and document root, rather than a subdirectory under production.
2. Confirm Apache 2.4-compatible routing with `.htaccess`, `AllowOverride`, `mod_rewrite`, `mod_headers`, `mod_expires` and the compression directives used in [`.htaccess`](../.htaccess). If the host uses LiteSpeed, rehearse these directives on that host. A PHP development server does not validate Apache routing.
3. Select PHP 8.1 or later with `mysqli`/mysqlnd, `mbstring`, OpenSSL, cURL and fileinfo for both the website and CLI. Confirm the selected CLI binary matches the web runtime’s configuration closely enough to run the same code.
4. For the journal, use MySQL 8+ or MariaDB 10.6+ with InnoDB and `utf8mb4`. Journal account cleanup uses `JSON_TABLE`, which MariaDB provides from 10.6; the older MySQL 5.7 minimum in the general account rollout guide is insufficient for journal deployment.
5. Confirm outbound HTTPS and certificate validation work for the configured Clerk hosts, `api.clerk.com` and Zenodo. Keep TLS verification enabled. Synchronize the server clock; Clerk tokens have a short validity period.
6. Confirm PHP and cron run under an identity that can read the server-only configuration and access the private upload directory. Establish database, disk and mail quotas and a person responsible for monitoring them.

Server checks:

```sh
"$EW_PHP" -v
"$EW_PHP" -m
"$EW_PHP" --ini
mysql --version
command -v rsync
```

Check web PHP using cPanel’s PHP configuration interface. Do not leave a public `phpinfo()` or diagnostic file behind.

**Completion condition:** runtime versions, extensions, database capabilities and filesystem access are verified on staging and production.

## 3. Configure deployment access once

### 3.1 Authorize the deployment key

Enable SSH in cPanel. Generate a dedicated deployment key outside the repository on a trusted operator machine:

```sh
ssh-keygen -t ed25519 -f ~/.ssh/ethioware_deploy -N '' -C 'ethioware-github-actions-deploy'
```

Import the `.pub` file in cPanel → SSH Access → Manage SSH Keys and authorize it. Keep the private key in the organization’s secret store. Independently obtain the SSH host-key fingerprint from the host and verify it when first connecting:

```sh
ssh -i ~/.ssh/ethioware_deploy -p PORT ACCOUNT@SSH_HOST
```

Disable any competing cPanel Git auto-pull or other automatic deployment into the same document root. GitHub Actions rsync should be the only automated publisher.

### 3.2 Configure GitHub Actions secrets

In the repository’s Actions secrets, configure the names used by [the workflow](../.github/workflows/ci.yml):

| Secret | Required value |
| --- | --- |
| `CPANEL_SSH_HOST` | Verified hosting SSH hostname or IP |
| `CPANEL_SSH_PORT` | SSH port |
| `CPANEL_SSH_USER` | Deployment account |
| `CPANEL_SSH_KEY` | Entire private deployment key, including its boundary lines |
| `CPANEL_DEPLOY_PATH` | Absolute production document root, without a trailing slash |

The current workflow uses `StrictHostKeyChecking=accept-new`. A fresh Actions runner does not retain a previous runner’s host-key trust. For a production setup with pinned server identity, add a `CPANEL_SSH_KNOWN_HOSTS` secret containing the independently verified `known_hosts` entry and update the workflow in a reviewed PR:

```yaml
# Add after configuring the deployment key.
- name: Install verified SSH host keys
  env:
    CPANEL_SSH_KNOWN_HOSTS: ${{ secrets.CPANEL_SSH_KNOWN_HOSTS }}
  run: |
    printf '%s\n' "$CPANEL_SSH_KNOWN_HOSTS" > ~/.ssh/known_hosts
    chmod 600 ~/.ssh/known_hosts
```

Change rsync’s SSH option from `StrictHostKeyChecking=accept-new` to `StrictHostKeyChecking=yes`. For a nonstandard port, the entry must match `[HOST]:PORT`. Do not treat an unverified `ssh-keyscan` result as proof of host identity. This pinning change is an infrastructure prerequisite to implement; it is not already present in the workflow.

### 3.3 Protect `master`

Require a pull request, current passing checks and review under the organization’s rules. The eight current check names are:

| Required check | Coverage |
| --- | --- |
| `HTML (primary pages)` | HTML validation |
| `Links & assets (offline)` | Offline link and asset checks |
| `JavaScript syntax` | JS syntax, Node tests, page smoke checks and reproducible CSS build |
| `Certificate short URLs resolve` | Certificate and journal routing model |
| `Asset references resolve (all pages)` | New broken local references |
| `PHP syntax & admin auth tests` | PHP syntax, auth, journal metadata and native response checks |
| `Transaction and webhook integration` | Apache, database, webhook and journal publication recovery tests |
| `Repo hygiene & secret guard` | Credentials, private artifacts and deployment exclusions |

Do not require `Deploy to cPanel (rsync over SSH)` on pull requests: it runs only for `master` push/manual events. The workflow’s `deploy.needs` is the authoritative list of deployment gates.

**Completion condition:** deployment access works, the production host-key policy is implemented, branch protection matches CI and duplicate deployment mechanisms are disabled.

## 4. Prepare a private release and backup

1. Create private release directories on the server:

```sh
umask 077
install -d -m 700 "$EW_PRIVATE" "$EW_PRIVATE/releases" "$EW_RELEASE"
```

On the operator machine, from the repository root, archive the exact reviewed **committed** release and upload it privately (replace SHA, account, host and port):

```sh
EW_RELEASE_SHA='FULL_REVIEWED_COMMIT_SHA'
git rev-parse --verify "$EW_RELEASE_SHA^{commit}"
git archive --format=tar --output="/tmp/ethioware-$EW_RELEASE_SHA.tar" "$EW_RELEASE_SHA"
scp -i ~/.ssh/ethioware_deploy -P PORT \
  "/tmp/ethioware-$EW_RELEASE_SHA.tar" ACCOUNT@SSH_HOST:/home/ACCOUNT/ethioware-private/releases/release.tar
```

Back in the server shell, extract into the empty `EW_RELEASE` directory:

```sh
tar -xf "$EW_PRIVATE/releases/release.tar" -C "$EW_RELEASE"
test -f "$EW_RELEASE/db/journal.sql"
test -f "$EW_RELEASE/scripts/journal-worker.php"
```

An archive excludes uncommitted/untracked work. Confirm the SHA and source contents before use. It includes `db/`, `scripts/` and `research-scholars/schema.sql` for private provisioning; normal web deployment excludes those paths.
2. On an existing installation, record currently installed migrations and server configuration. Do not overwrite a working `config.php` with an example.
3. Before a migration or first activation, pause relevant writes and publishing. For an already active journal, set `JOURNAL_INTAKE_ENABLED=false` and `JOURNAL_PUBLISH_ENABLED=false` in server configuration and let any running publishing process finish. Cron processes load configuration at startup; changing a flag does not stop a running remote request. Coordinate any other form writes if a consistent whole-site backup requires it.
4. Create restricted backup and log directories:

```sh
umask 077
install -d -m 700 "$EW_PRIVATE" "$EW_PRIVATE/backups" "$EW_PRIVATE/logs" "$EW_PRIVATE/workers"
```

5. Create `EW_DB_CLIENT` with a trusted server editor, mode `0600`. Use a database account authorized for backup/migration operations. The file has this shape; fill it on the server only:

```ini
[client]
host=DATABASE_HOST
user=BACKUP_OR_MIGRATION_USER
password=DATABASE_PASSWORD
```

Do not put passwords in shell arguments or print this file. Back up the database, existing deployed files/configuration and private journal files as a consistent set:

```sh
mysqldump --defaults-extra-file="$EW_DB_CLIENT" --single-transaction --quick \
  --default-character-set=utf8mb4 "$EW_DB_NAME" \
  > "$EW_PRIVATE/backups/$EW_BACKUP_ID.sql"

tar -czf "$EW_PRIVATE/backups/$EW_BACKUP_ID-site.tar.gz" -C "$EW_DOCROOT" .
# Existing journal only; skip this command if the directory has not been provisioned.
tar -czf "$EW_PRIVATE/backups/$EW_BACKUP_ID-journal-files.tar.gz" \
  -C "$EW_PRIVATE/journal-files" .
```

Use the actual configured private storage path if it differs from the example. For MariaDB installations, use `mariadb-dump` if that is the supported client. Check each command’s exit status and that the artifacts are nonempty. Restrict and encrypt backups under the organization’s backup policy, copy them to the approved recovery destination and rehearse restoring them into a separate database/storage directory. Archive files contain credentials or student information; never place them under a public document root.

**Completion condition:** a consistent, restorable backup exists and the release source is available privately.

## 5. Apply database migrations and server configuration

### 5.1 Review installed schema before importing

Use phpMyAdmin or a private database client to inspect existing tables and `applications.chat_ref`. Apply only missing base migrations in this order:

| Order | File in the private release | Application condition |
| --- | --- | --- |
| 1 | `db/applications.sql` | Applications schema missing |
| 2 | `db/supporters.sql` | Supporters schema missing |
| 3 | `research-scholars/schema.sql` | Research Scholars signup schema missing |
| 4 | `db/chatbot.sql` | Chatbot schema/`chat_ref` migration not installed; inspect first |
| 5 | `db/reliability-auth.sql` | Shared identity, request limits, idempotency and outbox tables needed |
| 6 | `db/journal.sql` | Journal tables needed |

`db/chatbot.sql` includes an `ALTER TABLE applications ADD COLUMN chat_ref`; do not blindly replay it or ignore migration errors. The reliability and journal migrations use `CREATE TABLE IF NOT EXISTS`. Replaying them does not upgrade the columns of an older existing table: compare the installed schema against the release and prepare an explicit migration if it differs.

For example, after confirming the base tables and shared migration are present:

```sh
mysql --defaults-extra-file="$EW_DB_CLIENT" "$EW_DB_NAME" < "$EW_RELEASE/db/journal.sql"
```

Record successful imports and verify expected columns/indexes before proceeding. Never point `ci/database-test.py`, `ci/chatbot-api-test.py` or `ci/journal-database-test.py` at production: they create and drop disposable databases and require a separate test database account.

### 5.2 Preserve the three server-managed configuration files

| Server file | Purpose |
| --- | --- |
| `research-scholars/config.php` | Existing `rsp_get_connection(): mysqli` database helper |
| `api/config.php` | Public Clerk, exact allowed origins, shared feature flags and journal configuration |
| `chatbot/config.php` | Restricted staff Clerk settings, and the chatbot switch and settings ([guide](chatbot-go-live.md)) |

Use the corresponding example file as a reference for **missing settings**, and merge into the existing file. The Research Scholars directory does not supply a configuration template in this repository; preserve its working connection helper or have the hosting operator create it using the site’s database settings. It must return a mysqli connection or throw, without printing credentials or database errors.

Keep configuration outside version control and protected from other hosting users. Use owner-only permissions when the PHP execution model permits them; if PHP runs under a different identity, configure a narrowly scoped group with the host instead of making secrets world-readable. Validate configuration syntax without displaying contents:

```sh
"$EW_PHP" -l "$EW_DOCROOT/research-scholars/config.php"
"$EW_PHP" -l "$EW_DOCROOT/api/config.php"
"$EW_PHP" -l "$EW_DOCROOT/chatbot/config.php"
```

Set `APPLY_COHORT` to the actual current cohort before accepting application forms. Set `PUBLIC_ALLOWED_ORIGINS` to the exact trusted HTTPS origins, without paths or trailing slashes. Keep public and restricted staff Clerk instances separate. See [the account rollout guide](RELIABILITY_AUTH_ROLLOUT.md) for public identity/CRM setup and [the journal runbook](JOURNAL_ROLLOUT.md) for the full journal settings and launch order.

Do not activate unrelated optional features during the journal launch. In particular, CRM delivery requires its own tested destination contract, and Cognify requires its external authorization-code/PKCE backend integration and credential rotation described in the account rollout guide.

**Completion condition:** required schema exists, configuration passes syntax checks and new intake/publication features are still disabled.

## 6. Rehearse on isolated staging

1. Repeat provisioning against the staging document root and database. Use separate private uploads and Clerk test instances/credentials; use Zenodo sandbox credentials only.
2. Use an independent staging deployment job/target or a deliberate manual deployment of the reviewed release with the same `.deployignore`. The current workflow has one target and no staging environment selector. Do not temporarily repoint its production secrets while normal `master` deployments are possible.
3. Confirm staging sends `X-Robots-Tag: noindex, nofollow`. This prevents indexing; use hosting access controls if the staging site also needs to be private.
4. Run the staging acceptance sequence in [JOURNAL_ROLLOUT.md](JOURNAL_ROLLOUT.md). Record results for actual Clerk sign-in, staff MFA, sandbox publication/versioning, private-file access, email delivery and cPanel routing. CI’s local transport substitutions do not verify those external services.
5. Keep synthetic data out of production. Do not copy staging journal tables, draft IDs, sandbox DOIs, grants or uploaded transcripts into the production database.

**Completion condition:** the exact release has passed staging acceptance, with outstanding launch decisions resolved and recorded.

## 7. Run release checks and deploy the website

From the local release checkout, run the checks appropriate to the change:

```sh
npm ci
npm run lint:html
npm run check:js
npm test
node ci/page-smoke.cjs
npm run build:css
git diff --exit-code -- assets/css/tailwind.css
python3 ci/check-assets.py
python3 ci/htaccess-route-check.py
python3 ci/check-secrets.py
python3 ci/chatbot-knowledge-check.py
php ci/clerk-auth-test.php
php ci/public-auth-test.php
php ci/journal-test.php
php ci/chatbot-content-test.php
python3 ci/answer-matcher-drift.py
```

Use a dedicated disposable database environment for the database suites; GitHub Actions supplies MariaDB for them. Review the complete CI result, including PHP syntax, native HTTP responses and real Apache checks.

1. Open a PR to `master` and wait for all eight required checks and reviews.
2. Confirm production migration/configuration prerequisites and backup readiness before merging any release whose new handlers require them.
3. Merge the approved PR. The push to `master` reruns checks; `deploy` waits for all eight jobs to pass and rsyncs files to the configured document root.
4. Watch Actions → CI → deployment. Record the exact deployed SHA and result. To redeploy unchanged code, use Actions → CI → Run workflow on `master`; confirm the current `master` SHA is the intended release first.
5. Inspect deployment output and the server’s files. `.htaccess`, `pages/journal.php`, `api/journal/`, `api/lib/`, `assets/css/journal.css` and `assets/js/journal.js` must be present. Source SQL, private workers, configuration examples, tests and internal docs are excluded by [`.deployignore`](../.deployignore).
6. Provision/update private workers separately from the same release as described in the journal guide. The web deploy does not update them.

Rsync uses **no `--delete`**. It preserves excluded server-only configuration and private data, but also leaves obsolete public files behind. It is not an atomic directory switch; use a maintenance window when a release cannot tolerate temporarily mixed file versions. Do not infer application health from a successful file transfer.

**Completion condition:** the correct commit’s web files and matching private workers are installed, and CI deployment succeeded.

## 8. Check production before opening intake

Use GET requests for these checks. Journal endpoints reject HEAD, so `curl -I` can report 405 for an otherwise working route.

```sh
curl --silent --show-error --output /dev/null --write-out '%{http_code}\n' https://ethioware.org/
curl --silent --show-error --output /dev/null --write-out '%{http_code}\n' https://ethioware.org/WI10092516
curl --silent --show-error --output /dev/null --write-out '%{http_code}\n' https://ethioware.org/ethioware-journal
curl --silent --show-error --dump-header - --output /dev/null https://ethioware.org/ethioware-journal/
curl --silent --show-error --output /dev/null --write-out '%{http_code}\n' https://ethioware.org/ethioware-journal/articles/ffffffffffffffffffffffff
curl --silent --show-error --output /dev/null --write-out '%{http_code}\n' https://ethioware.org/api/lib/journal.php
curl --silent --show-error --output /dev/null --write-out '%{http_code}\n' https://ethioware.org/api/config.php
```

Expected results, in order: **200, 200, 200, 301** to the slashless journal root, **404, 403, 403**. Select an existing certificate code if the example is no longer published. Check that public production pages have no staging noindex header. Private journal pages should still be noindex and no-store.

Also verify:

- The homepage publications section links to the journal; previous publication links remain intact.
- Archive, policy and guideline pages load directly, using root-relative assets. Unknown journal paths produce real 404s.
- On mobile and desktop, keyboard focus, menu/navigation, theme controls and form labels work.
- Public authentication behaves according to configuration, and a public account cannot enter the reviewer workspace.
- `api/config.php`, `chatbot/config.php`, `research-scholars/config.php`, `/docs/`, `/db/`, `/scripts/` and `api/lib/` remain inaccessible over HTTP, including artifacts left by older deployments.
- A staging form submission persists in staging and produces the expected receipt; avoid unsolicited production form submissions or real payments for smoke tests.

Follow the journal guide’s controlled activation order. Enable intake only after staff readiness, private storage, cleanup, notifications, approvals and production Zenodo settings have been checked.

**Completion condition:** production reading and regression checks pass, and the release owner explicitly records the decision to open intake.

## 9. Monitor and hand over

Assign a named owner to check Actions, PHP error logs, database connectivity, disk usage, cron execution, notifications and publication reconciliation. The journal guide includes SQL health checks and failure handling. Store logs privately and rotate them; transcript content, tokens and uploaded documents must not be logged or emailed.

Record the deployed SHA, migration list, feature-gate state, worker release, backup/restore evidence and acceptance results. Record credential owners and where secrets are managed, without copying their values. Confirm the editorial lead can complete both queues and knows how to pause intake and publishing.

## 10. Pause or roll back safely

1. For a journal incident, set `JOURNAL_INTAKE_ENABLED=false` to stop new saves/uploads/submissions, and independently set `JOURNAL_PUBLISH_ENABLED=false` to stop new publication-worker runs. Keep `JOURNAL_READ_ENABLED=true` for already posted papers. Do not disable scheduled cleanup merely to pause publishing. Wait for or inspect any worker already running; flag changes do not cancel in-flight operations.
2. Record affected request IDs and publication job IDs without copying private payloads. If a remote publication may have succeeded, reconcile it before another write. Reverting code does not undo a Zenodo deposit or DOI.
3. Revert the offending code through a reviewed PR, or deploy an approved known-good commit using the organization’s emergency process. A manual CI run on `master` deploys current `master`, not an arbitrary older SHA.
4. Restore matching private worker scripts from the approved release before re-enabling cron publication. Preserve server configuration, additive tables and all approved/posted file bytes.
5. Review files introduced by the reverted release. Because rsync does not delete, remove or deny only the identified obsolete public paths after checking the rollback manifest. Avoid a blanket `rsync --delete` against a document root containing server-managed files.
6. Restore a database/files backup only under a coordinated recovery plan that accounts for newer submissions and external Zenodo actions. Never silently replace live data with an older backup as an application rollback.
7. Repeat production checks and reopen intake/publication independently after the incident owner approves recovery.

## Troubleshooting

| Symptom | Operator action |
| --- | --- |
| SSH `Permission denied (publickey)` | Check the authorized public key, account, hostname, port and matching Actions private-key secret. |
| Host-key verification failure | Stop deployment and verify the new fingerprint with the hosting provider; update the pinned entry only after verification. |
| Files transferred but site unchanged | Check the domain’s actual document root, deployed SHA and asset caches. Confirm no competing deploy process exists. |
| 500 after deployment | Inspect private PHP/Apache logs, syntax, PHP version, extensions, configuration ownership and `.htaccess` compatibility. Do not expose PHP errors publicly. |
| JSON `unavailable` or missing tables | Confirm the release’s migration state and the database selected by `rsp_get_connection()`. Use the request ID to correlate logs. |
| Journal `intake_paused` | Check all intake prerequisites in the journal guide; a true intake flag alone is insufficient. |
| Staff gets 403 | Check restricted issuer, verified email allowlist, live session, completed MFA, exact journal grants and allowed origin. |
| Publication remains private | Inspect `journal_jobs` and `journal_versions`; sandbox posts are intentionally not public, and uncertain writes require reconciliation. |
| New upload gets 413/422 | Align cPanel PHP, web-server/proxy limits, supported file type and actual file size with the journal upload limits. |
| Deleted source remains web-accessible | Remove or deny the specific obsolete deployed path; rsync without deletion leaves it in place. |
