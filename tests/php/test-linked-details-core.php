<?php

declare(strict_types=1);

/**
 * iHymns — the linked details core: field map, planner, compare (#2441, step 9c)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: copying details between songbooks must only tick what is safe, must say
 * what it would change without changing it, and must notice when a song has
 * moved on since it was looked at.
 *
 * DETAILED:
 *   1. The field map (plan 15.6 test 2).
 *   2. The planner as a truth table (plan 15.5, 15.6 test 1), no database.
 *   3. The file writes only the answers table and uses no score (test 3).
 *   4. Compare on a real database (tests 4 and 5). Without IHYMNS_TEST_DSN this
 *      part prints SKIP: NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-linked-details-core.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; echo '  FAIL  ' . $label . ($detail === '' ? '' : " - $detail") . "\n"; return; }
    echo '  PASS  ' . $label . "\n";
}
$is = static function (string $label, mixed $want, mixed $got): void { chk($label, $got === $want, 'got ' . json_encode($got)); };

ini_set('error_log', '/dev/null');
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require $web . '/includes/linked_details.php';

echo "1. the field map\n";
$fields = linkedDetailsFields();
$keys = array_column($fields, 'key');
$is('the details, in screen order', ['writers', 'adaptors', 'translators', 'composers', 'tune', 'arrangers', 'firstPublishedYear',
    'copyright', 'iswc', 'ccli', 'originCity', 'themes', 'altTitles'], $keys);
chk('no key is repeated', count($keys) === count(array_unique($keys)));
chk('none is public domain, lyrics, media, number, title, language or scripture',
    preg_grep('/public|domain|lyric|media|audio|sheet|midi|number$|^title|language|scripture|verified|isrc|key|tempo/i', array_diff($keys, ['ccli'])) === []);
chk('the map can be sent to a browser as it is', json_decode((string)json_encode($fields), true) === $fields);
$writers = array_values(array_unique(array_merge(...array_column($fields, 'writers'))));
$child = 'ini_set("error_log","/dev/null"); $_SERVER["SCRIPT_FILENAME"]="t"; $d=' . var_export($web . '/includes/', true) . ';'
    . 'require_once $d."song_editor_core.php"; require_once $d."song_copyright_holders.php"; require_once $d."song_alt_titles.php";'
    . 'echo json_encode([array_values(array_filter(' . var_export($writers, true) . ', fn($f) => !function_exists($f))), ED2_CREDIT_TABLES]);';
[$absent, $creditTables] = json_decode((string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($child)), true) ?? [['child failed'], []];
$is('every named writer exists with only the shared cores loaded', [], $absent);
foreach ($fields as $f) {
    if ($f['mode'] === 'people') { $is("{$f['key']}: the editor's own credit table", $creditTables[$f['key']] ?? null, $f['credit']); }
}

echo "\n2. the planner\n";
$song = static function (string $id, array $values = [], array $more = []): array {
    $all = [];
    foreach (linkedDetailsFields() as $f) { $all[$f['key']] = linkedDetailsEmpty($f['key']); }
    return $more + ['songId' => $id, 'title' => 'Same Title', 'language' => 'en', 'values' => array_merge($all, $values), 'unavailable' => []];
};
$full = ['writers' => ['John Newton'], 'adaptors' => ['A One'], 'translators' => ['T One'], 'composers' => ['C One'],
    'tune' => ['name' => 'NEW BRITAIN', 'id' => 7], 'arrangers' => ['R One'], 'firstPublishedYear' => 1779,
    'copyright' => ['statement' => 'Public', 'years' => '1779', 'holders' => [['name' => 'H One', 'role' => 'holder', 'publisherId' => 1]]],
    'iswc' => 'T-123.456.789-0', 'ccli' => '22025', 'originCity' => ['name' => 'Olney', 'cityId' => 3],
    'themes' => [['id' => 1, 'name' => 'Grace']], 'altTitles' => [['title' => 'Another Name', 'language' => 'fr']]];
$other = ['writers' => ['Jane Doe'], 'adaptors' => ['A Two'], 'translators' => ['T Two'], 'composers' => ['C Two'],
    'tune' => ['name' => 'OLD', 'id' => 8], 'arrangers' => ['R Two'], 'firstPublishedYear' => 1800,
    'copyright' => ['statement' => 'Mine', 'years' => '1800', 'holders' => [['name' => 'H Two', 'role' => 'holder', 'publisherId' => 2]]],
    'iswc' => 'T-999.999.999-9', 'ccli' => '1', 'originCity' => ['name' => 'London', 'cityId' => null],
    'themes' => [['id' => 2, 'name' => 'Praise']], 'altTitles' => [['title' => 'Third Name', 'language' => null]]];
$source = $song('AA-1', $full);
$answers = static fn(string $words, string $music, string $against = 'AA-1'): array
    => ['answers' => ['against' => $against, 'words' => ['answer' => $words], 'music' => ['answer' => $music]]];
$plan = static fn(array $target, ?array $choices = null, ?array $from = null) => linkedDetailsPlan($from ?? $source, [$target], $choices)[$target['songId']] ?? [];

/* The table of plan 15.5: what is offered, what starts ticked and the warning. */
$want = static function (string $key, string $words, string $music, bool $blank): array {
    $sameWords = $words === 'same';
    $sameMusic = $music === 'same';
    $offers = $blank ? ['fill'] : ['replace'];
    if (!$blank && in_array($key, ['writers', 'adaptors', 'translators', 'composers', 'arrangers'], true)) { $offers = ['add', 'replace']; }
    if (in_array($key, ['themes', 'altTitles'], true)) { $offers = ['add']; }
    $tick = $blank; $warn = null;
    switch ($key) {
        case 'writers': case 'adaptors': $tick = $tick && $sameWords; $warn = $sameWords ? null : 'words_may_differ'; break;
        case 'translators': $tick = $tick && $sameWords; break;
        case 'composers':
            if ($music === 'different') { return [[], false, 'different_music']; }
            $tick = $tick && $sameMusic; $warn = $sameMusic ? null : 'other_tune'; break;
        case 'tune': $tick = $tick && $sameMusic; $warn = $blank && $sameMusic ? null : 'other_tune'; break;
        case 'arrangers':
            if ($music === 'different') { return [[], false, 'different_music']; }
            $tick = false; $warn = 'own_arrangement'; break;
        case 'firstPublishedYear': $tick = $tick && $sameWords; break;
        case 'copyright': $tick = false; $warn = 'own_copyright'; break;
        case 'iswc': $tick = $tick && $sameWords && $sameMusic; $warn = $tick ? null : 'exact_combination'; break;
        case 'ccli': $tick = false; $warn = 'number_may_differ'; break;
        case 'originCity': $tick = $tick && $sameWords && $sameMusic; break;
        case 'themes': $tick = $tick && $sameWords; break;
        /* A copy always has its own title, so "has none" is about alternative titles. */
        case 'altTitles': $tick = $tick && $sameWords; break;
    }
    return [$offers, $tick, $warn];
};
foreach ($keys as $key) {
    $wrong = [];
    foreach (['same', 'altered', 'different', 'translation', 'unknown'] as $words) {
        foreach (['same', 'different', 'unknown'] as $music) {
            foreach ([true, false] as $blank) {
                $target = $song('BB-1', $blank ? [] : $other, $answers($words, $music));
                $r = $plan($target)[$key];
                $got = [array_keys($r['offers']), $r['tick'], $r['warningCode']];
                $w = $want($key, $words, $music, $blank);
                $wantAction = $w[1] ? $w[0][0] : 'none';
                if ($got !== $w || $r['action'] !== $wantAction || $r['before'] !== $target['values'][$key]
                    || $r['after'] !== ($wantAction === 'none' ? $r['before'] : $r['offers'][$wantAction])) {
                    $wrong[] = "{$words}/{$music}/" . ($blank ? 'blank' : 'filled') . ' ' . json_encode([$got, $r['action']]);
                }
            }
        }
    }
    chk("{$key}: 30 cases of the table", $wrong === [], implode('; ', array_slice($wrong, 0, 3)));
}

$same = $song('BB-1', [], $answers('same', 'same'));
foreach ($keys as $key) {
    $r = linkedDetailsPlan($song('AA-1'), [$same], null)['BB-1'][$key];
    if ($key === 'altTitles') { continue; }
    if ($r['offers'] !== [] || $r['action'] !== 'none' || $r['warningCode'] !== null) { chk("{$key}: a blank source is never offered", false, json_encode($r)); }
}
chk('a blank source is never offered (every detail)', true);
$r = linkedDetailsPlan($song('AA-1'), [$song('BB-1', $other)], ['BB-1' => ['writers' => 'replace']])['BB-1']['writers'];
$is('...and asking for it is blocked, keeping what is there', ['blocked', 'blank_source', ['Jane Doe']], [$r['action'], $r['warningCode'], $r['after']]);

$identical = $song('BB-1', $full, $answers('same', 'same'));
chk('no difference, nothing offered', array_filter($plan($identical), static fn($r) => $r['offers'] !== [] || $r['action'] !== 'none') === []);

/* Choices. */
$filled = $song('BB-1', $other, $answers('same', 'same'));
$empty = $song('BB-1', [], $answers('same', 'same'));
chk('no tick, no replacement: a filled copy is left alone', array_filter($plan($filled), static fn($r) => $r['action'] !== 'none') === []);
chk('an empty list of choices ticks nothing', array_filter($plan($empty, []), static fn($r) => $r['action'] !== 'none') === []);
$p = $plan($filled, ['BB-1' => ['writers' => 'fill', 'ccli' => 'fill', 'themes' => 'replace', 'tune' => 'replace', 'composers' => 'add', 'nothing' => 'fill', 'iswc' => ['x']]]);
$is('fill on a filled detail is blocked, never turned into replace', ['blocked', 'not_blank', ['Jane Doe']], [$p['writers']['action'], $p['writers']['warningCode'], $p['writers']['after']]);
$is('...the same for a single value', ['blocked', 'not_blank', '1'], [$p['ccli']['action'], $p['ccli']['warningCode'], $p['ccli']['after']]);
$is('replace on an add-only detail is blocked', ['blocked', 'not_offered'], [$p['themes']['action'], $p['themes']['warningCode']]);
$is('replace with a tick', ['replace', ['name' => 'NEW BRITAIN', 'id' => 7]], [$p['tune']['action'], $p['tune']['after']]);
$is('add keeps the copy\'s people first', ['add', ['C Two', 'C One']], [$p['composers']['action'], $p['composers']['after']]);
$is('a detail that does not exist is blocked, not dropped', 'blocked', $p['nothing']['action']);
$is('a choice that is not a word is blocked', 'blocked', $p['iswc']['action']);
$is('a choice for a song that is not a target is blocked', 'blocked', linkedDetailsPlan($source, [$filled], ['ZZ-9' => ['ccli' => 'fill']])['ZZ-9']['ccli']['action']);
chk('the source is never a target', !isset(linkedDetailsPlan($source, [$source], ['AA-1' => []])['AA-1']));

/* Answers for another source are not used. */
$p = $plan($song('BB-1', [], $answers('same', 'same', 'CC-1')));
$is('answers worked out against another song count as not known', [false, false, 'words_may_differ'], [$p['writers']['tick'], $p['tune']['tick'], $p['writers']['warningCode']]);
$is('no answers at all count as not known', false, $plan($song('BB-1'))['writers']['tick']);

/* Languages. */
foreach (['und', ''] as $lang) {
    $r = $plan($song('BB-1', [], ['language' => $lang] + $answers('same', 'same')))['translators'];
    $is("translators, copy language '{$lang}': offered, not ticked, warned", [['fill'], false, 'unknown_language'], [array_keys($r['offers']), $r['tick'], $r['warningCode']]);
}
$r = $plan($empty, null, $song('AA-1', $full, ['language' => 'und']))['translators'];
$is('translators, source language unknown: not ticked', [false, 'unknown_language'], [$r['tick'], $r['warningCode']]);
$r = $plan($song('BB-1', [], ['language' => 'fr'] + $answers('same', 'same')))['translators'];
$is('translators, two languages: not offered', [[], 'other_language'], [array_keys($r['offers']), $r['warningCode']]);
$r = $plan($song('BB-1', [], ['language' => 'en-GB'] + $answers('same', 'same')))['translators'];
$is('translators, en and en-GB: one language', [['fill'], true], [array_keys($r['offers']), $r['tick']]);

/* People. */
$p = $plan($song('BB-1', ['writers' => ['Newton, John']], $answers('same', 'same')));
$is('"Newton, John" is already there', [[], 'none', 'Same person written differently'], [array_keys($p['writers']['offers']), $p['writers']['action'], $p['writers']['note']]);
$is('capitals do not matter', [], array_keys($plan($song('BB-1', ['writers' => ['JOHN NEWTON']]))['writers']['offers']));
$is('a like-looking name is another person', ['add', 'replace'], array_keys($plan($song('BB-1', ['writers' => ['J. Newton']]))['writers']['offers']));
$two = $song('AA-1', ['writers' => ['Zed', 'Amy']]);
$is('the source order is kept when filled', ['Zed', 'Amy'], $plan($empty, null, $two)['writers']['after']);
$r = $plan($song('BB-1', ['writers' => ['Zed', 'Amy', 'Bob']]), ['BB-1' => ['writers' => 'replace']], $two)['writers'];
$is('a copy with one person too many: replace only', [['replace'], ['Zed', 'Amy']], [array_keys($r['offers']), $r['after']]);

/* Year and ISWC. */
$r = $plan($song('BB-1', ['firstPublishedYear' => 1], $answers('same', 'same')))['firstPublishedYear'];
$is('a damaged year counts as filled and is warned about', [['replace'], false, 'odd_year'], [array_keys($r['offers']), $r['tick'], $r['warningCode']]);
foreach ([499, 2101] as $year) {
    $r = $plan($empty, null, $song('AA-1', ['firstPublishedYear' => $year]))['firstPublishedYear'];
    $is("a source year of {$year} is not offered", [[], 'bad_source_year'], [array_keys($r['offers']), $r['warningCode']]);
}
$r = $plan($empty, null, $song('AA-1', ['iswc' => 'ABC']))['iswc'];
$is('an ISWC in the wrong form is not offered', [[], 'bad_source_iswc'], [array_keys($r['offers']), $r['warningCode']]);
$is('an ISWC is copied as stored', 'T1234567890', $plan($empty, null, $song('AA-1', ['iswc' => 'T1234567890']))['iswc']['after']);

/* Copyright and origin city. */
$partly = $song('AA-1', ['copyright' => ['statement' => '', 'years' => '1900', 'holders' => []]]);
$r = $plan($song('BB-1', ['copyright' => $other['copyright']]), ['BB-1' => ['copyright' => 'replace']], $partly)['copyright'];
$is('a blank part of the source leaves that part alone', ['statement' => 'Mine', 'years' => '1900', 'holders' => $other['copyright']['holders']], $r['after']);
$is('...and it fills an empty copy without a tick', [['fill'], false, 'none'], [array_keys($plan($empty, null, $partly)['copyright']['offers']), $plan($empty, null, $partly)['copyright']['tick'], $plan($empty, null, $partly)['copyright']['action']]);
$r = $plan($song('BB-1', ['copyright' => ['statement' => 'Mine', 'years' => '1900', 'holders' => []]]), null, $partly)['copyright'];
$is('nothing to change when the only filled part already matches', [], array_keys($r['offers']));
$r = $plan($song('BB-1', ['originCity' => ['name' => 'London', 'cityId' => 9]]), ['BB-1' => ['originCity' => 'replace']], $song('AA-1', ['originCity' => ['name' => 'Olney', 'cityId' => null]]))['originCity'];
$is('the city name and place id move together', ['name' => 'Olney', 'cityId' => null], $r['after']);
$r = $plan($song('BB-1', [], ['unavailable' => ['copyright' => 'Run the copyright holders card on the database setup page first']] + $answers('same', 'same')), ['BB-1' => ['copyright' => 'fill']])['copyright'];
$is('a missing holders table', [[], 'blocked', 'Run the copyright holders card on the database setup page first'], [array_keys($r['offers']), $r['action'], $r['warning']]);

/* Alternative titles and themes. */
$long = str_repeat('x', 256);
$alt = static fn(string $title, ?string $language = null): array => ['title' => $title, 'language' => $language];
$src = $song('AA-1', ['altTitles' => [$alt('SAME TITLE'), $alt($long), $alt('Kept'), $alt('Had'), $alt('Guardado', 'es')]], ['title' => 'Source Own', 'language' => 'de']);
$r = $plan($song('BB-1', ['altTitles' => [$alt('had')]], $answers('same', 'same')), null, $src)['altTitles'];
$is('the source title is offered; the main title, a held one and a long one are not', ['had', 'Source Own', 'Kept', 'Guardado'], array_column($r['offers']['add'], 'title'));
$is('only the source\'s own title takes its language; each other keeps its own, or none', [null, 'de', null, 'es'], array_column($r['offers']['add'], 'language'));
$is('a copy with an alternative title is offered more, not ticked', false, $r['tick']);
foreach (['und', '', 'not a tag!'] as $lang) {
    $r = $plan($empty, null, $song('AA-1', ['altTitles' => [$alt('Otro', $lang)]], ['title' => 'Source Own', 'language' => $lang]))['altTitles'];
    $is("an unknown language '{$lang}' is not passed on", [$alt('Source Own'), $alt('Otro')], $r['after']);
}
$r = $plan($song('BB-1', [], ['language' => 'not a tag!'] + $answers('same', 'same')))['translators'];
$is('a language that is not a real tag counts as not known', [['fill'], false, 'unknown_language'], [array_keys($r['offers']), $r['tick'], $r['warningCode']]);

/* Cities, tunes, ISWC, repeated names (the check of c8c3dfb2). */
$olney = static fn(string $id, ?int $cityId, string $name = 'Olney'): array => $song($id, ['originCity' => ['name' => $name, 'cityId' => $cityId]]);
foreach (['Olney', 'OLNEY'] as $name) {
    $is("same city '{$name}', only the source lacks the place id: nothing offered", [], $plan($olney('BB-1', 9), null, $olney('AA-1', null, $name))['originCity']['offers']);
}
$is('same city name, another place: offered', ['replace'], array_keys($plan($olney('BB-1', 9), null, $olney('AA-1', 3))['originCity']['offers']));
$is('same city name, only the copy lacks the place id: offered', ['replace'], array_keys($plan($olney('BB-1', null), null, $olney('AA-1', 3))['originCity']['offers']));
$tune = static fn(string $id, int $tuneId): array => $song($id, ['tune' => ['name' => 'OLD', 'id' => $tuneId]]);
$is('same tune name, another tune record: offered', ['replace'], array_keys($plan($tune('BB-1', 8), null, $tune('AA-1', 7))['tune']['offers']));
$r = $plan($tune('BB-1', 0), null, $tune('AA-1', 7))['tune'];
$is('a typed tune name is offered the record, unticked', [['replace'], false, 'Same tune name, not yet linked to the tune record'], [array_keys($r['offers']), $r['tick'], $r['note']]);
$is('the other way round there is nothing to copy', [], $plan($tune('BB-1', 7), null, $tune('AA-1', 0))['tune']['offers']);
$iswc = static fn(string $id, string $value): array => $song($id, ['iswc' => $value]);
$is('one ISWC written two ways is one number', [], $plan($iswc('BB-1', 'T1234567890'), null, $iswc('AA-1', 'T-123.456.789-0'))['iswc']['offers']);
$twice = $song('AA-1', ['writers' => ['John Newton', 'Newton, John', 'JOHN NEWTON', 'Amy']]);
$is('fill copies a repeated name once', ['John Newton', 'Amy'], $plan($empty, null, $twice)['writers']['after']);
$is('...and so does replace', ['John Newton', 'Amy'], $plan($song('BB-1', ['writers' => ['Zed']]), ['BB-1' => ['writers' => 'replace']], $twice)['writers']['after']);
$r = $plan($song('BB-1', ['themes' => [['id' => 2, 'name' => 'Praise']]], $answers('same', 'same')), ['BB-1' => ['themes' => 'add']])['themes'];
$is('themes are added to what is there', [2, 1], array_column($r['after'], 'id'));

/* D-194: only details that bear on copyright warn about a confirmed copy. */
$confirmed = ['BB-1' => ['publicDomain' => ['words' => ['confirmed' => true], 'music' => ['confirmed' => true]]]];
$harmless = ['themes' => ['action' => 'add'], 'altTitles' => ['action' => 'add'], 'originCity' => ['action' => 'fill']];
$is('themes, alternative titles and the origin city raise no warning', [], linkedDetailsPdWarnings($confirmed, ['BB-1' => $harmless]));
$is('...and are not named beside one that does', ['tune'],
    linkedDetailsPdWarnings($confirmed, ['BB-1' => $harmless + ['tune' => ['action' => 'replace']]])[0]['fields'] ?? null);

/* "This difference is correct": one hash of both values. */
$hash = static fn(string $key, array $a, array $b): string => function_exists('linkedDetailsDifferenceHash') ? linkedDetailsDifferenceHash($key, $a, $b) : md5(uniqid('', true));
$one = static fn(array $v, array $more = []): array => array_replace($song('AA-1', $v), $more);
$other = $song('BB-1');
$pairs = [
    'writers' => [['John Newton', 'Amy'], ['amy ', 'JOHN NEWTON'], ['John Newton']],
    'adaptors' => [['Ab', 'Cd'], ['cd', 'ab'], ['Ab', 'Ce']],
    'translators' => [['Ab'], ['AB'], ['Ab', 'Cd']],
    'composers' => [['Ab'], [' ab'], ['Ac']],
    'arrangers' => [['Ab'], ['aB'], ['Ab', 'Cd']],
    'tune' => [['name' => 'New Britain', 'id' => 0], ['name' => ' NEW BRITAIN', 'id' => 0], ['name' => 'New Britain', 'id' => 5]],
    'firstPublishedYear' => [1779, '1779', 1780],
    'copyright' => [['statement' => 'S', 'years' => '1990', 'holders' => [['name' => 'Pub', 'role' => 'holder', 'note' => 'n', 'validFrom' => '1990-01-01']]],
        ['statement' => 'S', 'years' => '1990', 'holders' => [['name' => 'PUB', 'role' => 'holder', 'publisherId' => 9]]],
        ['statement' => 'S', 'years' => '1991', 'holders' => [['name' => 'Pub', 'role' => 'holder']]]],
    'iswc' => ['T-123.456.789-0', 'T1234567890', 'T1234567891'],
    'ccli' => ['42', '42', '43'],
    'originCity' => [['name' => 'Zz', 'cityId' => null], ['name' => 'Zz', 'cityId' => 0], ['name' => 'Zz', 'cityId' => 3]],
    'themes' => [[['id' => 2, 'name' => 'b'], ['id' => 1, 'name' => 'a']], [['id' => 1, 'name' => 'x'], ['id' => 2, 'name' => 'y']], [['id' => 1, 'name' => 'a']]],
    'altTitles' => [[['title' => 'Other', 'language' => 'fr'], ['title' => 'Else', 'language' => null]],
        [['title' => 'ELSE', 'language' => 'de'], ['title' => 'other', 'language' => null]], [['title' => 'Other', 'language' => 'fr']]],
];
$is('every detail that can be copied has a case here', array_column(linkedDetailsFields(), 'key'), array_keys(array_merge(array_flip(array_column(linkedDetailsFields(), 'key')), $pairs)));
foreach (array_column(linkedDetailsFields(), 'key') as $key) {
    [$v, $asWritten, $changed] = $pairs[$key] ?? [null, null, null];
    $a = $one([$key => $v]);
    $h = $hash($key, $a, $other);
    chk("{$key}: the same whichever copy is read first, and however it is written",
        $h === $hash($key, $other, $a) && $h === $hash($key, $one([$key => $asWritten]), $other));
    chk("{$key}: a change on either side changes it",
        $h !== $hash($key, $one([$key => $changed]), $other) && $h !== $hash($key, $a, array_replace($other, ['values' => array_replace($other['values'], [$key => $changed])])));
}
chk('a change of the main title changes the alternative titles', $hash('altTitles', $one([]), $other) !== $hash('altTitles', $one([], ['title' => 'Renamed']), $other));

echo "\n3. writes only answers and accepted differences, uses no score\n";
$strip = static function (string $src): string {
    $code = '';
    foreach (token_get_all($src) as $t) {
        $code .= is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $t[1]) : $t;
    }
    return (string)preg_replace('/([\'"])\s*\.\s*([\'"])/', '', $code);
};
$writes = static function (string $code): array {
    preg_match_all('/\b(?:INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|UPDATE|DELETE\s+FROM|TRUNCATE(?:\s+TABLE)?)\s+[`{]?\$?(\w+)/', $code, $m);
    return array_values(array_unique($m[1]));
};
$src = (string)file_get_contents($web . '/includes/linked_details.php');
$code = $strip($src);
/* Comparing and planning are everything above the apply and undo part. */
$parts = explode('/* ---- apply and undo', $src);
chk('the file has its apply and undo part', count($parts) === 2);
$reading = $strip($parts[0]);
$is('comparing and planning write only what a person marks', ['tblSongLinkAnswers', 'tblSongDetailDifferences'], $writes($reading));
chk('...and call no shared writer', !preg_match('/\b(ed2_\w+|songAltTitleAdd|songAltTitleDelete|songCopyrightHoldersReplace)\s*\(/', $reading));
/* A song is changed only through the shared writers: the one statement here is its changed time. */
$is('the whole file writes its own tables and a song\'s changed time', ['tblSongLinkAnswers', 'tblSongDetailDifferences', 'tblSongs', 'tblSongDetailBatches', 'tblSongDetailBatchItems'], $writes($code));
preg_match_all('/UPDATE `tblSongs` SET [^\'"]*/', $code, $m);
$is('...and nothing else of a song', ['UPDATE `tblSongs` SET `UpdatedAt` = CURRENT_TIMESTAMP WHERE `SongId` = ?'], $m[0]);
chk('no score is used', !preg_match('/ihymns_sim_(compare|words_answer|score|name_score|same_name)\b|tblSongLinkSuggestions/', $code));

echo "\n4. compare on a real database\n";
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
} else {
    $o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
    foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
    define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
    define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2441_core');
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
    $db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
    $db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db->select_db(DB_NAME);
    $db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
    do { if ($res = $db->store_result()) { $res->free(); } } while ($db->more_results() && $db->next_result());
    require_once $web . '/includes/db_mysql.php';
    require_once $web . '/includes/lyric_lines_sync.php';
    $GLOBALS['_mysqliConnection'] = $db;

    $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('AA', 'A', 1, 0), ('BB', 'B', 1, 0), ('CC', 'C', 1, 0)");
    $text = static fn(string $stem): array => array_map(static fn($c) => implode(' ', $c), array_chunk(array_map(static fn($i) => $stem . $i, range(1, 40)), 8));
    $write = static function (string $id, array $lines) use ($db): void {
        lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $lines]]);
    };
    foreach (['AA-1', 'BB-1', 'CC-1', 'AA-9', 'BB-9', 'BB-10'] as $id) {
        [$book, $number] = explode('-', $id);
        $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$number}, 'Title {$id}', '{$book}', 'en')");
        $write($id, $text('word'));
    }
    $db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note, Origin) VALUES (1, 'AA-1', '', 'manual'), (1, 'BB-1', '', 'auto-ccli'), (1, 'CC-1', '', 'manual'),
        (2, 'BB-10', '', 'manual'), (2, 'BB-9', '', 'manual')");
    $db->query("INSERT INTO tblSongWriters (SongId, Name) VALUES ('AA-1', 'Zed Last'), ('AA-1', 'Amy First')");
    $db->query("INSERT INTO tblPublishers (Id, Name, Slug) VALUES (1, 'Pub One', 'pub-one')");
    $db->query("INSERT INTO tblSongCopyrightHolders (SongId, PublisherId, Role, SortOrder) VALUES ('AA-1', 1, 'holder', 0)");
    $db->query("UPDATE tblSongs SET CopyrightHolder = 'Only On The Song' WHERE SongId = 'BB-1'");
    $db->query("INSERT INTO tblSongTags (Id, Name, Slug) VALUES (9001, 'ZzOne', 'zzone'), (9002, 'ZzTwo', 'zztwo')");
    $db->query("INSERT INTO tblSongTagMap (SongId, TagId) VALUES ('AA-1', 9001)");

    $ids = ['AA-1', 'BB-1', 'CC-1'];
    $state = static function () use ($db): string {
        $out = [];
        $counts = [];
        foreach ($db->query('SHOW TABLES')->fetch_all(MYSQLI_NUM) as [$t]) { $counts[$t] = $db->query("SELECT COUNT(*) FROM `{$t}`")->fetch_row()[0]; }
        $out[] = $counts;
        $out[] = $db->query('SELECT SongId, UpdatedAt FROM tblSongs ORDER BY SongId')->fetch_all(MYSQLI_NUM);
        return (string)json_encode($out);
    };
    $before = $state();
    $c = linkedDetailsCompare($db, $ids, 'aa-1');
    chk('a group of three is compared', $c['ok'] && count($c['songs']) === 3 && $c['sourceId'] === 'AA-1', json_encode($c));
    linkedDetailsPlan($c['songs']['AA-1'], array_values($c['songs']), null);
    chk('compare and plan write nothing', $state() === $before);
    $is('people keep their stored order', ['Zed Last', 'Amy First'], $c['songs']['AA-1']['values']['writers']);
    $is('the holder rows are read', 'Pub One', $c['songs']['AA-1']['values']['copyright']['holders'][0]['name']);
    $is('a holder written only on the song counts', ['Only On The Song'], array_column($c['songs']['BB-1']['values']['copyright']['holders'], 'name'));
    $is('the fullest copy is suggested', 'AA-1', $c['suggestedSourceId']);
    $is('identical words are a fact', ['same', 'identical'], [$c['songs']['BB-1']['answers']['words']['answer'], $c['songs']['BB-1']['answers']['words']['from']]);
    $is('a copy linked automatically says so', ['Linked automatically', null], [$c['songs']['BB-1']['note'], $c['songs']['CC-1']['note']]);
    $is('what differs', ['writers', 'copyright', 'themes', 'altTitles'], $c['differences']['CC-1']);
    chk('no lyric lines are sent back', !isset($c['songs']['AA-1']['lines']));
    $plan = linkedDetailsPlan($c['songs']['AA-1'], [$c['songs']['CC-1']], null)['CC-1'];
    $is('the plan from real songs ticks the blank writers', 'fill', $plan['writers']['action']);

    $is('every difference here can be offered', $c['differences']['CC-1'], $c['offerable']['CC-1']);
    $is('a detail that differs because the source is blank is not offerable', [true, false],
        [in_array('copyright', linkedDetailsCompare($db, $ids, 'CC-1')['differences']['AA-1'], true),
         in_array('copyright', linkedDetailsCompare($db, $ids, 'CC-1')['offerable']['AA-1'], true)]);

    /* The holder written on the song, with its publisher id. */
    $db->query("UPDATE tblSongs SET CopyrightHolderId = 1 WHERE SongId = 'BB-1'");
    $is('a song-row holder carries its publisher id', [1], array_column(linkedDetailsCompare($db, $ids)['songs']['BB-1']['values']['copyright']['holders'], 'publisherId'));
    $db->query("UPDATE tblSongs SET CopyrightHolderId = NULL WHERE SongId = 'BB-1'");

    /* Titles the unique key treats as one: only the database knows which. */
    $db->query("INSERT INTO tblSongAlternativeTitles (SongId, Title, SortOrder) VALUES ('AA-1', 'Cafe Zz', 0), ('AA-1', 'Ore Zz', 1), ('AA-1', 'Title BB-1\u{301}', 2), ('BB-1', 'Caf\u{e9} Zz', 0), ('BB-1', '\u{d8}re Zz', 1)");
    $t = linkedDetailsCompare($db, $ids, 'AA-1');
    /* The offer is the whole list afterwards: the copy's own two come first. */
    $add = array_slice(array_column(linkedDetailsPlan($t['songs']['AA-1'], [$t['songs']['BB-1']], null)['BB-1']['altTitles']['offers']['add'], 'title'), 2);
    $is('an accent-only variant of a held title is not offered; a title the database keeps apart is, as is one like the main title', ['Title AA-1', 'Ore Zz', "Title BB-1\u{301}"], $add);
    foreach ($add as $title) {
        $is("the database keeps the offered title {$title}", true, songAltTitleAdd($db, 'BB-1', $title, null, null)['created']);
    }
    $is('...and would have ignored the one left out', false, songAltTitleAdd($db, 'BB-1', 'Cafe Zz', null, null)['created']);
    $db->query("DELETE FROM tblSongAlternativeTitles");

    $db->query("UPDATE tblSongs SET Verified = 1 WHERE SongId = 'CC-1'");
    $is('a fuller copy still beats a Verified one', 'AA-1', linkedDetailsCompare($db, $ids)['suggestedSourceId']);
    $db->query("UPDATE tblSongs SET Verified = 0 WHERE SongId = 'CC-1'");
    $db->query("UPDATE tblSongs SET Verified = 1 WHERE SongId = 'BB-9'");
    $is('equally full: Verified', 'BB-9', linkedDetailsCompare($db, ['BB-10', 'BB-9'])['suggestedSourceId']);
    $db->query("UPDATE tblSongs SET Verified = 0 WHERE SongId = 'BB-9'");
    $is('then the smallest id, by number', 'BB-9', linkedDetailsCompare($db, ['BB-10', 'BB-9'])['suggestedSourceId']);

    foreach ([[['AA-1', 'AA-9'], 409, 'not_linked'], [['AA-9', 'CC-1'], 409, 'not_linked'], [['AA-1', 'BB-9'], 409, 'not_linked'],
              [['AA-1', 'ZZ-404'], 404, 'not_found'], [['AA-1', 'aa-1'], 422, 'bad_request'], [array_map(static fn($i) => "AA-{$i}", range(1, 52)), 422, 'too_many']] as [$set, $status, $reason]) {
        $v = linkedDetailsCompare($db, $set);
        $is('refused ' . $reason . ': ' . implode(' ', array_slice($set, 0, 2)), [$status, $reason], [$v['status'] ?? 0, $v['reason'] ?? '']);
    }
    $v = linkedDetailsCompare($db, $ids, 'BB-9');
    $is('a source outside the set is refused', 'bad_request', $v['reason'] ?? '');

    $print = static fn(string $id = 'CC-1', array $set = ['AA-1', 'BB-1', 'CC-1']): string => linkedDetailsCompare($db, $set, 'AA-1')['songs'][$id]['fingerprint'];
    $is('a fingerprint does not depend on which other copies were read', $print('CC-1'), $print('CC-1', ['AA-1', 'CC-1']));
    $db->query("INSERT INTO tblSongAlternativeTitles (SongId, Title, SortOrder) VALUES ('CC-1', 'Seed', 0)");
    $changes = [
        'a writer'              => "INSERT INTO tblSongWriters (SongId, Name) VALUES ('CC-1', 'New Writer')",
        'the order of writers'  => "UPDATE tblSongWriters SET Name = CASE Name WHEN 'New Writer' THEN 'Other' ELSE Name END WHERE SongId = 'CC-1'",
        'an adaptor'            => "INSERT INTO tblSongAdaptors (SongId, Name) VALUES ('CC-1', 'A')",
        'a translator'          => "INSERT INTO tblSongTranslators (SongId, Name) VALUES ('CC-1', 'T')",
        'a composer'            => "INSERT INTO tblSongComposers (SongId, Name) VALUES ('CC-1', 'C')",
        'an arranger'           => "INSERT INTO tblSongArrangers (SongId, Name) VALUES ('CC-1', 'R')",
        'the tune name'         => "UPDATE tblSongs SET TuneName = 'X' WHERE SongId = 'CC-1'",
        'the first year'        => "UPDATE tblSongs SET FirstPublishedYear = 1800 WHERE SongId = 'CC-1'",
        'the copyright'         => "UPDATE tblSongs SET Copyright = 'c' WHERE SongId = 'CC-1'",
        'the copyright years'   => "UPDATE tblSongs SET CopyrightYears = '1900' WHERE SongId = 'CC-1'",
        'a holder'              => "INSERT INTO tblSongCopyrightHolders (SongId, PublisherId, Role, SortOrder) VALUES ('CC-1', 1, 'holder', 0)",
        'the ISWC'              => "UPDATE tblSongs SET Iswc = 'T1' WHERE SongId = 'CC-1'",
        'the CCLI number'       => "UPDATE tblSongs SET Ccli = '5' WHERE SongId = 'CC-1'",
        'the city'              => "UPDATE tblSongs SET OriginCity = 'Y' WHERE SongId = 'CC-1'",
        'a theme'               => "INSERT INTO tblSongTagMap (SongId, TagId) VALUES ('CC-1', 9002)",
        'an alternative title'  => "UPDATE tblSongAlternativeTitles SET Title = 'Changed' WHERE SongId = 'CC-1'",
        'the title'             => "UPDATE tblSongs SET Title = 'Renamed' WHERE SongId = 'CC-1'",
        'the language'          => "UPDATE tblSongs SET Language = 'fr' WHERE SongId = 'CC-1'",
        'the group'             => "UPDATE tblSongLinks SET GroupId = 5 WHERE GroupId = 1",
        'a translation link'    => "INSERT INTO tblSongTranslations (SourceSongId, TranslatedSongId, TargetLanguage) VALUES ('AA-1', 'CC-1', 'fr')",
    ];
    foreach ($changes as $what => $sql) {
        $old = $print();
        $db->query($sql);
        chk("the fingerprint changes with {$what}", $print() !== $old);
    }
    $old = $print();
    $write('CC-1', $text('other'));
    chk('the fingerprint changes with the lyrics', $print() !== $old);
    $old = $print();
    $l = linkedDetailsLoad($db, ['AA-1', 'CC-1']);
    linkedDetailsSetAnswer($db, 'AA-1', 'CC-1', 'music', 'same', null,
        array_map(static fn(array $s): string => linkedDetailsFingerprint($s, $l['translations'], $l['answers']), $l['songs']));
    chk('the fingerprint changes with an answer', $print() !== $old);
    $db->query('DROP DATABASE `' . DB_NAME . '`');
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
