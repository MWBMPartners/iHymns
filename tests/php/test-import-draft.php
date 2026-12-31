<?php

declare(strict_types=1);

/**
 * iHymns — from machine words to a draft song (#1766 step 3c)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the draft must find the verses and chorus, keep what it takes off, never
 * carry a public-domain mark or an unconfirmed name, and raise the right flags.
 * No database. All words here are invented.
 */

require __DIR__ . '/fixtures/import_db.php';
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/import_draft.php';
require_once $web . '/includes/song_editor_core.php'; /* ED2_CREDIT_TABLES */

$piece = [
    'headingNumber' => '12', 'rawTitle' => 'THE PAPER KITE',
    'bodyLines' => ['12 THE PAPER KITE.', 'A. B. Writer.', 'MEADOW VALE. C. M.', '',
        '1. The paper kite goes up at noon', 'above the sleepy lane', '',
        'Chorus.', 'O pull the string', 'and let it sing', '',
        '2. The evening brings it down again', 'to rest beside the door', '', 'Words by C. Invented, 1999'],
];
$d = importDraftFromMachine($piece);
chk('title, number and unknown language', $d['title'] === 'THE PAPER KITE' && $d['number'] === 12 && $d['language'] === 'und', json_encode($d));
chk('verse, chorus, verse', array_map(static fn($s) => $s['type'] . $s['number'], $d['components']) === ['verse1', 'chorus0', 'verse2'], json_encode($d['components']));
chk('the words are whole and the markers gone', $d['components'][0]['lines'] === ['The paper kite goes up at noon', 'above the sleepy lane']
    && $d['components'][1]['lines'] === ['O pull the string', 'and let it sing']);
chk('credits and tune are hints only', $d['hints']['writers'] === ['A. B. Writer.', 'Words by C. Invented, 1999'] && $d['hints']['tunes'] === ['MEADOW VALE. C. M.'], json_encode($d['hints']));
chk('a clearly marked song is not flagged unsure; its left-out credits are', $d['flags'] === ['left_out']
    && $d['leftOut'] === ['A. B. Writer.', 'MEADOW VALE. C. M.', 'Words by C. Invented, 1999'], json_encode($d));

$plain = importDraftFromMachine(['headingNumber' => null, 'rawTitle' => 'Invented Song',
    'bodyLines' => ['Invented Song', 'a first invented line of words', 'a second invented line', '', 'a third invented line of words']]);
chk('no verse numbers: one verse, flagged', count($plain['components']) === 1 && count($plain['components'][0]['lines']) === 3
    && $plain['flags'] === ['sections_unsure'] && $plain['number'] === null, json_encode($plain));
$first = importDraftFromMachine(['rawTitle' => 'X Song', 'bodyLines' => ['X Song', 'an invented opening with no number', '2. the second one starts here']]);
chk('an unnumbered first verse under a heading becomes verse 1, and is flagged', array_column($first['components'], 'number') === [1, 2] && $first['flags'] === ['sections_unsure']);
$gap = importDraftFromMachine(['rawTitle' => 'Y', 'bodyLines' => ['1. words of one', 'Refrain', 'words of the refrain', '', 'words that lost a number']]);
chk('words after a gap inside a refrain are flagged unsure', $gap['flags'] === ['sections_unsure'] && $gap['components'][1]['type'] === 'refrain');
$a = importDraftFromMachine(['headingNumber' => '123a', 'rawTitle' => 'Z', 'bodyLines' => ['123a', '1. some words']]);
chk('"123a" keeps the printed form and no number', $a['number'] === null && $a['printedNumber'] === '123a' && $a['components'][0]['lines'] === ['some words']);
chk('nothing to read gives no sections', importDraftFromMachine(['bodyLines' => []])['components'] === []);

echo "\nnormalise\n";
chk('the credit roles are the editor\'s', IMPORT_DRAFT_CREDIT_ROLES === array_keys(ED2_CREDIT_TABLES));
$edited = $d;
$edited['Verified'] = 1;
$edited['LyricsPublicDomain'] = 1;
$edited['MusicPublicDomain'] = 1;
$edited['LyricsPdConfirmedAt'] = '2026-01-01';
$edited['snapshot'] = ['song' => ['LyricsPublicDomain' => 1]];
$edited['components'][0] += ['id' => 7, 'Verified' => 1, 'LyricsPdConfirmedBy' => 1];
$edited['credits'] = ['writers' => [['name' => 'Confirmed Person', 'confirmed' => true], ['name' => 'Misread Nme'], ['name' => 'Also No', 'confirmed' => 'yes']]];
$edited['tune'] = ['name' => 'MEADOW VALE'];
$n = importDraftNormalise($edited, 'tst');
$json = json_encode($n);
chk('it passes the shared new-song check', ($n['ok'] ?? false) && $n['songbook'] === 'TST' && $n['number'] === 12, $json);
chk('no public-domain or verified field survives anywhere', !preg_match('/PublicDomain|PdConfirmed|Verified/i', $json), $json);
chk('only the confirmed name is kept', $n['snapshot']['credits'] === ['writers' => [['name' => 'Confirmed Person']]]);
chk('an unconfirmed tune is not saved', !isset($n['snapshot']['song']['TuneName']));
chk('a section keeps its id for corrections', ($n['snapshot']['components'][0]['id'] ?? 0) === 7);
$edited['tune']['confirmed'] = true;
chk('a confirmed tune is', importDraftNormalise($edited, 'TST')['snapshot']['song']['TuneName'] === 'MEADOW VALE');

echo "\nthe automatic check\n";
$good = ['title' => 'Invented', 'number' => 5, 'components' => [['type' => 'verse', 'number' => 1,
    'lines' => ['one invented line', 'two invented lines', 'three invented lines', 'four invented lines']]]];
$run = static fn(array $change, array $near = [], ?array $match = null): array => importItemCheck(array_replace($good, $change), $near, $match);
chk('a tidy song is clean', $run([]) === ['result' => 'clean', 'flags' => []], json_encode($run([])));
$section = static fn(array $lines, int $n = 1) => ['components' => [['type' => 'verse', 'number' => $n, 'lines' => $lines]]];
$other = ['number' => 5, 'titleKey' => 'invented', 'textKey' => 'something else'];
$cases = [
    'no_title'            => $run(['title' => '  ']),
    'no_words'            => $run(['components' => []]),
    'very_short'          => $run($section(['one line'])),
    'very_long'           => $run($section(array_fill(0, 81, 'a line'))),
    'number_missing'      => $run(['number' => null]),
    'number_not_whole'    => $run(['number' => null, 'printedNumber' => '123a']),
    'number_repeated'     => $run([], ['others' => [$other]]),
    'number_out_of_order' => $run([], ['previous' => ['number' => 9]]),
    'verse_gap'           => $run($section(['a', 'b', 'c', 'd'], 3)),
    'odd_characters'      => $run($section(['a', 'b ~^ c', 'c', 'd'])),
    'many_doubtful_words' => $run(['doubtful' => ['a', 'b', 'c']]),
    'sections_unsure'     => $run(['flags' => ['sections_unsure']]),
    'repeated_line'       => $run(['flags' => ['repeated_line']]),
    'left_out'            => $run(['flags' => ['left_out']]),
    'not_read_again'      => $run(['flags' => ['not_read_again']]),
    'number_differs'      => $run(['flags' => ['number_differs']]),
    'looks_repeated'      => $run([], ['others' => [['textKey' => importDraftTextKey($good)] + $other]]),
    'title_repeated'      => $run([], ['others' => [$other]]),
    'matches_existing'    => $run([], [], ['songId' => 'TST-1']),
    'match_is_partial'    => $run([], [], ['songId' => 'TST-1', 'flags' => ['match_is_partial']]),
    'same_title_different_words' => $run([], [], ['songId' => 'TST-1', 'flags' => ['same_title_different_words']]),
    'match_has_no_words'  => $run([], [], ['songId' => 'TST-1', 'flags' => ['match_has_no_words']]),
    'match_title_differs' => $run([], [], ['songId' => 'TST-1', 'flags' => ['match_title_differs']]),
];
$same = $run([], ['others' => [['number' => 1, 'textKey' => importDraftTextKey($good), 'titleKey' => 'invented']]]);
chk('the same words are a repeat, not only a repeated title', $same['flags'] === ['looks_repeated'], json_encode($same));
chk('the same title with other words is only a repeated title', !in_array('looks_repeated', $cases['title_repeated']['flags'], true));
chk('there is a case for every flag', array_keys($cases) === IMPORT_CHECK_FLAGS);
foreach ($cases as $flag => $got) {
    chk("flag {$flag}", $got['result'] === 'look' && in_array($flag, $got['flags'], true), json_encode($got));
}

echo "\nno sung line is lost from the top of a piece\n";
$words = static fn(array $d): array => array_merge([], ...array_column($d['components'], 'lines'));
$of = static fn(?string $n, string $title, array $lines): array => importDraftFromMachine(['headingNumber' => $n, 'rawTitle' => $title, 'bodyLines' => $lines]);
$rise = 'The paper kite is rising high';
$d = $of('101', 'THE PAPER KITE IS RISING HIGH', ['101 THE PAPER KITE IS RISING HIGH', "1. {$rise},", 'above the sleepy lane']);
chk('titled by its first line: the verse keeps that line', $words($d) === ["{$rise},", 'above the sleepy lane'], json_encode($d));
$d = $of('1', "1. {$rise},", ["1. {$rise},", 'above the sleepy lane']);
chk('verse 1 of hymn 1 with no title line is kept, and the title has no marker', $words($d) === ["{$rise},", 'above the sleepy lane'] && $d['title'] === $rise, json_encode($d));
$d = $of(null, $rise, [$rise, 'above the sleepy lane']);
chk('untitled: the first line is words', $words($d) === [$rise, 'above the sleepy lane'], json_encode($d));
$d = $of('101', $rise, ['101', '', $rise, 'above the sleepy lane']);
chk('printed number and no title: the first line is words', $words($d) === [$rise, 'above the sleepy lane'], json_encode($d));
$d = $of('101', 'Paper Kite Song', ['101. Paper Kite Song', '1. Paper kite song', 'above the sleepy lane']);
chk('number and title on one line: only that line goes', $words($d) === ['Paper kite song', 'above the sleepy lane'], json_encode($d));
$d = $of(null, 'THE PAPER KITE', ['THE PAPER KITE', 'the paper kite', 'above the sleepy lane']);
chk('a heading is skipped once only', $words($d) === ['the paper kite', 'above the sleepy lane'], json_encode($d));
$d = $of('7', 'Kite', ['7. Kite', '1. Chorus of kites above the lane', 'Chorus of angels in the morning', 'Refrain, my soul, from sorrow', 'Chorus. O pull the string', 'Refrain', 'and let it sing']);
chk('a sung line starting "Chorus" or "Refrain" loses no word', $words($d) === ['Chorus of kites above the lane', 'Chorus of angels in the morning', 'Refrain, my soul, from sorrow', 'O pull the string', 'and let it sing'], json_encode($d));
$d = $of('7', 'Kite', ['7. Kite', 'MEADOW VALE. 8.7.8.7.', '1. we count the kites', 'We count 1, 2, 3 together', 'we march 10 10 10', 'as in 1999 we did']);
chk('a sung line with numbers stays in the words', $words($d) === ['we count the kites', 'We count 1, 2, 3 together', 'we march 10 10 10', 'as in 1999 we did']
    && $d['hints'] === ['writers' => [], 'tunes' => ['MEADOW VALE. 8.7.8.7.']], json_encode($d));


echo "\na verse number is 1 or more\n";
foreach (['0 come and see the kite', '0, come and see the kite', '00 come and see the kite'] as $misread) {
    $d = $of('7', 'Kite', ['7. Kite', "1. {$rise},", $misread, 'above the sleepy lane']);
    chk("\"{$misread}\" stays whole as sung words", $words($d) === ["{$rise},", $misread, 'above the sleepy lane'] && $d['leftOut'] === [], json_encode($d));
}

echo "\nwhat a piece is compared with (#2441)\n";
/* Invented words: each set gives lines no other set shares. */
$verseOf = static function (string $set, int $lines): array {
    $out = [];
    for ($i = 0; $i < $lines; $i++) { $out[] = "{$set}a{$i} {$set}b{$i} {$set}c{$i} {$set}d{$i} {$set}e{$i} {$set}f{$i}"; }
    return $out;
};
$stored = static fn(string $title, array $lines, ?int $number = null): array => ['title' => $title, 'altTitles' => [], 'lines' => $lines,
    'firstLine' => $lines[0] ?? '', 'chorusLine' => '', 'writers' => [], 'composers' => [], 'arrangers' => [], 'adaptors' => [], 'translators' => [],
    'tuneId' => 0, 'tuneName' => '', 'iswc' => '', 'ccli' => '', 'isrc' => '', 'number' => $number];
$piece = static fn(string $title, array $lines, ?int $number = null): array => ['title' => $title, 'number' => $number,
    'components' => [['type' => 'verse', 'number' => 1, 'lines' => $lines]], 'hints' => ['writers' => [], 'tunes' => []]];
$morning = $verseOf('dawn', 8);
$misread = array_merge(array_slice($morning, 0, 5), $verseOf('smudge', 3));
$row = static function (array $draft, array $songs): array {
    $o = importMatchOutcome($draft, $songs);
    return [$o['action'], $o['songId'], $o['flags']];
};
$table = [
    'identical text is already there, whatever its title' => [$piece('Another Name', $morning), ['TST-1' => $stored('Morning Light', $morning)], ['already_there', 'TST-1', []]],
    'the same words are a correction' => [$piece('Morning Light', array_merge($morning, [$morning[0]])), ['TST-1' => $stored('Morning Light', $morning)], ['correction', 'TST-1', []]],
    'altered words with the same title are a correction' => [$piece('Morning Light', $misread), ['TST-1' => $stored('Morning Light', $morning)], ['correction', 'TST-1', []]],
    'altered words with the same number are a correction' => [$piece('Dawn', $misread, 4), ['TST-1' => $stored('Morning Light', $morning, 4)], ['correction', 'TST-1', ['match_title_differs']]],
    'altered words with neither is not decided here' => [$piece('Dawn', $misread, 4), ['TST-1' => $stored('Morning Light', $morning, 5)], [null, null, []]],
    'part of a song is never a correction' => [$piece('Morning Light', array_slice($morning, 0, 6)), ['TST-1' => $stored('Morning Light', array_merge($morning, $verseOf('noon', 16)))], ['unsure', 'TST-1', ['match_is_partial']]],
    'the same title with different words' => [$piece('Morning Light', $verseOf('dusk', 8)), ['TST-1' => $stored('Morning Light', $morning)], ['unsure', 'TST-1', ['same_title_different_words']]],
    'the same title and no words stored' => [$piece('Morning Light', $morning), ['TST-1' => $stored('Morning Light', [])], ['unsure', 'TST-1', ['match_has_no_words']]],
    'the same title and too few words to compare' => [$piece('Morning Light', ['two words']), ['TST-1' => $stored('Morning Light', ['other two'])], ['unsure', 'TST-1', []]],
    'nothing shared' => [$piece('Kettle', $verseOf('dusk', 8)), ['TST-1' => $stored('Morning Light', $morning)], [null, null, []]],
];
foreach ($table as $label => [$draft, $songs, $want]) {
    $got = $row($draft, $songs);
    chk($label, $got === $want, json_encode($got));
}
chk('the misread copy really is "altered", not "same"', ihymns_sim_compare(['title' => 'x', 'lines' => $misread], $stored('y', $morning))['words'] === 'altered');
$two = ['TST-1' => $stored('Morning Light', $verseOf('dusk', 8), 1), 'TST-2' => $stored('Morning Light', $morning, 2)];
$o = importMatchOutcome($piece('Morning Light', array_merge($morning, [$morning[0]])), $two);
chk('of two songs named Morning Light, the one with the matching words is chosen', [$o['action'], $o['songId']] === ['correction', 'TST-2'], json_encode($o));
chk('both are saved for the reviewer, best first', array_column($o['matches'], 'songId') === ['TST-2', 'TST-1'] && array_column($o['matches'], 'words') === ['same', 'different'], json_encode($o['matches']));
$six = [];
for ($i = 1; $i <= 7; $i++) { $six["TST-{$i}"] = $stored('Morning Light', $morning); }
chk('at most five are saved', count(importMatchOutcome($piece('Morning Light', $morning), $six)['matches']) === 5);
$credited = ['writers' => ['Ann Example']] + $stored('Morning Light', $morning);
chk('a credit line the computer read is not compared', importMatchOutcome(['hints' => ['writers' => ['Ann Example']]] + $piece('Morning Light', $morning), ['TST-1' => $credited])['matches'][0]['people'] === []);
chk('a confirmed writer is', importMatchOutcome(['credits' => ['writers' => [['name' => 'Ann Example', 'confirmed' => true]]]] + $piece('Morning Light', $morning), ['TST-1' => $credited])['matches'][0]['people'] === [['role' => 'writer', 'name' => 'Ann Example']]);

importTestDone();
