<?php
/**
 * Shared bootstrap for every API endpoint: secure session, JSON helpers, CSRF check, error handling.
 */
declare(strict_types=1);

$CONFIG = require __DIR__ . '/../backend/config.php';
require_once __DIR__ . '/../backend/Database.php';
require_once __DIR__ . '/../backend/Compiler/LanguageProfile.php';
require_once __DIR__ . '/../backend/Compiler/Pipeline.php';
require_once __DIR__ . '/../backend/Compiler/Executor.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');

ini_set('display_errors', '0');
set_exception_handler(function (Throwable $e) {
    error_log('[online-compiler] ' . $e);
    if (!headers_sent()) http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Internal server error.']);
    exit;
});
set_error_handler(function ($no, $str, $file, $line) {
    if (!(error_reporting() & $no)) return false;
    throw new ErrorException($str, 0, $no, $file, $line);
});

session_name($CONFIG['security']['session_name']);
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS'])]);
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function fail(string $message, int $status = 400): void
{
    respond(['ok' => false, 'error' => $message], $status);
}

function body(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 400000);
    if ($raw === '' || $raw === false) return [];
    $d = json_decode($raw, true);
    if (!is_array($d)) fail('Request body must be valid JSON.');
    return $d;
}

/** Require POST + matching CSRF token (sent by the frontend in the X-CSRF-Token header). */
function requirePost(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST required.', 405);
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($sent) || !hash_equals($_SESSION['csrf'], $sent)) fail('Invalid or missing CSRF token. Reload the page.', 403);
}

function currentUser(): ?array
{
    if (empty($_SESSION['uid'])) return null;
    $pdo = Database::connection();
    if (!$pdo) return null;
    $st = $pdo->prepare('SELECT id, username, email FROM users WHERE id = ?');
    $st->execute([$_SESSION['uid']]);
    $u = $st->fetch();
    if (!$u) { unset($_SESSION['uid']); return null; }
    return $u;
}

function requireUser(): array
{
    if (!Database::available()) fail('The database is not available. Check backend/config.php and that MySQL is running.', 503);
    $u = currentUser();
    if (!$u) fail('Please log in first.', 401);
    return $u;
}

function validLanguage($lang): string
{
    if (!is_string($lang) || !array_key_exists($lang, LanguageProfile::supported())) fail('Unsupported language. Use c, cpp or java.');
    return $lang;
}

function validCode($code, int $max): string
{
    if (!is_string($code)) fail('Source code must be text.');
    if (strlen($code) > $max) fail("Source code is too large (limit $max bytes).", 413);
    if (strpos($code, "\0") !== false) fail('Source code must not contain NUL bytes.');
    return $code;
}
