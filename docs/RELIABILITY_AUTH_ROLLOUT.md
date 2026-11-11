# Reliability and public account rollout

The implementation retains static HTML, vanilla JavaScript, PHP, and the shared MySQL database. **Do not deploy the changed form handlers before the migration and cohort configuration are ready.** Public authentication, profile capture, the five-second prompt, offline support, and CRM delivery default to disabled. No live Clerk/CRM credentials or server access were supplied, so production activation remains an operator task.

## What is implemented

- Shared offline banner, bounded JSON requests, explicit-success checks, retryable forms, guarded browser storage, accessible feedback, missing-image placeholders, and direct external-embed links.
- Application success is shown after saving; supporter and research forms keep entries on failure. Retries reuse idempotency keys, including after a response is lost. Keyed database writes, profile changes, and outbox inserts share a transaction.
- Public Clerk account button, dismissible invitation after five visible seconds, session-wide dismissal, no iframe duplicate, active-input deferral, and a short audience-specific preferences form. Auth uses the current Clerk JS 6 API and its separate UI bundle, independently of staff Clerk 5.
- Verified-email identity, profile/consent storage, signed Clerk webhooks, deletion tombstones, and ordered CRM outbox with bounded backoff, dead-letter/replay, and health output.
- All certificate HTML normalized; original learner content and public short URLs retained. Tailwind compiled to a local stylesheet. The 49 missing original image files are not fabricated; a local placeholder identifies unavailable images.
- Payment form script/field mapping corrected; outdated start date replaced with a request to confirm the next cohort before paying.
- Native PHP registration forms, 404/503 screens, optional offline fallback, internal-path denial, cache versioning, secret guard, broader CI, and focused regression suites.
- Staff email verification, absolute session expiry, five-minute revocation checks, latest-event admin queries with explicit cross-table token collation, bounded CSV export, and spreadsheet-formula escaping.

## 1. Prepare staging and the database

Use PHP **8.1+**, mysqli with mysqlnd, mbstring, OpenSSL, and cURL. Use InnoDB on MySQL 5.7+ or MariaDB 10.11+. Test actual Apache/LiteSpeed directives and short URLs on staging; the PHP development server does not implement `.htaccess`.

1. Back up existing tables and server-only config. Import the existing `db/applications.sql`, `db/supporters.sql`, `research-scholars/schema.sql`, and `db/chatbot.sql` if not already installed. The latter includes an `ALTER TABLE` and is not intended to be reimported blindly.
2. Import `db/reliability-auth.sql` once (its `CREATE TABLE IF NOT EXISTS` statements are additive). No existing application/support data is modified.
3. Keep the existing `research-scholars/config.php` connection helper. It must return a mysqli connection or throw on failure, and must not print or `die()` with credentials/SQL diagnostics. This file is server-only and is never overwritten by rsync.
4. Copy `api/config.example.php` to server-only `api/config.php` and set `APPLY_COHORT` to the actual current cohort, up to 40 characters. The handler fails closed if it is unset rather than silently labeling new applications “Aug”.
5. Set `PUBLIC_ALLOWED_ORIGINS` to exact HTTPS origins. For local tests, explicitly add the local HTTP origin; never derive trusted origins from the incoming Host header.
6. Deploy and run native/JavaScript form journeys with disposable staging data. Old clients must reload for the new idempotency header. Roll out the versioned pages and handlers together.

Keep full database backups under the organization's access and retention controls. Request-key records expire after 30 days when the worker runs; clients must not retry old submissions automatically after that window. The worker also removes expired rate-limit buckets. If CRM is disabled long term, schedule these two cleanup queries separately.

## 2. Public Clerk setup

Create a **separate public Clerk application**. Keep the existing restricted staff application and allowlist intact. Enable Google and email sign-in/verification in the public application; configure production domains/DNS in Clerk and verify email delivery. Use separate test keys on staging.

Set in `api/config.php`:

```php
define('PUBLIC_CLERK_PUBLISHABLE_KEY', ''); // real public application key on server
define('PUBLIC_CLERK_SECRET_KEY', '');      // real backend key on server only
define('PUBLIC_CLERK_WEBHOOK_SECRET', '');  // signing secret from the webhook endpoint
define('PUBLIC_AUTH_ENABLED', true);
define('PUBLIC_PROFILE_ENABLED', true);
define('PUBLIC_AUTH_PROMPT_ENABLED', true);
```

The public config endpoint returns only the publishable key, derived script URLs, and feature flags. Profile requests send a short-lived bearer token; the server checks the signature, issuer, expiration, not-before, authorized origin, and verified primary email. No user ID/email supplied in the profile body grants identity or staff access. Clerk's API must be reachable for profile identity checks; an outage preserves the profile form and allows continued public browsing.

Register `https://ethioware.org/api/clerk-webhook.php` for `user.created`, `user.updated`, and `user.deleted`. Signature/timestamp verification precedes writes. Events are deduplicated, updates are ordered by the identity's update timestamp, and deletion tombstones prevent delayed events from recreating a profile. Synchronous onboarding never waits for a webhook.

The profile form collects name, audience, service interests, learner education stage, optional relevant organization/Telegram details, and separate unchecked service-follow-up permission. It collects no GPA, birth date, mandatory phone, or research essay. Verify the published privacy copy and the intended age/guardian process with the organization before opening public signup.

Removing a service profile queues downstream deletion and removes profile contact/consent data. It does not automatically erase program applications or delete the Clerk account. Account management is available through Clerk's account menu; account deletion invokes the signed webhook. Historical application retention/deletion requests still need the organization's process. No historical email-based auto-linking was added.

## 3. CRM destination and worker

The intended CRM has not been confirmed. The worker implements a signed JSON adapter contract; it does **not** assume that the old Instatic application endpoint supports this new envelope. Set `PUBLIC_CRM_URL` only after the destination or an adapter has been tested for this contract:

```json
{
  "event_id": "stable SHA-256 event ID",
  "type": "profile | application | supporter | research_signup",
  "external_id": "ethioware-profile-123",
  "version": 2,
  "data": {"deleted": false}
}
```

Actual `data` contains the relevant saved fields. Deletion events contain `deleted: true` and no contact details. Authenticate by verifying `X-Instatic-Signature` as HMAC-SHA256 of the exact body with `PUBLIC_CRM_SECRET`. The receiver must upsert by `external_id`, deduplicate `Idempotency-Key`/`event_id`, and reject older versions. A 2xx response means durable acceptance; other responses are retried. Do not configure a receiver that returns a login/HTML 200 response as its normal success behavior.

Set `PUBLIC_CRM_ENABLED`, `PUBLIC_CRM_URL` (trusted HTTPS endpoint), and `PUBLIC_CRM_SECRET` on the server after the adapter is ready. The existing `INSTATIC_SYNC_URL/SECRET` inline mirror was removed; migrate its destination deliberately. Outbox events are stored even while delivery is disabled, so saved leads are not lost.

`/scripts/` is excluded from deployment and denied over HTTP. Provision `scripts/crm-worker.php` in a private directory outside the document root and set `ETHIOWARE_SITE_ROOT` to the deployed site's directory. Run using cPanel cron, for example every minute:

```sh
ETHIOWARE_SITE_ROOT=/absolute/path/to/public_html /usr/local/bin/php /absolute/private/path/crm-worker.php
```

Choose the actual PHP binary/path on your host. The worker uses a database advisory lock to allow one delivery process; each delivery locks its row through its bounded HTTP request. Earlier pending/dead events block later events for the same aggregate. After ten failed attempts an event becomes dead-lettered. Inspect the destination, fix the problem, then deliberately replay:

```sh
ETHIOWARE_SITE_ROOT=/absolute/path/to/public_html /usr/local/bin/php /absolute/private/path/crm-worker.php --replay=123
```

Monitor the worker's output (`pending`, `dead`, `oldest`), stderr categories, and nonzero exit status. Alert when dead letters appear or the oldest item exceeds a day. Configure hosting log access/rotation and notification to staff. Logs do not contain payloads, names, emails, tokens, or CRM responses. Local saves remain successful when the CRM is unavailable.

Delivered snapshots and consent history remain in the database pending the organization's retention policy. Remove them under that policy; do not retain indefinite exports by accident. Profile deletion redacts undelivered personal snapshots and queues a tombstone. Already delivered records require the CRM's deletion handler.

## 4. Offline and error handling

Set `PUBLIC_OFFLINE_ENABLED=true` only after testing the service worker on HTTPS staging. It precaches a self-contained public help page and only handles failed same-origin navigations. It never caches API calls, POSTs, admin/Cognify pages, auth traffic, tokens, personalized pages, or submission contents. A brand-new visitor who has never downloaded the site cannot receive a custom offline page.

Setting the flag false unregisters this worker and removes its cache on the next public-page initialization. To retire a deployed worker completely, serve an unregister/cleanup worker at `/sw.js` temporarily; deleting the file alone does not retire installed clients. Test cold/warm offline loads, reconnection, and rollback. Apache serves real 404/503 statuses with the local error pages; 503 adds `Retry-After`.

## 5. Security actions requiring production coordination

- The committed Cognify JWT secret was removed from the current source, **not rotated**. Rotate it in the actual exchange backend and invalidate affected tokens as appropriate before considering the incident resolved. Old Git history still contains it. Protect server-managed credentials from future deploys; do not reintroduce the value into `.htaccess`.
- Cognify now expects an authorization-code/PKCE exchange instead of accepting JWTs for URL/localStorage storage. The extension must supply random `state` and an S256 `code_challenge`; its backend must return `{success:true, authorizationCode, state}` with a one-use short-lived code bound to the challenge. The extension redeems using its retained verifier. Web mode requires `{success:true, sessionEstablished:true}` and a secure HttpOnly session cookie. The external backend/extension are absent from this repo; **old Cognify clients cannot complete this new contract until upgraded together**. Failure shows a safe retry/contact message.
- Staff Clerk email/domain admission now requires verified email. Configure `CLERK_SECRET_KEY` for verified-primary-email lookup and five-minute session revocation checks. Staff sessions expire after eight hours absolutely. Revalidation fails closed during provider failure; the existing explicitly configured password fallback is a separate administrative decision.
- `.htaccess` blocks internal paths and credential/schema/script artifacts; rsync without `--delete` leaves old files behind, so verify denied HTTP access to old artifacts after deploy. Do not use `robots.txt` as authorization. Test the report-only CSP before tightening it.

## 6. Verification and rollout

```sh
npm ci
npm run build:css
npm run lint:html
npm run check:js
npm test
node ci/page-smoke.cjs
python3 ci/check-assets.py
python3 ci/htaccess-route-check.py
python3 ci/chatbot-knowledge-check.py
python3 ci/check-secrets.py
php ci/clerk-auth-test.php
php ci/chatbot-content-test.php
php ci/public-auth-test.php
python3 ci/http-smoke-test.py
python3 ci/apache-smoke-test.py
```

`ci/database-test.py` requires a disposable MySQL/MariaDB server (`TEST_MYSQL_HOST/PORT/USER/PASSWORD` or `TEST_MYSQL_SOCKET`). It creates a unique database and private PHP fixture site; it never imports production configuration. Run with an account permitted to create/drop test databases. CI supplies a disposable database service.

The suite checks idempotency, changed-payload rejection, queue/schema rollback, profile writes/consent, forged/duplicate/out-of-order webhooks, and deletion tombstones. Frontend tests use a simulated DOM, not visual browser rendering. Stage and manually verify Google/email login, production DNS/callbacks, keyboard/mobile layout, real Apache/LiteSpeed directives, CRM receiver, cron, external Cognify clients, and the original certificate assets before launch.

Enable auth/profile capture on staging first, then the invitation, CRM delivery, and offline support separately. Reverting code does not remove the additive tables. Disable flags to stop new optional behavior; retain saved profiles/outbox rows and use a deliberate data migration if rolling back form handlers. No production deployment, key rotation, Clerk application creation, CRM connection, or account creation was performed by the implementation.

## Verified locally (2026-10-24)

- 17 frontend regression tests; 47 staff Clerk, 93 chatbot, and 12 public-auth assertions passed.
- All 33 PHP files parsed successfully; full-site HTML validation and JavaScript syntax checks passed.
- Script execution simulated across 245 pages with zero unhandled exceptions. Original learner text was compared against Git for all 235 certificate pages and preserved.
- Disposable MariaDB 10.11 tests passed for transactional retries/rollback, profile and consent writes, strict-mode dashboard queries, signed/duplicate/out-of-order webhooks, deletion tombstones, and HTTPS CRM delivery/backoff/dead-letter/replay.
- Real Apache 2.4 tests passed for certificate/pretty routes, section redirects, branded 404/503 responses, Retry-After, and private-file denial. PHP HTTP smoke tests passed for method/origin/type checks, native forms, disabled-auth behavior, and no-store headers.
- Route/knowledge/asset checks and the secret guard passed; npm audit reported zero vulnerabilities. The asset check still records 49 missing original references, now handled by image fallback UI.

These checks use local/disposable services and mocked external authentication. They do not verify real Clerk credentials, Google OAuth, a production CRM adapter, external Cognify components, visual browser rendering, or production hosting configuration.
