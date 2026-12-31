<?php

declare(strict_types=1);

/**
 * iHymns — the ONE Title Case rule for song titles (#2544, D-226, D-227)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * "the lord is my shepherd" is saved as "The Lord Is My Shepherd". Words the
 * person typed with capitals inside them (LORD, McDonald, XXIII) are left as
 * they are, and small words in the middle ("of", "the") stay small.
 *
 * WHY HERE AND ONLY HERE
 * ----------------------
 * The server converts a title as it saves it and answers with the saved title,
 * so there is no JavaScript, Swift or Kotlin copy (plan
 * docs/plans/title-case-song-titles.md, section 2). Every write of a song,
 * alternative or work title calls songTitleCase(), or song_title_store.php
 * which calls it; tests/php/test-title-case-write-paths.php checks that.
 *
 * LANGUAGES (D-228)
 * -----------------
 * Every language is converted with its own small words. A language with no list
 * gets a capital on every word, and so does a title with no language set
 * ("not known", `und`, or empty): no language is assumed (D-231). German, Turkish and Azerbaijani titles are saved exactly as
 * typed, because capitals (or the letter "i") work differently there. Adding a
 * list is one entry in SONG_TITLE_CASE_SMALL_WORDS. The Spanish, French,
 * Portuguese, Welsh and Swahili lists still need a native reader's check.
 *
 * @see tests/fixtures/title-case.json  the cases
 * @see https://www.php.net/manual/en/function.mb-convert-case.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'media_language.php';

/** The English small words. */
const SONG_TITLE_CASE_ENGLISH_WORDS = ['a', 'an', 'and', 'as', 'at', 'but', 'by', 'for', 'in', 'nor', 'of', 'on', 'or', 'the', 'to'];

/** Words that stay small in the middle of a title, per language (primary subtag). */
const SONG_TITLE_CASE_SMALL_WORDS = [
    'en' => SONG_TITLE_CASE_ENGLISH_WORDS,
    /* No `und` entry on purpose (D-231): with no language set, every word gets a capital. */
    'es' => ['a', 'al', 'con', 'de', 'del', 'e', 'el', 'en', 'la', 'las', 'lo', 'los', 'ni', 'o', 'para', 'por',
             'que', 'sin', 'u', 'un', 'una', 'y'],
    'fr' => ['à', 'au', 'aux', 'avec', 'dans', 'de', 'des', 'du', 'en', 'et', 'la', 'le', 'les', 'ni', 'ou',
             'par', 'pour', 'sans', 'sur', 'un', 'une'],
    'pt' => ['a', 'à', 'ao', 'aos', 'as', 'às', 'com', 'da', 'das', 'de', 'do', 'dos', 'e', 'em', 'na', 'nas',
             'no', 'nos', 'o', 'os', 'ou', 'para', 'pela', 'pelo', 'por', 'sem', 'um', 'uma'],
    'cy' => ['a', 'ac', 'ag', 'am', 'ar', 'at', 'â', 'dan', 'dros', 'er', 'gan', 'heb', 'i', 'mewn', 'na', 'neu',
             'o', 'trwy', 'wrth', 'y', 'yn', 'yr', "a'r", "i'r", "o'r"],
    'sw' => ['au', 'cha', 'katika', 'kama', 'kwa', 'kwenye', 'la', 'mwa', 'na', 'pa', 'vya', 'wa', 'ya', 'za'],
];

/** Languages whose titles are saved exactly as typed (D-228). */
const SONG_TITLE_CASE_AS_TYPED = ['de', 'tr', 'az'];

/** Roman numerals that are far more often words ("MI", "DI"), so never kept in capitals. */
const SONG_TITLE_CASE_NOT_ROMAN = ['CD', 'CI', 'CV', 'DI', 'DIX', 'LI', 'MI', 'MIX'];   // "dix" is French for ten

/** Kept in capitals when a whole title was typed in capitals (Roman numerals are kept too). */
const SONG_TITLE_CASE_ALL_CAPS_KEEP = ['YHWH'];

/** Shortened words that start with an apostrophe and stay small: Afrikaans "'n", Dutch "'t", "'s" and so on. */
const SONG_TITLE_CASE_SHORTENED = [
    'af' => ['n'],
    'nl' => ['k', 'm', 'n', 'r', 's', 't'],
];

/**
 * Is this word one that stays small although it starts a title or a phrase?
 * "'n'" between two apostrophes ("rock 'n' roll") in any language; a leading
 * apostrophe only where the language writes it so (the next word then takes
 * the capital: "'t Is Goed").
 */
function songTitleCaseIsShortened(string $word, ?string $code): bool
{
    if (preg_match('/^[^\p{L}\p{N}]*[\'’](\p{L})([\'’]?)[^\p{L}\p{N}\'’]*$/u', $word, $m) !== 1) { return false; }
    $letter = mb_strtolower($m[1]);
    return ($letter === 'n' && $m[2] !== '') || in_array($letter, SONG_TITLE_CASE_SHORTENED[$code] ?? [], true);
}

/**
 * The small words for one language; an empty list capitalises every word; null
 * means this language is saved as typed.
 *
 * @return list<string>|null
 */
function songTitleCaseSmallWords(string $language): ?array
{
    $group = songTitleCaseLanguage($language);
    if ($group === null || in_array($group, SONG_TITLE_CASE_AS_TYPED, true)) { return null; }
    return SONG_TITLE_CASE_SMALL_WORDS[$group] ?? [];
}

/** The language whose rules apply, or null for a value that is not a language code. */
function songTitleCaseLanguage(string $language): ?string
{
    $group = mediaLanguageGroup($language);
    if ($group === '') {
        /* Nothing given means "not known". Something given that is not a language
           code at all is left as typed: when unsure, change nothing. */
        if (trim($language) !== '') { return null; }
        $group = IHYMNS_LANGUAGE_UNKNOWN;
    }
    /* Old three-letter codes ("deu", "ger", "spa") mean the same as the two-letter
       ones; the shared rules hold the table. Without them, the code stays as it is. */
    if (strlen($group) === 3 && mediaLanguageReady()) {
        $group = mediaLanguageReadExternal($group)['tag'] ?? $group;
    }
    return $group;
}

/**
 * English, or not known. Used for spellings of names only (the "O'Brien" rule in
 * a title typed all in capitals, and the clean-up page's "Not in English"), never
 * for small words: with no language set there are none (D-231).
 */
function songTitleCaseUsesEnglish(?string $group): bool
{
    return in_array($group, ['en', IHYMNS_LANGUAGE_UNKNOWN], true);
}

/**
 * The title to save, given what was typed and the song's language.
 *
 * Running it on its own answer changes nothing.
 */
function songTitleCase(string $title, string $language): string
{
    $small = songTitleCaseSmallWords($language);
    if ($small === null || preg_match('//u', $title) !== 1) {
        return $title;   // left as typed, or text that is not valid UTF-8
    }
    $code    = songTitleCaseLanguage($language);
    $english = songTitleCaseUsesEnglish($code);
    $tidy = trim((string)preg_replace('/[\s\x{00A0}]+/u', ' ', $title));
    if ($tidy === '') { return ''; }

    $hasSmallLetter = preg_match('/\p{Ll}/u', $tidy) === 1;
    $shouted        = !$hasSmallLetter && preg_match('/[\p{Lu}\p{Lt}]/u', $tidy) === 1;

    /* Cut the title into words and the hyphens, dashes and slashes inside them,
       keeping every separator so the title can be put back together. */
    $pieces = preg_split('/( |[-\/\x{2010}-\x{2015}])/u', $tidy, -1, PREG_SPLIT_DELIM_CAPTURE);
    $words  = [];   // indexes of the pieces that hold a letter or digit
    for ($i = 0, $n = count($pieces); $i < $n; $i += 2) {
        if (preg_match('/[\p{L}\p{N}]/u', $pieces[$i]) === 1) { $words[] = $i; }
    }
    if ($words === []) { return $tidy; }

    $core = static fn(string $w): string => (string)preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $w);

    /* All capitals: lower it first, keeping Roman numerals and a few names. */
    $nameAfterApostrophe = [];
    if ($shouted) {
        foreach ($words as $i) {
            $c = $core($pieces[$i]);
            $roman = mb_strlen($c) >= 2 && !in_array($c, SONG_TITLE_CASE_NOT_ROMAN, true)
                && preg_match('/^M{0,3}(CM|CD|D?C{0,3})(XC|XL|L?X{0,3})(IX|IV|V?I{0,3})$/', $c) === 1;
            if ($roman || in_array($c, SONG_TITLE_CASE_ALL_CAPS_KEEP, true)) { continue; }
            /* O'Brien and D'Arcy are names; o'er, o'en and d'ye are not. */
            if ($english && preg_match('/^[OD][\'’]\p{L}{2,}/u', $c) === 1 && preg_match('/^(O[\'’]E[RN]|D[\'’]YE)/u', $c) !== 1) {
                $nameAfterApostrophe[$i] = true;
            }
            $pieces[$i] = mb_strtolower($pieces[$i]);
        }
    }

    /* "On", "In" and "By" typed with a capital stay capital when every main
       word is capitalised too ("Ride On in Majesty"). */
    $mainWordsCapitalised = true;
    foreach ($words as $i) {
        if (in_array(mb_strtolower($core($pieces[$i])), $small, true) || songTitleCaseIsShortened($pieces[$i], $code)) { continue; }
        if (preg_match('/^[^\p{L}\p{N}]*\p{Ll}[^\p{Lu}\p{Lt}]*$/u', $pieces[$i]) === 1) {
            $mainWordsCapitalised = false;
            break;
        }
    }

    $first = $words[0];
    $last  = $words[count($words) - 1];
    foreach ($words as $i) {
        $word = $pieces[$i];
        if (songTitleCaseIsShortened($word, $code)) { $pieces[$i] = mb_strtolower($word); continue; }
        /* A capital after the first letter was meant (LORD, McDonald, uThixo, XXIII). */
        if (preg_match('/^[^\p{L}]*\p{L}.*[\p{Lu}\p{Lt}]/u', $word) === 1) { continue; }
        if (preg_match('/^([^\p{L}\p{N}]*)(\p{L})(.*)$/u', $word, $m) !== 1) { continue; }   // starts with a digit
        [, $lead, $letter, $rest] = $m;

        $lower   = mb_strtolower($core($word));
        $capital = true;
        if (in_array($lower, $small, true)) {
            $before = $pieces[$i - 1] ?? '';
            $after  = $pieces[$i + 1] ?? '';
            /* The nearest earlier text that is not an empty slot or a space. */
            $earlier = '';
            for ($k = $i - 1; $k >= 0 && ($earlier === '' || $earlier === ' '); $k--) { $earlier = $pieces[$k]; }
            $hyphen = static fn(string $s): bool => in_array($s, ['-', "\u{2010}", "\u{2011}"], true);
            $compoundBefore = $hyphen($before) && ($pieces[$i - 2] ?? '') !== '';
            $compoundAfter  = $hyphen($after) && ($pieces[$i + 2] ?? '') !== '';

            $capital = $i === $first || $i === $last
                /* after a sentence or clause mark, a slash or a dash */
                || preg_match('/([.!?:…][\'"”’)\]}»]*|^[-\/\x{2010}-\x{2015}])$/u', $compoundBefore ? '' : $earlier) === 1
                /* the two ends of a hyphenated word ("By-and-By") */
                || ($compoundAfter && !$compoundBefore) || ($compoundBefore && !$compoundAfter)
                /* after an opening bracket or quote */
                || preg_match('/[(\[{"“‘«\']/u', $lead) === 1
                /* a comma follows */
                || preg_match('/,[^\p{L}\p{N}]*$/u', $word) === 1
                /* rule 6 */
                || ($english && $mainWordsCapitalised && in_array($lower, ['on', 'in', 'by'], true)
                    && preg_match('/\p{Lu}/u', $letter) === 1);
        }
        if (preg_match('/^\p{L}(\.\p{L})+$/u', $lower) === 1) { continue; }   // "a.m."

        $word = $lead . ($capital ? mb_convert_case($letter, MB_CASE_TITLE, 'UTF-8') : mb_strtolower($letter)) . $rest;
        if ($code === 'fr' && preg_match('/^([^\p{L}]*)([ld])([\'’])(\p{L})(.*)$/iu', $pieces[$i], $f) === 1) {
            /* "l'Agneau", "d'Amour": the little word is capital only where any
               small word would be, and the word after it takes the capital. */
            $opens = $i === $first || preg_match('/[(\[{"“‘«]/u', $f[1]) === 1;
            $word  = $f[1] . ($opens ? mb_strtoupper($f[2]) : mb_strtolower($f[2])) . $f[3] . mb_strtoupper($f[4]) . $f[5];
        }
        if ($code === 'nl') {
            $word = (string)preg_replace('/^([^\p{L}]*)Ij/u', '$1IJ', $word);
        }
        if (isset($nameAfterApostrophe[$i])) {
            $word = (string)preg_replace_callback(
                '/^([^\p{L}]*\p{L}[\'’])(\p{L})/u',
                static fn(array $x): string => $x[1] . mb_strtoupper($x[2]),
                $word
            );
        }
        $pieces[$i] = $word;
    }

    $result = implode('', $pieces);
    /* Never turn a title that had small letters into one in all capitals
       ("o LORD"): the next save would then read it as shouting. */
    if ($hasSmallLetter && preg_match('/\p{Ll}/u', $result) !== 1) { return $tidy; }
    return $result;
}
