<?php

declare(strict_types=1);

/**
 * iHymns - licence-usage records outlive a deleted song (#2523, D-216)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: made-up songs are used, then deleted for good every way the site can
 * delete them. The reports must count the same before and after.
 *
 * DETAILED: a real database. The old table shape is built by the old card, the
 * new card is then run (whole, and after each half-finished state), and songs
 * are destroyed through songPurge() and both real "delete the whole book"
 * requests. Without IHYMNS_TEST_DSN the database part prints SKIP: NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-usage-records-survive.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';

/* ---- child: run one database card as the set-up page would ---------------- */
if (($argv[1] ?? '') === 'card') {
    define('DB_HOST', $argv[3]); define('DB_PORT', $argv[4]); define('DB_USER', $argv[5]);
    define('DB_PASS', $argv[6]); define('DB_NAME', $argv[7]); define('IHYMNS_SETUP_DASHBOARD', true);
    define('IHYMNS_INCLUDES_DIR', $web . '/includes');
    $_SERVER['SCRIPT_FILENAME'] = 'test';
    require $argv[2];
    exit(0);
}

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}
$is = static function (string $label, mixed $want, mixed $got): void { chk($label, $got === $want, 'got ' . json_encode($got)); };

/* ---- every place that deletes songs for good keeps the details first ------ */
echo "every DELETE FROM tblSongs\n";
$deletes = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() !== 'php') { continue; }
    $code = '';
    foreach (token_get_all((string)file_get_contents($file->getPathname())) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) { continue; }
        $code .= is_array($token) ? $token[1] : $token;
    }
    if (!preg_match_all('~DELETE\s+FROM\s+`?tblSongs\b`?~i', $code, $m, PREG_OFFSET_CAPTURE)) { continue; }
    $name = substr($file->getPathname(), strlen($web) + 1);
    if ($name === 'includes/duplicate_song_admin.php') { continue; } /* a merge moves the records first (#2520) */
    $from = 0;
    foreach ($m[0] as [, $at]) {
        /* The call must be between the previous delete (or start) and this one, and close by. */
        $before = substr($code, max($from, $at - 3000), $at - max($from, $at - 3000));
        $deletes[] = $name;
        chk("{$name}: details are kept just before the delete", str_contains($before, 'usageRecordsKeepDetails('));
        $from = $at;
    }
}
chk('the delete places were found', count($deletes) >= 3, implode(', ', $deletes));

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    echo "\n{$pass} passed, {$fail} failed\n";
    exit($fail ? 1 : 0);
}

ini_set('error_log', '/dev/null');
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require __DIR__ . '/lib/live_http_harness.php';
$ctx = lh_boot('ihymns_t2523_usage');
if ($ctx === null) { echo "  FAIL  the database named in IHYMNS_TEST_DSN cannot be reached\n"; exit(1); }
['h' => $h, 'p' => $p, 'u' => $u, 'w' => $w] = $ctx['dsn'];
define('DB_HOST', $h); define('DB_PORT', (string)$p); define('DB_USER', $u); define('DB_PASS', $w); define('DB_NAME', $ctx['dbName']);
$db = $ctx['db'];
require_once $web . '/includes/db_mysql.php';
$GLOBALS['_mysqliConnection'] = $db;
require_once $web . '/includes/song_soft_delete.php';
require_once $web . '/includes/ccli_report.php';
$hasCore = is_file($web . '/includes/usage_records.php');
if ($hasCore) { require_once $web . '/includes/usage_records.php'; }

/* The card runs from a copy of .sql beside an empty credentials file; the connection comes from constants. */
$tmp = sys_get_temp_dir() . '/ihymns-t2523-' . getmypid();
mkdir($tmp . '/.sql', 0700, true); mkdir($tmp . '/.auth', 0700, true);
file_put_contents($tmp . '/.auth/db_credentials.php', "<?php\n");
foreach (['migrate-usage-events.php', 'migrate-usage-events-keep.php'] as $f) { copy("{$repo}/appWeb/.sql/{$f}", "{$tmp}/.sql/{$f}"); }
register_shutdown_function(static function () use ($tmp, $ctx): void {
    foreach (glob($tmp . '/{.sql,.auth}/*', GLOB_BRACE) as $f) { unlink($f); }
    @rmdir($tmp . '/.sql'); @rmdir($tmp . '/.auth'); @rmdir($tmp);
    lh_stop($ctx);
});
$card = static function (string $script) use ($tmp, $h, $p, $u, $w, $ctx): string {
    $cmd = [PHP_BINARY, __FILE__, 'card', "{$tmp}/.sql/{$script}", $h, (string)$p, $u, $w, $ctx['dbName']];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($proc);
    return $out;
};
$registry = (static function () use ($web): array { $hasCredentials = false; return require $web . '/manage/includes/migration-registry.php'; })();
function _migProbe_tableExists(\mysqli $db, string $t): bool
{
    return $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($t) . "'")->num_rows > 0;
}
$probe = static fn(): bool => isset($registry['usage-events-keep']) && ($registry['usage-events-keep']['probe'])($db);

$all  = static fn(string $sql): array => $db->query($sql)->fetch_all(MYSQLI_NUM);
$show = static fn(): string => preg_replace('~ AUTO_INCREMENT=\d+~', '', (string)$db->query('SHOW CREATE TABLE tblSongUsageEvents')->fetch_row()[1]);
/* Key and link order differs between a fresh and an altered table; the content must not. */
$norm = static function (string $create): array { $l = array_map(static fn($x) => rtrim(trim($x), ','), explode("\n", $create)); sort($l); return $l; };
$fresh = $show();

$oldShape = static function () use ($db, $card): void {
    $db->query('DROP TABLE tblSongUsageEvents');
    $card('migrate-usage-events.php');
};
$old = static function () use ($db, $oldShape): void {
    $oldShape();
    $db->query("INSERT INTO tblSongUsageEvents (SongId, UsedAt, UsageContext, Quantity) VALUES ('CP-1', '2026-01-02', 'printed', 3)");
};

$seed = lh_seed($ctx);
echo "the database card\n";
chk('a fresh install needs no card', isset($registry['usage-events-keep']) && !$probe());
$keptAdds = [
    "ALTER TABLE tblSongUsageEvents ADD COLUMN `KeptSongId` VARCHAR(20) NULL DEFAULT NULL COMMENT 'Copy of the song id, never a link: a deleted id can be given to a new song (#2523)' AFTER `MetaJson`",
    'ALTER TABLE tblSongUsageEvents DROP FOREIGN KEY fk_Usage_Song',
    "ALTER TABLE tblSongUsageEvents MODIFY `SongId` VARCHAR(20) NULL DEFAULT NULL COMMENT 'FK to tblSongs.SongId; empty once the song is deleted for good (#2523)'",
    'ALTER TABLE tblSongUsageEvents ADD CONSTRAINT fk_Usage_Song FOREIGN KEY (SongId) REFERENCES tblSongs(SongId) ON DELETE SET NULL ON UPDATE CASCADE',
];
foreach ([0, 1, 2, 3, 4] as $steps) {
    $label = $steps === 0 ? 'from the old shape' : "stopped after part {$steps}";
    $old();
    foreach (array_slice($keptAdds, 0, $steps) as $sql) {
        try { $db->query($sql); } catch (\Throwable $e) { chk("{$label}: set-up", false, $e->getMessage()); }
    }
    chk("{$label}: the card shows as to do", $probe());
    $out = $card('migrate-usage-events-keep.php');
    chk("{$label}: it finishes", str_contains($out, '=== Done.'), $out);
    chk("{$label}: done", !$probe());
    chk("{$label}: the same table as a fresh install", $norm($show()) === $norm($fresh), implode(' | ', array_merge(array_diff($norm($show()), $norm($fresh)), array_diff($norm($fresh), $norm($show())))));
    $is("{$label}: the record is kept and filled", [['CP-1', 'CP-1', 'Song 1', '3']], array_map(static fn($r) => array_map('strval', $r), $all('SELECT SongId, KeptSongId, KeptTitle, Quantity FROM tblSongUsageEvents')));
}
$old();
$out = $card('migrate-usage-events-keep.php');
chk('the records are filled before the link is changed', ($copied = strpos($out, 'Copied details')) !== false && ($unlinked = strpos($out, 'Removed the old link')) !== false && $copied < $unlinked, $out);
chk('the card is run by hand, not by Apply all', !empty($registry['usage-events-keep']['manual']) && ($registry['usage-events-keep']['manualNote'] ?? '') !== '');
chk('and Set-up shows its own words for it', substr_count((string)file_get_contents($web . '/manage/setup-database.php'), 'manualNote') >= 2);
$out = $card('migrate-usage-events-keep.php');
chk('a second run changes nothing and finishes', str_contains($out, '=== Done.') && !$probe(), $out);
$out = $card('migrate-usage-events.php');
chk('the older card does not undo it', $norm($show()) === $norm($fresh), $out);
/* A song deleted while the card was half done: its record names nothing, and must survive the new link. */
$old();
$db->query('ALTER TABLE tblSongUsageEvents DROP FOREIGN KEY fk_Usage_Song');
$db->query("UPDATE tblSongUsageEvents SET SongId = 'CP-999'");
$out = $card('migrate-usage-events-keep.php');
chk('a record of an already-missing song does not stop the card', str_contains($out, '=== Done.'), $out);
$is('and is kept', [[null, 'CP-999']], $all('SELECT SongId, KeptSongId FROM tblSongUsageEvents'));

/* ---- card not run ---------------------------------------------------------- */
$books = static function () use ($db): void {
    $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name) VALUES ('CP', 'Test Book'), ('PB', 'Page Book'), ('AB', 'Api Book')");
};
$song = static function (string $id, string $title, string $ccli = '111', string $copyright = 'Me') use ($db): void {
    [$book, $n] = explode('-', $id);
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Ccli, Copyright, IsDeleted) VALUES ('{$id}', {$n}, '{$title}', '{$book}', '{$ccli}', '{$copyright}', 0)");
};
$exists = static fn(string $id): bool => $all("SELECT 1 FROM tblSongs WHERE SongId = '{$id}'") !== [];
$purge = static function (string $id) use ($db): array {
    $db->query("UPDATE tblSongs SET IsDeleted = 1 WHERE SongId = '{$id}'");
    return songPurge($db, $id, 1);
};
$deletePage = static function (string $abbr) use ($db, $ctx, $seed, $all): array {
    $id = (int)$all("SELECT Id FROM tblSongbooks WHERE Abbreviation = '{$abbr}'")[0][0];
    return lh_page($ctx, 'production', '/manage/songbooks.php', ['cookie' => $seed['token'],
        'post' => ['action' => 'delete_cascade', 'id' => $id, 'confirm_abbr' => $abbr]]);
};
$deleteApi = static function (string $abbr) use ($ctx, $seed, $all): array {
    $id = (int)$all("SELECT Id FROM tblSongbooks WHERE Abbreviation = '{$abbr}'")[0][0];
    return lh_call($ctx, 'production', 'admin_songbook_delete_cascade', ['bearer' => $seed['token'], 'body' => ['id' => $id, 'confirm_abbreviation' => $abbr]]);
};
$usage = static function (string $id, ?int $org, int $qty, string $context = 'printed') use ($db): void {
    $o = $org === null ? 'NULL' : (string)$org;
    $db->query("INSERT INTO tblSongUsageEvents (SongId, OrgId, UsedAt, UsageContext, Quantity) VALUES ('{$id}', {$o}, '2026-06-10 12:00:00', '{$context}', {$qty})");
};
$db->query("UPDATE tblUsers SET Role = 'global_admin' WHERE Id = 1");
$books();

echo "\nbefore the card is run\n";
$oldShape();
$song('CP-10', 'Used'); $song('CP-11', 'Unused'); $song('PB-1', 'Used page'); $song('AB-1', 'Used api');
foreach (['CP-10', 'PB-1', 'AB-1'] as $id) { $usage($id, 1, 2); }
$count = static fn(): int => (int)$all('SELECT COUNT(*) FROM tblSongUsageEvents')[0][0];
$r = $purge('CP-10');
chk('a song with records is not purged (409)', ($r['ok'] ?? true) === false && ($r['status'] ?? 0) === 409 && $exists('CP-10'), json_encode($r));
$is('with a reason word', 'usage_records_not_ready', $r['reason'] ?? null);
$db->query("UPDATE tblSongs SET IsDeleted = 1 WHERE SongId = 'CP-10'");
$a = lh_call($ctx, 'production', 'admin_song_purge', ['bearer' => $seed['token'], 'body' => ['song_id' => 'CP-10', 'confirm' => 'CP-10']]);
chk('the API purge gives the same reason', $a['status'] === 409 && str_contains($a['raw'], '"reason":"usage_records_not_ready"'), $a['status'] . ' ' . $a['raw']);
$db->query("UPDATE tblSongs SET IsDeleted = 0 WHERE SongId = 'CP-10'");
$r = $deletePage('PB');
chk('nor a book by the admin page', $r['status'] === 409 && $exists('PB-1') && str_contains($r['raw'], 'usage-records update'), (string)$r['status']);
$r = $deleteApi('AB');
chk('nor a book by the API', $r['status'] === 409 && $exists('AB-1'), $r['raw']);
chk('with a reason word', str_contains($r['raw'], '"reason":"usage_records_not_ready"'), $r['raw']);
chk('the API description names it', substr_count((string)file_get_contents($web . '/api-docs.yaml'), 'usage_records_not_ready') >= 2);
$is('every record is still there', 3, $count());
chk('a song with no records deletes as before', ($purge('CP-11')['ok'] ?? false) && !$exists('CP-11'));
$is('the report works as before', 2, (int)(array_column(ccliReportOrgRows($db, [1], '2026-06-01', '2026-06-30', false), 'printed_copies', 'song_id')['CP-10'] ?? -1));

/* ---- card run: delete every way, the totals do not move ------------------- */
echo "\nafter the card\n";
chk('it runs', str_contains($card('migrate-usage-events-keep.php'), '=== Done.'));
$db->query("INSERT INTO tblOrganisations (Id, Name, Slug) VALUES (2, 'Other Church', 'other-church')");
$usage('CP-10', 2, 50); $usage('CP-10', null, 7); $usage('PB-1', 1, 4, 'projected');
$totals = static function (array $rows): array {
    $t = [];
    foreach ($rows as $r) {
        $key = $r['song_id'] . '|' . $r['title'] . '|' . $r['songbook'] . '|' . $r['number'] . '|' . $r['ccli'] . '|' . $r['copyright'];
        if ((int)$r['printed_copies'] + (int)$r['projected_uses'] > 0) { $t[$key] = [(int)$r['printed_copies'], (int)$r['projected_uses']]; }
    }
    ksort($t);
    return $t;
};
$org = static fn(bool $showAll = false): array => ccliReportOrgRows($db, [1], '2026-06-01', '2026-06-30', $showAll);
$sys = static fn(?int $o = null, bool $un = false, bool $showAll = false): array => ccliReportSystemRows($db, '2026-06-01', '2026-06-30', $showAll, $o, $un);
$snap = static fn(): array => [$totals($org()), $totals($sys()), $totals($sys(2)), $totals($sys(null, true)), $totals($org(true))];
$before = $snap();
$n = $count();
$db->query("UPDATE tblSongs SET Title = 'Used, edited' WHERE SongId = 'CP-10'");
$before = $snap();
chk('there is something to lose', array_sum(array_map('count', $before)) >= 8, json_encode($before));
$r = $purge('CP-10');
chk('a song is purged', ($r['ok'] ?? false) && !$exists('CP-10'), json_encode($r));
chk('a book goes by the admin page', !($deletePage('PB')['status'] >= 400) && !$exists('PB-1'));
$r = $deleteApi('AB');
chk('a book goes by the API', $r['status'] === 200 && !$exists('AB-1'), $r['raw']);
$is('no record was lost', $n, $count());
$is('every report total, title and number is the same', $before, $snap());
$rows = array_column($org(), null, 'song_id');
chk('a deleted song is marked', (int)($rows['CP-10']['song_deleted'] ?? 0) === 1);
chk('with the title as it was at deletion', ($rows['CP-10']['title'] ?? '') === 'Used, edited');
$is('deleted songs show no views', [0], array_values(array_unique(array_map(static fn($r) => (int)$r['view_count'], array_filter($sys(), static fn($r) => !empty($r['song_deleted']))))));
$is('an empty church list still returns nothing', [], ccliReportOrgRows($db, [], '2026-06-01', '2026-06-30', false));
chk('another church\'s records never show', array_sum(array_column($org(true), 'printed_copies')) === 6, json_encode($org(true)));
$is('outside the period, deleted songs are not listed', [], ccliReportOrgRows($db, [1], '2025-01-01', '2025-01-31', true));

echo "\na deleted id used again\n";
$books();
$song('CP-10', 'New song', '222', 'Them');
$usage('CP-10', 1, 9);
foreach (['church' => $org(), 'whole system' => $sys()] as $label => $rows) {
    $same = array_values(array_filter($rows, static fn($r) => $r['song_id'] === 'CP-10'));
    $got = [];
    foreach ($same as $r) { $got[$r['title']] = [(int)$r['printed_copies'], $r['ccli'], (int)$r['song_deleted']]; }
    ksort($got);
    chk("{$label}: two separate rows", $got === ['New song' => [9, '222', 0], 'Used, edited' => [$label === 'church' ? 2 : 59, '111', 1]], json_encode($got));
}

echo "\nblank details and no title\n";
$song('CP-20', 'Blank', '', '');
$usage('CP-20', 1, 5);
$purge('CP-20');
chk('no CCLI number: left out unless asked for', !in_array('CP-20', array_column($org(), 'song_id'), true) && in_array('CP-20', array_column($org(true), 'song_id'), true)
    && !in_array('CP-20', array_column($sys(), 'song_id'), true) && in_array('CP-20', array_column($sys(null, false, true), 'song_id'), true));
$db->query("INSERT INTO tblSongUsageEvents (SongId, OrgId, UsedAt, UsageContext, Quantity) VALUES (NULL, 1, '2026-06-11', 'printed', 11)");
foreach (['church' => $org(), 'whole system' => $sys()] as $label => $rows) {
    $r = array_values(array_filter($rows, static fn($r) => $r['title'] === 'Title not recorded'));
    chk("{$label}: a record with no title is still counted", count($r) === 1 && (int)$r[0]['printed_copies'] === 11, json_encode($r));
}

/* A card stopped part-way: the id was copied, the title was not. */
$db->query("INSERT INTO tblSongUsageEvents (SongId, KeptSongId, OrgId, UsedAt, UsageContext, Quantity) VALUES (NULL, 'CP-998', 1, '2026-06-11', 'printed', 13)");
foreach (['church' => $org(), 'whole system' => $sys()] as $label => $rows) {
    $r = array_values(array_filter($rows, static fn($r) => $r['song_id'] === 'CP-998'));
    chk("{$label}: an id with no title is in the default report", count($r) === 1 && (int)$r[0]['printed_copies'] === 13 && $r[0]['title'] === 'Title not recorded', json_encode($r));
}

echo "\nmerging two songs\n";
require_once $web . '/includes/duplicate_merge_records.php';
$song('CP-40', 'Removed copy', '444', 'Old'); $song('CP-41', 'Kept copy', '555', 'New');
$usage('CP-40', 1, 1);
usageRecordsKeepDetails($db, ['CP-40']);
duplicateMergeRecordsApply($db, 'CP-41', 'CP-40');
$is('the moved record describes the kept song', [['CP-41', 'Kept copy', '555', '41', 'New']], array_map(static fn($r) => array_map('strval', $r), $all("SELECT KeptSongId, KeptTitle, KeptCcli, KeptNumber, KeptCopyright FROM tblSongUsageEvents WHERE SongId = 'CP-41'")));

echo "\na record written and a failure\n";
require_once $web . '/includes/print_usage.php';
$song('CP-30', 'Writer');
_usageEventInsert($db, ['SongId' => 'CP-30', 'OrgId' => 1, 'Quantity' => 1, 'MetaJson' => '{}']);
$is('a new record has its copy at once', [['CP-30', 'Writer', '111', 'CP', '30', 'Me']], array_map(static fn($r) => array_map('strval', $r), $all("SELECT KeptSongId, KeptTitle, KeptCcli, KeptSongbookAbbr, KeptNumber, KeptCopyright FROM tblSongUsageEvents WHERE SongId = 'CP-30'")));
$db->query("UPDATE tblSongs SET Title = 'Changed' WHERE SongId = 'CP-30'");
$db->query("CREATE TRIGGER t2523_fail BEFORE UPDATE ON tblSongUsageEvents FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'made to fail'");
$threw = false;
try { $purge('CP-30'); } catch (\Throwable $e) { $threw = true; }
chk('if the copy fails, the purge fails and the song stays', $threw && $exists('CP-30'));
$books(); $song('PB-2', 'Stays'); $usage('PB-2', 1, 1); $song('AB-2', 'Stays too'); $usage('AB-2', 1, 1);
$deletePage('PB');
$deleteApi('AB');
chk('and so do both whole-book deletes', $exists('PB-2') && $exists('AB-2'));
$db->query('DROP TRIGGER t2523_fail');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
