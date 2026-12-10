<?php
/**
 * POST {language, code, input, programId?}
 * Runs the front-end phases AND compiles / executes the program with the real toolchain.
 */
require __DIR__ . '/bootstrap.php';
requirePost();
$in = body();
$lang = validLanguage($in['language'] ?? null);
$code = validCode($in['code'] ?? '', $CONFIG['exec']['max_code']);
$rawInput = $in['input'] ?? '';
if (!is_string($rawInput)) fail('Program input must be text.');
if (strlen($rawInput) > $CONFIG['exec']['max_input']) fail("Program input is too large (limit {$CONFIG['exec']['max_input']} bytes).", 413);
if (strpos($rawInput, "\0") !== false) fail('Program input must not contain NUL bytes.');
$stdin = $rawInput;
$programId = isset($in['programId']) && is_numeric($in['programId']) ? (int)$in['programId'] : null;

// per-session throttle
$now = (int)(microtime(true) * 1000);
$last = $_SESSION['last_compile_ms'] ?? 0;
if ($now - $last < $CONFIG['security']['min_compile_interval_ms']) fail('You are compiling too fast. Wait a moment and try again.', 429);
$_SESSION['last_compile_ms'] = $now;
$user = Database::available() ? currentUser() : null;
session_write_close(); // do not hold the session lock while a program runs

// limit how many programs run at once on this server
$slot = null;
$dir = $CONFIG['exec']['workdir'];
if (!is_dir($dir)) @mkdir($dir, 0711, true);
for ($i = 0; $i < max(1, $CONFIG['exec']['max_concurrent']); $i++) {
    $fh = @fopen($dir . DIRECTORY_SEPARATOR . "slot$i.lock", 'c');
    if ($fh && flock($fh, LOCK_EX | LOCK_NB)) { $slot = $fh; break; }
    if ($fh) fclose($fh);
}
if ($slot === null && is_dir($dir)) fail('The server is busy running other programs. Please try again in a few seconds.', 503);

$analysis = Pipeline::analyze($lang, $code);
if (isset($analysis['fatal'])) fail($analysis['fatal'], 413);
$execution = (new Executor($CONFIG['exec']))->run($lang, $code, $stdin);
if ($slot) { flock($slot, LOCK_UN); fclose($slot); }

$diagnostics = Pipeline::diagnostics($analysis);
$count = fn(string $phase) => count(array_filter($diagnostics, fn($d) => $d['phase'] === $phase && $d['severity'] === 'error'));

$historyId = null;
if ($user) {
    try {
        $pdo = Database::connection();
        $errText = trim(($execution['compile']['ok'] ? '' : $execution['compile']['output']) . "\n" . ($execution['run']['stderr'] ?? ''));
        $pdo->prepare('INSERT INTO compilations (user_id, program_id, language, source_code, stdin_input, status, output, errors, lexical_errors, syntax_errors, semantic_errors, exec_time_ms)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$user['id'], $programId, $lang, $code, $stdin, $execution['status'], $execution['run']['stdout'] ?? null, $errText !== '' ? $errText : null,
                       $count('lexical'), $count('syntax'), $count('semantic'), ($execution['compile']['timeMs'] ?? 0) + ($execution['run']['timeMs'] ?? 0)]);
        $historyId = (int)$pdo->lastInsertId();
        // keep only the newest 200 entries per user
        $pdo->prepare('DELETE FROM compilations WHERE user_id = ? AND id NOT IN (SELECT id FROM (SELECT id FROM compilations WHERE user_id = ? ORDER BY id DESC LIMIT 200) t)')
            ->execute([$user['id'], $user['id']]);
    } catch (Throwable $e) {
        error_log('[online-compiler] could not save history: ' . $e->getMessage());
    }
}

respond(['ok' => true, 'analysis' => $analysis, 'diagnostics' => $diagnostics, 'execution' => $execution, 'historyId' => $historyId, 'loggedIn' => (bool)$user]);
