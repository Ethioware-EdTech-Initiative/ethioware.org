# lms.ethioware.org implementation plan

**Target:** `https://lms.ethioware.org`, built in `lms/` of the Ethioware website repository and hosted on the existing cPanel shared hosting.  
**Owner of record:** Education Lead. **Primary daily user on the staff side:** Program Lead.  
**Status:** Design and implementation handoff, revised 5 December 2026 (see §1.3). Nothing below is built yet. The schema and seed data in `lms/db/` are the first implementation artefacts.  
**Sources:** SOP *Pre-Training Cohort Programs* v1.1 (Sep 2026), Pre-Training Course Syllabus, learner FAQ log, Program Lead promotion letter (Sep 2026), Company Profile (Aug 2026), the live Jiret LMS (`ethioware.jiret.site`), and the Ethioware Khan Academy teacher account (inspected 4 Dec 2026), plus the issued certificates for the Jun 22 – Aug 08, 2026 cohort.

---

## 1. Purpose and agreed decisions

Replace Jiret for the four pre-training tracks (Medicine, Engineering, Software Engineering, Law) with an Ethioware-owned LMS that:

1. keeps the learner workflow learners already know from Jiret (course page → expert-session video → quiz);
2. brings Khan Academy into the weekly flow, releases each week's Khan work automatically, and turns Khan's progress export into scores without manual spreadsheet work;
3. answers the questions learners keep asking **where they would ask them**, so the support load drops (SOP Appendix A: every recorded question is about deadlines, Khan mechanics or graduation, never the curriculum);
4. lets the Program Lead run a cohort inside her 12 hours/week, with the SOP's weekly rhythm turned into a generated to-do list;
5. moves the cohort group chat and the catch-up sessions (every two weeks) into the platform;
6. generates the certificate of completion automatically when each cohort ends, in the existing design and code format.

Decisions taken with the Education Lead on 4 Dec 2026:

| Question | Decision |
| --- | --- |
| Khan Academy integration | **Auto-release in the LMS + CSV import.** The LMS releases each week's Khan units on Monday with deep links. The Program Lead assigns the same units in Khan's teacher dashboard from a generated setup sheet, and uploads Khan's Assignments CSV weekly to update progress and scores. |
| Scope relative to Jiret | **Replace Jiret for pre-training.** Research Scholars and the Jimma University sessions stay on Jiret for now. |
| Telegram | **LMS only.** Cohort chat and announcements move into the LMS; Telegram cohort groups are retired. Email carries notifications. (The public Telegram *channel* used for recruitment, SOP §5.2, is unaffected.) |
| Sign-in | **Reuse the ethioware.org Clerk accounts** (public instance for learners; the restricted staff instance for staff, as the journal and chatbot admin already do). |
| Certificates | **Auto-generated at the end of every cohort** in the issued design, with corrected wording, an automatic QR code and an automatic verification page (§11.4). Artwork to be supplied by the Education Lead. |
| Recommendation letters | **On request, any time.** Never issued automatically and never a condition for running a cohort (§11.3). |
| Catch-up sessions | **Every 2 weeks** ("bi-monthly" means fortnightly), default end of Weeks 2, 4 and 6 (§10). |
| Workload | **Rebalanced**: no week above 8 core Khan hours, Week 6 is catch-up for every track, extra units are optional "stretch" (§6.1, §1.3). |
| Deadline extensions | **One self-service extension per learner**, no staff contact needed; later requests go to the Program Lead (§8.3). |

### 1.1 Constraints found during discovery

* **Khan Academy has no public API.** It was shut down; teacher dashboards and CSV exports remain. Nothing can create Khan assignments or read progress automatically without scraping, which would break and breach Khan's terms.
* **Khan pages cannot be framed.** `www.khanacademy.org` sends `frame-ancestors 'self' https://classroom.khanacademy.org https://admin.khanacademy.org`, so an iframe of a Khan unit is blocked in every browser. "Embedding" Khan therefore means embedding Khan's *structure, deadlines and your progress* in the LMS, with each lesson opening on Khan in a new tab, where the work is credited to the learner's Khan account. Watching Khan videos inside the LMS (via YouTube) would not count toward the learner's Khan score, so the plan does not offer it.
* **Khan's reimagined teacher experience is already live on the Ethioware account.** The Create-assignment wizard is: *Course → Unit missions or Individual content items → Order → Due dates → Review (choose class, choose students) → Assign*. Unit missions assign a whole unit as one goal, which cuts the Program Lead's clicks dramatically. Some units are "not mastery enabled" and only allow individual items.
* **Khan classes are reused across cohorts.** The Engineering class's Assignments CSV currently has **2,610 columns** (2,608 assignments accumulated since Sep 2025), and old assignments show "Assigned to 0 students". This makes progress hard to read and slow to export. §6.6 recommends a fresh Khan class per cohort and track.
* **Shared hosting.** PHP 8.1+, MariaDB, cron, no Composer, no long-running processes, no WebSockets, and a cap on concurrent PHP processes. Everything below fits inside those limits.
* **Learners are on phones and metered data** (Company Profile, "economic barriers"). Pages must be light and work on a slow connection.

### 1.2 Inconsistencies to resolve (they change what learners are told)

| Finding | Where | Effect on the LMS |
| --- | --- | --- |
| "Week 6 is catch-up" is policy for all tracks (SOP §2.1, Appendix A), but in the syllabus only **Medicine** had an empty Week 6; Engineering (robotics), Software (six web/data units) and Law (exam strategies) had new material there. | SOP §8.2 vs §2.1 | **Resolved 5 Dec 2026:** Week 6 is catch-up for every track. The old Week 6 material is now optional stretch work (§6.1). |
| Syllabus says "7 WEEKS"; SOP says 8-week cohort with 7 curriculum weeks. Certificates said "seven-week Training". | Syllabus, SOP §15 #1 | LMS shows "8 weeks: 7 weeks of learning + graduation week". Certificates no longer hard-code the number: it is computed from the printed start and end dates (§11.4). |
| Syllabus copy errors: Law Basics "Focus: AP Computer Science, Python, & Web Development"; Outcomes list "Software: Clear knowhow on Law fields"; "shared starting point for all three tracks" (there are four). | Syllabus | Course pages are written fresh from `curriculum.json`; fix the syllabus document too. |
| The issued certificates mentioned **AP® Physics** (not in the Engineering syllabus), said training was "from Engineering professionals" on the Software certificate, used the masculine "il" in French, and carried typos. | Issued certificates | **Corrected 5 Dec 2026** in the new template (§11.4, `certificate_templates.json` → `wording_changes`). |
| Heavy weeks: Medicine Week 3 was five full units (about 10 Khan hours); Engineering Week 5 had seven EE topics; Software Week 6 had six units. SOP §12.2 says repeated extension requests mean a week is over-loaded. | Syllabus | **Rebalanced 5 Dec 2026** (§1.3). The cohort builder still shows hours per week and warns above the cap; the extension report highlights weeks where several learners used their extension. |
| Jiret's footer "FAQ" link points to the ethioware.org homepage, not an FAQ. | Jiret | The LMS has a real Help centre (§7). |
| Recommendation-letter threshold not set; applied to a learner ranked 8th of 10 once. | SOP §9.4, §15 #5 | **Resolved 5 Dec 2026:** letters are requested when needed and approved by the Education Lead case by case (§11.3). No threshold blocks a cohort. |

### 1.3 Revision of 5 December 2026

| # | Change | Where it lands |
| --- | --- | --- |
| 1 | Recommendation letters on request, any time; no automatic issue, no gate on starting a cohort | §11.3, `lms_recommendation_requests`, FAQ `recommendation-letter` |
| 2 | Catch-ups every 2 weeks (14 days) | §10, `lms_cohorts.catchup_interval_days` |
| 3 | Lighter, balanced weeks for all tracks, plus a one-time self-service extension per learner | §6.1 (below), §8.3, `curriculum.json` v2026-12.1 |
| 4 | Corrected certificate wording; QR code and verification page generated automatically | §11.4, `certificate_templates.json` v2026-12 |
| 5 | Artwork supplied later by the Education Lead | §11.4 "Artwork" |

**Rebalancing, in numbers** (core Khan hours per week; Medicine and Calculus are Khan's own estimates, the rest are placeholders flagged `estimate` until the Program Lead confirms them in Khan's wizard; expert video and quiz time of about 1 hour a week is extra):

| Track | Week 2 | Week 3 | Week 4 | Week 5 | Week 6 | Core total | Before |
| --- | --: | --: | --: | --: | --: | --: | --- |
| Medicine | 5.0 | 5.5 | 6.0 | 4.5 | catch-up | 21.0 | Week 3 alone was about 10 h |
| Engineering | 7.5 | 5.5 | 7.5 | 7.0 | catch-up | 27.5 | Week 5 had seven EE topics |
| Software | 6.0 | 5.0 | 7.5 | 8.0 | catch-up | 26.5 | Week 6 had six units |
| Law | 3.0 | 3.0 | 6.0 | 3.0 | catch-up | 15.0 (estimate) | already light |

How it was done: (a) Week 6 never carries required work; (b) units that would push a week past 8 hours moved to a neighbouring week (Medicine's Week 3 chemistry now sits in Weeks 4 and 5); (c) every item is either `core` (required, scored) or `stretch` (optional, shown as **Bonus**, never scored and never needed for a certificate): Electrical Engineering keeps three core topics and four stretch, Software keeps HTML/CSS as its core web unit and moves JavaScript, SQL, Computing innovations and exam prep to stretch. The Education Lead can promote any stretch item to core in the cohort builder; the Khan score is computed on core items only. Stretch items are **not** assigned in Khan, which also saves the Program Lead setup time (learners open them from the LMS link).

The syllabus order changes in places (the syllabus is the document of record for course content, so it should be updated to match once the Education Lead approves this version).

---

## 2. What the current workflow looks like

### 2.1 Jiret (observed on 4 Dec 2026)

* **Home:** hero "Ethioware EdTech Initiative" with the Motivation / Adaptation / Execution points and the cohort photo; course cards (Medicine Basics, Engineering Basics, Law Basics, Research Scholars, Software Engineering Basics, Jimma University sessions); search bar "What do you want to learn?"; notifications bell; footer with Contact, Socials, FAQ, Privacy, social icons.
* **Course page** (e.g. Medicine Basics): intro video; **Start Now**; Level: Beginners; Language: English; Course Completion Duration; Number of Activities (12); "Access on mobile, desktop, and tv"; "Telegram Community Access"; "Certificate of completion"; About the course (week-by-week description, learning outcomes); Requirements; Who is this course for; **What you will learn**: *Module 1: Expert Sessions → Activity 1: MD with Dr. Loza M → Activity 2: Expert Session Quiz 01 → …* (video, quiz, video, quiz… ending with the employability session and its quiz).
* **Enrolment** is manual by Operations after payment verification (SOP §7.1). Learners sign in, open the course, and work through video/quiz activities. Completion is only recorded when every module is closed, which is why Jiret shows 13 completions against 34+ certificates (Company Profile).

### 2.2 Everything around Jiret today

* Payment form (Google Sheets) → Operations verifies → manual Jiret enrolment → learner told to join the Khan class → added to the cohort Telegram group → welcome pack + FAQ emailed.
* Weekly: Monday release on Jiret + Telegram + email; midweek expert session + Google Form quiz; Thursday nudges; Friday quiz and Khan numbers copied into the cohort score sheet.
* Khan: per-item assignments with due dates, re-assigned per learner for extensions.
* Week 8: capstone showcase, score sheet ranked and approved, certificates designed and issued (images like `LB0408261.webp`, verification pages at `ethioware.org/<code>`), recommendation letters, Trustpilot requests.

The new LMS keeps every learner-facing step and automates the staff steps in between.

---

## 3. Architecture

### 3.1 Stack

| Layer | Choice | Why |
| --- | --- | --- |
| Language | PHP 8.1+ (same runtime as `api/`, `chatbot/`, journal) | Runs on the existing cPanel plan; staff already maintain PHP here. |
| Framework | None. Small front controller + router, server-rendered templates, prepared statements via **PDO** with database-agnostic SQL (UTC times are passed in from PHP, upserts go through one helper), so the same test suite runs on in-memory SQLite locally and on MariaDB in CI. | No Composer on the host; the repo already works this way. Third-party code is vendored as plain files with licences recorded in `lms/app/vendor/README.md` (FPDF for PDF wrapping, a single-file MIT QR encoder). |
| Database | Dedicated MariaDB 10.11+ database and user, tables prefixed `lms_` | Least privilege; journal/CRM tables stay separate. |
| Front end | Server-rendered HTML, one small vanilla JS bundle per area (learner, chat, lead), one hand-written stylesheet (no build step, no inline styles so the CSP can forbid them) with the ethioware.org palette (primary `hsl(215,80%,32%)`, system font stack so Ethiopic text always renders) | Fast on 3G, no SPA framework to ship. |
| Video | Expert sessions as **unlisted YouTube** videos on the Ethioware channel, embedded with `youtube-nocookie.com` and the IFrame API for watch-progress | Shared hosting cannot serve video bandwidth; YouTube adapts quality to the connection. |
| Auth | Clerk: public instance (learners), restricted staff instance (staff) | Already in production for ethioware.org; same accounts. |
| Email | Outbox table + cron sender over SMTP (Google Workspace relay or a cPanel mailbox, `noreply@ethioware.org`, SPF/DKIM aligned) | Reliable retries; replaces Telegram notifications. |
| Jobs | cPanel cron every 5 minutes running `lms/cron/run.php` | Release weeks, send email, reminders, nightly engagement checks, certificate rendering. |
| Certificates | PHP GD (TrueType text, WebP output) + FPDF wrapper for PDF; QR from the vendored encoder | Pixel-level control to match the issued design without a headless browser. |

### 3.2 Hosting layout

```
/home/ACCOUNT/
├── public_html/                     ethioware.org (unchanged; lms/ excluded by .deployignore)
├── lms.ethioware.org/               application folder  ← lms/app, lms/cron, lms/db
│   ├── public/                      document root of the subdomain, the only part served  ← lms/public
│   ├── config.php                   server-only secrets (never in Git)
│   └── storage/                     uploads, rendered certificates, CSV imports (0700)
└── lms-staging.ethioware.org/…      same shape, separate DB and Clerk dev keys
```

`lms/public/index.php` is the only PHP entry point. It reads `LMS_APP_ROOT` from a one-line bootstrap and includes the app from outside the docroot. Static assets are fingerprinted and cached for a year.

### 3.3 Repository layout (`lms/`)

```
lms/
├── README.md
├── docs/IMPLEMENTATION_PLAN.md          this document
├── config.example.php                   copy to lms.ethioware.org/config.php on the server
├── db/
│   ├── schema.sql                       migration 0001
│   ├── migrations/                      0002_… additive migrations
│   └── seed/
│       ├── curriculum.json              weekly Khan units per track, verified paths
│       ├── faq.json                     learner FAQ + UI placements
│       └── certificate_templates.json   certificate wording, code format, layout
├── public/                              web root: index.php, .htaccess, assets/, sw.js, manifest
├── app/
│   ├── lib/                             db, router, auth (Clerk), csrf, mailer, ka_csv, scoring, calendar, certificates
│   ├── controllers/                     learner/, lead/, staff/, api/
│   ├── views/                           public/, learner/, lead/, staff/, partials/
│   ├── jobs/                            release_weeks, send_email, reminders, engagement, render_certificates…
│   └── vendor/                          vendored single-file libraries + licences
├── cron/run.php                         single cron entry; runs due jobs idempotently (lms_job_runs)
├── storage/                             local dev only; production storage lives outside the repo
└── tests/                               PHP unit tests + fixtures (synthetic, no learner data)
```

### 3.4 Authentication and sessions

1. The learner clicks **Sign in**; Clerk's hosted components load from the existing production instance. Because Clerk's session cookie is scoped to `ethioware.org`, someone already signed in on ethioware.org is signed in here too.
2. The browser sends the Clerk session token once to `POST /auth/session`. The server verifies it with the existing hand-written RS256 verifier (`api/lib/clerk.php`, copied into `lms/app/lib/clerk.php`; a CI check fails if the two drift), checks `azp` against `https://lms.ethioware.org`, and reads the verified email.
3. The server creates an `lms_sessions` row and sets `__Host-lms` (Secure, HttpOnly, SameSite=Lax): 14 days sliding for learners, 8 hours for staff. Every POST carries a per-session CSRF token.
4. **Invitation matching.** Operations' verification creates an `lms_enrollments` row with `invite_email`. On first sign-in the verified Clerk email is matched to the invite; a signed invite link covers learners who sign in with a different email (a parent's, for instance).
5. **Staff** sign in at `/staff/login` against the restricted staff Clerk instance. Roles come only from `lms_staff_roles` rows bound to that exact issuer and subject, never from an email domain. Staff MFA is enforced in Clerk.

### 3.5 Chat transport on shared hosting

No WebSockets and no long-held connections (Server-Sent Events would hold a PHP process per open tab and exhaust the host's process limit). Instead:

* `GET /api/chat/poll?channel=…&after=<last_id>` returns new messages, read markers and unread counts from one indexed query (`KEY poll (channel_id, id)`); responds `204` when nothing changed. It does not lock the session.
* Polling is adaptive: every 3 s while the chat is visible and the learner has been active in the last minute, 10 s when idle, 60 s for the unread badge elsewhere, paused when the tab is hidden.
* Rough load: 4 tracks × 25 learners, with perhaps 15 chats open at peak, is about 5 requests/s of ~10 ms each, well inside a shared plan. If a cohort grows past ~150 concurrent users, the transport can move to a hosted pub/sub (Pusher/Ably free tier) without changing the data model.

### 3.6 Performance and low-data design

* First page load under 150 KB before video; system font stack with a Poppins subset for headings; WebP images; no third-party scripts except Clerk on sign-in pages and YouTube on video pages.
* **Low-data mode** (settings toggle, on by default when `Save-Data` is sent): no video thumbnails, video starts only on tap, and the size of each expert video is shown ("≈ 180 MB at 360p").
* A service worker caches the app shell, the current week's outline and the week PDF, so the week can be read offline. Quiz answers typed offline are queued and submitted when back online (SOP §12.6, "learners are never penalised for an outage").

---

## 4. Roles and permissions

Roles map to the SOP's functions (§3). One person can hold several.

| Capability | Learner | Program Lead | Education Lead | Operations | Admin (Data/Tech) |
| --- | :-: | :-: | :-: | :-: | :-: |
| Own dashboard, weeks, quizzes, chat, catch-ups, own score row | ✓ | | | | |
| Cohort roster, progress, engagement flags | | ✓ | ✓ | view | ✓ |
| Post announcements, moderate chat | | ✓ | ✓ | | ✓ |
| Khan setup sheet, CSV import, extension decisions | | ✓ | ✓ | | ✓ |
| Schedule catch-ups | | ✓ | ✓ | | |
| Host catch-ups, set availability | | | ✓ | | |
| Compute interim/final score runs | | ✓ | ✓ | | ✓ |
| **Approve final scores, recommendation letters, certificates** | | | ✓ only | | |
| Verify payments, enrol, defer | | | | ✓ | ✓ |
| Issue/re-send certificates, revoke | | | ✓ | ✓ | |
| Curriculum versions, FAQ text, templates, settings | | FAQ edits | approve | | ✓ |
| Change a published score | | | sign-off required | | ✓ with sign-off |

Server-side checks enforce each rule; the UI only hides what a role cannot do. Every staff write goes to `lms_audit_log`.

---

## 5. Learner experience

### 5.1 Public pages (Jiret parity)

| Jiret element | lms.ethioware.org |
| --- | --- |
| Home hero (Motivation / Adaptation / Execution, cohort photo) | Same content and photo, plus **next cohort start date** and an Apply button to `ethioware.org/apply`. |
| Course cards | Four pre-training tracks only. Research Scholars links out to `/research-scholars`. |
| Course page: intro video, Start Now, Level, Language, Duration, Activities, Access on mobile/desktop/TV, Telegram Community Access, Certificate | Same blocks. Duration reads "8 weeks (7 learning weeks + graduation)". "Telegram Community Access" becomes "Cohort chat and catch-up sessions with the Education Lead". Adds **How this course works** (§7) and a sample certificate. |
| About / Requirements / Who is this for | Rendered from `lms_tracks` (fixing the syllabus errors in §1.2). |
| What you will learn: Module 1 Expert Sessions → Activity video → Activity quiz | Same list, plus a **week-by-week map** with the Khan units for each week and their estimated hours. |
| Search "What do you want to learn?" | Searches tracks, expert sessions, Khan units and FAQ answers. |
| Footer FAQ → ethioware.org homepage | Footer FAQ → the LMS Help centre. |
| Start Now → sign in | **Start Now**: signed out → sign in; signed in but not enrolled → "Apply / pay" with the next cohort date; enrolled → dashboard. |

### 5.2 Onboarding (first sign-in, before Week 1)

A five-step checklist; the dashboard stays in "onboarding" mode until it is done, and the Program Lead sees who is stuck.

1. **Confirm your details**: name, phone, preferred email digest.
2. **How this programme works**: one screen with the weekly rhythm, scoring (50/50), the no-energy-point-target rule, extensions, Week 6, capstone, graduation (FAQ entries rendered in place).
3. **Acknowledge graduation requirements**: checkbox "I understand that attending graduation on {{graduation_date}} is required to complete the programme, and that my capstone presentation and slides must be in English." (SOP §9.5 requires stating this at enrolment; stored in `ack_graduation_at`.)
4. **Join your Khan Academy class**: button to the class join link; "Which name and email does your Khan account use?" (stored as `ka_display_name`, `ka_login_email`, used for CSV matching); the warning not to create a second account; a **Report a Khan sign-in problem** button.
5. **Say hello in your cohort chat.**

### 5.3 Dashboard

* **Cohort header:** cohort name, track, "Week 3 of 8", graduation date and countdown, and the next catch-up session.
* **This week:** the week card with theme, due date ("Due Sun 14 Feb, 23:59"), the expert session and quiz, the Khan units with progress from the last import ("updated Friday"), and the **Give me more time** button (one per learner, §8.3).
* **Overdue banner** when items are past due: lists them in order and gives the track-aware catch-up guidance.
* **Progress widget:** quiz %, Khan % relative to the cohort top, interim rank when published.
* **Chat preview, announcements, notifications.**

### 5.4 Week view and items

Each week page lists, in order: the week's **expert session** (video, resources the expert recommends, watched %), its **quiz** (opens after 80% watched; one attempt by default), the **Khan Academy** panel (§6.2), and any external items (Code.org, readings). Weeks unlock on Monday 00:00 EAT; earlier weeks stay open for catch-up.

### 5.5 Expert-session library

All expert sessions released so far, grouped as in Jiret's "Module 1: Expert Sessions" (video, then quiz), with the shared employability session. Recordings stay available until the cohort closes plus 30 days.

### 5.6 Other learner pages

**My progress** (score explainer, own row only), **Capstone** (Week 7 submission), **Graduation** (date, requirements, checklist, recording afterwards), **Catch-ups**, **Chat**, **Help**, **Certificate** (after issue), **Settings** (low-data mode, email digest).

---

## 6. Khan Academy integration

### 6.1 Curriculum of record

`db/seed/curriculum.json` holds every Khan unit or lesson in the syllabus for every track and week. Each path was opened on khanacademy.org on 4 Dec 2026 and matched to a live unit. Each item records:

* `ka_path`, so the LMS can deep-link straight to it;
* `assign_mode`: `unit_mission` (one Unit Mission in Khan's wizard) or `items` (individual content items: lessons, partial units, and courses where Khan disables Unit missions, which is the case for **Intro to computer science – Python** (checked 5 Dec 2026; its lessons are listed per unit in the seed) and for Electrical Engineering and Hour of Code). Internet Safety is assigned as one Unit Mission (*Online data security*, est. 1.5 hours);
* `tier`: `core` (required and scored) or `stretch` (optional bonus, never scored);
* `est_hours` and `est_source`: `khan` when copied from Khan's "est. N hours" in the Create-assignment wizard, `estimate` for placeholders. The cohort builder sums core hours per week against `week_core_hours_cap` (default 8) and warns when a week is above it;
* `mapping_assumed` where the syllabus line names no Khan lesson (for example "Device security" → *User authentication methods*). The Education Lead confirms these once.

Curricula are versioned (`lms_curriculum_versions`); a cohort is pinned to the version it started on, so editing the syllabus never changes a running cohort.

### 6.2 What the learner sees ("embedded" Khan)

The **Khan Academy panel** on each week page shows:

* the units for the week, grouped by Khan course, each with the Khan course icon, title, estimated time and due date, with optional units under a **Bonus (optional)** heading;
* progress from the latest CSV import: unit-mission mastery % or "8 of 12 items done", with "updated Fri 12 Feb";
* **Open on Khan Academy** buttons that open the exact unit or lesson in a new tab (Khan is credited there);
* the label **Counts toward your Khan score** on scored items;
* a header explainer: self-paced within deadlines, no energy-point target, score relative to the cohort's top scorer (FAQ placements `ka.panel_header`);
* a **Khan sign-in problem?** link (FAQ `ka.signin_help`) and **Give me more time** / **Need more time?** (§8.3).

A combined **Khan Academy** page shows all weeks at once, the class join link, and the learner's Khan score over time.

### 6.3 Automatic weekly release

The `release_weeks` job runs every 5 minutes and, for each running cohort, finds weeks whose `opens_at` (Monday 00:00 EAT) has passed and `released_at` is empty. It then:

1. creates `lms_progress` rows for every enrolled learner and every item in that week (due Sunday 23:59 EAT, or the cohort-wide extension if one exists);
2. posts the week announcement in the cohort's #announcements channel;
3. queues the Monday email (week summary, links, and the week PDF for outage continuity, SOP §12.6);
4. creates the Program Lead's tasks for the week (§8.2).

Re-running is harmless: `lms_job_runs` keys on `(job, cohort-week)`.

### 6.4 Mirroring the assignments in Khan: the setup sheet

Khan has no API, so the Program Lead assigns in Khan's own wizard. The LMS makes that a guided, copy-ready routine instead of hundreds of clicks.

**Default strategy: assign the whole cohort on day 0** (configurable per cohort-track to "weekly"). For each track, the setup sheet at `/lead/cohorts/{id}/khan` lists, in the order of Khan's wizard:

1. **Open the class**: link to `classroom.khanacademy.org/teacher/class/{class_id}/assign`.
2. For each **Khan course** in the track (e.g. Medicine: *Internet safety*, *AP Biology*, *AP Chemistry*):
   * **Unit missions** to tick, with the due date for each (Week N's Sunday);
   * or **Individual content items**: the lessons to open and tick (with direct links), and their due date;
   * the **order** to keep (syllabus order);
   * the **students** to select: this cohort's Khan display names, copied from onboarding, with anyone missing flagged;
   * option guidance: leave "Include videos and articles in learning queue" on; leave "course challenge" off.
3. **Tick "Assigned in Khan"** per course. The LMS records `ka_setup_done_at`; until it is ticked, the Today page keeps a red task.

Expected effort: about 15 minutes per track per cohort with unit missions, instead of creating dozens of per-item assignments every week.

### 6.5 Progress import from Khan's CSV

**Program Lead routine (Friday, ~5 minutes per track):** Khan → class → Reports → **Assignments** → **Download CSV** (choose the cohort's due-date range; "Include the average score" on) → LMS → Khan import → upload.

**File format (verified on the Ethioware account, 4 Dec 2026):**

| Row | Content |
| --- | --- |
| 1 | `Student name`, `Percent completed`, then one column per assignment titled `<Type>: <Title>`. Types seen: Video, Article, Exercise, Quiz, Unit Test, Unit Mission, Project, Interactive, Challenge, Course Challenge. Unit missions look like `Unit Mission: Unit 3: Differentiation: composite, implicit, and inverse functions`. |
| 2 | Empty, empty, then `Due YYYY-MM-DD` for each assignment column. |
| 3+ | One row per student: name, overall percent, then per assignment `--` (not assigned to this student), `Not started`, `Completed`, or an integer score (exercises, quizzes, unit tests, unit-mission %). Cells may carry a leading tab. |

There is **no email column**, so students are matched by Khan display name.

**Parser and matcher (`app/lib/ka_csv.php`):**

1. Stream with `fgetcsv` (handles BOM, quoted commas, very wide rows); strip leading tabs and whitespace from each cell.
2. Keep columns whose due date falls inside the cohort window (`starts_on` to graduation + 14 days), plus any column already in `lms_ka_column_map`. With a fresh class per cohort, that is every column.
3. Map columns to the curriculum:
   * **Unit Mission** columns → the matching `ka_unit` item by normalised unit title;
   * all other columns → the **week** whose Sunday matches the due date (scoring and week progress only need the week; individual lesson titles are not reliable keys);
   * columns outside the plan (extra items the Lead chose to assign) are listed so the Lead can include or ignore them; the choice is remembered.
4. Match students: exact normalised match on `ka_display_name`, then a fuzzy suggestion (token-sorted similarity ≥ 0.85) that the Lead confirms once. Learners missing from the CSV are flagged "not in the Khan class", which becomes a task and a learner notification. CSV students from other cohorts are ignored.
5. Show a **preview**: matched learners, changes since the last import, unmatched columns and names. Nothing is written until **Apply**.
6. On apply, in one transaction: update `lms_progress` for unit missions and week aggregates, write `lms_ka_snapshots`, mark the import applied. The same file cannot be applied twice (`same_file` key).

**Khan score per learner** = the mean, over cohort assignments assigned to that learner (value not `--`), of item credit: `Completed` = 100, `Not started` = 0, integer = that score. Khan's own `Percent completed` is stored alongside for reference. **Khan % relative to top** = learner score ÷ the highest score in the cohort-track × 100 (SOP §9.3).

### 6.6 Recommended Khan housekeeping

* **One fresh Khan class per cohort and track**, named with the SOP's month naming (e.g. "Feb 2027 · Medicine Basics"), created in reset week. The LMS stores the class code and id per cohort-track (`lms_cohort_tracks`). Rosters, reports and CSVs then contain only that cohort, which removes most matching work and avoids 2,600-column exports. Old classes can be archived in Khan.
* Ask learners to use the **same email** for Khan and the LMS; onboarding records it either way.
* Re-check `mapping_assumed` items and the unit list once per curriculum version; a small admin tool checks that every `ka_path` still resolves (run manually, not scraped on a schedule).

---

## 7. FAQs addressed by design

Every question in the FAQ log falls into three buckets (deadlines, Khan mechanics, graduation). Each answer is shown **where the question arises**, from one source (`lms_faq_entries`, seeded from `faq.json`), so editing an answer updates it everywhere. Answers use per-cohort tokens (due dates, graduation date, recommendation rule) so they are specific, not generic.

### 7.1 Placement map

| Slot | Where learners see it | FAQ entries |
| --- | --- | --- |
| `course.how_it_works` | Public course page, "How this course works" | teaching-learning-process, ka-self-paced, score-calculation, recommendation-letter, capstone-and-slides, graduation-mandatory |
| `onboarding.how_it_works` | Onboarding step 2 | teaching-learning-process, ka-self-paced, score-calculation |
| `onboarding.acknowledge` | Onboarding step 3 checkbox | graduation-mandatory, english-presentation |
| `onboarding.ka_join` | Onboarding step 4 | ka-cant-sign-in |
| `dashboard.cohort_header` | Top of dashboard, always | graduation-date, graduation-mandatory |
| `dashboard.this_week`, `week.header` | Week card and week page header | weekly-deadline (with the actual date) |
| `week.header:6`, `week.header:7` | Week 6 and Week 7 pages | fallen-behind, graduation-mandatory; capstone-and-slides |
| `week.need_more_time` | **Give me more time** / **Need more time?** buttons | extension-how |
| `overdue.banner` | When items are overdue | fallen-behind, extension-how |
| `extension.form` | Before the request is submitted | fallen-behind (track-aware Week 6 guidance first), extension-how |
| `extension.approved_notice`, `extension.self_service_confirm` | Notification when approved; confirmation after the self-service button | ka-extended-meaning |
| `certificate.card`, `verify.page` | My certificate; the public verification page | certificate-when-verify |
| `item.ka_card` | Each Khan unit card | weekly-deadline, ka-quizzes-required, ka-extended-meaning, ka-cant-sign-in |
| `ka.panel_header` | Khan panel and Khan page header | ka-energy-points, ka-levels-skills, ka-quizzes-required, ka-self-paced |
| `ka.signin_help` | "Khan sign-in problem?" link | ka-cant-sign-in |
| `progress.score_explainer` | My progress | score-calculation, standings-when, ka-energy-points |
| `dashboard.progress_widget` | Progress widget on the dashboard | standings-when |
| `progress.rec_letter` | My progress, "Request a letter" | recommendation-letter |
| `capstone.page` | Capstone submission | capstone-and-slides, english-presentation |
| `graduation.page` | Graduation page | graduation-date, graduation-mandatory, english-presentation, session-recordings, recommendation-letter |
| `expert.library`, `catchup.page` | Recordings | session-recordings |
| `status.outage` | Status banner during an incident | lms-outage |
| `help.center` | Help centre (searchable, grouped by bucket) | all |

### 7.2 Feedback loop

* Every in-context answer has **Did this answer your question? Yes / No, ask {{lead_name}}**. "No" opens a private help request pre-tagged with the topic and the page it came from.
* `lms_faq_events` counts views and "No" answers per entry and cohort. The Program Lead's weekly review shows the top unresolved topics; any new question asked twice gets a **Promote to FAQ** button (SOP Appendix A: "update it whenever a new question is asked twice"). Help-channel questions in chat can be marked answered and promoted the same way.
* The welcome email still carries the full FAQ (SOP §7.2), generated from the same entries.

---

## 8. Program Lead console

The Program Lead's letter lists four duties. Each becomes a part of the console:

| Duty in the promotion letter | In the LMS |
| --- | --- |
| Manage overall pre-training operations and learner management (previously on Telegram) | **Today** page, cohort board, roster with engagement flags, chat moderation, announcements, help inbox |
| Assign weekly tasks and monitor learner progress on Khan Academy | Automatic weekly release (§6.3), Khan setup sheet (§6.4), Friday CSV import (§6.5), progress heatmap |
| Prepare program certificates for eligible learners | Automatic certificate generation (§11.4); she checks names and eligibility, the Education Lead approves |
| Schedule catch-up sessions (every 2 weeks) for the Education Lead | Catch-up scheduler (§10) |

### 8.1 Today page

A generated list (`lms_staff_tasks`) ordered by due time, each task linking to the screen that completes it:

* **Every day:** pending extension requests (48-hour SLA timer, SOP §13), open help requests (48-hour SLA), reported chat messages, invited learners who have not finished onboarding, learners missing from the Khan class.
* **Monday:** confirm the week released (auto; task only if something failed); weekly mode: assign this week in Khan.
* **Thursday:** **nudge inactive learners**: the list of learners with no LMS activity this week, with a pre-written message to send as a chat DM and email in one click (SOP §8.1).
* **Friday:** Khan CSV import per track; review the week's quiz participation (target ≥ 80%, SOP §14); flag learners inactive for two consecutive weeks (check-in) and four weeks (escalates to the Education Lead, SOP §12.4).
* **End of Weeks 3 and 6:** publish interim standings (SOP §9.3: at least twice).
* **Week 6:** confirm graduation date announcement; remind learners to confirm their certificate name.
* **Week 7–8:** capstone collection, graduation attendance, certificate review (§11.4).
* **Reset week:** close-out checklist (SOP §10): analytics snapshot, archive, create next cohort and Khan classes.

### 8.2 Cohort board

One screen per cohort: rows are learners, columns are weeks; each cell shows quiz done, video watched and Khan progress for that week, coloured by status. Filters: track, inactive, overdue, has extension, not in Khan class. Clicking a learner opens their profile: contact, onboarding status, timeline, extensions, help requests, chat DM, notes.

### 8.3 Extensions (SOP §12.2): one self-service extension per learner

**First extension: the learner does it herself, no staff contact.**

1. On a week card, an item card, the overdue banner or the extension form, the learner presses **Give me more time**. A confirmation shows the new due date, says plainly that this is her **only** self-service extension, and shows the FAQ answer `extension-how`.
2. On confirm, one database transaction (a) inserts an `lms_extension_requests` row with `source = self_service`, `status = approved`, `scope = week`, and `self_service_key = 1`; the unique key `(enrollment_id, self_service_key)` makes "one per learner" a database guarantee, so a double click or two devices cannot grant two; (b) moves `lms_progress.due_at` for every unfinished item of that week; (c) sets `lms_enrollments.self_extension_used_at`; (d) writes the audit log; (e) notifies the learner with the new date and the FAQ `ka-extended-meaning` explainer.
3. **How many days:** the cohort setting `self_extension_days` (default **4**), counted from the later of the current due date and now, so a learner who is already overdue still gets the full period. It never goes past **Sunday 23:59 of Week 7** (the capstone deadline), and if fewer than one day would remain the button explains that and offers the request form instead.
4. **What it covers:** Khan items, expert-session quizzes and other items of Weeks 1 to `self_extension_last_week` (default 6), only for released weeks and only for unfinished items. The **capstone and graduation attendance are not extendable by the button**; they go through staff.
5. **What the Program Lead does:** nothing at the time. The LMS keeps one batched, low-priority task, **Update due dates in Khan (N learners)**, on Fridays with the learner list and a link to the class assignments page. It is optional and cosmetic: scores come from what learners complete in Khan, whatever due date Khan shows (FAQ `ka-extended-meaning`), so skipping it never harms a learner.

**Further requests (SOP §12.2):**

6. A learner who has used her extension uses **Need more time?** on a week or item. The form first shows the track-aware catch-up guidance, then asks which course, how many days and why.
7. The Program Lead approves or declines in one click (or picks different days) inside the 48-hour SLA. Approval writes the new `due_at`, notifies the learner and adds the Khan-update task.
8. When **three or more learners** in a cohort-track used the button or asked for the same week, the queue suggests a **cohort-wide extension** instead (SOP §12.2.4), which moves the due date for everyone and sends one announcement. Several early uses are also a signal that the week is over-loaded; the Today page shows it with the week's core hours.
9. Staff can **grant a learner another self-service extension** from her profile (inserts a `staff` row; the original stays on the record).
10. Extensions, self-service ones included, are counted on the score sheet so scores are read in context. Every self-service use is visible on the cohort board ("has extension" filter), but none appears in the approval queue, so the Program Lead's extension workload drops to the exceptions.

### 8.4 Time budget

| Task | Before (manual) | With the LMS |
| --- | --- | --- |
| Khan assignments per cohort | Per-item assignments every week, per learner re-assignment for extensions | ~15–20 min per track once (unit missions; Python lessons as items); stretch units are not assigned; extensions: none at the time, one optional Friday batch |
| Weekly release (LMS + Telegram + email) | ~45 min | 0 (automatic), ~5 min check |
| Thursday nudges | ~30 min | ~10 min |
| Friday quiz + Khan into score sheet | ~60 min | ~20 min (4 CSV uploads); quizzes automatic |
| Answering repeated questions | Hours (FAQ questions recur every cohort) | Reduced by in-context answers; remaining questions arrive tagged |
| Scheduling catch-ups | Back-and-forth on Telegram | ~10 min per session |
| Certificates | Design per learner | Review drafts, ~15 min per cohort |

Target: a running cohort needs no more than about 4–5 hours of the Program Lead's 12-hour weekly limit, leaving the rest for learner contact.

---

## 9. Cohort chat (replaces the Telegram group)

### 9.1 Channels per cohort

| Channel | Who posts | Purpose |
| --- | --- | --- |
| #announcements | Staff only; learners react | Weekly releases, schedule changes, catch-ups. Pinned items surface on the dashboard. |
| #general | Everyone in the cohort | Cohort community. |
| #<track> | Learners of that track + staff | Track-specific discussion (only when a cohort runs several tracks). |
| #help | Everyone | Questions; staff mark **Answered** and can **Promote to FAQ**. |
| Direct messages | Learner ↔ staff only | Private matters (extensions, personal situations). **No learner-to-learner DMs** (safeguarding, §15). |
| #staff | Staff only | Coordination per cohort. |

### 9.2 Features

Text with links and @mentions; image and PDF attachments (5 MB, stored outside the docroot, served through an authorised endpoint); replies; pins; unread markers; edit within 15 minutes; staff delete with reason; **Report** on every message; staff mute (24 h / 7 days); daily digest email of unread mentions and announcements; announcements also emailed immediately. Message rate limit: 10 per minute per user.

### 9.3 Leaving Telegram

* At the cutover cohort, the welcome email and onboarding point only to the LMS chat.
* For the cohort before cutover, a pinned final message in its Telegram group links to the LMS.
* Because learners lose Telegram push notifications, email (immediate for announcements and staff DMs, daily digest otherwise) and the installable PWA badge replace them. Web Push is a later enhancement (§20, Phase 5).
* Retention: chat becomes read-only when the cohort closes and is deleted 90 days later, except reported messages under review.

---

## 10. Catch-up sessions

**Decided 5 Dec 2026:** "bi-monthly" means **every 2 weeks**. The cohort settings are `catchup_interval_days` (default 14), `catchup_first_week` (default 2) and `catchup_last_week` (default 6). With the default Monday start, planned sessions target the **end of Week 2, Week 4 and Week 6** (Saturday 12, 26 and 40 days after the start). Week 8 is graduation, so no catch-up is planned there (it can be added by hand). The Week 6 session lines up with the catch-up week and the second interim standings. A session is for the whole cohort by default; the Program Lead can split one per track.

1. **Education Lead availability.** The Education Lead keeps recurring weekly windows and one-off blocks in the LMS (`lms_host_availability`).
2. **Plan.** When a cohort is created, the planned catch-ups (every 2 weeks, from the first-week setting up to the last-week setting) are created and appear on the Program Lead's Today page two weeks ahead. Moving the interval or the first week re-plans the sessions that are not yet scheduled.
3. **Poll (optional).** The Program Lead picks 3–5 slots inside the Education Lead's availability; learners vote yes/maybe/no for 48 hours; the LMS shows a heat map of coverage by track. She can skip polling and pick a slot directly.
4. **Confirm.** She sets the time and pastes the Google Meet link (or a standing link from settings). The LMS posts to #announcements, emails learners and the Education Lead with an `.ics` invite (updates bump `SEQUENCE`), and adds the session to everyone's dashboard.
5. **Questions in advance.** Learners submit and upvote questions on the catch-up page; the Education Lead sees them as the agenda. Repeated questions feed the FAQ loop.
6. **Reminders** 24 hours and 1 hour before (email + in-app).
7. **After.** The Program Lead marks attendance and posts the recording link and notes; the recording appears on the catch-up page (FAQ `session-recordings`).

---

## 11. Assessment, capstone, graduation, certificates

### 11.1 Quizzes

Native quizzes replace Google Forms: one per expert session (SOP §8.3), single/multiple choice auto-marked, optional short answers marked by staff. The quiz opens after 80% of the video is watched and is due with its week. Existing Google Form questions are imported once from a CSV template. **Quiz %** = mean of the learner's quiz scores over quizzes due so far (missing after the due date = 0).

### 11.2 Score runs

`Compute standings` produces a run in the SOP §9.2 column order: Name, Email, Cohort/track, Quiz score, Quiz %, Khan score, Khan % relative to top, Average, Rank, Recommendation letter, Notes, plus extensions count. Final = (Quiz % + Khan % relative) ÷ 2. Ties share a rank.

* **Interim runs** (default end of Week 3 and Week 6) are published to learners as their own row and rank only (SOP §11.1).
* The **final run** is computed after the last Khan import in Week 8 and must be **approved by the Education Lead** (SOP §3). Approved runs are immutable; corrections create a new run with a reason.
* Export to CSV and Google Sheets-compatible format, named for the cohort, for the archive (SOP §10.4).

### 11.3 Recommendation letters (on request)

**Decided 5 Dec 2026:** a letter can be requested **any time it is needed** (a university or scholarship application, now or years later). Issuing letters right away at graduation is not required, and no threshold blocks a cohort from starting. `lms_cohorts.rec_letter_guidance_json` holds only an optional note shown to learners (for example "usually offered to the top 3"); it decides nothing.

1. **Request.** The learner opens **My progress → Request a letter** (also available to alumni after the cohort closes, from their dashboard) and gives the purpose, who it is addressed to and when it is needed. Staff can also create a request on a learner's behalf. A row goes into `lms_recommendation_requests` and the Education Lead gets a task on the Today page (due by the "needed by" date).
2. **Draft.** The Education Lead (or the Program Lead drafting for her) opens the request next to the learner's record: final rank, scores, quiz participation, extensions used, capstone title and mentor feedback, with a letter template that fills those in. The draft is saved in `draft_md`.
3. **Approve.** Only the Education Lead approves (SOP §3). The LMS renders a PDF on the Ethioware letterhead (artwork supplied later, same asset flow as certificates), notifies the learner, and the learner downloads it from **My progress**. A request can also be **declined** with a reason shown to the learner in plain words.
4. **Record.** Every request, draft, approval and decline is in the audit log and in the learner's profile, so the Education Lead sees earlier letters and eligibility judgements consistently. Letters that mention a rank use the approved final run only.

### 11.4 Certificates, generated automatically at the end of every cohort

**Design of record:** the certificates issued for the Jun 22 – Aug 08, 2026 cohort (`LB0408261`, `MB0408261`, `EB0408261–3`, `SEB0408261–4`). Their wording, code format and layout are captured in `db/seed/certificate_templates.json`.

**Wording** was corrected on 5 Dec 2026 and is now a template with tokens (full text in `certificate_templates.json`; the list of fixes is in its `wording_changes`). The English and French texts no longer say "anecdotal training"; Engineering no longer mentions AP® Physics (it lists AP® Calculus AB, Introduction to Python, Electrical Engineering and Robotics); Software refers to software engineering professionals and to AP® Computer Science Principles, Python and Web Development; Law's typos are fixed; the French is gender-neutral (it addresses "la personne titulaire du certificat"); and the number of weeks is computed from the printed dates (`{{weeks_en}}`, `{{weeks_fr}}`). A native French speaker should read the four French paragraphs once before the first issue.

**What is on each certificate:** `TID: <code>` in the top band; the Ethioware logo and "BOARD-LED CSO"; CERTIFICATE OF COMPLETION; AWARDED TO; the learner's name in navy script between two ornament dividers; the track-specific English text (left) and French text (right) with the cohort's training dates; the seal with the Education Lead's signature; a QR code to `https://ethioware.org/<code>` with the URL printed underneath; "from MDs / Engineers / Software Engineers / Lawyers at" with the track's affiliation logos; footer "DEPARTMENT OF EDUCATION · ETHIOWARE EDTECH INITIATIVE" and doe@ethioware.org.

**Code format** (unchanged from every certificate already issued): track prefix + issue date as **DDMMYY** + sequence. `EB0107251` = Engineering, 1 Jul 2025, #1; `SEB0408264` = Software Engineering, 4 Aug 2026, #4. Sequences restart per prefix and date and are assigned in final-rank order. **The issue date in the code is the day the Education Lead approves the batch and is never earlier than the printed training end date** (the cohort that ended 8 Aug 2026 had codes dated 4 Aug).

**Automatic pipeline:**

| When | What happens | Who acts |
| --- | --- | --- |
| Week 6 | Learners confirm the spelling of their name for the certificate (`certificate_name`) and acknowledge that the name, programme and dates appear on the public verification page; unconfirmed names default to the profile name and are flagged. | Learner |
| Week 8, graduation | Program Lead marks graduation attendance; capstone status is already known. | Program Lead |
| Final score run approved | **The `render_certificates` job runs automatically**: for every learner who is enrolled, submitted a capstone and attended graduation, it assigns the code, fills the track template with the cohort dates (start = Week 1 Monday, end = Saturday of Week 7 by default, e.g. Jun 22 → Aug 08) and the computed week count, draws the **QR code**, renders the WebP (2000×1414, same as today) and an A4 landscape PDF, stores their SHA-256 hashes, and keeps them as **drafts**. The verification page does **not** reveal a draft: until the Education Lead issues the certificate the code reads as unknown, so nothing about an unapproved certificate is public. | System |
| Same day | Today page task: **Review N draft certificates**: a contact sheet of all drafts for spot-checking names; any draft can be regenerated after a name fix. | Program Lead |
| Review done | **Approve and issue** (one click for the whole cohort). | Education Lead |
| On issue | The issue date is set to that day (never before the training end), the verification page switches to **Valid**, certificates go live at `https://ethioware.org/<code>`, each learner receives an email with the PDF and WebP attached and a link, the certificate appears on their dashboard, and their enrolment is marked **completed** (so LMS completion finally equals certificates issued, the Company Profile's goal). | System |
| Daily until issued | Reminder to the Education Lead if drafts are waiting; SOP §13 target is issue within 5 working days of graduation. | System |

Learners who did not meet the requirements get no draft; they appear in a separate list with the reason (missing capstone, absent from graduation) so the Education Lead can make exceptions deliberately.

If the Education Lead later wants no approval step, a cohort setting `certificates_auto_issue_after_hours` can issue drafts automatically after a set delay unless held; it is off by default because SOP §3 gives final approval to the Education Lead.

**Renderer (`app/lib/certificates.php`):**

* Canvas 2000×1414 (the issued size). Layers: paper texture, corner bands, logo, dividers, seal-with-signature, logo strip (per track), all uploaded once from the source design (Canva) in Staff → Certificates. The signature artwork is stored outside the docroot and never served on its own.
* Text with GD TrueType: Playfair Display (title, body, "from … at"), Poppins Bold (TID, badge, footer), and the script face used for names (confirm the exact font from the Canva source). Body paragraphs are fully justified by a word-wrap routine using `imagettfbbox`; if a paragraph would overflow its box (long cohort dates, French length), the font steps down from 33 px to a 26 px floor. Long names shrink from 120 px to 72 px to fit.
* **QR code generated by the platform**: the vendored encoder (error correction M, quiet zone 2 modules) draws the modules in the issued blue straight into the image (GD rectangles) and into the PDF as vector squares (FPDF `Rect`), so it is sharp at any print size and no QR image is ever uploaded or stored. It encodes `https://ethioware.org/<code>`, the short, stable URL that survives a future change of LMS host. `GET /verify/{code}.png` returns the QR alone for staff who need it on a slide.
* PDF: the rendered image placed on an A4 landscape page with FPDF, plus document metadata (title, code).
* Output stored with its SHA-256 (`render_sha256`, `pdf_sha256`) so a re-render that changes anything is visible.
* **Artwork (to be supplied by the Education Lead):** background paper, corner bands, logo, ornament divider, seal with signature, four affiliation strips, and the script and serif fonts. Until they arrive the renderer draws plain placeholders (flat colours, a text seal) so the whole pipeline, QR and verification can be built and tested first; uploading the artwork in Staff → Certificates changes nothing else. Placeholders are watermarked "SAMPLE" and the issue step refuses to publish a certificate rendered with placeholders.
* Acceptance test once the artwork is in: render a sample with the supplied data and overlay it on the supplied design at 50%; text boxes must align within a few pixels.

**QR code and verification page: automatic, no per-certificate files.**

* **One dynamic page.** `GET /verify/{code}` on the LMS is rendered on demand from `lms_certificates`. It shows the name, programme, training dates, issue date, a **Valid / Revoked (with date)** badge (any other code, including unissued drafts, is simply "not found"), and the certificate image. It states what is not shown (no scores, rank or contact details). It is `noindex`, rate-limited, and the only page allowed in a frame. It also offers **Check a PDF**: the visitor drops the PDF they were given and the browser computes its SHA-256 locally (nothing is uploaded) and compares it with `pdf_sha256`. A revocation or a name correction is therefore live immediately, with no files to regenerate or redeploy.
* **Short public URL.** The printed URL and the QR stay `https://ethioware.org/<code>`. Two ways to connect it, the first being the default:
  1. **Fallback redirect on the main site (default).** One rewrite goes in the main `.htaccess` after the existing certificate rules, so existing static pages in `certificates/` keep working and every other code goes to the LMS:

     ```apache
     # LMS-issued certificates: no static page exists, so verify on the LMS
     RewriteCond %{DOCUMENT_ROOT}/certificates/$1.html !-f
     RewriteRule ^((?:MB|EB|SEB|LB)[0-9]{7,})/?$ https://lms.ethioware.org/verify/$1 [R=302,L,NC]
     ```

     The exact condition is adjusted to however the existing static rules locate their files; the CI job `cert-routes` (`ci/htaccess-route-check.py`) gains cases for an LMS-style code (redirects), an existing static code (still served), and a malformed code (404).
  2. **Static export (only if the redirect is unwanted).** Because both sites live in one cPanel account, the `export_verify_pages` job could write a small `<code>.html` into the main site's `certificates/` folder, with that path added to `.deployignore` so a site deploy never deletes it. Not the default: it duplicates data, and a revoked certificate would stay "valid" until the file is rewritten.
* **Older certificates.** Pages already in `certificates/` need no work. Optionally a one-off CSV (code, name, track, dates) loads them into `lms_certificates` as `legacy_import` so they get the same page and a revoke switch.
* **Privacy.** Codes are guessable (prefix + date + sequence), so the page reveals only what is printed on the certificate itself; learners acknowledge this in Week 6; lookups are counted (`verify_count`) without storing visitor data; repeated misses from one address are rate-limited.

**Items for the Education Lead to confirm before the first automatic issue** (also in §23): the four French paragraphs read by a native speaker; whether "AP®" stays on the certificate; the artwork and fonts.

### 11.5 Capstone and graduation

* **Capstone page** (opens Week 7): title, summary, slides (PDF/PPTX ≤ 20 MB, or a Google Slides/Canva link), checkbox "My slides and presentation are in English". Due Sunday of Week 7. Staff can leave feedback.
* **Graduation page:** date and time, link, running order (generated from submitted capstones), requirements, and the recording afterwards. Attendance is marked by the Program Lead during or after the event and feeds certificate eligibility.
* After graduation: the Trustpilot review request is sent individually within 48 hours (SOP §9.6.5) as an email from the LMS outbox, and high achievers are flagged for the internship pathway.

---

## 12. Operations: payment, enrolment, deferral

* **Payment intake.** Phase 1 imports the Pre-Training Payment Form responses (CSV export of the Google Sheet) into `lms_payments`, one row per learner (SOP §15 #4; rows with two names are split on import and flagged). Later, `ethioware.org/pay` can post directly.
* **Verification queue** for Operations: match the transaction reference, record amount and currency, discount with approver, then **Verify**. The 48-hour SLA timer is visible.
* **HARD RULE in code:** an enrolment row requires a verified payment (`payment_id` NOT NULL, checked status); a cohort cannot move past Week 1 with unverified rows (SOP §4).
* **Enrol** creates the invitation email ("Your place in the Feb 2027 Cohort, Medicine Basics") with the sign-in link; the welcome pack and FAQ are generated per cohort.
* **Deferral** (once, SOP §12.1) moves the enrolment to the next cohort without a new payment.
* **Withdrawal** never deletes a learner mid-cohort (SOP §12.4).

---

## 13. Notifications and email

| Event | In-app | Email |
| --- | :-: | --- |
| Invitation, welcome pack | | Immediate |
| Week released (Monday) | ✓ | Immediate, with week PDF |
| Due in 48 hours (Friday) for unfinished items | ✓ | Immediate |
| Extension decided | ✓ | Immediate |
| Catch-up scheduled / changed / reminder | ✓ | Immediate with `.ics`; 24 h and 1 h reminders |
| Announcement | ✓ | Immediate |
| Mentions, DMs from staff | ✓ | DM immediate; mentions in daily digest |
| Interim standings published | ✓ | Immediate |
| Certificate issued | ✓ | Immediate with attachments |
| Staff: SLA breaches, failed jobs, drafts awaiting approval | ✓ | Daily summary |

All email goes through `lms_email_outbox` with retries and a `dedupe_key`, so a cron rerun never double-sends.

---

## 14. Data model

The full schema is `lms/db/schema.sql`. Main groups:

* **People:** `lms_users`, `lms_staff_roles`, `lms_sessions`.
* **Curriculum:** `lms_tracks`, `lms_curriculum_versions`, `lms_curriculum_items`, `lms_week_themes`, `lms_expert_sessions`, `lms_quizzes`, `lms_quiz_questions`.
* **Cohorts:** `lms_cohorts`, `lms_cohort_tracks` (Khan class per cohort-track), `lms_cohort_weeks`, `lms_payments`, `lms_enrollments`.
* **Progress:** `lms_progress`, `lms_quiz_attempts`, `lms_activity_days`.
* **Khan:** `lms_ka_imports`, `lms_ka_column_map`, `lms_ka_snapshots`.
* **Extensions:** `lms_extension_requests` (self-service and requested; unique `(enrollment_id, self_service_key)` enforces one self-service extension per learner), `lms_cohort_extensions`.
* **Outcomes:** `lms_capstones`, `lms_files`, `lms_score_runs`, `lms_score_rows`, `lms_certificate_templates`, `lms_certificates` (including legacy imports and verification counters), `lms_recommendation_requests`.
* **Chat:** `lms_channels`, `lms_channel_members`, `lms_messages`, `lms_message_reports`.
* **Catch-ups:** `lms_host_availability`, `lms_catchups`, `lms_catchup_slots`, `lms_catchup_votes`, `lms_catchup_questions`, `lms_catchup_attendance`.
* **Help:** `lms_faq_entries`, `lms_faq_events`, `lms_help_requests`, `lms_help_replies`.
* **Platform:** `lms_notifications`, `lms_email_outbox`, `lms_staff_tasks`, `lms_job_runs`, `lms_audit_log`, `lms_rate_limits`, `lms_settings`.

All times are stored in UTC and shown in Africa/Addis_Ababa. Seeds are loaded by `php lms/cron/run.php seed --file=…` (idempotent upserts by slug or path).

---

## 15. Routes

**Public:** `/`, `/courses/{track}`, `/help`, `/help/{slug}`, `/verify/{code}`, `/verify/{code}.png` (QR only), `/signin`, `/privacy` (links to ethioware.org/privacy).

**Learner:** `/onboarding`, `/dashboard`, `/week/{n}`, `/khan`, `/experts`, `/experts/{id}`, `/quiz/{id}`, `/progress`, `/progress/letters` (request and download recommendation letters), `/capstone`, `/graduation`, `/certificate`, `/chat`, `/chat/{channel}`, `/catchups`, `/catchups/{id}`, `/help/ask`, `/help/requests/{id}`, `/notifications`, `/settings`.

**Program Lead / Education Lead:** `/lead` (Today), `/lead/cohorts`, `/lead/cohorts/{id}` (board), `/lead/cohorts/{id}/roster`, `/lead/cohorts/{id}/khan` (setup sheet), `/lead/cohorts/{id}/khan/import`, `/lead/extensions`, `/lead/help`, `/lead/chat/reports`, `/lead/catchups`, `/lead/catchups/{id}`, `/lead/availability` (Education Lead), `/lead/scores`, `/lead/scores/{run}`, `/lead/certificates`, `/lead/letters` (recommendation-letter queue), `/lead/faq`.

**Staff:** `/staff/login`, `/staff/payments`, `/staff/enrol`, `/staff/curriculum`, `/staff/certificates/templates`, `/staff/users`, `/staff/settings`, `/staff/analytics`, `/staff/audit`.

**JSON API** (session + CSRF): `/api/chat/poll`, `/api/chat/send`, `/api/chat/read`, `/api/progress/video`, `/api/quiz/submit`, `/api/faq/event`, `/api/notifications`, `/api/catchups/vote`, `/api/extension/self` (the one-time button; POST, CSRF, idempotent).

---

## 16. Scheduled jobs (`cron/run.php`, every 5 minutes)

| Job | Cadence | Does |
| --- | --- | --- |
| `release_weeks` | every run | §6.3 |
| `send_email` | every run | Sends up to 50 outbox messages, exponential back-off |
| `catchup_reminders` | every run | 24 h / 1 h reminders |
| `due_soon` | Fri 09:00 EAT | 48-hour reminders for unfinished items |
| `staff_tasks` | hourly | Generates the Today list from the SOP rhythm and live data |
| `engagement` | nightly 02:00 EAT | Rolls up activity; flags 2- and 4-week inactivity |
| `poll_close` | every run | Closes catch-up polls, notifies the Program Lead |
| `render_certificates` | every run when a final run is approved | §11.4 (renders drafts with QR; verification pages need no job) |
| `khan_due_date_batch` | Fri 08:00 EAT | One task listing learners who used a self-service extension this week (§8.3) |
| `digest` | daily 18:00 EAT | Chat and notification digests |
| `cleanup` | nightly | Expired sessions, rate limits, chat retention, orphaned files |

Each job records `(job, run_key)` in `lms_job_runs`, so a missed or doubled cron run is caught up exactly once.

---

## 17. Security, privacy and safeguarding

* **Learner data is confidential** (promotion letter; SOP §11.1). Payment rows (with the payer's name) are visible to Operations and the Education Lead only. Learners see only their own score row.
* **Minors.** Programme pages say learners are 18+, but the SOP and Company Profile describe learners aged 15–18. The LMS is built as if some learners are minors: no learner-to-learner DMs, staff can read every channel, reporting on every message, and parents are contacted only through the SOP §12.4 escalation.
* Prepared statements only; output escaping in templates; CSRF on every POST; `__Host-` cookies; strict CSP (self + Clerk + YouTube); `X-Frame-Options: DENY` except `/verify/{code}`; rate limits on sign-in, chat, help requests and uploads (reusing the `request_limits` pattern).
* Uploads: MIME sniffing, size caps, random ids, stored outside the docroot, served only after an authorisation check, with `Content-Disposition: attachment` for non-images.
* Secrets only in `lms.ethioware.org/config.php` (gitignored pattern already covers `config.php`); CI secret checks apply to `lms/`.
* Backups: nightly `mysqldump` of the LMS database and storage directory to the private backup location described in `docs/DEPLOY.md`; quarterly restore test.
* Audit log for every staff write, score change, certificate issue or revoke, and role grant.

---

## 18. Repository integration, CI and deployment

* **`.deployignore`:** add `/lms/` so the main site's rsync never publishes LMS code into `public_html` (done with this plan).
* **CI job `lms`** in `.github/workflows/ci.yml`: `php -l` on `lms/`, unit tests (`php lms/tests/run.php`) for the CSV parser, matcher, scoring, calendar maths (EAT week boundaries, cross-year cohorts), certificate code sequencing and text justification, permission checks; schema applied to the MariaDB service; JSON seed validation; Clerk-library drift check against `api/lib/clerk.php`.
* **Deploy job `deploy-lms`** (after all jobs pass, on `master`): rsync `lms/public/` → `LMS_DOCROOT` and `lms/app/` + `lms/cron/` + `lms/db/` → `LMS_APP_ROOT` (the deploy also writes `app-root.php` in the docroot so `index.php` can find the app; migrations and seeds read `db/` from there), using new secrets `LMS_DOCROOT`, `LMS_APP_ROOT` alongside the existing SSH secrets. Migrations are applied by an operator, as for the journal (DEPLOY.md §6).
* **cPanel:** create the subdomain `lms.ethioware.org` with document root `lms.ethioware.org/public`, AutoSSL, PHP 8.1+ with `gd` (FreeType + WebP), `pdo_mysql`, `mbstring`, `openssl`, `curl`, `fileinfo`; database and user; cron line `*/5 * * * * /path/to/php /home/ACCOUNT/lms.ethioware.org/cron/run.php run`. Staging at `lms-staging.ethioware.org` with its own database and Clerk development keys.
* **Clerk:** add `https://lms.ethioware.org` (and staging) to allowed origins / authorised parties on both instances.

---

## 19. Migration from Jiret and cutover

1. **Content:** export expert-session video files from Jiret (or locate the originals), upload them unlisted to the Ethioware YouTube channel, and record ids and durations in `lms_expert_sessions`. Recreate each quiz from its Google Form.
2. **History:** keep a one-off snapshot of Jiret analytics (verified accounts, hours, logins, completions) in `lms_settings` for KPI continuity; past certificates stay as static pages on ethioware.org.
3. **Pilot:** run the first cohort that starts after Phase 4 on the new LMS, with Jiret kept read-only for that cohort as a fallback.
4. **Switch links:** ethioware.org navigation, welcome pack, chatbot knowledge (`20-enrollment.md`, `90-faq.md`), and the course links on the homepage point to `lms.ethioware.org`. Update the SOP (§2, §7.1, §11) and Appendix A references from Telegram/Jiret to the LMS.
5. **Retire** the pre-training courses on Jiret after the pilot cohort graduates.

---

## 20. Delivery phases

Assumes one full-time developer with the Program Lead available for reviews. Dates start Monday 7 Dec 2026.

| Phase | Dates | Scope | Done when |
| --- | --- | --- | --- |
| **0. Foundations** | 7–13 Dec | Subdomain, staging, DB, schema, config, router, layout, Clerk sign-in for learners and staff, roles, audit, CI and deploy jobs, seeds loaded | A staff member and a test learner can sign in on staging; CI deploys to staging |
| **1. Learner core and Jiret parity** | 14–27 Dec | Public home and course pages; payments import and verification; cohorts and calendar; enrolment and invitations; onboarding; dashboard; week pages; expert library; quizzes with watch-gating; weekly release job; email outbox | A test cohort can be created, learners invited, Week 1 released automatically, a video watched and a quiz scored |
| **2. Khan Academy and the Program Lead console** | 28 Dec – 10 Jan | Khan panel and page; setup sheet; CSV import, matching and preview; Khan score (core items only); weekly-hours check in the cohort builder; self-service extension button and the request flow with cohort-wide suggestion; Today page; cohort board; nudges; help inbox | A real Khan CSV from a staging class imports with all learners matched and the Khan % matches a hand calculation |
| **3. Chat and catch-ups** | 11–24 Jan | Channels, polling transport, moderation, attachments, digests; fortnightly catch-up planning, availability, polls, `.ics`, reminders, questions, attendance, recordings; notifications | 30 simulated users chat without errors on the shared host; a catch-up is scheduled end to end with calendar invites received |
| **4. Outcomes, FAQ and launch readiness** | 25 Jan – 7 Feb | Capstone; graduation; score runs, interim publishing, approval; recommendation-letter requests; **certificate renderer with automatic QR and the dynamic verification page**; the `.htaccess` fallback and its CI case; FAQ placements and feedback loop; Help centre; analytics; low-data mode and offline week; accessibility pass; migration of expert sessions and quizzes; full staging rehearsal of a compressed cohort | The rehearsal cohort goes from invitation to issued certificates without manual spreadsheet work; a sample certificate rendered with the supplied artwork overlays the design; scanning its QR code opens the correct verification page |
| **Pilot** | First cohort starting on or after Mon 8 Feb 2027 | Live use with Jiret read-only as fallback | Pilot graduates; certificates issued within 5 working days |
| **5. After the pilot** | — | Web Push notifications; direct posting from `/pay`; Amharic interface strings; Research Scholars if wanted | — |

---

## 21. Testing

* **Unit tests** with synthetic fixtures (no learner data in Git): CSV parsing against a fixture with the verified Khan format (tabs, `--`, wide rows); name matching; Khan score and relative %; quiz %; ranking with ties; EAT week boundaries and cross-year cohorts; extension and cohort-wide logic, including **one self-service extension per learner under concurrent requests** (the second insert must fail), the Week 7 cap, overdue learners, and capstone exclusion; fortnightly catch-up planning; core-hours-per-week totals against the cap; certificate code sequencing (prefix + DDMMYY + seq), **issue date never before the training end**, week-count words, date tokens in English and French, justification and shrink-to-fit; QR round trip (decode the rendered QR and compare with the URL); verification page states (valid, revoked, unknown, draft-not-revealed).
* **Integration tests** on MariaDB in CI: release idempotency, outbox de-duplication, the payment hard rule, permission matrix.
* **Visual check** of certificates against the supplied artwork, plus a phone scan of a printed sample QR.
* **Load check** of chat polling on the real shared host (staging) with 30–50 simulated clients.
* **Accessibility:** keyboard paths for every learner task, contrast, screen-reader labels; mobile at 360 px width.
* **Rehearsal:** a compressed cohort (one "week" per day) on staging with staff playing learners, run before the pilot.

---

## 22. Risks

| Risk | Mitigation |
| --- | --- |
| Khan changes the CSV format or wizard (its redesign is still rolling out) | Parser keyed on header patterns with clear errors; setup sheet text editable in admin; the import preview prevents bad writes. |
| Learners use a different name on Khan | Onboarding records the Khan name; one-time matching is remembered; fresh class per cohort keeps the list short. |
| Learners miss notifications without Telegram | Email for every important event, dashboard banners, PWA badge; measure open rates in the pilot and add Web Push or an SMS gateway if needed. |
| Shared hosting process limits under chat load | Adaptive polling, lightweight endpoint, 204 responses; documented fallback to a hosted pub/sub. |
| Certificate artwork arrives late | The pipeline is built against placeholders; the issue step refuses to publish placeholder renders; artwork is a drop-in upload. |
| Learners use the self-service extension early and run out | The button explains it is a single use, the dashboard shows the status, and FAQ `fallen-behind` points to Week 6 catch-up first; staff can grant another. |
| Several self-service extensions cluster on one week | The Today page flags the week and suggests a cohort-wide extension or moving a unit (hours are visible in the builder). |
| Khan hours for Python, Electrical Engineering, Software and Law are placeholders | Program Lead confirms them in Khan's wizard before the first cohort; they are editable per cohort and only drive the warning, not scoring. |
| Scope creep before the pilot | Phase 5 list holds everything not needed to run and graduate one cohort. |

---

## 23. Decisions and inputs needed

**Decided on 5 Dec 2026:** recommendation letters on request (§11.3); catch-ups every 2 weeks (§10); Week 6 is catch-up for every track and weeks are rebalanced (§1.3); one self-service extension per learner (§8.3); certificate wording corrected (§11.4); QR and verification page generated automatically (§11.4); artwork to be supplied.

| # | Decision or input | Owner | Needed by |
| --- | --- | --- | --- |
| 1 | Approve the rebalanced curriculum (v2026-12.1): moved units, core vs stretch choices (especially Software's JavaScript and SQL as stretch, Engineering's four EE topics as stretch) and update the syllabus document to match | Education Lead | Phase 1 |
| 2 | Confirm Khan's estimated hours for the placeholder items (Python, Electrical Engineering, robotics, Software, Law) in the wizard, and verify the two Medicine stretch paths (*Heredity*, *Acids and bases*) | Program Lead | Phase 2 |
| 3 | Confirm self-service extension defaults: 4 days, from Week 2 to Week 6 ("after Week 1" decision, 6 Dec 2026), capstone excluded | Education Lead | Phase 2 |
| 4 | Confirm `mapping_assumed` Khan items (Device security, cyber attacks, Light guitar) | Education Lead | Phase 2 |
| 5 | Fresh Khan class per cohort-track (recommended) or keep reusing the four classes | Program Lead | Phase 2 |
| 6 | Read the four French certificate paragraphs (native speaker); keep or drop "AP®" on certificates | Education Lead | Phase 4 |
| 7 | **Certificate artwork and fonts** (background, bands, logo, dividers, seal with signature, four affiliation strips, script font; plus letterhead for recommendation letters) | Education Lead / Brand Lead | Phase 4 (placeholders until then) |
| 8 | Expert-session source videos and Google Form quiz contents | Education Lead / Data-Tech | Phase 1 |
| 9 | Sending mailbox (Google Workspace relay or cPanel) and DNS records | Data-Tech | Phase 1 |
| 10 | Whether Khan quizzes are formally required (SOP §15 #10); the LMS currently counts them as part of unit progress | Education Lead | Phase 2 |
| 11 | Optional: load pre-LMS certificates (code, name, track, dates) as legacy imports so they share the verification page | Education Lead | Phase 4 |
| 12 | Update the Program Lead's duties text and the SOP (Telegram/Jiret → LMS; fortnightly catch-ups; self-service extension; letters on request) after the pilot | Education Lead / HR | After pilot |

---

## Appendix A. Khan Academy courses used

| Track | Khan courses |
| --- | --- |
| All (Week 1) | Internet safety (`/college-careers-more/internet-safety`) |
| Medicine | AP®/College Biology (`/science/ap-biology`), AP®/College Chemistry (`/science/ap-chemistry-beta`) |
| Engineering | AP®/College Calculus AB (`/math/ap-calculus-ab`), Intro to computer science – Python (`/computing/intro-to-python-fundamentals`; individual lessons only), Electrical engineering (`/science/electrical-engineering`; Robotics lessons) |
| Software Engineering | AP® Computer Science Principles (`/computing/ap-computer-science-principles`), Hour of Code (`/computing/hour-of-code`), Intro to computer science – Python, Computer programming – JavaScript and the web (`/computing/computer-programming`) |
| Law | AP® US Government & Politics (`/humanities/ap-us-government-and-politics`) |

Unit- and lesson-level paths per week are in `db/seed/curriculum.json`.

## Appendix B. Khan Academy teacher-dashboard routine (for the Program Lead's runbook)

1. **Reset week:** create the new classes (one per track), named "<Mon YYYY> · <Track>"; enter each class code and id in LMS → Cohort → Tracks.
2. **Week 0:** share join links (automatic in onboarding); when learners have joined, open the LMS setup sheet and assign each Khan course's **core** units in the wizard (Course → Unit missions/Individual items → Order → Due dates → Review → select this cohort's students → Assign); Python is assigned as individual lessons because Khan disables Unit missions for it; do not assign stretch items; tick each course in the LMS.
3. **Every Friday:** Reports → Assignments → Download CSV (cohort due-date range) → upload in LMS → review preview → Apply.
4. **Extensions:** the first extension per learner is self-service and needs nothing from you at the time. Optionally, on Friday tick the batched task after editing those learners' due dates in Khan (Assignments → Actions → edit due date for that student); skipping it does not affect scores. For approved further extensions the same task is created per request.
5. **Week 8:** final CSV import, then compute the final score run.

## Appendix: Phase 3 build notes (chat and catch-ups)

* Channels per cohort: announcements (staff post only), general, help, staff; a channel per track only when the cohort has more than one. Each learner has one private direct channel with the team (created on first use). There are no learner-to-learner DMs.
* Learners are shown as "Firstname L."; staff show full names. 2000 characters per message, 10 messages per minute, authors edit or delete for 15 minutes, staff deletions need a reason and are audit-logged. Mutes (24 h or 7 days) cover group channels only; the line to the team stays open. A closed cohort is read-only.
* @mentions notify in the app only, and only when the first name is unique in the cohort. Operations staff are not in chat.
* Announcements email every learner of the cohort; a staff reply in a direct channel emails that learner.
* Catch-up states: planned, polling, scheduled, held, cancelled. A poll offers 3 to 5 times for 48 hours. Scheduling needs an https meeting link, a future time and host availability (or an explicit override). Moving a session raises the calendar SEQUENCE so calendars update rather than duplicate.
* Deferred: chat attachments, Promote to FAQ from #help, daily digest, 90-day chat retention, .ics as an email attachment. The outgoing email sender is still outstanding, so email notifications are queued in the outbox only.

## Appendix: Phase 4 as built

- **Extension default:** one self-service extension of 4 days, available for Weeks 2 to 6 (Week 1 is settling in, the capstone week is excluded). All three numbers are per-cohort settings.
- **Capstone and graduation:** learners submit in Week 7; the Program Lead marks attendance and leaves feedback. A certificate needs a capstone, attendance and a rank in the approved final run, unless the Education Lead records an exception.
- **Scores:** (quiz % + Khan % of the track's top scorer) / 2, ranked inside each track, ties share a rank. Final runs are approved by the Education Lead and then immutable.
- **Certificates:** prepare drafts, approve (Education Lead), draw in batches (cron every 5 minutes), issue. Codes are assigned in final rank order at approval. Placeholder renders can never be issued. The QR code encodes `https://ethioware.org/<code>`.
- **Letters:** Program Lead drafts, Education Lead approves; rank and score are quoted only from the approved final run.
- **Artwork and fonts:** copy to `storage/certificate-assets/` (and `fonts/`) on the server. An upload screen is deferred.
- **Deferred:** outgoing email sender, quizzes and expert library, PWA, chat attachments, "Promote to FAQ", daily digest, 90-day chat retention.

## Appendix: remaining phases as built (8 December 2026)

- Built since the Phase 4 notes: outgoing email (SMTP) with the digest and reminders, expert sessions and quizzes, chat attachments, "Promote to FAQ" (from the help inbox, not from chat), help inbox, learner Khan, graduation, notification and settings pages, staff console, cohort board and nudges, artwork upload and earlier-certificate import, optional browser notifications and payment-form sync.
- Not built: Amharic strings, Research Scholars, offline week pages. Not done: a dedicated accessibility pass, the chat load check on the real host, and the staging rehearsal.
- Deployment steps and open decisions: [`DEPLOY.md`](DEPLOY.md). The Phase 3 and 4 "deferred" lists above are superseded by this appendix.
