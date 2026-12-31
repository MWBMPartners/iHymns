<?php

declare(strict_types=1);

/**
 * iHymns — the Title Case rule for song titles (#2544, D-226, D-227)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a table of "what was typed" and "what is saved", checked against the one
 * function that does the changing. The table is in tests/fixtures/title-case.json.
 *
 *   php tests/php/test-song-title-case.php
 */

$root = dirname(__DIR__, 2);
$_SERVER['SCRIPT_FILENAME'] = 'test';
$passed = 0; $failed = 0;
function ok(string $label, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; } else { $failed++; echo "  FAIL  {$label}\n"; }
}

$file = $root . '/appWeb/public_html/includes/song_title_case.php';
if (!is_file($file)) { echo "FAIL  includes/song_title_case.php is missing\n"; exit(1); }
require_once $file;

$cases = json_decode((string)file_get_contents($root . '/tests/fixtures/title-case.json'), true, 8, JSON_THROW_ON_ERROR)['cases'];
ok('the fixture has cases', count($cases) >= 40);
foreach ($cases as [$typed, $language, $saved]) {
    $got = songTitleCase($typed, $language);
    ok(json_encode($typed) . " [{$language}] -> " . json_encode($saved) . ' (got ' . json_encode($got) . ')', $got === $saved);
    ok('twice gives the same: ' . json_encode($typed), songTitleCase($got, $language) === $got);
}
ok('text that is not valid UTF-8 is left alone', songTitleCase("\xff\xfe abc", 'en') === "\xff\xfe abc");

/* The small words are data, one list per language (D-228). */
foreach (['en' => 'the', 'es' => 'de', 'fr' => 'et', 'pt' => 'da', 'cy' => 'yn', 'sw' => 'na'] as $lang => $word) {
    ok("{$lang} has its own small-word list", in_array($word, songTitleCaseSmallWords($lang) ?? [], true));
}
ok('German, Turkish and Azerbaijani are left as typed', songTitleCaseSmallWords('de') === null
    && songTitleCaseSmallWords('tr') === null && songTitleCaseSmallWords('az') === null);
ok('a language with no list capitalises every word', songTitleCaseSmallWords('it') === []);
ok('no language set capitalises every word (D-231)', songTitleCaseSmallWords('') === [] && songTitleCaseSmallWords('und') === []);
ok('"so", "up" and "yet" are not small words', array_intersect(['so', 'up', 'yet'], songTitleCaseSmallWords('en') ?? []) === []);

echo "{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
