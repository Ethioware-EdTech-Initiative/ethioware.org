<?php
require_once __DIR__ . '/http.php';
/** The unique row and data INSERT share a transaction: a lost HTTP response can be retried. */
function ew_submission_begin(mysqli $db, string $endpoint, array $payload, ?callable $replayGuard = null): array {
    $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ($payload['_request_id'] ?? '');
    if (!is_string($key) || !preg_match('/^[a-f0-9-]{36}$/i', $key)) ew_fail(422, 'request_key', 'Please reload the form before submitting.');
    unset($payload['_request_id']);
    ksort($payload);
    $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    $db->begin_transaction();
    $GLOBALS['ew_transaction'] = $db;
    ew_stmt($db, 'INSERT INTO submission_requests (endpoint, request_key, payload_hash) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE request_key = request_key', [$endpoint, $key, $hash]);
    $row = ew_stmt($db, 'SELECT payload_hash, result_json FROM submission_requests WHERE endpoint = ? AND request_key = ? FOR UPDATE', [$endpoint, $key])->get_result()->fetch_assoc();
    if (!hash_equals($row['payload_hash'], $hash)) {
        $db->rollback(); unset($GLOBALS['ew_transaction']);
        ew_fail(409, 'request_changed', 'This request changed. Please review the form and submit again.');
    }
    if ($row['result_json'] !== null) {
        if ($replayGuard) $replayGuard($db);
        $db->rollback(); unset($GLOBALS['ew_transaction']);
        ew_json(json_decode($row['result_json'], true));
    }
    return [$endpoint, $key];
}
function ew_enqueue(mysqli $db, string $type, string $id, int $version, array $payload): void {
    $eventId = hash('sha256', $type . ':' . $id . ':' . $version);
    ew_stmt($db, 'INSERT INTO crm_outbox (event_id, aggregate_type, aggregate_id, version, payload) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE event_id = event_id', [$eventId, $type, $id, $version, json_encode($payload, JSON_THROW_ON_ERROR)]);
}
function ew_submission_complete(mysqli $db, array $request, array $result, ?array $cachedResult = null): void {
    ew_stmt($db, 'UPDATE submission_requests SET result_json = ? WHERE endpoint = ? AND request_key = ?', [json_encode($cachedResult ?? $result, JSON_THROW_ON_ERROR), ...$request]);
    $db->commit(); unset($GLOBALS['ew_transaction']);
    ew_json($result);
}
function ew_insert(mysqli $db, string $table, array $data): int {
    // Table/column names are server-owned constants, never request input.
    $columns = implode(', ', array_map(static fn($v) => '`' . $v . '`', array_keys($data)));
    $marks = implode(', ', array_fill(0, count($data), '?'));
    ew_stmt($db, 'INSERT INTO `' . $table . '` (' . $columns . ') VALUES (' . $marks . ')', array_values($data));
    return (int) $db->insert_id;
}
function ew_validate(array $fields): void {
    if ($fields) ew_fail(422, 'validation', implode(' ', array_values($fields)), $fields);
}
