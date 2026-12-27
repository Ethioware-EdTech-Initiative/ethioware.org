<?php
// lms.ethioware.org configuration template.
// Copy to <LMS_APP_ROOT>/config.php ON THE SERVER. Never commit real values.

// Environment
define('LMS_ENV', 'staging');                       // staging | production
define('LMS_BASE_URL', 'https://lms-staging.ethioware.org');
define('LMS_TIMEZONE', 'Africa/Addis_Ababa');
define('LMS_APP_SECRET', '');                       // 64+ random characters; signs flash messages. Generate: php -r "echo bin2hex(random_bytes(32));"
define('LMS_STORAGE', '');                          // absolute path OUTSIDE every document root, mode 0700

// Database (dedicated LMS database and user)
define('LMS_DB_HOST', 'localhost');
define('LMS_DB_NAME', '');
define('LMS_DB_USER', '');
define('LMS_DB_PASS', '');

// Clerk: learners (public instance, same accounts as ethioware.org)
define('LMS_CLERK_PUBLISHABLE_KEY', '');
define('LMS_CLERK_SECRET_KEY', '');
define('LMS_CLERK_AUTHORIZED_PARTIES', 'https://lms.ethioware.org');

// Clerk: staff (restricted staff instance, as used by chatbot admin and the journal)
define('LMS_STAFF_CLERK_PUBLISHABLE_KEY', '');
define('LMS_STAFF_CLERK_SECRET_KEY', '');

// Email (outbox sender)
define('LMS_MAIL_TRANSPORT', 'smtp');               // smtp | mail (host's sendmail) | log (write .eml files to storage, sends nothing)
define('LMS_SMTP_HOST', '');                        // cPanel: usually mail.ethioware.org
define('LMS_SMTP_PORT', 465);                       // 465 = TLS from the start, 587 = STARTTLS
define('LMS_SMTP_SECURE', 'ssl');                   // ssl | starttls
define('LMS_SMTP_USER', '');
define('LMS_SMTP_PASS', '');
define('LMS_MAIL_FROM', 'noreply@ethioware.org');
define('LMS_MAIL_FROM_NAME', 'Ethioware Learning');
define('LMS_MAIL_REPLY_TO', 'info@ethioware.org');
define('LMS_MAIL_HOURLY_CAP', 200);                 // stay under the host's outgoing limit

// Browser notifications (optional). Get the two lines with: php cron/run.php vapid
define('LMS_VAPID_PUBLIC_KEY', '');
define('LMS_VAPID_PRIVATE_KEY', '');

// Payment form sync (optional, see docs/payment-form-sync.gs). 48+ random characters; empty = the endpoint is off.
define('LMS_INTAKE_SECRET', '');

// Module switches. Set one to false to hide that module while it is not in use.
define('LMS_CHAT_ENABLED', true);
define('LMS_CATCHUPS_ENABLED', true);
define('LMS_KA_IMPORT_ENABLED', true);
define('LMS_CERTIFICATES_ENABLED', true);
define('LMS_ASSISTANT_ENABLED', true);              // the "Ask a question" button; answers come from the Help centre entries

// Optional: lets the assistant ask Google Gemini when no Help centre entry fits. Empty = Help centre answers only.
// Google's terms do not allow this in a service likely to be used by people under 18. See docs/chatbot-go-live.md.
define('LMS_GEMINI_API_KEY', '');
define('LMS_GEMINI_MODEL', 'gemini-3.5-flash-lite');
define('LMS_GEMINI_FALLBACK_MODEL', 'gemini-3.1-flash-lite'); // Google plans to shut this one down on 2027-05-07
