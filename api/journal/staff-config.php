<?php
require_once __DIR__.'/../lib/journal.php'; ew_request(['GET']);
if (j_admin_enabled()) ew_json(['success'=>true,'mode'=>'admin','enabled'=>true]);
require_once __DIR__.'/../../chatbot/admin/clerk.php';
$host=chatbot_clerk_frontend_api(); $enabled=$host && chatbot_clerk_issuer()!==ew_clerk_issuer();
ew_json(['success'=>true,'enabled'=>(bool)$enabled,'publishable_key'=>$enabled?chatbot_clerk_setting('CLERK_PUBLISHABLE_KEY'):'','script_url'=>$enabled?chatbot_clerk_script_url():'','ui_url'=>$enabled?'https://'.$host.'/npm/@clerk/ui@1/dist/ui.browser.js':'']);
