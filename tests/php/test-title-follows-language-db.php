<?php

declare(strict_types=1);

/**
 * iHymns — titles are adjusted when a language is set later (#2544, D-232)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: gives songs a new language the way a writer does (change it, then ask for
 * the titles to follow, in one transaction) and reads back what was stored.
 * Plan section 9.3.
 *
 * Needs IHYMNS_TEST_DSN. Without it, says NOT RUN.
 *   php tests/php/test-title-follows-language-db.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $ok, mixed $detail = ''): void
{
    global $fail, $pass;
    if ($ok) { $pass++; echo "  PASS  {$label}\n"; return; }
    $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : ' - ' . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE))) . "\n";
}

$ctx = lh_boot('ihymns_t2544_follow_' . getmypid());
if ($ctx === null) {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });
$_SERVER['SCRIPT_FILENAME'] = 'test';
$db = $ctx['db'];
$file = $ctx['repo'] . '/appWeb/public_html/includes/song_title_language.php';
if (!is_file($file)) { chk('includes/song_title_language.php exists', false); echo "\n{$pass} passed, {$fail} failed\n"; exit(1); }
require_once $file;

$db->query("INSERT INTO tblSongbooks (Abbreviation, Name) VALUES ('CP', 'Test Book')");
$n = 0;
/** A stored song; returns its id. */
$song = static function (string $title, ?string $typed, string $language, int $ticked = 0) use ($db, &$n): string {
    $n++;
    $id = 'CP-' . $n;
    $st = $db->prepare("INSERT INTO tblSongs (SongId, SongbookAbbr, Number, Title, TitleTyped, Language, TitleAsTyped, UpdatedAt) VALUES (?, 'CP', ?, ?, ?, ?, ?, '2000-01-01')");
    $st->bind_param('sisssi', $id, $n, $title, $typed, $language, $ticked);
    $st->execute();
    return $id;
};
$row = static function (string $id) use ($db): array {
    return $db->query("SELECT Title, TitleTyped, NormalizedTitle, UpdatedAt FROM tblSongs WHERE SongId = '{$id}'")->fetch_assoc();
};
/** Change the languages, then let the titles follow, in one transaction. */
$set = static function (array $songs, string $language, ?string $batch = null) use ($db): array {
    $db->begin_transaction();
    $before = [];
    foreach ($songs as $id) {
        $before[$id] = (string)$db->query("SELECT Language FROM tblSongs WHERE SongId = '{$id}' FOR UPDATE")->fetch_row()[0];
        $db->query("UPDATE tblSongs SET Language = '{$language}' WHERE SongId = '{$id}'");
    }
    $result = songTitlesFollowLanguage($db, $before, [], null, $batch);
    $db->commit();
    return $result;
};
/** One song: stored title/typed/language, the new language, expected title/typed, and whether a person should look. */
$case = static function (string $label, array $was, string $to, string $title, ?string $typed, bool $check = false) use ($song, $set, $row): void {
    $id = $song(...$was);
    $result = $set([$id], $to);
    $now = $row($id);
    $changed = $title !== $was[0];
    chk($label, $now['Title'] === $title && $now['TitleTyped'] === $typed && count($result['check']) === ($check ? 1 : 0)
        && count($result['changed']) === ($changed ? 1 : 0)
        && ($changed ? $now['UpdatedAt'] > '2001' && $now['NormalizedTitle'] === ihymns_normalize_title($title) : true),
        [$now, $result]);
};

echo "One song\n";
$gott = 'Großer Gott, wir loben dich';
$case('not set, to German: the typed wording comes back', ['Großer Gott, Wir Loben Dich', $gott, 'und'], 'de', $gott, $gott);
$case('not set, to Spanish', ['Pan De Vida', 'pan de vida', 'und'], 'es', 'Pan de Vida', 'pan de vida');
$case('not set, to English, with no wording kept: the old title is kept as it', ['Abide With The Lord', null, 'und'], 'en', 'Abide With the Lord', 'Abide With The Lord');
$case('one language to another starts from the typed wording', ['Dios de Amor', 'DIOS DE AMOR', 'es'], 'en', 'Dios De Amor', 'DIOS DE AMOR');
$case('a wrong language is put right', ['Grosser Gott, Wir Loben Dich', 'Grosser Gott, wir loben dich', 'en'], 'de', 'Grosser Gott, wir loben dich', 'Grosser Gott, wir loben dich');
$case('cleared: every word capitalised, the wording kept', ['Pan de Vida', 'pan de vida', 'es'], 'und', 'Pan De Vida', 'pan de vida');
$case('German with nothing to put back: left, and reported', ['Grosser Gott', null, 'und'], 'de', 'Grosser Gott', null, true);
$case('German, typed all capitals: left, and reported', ['Grosser Gott', 'GROSSER GOTT', 'en'], 'de', 'Grosser Gott', 'GROSSER GOTT', true);
$case('German, typed all small letters: left, and reported', ['Grosser Gott', 'grosser gott', 'en'], 'tr', 'Grosser Gott', 'grosser gott', true);
$case('wording that no longer matches is ignored', ['Praise The Lord', 'something older', 'und'], 'en', 'Praise the Lord', 'Praise The Lord');
$case('ticked: never changed', ['pan DE vida', null, 'und', 1], 'es', 'pan DE vida', null);

echo "Nothing to do\n";
foreach ([['en', 'en-GB'], ['ger', 'de'], ['', 'und'], ['pt-br', 'pt-BR'], ['en', 'en']] as [$from, $to]) {
    $case("'{$from}' to '{$to}' alters nothing", ['an old lower title', null, $from], $to, 'an old lower title', null);
}

echo "Alternative titles\n";
$id = $song('Bread Of Life', 'bread of life', 'und');
$db->query("INSERT INTO tblSongAlternativeTitles (SongId, Title, TitleTyped, Language) VALUES ('{$id}', 'Food For The Way', 'food for the way', NULL), ('{$id}', 'Pan De Vida', 'pan de vida', 'es')");
$result = $set([$id], 'en');
$alts = static fn(string $songId): array => array_column($db->query("SELECT Title FROM tblSongAlternativeTitles WHERE SongId = '{$songId}' ORDER BY Id")->fetch_all(MYSQLI_ASSOC), 'Title');
chk('one with no language follows the song, one with its own does not', $alts($id) === ['Food for the Way', 'Pan De Vida'] && count($result['changed']) === 2, [$alts($id), $result]);
$altId = (int)$db->query("SELECT Id FROM tblSongAlternativeTitles WHERE SongId = '{$id}' AND Language = 'es'")->fetch_row()[0];
$db->begin_transaction();
$result = songTitlesFollowLanguage($db, [], [$altId => null]);
$db->commit();
chk('one whose own language was just set follows that', $alts($id)[1] === 'Pan de Vida' && count($result['changed']) === 1, [$alts($id), $result]);

$id = $song('Two Alike', null, 'und');
$db->query("INSERT INTO tblSongAlternativeTitles (SongId, Title) VALUES ('{$id}', 'the  way'), ('{$id}', 'the way')");
$result = $set([$id], 'en');
chk('two that would become the same: one is left and named', count($result['clashes']) === 1 && $result['clashes'][0]['songId'] === $id, [$alts($id), $result]);

echo "Works\n";
$work = static function (string $title, ?string $typed, array $songIds, int $ticked = 0) use ($db, &$n): int {
    $n++;
    $st = $db->prepare('INSERT INTO tblWorks (Title, TitleTyped, TitleAsTyped, Slug) VALUES (?, ?, ?, ?)');
    $slug = 'w' . $n;
    $st->bind_param('ssis', $title, $typed, $ticked, $slug);
    $st->execute();
    $wid = (int)$db->insert_id;
    foreach ($songIds as $s) { $db->query("INSERT INTO tblWorkSongs (WorkId, SongId) VALUES ({$wid}, '{$s}')"); }
    return $wid;
};
$workTitle = static fn(int $wid): string => (string)$db->query("SELECT Title FROM tblWorks WHERE Id = {$wid}")->fetch_row()[0];
$a = $song('Bread Of Heaven', null, 'und');
$b = $song('Bread Of Heaven', null, 'und');
$one = $work('Bread Of Heaven', null, [$a, $b]);
$set([$a], 'en');
chk('a work follows when its songs with a language share one', $workTitle($one) === 'Bread of Heaven', $workTitle($one));
$c = $song('Lamb of God', null, 'en');
$d = $song('Lamm Gottes', 'Lamm gottes', 'und');
$two = $work('Lamb of God', 'lamb of god', [$c, $d]);
$set([$d], 'de');
chk('an English work keeps its capitals when a German song is given its language', $workTitle($two) === 'Lamb of God', $workTitle($two));
$e = $song('King Of Glory', null, 'und');
$kept = $work('King Of Glory', null, [$e], 1);
$set([$e], 'en');
chk('a ticked work is never changed', $workTitle($kept) === 'King Of Glory');

echo "Many at once, and undo\n";
$f = $song('Light Of Day', 'light of day', 'und');
$g = $song('Joy Of Man', null, 'und');
$batch = str_repeat('a', 32);
$result = $set([$f, $g], 'en', $batch);
$logged = (int)$db->query("SELECT COUNT(*) FROM tblTitleCaseChanges WHERE Batch = '{$batch}'")->fetch_row()[0];
chk('every change is written down under the batch', $logged === 2 && count($result['changed']) === 2, [$logged, $result]);
$undo = titleCleanupUndo($db, $batch);
chk('Undo puts the titles back and leaves the wording', $undo['ok'] && $undo['restored'] === 2 && $row($f)['Title'] === 'Light Of Day'
    && $row($f)['TitleTyped'] === 'light of day' && $row($g)['Title'] === 'Joy Of Man', [$undo, $row($f), $row($g)]);

echo "An error\n";
$h = $song('Hope Of All', null, 'und');
$db->query("INSERT INTO tblSongAlternativeTitles (SongId, Title) VALUES ('{$h}', 'Rest Of All')");
$db->query("CREATE TRIGGER t2544_no BEFORE UPDATE ON tblSongAlternativeTitles FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by test'");
$threw = false;
try { $set([$h], 'en'); } catch (\mysqli_sql_exception $ex) { $threw = true; $db->rollback(); }
$language = $db->query("SELECT Language FROM tblSongs WHERE SongId = '{$h}'")->fetch_row()[0];
chk('it is not swallowed, so title and language go back together', $threw && $row($h)['Title'] === 'Hope Of All' && $language === 'und', [$threw, $row($h), $language]);
$db->query('DROP TRIGGER t2544_no');

echo "Without the card\n";
$i = $song('Peace Of Mind', null, 'und');
$d2 = $ctx['dsn'];
foreach (['tblSongs', 'tblSongAlternativeTitles', 'tblWorks'] as $t) { $db->query("ALTER TABLE `{$t}` DROP COLUMN `TitleTyped`"); }
$fresh = new mysqli($d2['h'], $d2['u'], $d2['w'], $ctx['dbName'], $d2['p']);
$fresh->query("UPDATE tblSongs SET Language = 'en' WHERE SongId = '{$i}'");
$result = songTitlesFollowLanguage($fresh, [$i => 'und']);
chk('nothing is changed', $result === ['changed' => [], 'check' => [], 'clashes' => []]
    && $fresh->query("SELECT Title FROM tblSongs WHERE SongId = '{$i}'")->fetch_row()[0] === 'Peace Of Mind', $result);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
