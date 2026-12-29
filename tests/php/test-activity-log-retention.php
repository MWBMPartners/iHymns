<?php

declare(strict_types=1);

/**
 * iHymns — request log: no typed words, and the 90-day clean-up (#2401, D-116, D-117)
 *
 * Builds a real copy of the database from schema.sql and checks, on real rows:
 *   A. The per-request log line holds no typed search words and no query or fragment from the Referer.
 *   B. The shortening function (IPv4, IPv6, IPv4-in-IPv6, not an address).
 *   C. A DRY RUN counts and changes nothing (rows and clean-up record both untouched).
 *   D. A real run: account-linked data blanked, typed words cleared, addresses shortened only for the
 *      listed regions or an unknown country, each change with a recorded reason; young rows and
 *      non-personal regions untouched; a second run changes nothing; a run is refused without the record table.
 *   E. The schema.sql mirror of the migration, and the registry probe, name the record table.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-activity-log-retention.php
 *
 * Without IHYMNS_TEST_DSN this prints SKIP loudly and exits 0 (NOT RUN, a gap and never a pass).
 * It touches only a throw-away database it creates and drops itself.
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

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - the real-rows checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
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
    exit(0);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2401_log_retention';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

define('DB_HOST', $hh); define('DB_USER', $us); define('DB_PASS', $pw); define('DB_NAME', $name); define('DB_PORT', $pt);
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/activity_log.php';
require_once $web . '/includes/activity_log_retention.php';
$GLOBALS['_mysqliConnection'] = $db;

function one(\mysqli $db, string $sql): mixed { $r = $db->query($sql)->fetch_row(); return $r[0] ?? null; }

/* ---- A. The request line --------------------------------------------------------------------- */
echo "\nA. the per-request line\n";
$_SERVER['REQUEST_URI'] = '/api?page=search&q=amazing+grace&songbook=MP&limit=50&name=Pat+Smith';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_REFERER'] = 'https://other.example/find?q=secret+hymn+words#frag';
$_SERVER['HTTP_USER_AGENT'] = 'TestAgent/1.0';
activityLogWriteRequestLine('api', microtime(true));
$line = $db->query("SELECT Details, Referrer, RequestPath FROM tblActivityLog WHERE Action LIKE 'request.%' ORDER BY Id DESC LIMIT 1")->fetch_assoc();
chk('a request line was written', $line !== null);
$all = json_encode($line);
chk('typed search words are not stored (the real sample search)', !preg_match('/amazing|grace|Smith/i', (string)$all), (string)$all);
chk('the harmless parts are still there (songbook, limit)', str_contains((string)$line['Details'], 'songbook=MP') && str_contains((string)$line['Details'], 'limit=50'));
chk('the Referer keeps host and path only', ($line['Referrer'] ?? '') === 'https://other.example/find', (string)($line['Referrer'] ?? ''));

/* ---- A2. Set-list edit links (S5 of the #2401 review) ------------------------------------------ */
echo "\nA2. a set-list edit link (a 43-character secret) never reaches the log\n";
$tok = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
chk('the test token has the real shape (43 characters)', strlen($tok) === 43);
chk('a shared-list path loses its token', activityLogScrubPath('/setlist/shared/' . $tok) === '/setlist/shared/[token]');
chk('the /setlists/shared/ spelling (the router accepts it) loses its token too', activityLogScrubPath('/setlists/shared/' . $tok) === '/setlists/shared/[token]' && !str_contains((string)preg_replace(ACTIVITY_LOG_RETENTION_SETLIST_PATH_PATTERN, ACTIVITY_LOG_RETENTION_SETLIST_PATH_REPLACEMENT, '/setlists/shared/' . $tok), $tok));
chk('a short view link in the path is also hidden', activityLogScrubPath('/setlist/shared/a1b2c3d4') === '/setlist/shared/[token]');
chk('other paths are unchanged', activityLogScrubPath('/song/CP-0117') === '/song/CP-0117');
chk('a set-list API call keeps no id', !str_contains(activityLogScrubQuery('action=setlist_get&id=' . $tok), $tok) && str_contains(activityLogScrubQuery('action=setlist_get&id=' . $tok), 'action=setlist_get'));
chk('any long id on another action is not kept', !str_contains(activityLogScrubQuery('action=song_detail&id=' . $tok), $tok));
chk('a normal short id is still kept', activityLogScrubQuery('action=song_detail&id=CP-0117') === 'action=song_detail&id=CP-0117');
chk('the Referer drops the token too', activityLogScrubReferrer('https://ihymns.app/setlist/shared/' . $tok . '?x=1') === 'https://ihymns.app/setlist/shared/[token]');
chk('an EntityId token on a set-list row becomes a short stable hash', ($h1 = activityLogScrubEntityId($tok, 'setlist')) !== $tok && str_starts_with($h1, 'h:') && strlen($h1) < 20 && $h1 === activityLogScrubEntityId($tok, 'setlist'));
chk('a normal short EntityId is unchanged', activityLogScrubEntityId('CP-0117', 'setlist') === 'CP-0117' && activityLogScrubEntityId('42', 'setlist') === '42');
chk('R3: a long name on a settings row or a database row is NOT hashed', activityLogScrubEntityId('search_visibility_channels_and_a_long_name_xyz', 'app_setting') === 'search_visibility_channels_and_a_long_name_xyz' && activityLogScrubEntityId('migrate-activity-log-retention-audit-more-x.php', 'database') === 'migrate-activity-log-retention-audit-more-x.php' && activityLogScrubEntityId($tok, '') === $tok);
chk('R3: a 39-character id on a set-list row is kept (below the 40 limit); 40 is hashed', activityLogScrubEntityId(str_repeat('a', 39), 'setlist') === str_repeat('a', 39) && str_starts_with(activityLogScrubEntityId(str_repeat('a', 40), 'setlist'), 'h:'));
chk('E: an encoded slash and doubled slashes in the path are caught', activityLogScrubPath('/setlist/shared%2F' . $tok) === '/setlist/shared%2F[token]' && activityLogScrubPath('//setlist//shared/' . $tok) === '//setlist//shared/[token]' && !str_contains(activityLogScrubPath('/SetList/Shared%2f' . $tok), $tok));
chk('E: a long slug is not kept in the request line', !str_contains(activityLogScrubQuery('page=song&slug=' . str_repeat('x', 30)), str_repeat('x', 30)) && activityLogScrubQuery('page=song&slug=amazing-grace') === 'page=song&slug=amazing-grace');
$_SERVER['REQUEST_URI'] = '/setlist/shared/' . $tok . '?action=setlist_get&id=' . $tok;
$_SERVER['HTTP_REFERER'] = 'https://ihymns.app/setlist/shared/' . $tok;
activityLogWriteRequestLine('web', microtime(true));
logActivity('setlist.share_create', 'setlist', $tok, ['name' => 'Sunday', 'scope' => 'edit']);
$tokRows = $db->query("SELECT CONCAT_WS('|', IFNULL(Details,''), IFNULL(Referrer,''), IFNULL(RequestPath,''), EntityId) FROM tblActivityLog ORDER BY Id DESC LIMIT 2")->fetch_all(MYSQLI_NUM);
chk('no stored column of the real request line or the share row holds the token', !str_contains(json_encode($tokRows), $tok), json_encode($tokRows));
chk('the share row has the hash as EntityId', str_contains(json_encode($tokRows), 'h:'));

/* R1: the real token-update row, and logActivity() cleaning a share id whatever the caller passes */
logActivity('setlist.token_update', 'setlist', 'sl-1', ['share_id' => $tok, 'owner_id' => 4, 'nested' => ['shareId' => $tok, 'link' => 'https://ihymns.app/setlist/shared/' . $tok], 'loose' => $tok, 'view' => 'a1b2c3d4']);
$r1 = (string)one($db, "SELECT Details FROM tblActivityLog WHERE Action = 'setlist.token_update' ORDER BY Id DESC LIMIT 1");
$r1d = json_decode($r1, true);   /* decoded, so MySQL 8 (spaces after colons) and MariaDB compare the same */
chk('R1: the real stored row holds no token anywhere (share_id, nested shareId, a link, a loose value)', !str_contains($r1, $tok) && is_array($r1d) && str_starts_with((string)($r1d['share_id'] ?? ''), 'h:') && str_starts_with((string)($r1d['nested']['shareId'] ?? ''), 'h:') && str_contains((string)($r1d['nested']['link'] ?? ''), '/setlist/shared/[token]') && ($r1d['view'] ?? '') === 'a1b2c3d4', $r1);
/* R3 on real rows */
logActivity('admin.setting_update', 'app_setting', 'content_gating_enabled');
logActivity('admin.setting_update', 'app_setting', 'search_visibility_channels_and_a_long_name_xyz');
logActivity('admin.database_script', 'database', 'migrate-activity-log-retention-audit-more-xx.php');
$ent = $db->query("SELECT EntityId FROM tblActivityLog WHERE Action IN ('admin.setting_update','admin.database_script') ORDER BY Id")->fetch_all(MYSQLI_NUM);
chk('R3: real settings and database rows keep their readable ids', json_encode(array_column($ent, 0)) === json_encode(['content_gating_enabled', 'search_visibility_channels_and_a_long_name_xyz', 'migrate-activity-log-retention-audit-more-xx.php']), json_encode($ent));

/* ---- B. Shortening ----------------------------------------------------------------------------- */
echo "\nB. shortening an address\n";
chk('IPv4 loses its last number', activityLogShortenIp('203.0.113.77') === '203.0.113.0');
chk('IPv6 keeps 48 bits', activityLogShortenIp('2001:db8:abcd:1234:5678:9abc:def0:1234') === '2001:db8:abcd::');
chk('IPv4 inside IPv6 is treated as IPv4', activityLogShortenIp('::ffff:203.0.113.77') === '::ffff:203.0.113.0');
chk('shortening twice changes nothing', activityLogShortenIp('203.0.113.0') === '203.0.113.0');
chk('something that is not an address is unchanged', activityLogShortenIp('not-an-ip') === 'not-an-ip');

/* ---- C and D. The clean-up on real rows ------------------------------------------------------------- */
$db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, PasswordHash, Role, IsActive) VALUES (1, 'pat', 'Pat', 'pat@example.test', 'h', 'user', 1)");
$db->query('DELETE FROM tblActivityLog');
$db->query('DELETE FROM tblActivityLogRetentionRuns');
/* old = 120 days ago, young = 5 days ago */
function ins(\mysqli $db, string $age, ?int $user, string $ip, ?string $cc, string $details, string $ua = 'Agent/9', ?string $chain = '10.0.0.1, 203.0.113.5'): int
{
    $st = $db->prepare("INSERT INTO tblActivityLog (UserId, Action, EntityType, EntityId, Result, Details, IpAddress, IpProxyChain, UserAgent, Country, CreatedAt)
                        VALUES (?, 'request.success', 'api', '', 'success', ?, ?, ?, ?, ?, DATE_SUB(UTC_TIMESTAMP(6), INTERVAL {$age} DAY))");
    $st->bind_param('isssss', $user, $details, $ip, $chain, $ua, $cc);
    $st->execute();
    $id = (int)$st->insert_id;
    $st->close();
    return $id;
}
$oldAcct   = ins($db, '120', 1, '203.0.113.50', 'GB', '{"status":200,"query":"q=amazing","username":"pat"}');
$oldEmail  = ins($db, '120', 1, '203.0.113.51', 'GB', '{"note":"contact pat@example.test now"}');
$oldNoAcct = ins($db, '120', null, '198.51.100.20', 'US', '{"status":200,"query":"q=hello"}');
$oldDE     = ins($db, '120', null, '192.0.2.7', 'DE', '{"status":200}');
$oldUnk    = ins($db, '120', null, '2001:db8:abcd:1234::9', null, '{"status":200}');
$youngAcct = ins($db, '5', 1, '203.0.113.60', 'GB', '{"status":200,"query":"q=young"}');

$before = (string)one($db, 'SELECT COUNT(*) FROM tblActivityLog') . '|' . (string)one($db, "SELECT SUM(CRC32(CONCAT_WS('|', IFNULL(UserId,''), IpAddress, IFNULL(Details,''), UserAgent))) FROM tblActivityLog");

echo "\nC. dry run\n";
$dry = activityLogRetentionRun($db, false);
$after = (string)one($db, 'SELECT COUNT(*) FROM tblActivityLog') . '|' . (string)one($db, "SELECT SUM(CRC32(CONCAT_WS('|', IFNULL(UserId,''), IpAddress, IFNULL(Details,''), UserAgent))) FROM tblActivityLog");
chk('a dry run changes no row', $before === $after);
chk('a dry run writes no clean-up record', (int)one($db, 'SELECT COUNT(*) FROM tblActivityLogRetentionRuns') === 0);
chk('dry run counts the two old account rows', $dry['accountRows'] === 2, (string)$dry['accountRows']);
chk('dry run counts the one old non-account typed-word row', $dry['queryRows'] === 1, (string)$dry['queryRows']);
chk('dry run counts the addresses: GB x2, US none, DE x1, unknown x1', $dry['ipRows'] === 4 && ($dry['ipByCountry']['GB'] ?? 0) === 2 && ($dry['ipByCountry']['DE'] ?? 0) === 1 && ($dry['ipByCountry']['unknown'] ?? 0) === 1 && !isset($dry['ipByCountry']['US']), json_encode($dry['ipByCountry']));
chk('the printable summary names the dry run', str_contains(activityLogRetentionSummaryText($dry), 'DRY RUN (nothing changed)'));

echo "\nD. a real run\n";
$ru = activityLogRetentionRun($db, true);
$row = static fn(int $id): array => $db->query("SELECT UserId, UserAgent, Details, IpAddress, IpProxyChain FROM tblActivityLog WHERE Id = {$id}")->fetch_assoc();
$r = $row($oldAcct);
chk('old account row: account number and browser label gone', $r['UserId'] === null && $r['UserAgent'] === '');
chk('old account row: username and typed words gone from Details', !str_contains((string)$r['Details'], 'pat') && !str_contains((string)$r['Details'], 'amazing') && str_contains((string)$r['Details'], '200'), (string)$r['Details']);
chk('old account row: address (GB) shortened, chain cleared', $r['IpAddress'] === '203.0.113.0' && $r['IpProxyChain'] === null);
$r = $row($oldEmail);
chk('an email-like piece of text blanks the whole Details', !str_contains((string)$r['Details'], 'pat@'), (string)$r['Details']);
$r = $row($oldNoAcct);
chk('old non-account row: typed words cleared, address (US) kept in full', !str_contains((string)$r['Details'], 'hello') && $r['IpAddress'] === '198.51.100.20' && $r['IpProxyChain'] === '10.0.0.1, 203.0.113.5', json_encode($r));
chk('old DE row: address shortened', $row($oldDE)['IpAddress'] === '192.0.2.0');
chk('old unknown-country row: address shortened (treated as personal)', $row($oldUnk)['IpAddress'] === '2001:db8:abcd::');
$r = $row($youngAcct);
chk('a young row is untouched', $r['UserId'] === '1' && $r['IpAddress'] === '203.0.113.60' && str_contains((string)$r['Details'], 'young'));
chk('run summary equals the dry-run summary', $ru['accountRows'] === $dry['accountRows'] && $ru['queryRows'] === $dry['queryRows'] && $ru['ipRows'] === $dry['ipRows']);
$rec = $db->query("SELECT ChangeKind, RuleKey, Reason, CountryCode, OlderThanDays, RowsChanged FROM tblActivityLogRetentionRuns ORDER BY Id")->fetch_all(MYSQLI_ASSOC);
$byKey = [];
foreach ($rec as $x) { $byKey[$x['ChangeKind'] . '/' . $x['RuleKey'] . '/' . ($x['CountryCode'] ?? '-')] = $x; }
chk('record: a line per country for the region rule', isset($byKey['ip_shortened/region_personal_data/GB']) && (int)$byKey['ip_shortened/region_personal_data/GB']['RowsChanged'] === 2 && isset($byKey['ip_shortened/region_personal_data/DE']));
chk('record: a line for the unknown-country rule', isset($byKey['ip_shortened/country_unknown/-']) && (int)$byKey['ip_shortened/country_unknown/-']['RowsChanged'] === 1);
chk('record: the reason names the rule, days and the region list', str_contains($byKey['ip_shortened/region_personal_data/GB']['Reason'] ?? '', 'country GB') && str_contains($byKey['ip_shortened/region_personal_data/GB']['Reason'] ?? '', '90 days') && str_contains($byKey['ip_shortened/region_personal_data/GB']['Reason'] ?? '', 'GB, AT'));
chk('record: account data and typed-word lines exist', isset($byKey['account_data_blanked/account_data_days/-']) && isset($byKey['query_words_removed/account_data_days/-']));
$n1 = (int)one($db, 'SELECT COUNT(*) FROM tblActivityLogRetentionRuns');
$again = activityLogRetentionRun($db, true);
chk('a second real run changes nothing and records nothing', $again['accountRows'] === 0 && $again['queryRows'] === 0 && $again['ipRows'] === 0 && (int)one($db, 'SELECT COUNT(*) FROM tblActivityLogRetentionRuns') === $n1);

echo "\nD2. settings\n";
$db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('" . ACTIVITY_LOG_RETENTION_REGIONS_KEY . "', 'us, x, 123')");
$us1 = ins($db, '120', null, '198.51.100.99', 'US', '{"status":200}');
$gb1 = ins($db, '120', null, '203.0.113.99', 'GB', '{"status":200}');
$ru2 = activityLogRetentionRun($db, true);
chk('the region list is a setting (US listed, GB not): US row shortened, GB row kept', $row($us1)['IpAddress'] === '198.51.100.0' && $row($gb1)['IpAddress'] === '203.0.113.99', json_encode($ru2['regions']));
chk('invalid entries in the list are ignored', $ru2['regions'] === ['US']);
$db->query("DELETE FROM tblAppSettings WHERE SettingKey = '" . ACTIVITY_LOG_RETENTION_REGIONS_KEY . "'");
$db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('" . ACTIVITY_LOG_RETENTION_ACCOUNT_DAYS_KEY . "', '200')");
$mid = ins($db, '150', 1, '203.0.113.123', 'FR', '{"status":200}');
$dry2 = activityLogRetentionRun($db, false);
chk('the account-data age limit is a setting (200 days: a 150-day row is not yet due)', $dry2['accountDays'] === 200 && $dry2['accountRows'] === 0);
$db->query("DELETE FROM tblAppSettings WHERE SettingKey = '" . ACTIVITY_LOG_RETENTION_ACCOUNT_DAYS_KEY . "'");

echo "\nD4. old rows no longer say who the person is (S1), proxy details (S2), small steps (S3)\n";
function insx(\mysqli $db, string $age, ?int $user, string $etype, string $eid, string $details, string $ip, ?string $cc, ?string $chain, ?string $pvd): int
{
    $st = $db->prepare("INSERT INTO tblActivityLog (UserId, Action, EntityType, EntityId, Result, Details, IpAddress, IpProxyChain, ProxyVpnDetail, UserAgent, Country, CreatedAt)
                        VALUES (?, 'auth.login', ?, ?, 'failure', ?, ?, ?, ?, 'Agent/9', ?, DATE_SUB(UTC_TIMESTAMP(6), INTERVAL {$age} DAY))");
    $st->bind_param('isssssss', $user, $etype, $eid, $details, $ip, $chain, $pvd, $cc);
    $st->execute();
    $id = (int)$st->insert_id;
    $st->close();
    return $id;
}
$db->query('DELETE FROM tblActivityLog');
$s1a = insx($db, '120', null, 'user', '7', '{"status":200}', '198.51.100.1', 'US', null, null);
$s1b = insx($db, '120', null, 'user', 'pat', '{"username":"pat"}', '198.51.100.1', 'US', null, null);
$s1c = insx($db, '120', null, 'auth', 'pat@example.test', '{"username":"pat@example.test","reason":"wrong_password"}', '198.51.100.1', 'US', null, null);
$s1d = insx($db, '120', null, '', '', '{"email":"a.b@example.test","reason":"x"}', '198.51.100.1', 'US', null, null);
$s1e = insx($db, '120', null, 'api', '', '{"display_name":"Pat Smith","status":200,"user_id":7,"target_user":"pat"}', '198.51.100.1', 'US', null, null);
$s1y = insx($db, '5', null, 'user', 'pat', '{"username":"pat"}', '198.51.100.1', 'US', null, null);
$s2a = insx($db, '120', null, 'api', '', '{"status":200}', '203.0.113.0', 'GB', '10.0.0.1,203.0.113.5', '{"source":"header","headers":{"x-forwarded-for":"198.51.100.4, 10.0.0.1","cf-ray":"abc"}}');
$s2b = insx($db, '120', null, 'api', '', '{"status":200}', '203.0.113.88', 'GB', '10.0.0.1', '{"source":"header","headers":{"x-real-ip":"198.51.100.5"},"reputation_score":3}');
$s2c = insx($db, '120', null, 'api', '', '{"status":200}', '203.0.113.0', 'GB', null, '{"headers":{"x-real-ip":"198.51.100.6"}}');
$dry4 = activityLogRetentionRun($db, false);
chk('the dry run counts the new row shapes', $dry4['accountRows'] === 5 && $dry4['ipRows'] === 3, json_encode([$dry4['accountRows'], $dry4['ipRows']]));
$run4 = activityLogRetentionRun($db, true);
$g = static fn(int $id): array => $db->query("SELECT EntityType, EntityId, Details, IpAddress, IpProxyChain, ProxyVpnDetail FROM tblActivityLog WHERE Id = {$id}")->fetch_assoc();
chk('EntityType user: the account number in EntityId is blanked', $g($s1a)['EntityId'] === '');
chk('EntityType user: a typed name in EntityId and the username are gone', $g($s1b)['EntityId'] === '' && !str_contains((string)$g($s1b)['Details'], 'pat'));
chk('a typed email in EntityId and in Details.username is gone (a wrong-password row has no UserId)', !str_contains(json_encode($g($s1c)), 'pat@') && $g($s1c)['EntityId'] === '' && str_contains((string)$g($s1c)['Details'], 'blanked'), json_encode($g($s1c)));
chk('an email in Details.email (login email request) is gone', !str_contains(json_encode($g($s1d)), '@example'), json_encode($g($s1d)));
chk('display_name, user_id and target_user are gone; the harmless status stays', !preg_match('/Pat|user_id|target_user/', (string)$g($s1e)['Details']) && str_contains((string)$g($s1e)['Details'], '200'), (string)$g($s1e)['Details']);
chk('a young row is untouched by the account pass', $g($s1y)['EntityId'] === 'pat' && str_contains((string)$g($s1y)['Details'], 'pat'));
$r2a = $g($s2a); $r2b = $g($s2b);
chk('an already shortened address still loses its chain and the raw forwarded address', $r2a['IpProxyChain'] === null && !str_contains((string)$r2a['ProxyVpnDetail'], '198.51.100.4') && str_contains((string)$r2a['ProxyVpnDetail'], 'cf-ray'), json_encode($r2a));
chk('a full address is shortened and the raw real-ip header is removed, other detail kept', $r2b['IpAddress'] === '203.0.113.0' && !str_contains((string)$r2b['ProxyVpnDetail'], '198.51.100.5') && str_contains((string)$r2b['ProxyVpnDetail'], 'reputation_score'), json_encode($r2b));
chk('only the proxy detail was left on a row with a short address and no chain: it is removed', !str_contains((string)$g($s2c)['ProxyVpnDetail'], '198.51.100.6'), json_encode($g($s2c)));
$againAll = activityLogRetentionRun($db, true);
chk('running again changes nothing', $againAll['accountRows'] === 0 && $againAll['queryRows'] === 0 && $againAll['ipRows'] === 0);

$db->query('DELETE FROM tblActivityLog');
for ($i = 0; $i < 8; $i++) { insx($db, '120', 1, 'user', (string)(10 + $i), '{"username":"u' . $i . '"}', '203.0.113.' . (10 + $i), 'GB', '10.0.0.1', '{"headers":{"x-real-ip":"198.51.100.5"}}'); }
for ($i = 0; $i < 8; $i++) { insx($db, '120', null, 'api', '', '{"query":"q=hi' . $i . '"}', '192.0.2.' . (10 + $i), 'DE', null, null); }
$small = activityLogRetentionRun($db, true, 3);
chk('every step touched at most 3 rows (the cap), yet all rows were done', $small['maxBatch'] > 0 && $small['maxBatch'] <= 3 && $small['accountRows'] === 8 && $small['queryRows'] === 8 && $small['ipRows'] === 16, json_encode($small));
chk('the real cap is 1000', ACTIVITY_LOG_RETENTION_BATCH === 1000);
chk('nothing is left to do after the small steps', (int)one($db, "SELECT COUNT(*) FROM tblActivityLog WHERE UserId IS NOT NULL OR IpProxyChAin IS NOT NULL OR Details LIKE '%query%'") === 0);


echo "\nF. second review: nested keys, content rows, set-list secrets in older rows, step shape\n";
function insf(\mysqli $db, string $age, string $action, string $etype, string $eid, ?string $details, ?string $path = null, ?string $ref = null): int
{
    $st = $db->prepare("INSERT INTO tblActivityLog (UserId, Action, EntityType, EntityId, Result, Details, IpAddress, UserAgent, Country, RequestPath, Referrer, CreatedAt)
                        VALUES (NULL, ?, ?, ?, 'success', ?, '198.51.100.1', 'Agent/9', 'US', ?, ?, DATE_SUB(UTC_TIMESTAMP(6), INTERVAL {$age} DAY))");
    $st->bind_param('ssssss', $action, $etype, $eid, $details, $path, $ref);
    $st->execute();
    $id = (int)$st->insert_id;
    $st->close();
    return $id;
}
$db->query('DELETE FROM tblActivityLog');
$gf = static fn(int $id): array => $db->query("SELECT EntityId, Details, RequestPath, Referrer FROM tblActivityLog WHERE Id = {$id}")->fetch_assoc();
$f1 = insf($db, '120', 'auth.username_change', 'user', '', '{"before":{"username":"pat"},"after":{"username":"patty"},"reason":"x"}');
$f2 = insf($db, '120', 'account.email_change', 'user', '', '{"before":{"email":"p**@e***.test"},"after":{"email":"q**@e***.test","confirmed":false},"actor":7}');
$f3 = insf($db, '120', 'auth.username_change', 'user', '', '{"reason":"taken","attempted":"patty","lookup":"pat","by":"admin1","collaborator_username":"sam","collaborator_id":5,"acting_user_id":3,"editor_id":9,"created_by":8,"keep":"yes"}');
$f4 = insf($db, '120', 'lyrics.enrichment_orphaned', 'song', 'CP-0117', '{"line":"write to john@example.test for more","count":3}');
$f5 = insf($db, '120', 'song.update', 'song', 'CP-0117', '{"note":"contact john@example.test please","keep":"yes","username":"pat"}');
$f6 = insf($db, '120', 'api.admin.musician.member_add', 'musician', '12', '{"member_id":44,"identifier":"CCLI-9","username":"pat","keep":"yes"}');
$f7 = insf($db, '120', 'api.admin.group.member_add', 'group', '12', '{"member_id":44,"keep":"yes"}');
$ff = activityLogRetentionRun($db, true);
$r = $gf($f1)['Details']; chk('F1: before.username and after.username are gone, harmless keys stay', !str_contains((string)$r, 'pat') && str_contains((string)$r, '"reason"'), (string)$r);
$r = $gf($f2)['Details']; chk('F2: before.email and after.email and actor are gone, "confirmed" stays', !str_contains((string)$r, 'e***') && !str_contains((string)$r, 'actor') && str_contains((string)$r, 'confirmed'), (string)$r);
$r = (string)$gf($f3)['Details']; chk('F3: attempted, lookup, by, collaborator_*, acting_user_id, editor_id, created_by are gone, "keep" stays', !preg_match('/patty|"pat"|admin1|sam|collaborator|acting_user_id|editor_id|created_by|lookup|attempted/', $r) && str_contains($r, '"keep"'), $r);
$r = (string)$gf($f4)['Details']; chk('F4: a lyrics.enrichment_orphaned line is never blanked for an email-like lyric', str_contains($r, 'john@example.test') && str_contains($r, '"count"'), $r);
$r = (string)$gf($f5)['Details']; chk('F5: on a song line only the email text is replaced, the rest of Details stays; the username is gone', !str_contains($r, 'john@') && str_contains($r, '[removed]') && str_contains($r, '"keep"') && !str_contains($r, 'pat"') && !str_contains($r, 'blanked'), $r);
$r = (string)$gf($f6)['Details']; chk('F6: on a musician line member_id and identifier are kept, the username is gone', str_contains($r, '"member_id"') && str_contains($r, 'CCLI-9') && !str_contains($r, 'pat') && str_contains($r, '"keep"'), $r);
$r = (string)$gf($f7)['Details']; chk('F7: member_id on a group line (a person link) is removed', !str_contains($r, 'member_id') && str_contains($r, '"keep"'), $r);

$db->query('DELETE FROM tblActivityLog');
$t1 = insf($db, '2', 'request.success', 'web', '', '{"status":200,"path":"/setlist/shared/' . $tok . '","query":""}', '/setlist/shared/' . $tok, 'https://ihymns.app/setlist/shared/' . $tok . '/x');
$t2 = insf($db, '200', 'request.success', 'web', '', '{"path":"//setlist//shared/' . $tok . '"}', '//setlist//shared/' . $tok, null);
$t3 = insf($db, '200', 'request.success', 'web', '', '{"path":"/setlist/shared%2F' . $tok . '"}', '/setlist/shared%2F' . $tok, null);
$t4 = insf($db, '3', 'setlist.token_update', 'setlist', $tok, '{"share_id":"' . $tok . '","owner_id":4,"song_count":2}');
$t5 = insf($db, '3', 'setlist.share_create', 'setlist', 'a1b2c3d4', '{"scope":"view","share_id":"a1b2c3d4"}', '/api', null);
$t6 = insf($db, '3', 'app_setting.update', 'app_setting', 'content_gating_enabled_and_a_long_name_xyz_abc', '{"x":1}', '/api', null);
$dryT = activityLogRetentionRun($db, false);
chk('F8: the dry run counts the six older rows that hold a set-list secret (any age)', $dryT['tokenRows'] === 4 && (int)one($db, "SELECT COUNT(*) FROM tblActivityLog WHERE RequestPath LIKE '%" . $tok . "%'") === 3, (string)$dryT['tokenRows']);
$runT = activityLogRetentionRun($db, true);
$allT = json_encode($db->query("SELECT EntityId, Details, RequestPath, Referrer FROM tblActivityLog")->fetch_all(MYSQLI_NUM), JSON_UNESCAPED_SLASHES);
chk('F8: after the real run no stored column holds the token, young rows included', !str_contains((string)$allT, $tok) && $runT['tokenRows'] === 4, (string)$allT);
$t1d = json_decode((string)$gf($t4)['Details'], true); $t5d = json_decode((string)$gf($t5)['Details'], true);
chk('F8: the placeholder and fingerprint are in place; the 8-character view link and the long setting name are untouched', str_contains((string)$allT, '/setlist/shared/[token]') && str_starts_with((string)($t1d['share_id'] ?? ''), 'h:') && $gf($t4)['EntityId'] === activityLogScrubEntityId($tok, 'setlist') && $gf($t5)['EntityId'] === 'a1b2c3d4' && ($t5d['share_id'] ?? '') === 'a1b2c3d4' && $gf($t6)['EntityId'] === 'content_gating_enabled_and_a_long_name_xyz_abc', (string)$allT);
chk('F8: a second run finds nothing more to do for set-list secrets, and records one line', activityLogRetentionRun($db, true)['tokenRows'] === 0 && (int)one($db, "SELECT COUNT(*) FROM tblActivityLogRetentionRuns WHERE ChangeKind = 'set_list_secret_removed'") === 1);

$retSrcF = (string)file_get_contents($web . '/includes/activity_log_retention.php');
chk('F9: every step reads the Ids first and changes only those rows (WHERE Id IN) through the primary key (FORCE INDEX), never a whole Id range', str_contains($retSrcF, 'UPDATE `tblActivityLog` FORCE INDEX (PRIMARY) SET {$set} WHERE `Id` IN ({$marks})') && substr_count($retSrcF, 'UPDATE `tblActivityLog`') === substr_count($retSrcF, 'UPDATE `tblActivityLog` FORCE INDEX (PRIMARY)') && !preg_match('/`Id` <= \\?/', $retSrcF) && !str_contains($retSrcF, 'MAX(`Id`)'));

echo "\nG. third review: email text on song lines is replaced on decoded JSON; each step saved with its record; jserror; user lines\n";
function insg(\mysqli $db, string $age, string $action, string $etype, string $eid, string $details): int
{
    $st = $db->prepare("INSERT INTO tblActivityLog (UserId, Action, EntityType, EntityId, Result, Details, IpAddress, UserAgent, Country, CreatedAt)
                        VALUES (NULL, ?, ?, ?, 'success', ?, '198.51.100.1', 'Agent/9', 'US', DATE_SUB(UTC_TIMESTAMP(6), INTERVAL {$age} DAY))");
    $st->bind_param('ssss', $action, $etype, $eid, $details);
    $st->execute();
    $id = (int)$st->insert_id;
    $st->close();
    return $id;
}
$db->query('DELETE FROM tblActivityLog');
$db->query('DELETE FROM tblActivityLogRetentionRuns');
/* the pure function first: line breaks, tabs, unicode escapes, nesting, a key that is an email, non-JSON */
$g1 = activityLogRetentionScrubEmailDetails(json_encode(['note' => "line one\r\njohn@example.test wrote", 'keep' => 1]));
chk('G1: CRLF before an email gives valid JSON with the email gone and the rest kept', $g1 !== null && !$g1[1] && ($d = json_decode($g1[0], true)) !== null && !str_contains($g1[0], 'john@') && $d['keep'] === 1 && str_contains($d['note'], "\r\n[removed] wrote"), (string)($g1[0] ?? ''));
$g2 = activityLogRetentionScrubEmailDetails(json_encode(['a' => "x\tsam@example.test\t"]));
chk('G2: tab before an email gives valid JSON', $g2 !== null && ($d = json_decode($g2[0], true)) !== null && $d['a'] === "x\t[removed]\t", (string)($g2[0] ?? ''));
$g3 = activityLogRetentionScrubEmailDetails('{"u":"caf\u00e9 \u00fcber pat@example.test \ud83d\ude00"}');
chk('G3: unicode escapes beside an email are kept (as real characters) and the email is gone', $g3 !== null && ($d = json_decode($g3[0], true)) !== null && $d['u'] === "caf\u{e9} \u{fc}ber [removed] \u{1F600}", (string)($g3[0] ?? ''));
$g3b = activityLogRetentionScrubEmailDetails('{"u":"mail pat\u0040example.test now"}');
chk('G3b: an at-sign written as a JSON escape is found too', $g3b !== null && ($d = json_decode($g3b[0], true)) !== null && $d['u'] === 'mail [removed] now');
$g4 = activityLogRetentionScrubEmailDetails(json_encode(['l' => [['a' => ['b' => ["deep\nx@y.org", 5, null, true]]], 'plain'], 'o' => new stdClass()]));
chk('G4: nested arrays and objects at every depth are cleaned; numbers, null, true and an empty object survive', $g4 !== null && ($d = json_decode($g4[0], true)) !== null && $d['l'][0]['a']['b'] === ["deep\n[removed]", 5, null, true] && $d['l'][1] === 'plain' && str_contains($g4[0], '"o":{}'), (string)($g4[0] ?? ''));
$g5 = activityLogRetentionScrubEmailDetails('{"a@b.example":1,"c@d.example":2,"[removed]":3}');
chk('G5: an email used as a KEY name is replaced, and keys that collide keep both values', $g5 !== null && ($d = json_decode($g5[0], true)) !== null && !preg_match('/@/', $g5[0]) && count($d) === 3 && array_sum($d) === 6, (string)($g5[0] ?? ''));
$g6 = activityLogRetentionScrubEmailDetails('not json at all pat@example.test {');
chk('G6: text that is not JSON is replaced by the fixed marker and flagged', $g6 !== null && $g6[1] === true && $g6[0] === ACTIVITY_LOG_RETENTION_UNREADABLE_MARKER && json_decode($g6[0], true) === ['note' => 'details removed']);
chk('G7: Details with no email-like text is left alone (null)', activityLogRetentionScrubEmailDetails('{"a":"no email here","b":[1,2]}') === null);
chk('G8: a JSON text that is just a string is cleaned', ($r = activityLogRetentionScrubEmailDetails('"mail me\\n x@y.org"')) !== null && json_decode($r[0]) === "mail me\n [removed]");

/* real rows, through the whole run */
$e1 = insg($db, '120', 'song.update', 'song', 'CP-0117', json_encode(['note' => "first\r\nline pat@example.test end", 'keep' => 'yes']));
$e2 = insg($db, '120', 'song.update', 'song', 'CP-0118', json_encode(['note' => "a\tb\tpat@example.test", 'username' => 'pat']));
$e3 = insg($db, '120', 'catalogue.update', 'catalogue', '5', json_encode(['rows' => [['n' => "x\ny@z.org"]], 'k@k.example' => 'v']));
$e4 = insg($db, '120', 'lyrics.enrichment_orphaned', 'song', 'CP-0119', json_encode(['line' => "text\nbob@example.test"]));
$e5 = insg($db, '5', 'song.update', 'song', 'CP-0120', json_encode(['note' => "young\njohn@example.test"]));
$e6 = insg($db, '120', 'song.update', 'song', 'CP-0121', '{"u":"pat\u0040example.test"}');
$dryG = activityLogRetentionRun($db, false);
chk('G9: the dry run counts the five old song and catalogue lines with email text, changing nothing', $dryG['emailTextRows'] === 4 && (int)one($db, "SELECT COUNT(*) FROM tblActivityLogRetentionRuns") === 0 && str_contains((string)one($db, "SELECT Details FROM tblActivityLog WHERE Id = {$e1}"), 'pat@'), json_encode([$dryG['emailTextRows'], $dryG['error']]));
$runG = activityLogRetentionRun($db, true);
chk('G10: the real run finishes with no error', $runG['error'] === null && $runG['refused'] === null, (string)$runG['error']);
$all = [];
foreach ([$e1, $e2, $e3, $e6] as $id) { $all[$id] = (string)one($db, "SELECT Details FROM tblActivityLog WHERE Id = {$id}"); }
chk('G11: every cleaned Details still decodes as JSON and holds no email-like text', array_reduce($all, static fn(bool $c, string $t): bool => $c && json_decode($t, true) !== null && preg_match('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\\.[A-Za-z]{2,}/', (string)json_decode('"' . '' . '"')) === 0 && preg_match('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\\.[A-Za-z]{2,}/', $t) === 0 && !str_contains($t, '\\u0040'), true), json_encode($all));
$d1 = json_decode($all[$e1], true); $d2 = json_decode($all[$e2], true); $d3 = json_decode($all[$e3], true);
chk('G12: the rest of each line is kept; the person key and the email-named key are gone', $d1['keep'] === 'yes' && str_contains($d1['note'], "\r\nline [removed] end") && !isset($d2['username']) && $d2['note'] === "a\tb\t[removed]" && $d3['rows'][0]['n'] === "x\n[removed]" && !preg_match('/@/', $all[$e3]), json_encode($all));
chk('G13: a lyric-orphan line is untouched and a young line is untouched', str_contains((string)one($db, "SELECT Details FROM tblActivityLog WHERE Id = {$e4}"), 'bob@example.test') && str_contains((string)one($db, "SELECT Details FROM tblActivityLog WHERE Id = {$e5}"), 'john@example.test'));
chk('G14: the record names the step, with the number of rows', (int)one($db, "SELECT SUM(RowsChanged) FROM tblActivityLogRetentionRuns WHERE ChangeKind = 'email_text_replaced'") === 4);
chk('G15: a second run changes nothing and records nothing more', ($n1 = (int)one($db, 'SELECT COUNT(*) FROM tblActivityLogRetentionRuns')) > 0 && activityLogRetentionRun($db, true)['emailTextRows'] === 0 && (int)one($db, 'SELECT COUNT(*) FROM tblActivityLogRetentionRuns') === $n1);

/* a failing step: its record is written in the same transaction as the step, earlier steps keep theirs */
$db->query('DELETE FROM tblActivityLog');
$db->query('DELETE FROM tblActivityLogRetentionRuns');
for ($i = 0; $i < 4; $i++) { insg($db, '120', 'song.update', 'song', 'S' . $i, json_encode(['note' => "a\nz{$i}@example.test"])); }
$cnt0 = (int)one($db, 'SELECT COUNT(*) FROM tblActivityLogRetentionRuns');
$db->query("CREATE TRIGGER t2401_fail BEFORE UPDATE ON tblActivityLog FOR EACH ROW BEGIN IF NEW.EntityId = 'S3' AND INSTR(CAST(NEW.Details AS CHAR), '@') = 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure'; END IF; END");
$fail1 = activityLogRetentionRun($db, true, 2);   /* steps of 2: S0+S1 are saved, S2+S3 fail together */
$db->query('DROP TRIGGER t2401_fail');
chk('G16: a fault stops the run with a plain error, not an exception', is_string($fail1['error']) && str_contains($fail1['error'], 'stopped part-way'), (string)$fail1['error']);
chk('G17: the step that failed changed nothing (both rows still hold their email), the earlier step is saved with its record', substr_count(implode('', array_column($db->query("SELECT Details FROM tblActivityLog WHERE EntityId IN ('S2','S3')")->fetch_all(MYSQLI_ASSOC), 'Details')), '@example.test') === 2
    && !str_contains((string)one($db, "SELECT Details FROM tblActivityLog WHERE EntityId = 'S0'"), '@') && (int)one($db, "SELECT COALESCE(SUM(RowsChanged),0) FROM tblActivityLogRetentionRuns WHERE ChangeKind = 'email_text_replaced'") === 2);
$fix = activityLogRetentionRun($db, true, 2);
chk('G18: after the cause is gone a second run finishes the rest, and the record totals match', $fix['error'] === null && (int)one($db, "SELECT SUM(RowsChanged) FROM tblActivityLogRetentionRuns WHERE ChangeKind = 'email_text_replaced'") === 4);

/* old browser-error reports (b) */
$db->query('DELETE FROM tblActivityLog');
$db->query('DELETE FROM tblActivityLogRetentionRuns');
$je = insg($db, '3', 'client.jserror', 'client', 'abc123', json_encode(['kind' => 'error', 'message' => 'failed at /setlist/shared/' . $tok, 'source' => 'https://ihymns.app/setlist/shared/' . $tok . '/x.js', 'line' => 3, 'stack' => ['at f (/setlist/shared/' . $tok . ')', 'at g (/app.js:1)'], 'path' => '/setlist/shared/' . $tok]));
$jn = insg($db, '3', 'client.jserror', 'client', 'def456', json_encode(['kind' => 'error', 'message' => 'plain', 'stack' => ['at g (/app.js:1)']]));
$dryJ = activityLogRetentionRun($db, false);
chk('G19: dry run counts the one old error report that holds an edit link', $dryJ['errorReportRows'] === 1, (string)$dryJ['errorReportRows']);
$runJ = activityLogRetentionRun($db, true);
$jd = (string)one($db, "SELECT Details FROM tblActivityLog WHERE Id = {$je}");
chk('G20: the message, source, path and every stack line lose the secret (young lines too), the rest stays', !str_contains($jd, $tok) && substr_count($jd, '[token]') === 4 && json_decode($jd, true)['line'] === 3 && $runJ['errorReportRows'] === 1 && str_contains((string)one($db, "SELECT Details FROM tblActivityLog WHERE Id = {$jn}"), 'plain'));
chk('G21: a record line names the error-report step', (int)one($db, "SELECT COUNT(*) FROM tblActivityLogRetentionRuns WHERE ChangeKind = 'error_report_secret_removed'") === 1 && activityLogRetentionRun($db, true)['errorReportRows'] === 0);

/* user lines: target_id and uploaded_by */
$db->query('DELETE FROM tblActivityLog');
$u1 = insg($db, '120', 'account.reset_help.issue', 'user', '7', json_encode(['actor_id' => 3, 'target_id' => 7, 'kind' => 'link']));
$u2 = insg($db, '120', 'api.admin.tag.merge', 'tag', '9', json_encode(['source_id' => 8, 'target_id' => 9]));
$u3 = insg($db, '120', 'admin.database_script', 'database', 'x.php', json_encode(['filename' => 'x.php', 'uploaded_by' => 'pat']));
activityLogRetentionRun($db, true);
$du1 = json_decode((string)one($db, "SELECT Details FROM tblActivityLog WHERE Id = {$u1}"), true);
$du2 = json_decode((string)one($db, "SELECT Details FROM tblActivityLog WHERE Id = {$u2}"), true);
$du3 = json_decode((string)one($db, "SELECT Details FROM tblActivityLog WHERE Id = {$u3}"), true);
chk('G22: on a user line target_id and actor_id go, the harmless key stays', !isset($du1['target_id']) && !isset($du1['actor_id']) && ($du1['kind'] ?? '') === 'link', json_encode($du1));
chk('G23: on a tag merge line target_id (a tag number, not a person) is kept', ($du2['target_id'] ?? null) === 9 && ($du2['source_id'] ?? null) === 8, json_encode($du2));
chk('G24: uploaded_by is removed and the file name kept', !isset($du3['uploaded_by']) && ($du3['filename'] ?? '') === 'x.php', json_encode($du3));

/* the server check and the plain-words promises */
chk('G25: this server passes the REGEXP_REPLACE check the job needs', activityLogRetentionServerReady($db));
$srcG = (string)file_get_contents($web . '/includes/activity_log_retention.php');
chk('G26: the job states its server needs in its header, its summary, the CLI help and the admin card', str_contains($srcG, 'MySQL 8+ (MariaDB 10.5+)') && str_contains(activityLogRetentionSummaryText(['mode' => 'dry-run', 'accountDays' => 90, 'ipDays' => 90, 'accountRows' => 0, 'queryRows' => 0, 'tokenRows' => 0, 'ipRows' => 0, 'ipByCountry' => [], 'emailTextRows' => 0, 'unreadableRows' => 0, 'errorReportRows' => 0, 'regions' => [], 'recordReady' => true, 'refused' => null, 'error' => null]), 'MySQL 8+ / MariaDB 10.5+')
    && str_contains((string)file_get_contents($repo . '/appWeb/.sql/activity-log-retention.php'), 'MariaDB 10.5') && str_contains((string)file_get_contents($web . '/manage/activity-log.php'), 'MariaDB 10.5'));
chk('G27: the raw-JSON text replace is gone: no REGEXP_REPLACE is applied to a CAST of the Details column', !preg_match('/REGEXP_REPLACE\(\s*CAST\(/', $srcG));

echo "\nD3. refused without the record table\n";
$db->query('DROP TABLE tblActivityLogRetentionRuns');
$beforeRef = (string)one($db, "SELECT SUM(CRC32(CONCAT_WS('|', IFNULL(UserId,''), IpAddress, IFNULL(Details,''), UserAgent))) FROM tblActivityLog");
$refused = activityLogRetentionRun($db, true);
$afterRef = (string)one($db, "SELECT SUM(CRC32(CONCAT_WS('|', IFNULL(UserId,''), IpAddress, IFNULL(Details,''), UserAgent))) FROM tblActivityLog");
chk('a real run without the record table is refused and changes nothing', $refused['refused'] !== null && $beforeRef === $afterRef);
$dryNoTable = activityLogRetentionRun($db, false);
chk('a dry run still works without the record table', $dryNoTable['refused'] === null && $dryNoTable['recordReady'] === false);

/* ---- E. Mirrors --------------------------------------------------------------------------------- */
echo "\nE. schema mirror and registry\n";
$mig = (string)file_get_contents($repo . '/appWeb/.sql/migrate-activity-log-retention-audit.php');
$sch = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
preg_match("/<<<'SQL'\\n(.*?)\\nSQL;?\\]/s", $mig, $m1);
preg_match('/CREATE TABLE IF NOT EXISTS tblActivityLogRetentionRuns \\((.*?)\\n;?\\s*$/s', substr($sch, (int)strpos($sch, 'CREATE TABLE IF NOT EXISTS tblActivityLogRetentionRuns')), $unused);
$norm = static fn(string $s): string => preg_replace('/\\s+/', ' ', trim(str_replace('IF NOT EXISTS ', '', $s)));
$schStart = strpos($sch, 'CREATE TABLE IF NOT EXISTS tblActivityLogRetentionRuns');
$schEnd = strpos($sch, ";\n", (int)$schStart);
$schDdl = substr($sch, (int)$schStart, (int)$schEnd - (int)$schStart);
chk('schema.sql carries the same table text as the migration', isset($m1[1]) && $norm($m1[1]) === $norm($schDdl));
$reg = (string)file_get_contents($web . '/manage/includes/migration-registry.php');
chk('the registry probe reads the live schema for the record table', str_contains($reg, "!_migProbe_tableExists(\$db, 'tblActivityLogRetentionRuns')"));

$db->query("DROP DATABASE IF EXISTS `{$name}`");
echo "\n" . ($fail === 0 ? 'ALL PASSED' : "{$fail} FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
