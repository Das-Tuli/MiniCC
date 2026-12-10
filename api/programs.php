<?php
/** Saved programs (login required): GET list | GET ?id= | POST save | POST delete */
require __DIR__ . '/bootstrap.php';
$user = requireUser();
$pdo = Database::connection();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['id'])) {
        $st = $pdo->prepare('SELECT id, title, language, source_code AS code, stdin_input AS input, updated_at FROM programs WHERE id = ? AND user_id = ?');
        $st->execute([(int)$_GET['id'], $user['id']]);
        $row = $st->fetch();
        if (!$row) fail('Program not found.', 404);
        respond(['ok' => true, 'program' => $row]);
    }
    $st = $pdo->prepare('SELECT id, title, language, updated_at FROM programs WHERE user_id = ? ORDER BY updated_at DESC LIMIT 200');
    $st->execute([$user['id']]);
    respond(['ok' => true, 'programs' => $st->fetchAll()]);
}

requirePost();
$in = body();
$action = $_GET['action'] ?? 'save';

if ($action === 'delete') {
    $pdo->prepare('DELETE FROM programs WHERE id = ? AND user_id = ?')->execute([(int)($in['id'] ?? 0), $user['id']]);
    respond(['ok' => true]);
}

if ($action === 'save') {
    $lang = validLanguage($in['language'] ?? null);
    $code = validCode($in['code'] ?? '', $CONFIG['exec']['max_code']);
    $title = trim((string)($in['title'] ?? ''));
    $input = substr((string)($in['input'] ?? ''), 0, $CONFIG['exec']['max_input']);
    if ($title === '' || mb_strlen($title) > 100) fail('Give the program a title (1-100 characters).');
    $id = isset($in['id']) && is_numeric($in['id']) ? (int)$in['id'] : 0;
    if ($id > 0) {
        $st = $pdo->prepare('UPDATE programs SET title = ?, language = ?, source_code = ?, stdin_input = ? WHERE id = ? AND user_id = ?');
        $st->execute([$title, $lang, $code, $input, $id, $user['id']]);
        $exists = $pdo->prepare('SELECT 1 FROM programs WHERE id = ? AND user_id = ?');
        $exists->execute([$id, $user['id']]);
        if (!$exists->fetch()) fail('Program not found.', 404);
    } else {
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM programs WHERE user_id = ?');
        $cnt->execute([$user['id']]);
        if ((int)$cnt->fetchColumn() >= 200) fail('You have reached the limit of 200 saved programs. Delete some first.');
        $pdo->prepare('INSERT INTO programs (user_id, title, language, source_code, stdin_input) VALUES (?,?,?,?,?)')->execute([$user['id'], $title, $lang, $code, $input]);
        $id = (int)$pdo->lastInsertId();
    }
    respond(['ok' => true, 'id' => $id, 'title' => $title]);
}
fail('Unknown action.', 404);
