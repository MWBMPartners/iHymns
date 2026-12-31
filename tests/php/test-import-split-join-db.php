<?php

declare(strict_types=1);

/**
 * iHymns — splitting and joining inbox songs (#1766)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: cutting a song in two, or gluing two into one, never loses words, edits
 * or the old pieces, and a later reading of the book leaves the new pieces
 * alone. All words here are invented. Without IHYMNS_TEST_DSN this prints SKIP.
 */

$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');

require __DIR__ . '/fixtures/import_db.php';
require_once $web . '/includes/import_inbox_store.php';
require_once $web . '/includes/import_inbox_split.php';
require_once $web . '/includes/import_inbox_read.php';

$db = importTestDb('split');
$db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('curator', 'Curator', 'x', 'admin')");
$uid = (int)$db->insert_id;
$count = static fn(string $t, string $where = '1'): int => (int)$db->query("SELECT COUNT(*) FROM {$t} WHERE {$where}")->fetch_row()[0];
$ref = static fn(int $n): string => sprintf('00000000-0000-0000-0000-%012d', $n);
$n = 0;
$source = static function (string $key) use ($db, $uid): int {
    $id = (int)importSourceCreate($db, ['kind' => 'images', 'sourceKey' => $key], $uid)['body']['sourceId'];
    importCheckRecord($db, $id, 'checked', ['ticked' => true], $uid);
    return $id;
};
/* One reading with these pieces: [title, number, page, lines]. Returns the item ids. */
$read = static function (int $src, array $pieces) use ($db, $uid, $ref, &$n): array {
    $run = (int)importRunStart($db, $src, ['route' => 'archive', 'clientRef' => $ref(++$n)], $uid)['body']['runId'];
    importItemsStore($db, $run, array_map(static fn(array $p): array => ['headingNumber' => $p[1], 'rawTitle' => $p[0],
        'pageGuess' => $p[2], 'pageEnd' => $p[2], 'bodyLines' => $p[3]], $pieces));
    return array_map('intval', array_column($db->query("SELECT Id FROM tblImportItems WHERE RunId = {$run} ORDER BY SortOrder, Id")->fetch_all(MYSQLI_ASSOC), 'Id'));
};
$row = static fn(int $id): array => $db->query("SELECT * FROM tblImportItems WHERE Id = {$id}")->fetch_assoc();
$draft = static fn(int $id): array => json_decode((string)$row($id)['DraftJson'], true) ?? [];
$words = static fn(array $d): array => array_merge([], ...array_column($d['components'], 'lines'));
$flags = static fn(int $id): array => json_decode((string)$row($id)['CheckFlags'], true) ?? [];
$order = static fn(int $src): array => array_map('intval', array_column($db->query("SELECT Id FROM tblImportItems
    WHERE SourceId = {$src} AND State <> 'replaced' ORDER BY SortOrder, Id")->fetch_all(MYSQLI_ASSOC), 'Id'));
$items = static fn(): int => $count('tblImportItems');

$kite = ['1. the invented kite is rising', 'above the sleepy lane', 'and over every window', 'it dances home again'];
$boat = ['1. the little boat is sailing', 'along the quiet stream', 'and under every willow', 'it drifts into a dream'];

echo "split\n";
$src = $source('invented-split');
[$a, $b] = $read($src, [['The Paper Kite', '1', 1, array_merge($kite, ['12 THE LANTERN HYMN', 'the lantern glows', 'upon the stair', '2. it warms the hall', 'and lights us there'])],
    ['The Kettle', '20', 2, ['1. the kettle sings', 'a silver tune', 'beside the fire', 'all afternoon']]]);
$machine = [$row($a)['MachineText'], $row($a)['MachineJson']];
$edit = importItemEdit($db, $a, 1, ['title' => 'The Paper Kite', 'number' => 3, 'language' => 'cy', 'altTitles' => ['Another Name'],
    'credits' => ['writers' => [['name' => 'Invented Writer', 'confirmed' => true]]], 'tune' => ['name' => 'INVENTED', 'confirmed' => true],
    'components' => [['id' => 5, 'type' => 'verse', 'number' => 1, 'lines' => ['the invented kite, mended', 'above the sleepy lane'], 'chords' => ['C', 'G'], 'languages' => [null, 'en']],
        ['type' => 'verse', 'number' => 12, 'lines' => ['THE LANTERN HYMN', 'the lantern glows', 'upon the stair'], 'chords' => ['X', 'D', 'E']],
        ['type' => 'verse', 'number' => 2, 'lines' => ['it warms the hall', 'and lights us there']]]], $uid);
chk('the song is edited first', $edit['status'] === 200, json_encode($edit));
$before = $items();
chk('a stale version is refused', (importItemSplit($db, $a, 1, 1, 0, $uid)['body']['reason'] ?? '') === 'changed_elsewhere' && $items() === $before);
foreach ([[0, 0], [9, 0], [1, 3], [-1, 0], [0, -1]] as [$s, $l]) {
    chk("splitting at {$s}/{$l} is refused", (importItemSplit($db, $a, 2, $s, $l, $uid)['body']['reason'] ?? '') === 'bad_split' && $items() === $before);
}
$r = importItemSplit($db, $a, 2, 1, 0, $uid);
[$one, $two] = $r['body']['newItemIds'] ?? [0, 0];
chk('split makes two new items', $r['status'] === 200 && $items() === $before + 2, json_encode($r));
$first = $draft($one);
$second = $draft($two);
chk('the first keeps the title, number, names and edits', $first['title'] === 'The Paper Kite' && $first['number'] === 3 && $first['language'] === 'cy'
    && $first['altTitles'] === ['Another Name'] && $first['credits']['writers'][0]['name'] === 'Invented Writer' && $first['tune']['name'] === 'INVENTED'
    && $words($first) === ['the invented kite, mended', 'above the sleepy lane'] && $first['components'][0]['chords'] === ['C', 'G'] && $first['components'][0]['id'] === 5, json_encode($first));
chk('a heading gives the second its title and number', $second['title'] === 'THE LANTERN HYMN' && $second['number'] === 12 && (int)$row($two)['SongNumber'] === 12
    && $words($second) === ['the lantern glows', 'upon the stair', 'it warms the hall', 'and lights us there'] && $second['components'][0]['chords'] === ['D', 'E']
    && !isset($second['credits'], $second['tune']) && !isset($second['altTitles']) && $second['language'] === 'cy', json_encode($second));
$old = $row($a);
chk('the original is kept with its edits, marked replaced', $old['State'] === 'replaced' && str_contains((string)$old['DraftJson'], 'mended')
    && (int)$old['DecidedBy'] === $uid && (int)$old['Version'] === 3);
chk('the machine words are unchanged, and each piece has all of them', [$old['MachineText'], $old['MachineJson']] === $machine
    && [$row($one)['MachineText'], $row($one)['MachineJson']] === $machine && [$row($two)['MachineText'], $row($two)['MachineJson']] === $machine);
chk('they wait, say where they came from, and sit before the next song', $row($one)['State'] === 'waiting' && $row($two)['State'] === 'waiting'
    && (int)$row($one)['FromItemId'] === $a && (int)$row($two)['FromItemId'] === $a && $order($src) === [$one, $two, $b]
    && $row($one)['CheckResult'] !== 'not_checked' && $row($two)['CheckResult'] !== 'not_checked', json_encode($order($src)));
chk('one event and one log line', $count('tblImportItemEvents', "ItemId = {$a} AND Action = 'split' AND ToState = 'replaced'") === 1
    && $count('tblActivityLog', "Action = 'import.item.split' AND EntityId = '{$a}'") === 1);
chk('splitting twice is refused', (importItemSplit($db, $a, 3, 1, 0, $uid)['body']['reason'] ?? '') === 'already_decided');

/* Inside a section, with no heading: the second starts blank. */
$r = importItemSplit($db, $two, 1, 0, 1, $uid);
[$x, $y] = $r['body']['newItemIds'] ?? [0, 0];
chk('a split inside a section cuts the lines and the chords', $words($draft($x)) === ['the lantern glows'] && $draft($x)['components'][0]['chords'] === ['D']
    && $words($draft($y)) === ['upon the stair', 'it warms the hall', 'and lights us there'] && $draft($y)['components'][0]['chords'] === ['E'], json_encode($draft($y)));
chk('with no heading the second is blank and flagged', $draft($y)['title'] === '' && $draft($y)['number'] === null
    && in_array('no_title', $flags($y), true) && $row($y)['State'] === 'waiting', json_encode($draft($y)));
chk('pieces of pieces stay in place', $order($src) === [$one, $x, $y, $b], json_encode($order($src)));

echo "\nheadings\n";
chk('only capitals are plainly a heading', _importPlainHeading('7 THE TIN WHISTLE') === ['title' => 'THE TIN WHISTLE', 'printed' => '7']
    && _importPlainHeading('The Tin Whistle') === null && _importPlainHeading('CHORUS') === null && _importPlainHeading('SING TO THE MORNING,') === null);
chk('the next verse in capitals stays words', _importSecondPiece([['type' => 'verse', 'number' => 2, 'lines' => ['RING OUT THE BELLS', 'ring']]], 'und', true, 1)['draft']['title'] === '');

echo "\na later reading\n";
$k = $source('invented-reread');
[$p] = $read($k, [['The Paper Kite', '1', 1, array_merge($kite, $boat)]]);
$r = importItemSplit($db, $p, 1, 1, 0, $uid);
$pieces = $r['body']['newItemIds'] ?? [0, 0];
/* Even a piece that looked untouched must not be retired: it came from a person. */
$db->query("UPDATE tblImportItems SET DraftJson = NULL, Version = 1, MachineJson = JSON_OBJECT('sections', JSON_EXTRACT(DraftJson, '$.components')) WHERE Id = {$pieces[0]}");
$read($k, [['The Paper Kite', '1', 1, $kite]]);
chk('a second reading retires neither new piece', $row($pieces[0])['State'] === 'waiting' && $row($pieces[1])['State'] === 'waiting'
    && !in_array('not_read_again', array_merge($flags($pieces[0]), $flags($pieces[1])), true));

echo "\njoin\n";
$j = $source('invented-join');
[$c, $d, $e] = $read($j, [['The Paper Kite', '1', 1, $kite], ['and then the rain came down', '2', 2, ['upon the garden wall', 'and every little puddle', 'was singing to us all']],
    ['The Kettle', '20', 3, ['1. the kettle sings', 'a silver tune', 'beside the fire', 'all afternoon']]]);
chk('songs that are not next to each other are not joined', (importItemJoin($db, $c, 1, $e, 1, $uid)['body']['reason'] ?? '') === 'not_neighbours');
chk('nor a song with itself, nor one from another book', (importItemJoin($db, $c, 1, $c, 1, $uid)['body']['reason'] ?? '') === 'not_neighbours'
    && (importItemJoin($db, $c, 1, $b, 1, $uid)['body']['reason'] ?? '') === 'not_neighbours');
$before = $items();
$r = importItemJoin($db, $c, 1, $d, 9, $uid);
chk('both versions are checked', ($r['body']['reason'] ?? '') === 'changed_elsewhere' && $r['body']['itemId'] === $d
    && (importItemJoin($db, $c, 9, $d, 1, $uid)['body']['reason'] ?? '') === 'changed_elsewhere' && $items() === $before);
importCheckRecord($db, $j, 'withdrawn', ['reason' => 'wrong book'], $uid);
chk('with the book check taken back nothing is joined or split', (importItemJoin($db, $c, 1, $d, 1, $uid)['body']['reason'] ?? '') === 'not_checked'
    && (importItemSplit($db, $c, 1, 0, 1, $uid)['body']['reason'] ?? '') === 'not_checked' && $items() === $before);
importCheckRecord($db, $j, 'checked', ['ticked' => true], $uid);
importItemSetAside($db, $c, 1, $uid);
$db->query("UPDATE tblImportItems SET State = 'rejected' WHERE Id = {$d}");
chk('a decided item is not joined', (importItemJoin($db, $c, 2, $d, 1, $uid)['body']['reason'] ?? '') === 'already_decided' && $items() === $before);
$db->query("UPDATE tblImportItems SET State = 'waiting' WHERE Id = {$d}");
$r = importItemJoin($db, $d, 1, $c, 2, $uid); /* given the other way round */
$new = (int)($r['body']['itemId'] ?? 0);
$got = $draft($new);
chk('the earlier title and number win, whichever id is given first', $r['status'] === 200 && $got['title'] === 'The Paper Kite' && $got['number'] === 1, json_encode($r));
chk('a later "title" that was a line is listed, not guessed back into the words', $words($got) === ['the invented kite is rising', 'above the sleepy lane', 'and over every window',
    'it dances home again', 'upon the garden wall', 'and every little puddle', 'was singing to us all']
    && json_decode((string)$row($new)['MachineJson'], true)['leftOut'] === ['and then the rain came down'] && in_array('left_out', $flags($new), true), json_encode($words($got)));
chk('different numbers are flagged, also after an edit', in_array('number_differs', $flags($new), true)
    && importItemEdit($db, $new, 1, $got, $uid)['status'] === 200 && in_array('number_differs', $flags($new), true), json_encode($flags($new)));
chk('both originals are kept, the machine words together', $row($c)['State'] === 'replaced' && $row($d)['State'] === 'replaced'
    && $row($new)['MachineText'] === $row($c)['MachineText'] . "\n" . $row($d)['MachineText'] && (int)$row($new)['FromItemId'] === $c
    && (int)$row($new)['PageStart'] === 1 && (int)$row($new)['PageEnd'] === 2 && $order($j) === [$new, $e]);
chk('each original has one event; one log line', $count('tblImportItemEvents', "ItemId IN ({$c}, {$d}) AND Action = 'joined'") === 2
    && $count('tblActivityLog', "Action = 'import.item.join'") === 1);
$read($j, [['The Paper Kite', '1', 1, $kite]]);
chk('a second reading leaves the joined piece alone', $row($new)['State'] === 'waiting');

/* A heading that is not a line is listed; names are kept from both. */
$m = $source('invented-names');
[$f, $g] = $read($m, [['The Paper Kite', '1', 1, $kite], ['A Running Head', null, 1, ['upon the garden wall', 'and every puddle']]]);
importItemEdit($db, $g, 1, ['title' => 'A Running Head', 'components' => [['type' => 'verse', 'lines' => ['upon the garden wall', 'and every puddle']]],
    'credits' => ['composers' => [['name' => 'Invented Composer', 'confirmed' => true]]], 'tune' => ['name' => 'INVENTED', 'confirmed' => true]], $uid);
$new = (int)(importItemJoin($db, $f, 1, $g, 2, $uid)['body']['itemId'] ?? 0);
$got = $draft($new);
chk('a later heading that is not a line is listed as left out', in_array('A Running Head', json_decode((string)$row($new)['MachineJson'], true)['leftOut'], true)
    && !in_array('A Running Head', $words($got), true) && in_array('left_out', $flags($new), true), json_encode([$got, $flags($new)]));
chk('names from the later piece are kept', ($got['credits']['composers'][0]['name'] ?? '') === 'Invented Composer' && ($got['tune']['name'] ?? '') === 'INVENTED');

/* Splitting and joining again gives the machine words once, not twice. */
$s = $source('invented-round');
[$h] = $read($s, [['The Paper Kite', '1', 1, array_merge($kite, $boat)]]);
[$h1, $h2] = importItemSplit($db, $h, 1, 1, 0, $uid)['body']['newItemIds'];
$new = (int)importItemJoin($db, $h1, 1, $h2, 1, $uid)['body']['itemId'];
chk('a split undone by joining has the same words and machine text', $row($new)['MachineText'] === $row($h)['MachineText']
    && $words($draft($new)) === $words(['components' => json_decode((string)$row($h)['MachineJson'], true)['sections']]));

echo "\nfrom the check of 63ce2b6f\n";
$song = static fn(string $title, array $lines, ?string $number = null): array => [$title, $number, 1, $lines];
/* Read the pieces as one new book, join the two, and give back [draft, item id]. */
$joinPair = static function (string $key, array $early, array $late, ?callable $before = null) use (&$db, $source, $read, $draft, $uid, $row): array {
    [$x, $y] = $read($source($key), [$early, $late]);
    if ($before !== null) { $before($x, $y); }
    $r = importItemJoin($db, $x, (int)$row($x)['Version'], $y, (int)$row($y)['Version'], $uid);
    $id = (int)($r['body']['itemId'] ?? 0);
    return [$id ? $draft($id) : ['components' => []], $id];
};
$leftOut = static fn(int $id): array => json_decode((string)$row($id)['MachineJson'], true)['leftOut'] ?? [];
$wall = ['upon the garden wall', 'and every little puddle', 'was singing to us all'];
$rain = 'and then the rain came down';

foreach ([
    'the same title as the earlier song' => [$rain, $wall],
    'a title no line has' => ['The Paper Kite', $wall],
    'a title that is the first line' => [$rain, ["{$rain},", 'upon the wall', 'was singing']],
    'a title that is a line further down' => [$rain, ['upon the garden wall', $rain, 'was singing']],
] as $label => [$title, $lines]) {
    [$got, $id] = $joinPair('invented-title-' . md5($label), $song($label === 'the same title as the earlier song' ? $rain : 'The Paper Kite', $kite), $song($title, $lines));
    chk("{$label} is listed", in_array($title, $leftOut($id), true) && in_array('left_out', $flags($id), true), json_encode($leftOut($id)));
}

[$got] = $joinPair('invented-head-chorus', $song('The Paper Kite', $kite), $song('The Kettle', ['Chorus', 'upon the garden wall', 'and every puddle']));
chk('a chorus in the later piece stays a chorus', in_array('chorus', array_column($got['components'], 'type'), true), json_encode($got['components']));

/* A heading taken by a split comes back on joining. */
$hs = $source('invented-heading-back');
[$h] = $read($hs, [$song('The Paper Kite', array_merge($kite, ['12 THE LANTERN HYMN', 'the lantern glows', 'upon the stair']))]);
$comps = [['type' => 'verse', 'number' => 1, 'lines' => ['the invented kite is rising', 'above the lane']],
    ['type' => 'verse', 'number' => 0, 'lines' => ['12 THE LANTERN HYMN', 'the lantern glows', 'upon the stair']]];
importItemEdit($db, $h, 1, ['title' => 'The Paper Kite', 'components' => $comps], $uid);
[$h1, $h2] = importItemSplit($db, $h, 2, 1, 0, $uid)['body']['newItemIds'];
chk('a split that took a heading asks a person to look', in_array('sections_unsure', $flags($h2), true) && $row($h2)['CheckResult'] === 'look', json_encode($flags($h2)));
importItemEdit($db, $h2, 1, $draft($h2), $uid);
chk('and still does after an edit', in_array('sections_unsure', $flags($h2), true), json_encode($flags($h2)));
$id = (int)importItemJoin($db, $h1, 1, $h2, 2, $uid)['body']['itemId'];
$put = array_values(array_filter($draft($id)['components'], static fn(array $c): bool => in_array('12 THE LANTERN HYMN', $c['lines'], true)));
chk('a line put back is its own section, never in a chorus', ($put[0]['type'] ?? '') === 'verse' && ($put[0]['lines'] ?? []) === ['12 THE LANTERN HYMN'], json_encode($draft($id)['components']));
chk('the heading goes back into the words on joining', in_array('12 THE LANTERN HYMN', $words($draft($id)), true)
    && !in_array('THE LANTERN HYMN', $leftOut($id), true), json_encode([$words($draft($id)), $leftOut($id)]));
[$h] = $read($source('invented-heading-verse'), [$song('The Paper Kite', $kite)]);
importItemEdit($db, $h, 1, ['title' => 'The Paper Kite', 'components' => [$comps[0], ['type' => 'verse', 'number' => 12, 'lines' => ['THE LANTERN HYMN', 'the lantern glows', 'upon the stair']]]], $uid);
[$h1, $h2] = importItemSplit($db, $h, 2, 1, 0, $uid)['body']['newItemIds'];
[$h2a, $h2b] = importItemSplit($db, $h2, 1, 0, 1, $uid)['body']['newItemIds'] ?? [0, 0];
$back = (int)($h2a ? importItemJoin($db, $h1, 1, $h2a, 1, $uid)['body']['itemId'] ?? 0 : 0);
chk('also one read as a verse number, after a further split', $back > 0 && in_array('12 THE LANTERN HYMN', $words($draft($back)), true), $back ? json_encode($words($draft($back))) : 'not split');

/* A heading too long to be a title stays words. */
$long = str_repeat('LANTERN ', 80);
[$h] = $read($source('invented-long'), [$song('The Paper Kite', array_merge($kite, [trim($long), 'the lantern glows', 'upon the stair']))]);
importItemEdit($db, $h, 1, ['title' => 'The Paper Kite', 'components' => [$comps[0], ['type' => 'verse', 'lines' => [trim($long), 'the lantern glows']]]], $uid);
try { $r = importItemSplit($db, $h, 2, 1, 0, $uid); } catch (\Throwable $e) { $r = ['status' => 500, 'body' => ['error' => $e->getMessage()]]; }
$h2 = $r['body']['newItemIds'][1] ?? 0;
chk('a very long capitals line is kept as words, not a database error', $r['status'] === 200 && $draft($h2)['title'] === '' && in_array(trim($long), $words($draft($h2)), true), json_encode($r));

/* A later reading of one half is pointed out. */
$rr = $source('invented-half-again');
[$h] = $read($rr, [$song('The Paper Kite', array_merge($kite, $boat))]);
importItemSplit($db, $h, 1, 1, 0, $uid);
[$again] = $read($rr, [$song('A Different Name', $boat)]);
chk('an identical re-read of one piece is pointed out', in_array('looks_repeated', $flags($again), true), json_encode($flags($again)));

/* The computer's match and "not read again". */
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name) VALUES ('INV', 'Invented Book')");
$db->query("INSERT INTO tblSongs (SongId, SongbookAbbr, Title) VALUES ('INV-1', 'INV', 'An Invented Match')");
$mark = static fn(int $id) => $db->query("UPDATE tblImportItems SET MatchSongId = 'INV-1', MatchScore = 0.9, ProposedAction = 'already_there',
    CheckFlags = '[\"not_read_again\",\"matches_existing\"]' WHERE Id = {$id}");
[$h] = $read($source('invented-match'), [$song('The Paper Kite', array_merge($kite, $boat))]);
$mark($h);
[$h1, $h2] = importItemSplit($db, $h, 1, 1, 0, $uid)['body']['newItemIds'];
chk('a split keeps the match on the first piece, for a person to judge', $row($h1)['MatchSongId'] === 'INV-1' && (float)$row($h1)['MatchScore'] === 0.9
    && $row($h1)['ProposedAction'] === 'unsure' && in_array('matches_existing', $flags($h1), true) && $row($h2)['MatchSongId'] === null, json_encode($row($h1)));
chk('and "not read again" on both', in_array('not_read_again', $flags($h1), true) && in_array('not_read_again', $flags($h2), true), json_encode([$flags($h1), $flags($h2)]));
[, $id] = $joinPair('invented-match-join', $song('The Paper Kite', $kite), $song('The Kettle', $boat), static fn(int $x, int $y) => $mark($y));
chk('a join keeps the match and "not read again"', $row($id)['MatchSongId'] === 'INV-1' && in_array('matches_existing', $flags($id), true)
    && in_array('not_read_again', $flags($id), true), json_encode([$row($id)['MatchSongId'], $flags($id)]));

[$got] = $joinPair('invented-null-language', $song('The Paper Kite', $kite), $song('The Kettle', $boat), static function (int $x, int $y) use ($db): void {
    foreach ([[$x, 'cy', ''], [$y, 'en', ', "language": null']] as [$id, $lang, $extra]) {
        $json = '{"title": "T' . $id . '", "language": "' . $lang . '", "components": [{"type": "verse", "lines": ["words ' . $lang . '"]' . $extra . '}]}';
        $db->query("UPDATE tblImportItems SET DraftJson = '{$json}' WHERE Id = {$id}");
    }
});
chk('a section with a blank language still gets the later language', ($got['components'][1]['language'] ?? null) === 'en', json_encode($got['components']));

[, $id] = $joinPair('invented-letter-number', $song('The Paper Kite', $kite, '1'), $song('The Kettle', $boat, '12a'));
chk('a later "12a" that is dropped is flagged', $row($id)['PrintedNumber'] === '1' && in_array('number_differs', $flags($id), true), json_encode($flags($id)));

[$x, $m, $y] = $read($source('invented-between'), [$song('The Paper Kite', $kite), $song('An Advert', $wall), $song('The Kettle', $boat)]);
$db->query("UPDATE tblImportItems SET State = 'accepted' WHERE Id = {$m}");
$view = static fn(int $id): array => importItemView($db, $id)['body'];
chk('the screen offers no join across it', $view($x)['after'] === null && $view($y)['before'] === null && $view($x)['next'] === $m, json_encode($view($x)['after']));
chk('nor any join on a song already dealt with', $view($m)['before'] === null && $view($m)['after'] === null);
chk('an accepted song between two still blocks joining', (importItemJoin($db, $x, 1, $y, 1, $uid)['body']['reason'] ?? '') === 'not_neighbours');
$db->query("UPDATE tblImportItems SET State = 'rejected' WHERE Id = {$m}");
chk('a turned-down piece is skipped: the other half is offered', ($view($x)['after']['itemId'] ?? 0) === $y
    && ($view($y)['before']['itemId'] ?? 0) === $x && $view($x)['next'] === $m, json_encode([$view($x)['after'], $view($y)['before']]));
$r = importItemJoin($db, $x, 1, $y, 1, $uid);
chk('a turned-down one does not', $r['status'] === 200, json_encode($r));

echo "\nbook order with no room\n";
$t = $source('invented-tight');
[$u, $v] = $read($t, [['The Paper Kite', '1', 1, array_merge($kite, $boat)], ['The Kettle', '20', 2, ['1. the kettle sings', 'a silver tune', 'beside the fire', 'all afternoon']]]);
/* Two readings can give the next song the very same place in the book. */
$db->query("UPDATE tblImportItems SET SortOrder = {$row($u)['SortOrder']} WHERE Id = {$v}");
[$u1, $u2] = importItemSplit($db, $u, 1, 1, 0, $uid)['body']['newItemIds'];
chk('the pieces still come before the next song', $order($t) === [$u1, $u2, $v] && (int)$row($v)['Version'] === 1, json_encode($order($t)));
[$z] = $read($t, [['The Tin Whistle', '30', 3, ['1. the tin whistle', 'plays along', 'the whole way', 'down the hill']]]);
$db->query("UPDATE tblImportItems SET SortOrder = {$row($u1)['SortOrder']} WHERE Id IN ({$u2}, {$z})");
chk('(set up: all three share a place)', $order($t) === [$u1, $u2, $z, $v], json_encode($order($t)));
$w = (int)importItemJoin($db, $u1, 1, $u2, 1, $uid)['body']['itemId'];
chk('and so does a joined one', $order($t) === [$w, $z, $v], json_encode($order($t)));

echo "\nall or nothing\n";
$before = [$items(), $row($new)['State']];
$db->query("CREATE TRIGGER stop_it BEFORE INSERT ON tblImportItemEvents FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stop'");
$threw = false;
try { importItemSplit($db, $new, 1, 1, 0, $uid); } catch (\Throwable $e) { $threw = true; }
$db->query('DROP TRIGGER stop_it');
chk('a failure part way leaves nothing', $threw && [$items(), $row($new)['State']] === $before);

importTestDone();
