<?php

declare(strict_types=1);

/**
 * tests/php/test-admin-json-action.php — the JSON answer for an Undo-window delete (#2289, P11)
 *
 * ELI5: deleting a musician, tune or publisher now waits ten seconds with an
 * Undo button, then the page's script sends the delete in the background. The
 * page has to answer that background request with a few words of JSON and a
 * status number (200 done, 404 not found, 409 still in use) instead of a
 * reloaded page. This test checks the helper, and then reads the three pages
 * to make sure each one really answers that way for its own delete.
 *
 * Covers (derived from the tree, rule #34):
 *   1. adminActionStatusFor() truth table: success is always 200, a failure keeps a real 4xx/5xx
 *      and anything else becomes 400.
 *   2. adminActionWantsJson(): the exact XHR header, and nothing else, when admin-error.php is absent;
 *      and the helper delegates to adminRequestWantsJson() when it is present (one copy, rule #22).
 *   3. adminActionRespondJson() run for real in a child process: body, status, JSON content type, exit.
 *   4. Every manage page whose script calls iHymnsUndo.registryDelete() requires the partial, sets
 *      the HTTP status where it detects each problem (404 not found, 409 still cited on the musician
 *      page, 500 on an unexpected failure, 400 default), and answers JSON AFTER its try/catch,
 *      only for its own delete action (rule #35: callers read the status, not the sentence).
 *   5. The musician page's big POST block uses validateCsrfRequest() (rule #29), so a background
 *      delete is not refused for a token that rotated during the ten seconds.
 *
 * Mutation-proven (rule #34): change 200 to 201 (1 fails); drop the XHR header test (2 fails);
 * drop http_response_code (3 fails); remove `$errorStatus = 409` on the musician page (4 fails);
 * remove the require from one page (4 fails); put the respond call before the catch (4 fails);
 * switch the musician block back to validateCsrf() (5 fails).
 *
 *   php tests/php/test-admin-json-action.php
 */

$repo   = dirname(__DIR__, 2);
$manage = $repo . '/appWeb/public_html/manage';
$helper = $manage . '/includes/admin-json-action.php';

$passed = 0;
$failed = 0;
function aj(string $label, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "PASS: {$label}\n"; }
    else { $failed++; fwrite(STDERR, "FAIL: {$label}\n"); }
}
function ajStrip(string $php): string
{
    $out = '';
    foreach (token_get_all($php) as $tok) {
        if (is_array($tok)) {
            $out .= ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT)
                ? preg_replace('/[^\n]/', ' ', $tok[1]) : $tok[1];
        } else { $out .= $tok; }
    }
    return $out;
}
if (!is_file($helper)) { fwrite(STDERR, "FAIL: helper missing: {$helper}\n"); exit(1); }

// ---- 1 + 2: pure helpers (admin-error.php is NOT loaded, so the fallback path is tested) ----
require_once $helper;
aj('success is always 200', adminActionStatusFor(true, 404) === 200 && adminActionStatusFor(true, 0) === 200);
aj('a failure keeps a real error status', adminActionStatusFor(false, 404) === 404 && adminActionStatusFor(false, 409) === 409 && adminActionStatusFor(false, 500) === 500);
aj('a failure with a non-error status becomes 400', adminActionStatusFor(false, 200) === 400 && adminActionStatusFor(false, 302) === 400 && adminActionStatusFor(false, 0) === 400 && adminActionStatusFor(false, 700) === 400);

$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
aj('the exact XHR header asks for JSON', adminActionWantsJson() === true);
$_SERVER['HTTP_X_REQUESTED_WITH'] = 'com.some.mail.app';
aj('another app name in that header is a person, not a script', adminActionWantsJson() === false);
unset($_SERVER['HTTP_X_REQUESTED_WITH']);
aj('no header means a person', adminActionWantsJson() === false);
$helperCode = ajStrip((string)file_get_contents($helper));
aj('it delegates to the one existing check when admin-error.php is loaded', str_contains($helperCode, "function_exists('adminRequestWantsJson')") && str_contains($helperCode, 'return adminRequestWantsJson();'));
$errCode = ajStrip((string)file_get_contents($manage . '/includes/admin-error.php'));
aj('that existing check is still there', str_contains($errCode, 'function adminRequestWantsJson(): bool'));

// ---- 3: really run the responder in a child process ----
$child = 'require ' . var_export($helper, true) . ';'
       . 'register_shutdown_function(function () { echo "\nHTTP=" . http_response_code(); });'
       . 'adminActionRespondJson(false, "Still cited <b>x</b>", 409);';
$out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -r ' . escapeshellarg($child) . ' 2>&1');
$parts = explode("\nHTTP=", $out);
$body = json_decode($parts[0], true);
aj('the child answered valid JSON with ok=false and the message', is_array($body) && $body['ok'] === false && is_string($body['message']) && str_contains($body['message'], 'Still cited'));
aj('the message is escaped for HTML inside JSON', !str_contains($parts[0], '<b>'));
aj('the status was set to 409', ($parts[1] ?? '') === '409');
$child2 = 'require ' . var_export($helper, true) . ';'
        . 'register_shutdown_function(function () { echo "\nHTTP=" . http_response_code(); });'
        . 'adminActionRespondJson(true, "Done", 500);';
$out2 = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -r ' . escapeshellarg($child2) . ' 2>&1');
$p2 = explode("\nHTTP=", $out2);
aj('a success answers 200 even if a failure status was passed', ($p2[1] ?? '') === '200' && (json_decode($p2[0], true)['ok'] ?? null) === true);
$helperRaw = (string)file_get_contents($helper);
aj('the responder sets the JSON content type, no-store and nosniff', str_contains($helperCode, "'Content-Type: application/json; charset=UTF-8'") && str_contains($helperCode, "'Cache-Control: no-store'") && str_contains($helperCode, "'X-Content-Type-Options: nosniff'") && str_contains($helperCode, 'http_response_code($status)'));

// ---- 4: the pages, derived from the JS that calls them ----
$pages = [];
foreach (glob($manage . '/*.php') ?: [] as $f) {
    if (preg_match('/iHymnsUndo\.registryDelete\(/', (string)file_get_contents($f))) { $pages[] = $f; }
}
$names = array_map('basename', $pages);
aj('the pages that use the Undo window were derived from the tree (musicians, tunes, publishers)', in_array('musicians.php', $names, true) && in_array('tunes.php', $names, true) && in_array('publishers.php', $names, true));

foreach ($pages as $f) {
    $n = basename($f);
    $code = ajStrip((string)file_get_contents($f));
    aj("{$n}: requires the shared partial", (bool)preg_match("/require_once[^;]*'admin-json-action\\.php'/", $code));
    aj("{$n}: starts with a default error status of 400", (bool)preg_match('/\$errorStatus\s*=\s*400;/', $code));

    // the delete case this page's script posts (action value from its confirm form)
    $action = $n === 'musicians.php' ? 'delete_from_registry' : 'delete';
    $caseAt = strpos($code, "case '{$action}': {");
    aj("{$n}: has its '{$action}' case", $caseAt !== false);
    if ($caseAt === false) { continue; }
    $caseEnd = strpos($code, "\n            }\n", $caseAt);
    $case = substr($code, $caseAt, ($caseEnd !== false ? $caseEnd : strlen($code)) - $caseAt);
    aj("{$n}: a missing id answers 400", (bool)preg_match('/missing|required/i', $case) && (bool)preg_match('/\$errorStatus\s*=\s*400;/', $case));
    aj("{$n}: 'not found' answers 404", (bool)preg_match('/not found\.\';\s*\$errorStatus\s*=\s*404;/', $case));
    if ($n === 'musicians.php') {
        aj("{$n}: 'still cited, needs the override' answers 409", (bool)preg_match('/\$errorStatus\s*=\s*409;/', $case));
    }

    $catchAt = strrpos(substr($code, 0, (int)strpos($code, "\$action === '{$action}' && adminActionWantsJson()")), 'catch (\\Throwable');
    $respAt  = strpos($code, "\$action === '{$action}' && adminActionWantsJson()");
    aj("{$n}: answers JSON for its own delete only, and only when a script asked", $respAt !== false);
    aj("{$n}: the JSON answer comes AFTER the try/catch, so an unexpected error is answered too", $catchAt !== false && $catchAt < $respAt);
    if ($catchAt !== false && $respAt !== false) {
        $between = substr($code, $catchAt, $respAt - $catchAt);
        aj("{$n}: an unexpected failure answers 500", (bool)preg_match('/\$errorStatus\s*=\s*500;/', $between));
    }
    aj("{$n}: the answer carries the page's own success/error text and status", (bool)preg_match('/adminActionRespondJson\(\$error === \'\', \$error === \'\' \? \$success : \$error, \$errorStatus\);/', $code));
}

// ---- 5: rule #29 on the musician page's big POST block ----
$mus = ajStrip((string)file_get_contents($manage . '/musicians.php'));
$bigAt = strpos($mus, "!== 'bulk_register_unregistered') {");
aj('the musician delete is behind validateCsrfRequest() (same-origin or token), not the baked token alone', $bigAt !== false && (bool)preg_match('/!validateCsrfRequest\(\(string\)\(\$_POST\[\'csrf_token\'\] \?\? \'\'\)\)\) \{\s*adminDenyCsrf\(\);/', substr($mus, $bigAt, 400)));

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed ? 1 : 0);
