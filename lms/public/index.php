<?php
declare(strict_types=1);

// Front controller. On the server only this folder is web-reachable; the application lives in LMS_APP_ROOT.
// The deploy job writes app-root.php (not in Git) with the absolute path; in the repo layout ../ is used.
$root = is_file(__DIR__ . '/app-root.php') ? (string) require __DIR__ . '/app-root.php' : dirname(__DIR__);
require $root . '/app/bootstrap.php';

use Lms\App;
use Lms\Request;

App::handle(Request::capture())->send();
