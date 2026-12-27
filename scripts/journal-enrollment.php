<?php
// Run from the authorized hosting shell. Keep this file outside document roots.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$site = getenv('ETHIOWARE_SITE_ROOT') ?: dirname(__DIR__);
require_once $site . '/api/lib/journal.php';
ew_config();

$usage = static function (): never {
    fwrite(STDERR, "Usage: journal-enrollment.php queue | inspect CASE | decide CASE verified|clearer_document|declined\n");
    exit(2);
};
$action = $argv[1] ?? '';
$id = $argv[2] ?? '';
if (($action === 'queue' && $argc !== 2) ||
    ($action === 'inspect' && $argc !== 3) ||
    ($action === 'decide' && $argc !== 4) ||
    !in_array($action, ['queue', 'inspect', 'decide'], true) ||
    ($action !== 'queue' && !preg_match('/^[1-9][0-9]{0,18}$/D', $id))) $usage();

$db = ew_db();
$operator = ['issuer' => 'ethioware-cpanel', 'user_id' => ew_setting('JOURNAL_HOST_REVIEWER')];
if (!$operator['user_id']) {
    fwrite(STDERR, "Configure the designated hosting reviewer before using this command.\n");
    exit(1);
}

if ($action === 'queue') {
    $cases = j_all($db, "SELECT v.id, v.created_at FROM journal_verifications v
        JOIN journal_accounts a ON a.id=v.account_id
        WHERE v.state='pending' AND a.deleted_at IS NULL ORDER BY v.id LIMIT 100");
    echo json_encode($cases, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}

$case = j_one($db, "SELECT account_id FROM journal_verifications WHERE id=?", [$id]);
if (!$case) ew_fail(404, 'case', 'Enrollment case not found.');
$decision = $argv[3] ?? '';
$reason = '';
if ($action === 'decide') {
    if (!in_array($decision, ['verified', 'clearer_document', 'declined'], true)) $usage();
    fwrite(STDERR, "Enter the reason to show the author: ");
    $reason = ew_text(['reason'=>trim((string) fgets(STDIN, 12001))], 'reason', 3000);
    if (!$reason) ew_fail(422, 'reason', 'Record a reason for this decision.');
}

$result = j_tx($db, static function () use ($db, $case, $id, $operator, $action, $decision, $reason): array {
    $account = j_one($db, 'SELECT email,deleted_at FROM journal_accounts WHERE id=? FOR UPDATE', [$case['account_id']]);
    $verification = j_one($db, 'SELECT * FROM journal_verifications WHERE id=? FOR UPDATE', [$id]);
    if (!$account || $account['deleted_at'] || !$verification || $verification['state'] !== 'pending') {
        ew_fail(409, 'state', 'This case is no longer pending.');
    }
    $file = j_one($db, "SELECT id FROM journal_files WHERE id=? AND account_id=?
        AND kind='transcript' AND removed_at IS NULL AND expires_at>NOW()", [$verification['file_id'], $case['account_id']]);
    if ($action === 'inspect') {
        if (!$file) ew_fail(404, 'file', 'The transcript is unavailable.');
        $path = j_file_path($file['id']);
        if (!is_file($path)) ew_fail(404, 'file', 'The transcript is unavailable.');
        j_audit($db, $operator, 'document_access', $file['id']);
        return ['name'=>$verification['full_name'], 'school'=>$verification['school'], 'private_file'=>$path];
    }
    if ($decision === 'verified' && (!$file || !is_file(j_file_path($file['id'])))) {
        ew_fail(409, 'file', 'Current enrollment evidence is required before verification.');
    }
    ew_stmt($db, 'UPDATE journal_verifications SET state=?,reason=?,decided_at=NOW() WHERE id=?', [$decision,$reason,$id]);
    ew_stmt($db, 'UPDATE journal_files SET expires_at=LEAST(expires_at,DATE_ADD(NOW(),INTERVAL 30 DAY)) WHERE id=?', [$verification['file_id']]);
    j_audit($db, $operator, 'verification_'.$decision, $id);
    if ($account['email']) j_notify($db, $account['email'], 'Your journal enrollment decision is ready. Sign in to your journal dashboard to view it.');
    return ['case'=>$id, 'decision'=>$decision];
});
echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
