<?php

declare(strict_types=1);

/**
 * iHymns - the two offline-download switches on the server (#2416 W4, D-128 answers 4 and 5)
 * ============================================================================
 *
 * ELI5
 * ----
 * A person can turn on "Tell me when a download finishes" and "Let iHymns update the download card on my phone's
 * Lock Screen". Both start OFF. This test proves: they are real account settings with the safe default; the only
 * values the account accepts are true and false; saving through the normal account sync reaches the server's own
 * reading function; anything unreadable counts as OFF (a database fault can never turn a push on); and one person's
 * switch never answers for another.
 *
 * Detailed (rules #34, #48)
 *  1. THE REGISTRY (pure): both entries exist, are booleans, default false, belong to the account, are web-only for now,
 *     are not in the cross-site cookie, and are the newest additions (the version covers them).
 *  2. VALIDATION (pure): only a real true/false is accepted.
 *  3. THE REAL DATABASE (IHYMNS_TEST_DSN; a SKIP is printed loudly): nothing stored = off; saved true = on for that
 *     person only; saved false = off; a bad value is refused and leaves it off; the table missing = off, no throw.
 *  4. THE REACHABLE-THROUGH-THE-API CHECK: the account sync action and the schema list are the way a client reaches
 *     them (no special action exists, by design), and api-docs.yaml says so.
 *  5. NOTHING SENDS YET: no file that sends pushes mentions downloads without asking offlineProgressPushAllowed().
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-offline-switches.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');
require_once $web . '/includes/offline_download.php';
require_once $web . '/includes/profile_registry.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

echo "1. the registry\n";
$fa = profileRegistryEntry('offline', 'finishAlert');
$pp = profileRegistryEntry('offline', 'progressPush');
foreach (['finishAlert' => $fa, 'progressPush' => $pp] as $k => $e) {
    chk("offline.$k exists, is a true/false setting, OFF by default, and belongs to the account", $e !== null && $e['type'] === 'bool' && $e['default'] === false && $e['scope'] === 'account' && $e['sync'] === 'profile_sync');
    chk("offline.$k is not in the cross-site cookie (a download choice is not a display setting)", $e !== null && $e['cookie'] === false);
    chk("offline.$k is web-only until the Apple steps give it a binding, with its old web key named", $e !== null && $e['platforms'] === ['web'] && is_string($e['legacyWebKey']) && $e['legacyWebKey'] !== '');
    chk("offline.$k arrived in version 5 or later, and the registry's version covers it", $e !== null && $e['since'] >= 5 && profileRegistryVersion() >= $e['since']);
}

echo "2. validation\n";
foreach (['finishAlert', 'progressPush'] as $k) {
    chk("offline.$k accepts true and false", profileRegistryValidate('offline', $k, true) && profileRegistryValidate('offline', $k, false));
    chk("offline.$k refuses text, numbers, null and lists", !profileRegistryValidate('offline', $k, 'true') && !profileRegistryValidate('offline', $k, 1) && !profileRegistryValidate('offline', $k, null) && !profileRegistryValidate('offline', $k, [true]));
}

echo "3. a real database\n";
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
$hh = '127.0.0.1'; $pt = 3306; $us = 'root'; $pw = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $val] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $hh = $val; } if ($k === 'port') { $pt = (int)$val; } if ($k === 'user') { $us = $val; } if ($k === 'pass') { $pw = $val; }
}
$db = null;
if ($dsn !== '') {
    try { mysqli_report(MYSQLI_REPORT_OFF); $db = @new mysqli($hh, $us, $pw, '', $pt); if ($db->connect_errno) { $db = null; } } catch (\Throwable $_e) { $db = null; }
}
if ($db === null) {
    echo "  SKIP  no database - the real-rows checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
} else {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $name = 'ihymns_t2416_switches';
    $db->query("DROP DATABASE IF EXISTS `{$name}`");
    $db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db->select_db($name);
    $db->set_charset('utf8mb4');
    try {
        $db->query('CREATE TABLE tblUsers (Id INT UNSIGNED NOT NULL PRIMARY KEY, Settings JSON NULL, UpdatedAt DATETIME NULL) ENGINE=InnoDB');
        $db->query('INSERT INTO tblUsers (Id) VALUES (1), (2)');
        /* The "is the table there" answer is remembered for the whole process, so this check runs in a fresh one. */
        $code = '$_SERVER["SCRIPT_FILENAME"]="t"; ini_set("error_log","/dev/null"); require ' . var_export($web . '/includes/offline_download.php', true) . ';'
            . 'mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);'
            . '$d = new mysqli(' . var_export($hh, true) . ',' . var_export($us, true) . ',' . var_export($pw, true) . ',' . var_export($name, true) . ',' . (int)$pt . ');'
            . 'echo json_encode([offlineSwitchOn($d, 1, "finishAlert"), offlineProgressPushAllowed($d, 1)]);';
        $out = trim((string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1'));
        chk('before the settings table exists, both are OFF and nothing throws', $out === '[false,false]', $out);
        $schema = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
        preg_match('/CREATE TABLE IF NOT EXISTS tblUserProfileItems \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $mm);
        $db->query($mm[0]);
        require_once $web . '/includes/user_sync.php';
        $set = fn(string $k, mixed $v) => ['section' => 'offline', 'key' => $k, 'op' => 'set', 'value' => $v];

        chk('nothing saved: OFF (the default)', offlineSwitchOn($db, 1, 'finishAlert') === false && offlineProgressPushAllowed($db, 1) === false);
        $r = profileSyncApply($db, 1, [$set('progressPush', true)], 'web');
        chk('saving true through the normal account sync is accepted', $r['applied'] === 1 && $r['rejected'] === [], json_encode($r));
        chk('...and the server now allows the card update for that person', offlineProgressPushAllowed($db, 1) === true);
        chk('...but not for another person', offlineProgressPushAllowed($db, 2) === false);
        chk('...and the other switch stays off (they are separate)', offlineSwitchOn($db, 1, 'finishAlert') === false);
        $r = profileSyncApply($db, 1, [$set('progressPush', 'yes'), $set('finishAlert', 1)], 'web');
        chk('a value that is not true/false is refused', $r['applied'] === 0 && count($r['rejected']) === 2);
        chk('...and the earlier true is not disturbed by the refusal', offlineProgressPushAllowed($db, 1) === true && offlineSwitchOn($db, 1, 'finishAlert') === false);
        profileSyncApply($db, 1, [$set('progressPush', false)], 'web');
        chk('turning it off stops the server allowing it straight away', offlineProgressPushAllowed($db, 1) === false);
        profileSyncApply($db, 1, [$set('finishAlert', true)], 'web');
        chk('the finish switch reads true on its own', offlineSwitchOn($db, 1, 'finishAlert') === true && offlineProgressPushAllowed($db, 1) === false);
        chk('an unknown switch name is never on', offlineSwitchOn($db, 1, 'anythingElse') === false);
        $db->query('DROP TABLE tblUserProfileItems');
        chk('if the table disappears, the answer is OFF and nothing throws (fails closed)', offlineProgressPushAllowed($db, 1) === false);
    } finally {
        $db->query("DROP DATABASE IF EXISTS `{$name}`");
    }
}

echo "4. reachable through the API (no special action by design)\n";
$apiSrc = (string)file_get_contents($web . '/api.php');
chk("api.php has no action of its own for these switches (they use profile_sync, which also needs the sync gate)", !preg_match("/case\\s+'offline_switch/", $apiSrc));
$docs = (string)file_get_contents($web . '/api-docs.yaml');
chk('api-docs.yaml names both switches and says they travel through profile_sync', str_contains($docs, 'offline.finishAlert') && str_contains($docs, 'offline.progressPush'));

echo "5. nothing sends yet\n";
$senders = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web . '/includes', FilesystemIterator::SKIP_DOTS)) as $fi) {
    $path = $fi->getPathname();
    if (!$fi->isFile() || preg_match('~/(apns|fcm|web_push|live_activity_push)\.php$~', $path) !== 1) { continue; }
    $src = (string)preg_replace('~/\*.*?\*/|(?<![:\'"])//[^\n]*~s', '', (string)file_get_contents($path));
    if (preg_match('/download|offline_|offlineProgress/i', $src) === 1 && !str_contains($src, 'offlineProgressPushAllowed(')) { $senders[] = basename($path); }
}
chk('no file that sends pushes mentions downloads without asking offlineProgressPushAllowed()', $senders === [], implode(', ', $senders));

exit($fail === 0 ? 0 : 1);
