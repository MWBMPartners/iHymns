<?php

declare(strict_types=1);

/**
 * iHymns — Internet Archive: open books only, slow down when asked, admins only
 * (#1766 step 1, D-034, D-166)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the Scan Import tool may only take words from a book anybody can
 * download. A book the Archive only LENDS is refused before its text is asked
 * for. When the Archive says "slow down" we stop asking for a while. Only
 * Admins and Global Admins may use the tool.
 *
 * DETAIL: no network and no database. The one outbound request goes through
 * $GLOBALS['ia_test_transport'], so this file sees every address the client
 * WOULD dial. The locked shape below is copied from the real metadata of a
 * lending book (bwb_C0-APO-085, read 29 December 2026).
 *
 *   php tests/php/test-ia-open-only.php
 *
 * Exit status 0 = all pass, 1 = at least one failure.
 */

$failures = 0;
function check(string $label, bool $cond): void
{
    global $failures;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$cond) { $failures++; }
}

ini_set('error_log', '/dev/null'); /* saving the slow-down time fails here on purpose: no database */

$root = dirname(__DIR__, 2) . '/appWeb/public_html';
require_once $root . '/includes/ia_client.php';
require_once $root . '/includes/entitlements.php';

/* Prime the per-request settings memory so nothing reaches for a database. */
function primeSettings(string $slowDownUntil = '0'): void
{
    $memory = &appSettingMemory();
    $memory['ia_base_url']              = 'https://archive.org';
    $memory['ia_allow_loopback']        = '0';
    $memory['ia_slow_down_until']       = $slowDownUntil;
    $memory['secret_encryption_active'] = '0';
}

$open = json_decode((string)file_get_contents(__DIR__ . '/fixtures/ia-fixture-metadata.json'), true);

/* The fixture with one change applied. */
function locked(array $open, callable $change): array
{
    $copy = $open;
    $change($copy);
    return $copy;
}

$lockedShapes = [
    'access-restricted-item "true"' => locked($open, function (&$m) { $m['metadata']['access-restricted-item'] = 'true'; }),
    'access-restricted-item true'   => locked($open, function (&$m) { $m['metadata']['access-restricted-item'] = true; }),
    'lending collection (list)'     => locked($open, function (&$m) { $m['metadata']['collection'] = ['internetarchivebooks', 'inlibrary']; }),
    'print-disabled only (string)'  => locked($open, function (&$m) { $m['metadata']['collection'] = 'printdisabled'; }),
    'lendinglibrary'                => locked($open, function (&$m) { $m['metadata']['collection'] = ['lendinglibrary']; }),
    'text file marked private'      => locked($open, function (&$m) { $m['files'][1]['private'] = 'true'; }),
    'a second text file private'    => locked($open, function (&$m) { $m['files'][] = ['name' => 'other_djvu.txt', 'format' => 'DjVuTXT', 'private' => true]; }),
    'item gone dark'                => locked($open, function (&$m) { $m['is_dark'] = true; }),
    'downloads switched off'        => locked($open, function (&$m) { $m['nodownload'] = true; }),
    'no descriptive metadata'       => locked($open, function (&$m) { unset($m['metadata']); }),
];

echo "1. Which books are refused\n";
check('an ordinary open book is allowed', iaAccessRefusal($open) === null);
check('access-restricted-item "false" is still open',
    iaAccessRefusal(locked($open, function (&$m) { $m['metadata']['access-restricted-item'] = 'false'; })) === null);
check('open collections are allowed',
    iaAccessRefusal(locked($open, function (&$m) { $m['metadata']['collection'] = ['Princeton', 'americana']; })) === null);
foreach ($lockedShapes as $label => $meta) {
    check("refused: {$label}", iaAccessRefusal($meta) !== null);
}
$message = (string)iaAccessRefusal($lockedShapes['access-restricted-item "true"']);
check('the message says it cannot be imported', str_contains($message, 'cannot be imported'));
check('the message names the book', str_contains($message, 'Old Time Hymns'));

echo "2. A refused book's text is never asked for\n";
primeSettings();
$asked = [];
$GLOBALS['ia_test_transport'] = function (string $url) use (&$asked): array {
    $asked[] = $url;
    return ['status' => 200, 'bytes' => "1 A hymn\n", 'retryAfter' => null];
};
$db = mysqli_init(); /* never connected: the cache reads as "table not there" */
foreach ($lockedShapes as $label => $meta) {
    $asked = [];
    $a = iaFetchFulltext('ia-fixture-hymnal', $meta);
    $b = iaCachedFulltext($db, 'ia-fixture-hymnal', false, $meta);
    check("no text and no request: {$label}", $a === null && $b === null && $asked === []);
}
$asked = [];
check('an open book is still fetched, once',
    iaCachedFulltext($db, 'ia-fixture-hymnal', false, $open) !== null && count($asked) === 1);

/* A saved copy must not outlive the lock: the check comes before the cache read. */
$clientSrc = (string)file_get_contents($root . '/includes/ia_client.php');
$cachedFn  = substr($clientSrc, (int)strpos($clientSrc, 'function iaCachedFulltext('));
$gateAt    = strpos($cachedFn, 'iaAccessRefusal(');
$cacheAt   = strpos($cachedFn, 'SELECT FileName, Payload');
check('iaCachedFulltext() checks the book before reading its saved copy',
    $gateAt !== false && $cacheAt !== false && $gateAt < $cacheAt);

echo "3. Slow down when asked\n";
check('Retry-After in seconds', _iaRetryAfterSeconds('120', 1000) === 120);
check('Retry-After as a date', _iaRetryAfterSeconds('Thu, 01 Jan 1970 00:20:00 GMT', 1000) === 200);
check('no Retry-After waits the default', _iaRetryAfterSeconds(null, 1000) === IA_SLOW_DOWN_DEFAULT_SECONDS);
check('junk waits the default', _iaRetryAfterSeconds('soon', 1000) === IA_SLOW_DOWN_DEFAULT_SECONDS);
check('an absurd wait is capped at a day', _iaRetryAfterSeconds('99999999', 1000) === 86400);

foreach ([429, 503] as $status) {
    primeSettings();
    $asked = [];
    $GLOBALS['ia_test_transport'] = function (string $url) use (&$asked, $status): array {
        $asked[] = $url;
        return ['status' => $status, 'bytes' => '', 'retryAfter' => '120'];
    };
    check("{$status}: the fetch fails", iaFetchMetadata('somebook') === null);
    $left = iaSlowDownSecondsLeft();
    check("{$status}: the wait is remembered", $left > 100 && $left <= 120);
    iaFetchMetadata('somebook');
    iaFetchFulltext('ia-fixture-hymnal', $open);
    check("{$status}: nothing more is asked while waiting", count($asked) === 1);
}
primeSettings((string)(time() - 5));
$asked = [];
$GLOBALS['ia_test_transport'] = function (string $url) use (&$asked): array {
    $asked[] = $url;
    return ['status' => 200, 'bytes' => '{}', 'retryAfter' => null];
};
iaFetchMetadata('somebook');
check('once the wait is over it asks again', count($asked) === 1 && iaSlowDownSecondsLeft() === 0);
unset($GLOBALS['ia_test_transport']);

echo "4. Admins only\n";
$GLOBALS['_ihymns_effective_entitlements'] = ENTITLEMENTS;
foreach (['user' => false, 'editor' => false, 'admin' => true, 'global_admin' => true] as $role => $want) {
    check("import_scanned_books for {$role}: " . ($want ? 'yes' : 'no'),
        userHasEntitlement('import_scanned_books', $role) === $want);
}
$page = (string)file_get_contents($root . '/manage/ia-reconcile.php');
check('the page gates on import_scanned_books',
    str_contains($page, "!userHasEntitlement('import_scanned_books'") && !str_contains($page, "'edit_songs'"));
$api = (string)file_get_contents($root . '/api.php');
$case = substr($api, (int)strpos($api, "case 'admin_ia_reconcile_run':"), 2500);
check('the API action gates on import_scanned_books',
    str_contains($case, "!userHasEntitlement('import_scanned_books'") && !str_contains($case, "'edit_songs'"));

echo "5. Both ways in show the refusal\n";
check('the page asks iaAccessRefusal()', str_contains($page, 'iaAccessRefusal('));
check('the API action asks iaAccessRefusal() and names the reason',
    str_contains($api, "'reason' => 'borrow_only'") && str_contains($api, "'reason' => 'slow_down'"));

echo "\n";
if ($failures > 0) {
    fwrite(STDERR, "FAILED: {$failures} assertion(s) failed.\n");
    exit(1);
}
echo "All ia-open-only assertions passed.\n";
exit(0);
