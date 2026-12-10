<?php
/** Compilation history (login required): GET list | GET ?id= | POST ?action=clear */
require __DIR__ . '/bootstrap.php';
$user = requireUser();
$pdo = Database::connection();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['id'])) {
        $st = $pdo->prepare('SELECT id, language, source_code AS code, stdin_input AS input, status, output, errors, lexical_errors, syntax_errors, semantic_errors, exec_time_ms, created_at
                             FROM compilations WHERE id = ? AND user_id = ?');
        $st->execute([(int)$_GET['id'], $user['id']]);
        $row = $st->fetch();
        if (!$row) fail('History entry not found.', 404);
        respond(['ok' => true, 'entry' => $row]);
    }
    $st = $pdo->prepare('SELECT id, language, status, exec_time_ms, created_at, LEFT(source_code, 80) AS snippet FROM compilations WHERE user_id = ? ORDER BY id DESC LIMIT 50');
    $st->execute([$user['id']]);
    respond(['ok' => true, 'history' => $st->fetchAll()]);
}

requirePost();
if (($_GET['action'] ?? '') === 'clear') {
    $pdo->prepare('DELETE FROM compilations WHERE user_id = ?')->execute([$user['id']]);
    respond(['ok' => true]);
}
fail('Unknown action.', 404);
