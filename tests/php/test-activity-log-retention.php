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
chk('a short view link in the path is also hidden', activityLogScrubPath('/setlist/shared/a1b2c3d4') === '/setlist/shared/[token]');
chk('other paths are unchanged', activityLogScrubPath('/song/CP-0117') === '/song/CP-0117');
chk('a set-list API call keeps no id', !str_contains(activityLogScrubQuery('action=setlist_get&id=' . $tok), $tok) && str_contains(activityLogScrubQuery('action=setlist_get&id=' . $tok), 'action=setlist_get'));
chk('any long id on another action is not kept', !str_contains(activityLogScrubQuery('action=song_detail&id=' . $tok), $tok));
chk('a normal short id is still kept', activityLogScrubQuery('action=song_detail&id=CP-0117') === 'action=song_detail&id=CP-0117');
chk('the Referer drops the token too', activityLogScrubReferrer('https://ihymns.app/setlist/shared/' . $tok . '?x=1') === 'https://ihymns.app/setlist/shared/[token]');
chk('an EntityId token becomes a short stable hash', ($h1 = activityLogScrubEntityId($tok)) !== $tok && str_starts_with($h1, 'h:') && strlen($h1) < 20 && $h1 === activityLogScrubEntityId($tok));
chk('a normal short EntityId is unchanged', activityLogScrubEntityId('CP-0117') === 'CP-0117' && activityLogScrubEntityId('42') === '42');
$_SERVER['REQUEST_URI'] = '/setlist/shared/' . $tok . '?action=setlist_get&id=' . $tok;
$_SERVER['HTTP_REFERER'] = 'https://ihymns.app/setlist/shared/' . $tok;
activityLogWriteRequestLine('web', microtime(true));
logActivity('setlist.share_create', 'setlist', $tok, ['name' => 'Sunday', 'scope' => 'edit']);
$tokRows = $db->query("SELECT CONCAT_WS('|', IFNULL(Details,''), IFNULL(Referrer,''), IFNULL(RequestPath,''), EntityId) FROM tblActivityLog ORDER BY Id DESC LIMIT 2")->fetch_all(MYSQLI_NUM);
chk('no stored column of the real request line or the share row holds the token', !str_contains(json_encode($tokRows), $tok), json_encode($tokRows));
chk('the share row has the hash as EntityId', str_contains(json_encode($tokRows), 'h:'));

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
chk('the real cap is 5000', ACTIVITY_LOG_RETENTION_BATCH === 5000);
chk('nothing is left to do after the small steps', (int)one($db, "SELECT COUNT(*) FROM tblActivityLog WHERE UserId IS NOT NULL OR IpProxyChAin IS NOT NULL OR Details LIKE '%query%'") === 0);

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
