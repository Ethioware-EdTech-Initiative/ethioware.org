-- lms.ethioware.org: initial schema (migration 0001).
-- Target: MariaDB 10.11+ / MySQL 8+, InnoDB, utf8mb4. Use a dedicated database and user for the LMS.
-- Conventions: every DATETIME is stored in UTC; the app renders Africa/Addis_Ababa.
-- Identities are keyed by (issuer, subject) from Clerk, as in db/journal.sql:
--   learners use the public Clerk instance; staff use the restricted staff instance.
-- No production identities, class codes or learner data belong in this file.

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------------
-- 1. People and access
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS lms_users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  issuer VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  subject VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  kind ENUM('learner','staff') NOT NULL DEFAULT 'learner',
  email VARCHAR(190) NOT NULL DEFAULT '',
  phone VARCHAR(40) NOT NULL DEFAULT '',
  full_name VARCHAR(150) NOT NULL DEFAULT '',
  display_name VARCHAR(80) NOT NULL DEFAULT '',
  avatar_url VARCHAR(500) NOT NULL DEFAULT '',
  low_data_mode TINYINT(1) NOT NULL DEFAULT 0,
  email_digest ENUM('instant','daily','off') NOT NULL DEFAULT 'daily',
  last_seen_at DATETIME NULL,
  deleted_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY identity_key (issuer, subject),
  KEY by_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Staff roles. A role is granted to an exact staff identity; nothing is inferred from email.
-- program_lead: SOP "Program Coordinator" duties + KA import + certificate preparation + catch-up scheduling.
-- education_lead: approves scores, certificates, recommendation letters; hosts catch-ups.
-- operations: payment verification, enrolment, certificate issuance.
-- admin: Data/Technology Lead; settings, curriculum, imports, users.
CREATE TABLE IF NOT EXISTS lms_staff_roles (
  user_id BIGINT UNSIGNED NOT NULL,
  role ENUM('program_lead','education_lead','operations','admin') NOT NULL,
  granted_by BIGINT UNSIGNED NULL,
  granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, role),
  FOREIGN KEY (user_id) REFERENCES lms_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_sessions (
  id CHAR(64) CHARACTER SET ascii PRIMARY KEY,          -- sha256 of the random cookie value
  user_id BIGINT UNSIGNED NOT NULL,
  csrf CHAR(64) CHARACTER SET ascii NOT NULL,
  ip_hash CHAR(64) CHARACTER SET ascii NOT NULL DEFAULT '',
  user_agent VARCHAR(255) NOT NULL DEFAULT '',
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY by_user (user_id), KEY expiry (expires_at),
  FOREIGN KEY (user_id) REFERENCES lms_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 2. Curriculum (versioned; a running cohort is pinned to one version)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS lms_tracks (
  id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug VARCHAR(40) NOT NULL UNIQUE,                     -- medicine | engineering | software | law
  title VARCHAR(120) NOT NULL,
  focus VARCHAR(200) NOT NULL DEFAULT '',
  cert_prefix VARCHAR(6) NOT NULL,                      -- MB | EB | SEB | LB (existing certificate scheme, codes like MB0408261)
  summary TEXT NULL,
  description_md MEDIUMTEXT NULL,                       -- course page body (Jiret parity)
  requirements_md TEXT NULL,
  audience_md TEXT NULL,
  intro_video_id VARCHAR(32) NOT NULL DEFAULT '',       -- YouTube id
  cover_image VARCHAR(255) NOT NULL DEFAULT '',
  level_label VARCHAR(40) NOT NULL DEFAULT 'Beginners',
  language_label VARCHAR(40) NOT NULL DEFAULT 'English',
  ka_class_code VARCHAR(20) NOT NULL DEFAULT '',        -- Khan class share code, set in admin (not in Git)
  ka_class_id VARCHAR(20) NOT NULL DEFAULT '',          -- id in classroom.khanacademy.org/teacher/class/<id>
  is_published TINYINT(1) NOT NULL DEFAULT 0,
  sort_order SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_curriculum_versions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  label VARCHAR(40) NOT NULL UNIQUE,                    -- e.g. 2026-12
  notes TEXT NULL,
  approved_by BIGINT UNSIGNED NULL,                     -- Education Lead
  approved_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Expert-session recordings (Jiret "Expert Sessions" module, reused across cohorts).
CREATE TABLE IF NOT EXISTS lms_expert_sessions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  expert_name VARCHAR(120) NOT NULL,
  expert_role VARCHAR(200) NOT NULL DEFAULT '',
  title VARCHAR(200) NOT NULL,
  youtube_id VARCHAR(32) NOT NULL DEFAULT '',           -- unlisted video on the Ethioware channel
  duration_sec INT UNSIGNED NOT NULL DEFAULT 0,
  approx_mb_360p SMALLINT UNSIGNED NOT NULL DEFAULT 0,  -- shown to learners on metered data
  resources_md TEXT NULL,                               -- resources the expert recommends
  is_employability TINYINT(1) NOT NULL DEFAULT 0,       -- shared HR session, every track
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Native quizzes replace Google Forms. Exactly one quiz per expert session (SOP §8.3).
CREATE TABLE IF NOT EXISTS lms_quizzes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  expert_session_id INT UNSIGNED NULL UNIQUE,
  title VARCHAR(200) NOT NULL,
  max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 1,
  shuffle TINYINT(1) NOT NULL DEFAULT 1,
  pass_hint VARCHAR(200) NOT NULL DEFAULT '',
  FOREIGN KEY (expert_session_id) REFERENCES lms_expert_sessions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_quiz_questions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  quiz_id INT UNSIGNED NOT NULL,
  kind ENUM('single','multi','short') NOT NULL DEFAULT 'single',
  prompt TEXT NOT NULL,
  options_json JSON NULL,                               -- [{"id":"a","text":"..."}]
  answer_json JSON NULL,                                -- ["a"] ; short answers are staff-graded
  points DECIMAL(5,2) NOT NULL DEFAULT 1,
  sort_order SMALLINT NOT NULL DEFAULT 0,
  KEY by_quiz (quiz_id, sort_order),
  FOREIGN KEY (quiz_id) REFERENCES lms_quizzes(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One row per thing a learner does in a given track/week of a curriculum version.
CREATE TABLE IF NOT EXISTS lms_curriculum_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  version_id INT UNSIGNED NOT NULL,
  track_id SMALLINT UNSIGNED NOT NULL,
  week_no TINYINT UNSIGNED NOT NULL,                    -- 1..8
  kind ENUM('ka_unit','ka_lesson','expert_video','quiz','capstone','external','reading') NOT NULL,
  title VARCHAR(255) NOT NULL,
  subject VARCHAR(120) NOT NULL DEFAULT '',             -- "AP Biology", "Intro to CS - Python"
  ka_path VARCHAR(400) NOT NULL DEFAULT '',             -- path on www.khanacademy.org
  ka_assign_mode ENUM('unit_mission','items','none') NOT NULL DEFAULT 'none',
  ka_csv_titles JSON NULL,                              -- column titles this item produces in Khan's CSV, learned on first import
  lessons_json JSON NULL,                               -- lesson titles when ka_assign_mode='items' (Python units, the Internet Safety mapping), shown on the setup sheet
  expert_session_id INT UNSIGNED NULL,
  quiz_id INT UNSIGNED NULL,
  external_url VARCHAR(500) NOT NULL DEFAULT '',
  est_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  est_source ENUM('khan','estimate','manual') NOT NULL DEFAULT 'estimate', -- 'khan' = copied from Khan's "est. N hours" in the Create-assignment wizard
  counts_toward ENUM('ka','quiz','capstone','none') NOT NULL DEFAULT 'none',
  tier ENUM('core','stretch') NOT NULL DEFAULT 'core',  -- core = required and scored; stretch = optional enrichment, never scored, never blocks completion
  mapping_assumed TINYINT(1) NOT NULL DEFAULT 0,
  sort_order SMALLINT NOT NULL DEFAULT 0,
  KEY by_week (version_id, track_id, week_no, sort_order),
  FOREIGN KEY (version_id) REFERENCES lms_curriculum_versions(id),
  FOREIGN KEY (track_id) REFERENCES lms_tracks(id),
  FOREIGN KEY (expert_session_id) REFERENCES lms_expert_sessions(id),
  FOREIGN KEY (quiz_id) REFERENCES lms_quizzes(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_week_themes (
  version_id INT UNSIGNED NOT NULL,
  track_id SMALLINT UNSIGNED NOT NULL,
  week_no TINYINT UNSIGNED NOT NULL,
  theme VARCHAR(160) NOT NULL,
  is_catch_up TINYINT(1) NOT NULL DEFAULT 0,
  is_capstone TINYINT(1) NOT NULL DEFAULT 0,
  load_warning VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (version_id, track_id, week_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 3. Cohorts, payment and enrolment
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS lms_cohorts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(40) NOT NULL UNIQUE,                     -- month naming only (SOP §1.4): "Feb 2027 Cohort"
  version_id INT UNSIGNED NOT NULL,
  starts_on DATE NOT NULL,                              -- a Monday (Week 1)
  graduation_at DATETIME NULL,                          -- Week 8
  graduation_url VARCHAR(500) NOT NULL DEFAULT '',      -- meeting link or venue page
  graduation_recording_url VARCHAR(500) NOT NULL DEFAULT '',
  closed_at DATETIME NULL,                              -- starts the 90-day chat retention clock
  status ENUM('draft','enrolling','running','graduation','closed') NOT NULL DEFAULT 'draft',
  rec_letter_guidance_json JSON NULL,                   -- OPTIONAL guidance shown to learners, e.g. {"note":"Typically offered to the top 3 with a final score of 70+"}; letters are issued on request, never automatically (SOP §15 #5 stays an Education Lead judgement call)
  interim_standings_weeks VARCHAR(20) NOT NULL DEFAULT '3,6',
  catchup_interval_days TINYINT UNSIGNED NOT NULL DEFAULT 14,   -- "bi-monthly" = every 2 weeks
  catchup_first_week TINYINT UNSIGNED NOT NULL DEFAULT 2,       -- first session at the end of this week (Saturday)
  catchup_last_week TINYINT UNSIGNED NOT NULL DEFAULT 6,        -- no automatic sessions planned after this week (Week 8 is graduation)
  week_core_hours_cap DECIMAL(3,1) NOT NULL DEFAULT 8.0,        -- cohort builder warns when a week's core Khan hours exceed this
  self_extension_enabled TINYINT(1) NOT NULL DEFAULT 1,
  self_extension_days TINYINT UNSIGNED NOT NULL DEFAULT 4,      -- what the one-time "Give me more time" button adds
  self_extension_first_week TINYINT UNSIGNED NOT NULL DEFAULT 2, -- the button works from this week on (Week 1 is a settling-in week; 6 Dec 2026 decision)
  self_extension_last_week TINYINT UNSIGNED NOT NULL DEFAULT 6, -- ...up to this one; capstone (Week 7) goes through staff
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (version_id) REFERENCES lms_curriculum_versions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Which tracks run in a cohort, and the Khan class used for each (recommended: a fresh class per cohort-track,
-- named like "Feb 2027 · Medicine Basics", so rosters and CSV exports contain only this cohort).
CREATE TABLE IF NOT EXISTS lms_cohort_tracks (
  cohort_id INT UNSIGNED NOT NULL,
  track_id SMALLINT UNSIGNED NOT NULL,
  ka_class_code VARCHAR(20) NOT NULL DEFAULT '',        -- falls back to lms_tracks.ka_class_code when empty
  ka_class_id VARCHAR(20) NOT NULL DEFAULT '',
  ka_assign_strategy ENUM('all_at_start','weekly') NOT NULL DEFAULT 'all_at_start',
  ka_setup_done_at DATETIME NULL,
  PRIMARY KEY (cohort_id, track_id),
  FOREIGN KEY (cohort_id) REFERENCES lms_cohorts(id),
  FOREIGN KEY (track_id) REFERENCES lms_tracks(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Computed calendar per cohort/week. The release job flips released_at; due dates can be overridden cohort-wide.
CREATE TABLE IF NOT EXISTS lms_cohort_weeks (
  cohort_id INT UNSIGNED NOT NULL,
  week_no TINYINT UNSIGNED NOT NULL,
  opens_at DATETIME NOT NULL,                           -- Monday 00:00 EAT, stored UTC
  due_at DATETIME NOT NULL,                             -- Sunday 23:59 EAT, stored UTC
  released_at DATETIME NULL,
  ka_brief_done_at DATETIME NULL,                       -- Program Lead ticked "assigned in Khan"
  ka_brief_done_by BIGINT UNSIGNED NULL,
  PRIMARY KEY (cohort_id, week_no),
  FOREIGN KEY (cohort_id) REFERENCES lms_cohorts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Mirrors the Pre-Training Payment Form; one row = one learner (SOP §15 #4).
CREATE TABLE IF NOT EXISTS lms_payments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  source ENUM('payment_form_import','pay_page','manual') NOT NULL,
  source_row_hash CHAR(64) CHARACTER SET ascii NULL UNIQUE,
  learner_name VARCHAR(150) NOT NULL,
  learner_email VARCHAR(190) NOT NULL,
  telegram VARCHAR(100) NOT NULL DEFAULT '',            -- legacy contact only
  track_slugs VARCHAR(120) NOT NULL,                    -- "medicine" or "medicine,engineering"
  package_label VARCHAR(80) NOT NULL DEFAULT '',
  amount DECIMAL(10,2) NULL,
  currency CHAR(3) NOT NULL DEFAULT 'USD',
  transaction_ref VARCHAR(120) NOT NULL DEFAULT '',
  payer_name VARCHAR(150) NOT NULL DEFAULT '',          -- usually a parent; not shown outside Operations
  paid_together_with BIGINT UNSIGNED NULL,
  discount_pct TINYINT UNSIGNED NULL,
  discount_approved_by BIGINT UNSIGNED NULL,
  status ENUM('submitted','verified','unmatched','deferral','refunded') NOT NULL DEFAULT 'submitted',
  verified_by BIGINT UNSIGNED NULL,
  verified_at DATETIME NULL,
  notes VARCHAR(500) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY queue (status, created_at), KEY by_email (learner_email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_enrollments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cohort_id INT UNSIGNED NOT NULL,
  track_id SMALLINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NULL,                         -- null until the invited learner signs in
  invite_email VARCHAR(190) NOT NULL,
  invite_token_hash CHAR(64) CHARACTER SET ascii NULL,
  payment_id BIGINT UNSIGNED NOT NULL,                  -- HARD RULE: no enrolment without a verified payment
  status ENUM('invited','active','deferred','withdrawn','completed','not_completed') NOT NULL DEFAULT 'invited',
  ack_graduation_at DATETIME NULL,                      -- learner acknowledged: attendance mandatory, English-only
  certificate_name VARCHAR(150) NOT NULL DEFAULT '',    -- learner confirms spelling in Week 6
  certificate_name_confirmed_at DATETIME NULL,
  ka_joined_at DATETIME NULL,                           -- learner confirmed joining the Khan class
  ka_display_name VARCHAR(150) NOT NULL DEFAULT '',     -- exactly as shown in Khan's roster/CSV
  ka_login_email VARCHAR(190) NOT NULL DEFAULT '',
  onboarding_done_at DATETIME NULL,
  graduation_attended TINYINT(1) NULL,
  self_extension_used_at DATETIME NULL,                 -- set when the learner uses their one self-service extension (mirror of the unique row in lms_extension_requests)
  deferred_to_cohort_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY one_seat (cohort_id, track_id, invite_email),
  KEY by_user (user_id),
  FOREIGN KEY (cohort_id) REFERENCES lms_cohorts(id),
  FOREIGN KEY (track_id) REFERENCES lms_tracks(id),
  FOREIGN KEY (user_id) REFERENCES lms_users(id),
  FOREIGN KEY (payment_id) REFERENCES lms_payments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 4. Learner progress
-- ---------------------------------------------------------------------------
-- One row per enrolment per curriculum item, created when the week is released.
CREATE TABLE IF NOT EXISTS lms_progress (
  enrollment_id BIGINT UNSIGNED NOT NULL,
  item_id INT UNSIGNED NOT NULL,
  due_at DATETIME NOT NULL,                             -- personal due date (extensions write here)
  status ENUM('not_started','in_progress','completed') NOT NULL DEFAULT 'not_started',
  score_pct DECIMAL(5,2) NULL,                          -- quiz %, KA score/mission %, or null
  source ENUM('lms','ka_import','staff') NOT NULL DEFAULT 'lms',
  watch_pct TINYINT UNSIGNED NULL,                      -- expert videos (YouTube IFrame API)
  completed_at DATETIME NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (enrollment_id, item_id),
  KEY overdue (status, due_at),
  FOREIGN KEY (enrollment_id) REFERENCES lms_enrollments(id),
  FOREIGN KEY (item_id) REFERENCES lms_curriculum_items(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_quiz_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  quiz_id INT UNSIGNED NOT NULL,
  enrollment_id BIGINT UNSIGNED NOT NULL,
  answers_json JSON NOT NULL,
  score_pct DECIMAL(5,2) NULL,
  needs_review TINYINT(1) NOT NULL DEFAULT 0,
  submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY by_learner (enrollment_id, quiz_id),
  FOREIGN KEY (quiz_id) REFERENCES lms_quizzes(id),
  FOREIGN KEY (enrollment_id) REFERENCES lms_enrollments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Daily activity roll-up for SOP §8.4 engagement rules (twice a week; 2 and 4 inactive weeks).
CREATE TABLE IF NOT EXISTS lms_activity_days (
  user_id BIGINT UNSIGNED NOT NULL,
  day DATE NOT NULL,
  minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  page_views SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 5. Khan Academy CSV imports (Assignments report → Download CSV)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS lms_ka_imports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cohort_id INT UNSIGNED NOT NULL,
  track_id SMALLINT UNSIGNED NOT NULL,
  file_sha256 CHAR(64) CHARACTER SET ascii NOT NULL,
  uploaded_by BIGINT UNSIGNED NOT NULL,
  columns_total INT UNSIGNED NOT NULL,
  columns_matched INT UNSIGNED NOT NULL,
  students_total INT UNSIGNED NOT NULL,
  students_matched INT UNSIGNED NOT NULL,
  status ENUM('parsed','needs_matching','applied','discarded') NOT NULL DEFAULT 'parsed',
  summary_json JSON NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  applied_at DATETIME NULL,
  UNIQUE KEY same_file (cohort_id, track_id, file_sha256),
  FOREIGN KEY (cohort_id) REFERENCES lms_cohorts(id),
  FOREIGN KEY (track_id) REFERENCES lms_tracks(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Learned mapping from a Khan CSV column ("Unit Mission: Unit 2: ...", "Exercise: ...") to a curriculum item.
CREATE TABLE IF NOT EXISTS lms_ka_column_map (
  version_id INT UNSIGNED NOT NULL,
  track_id SMALLINT UNSIGNED NOT NULL,
  column_title VARCHAR(400) NOT NULL,
  week_no TINYINT UNSIGNED NULL,                        -- inferred from the column's due date
  item_id INT UNSIGNED NULL,                            -- set for Unit Missions (title match); null for item columns
  ignored TINYINT(1) NOT NULL DEFAULT 0,                -- deliberately excluded from scoring
  PRIMARY KEY (version_id, track_id, column_title(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Snapshot per learner per import: the CSV "Percent completed" plus our computed KA score.
CREATE TABLE IF NOT EXISTS lms_ka_snapshots (
  import_id INT UNSIGNED NOT NULL,
  enrollment_id BIGINT UNSIGNED NOT NULL,
  ka_percent_completed DECIMAL(5,2) NULL,
  ka_score DECIMAL(6,2) NOT NULL,
  items_completed SMALLINT UNSIGNED NOT NULL,
  items_assigned SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY (import_id, enrollment_id),
  FOREIGN KEY (import_id) REFERENCES lms_ka_imports(id),
  FOREIGN KEY (enrollment_id) REFERENCES lms_enrollments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 6. Extensions (SOP §12.2)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS lms_extension_requests (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  enrollment_id BIGINT UNSIGNED NOT NULL,
  scope ENUM('item','week') NOT NULL,
  item_id INT UNSIGNED NULL,
  week_no TINYINT UNSIGNED NULL,
  days_requested TINYINT UNSIGNED NOT NULL,
  reason VARCHAR(600) NOT NULL DEFAULT '',
  status ENUM('pending','approved','declined','superseded') NOT NULL DEFAULT 'pending',
  source ENUM('learner_request','self_service','staff') NOT NULL DEFAULT 'learner_request',
                                                        -- self_service rows are inserted already 'approved' with decided_by NULL
  self_service_key TINYINT NULL,                        -- 1 on a self-service row, NULL otherwise; the UNIQUE key below makes "one per student" a database guarantee (race-safe)
  decided_by BIGINT UNSIGNED NULL,
  decided_at DATETIME NULL,
  new_due_at DATETIME NULL,
  ka_reassigned_at DATETIME NULL,                       -- Program Lead changed the due date in Khan too
  cohort_wide_extension_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY queue (status, created_at),
  UNIQUE KEY one_self_service (enrollment_id, self_service_key),
  FOREIGN KEY (enrollment_id) REFERENCES lms_enrollments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_cohort_extensions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cohort_id INT UNSIGNED NOT NULL,
  track_id SMALLINT UNSIGNED NULL,
  week_no TINYINT UNSIGNED NOT NULL,
  new_due_at DATETIME NOT NULL,
  reason VARCHAR(300) NOT NULL DEFAULT '',
  decided_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (cohort_id) REFERENCES lms_cohorts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 7. Capstone, scoring, certificates
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS lms_capstones (
  enrollment_id BIGINT UNSIGNED PRIMARY KEY,
  title VARCHAR(200) NOT NULL,
  summary TEXT NULL,
  slides_file_id CHAR(32) CHARACTER SET ascii NULL,
  slides_url VARCHAR(500) NOT NULL DEFAULT '',
  english_confirmed TINYINT(1) NOT NULL DEFAULT 0,
  submitted_at DATETIME NULL,
  reviewed_by BIGINT UNSIGNED NULL,
  feedback TEXT NULL,
  FOREIGN KEY (enrollment_id) REFERENCES lms_enrollments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_files (
  id CHAR(32) CHARACTER SET ascii PRIMARY KEY,
  owner_user_id BIGINT UNSIGNED NOT NULL,
  purpose ENUM('capstone','chat','certificate','import') NOT NULL,
  filename VARCHAR(150) NOT NULL,
  mime VARCHAR(100) NOT NULL,
  bytes BIGINT UNSIGNED NOT NULL,
  sha256 CHAR(64) CHARACTER SET ascii NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  removed_at DATETIME NULL,
  KEY owner (owner_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A score run is a computed score sheet. Interim runs are published to learners (own row only);
-- the final run must be approved by the Education Lead (SOP §3: "must not delegate final grade approval").
CREATE TABLE IF NOT EXISTS lms_score_runs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cohort_id INT UNSIGNED NOT NULL,
  kind ENUM('interim','final') NOT NULL,
  ka_import_ids VARCHAR(200) NOT NULL DEFAULT '',
  computed_by BIGINT UNSIGNED NOT NULL,
  computed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  approved_by BIGINT UNSIGNED NULL,
  approved_at DATETIME NULL,
  published_at DATETIME NULL,
  FOREIGN KEY (cohort_id) REFERENCES lms_cohorts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Columns follow SOP §9.2 so the CSV export matches the standard score sheet.
CREATE TABLE IF NOT EXISTS lms_score_rows (
  run_id INT UNSIGNED NOT NULL,
  enrollment_id BIGINT UNSIGNED NOT NULL,
  quiz_score DECIMAL(6,2) NULL,
  quiz_pct DECIMAL(5,2) NULL,
  ka_score DECIMAL(6,2) NULL,
  ka_rel_pct DECIMAL(5,2) NULL,                         -- relative to the cohort's top KA scorer
  final_avg DECIMAL(5,2) NULL,
  rank_no SMALLINT UNSIGNED NULL,
  rec_letter TINYINT(1) NULL,
  extensions_count TINYINT UNSIGNED NOT NULL DEFAULT 0, -- read the score in context (SOP §12.2.3)
  notes VARCHAR(500) NOT NULL DEFAULT '',
  PRIMARY KEY (run_id, enrollment_id),
  FOREIGN KEY (run_id) REFERENCES lms_score_runs(id),
  FOREIGN KEY (enrollment_id) REFERENCES lms_enrollments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Quiz results come in as entered or imported by staff (quizzes themselves are a later phase; today they are Google Forms, SOP §8.3).
CREATE TABLE IF NOT EXISTS lms_quiz_scores (
  enrollment_id BIGINT UNSIGNED PRIMARY KEY,
  quiz_score DECIMAL(6,2) NULL,
  quiz_pct DECIMAL(5,2) NOT NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (enrollment_id) REFERENCES lms_enrollments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Certificate design per track (see db/seed/certificate_templates.json and plan §11.4).
CREATE TABLE IF NOT EXISTS lms_certificate_templates (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  track_id SMALLINT UNSIGNED NOT NULL,
  version VARCHAR(20) NOT NULL,                         -- bump when wording or artwork changes
  body_en TEXT NOT NULL,                                -- tokens: {{weeks_en}} {{start_en}} {{end_en}}
  body_fr TEXT NOT NULL,                                -- tokens: {{weeks_fr}} {{start_fr}} {{end_fr}}
  from_label VARCHAR(60) NOT NULL,                      -- "MDs" | "Engineers" | "Software Engineers" | "Lawyers"
  logo_strip_file_id CHAR(32) CHARACTER SET ascii NULL, -- affiliations artwork from Brand
  layout_json JSON NOT NULL,                            -- boxes, fonts, sizes on the 2000x1414 canvas
  approved_by BIGINT UNSIGNED NULL,
  approved_at DATETIME NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY one_version (track_id, version),
  FOREIGN KEY (track_id) REFERENCES lms_tracks(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Code format matches every certificate already issued: TRACK PREFIX + issue date DDMMYY + sequence,
-- e.g. EB0107251 (1 Jul 2025, #1), LB0408261 (4 Aug 2026, #1), SEB0408264 (4 Aug 2026, #4).
-- The public URL stays https://ethioware.org/<code> (printed under the QR code).
CREATE TABLE IF NOT EXISTS lms_certificates (
  code VARCHAR(20) CHARACTER SET ascii PRIMARY KEY,
  source ENUM('lms','legacy_import') NOT NULL DEFAULT 'lms', -- legacy_import = certificates issued before the LMS, loaded from a CSV so /verify/<code> covers them too
  track_id SMALLINT UNSIGNED NOT NULL,
  enrollment_id BIGINT UNSIGNED NULL UNIQUE,            -- null for legacy imports
  template_id INT UNSIGNED NULL,                        -- null for legacy imports
  name_on_certificate VARCHAR(150) NOT NULL,            -- confirmed by the learner in Week 6
  training_start DATE NOT NULL,                         -- cohort Week 1 Monday
  training_end DATE NOT NULL,                           -- default: Saturday of Week 7
  issued_on DATE NOT NULL,                              -- the DDMMYY in the code
  seq SMALLINT UNSIGNED NOT NULL,                       -- per prefix + issue date, assigned in rank order
  status ENUM('draft','approved','issued','revoked') NOT NULL DEFAULT 'draft',
  -- the rendered files live in storage/certificates/<code>.webp (2000x1414, same as current certificates) and <code>.pdf (A4 landscape)
  used_placeholders TINYINT(1) NOT NULL DEFAULT 0,      -- rendered while artwork was missing: such a certificate can never be issued
  render_warnings VARCHAR(200) NOT NULL DEFAULT '',     -- e.g. text that did not fit its box
  render_sha256 CHAR(64) CHARACTER SET ascii NULL,      -- SHA-256 of the WebP
  pdf_sha256 CHAR(64) CHARACTER SET ascii NULL,         -- SHA-256 of the PDF; the verify page can compare an uploaded PDF against it in the browser
  verify_count INT UNSIGNED NOT NULL DEFAULT 0,         -- how many times /verify/<code> was opened (no visitor data stored)
  last_verified_at DATETIME NULL,
  generated_at DATETIME NULL,
  approved_by BIGINT UNSIGNED NULL,                     -- Education Lead
  approved_at DATETIME NULL,
  issued_at DATETIME NULL,                              -- emailed + published
  revoked_at DATETIME NULL,
  revoke_reason VARCHAR(200) NOT NULL DEFAULT '',
  KEY by_status (status, issued_on),
  FOREIGN KEY (track_id) REFERENCES lms_tracks(id),
  FOREIGN KEY (enrollment_id) REFERENCES lms_enrollments(id),
  FOREIGN KEY (template_id) REFERENCES lms_certificate_templates(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A deliberate exception by the Education Lead: a learner who misses a requirement (for example graduation) but still receives a certificate.
CREATE TABLE IF NOT EXISTS lms_certificate_exceptions (
  enrollment_id BIGINT UNSIGNED PRIMARY KEY,
  reason VARCHAR(300) NOT NULL,
  granted_by BIGINT UNSIGNED NOT NULL,
  granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (enrollment_id) REFERENCES lms_enrollments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Recommendation letters are requested whenever a learner needs one (university or scholarship applications, years later);
-- nothing is issued automatically at graduation. The Education Lead drafts from a template (rank, score, capstone title)
-- and approves; only approved letters can be downloaded.
CREATE TABLE IF NOT EXISTS lms_recommendation_requests (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  enrollment_id BIGINT UNSIGNED NOT NULL,
  requested_by BIGINT UNSIGNED NOT NULL,                -- lms_users.id (the learner, or staff on their behalf)
  purpose VARCHAR(200) NOT NULL,                        -- "BSc Medicine, Addis Ababa University"
  addressee VARCHAR(200) NOT NULL DEFAULT '',           -- "Admissions Committee" or a named person
  needed_by DATE NULL,
  notes VARCHAR(600) NOT NULL DEFAULT '',
  status ENUM('requested','drafting','approved','declined') NOT NULL DEFAULT 'requested',
  declined_reason VARCHAR(300) NOT NULL DEFAULT '',     -- shown to the learner, in plain words
  draft_md MEDIUMTEXT NULL,
  drafted_by BIGINT UNSIGNED NULL,
  approved_by BIGINT UNSIGNED NULL,                     -- Education Lead only
  approved_at DATETIME NULL,
  pdf_file_id CHAR(32) CHARACTER SET ascii NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY queue (status, needed_by),
  KEY by_enrollment (enrollment_id),
  FOREIGN KEY (enrollment_id) REFERENCES lms_enrollments(id),
  FOREIGN KEY (requested_by) REFERENCES lms_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 8. Cohort chat (replaces the Telegram group)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS lms_channels (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cohort_id INT UNSIGNED NULL,
  track_id SMALLINT UNSIGNED NULL,
  kind ENUM('announcements','general','track','help','staff','direct') NOT NULL,
  title VARCHAR(80) NOT NULL,
  learners_can_post TINYINT(1) NOT NULL DEFAULT 1,
  archived_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY by_cohort (cohort_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_channel_members (
  channel_id INT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  last_read_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  muted_until DATETIME NULL,                            -- moderation mute
  notify ENUM('all','mentions','none') NOT NULL DEFAULT 'mentions',
  PRIMARY KEY (channel_id, user_id),
  KEY by_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  channel_id INT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  body TEXT NOT NULL,
  reply_to_id BIGINT UNSIGNED NULL,
  file_id CHAR(32) CHARACTER SET ascii NULL,
  is_pinned TINYINT(1) NOT NULL DEFAULT 0,
  answered_at DATETIME NULL,                            -- #help questions marked answered
  faq_entry_id INT UNSIGNED NULL,                       -- answered by / promoted to an FAQ entry
  edited_at DATETIME NULL,
  deleted_at DATETIME NULL,
  deleted_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY poll (channel_id, id),
  KEY by_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_message_reports (
  message_id BIGINT UNSIGNED NOT NULL,
  reporter_id BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(200) NOT NULL DEFAULT '',
  resolved_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (message_id, reporter_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 9. Catch-up sessions (Program Lead schedules; Education Lead hosts)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS lms_host_availability (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,                     -- Education Lead
  weekday TINYINT UNSIGNED NULL,                        -- 1=Mon..7=Sun for recurring windows
  on_date DATE NULL,                                    -- or a one-off window
  start_time TIME NOT NULL,                             -- EAT
  end_time TIME NOT NULL,
  is_blocked TINYINT(1) NOT NULL DEFAULT 0,
  KEY by_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_catchups (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cohort_id INT UNSIGNED NOT NULL,
  track_id SMALLINT UNSIGNED NULL,                      -- null = whole cohort
  title VARCHAR(160) NOT NULL,
  target_week TINYINT UNSIGNED NOT NULL,
  status ENUM('planned','polling','scheduled','held','cancelled') NOT NULL DEFAULT 'planned',
  starts_at DATETIME NULL,
  duration_min SMALLINT UNSIGNED NOT NULL DEFAULT 60,
  host_user_id BIGINT UNSIGNED NULL,
  meeting_url VARCHAR(500) NOT NULL DEFAULT '',
  agenda_md TEXT NULL,
  recording_url VARCHAR(500) NOT NULL DEFAULT '',
  notes_md TEXT NULL,
  poll_closes_at DATETIME NULL,
  scheduled_by BIGINT UNSIGNED NULL,
  ics_uid VARCHAR(120) CHARACTER SET ascii NOT NULL DEFAULT '',
  ics_sequence SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY by_cohort (cohort_id, status),
  FOREIGN KEY (cohort_id) REFERENCES lms_cohorts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_catchup_slots (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  catchup_id INT UNSIGNED NOT NULL,
  starts_at DATETIME NOT NULL,
  FOREIGN KEY (catchup_id) REFERENCES lms_catchups(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_catchup_votes (
  slot_id INT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  answer ENUM('yes','maybe','no') NOT NULL,
  PRIMARY KEY (slot_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_catchup_questions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  catchup_id INT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  body VARCHAR(600) NOT NULL,
  upvotes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  answered TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY by_catchup (catchup_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_catchup_question_votes (
  question_id INT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (question_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_catchup_attendance (
  catchup_id INT UNSIGNED NOT NULL,
  enrollment_id BIGINT UNSIGNED NOT NULL,
  rsvp ENUM('going','not_going') NULL,
  attended TINYINT(1) NULL,
  PRIMARY KEY (catchup_id, enrollment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 10. FAQ and help (SOP Appendix A placed in context)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS lms_faq_entries (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug VARCHAR(80) NOT NULL UNIQUE,
  bucket ENUM('deadlines','khan_academy','assessment','capstone_graduation','access','learning') NOT NULL,
  question VARCHAR(255) NOT NULL,
  answer_md TEXT NOT NULL,                              -- may use {{tokens}} filled per cohort/learner
  placements VARCHAR(400) NOT NULL DEFAULT '',          -- comma list of UI slots, see docs/IMPLEMENTATION_PLAN.md §7
  sop_ref VARCHAR(160) NOT NULL DEFAULT '',
  is_published TINYINT(1) NOT NULL DEFAULT 1,
  edited_by BIGINT UNSIGNED NULL,                       -- set when staff edit the entry in the LMS; re-seeding then leaves it alone
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Views, "this answered my question", and "still need help" clicks feed the SOP rule
-- "update Appendix A whenever a new question is asked twice".
CREATE TABLE IF NOT EXISTS lms_faq_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  faq_entry_id INT UNSIGNED NULL,
  user_id BIGINT UNSIGNED NULL,
  cohort_id INT UNSIGNED NULL,
  placement VARCHAR(60) NOT NULL,
  event ENUM('view','helpful','not_helpful','asked') NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY by_entry (faq_entry_id, event)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Private question to the Program Lead (replaces Telegram DMs). SLA 48h weekdays (SOP §13).
CREATE TABLE IF NOT EXISTS lms_help_requests (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  enrollment_id BIGINT UNSIGNED NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  topic ENUM('deadlines','khan_academy','assessment','capstone_graduation','access','payment','other') NOT NULL,
  context_placement VARCHAR(60) NOT NULL DEFAULT '',
  body TEXT NOT NULL,
  status ENUM('open','answered','closed') NOT NULL DEFAULT 'open',
  assigned_to BIGINT UNSIGNED NULL,
  first_response_at DATETIME NULL,
  faq_entry_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY queue (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_help_replies (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  request_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  body TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY by_request (request_id),
  FOREIGN KEY (request_id) REFERENCES lms_help_requests(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 11. Notifications, tasks, jobs, audit
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS lms_notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  kind VARCHAR(40) NOT NULL,                            -- week_released, due_soon, extension_decided, catchup_scheduled, ...
  title VARCHAR(200) NOT NULL,
  body VARCHAR(600) NOT NULL DEFAULT '',
  url VARCHAR(300) NOT NULL DEFAULT '',
  read_at DATETIME NULL,
  emailed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY inbox (user_id, read_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_email_outbox (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  to_email VARCHAR(190) NOT NULL,
  subject VARCHAR(200) NOT NULL,
  body_html MEDIUMTEXT NOT NULL,
  body_text MEDIUMTEXT NOT NULL,
  ics MEDIUMTEXT NULL,
  attachments TEXT NULL,                                -- JSON [{"sub":"certificates","name":"X.pdf","as":"certificate.pdf","type":"application/pdf"}], files under storage/
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  dedupe_key VARCHAR(120) CHARACTER SET ascii NULL UNIQUE,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at DATETIME NULL,
  last_error VARCHAR(200) NULL,
  KEY due (sent_at, next_attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Generated to-dos for the Program Lead's "Today" page (from the SOP weekly rhythm and live data).
CREATE TABLE IF NOT EXISTS lms_staff_tasks (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cohort_id INT UNSIGNED NULL,
  role ENUM('program_lead','education_lead','operations','admin') NOT NULL,
  kind VARCHAR(40) NOT NULL,                            -- ka_brief, ka_import, nudge_inactive, extension_queue, standings, certificates, ...
  title VARCHAR(200) NOT NULL,
  url VARCHAR(300) NOT NULL DEFAULT '',
  due_at DATETIME NULL,
  dedupe_key VARCHAR(120) CHARACTER SET ascii NOT NULL UNIQUE,
  done_at DATETIME NULL,
  done_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY open_tasks (role, done_at, due_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_job_runs (
  job VARCHAR(60) NOT NULL,
  run_key VARCHAR(80) NOT NULL,                         -- e.g. "2027-02-08" so a missed cron run is caught up once
  started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at DATETIME NULL,
  result VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (job, run_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_audit_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  actor_id BIGINT UNSIGNED NULL,
  action VARCHAR(60) NOT NULL,
  entity VARCHAR(40) NOT NULL,
  entity_id VARCHAR(40) NOT NULL,
  detail_json JSON NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY by_entity (entity, entity_id), KEY by_actor (actor_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_rate_limits (
  bucket CHAR(64) CHARACTER SET ascii PRIMARY KEY,
  attempts INT UNSIGNED NOT NULL,
  expires_at DATETIME NOT NULL,
  KEY (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_settings (
  k VARCHAR(80) PRIMARY KEY,
  v TEXT NOT NULL,
  updated_by BIGINT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 12. Staff notes on a learner, and Web Push subscriptions
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS lms_staff_notes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  enrollment_id BIGINT UNSIGNED NOT NULL,
  author_id BIGINT UNSIGNED NOT NULL,
  body VARCHAR(1000) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY by_enrollment (enrollment_id),
  FOREIGN KEY (enrollment_id) REFERENCES lms_enrollments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lms_push_subscriptions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  endpoint_hash CHAR(64) CHARACTER SET ascii NOT NULL UNIQUE,
  endpoint VARCHAR(600) NOT NULL,
  p256dh VARCHAR(120) CHARACTER SET ascii NOT NULL,
  auth VARCHAR(60) CHARACTER SET ascii NOT NULL,
  last_notification_id BIGINT UNSIGNED NOT NULL DEFAULT 0,  -- newest notification already announced to this device
  failures TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY by_user (user_id),
  FOREIGN KEY (user_id) REFERENCES lms_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
