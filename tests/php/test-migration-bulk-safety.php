<?php

declare(strict_types=1);

/**
 * iHymns - migration scripts must be safe to run one after another
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: "Apply all" runs every migration script inside one page. One script
 * must not be able to end the page or clash with another.
 *
 * DETAILED: two faults that stopped a run on a real upgraded database, checked
 * from the tree for every appWeb/.sql/migrate-*.php:
 *   1. a success path calling exit (exit(0), exit;) ends the whole run silently;
 *      use return. A line guarded by $isCli is command-line only and allowed.
 *   2. two scripts declaring the same function name is a fatal "Cannot
 *      redeclare" (PHP ignores capitals in function names). A declaration
 *      inside if (!function_exists()) is indented and cannot redeclare, so
 *      only declarations at the start of a line count.
 * The end-to-end proof is test-apply-all-upgraded-db.php (needs a database).
 */

$files = glob(dirname(__DIR__, 2) . '/appWeb/.sql/migrate-*.php') ?: [];
$exits = [];
$functions = [];
foreach ($files as $file) {
    $tokens = token_get_all((string)file_get_contents($file));
    $code = '';
    foreach ($tokens as $t) {
        if (is_array($t) && ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT)) {
            $code .= str_repeat("\n", substr_count($t[1], "\n"));
            continue;
        }
        $code .= is_array($t) ? $t[1] : $t;
    }
    foreach (explode("\n", $code) as $i => $line) {
        if (preg_match('/\b(?:exit|die)\s*(?:\(\s*(?:0\s*)?\)|;)/', $line) && !str_contains($line, '$isCli')) {
            $exits[] = basename($file) . ':' . ($i + 1);
        }
        if (preg_match('/^function\s+&?(\w+)\s*\(/', $line, $m)) {
            $functions[strtolower($m[1])][] = basename($file);
        }
    }
}

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    if (!$cond) { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

chk('migration scripts were found', count($files) > 100 && count($functions) > 100);
chk('no migration ends the run with exit on a success path', $exits === [], implode(', ', $exits));
$clash = array_filter($functions, static fn(array $f): bool => count($f) > 1);
chk('no two migrations declare the same function', $clash === [], (string)json_encode($clash));

exit($fail === 0 ? 0 : 1);
