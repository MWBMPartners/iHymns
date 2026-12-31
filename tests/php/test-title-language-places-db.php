<?php

declare(strict_types=1);

/**
 * iHymns — each place that writes a language makes the titles follow (#2544, D-232)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: sets a language the five ways a person can, through the real page or API,
 * then reads the database. Plan: docs/plans/title-case-song-titles.md section 9.4.
 *
 * Needs IHYMNS_TEST_DSN. Without it, says NOT RUN.
 *   php tests/php/test-title-language-places-db.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $ok, mixed $detail = ''): void
{
    global $fail, $pass;
    if ($ok) { $pass++; echo "  PASS  {$label}\n"; return; }
    $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : ' - ' . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE))) . "\n";
}

$ctx = lh_boot('ihymns_t2544_places_' . getmypid());
if ($ctx === null) {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });

$d = $ctx['dsn'];
define('DB_HOST', $d['h']); define('DB_PORT', $d['p']); define('DB_USER', $d['u']);
define('DB_PASS', $d['w']); define('DB_NAME', $ctx['dbName']);
$_SERVER['SCRIPT_FILENAME'] = 'test';
$token = lh_seed($ctx)['token'];
$db = $ctx['db'];
$db->query("INSERT IGNORE INTO tblIlyricsIdSequence (EntityType, Prefix) VALUES ('song', 'ILS'), ('work', 'ILW')");

function api2(array $ctx, string $token, string $action, array $body): array
{
    $ch = curl_init($ctx['servers']['alpha'] . '/manage/editor/api2.php?action=' . $action);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest', 'Authorization: Bearer ' . $token, 'Content-Type: application/json']]);
    $raw = (string)curl_exec($ch);
    $data = json_decode($raw, true);
    return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'data' => is_array($data) ? $data : [], 'raw' => $raw];
}
/** [title, typed wording] of a song. */
$both = static function (string $id) use ($db): array {
    return $db->query("SELECT Title, TitleTyped FROM tblSongs WHERE SongId = '{$id}'")->fetch_row() ?? [null, null];
};
$logged = static fn(): int => (int)$db->query("SELECT COUNT(*) FROM tblActivityLog WHERE Action = 'song.title_case.language'")->fetch_row()[0];
$book = static function (string $abbr, string $language = '') use ($db): int {
    $st = $db->prepare('INSERT INTO tblSongbooks (Abbreviation, Name, Language) VALUES (?, ?, ?)');
    $st->bind_param('sss', $abbr, $abbr, $language);
    $st->execute();
    return (int)$db->insert_id;
};
$n = 100;
$song = static function (string $abbr, string $title, ?string $typed, string $language) use ($db, &$n): string {
    $n++;
    $id = $abbr . '-' . $n;
    $st = $db->prepare('INSERT INTO tblSongs (SongId, SongbookAbbr, Number, Title, TitleTyped, Language) VALUES (?, ?, ?, ?, ?, ?)');
    $st->bind_param('ssisss', $id, $abbr, $n, $title, $typed, $language);
    $st->execute();
    return $id;
};
$gott = 'Großer Gott, wir loben dich';
$gottCaps = 'Großer Gott, Wir Loben Dich';

echo "The editor's Language field\n";
$r = api2($ctx, $token, 'create_song', ['songbook' => 'CP', 'title' => $gott]);
$de = (string)($r['data']['songId'] ?? '');
chk('a German song with no language set has every word capitalised', $both($de) === [$gottCaps, $gott], [$both($de), $r['raw']]);
$before = $logged();
/* Saves within 15 seconds share one revision copy: age the one from creation. */
$db->query('UPDATE tblSongRevisions SET CreatedAt = CreatedAt - INTERVAL 1 HOUR');
$r = api2($ctx, $token, 'metadata_field_update', ['songId' => $de, 'field' => 'language', 'value' => 'de']);
chk('setting German puts the typed wording back', $both($de) === [$gott, $gott], [$both($de), $r['raw']]);
chk('the answer says the title and what it was', ($r['data']['title'] ?? null) === $gott && ($r['data']['previousTitle'] ?? null) === $gottCaps
    && !isset($r['data']['titleSuggestion']), $r['raw']);
chk('one activity-log entry', $logged() === $before + 1, $logged() - $before);
$rev = $db->query("SELECT NewData FROM tblSongRevisions WHERE SongId = '{$de}' ORDER BY Id DESC LIMIT 1")->fetch_row();
$copy = json_decode((string)($rev[0] ?? ''), true);
chk('the revision copy holds the adjusted title', ($copy['Title'] ?? $copy['title'] ?? $copy['song']['Title'] ?? null) === $gott, $rev);
$x = $song('CP', 'Grosser Gott', null, 'und');
$r = api2($ctx, $token, 'metadata_field_update', ['songId' => $x, 'field' => 'language', 'value' => 'de']);
chk('a title a person should look at is flagged', ($r['data']['titleCheck'] ?? null) === true && !isset($r['data']['previousTitle']), $r['raw']);

$k = $song('CP', 'Grace And Mercy', 'grace and mercy', 'und');
$r = api2($ctx, $token, 'metadata_field_update', ['songId' => $k, 'field' => 'language', 'value' => 'en', 'titleAsTyped' => true]);
chk('a tick sent with the language keeps the title as it is', $both($k)[0] === 'Grace And Mercy'
    && (int)$db->query("SELECT TitleAsTyped FROM tblSongs WHERE SongId = '{$k}'")->fetch_row()[0] === 1, [$both($k), $r['raw']]);

echo "Whole-song save\n";
$w = $song('CP', 'Pan De Vida', 'pan de vida', 'und');
$db->query("INSERT INTO tblSongAlternativeTitles (SongId, Title, TitleTyped) VALUES ('{$w}', 'Luz Del Mundo', 'luz del mundo')");
$save = ['id' => $w, 'title' => 'Pan De Vida', 'songbook' => 'CP', 'number' => $n, 'language' => 'es', 'components' => []];
$r = api2($ctx, $token, 'save_song', $save);
chk('a save with a new language adjusts the title', $both($w) === ['Pan de Vida', 'pan de vida'], [$both($w), $r['raw']]);
chk('and the alternative title with no language of its own',
    $db->query("SELECT Title FROM tblSongAlternativeTitles WHERE SongId = '{$w}'")->fetch_row()[0] === 'Luz del Mundo');
chk('the answer says the title and what it was', ($r['data']['title'] ?? null) === 'Pan de Vida' && ($r['data']['previousTitle'] ?? null) === 'Pan De Vida', $r['raw']);
$w2 = $song('CP', 'Old Name', null, 'und');
$r = api2($ctx, $token, 'save_song', ['id' => $w2, 'title' => 'the NEW name', 'number' => $n, 'language' => 'en', 'titleAsTyped' => false] + $save);
chk('a title typed in the same save is the one kept', ($both($w2)[1] ?? null) === 'the NEW name' && $both($w2)[0] === ($r['data']['title'] ?? null), [$both($w2), $r['raw']]);

echo "Apply language to all songs\n";
$bookId = $book('AL', 'es');
$p = $song('AL', 'Dios De Amor', 'dios de amor', 'und');
$q = $song('AL', 'Rey De Gloria', 'rey de gloria', '');
$s = $song('AL', 'Grosser Gott', null, 'de');
$r = lh_page($ctx, 'alpha', '/manage/songbooks.php', ['cookie' => $token, 'query' => '?action=apply_song_language_count&songbook_id=' . $bookId]);
$count = json_decode($r['raw'], true);
chk("the count treats 'und' as having no language", ($count['untagged'] ?? null) === 2 && ($count['tagged'] ?? null) === 1
    && ($count['distinct_old_tags'] ?? null) === ['de'], $r['raw']);
$r = lh_page($ctx, 'alpha', '/manage/songbooks.php', ['cookie' => $token, 'query' => '?action=apply_song_language',
    'post' => ['songbook_id' => $bookId, 'language' => 'es']]);
$data = json_decode($r['raw'], true);
chk('both songs with no language are filled', ($data['affected'] ?? null) === 2, $r['raw']);
chk('and their titles follow', $both($p)[0] === 'Dios de Amor' && $both($q)[0] === 'Rey de Gloria' && $both($s)[0] === 'Grosser Gott', [$both($p), $both($q), $both($s)]);
chk('the answer counts them', ($data['titlesAdjusted'] ?? null) === 2 && ($data['titlesToCheck'] ?? null) === 0, $r['raw']);
$batch = (string)($db->query("SELECT Batch FROM tblTitleCaseChanges WHERE RecordId = '{$p}'")->fetch_row()[0] ?? '');
require_once $ctx['repo'] . '/appWeb/public_html/includes/song_title_language.php';
$undo = titleCleanupUndo($db, $batch);
chk('Undo puts the titles back, not the language', ($undo['restored'] ?? 0) === 2 && $both($p)[0] === 'Dios De Amor'
    && $db->query("SELECT Language FROM tblSongs WHERE SongId = '{$p}'")->fetch_row()[0] === 'es', [$undo, $both($p)]);

echo "Renaming a language tag\n";
$t = $song('CP', 'Dios De Amor', 'dios de amor', 'zxq');
$db->query("INSERT INTO tblSongAlternativeTitles (SongId, Title, TitleTyped, Language) VALUES ('{$t}', 'Luz Del Mundo', 'luz del mundo', 'zxq')");
$pre = lh_call($ctx, 'alpha', 'admin_language_remap_tag', ['bearer' => $token, 'body' => ['from_tag' => 'zxq', 'to_tag' => 'es', 'confirm_total' => 0]]);
$r = lh_call($ctx, 'alpha', 'admin_language_remap_tag', ['bearer' => $token,
    'body' => ['from_tag' => 'zxq', 'to_tag' => 'es', 'confirm_total' => $pre['data']['live_total'] ?? 0]]);
chk('the song title follows the renamed tag', $both($t)[0] === 'Dios de Amor', [$both($t), $pre['raw'], $r['raw']]);
chk('so does an alternative title with that tag',
    $db->query("SELECT Title FROM tblSongAlternativeTitles WHERE SongId = '{$t}'")->fetch_row()[0] === 'Luz del Mundo');
chk('the answer counts the titles', ($r['data']['titles_adjusted'] ?? 0) >= 2 && isset($r['data']['titles_to_check']), $r['raw']);

$v = $song('CP', 'Dios De Paz', 'dios de paz', 'qzx');
$db->query('RENAME TABLE tblTitleCaseChanges TO t2544_away');
$pre = lh_call($ctx, 'alpha', 'admin_language_remap_tag', ['bearer' => $token, 'body' => ['from_tag' => 'qzx', 'to_tag' => 'es', 'confirm_total' => 0]]);
$r = lh_call($ctx, 'alpha', 'admin_language_remap_tag', ['bearer' => $token, 'body' => ['from_tag' => 'qzx', 'to_tag' => 'es', 'confirm_total' => $pre['data']['live_total'] ?? 0]]);
$db->query('RENAME TABLE t2544_away TO tblTitleCaseChanges');
chk('a rename whose titles fail leaves those songs on the old tag, through any view too',
    $db->query("SELECT Language FROM tblSongs WHERE SongId = '{$v}'")->fetch_row()[0] === 'qzx' && $both($v)[0] === 'Dios De Paz', [$both($v), $r['raw']]);

echo "The backfill card\n";
$book('BF', 'es');
$u = $song('BF', 'Dios De Amor', 'dios de amor', '');
define('IHYMNS_MIGRATION_NO_AUTORUN', true);
require_once $ctx['repo'] . '/appWeb/public_html/includes/db_mysql.php';
require_once $ctx['repo'] . '/appWeb/.sql/migrate-backfill-song-language-from-songbook.php';
$lines = [];
migrateBackfillSongLanguageFromSongbook($db, true, static function (string $l) use (&$lines): void { $lines[] = $l; }, ['userId' => null, 'ranBy' => 'command line']);
chk('a filled song gets its title adjusted', $both($u)[0] === 'Dios de Amor', [$both($u), $lines]);
chk('and the change can be undone', (int)$db->query("SELECT COUNT(*) FROM tblTitleCaseChanges WHERE RecordId = '{$u}'")->fetch_row()[0] === 1);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
