<?php
/**
 * #2395 / D-105 — the admin "unused for too long" rule.
 *
 *  - The limit comes from ONE function reading the setting `admin_idle_timeout_minutes`;
 *    default 30 days (43200 minutes); nonsense falls back to the default; allowed range
 *    5 minutes .. 30 days (a longer number counts as 30 days: the sign-in itself lasts 30 days).
 *  - The decision (fresh / stale / unknown) is a pure function.
 *  - Source guards (tree-derived, comment-stripped): activity is counted inside
 *    isAuthenticated() (so EVERY admin page counts, not only requireAuth() pages), and a
 *    silent sign-back-in keeps the form code (csrf_token) while still rotating the
 *    session id.
 * Usage: php tests/php/test-admin-idle-rule.php
 */
$root = dirname(__DIR__, 2);
require_once $root . '/appWeb/public_html/manage/includes/auth.php';

$fail = [];
function chk(string $l, bool $ok): void { global $fail; if (!$ok) { $fail[] = $l; } }

chk('limit: unset → 30 days',            adminIdleLimitFromSetting(null)    === 30 * 86400);
chk('limit: empty → 30 days',            adminIdleLimitFromSetting('')      === 30 * 86400);
chk('limit: garbage → 30 days',          adminIdleLimitFromSetting('abc')   === 30 * 86400);
chk('limit: 30 minutes honoured',        adminIdleLimitFromSetting('30')    === 30 * 60);
chk('limit: below 5 minutes → default',  adminIdleLimitFromSetting('2')     === 30 * 86400);
chk('limit: 0 → default',                adminIdleLimitFromSetting('0')     === 30 * 86400);
chk('limit: negative → default',         adminIdleLimitFromSetting('-5')    === 30 * 86400);
chk('limit: above 30 days → capped at 30 days', adminIdleLimitFromSetting('999999')=== 30 * 86400);
chk('limit: a year → capped at 30 days',         adminIdleLimitFromSetting('525600')=== 30 * 86400);
chk('limit: 29 days honoured',                   adminIdleLimitFromSetting('41760') === 29 * 86400);
chk('limit: absurdly long digits → default',     adminIdleLimitFromSetting(str_repeat('9', 40)) === 30 * 86400);
chk('limit: 43200 = 30 days',            adminIdleLimitFromSetting('43200') === 30 * 86400);

chk('decision: never recorded → unknown', adminIdleDecision(0, 1000, 1800)    === 'unknown');
chk('decision: just now → fresh',         adminIdleDecision(1000, 1000, 1800) === 'fresh');
chk('decision: at the limit → fresh',     adminIdleDecision(1000, 2800, 1800) === 'fresh');
chk('decision: one second over → stale',  adminIdleDecision(1000, 2801, 1800) === 'stale');
chk('decision: clock went backwards → fresh', adminIdleDecision(5000, 1000, 1800) === 'fresh');

/* Source guards, comments stripped. */
$src  = (string)file_get_contents($root . '/appWeb/public_html/manage/includes/auth.php');
$code = '';
foreach (token_get_all($src) as $t) {
    if (is_array($t)) { if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) { continue; } $code .= $t[1]; } else { $code .= $t; }
}
function fnBody(string $code, string $name): string {
    if (!preg_match('/function\s+' . preg_quote($name, '/') . '\s*\([^)]*\)[^{]*\{/', $code, $m, PREG_OFFSET_CAPTURE)) { return ''; }
    $i = $m[0][1] + strlen($m[0][0]); $d = 1; $n = strlen($code); $s = $i;
    while ($i < $n && $d > 0) { $c = $code[$i++]; if ($c === '{') { $d++; } elseif ($c === '}') { $d--; } }
    return substr($code, $s, $i - $s);
}
$isAuth = fnBody($code, 'isAuthenticated');
chk('isAuthenticated() counts activity (every admin page)', str_contains($isAuth, 'adminSessionTouch') );
$touch = fnBody($code, 'adminSessionTouch');
chk('touch sets last_activity', str_contains($touch, "\$_SESSION['last_activity']"));
chk('limit is read once when the session is created, not on every page', str_contains(fnBody($code, 'adoptApiTokenSession'), "\$_SESSION['admin_idle_limit']") && !str_contains(fnBody($code, 'adminIdleLimitSeconds'), 'getAppSetting'));
chk('stale path keeps the form code across the silent sign-back-in', str_contains($touch, "\$keepCsrf") && str_contains($touch, "\$_SESSION['csrf_token'] = \$keepCsrf"));
chk('stale path still rotates the session id', str_contains($touch, 'session_regenerate_id(true)'));
chk('form code only restored for the SAME person', str_contains($touch, '$kickedUserId'));
chk('requireAuth() no longer has its own 30-minute wipe', !str_contains(fnBody($code, 'requireAuth'), 'IDLE_TIMEOUT_SECONDS'));
chk('the fixed 30-minute constant is gone', !str_contains($code, "define('IDLE_TIMEOUT_SECONDS'"));

/* #2408 item 2: the renewal lives in ONE helper shared by adopting a sign-in and by reusing it at password entry. */
$adopt = fnBody($code, 'adoptApiTokenSession');
$slide = fnBody($code, 'adminSlideSignInExpiry');
$reuse = fnBody($code, 'adminReuseOwnLiveSignIn');
$posUpd = strpos($slide, 'UPDATE tblApiTokens SET ExpiresAt');
$posCk  = strpos($slide, 'setAuthTokenCookie(');
chk('both adopting and reusing a sign-in renew it through the one helper', str_contains($adopt, 'adminSlideSignInExpiry(') && str_contains($reuse, 'adminSlideSignInExpiry('));
chk('renewing the database row also renews the browser cookie (#2395)', $posUpd !== false && $posCk !== false && $posCk > $posUpd);
chk('...only when the row really was renewed', str_contains($slide, 'affected_rows'));
chk('...with the same new expiry as the row', preg_match('/setAuthTokenCookie\(\$token,\s*\$newCapTs\)/', $slide) === 1);
chk('...and only a still-live sign-in is renewed', str_contains($slide, 'ExpiresAt > ?'));

/* Re-check findings 10 and 17 (#2395, D-106): the settings card must say what the length covers, and its number
   box must follow the unit (30 days = 43200 minutes = 720 hours; 5 minutes is the smallest). */
$cfg = (string)file_get_contents($root . '/appWeb/public_html/manage/configuration.php');
$cardStart = (int)strpos($cfg, 'id="admin-idle"');
$card = substr($cfg, $cardStart, 6500);
chk('the card says the length covers the /manage pages only', str_contains($card, '/manage') && stripos($card, 'only') !== false && stripos($card, 'api') !== false);
chk('the number box gets its largest value from the unit (server side)', preg_match('/name="admin_idle_amount".{0,400}?max="<\?=/s', $card) === 1);
chk('...and a smallest value (5 minutes)', preg_match('/name="admin_idle_amount".{0,400}?min="<\?=/s', $card) === 1);
chk('...and changing the unit changes the limits (script)', str_contains($card, 'admin_idle_unit') && str_contains($card, 'addEventListener') && str_contains($card, '43200'));

if ($fail) { fwrite(STDERR, "FAIL:\n  - " . implode("\n  - ", $fail) . "\n"); exit(1); }
echo "PASS: admin idle rule (#2395, D-105).\n";
