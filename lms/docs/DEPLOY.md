# Deploying lms.ethioware.org

A checklist for setting up the LMS: what must be in place, what you do by hand, and how to check each step. Do it on staging first.

**What has and has not been tested.** The code passes its test suite on SQLite and has been clicked through in a browser against a local PHP server, with local mail servers and a stand-in for Clerk. Those checks did **not** cover MariaDB, Apache, your real Clerk accounts, the real YouTube player, real push services or the host's mail server. Section 6 covers MariaDB and section 8 the rest.

Placeholders used below: `ACCOUNT` (cPanel user), `PHP` (full path to the PHP command-line program, for example `/opt/cpanel/ea-php83/root/usr/bin/php`; confirm yours), `APP` = `/home/ACCOUNT/lms.ethioware.org`, `DOCROOT` = `APP/public` (the folder the subdomain serves), `PRIVATE` = `/home/ACCOUNT/lms-private`.

---

## 0. State of the live site

`lms.ethioware.org` was brought up to this code on 22 December 2026 by a manual upload through cPanel: File Manager for the files, phpMyAdmin for the database (see section 7). Its app folder is `~/lms.ethioware.org` and the subdomain serves that folder's `public/`.

The deploy job in CI runs only once the two `LMS_*` secrets exist (section 6). Until then a merge to `master` changes nothing on the LMS.

---

## 1. Dependencies

Nothing is installed with Composer or npm. Fonts for certificates (fallbacks) and the QR encoder are in the repository.

### Server

| Need | Detail |
| --- | --- |
| Hosting | cPanel with SSH, cron jobs, a subdomain, AutoSSL. Apache or LiteSpeed with `.htaccess`, `mod_rewrite`, `mod_headers` |
| PHP | 8.1 or newer, the same version for the web and the command line |
| PHP extensions | `pdo_mysql`, `mbstring`, `openssl`, `json`, `curl`, `fileinfo`, `gd` **with FreeType** (WebP recommended). `intl` is not needed |
| PHP limits | `upload_max_filesize` and `post_max_size` at least `8M` |
| Database | MariaDB 10.11 or newer (the version CI uses), `utf8mb4`, a database and user of its own. The live host runs 10.6, which CI does not test |
| Disk | A private folder outside every document root for certificates, letters, uploads and artwork |
| Outgoing HTTPS | `api.clerk.com`, your two Clerk hosts, and (only for browser notifications) the browser makers' push services |
| Outgoing mail | SMTP on port 465 or 587 |
| Clock | Synchronised (sign-in tokens live for a very short time) |

### Accounts and services

| Need | Used for |
| --- | --- |
| Clerk **public** application (the one for ethioware.org accounts) | Learner sign-in |
| Clerk **restricted staff** application (chatbot admin, journal) | Staff sign-in |
| A sending mailbox with SPF and DKIM | All email |
| Khan Academy teacher account | Classes, assignments, weekly CSV export |
| YouTube channel (unlisted videos) | Expert sessions |
| A meeting tool (Meet, Zoom) | Catch-ups |
| GitHub Actions on this repository | Tests and deploy |
| Google Form for payments (optional sync) | Payment rows arrive by themselves |

### Content you must supply

| Item | Where it goes |
| --- | --- |
| Artwork: `paper-texture.png`, `corner-bands.png`, `ethioware-logo.png`, `ornament-divider.png`, `seal-with-signature.png`, `affiliations-law.png`, `affiliations-medicine.png`, `affiliations-engineering.png`, `affiliations-software.png` (each under 8 MB, at most 6000 px a side) | Admin → Certificate wording, artwork and older certificates |
| Fonts (optional, but needed to match the design): Playfair Display (Bold, Regular, Italic) and a script font for names | Same screen |
| Expert-session videos (YouTube links) and quiz questions | Experts |
| Optional: earlier certificates as a CSV with columns `code,name,start,end` (dates `YYYY-MM-DD`) | Same screen |

Certificates cannot be approved while any artwork is a placeholder. Missing fonts do not block approval; close substitutes are used.

---

## 2. Create the server pieces

For staging use `lms-staging.ethioware.org` with its **own** folders, database and Clerk development keys.

- [ ] cPanel → Domains: create `lms.ethioware.org` with document root `lms.ethioware.org/public` (`DOCROOT`).
- [ ] Run AutoSSL and confirm HTTPS works.
- [ ] Select PHP 8.1+ for the subdomain; enable the extensions above.
- [ ] MultiPHP INI Editor: set both upload limits to `8M` or more.
- [ ] Create the database and a user with all privileges on **that database only**.
- [ ] Create the folders (over SSH):

```sh
mkdir -p /home/ACCOUNT/lms.ethioware.org /home/ACCOUNT/lms-private/storage /home/ACCOUNT/lms-private/backups
chmod 700 /home/ACCOUNT/lms.ethioware.org /home/ACCOUNT/lms-private /home/ACCOUNT/lms-private/storage /home/ACCOUNT/lms-private/backups
```

`PRIVATE` may not be inside a document root. `APP` is safe because only its `public/` subfolder is served: never point the document root at `APP` itself.

---

## 3. Write `APP/config.php`

Copy `lms/config.example.php` to `APP/config.php` **on the server**, then `chmod 600` it. Never commit it.

| Setting | Value |
| --- | --- |
| `LMS_ENV` | `production` (or `staging`). Never `local` on a server |
| `LMS_BASE_URL` | `https://lms.ethioware.org`, no trailing slash |
| `LMS_APP_SECRET` | Output of `PHP -r "echo bin2hex(random_bytes(32));"` |
| `LMS_STORAGE` | `/home/ACCOUNT/lms-private/storage` |
| `LMS_DB_HOST`, `_NAME`, `_USER`, `_PASS` | From section 2 |
| `LMS_CLERK_PUBLISHABLE_KEY`, `_SECRET_KEY` | Public application, production keys |
| `LMS_CLERK_AUTHORIZED_PARTIES` | The exact LMS address (staging: the staging address) |
| `LMS_STAFF_CLERK_PUBLISHABLE_KEY`, `_SECRET_KEY` | Staff application |
| `LMS_SMTP_*`, `LMS_MAIL_*` | Section 5 |
| `LMS_VAPID_*`, `LMS_INTAKE_SECRET` | Optional, section 10. Leave empty for now |
| `LMS_*_ENABLED` | `true`. Set one to `false` to hide chat, catch-ups, Khan import, certificates or the assistant |
| `LMS_GEMINI_API_KEY` | Optional. Leave empty: the assistant then answers from the Help centre only. Read `docs/chatbot-go-live.md` in the main repository before setting it |

---

## 4. Clerk

- [ ] **Public application exists in production.** The main site's sign-in ships switched off (`PUBLIC_AUTH_ENABLED`). If you never created the public application, do it first (`docs/RELIABILITY_AUTH_ROLLOUT.md` §2): email and Google sign-in, production domain and DNS records.
- [ ] If **Allowed Subdomains** is switched on in either application, add `lms.ethioware.org`.
- [ ] Email address verification is on. The LMS only accepts a verified primary email, because that is what links a person to the seat they paid for.
- [ ] Staff application stays restricted (invitation or allowlist). Each staff member needs an account in it.
- [ ] Staging: use each application's **development** keys.

---

## 5. Email

- [ ] Create the sending mailbox (for example `noreply@ethioware.org`).
- [ ] cPanel → Email Deliverability: SPF and DKIM are valid for `ethioware.org`. If your mail is hosted elsewhere (such as Google Workspace), set the records and SMTP settings that provider gives you.
- [ ] In `config.php`: `LMS_MAIL_TRANSPORT` `smtp`; host, user, password; port `465` with `ssl`, or `587` with `starttls`. The host name must match the server's TLS certificate.
- [ ] Ask the host for the hourly sending limit and set `LMS_MAIL_HOURLY_CAP` below it. Each Monday every learner gets one email with a PDF.

---

## 6. GitHub and the first upload

- [ ] Repository → Settings → Secrets and variables → Actions. Add:
  - `LMS_DOCROOT` = `DOCROOT`
  - `LMS_APP_ROOT` = `APP`

  Absolute paths, no trailing slash. The existing `CPANEL_SSH_HOST`, `_PORT`, `_USER` and `_KEY` are reused. With neither of the two new secrets the LMS deploy is skipped; with only one of them it fails.
- [ ] Open the pull request and check that **LMS tests** and **LMS tests on MariaDB** both pass. Treat a MariaDB failure as a real bug: the local tests used SQLite. `deploy-lms` waits for both; the main site's deploy does not.

**Staging upload** (the workflow deploys only one target, production). From the repository root on your computer:

```sh
S='ACCOUNT@SSH_HOST'; E='ssh -p PORT'
rsync -rltz --exclude=.DS_Store -e "$E" lms/public/ "$S:STAGING_DOCROOT/"
rsync -rltz --exclude=.DS_Store -e "$E" lms/app lms/cron lms/db "$S:STAGING_APP/"
ssh -p PORT "$S" "printf '<?php return %s;\n' \"'STAGING_APP'\" > STAGING_DOCROOT/app-root.php"
```

**Production upload:** merging to `master` runs `deploy-lms` (and the main site's deploy). It copies `lms/public` to `DOCROOT`, and `app`, `cron`, `db` to `APP`. It never deletes server files, and it **never runs migrations**. cPanel adds a PHP settings block to the server's `public/.htaccess`; the job reads it first and keeps it at the end of the new file.

On the main site, `.deployignore` keeps `/lms/` out of `public_html`, and `.htaccess` sends new certificate links (`ethioware.org/MB…`) to the LMS verification page. Existing static certificates still win.

---

## 7. Database, first admin, cron

Over SSH, after the first upload and `config.php`:

- [ ] New install: use an empty database.
- [ ] Database created from an earlier copy of the LMS: `migrate` will not upgrade it. `db/schema.sql` was edited in place and is recorded as `0001_schema`, so it is skipped. If it holds nothing you need, empty it first. Otherwise back it up and add what is missing by hand. The live database needed this on 22 December 2026:

```sql
ALTER TABLE lms_cohorts
  ADD COLUMN IF NOT EXISTS graduation_url VARCHAR(500) NOT NULL DEFAULT '' AFTER graduation_at,
  ADD COLUMN IF NOT EXISTS graduation_recording_url VARCHAR(500) NOT NULL DEFAULT '' AFTER graduation_url,
  ADD COLUMN IF NOT EXISTS closed_at DATETIME NULL AFTER graduation_recording_url;
ALTER TABLE lms_faq_entries
  ADD COLUMN IF NOT EXISTS edited_by BIGINT UNSIGNED NULL AFTER is_published;
ALTER TABLE lms_email_outbox
  ADD COLUMN IF NOT EXISTS attachments TEXT NULL AFTER ics,
  ADD COLUMN IF NOT EXISTS created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER attachments;
```

  It also needed the tables `lms_staff_notes` and `lms_push_subscriptions`: run their `CREATE TABLE` statements from the end of `db/schema.sql`.
- [ ] Load the schema and content:

```sh
PHP /home/ACCOUNT/lms.ethioware.org/cron/run.php migrate
PHP /home/ACCOUNT/lms.ethioware.org/cron/run.php seed
PHP /home/ACCOUNT/lms.ethioware.org/cron/run.php check
```

`seed` loads the curriculum, help answers and certificate wording but approves nothing. `check` must show no `FAIL` lines; some `WARN` lines are expected until the steps below are done.

- [ ] cPanel → Cron Jobs, every 5 minutes. **The word `run` at the end is required**; without it nothing happens.

```cron
*/5 * * * * PHP /home/ACCOUNT/lms.ethioware.org/cron/run.php run >/dev/null 2>>/home/ACCOUNT/lms-private/cron-errors.log
```

- [ ] Send a test email, and check it arrives in the inbox (not spam):

```sh
PHP /home/ACCOUNT/lms.ethioware.org/cron/run.php mail-test you@example.com
```

- [ ] First admin: open `https://lms.ethioware.org/staff/signin` and sign in once. You will be told you have no role yet; that is expected. Then:

```sh
PHP /home/ACCOUNT/lms.ethioware.org/cron/run.php grant-role you@ethioware.org admin
```

- [ ] Sign in again. Under Admin → Staff and roles give the others their roles (each signs in once first):

| Person | Role |
| --- | --- |
| Education Lead | `education_lead` (plus `admin`) |
| Program Lead | `program_lead` |
| Whoever checks payments | `operations` |

---

## 8. Verify what could not be tested locally

- [ ] `https://lms.ethioware.org/healthz` returns `{"ok":true}`; `http://` redirects to `https://`.
- [ ] These return "forbidden" or "not found", never file contents: `/app-root.php`, `/.htaccess`, `/config.php`.
- [ ] **Learner sign-in** with a real account: create an account, sign in with email code and with Google, sign out, sign in again. Check the browser console for blocked ("Content Security Policy") messages.
- [ ] **Staff sign-in** and sign-out with a real staff account.
- [ ] `PHP …/run.php status` shows recent jobs without `ERROR`, and `check` shows "cron ran".
- [ ] On a real phone: dashboard, a week page, chat with a photo, the week PDF.
- [ ] Play one expert video to the end: watched time is saved and the quiz unlocks.
- [ ] Issue one test certificate with the real artwork on staging and compare it with the design. The printed QR code always points at the live `ethioware.org`, so check a staging certificate at `/verify/<code>` on staging, and test the QR code with the first real certificate.
- [ ] Chat with several people at once for a few minutes and watch cPanel's resource usage (the plan asks for 30 to 50 simulated users).
- [ ] Rehearse on staging with a short test cohort before the first real one.

---

## 9. In-app setup before the first cohort

- [ ] **Curriculum:** Admin → Curriculum approval, review and approve (Education Lead). A cohort cannot open until then, and public course pages do not show the weekly plan.
- [ ] **Certificates:** upload artwork and fonts, review wording, approve each track's template.
- [ ] **Earlier certificates** (optional): import the CSV so they appear on the LMS verification page. Withdrawing one there does not remove its static page on ethioware.org.
- [ ] **Admin → Settings and notice banner:** Program Lead name, standing meeting link, review link (empty = no review requests).
- [ ] **Availability:** under Catch-ups → availability, the Education Lead adds weekly times.
- [ ] **Khan:** create a fresh class per track.
- [ ] **Cohort:** create it (Cohorts), then in its settings add the Khan class codes, graduation date and link, and extension rules. A start date in the past sends one "week is open" email for every past week.
- [ ] **Experts:** add videos and quizzes and place them in weeks, before those weeks' deadlines (placing is refused afterwards).
- [ ] **Learners:** record or import payments, verify each (verification needs an email and a track), which creates the invitation. They must sign in with **that** email address.
- [ ] **Jiret:** keep a copy of its analytics, collect the expert-session videos and quiz contents, and keep it read-only during the first cohort as a fallback.
- [ ] Tell learners and staff that the LMS replaces Jiret and the Telegram group for pre-training; update the welcome pack, site links and chatbot knowledge (plan §19).

---

## 10. Optional

**Browser notifications.** Run `PHP …/run.php vapid`, paste the two lines into `config.php`. Learners switch notifications on under Settings. Replace the placeholder app icons `public/assets/icon-192.png` and `icon-512.png`.

**Payment form sync.**
1. Set `LMS_INTAKE_SECRET` in `config.php` to 48 or more random characters.
2. In the payment form's response spreadsheet: Extensions → Apps Script, paste `docs/payment-form-sync.gs`.
3. Project Settings → Script properties: add `LMS_INTAKE_SECRET` with the same value.
4. Triggers → add `sendPaymentToLms`, from spreadsheet, on form submit.
5. Submit one test response and confirm it appears under Payments. Rows are never enrolled automatically.

---

## 11. Backups and routine

- [ ] Create `PRIVATE/mysql-client.cnf` (mode `0600`) with `[client]`, `host`, `user`, `password`.
- [ ] Add a nightly cron job, and copy the backups off the server:

```cron
15 23 * * * d=$(date +\%F); mysqldump --defaults-extra-file=/home/ACCOUNT/lms-private/mysql-client.cnf --single-transaction --default-character-set=utf8mb4 DBNAME | gzip > /home/ACCOUNT/lms-private/backups/db-$d.sql.gz; tar -czf /home/ACCOUNT/lms-private/backups/storage-$d.tar.gz -C /home/ACCOUNT/lms-private storage
```

- [ ] Delete old backups on a schedule you choose (they contain student information), and test a restore every quarter. Keep a copy of `config.php` in your password manager.

| How often | Who | What |
| --- | --- | --- |
| Daily | Program Lead | The Today page and the help inbox |
| Weekly | Program Lead | Khan CSV import: preview, then apply |
| Weekly | Admin | Admin home: email failures and last cron run |
| After a deploy that changes `lms/db/` | Admin | Back up, then `run.php migrate` |

Later schema changes go in new files `db/migrations/NNNN_name.sql`, not in `schema.sql`, once production has data.

---

## 12. If something goes wrong

- **Stop sending email:** set `LMS_MAIL_TRANSPORT` to `log` (messages are written to storage, nothing leaves).
- **Hide a module:** set its `LMS_*_ENABLED` to `false`.
- **Stop scheduled work:** disable the cron job.
- **Bad release:** revert the commit on `master` and let CI deploy again. Files added by the bad release stay on the server until removed by hand. Restore the database only if a migration or job damaged data.
- **Sign-in fails:** the server's PHP error log records the reason (`lms/auth: token rejected: …`). `unauthorized party` means `LMS_CLERK_AUTHORIZED_PARTIES` does not match the address; `issuer mismatch` usually means test and live keys are mixed.

---

## 13. Decisions still open

| Decision | Current behaviour |
| --- | --- |
| Self-service extension "after week 1" | One per learner, 4 days, Weeks 2 to 6, adjustable per cohort |
| Rebalanced curriculum (v2026-12.1) | Loaded, not approved |
| Khan hours for placeholder items; the Medicine stretch paths *Heredity* and *Acids and bases* | Placeholders and assumed paths |
| Assumed Khan items (Device security, cyber attacks, Light guitar) | As mapped in `db/seed/curriculum.json` |
| "AP®" on certificates; native check of the French paragraphs | Kept; unchecked |
| Pre-training prices on `/pay` | The radio values read `10$`, `15$`, `29$` while the page shows 12, 17 and 31 USD. The live page was not changed; check which is right |
| Amharic interface, Research Scholars | Not built |
| Offline week pages; a dedicated accessibility pass | Not built; not done |
