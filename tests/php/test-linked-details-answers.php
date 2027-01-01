<?php

declare(strict_types=1);

/**
 * iHymns — answers about a pair of linked songs (#2441, plan step 9b)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: "same words?" and "same music?" must come from what a person said about
 * those two songs, or from a plain fact, and an old answer must stop counting
 * when the words or the tune change.
 *
 * DETAILED:
 *   1. linkedDetailsAnswer(): a truth table (plan 15.3), no database.
 *   2. The setter on a real database: set, change, clear, refusals, both id
 *      orders, a move, a duplicate merge, joining groups, deleting the person.
 *      Without IHYMNS_TEST_DSN this part prints SKIP: NOT RUN.
 *   3. A search of every PHP file under appWeb: only the setter writes the table,
 *      and the file uses no score.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-linked-details-answers.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

ini_set('error_log', '/dev/null');
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require $web . '/includes/linked_details.php';

echo "1. the answer table\n";
/* $n different words over several lines. */
$lines = static function (int $n, string $stem = 'word'): array {
    $words = [];
    for ($i = 1; $i <= $n; $i++) { $words[] = $stem . $i; }
    return array_map(static fn($c) => implode(' ', $c), array_chunk($words, 8));
};
$song = static fn(string $id, array $l = [], int $tune = 0): array => ['songId' => $id, 'lines' => $l, 'tuneId' => $tune];
$row = static function (array $a, array $b, string $kind, string $answer): array {
    return ['SongIdA' => $a['songId'], 'SongIdB' => $b['songId'], 'Kind' => $kind, 'Answer' => $answer,
        'HashA' => linkedDetailsAnswerHash($a, $kind), 'HashB' => linkedDetailsAnswerHash($b, $kind)];
};
$r = static fn(string $answer, string $from, bool $lapsed = false): array => ['answer' => $answer, 'from' => $from, 'lapsed' => $lapsed];
$is = static function (string $label, array $want, array $got): void { chk($label, $got === $want, json_encode($got)); };
$ask = static fn(array $a, array $b, array $rows = [], array $tr = []): array => linkedDetailsAnswer($a, $b, $tr, $rows);

$a = $song('AA-1', $lines(40), 7);
$b = $song('BB-1', $lines(40), 7);
$c = $song('BB-1', $lines(40, 'other'), 8);
$is('identical words: same', $r('same', 'identical'), $ask($a, $b)['words']);
$is('same tune record: same', $r('same', 'tune'), $ask($a, $b)['music']);
$is('two different tunes: different', $r('different', 'tune'), $ask($a, $c)['music']);
$is('different words: the program does not say so', $r('unknown', 'none'), $ask($a, $c)['words']);
$is('one tune missing: unknown', $r('unknown', 'none'), $ask($a, $song('BB-1', $lines(40)))['music']);
$is('both tunes missing: unknown', $r('unknown', 'none'), $ask($song('AA-1'), $song('BB-1'))['music']);
$is('no lyrics at all: unknown', $r('unknown', 'none'), $ask($song('AA-1'), $song('BB-1'))['words']);
$is('29 identical words: unknown', $r('unknown', 'none'), $ask($song('AA-1', $lines(29)), $song('BB-1', $lines(29)))['words']);
$is('30 identical words: same', $r('same', 'identical'), $ask($song('AA-1', $lines(30)), $song('BB-1', $lines(30)))['words']);
$near = $lines(100);
$near[0] = 'changed ' . $near[0];
$is('more than 80% the same but not identical: unknown', $r('unknown', 'none'), $ask($song('AA-1', $lines(100)), $song('BB-1', $near))['words']);
$is('a repeated chorus and another running order are still the same words', $r('same', 'identical'),
    $ask($a, $song('BB-1', array_merge(array_reverse($lines(40)), [$lines(40)[0]])))['words']);

/* A shared title and writer are not evidence about the words (#2441, D-188). */
$named = static fn(array $s): array => $s + ['title' => 'Morning Light', 'writers' => ['Ann Example']];
$is('same title and writer, one copy without words: unknown', $r('unknown', 'none'),
    $ask($named($a), $named($song('BB-1', [], 7)))['words']);
$is('same title and writer, different words: never "same"', $r('unknown', 'none'), $ask($named($a), $named($c))['words']);

$tr = [['SourceSongId' => 'AA-1', 'TranslatedSongId' => 'BB-1']];
$is('a translation link', $r('translation', 'translation'), $ask($a, $b, [], $tr)['words']);
$is('a translation link the other way round', $r('translation', 'translation'), $ask($b, $a, [], $tr)['words']);
$is('a translation link beats a person', $r('translation', 'translation'), $ask($a, $b, [$row($a, $b, 'words', 'same')], $tr)['words']);
$is('a translation link says nothing about the music', $r('same', 'tune'), $ask($a, $b, [], $tr)['music']);

foreach (['same', 'altered', 'different'] as $answer) {
    $is("a person says the words are {$answer}", $r($answer, 'person'), $ask($a, $b, [$row($a, $b, 'words', $answer)])['words']);
}
$is('a person beats identical words', $r('different', 'person'), $ask($a, $b, [$row($a, $b, 'words', 'different')])['words']);
$is('a person beats the tune record', $r('different', 'person'), $ask($a, $b, [$row($a, $b, 'music', 'different')])['music']);
$is('a person answers where there is no fact', $r('same', 'person'), $ask($a, $c, [$row($a, $c, 'music', 'same')])['music']);
$is('a words answer is not a music answer', $r('same', 'tune'), $ask($a, $b, [$row($a, $b, 'words', 'different')])['music']);
$is('the other id order, stored row read the other way', $r('altered', 'person'), $ask($c, $a, [$row($a, $c, 'words', 'altered')])['words']);
$is('a row stored in the other order', $r('altered', 'person'), $ask($a, $c, [$row($c, $a, 'words', 'altered')])['words']);
$is('an answer about another pair is not used', $r('unknown', 'none'), $ask($a, $c, [$row($a, $song('CC-1', $lines(40, 'other'), 8), 'words', 'same')])['words']);
$chain = [$row($a, $c, 'words', 'same'), $row($c, $song('CC-1'), 'words', 'same')];
$is('two answers are never chained into a third', $r('unknown', 'none'), $ask($a, $song('CC-1'), $chain)['words']);
$is('a music answer the list does not allow is ignored', $r('unknown', 'none'), $ask($a, $song('BB-1'), [$row($a, $song('BB-1'), 'music', 'altered')])['music']);

$held = [$row($a, $c, 'words', 'altered'), $row($a, $c, 'music', 'same')];
$is('words changed on the first song: lapsed', $r('unknown', 'none', true), $ask($song('AA-1', $lines(41), 7), $c, $held)['words']);
$is('words changed on the second song: lapsed', $r('unknown', 'none', true), $ask($a, $song('BB-1', $lines(41, 'other'), 8), $held)['words']);
$is('tune changed on the first song: lapsed, and the fact decides', $r('different', 'tune', true), $ask($song('AA-1', $lines(40), 9), $c, $held)['music']);
$is('tune changed to match: the fact says same at once', $r('same', 'tune', true), $ask($a, $song('BB-1', $lines(40, 'other'), 7), $held)['music']);
$is('tune removed: lapsed', $r('unknown', 'none', true), $ask($a, $song('BB-1', $lines(40, 'other'), 0), $held)['music']);
$is('a tune change leaves the words answer alone', $r('altered', 'person'), $ask($song('AA-1', $lines(40), 9), $c, $held)['words']);

echo "\n2. the setter on a real database\n";
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
} else {
    $o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
    foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
    define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
    define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2441_answers');
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
    $db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
    $db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db->select_db(DB_NAME);
    $db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
    do { if ($res = $db->store_result()) { $res->free(); } } while ($db->more_results() && $db->next_result());
    require_once $web . '/includes/db_mysql.php';
    require_once $web . '/includes/song_relocate.php';
    require_once $web . '/includes/duplicate_song_admin.php';
    require_once $web . '/includes/song_link_admin.php';
    require_once $web . '/includes/lyric_lines_sync.php';
    $GLOBALS['_mysqliConnection'] = $db;

    $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('AA', 'A', 1, 0), ('BB', 'B', 1, 0), ('CC', 'C', 1, 0), ('MM', 'M', 1, 0), ('ZZ', 'Z', 1, 0)");
    $db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES (7001, 'ed', 'x', 'editor', 1)");
    $addSong = static function (string $id, array $text) use ($db): void {
        [$book, $number] = explode('-', $id);
        $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$number}, '{$id}', '{$book}', 'en')");
        lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $text]]);
    };
    $link = static function (int $group, string ...$ids) use ($db): void {
        foreach ($ids as $id) { $db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES ({$group}, '{$id}', '')"); }
    };
    foreach (['AA-1', 'BB-1', 'BB-2', 'CC-3', 'MM-1'] as $id) { $addSong($id, $lines(40)); }
    $addSong('AA-9', $lines(40, 'other'));
    $link(1, 'AA-1', 'BB-1', 'BB-2');
    $link(2, 'CC-3', 'MM-1');

    $rows = static fn(): array => $db->query('SELECT SongIdA, SongIdB, Kind, Answer, HashA, HashB, AnsweredBy FROM tblSongLinkAnswers ORDER BY Id')->fetch_all(MYSQLI_ASSOC);
    /* What the page would have shown: the fingerprints as they are now. */
    $shown = static function (string ...$ids) use ($db): array {
        $l = linkedDetailsLoad($db, array_values(array_filter($ids)));
        return array_map(static fn(array $s): string => linkedDetailsFingerprint($s, $l['translations'], $l['answers']), $l['songs']);
    };
    $set = static fn(string $from, string $to, string $kind, string $answer): array => linkedDetailsSetAnswer($db, $from, $to, $kind, $answer, 7001, $shown($from, $to));
    $loaded = static function (string $from, string $to) use ($db, $rows): array {
        $s = songMatchLoad($db, [$from, $to]);
        return linkedDetailsAnswer(['songId' => $from] + $s[$from], ['songId' => $to] + $s[$to], [], $rows());
    };

    chk('the table is there', linkedDetailsAnswersReady($db));
    $v = $set('BB-1', 'AA-1', 'words', 'altered');
    chk('an answer is saved', array_slice($v, 0, 3) === ['ok' => true, 'old' => 'unknown', 'answer' => 'altered'] && array_keys($v['fingerprints']) === ['AA-1', 'BB-1'], json_encode($v));
    $got = $rows();
    chk('one row, smaller id first, with the person', count($got) === 1 && $got[0]['SongIdA'] === 'AA-1' && $got[0]['SongIdB'] === 'BB-1' && $got[0]['AnsweredBy'] == 7001, json_encode($got));
    chk('the hashes are of the words each song holds', $got[0]['HashA'] === ihymns_sim_words($lines(40))['key'] && $got[0]['HashB'] === $got[0]['HashA']);
    $is('it is read back', $r('altered', 'person'), $loaded('AA-1', 'BB-1')['words']);
    $log = $db->query("SELECT EntityId, Details, UserId FROM tblActivityLog WHERE Action = 'admin.song.link_answer'")->fetch_all(MYSQLI_ASSOC);
    chk('it is logged with old and new', count($log) === 1 && $log[0]['UserId'] == 7001
        && (json_decode((string)$log[0]['Details'], true)['old'] ?? '') === 'unknown' && (json_decode((string)$log[0]['Details'], true)['new'] ?? '') === 'altered', json_encode($log));

    $v = $set('AA-1', 'BB-1', 'words', 'different');
    chk('changing it from the other side keeps one row', $v['old'] === 'altered' && count($rows()) === 1 && $rows()[0]['Answer'] === 'different', json_encode($rows()));
    $set('AA-1', 'BB-1', 'music', 'same');
    chk('words and music are separate rows', count($rows()) === 2);
    $v = $set('AA-1', 'BB-1', 'music', 'unknown');
    chk('unknown takes the answer away', $v['ok'] && $v['old'] === 'same' && count($rows()) === 1);
    chk('every call is logged', (int)$db->query("SELECT COUNT(*) FROM tblActivityLog WHERE Action = 'admin.song.link_answer'")->fetch_row()[0] === 4);

    /* a row left in the other order (a move can do that) is replaced, not doubled */
    $db->query("UPDATE tblSongLinkAnswers SET SongIdA = 'BB-1', SongIdB = 'AA-1' WHERE Kind = 'words'");
    $set('AA-1', 'BB-1', 'words', 'same');
    chk('both orders end as one row', count($rows()) === 1 && $rows()[0]['SongIdA'] === 'AA-1' && $rows()[0]['Answer'] === 'same', json_encode($rows()));

    $before = $rows();
    foreach ([['AA-1', 'AA-1', 'words', 'same'], ['AA-1', 'BB-1', 'tune', 'same'], ['AA-1', 'BB-1', 'music', 'altered'], ['AA-1', 'BB-1', 'words', 'translation'], ['', 'BB-1', 'words', 'same']] as [$x, $y, $kind, $answer]) {
        $v = $set($x, $y, $kind, $answer);
        chk("refused as bad_answer: '{$x}' '{$y}' {$kind} {$answer}", ($v['reason'] ?? '') === 'bad_answer' && $v['status'] === 422, json_encode($v));
    }
    foreach ([['AA-1', 'CC-3'], ['AA-1', 'AA-9'], ['AA-9', 'BB-9']] as [$x, $y]) {
        $v = $set($x, $y, 'words', 'same');
        chk("refused as not_linked: {$x} {$y}", ($v['reason'] ?? '') === 'not_linked' && $v['status'] === 409, json_encode($v));
    }
    $db->query("UPDATE tblSongs SET IsDeleted = 1 WHERE SongId = 'BB-2'");
    $v = $set('AA-1', 'BB-2', 'words', 'same');
    chk('a removed song is refused', ($v['reason'] ?? '') === 'not_found' && $v['status'] === 404, json_encode($v));
    $db->query("UPDATE tblSongs SET IsDeleted = 0 WHERE SongId = 'BB-2'");
    chk('a refusal writes nothing and leaves no transaction open', $rows() === $before && dbTransactionIsOpen($db) === false);

    /* what the person was shown is no longer what is there: nothing is saved */
    $seen = $shown('AA-1', 'BB-2');
    $db->query("UPDATE tblSongs SET Title = 'retitled' WHERE SongId = 'BB-2'");
    $before = $rows();
    $v = linkedDetailsSetAnswer($db, 'AA-1', 'BB-2', 'words', 'same', 7001, $seen);
    chk('an answer about an out-of-date page is refused', ($v['reason'] ?? '') === 'changed_since_preview' && $v['status'] === 409 && $v['songs'] === ['BB-2']
        && $rows() === $before && !dbTransactionIsOpen($db), json_encode($v));
    $v = linkedDetailsSetAnswer($db, 'AA-1', 'BB-2', 'words', 'same', 7001, []);
    chk('...and so is one that says nothing about what was shown', ($v['reason'] ?? '') === 'changed_since_preview' && $rows() === $before, json_encode($v));

    /* the words change: the stored answer stops counting */
    lyricLinesWriteComponents($db, 'BB-1', [['type' => 'verse', 'number' => 1, 'lines' => array_merge(['a new line entirely'], array_slice($lines(40), 1))]]);
    $is('changed words: the answer lapses', $r('unknown', 'none', true), $loaded('AA-1', 'BB-1')['words']);
    chk('...and the row stays until someone answers again', count($rows()) === 1);

    /* joining two groups gives the new pairs no answer */
    $joined = songLinkJoinGroups($db, ['AA-1', 'MM-1'], null, false);
    chk('two groups are joined', $joined['ok'], json_encode($joined));
    $is('a new pair has no answer of a person', $r('same', 'identical'), $loaded('AA-1', 'MM-1')['words']);
    chk('...and no new row', count($rows()) === 1);

    /* moving a song keeps the answer, and the order may flip */
    $set('AA-1', 'BB-2', 'words', 'altered');
    $db->begin_transaction();
    $moved = songRelocate($db, 'AA-1', 'ZZ', null);
    $db->commit();
    $newId = (string)($moved['newId'] ?? $moved['songId'] ?? '');
    chk('the song moved', str_starts_with($newId, 'ZZ-'), json_encode($moved));
    $is('the answer follows the moved song', $r('altered', 'person'), $loaded($newId, 'BB-2')['words']);
    $v = $set($newId, 'BB-2', 'words', 'different');
    $mine = array_values(array_filter($rows(), static fn($x) => in_array('BB-2', [$x['SongIdA'], $x['SongIdB']], true)));
    chk('after the move the old order is found and replaced', $v['old'] === 'altered' && count($mine) === 1 && $mine[0]['SongIdA'] === 'BB-2', json_encode($mine));

    /* unlinking keeps the row; merging a duplicate keeps its answers */
    songLinkRemove($db, null, 'BB-2');
    chk('unlinking keeps the answer', count($rows()) === 2);
    $merged = duplicateSongMergeExecute($db, 'MM-1', 'BB-2', true, null);
    chk('a duplicate is merged', $merged['ok'], json_encode($merged));
    chk('the duplicate\'s answers stay with the hidden copy (#2508)', count($rows()) === 2 && count(array_filter($rows(), static fn($x) => in_array('BB-2', [$x['SongIdA'], $x['SongIdB']], true))) === 1, json_encode($rows()));

    $db->query('DELETE FROM tblUsers WHERE Id = 7001');
    chk('deleting the person keeps the answer without a name', count($rows()) === 2 && $rows()[0]['AnsweredBy'] === null, json_encode($rows()));
    $db->query('DROP DATABASE `' . DB_NAME . '`');
}

echo "\n3. one writer, and no score\n";
/* The file's code without comments, its strings joined up. */
$code = static function (string $path): string {
    $out = '';
    foreach (token_get_all((string)file_get_contents($path)) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) { $out .= ' '; continue; }
        $out .= is_array($t) ? $t[1] : $t;
    }
    return preg_replace('/([\'"])\s*\.\s*([\'"])/', '', $out);
};
foreach (['tblSongLinkAnswers', 'tblSongDetailDifferences'] as $table) {
    $writers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = $file->getPathname();
        if (substr($path, -4) !== '.php') { continue; }
        if (preg_match('/(INSERT\s+(IGNORE\s+)?INTO|REPLACE\s+INTO|UPDATE|DELETE\s+FROM|TRUNCATE(\s+TABLE)?)\s+`?' . $table . '\b/i', $code($path))) {
            $writers[] = substr($path, strlen($repo) + 1);
        }
    }
    chk("only linked_details.php writes {$table}", $writers === ['appWeb/public_html/includes/linked_details.php'], json_encode($writers));
}
$src = $code($web . '/includes/linked_details.php');
chk('linked_details.php uses no score', !preg_match('/ihymns_sim_(compare|words_answer|score|kind)\b|tblSongLinkSuggestions/', $src));
/* The file reads titles to copy other titles across; the two functions that
   answer "same words?" and "same music?" never do (#2441 step 9). */
foreach (['linkedDetailsAnswerHash', 'linkedDetailsAnswer'] as $name) {
    $f = new ReflectionFunction($name);
    $body = implode('', array_slice(file((string)$f->getFileName()), $f->getStartLine() - 1, $f->getEndLine() - $f->getStartLine() + 1));
    chk("{$name}() reads no title", $body !== '' && stripos($body, 'title') === false);
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
