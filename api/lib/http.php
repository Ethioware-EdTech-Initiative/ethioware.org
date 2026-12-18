<?php
/** Common JSON boundary. No secrets or raw exception messages leave the server. */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$GLOBALS['ew_request_id'] = bin2hex(random_bytes(12));
header('X-Request-ID: ' . $GLOBALS['ew_request_id']);
set_exception_handler(function (Throwable $e): void {
    if (isset($GLOBALS['ew_transaction'])) {
        try { $GLOBALS['ew_transaction']->rollback(); } catch (Throwable $ignored) {}
    }
    error_log('ethioware request=' . $GLOBALS['ew_request_id'] . ' exception=' . get_class($e));
    ew_fail(503, 'unavailable', 'We could not confirm your submission. Please try again or email info@ethioware.org.');
});
function ew_json(array $body, int $status = 200): void {
    if (isset($GLOBALS['ew_native_renderer'])) { ($GLOBALS['ew_native_renderer'])($body, $status); exit; }
    http_response_code($status);
    echo json_encode($body + ['request_id' => $GLOBALS['ew_request_id']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit(PHP_SAPI === 'cli' && $status >= 400 ? 1 : 0);
}
function ew_fail(int $status, string $code, string $message, array $fields = []): void {
    ew_json(['success' => false, 'code' => $code, 'message' => $message, 'field_errors' => $fields], $status);
}
function ew_setting(string $key, string $default = ''): string {
    if (defined($key)) return (string) constant($key);
    $value = getenv($key);
    return $value === false ? $default : $value;
}
function ew_config(): void {
    $file = __DIR__ . '/../config.php';
    if (is_file($file)) require_once $file;
}
function ew_origins(): array {
    return array_values(array_filter(array_map('trim', explode(',', ew_setting('PUBLIC_ALLOWED_ORIGINS', 'https://ethioware.org,https://www.ethioware.org')))));
}
function ew_request(array $methods = ['POST'], bool $originRequired = false): void {
    ew_config();
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', $methods, true)) {
        header('Allow: ' . implode(', ', $methods));
        ew_fail(405, 'method', 'This request method is not supported.');
    }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (($originRequired && !$origin) || ($origin && !in_array($origin, ew_origins(), true))) ew_fail(403, 'origin', 'Please submit from the Ethioware website.');
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 65536) ew_fail(413, 'too_large', 'Please shorten your submission.');
    foreach ($_POST as $value) {
        if (!is_string($value) || strlen($value) > 16000) ew_fail(422, 'invalid_field', 'Please check your form values.');
    }
}
function ew_body(): array {
    $raw = file_get_contents('php://input', false, null, 0, 65537);
    if (strlen($raw) > 65536) ew_fail(413, 'too_large', 'Please shorten your submission.');
    $body = json_decode($raw, true);
    if (!is_array($body) || !is_object(json_decode($raw))) ew_fail(400, 'invalid_json', 'Please send a valid form.');
    return $body;
}
function ew_text(array $data, string $key, int $max = 150): string {
    $value = $data[$key] ?? '';
    if (!is_string($value) || mb_strlen($value) > $max) ew_fail(422, 'invalid_field', 'Please check the highlighted field.', [$key => 'Enter a valid value (maximum ' . $max . ' characters).']);
    return trim($value);
}
function ew_db(): mysqli {
    $file = __DIR__ . '/../../research-scholars/config.php';
    if (!is_file($file)) ew_fail(503, 'unavailable', 'Submissions are temporarily unavailable. Please email info@ethioware.org.');
    require_once $file;
    $conn = rsp_get_connection();
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $conn->set_charset('utf8mb4');
    return $conn;
}
function ew_stmt(mysqli $db, string $sql, array $values = []): mysqli_stmt {
    $stmt = $db->prepare($sql);
    if ($values) $stmt->bind_param(str_repeat('s', count($values)), ...$values);
    $stmt->execute();
    return $stmt;
}
/** Persistent per-IP bucket; callers also cap input before database access. */
function ew_rate_limit(mysqli $db, string $scope, int $limit = 30, ?string $identity = null): void {
    $bucket = hash('sha256', $scope . '|' . ($identity ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown') . '|' . intdiv(time(), 900));
    ew_stmt($db, 'INSERT INTO request_limits (bucket, attempts, expires_at) VALUES (?, 1, DATE_ADD(NOW(), INTERVAL 1 DAY)) ON DUPLICATE KEY UPDATE attempts = attempts + 1', [$bucket]);
    $row = ew_stmt($db, 'SELECT attempts FROM request_limits WHERE bucket = ?', [$bucket])->get_result()->fetch_assoc();
    if ((int) $row['attempts'] > $limit) {
        header('Retry-After: 900');
        ew_fail(429, 'rate_limited', 'Too many attempts. Please try again in a few minutes.');
    }
}
