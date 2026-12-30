<?php

declare(strict_types=1);

/**
 * iHymns — "same words?" and "same music?" (#2441 step 5)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a table of made-up pairs of hymns and what the comparison must say.
 *
 * DETAILED: one row for every evidence line of the plan's score table, the four
 * pairs today's finder misses, the words and music answers, and two promises:
 * the old ihymns_sim_score() is unchanged, and a shared tune alone never makes
 * a suggestion. Pure: no database.
 *
 * Mutation proofs are recorded in the commit that added this file.
 */

require dirname(__DIR__, 2) . '/appWeb/public_html/includes/song_similarity.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

/** A made-up hymn of $n distinct lines, eight words each; $seed changes the words. */
function hymn(string $seed, int $n = 8): array
{
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $w = [];
        for ($j = 0; $j < 8; $j++) { $w[] = $seed . 'w' . $i . 'x' . $j; }
        $out[] = implode(' ', $w);
    }
    return $out;
}
function song(array $over): array
{
    return $over + ['title' => 'Untitled', 'altTitles' => [], 'lines' => [], 'firstLine' => '', 'chorusLine' => '',
        'writers' => [], 'composers' => [], 'tuneId' => null, 'tuneName' => '', 'iswc' => '', 'ccli' => '', 'isrc' => '',
        'translation' => false];
}
function expect(string $label, array $a, array $b, float $score, string $words, ?string $reason = null): void
{
    foreach ([[$a, $b], [$b, $a]] as $i => [$x, $y]) {
        $r = ihymns_sim_compare($x, $y);
        $ok = abs($r['score'] - $score) < 0.0005 && $r['words'] === $words
            && ($reason === null || in_array($reason, $r['reasons'], true));
        chk($label . ($i ? ' (other way round)' : ''), $ok, sprintf('score %.3f words %s reasons: %s', $r['score'], $r['words'], implode(' | ', $r['reasons'])));
    }
}

$full  = hymn('a');
$john  = ['writers' => ['John Newton']];
$amazing = 'Amazing grace how sweet the sound';

echo "Score table\n";
expect('shared CCLI number', song(['title' => 'One', 'ccli' => '123']), song(['title' => 'Two', 'ccli' => '123']), 1.0, 'unknown', 'Same identifier (CCLI)');
expect('same words, repeats and order ignored', song(['title' => 'One', 'lines' => $full]),
    song(['title' => 'Two', 'lines' => array_merge(array_reverse($full), [$full[0]])]), 0.95, 'same', 'Same words');
expect('same first line and a person agrees', song(['title' => 'One', 'firstLine' => $amazing] + $john),
    song(['title' => 'Two', 'firstLine' => $amazing] + $john), 0.90, 'unknown', 'Same writer (John Newton)');
expect('same title, one copy has no lyrics, a person agrees', song(['title' => 'Faith', 'lines' => $full] + $john),
    song(['title' => 'Faith'] + $john), 0.85, 'unknown', 'One copy has no lyrics, so the words could not be compared');
expect('an alternative title counts as the title', song(['title' => 'Faith', 'lines' => $full] + $john),
    song(['title' => 'Trust', 'altTitles' => ['Faith']] + $john), 0.85, 'unknown');
/* Today's formula already gives 0.85 to the same title and first line with no people, above the table's 0.82. */
expect('same first line, no people', song(['title' => 'Blessed Hope', 'firstLine' => $amazing]),
    song(['title' => 'Glad Morning Song', 'firstLine' => $amazing]), 0.82, 'unknown', 'Same first line');
expect('title is the other\'s first line, no people', song(['title' => 'Amazing grace how sweet']),
    song(['title' => 'Zion', 'firstLine' => $amazing]), 0.80, 'unknown', 'This title is that song\'s first line');
$altered = array_merge(array_slice(hymn('b'), 0, 3), array_slice($full, 0, 5));
expect('altered words', song(['title' => 'One', 'lines' => $full]), song(['title' => 'Two', 'lines' => $altered]), 0.80, 'altered', 'Some of the words are the same');
expect('same title and tune only', song(['title' => 'Faith', 'tuneId' => 7, 'tuneName' => 'NEW BRITAIN']),
    song(['title' => 'Faith', 'tuneId' => 7, 'tuneName' => 'NEW BRITAIN']), 0.75, 'unknown', 'Same tune (NEW BRITAIN)');
expect('same title only', song(['title' => 'Faith']), song(['title' => 'Faith']), 0.60, 'unknown', 'Same title');
expect('same title, different words is capped', song(['title' => 'Faith', 'lines' => $full, 'tuneId' => 7] + $john),
    song(['title' => 'Faith', 'lines' => hymn('c'), 'tuneId' => 7] + $john), 0.60, 'different', 'Same title, different words');
expect('an identifier beats the cap', song(['title' => 'Faith', 'lines' => $full, 'iswc' => 'T-1']),
    song(['title' => 'Faith', 'lines' => hymn('c'), 'iswc' => 'T-1']), 1.0, 'different');

echo "The pairs today's finder misses\n";
expect('same title and writer, one copy has no lyrics', song(['title' => 'Amazing Grace', 'lines' => $full, 'firstLine' => $amazing] + $john),
    song(['title' => 'Amazing Grace'] + $john), 0.85, 'unknown');
expect('long form of a title', song(['title' => 'Amazing Grace', 'firstLine' => $amazing] + $john),
    song(['title' => 'Amazing Grace! How Sweet the Sound', 'firstLine' => $amazing] + $john), 0.90, 'unknown');
expect('title against first-line title', song(['title' => 'It Is Well with My Soul', 'firstLine' => 'When peace like a river attendeth my way'] + $john),
    song(['title' => 'When Peace Like a River', 'firstLine' => 'When peace like a river attendeth my way'] + $john), 0.90, 'unknown');
expect('a name written surname first still agrees', song(['title' => 'One', 'firstLine' => $amazing] + $john),
    song(['title' => 'Two', 'firstLine' => $amazing, 'writers' => ['Newton, John']]), 0.90, 'unknown');
chk('a different person does not agree', ihymns_sim_compare(song(['title' => 'One', 'firstLine' => $amazing] + $john),
    song(['title' => 'Two', 'firstLine' => $amazing, 'writers' => ['Fanny Crosby']]))['score'] < 0.80);

echo "Words answer\n";
chk('under 30 words cannot be called different', ihymns_sim_compare(song(['lines' => hymn('a', 2)]), song(['lines' => hymn('b', 2)]))['words'] === 'unknown');
chk('under 30 words a high overlap is not called the same', ihymns_sim_compare(song(['lines' => hymn('a', 2)]), song(['lines' => hymn('a', 3)]))['words'] === 'unknown');
chk('a recorded translation wins', ihymns_sim_compare(song(['lines' => $full, 'translation' => true]), song(['lines' => $full]))['words'] === 'translation');

echo "One song inside a much longer one, and what else supports shared words\n";
$dox = hymn('d', 4);
$long = array_merge(hymn('e', 12), $dox);
$run = static fn(array $a, array $b): array => ihymns_sim_compare(song($a), song($b));
$r = $run(['title' => 'Doxology', 'lines' => $dox], ['title' => 'Morning psalm', 'lines' => $long]);
chk('a doxology inside a long hymn is not the same words, and scores as words alone', $r['words'] === 'altered' && $r['score'] === SONG_SIM_WORDS_ONLY_SCORE, $r['words'] . ' ' . $r['score']);
$r = $run(['title' => 'Doxology', 'lines' => $dox, 'writers' => ['Thomas Ken']], ['title' => 'Morning psalm', 'lines' => $long, 'writers' => ['Thomas Ken']]);
chk('a shared writer does not make that part the same', $r['words'] === 'altered' && $r['score'] === SONG_SIM_WORDS_ONLY_SCORE, $r['words'] . ' ' . $r['score']);
foreach (['title' => ['title' => 'Morning psalm'], 'identifier' => ['ccli' => '9'], 'first line' => ['firstLine' => $amazing]] as $what => $over) {
    $r = $run($over + ['title' => 'Doxology', 'lines' => $dox], $over + ['title' => 'Morning psalm', 'lines' => $long]);
    chk("with the same {$what} it is still the same words", $r['words'] === 'same' && $r['score'] >= 0.95, $r['words'] . ' ' . $r['score']);
}
foreach ([[4, 3], [3, 2], [4, 5]] as [$x, $y]) {
    $r = $run(['title' => 'One', 'lines' => hymn('f', $x * 4)], ['title' => 'Two', 'lines' => hymn('f', $y * 4)]);
    chk("a duplicate of {$x} and {$y} verses is found", $r['words'] === 'same' && $r['score'] >= 0.95, $r['words'] . ' ' . $r['score']);
}
$half = array_merge(array_slice(hymn('g'), 0, 4), array_slice($full, 0, 4));
$only = $run(['title' => 'One', 'lines' => $full], ['title' => 'Two', 'lines' => $half]);
chk('altered words and nothing else: words-only score', $only['words'] === 'altered' && $only['score'] === SONG_SIM_WORDS_ONLY_SCORE, (string)$only['score']);
foreach (['first line' => ['firstLine' => $amazing], 'writer' => ['writers' => ['John Newton']]] as $what => $over) {
    $r = $run($over + ['title' => 'One', 'lines' => $full], $over + ['title' => 'Two', 'lines' => $half]);
    chk("altered words and the same {$what}: scored above words alone", $r['words'] === 'altered' && $r['score'] > SONG_SIM_WORDS_ONLY_SCORE, (string)$r['score']);
}
chk('stand-in names are left out of the authors value', ihymns_sim_author_list(['Traditional', 'John Newton', '', 'Anon']) === 'John Newton');

echo "Placeholder writers and very short words\n";
foreach (['Traditional', 'Trad.', 'Anonymous', 'Anon', 'Unknown', 'Unknown Author', 'Public Domain', 'Traditional Welsh Melody'] as $who) {
    $x = song(['title' => 'One', 'firstLine' => $amazing, 'writers' => [$who], 'composers' => [$who]]);
    $y = song(['title' => 'Two', 'firstLine' => $amazing, 'writers' => [$who], 'composers' => [$who]]);
    chk("{$who} is not a person two songs can share", ihymns_sim_shared_person($x, $y) === null);
    $r = ihymns_sim_compare($x, $y);
    chk("{$who} on both adds nothing: the pair scores as one with no people",
        abs($r['score'] - 0.82) < 0.0005 && preg_grep('/^Same (writer|composer)/', $r['reasons']) === [], sprintf('%.3f %s', $r['score'], implode(' | ', $r['reasons'])));
}
chk('a real name beside a placeholder still counts', ihymns_sim_shared_person(['writers' => ['Traditional', 'John Newton']], ['writers' => ['Anon', 'Newton, John']])['name'] === 'John Newton');
$short = ['Holy holy holy is the Lord', 'Holy is the Lord'];
$r = ihymns_sim_compare(song(['title' => 'One', 'lines' => $short]), song(['title' => 'Two', 'lines' => $short]));
chk('identical words under 30 are not called the same', $r['words'] === 'unknown' && !in_array('Same words', $r['reasons'], true) && $r['score'] < 0.95, $r['words'] . ' ' . $r['score']);

echo "Music answer\n";
$m = static fn($x, $y) => ihymns_sim_compare(song(['tuneId' => $x]), song(['tuneId' => $y]))['music'];
chk('same tune id', $m(3, 3) === 'same');
chk('two different tunes', $m(3, 4) === 'different' && in_array('Different tune', ihymns_sim_compare(song(['tuneId' => 3]), song(['tuneId' => 4]))['reasons'], true));
chk('a missing tune is unknown', $m(3, null) === 'unknown');

echo "Promises\n";
$r = ihymns_sim_compare(song(['title' => 'Abide With Me', 'tuneId' => 9]), song(['title' => 'Rock of Ages', 'tuneId' => 9]));
chk('same tune alone is no suggestion', $r['score'] < 0.60 && $r['confidence'] === 'none', (string)$r['score']);
chk('confidence: high, medium, low', ihymns_sim_compare(song(['lines' => $full]), song(['lines' => $full]))['confidence'] === 'high'
    && ihymns_sim_compare(song(['firstLine' => $amazing, 'title' => 'One']), song(['firstLine' => $amazing, 'title' => 'Two words']))['confidence'] === 'medium'
    && ihymns_sim_compare(song(['title' => 'Faith']), song(['title' => 'Faith']))['confidence'] === 'low');
$old = ihymns_sim_score(['normTitle' => 'faith', 'normFirstLine' => 'x y', 'authors' => 'John Newton'], ['normTitle' => 'faith', 'normFirstLine' => 'x y', 'authors' => 'Newton, John']);
chk('the old scorer is unchanged', abs($old['score'] - 0.85) < 0.0005 && $old['authors'] === 0.0 && $old['signal'] === 'fuzzy');

echo "Why, who and which answer (#2441)\n";
$kinds = [
    ['different', false, true, 0.6, 'differ'], ['different', false, false, 0.99, 'differ'], ['different', true, true, 1.0, 'check'],
    ['translation', false, true, 0.95, 'check'], ['translation', true, false, 1.0, 'check'],
    ['same', false, false, 0.95, 'agree'], ['unknown', true, false, 1.0, 'agree'], ['altered', true, false, 1.0, 'agree'],
    ['altered', false, false, SONG_SIM_WORDS_ONLY_SCORE, 'none'], ['altered', false, false, SONG_SIM_WORDS_SUPPORTED_SCORE, 'agree'],
    ['unknown', false, true, 0.6, 'check'], ['unknown', false, false, 0.80, 'check'], ['unknown', false, false, 0.79, 'none'],
];
foreach ($kinds as [$w, $i, $t, $sc, $want]) {
    $got = ihymns_sim_kind($w, $i, $t, $sc);
    chk("kind {$w}, code " . (int)$i . ", title " . (int)$t . ", {$sc} is {$want}", $got === $want, $got);
}
$kindOf = static function (array $a, array $b): string {
    $r = ihymns_sim_compare($a, $b);
    return ihymns_sim_kind($r['words'], $r['identifier'], $r['sameTitle'], $r['score']);
};
$x = song(['title' => 'Faith', 'lines' => $full, 'tuneId' => 7] + $john);
$y = song(['title' => 'Faith', 'lines' => hymn('c'), 'tuneId' => 7] + $john);
chk('same title, writer and tune, different words: differ', $kindOf($x, $y) === 'differ', $kindOf($x, $y));
$r = ihymns_sim_compare($x, $y);
chk('and it says the title is the same and the words were compared', $r['sameTitle'] === true && $r['identifier'] === false && $r['wordsWhy'] === 'compared');
$r = ihymns_sim_compare($x, song(['title' => 'Faith'] + $john));
chk('a copy without words: check, no_lyrics', $r['wordsWhy'] === 'no_lyrics' && ihymns_sim_kind($r['words'], $r['identifier'], $r['sameTitle'], $r['score']) === 'check', $r['wordsWhy']);
$r = ihymns_sim_compare(song(['title' => 'Faith', 'lines' => hymn('d', 4)]), song(['title' => 'Faith', 'lines' => array_merge(hymn('e', 12), hymn('d', 4))]));
chk('a chorus-only copy: partial', $r['wordsWhy'] === 'partial', $r['wordsWhy']);
chk('few words: too_short', ihymns_sim_compare(song(['lines' => hymn('a', 2)]), song(['lines' => hymn('b', 2)]))['wordsWhy'] === 'too_short');
$between = array_merge(array_slice($full, 0, 2), array_slice(hymn('g'), 0, 6));
$r = ihymns_sim_compare(song(['lines' => $full]), song(['lines' => $between]));
chk('a part overlap too small to call: unclear', $r['words'] === 'unknown' && $r['wordsWhy'] === 'unclear', $r['words'] . ' ' . $r['wordsWhy']);
foreach (['arrangers' => 'arranger', 'translators' => 'translator', 'adaptors' => 'adaptor'] as $list => $role) {
    $plain = ihymns_sim_compare(song(['title' => 'One', 'firstLine' => $amazing]), song(['title' => 'Two', 'firstLine' => $amazing]));
    $r = ihymns_sim_compare(song(['title' => 'One', 'firstLine' => $amazing, $list => ['Ann Example']]), song(['title' => 'Two', 'firstLine' => $amazing, $list => ['Example, Ann']]));
    chk("a shared {$role} adds a reason and no score", in_array("Same {$role} (Ann Example)", $r['reasons'], true)
        && $r['score'] === $plain['score'] && $r['people'] === [['role' => $role, 'name' => 'Ann Example']], implode(' | ', $r['reasons']) . ' ' . $r['score']);
    $r = ihymns_sim_compare(song([$list => ['Traditional']]), song([$list => ['Traditional']]));
    chk("Traditional is never a shared {$role}", $r['people'] === []);
}
$r = ihymns_sim_compare(song(['writers' => ['Ann Example'], 'composers' => ['Ann Example']]), song(['writers' => ['Ann Example'], 'composers' => ['Ann Example']]));
chk('one reason for each shared role', array_column($r['people'], 'role') === ['writer', 'composer'], json_encode($r['people']));
$r = ihymns_sim_compare(song(['writers' => ['Ann Example']]), song(['composers' => ['Ann Example']]));
chk('a writer here who is the composer there is still reported', $r['people'] === [['role' => 'writer', 'name' => 'Ann Example']], json_encode($r['people']));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
