<?php

declare(strict_types=1);

/**
 * iHymns — from the words the computer read to a draft song (#1766 step 3c)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: a piece cut from a scanned book is a pile of lines. This file takes the
 * number, title and credit lines off the top, finds the verses and the chorus,
 * and hands back a song in the shape the editor uses. Nothing is lost: the
 * machine words are kept as they were, beside the draft.
 *
 * DETAILED: no database use and no network. Names of writers and tunes read by
 * the computer are only HINTS; they reach the people and tune lists only when a
 * person has confirmed them (rule #43). Nothing here can mark a song public
 * domain or verified (D-017 to D-020): the draft is rebuilt from an allow-list.
 *
 * Plan: docs/plans/book-import-inbox-1766.md section 4.3.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'ia_reconcile.php';    /* the splitters' line tests */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'title_normalize.php'; /* ihymns_normalize_title() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_create.php';     /* songDraftNormalise() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_similarity.php'; /* ihymns_sim_compare() */

/* Limits for the automatic check. It only raises flags; a person decides. */
const IMPORT_CHECK_MIN_LINES      = 4;     /* fewer is very short */
const IMPORT_CHECK_MAX_LINES      = 80;    /* more is very long: probably two songs run together */
const IMPORT_CHECK_MIN_DOUBTFUL   = 3;     /* this many doubtful words, and… */
const IMPORT_CHECK_DOUBTFUL_SHARE = 0.05;  /* …this share of all words */
const IMPORT_CHECK_ODD_RE         = '/[\x{FFFD}|~^\\\\{}<>=*#@_]/u';

const IMPORT_CHECK_FLAGS = ['no_title', 'no_words', 'very_short', 'very_long', 'number_missing', 'number_not_whole',
    'number_repeated', 'number_out_of_order', 'verse_gap', 'odd_characters', 'many_doubtful_words', 'sections_unsure',
    'repeated_line', 'left_out', 'not_read_again', 'number_differs', 'looks_repeated', 'title_repeated', 'matches_existing',
    'match_is_partial', 'same_title_different_words', 'match_has_no_words', 'match_title_differs'];
/* Flags that come from comparing with the book's songs; an edit keeps them. */
const IMPORT_MATCH_FLAGS = ['match_is_partial', 'same_title_different_words', 'match_has_no_words', 'match_title_differs'];
/* Flags raised while reading or storing, which the check passes on. */
const IMPORT_CHECK_CARRIED_FLAGS = ['sections_unsure', 'repeated_line', 'left_out', 'not_read_again', 'number_differs'];

/* The credit lists a draft may carry: the keys of the editor's ED2_CREDIT_TABLES (a test keeps the two equal). */
const IMPORT_DRAFT_CREDIT_ROLES = ['writers', 'composers', 'arrangers', 'adaptors', 'translators', 'artists'];
/* The parts of a section a draft may carry. Anything else is dropped. */
const IMPORT_DRAFT_SECTION_KEYS = ['id', 'type', 'number', 'lines', 'chords', 'notes', 'language', 'languages', 'label'];

/** ELI5: a tidy comparison form of a heading, without its numbers and punctuation. */
function _importDraftFold(string $line): string
{
    return trim((string)preg_replace('/^[\d\s]+|[\d\s]+$/u', '', ihymns_normalize_title($line)));
}

/**
 * ELI5: does the line hold ordinary small-letter words, as singing does? A tune
 * name or a writer's line with numbers in it does not.
 */
function _importDraftIsSung(string $line): bool
{
    preg_match_all('/(?<![\p{L}\'’])\p{Ll}{2,}/u', (string)preg_replace(IA_REC_TUNE_SIGNATURE_RE, ' ', $line), $m);
    return array_diff($m[0], ['with', 'and', 'of', 'the', 'refrain', 'chorus', 'irregular', 'tune', 'meter', 'metre', 'born', 'died', 'circa']) !== [];
}

/** ELI5: is this a tune or metre line? Sung words with numbers in them are not. */
function _importDraftIsTune(string $line): bool
{
    return _iaRecIsTuneLine($line) && !_importDraftIsSung($line);
}

/**
 * ELI5: is this a credit line, such as "A. B. Writer." or "Words by …"? A line
 * with ordinary small-letter words is sung ("Music by the river calls",
 * "O. Lord, we sing"), whatever it starts with.
 */
function _importDraftIsCredit(string $line): bool
{
    preg_match_all('/(?<![\p{L}\'’])\p{Ll}{2,}/u', $line, $small);
    if (array_diff($small[0], ['by', 'and', 'of', 'the', 'from', 'von', 'van', 'de', 'der', 'du', 'la', 'born', 'died', 'circa', 'arr', 'alt', 'tr', 'harm']) !== []) { return false; }
    /* "Words by", "Tune:", "Arr." — never a bare "words …", which may be sung. */
    if (preg_match('/^(words|music|tune|arranged|translated|adapted)\b\s*(:|by\b|and music\b)|^(arr|tr|alt|harm)\.|\b(words|music) by\b/iu', $line) === 1) { return true; }
    if (preg_match('/^\p{Lu}\.\s?(\p{Lu}\.\s?)?\p{Lu}\p{Ll}+/u', $line) === 1) { return true; }
    return preg_match('/\b(1[5-9]\d{2}|20\d{2})\b/', $line) === 1 && count(preg_split('/\s+/u', $line) ?: []) <= 8
        && !_importDraftIsSung($line);
}

/** ELI5: does a verse or chorus start here? @return array{0:string,1:?int,2:string}|null type, number, rest */
function _importDraftMarker(string $line): ?array
{
    /* A verse number is 1 or more: "0 " is a misread "O" and stays in the words. */
    if (preg_match('/^(?!0{1,2}(?!\d))(\d{1,2})\s?[.,)]?(?:\s+(\p{L}.*|["“‘\'].*))?$/u', $line, $m) === 1) {
        return ['verse', (int)$m[1], trim($m[2] ?? '')];
    }
    /* The word alone, or followed by punctuation. "Chorus of angels…" and "Refrain, my soul…" are sung. */
    if (preg_match('/^(chorus|refrain)(?:\s*(?:[.:\x{2013}\x{2014}]|-(?=[\s-]|$))+\s*(.*))?$/iu', $line, $m) === 1) {
        return [mb_strtolower($m[1]), null, trim($m[2] ?? '')];
    }
    return null;
}

/**
 * ELI5: is the line that matches the title a heading of its own, or the first
 * line of the words? A hymn with no title line is named by its first line, and
 * that line must stay. When in doubt it stays.
 *
 * @param list<string> $lines trimmed
 */
function _importDraftIsHeading(array $lines, int $i, ?string $printed): bool
{
    /* "1. The paper kite…" starts a verse unless 1 is this hymn's own number. */
    $marker = _importDraftMarker($lines[$i]);
    if ($marker !== null && ($marker[1] === null || (string)$marker[1] !== $printed)) { return false; }
    $text = (string)preg_replace('/^[\d\s.,)\]#]+/u', '', $lines[$i]);
    if (_iaRecIsAllCaps($text)) { return true; }
    for ($k = $i + 1; $k < count($lines); $k++) {
        if ($lines[$k] === '') { continue; }
        if (_importDraftMarker($lines[$k]) !== null || _importDraftIsTune($lines[$k]) || _importDraftIsCredit($lines[$k])) { return true; }
        break;
    }
    /* "O let us go up to the sea" has no long small word, but is not a title:
       only the little joining words of a title may be small. */
    return _iaRecIsTitleCase($text)
        && preg_match('/(?<![\p{L}\'’])(?!(?:a|an|and|as|at|by|for|from|in|into|is|of|on|or|the|to|with)(?![\p{L}\'’]))\p{Ll}/u', $text) !== 1;
}

/**
 * ELI5: which of the lines that were read are not in the draft's words, title or
 * number? Spaces and hyphens are ignored, so a rejoined word is not "left out".
 *
 * @param list<string> $raw
 * @param list<array{type:string,number:int,lines:list<string>}> $sections
 * @return list<string>
 */
function _importDraftLeftOut(array $raw, string $title, ?string $printed, array $sections): array
{
    $exact = static fn(string $s): string => (string)preg_replace('/[\s\p{Pd}]+/u', '', mb_strtolower($s, 'UTF-8'));
    $bare = static fn(string $s): string => (string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s, 'UTF-8'));
    $have = [];
    $marks = [];
    foreach ($sections as $section) {
        foreach ($section['lines'] as $line) { $k = $exact($line); $have[$k] = ($have[$k] ?? 0) + 1; }
        $mark = $section['type'] === 'verse' ? 'verse' . $section['number'] : $section['type'];
        $marks[$mark] = ($marks[$mark] ?? 0) + 1;
    }
    $t = $bare($title);
    $n = $bare((string)$printed);
    $titleFree = $t !== '';
    $numberFree = $n !== '';

    $out = [];
    foreach ($raw as $line) {
        $line = trim((string)$line);
        $k = $exact($line);
        if ($k === '') { continue; }
        if (($have[$k] ?? 0) > 0) { $have[$k]--; continue; }
        /* The heading, now held as the title and the number. */
        $b = $bare($line);
        $asNumber = (string)preg_replace('/^(hymn|no)(?=\d)/u', '', $b);
        if ($numberFree && $asNumber === $n) { $numberFree = false; continue; }
        if ($titleFree && $b === $t) { $titleFree = false; continue; }
        if ($numberFree && $titleFree && ($b === $n . $t || $b === $t . $n)) { $numberFree = $titleFree = false; continue; }
        /* A verse number or "Chorus", now held as the section. */
        $marker = _importDraftMarker($line);
        if ($marker !== null) {
            $mark = $marker[1] === null ? $marker[0] : 'verse' . $marker[1];
            $rest = $exact($marker[2]);
            if (($marks[$mark] ?? 0) > 0 && ($rest === '' || ($have[$rest] ?? 0) > 0)) {
                $marks[$mark]--;
                if ($rest !== '') { $have[$rest]--; }
                continue;
            }
        }
        $out[] = $line;
    }
    return $out;
}

/**
 * ELI5: one piece in, one draft song out.
 *
 * @param array{rawTitle?:string,headingNumber?:?string,bodyLines?:list<string>,rawLines?:list<string>,repeatedLines?:list<string>} $piece
 *   `rawLines` is everything read for the piece; `bodyLines` may be tidied
 * @return array{title:string,number:?int,printedNumber:?string,language:string,
 *   components:list<array{type:string,number:int,lines:list<string>}>,
 *   hints:array{writers:list<string>,tunes:list<string>},flags:list<string>,leftOut:list<string>}
 */
function importDraftFromMachine(array $piece): array
{
    $printed = trim((string)($piece['headingNumber'] ?? ''));
    $printed = $printed === '' ? null : $printed;
    $number  = $printed !== null && ctype_digit($printed) && (int)$printed > 0 && (int)$printed <= 2147483647 ? (int)$printed : null;
    $title   = trim((string)($piece['rawTitle'] ?? ''));
    $folded  = _importDraftFold($title);

    $lines = array_map(static fn($l): string => trim((string)$l), array_values((array)($piece['bodyLines'] ?? [])));
    $writers = [];
    $tunes = [];

    /* The head: number, title, credit and tune lines before the words begin. */
    $start = 0;
    $headingSeen = false;
    for (; $start < count($lines); $start++) {
        $line = $lines[$start];
        if ($line === '') { continue; }
        $isNumber = preg_match('/^(hymn|no\.?)?\s*#?\s*\d{1,4}\s*[a-z]?\s*[.)\]]?$/iu', $line) === 1
            && ($printed === null || preg_match('/' . preg_quote($printed, '/') . '/i', $line) === 1);
        if ($isNumber) { continue; }
        /* The heading goes once only, and only when it is plainly a heading. */
        if (!$headingSeen && $folded !== '' && _importDraftFold($line) === $folded) {
            if (!_importDraftIsHeading($lines, $start, $printed)) {
                /* The song is named by its first line: the title loses the verse number. */
                if (preg_match('/^1\s?[.,)]\s+(.+)$/u', $title, $m) === 1) { $title = rtrim($m[1], ' ,;:'); }
                break;
            }
            $headingSeen = true;
            continue;
        }
        if (_importDraftMarker($line) !== null) { break; }
        if (_importDraftIsTune($line)) { $tunes[] = $line; continue; }
        if (_importDraftIsCredit($line)) { $writers[] = $line; continue; }
        break;
    }
    $body = array_slice($lines, $start);

    /* The tail: credit and tune lines after the last verse. */
    $tailWriters = [];
    $tailTunes = [];
    while ($body) {
        $line = $body[count($body) - 1];
        if ($line === '') { array_pop($body); continue; }
        if (_importDraftMarker($line) !== null) { break; }
        if (_importDraftIsTune($line)) { array_unshift($tailTunes, array_pop($body)); continue; }
        if (_importDraftIsCredit($line)) { array_unshift($tailWriters, array_pop($body)); continue; }
        break;
    }
    $writers = array_merge($writers, $tailWriters);
    $tunes = array_merge($tunes, $tailTunes);

    $sections = [];
    $current = null;
    $marked = false;
    $unsure = false;
    $blank = false;
    foreach ($body as $line) {
        if ($line === '') { $blank = true; continue; }
        $marker = _importDraftMarker($line);
        if ($marker !== null) {
            $marked = true;
            if ($current !== null) { $sections[] = $current; }
            $current = ['type' => $marker[0], 'number' => $marker[1] ?? 0, 'lines' => $marker[2] === '' ? [] : [$marker[2]]];
        } else {
            /* "Chorus twice through" may be a heading or a sung line: keep it and ask. */
            if (preg_match('/^(chorus|refrain)\b/iu', $line) === 1) { $unsure = true; }
            /* Words after a gap inside a chorus may be the next verse with its number lost. */
            if ($blank && $current !== null && $current['type'] !== 'verse' && $current['lines'] !== []) { $unsure = true; }
            $current ??= ['type' => 'verse', 'number' => 0, 'lines' => []];
            $current['lines'][] = $line;
        }
        $blank = false;
    }
    if ($current !== null) { $sections[] = $current; }
    $sections = array_values(array_filter($sections, static fn(array $s): bool => $s['lines'] !== []));

    if ($sections !== [] && !$marked) { $unsure = true; }
    /* A first verse printed without its number. */
    $numbered = array_values(array_filter(array_column($sections, 'number')));
    if ($marked && $sections !== [] && $sections[0]['type'] === 'verse' && $sections[0]['number'] === 0) {
        if (($numbered[0] ?? 0) === 1) { $unsure = true; } else { $sections[0]['number'] = 1; }
    }
    /* A heading was taken off and the words do not start at a printed "1": the
       "heading" may have been the first line of the song. */
    if ($headingSeen && $sections !== [] && $sections[0]['type'] === 'verse') {
        $first = null;
        foreach ($body as $line) {
            if ($line !== '') { $first = _importDraftMarker($line); break; }
        }
        if (($first[1] ?? null) !== 1) { $unsure = true; }
    }
    $leftOut = _importDraftLeftOut(array_values((array)($piece['rawLines'] ?? $piece['bodyLines'] ?? [])), $title, $printed, $sections);

    return [
        'title' => $title, 'number' => $number, 'printedNumber' => $printed, 'language' => 'und',
        'components' => $sections,
        'hints' => ['writers' => $writers, 'tunes' => $tunes],
        'flags' => array_merge($unsure ? ['sections_unsure'] : [], empty($piece['repeatedLines']) ? [] : ['repeated_line'],
            $leftOut === [] ? [] : ['left_out']),
        'leftOut' => $leftOut,
    ];
}

/**
 * ELI5: turn a (possibly hand-edited) draft into exactly what the shared
 * "new song" check accepts, keeping only allowed parts.
 *
 * @param array<string,mixed> $draft
 * @return array the answer of songDraftNormalise()
 */
function importDraftNormalise(array $draft, string $songbookAbbr): array
{
    $sections = [];
    foreach ((array)($draft['components'] ?? []) as $section) {
        if (!is_array($section)) { continue; }
        $sections[] = array_intersect_key($section, array_flip(IMPORT_DRAFT_SECTION_KEYS));
    }

    /* A name is kept only when a person has confirmed it. */
    $confirmed = static fn($c): ?string => is_array($c) && ($c['confirmed'] ?? false) === true
        && is_string($c['name'] ?? null) && trim($c['name']) !== '' ? trim($c['name']) : null;
    $credits = [];
    foreach (IMPORT_DRAFT_CREDIT_ROLES as $role) {
        foreach ((array)($draft['credits'][$role] ?? []) as $credit) {
            $name = $confirmed($credit);
            if ($name !== null) { $credits[$role][] = ['name' => $name]; }
        }
    }

    $language = is_string($draft['language'] ?? null) && trim($draft['language']) !== '' ? trim($draft['language']) : 'und';
    $song = ['Language' => $language];
    $tune = $confirmed($draft['tune'] ?? null);
    if ($tune !== null) { $song['TuneName'] = $tune; }

    return songDraftNormalise([
        'songbook'  => $songbookAbbr,
        'title'     => $draft['title'] ?? '',
        'number'    => $draft['number'] ?? null,
        'altTitles' => $draft['altTitles'] ?? [],
        'snapshot'  => ['song' => $song, 'credits' => $credits, 'components' => $sections],
    ]);
}

/** ELI5: all the words of a draft as one tidy string, to spot repeats. */
function importDraftTextKey(array $draft): string
{
    $all = [];
    foreach ((array)($draft['components'] ?? []) as $section) {
        foreach ((array)($section['lines'] ?? []) as $line) { $all[] = (string)$line; }
    }
    return ihymns_normalize_title(implode(' ', $all));
}

/**
 * ELI5: the automatic check. It never accepts or refuses anything; it says
 * "please look" and why.
 *
 * @param array $item a draft, plus `flags` from reading it and `doubtful` (words the scan was unsure of, or null)
 * @param array{previous?:?array{number:?int},next?:?array{number:?int},
 *   others?:list<array{number:?int,titleKey:string,textKey:string}>} $neighbours
 * @param array|null $match the existing song this looks like, or null
 * @return array{result:string,flags:list<string>}
 */
function importItemCheck(array $item, array $neighbours, ?array $match): array
{
    $flags = [];
    $titleKey = ihymns_normalize_title((string)($item['title'] ?? ''));
    $textKey  = importDraftTextKey($item);
    $lineCount = 0;
    $odd = preg_match(IMPORT_CHECK_ODD_RE, (string)($item['title'] ?? '')) === 1;
    $verses = [];
    foreach ((array)($item['components'] ?? []) as $section) {
        foreach ((array)($section['lines'] ?? []) as $line) {
            if (trim((string)$line) === '') { continue; }
            $lineCount++;
            $odd = $odd || preg_match(IMPORT_CHECK_ODD_RE, (string)$line) === 1;
        }
        if (($section['type'] ?? '') === 'verse' && (int)($section['number'] ?? 0) > 0) { $verses[] = (int)$section['number']; }
    }

    if ($titleKey === '') { $flags[] = 'no_title'; }
    if ($lineCount === 0) { $flags[] = 'no_words'; }
    elseif ($lineCount < IMPORT_CHECK_MIN_LINES) { $flags[] = 'very_short'; }
    elseif ($lineCount > IMPORT_CHECK_MAX_LINES) { $flags[] = 'very_long'; }

    $number = $item['number'] ?? null;
    $printed = (string)($item['printedNumber'] ?? '');
    if ($number === null) {
        $flags[] = $printed !== '' && !ctype_digit($printed) ? 'number_not_whole' : 'number_missing';
    } else {
        $previous = $neighbours['previous']['number'] ?? null;
        $next = $neighbours['next']['number'] ?? null;
        if (($previous !== null && $number < $previous) || ($next !== null && $number > $next)) { $flags[] = 'number_out_of_order'; }
    }
    foreach ($neighbours['others'] ?? [] as $other) {
        if ($number !== null && ($other['number'] ?? null) === $number) { $flags[] = 'number_repeated'; }
        /* The same words are a repeat; the same title alone only a question (D-188). */
        if ($textKey !== '' && ($other['textKey'] ?? '') === $textKey) { $flags[] = 'looks_repeated'; }
        elseif ($titleKey !== '' && ($other['titleKey'] ?? '') === $titleKey) { $flags[] = 'title_repeated'; }
    }
    if ($verses !== [] && $verses !== range(1, count($verses))) { $flags[] = 'verse_gap'; }
    if ($odd) { $flags[] = 'odd_characters'; }
    $doubtful = count((array)($item['doubtful'] ?? []));
    $words = $textKey === '' ? 0 : count(explode(' ', $textKey));
    if ($doubtful >= IMPORT_CHECK_MIN_DOUBTFUL && $doubtful >= $words * IMPORT_CHECK_DOUBTFUL_SHARE) { $flags[] = 'many_doubtful_words'; }
    array_push($flags, ...array_values(array_intersect(IMPORT_CHECK_CARRIED_FLAGS, (array)($item['flags'] ?? []))));
    if ($match !== null) {
        $flags[] = 'matches_existing';
        array_push($flags, ...array_values(array_intersect(IMPORT_MATCH_FLAGS, (array)($match['flags'] ?? []))));
    }

    $flags = array_values(array_unique($flags));
    return ['result' => $flags === [] ? 'clean' : 'look', 'flags' => $flags];
}

/**
 * ELI5: does this piece look like a song the book already has? The words decide,
 * never the title on its own (D-188). Only a suggestion; a person decides.
 *
 * DETAILED: the table in docs/plans/title-and-words-matching-2441.md section 3.
 * A stored song is chosen in this order: identical text, the same words,
 * altered words (with the same title or number), only part of the other, same
 * title and no words stored, same title and words not comparable, same title
 * and different words; then the same number; then the song id. "Different
 * words" is never `new_song`, because a bad scan can look like another hymn.
 * Writers and a tune name are passed on only when a person has confirmed them:
 * the lines the computer read are hints.
 *
 * @param array<string,mixed> $draft a draft as importDraftFromMachine() gives it
 * @param array<string,array> $existingSongs song id => the songMatchLoad() shape, plus `number`
 * @return array{action:?string,songId:?string,score:?float,flags:list<string>,
 *               matches:list<array{songId:string,words:string,why:string,people:list<array{role:string,name:string}>}>}
 *   `action` is null when no stored song matches by title, first line or words.
 */
function importMatchOutcome(array $draft, array $existingSongs): array
{
    $confirmed = static fn($c): ?string => is_array($c) && ($c['confirmed'] ?? false) === true
        && is_string($c['name'] ?? null) && trim($c['name']) !== '' ? trim($c['name']) : null;
    $mine = ['title' => (string)($draft['title'] ?? ''), 'lines' => [], 'firstLine' => '', 'chorusLine' => '',
        'tuneName' => (string)$confirmed($draft['tune'] ?? null)];
    foreach ((array)($draft['components'] ?? []) as $section) {
        $lines = array_values(array_filter(array_map(static fn($l): string => trim((string)$l), (array)($section['lines'] ?? [])),
            static fn(string $l): bool => $l !== ''));
        if ($lines === []) { continue; }
        if ($mine['firstLine'] === '') { $mine['firstLine'] = $lines[0]; }
        if ($mine['chorusLine'] === '' && in_array($section['type'] ?? '', ['chorus', 'refrain'], true)) { $mine['chorusLine'] = $lines[0]; }
        array_push($mine['lines'], ...$lines);
    }
    foreach (IMPORT_DRAFT_CREDIT_ROLES as $role) {
        $mine[$role] = array_values(array_filter(array_map($confirmed, (array)($draft['credits'][$role] ?? []))));
    }
    $textKey = importDraftTextKey($draft);
    $number = $draft['number'] ?? null;

    $compared = [];
    foreach ($existingSongs as $songId => $song) {
        $songId = (string)$songId;
        $cmp = ihymns_sim_compare($mine, $song);
        $sameNumber = $number !== null && ($song['number'] ?? null) !== null && (int)$song['number'] === (int)$number;
        $rank = match (true) {
            $textKey !== '' && importDraftTextKey(['components' => [['lines' => $song['lines'] ?? []]]]) === $textKey => 0,
            $cmp['wordsWhy'] === 'partial' => 3,
            $cmp['words'] === 'same' => 1,
            $cmp['words'] === 'altered' && ($cmp['sameTitle'] || $sameNumber) => 2,
            !$cmp['sameTitle'] => 9,
            ($song['lines'] ?? []) === [] => 4,
            $cmp['words'] === 'different' => 6,
            default => 5,
        };
        $compared[] = ['rank' => $rank, 'other' => $sameNumber ? 0 : 1, 'songId' => $songId, 'cmp' => $cmp];
    }
    usort($compared, static fn(array $a, array $b): int => [$a['rank'], $a['other'], $a['songId']] <=> [$b['rank'], $b['other'], $b['songId']]);

    $matches = array_map(static fn(array $c): array => ['songId' => $c['songId'], 'words' => $c['cmp']['words'],
        'why' => $c['cmp']['wordsWhy'], 'people' => $c['cmp']['people']], array_slice($compared, 0, 5));
    $best = $compared[0] ?? null;
    if ($best === null || $best['rank'] === 9) {
        return ['action' => null, 'songId' => null, 'score' => null, 'flags' => [], 'matches' => $matches];
    }
    [$action, $flags] = match ($best['rank']) {
        0 => ['already_there', []],
        1, 2 => ['correction', $best['cmp']['sameTitle'] ? [] : ['match_title_differs']],
        3 => ['unsure', ['match_is_partial']],
        4 => ['unsure', ['match_has_no_words']],
        5 => ['unsure', []],
        6 => ['unsure', ['same_title_different_words']],
    };
    return ['action' => $action, 'songId' => $best['songId'], 'score' => $best['rank'] === 0 ? 1.0 : round((float)$best['cmp']['score'], 3),
        'flags' => $flags, 'matches' => $matches];
}
