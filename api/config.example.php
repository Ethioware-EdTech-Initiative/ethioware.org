<?php
// Copy to api/config.php ON THE SERVER. Never commit real credentials.
// Public Clerk app must be different from the restricted staff Clerk app.
define('PUBLIC_CLERK_PUBLISHABLE_KEY', '');
define('PUBLIC_CLERK_SECRET_KEY', '');
define('PUBLIC_CLERK_WEBHOOK_SECRET', '');
define('PUBLIC_ALLOWED_ORIGINS', 'https://ethioware.org,https://www.ethioware.org');
define('PUBLIC_AUTH_ENABLED', false);
define('PUBLIC_PROFILE_ENABLED', false);
define('PUBLIC_AUTH_PROMPT_ENABLED', false);
define('PUBLIC_OFFLINE_ENABLED', false);
define('PUBLIC_CRM_ENABLED', false);
// Exact HTTPS endpoint accepting idempotent upserts/tombstones; no redirects followed.
define('PUBLIC_CRM_URL', '');
define('PUBLIC_CRM_SECRET', '');
// Set the actual current cohort before accepting program applications.
define('APPLY_COHORT', '');

// Journal: apply db/journal.sql and configure storage/jobs before opening intake.
define('JOURNAL_LOCAL_AUTH_ENABLED', false); // Set after applying db/journal-auth.sql and testing mail.
define('JOURNAL_ADMIN_EMAIL', ''); // The single journal administrator's email. Reviewer access = email code + authenticator code.
define('JOURNAL_ADMIN_TOTP_SECRET', ''); // 32-character base32 secret from scripts/journal-admin-totp.php. Never commit.
define('JOURNAL_READ_ENABLED', false);
define('JOURNAL_INTAKE_ENABLED', false);
define('JOURNAL_POLICY_APPROVED', false);
define('JOURNAL_PUBLISH_ENABLED', false);
define('JOURNAL_NOTIFICATIONS_ENABLED', false);
define('JOURNAL_PRIVATE_STORAGE', ''); // Existing absolute directory OUTSIDE public_html, mode 0700.
define('JOURNAL_ABANDONED_DAYS', ''); // Required approved retention, 1–90 days.
define('JOURNAL_GUARDIAN_CONTACT', ''); // Approved guardian contact/process URL or address.
define('JOURNAL_LANGUAGES', ''); // Explicit supported submission languages.
define('JOURNAL_LICENSE', ''); // Set cc-by-4.0 only after editorial approval.
define('JOURNAL_ZENODO_ENV', 'sandbox'); // sandbox or production; fixed per publication job.
define('JOURNAL_ZENODO_SANDBOX_TOKEN', '');
define('JOURNAL_ZENODO_PRODUCTION_TOKEN', '');
// Restricted staff instance remains configured in chatbot/config.php (CLERK_*).
// Journal privileges additionally require exact issuer/subject grants in journal_grants.

define('JOURNAL_EDITOR_EMAIL', ''); // Verified named editor recipient for dashboard action notices.
