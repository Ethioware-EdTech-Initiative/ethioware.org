<?php
/** Accessible native form fallback, including submission feedback without JavaScript. */
require_once __DIR__ . '/api/lib/http.php';
$type = is_string($_GET['type'] ?? null) ? $_GET['type'] : 'apply';
if (!in_array($type, ['apply','sponsor','mentor','research'],true)) { http_response_code(404); exit; }
$fields = [
 'full_name'=>['Your name','text'], 'email'=>['Email','email'],
];
if ($type === 'apply') $fields += [
 'highschool'=>['High school','text'],'citizenship'=>['Citizenship','text'],
 'program'=>['Program',['Software Engineering Basics','Engineering Basics','Law Basics','Medicine Basics']],
 'grade'=>['Education stage',['11','12','Graduated','University Freshman']],
 'gpa'=>['Grade/GPA','text'],'telegram'=>['Telegram username','text'],
 'where_heard'=>['How did you hear about us?',['LinkedIn','Telegram','Friends (past learners)','Other']],
 'linkedin_follow'=>['Do you follow Ethioware on LinkedIn?',['Yes','No']],
];
if (in_array($type,['sponsor','mentor'],true)) {
 $fields += ['country'=>['Country','text']];
 if ($type === 'sponsor') $fields += ['sponsor_amount'=>['Sponsorship amount','number'],'sponsor_frequency'=>['Frequency',['one_time','monthly']]];
 else $fields += ['volunteer_track'=>['Mentoring track',['stem','social','no_preference']], 'volunteer_link'=>['Professional profile URL','url'],'volunteer_commitment'=>['I can commit to the weekly mentoring time','checkbox']];
}
if ($type === 'research') $fields += [
 'age_grade'=>['Grade',['Grade 10','Grade 11','Grade 12','Graduated','Other']], 'school_name'=>['School name','text'],
 'track_interest'=>['Track',['STEM','Social Sciences','Not sure yet']], 'research_interest'=>['Research interest','text'],
 'prior_research_experience'=>['Previous research',['None','Some (school project)','Some (independent)','Significant']],
 'english_comfort'=>['Academic English',['Very comfortable','Somewhat comfortable','Need support']],
 'device_access'=>['Device access',['Smartphone only','Laptop/Desktop','Both']],
 'internet_reliability'=>['Internet access',['Reliable daily','Intermittent','Limited/rare']],
 'weekly_time_commitment'=>['Weekly time',['Less than 3 hrs','3-6 hrs','6-10 hrs','10+ hrs']],
 'preferred_session_time'=>['Session preference',['Weekday mornings','Weekday evenings','Weekends','Flexible/no preference']],
 'consent_contact'=>['Ethioware may contact me about this program','checkbox'],
];
function ew_h(string $s): string { return htmlspecialchars($s,ENT_QUOTES,'UTF-8'); }
function ew_render_native(array $result = [], int $status = 200): void {
 global $fields, $type;
 header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); http_response_code($status);
 echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Ethioware registration</title><style>body{font:17px/1.5 system-ui,sans-serif;color:#193554;max-width:640px;margin:32px auto;padding:20px}label{display:block;margin:18px 0}input:not([type=checkbox]),select{display:block;box-sizing:border-box;width:100%;padding:12px;font:inherit;border:1px solid #8196ad;border-radius:8px}button{font:inherit;background:#174e91;color:white;padding:12px 20px;border:0;border-radius:8px}.message{padding:16px;background:#edf3fa}a{color:#174e91}</style></head><body><h1>Ethioware registration</h1>';
 if ($result) echo '<p class="message" role="alert">' . ew_h($result['message'] ?? 'Please try again.') . '</p>';
 if (empty($result['success'])) {
  $key = is_string($_POST['_request_id']??null) ? $_POST['_request_id'] : '';
  if (!preg_match('/^[a-f0-9-]{36}$/i',$key) || ($result['code']??'')==='request_changed') { $h=bin2hex(random_bytes(16)); $key=substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20); }
  echo '<p>Use this form with or without JavaScript. <a href="/privacy">Privacy policy</a></p><form method="post" action="/forms.php?type=' . ew_h($type) . '"><input type="hidden" name="_request_id" value="' . ew_h($key) . '">';
  if (in_array($type,['sponsor','mentor'],true)) echo '<input type="hidden" name="support_type" value="' . ($type==='sponsor'?'sponsor':'volunteer') . '">';
  foreach ($fields as $key=>[$label,$kind]) {
   $value=is_string($_POST[$key]??null)?$_POST[$key]:'';
   echo '<label>' . ew_h($label);
   if (is_array($kind)) {
    echo '<select required name="' . $key . '"><option value="">Choose one</option>';
    foreach ($kind as $option) echo '<option' . ($value===$option?' selected':'') . '>' . ew_h($option) . '</option>';
    echo '</select>';
   } else echo '<input required name="' . $key . '" type="' . $kind . '"' . ($kind==='checkbox' ? ($value?' checked':'') : ' value="' . ew_h($value) . '"') . ($kind==='number'?' step="0.01" min="0.01"':'') . '>';
   echo '</label>';
  }
  echo '<button type="submit">Submit</button></form>';
 }
 echo '<p><a href="/">Return to Ethioware</a> · <a href="mailto:info@ethioware.org">Contact us</a></p></body></html>';
}
$GLOBALS['ew_native_renderer']='ew_render_native';
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
 require __DIR__ . ($type==='apply'?'/apply-submit.php':($type==='research'?'/research-scholars/save_signup.php':'/support-submit.php'));
} elseif (($_SERVER['REQUEST_METHOD']??'GET')==='GET') ew_render_native();
else ew_fail(405,'method','Method not supported.');
