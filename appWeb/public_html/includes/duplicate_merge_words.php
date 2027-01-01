<?php

declare(strict_types=1);

/* @pd-scope-exempt-file: staff duplicate merge; curators see every song (#2280). */

/**
 * iHymns — the words of two songs being merged (#2441)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: merging hides one song and keeps the other. This works out which words
 * the kept song takes. If it has none, the words move across, and its own empty
 * ones go to the hidden copy. Nothing is removed (D-238); what is not copied is
 * listed, and stays on the hidden copy.
 *
 * Chords (#2508, D-237): chords held only by the song being hidden move onto the
 * kept lines when both have exactly the same lines in the same sections and the
 * kept song has no chords; every other chord that is not copied is listed.
 *
 * DETAILED: a song holds one `tblLyrics` row for each source, unique on
 * (SongId, Source). A plain re-point cannot move a row the kept song already
 * has, even an empty one, so the two songs swap those rows. Lines, translations,
 * annotations and voice marks follow their row. So the lyrics rows and the
 * sections are handled here, not by the merge's generic table loop.
 *
 * A line counts as kept when its words appear in the lines the kept song will
 * hold, ignoring capitals, punctuation and where the lines break. That is used
 * only to decide whether to ask; no data is ever carried across by it.
 *
 * Call inside the merge's transaction. Needs the normalised line columns
 * (lyricLinesMirrorPresent()); without them it throws, so the merge is refused.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lyric_lines_read.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'running_orders.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_confirm.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_merge_pairs.php';   /* which line is certainly which */

/** Words only: lower case, no punctuation, single spaces. */
function duplicateMergeNorm(string $text): string
{
    $t = preg_replace("/['\x{2019}\x{2018}`\x{00B4}\x{00AD}]/u", '', mb_strtolower($text, 'UTF-8'));
    $t = $t === null ? null : preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $t);
    /* Text that is not valid UTF-8 is compared as it stands, never treated as empty. */
    return trim($t ?? $text);
}

function duplicateMergeTableExists(\mysqli $db, string $table): bool
{
    $st = $db->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? LIMIT 1');
    $st->bind_param('s', $table);
    $st->execute();
    $yes = $st->get_result()->fetch_row() !== null;
    $st->close();
    return $yes;
}

/** A line's stored chords, or null when it holds none. */
function duplicateMergeChordCell(?string $json): ?string
{
    $json = trim((string)$json);
    return in_array($json, ['', 'null', '[]', '""'], true) ? null : $json;
}

function duplicateMergeHasChords(array $version): bool
{
    return array_filter(array_column($version['rows'], 'chords'), 'is_string') !== [];
}

/**
 * The lines exactly as stored, section by section: equal for two versions only when
 * every section holds the same lines in the same order. With `$chords`, their chords too.
 */
function duplicateMergeShape(array $version, bool $chords = false): array
{
    $out = [];
    $at = -1;
    $section = null;
    foreach ($version['rows'] as $r) {
        if ($r['section'] !== $section) { $section = $r['section']; $at++; }
        $out[$at][] = $chords ? [$r['text'], $r['chords']] : $r['text'];
    }
    return $out;
}

/**
 * #2508, D-243 — what a merge records about the words, so words sent again later are not
 * written over different ones. For each source the kept song holds words from: `words`
 * when the removed song's differ, `none` when it holds none. Call before the words move.
 *
 * @return array{words: list<string>, none: list<string>}
 */
function duplicateMergeWordsDiffer(\mysqli $db, string $survivor, string $duplicate): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'lyrics_ingest.php';
    $out = ['words' => [], 'none' => []];
    foreach (duplicateMergeVersions($db, $survivor) as $source => $version) {
        $payload = ['source' => (string)$source];
        $kept = lyricsIngest_sourceWords($db, $survivor, $payload);
        if ($kept === '') { continue; }
        $gone = lyricsIngest_sourceWords($db, $duplicate, $payload);
        if ($gone !== $kept) { $out[$gone === '' ? 'none' : 'words'][] = (string)$source; }
    }
    return $out;
}

/** The song's original key as it names it, '' when it does not. */
function duplicateMergeSongKey(\mysqli $db, string $songId): string
{
    if (!duplicateMergeTableExists($db, 'tblSongKeys')) { return ''; }
    $st = $db->prepare('SELECT TRIM(`OriginalKey`) FROM `tblSongKeys` WHERE `SongId` = ?');
    $st->bind_param('s', $songId);
    $st->execute();
    $key = (string)($st->get_result()->fetch_row()[0] ?? '');
    $st->close();
    return $key;
}

/**
 * #2508, D-237 — the chords of the removed song: which can move, and which would be deleted.
 *
 * Chords move only for the words the song shows, and only when nothing has to be guessed:
 * both have exactly the same lines in the same sections, and the kept song has no chords at
 * all. Lines are then the same line by their place in two identical lists, never by likeness
 * (rule #51). Anything else is listed, unless a version that stays already holds exactly the
 * same lines with exactly the same chords.
 *
 * @param list<array<string,mixed>> $kept    the kept song's versions that stay
 * @param list<array<string,mixed>> $dropped the removed song's versions that will be deleted
 * @param ?array<string,mixed> $mainKept the kept song's shown words
 * @param ?array<string,mixed> $mainGone the removed song's shown words, when they will be deleted
 * @return array{onto:array<int,mixed>, from:int, lost:list<string>,
 *         ask:array{onto:array<int,mixed>, from:int, setKey:string, why:string, lost:list<string>}}
 *   `onto`: kept line id => chords, moved without asking. `ask`: the same, for chords a person
 *   must say yes to (D-238): the kept song names a key and the other names a different one or
 *   none (#2572), or the words are not the same but every chorded line is certainly paired.
 *   `setKey`: the key a yes gives the kept song, '' to leave it.
 */
function duplicateMergeChordsPlan(\mysqli $db, string $survivor, string $duplicate, array $kept, array $dropped, ?array $mainKept, ?array $mainGone): array
{
    $plan = ['onto' => [], 'from' => 0, 'lost' => [], 'ask' => ['onto' => [], 'from' => 0, 'setKey' => '', 'why' => '', 'lost' => []]];

    $chordy = $mainKept !== null && $mainGone !== null && duplicateMergeHasChords($mainGone)
        && array_filter($kept, 'duplicateMergeHasChords') === [];
    $keyed = 0;
    $why = '';
    if ($chordy) {
        /* A line outside the song's sections would be lost by writing the sections back. */
        $st = $db->prepare('SELECT `Id` FROM `tblSongComponents` WHERE `SongId` = ?');
        $st->bind_param('s', $survivor);
        $st->execute();
        $sections = array_map('intval', array_column($st->get_result()->fetch_all(MYSQLI_NUM), 0));
        $st->close();
        $whole = array_diff(array_column($mainKept['rows'], 'section'), $sections) === [];

        $exact = duplicateMergeShape($mainKept) === duplicateMergeShape($mainGone);
        $pairs = $exact ? null : duplicateMergePairs($mainKept, $mainGone, $sections);
        $map = [];   /* the other copy's chorded line => the kept line */
        $paired = true;
        foreach ($mainGone['rows'] as $i => $r) {
            if ($r['chords'] === null) { continue; }
            $to = $exact ? ($mainKept['rows'][$i]['id'] ?? null) : ($pairs['lines'][$r['id']] ?? null);
            if ($to === null) { $paired = false; break; }
            $map[$r['id']] = [(int)$to, json_decode($r['chords'], true)];
        }
        if ($whole && $paired && $map !== []) {
            $onto = array_column($map, 1, 0);
            /* The kept song names a key and the other names a different one, or none (#2572): the
               chords would be shown under a key nobody checked them against. A kept song with no
               key takes the other's together with the chords, so D-237 holds. */
            $mine = duplicateMergeSongKey($db, $survivor);
            $theirs = duplicateMergeSongKey($db, $duplicate);
            $clash = $mine !== '' && mb_strtolower($mine) !== mb_strtolower($theirs);
            if ($exact && !$clash) {
                $plan['onto'] = $onto;
                $plan['from'] = $mainGone['id'];
            } else {
                $plan['ask']['onto'] = $onto;
                $plan['ask']['from'] = $mainGone['id'];
                $reasons = $exact ? [] : ['only some lines match; each line with chords appears once in both songs'];
                if ($clash) {
                    $plan['ask']['setKey'] = $theirs;
                    $reasons[] = $theirs !== ''
                        ? "copying them also sets the key to {$theirs} (now {$mine})"
                        : "the other copy does not say its key; they will be shown as key {$mine}";
                    $why = " (the song you keep says key {$mine})";
                    $keyed = $mainGone['id'];
                }
                $plan['ask']['why'] = implode('; ', $reasons);
            }
        }
    }

    $held = array_map(static fn(array $k): array => duplicateMergeShape($k, true), array_values(array_filter($kept, static fn(array $k): bool => !$k['rejected'])));
    foreach ($dropped as $d) {
        if ($d['id'] === $plan['from'] || !duplicateMergeHasChords($d) || in_array(duplicateMergeShape($d, true), $held, true)) { continue; }
        foreach ($d['rows'] as $r) {
            if ($r['chords'] === null) { continue; }
            $cell = json_decode($r['chords'], true);
            $chords = is_array($cell) ? implode(' ', array_filter($cell, 'is_string')) : (is_string($cell) ? $cell : $r['chords']);
            $line = trim($r['text']);
            $entry = ($chords !== '' ? $chords : $r['chords']) . ' - ' . ($line !== '' ? $line : '(a line with no words)')
                . ($d['id'] === $keyed ? $why : '');
            $plan['lost'][$entry] = $entry;
            if ($d['id'] === $plan['ask']['from']) { $plan['ask']['lost'][] = $entry; }
        }
    }
    $plan['lost'] = array_values($plan['lost']);
    return $plan;
}

/**
 * Every lyrics version of a song.
 *
 * @return array<string, array{id:int, rejected:bool, lines:list<string>, text:bool, content:bool,
 *         rows:list<array{id:int, section:int, text:string, chords:?string}>}> keyed by lower-case Source.
 *         `text` = some line has words; `content` = words, chords or a note. `rows` = every line
 *         as stored, blank ones too.
 */
function duplicateMergeVersions(\mysqli $db, string $songId): array
{
    /* @lyrics-version-exempt: every version is wanted here, not only the primary one. */
    $st = $db->prepare('SELECT `Id`, `Source`, `Status` FROM `tblLyrics` WHERE `SongId` = ? ORDER BY `Id` FOR UPDATE');
    $st->bind_param('s', $songId);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $out = [];
    $lines = $db->prepare('SELECT `Id`, `ComponentId`, `LineText`, `ChordsJson`, `Note` FROM `tblLyricLines` WHERE `LyricsId` = ? ORDER BY `SortOrder`, `Id`');
    foreach ($rows as $r) {
        $id = (int)$r['Id'];
        $lines->bind_param('i', $id);
        $lines->execute();
        /* Nobody is shown a rejected extra copy (#2508). The song's own words are shown whatever it says. */
        $rejected = $r['Status'] === 'rejected' && mb_strtolower((string)$r['Source']) !== 'ihymns';
        $v = ['id' => $id, 'rejected' => $rejected, 'lines' => [], 'text' => false, 'content' => false, 'rows' => []];
        foreach ($lines->get_result()->fetch_all(MYSQLI_ASSOC) as $l) {
            $v['rows'][] = ['id' => (int)$l['Id'], 'section' => (int)$l['ComponentId'], 'text' => (string)$l['LineText'],
                'chords' => duplicateMergeChordCell($l['ChordsJson'])];
            if (trim((string)$l['LineText']) !== '') {
                $v['lines'][] = trim((string)$l['LineText']);
                $v['text'] = $v['content'] = true;
            } elseif ((string)$l['ChordsJson'] !== '' || (string)$l['Note'] !== '') {
                $v['content'] = true;
            }
        }
        /* The database ignores capitals in Source, so this does too. */
        $out[mb_strtolower((string)$r['Source'])] = $v;
    }
    $lines->close();
    return $out;
}

/** " (on "the line")", so the same mark on another line is not taken for the same one. */
function duplicateMergeOnLine(?string $line): string
{
    $line = trim((string)$line);
    return $line === '' ? ' (on a line with no words)' : " (on \"{$line}\")";
}

/**
 * Everything attached to the lines of these lyrics versions that is lost when they are deleted:
 * translations, annotations, presenter notes, singing parts, rounds and word timings. A table an
 * older install does not have is skipped.
 *
 * @param list<int> $lyricsIds
 * @return list<array{key:string, entry:string, sum:?string, unit:int}> `key` says whether another
 *         version holds the same thing. `entry` is what the person is shown. Where `sum` is set the
 *         items are only counted (one count per `unit`), not shown one by one.
 */
function duplicateMergeLineExtras(\mysqli $db, array $lyricsIds): array
{
    if ($lyricsIds === []) { return []; }
    $in = implode(',', array_map('intval', $lyricsIds));
    $rows = static fn(string $sql): array => $db->query($sql)->fetch_all(MYSQLI_ASSOC);
    $has = static fn(string ...$tables): bool => array_filter($tables, static fn(string $t): bool => !duplicateMergeTableExists($db, $t)) === [];
    $out = [];
    $add = static function (string $kind, string $entry, array $same, ?string $sum = null, int $unit = 0) use (&$out): void {
        $out[] = ['kind' => $kind, 'key' => implode('|', array_map('duplicateMergeNorm', $same)), 'entry' => $entry, 'sum' => $sum, 'unit' => $unit];
    };

    foreach ([['tblLyricLineTranslations', 'Text', 'Translation', 'translations'],
            ['tblLyricLineAnnotations', 'Body', 'Note on a line', 'annotations']] as [$table, $column, $label, $kind]) {
        if (!$has($table)) { continue; }
        foreach ($rows("SELECT `{$column}` AS `t` FROM `{$table}` WHERE `LyricsId` IN ({$in}) ORDER BY `Id`") as $r) {
            $text = trim((string)$r['t']);
            if ($text !== '') { $add($kind, "{$label}: {$text}", [$label, $text]); }
        }
    }

    foreach ($rows("SELECT `LineText`, `Note` FROM `tblLyricLines` WHERE `LyricsId` IN ({$in}) ORDER BY `SortOrder`, `Id`") as $r) {
        $note = trim((string)$r['Note']);
        if ($note !== '') { $add('notes', "Presenter note: {$note}" . duplicateMergeOnLine($r['LineText']), ['note', $note, $r['LineText']]); }
    }

    /* A singing part's name, as the editor shows it. */
    $names = [];
    if ($has('tblVocalParts')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'vocal_parts.php';
        $singers = $has('tblMusicians');
        foreach ($rows("SELECT * FROM `tblVocalParts` WHERE `LyricsId` IN ({$in})") as $p) {
            $singer = null;
            if ($singers && (int)($p['MusicianId'] ?? 0) > 0) {
                $singer = $rows('SELECT `Name` FROM `tblMusicians` WHERE `Id` = ' . (int)$p['MusicianId'])[0]['Name'] ?? null;
            }
            $names[(int)$p['Id']] = vocalPartsDisplayLabel($p, $singer);
        }
    }
    $name = static fn(array $r): string => ($names[(int)$r['VocalPartId']] ?? 'Part') . ((int)$r['IsBackground'] === 1 ? ', echo' : '');

    if ($has('tblVocalParts', 'tblLyricLineVocalParts')) {
        foreach ($rows("SELECT m.`VocalPartId`, m.`IsBackground`, l.`LineText` FROM `tblLyricLineVocalParts` m
            JOIN `tblLyricLines` l ON l.`Id` = m.`LineId` WHERE l.`LyricsId` IN ({$in}) ORDER BY l.`SortOrder`, l.`Id`, m.`SortOrder`") as $r) {
            $add('parts', 'Singing part: ' . $name($r) . duplicateMergeOnLine($r['LineText']), ['part', $name($r), $r['LineText']]);
        }
    }
    if ($has('tblVocalParts', 'tblLyricLineVocalSpans')) {
        foreach ($rows("SELECT m.`VocalPartId`, m.`IsBackground`, m.`StartOffset`, m.`EndOffset`, l.`LineText` FROM `tblLyricLineVocalSpans` m
            JOIN `tblLyricLines` l ON l.`Id` = m.`LineId` WHERE l.`LyricsId` IN ({$in}) ORDER BY l.`SortOrder`, l.`Id`, m.`StartOffset`") as $r) {
            /* Offsets count characters, not bytes. */
            $words = mb_substr((string)$r['LineText'], (int)$r['StartOffset'], (int)$r['EndOffset'] - (int)$r['StartOffset'], 'UTF-8');
            $add('parts', 'Singing part: ' . $name($r) . " on \"{$words}\"" . duplicateMergeOnLine($r['LineText']),
                ['span', $name($r), (string)$r['StartOffset'], $words, $r['LineText']]);
        }
    }
    if ($has('tblLyricRounds')) {
        foreach ($rows("SELECT r.`Kind`, r.`Label`, r.`TimesThrough`, r.`EndingMode`, s.`LineText` AS `first`, e.`LineText` AS `last`,
                c.`LineText` AS `coda` FROM `tblLyricRounds` r JOIN `tblLyricLines` s ON s.`Id` = r.`StartLineId`
            LEFT JOIN `tblLyricLines` e ON e.`Id` = r.`EndLineId` LEFT JOIN `tblLyricLines` c ON c.`Id` = r.`CodaStartLineId`
            WHERE r.`LyricsId` IN ({$in}) ORDER BY r.`SortOrder`, r.`Id`") as $r) {
            $entry = ucfirst(str_replace('-', ' ', (string)$r['Kind']))
                . (trim((string)$r['Label']) !== '' ? ' "' . trim((string)$r['Label']) . '"' : '')
                . ': ' . (int)$r['TimesThrough'] . " times through, from \"{$r['first']}\""
                . ($r['last'] !== null ? " to \"{$r['last']}\"" : '')
                . ($r['coda'] !== null ? ", ending from \"{$r['coda']}\"" : '');
            $add('parts', $entry, ['round', $entry, (string)$r['EndingMode']]);
        }
    }
    if ($has('tblLyricWords')) {
        $timed = [];
        foreach ($rows("SELECT w.`LineId`, w.`WordText`, w.`StartTimeMs`, w.`EndTimeMs`, l.`LineText` FROM `tblLyricWords` w
            JOIN `tblLyricLines` l ON l.`Id` = w.`LineId` WHERE l.`LyricsId` IN ({$in}) ORDER BY l.`SortOrder`, l.`Id`, w.`SortOrder`, w.`Id`") as $r) {
            $timed[(int)$r['LineId']] ??= ['timing', (string)$r['LineText']];
            array_push($timed[(int)$r['LineId']], (string)$r['WordText'], (string)$r['StartTimeMs'], (string)$r['EndTimeMs']);
        }
        foreach ($timed as $lineId => $same) { $add('word_timings', '', $same, 'Word timings on %d line', $lineId); }
    }
    if ($has('tblVocalParts', 'tblLyricWords', 'tblLyricWordVocalParts')) {
        foreach ($rows("SELECT m.`VocalPartId`, m.`IsBackground`, w.`Id` AS `word`, w.`SortOrder` AS `at`, w.`WordText`, l.`LineText`
            FROM `tblLyricWordVocalParts` m JOIN `tblLyricWords` w ON w.`Id` = m.`WordId` JOIN `tblLyricLines` l ON l.`Id` = w.`LineId`
            WHERE l.`LyricsId` IN ({$in}) ORDER BY l.`SortOrder`, l.`Id`, w.`SortOrder`, m.`SortOrder`") as $r) {
            $add('parts', '', ['wordpart', $name($r), (string)$r['at'], (string)$r['WordText'], (string)$r['LineText']], 'Singing parts on %d word', (int)$r['word']);
        }
    }
    return $out;
}

/**
 * The entries of `$dropped` that `$held` has no match for. Each held item matches one dropped
 * item, so a mark made on two lines with the same words is not covered by one.
 *
 * @param array<string,string> $kinds filled with each returned entry's fixed kind word
 * @return list<string>
 */
function duplicateMergeExtrasLost(array $dropped, array $held, array &$kinds = []): array
{
    $have = array_count_values(array_column($held, 'key'));
    $lost = [];
    $counted = [];
    foreach ($dropped as $x) {
        if (($have[$x['key']] ?? 0) > 0) { $have[$x['key']]--; continue; }
        if ($x['sum'] === null) { $lost[] = $x['entry']; $kinds[$x['entry']] = $x['kind']; continue; }
        $counted[$x['sum']][$x['unit']] = true;
        $sumKind[$x['sum']] = $x['kind'];
    }
    foreach ($counted as $sum => $units) {
        $line = sprintf($sum, count($units)) . (count($units) === 1 ? '' : 's');
        $lost[] = $line;
        $kinds[$line] = $sumKind[$sum];
    }
    return $lost;
}

/**
 * What merging $duplicate into $survivor would do to the words. Changes nothing.
 *
 * @return array{moveIn:bool, move:list<int>, moveMain:int, remove:list<int>, lost:list<string>,
 *         chordsOnto:array<int,mixed>, chordsFrom:int, chordsLost:list<string>, keepCopy:bool,
 *         lostLines:list<string>, droppedIds:list<int>, heldIds:list<int>}
 *   `chordsOnto` is written by duplicate_merge_details.php. `lostLines`, `droppedIds` and
 *   `heldIds` let the merge list what is left after the details have been copied.
 *   `chordsOnto`: kept line id => the chords it takes from lyrics version `chordsFrom` (D-237).
 *   `chordsAsk`: chords that move only with a yes (duplicateMergeChordsPlan()'s `ask`).
 *   `chordsLost`: chords that would be deleted, each with its line.
 *   `keepCopy`: a kept-song version with content is replaced, so a history copy is needed first.
 *   `moveIn`: the kept song has no words and takes the other song's.
 *   `lost`: the words, notes, singing parts and the like that would be deleted.
 * @throws \RuntimeException when this install cannot read lines.
 */
function duplicateMergeWordsPlan(\mysqli $db, string $survivor, string $duplicate): array
{
    if (!lyricLinesMirrorPresent($db)) {
        throw new \RuntimeException('the line columns are missing');
    }
    $kept  = duplicateMergeVersions($db, $survivor);
    $going = duplicateMergeVersions($db, $duplicate);
    $plan  = ['moveIn' => false, 'move' => [], 'moveMain' => 0, 'remove' => [], 'lost' => []];
    $dropped = [];

    foreach ($going as $source => $d) {
        $k = $kept[$source] ?? null;
        if ($source === 'ihymns') {
            /* The words the song shows. */
            $take = ($d['text'] && !($k['text'] ?? false)) || ($d['content'] && !($k['content'] ?? false));
            if ($take) { $plan['moveIn'] = true; $plan['moveMain'] = $d['id']; }
        } else {
            $take = $d['content'] && !($k['content'] ?? false);
        }
        if ($take) {
            if ($k !== null) { $plan['remove'][] = $k['id']; }
            $plan['move'][] = $d['id'];
        } else {
            $dropped[] = $d;
        }
    }

    /* A version of the kept song that makes way has no words, but its empty lines can still carry
       chords, notes or singing parts: list those too, and keep a copy of the song first. */
    $keepCopy = false;
    foreach ($kept as $k) {
        if (!in_array($k['id'], $plan['remove'], true)) { continue; }
        $dropped[] = $k;
        $keepCopy = $keepCopy || $k['content'] || duplicateMergeLineExtras($db, [$k['id']]) !== [];
    }

    /* Everything the kept song will hold afterwards. */
    $heldLines = [];
    $heldIds = [];
    foreach ($kept as $k) {
        if (in_array($k['id'], $plan['remove'], true) || $k['rejected']) { continue; }
        $heldIds[] = $k['id'];
        array_push($heldLines, ...$k['lines']);
    }
    foreach ($going as $d) {
        if (!in_array($d['id'], $plan['move'], true) || $d['rejected']) { continue; }
        $heldIds[] = $d['id'];
        array_push($heldLines, ...$d['lines']);
    }
    $stream = ' ' . implode(' ', array_filter(array_map('duplicateMergeNorm', $heldLines), 'strlen')) . ' ';
    $isHeld = static function (string $text) use ($stream): bool {
        $n = duplicateMergeNorm($text);
        return $n === '' || str_contains($stream, ' ' . $n . ' ');
    };

    foreach ($dropped as $d) {
        foreach ($d['lines'] as $line) {
            if (!$isHeld($line)) { $plan['lost'][$line] = $line; }
        }
    }
    $lostLines = array_values($plan['lost']);
    $droppedIds = array_column($dropped, 'id');
    $extras = duplicateMergeExtrasLost(duplicateMergeLineExtras($db, $droppedIds), duplicateMergeLineExtras($db, $heldIds));
    $plan['lost'] = array_values(array_unique(array_merge(array_values($plan['lost']), $extras)));

    $stay = array_values(array_filter($kept, static fn(array $k): bool => !in_array($k['id'], $plan['remove'], true)));
    $main = $going['ihymns'] ?? null;
    if ($main !== null && in_array($main['id'], $plan['move'], true)) { $main = null; }
    $chords = duplicateMergeChordsPlan($db, $survivor, $duplicate, $stay, $dropped, $kept['ihymns'] ?? null, $main);
    return $plan + ['chordsOnto' => $chords['onto'], 'chordsFrom' => $chords['from'], 'chordsLost' => $chords['lost'],
        'chordsAsk' => $chords['ask'], 'keepCopy' => $keepCopy, 'lostLines' => $lostLines, 'droppedIds' => $droppedIds, 'heldIds' => $heldIds];
}

/**
 * Move what the plan says to move. Lyrics rows and line ids are kept, so
 * everything anchored on them follows. A version the kept song gives up goes to
 * the other copy. Links to lines and sections are put right afterwards by
 * duplicateMergeLinksApply().
 *
 * @return bool true when the kept song's words public-domain confirmation was removed (#2508).
 *
 * @lyrics-version-exempt: a merge works on every version of the words, by name.
 */
function duplicateMergeWordsApply(\mysqli $db, string $survivor, string $duplicate, array $plan): bool
{
    /* @lyrics-version-exempt: a merge works on every version of the words, by name. */
    $main = (int)$plan['moveMain'];
    $keptBefore = $plan['moveIn'] ? lyricLinesEditableComponents($db, $survivor) : null;

    $run = static function (string $sql, string $types, mixed ...$values) use ($db): void {
        $st = $db->prepare($sql);
        $st->bind_param($types, ...$values);
        $st->execute();
        $st->close();
    };
    $rows = static function (string $sql, string $types, mixed ...$values) use ($db): array {
        $st = $db->prepare($sql);
        $st->bind_param($types, ...$values);
        $st->execute();
        $out = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        return $out;
    };
    /* Waiting word reviews and part suggestions are about a version's words. */
    $follow = static function (int $lyricsId, string $song) use ($db, $run): void {
        foreach (['tblLyricsReviewQueue', 'tblVocalPartSuggestions'] as $table) {
            if (duplicateMergeTableExists($db, $table)) {
                $run("UPDATE `{$table}` SET `SongId` = ? WHERE `LyricsId` = ?", 'si', $song, $lyricsId);
            }
        }
    };

    /* The versions swap places. Each one the kept song gives up first takes a passing name,
       so the arriving one of the same name has somewhere to go. */
    $givenUp = [];
    foreach ($plan['remove'] as $id) {
        $givenUp[(int)$id] = (string)($rows('SELECT `Source` FROM `tblLyrics` WHERE `Id` = ?', 'i', (int)$id)[0]['Source'] ?? '');
        $run("UPDATE `tblLyrics` SET `Source` = CONCAT('swap-', `Id`) WHERE `Id` = ?", 'i', (int)$id);
    }
    foreach ($plan['move'] as $id) {
        $run('UPDATE `tblLyrics` SET `SongId` = ? WHERE `Id` = ?', 'si', $survivor, (int)$id);
        $follow((int)$id, $survivor);
    }
    foreach ($givenUp as $id => $source) {
        $run('UPDATE `tblLyrics` SET `SongId` = ?, `Source` = ? WHERE `Id` = ?', 'ssi', $duplicate, $source, $id);
        $follow($id, $duplicate);
    }
    if ($keptBefore === null) { return false; }

    /* #2508 — a public-domain confirmation was about the words that were there. Words arriving
       from a song whose own words nobody confirmed need confirming again (#2280). */
    $unconfirmed = false;
    if (pdConfirmColsReady($db)) {
        $st = $db->prepare('UPDATE `tblSongs` s, `tblSongs` d SET s.`LyricsPdConfirmedAt` = NULL, s.`LyricsPdConfirmedBy` = NULL
             WHERE s.`SongId` = ? AND d.`SongId` = ? AND d.`LyricsPdConfirmedAt` IS NULL AND s.`LyricsPdConfirmedAt` IS NOT NULL');
        $st->bind_param('ss', $survivor, $duplicate);
        $st->execute();
        $unconfirmed = $st->affected_rows > 0;
        $st->close();
    }

    /* The main running order and the search copy of the words swap too: read both first. */
    $swap = array_column($rows("SELECT `COLUMN_NAME` AS c FROM INFORMATION_SCHEMA.COLUMNS WHERE `TABLE_SCHEMA` = DATABASE()
        AND `TABLE_NAME` = 'tblSongs' AND `COLUMN_NAME` IN (?, ?, ?)", 'sss', 'ArrangementJson', 'LyricsText', 'LyricsTextFolded'), 'c');
    $was = [];
    /* @deleted-visible: a merge reads both songs whatever their state.
       @disabled-visible: the same, whatever their songbook. */
    foreach ($swap as $column) {
        foreach ([$survivor, $duplicate] as $song) {
            $was[$column][$song] = $rows("SELECT `{$column}` AS v FROM `tblSongs` WHERE `SongId` = ?", 's', $song)[0]['v'] ?? null;
        }
    }

    /* The kept song's sections that hold none of the words it still has go to the other copy. */
    $leaving = array_map('intval', array_column($rows('SELECT c.`Id` FROM `tblSongComponents` c WHERE c.`SongId` = ?
        AND NOT EXISTS (SELECT 1 FROM `tblLyricLines` l JOIN `tblLyrics` y ON y.`Id` = l.`LyricsId`
                         WHERE l.`ComponentId` = c.`Id` AND y.`SongId` = c.`SongId`)
        ORDER BY c.`SortOrder`, c.`Id`', 's', $survivor), 'Id'));
    $arriving = array_map('intval', array_column($rows('SELECT c.`Id` FROM `tblSongComponents` c WHERE c.`SongId` = ?
        AND EXISTS (SELECT 1 FROM `tblLyricLines` l WHERE l.`ComponentId` = c.`Id` AND l.`LyricsId` = ?) ORDER BY c.`SortOrder`, c.`Id`',
        'si', $duplicate, $main), 'Id'));

    /* Named running orders. A name both songs use swaps, through a passing name. This is done
       before the kept song's orders are rewritten, so the ones leaving keep what they hold. */
    $arrivingOrders = [];
    $sameName = [];
    if (duplicateMergeTableExists($db, 'tblSongArrangements')) {
        $arrivingOrders = array_map('intval', array_column($rows('SELECT `Id` FROM `tblSongArrangements` WHERE `SongId` = ?', 's', $duplicate), 'Id'));
        $sameName = $rows('SELECT s.`Id`, s.`Name` FROM `tblSongArrangements` s JOIN `tblSongArrangements` d ON d.`Name` = s.`Name` AND d.`SongId` = ?
            WHERE s.`SongId` = ?', 'ss', $duplicate, $survivor);
        foreach ($sameName as $r) {
            $run("UPDATE `tblSongArrangements` SET `SongId` = ?, `Name` = CONCAT('swap-', `Id`) WHERE `Id` = ?", 'si', $duplicate, (int)$r['Id']);
        }
    }

    $place = static function (array $ids, string $song) use ($run): void {
        foreach ($ids as $position => $id) {
            $run('UPDATE `tblSongComponents` SET `SongId` = ?, `SortOrder` = ? WHERE `Id` = ?', 'sii', $song, $position, (int)$id);
        }
    };
    $staying = array_values(array_diff(array_map('intval', array_column(
        $rows('SELECT `Id` FROM `tblSongComponents` WHERE `SongId` = ? ORDER BY `SortOrder`, `Id`', 's', $survivor), 'Id')), $leaving));
    $otherStays = array_values(array_diff(array_map('intval', array_column(
        $rows('SELECT `Id` FROM `tblSongComponents` WHERE `SongId` = ? ORDER BY `SortOrder`, `Id`', 's', $duplicate), 'Id')), $arriving));
    $place(array_merge($arriving, $staying), $survivor);
    $place(array_merge($leaving, $otherStays), $duplicate);

    /* Running orders are lists of section positions. The arriving sections go first, in
       their own order, so the merged song's orders still fit; the kept song's old ones
       are followed by section id. */
    $after = lyricLinesEditableComponents($db, $survivor);
    runningOrdersWrite($db, $survivor, runningOrdersPlan($db, $survivor, $keptBefore, $after, 'drop'));

    if ($arrivingOrders !== []) {
        /* The arriving default, if there is one, is the merged song's default. */
        $run('UPDATE `tblSongArrangements` s JOIN (SELECT COUNT(*) n FROM `tblSongArrangements` WHERE `SongId` = ? AND `IsDefault` = 1) d
            SET s.`IsDefault` = 0 WHERE s.`SongId` = ? AND d.n > 0', 'ss', $duplicate, $survivor);
        foreach ($arrivingOrders as $id) {
            $run('UPDATE `tblSongArrangements` SET `SongId` = ? WHERE `Id` = ?', 'si', $survivor, $id);
        }
    }
    foreach ($sameName as $r) {
        $run('UPDATE `tblSongArrangements` SET `Name` = ? WHERE `Id` = ?', 'si', (string)$r['Name'], (int)$r['Id']);
    }

    foreach ($swap as $column) {
        $value = $column === 'ArrangementJson' ? 'CONVERT(? USING utf8mb4)' : '?';
        foreach ([$survivor => $duplicate, $duplicate => $survivor] as $to => $from) {
            $run("UPDATE `tblSongs` SET `{$column}` = {$value} WHERE `SongId` = ?", 'ss', $was[$column][$from], (string)$to);
        }
    }
    /* Both songs' folded search copies follow the words they now hold. */
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'search_fold.php';
    if (in_array('LyricsText', $swap, true)) {
        foreach ([$survivor, $duplicate] as $song) {
            /* @deleted-visible: as above. @disabled-visible: as above. */
            $row = $rows('SELECT `Title`, `LyricsText` FROM `tblSongs` WHERE `SongId` = ?', 's', $song)[0] ?? null;
            if ($row !== null) { searchFoldSyncSong($db, $song, (string)$row['Title'], (string)$row['LyricsText']); }
        }
    }
    return $unconfirmed;
}
