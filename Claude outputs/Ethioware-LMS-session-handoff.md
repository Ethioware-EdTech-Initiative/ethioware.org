# Ethioware LMS: session handoff (export of the conversation so far)

Paste this into a new session so work can continue. Written Tue 2026-12-08. Status: Phases 1 to 4 are built and tested. Nothing is committed to git.

## 1. What the project is

Anteneh (Education Lead / founder, Ethioware EdTech Initiative) asked for an LMS for the Pre-training courses at **lms.ethioware.org** on cPanel shared hosting.

- Code on the user's computer: `/Users/anteneh/Documents/Repos/ethioware.org/lms/`
- Working copy in the container (may not exist in a new session): `/mnt/user-data/outputs/lms/`
- Plan document: `lms/docs/IMPLEMENTATION_PLAN.md`; the README lists what is built

Original requirements:
- Mirror the Jiret workflow.
- Embed and auto-assign weekly Khan Academy courses.
- Address the FAQs by design, shown where learners would ask them.
- Make the Program Lead's (Rediet M) job easy.
- Cohort chat and catch-up scheduling inside the platform.
- Auto-generated certificates after each course ends, from the 9 supplied images.

## 2. Decisions the user made

- Khan = auto-release in the LMS plus CSV import.
- The LMS replaces Jiret and Telegram for pre-training.
- Sign-in reuses the ethioware.org Clerk accounts.
- Recommendation letters can be requested any time (not issued automatically at the end).
- "Bi-monthly" means every 2 weeks.
- Workload is rebalanced; other cohorts have less rigour or a lighter path.
- One self-service deadline extension per student, no need to contact staff. **Latest instruction (Sun 2026-12-06): default is "after week 1" with a duration of 4 days.** I read this as available in Weeks 2 to 6 (Week 1 is settling in, the capstone week is excluded). All three numbers are per-cohort settings. **The user has not yet confirmed this reading.**
- Certificate wording corrected; QR code and verification page generated automatically. Artwork to be supplied later.

## 3. Technical summary

- **Stack:** plain PHP 8.1+ (container 8.3), no Composer, namespace `Lms\`, autoloader maps `Lms\Foo` to `app/{lib,controllers,jobs}/Foo.php`. PDO with DB-agnostic SQL (`Db::upsert/insertIgnore/tx`). MariaDB in production; tests run on in-memory SQLite via `SqliteSchema::convert()`.
- **Tests:** `php tests/run.php [filter]`. Current result: **864 passed, 0 failed**.
- **Time:** DB stores UTC; programme time is Africa/Addis_Ababa (UTC+3). A cohort has 8 weeks; Week 7 is the capstone (`Calendar::CURRICULUM_WEEKS=7`, `COHORT_WEEKS=8`).
- **Auth and routing:** guards `public | user | learner | staff:role,...`; roles program_lead, education_lead, operations, admin. CSRF field `_csrf`. Strict CSP (no inline JS/CSS; scripts in `public/assets/*.js`, included from views). `safeReturn()` allows local paths only.
- **Extensions:** `self_extension_days=4`, `self_extension_first_week=2`, `self_extension_last_week=6`. FAQ token `{{self_extension_weeks}}`.
- **QR:** custom encoder `Qr::matrix/svg` (versions 1 to 10, ECC M), verified with OpenCV. QR content is `https://ethioware.org/<code>`.
- **Certificate code:** prefix (MB/EB/SEB/LB) + DDMMYY + sequence, sequence assigned in final-rank order at approval. Issue date is the approval day in EAT, never before the training end (Saturday of Week 7).
- **Certificate pipeline:** `prepare()` makes drafts (provisional codes, invisible to /verify). `approveBatch()` (Education Lead/admin only) refuses if artwork is missing or drafts were drawn with placeholders. `renderPending($limit)` draws files; an approved certificate with a real-artwork render becomes `issued`, the enrolment `completed`, and the learner is notified. Files are in `storage/certificates/<code>.webp|.pdf` with hashes stored. Cron job `certificates` draws 10 per run.
- **Eligibility:** capstone submitted + `graduation_attended=1` + a rank in the approved final run, unless the Education Lead records an exception.
- **Scores:** average = (quiz % + Khan % relative to the track's top scorer) / 2; if one part is missing the other is used alone with a note. Ranks per track; ties share a rank. Final runs approved by Education Lead only, immutable afterwards. Learners see only their own row.
- **Letters:** Program Lead can draft, Education Lead approves or declines; rank and score are quoted only from the approved final run; PDF via `Pdf::letter`.
- **Artwork/fonts:** go in `storage/certificate-assets/` on the server (fonts in `fonts/`: PlayfairDisplay-Bold/Regular/Italic and a script face). Required names come from `Certificates::requiredAssets()`: paper-texture.png, corner-bands.png, ethioware-logo.png, ornament-divider.png, seal-with-signature.png, affiliations-<track>.png. Bundled fallback fonts (DejaVu Serif, Poppins) are in `app/assets/fonts/`.
- **Deploy layout:** `lms/public` is the docroot; `lms/app`, `lms/cron`, `lms/db` go to `LMS_APP_ROOT`; cron is `*/5 * * * * php cron/run.php run`. Config keys `LMS_STORAGE`, `LMS_CERT_ASSETS`.

## 4. What is built (by phase)

1. Foundations, Clerk sign-in, cohorts and payments (no seat without a verified payment), weekly release, learner dashboard, FAQ placements, help centre.
2. Khan CSV import with preview and name matching, Program Lead "Today" list, extensions queue.
3. Cohort chat (channels, direct line to the team, mutes, reports, unread badges) and catch-up scheduling (availability, 48-hour polls, RSVP, .ics download, reminders, recordings).
4. Capstone, graduation attendance and feedback, score runs, certificates (renderer, QR, PDF, public verify page with picture, QR PNG and in-browser PDF check, withdrawal, exceptions), recommendation-letter drafting and approval, staff Certificates screen, learner progress/certificate/capstone pages, `certificates` cron job. Phase 4 HTTP tests are in `tests/cases/CertificateHttpTest.php`.

All files were copied to the device on 2026-12-06.

## 5. Not built / deferred

- Outgoing email sender (the outbox is only queued; .ics and certificate PDFs are download links).
- Artwork upload screen (files are copied to the server by hand).
- Quizzes and expert-video library; PWA; chat attachments; "Promote to FAQ"; daily digest; 90-day chat retention.

## 6. Not verified

- Views have been exercised through HTTP tests only, never in a real browser.
- No real artwork, real fonts, MariaDB, or Clerk were available in the container.
- The extension reading (Weeks 2 to 6, 4 days) is an assumption.

## 7. Open questions for the user

1. Confirm the extension reading: Weeks 2 to 6, 4 days.
2. Approve the rebalanced curriculum.
3. Confirm the placeholder Khan hours; verify two Medicine stretch paths.
4. Keep "AP®" on certificates? Native French review of the four French paragraphs.
5. Supply artwork and fonts (Playfair Display, a script face).
6. Set GitHub secrets `LMS_DOCROOT` and `LMS_APP_ROOT` for deploy; make the `lms-mariadb` CI job blocking.

## 8. Suggested next steps

- Real-browser pass through every new screen once artwork and fonts are in place.
- Build the outgoing email sender (queue is already filled).
- Artwork upload screen for staff.
- Commit to git and set up the deploy.

## 9. How the conversation went (user messages, in order)

1. Attached the syllabus, company profile, FAQ and Program Lead contract; asked for a detailed implementation plan for the LMS (Jiret workflow, Khan Academy embedding and auto-assignment, FAQs by design, easy Program Lead job, chat and catch-ups, a code folder).
2. Answered setup questions (see section 2).
3. "I've khanacademy admin dashboard opened use that and continue the planning", then "I've signedin to my acc, check it and continue your task".
4. Sent the 9 certificate images: "ensure it's auto generated after every course ends."
5. Revised decisions (letters on request, bi-monthly = 2 weeks, lighter paths, one self-extension, corrected certificate wording, auto QR and verify page, artwork later).
6. "start implementing it", "continue", "yes, continue building and testing each phase".
7. "continue to phase 4 and extention default is after week 1 with a duration of 4 days."
8. "export this chat conversation in md so I can continue in a new session" (this file).

## 10. Prompt to start the new session

> I'm continuing work on the Ethioware LMS in `/Users/anteneh/Documents/Repos/ethioware.org/lms/`. Read `README.md` and `docs/IMPLEMENTATION_PLAN.md` (see the "Phase 4 as built" appendix), run `php tests/run.php` to confirm 864 passing, then continue with: [your next task]. The extension default is 4 days for Weeks 2 to 6 (still to be confirmed by me).
