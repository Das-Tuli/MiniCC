<?php
/** POST {language, code} -> lexical / syntax / semantic / intermediate-code results (no execution). */
require __DIR__ . '/bootstrap.php';
requirePost();
$in = body();
$lang = validLanguage($in['language'] ?? null);
$code = validCode($in['code'] ?? '', $CONFIG['exec']['max_code']);

$analysis = Pipeline::analyze($lang, $code);
if (isset($analysis['fatal'])) fail($analysis['fatal'], 413);
respond(['ok' => true, 'analysis' => $analysis, 'diagnostics' => Pipeline::diagnostics($analysis)]);
