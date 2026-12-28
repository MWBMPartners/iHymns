<?php
/**
 * #2395 security review - small items 5, 6, 11, 12, 13 on the shared CSRF check.
 *
 *  5.  A form opened by person A and submitted after person B signed in on the same browser is
 *      refused (the form code now carries the person it was made for).
 *  6.  The refusal log line never carries the query string (a csrf_token could be in it).
 *  11. A Sec-Fetch-Site header that says "cross-site" or "same-site" refuses a request whose Origin
 *      looks right (the browser tells the truth about where it came from).
 *  12. X-Forwarded-Proto is honoured when working out the scheme of an ordinary form POST, and the
 *      deliberate difference between the two routes is pinned: an http Origin on an https site is refused
 *      for an ordinary form (route a2) but accepted for a script request (route b, documented).
 *  13. manage/login.php uses validateCsrfRequest() (one check, not its own copy).
 *
 * Usage: php tests/php/test-csrf-hardening.php
 */
$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ob_start();
session_save_path(sys_get_temp_dir());
require_once $web . '/manage/includes/auth.php';
$fail = 0;
function chk(string $l, bool $c): void { global $fail; fwrite(STDOUT, ($c ? '  PASS  ' : '  FAIL  ') . $l . "\n"); if (!$c) { $fail++; } }

function req(array $o): bool
{
    foreach (['HTTP_HOST','HTTP_ORIGIN','HTTP_REFERER','HTTP_X_REQUESTED_WITH','HTTPS','HTTP_X_FORWARDED_PROTO','HTTP_SEC_FETCH_SITE','HTTP_SEC_FETCH_MODE'] as $k) { unset($_SERVER[$k]); }
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI']    = '/manage/tags';
    $_SERVER['HTTP_HOST']      = $o['host'] ?? 'example.com';
    foreach (['origin' => 'HTTP_ORIGIN', 'xfp' => 'HTTP_X_FORWARDED_PROTO', 'sfs' => 'HTTP_SEC_FETCH_SITE', 'xrw' => 'HTTP_X_REQUESTED_WITH'] as $k => $h) {
        if (isset($o[$k])) { $_SERVER[$h] = $o[$k]; }
    }
    if (!empty($o['https'])) { $_SERVER['HTTPS'] = 'on'; }
    return validateCsrfRequest($o['token'] ?? null);
}

echo "11 - Sec-Fetch-Site\n";
chk('same-origin form + Sec-Fetch-Site same-origin: accepted', req(['origin' => 'https://example.com', 'https' => 1, 'sfs' => 'same-origin']));
chk('same-origin form + Sec-Fetch-Site none: accepted',        req(['origin' => 'https://example.com', 'https' => 1, 'sfs' => 'none']));
chk('same-origin form + header absent: accepted',              req(['origin' => 'https://example.com', 'https' => 1]));
chk('form whose Origin matches but Sec-Fetch-Site says cross-site: refused', !req(['origin' => 'https://example.com', 'https' => 1, 'sfs' => 'cross-site']));
chk('...same-site: refused too',                                !req(['origin' => 'https://example.com', 'https' => 1, 'sfs' => 'same-site']));
chk('script request, matching Origin, Sec-Fetch-Site cross-site: refused', !req(['origin' => 'https://example.com', 'https' => 1, 'xrw' => 'XMLHttpRequest', 'sfs' => 'cross-site']));
chk('script request, matching Origin, Sec-Fetch-Site same-origin: accepted', req(['origin' => 'https://example.com', 'https' => 1, 'xrw' => 'XMLHttpRequest', 'sfs' => 'same-origin']));

echo "12 - X-Forwarded-Proto and the two routes\n";
chk('behind a proxy (no HTTPS, X-Forwarded-Proto https): an https Origin is accepted for a form', req(['origin' => 'https://example.com', 'xfp' => 'https']));
chk('plain http site: an http Origin is accepted for a form',                                  req(['origin' => 'http://example.com']));
chk('no proxy header and no HTTPS: an https Origin is refused for a form (scheme differs)',   !req(['origin' => 'https://example.com']));
chk('https site: an http Origin is refused for an ordinary form (route a2 is strict)',        !req(['origin' => 'http://example.com', 'https' => 1]));
chk('https site: an http Origin IS accepted for a script request (route b, documented difference)', req(['origin' => 'http://example.com', 'https' => 1, 'xrw' => 'XMLHttpRequest']));

echo "5 - a form opened by A is not accepted as B\n";
initSession();
$_SESSION = [];
$_SESSION['user_id'] = 7; $_SESSION['username'] = 'ann';
$tok = csrfToken();
chk('a new form code names the person it was made for', preg_match('/^[a-f0-9]{64}\.7$/', $tok) === 1);
$_SESSION['csrf_token'] = 'x'; /* the session code changed since (stale) */
chk('stale code made for the SAME person + exact Origin: accepted', req(['origin' => 'https://example.com', 'https' => 1, 'token' => str_repeat('a', 64) . '.7']));
chk('stale code made for ANOTHER person + exact Origin: refused',  !req(['origin' => 'https://example.com', 'https' => 1, 'token' => str_repeat('a', 64) . '.9']));
chk('same, as a script request: refused',                          !req(['origin' => 'https://example.com', 'https' => 1, 'xrw' => 'XMLHttpRequest', 'token' => str_repeat('a', 64) . '.9']));
chk('an old-style code with no person on it still gets the Origin route (pages open before this change)', req(['origin' => 'https://example.com', 'https' => 1, 'token' => str_repeat('a', 64)]));
chk('a code from the signed-out login page (.0) is not blocked', req(['origin' => 'https://example.com', 'https' => 1, 'token' => str_repeat('a', 64) . '.0']));
$_SESSION = [];
$_SESSION['user_id'] = 7; $_SESSION['csrf_token'] = 'old'; $_SESSION['username'] = 'ann';
$src = (string)file_get_contents($web . '/manage/includes/auth.php');
$code = '';
foreach (token_get_all($src) as $t) { if (is_array($t)) { if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) { continue; } $code .= $t[1]; } else { $code .= $t; } }
preg_match('/function attemptLogin\b.*?\n\}\n/s', $code, $m);
chk('password sign-in discards the sign-in page\'s form code so the next one names the person', isset($m[0]) && str_contains($m[0], "unset(\$_SESSION['csrf_token'])"));

echo "6 - the log line carries no query string\n";
chk('the safe path drops the query', _csrfSafePath('/manage/tags?csrf_token=SECRET&x=1') === '/manage/tags');
chk('...and a fragment',            _csrfSafePath('/manage/tags#frag') === '/manage/tags');
chk('...and caps the length',       strlen(_csrfSafePath('/' . str_repeat('a', 500))) <= 200);
preg_match('/function _csrfLog\b.*?\n\}\n/s', $code, $m2);
chk('_csrfLog and the rejected-request log use it', isset($m2[0]) && str_contains($m2[0], '_csrfSafePath(') && !str_contains($m2[0], "substr((string)(\$_SERVER['REQUEST_URI']"));
chk('the error_log line for a rejected script request also uses it', preg_match("/error_log\(sprintf\(\s*'\[csrf\] rejected[^;]*_csrfSafePath\(/s", $code) === 1);

echo "13 - login.php uses the one check\n";
$login = (string)file_get_contents($web . '/manage/login.php');
$lc = '';
foreach (token_get_all($login) as $t) { if (is_array($t)) { if (in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true)) { continue; } $lc .= $t[1]; } else { $lc .= $t; } }
chk('login.php calls validateCsrfRequest()', str_contains($lc, 'validateCsrfRequest('));
chk('login.php has no private same-origin copy and no bare validateCsrf()', !str_contains($lc, '_loginRequestIsSameOrigin') && !preg_match('/(?<![A-Za-z_>:\$])validateCsrf\s*\(/', $lc));

exit($fail ? 1 : 0);
