<?php
require_once __DIR__ . '/lib/profile.php';
ew_request(['GET']);
$enabled = ew_enabled('PUBLIC_AUTH_ENABLED') && ew_clerk_enabled();
ew_json(['success'=>true, 'auth_enabled'=>$enabled, 'publishable_key'=>$enabled ? ew_setting('PUBLIC_CLERK_PUBLISHABLE_KEY') : '',
 'clerk_script_url'=>$enabled ? ew_clerk_script_url() : '', 'clerk_ui_url'=>$enabled ? 'https://' . ew_clerk_frontend_api() . '/npm/@clerk/ui@1/dist/ui.browser.js' : '', 'prompt_enabled'=>$enabled && ew_enabled('PUBLIC_AUTH_PROMPT_ENABLED'),
 'profile_enabled'=>$enabled && ew_enabled('PUBLIC_PROFILE_ENABLED'), 'offline_enabled'=>ew_enabled('PUBLIC_OFFLINE_ENABLED')]);
