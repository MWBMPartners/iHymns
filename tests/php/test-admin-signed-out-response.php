<?php
/**
 * #2395 security review - small items 7, 8, 9 on how the admin area answers a signed-out request.
 *
 *  7. A script gets the JSON 401 only when it says X-Requested-With: XMLHttpRequest, and never when the
 *     browser says this is a page navigation (Sec-Fetch-Mode: navigate): a person who clicks a link gets
 *     the sign-in page, not a block of JSON.
 *  8. The "account switched off or waiting for deletion" branch of requireAuth() answers a script with
 *     the same 401, not a redirect.
 *  9. The pages that used to carry their own three-line "if not signed in, redirect" now use the ONE
 *     shared gate. The ones that cannot are listed here with the reason; a new one fails the build.
 *
 * Usage: php tests/php/test-admin-signed-out-response.php
 */
$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ob_start();
require_once $web . '/manage/includes/auth.php';
$fail = 0;
function chk(string $l, bool $c): void { global $fail; fwrite(STDOUT, ($c ? '  PASS  ' : '  FAIL  ') . $l . "\n"); if (!$c) { $fail++; } }
function strip(string $src): string {
    $o = '';
    foreach (token_get_all($src) as $t) { if (is_array($t)) { if (in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true)) { continue; } $o .= $t[1]; } else { $o .= $t; } }
    return $o;
}

echo "7 - when does a script get JSON?\n";
chk('XMLHttpRequest, no fetch mode: JSON', adminSignedOutDecision(['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']) === 'json');
chk('XMLHttpRequest with Sec-Fetch-Mode cors: JSON', adminSignedOutDecision(['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_SEC_FETCH_MODE' => 'cors']) === 'json');
chk('the header value is compared without case', adminSignedOutDecision(['HTTP_X_REQUESTED_WITH' => 'xmlhttprequest']) === 'json');
chk('no header: redirect', adminSignedOutDecision([]) === 'redirect');
chk('some other value of the header: redirect', adminSignedOutDecision(['HTTP_X_REQUESTED_WITH' => '1']) === 'redirect');
chk('a page navigation never gets JSON, even with the header', adminSignedOutDecision(['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_SEC_FETCH_MODE' => 'navigate']) === 'redirect');


echo "7b - recheck finding 1: a background request must never overwrite the remembered page\n";
chk('a fetch with no X-Requested-With but Sec-Fetch-Mode cors gets JSON', adminSignedOutDecision(['HTTP_SEC_FETCH_MODE' => 'cors']) === 'json');
chk('same-origin fetch mode gets JSON', adminSignedOutDecision(['HTTP_SEC_FETCH_MODE' => 'same-origin']) === 'json');
chk('an image or script load (no-cors) gets JSON, not a redirect', adminSignedOutDecision(['HTTP_SEC_FETCH_MODE' => 'no-cors']) === 'json');
chk('a navigation without the header still redirects', adminSignedOutDecision(['HTTP_SEC_FETCH_MODE' => 'navigate']) === 'redirect');
chk('a frame navigation redirects', adminSignedOutDecision(['HTTP_SEC_FETCH_MODE' => 'nested-navigate']) === 'redirect');
chk('an old browser (no fetch mode, no header) redirects', adminSignedOutDecision([]) === 'redirect');
chk('remember: a real page load (navigate)', adminRememberPageDecision(['REQUEST_METHOD' => 'GET', 'HTTP_SEC_FETCH_MODE' => 'navigate'], []) === true);
chk('remember: an old browser page load (no fetch mode)', adminRememberPageDecision(['REQUEST_METHOD' => 'GET'], []) === true);
chk('do not remember: X-Requested-With script', adminRememberPageDecision(['REQUEST_METHOD' => 'GET', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], []) === false);
chk('do not remember: fetch mode cors', adminRememberPageDecision(['REQUEST_METHOD' => 'GET', 'HTTP_SEC_FETCH_MODE' => 'cors'], []) === false);
chk('do not remember: a lookup (?action=) even from an old browser', adminRememberPageDecision(['REQUEST_METHOD' => 'GET'], ['action' => 'search']) === false);
chk('a POST page load is remembered with its ordinary query string (the form page, where the draft is offered)', adminRememberPageTarget(['REQUEST_METHOD' => 'POST', 'HTTP_SEC_FETCH_MODE' => 'navigate', 'REQUEST_URI' => '/manage/users?id=5&x=1'], ['id' => '5', 'x' => '1']) === '/manage/users?id=5&x=1');
chk('a POST made by a script is not remembered', adminRememberPageTarget(['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'REQUEST_URI' => '/manage/users'], []) === null);
chk('a GET page link with ?action= (a real navigation) is remembered by its path', adminRememberPageTarget(['REQUEST_METHOD' => 'GET', 'HTTP_SEC_FETCH_MODE' => 'navigate', 'REQUEST_URI' => '/manage/setup-database?action=install'], ['action' => 'install']) === '/manage/setup-database');
chk('a GET with ?action= and no fetch mode is still treated as a lookup', adminRememberPageTarget(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/manage/x?action=search'], ['action' => 'search']) === null);
chk('a plain GET page load keeps its whole address', adminRememberPageTarget(['REQUEST_METHOD' => 'GET', 'HTTP_SEC_FETCH_MODE' => 'navigate', 'REQUEST_URI' => '/manage/users?id=5'], []) === '/manage/users?id=5');
chk('do not remember: a frame', adminRememberPageDecision(['REQUEST_METHOD' => 'GET', 'HTTP_SEC_FETCH_MODE' => 'nested-navigate'], []) === false);

echo "8 and 9 - the one shared gate\n";
$auth = strip((string)file_get_contents($web . '/manage/includes/auth.php'));
preg_match('/function requireAuth\b.*?\n\}\n/s', $auth, $m);
$ra = $m[0] ?? '';
chk('requireAuth() answers through adminSignedOutResponse() when not signed in', substr_count($ra, 'adminSignedOutResponse(') >= 2);
$afterUser = substr($ra, (int)strpos($ra, 'getCurrentUser()'));
chk('...and also in the switched-off / waiting-for-deletion branch', str_contains($afterUser, 'adminSignedOutResponse(') && str_contains($afterUser, 'logout('));
chk('the gate function exists for pages', function_exists('adminRequireSignedIn'));

/* Tree-derived: every admin file with a signed-out check. */
$exceptions = [
    'manage/print-pdf.php'    => 'accepts a Bearer token as well and answers with its own JSON',
    'manage/places-api.php'   => 'accepts a Bearer token as well and answers with its own JSON',
    'manage/editor/api.php'   => 'editor JSON API: Bearer token or cookie, its own 401 JSON shape',
    'manage/editor/api2.php'  => 'editor JSON API v2: Bearer token or cookie, its own 401 JSON shape',
];
$old = []; $other = []; $seen = 0; $gated = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web . '/manage', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (!$f->isFile() || substr($f->getFilename(), -4) !== '.php') { continue; }
    $rel = 'manage/' . ltrim(substr($f->getPathname(), strlen($web . '/manage')), '/');
    if ($rel === 'manage/includes/auth.php') { continue; }
    $code = strip((string)file_get_contents($f->getPathname()));
    if (str_contains($code, 'adminRequireSignedIn();')) { $gated++; }
    if (!preg_match_all('/if\s*\(\s*!\s*isAuthenticated\(\)\s*\)\s*\{(.{0,260}?)\}/s', $code, $mm)) { continue; }
    $seen++;
    foreach ($mm[1] as $body) {
        if (preg_match("#^\s*header\('Location: /manage/login'\);\s*exit;\s*$#", $body)) { $old[] = $rel; } else { $other[$rel] = true; }
    }
}
chk('the scan found the pages that use the shared gate (' . $gated . ') and the listed exceptions (' . $seen . ')', $gated >= 35 && $seen >= 4);
chk('no page still has its own three-line redirect: ' . implode(', ', $old), $old === []);
$unexpected = array_diff(array_keys($other), array_keys($exceptions));
chk('every other kind of signed-out check is a listed exception: ' . implode(', ', $unexpected), $unexpected === []);
$gone = array_diff(array_keys($exceptions), array_keys($other));
chk('...and no listed exception is stale: ' . implode(', ', $gone), $gone === []);
exit($fail ? 1 : 0);
