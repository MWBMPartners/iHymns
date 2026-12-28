<?php

declare(strict_types=1);

/**
 * iHymns - invite-only alpha / beta, decided by user group (#2419, D-133)
 * ============================================================================
 *
 * ELI5: the invite-only switch for the early-tester sites was disconnected (a bare "return"
 * at the top of the gate). It is now reconnected: OFF by default, one tick per site, and when
 * on, only global admins and members of a user group with that site ticked get in.
 *
 * Part 1 (no database) - the pure rule's truth table, and the wiring read from the tree:
 *   the gate no longer returns early before it asks the switch; only ONE file writes the
 *   setting; the old single switch and the old role rows are not used by the gate.
 * Part 2 (needs IHYMNS_TEST_DSN, else SKIP = NOT RUN) - real rows: the Insiders group,
 *   a membership that has ended, a person in no group, a global admin.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-channel-gate-sites.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}
function stripC(string $src): string
{
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) {
            if (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) { $out .= str_repeat("\n", substr_count($t[1], "\n")); continue; }
            $out .= $t[1];
        } else { $out .= $t; }
    }
    return $out;
}

$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/channel_gate_sites.php';

echo "Part 1: the rule and the wiring\n";
chk('switch off: everyone passes, even a signed-out visitor', channelGateDecide(false, null, false) === 'open');
chk('switch on: a global admin always passes', channelGateDecide(true, 'global_admin', false) === 'admin');
chk('switch on: a person in an allowed group passes', channelGateDecide(true, 'user', true) === 'group');
chk('switch on: a signed-in person in no allowed group is turned away', channelGateDecide(true, 'admin', false) === 'deny');
chk('switch on: a signed-out visitor is turned away', channelGateDecide(true, null, false) === 'deny');
chk('only alpha and beta can be listed; the live site never is', channelGateNormaliseSites(['production', 'beta', 'x', 'ALPHA', 'alpha']) === ['alpha', 'beta']);
chk('the stored text is never empty', channelGateCsv([]) === 'none' && channelGateCsv(['beta']) === 'beta');
chk('off by default: no setting means off for both sites', !channelGateOnFor('alpha', static fn($k, $d) => $d) && !channelGateOnFor('beta', static fn($k, $d) => $d));
chk('per site: alpha on, beta off', channelGateOnFor('alpha', static fn($k, $d) => 'alpha') && !channelGateOnFor('beta', static fn($k, $d) => 'alpha'));
chk('the live site is never gated, even with a hostile value', !channelGateOnFor('production', static fn($k, $d) => 'alpha,beta,production'));
chk('an unreadable setting leaves the site open', !channelGateOnFor('alpha', static function ($k, $d) { throw new RuntimeException('down'); }));

$gateSrc = stripC((string)file_get_contents($web . '/includes/channel_gate.php'));
chk('the gate function was found', (bool)preg_match('/function enforceChannelGate\([^)]*\): void\s*\{(.*?)\n\}\n/s', $gateSrc, $m));
$body = $m[1] ?? '';
$pos  = strpos($body, 'channelGateOnFor');
chk('the gate asks the per-site switch', $pos !== false);
$head = $pos === false ? $body : substr($body, 0, $pos);
$bare = false; $depth = 0;
foreach (token_get_all('<?php ' . $head) as $t) {
    $s = is_array($t) ? $t[1] : $t;
    if ($s === '{') { $depth++; } elseif ($s === '}') { $depth--; }
    elseif (is_array($t) && $t[0] === T_RETURN && $depth === 0) { $bare = true; }
}
chk('nothing returns unconditionally before the switch is asked (the old disabled state)', !$bare);
chk('the gate decides through channelGateDecide and the group check', str_contains($body, 'channelGateDecide(') && str_contains($body, 'userGroupAllowsSite('));
chk('the gate no longer uses the retired role rows or the old single switch',
    !str_contains($gateSrc, 'access_alpha') && !str_contains($gateSrc, 'access_beta') && !str_contains($gateSrc, 'isChannelGateEnabled'));

/* Tree-derived: which files mention the row / write it. */
$writers = []; $oldUsers = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (!$f->isFile() || $f->getExtension() !== 'php') { continue; }
    $src = stripC((string)file_get_contents($f->getPathname()));
    $rel = str_replace($repo . '/', '', $f->getPathname());
    if (preg_match('/CHANNEL_GATE_SITES_KEY|channel_gate_channels/', $src) && preg_match('/setAppSetting\s*\(/', $src)) { $writers[] = $rel; }
    if (preg_match('/channel_gate_enabled|isChannelGateEnabled|setChannelGateEnabled/', $src)) { $oldUsers[] = $rel; }
}
chk('exactly one file writes the invite-only setting', $writers === ['appWeb/public_html/includes/channel_gate_sites.php'], implode(', ', $writers));
chk('nothing reads or writes the old single invite-only switch', $oldUsers === [], implode(', ', $oldUsers));
$ent = stripC((string)file_get_contents($web . '/manage/entitlements.php'));
chk('the Staff permissions page saves through the one save function, which uses the one writer',
    str_contains($ent, 'channelGateSaveWithEntitlements(') && !str_contains($ent, 'channelGateSetSites(')
    && preg_match('/function channelGateSaveWithEntitlements.*?channelGateSetSites\(/s', stripC((string)file_get_contents($web . '/includes/channel_gate_sites.php'))) === 1);
chk('the Staff permissions page says it is connected, not "not connected"',
    !preg_match('/not connected/i', (string)file_get_contents($web . '/manage/entitlements.php')));

echo "\nPart 2: real rows\n";
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - the real-rows checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    echo $fail === 0 ? "\nOK (part 1 only)\n" : "\n$fail FAILED\n";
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
    echo $fail === 0 ? "\nOK (part 1 only)\n" : "\n$fail FAILED\n";
    exit($fail === 0 ? 0 : 1);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2419_channel_gate';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
$GLOBALS['_mysqliConnection'] = $db;
require_once $web . '/includes/user_groups.php';

function mkUser(\mysqli $db, string $name, string $role): int
{
    $st = $db->prepare('INSERT INTO `tblUsers` (`Username`, `Role`) VALUES (?, ?)');
    $st->bind_param('ss', $name, $role);
    $st->execute();
    return (int)$db->insert_id;
}
function addTo(\mysqli $db, int $u, int $g, ?string $ends): void
{
    $st = $db->prepare('INSERT INTO `tblUserGroupMemberships` (`UserId`, `GroupId`, `EndsAt`) VALUES (?, ?, ?)');
    $st->bind_param('iis', $u, $g, $ends);
    $st->execute();
}
$ins = (int)$db->query("SELECT `Id` FROM `tblUserGroups` WHERE `GroupKey` = 'mwbm-insiders'")->fetch_row()[0];
chk('the MWBM Insiders group exists with Alpha and Beta ticked',
    $ins > 0 && (int)$db->query("SELECT `AccessAlpha` + `AccessBeta` FROM `tblUserGroups` WHERE `Id` = $ins")->fetch_row()[0] === 2);
$db->query("INSERT INTO `tblUserGroups` (`Name`, `AccessAlpha`, `AccessBeta`) VALUES ('Alpha only', 1, 0), ('Nobody', 0, 0)");
$alphaOnly = (int)$db->query("SELECT `Id` FROM `tblUserGroups` WHERE `Name` = 'Alpha only'")->fetch_row()[0];
$nobody    = (int)$db->query("SELECT `Id` FROM `tblUserGroups` WHERE `Name` = 'Nobody'")->fetch_row()[0];

$uIns = mkUser($db, 'insider', 'user');       addTo($db, $uIns, $ins, null);
$uEnd = mkUser($db, 'ended', 'user');         addTo($db, $uEnd, $ins, '2000-01-01 00:00:00');
$uFut = mkUser($db, 'future', 'user');        addTo($db, $uFut, $ins, '2999-01-01 00:00:00');
$uA   = mkUser($db, 'alphaonly', 'user');     addTo($db, $uA, $alphaOnly, null);
$uNo  = mkUser($db, 'nogroup', 'admin');
$uNb  = mkUser($db, 'nobodygroup', 'user');   addTo($db, $uNb, $nobody, null);

chk('an Insiders member may reach alpha and beta', userGroupAllowsSite($db, $uIns, 'alpha') && userGroupAllowsSite($db, $uIns, 'beta'));
chk('a membership that has ended lets nobody in', !userGroupAllowsSite($db, $uEnd, 'alpha') && !userGroupAllowsSite($db, $uEnd, 'beta'));
chk('a membership with a future end date still works', userGroupAllowsSite($db, $uFut, 'alpha'));
chk('a group with only Alpha ticked admits to alpha, not beta', userGroupAllowsSite($db, $uA, 'alpha') && !userGroupAllowsSite($db, $uA, 'beta'));
chk('a person in no group (even an admin) is not let in by a group', !userGroupAllowsSite($db, $uNo, 'alpha'));
chk('a group with nothing ticked admits nobody', !userGroupAllowsSite($db, $uNb, 'alpha') && !userGroupAllowsSite($db, $uNb, 'beta'));
chk('the live site is not a gateable site: always "no"', !userGroupAllowsSite($db, $uIns, 'production'));
chk('an unknown site or person is "no"', !userGroupAllowsSite($db, $uIns, 'x') && !userGroupAllowsSite($db, 999999, 'alpha'));

/* The whole decision, against real rows. */
$decide = static function (int $u, string $role, string $site) use ($db): string {
    return channelGateDecide(true, $role, $role === 'global_admin' ? false : userGroupAllowsSite($db, $u, $site));
};
chk('end to end: insider in, ended member out, no-group admin out, global admin in',
    $decide($uIns, 'user', 'alpha') === 'group' && $decide($uEnd, 'user', 'alpha') === 'deny'
    && $decide($uNo, 'admin', 'alpha') === 'deny' && $decide(0, 'global_admin', 'beta') === 'admin');

/* The one writer. */
$on = channelGateSetSites($db, ['beta', 'production', 'junk']);
$row = $db->query("SELECT `SettingValue` FROM `tblAppSettings` WHERE `SettingKey` = 'channel_gate_channels'")->fetch_row();
chk('the writer keeps only alpha/beta and stores the list', $on === ['beta'] && ($row[0] ?? '') === 'beta');
channelGateSetSites($db, []);
$row = $db->query("SELECT `SettingValue` FROM `tblAppSettings` WHERE `SettingKey` = 'channel_gate_channels'")->fetch_row();
chk('switching everything off stores "none", never an empty string', ($row[0] ?? '') === 'none');
chk('a fresh install has the switch off for both sites', channelGateSitesNow() === []);

/* ---- Part 3 (review S2): real requests through the gate, one fresh PHP process each ---- */
echo "\nPart 3: the gate page, as a visitor receives it\n";
channelGateSetSites($db, ['alpha']);
$portN = preg_match('/port=(\d+)/', $dsn, $pm) ? (int)$pm[1] : 3306;
function gateRequest(string $name, int $port, ?string $cookie): string
{
    $code = '$_SERVER["SCRIPT_FILENAME"]="t";$_SERVER["HTTP_HOST"]="alpha.example.test";$_SERVER["DOCUMENT_ROOT"]="/x/public_html_dev";'
          . ($cookie !== null ? '$_COOKIE["ihymns_auth"]=' . var_export($cookie, true) . ';' : '')
          . 'require ' . var_export(dirname(__DIR__, 2) . '/appWeb/public_html/includes/db_mysql.php', true) . ';'
          . '$d=new mysqli("127.0.0.1","root","",' . var_export($name, true) . ',' . $port . ');$d->set_charset("utf8mb4");$GLOBALS["_mysqliConnection"]=$d;'
          . 'require ' . var_export(dirname(__DIR__, 2) . '/appWeb/public_html/includes/channel_gate.php', true) . ';'
          . 'ob_start();enforceChannelGate("Alpha");echo "[[PASSED THROUGH]]";echo ob_get_clean();';
    return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1');
}
$mkToken = static function (int $uid) use ($db): string {
    $raw = bin2hex(random_bytes(32));
    $h = hash('sha256', $raw);
    $st = $db->prepare('INSERT INTO `tblApiTokens` (`Token`, `UserId`, `ExpiresAt`) VALUES (?, ?, ?)');
    $exp = gmdate('Y-m-d H:i:s', time() + 3600);
    $st->bind_param('sis', $h, $uid, $exp);
    $st->execute();
    return $raw;
};
$tokNo  = $mkToken($uNo);   /* signed in, an admin, in no group */
$tokIns = $mkToken($uIns);  /* signed in, an Insiders member */

$outAnon = gateRequest($name, $portN, null);
chk('signed-out visitor: sees the sign-in form', str_contains($outAnon, 'gate-login-form') && !str_contains($outAnon, 'PASSED THROUGH'));
chk('signed-out visitor: the page finishes an emailed sign-in link itself', str_contains($outAnon, 'auth_email_login_verify') && str_contains($outAnon, 'linkToken'));
chk('no CAPTCHA configured: no challenge on the form', !str_contains($outAnon, 'data-sitekey'));

$outNo = gateRequest($name, $portN, $tokNo);
chk('signed in but on no invite list: told so, with a Sign out button, and NOT asked to sign in again',
    str_contains($outNo, 'not on the invite list') && str_contains($outNo, 'id="gate-signout"')
    && !str_contains($outNo, 'id="gate-login-form"') && !str_contains($outNo, 'Please sign in to continue'));

$outIns = gateRequest($name, $portN, $tokIns);
chk('an Insiders member passes through to the site', str_contains($outIns, 'PASSED THROUGH') && !str_contains($outIns, 'gate-login-form'));

$upsert = static function (string $k, string $v) use ($db): void {
    $st = $db->prepare('INSERT INTO `tblAppSettings` (`SettingKey`, `SettingValue`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `SettingValue` = VALUES(`SettingValue`)');
    $st->bind_param('ss', $k, $v);
    $st->execute();
};
$upsert('captcha_provider', 'turnstile');
$upsert('captcha_site_key', 'test-site-key');
$upsert('captcha_secret_key', 'test-secret');
$upsert('captcha_enabled_forms', 'login');
$outCap = gateRequest($name, $portN, null);
chk('sign-in CAPTCHA on: the gate form carries the challenge and sends the answer',
    str_contains($outCap, 'data-sitekey="test-site-key"') && str_contains($outCap, 'cf-turnstile-response') && str_contains($outCap, 'captcha_token'), substr($outCap, 0, 200));
$upsert('captcha_enabled_forms', 'registration');
$outCap2 = gateRequest($name, $portN, null);
chk('CAPTCHA on for other forms only: no challenge on the gate form', !str_contains($outCap2, 'data-sitekey'));

/* ---- Part 4 (review 8, 7, 9): the Staff permissions save, and the honest wording ---- */
echo "\nPart 4: saving the permission map with the invite-only ticks\n";
require_once $web . '/includes/entitlements.php';
$rawKey = static function (string $k) use ($db): ?string {
    $r = $db->query("SELECT `SettingValue` FROM `tblAppSettings` WHERE `SettingKey` = '$k'")->fetch_row();
    return $r === null ? null : (string)$r[0];
};
channelGateSetSites($db, ['alpha']);
$okSave = channelGateSaveWithEntitlements($db, ['view_activity_log' => ['admin']], ['beta']);
chk('both are saved together when everything works', $okSave && $rawKey('channel_gate_channels') === 'beta' && str_contains((string)$rawKey('entitlements_overrides'), 'view_activity_log'));
$okStale = channelGateSaveWithEntitlements($db, ['view_activity_log' => ['admin', 'global_admin']], null);
chk('a stale form with no invite-only section leaves the gate exactly as it was', $okStale && $rawKey('channel_gate_channels') === 'beta');
$okOff = channelGateSaveWithEntitlements($db, ['view_activity_log' => ['admin']], []);
chk('a form that carries the section with nothing ticked really switches it off', $okOff && $rawKey('channel_gate_channels') === 'none');
channelGateSetSites($db, ['alpha', 'beta']);
$db->query("CREATE TRIGGER t_fail_ent BEFORE UPDATE ON tblAppSettings FOR EACH ROW BEGIN IF NEW.SettingKey = 'entitlements_overrides' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced'; END IF; END");
$mapBefore = $rawKey('entitlements_overrides');
$bad = channelGateSaveWithEntitlements($db, ['view_activity_log' => ['global_admin']], []);
chk('when the permission map cannot be saved, the invite-only ticks are NOT changed either, and it reports false',
    $bad === false && $rawKey('channel_gate_channels') === 'alpha,beta' && $rawKey('entitlements_overrides') === $mapBefore);
$db->query('DROP TRIGGER t_fail_ent');

$entSrc = (string)file_get_contents($web . '/manage/entitlements.php');
chk('the page form carries the section marker and the save goes through the one function',
    str_contains($entSrc, 'name="channel_gate_present"') && str_contains($entSrc, "channel_gate_present") && str_contains($entSrc, 'channelGateSaveWithEntitlements('));
chk('the page says invite-only hides the web pages, not the API data', str_contains($entSrc, 'web pages</strong> only') && str_contains($entSrc, 'API'));
chk('the page error says both halves are unchanged', str_contains($entSrc, 'both unchanged'));
$stale = [];
foreach ([$web . '/index.php', $web . '/api-docs.yaml', $web . '/includes/entitlements.php', $web . '/includes/channel_gate.php', $web . '/manage/entitlements.php'] as $f) {
    if (preg_match('/hold access_alpha|gated by `access_(alpha|beta)`|when gate is on|Sign in on (alpha|beta)\.ihymns\.app|offers\s+a sign-in link/i', (string)file_get_contents($f))) { $stale[] = basename($f); }
}
chk('no out-of-date wording about the retired role rows remains', $stale === [], implode(', ', $stale));

$db->query("DROP DATABASE IF EXISTS `{$name}`");
echo $fail === 0 ? "\nOK\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
