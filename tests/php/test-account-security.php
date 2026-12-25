<?php

declare(strict_types=1);

/**
 * iHymns - security emails with a "This wasn't me" link (#2300, plan phase W4, D-035/D-036)
 * ============================================================================
 *
 * ELI5
 * ----
 * Checks that every important account change tells the person by email, that the email's button is
 * safe (opening the link changes nothing, it works once, it expires, it is hashed), and that no
 * text we send ever describes a weakness.
 *
 * Detailed (rule #34: lists come from the tree, never typed here)
 *  1. PURE: link shape, hash, the wording of every event, the reason list.
 *  2. TREE: every UPDATE of tblUsers that sets PasswordHash or Username is found by scanning
 *     appWeb/public_html; the code around it must call accountSecurityNotify() or be on a short
 *     reason list. Every caller of accountProfileApply() must send the change emails, and those
 *     must make the notice to the old address. The core claims a link with ONE conditional UPDATE,
 *     stores only a hash, ends sign-ins through the one door, builds links from appCanonicalHost(),
 *     and has an hourly cap and an attempt limit. The page and module change nothing on load. The
 *     schema's event list equals the code's. PHP and JS reason lists match (rule #35). The API
 *     case, the page, the router, the docs and the templates are all present. No banned
 *     weakness-words appear in any text the person sees.
 *  3. REAL DATABASE (IHYMNS_TEST_DSN; a SKIP is printed loudly, never a silent pass): make, expire,
 *     cap, put-back-an-email rules, the unusable-link answers. The full success path (sign-ins
 *     ended, reset link sent) needs the whole account stack and email service: NOT RUN here.
 *
 *   php tests/php/test-account-security.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
require_once $web . '/includes/account_security_notice.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}
function stripc(string $src): string
{
    $o = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) { $o .= in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($t[1], "\n")) : $t[1]; } else { $o .= $t; }
    }
    return $o;
}

echo "1. the pure rules\n";
chk('a link token is 64 lower-case hex characters', accountSecurityTokenShapeOk(str_repeat('a', 64)) && !accountSecurityTokenShapeOk(str_repeat('A', 64)) && !accountSecurityTokenShapeOk(str_repeat('a', 63)) && !accountSecurityTokenShapeOk('') && !accountSecurityTokenShapeOk(str_repeat('a', 64) . '/'));
chk('only the sha256 is kept', accountSecurityHash('x') === hash('sha256', 'x') && strlen(accountSecurityHash('x')) === 64);
chk('there are four events and each has its own words', count(ACCOUNT_SECURITY_EVENTS) === 4 && count(array_unique(array_map(fn($e) => accountSecurityNoticeWording($e)['subject'], ACCOUNT_SECURITY_EVENTS))) === 4);
chk('a reset, an admin change and a self change read differently', accountSecurityNoticeWording('password_change', 'reset')['subject'] !== accountSecurityNoticeWording('password_change', 'self')['subject']
    && str_contains(accountSecurityNoticeWording('password_change', 'admin')['sentence'], 'administrator'));
chk('the link lasts 7 days, 5 notices an hour, 10 wrong tries', ACCOUNT_SECURITY_LINK_DAYS === 7 && ACCOUNT_SECURITY_MAX_PER_HOUR === 5 && ACCOUNT_SECURITY_MAX_FAILURES === 10);
chk('the reason words are exactly the five we answer with', ACCOUNT_SECURITY_REASONS === ['secured', 'link_invalid', 'link_unusable', 'rate_limited', 'try_again']);

echo "2. the tree\n";
$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->isFile() && substr($f->getFilename(), -4) === '.php' && !str_contains($f->getPathname(), '/lib/') && !str_contains($f->getPathname(), '/vendor/')) {
        $files[] = $f->getPathname();
    }
}
/* Every UPDATE of tblUsers that sets a password or a username, and the code around it. */
$EXEMPT = [
    'appWeb/public_html/includes/account_lifecycle.php' => 'the eraser: the account is being removed or anonymised, there is no person left to tell',
];
$sites = [];
foreach ($files as $path) {
    $src = stripc((string)file_get_contents($path));
    if (!preg_match_all('/UPDATE\s+`?tblUsers`?\s+SET\b([^;]*?)\bWHERE/is', $src, $m, PREG_OFFSET_CAPTURE)) { continue; }
    foreach ($m[1] as $hit) {
        if (!preg_match('/\b(PasswordHash|Username)\s*=/i', $hit[0])) { continue; }
        $pos = $hit[1];
        preg_match_all('/\n\s*(?:function\s+\w+\s*\(|case\s+\'[A-Za-z_]+\'\s*:)/', $src, $mk, PREG_OFFSET_CAPTURE);
        $start = 0; $end = strlen($src);
        foreach ($mk[0] as $mm) {
            if ($mm[1] <= $pos) { $start = $mm[1]; } else { $end = $mm[1]; break; }
        }
        $sites[] = [str_replace($repo . '/', '', $path), substr($src, $start, $end - $start)];
    }
}
chk('the scan found the password and username writers (so it can find others)', count($sites) >= 5, 'found ' . count($sites));
$missing = [];
foreach ($sites as [$file, $region]) {
    if (isset($EXEMPT[$file])) { continue; }
    if (!str_contains($region, 'accountSecurityNotify(')) { $missing[] = $file; }
}
chk('every password or username change tells the person (or is on the reason list)', $missing === [], implode(', ', $missing));
foreach ($EXEMPT as $file => $why) {
    $used = false;
    foreach ($sites as [$f]) { if ($f === $file) { $used = true; } }
    chk("the reason-list entry still matches a real write: $file", $used);
}

$profile = stripc((string)file_get_contents($web . '/includes/account_profile.php'));
$sendFn = substr($profile, strpos($profile, 'function accountProfileSendChangeEmails('));
chk('the email-change emails make the notice to the OLD address through the one core', str_contains($sendFn, "accountSecurityNotify(\$userId, 'email_change'") && str_contains($sendFn, "'oldEmail' => \$oldEmail"));
$callers = 0; $unsent = [];
foreach ($files as $path) {
    $src = stripc((string)file_get_contents($path));
    if (str_contains($path, 'includes/account_profile.php')) { continue; }
    if (preg_match('/\baccountProfileApply\(/', $src)) {
        $callers++;
        if (!str_contains($src, 'accountProfileSendChangeEmails(')) { $unsent[] = str_replace($repo . '/', '', $path); }
    }
}
chk('there are callers of the address-change core, and each sends the change emails', $callers >= 2 && $unsent === [], implode(', ', $unsent));
chk('putting an address back is part of the profile core, not a second writer', str_contains($profile, 'function accountProfileRestoreEmail(') && substr_count($profile, 'EmailVerified = 0') >= 2);

$core = stripc((string)file_get_contents($web . '/includes/account_security_notice.php'));
chk('the link is claimed with ONE conditional UPDATE (single use, not expired)', (bool)preg_match('/UPDATE tblAccountSecurityTokens SET UsedAt = \? WHERE TokenHash = \? AND UsedAt IS NULL AND ExpiresAt > \?/', $core) && str_contains($core, 'affected_rows === 1'));
chk('only the hash is stored, never the token', str_contains($core, '$hash = accountSecurityHash($token)') && !preg_match('/INSERT INTO tblAccountSecurityTokens[^;]*\$token\b/', $core));
chk('the expiry comes from the 7-day constant', str_contains($core, 'ACCOUNT_SECURITY_LINK_DAYS * 86400'));
chk('sign-ins are ended through the one door and nothing else', str_contains($core, 'apiTokenRevokeAllForUser(') && !preg_match('/(DELETE FROM|UPDATE)\s+tblApiTokens/i', $core) && !preg_match('/tblAccountEnrolKeys/', $core));
chk('the old address is put back through the profile core, not by hand', str_contains($core, 'accountProfileRestoreEmail(') && !preg_match('/UPDATE\s+tblUsers\s+SET\s+Email/i', $core));
chk('an address is put back only when this was the latest change', str_contains($core, "Event = 'email_change' AND CreatedAt >"));
chk('the new-password link is sent only to an address known to be the person\'s', str_contains($core, '$resetTo') && str_contains($core, "\$resetTo = \$prev;") && str_contains($core, "\$resetTo = trim((string)\$user['Email']);"));
chk('the link is built from the allow-listed host, never the request Host header', str_contains($core, 'appCanonicalHost()') && !str_contains($core, 'HTTP_HOST'));
chk('the hourly cap and the attempt limit are applied', str_contains($core, 'accountSecurityNoticeAllowed($db, $userId)') && str_contains($core, 'accountSecurityRateLimited($db, $clientIp)') && strpos($core, 'accountSecurityRateLimited($db, $clientIp)') < strpos($core, 'UPDATE tblAccountSecurityTokens SET UsedAt = ?'));
chk('a failed action gives the link back so the button can be pressed again', str_contains($core, 'SET UsedAt = NULL WHERE TokenHash = ?'));
chk('sending is best effort and never throws', preg_match('/function accountSecurityNotify\(.*?catch \(\\\\Throwable \$e\)/s', $core) === 1);
chk('an un-migrated site still sends the notice, without the button', str_contains($core, 'accountSecurityTableReady($db)') && str_contains($core, "\$link = '';"));
chk('the times in the email are UTC and say so', str_contains($core, "gmdate('j F Y, H:i') . ' UTC'"));

$api = stripc((string)file_get_contents($web . '/api.php'));
$cs = strpos($api, "case 'account_security_report':");
$ce = strpos($api, "case 'auth_verify_email':", $cs);
$case = substr($api, $cs, $ce - $cs);
chk('the API case exists, wants POST, and goes through the core', $cs !== false && str_contains($case, "!== 'POST'") && str_contains($case, '405') && str_contains($case, 'accountSecurityReport('));
chk('the API answers with the status and reason from the core', str_contains($case, "'reason' => \$secResult['reason']") && str_contains($case, "(int)\$secResult['status']"));
chk('the button is not behind the saving-paused brake (it ends sign-ins)', !str_contains($case, 'accountWritesRefuseIfOff'));
chk('the API case holds no SQL of its own', !preg_match('/\b(UPDATE|DELETE|INSERT)\b/', $case));
$pageCase = substr($api, strpos($api, "case 'account-security':"), 700);
chk('the page case serves the static fragment', str_contains($pageCase, 'account-security.php'));
$cacheable = substr($api, strpos($api, '$_cacheablePages = ['), 1500);
chk('the page is not in the shared cache list', !str_contains($cacheable, "'account-security'"));

$page = stripc((string)file_get_contents($web . '/includes/pages/account-security.php'));
chk('the page changes nothing on load: no form, no script, no database, no query read', !preg_match('/<form|<script|getDbMysqli|\$_GET|\$_POST|\$_REQUEST/i', $page));
chk('the page has one real button and a polite result area', substr_count($page, '<button type="button"') === 1 && str_contains($page, 'aria-live="polite"'));
$js = (string)file_get_contents($web . '/js/modules/account-security.js');
$jsCode = preg_replace('#/\*.*?\*/#s', '', $js);
chk('the module sends the request only inside the button\'s click handler', strpos($jsCode, "addEventListener('click'") !== false && strpos($jsCode, 'apiFetch(') > strpos($jsCode, "addEventListener('click'") && substr_count($jsCode, 'apiFetch(') === 1);
chk('the module uses the shared client and the POST action, and reads the token from the address', str_contains($jsCode, "from '../utils/api-client.js'") && str_contains($jsCode, 'account_security_report') && str_contains($jsCode, 'window.location.search'));
chk('the module never writes the token anywhere', !preg_match('/localStorage|sessionStorage|document\.cookie|console\./', $jsCode));
preg_match("/ACCOUNT_SECURITY_REASONS = \[(.*?)\]/s", $js, $jm);
$jsReasons = array_map(fn($x) => trim($x, " '\""), explode(',', $jm[1] ?? ''));
chk('the browser and the server list the same reason words (rule #35)', $jsReasons === ACCOUNT_SECURITY_REASONS);
chk('the module branches on status and reason, never on a sentence', str_contains($jsCode, "status === 410 && reason === 'link_unusable'") && str_contains($jsCode, "status === 429 && reason === 'rate_limited'") && !preg_match('/\.error\b/', $jsCode));
$router = (string)file_get_contents($web . '/js/modules/router.js');
chk('the router knows the route, the title and wires the module as a real import (rule #30)', str_contains($router, "case 'account-security':") && str_contains($router, "'account-security': 'Secure Your Account") && str_contains($router, "import('./account-security.js')"));
$index = (string)file_get_contents($web . '/index.php');
chk('the page is titled and kept out of search results', (bool)preg_match("#'/account-security'\s*=>\s*'Secure Your Account'#", $index));
chk('the page is not in the sitemap', !str_contains((string)file_get_contents($web . '/sitemap.xml.php'), 'account-security'));

$schema = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
preg_match("/tblAccountSecurityTokens \(.*?Event\s+VARCHAR\(30\).*?COMMENT '([a-z_ |]+) -/s", $schema, $sm);
$schemaEvents = array_map('trim', explode('|', $sm[1] ?? ''));
chk('the schema lists the same events as the code', $schemaEvents === ACCOUNT_SECURITY_EVENTS, implode(',', $schemaEvents));

foreach (['html', 'txt'] as $ext) {
    chk("the notice template exists ($ext)", is_file($web . "/includes/email-templates/account-security-notice.$ext.php"));
    chk("the old one-purpose notice template is gone ($ext)", !is_file($web . "/includes/email-templates/email-changed-notice.$ext.php"));
}
$stale = [];
foreach ($files as $path) { if (str_contains((string)file_get_contents($path), "'email-changed-notice'")) { $stale[] = $path; } }
chk('nothing still sends the old template', $stale === []);
$html = (string)file_get_contents($web . '/includes/email-templates/account-security-notice.html.php');
chk('the email has the button and the plain address fallback, and says it works once', str_contains($html, "This wasn't me") && str_contains($html, 'copy and paste') && str_contains($html, 'works once'));

$docs = (string)file_get_contents($web . '/api-docs.yaml');
$ds = strpos($docs, 'action=account_security_report:');
chk('api-docs.yaml documents the action with every reason word', $ds !== false && (function () use ($docs, $ds) {
    $slice = substr($docs, $ds, 5000);
    foreach (ACCOUNT_SECURITY_REASONS as $r) { if (!str_contains($slice, $r)) { return false; } }
    return true;
})());

echo "no text describes a weakness (neutral wording only)\n";
$banned = ['vulnerab', 'exploit', 'weakness', 'flaw', 'loophole', 'insecure', 'was hacked', 'attacker', 'hijack', 'breach', 'could have been taken', 'bug', 'fault', 'defect'];
$texts = [
    'core' => (string)file_get_contents($web . '/includes/account_security_notice.php'),
    'html' => $html,
    'txt'  => (string)file_get_contents($web . '/includes/email-templates/account-security-notice.txt.php'),
    'page' => (string)file_get_contents($web . '/includes/pages/account-security.php'),
    'js'   => $js,
];
foreach ($texts as $name => $t) {
    /* Only the words a person can see: strings, not code comments. */
    $visible = strtolower(preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $t));
    $hit = '';
    foreach ($banned as $b) { if (preg_match('/\b' . preg_quote($b, '/') . '/', $visible)) { $hit = $b; break; } }
    chk("no banned word in the $name text", $hit === '', $hit);
}

echo "a real database\n";
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - the real-rows checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit($fail === 0 ? 0 : 1);
}
$hh = '127.0.0.1'; $pt = 3306; $us = 'root'; $pw = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $val] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $hh = $val; } if ($k === 'port') { $pt = (int)$val; } if ($k === 'user') { $us = $val; } if ($k === 'pass') { $pw = $val; }
}
mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($hh, $us, $pw, '', $pt);
if ($db->connect_errno) {
    echo "  SKIP  cannot connect - the real-rows checks did NOT run.\n";
    exit($fail === 0 ? 0 : 1);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2300_security';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query($schema);
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
if (!function_exists('logActivity')) {
    function logActivity(string $a, string $t, string $id, array $d = [], string $o = 'success', ?int $u = null): void { $GLOBALS['__log'][] = [$a, $d]; }
}
if (!function_exists('loginAttemptsInsert')) {
    function loginAttemptsInsert(\mysqli $db, string $ip, string $username, bool $success, string $action): void
    {
        $s = $success ? 1 : 0;
        $st = $db->prepare('INSERT INTO tblLoginAttempts (IpAddress, Username, Success, AttemptedAt) VALUES (?, ?, ?, NOW())');
        $st->bind_param('ssi', $ip, $username, $s);
        $st->execute();
        $st->close();
    }
}
require_once $web . '/includes/account_profile.php';
$db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, EmailVerified, PasswordHash, Role) VALUES (1,'u1','One','new@x.org',1,'h','user'),(2,'u2','Two','two@x.org',1,'h','user')");

chk('the table is found', accountSecurityTableReady($db));
$t = accountSecurityMakeToken($db, 1, 'email_change', 'old@x.org');
chk('a token is made, 64 hex, and only its hash is in the table', $t !== null && accountSecurityTokenShapeOk($t)
    && (int)$db->query("SELECT COUNT(*) FROM tblAccountSecurityTokens WHERE TokenHash = '" . accountSecurityHash($t) . "'")->fetch_row()[0] === 1
    && (int)$db->query("SELECT COUNT(*) FROM tblAccountSecurityTokens WHERE TokenHash = '$t'")->fetch_row()[0] === 0);
chk('an event we do not know makes no token', accountSecurityMakeToken($db, 1, 'something_else') === null);
for ($i = 0; $i < 4; $i++) { accountSecurityMakeToken($db, 1, 'password_change'); }
chk('the fifth notice in an hour is the last one allowed', !accountSecurityNoticeAllowed($db, 1) && accountSecurityNoticeAllowed($db, 2));

/* The deletion-request email and the "cancelled" email each have their own allowance (3 in 24 hours). */
chk('the deletion-request email is allowed even when the hourly cap is full', accountSecurityDeletionNoticeAllowed($db, 1));
for ($i = 0; $i < 3; $i++) { accountSecurityMakeToken($db, 1, 'deletion_request'); }
chk('the fourth deletion-request email in 24 hours is not allowed, and another account is unaffected', !accountSecurityDeletionNoticeAllowed($db, 1) && accountSecurityDeletionNoticeAllowed($db, 2));
chk('deletion-request rows do not count towards the hourly cap', accountSecurityNoticeAllowed($db, 2));
$c1 = [accountSecurityCancelledNoticeClaim($db, 2), accountSecurityCancelledNoticeClaim($db, 2), accountSecurityCancelledNoticeClaim($db, 2), accountSecurityCancelledNoticeClaim($db, 2)];
chk('three "cancelled" emails are claimed in 24 hours, the fourth is not', $c1 === [true, true, true, false], json_encode($c1));
chk('the "cancelled" claims do not use up the hourly cap', accountSecurityNoticeAllowed($db, 2) && accountSecurityCancelledNoticeClaim($db, 1) === true);

$r = accountSecurityReport($db, 'nonsense', '10.0.0.1');
chk('a malformed link is 400 link_invalid', !$r['ok'] && $r['status'] === 400 && $r['reason'] === 'link_invalid');
$r = accountSecurityReport($db, str_repeat('c', 64), '10.0.0.1');
chk('an unknown link is 410 link_unusable', !$r['ok'] && $r['status'] === 410 && $r['reason'] === 'link_unusable');
$db->query("INSERT INTO tblAccountSecurityTokens (TokenHash, UserId, Event, CreatedAt, ExpiresAt) VALUES ('" . accountSecurityHash(str_repeat('d', 64)) . "', 1, 'password_change', NOW() - INTERVAL 9 DAY, NOW() - INTERVAL 2 DAY)");
$r = accountSecurityReport($db, str_repeat('d', 64), '10.0.0.1');
chk('an expired link is 410 link_unusable', !$r['ok'] && $r['status'] === 410);
$db->query("INSERT INTO tblAccountSecurityTokens (TokenHash, UserId, Event, CreatedAt, ExpiresAt, UsedAt) VALUES ('" . accountSecurityHash(str_repeat('e', 64)) . "', 1, 'password_change', NOW(), NOW() + INTERVAL 2 DAY, NOW())");
$r = accountSecurityReport($db, str_repeat('e', 64), '10.0.0.1');
chk('a used link is 410 link_unusable', !$r['ok'] && $r['status'] === 410);
for ($i = 0; $i < 12; $i++) { accountSecurityReport($db, str_repeat('f', 64), '10.0.0.9'); }
$r = accountSecurityReport($db, str_repeat('f', 64), '10.0.0.9');
chk('too many wrong tries from one address is 429 rate_limited', !$r['ok'] && $r['status'] === 429 && $r['reason'] === 'rate_limited');

$res = accountProfileRestoreEmail($db, 1, 'two@x.org');
chk('putting back an address another account uses is refused', !$res['ok'] && $res['reason'] === 'email_in_use');
$res = accountProfileRestoreEmail($db, 1, 'old@x.org');
$row = $db->query('SELECT Email, EmailVerified FROM tblUsers WHERE Id = 1')->fetch_assoc();
chk('the earlier address comes back, unconfirmed', $res['ok'] && $row['Email'] === 'old@x.org' && (int)$row['EmailVerified'] === 0);
$res = accountProfileRestoreEmail($db, 1, 'OLD@x.org');
chk('putting back the address already there is a no-op', $res['ok'] && $res['reason'] === 'already_set');
echo "  NOT RUN  the full button (sign-ins ended, reset link emailed) needs the account stack and a mail service\n";
$db->query("DROP DATABASE `{$name}`");
exit($fail === 0 ? 0 : 1);
