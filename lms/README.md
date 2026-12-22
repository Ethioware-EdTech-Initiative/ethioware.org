# lms.ethioware.org

The Ethioware learning platform for the four pre-training tracks (Medicine, Engineering, Software Engineering and Law Basics). It replaces Jiret for pre-training, brings the weekly Khan Academy work, cohort chat and catch-up sessions into one place, and generates certificates when each cohort ends.

Start with the plan: [`docs/IMPLEMENTATION_PLAN.md`](docs/IMPLEMENTATION_PLAN.md).

## What is built

Everything needed to run and graduate a cohort is built. `php lms/tests/run.php` runs over 1,000 checks. See [`docs/DEPLOY.md`](docs/DEPLOY.md) for what has not been tested (MariaDB, Apache, real Clerk and mail among them).

| Area | Built |
| --- | --- |
| Foundations | Router, guards, CSRF, security headers (strict CSP), PDO layer, migrator, seeders, audit log, rate limits |
| Sign-in | Clerk token verification (same rules as `api/lib/clerk.php`), learner and staff instances, server sessions (only a hash is stored), staff roles granted per account |
| Cohorts | Calendar (Monday open, Sunday 23:59 EAT due), settings, payments by hand, CSV or form sync, **no seat without a verified payment**, invitations claimed on first sign-in, deferral and withdrawal |
| Learner | Onboarding, dashboard, week pages and week PDF, Khan page, progress, notifications, settings, capstone, graduation, one self-service extension and requests for more |
| Expert sessions | Video library with watched-time tracking, quizzes with import and marking |
| Staff | Today list, cohort board, nudges, learner profile with notes, Khan setup sheet and CSV import, extensions, analytics, audit, roles, curriculum approval |
| Help | FAQ where the question arises, help centre, help inbox, FAQ editing and "promote to FAQ" |
| Assistant | "Ask a question" on learner pages: answers from the Help centre entries, optional Gemini, otherwise the private help form |
| Chat and catch-ups | Cohort and track channels, private line to the team, attachments, moderation, polls, RSVPs, calendar invites, reminders |
| Outcomes | Quiz and Khan scores, interim and final runs, certificates (artwork upload, QR, public verify page, earlier certificates), recommendation letters |
| Delivery | SMTP outbox with retries and an hourly cap, daily digest, optional browser notifications, one cron entry point |

Not built: Amharic interface strings and Research Scholars (both waiting for a decision), and offline week pages (the service worker handles notifications only). A dedicated accessibility pass has not been done.

## Run it locally

Tests need only PHP with `pdo_sqlite`, `gd`, `openssl`, `mbstring` and `curl`:

```
php lms/tests/run.php                  # all tests, in-memory SQLite, no setup
php lms/tests/run.php Http             # one suite
```

To click through the app with made-up people (no Clerk, no mail server), from `lms/`:

```
export LMS_CONFIG="$PWD/tests/dev/local-config.php" LMS_DEV_DIR=/tmp/lms-dev
php tests/dev/setup.php && php -S 127.0.0.1:8080 -t public tests/dev/router.php
```

Then open `http://127.0.0.1:8080/_dev/login?as=amy` (learner), `as=lead`, `as=edu` or `as=admin`. Email is written to files in `/tmp/lms-dev/storage`. `tests/dev/` is for your own computer only; it is never deployed.

On the server, follow [`docs/DEPLOY.md`](docs/DEPLOY.md).

## Layout

```
lms/
├── public/      web root of lms.ethioware.org (index.php, assets, service worker)
├── app/         code that lives outside the web root on the server
│   ├── lib/  controllers/  views/  jobs/
├── cron/        run.php: the single cron entry point
├── db/          schema, migrations, seeds
├── tests/       unit and integration tests (synthetic fixtures only), local dev server in tests/dev
└── docs/        plan, deployment checklist, payment form script
```

## Deployment

The main site's rsync excludes `/lms/` (see the repository `.deployignore`). The LMS deploys separately to its own document root and app directory on the same cPanel account; see [`docs/DEPLOY.md`](docs/DEPLOY.md). Real credentials go in `config.php` on the server, never in Git.

## Data rules

Learner records are confidential. Never commit Khan CSV exports, payment sheets, score sheets or certificate images of real learners, even as test fixtures.
