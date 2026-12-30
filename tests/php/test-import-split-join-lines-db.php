<?php

declare(strict_types=1);

/**
 * iHymns — splitting and joining never lose a sung line without listing it (#1766)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: a line that was read must still be in some song's words or title, or be
 * listed as left out. A join does not guess whether a title was sung: it lists it
 * (D-195). Songs that repeat lines are the hard case. All words here
 * are invented. Without IHYMNS_TEST_DSN this prints SKIP.
 */

$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');

require __DIR__ . '/fixtures/import_db.php';
require_once $web . '/includes/import_inbox_store.php';
require_once $web . '/includes/import_inbox_split.php';

$db = importTestDb('splitlines');
$db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('curator', 'Curator', 'x', 'admin')");
$uid = (int)$db->insert_id;
$n = 0;
/* One new book with these pieces: [title, lines]. Returns [source id, item ids]. */
$book = static function (array $pieces) use ($db, $uid, &$n): array {
    $src = (int)importSourceCreate($db, ['kind' => 'images', 'sourceKey' => 'invented-lines-' . ++$n], $uid)['body']['sourceId'];
    importCheckRecord($db, $src, 'checked', ['ticked' => true], $uid);
    $run = (int)importRunStart($db, $src, ['route' => 'archive', 'clientRef' => sprintf('00000000-0000-0000-0000-%012d', $n)], $uid)['body']['runId'];
    importItemsStore($db, $run, array_map(static fn(array $p): array => ['headingNumber' => null, 'rawTitle' => $p[0],
        'pageGuess' => 1, 'pageEnd' => 1, 'bodyLines' => $p[1]], $pieces));
    return [$src, array_map('intval', array_column($db->query("SELECT Id FROM tblImportItems WHERE RunId = {$run} ORDER BY SortOrder, Id")->fetch_all(MYSQLI_ASSOC), 'Id'))];
};
$row = static fn(int $id): array => $db->query("SELECT * FROM tblImportItems WHERE Id = {$id}")->fetch_assoc();

/* A line as compared: no verse number or "Chorus" mark, no case or punctuation. */
$bare = static function (string $line): string {
    $marker = _importDraftMarker(trim($line));
    if ($marker !== null) { $line = $marker[2]; }
    return ihymns_normalize_title((string)preg_replace('/^[\d\s.,)\]#]+/u', '', $line));
};
$tally = static function (array $lines) use ($bare): array {
    return array_count_values(array_filter(array_map($bare, $lines), static fn(string $k): bool => $k !== ''));
};
$words = static fn(array $d): array => array_merge([], ...array_column($d['components'], 'lines'));
/* Where a line can be found for one item: its words, its title, the left-out list. */
$held = static function (int $id) use ($row, $words, $tally): array {
    $item = $row($id);
    $d = _importItemDraft($item);
    return $tally([...$words($d), (string)$d['title'], ...(json_decode((string)$item['MachineJson'], true)['leftOut'] ?? [])]);
};
$missing = static function (array $owned, int $id) use ($held): array {
    $have = $held($id);
    return array_keys(array_filter($owned, static fn(int $c, $k): bool => $c > ($have[$k] ?? 0), ARRAY_FILTER_USE_BOTH));
};
$join = static function (int $a, int $b) use ($db, $uid, $row): int {
    return (int)(importItemJoin($db, $a, (int)$row($a)['Version'], $b, (int)$row($b)['Version'], $uid)['body']['itemId'] ?? 0);
};
$count = static fn(int $id, string $line): int => $held($id)[$bare($line)] ?? 0;
$leftOut = static fn(int $id): array => json_decode((string)$row($id)['MachineJson'], true)['leftOut'] ?? [];
$kite = ['The Paper Kite', ['1. the invented kite is rising', 'above the sleepy lane']];

echo "a split, then a join\n";
foreach ([
    'capitals then the same words' => ['HALLELUJAH!', 'Hallelujah!'],
    'an all-capitals repeated refrain' => ['SING OUT AGAIN', 'SING OUT AGAIN'],
] as $label => [$head, $next]) {
    [, [$h]] = $book([['The Paper Kite', [...$kite[1], $head, $next, 'and lights us there']]]);
    [$a, $b] = importItemSplit($db, $h, 1, 0, 2, $uid)['body']['newItemIds'];
    $new = $join($a, $b);
    $got = $tally($words(_importItemDraft($row($new))));
    $want = $head === $next || $bare($head) === $bare($next) ? 2 : 1;
    chk("{$label}: both copies are in the words", ($got[$bare($head)] ?? 0) === $want, json_encode($words(_importItemDraft($row($new)))));
}
/* The second half renamed by a person: the line the split took is in the words or listed. */
[, [$h]] = $book([['The Paper Kite', [...$kite[1], 'HALLELUJAH!', 'Hallelujah!', 'and lights us there']]]);
[$a, $b] = importItemSplit($db, $h, 1, 0, 2, $uid)['body']['newItemIds'];
importItemEdit($db, $b, 1, ['title' => 'Another Invented Name', 'components' => _importItemDraft($row($b))['components']], $uid);
$new = $join($a, $b);
chk('renamed second half: the heading line is still in the words or listed', $count($new, 'Hallelujah') >= 2, json_encode([$words(_importItemDraft($row($new))), $leftOut($new)]));

echo "\njoining songs read separately\n";
foreach ([
    'capitals then the same words' => ['HALLELUJAH!', ['HALLELUJAH!', 'Hallelujah!', 'and lights us there']],
    'X, Chorus, X' => ['Ring the little bell', ['Ring the little bell', 'Chorus', 'Ring the little bell']],
] as $label => [$title, $lines]) {
    [, [$a, $b]] = $book([$kite, [$title, $lines]]);
    $one = count(array_keys(array_map($bare, $words(_importItemDraft($row($b)))), $bare($title), true));
    chk("{$label}: (set up: the reader took one as the title)", $one === 1, json_encode($words(_importItemDraft($row($b)))));
    $new = $join($a, $b);
    chk("{$label}: the dropped title is listed", in_array($title, $leftOut($new), true)
        && in_array('left_out', (array)json_decode((string)$row($new)['CheckFlags'], true), true), json_encode($leftOut($new)));
}
[, [$a, $b]] = $book([$kite, ['the boat is sailing', ['the boat is sailing', 'along the stream']]]);
chk('a song named by its first line has that title listed too', $leftOut($join($a, $b)) === ['the boat is sailing']);

echo "\nwhat the computer read as a title\n";
[, [$a, $b]] = $book([$kite, ['Ring the little bell', ['and lights us there']]]);
importItemEdit($db, $a, 1, ['title' => 'A New Kite Name'] + _importItemDraft($row($a)), $uid);
importItemEdit($db, $b, 1, ['title' => 'A New Bell Name'] + _importItemDraft($row($b)), $uid);
$new = $join($a, $b);
$got = $leftOut($new);
sort($got);
chk('both halves renamed: the later name and both read titles are listed', $got === ['A New Bell Name', 'Ring the little bell', 'The Paper Kite']
    && in_array('left_out', (array)json_decode((string)$row($new)['CheckFlags'], true), true), json_encode($got));
[, [$a, $b]] = $book([$kite, ['Ring the little bell', ['and lights us there']]]);
importItemEdit($db, $b, 1, ['title' => ''] + _importItemDraft($row($b)), $uid);
chk('a cleared later title: the read one is listed', $leftOut($join($a, $b)) === ['Ring the little bell']);
[, [$a, $b]] = $book([$kite, ['Ring the little bell', ['and lights us there']]]);
importItemEdit($db, $a, 1, ['title' => ''] + _importItemDraft($row($a)), $uid);
$new = $join($a, $b);
chk('a later title that becomes the joined one is not listed', _importItemDraft($row($new))['title'] === 'Ring the little bell'
    && $leftOut($new) === ['The Paper Kite'], json_encode($leftOut($new)));
[, [$a, $b]] = $book([$kite, ['The Paper Kite', ['and lights us there']]]);
importItemEdit($db, $a, 1, ['title' => ''] + _importItemDraft($row($a)), $uid);
chk('a cleared earlier title is listed even when the later one reads the same', $leftOut($join($a, $b)) === ['The Paper Kite']);
[, [$h]] = $book([['The Paper Kite', [...$kite[1], 'HALLELUJAH!', 'and lights us there']]]);
[$a, $b] = importItemSplit($db, $h, 1, 0, 2, $uid)['body']['newItemIds'];
$new = $join($a, $b);
chk('an untouched split heading goes back and is not listed', in_array('HALLELUJAH!', $words(_importItemDraft($row($new))), true)
    && $leftOut($new) === [], json_encode([$words(_importItemDraft($row($new))), $leftOut($new)]));

echo "\nmany invented songs\n";
/* Counted strictly: what an item holds before a step must be in what comes out of
   it, and a left-out entry carried over from an earlier step does not count again. */
$seed = 17661;
mt_srand($seed);
$pool = ['HALLELUJAH', 'Hallelujah!', 'SING OUT AGAIN', 'Sing out again', 'RING THE BELL', 'Ring the bell', 'the kite is up', 'and down again'];
$pick = static fn(array $from) => $from[mt_rand(0, count($from) - 1)];
/* The lines an item stands for: its words, its title, the title the computer read,
   and a heading a split took off it. One line written in two of those is one. */
$atRisk = static function (int $id) use ($row, $words): array {
    $item = $row($id);
    $d = _importItemDraft($item);
    $h = _importSplitHeading($item);
    $isHeading = static fn(string $t): bool => $h !== null && ($t === $h['title'] || $t === $h['line']);
    $title = (string)$d['title'];
    $machine = (string)$item['MachineTitle'];
    return [...$words($d), ...($h === null ? [] : [$h['line']]), ...($isHeading($title) ? [] : [$title]),
        ...($machine === $title || $isHeading($machine) ? [] : [$machine])];
};
$short = static function (array $want, array $have) use ($tally): array {
    $have = $tally($have);
    return array_keys(array_filter($tally($want), static fn(int $c, $k): bool => $c > ($have[$k] ?? 0), ARRAY_FILTER_USE_BOTH));
};
/* A person changes the name or a line. */
$edit = static function (int $id) use ($db, $uid, $row, $pick, $pool): ?string {
    $d = _importItemDraft($row($id));
    $s = mt_rand(0, count($d['components']) - 1);
    $lines = $d['components'][$s]['lines'];
    $l = mt_rand(0, count($lines) - 1);
    $kind = $pick(['rename', 'clear', 'respell', 'add', 'delete']);
    if ($kind === 'rename') { $d['title'] = $pick($pool); }
    if ($kind === 'clear') { $d['title'] = ''; }
    if ($kind === 'respell') { $d['title'] = mb_strtoupper((string)$d['title']) === (string)$d['title'] ? mb_strtolower((string)$d['title']) : mb_strtoupper((string)$d['title']); }
    if ($kind === 'add') { array_splice($lines, $l, 0, [$pick($pool)]); }
    if ($kind === 'delete') { if (count($lines) < 2) { return null; } array_splice($lines, $l, 1); }
    $d['components'][$s] = array_diff_key(['lines' => $lines] + $d['components'][$s], ['chords' => 1, 'notes' => 1, 'languages' => 1]);
    return importItemEdit($db, $id, (int)$row($id)['Version'], $d, $uid)['status'] === 200 ? $kind : null;
};
$trials = 250;
$splits = 0;
$joins = 0;
$edits = [];
$bad = [];
for ($t = 0; $t < $trials && count($bad) < 3; $t++) {
    $pieces = [];
    for ($p = mt_rand(2, 3); $p > 0; $p--) {
        $lines = [];
        for ($l = mt_rand(2, 6); $l > 0; $l--) {
            if ($lines !== [] && mt_rand(0, 6) === 0) { $lines[] = 'Chorus'; }
            /* Often the same line twice in a row. */
            $line = $lines !== [] && end($lines) !== 'Chorus' && mt_rand(0, 2) === 0 ? end($lines) : $pick($pool);
            $lines[] = (mt_rand(0, 7) === 0 ? mt_rand(1, 3) . '. ' : '') . $line;
        }
        $first = $lines[0];
        $pieces[] = [mt_rand(0, 3) === 0 ? $pick($pool) : (string)preg_replace('/^\d+\. /', '', $first), $lines];
    }
    [$src, $ids] = $book($pieces);
    $log = [];
    /* As read: every line of the page is in the words, the title or the left-out list. */
    foreach ($ids as $i => $id) {
        if (($lost = $missing($tally($pieces[$i][1]), $id)) !== []) { $bad[] = ['trial' => $t, 'lost' => $lost, 'pieces' => $pieces]; continue 2; }
    }
    for ($op = 0; $op < 8; $op++) {
        $order = array_map('intval', array_column($db->query("SELECT Id FROM tblImportItems WHERE SourceId = {$src}
            AND State <> 'replaced' ORDER BY SortOrder, Id")->fetch_all(MYSQLI_ASSOC), 'Id'));
        $what = mt_rand(0, 2);
        if ($what === 2) {
            $id = $pick($order);
            if (($kind = $edit($id)) !== null) { $edits[$kind] = ($edits[$kind] ?? 0) + 1; $log[] = "{$kind} {$id}"; }
            continue;
        }
        if (count($order) > 1 && $what === 0) {
            $at = mt_rand(0, count($order) - 2);
            [$a, $b] = [$order[$at], $order[$at + 1]];
            $want = [...$atRisk($a), ...$atRisk($b)];
            $old = [$row($a), $row($b)];
            $inherited = count($leftOut($a));
            if ($old[0]['MachineText'] !== $old[1]['MachineText'] || $old[0]['MachineJson'] !== $old[1]['MachineJson']) { $inherited += count($leftOut($b)); }
            $new = $join($a, $b);
            if ($new === 0) { continue; }
            $joins++;
            $log[] = "join {$a} {$b} = {$new}";
            $d = _importItemDraft($row($new));
            $added = array_slice($leftOut($new), $inherited);
            $lost = $short($want, [...$words($d), (string)$d['title'], ...$added]);
            if ($added !== [] && !in_array('left_out', (array)json_decode((string)$row($new)['CheckFlags'], true), true)) { $lost[] = '(no left_out flag)'; }
        } else {
            $id = $pick($order);
            $sections = _importItemDraft($row($id))['components'];
            $s = mt_rand(0, count($sections) - 1);
            $l = mt_rand(0, count($sections[$s]['lines']) - 1);
            $want = $atRisk($id);
            $r = importItemSplit($db, $id, (int)$row($id)['Version'], $s, $l, $uid);
            if ($r['status'] !== 200) { continue; }
            $splits++;
            [$a, $b] = $r['body']['newItemIds'];
            $log[] = "split {$id} at {$s}/{$l} = {$a} {$b}";
            $lost = $short($want, [...$atRisk($a), ...$atRisk($b)]);
        }
        if ($lost !== []) { $bad[] = ['trial' => $t, 'lost' => $lost, 'ops' => $log, 'pieces' => $pieces]; break; }
    }
}
ksort($edits);
chk("no line is lost unlisted ({$trials} books, {$splits} splits, {$joins} joins, seed {$seed})", $bad === [] && $splits > 100 && $joins > 100, json_encode($bad[0] ?? []));
chk('every kind of edit happened (' . json_encode($edits) . ')', count($edits) === 5 && min($edits) > 20);

importTestDone();
