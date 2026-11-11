<?php
require_once __DIR__ . '/api/lib/submissions.php';
ew_request();
if (ew_text($_POST, 'website', 200) !== '') ew_json(['success' => true, 'message' => 'Thanks! Your application has been received.']);
$allowed = [
 'program' => ['Software Engineering Basics','Engineering Basics','Law Basics','Medicine Basics'],
 'grade' => ['11','12','Graduated','University Freshman'],
 'where_heard' => ['LinkedIn','Telegram','Friends (past learners)','Other'], 'linkedin_follow' => ['Yes','No'],
];
$data = []; $errors = [];
foreach (['full_name'=>150,'email'=>190,'highschool'=>200,'citizenship'=>100,'program'=>80,'grade'=>40,'gpa'=>40,'telegram'=>100,'where_heard'=>80,'linkedin_follow'=>3] as $key => $length) {
 $data[$key] = ew_text($_POST, $key, $length);
 if ($data[$key] === '') $errors[$key] = 'Please complete ' . str_replace('_', ' ', $key) . '.';
 if (isset($allowed[$key]) && !in_array($data[$key], $allowed[$key], true)) $errors[$key] = 'Please choose a valid ' . str_replace('_', ' ', $key) . '.';
}
if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Please enter a valid email.';
ew_validate($errors);
$data['cohort'] = ew_setting('APPLY_COHORT');
if ($data['cohort'] === '' || strlen($data['cohort']) > 40) ew_fail(503, 'cohort_unavailable', 'Applications are temporarily unavailable. Please email info@ethioware.org.');
$data['ip_address'] = substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);
$db = ew_db(); ew_rate_limit($db, 'apply', 20);
$request = ew_submission_begin($db, 'apply', $_POST);
$id = ew_insert($db, 'applications', $data);
// All CMS work occurs after commit in the CLI worker, never in this HTTP request.
$crm = $data; unset($crm['ip_address']);
ew_enqueue($db, 'application', (string) $id, 1, $crm + ['id' => $id]);
// Referral linkage is optional and must not compromise the committed application.
$ref = ew_text($_POST, 'chat_ref', 36);
if (preg_match('/^[a-f0-9-]{36}$/i', $ref)) {
 try {
  ew_stmt($db, 'UPDATE applications SET chat_ref = ? WHERE id = ?', [$ref, $id]);
  ew_stmt($db, "UPDATE chatbot_leads SET status = 'apply_completed' WHERE referral_token = ?", [$ref]);
  ew_stmt($db, "INSERT INTO chatbot_events (referral_token, event, ip_address) VALUES (?, 'apply_completed', ?)", [$ref, $data['ip_address']]);
 } catch (mysqli_sql_exception $e) { error_log('ethioware optional referral linkage unavailable'); }
}
ew_submission_complete($db, $request, ['success'=>true, 'message'=>'Application received! We’ll review it and reach out via Telegram or email.']);
