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
    /* A loopback address, so not even a name lookup leaves the machine. */
    $memory['ia_base_url']              = 'http://127.0.0.1:1';
    $memory['ia_allow_loopback']        = '1';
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
    'empty descriptive metadata'    => locked($open, function (&$m) { $m['metadata'] = []; }),
    'no collection'                 => locked($open, function (&$m) { unset($m['metadata']['collection']); }),
    'empty collection list'         => locked($open, function (&$m) { $m['metadata']['collection'] = []; }),
    'blank collection'              => locked($open, function (&$m) { $m['metadata']['collection'] = ' ; '; }),
    'collection is a number'        => locked($open, function (&$m) { $m['metadata']['collection'] = 7; }),
    'collection is a map'           => locked($open, function (&$m) { $m['metadata']['collection'] = ['a' => 'americana']; }),
    'collection holds a list'       => locked($open, function (&$m) { $m['metadata']['collection'] = ['americana', ['x']]; }),
    'lending name with spaces'      => locked($open, function (&$m) { $m['metadata']['collection'] = [' InLibrary ']; }),
    'joined with semicolons'        => locked($open, function (&$m) { $m['metadata']['collection'] = 'americana; inlibrary'; }),
    'restricted with spaces'        => locked($open, function (&$m) { $m['metadata']['access-restricted-item'] = ' TRUE '; }),
];
foreach (['stream_only', 'geo_restricted', 'loggedin'] as $mark) {
    $lockedShapes["collection {$mark}"] = locked($open, function (&$m) use ($mark) { $m['metadata']['collection'] = ['americana', $mark]; });
    $lockedShapes["field {$mark}"]      = locked($open, function (&$m) use ($mark) { $m['metadata'][$mark] = 'true'; });
    $lockedShapes["item {$mark}"]       = locked($open, function (&$m) use ($mark) { $m[$mark] = true; });
}

echo "1. Which books are refused\n";
check('an ordinary open book is allowed', iaAccessRefusal($open) === null);
check('access-restricted-item "false" is still open',
    iaAccessRefusal(locked($open, function (&$m) { $m['metadata']['access-restricted-item'] = 'false'; })) === null);
check('a padded " False " mark is still open',
    iaAccessRefusal(locked($open, function (&$m) { $m['metadata']['access-restricted-item'] = ' False '; })) === null);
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
$clientSrc = (string)file_get_contents($root . '/includes/ia_client.php'); /* function order only */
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

echo "4. A saved copy is re-checked against the book as it is NOW\n";
/* The transport answers the metadata address with $now; anything else is the text. */
function archiveSays(?array $now, array &$asked): void
{
    primeSettings();
    $GLOBALS['ia_test_transport'] = function (string $url) use ($now, &$asked): array {
        $asked[] = $url;
        $isAbout = str_contains($url, '/metadata/');
        return [
            'status'     => $isAbout && $now === null ? 500 : 200,
            'bytes'      => $isAbout ? (string)json_encode($now) : "1 A hymn\n",
            'retryAfter' => null,
        ];
    };
}
$asked = [];
archiveSays($open, $asked);
check('saved results may be shown for a book that is open', iaMayShowSaved($db, 'ia-fixture-hymnal') === null);
$asked = [];
archiveSays($lockedShapes['access-restricted-item "true"'], $asked);
check('not for a book that is locked now', str_contains((string)iaMayShowSaved($db, 'ia-fixture-hymnal'), 'cannot be imported'));
$asked = [];
check('text asked for with no metadata in hand checks the book and stops',
    iaCachedFulltext($db, 'ia-fixture-hymnal') === null && count($asked) === 1);
$asked = [];
archiveSays(null, $asked);
check('not when the book cannot be checked', iaMayShowSaved($db, 'ia-fixture-hymnal') !== null);
unset($GLOBALS['ia_test_transport']);

echo "5. A slow-down answer counts even when its body is too big\n";
$out = _iaCurlOutcome(CURLE_WRITE_ERROR, 429, str_repeat('x', 10), '60');
check('429 with an aborted body is still an answer', $out !== null && $out['status'] === 429 && $out['retryAfter'] === '60' && $out['bytes'] === '');
check('503 too', (_iaCurlOutcome(CURLE_FILESIZE_EXCEEDED, 503, '', null)['status'] ?? 0) === 503);
check('any other aborted transfer is nothing', _iaCurlOutcome(CURLE_WRITE_ERROR, 200, 'x', null) === null);
check('a good transfer is returned whole', (_iaCurlOutcome(0, 200, 'x', null)['bytes'] ?? '') === 'x');

/* Code only: a comment that mentions a call must not satisfy a check. */
function code(string $path): string
{
    $out = '';
    foreach (token_get_all((string)file_get_contents($path)) as $token) {
        if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
            continue;
        }
        $out .= is_array($token) ? $token[1] : $token;
    }
    return $out;
}

echo "6. Admins only, and nobody else can be given it\n";
$GLOBALS['_ihymns_effective_entitlements'] = ENTITLEMENTS;
foreach (['user' => false, 'editor' => false, 'admin' => true, 'global_admin' => true] as $role => $want) {
    check("import_scanned_books for {$role}: " . ($want ? 'yes' : 'no'),
        userHasEntitlement('import_scanned_books', $role) === $want);
}
check('the permission is locked', in_array('import_scanned_books', ENTITLEMENTS_LOCKED, true));
check('the screenshot permission is still locked', in_array('manage_capture_exceptions', ENTITLEMENTS_LOCKED, true));
$rules = code($root . '/includes/entitlements.php');
check('a saved list for a locked permission is ignored', str_contains($rules, '!in_array($ent, ENTITLEMENTS_LOCKED, true)'));
$permissions = code($root . '/manage/entitlements.php');
check('the permissions page saves the fixed roles whatever is posted',
    str_contains($permissions, '$newMap[$name] = ENTITLEMENTS[$name];'));
check('and locks the boxes', str_contains($permissions, "in_array(\$ent, ENTITLEMENTS_LOCKED, true) ? 'disabled'"));

echo "7. Both ways in\n";
$page = code($root . '/manage/ia-reconcile.php');
$api  = code($root . '/api.php');
$from = (int)strpos($api, "case 'admin_ia_reconcile_run':");
$case = substr($api, $from, 3500);
foreach (['page' => $page, 'API action' => $case] as $name => $src) {
    check("the {$name} gates on import_scanned_books",
        str_contains($src, "!userHasEntitlement('import_scanned_books'") && !str_contains($src, "'edit_songs'"));
    check("the {$name} asks iaAccessRefusal()", str_contains($src, 'iaAccessRefusal($metadata)'));
    check("the {$name} asks the Archive afresh", str_contains($src, 'iaCachedMetadata($db, $identifier, true)'));
}
check('the API action names the reason',
    str_contains($case, "'reason' => 'borrow_only'") && str_contains($case, "'reason' => 'slow_down'"));
$gate = strpos($page, 'iaMayShowSaved($db, $getIdentifier)');
$load = strpos($page, '_iaReconcilePageLoadPersisted($db, $getIdentifier');
check('the page checks the book before showing saved rows', $gate !== false && $load !== false && $gate < $load);
check('saved rows are read without the song text', !str_contains($page, 'BodyExcerpt'));

echo "\n";
if ($failures > 0) {
    fwrite(STDERR, "FAILED: {$failures} assertion(s) failed.\n");
    exit(1);
}
echo "All ia-open-only assertions passed.\n";
exit(0);
