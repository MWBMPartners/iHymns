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
 * Comments are removed first, so writing about a port does not count. A test
 * that connects through tests/php/lib/live_http_harness.php gets the port there.
 */

$fail = 0; $seen = 0;
foreach (glob(__DIR__ . '/*.php') ?: [] as $file) {
    if ($file === __FILE__) { continue; }
    $code = '';
    foreach (PhpToken::tokenize((string)file_get_contents($file)) as $token) {
        if (!$token->is([T_COMMENT, T_DOC_COMMENT])) { $code .= $token->text; }
    }
    /* A file that only hands the setting on to another test opens no connection. */
    if (!str_contains($code, "getenv('IHYMNS_TEST_DSN')") || !str_contains($code, 'mysqli(')) { continue; }
    $seen++;
    if (preg_match('/\bport\b|live_http_harness|DB_PORT/', $code) !== 1) {
        echo '  FAIL  ' . basename($file) . " reads IHYMNS_TEST_DSN but not its port\n";
        $fail++;
    }
}
if ($seen < 50) { echo "  FAIL  only {$seen} database tests found\n"; $fail++; }
echo "{$seen} database tests checked, {$fail} failed\n";
exit($fail ? 1 : 0);
