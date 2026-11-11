<?php
require_once __DIR__ . '/api/lib/submissions.php';
ew_request();
$data = []; $errors = [];
foreach (['support_type'=>20,'full_name'=>150,'email'=>190,'phone'=>40,'country'=>150,'message'=>4000,'source'=>150] as $key=>$max) $data[$key] = ew_text($_POST, $key, $max);
foreach (['full_name','country'] as $key) if (!$data[$key]) $errors[$key] = 'Please complete ' . str_replace('_', ' ', $key) . '.';
if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Please enter a valid email.';
if (!in_array($data['support_type'], ['sponsor','volunteer'], true)) $errors['support_type'] = 'Choose sponsoring or volunteering.';
$data += ['sponsor_amount'=>null,'sponsor_frequency'=>null,'volunteer_track'=>null,'volunteer_link'=>null,'volunteer_commitment'=>0];
if ($data['support_type'] === 'sponsor') {
 $amount = ew_text($_POST, 'sponsor_amount', 16);
 if (!is_numeric($amount) || !is_finite((float) $amount) || (float)$amount <= 0 || (float)$amount > 99999999.99) $errors['sponsor_amount'] = 'Please enter a valid sponsorship amount.';
 $data['sponsor_amount'] = round((float)$amount, 2);
 $data['sponsor_frequency'] = ew_text($_POST, 'sponsor_frequency', 16);
 if (!in_array($data['sponsor_frequency'], ['one_time','monthly'], true)) $errors['sponsor_frequency'] = 'Please select how often to give.';
} elseif ($data['support_type'] === 'volunteer') {
 $data['volunteer_track'] = ew_text($_POST, 'volunteer_track', 20);
 if (!in_array($data['volunteer_track'], ['stem','social','no_preference'], true)) $errors['volunteer_track'] = 'Please choose a mentoring track.';
 $data['volunteer_link'] = ew_text($_POST, 'volunteer_link', 300);
 if (!filter_var($data['volunteer_link'], FILTER_VALIDATE_URL) || !in_array(parse_url($data['volunteer_link'], PHP_URL_SCHEME), ['http','https'], true)) $errors['volunteer_link'] = 'Please share a valid profile link.';
 $data['volunteer_commitment'] = isset($_POST['volunteer_commitment']) && in_array($_POST['volunteer_commitment'], ['on','1','yes'], true) ? 1 : 0;
 if (!$data['volunteer_commitment']) $errors['volunteer_commitment'] = 'Please confirm your weekly commitment.';
}
ew_validate($errors);
$data['ip_address'] = substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);
$db = ew_db(); ew_rate_limit($db, 'support', 20);
$request = ew_submission_begin($db, 'support', $_POST);
$id = ew_insert($db, 'supporters', $data);
$crm = $data; unset($crm['ip_address']);
ew_enqueue($db, 'supporter', (string)$id, 1, $crm + ['id'=>$id]);
ew_submission_complete($db, $request, ['success'=>true, 'message'=>$data['support_type'] === 'sponsor' ? "We've received your sponsorship details. We'll follow up by email with payment instructions within 2–3 days." : "We've received your mentoring application. We'll follow up by email within 2–3 days."]);
