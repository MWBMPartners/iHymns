<?php

declare(strict_types=1);

/**
 * iHymns — the one "save a new song", run against a real database (#1766 step 3e)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: a new song is saved whole or not at all. All words here are invented.
 * Without IHYMNS_TEST_DSN this prints SKIP: NOT RUN.
 */

require __DIR__ . '/fixtures/import_db.php';
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');
require_once $web . '/includes/song_create.php';

$db = importTestDb('create');
$db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('curator', 'Curator', 'x', 'admin')");
$uid = (int)$db->insert_id;
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('TST', 'Test', 0, 0)");
$count = static fn(string $t, string $where = '1'): int => (int)$db->query("SELECT COUNT(*) FROM {$t} WHERE {$where}")->fetch_row()[0];
$draft = static fn(string $title, ?int $number, string $book = 'TST'): array => songDraftNormalise([
    'songbook' => $book, 'title' => $title, 'number' => $number, 'altTitles' => ['The Other Invented Name'],
    'snapshot' => ['song' => ['Language' => 'und'], 'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['the invented kite', 'above the lane']]]],
]);
$make = static function (array $d, array $opts = []) use ($db, $uid): array {
    $db->begin_transaction();
    /* Roll back on a throw too: a test database cannot be dropped while a transaction holds it. */
    try { $r = songCreateFromDraft($db, $d, $uid, $opts); }
    catch (\Throwable $e) { $db->rollback(); return ['ok' => false, 'threw' => $e->getMessage()]; }
    if ($r['ok']) { $db->commit(); } else { $db->rollback(); }
    return $r;
};

$r = $make($draft('The Paper Kite', 7), ['numberedId' => true, 'strictRevision' => true]);
chk('a free number gives the usual id', ($r['songId'] ?? '') === 'TST-0007', json_encode($r));
chk('words, other title and history copy are saved', $count('tblLyricLines l JOIN tblSongComponents c ON c.Id = l.ComponentId', "c.SongId = 'TST-0007'") === 2
    && $count('tblSongAlternativeTitles', "SongId = 'TST-0007'") === 1 && $count('tblSongRevisions', "SongId = 'TST-0007' AND Action = 'create'") === 1);
chk('no language given is und, and nothing is public domain', $count('tblSongs', "SongId = 'TST-0007' AND Language = 'und' AND Number = 7 AND LyricsPublicDomain = 0 AND MusicPublicDomain = 0") === 1);
$r = $make($draft('Another', 7), ['numberedId' => true]);
chk('a taken number is refused and names the song', ($r['reason'] ?? '') === 'number_taken' && $r['status'] === 409 && $r['existingSongId'] === 'TST-0007' && $count('tblSongs') === 1);
$db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('TST-0009', 500, 'Holds the id', 'TST', 'und')");
$r = $make($draft('Nine', 9), ['numberedId' => true]);
chk('a taken usual id falls back to the normal next one', ($r['ok'] ?? false) && preg_match('/^TST-\d{6}$/', $r['songId']) === 1, json_encode($r));
$r = $make($draft('Twelve', 12));
chk('without the option the normal next id is used, as the editor does', preg_match('/^TST-\d{6}$/', (string)($r['songId'] ?? '')) === 1, json_encode($r));
chk('an unknown songbook is refused', ($make($draft('X', 1, 'NOPE'))['reason'] ?? '') === 'songbook_not_found');

$before = [$count('tblSongs'), $count('tblLyricLines'), $count('tblSongAlternativeTitles'), $count('tblSongRevisions')];
$now = static fn(): array => [$count('tblSongs'), $count('tblLyricLines'), $count('tblSongAlternativeTitles'), $count('tblSongRevisions')];
$db->begin_transaction();
$r = songCreateFromDraft($db, $draft('Undone', 20), $uid, ['numberedId' => true]);
$db->rollback();
chk("the caller's rollback leaves nothing behind", $r['ok'] && $now() === $before, json_encode([$before, $now()]));

$db->query('CREATE TRIGGER stop_copy BEFORE INSERT ON tblSongRevisions FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'stop\'');
$threw = false;
$db->begin_transaction();
try { songCreateFromDraft($db, $draft('No copy', 30), $uid, ['strictRevision' => true]); $db->commit(); }
catch (\Throwable $e) { $threw = true; $db->rollback(); }
chk('with strictRevision a failed history copy undoes everything', $threw && $now() === $before, json_encode([$before, $now()]));
$r = $make($draft('Copy lost', 31));
chk('without it (the editor) the song is still saved', ($r['ok'] ?? false) === true && $now()[0] === $before[0] + 1);
$db->query('DROP TRIGGER stop_copy');

$db->query("INSERT INTO tblMusicians (Name, DeathDate) VALUES ('Invented Writer', '1850-01-01') ON DUPLICATE KEY UPDATE DeathDate = VALUES(DeathDate)");
$d = $draft('Old Words', 40);
$d['snapshot']['credits'] = ['writers' => [['name' => 'Invented Writer']]];
$id = (string)$make($d, ['numberedId' => true])['songId'];
songCreateAfterCommit($db, $id);
chk('after saving, the year hint is worked out but nothing is marked public domain',
    $count('tblSongs', "SongId = '{$id}' AND LyricsPdFromYear IS NOT NULL AND LyricsPublicDomain = 0 AND LyricsPdConfirmedAt IS NULL") === 1);

importTestDone();
