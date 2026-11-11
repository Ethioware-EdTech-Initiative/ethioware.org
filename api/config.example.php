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
