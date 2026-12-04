<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

date_default_timezone_set('UTC');
ini_set('display_errors', '0');

$base = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
$secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");

try {
    $sessions = $root . '/storage/sessions';
    if (!is_dir($sessions)) {
        mkdir($sessions, 0770, true);
    }
    session_save_path($sessions);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_probability', '1');
    session_name('equinv_sid');
    session_set_cookie_params(['path' => $base . '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();

    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
    if ($base !== '' && str_starts_with($path, $base)) {
        $path = substr($path, strlen($base));
    }
    $path = '/' . trim($path, '/');

    $db = new App\Db($root . '/storage/app.sqlite', $root . '/schema.sql');
    $app = new App\App($db, $root, $base, getenv('APP_TIMEZONE') ?: 'Asia/Colombo');
    $app->handle($_SERVER['REQUEST_METHOD'] === 'HEAD' ? 'GET' : $_SERVER['REQUEST_METHOD'], $path, $_GET, $_POST, $_SESSION)->send();
} catch (Throwable $e) {
    error_log('[equ-inventory] ' . $e);
    http_response_code(500);
    echo 'Something went wrong on our side.';
}
