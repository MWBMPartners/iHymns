<?php

declare(strict_types=1);

/**
 * iHymns - tidying Works that were split in two, with a real database (#2604)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: makes the old kind of pair, joins it, checks the old address still
 * opens, undoes it and checks every row is back. Plan:
 * docs/plans/work-from-identifiers.md sections 5 and 6 (decision D-259).
 *
 * Needs IHYMNS_TEST_DSN. Without it, says NOT RUN.
 *   php tests/php/test-work-pairs-db.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $ok, mixed $detail = ''): void
{
    global $fail, $pass;
    if ($ok) { $pass++; echo "  PASS  {$label}\n"; return; }
    $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : ' - ' . (is_string($detail) ? $detail : json_encode($detail))) . "\n";
}

$ctx = lh_boot('ihymns_t2604_pairs_' . getmypid());
if ($ctx === null) {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });

$d = $ctx['dsn'];
define('DB_HOST', $d['h']); define('DB_PORT', $d['p']); define('DB_USER', $d['u']);
define('DB_PASS', $d['w']); define('DB_NAME', $ctx['dbName']);
$seed = lh_seed($ctx);
$token = $seed['token'];
$db = $ctx['db'];
$db->query("INSERT IGNORE INTO tblIlyricsIdSequence (EntityType, Prefix) VALUES ('song', 'ILS'), ('work', 'ILW')");
require_once $ctx['repo'] . '/appWeb/public_html/includes/work_pairs.php';

function rows(\mysqli $db, string $sql): array { return $db->query($sql)->fetch_all(MYSQLI_ASSOC); }
/** Every row the join may touch, for before/after comparison. */
function snapshot(\mysqli $db): array
{
    return [
        rows($db, 'SELECT * FROM `tblWorks` ORDER BY `Id`'),
        rows($db, 'SELECT * FROM `tblWorkSongs` ORDER BY `WorkId`, `SongId`'),
    ];
}
function insertWork(\mysqli $db, array $row): int
{
    $cols = array_keys($row);
    $stmt = $db->prepare('INSERT INTO `tblWorks` (`' . implode('`, `', $cols) . '`) VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
    $values = array_values($row);
    $stmt->bind_param(str_repeat('s', count($values)), ...$values);
    $stmt->execute();
    return (int)$db->insert_id;
}
/** One split pair as the old code made it. Returns [parentId, childId]. */
function pair(\mysqli $db, int $n, array $parentExtra = [], array $childExtra = []): array
{
    $title = "Split {$n}";
    $p = insertWork($db, ['Title' => $title, 'Slug' => "split-{$n}", 'Iswc' => sprintf('T-000.000.%03d-0', $n), 'IlId' => sprintf('ILW%010d', 900 + $n)] + $parentExtra);
    $c = insertWork($db, $childExtra + ['Title' => $title, 'Slug' => "split-{$n}-2", 'Ccli' => (string)(5000000 + $n), 'ParentWorkId' => $p]);
    return [$p, $c];
}
function fresh(\mysqli $db): void
{
    foreach (['tblWorkRedirects', 'tblWorkSongs', 'tblWorkExternalLinks', 'tblWorks'] as $t) { $db->query("DELETE FROM `{$t}`"); }
}
function apiPairs(array $ctx, string $token, string $action, ?array $body = null): array
{
    return lh_call($ctx, 'alpha', $action, ['bearer' => $token] + ($body === null ? [] : ['body' => $body]));
}

echo "a pair is listed, joined, followed and undone\n";
[$p, $c] = pair($db, 1);
$db->query("INSERT INTO `tblWorkSongs` (`WorkId`, `SongId`, `IsCanonical`, `SortOrder`) VALUES ({$c}, 'CP-1', 1, 0)");
$before = snapshot($db);
$list = apiPairs($ctx, $token, 'admin_work_pairs');
chk('listed as exact', ($list['data']['ready'] ?? null) === true && count($list['data']['exact'] ?? []) === 1 && ($list['data']['other'] ?? null) === [], $list['raw']);
chk('an ordinary account is refused', apiPairs($ctx, $seed['token2'], 'admin_work_pairs')['status'] === 403);
chk('counting changed nothing', snapshot($db) === $before);
/* A browser signed in by cookie (no bearer header) reaches the action too. */
$cookie = lh_page($ctx, 'alpha', '/api.php', ['query' => '?action=admin_work_pair_join', 'cookie' => $token, 'post' => ['parentId' => 0]]);
chk('a cookie sign-in is checked and answered, not broken', $cookie['status'] === 404, $cookie['status'] . ' ' . $cookie['raw']);
$r = apiPairs($ctx, $token, 'admin_work_pair_join', ['parentId' => $p, 'childId' => $c]);
$now = rows($db, 'SELECT * FROM `tblWorks`');
chk('joined: one Work, the song\'s, with both numbers', $r['status'] === 200 && count($now) === 1 && (int)$now[0]['Id'] === $c
    && $now[0]['Iswc'] === 'T-000.000.001-0' && $now[0]['Ccli'] === '5000001' && $now[0]['ParentWorkId'] === null, [$r['raw'], $now]);
chk('the song is still filed', count(rows($db, "SELECT * FROM `tblWorkSongs` WHERE `WorkId` = {$c}")) === 1);
foreach (['old address' => 'split-1', 'old internal id' => 'ILW0000000901', 'old number' => (string)$p] as $what => $ref) {
    $got = lh_call($ctx, 'alpha', 'work', ['query' => (ctype_digit($ref) ? '&id=' : '&slug=') . $ref]);
    chk("the {$what} opens the kept Work", $got['status'] === 200 && str_contains($got['raw'], 'split-1-2'), $got['status'] . ' ' . substr($got['raw'], 0, 200));
}
chk('the retired address is not given to a new Work', workSlugEnsureUnique($db, 'split-1') !== 'split-1');
$redirect = (int)($r['data']['redirectId'] ?? 0);
$u = apiPairs($ctx, $token, 'admin_work_pair_undo', ['redirectId' => $redirect]);
chk('undone: every row is back as it was', $u['status'] === 200 && snapshot($db) === $before, [$u['raw'], snapshot($db), $before]);
chk('and the redirect is gone', rows($db, 'SELECT * FROM `tblWorkRedirects`') === []);

echo "no undo after the kept Work was edited\n";
$r = workPairJoin($db, $p, $c, 1);
$db->query("UPDATE `tblWorks` SET `Notes` = 'edited since' WHERE `Id` = {$c}");
$u = apiPairs($ctx, $token, 'admin_work_pair_undo', ['redirectId' => (int)($r['redirectId'] ?? 0)]);
chk('refused, and nothing moved', $u['status'] === 409 && ($u['data']['reason'] ?? '') === 'changed' && count(rows($db, 'SELECT * FROM `tblWorks`')) === 1, $u['raw']);

echo "pairs that are not exact are never joined\n";
fresh($db);
$cases = [
    'notes' => pair($db, 11, ['Notes' => 'keep me']),
    'song of its own' => pair($db, 12),
    'two children' => pair($db, 13),
    'other title' => pair($db, 14, [], ['Title' => 'Another name', 'Slug' => 'split-14-2', 'Ccli' => '5000014']),
    'web link' => pair($db, 15),
    'detail the child lacks' => pair($db, 16, ['Bowi' => 'bowi-x']),
];
$db->query("UPDATE `tblWorks` SET `ParentWorkId` = {$cases['other title'][0]} WHERE `Id` = {$cases['other title'][1]}");
$db->query("INSERT INTO `tblWorkSongs` (`WorkId`, `SongId`, `IsCanonical`, `SortOrder`) VALUES ({$cases['song of its own'][0]}, 'CP-2', 1, 0)");
insertWork($db, ['Title' => 'Split 13', 'Slug' => 'split-13-3', 'Ccli' => '5999999', 'ParentWorkId' => $cases['two children'][0]]);
$db->query("INSERT INTO `tblExternalLinkTypes` (`Slug`, `Name`) VALUES ('t2604', 'T2604')");
$db->query("INSERT INTO `tblWorkExternalLinks` (`WorkId`, `LinkTypeId`, `Url`) VALUES ({$cases['web link'][0]}, {$db->insert_id}, 'https://example.test/x')");
$exact = pair($db, 17);
$list = workPairsList($db);
chk('only the clean pair is exact', array_column($list['exact'], 'parentId') === [$exact[0]], $list['exact']);
$before = snapshot($db);
foreach ($cases as $name => [$pp, $cc]) {
    $r = apiPairs($ctx, $token, 'admin_work_pair_join', ['parentId' => $pp, 'childId' => $cc]);
    chk("refused: {$name}", $r['status'] === 409 && ($r['data']['reason'] ?? '') === 'not_exact', $r['raw']);
}
$r = apiPairs($ctx, $token, 'admin_work_pair_join', ['parentId' => $exact[0], 'childId' => $cases['notes'][1]]);
chk('refused: a child of another parent', $r['status'] === 409, $r['raw']);
chk('no refusal changed anything', snapshot($db) === $before);
$r = apiPairs($ctx, $token, 'admin_work_pair_join', ['all' => true]);
chk('Join all joins the exact pair only', ($r['data']['joined'] ?? null) === 1 && ($r['data']['refused'] ?? null) === []
    && rows($db, "SELECT * FROM `tblWorks` WHERE `Id` = {$exact[0]}") === [] && count(rows($db, 'SELECT * FROM `tblWorks`')) === count($before[0]) - 1, $r['raw']);

echo "the page\n";
fresh($db);
[$p, $c] = pair($db, 21);
$page = lh_page($ctx, 'alpha', '/manage/works.php', ['cookie' => $token]);
chk('shows the pair with Join and Join all', $page['status'] === 200 && str_contains($page['raw'], 'Works split in two')
    && str_contains($page['raw'], 'Join all exact pairs') && !str_contains($page['raw'], 'Fatal error'), $page['status']);
preg_match('/name="csrf_token" value="([a-f0-9]+)"/', $page['raw'], $m);
$post = lh_page($ctx, 'alpha', '/manage/works.php', ['cookie' => $token, 'post' => ['action' => 'pair_join', 'csrf_token' => $m[1] ?? '', 'parent_id' => $p, 'child_id' => $c]]);
chk('the Join button joins', str_contains($post['raw'], 'The two works are now one.') && count(rows($db, 'SELECT * FROM `tblWorks`')) === 1, $post['status']);
chk('and offers Undo', str_contains($post['raw'], 'name="action" value="pair_undo"'));

echo "before the database card has run\n";
$db->query('DROP TABLE `tblWorkRedirects`');
fresh_without_redirects($db);
[$p, $c] = pair($db, 31);
$before = snapshot($db);
$r = apiPairs($ctx, $token, 'admin_work_pair_join', ['parentId' => $p, 'childId' => $c]);
chk('the list works but joining waits for the card', $r['status'] === 409 && ($r['data']['reason'] ?? '') === 'not_ready'
    && snapshot($db) === $before && (apiPairs($ctx, $token, 'admin_work_pairs')['data']['ready'] ?? null) === false, $r['raw']);
chk('the page still loads', lh_page($ctx, 'alpha', '/manage/works.php', ['cookie' => $token])['status'] === 200);

echo "the database card\n";
/* Run the script against THIS database: a copy beside its own credentials file. */
$tmp = sys_get_temp_dir() . '/ihymns-2604-card-' . getmypid();
mkdir($tmp . '/.sql', 0700, true);
mkdir($tmp . '/.auth', 0700);
copy($ctx['repo'] . '/appWeb/.sql/migrate-work-redirects.php', $tmp . '/.sql/migrate-work-redirects.php');
$creds = "<?php\n";
foreach (['DB_HOST' => $d['h'], 'DB_PORT' => $d['p'], 'DB_USER' => $d['u'], 'DB_PASS' => $d['w'], 'DB_NAME' => $ctx['dbName']] as $k => $v) {
    $creds .= 'define(' . var_export($k, true) . ', ' . var_export($v, true) . ");\n";
}
file_put_contents($tmp . '/.auth/db_credentials.php', $creds);
$run = static fn(): string => (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp . '/.sql/migrate-work-redirects.php') . ' 2>&1');
$first = $run();
chk('creates the table', str_contains($first, '[OK] created tblWorkRedirects'), $first);
$second = $run();
chk('and is safe to run again', str_contains($second, '[SKIP]') && !str_contains($second, 'ERROR'), $second);
$r = apiPairs($ctx, $token, 'admin_work_pair_join', ['parentId' => $p, 'childId' => $c]);
chk('joining works afterwards', $r['status'] === 200, $r['raw']);
unlink($tmp . '/.sql/migrate-work-redirects.php'); unlink($tmp . '/.auth/db_credentials.php');
rmdir($tmp . '/.sql'); rmdir($tmp . '/.auth'); rmdir($tmp);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);

function fresh_without_redirects(\mysqli $db): void
{
    foreach (['tblWorkSongs', 'tblWorkExternalLinks', 'tblWorks'] as $t) { $db->query("DELETE FROM `{$t}`"); }
}
