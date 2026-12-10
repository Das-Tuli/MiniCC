<?php
require __DIR__ . '/bootstrap.php';

$action = $_GET['action'] ?? 'me';

if ($action === 'me') {
    $user = Database::available() ? currentUser() : null;
    respond([
        'ok' => true, 'user' => $user, 'csrf' => $_SESSION['csrf'], 'dbAvailable' => Database::available(),
        'languages' => LanguageProfile::supported(),
        'limits' => ['maxCode' => $CONFIG['exec']['max_code'], 'maxInput' => $CONFIG['exec']['max_input'], 'runTimeout' => $CONFIG['exec']['run_timeout'],
                     'mode' => $CONFIG['exec']['mode']],
    ]);
}

requirePost();
if (!Database::available()) fail('The database is not available. Accounts are disabled; you can still compile as a guest.', 503);
$pdo = Database::connection();
$in = body();

if ($action === 'register') {
    $username = trim((string)($in['username'] ?? ''));
    $email = trim((string)($in['email'] ?? ''));
    $password = (string)($in['password'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_]{3,30}$/', $username)) fail('Username must be 3-30 characters: letters, digits or underscore.');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) fail('Please enter a valid email address.');
    if (strlen($password) < 8) fail('Password must be at least 8 characters.');
    if (strlen($password) > 200) fail('Password is too long.');
    $st = $pdo->prepare('SELECT 1 FROM users WHERE username = ? OR email = ?');
    $st->execute([$username, $email]);
    if ($st->fetch()) fail('That username or email is already registered.', 409);
    $pdo->prepare('INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)')
        ->execute([$username, $email, password_hash($password, PASSWORD_DEFAULT)]);
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$pdo->lastInsertId();
    respond(['ok' => true, 'user' => currentUser(), 'csrf' => $_SESSION['csrf']]);
}

if ($action === 'login') {
    $now = time();
    $_SESSION['fails'] = array_values(array_filter($_SESSION['fails'] ?? [], fn($t) => $t > $now - 300));
    if (count($_SESSION['fails']) >= 5) fail('Too many failed attempts. Wait a few minutes and try again.', 429);
    $login = trim((string)($in['username'] ?? ''));
    $password = (string)($in['password'] ?? '');
    $st = $pdo->prepare('SELECT id, password_hash FROM users WHERE username = ? OR email = ?');
    $st->execute([$login, $login]);
    $row = $st->fetch();
    if (!$row || !password_verify($password, $row['password_hash'])) {
        $_SESSION['fails'][] = $now;
        fail('Wrong username or password.', 401);
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$row['id'];
    $_SESSION['fails'] = [];
    $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$row['id']]);
    respond(['ok' => true, 'user' => currentUser(), 'csrf' => $_SESSION['csrf']]);
}

if ($action === 'logout') {
    unset($_SESSION['uid']);
    session_regenerate_id(true);
    respond(['ok' => true]);
}

fail('Unknown action.', 404);
