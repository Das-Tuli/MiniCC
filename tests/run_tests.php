<?php
/**
 * Regression tests for the compiler phases.
 *
 *   php tests/run_tests.php            run all checks
 *   php tests/run_tests.php --update   regenerate tests/expected.json from the current output
 *
 * 1. tests/valid/*   : must produce ZERO front-end diagnostics and must compile + run with the real toolchain.
 * 2. tests/invalid/* : front-end diagnostics (phase, severity, line) must match tests/expected.json,
 *                      and the real toolchain must reject the program (compile_error).
 * 3. examples/*      : must compile and run successfully.
 */
require __DIR__ . '/../backend/Compiler/Pipeline.php';
require __DIR__ . '/../backend/Compiler/Executor.php';

$update = in_array('--update', $argv, true);
$exec = new Executor((require __DIR__ . '/../backend/config.php')['exec']);
$langOf = fn($f) => ['c' => 'c', 'cpp' => 'cpp', 'java' => 'java'][pathinfo($f, PATHINFO_EXTENSION)] ?? null;
$expectedFile = __DIR__ . '/expected.json';
$expected = is_file($expectedFile) ? json_decode(file_get_contents($expectedFile), true) : [];
$actual = [];
$pass = 0; $fail = 0;
$check = function (bool $ok, string $msg) use (&$pass, &$fail) {
    if ($ok) { $pass++; echo "  PASS  $msg\n"; } else { $fail++; echo "  FAIL  $msg\n"; }
};

echo "== valid programs\n";
foreach (array_merge(glob(__DIR__ . '/valid/*.*'), glob(__DIR__ . '/../examples/*.*')) as $f) {
    $lang = $langOf($f); if (!$lang) continue;
    $src = file_get_contents($f);
    $diags = Pipeline::diagnostics(Pipeline::analyze($lang, $src));
    $r = $exec->run($lang, $src, "5\n");
    $check(count($diags) === 0 && $r['status'] === 'success', basename($f) . ' (front-end diagnostics: ' . count($diags) . ', toolchain: ' . $r['status'] . ')');
    foreach ($diags as $d) echo "        {$d['phase']} line {$d['line']}: {$d['message']}\n";
}

echo "== invalid programs\n";
foreach (glob(__DIR__ . '/invalid/*.*') as $f) {
    $lang = $langOf($f); if (!$lang) continue;
    $name = basename($f);
    $src = file_get_contents($f);
    $diags = Pipeline::diagnostics(Pipeline::analyze($lang, $src));
    $actual[$name] = array_map(fn($d) => [$d['phase'], $d['severity'], $d['line']], $diags);
    $check(count($diags) > 0, "$name reports diagnostics (" . count($diags) . ')');
    if (!$update) $check(($expected[$name] ?? null) === $actual[$name], "$name matches the expected diagnostics");
    $r = $exec->run($lang, $src, '');
    $check($r['status'] === 'compile_error', "$name is rejected by the real toolchain");
}

echo "== phase-specific expectations\n";
foreach (['lexical' => 'lexical', 'syntax' => 'syntax', 'semantic' => 'semantic'] as $kind => $phase) {
    foreach (['c', 'cpp', 'java'] as $l) {
        $f = __DIR__ . "/invalid/$kind.$l";
        $diags = Pipeline::diagnostics(Pipeline::analyze($l, file_get_contents($f)));
        $check(count(array_filter($diags, fn($d) => $d['phase'] === $phase && $d['severity'] === 'error')) > 0, "$kind.$l is caught by the $phase phase");
    }
}

if ($update) { file_put_contents($expectedFile, json_encode($actual, JSON_PRETTY_PRINT) . "\n"); echo "\nexpected.json updated.\n"; }
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
