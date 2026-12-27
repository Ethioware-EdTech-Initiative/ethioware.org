<?php
declare(strict_types=1);

// Router for PHP's built-in server. LOCAL TESTING ONLY: adds /_dev/login in place of Clerk.
if (PHP_SAPI !== 'cli-server') {
    exit;
}
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$public = dirname(__DIR__, 2) . '/public';
if ($path !== '/' && !str_ends_with($path, '.php') && is_file($public . $path) && !str_contains($path, '..')) {
    if (str_ends_with($path, '.webmanifest')) {
        header('Content-Type: application/manifest+json');
        readfile($public . $path);
        return true;
    }
    return false;
}
require dirname(__DIR__, 2) . '/app/bootstrap.php';

if (Lms\Config::isLocal() && $path === '/_dev/login' && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    $id = Lms\Db::val('SELECT id FROM lms_users WHERE subject = ?', [(string) ($_GET['as'] ?? '')]);
    if ($id === null) {
        http_response_code(404);
        return true;
    }
    $s = Lms\Auth::createSession((int) $id, '127.0.0.1', 'dev');
    header('Set-Cookie: ' . Lms\Auth::cookieLine($s['token']));
    header('Location: ' . (Lms\Db::val("SELECT 1 FROM lms_staff_roles WHERE user_id = ?", [$id]) === null ? '/dashboard' : '/lead'), true, 303);
    return true;
}
Lms\App::handle(Lms\Request::capture())->send();
return true;
