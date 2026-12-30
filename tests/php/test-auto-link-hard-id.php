<?php

declare(strict_types=1);

/**
 * iHymns — Hard-key counterpart auto-promoter test (#1125)
 *
 * Exercises the PURE planning step autoLinkPlanGroups() (no DB) against the
 * eligibility rules that matter: cross-book requirement, same-official-songbook
 * collision drop, dismissal suppression, join-existing vs conflict-skip, and
 * idempotency (already-linked members produce no work).
 *
 *   php tests/php/test-auto-link-hard-id.php
 *
 * Exit status 0 = all assertions pass, 1 = at least one failure.
 */

require_once dirname(__DIR__, 2)
    . '/appWeb/public_html/includes/tools/auto-link-hard-id-counterparts.php';

$failures = 0;
function check(string $label, bool $cond): void
{
    global $failures;
    if ($cond) {
        echo "  PASS  {$label}\n";
    } else {
        echo "  FAIL  {$label}\n";
        $failures++;
    }
}
/** Convenience: a candidate member. */
function m(string $sid, string $book, bool $official): array
{
    return ['sid' => $sid, 'book' => $book, 'official' => $official];
}

/* ---- 1. Two cross-book songs sharing an ISWC → one NEW group, both inserted. ---- */
$p = autoLinkPlanGroups(
    [['idType' => 'iswc', 'members' => [m('MP-1', 'MP', true), m('CH-2', 'CH', true)]]],
    [], []
);
check('1 cross-book pair → 1 decision', count($p['decisions']) === 1);
check('1 target=new', ($p['decisions'][0]['target'] ?? null) === 'new');
check('1 inserts both', ($p['decisions'][0]['insert'] ?? []) == ['MP-1', 'CH-2']);

/* ---- 2. Idempotent: both already in the SAME group → no work (skippedLinked). ---- */
$p = autoLinkPlanGroups(
    [['idType' => 'iswc', 'members' => [m('MP-1', 'MP', true), m('CH-2', 'CH', true)]]],
    ['MP-1' => 7, 'CH-2' => 7], []
);
check('2 already-linked → 0 decisions', count($p['decisions']) === 0);
check('2 counted skippedLinked', $p['counts']['skippedLinked'] === 1);

/* ---- 3. Same OFFICIAL songbook, two members → not a counterpart (both dropped). ---- */
$p = autoLinkPlanGroups(
    [['idType' => 'ccli', 'members' => [m('MP-1', 'MP', true), m('MP-9', 'MP', true)]]],
    [], []
);
check('3 same-official → 0 decisions', count($p['decisions']) === 0);
check('3 counted skippedNotCounterpart', $p['counts']['skippedNotCounterpart'] === 1);

/* ---- 4. Same NON-official book (no cross-book span) → skippedNotCounterpart. ---- */
$p = autoLinkPlanGroups(
    [['idType' => 'isrc', 'members' => [m('MISC-1', 'MISC', false), m('MISC-2', 'MISC', false)]]],
    [], []
);
check('4 same non-official book → 0 decisions', count($p['decisions']) === 0);
check('4 counted skippedNotCounterpart', $p['counts']['skippedNotCounterpart'] === 1);

/* ---- 5. Dismissed pair → whole group skipped. ---- */
$p = autoLinkPlanGroups(
    [['idType' => 'iswc', 'members' => [m('CH-2', 'CH', true), m('MP-1', 'MP', true)]]],
    [], ['CH-2|MP-1' => true]   /* canonical A<B: 'CH-2' < 'MP-1' */
);
check('5 dismissed → 0 decisions', count($p['decisions']) === 0);
check('5 counted skippedDismissed', $p['counts']['skippedDismissed'] === 1);

/* ---- 6. One member already in a manual group, one free → free JOINS the group. ---- */
$p = autoLinkPlanGroups(
    [['idType' => 'iswc', 'members' => [m('MP-1', 'MP', true), m('CH-2', 'CH', true)]]],
    ['MP-1' => 5], []
);
check('6 join → 1 decision', count($p['decisions']) === 1);
check('6 target = existing group 5', ($p['decisions'][0]['target'] ?? null) === 5);
check('6 inserts only the free one', ($p['decisions'][0]['insert'] ?? []) == ['CH-2']);

/* ---- 7. Members in TWO different groups → conflict, never auto-merge. ---- */
$p = autoLinkPlanGroups(
    [['idType' => 'iswc', 'members' => [m('MP-1', 'MP', true), m('CH-2', 'CH', true)]]],
    ['MP-1' => 5, 'CH-2' => 9], []
);
check('7 conflict → 0 decisions', count($p['decisions']) === 0);
check('7 counted skippedConflict', $p['counts']['skippedConflict'] === 1);

/* ---- 8. Four-member group: MP has two official (collision → dropped); the two
          clean cross-book survivors link. ---- */
$p = autoLinkPlanGroups(
    [['idType' => 'ccli', 'members' => [
        m('MP-1', 'MP', true), m('MP-9', 'MP', true),   /* same official book → both dropped */
        m('CH-2', 'CH', true), m('SD-3', 'SDAH', true), /* clean cross-book survivors */
    ]]],
    [], []
);
check('8 collision-drop → 1 decision', count($p['decisions']) === 1);
check('8 links only the two clean survivors',
    (($p['decisions'][0]['insert'] ?? []) == ['CH-2', 'SD-3']));

/* ---- 9. Two songs of one songbook never enter a group, official or not. ---- */
$p = autoLinkPlanGroups(
    [['idType' => 'ccli', 'members' => [m('MISC-1', 'MISC', false), m('MISC-2', 'MISC', false), m('CH-2', 'CH', true), m('SD-3', 'SDAH', true)]]],
    [], []
);
check('9 the two of one book are left out', ($p['decisions'][0]['insert'] ?? []) == ['CH-2', 'SD-3']);

/* ---- 10. A group that already holds a book takes no second song of it. ---- */
$p = autoLinkPlanGroups(
    [['idType' => 'ccli', 'members' => [m('MP-1', 'MP', false), m('CH-2', 'CH', true), m('SD-3', 'SDAH', true)]]],
    ['CH-2' => 5], [], [5 => ['CH' => true, 'MP' => true]]
);
check('10 only the song from a new book joins', ($p['decisions'][0]['insert'] ?? []) == ['SD-3']);

/* ---- 10b. Dismissed against a song in the group that does not share the code. ---- */
$held = ['CH-2' => 5, 'SD-3' => 5];
$books = [5 => ['CH' => true, 'SD' => true]];
$cands = [['idType' => 'iswc', 'members' => [m('MP-1', 'MP', true), m('CH-2', 'CH', true)]]];
$p = autoLinkPlanGroups($cands, $held, ['MP-1|SD-3' => true], $books);
check('10b a song dismissed against any group member does not join', $p['decisions'] === [] && $p['counts']['skippedDismissed'] === 1
    && $p['counts']['skippedNotCounterpart'] === 0);
$cands[0]['members'][] = m('HB-4', 'HB', true);
$p = autoLinkPlanGroups($cands, $held, ['MP-1|SD-3' => true], $books);
check('10b the other new song still joins', ($p['decisions'][0]['insert'] ?? []) === ['HB-4']
    && ($p['decisions'][0]['members'] ?? []) === ['CH-2', 'HB-4'] && $p['counts']['skippedDismissed'] === 1);

/* ---- 11. With a database: list first, then link only what was ticked (#2441 step 6). ---- */
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
} else {
    $o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
    foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
    define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
    define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2441_auto'); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');
    $repo = dirname(__DIR__, 2);
    $_SERVER['HTTP_HOST'] = 'example.test'; $_SERVER['SCRIPT_FILENAME'] = 'test';
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
    $db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
    $db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db->select_db(DB_NAME);
    $db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
    do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
    require_once $repo . '/appWeb/public_html/includes/db_mysql.php';
    require_once $repo . '/appWeb/public_html/includes/lyric_lines_sync.php';
    require_once $repo . '/appWeb/public_html/includes/duplicate_song_admin.php';

    $h = static fn(string $p): array => array_map(static fn(int $i): string => "{$p}one{$i} {$p}two{$i} {$p}three{$i} {$p}four{$i} {$p}five{$i} {$p}six{$i}", range(1, 6));
    $song = static function (string $id, string $ccli, array $lines, string $iswc = '') use ($db): void {
        $book = substr($id, 0, 3); $num = (int)substr($id, 4);
        $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('{$book}', '{$book}', 1, 0)");
        $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language, Ccli, Iswc) VALUES ('{$id}', {$num}, 'Copper kettle', '{$book}', 'en', '{$ccli}', NULLIF('{$iswc}', ''))");
        if ($lines !== []) { lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $lines]]); }
    };
    $links = static fn(): array => array_column($db->query('SELECT SongId, GroupId FROM tblSongLinks ORDER BY SongId')->fetch_all(MYSQLI_NUM), 1, 0);
    $groupWith = static function (array $list, string $id): ?array {
        foreach ($list['groups'] as $g) { if (in_array($id, array_column($g['songs'], 'id'), true)) { return $g; } }
        return null;
    };

    $song('AAA-1', '11111', $h('a'), 'T-000.000.001-0');
    $song('BBB-1', '11111', $h('a'), 'T-000.000.001-0');   /* two codes, one group */
    $song('AAA-2', '22222', $h('b'));
    $song('BBB-2', '22222', $h('c'));   /* one code, different words */
    $song('AAA-3', '33333', $h('d'));
    $song('BBB-3', '33333', []);        /* words cannot be compared */

    $list = duplicateSongAutoLink($db, null, null);
    check('11 a list call writes no rows', $links() === []);
    check('11 the list is marked as a list', ($list['listed'] ?? false) === true);
    check('11 three groups, one per pair of songs, two codes listed once', count($list['groups'] ?? []) === 3
        && ($groupWith($list, 'AAA-1')['codes'] ?? null) === ['iswc', 'ccli']);
    $same = $groupWith($list, 'AAA-1'); $diff = $groupWith($list, 'AAA-2'); $none = $groupWith($list, 'AAA-3');
    check('11 titles, books and words answers are listed', ($same['songs'][0]['title'] ?? '') === 'Copper kettle' && ($same['songs'][0]['songbook'] ?? '') === 'AAA'
        && ($same['pairs'][0]['words'] ?? '') === 'same' && ($diff['pairs'][0]['words'] ?? '') === 'different' && ($none['pairs'][0]['words'] ?? '') === 'unknown');
    check('11 only the different-words group cannot be linked', $same['linkable'] === true && $diff['linkable'] === false && $none['linkable'] === true);

    $r = duplicateSongAutoLink($db, null, [$same['key'], $diff['key']]);
    check('12 a group with different words is refused, and nothing at all is linked', !$r['ok'] && $r['status'] === 409 && ($r['reason'] ?? '') === 'words_differ' && $links() === []);
    $r = duplicateSongAutoLink($db, null, []);
    check('12 ticking nothing links nothing', !$r['ok'] && $r['status'] === 400 && $links() === []);

    lyricLinesWriteComponents($db, 'BBB-1', [['type' => 'verse', 'number' => 1, 'lines' => $h('z')]]);
    $r = duplicateSongAutoLink($db, null, [$same['key']]);
    check('13 a group whose words changed is refused', !$r['ok'] && $r['status'] === 409 && ($r['reason'] ?? '') === 'groups_changed' && $links() === []);
    lyricLinesWriteComponents($db, 'BBB-1', [['type' => 'verse', 'number' => 1, 'lines' => $h('a')]]);
    $song('CCC-3', '33333', $h('d'));
    $r = duplicateSongAutoLink($db, null, [$none['key']]);
    check('13 a group that gained a song is refused', !$r['ok'] && ($r['reason'] ?? '') === 'groups_changed' && $links() === []);

    $list = duplicateSongAutoLink($db, null, null);
    $r = duplicateSongAutoLink($db, null, [$groupWith($list, 'AAA-1')['key']]);
    check('14 only the ticked group is linked', $r['ok'] && $r['groupsCreated'] === 1 && $r['songsLinked'] === 2 && array_keys($links()) === ['AAA-1', 'BBB-1'], json_encode($r));

    /* A song from a third book joins: its words are compared with everyone already there. */
    $song('CCC-1', '11111', $h('q'));
    $join = $groupWith(duplicateSongAutoLink($db, null, null), 'CCC-1');
    check('15 joining a group with other words is refused', $join !== null && $join['linkable'] === false && count($join['songs']) === 3);

    /* Two ticked groups that share a song: the second would no longer be what was shown. */
    $song('AAA-4', '44444', $h('e'), 'T-000.000.004-0');
    $song('BBB-4', '44444', $h('e'), 'T-000.000.004-0');
    $song('CCC-4', '44444', $h('e'));
    $list = duplicateSongAutoLink($db, null, null);
    $keys = [];
    foreach ($list['groups'] as $g) { if (in_array('AAA-4', array_column($g['songs'], 'id'), true)) { $keys[] = $g['key']; } }
    $before = $links();
    $r = duplicateSongAutoLink($db, null, $keys);
    check('16 overlapping ticked groups are refused together', count($keys) === 2 && !$r['ok'] && ($r['reason'] ?? '') === 'groups_changed' && $links() === $before);
    check('16 the refusal names the shared song', str_contains($r['error'] ?? '', 'share Copper kettle (AAA-4)'));

    /* 17. The list is only a picture: what a group holds is checked again, in turn, before writing. */
    $lockSql = "CONCAT('songlinkgroup:', MD5(DATABASE()))";
    $holder = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
    /* Another linking holds the turn; $meanwhile runs once ours is waiting for it. */
    $race = static function (array $keys, callable $meanwhile) use ($holder, $repo, $lockSql): array {
        $holder->query("SELECT GET_LOCK({$lockSql}, 0)")->free();
        $code = '';
        foreach (['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS', 'DB_NAME', 'DB_CHARSET', 'DB_PREFIX'] as $c) { $code .= "define('{$c}', " . var_export(constant($c), true) . ');'; }
        $code .= '$_SERVER["HTTP_HOST"] = "example.test"; ini_set("error_log", "/dev/null"); mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);';
        foreach (['db_mysql', 'duplicate_song_admin'] as $f) { $code .= 'require ' . var_export("{$repo}/appWeb/public_html/includes/{$f}.php", true) . ';'; }
        $code .= 'echo json_encode(duplicateSongAutoLink(getDbMysqli(), null, ' . var_export($keys, true) . '));';
        $p = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $waited = false;
        for ($i = 0; $i < 200 && !$waited && proc_get_status($p)['running']; $i++) {
            usleep(50000);
            $waited = (int)$holder->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = DATABASE() AND STATE = 'User lock'")->fetch_row()[0] > 0;
        }
        $meanwhile();
        $holder->query("SELECT RELEASE_LOCK({$lockSql})")->free();
        $out = (string)stream_get_contents($pipes[1]);
        proc_close($p);
        return [$waited, json_decode($out, true) ?? ['raw' => $out]];
    };
    $free = static fn(): bool => (int)$holder->query("SELECT IS_FREE_LOCK({$lockSql})")->fetch_row()[0] === 1;
    $keyOf = static fn(string $id): string => $groupWith(duplicateSongAutoLink($db, null, null), $id)['key'];
    $joinSet = static function (string $n, int $gid) use ($db, $song, $h): void {
        $ccli = str_repeat($n, 5);
        foreach (['AAA', 'BBB', 'CCC'] as $b) { $song("{$b}-{$n}", $ccli, $h("j{$n}")); }
        $db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES ({$gid}, 'AAA-{$n}', ''), ({$gid}, 'BBB-{$n}', '')");
    };

    $joinSet('6', 60);
    [$waited, $r] = $race([$keyOf('CCC-6')], static function () use ($holder): void { $holder->query('DELETE FROM tblSongLinks WHERE GroupId = 60'); });
    check('17 joining an existing group waits its turn', $waited);
    check('17 a group emptied meanwhile is not joined, and counts as failed with a reason',
        ($r['failed'] ?? null) === 1 && ($r['songsLinked'] ?? null) === 0 && str_contains(json_encode($r['failures'] ?? []), 'CCC-6') && !isset($links()['CCC-6']));

    $joinSet('7', 70);
    $song('DDD-7', '', $h('other'));
    [, $r] = $race([$keyOf('CCC-7')], static function () use ($holder): void { $holder->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (70, 'DDD-7', '')"); });
    check('18 a group that gained a song meanwhile is not joined', ($r['failed'] ?? null) === 1 && !isset($links()['CCC-7']));

    $joinSet('8', 80);
    $key = $keyOf('CCC-8');
    [, $r] = $race([$key], static function (): void {});
    check('19 an unchanged group is still joined, and the turn is given back', ($r['joined'] ?? null) === 1 && ($links()['CCC-8'] ?? null) == 80 && $free());

    $joinSet('9', 90);
    $key = $keyOf('CCC-9');
    $broken = new class (DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT) extends mysqli {
        public function begin_transaction(int $flags = 0, ?string $name = null): bool { throw new mysqli_sql_exception('no transaction'); }
    };
    ini_set('error_log', '/dev/null');
    try { $r = autoLinkHardIdGroups($broken, [$key], null); } catch (\Throwable $e) { $r = ['threw' => $e->getMessage()]; }
    check('20 a transaction that cannot start counts as failed and leaves no turn taken', ($r['failed'] ?? null) === 1 && $free(), json_encode($r) ?: '');
    $broken->close();

    $db->query('DROP DATABASE `' . DB_NAME . '`');
}

/* ---------------------------------------------------------------------- */
if ($failures === 0) {
    echo "\nAll auto-link planner assertions passed.\n";
    exit(0);
}
fwrite(STDERR, "\n{$failures} assertion(s) failed.\n");
exit(1);
