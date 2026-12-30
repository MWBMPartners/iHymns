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

/* Limits for the automatic check. It only raises flags; a person decides. */
const IMPORT_CHECK_MIN_LINES      = 4;     /* fewer is very short */
const IMPORT_CHECK_MAX_LINES      = 80;    /* more is very long: probably two songs run together */
const IMPORT_CHECK_MIN_DOUBTFUL   = 3;     /* this many doubtful words, and… */
const IMPORT_CHECK_DOUBTFUL_SHARE = 0.05;  /* …this share of all words */
const IMPORT_CHECK_ODD_RE         = '/[\x{FFFD}|~^\\\\{}<>=*#@_]/u';

const IMPORT_CHECK_FLAGS = ['no_title', 'no_words', 'very_short', 'very_long', 'number_missing', 'number_not_whole',
    'number_repeated', 'number_out_of_order', 'verse_gap', 'odd_characters', 'many_doubtful_words', 'sections_unsure',
    'looks_repeated', 'matches_existing'];

/* The credit lists a draft may carry: the keys of the editor's ED2_CREDIT_TABLES (a test keeps the two equal). */
const IMPORT_DRAFT_CREDIT_ROLES = ['writers', 'composers', 'arrangers', 'adaptors', 'translators', 'artists'];
/* The parts of a section a draft may carry. Anything else is dropped. */
const IMPORT_DRAFT_SECTION_KEYS = ['id', 'type', 'number', 'lines', 'chords', 'notes', 'language', 'languages', 'label'];

/** ELI5: a tidy comparison form of a heading, without its numbers and punctuation. */
function _importDraftFold(string $line): string
{
    return trim((string)preg_replace('/^[\d\s]+|[\d\s]+$/u', '', ihymns_normalize_title($line)));
}

/** ELI5: is this a credit line, such as "A. B. Writer." or "Words by …"? */
function _importDraftIsCredit(string $line): bool
{
    /* "Words by", "Tune:", "Arr." — never a bare "words …", which may be sung. */
    if (preg_match('/^(words|music|tune|arranged|translated|adapted)\b\s*(:|by\b|and music\b)|^(arr|tr|alt|harm)\.|\b(words|music) by\b/iu', $line) === 1) { return true; }
    if (preg_match('/^\p{Lu}\.\s?(\p{Lu}\.\s?)?\p{Lu}\p{Ll}+/u', $line) === 1) { return true; }
    return preg_match('/\b(1[5-9]\d{2}|20\d{2})\b/', $line) === 1 && count(preg_split('/\s+/u', $line) ?: []) <= 8;
}

/** ELI5: does a verse or chorus start here? @return array{0:string,1:?int,2:string}|null type, number, rest */
function _importDraftMarker(string $line): ?array
{
    if (preg_match('/^(\d{1,2})\s?[.,)]?(?:\s+(\p{L}.*|["“‘\'].*))?$/u', $line, $m) === 1) {
        return ['verse', (int)$m[1], trim($m[2] ?? '')];
    }
    if (preg_match('/^(chorus|refrain)\b\s*[.:\x{2014}-]*\s*(.*)$/iu', $line, $m) === 1) {
        return [mb_strtolower($m[1]), null, trim($m[2])];
    }
    return null;
}

/**
 * ELI5: one piece in, one draft song out.
 *
 * @param array{rawTitle?:string,headingNumber?:?string,bodyLines?:list<string>} $piece
 * @return array{title:string,number:?int,printedNumber:?string,language:string,
 *   components:list<array{type:string,number:int,lines:list<string>}>,
 *   hints:array{writers:list<string>,tunes:list<string>},flags:list<string>}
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
    for (; $start < count($lines); $start++) {
        $line = $lines[$start];
        if ($line === '') { continue; }
        $isNumber = preg_match('/^(hymn|no\.?)?\s*#?\s*\d{1,4}\s*[a-z]?\s*[.)\]]?$/iu', $line) === 1
            && ($printed === null || preg_match('/' . preg_quote($printed, '/') . '/i', $line) === 1);
        if ($isNumber) { continue; }
        if ($folded !== '' && _importDraftFold($line) === $folded) { continue; }
        if (_importDraftMarker($line) !== null) { break; }
        if (_iaRecIsTuneLine($line)) { $tunes[] = $line; continue; }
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
        if (_iaRecIsTuneLine($line)) { array_unshift($tailTunes, array_pop($body)); continue; }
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

    return [
        'title' => $title, 'number' => $number, 'printedNumber' => $printed, 'language' => 'und',
        'components' => $sections,
        'hints' => ['writers' => $writers, 'tunes' => $tunes],
        'flags' => $unsure ? ['sections_unsure'] : [],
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
        if (($textKey !== '' && ($other['textKey'] ?? '') === $textKey)
            || ($titleKey !== '' && ($other['titleKey'] ?? '') === $titleKey)) { $flags[] = 'looks_repeated'; }
    }
    if ($verses !== [] && $verses !== range(1, count($verses))) { $flags[] = 'verse_gap'; }
    if ($odd) { $flags[] = 'odd_characters'; }
    $doubtful = count((array)($item['doubtful'] ?? []));
    $words = $textKey === '' ? 0 : count(explode(' ', $textKey));
    if ($doubtful >= IMPORT_CHECK_MIN_DOUBTFUL && $doubtful >= $words * IMPORT_CHECK_DOUBTFUL_SHARE) { $flags[] = 'many_doubtful_words'; }
    if (in_array('sections_unsure', (array)($item['flags'] ?? []), true)) { $flags[] = 'sections_unsure'; }
    if ($match !== null) { $flags[] = 'matches_existing'; }

    $flags = array_values(array_unique($flags));
    return ['result' => $flags === [] ? 'clean' : 'look', 'flags' => $flags];
}
