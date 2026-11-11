<?php
require_once __DIR__ . '/../api/lib/submissions.php';
ew_request();
if (getenv('ETHIOWARE_RSP_DEPRECATED') === '1') ew_fail(410, 'moved', 'This signup has moved. Please visit /support.');
$data = []; $errors = [];
$limits = ['full_name'=>150,'email'=>190,'phone'=>40,'age_grade'=>20,'school_name'=>200,'school_location'=>150,'track_interest'=>40,'research_interest'=>4000,'prior_research_experience'=>40,'prior_research_detail'=>4000,'english_comfort'=>40,'device_access'=>40,'internet_reliability'=>40,'weekly_time_commitment'=>40,'preferred_session_time'=>40,'heard_about_us'=>150,'questions_comments'=>4000];
foreach ($limits as $key=>$max) $data[$key] = ew_text($_POST, $key, $max);
$enums = [
 'track_interest'=>['STEM','Social Sciences','Not sure yet'],
 'prior_research_experience'=>['None','Some (school project)','Some (independent)','Significant'],
 'english_comfort'=>['Very comfortable','Somewhat comfortable','Need support'],
 'device_access'=>['Smartphone only','Laptop/Desktop','Both'],
 'internet_reliability'=>['Reliable daily','Intermittent','Limited/rare'],
 'weekly_time_commitment'=>['Less than 3 hrs','3-6 hrs','6-10 hrs','10+ hrs'],
 'preferred_session_time'=>['Weekday mornings','Weekday evenings','Weekends','Flexible/no preference'],
];
foreach (['full_name','age_grade','school_name','research_interest'] as $key) if (!$data[$key]) $errors[$key] = 'Please complete ' . str_replace('_',' ', $key) . '.';
foreach ($enums as $key=>$values) if (!in_array($data[$key], $values, true)) $errors[$key] = 'Please choose a valid ' . str_replace('_',' ', $key) . '.';
if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Please enter a valid email.';
$data['consent_contact'] = isset($_POST['consent_contact']) && in_array($_POST['consent_contact'], ['on','1','yes'], true) ? 1 : 0;
if (!$data['consent_contact']) $errors['consent_contact'] = 'Please confirm we may contact you about the program.';
ew_validate($errors);
$data['ip_address'] = substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);
$db = ew_db(); ew_rate_limit($db, 'research', 20);
$request = ew_submission_begin($db, 'research', $_POST);
try { $id = ew_insert($db, 'rsp_signups', $data); }
catch (mysqli_sql_exception $e) {
 if ($e->getCode() !== 1062) throw $e;
 $db->rollback(); unset($GLOBALS['ew_transaction']);
 ew_fail(409, 'already_registered', 'This email is already registered for early interest.');
}
$crm=$data; unset($crm['ip_address']);
ew_enqueue($db, 'research_signup', (string)$id, 1, $crm + ['id'=>$id]);
ew_submission_complete($db, $request, ['success'=>true, 'message'=>"Thanks! You're on the list — we'll be in touch soon."]);
