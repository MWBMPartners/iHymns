<?php

declare(strict_types=1);

/**
 * iHymns — every database test reads the port in IHYMNS_TEST_DSN (#2517)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: the test database is often on an unusual port. A test that ignores the
 * port cannot connect, skips its real half and still looks like a pass. This
 * finds every test that reads the setting and connects, and checks it reads the port too.
 * Comments are removed first, so writing about a port does not count, and a
 * fixed `$port = 3306` does not either: the setting itself has to be taken out
 * of the string. A test that connects through
 * tests/php/lib/live_http_harness.php gets the port there.
 */

/** TRUE when the code takes the port out of the setting, not merely names one. */
function readsPort(string $code): bool
{
    return preg_match('/===\s*\'port\'|\'port\'\s*===|case\s+\'port\'|\[\s*[\'"]port[\'"]\s*\](?!\s*=[^=])|port=\(|live_http_harness/', $code) === 1;
}

$fail = 0; $seen = 0;
/* The check must be able to fail: a fixed port that never reads the setting. */
if (readsPort('$port = 3306; new mysqli($h, $u, $p, "", $port); define("DB_PORT", $port);')
    || readsPort('$o = [\'port\' => \'3306\'];')
    || !readsPort('if ($k === \'port\') { $port = (int)$v; }')
    || !readsPort('new mysqli($o[\'host\'], $u, $p, "", (int)$o[\'port\']);')) {
    echo "  FAIL  the check itself no longer tells a read port from a fixed one\n";
    $fail++;
}
foreach (glob(__DIR__ . '/*.php') ?: [] as $file) {
    if ($file === __FILE__) { continue; }
    $code = '';
    foreach (PhpToken::tokenize((string)file_get_contents($file)) as $token) {
        if (!$token->is([T_COMMENT, T_DOC_COMMENT])) { $code .= $token->text; }
    }
    /* A file that only hands the setting on to another test opens no connection. */
    if (!str_contains($code, "getenv('IHYMNS_TEST_DSN')") || !str_contains($code, 'mysqli(')) { continue; }
    $seen++;
    if (!readsPort($code)) {
        echo '  FAIL  ' . basename($file) . " reads IHYMNS_TEST_DSN but not its port\n";
        $fail++;
    }
}
if ($seen < 50) { echo "  FAIL  only {$seen} database tests found\n"; $fail++; }
echo "{$seen} database tests checked, {$fail} failed\n";
exit($fail ? 1 : 0);
