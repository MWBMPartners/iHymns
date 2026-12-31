<?php

declare(strict_types=1);

/**
 * test-pd-confirm-core.php — public-domain confirmation core (#2280, D-018)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: proves (1) the who/when rule is right for every case of a flag changing, and
 * (2) every place in the code that writes the two public-domain flags also runs the
 * ONE reconcile function, so a funnel can never forget to record (or clear) the stamp.
 * The file list in (2) is derived from the tree, never typed (rule #34).
 *
 * Section 4 runs on a real database (IHYMNS_TEST_DSN); without it, it prints SKIP: NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-pd-confirm-core.php
 *
 * MUTATIONS RUN (each makes this test fail, then was restored):
 *   M1 pdConfirmDecide: return 'stamp' for an importer (canConfirm=false) 0->1 -> case 3 fails.
 *   M2 pdConfirmDecide: 'keep' becomes 'stamp' for 1->1 -> case 4 fails (re-save would restamp).
 *   M3 remove the reconcile call from save_song_core.php -> section 2 fails naming the file.
 *   M4 add an unreconciled `UPDATE tblSongs SET LyricsPublicDomain=1` in a scratch file -> fails.
 */

require_once dirname(__DIR__, 2) . '/appWeb/public_html/includes/pd_confirm.php';

$fail = 0;
function t(string $name, bool $ok): void { global $fail; echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . "\n"; if (!$ok) { $fail++; } }

echo "1. decision truth table\n";
t('flag cleared -> clear (any actor)',               pdConfirmDecide(1, 0, true) === 'clear' && pdConfirmDecide(0, 0, false) === 'clear');
t('0->1 by a confirmer -> stamp',                    pdConfirmDecide(0, 1, true) === 'stamp');
t('0->1 by an importer/other -> clear, never stamp', pdConfirmDecide(0, 1, false) === 'clear');
t('1->1 re-save changes nothing -> keep',            pdConfirmDecide(1, 1, true) === 'keep' && pdConfirmDecide(1, 1, false) === 'keep');

echo "2. every writer of the flags runs the reconcile (derived from the tree)\n";
$root = dirname(__DIR__, 2) . '/appWeb/public_html';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$writers = [];
foreach ($it as $f) {
    $p = $f->getPathname();
    if (substr($p, -4) !== '.php' || str_contains($p, '/vendor/') || str_contains($p, '/private_html/')) { continue; }
    $src = (string)file_get_contents($p);
    /* A WRITE of a flag: a SQL assignment (or ON DUPLICATE KEY VALUES()) to the column,
       or an INSERT column list that names it. Reads (AS alias, WHERE x = 1) do not match. */
    $writes = (bool)preg_match('/\b(?:UPDATE|INSERT\s+INTO)\b[^;]{0,400}?\b(?:Lyrics|Music)PublicDomain\b/is', $src)
           || (bool)preg_match('/\b(?:Lyrics|Music)PublicDomain\s*=\s*(?:\?|VALUES\()/i', $src)
           || (bool)preg_match("/'(?:Lyrics|Music)PublicDomain'\s*,\s*'HasAudio'/", $src)
           || (bool)preg_match("/=>\s*\['(?:Lyrics|Music)PublicDomain',\s*'i'\]/", $src);   /* api2 field map */
    if ($writes && !str_contains($p, 'includes/pd_confirm.php') && !str_contains($p, 'migration-registry.php')) {
        $writers[$p] = $src;
    }
}
/* Three since #1601 (D-173): the fourth was the old editor's API (manage/editor/api.php),
   deleted with that editor. The others are the importers and the two save paths. */
t('the walker found the known writers (floor of 3)', count($writers) >= 3);
foreach ($writers as $p => $src) {
    t('reconciles: ' . substr($p, strlen($root) + 1), str_contains($src, 'pdConfirmReconcileAfterFlagWrite('));
}

echo "3. the entitlement exists and is not editor-wide\n";
$ent = (string)file_get_contents($root . '/includes/entitlements.php');
t('confirm_public_domain is registered', (bool)preg_match("/'confirm_public_domain'\s*=>\s*\[([^\]]*)\]/", $ent, $m));
t('an editor may not confirm by default', isset($m[1]) && !str_contains($m[1], "'editor'"));

echo "4. on a real database: all or none, refusals, and undo\n";
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
} else {
    $repo = dirname(__DIR__, 2);
    $o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
    foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
    define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
    define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2441_pdconfirm');
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
    $db->set_charset('utf8mb4');
    $db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
    $db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db->select_db(DB_NAME);
    $db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
    do { if ($res = $db->store_result()) { $res->free(); } } while ($db->more_results() && $db->next_result());
    require_once $root . '/includes/db_mysql.php';
    require_once $root . '/includes/linked_details.php';
    $GLOBALS['_mysqliConnection'] = $db;

    $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('AA', 'A', 1, 0), ('BB', 'B', 1, 0)");
    $db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES (7001, 'one', 'x', 'admin', 1), (7002, 'two', 'x', 'admin', 1)");
    foreach (['AA-1', 'BB-1'] as $n => $id) {
        $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language, LyricsPublicDomain, MusicPublicDomain) VALUES ('{$id}', 1, '{$id}', '" . substr($id, 0, 2) . "', 'en', 1, 1)");
        $db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (1, '{$id}', '')");
    }
    $stamped = static fn(string $half = 'Lyrics'): array => array_column($db->query("SELECT SongId FROM tblSongs WHERE {$half}PdConfirmedAt IS NOT NULL ORDER BY SongId")->fetch_all(), 0);
    $logged  = static fn(): int => (int)$db->query("SELECT COUNT(*) FROM tblActivityLog WHERE Action LIKE 'admin.song.pd%'")->fetch_row()[0];
    $reset   = static function () use ($db): void {
        $db->query('UPDATE tblSongs SET LyricsPdConfirmedAt = NULL, LyricsPdConfirmedBy = NULL, MusicPdConfirmedAt = NULL, MusicPdConfirmedBy = NULL, IsDeleted = 0');
        $db->query('DELETE FROM tblActivityLog');
    };
    $run = static function (string $op, array $in, int $user = 7001) use ($db): array {
        /* Through JSON, as the API sends it and the page sends it back. */
        try { return json_decode((string)json_encode(pdConfirmRunOp($db, $op, $in + ['song_ids' => ['AA-1', 'BB-1'], 'which' => 'lyrics'], $user)), true); }
        catch (\Throwable $e) { return ['ok' => false, 'http' => 0, 'thrown' => $e->getMessage()]; }
    };
    $shown = static function () use ($db): array {
        $l = linkedDetailsLoad($db, ['AA-1', 'BB-1']);
        return array_map(static fn(array $s): string => linkedDetailsFingerprint($s, $l['translations'], $l['answers']), $l['songs']);
    };

    $r = $run('confirm', []);
    t('both confirmed and both logged', $r['ok'] && $stamped() === ['AA-1', 'BB-1'] && $logged() === 2);
    t('the reply says when each was stamped', isset($r['stamps']['AA-1']['lyrics'], $r['stamps']['BB-1']['lyrics']));

    foreach (['the second change' => "BEFORE UPDATE ON tblSongs FOR EACH ROW IF NEW.SongId = 'BB-1' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'; END IF",
              'the second log line' => "BEFORE INSERT ON tblActivityLog FOR EACH ROW IF NEW.EntityId = 'BB-1' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'; END IF"] as $what => $body) {
        $reset();
        $db->query('CREATE TRIGGER t_fail ' . $body);
        $r = $run('confirm', []);
        t("{$what} fails: nothing is confirmed, nothing is logged", !$r['ok'] && ($r['http'] ?? 0) === 500 && $stamped() === [] && $logged() === 0);
        $db->query('DROP TRIGGER t_fail');
    }

    /* The limit for one request: confirmation lines neither stop at it nor use it up. */
    $limitLog = (string)tempnam(sys_get_temp_dir(), 'ihymns-pdconfirm-');
    $wasLog = (string)ini_set('error_log', $limitLog);
    for ($i = 1; $i < IHYMNS_LOG_PER_REQUEST_CAP; $i++) { logActivity('t.fill', 'test', (string)$i); }
    $reset();
    $r = $run('confirm', []);
    logActivity('t.last', 'test', 'x');
    logActivity('t.over', 'test', 'x');
    logActivity('t.over', 'test', 'y');
    $has = static fn(string $a): int => (int)$db->query("SELECT COUNT(*) FROM tblActivityLog WHERE Action = '{$a}'")->fetch_row()[0];
    t('confirmation lines do not use up the limit for one request', $r['ok'] && $logged() === 2 && $has('t.last') === 1);
    t('past the limit a line is dropped, with one warning', $has('t.over') === 0 && substr_count((string)file_get_contents($limitLog), 'per-request cap reached') === 1);
    $reset();
    $r = $run('confirm', []);
    t('every change is logged even past the log limit for one request', $r['ok'] && $logged() === 2);
    ini_set('error_log', $wasLog);
    @unlink($limitLog);

    $reset();
    $warned = [];
    set_error_handler(static function (int $no, string $msg) use (&$warned): bool { $warned[] = $msg; return true; });
    $r = $run('confirm', ['song_ids' => [['AA-1'], 'BB-1', null]]);
    restore_error_handler();
    t('a list inside song_ids raises no warning and is left out', $warned === [] && ($r['changed'] ?? null) === ['BB-1']);

    $reset();
    $db->query("UPDATE tblSongs SET IsDeleted = 1 WHERE SongId = 'BB-1'");
    $r = $run('confirm', []);
    t('a removed song is not confirmed', $stamped() === ['AA-1'] && ($r['changed'] ?? null) === ['AA-1']);

    $reset();
    $fp = $shown();
    $db->query("UPDATE tblSongs SET Copyright = 'Someone 2026' WHERE SongId = 'BB-1'");
    $r = $run('confirm', ['fingerprints' => $fp]);
    t('a copyright changed since it was shown refuses the lot', !$r['ok'] && ($r['reason'] ?? '') === 'changed_since_preview' && ($r['songs'] ?? null) === ['BB-1'] && $stamped() === [] && $logged() === 0);
    $fp = $shown();
    $db->query("INSERT INTO tblSongWriters (SongId, Name) VALUES ('AA-1', 'Ann')");
    $r = $run('confirm', ['fingerprints' => $fp]);
    t('a credit added since it was shown refuses too', ($r['reason'] ?? '') === 'changed_since_preview' && $stamped() === []);
    $fp = $shown();
    $db->query("UPDATE tblSongs SET IsDeleted = 1 WHERE SongId = 'BB-1'");
    $r = $run('confirm', ['fingerprints' => $fp]);
    t('a song removed since it was shown refuses too', ($r['reason'] ?? '') === 'changed_since_preview' && $stamped() === []);
    $reset();
    $fp = $shown();
    $r = $run('confirm', ['fingerprints' => $fp]);
    $m = $run('confirm', ['fingerprints' => $fp, 'which' => 'music']);
    t('unchanged songs are confirmed, and confirming words does not spoil the music', $r['ok'] && $m['ok'] && $stamped('Music') === ['AA-1', 'BB-1']);

    /* Undo takes back only the stamp it made. */
    $reset();
    $mine = $run('confirm', [])['stamps'] ?? [];
    $run('unconfirm', ['song_ids' => ['BB-1']], 7002);
    $run('confirm', ['song_ids' => ['BB-1']], 7002);
    $u = $run('unconfirm', ['stamps' => $mine]);
    t('undo leaves a later confirmation by someone else', ($u['changed'] ?? null) === ['AA-1'] && $stamped() === ['BB-1']);
    $reset();
    $mine = $run('confirm', [])['stamps'] ?? [];
    $db->query("UPDATE tblSongs SET LyricsPdConfirmedAt = LyricsPdConfirmedAt + INTERVAL 1 MINUTE WHERE SongId = 'BB-1'");
    $u = $run('unconfirm', ['stamps' => $mine]);
    t('undo leaves a later confirmation by the same person', ($u['changed'] ?? null) === ['AA-1'] && $stamped() === ['BB-1']);
    $u = $run('unconfirm', ['song_ids' => ['BB-1']], 7002);
    t('take back (no stamps) removes anyone\'s', ($u['changed'] ?? null) === ['BB-1'] && $stamped() === []);
    $db->query('DROP DATABASE `' . DB_NAME . '`');
}

echo $fail === 0 ? "\nAll pd-confirm assertions passed.\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
