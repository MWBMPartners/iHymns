<?php

declare(strict_types=1);

/* @pd-scope-exempt-file: staff duplicate merge; curators see every song (#2280). */

/**
 * iHymns — details copied to the kept song when a merge is certain of them (#2508, D-238)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: one copy of a song may have something the kept one lacks: line timings, a
 * presenter note, a translation, who sings which line, a section's name, a tune.
 * Where we are certain where it belongs, it goes to the kept song. Where we are
 * not, it stays with the hidden copy and is listed. Nothing the kept song already
 * has is replaced, and nothing is removed.
 *
 * DETAILED: "certain" is the build plan's EXACT pairing (duplicate_merge_pairs.php):
 * the two versions from the same source hold the same lines in the same sections,
 * so lines pair one to one. Nothing is paired by likeness or by position alone
 * (rule #51). An item the plan marks "ask" (D-238) is a question: one for each kind of
 * detail, answered by duplicateMergeDetailsChoose(). "Move" re-points a row and keeps
 * its id, with a plain UPDATE so a surprise stops the merge; "copy" writes a value to
 * the kept song and the other copy keeps its own. A question's key covers what would be
 * copied and where to, so an answer given to something that has since changed is not
 * used.
 *
 * Use: duplicateMergeDetailsPlan() BEFORE anything moves, then
 * duplicateMergeDetailsChoose(); duplicateMergeDetailsApply()
 * after the words step and before the record tables move; duplicateMergeDetailsApplyLate()
 * after they have moved. All inside the merge's transaction.
 *
 * @see docs/plans/non-deleting-merge-2508.md  section 3, the rule for each detail
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_merge_pairs.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_merge_records.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_merge_music.php';   /* duplicateMergeArriving(): a song's files */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'linked_details.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lyric_lines_sync.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_title_language.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_confirm.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_editor_core.php';   /* the writers linkedDetailsWrite() calls */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'licence_registry.php';   /* which licence keys are still live */

/** The shared details a merge takes from the other copy (credits, themes and the CCLI number move anyway). */
const DUPLICATE_MERGE_LINKED_FIELDS = ['tune', 'firstPublishedYear', 'iswc', 'originCity', 'copyright', 'altTitles'];

/** Every `kind` word the API can send (api-docs.yaml lists the same; another word is sent as 'other'). */
const DUPLICATE_MERGE_KINDS = [
    'words', 'chords', 'translations', 'annotations', 'notes', 'parts', 'word_timings', 'line_timings', 'source_documents',
    'section_names', 'section_languages', 'line_languages', 'source_work', 'slide_styles', 'slide_settings', 'running_order',
    'main_order', 'genre', 'subtitle', 'upc', 'language', 'key', 'tempo', 'time_signature', 'licence_lyrics', 'licence_music',
    'field_tune', 'field_firstPublishedYear', 'field_iswc', 'field_originCity', 'field_copyright', 'field_altTitles', 'other',
];

/** The refusal when a song's details cannot be read, for the merge and its preview. */
function duplicateMergeUnreadable(\JsonException $e): array
{
    error_log('[duplicate merge] details not readable: ' . $e->getMessage());
    return ['ok' => false, 'status' => 500, 'reason' => 'details_unreadable',
        'error' => 'Not merged: some details of these songs could not be read. Nothing was changed.'];
}

/**
 * What the merge will copy, and what it must ask about. Reads only.
 *
 * @param array<string,mixed> $words from duplicateMergeWordsPlan()
 * @return array{copy:list<string>, ask:list<array{key:string,kind:string,label:string,why:string}>,
 *         stay:list<string>, asks:array<string,array<string,mixed>>, run:list<\Closure>, late:list<\Closure>,
 *         held:array{titles:string,holders:string}, holdersStay:bool}
 *   `holdersStay`: the kept song has copyright of its own, so the other copy's holders stay.
 *   `held`: how the other copy's own title and copyright holder rows are listed when they are
 *   not to move ('' = it has none). `copy` and `stay` are lines a person can read. `ask` is one question for each kind of
 *   detail; `asks` holds what a yes to each does, by the question's key.
 */
function duplicateMergeDetailsPlan(\mysqli $db, string $survivor, string $duplicate, array $words, ?int $userId): array
{
    $out = ['copy' => [], 'ask' => [], 'stay' => [], 'asks' => [], 'run' => [], 'late' => [],
        'held' => duplicateMergeHeld($db, $duplicate), 'holdersStay' => false];
    /* Line => how many times, so "Translation" is listed once with a count. `$kind` is the fixed
       word for the line (#2572): the same words a question's kind uses, never cut from the line. */
    $count = ['copy' => [], 'stay' => []];
    $kindOf = [];
    $say = static function (string $to, string $what, string $kind, int $n = 1) use (&$count, &$kindOf): void {
        $count[$to][$what] = ($count[$to][$what] ?? 0) + $n;
        $kindOf[$what] = $kind;
    };
    /* A question. One for each kind: every call with the same kind adds to it. `$data` is
       what would be copied and where to; `$does` is what a yes adds to the merge. */
    $asks = [];
    $ask = static function (string $kind, string $label, string $why, mixed $data, array $does = [], int $n = 1) use (&$asks): void {
        $a = $asks[$kind] ?? ['label' => $label, 'n' => 0, 'why' => [], 'data' => [], 'run' => [], 'late' => [],
            'changes' => [], 'chords' => null, 'unstay' => [], 'unconfirm' => false];
        $a['n'] += $n;
        $a['why'][$why] = true;
        $a['data'][] = $data;
        array_push($a['run'], ...($does['run'] ?? []));
        array_push($a['late'], ...($does['late'] ?? []));
        $a['changes'] = array_replace_recursive($a['changes'], $does['changes'] ?? []);
        $a['chords'] = $does['chords'] ?? $a['chords'];
        $a['unstay'] = array_merge($a['unstay'], $does['unstay'] ?? []);
        $a['unconfirm'] = $a['unconfirm'] || ($does['unconfirm'] ?? false);
        $asks[$kind] = $a;
    };
    $another = 'the song you keep has audio or a recording code of its own, so these may be timed to another recording';
    $partial = 'only some lines match; these are on lines that appear once in each song';
    $guarded = 'the words of the song you keep are confirmed as out of copyright, and copying removes that confirmation';
    $rows = static fn(string $sql, string $types = '', mixed ...$values): array => $types === ''
        ? $db->query($sql)->fetch_all(MYSQLI_ASSOC)
        : duplicateMergeRows($db, $sql, $types, ...$values);
    $run = static function (string $sql, string $types, mixed ...$values) use ($db): \Closure {
        return static function () use ($db, $sql, $types, $values): void { duplicateMergeRun($db, $sql, $types, ...$values); };
    };
    $has = static fn(string $table): bool => duplicateMergeTableExists($db, $table);
    $in = static fn(array $ids): string => $ids === [] ? '0' : implode(',', array_map('intval', $ids));
    $blank = static fn(mixed $v): bool => $v === null || trim((string)$v) === '';

    /* The two songs' own values. */
    $columns = array_column($rows("SELECT `COLUMN_NAME` AS c FROM INFORMATION_SCHEMA.COLUMNS
        WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblSongs'"), 'c');
    $pick = static fn(string $c): string => in_array($c, $columns, true) ? "`{$c}`" : "NULL AS `{$c}`";
    $select = implode(', ', array_map($pick, ['SongId', 'Language', 'Genre', 'Subtitle', 'Upc', 'Isrc', 'HasAudio',
        'ArrangementJson', 'LyricsPublicDomain', 'LyricsPdConfirmedAt']));
    /* @deleted-visible: a merge reads both songs whatever their state.
       @disabled-visible: the same, whatever their songbook. */
    $songs = array_column($rows("SELECT {$select} FROM `tblSongs` WHERE `SongId` IN (?, ?)", 'ss', $survivor, $duplicate), null, 'SongId');
    $s = $songs[$survivor];
    $d = $songs[$duplicate];
    $sameLanguage = (string)$s['Language'] === (string)$d['Language'];
    $confirmed = static fn(array $song): bool => (int)$song['LyricsPublicDomain'] === 1 && $song['LyricsPdConfirmedAt'] !== null;
    /* Adding words to a confirmed song must be a person's choice. */
    $wordsGuarded = $confirmed($s) && !$confirmed($d);

    $kept = duplicateMergeVersions($db, $survivor);
    $gone = duplicateMergeVersions($db, $duplicate);
    $keptSections = lyricLinesEditableComponents($db, $survivor);
    $goneSections = lyricLinesEditableComponents($db, $duplicate);
    $keptIds = array_column($keptSections, 'id');

    /* Any recording of its own counts, one only admins can see too: the curator's list of files. */
    $hasAudio = (int)$s['HasAudio'] === 1 || preg_grep('/^(Audio|Midi):/',
        array_column(duplicateMergeArriving($db, $survivor, ['move' => [], 'chordsFrom' => 0]), 'label')) !== [];
    $otherRecording = !$blank($s['Isrc']) && !$blank($d['Isrc']) && (string)$s['Isrc'] !== (string)$d['Isrc'];

    $lineMap = [];       /* every certainly-paired line: other copy's id => kept id */
    $versionMap = [];    /* lyrics version: other copy's id => kept id */
    $sectionMap = [];    /* sections certainly paired, from any version */
    $wordsMove = [];     /* other copy's word id => true */
    $main = null;        /* the shown words, paired exactly */
    $twin = null;        /* the shown words, paired line by line */

    /* Pair every version first: a section two versions disagree about stays unpaired. */
    $pairsBy = [];
    $targets = [];
    foreach ($gone as $source => $g) {
        $k = $kept[$source] ?? null;
        /* A version that moves across takes its details with it. */
        if (in_array($g['id'], $words['move'], true)) { continue; }
        if ($k === null || $k['rejected'] || $g['rejected'] || in_array($k['id'], $words['remove'], true)) {
            duplicateMergeVersionStays($db, $g['id'], $say);
            continue;
        }
        $pairsBy[$source] = duplicateMergePairs($k, $g, $keptIds);
        if ($pairsBy[$source]['kind'] === 'exact') {
            foreach ($pairsBy[$source]['sections'] as $a => $b) { $targets[$a][$b] = true; }
        }
    }
    /* When the words move the sections change songs, and carry what hangs off them. */
    if (!$words['moveIn']) {
        $single = array_map(static fn(array $t): int => (int)array_key_first($t),
            array_filter($targets, static fn(array $t): bool => count($t) === 1));
        $uses = array_count_values($single);
        $sectionMap = array_filter($single, static fn(int $b): bool => $uses[$b] === 1);
    }
    /* Line translations and notes on lines, over a line map. Not sure of the pairing, or
       confirmed words: asked. */
    $lineTexts = static function (array $g, array $k, array $map, bool $sure) use (&$out, $rows, $has, $run, $say, $ask,
            $wordsGuarded, $in, $partial, $guarded): void {
        if ($map === []) { return; }
        $goneLines = array_keys($map);
        $keptLines = array_values($map);
        $why = static fn(): string => implode('; ', array_filter([$sure ? '' : $partial, $wordsGuarded ? $guarded : '']));
        $put = static function (string $kind, string $name, \Closure $step, array $data) use (&$out, $say, $ask, $sure, $wordsGuarded, $why): void {
            if ($sure && !$wordsGuarded) {
                $out['run'][] = $step;
                $say('copy', $name, $kind);
                return;
            }
            $ask($kind, $name, $why(), $data, ['run' => [$step], 'unconfirm' => $wordsGuarded]);
        };
        /* Line translations, where the kept line has none in that language and of that kind. */
        if ($has('tblLyricLineTranslations')) {
            $have = [];
            foreach ($rows('SELECT `LineId`, `TargetLanguage`, `Kind` FROM `tblLyricLineTranslations` WHERE `LineId` IN (' . $in($keptLines) . ')') as $r) {
                $have[$r['LineId'] . '|' . mb_strtolower($r['TargetLanguage'] . '|' . $r['Kind'])] = true;
            }
            foreach ($rows('SELECT `Id`, `LineId`, `TargetLanguage`, `Kind`, `Text` FROM `tblLyricLineTranslations` WHERE `LineId` IN (' . $in($goneLines) . ')') as $r) {
                $line = $map[(int)$r['LineId']];
                if (isset($have[$line . '|' . mb_strtolower($r['TargetLanguage'] . '|' . $r['Kind'])])) { continue; }
                $put('translations', 'Line translations', $run('UPDATE `tblLyricLineTranslations` SET `LineId` = ?, `LyricsId` = ? WHERE `Id` = ?',
                    'iii', $line, $k['id'], (int)$r['Id']), [(int)$r['Id'], $line, $r['Text']]);
            }
        }
        /* Annotations, where that line has none with the same words. One that runs over several
           lines is only copied when every line is certain. */
        if ($has('tblLyricLineAnnotations')) {
            $have = [];
            foreach ($rows('SELECT `StartLineId`, `Body` FROM `tblLyricLineAnnotations` WHERE `StartLineId` IN (' . $in($keptLines) . ')') as $r) {
                $have[$r['StartLineId'] . '|' . $r['Body']] = true;
            }
            foreach ($rows('SELECT `Id`, `StartLineId`, `EndLineId`, `Body` FROM `tblLyricLineAnnotations` WHERE `LyricsId` = ?', 'i', $g['id']) as $r) {
                if (!$sure && $r['EndLineId'] !== null && (int)$r['EndLineId'] !== (int)$r['StartLineId']) { continue; }
                $start = $map[(int)$r['StartLineId']] ?? null;
                $end = $r['EndLineId'] === null ? null : ($map[(int)$r['EndLineId']] ?? null);
                if ($start === null || ($r['EndLineId'] !== null && $end === null) || isset($have[$start . '|' . $r['Body']])) { continue; }
                $put('annotations', 'Notes on lines', $run('UPDATE `tblLyricLineAnnotations` SET `StartLineId` = ?, `EndLineId` = ?, `LyricsId` = ? WHERE `Id` = ?',
                    'iiii', $start, $end, $k['id'], (int)$r['Id']), [(int)$r['Id'], $start, $end, $r['Body']]);
            }
        }
    };

    $styles = $has('tblPresentationSlideOverrides')
        ? $rows('SELECT o.`Id`, o.`ComponentId`, o.`LyricsId`, o.`LyricLineId`, o.`LyricWordId` FROM `tblPresentationSlideOverrides` o
            JOIN `tblSongComponents` c ON c.`Id` = o.`ComponentId` WHERE c.`SongId` = ?', 's', $duplicate) : [];
    $styled = array_map('intval', array_column($styles === [] ? [] : $rows('SELECT DISTINCT `ComponentId` AS c
        FROM `tblPresentationSlideOverrides` WHERE `ComponentId` IN (' . $in($sectionMap) . ')'), 'c'));

    foreach ($pairsBy as $source => $pairs) {
        $g = $gone[$source];
        $k = $kept[$source];
        $goneLines = array_column($g['rows'], 'id');
        $keptLines = array_column($k['rows'], 'id');
        $read = static fn(array $ids): array => array_column($rows('SELECT `Id`, `StartTimeMs`, `EndTimeMs`, `MetaJson`
            FROM `tblLyricLines` WHERE `Id` IN (' . $in($ids) . ')'), null, 'Id');
        $from = $read($goneLines);
        $timed = static fn(array $list): bool => array_filter($list,
            static fn(array $l): bool => $l['StartTimeMs'] !== null || $l['EndTimeMs'] !== null) !== [];
        $goneWords = $rows('SELECT `Id`, `LineId` FROM `tblLyricWords` WHERE `LineId` IN (' . $in($goneLines) . ')');
        if ($pairs['kind'] !== 'exact') {
            /* Notes, translations, singing parts and word timings are listed with the words.
               On lines that certainly pair, some of them can be asked about. */
            duplicateMergeVersionStays($db, $g['id'], $say, $k['id']);
            if ($pairs['kind'] === 'twin') {
                $lineTexts($g, $k, $pairs['lines'], false);
                duplicateMergeTwinParts($db, $g, $k, $pairs['lines'], $run, $ask, $partial);
                if ($source === 'ihymns') { $twin = $pairs; }
            }
            continue;
        }
        $map = $pairs['lines'];
        $lineMap += $map;
        $versionMap[$g['id']] = $k['id'];
        if ($source === 'ihymns') { $main = $pairs; }
        $to = $read($keptLines);
        $keptHasTiming = $timed($to)
            || $rows('SELECT 1 FROM `tblLyricWords` WHERE `LineId` IN (' . $in($keptLines) . ') LIMIT 1') !== [];
        $timingOk = !$keptHasTiming && !$hasAudio && !$otherRecording;

        /* Which of the singing parts and rounds there are, as one bundle. */
        $parts = $has('tblVocalParts') ? (int)$rows('SELECT COUNT(*) AS n FROM `tblVocalParts` WHERE `LyricsId` = ?', 'i', $g['id'])[0]['n'] : 0;
        $rounds = $has('tblLyricRounds') ? $rows('SELECT * FROM `tblLyricRounds` WHERE `LyricsId` = ?', 'i', $g['id']) : [];
        $bundleOpen = ($parts > 0 || $rounds !== [])
            && (!$has('tblVocalParts') || $rows('SELECT 1 FROM `tblVocalParts` WHERE `LyricsId` = ? LIMIT 1', 'i', $k['id']) === [])
            && (!$has('tblLyricRounds') || $rows('SELECT 1 FROM `tblLyricRounds` WHERE `LyricsId` = ? LIMIT 1', 'i', $k['id']) === []);
        $wordParts = $goneWords !== [] && $has('tblLyricWordVocalParts')
            && $rows('SELECT 1 FROM `tblLyricWordVocalParts` WHERE `WordId` IN (' . $in(array_column($goneWords, 'Id')) . ') LIMIT 1') !== [];
        /* A slide style names its word: the word only moves if that style can move with it. */
        $goneWordIds = array_map('intval', array_column($goneWords, 'Id'));
        $styleStays = array_filter($styles, static fn(array $o): bool => $o['LyricWordId'] !== null
            && in_array((int)$o['LyricWordId'], $goneWordIds, true)
            && (!isset($sectionMap[(int)$o['ComponentId']]) || in_array($sectionMap[(int)$o['ComponentId']], $styled, true)
                || ($o['LyricsId'] !== null && (int)$o['LyricsId'] !== $g['id'])
                || ($o['LyricLineId'] !== null && !isset($map[(int)$o['LyricLineId']])))) !== [];
        $moveWords = $goneWords !== [] && $timingOk && !$styleStays && (!$wordParts || $bundleOpen);
        $moveBundle = $bundleOpen && (!$wordParts || $moveWords);

        /* Line timings: the other copy keeps its own. */
        if ($timed($from) && ($timingOk || !$keptHasTiming)) {
            $steps = [];
            foreach ($map as $a => $b) {
                $l = $from[$a];
                $steps[] = $run('UPDATE `tblLyricLines` SET `StartTimeMs` = ?, `EndTimeMs` = ?, `MetaJson` = COALESCE(`MetaJson`, ?) WHERE `Id` = ?',
                    'sssi', $l['StartTimeMs'], $l['EndTimeMs'], $l['MetaJson'], $b);
            }
            $steps[] = $run('UPDATE `tblLyrics` `k` JOIN `tblLyrics` `g` ON `g`.`Id` = ? SET `k`.`HasTiming` = GREATEST(`k`.`HasTiming`, `g`.`HasTiming`)
                WHERE `k`.`Id` = ?', 'ii', $g['id'], $k['id']);
            if ($timingOk) {
                array_push($out['run'], ...$steps);
                $say('copy', 'Line timings', 'line_timings');
            } else {
                $ask('line_timings', 'Line timings', $another, [$from, $map], ['run' => $steps]);
            }
        } elseif (array_filter(array_keys($map), static fn(int $a): bool => $timed([$from[$a]])
                && [$from[$a]['StartTimeMs'], $from[$a]['EndTimeMs']] !== [$to[$map[$a]]['StartTimeMs'], $to[$map[$a]]['EndTimeMs']]) !== []) {
            /* Only where they differ: the same timings leave nothing behind (#2572). */
            $say('stay', 'Line timings', 'line_timings');
        }
        /* Word timings, which may carry singing parts on words with them. */
        $wordSteps = [];
        foreach ($goneWords as $w) {
            $wordSteps[] = $run('UPDATE `tblLyricWords` SET `LineId` = ? WHERE `Id` = ?', 'ii', $map[(int)$w['LineId']], (int)$w['Id']);
        }
        $wordSteps[] = $run('UPDATE `tblLyrics` `k` JOIN `tblLyrics` `g` ON `g`.`Id` = ? SET `k`.`HasWordTiming` = GREATEST(`k`.`HasWordTiming`, `g`.`HasWordTiming`),
            `k`.`HasSyllableTiming` = GREATEST(`k`.`HasSyllableTiming`, `g`.`HasSyllableTiming`) WHERE `k`.`Id` = ?', 'ii', $g['id'], $k['id']);
        /* The copy that loses them says what it still has (#2572); its line timings stay. */
        $wordSteps[] = $run('UPDATE `tblLyrics` SET
              `HasTiming` = EXISTS (SELECT 1 FROM `tblLyricLines` WHERE `LyricsId` = ? AND `StartTimeMs` IS NOT NULL),
              `HasWordTiming` = EXISTS (SELECT 1 FROM `tblLyricWords` `w` JOIN `tblLyricLines` `l` ON `l`.`Id` = `w`.`LineId`
                  WHERE `l`.`LyricsId` = ? AND `w`.`StartTimeMs` IS NOT NULL)'
            . ($has('tblLyricSyllables') ? ', `HasSyllableTiming` = EXISTS (SELECT 1 FROM `tblLyricSyllables` `y`
                  JOIN `tblLyricWords` `w` ON `w`.`Id` = `y`.`WordId` JOIN `tblLyricLines` `l` ON `l`.`Id` = `w`.`LineId`
                  WHERE `l`.`LyricsId` = ' . (int)$g['id'] . ' AND `y`.`StartTimeMs` IS NOT NULL)' : '')
            . ' WHERE `Id` = ?', 'iii', $g['id'], $g['id'], $g['id']);
        $askWords = !$moveWords && $goneWords !== [] && !$keptHasTiming && !$styleStays && (!$wordParts || $bundleOpen);
        if ($moveWords) {
            array_push($out['run'], ...$wordSteps);
            foreach ($goneWords as $w) { $wordsMove[(int)$w['Id']] = true; }
            $say('copy', 'Word timings', 'word_timings');
        }
        /* Singing parts, phrase spans, word parts, rounds and voices: all or none. */
        $partSteps = [];
        if ($moveBundle || ($askWords && $wordParts)) {
            $partSteps[] = $run('UPDATE `tblVocalParts` SET `LyricsId` = ? WHERE `LyricsId` = ?', 'ii', $k['id'], $g['id']);
            foreach (['tblLyricLineVocalParts', 'tblLyricLineVocalSpans'] as $table) {
                if (!$has($table)) { continue; }
                foreach ($rows("SELECT `Id`, `LineId` FROM `{$table}` WHERE `LineId` IN (" . $in($goneLines) . ')') as $r) {
                    $partSteps[] = $run("UPDATE `{$table}` SET `LineId` = ?, `LyricsId` = ? WHERE `Id` = ?", 'iii',
                        $map[(int)$r['LineId']], $k['id'], (int)$r['Id']);
                }
            }
            if ($wordParts) {
                $partSteps[] = $run('UPDATE `tblLyricWordVocalParts` SET `LyricsId` = ? WHERE `LyricsId` = ?', 'ii', $k['id'], $g['id']);
            }
            $onto = static fn(mixed $line): ?int => $line === null ? null : ($map[(int)$line] ?? null);
            foreach ($rounds as $r) {
                $partSteps[] = $run('UPDATE `tblLyricRounds` SET `LyricsId` = ?, `StartLineId` = ?, `EndLineId` = ?, `CodaStartLineId` = ?,
                    `CodaEndLineId` = ? WHERE `Id` = ?', 'iiiiii', $k['id'], $onto($r['StartLineId']), $onto($r['EndLineId']),
                    $onto($r['CodaStartLineId']), $onto($r['CodaEndLineId']), (int)$r['Id']);
                foreach ($rows('SELECT `Id`, `StartLineId`, `EndLineId` FROM `tblLyricRoundVoices` WHERE `RoundId` = ?', 'i', (int)$r['Id']) as $v) {
                    $partSteps[] = $run('UPDATE `tblLyricRoundVoices` SET `StartLineId` = ?, `EndLineId` = ? WHERE `Id` = ?', 'iii',
                        $onto($v['StartLineId']), $onto($v['EndLineId']), (int)$v['Id']);
                }
            }
        }
        if ($moveBundle) {
            array_push($out['run'], ...$partSteps);
            $say('copy', 'Singing parts and rounds', 'parts');
            $partSteps = [];
        }
        if ($askWords) {
            $ask('word_timings', $wordParts ? 'Word timings and singing parts' : 'Word timings', $another,
                [array_column($goneWords, 'Id'), $map], ['run' => array_merge($wordSteps, $partSteps)]);
        }

        $lineTexts($g, $k, $map, true);
        /* The documents the words were read from. */
        if ($has('tblLyricsSourceDocuments')
            && $rows('SELECT 1 FROM `tblLyricsSourceDocuments` WHERE `LyricsId` = ? LIMIT 1', 'i', $g['id']) !== []) {
            if ($rows('SELECT 1 FROM `tblLyricsSourceDocuments` WHERE `LyricsId` = ? LIMIT 1', 'i', $k['id']) === []) {
                $out['run'][] = $run('UPDATE `tblLyricsSourceDocuments` SET `LyricsId` = ? WHERE `LyricsId` = ?', 'ii', $k['id'], $g['id']);
                $say('copy', 'Source documents', 'source_documents');
            } else {
                $say('stay', 'Source documents', 'source_documents');
            }
        }
    }

    /* Sections of the shown words: names, languages, work, presenter notes, chords. */
    $goneById = array_column($goneSections, null, 'id');
    $keptById = array_column($keptSections, null, 'id');
    $changes = [];   /* kept section id => the keys to write */
    foreach ($main['sections'] ?? [] as $a => $b) {
        $from = $goneById[$a] ?? null;
        $into = $keptById[$b] ?? null;
        if ($from === null || $into === null) { continue; }
        $label = $from['label'] ?? null;
        if (!$blank($label) && (string)$label !== (string)($into['label'] ?? '')) {
            if (!$blank($into['label'] ?? null)) {
                $say('stay', "Section names: {$label}", 'section_names');
            } elseif ($from['type'] !== $into['type'] || $wordsGuarded) {
                $ask('section_names', 'Section names', implode('; ', array_filter([
                        $from['type'] !== $into['type'] ? 'the sections are of different types' : '', $wordsGuarded ? $guarded : ''])),
                    [$b, $label], ['changes' => [$b => ['label' => $label]], 'unconfirm' => $wordsGuarded]);
            } else {
                $changes[$b]['label'] = $label;
                $say('copy', 'Section names', 'section_names');
            }
        }
        $work = $from['sourceWorkId'] ?? null;
        if ($work !== null && $work !== ($into['sourceWorkId'] ?? null)) {
            if (($into['sourceWorkId'] ?? null) === null) {
                $changes[$b]['sourceWorkId'] = $work;
                $say('copy', 'The work a section comes from', 'source_work');
            } else {
                $say('stay', duplicateMergeWorkLabel($db, [$work]), 'source_work');
            }
        }
        if ($from['language'] !== null && $from['language'] !== $into['language']) {
            if ($into['language'] !== null) {
                $say('stay', "Section languages: {$from['language']}", 'section_languages');
            } elseif (!$sameLanguage) {
                $ask('section_languages', 'Section languages', 'the two songs are not in the same language', [$b, $from['language']],
                    ['changes' => [$b => ['language' => $from['language']]]]);
            } else {
                $changes[$b]['language'] = $from['language'];
                $say('copy', 'Section languages', 'section_languages');
            }
        }
        foreach ($from['lines'] as $i => $_) {
            $theirs = $from['languages'][$i] ?? null;
            if ($theirs === null || ($into['languages'][$i] ?? null) === $theirs) { continue; }
            if (($into['languages'][$i] ?? null) !== null) { $say('stay', "Line languages: {$theirs}", 'line_languages'); continue; }
            if (!$sameLanguage) {
                $ask('line_languages', 'Line languages', 'the two songs are not in the same language', [$b, $i, $theirs],
                    ['changes' => [$b => ['languages' => [$i => $theirs]]]]);
                continue;
            }
            $changes[$b]['languages'][$i] = $theirs;
            $say('copy', 'Line languages', 'line_languages');
        }
        foreach ($from['lines'] as $i => $_) {
            $note = $from['notes'][$i] ?? null;
            if ($note === null || ($into['notes'][$i] ?? null) !== null) { continue; }
            $changes[$b]['notes'][$i] = $note;
            $say('copy', 'Presenter notes', 'notes');
        }
    }
    /* Shown words paired only line by line: everything that would be copied is asked about. */
    $asked = ['label' => [], 'sourceWorkId' => [], 'language' => []];
    foreach ($twin['sections'] ?? [] as $a => $b) {
        $from = $goneById[$a] ?? null;
        $into = $keptById[$b] ?? null;
        if ($from === null || $into === null) { continue; }
        if (!$blank($from['label'] ?? null) && $blank($into['label'] ?? null)) {
            $ask('section_names', 'Section names', implode('; ', array_filter([$partial, $wordsGuarded ? $guarded : ''])),
                [$b, $from['label']], ['changes' => [$b => ['label' => $from['label']]], 'unconfirm' => $wordsGuarded]);
            $asked['label'][] = $from['label'];
        }
        if (($from['sourceWorkId'] ?? null) !== null && ($into['sourceWorkId'] ?? null) === null) {
            $ask('source_work', 'The work a section comes from', $partial, [$b, $from['sourceWorkId']],
                ['changes' => [$b => ['sourceWorkId' => $from['sourceWorkId']]]]);
            $asked['sourceWorkId'][] = $from['sourceWorkId'];
        }
        if ($from['language'] !== null && $into['language'] === null) {
            $ask('section_languages', 'Section languages', $partial, [$b, $from['language']],
                ['changes' => [$b => ['language' => $from['language']]]]);
            $asked['language'][] = $from['language'];
        }
    }
    /* Line id => its section and place in it. */
    $placeOf = static function (array $sections): array {
        $out = [];
        foreach ($sections as $c) {
            foreach ($c['lineIds'] as $i => $id) { $out[(int)$id] = [(int)$c['id'], $i]; }
        }
        return $out;
    };
    $goneAt = $placeOf($goneSections);
    $keptAt = $placeOf($keptSections);
    foreach ($twin['lines'] ?? [] as $a => $b) {
        [$fromId, $i] = $goneAt[$a] ?? [0, 0];
        [$intoId, $j] = $keptAt[$b] ?? [0, 0];
        if ($fromId === 0 || $intoId === 0) { continue; }
        $note = $goneById[$fromId]['notes'][$i] ?? null;
        if ($note !== null && ($keptById[$intoId]['notes'][$j] ?? null) === null) {
            $ask('notes', 'Presenter notes', $partial, [$b, $note], ['changes' => [$intoId => ['notes' => [$j => $note]]]]);
        }
        $theirs = $goneById[$fromId]['languages'][$i] ?? null;
        if ($theirs !== null && ($keptById[$intoId]['languages'][$j] ?? null) === null) {
            $ask('line_languages', 'Line languages', $partial, [$b, $theirs], ['changes' => [$intoId => ['languages' => [$j => $theirs]]]]);
        }
    }
    /* Shown words that are not the same, and stay: what their sections say stays too. */
    if ($main === null && !$words['moveIn']) {
        foreach (['label' => ['Section names', 'section_names'], 'sourceWorkId' => ['The work a section comes from', 'source_work'],
                'language' => ['Section languages', 'section_languages']] as $key => [$name, $kind]) {
            $theirs = array_filter(array_column($goneSections, $key), static fn(mixed $v): bool => !$blank($v));
            $only = array_values(array_unique(array_diff($theirs, array_column($keptSections, $key), $asked[$key])));
            if ($only !== []) { $say('stay', $key === 'sourceWorkId' ? duplicateMergeWorkLabel($db, $only) : $name . ': ' . implode(', ', $only), $kind); }
        }
    }
    $out['sections'] = ['song' => $survivor, 'changes' => $changes, 'chords' => $words['chordsOnto']];

    /* Slide styles and imported slide settings follow a section that is certainly the same. */
    foreach ($words['moveIn'] ? [] : $styles as $r) {
        $section = $sectionMap[(int)$r['ComponentId']] ?? 0;
        $version = $r['LyricsId'] === null ? null : ($versionMap[(int)$r['LyricsId']] ?? 0);
        $line = $r['LyricLineId'] === null ? null : ($lineMap[(int)$r['LyricLineId']] ?? 0);
        if ($section === 0 || in_array($section, $styled, true) || $version === 0 || $line === 0
            || ($r['LyricWordId'] !== null && !isset($wordsMove[(int)$r['LyricWordId']]))) {
            $say('stay', 'Slide styles', 'slide_styles');
            continue;
        }
        $out['run'][] = $run('UPDATE `tblPresentationSlideOverrides` SET `ComponentId` = ?, `LyricsId` = ?, `LyricLineId` = ? WHERE `Id` = ?',
            'iiii', $section, $version, $line, (int)$r['Id']);
        $say('copy', 'Slide styles', 'slide_styles');
    }
    if ($sectionMap !== [] && $has('tblPresentationFormatFidelity')) {
        $taken = array_map('intval', array_column($rows('SELECT DISTINCT `ComponentId` AS c FROM `tblPresentationFormatFidelity` WHERE `ComponentId` IN ('
            . $in($sectionMap) . ')'), 'c'));
        foreach ($rows('SELECT `Id`, `ComponentId` FROM `tblPresentationFormatFidelity` WHERE `ComponentId` IN (' . $in(array_keys($sectionMap)) . ')') as $r) {
            $section = $sectionMap[(int)$r['ComponentId']];
            if (in_array($section, $taken, true)) { $say('stay', 'Imported slide settings', 'slide_settings'); continue; }
            $out['run'][] = $run('UPDATE `tblPresentationFormatFidelity` SET `ComponentId` = ? WHERE `Id` = ?', 'ii', $section, (int)$r['Id']);
            $say('copy', 'Imported slide settings', 'slide_settings');
        }
    }

    if (!$words['moveIn'] && $has('tblPresentationFormatFidelity')) {
        $unpaired = array_diff(array_column($goneSections, 'id'), array_keys($sectionMap));
        if ($unpaired !== [] && $rows('SELECT 1 FROM `tblPresentationFormatFidelity` WHERE `ComponentId` IN (' . $in($unpaired) . ') LIMIT 1') !== []) {
            $say('stay', 'Imported slide settings', 'slide_settings');
        }
    }

    /* Named running orders count sections by place, so both songs need the very same sections.
       When the words move, the orders move with them (duplicate_merge_words.php). */
    if (!$words['moveIn'] && $has('tblSongArrangements')) {
        $same = $main !== null && count($keptSections) === count($goneSections)
            && array_column($keptSections, 'lines') === array_column($goneSections, 'lines');
        $keptHasOrder = $rows('SELECT 1 FROM `tblSongArrangements` WHERE `SongId` = ? LIMIT 1', 's', $survivor) !== [];
        foreach ($rows('SELECT d.`Id`, d.`Name`, EXISTS (SELECT 1 FROM `tblSongArrangements` k WHERE k.`SongId` = ? AND k.`Name` = d.`Name`) AS Taken
                FROM `tblSongArrangements` d WHERE d.`SongId` = ?', 'ss', $survivor, $duplicate) as $r) {
            if (!$same || (int)$r['Taken'] === 1) { $say('stay', "Running order \"{$r['Name']}\"", 'running_order'); continue; }
            $out['run'][] = $run('UPDATE `tblSongArrangements` SET `SongId` = ?' . ($keptHasOrder ? ', `IsDefault` = 0' : '')
                . ' WHERE `Id` = ?', 'si', $survivor, (int)$r['Id']);
            $say('copy', "Running order \"{$r['Name']}\"", 'running_order');
        }
        if (!$blank($d['ArrangementJson']) && (string)$d['ArrangementJson'] !== (string)($s['ArrangementJson'] ?? '')) {
            if ($blank($s['ArrangementJson']) && $same) {
                $ask('main_order', 'The main running order', 'it changes the order people see the sections in', (string)$d['ArrangementJson'],
                    ['run' => [$run('UPDATE `tblSongs` SET `ArrangementJson` = ? WHERE `SongId` = ?', 'ss', $d['ArrangementJson'], $survivor)]]);
            } else {
                $say('stay', 'The main running order', 'main_order');
            }
        }
    }

    if ($words['chordsOnto'] !== []) { $say('copy', 'Chords', 'chords', count($words['chordsOnto'])); }
    $chords = $words['chordsAsk'];
    if ($chords['from'] > 0) {
        $n = count($chords['onto']);
        $does = ['chords' => $chords];
        if ($chords['setKey'] !== '') {
            $does['run'] = [$run('UPDATE `tblSongKeys` SET `OriginalKey` = ? WHERE `SongId` = ?', 'ss', $chords['setKey'], $survivor)];
            $does['unstay'] = ['Key'];
        }
        $ask('chords', 'Chords on ' . $n . ($n === 1 ? ' line' : ' lines'), $chords['why'], [$chords['onto'], $chords['setKey']], $does);
    }
    duplicateMergeKeyPlan($db, $survivor, $duplicate, array_filter($kept, 'duplicateMergeHasChords') !== [], $say, $out['run'], $run, $ask);

    /* Song values. */
    if (!$blank($d['Genre']) && (string)$d['Genre'] !== (string)$s['Genre']) {
        if ($blank($s['Genre'])) {
            $out['run'][] = $run('UPDATE `tblSongs` SET `Genre` = ? WHERE `SongId` = ?', 'ss', $d['Genre'], $survivor);
            $say('copy', 'Genre', 'genre');
        } else {
            $say('stay', "Genre: {$d['Genre']}", 'genre');
        }
    }
    /* The licence needed for the words and for the music: asked only when the kept song names
       none and the other's key is still a licence type; otherwise listed. */
    $licences = ed2_songRightsFacts($db, [$survivor, $duplicate]);
    foreach (['lyrics' => 'words', 'music' => 'music'] as $part => $of) {
        $key = $licences[$duplicate][$part] ?? null;
        if ($blank($key) || $key === ($licences[$survivor][$part] ?? null)) { continue; }
        if ($blank($licences[$survivor][$part] ?? null) && in_array((string)$key, licenceTypeKeys($db), true)) {
            $ask("licence_{$part}", "Licence needed for the {$of}: {$key}",
                'a yes adds a licence requirement to the song you keep, which has no effect until that rule is switched on', (string)$key,
                ['run' => [static function () use ($db, $survivor, $part, $key, $userId): void {
                    ed2_songRightsFactApply($db, $survivor, $part, (string)$key, $userId);
                }]]);
        } else {
            $say('stay', "Licence needed for the {$of}: {$key}", "licence_{$part}");
        }
    }
    if (!$blank($d['Subtitle']) && (string)$d['Subtitle'] !== (string)$s['Subtitle']) {
        if ($blank($s['Subtitle'])) {
            $ask('subtitle', "Subtitle: {$d['Subtitle']}", 'the song you keep has none', (string)$d['Subtitle'],
                ['run' => [$run('UPDATE `tblSongs` SET `Subtitle` = ? WHERE `SongId` = ?', 'ss', $d['Subtitle'], $survivor)]]);
        } else {
            $say('stay', "Subtitle: {$d['Subtitle']}", 'subtitle');
        }
    }
    if (!$blank($d['Upc']) && (string)$d['Upc'] !== (string)$s['Upc']) {
        if ($blank($s['Upc']) && $blank($s['Isrc'])) {
            $out['run'][] = $run('UPDATE `tblSongs` SET `Upc` = ? WHERE `SongId` = ?', 'ss', $d['Upc'], $survivor);
            $say('copy', 'UPC barcode number', 'upc');
        } else {
            $say('stay', "UPC barcode number: {$d['Upc']}", 'upc');
        }
    }
    $language = (string)$d['Language'];
    if ($language !== 'und' && $language !== '' && !$sameLanguage) {
        if ((string)$s['Language'] !== 'und') {
            $say('stay', "Song language: {$language}", 'language');
        } else {
            /* The editor's path: the title follows its new language (D-232). */
            $set = static function () use ($db, $survivor, $language, $userId): void {
                duplicateMergeRun($db, 'UPDATE `tblSongs` SET `Language` = ? WHERE `SongId` = ?', 'ss', $language, $survivor);
                songTitlesFollowLanguage($db, [$survivor => 'und'], [], $userId);
            };
            if ($main === null) {
                $ask('language', "Song language: {$language}", 'the two songs do not have the same words', $language, ['run' => [$set]]);
            } else {
                $out['run'][] = $set;
                $say('copy', 'Song language', 'language');
            }
        }
    }

    duplicateMergeLinkedPlan($db, $survivor, $duplicate, $userId, $say, $out['late'], $ask, $out['held'], $out['holdersStay']);

    $out['kinds'] = [];   /* line => its fixed kind word */
    foreach ($count as $to => $list) {
        foreach ($list as $what => $n) {
            $line = $n > 1 ? "{$what} ({$n})" : (string)$what;
            $out[$to][] = $line;
            $out['kinds'][$line] = $kindOf[$what];
        }
    }
    foreach (['titles' => 'field_altTitles', 'holders' => 'field_copyright'] as $what => $kind) {
        if ($out['held'][$what] !== '') { $out['kinds'][$out['held'][$what]] = $kind; }
    }
    foreach ($asks as $kind => $a) {
        /* No commas: the page sends the keys as one comma-separated field. */
        /* Data that cannot be written as JSON throws, and nothing is merged (#2572): without it
           every question of a kind would get the same key. */
        $key = $kind . ':' . substr(sha1(json_encode([$a['data'], array_keys($a['why'])], JSON_THROW_ON_ERROR)), 0, 12);
        $label = $a['n'] > 1 ? "{$a['label']} ({$a['n']})" : $a['label'];
        $out['kinds'][$label] = (string)$kind;
        $out['ask'][] = ['key' => $key, 'kind' => (string)$kind, 'label' => $label, 'why' => implode('; ', array_keys($a['why']))];
        $out['asks'][$key] = ['label' => $label, 'kind' => (string)$kind] + $a;
    }
    return $out;
}

/**
 * What the merge screen needs before it merges: the arriving files and chords (D-236), and
 * the details it must ask about (D-238). Reads only. A chord question's arriving chords are
 * listed as if accepted, each marked with the question's key (`detail`), so the screen can
 * leave them out when the answer is no.
 *
 * @return array<string,mixed> `{musicConfirmed, removedMusicConfirmed, arriving, details}`, or
 *   duplicateMergeUnreadable()'s refusal (`ok` false, `status`, `reason`, `error`).
 */
function duplicateMergePreview(\mysqli $db, string $survivor, string $duplicate, ?int $userId): array
{
    $none = ['musicConfirmed' => false, 'removedMusicConfirmed' => false, 'arriving' => [],
        'details' => ['copy' => [], 'ask' => [], 'stay' => []]];
    if ($survivor === '' || $survivor === $duplicate) { return $none; }
    /* @deleted-visible: a merge reads both songs whatever their state.
       @disabled-visible: the same, whatever their songbook. */
    if (count(duplicateMergeRows($db, 'SELECT `SongId` FROM `tblSongs` WHERE `SongId` IN (?, ?)', 'ss', $survivor, $duplicate)) !== 2) {
        return $none;
    }
    $words = duplicateMergeWordsPlan($db, $survivor, $duplicate);
    try {
        $plan = duplicateMergeDetailsPlan($db, $survivor, $duplicate, $words, $userId);
    } catch (\JsonException $e) {
        return duplicateMergeUnreadable($e);
    }
    $out = $none;
    $out['details'] = duplicateMergeDetailsPublic($plan['copy'], $plan['ask'], duplicateMergeStayEitherWay($plan, $words),
        duplicateMergeKinds($plan, $words));
    if (duplicateMergeMusicConfirmed($db, $survivor)) {
        $chords = $words['chordsAsk'];
        if ($chords['from'] > 0) { $words['chordsFrom'] = $chords['from']; }
        $key = '';
        foreach ($plan['ask'] as $q) {
            if ($q['kind'] === 'chords') { $key = $q['key']; }
        }
        $out['musicConfirmed'] = true;
        $out['removedMusicConfirmed'] = duplicateMergeMusicConfirmed($db, $duplicate);
        $out['arriving'] = array_map(static fn(array $a): array => $chords['from'] > 0 && str_starts_with($a['key'], "chords:{$chords['from']}:")
            ? $a + ['detail' => $key] : $a, duplicateMergeArriving($db, $duplicate, $words));
    }
    return $out;
}

/**
 * Apply the answers: what was accepted joins what will be copied, and the rest joins what
 * stays. A question not in `$accepted` is a "no".
 *
 * @param array<string,mixed> $plan from duplicateMergeDetailsPlan()
 * @param list<string> $accepted question keys
 * @return array<string,mixed> the plan, with no question left. `chords` is the accepted chord
 *   question (or null) and `unconfirm` says the words confirmation must go.
 */
function duplicateMergeDetailsChoose(array $plan, array $accepted): array
{
    $plan['chords'] = null;
    $plan['unconfirm'] = false;
    $plan['rights'] = [];   /* part of the song => the licence key it was given */
    foreach ($plan['asks'] as $key => $a) {
        if (!in_array($key, $accepted, true)) {
            /* Chords that stay are already listed line by line, so their heading is not repeated. */
            if ($a['kind'] !== 'chords') { $plan['stay'][] = $a['label']; }
            continue;
        }
        $plan['copy'][] = $a['label'];
        array_push($plan['run'], ...$a['run']);
        array_push($plan['late'], ...$a['late']);
        $plan['sections']['changes'] = array_replace_recursive($plan['sections']['changes'], $a['changes']);
        $plan['stay'] = duplicateMergeUnstay($plan['stay'], $a['unstay']);
        if ($a['chords'] !== null) {
            $plan['chords'] = $a['chords'];
            $plan['sections']['chords'] = $a['chords']['onto'];
        }
        $plan['unconfirm'] = $plan['unconfirm'] || $a['unconfirm'];
        if (str_starts_with($a['kind'], 'licence_')) { $plan['rights'][substr($a['kind'], 8)] = (string)$a['data'][0]; }
    }
    $plan['asks'] = [];
    return $plan;
}

/**
 * Line => fixed kind word, for every line a merge can list: the details', and the lyric lines
 * and chords that stay.
 *
 * @return array<string,string>
 */
function duplicateMergeKinds(array $plan, array $words): array
{
    return $plan['kinds'] + array_fill_keys($words['lostLines'], 'words') + array_fill_keys($words['chordsLost'], 'chords');
}

/**
 * The plan as the page and the API show it.
 *
 * @param array<string,string> $kinds from duplicateMergeKinds()
 * @return array{copy:list<array{kind:string,label:string}>, ask:list<array<string,string>>, stay:list<array{kind:string,label:string}>}
 */
function duplicateMergeDetailsPublic(array $copy, array $ask, array $stay, array $kinds): array
{
    $of = static fn(array $list): array => array_map(
        static fn(string $label): array => ['kind' => in_array($kinds[$label] ?? '', DUPLICATE_MERGE_KINDS, true) ? $kinds[$label] : 'other', 'label' => $label], array_values($list));
    return ['copy' => $of($copy), 'ask' => array_values($ask), 'stay' => $of($stay)];
}

/**
 * Singing parts on lines that certainly pair: asked, and only when the version has no rounds
 * and no parts on words, the kept version has none of its own, and every line a part is on
 * pairs.
 */
function duplicateMergeTwinParts(\mysqli $db, array $g, array $k, array $map, \Closure $run, \Closure $ask, string $why): void
{
    $has = static fn(string $t): bool => duplicateMergeTableExists($db, $t);
    if (!$has('tblVocalParts')) { return; }
    $any = static fn(string $table, int $lyricsId): bool => $has($table)
        && duplicateMergeRows($db, "SELECT 1 FROM `{$table}` WHERE `LyricsId` = ? LIMIT 1", 'i', $lyricsId) !== [];
    if (!$any('tblVocalParts', $g['id']) || $any('tblVocalParts', $k['id']) || $any('tblLyricRounds', $g['id'])
        || $any('tblLyricRounds', $k['id']) || $any('tblLyricWordVocalParts', $g['id'])) {
        return;
    }
    $steps = [$run('UPDATE `tblVocalParts` SET `LyricsId` = ? WHERE `LyricsId` = ?', 'ii', $k['id'], $g['id'])];
    $data = [];
    foreach (['tblLyricLineVocalParts', 'tblLyricLineVocalSpans'] as $table) {
        if (!$has($table)) { continue; }
        foreach (duplicateMergeRows($db, "SELECT `Id`, `LineId` FROM `{$table}` WHERE `LyricsId` = ? ORDER BY `Id`", 'i', $g['id']) as $r) {
            if (!isset($map[(int)$r['LineId']])) { return; }
            $steps[] = $run("UPDATE `{$table}` SET `LineId` = ?, `LyricsId` = ? WHERE `Id` = ?", 'iii', $map[(int)$r['LineId']], $k['id'], (int)$r['Id']);
            $data[] = [$table, (int)$r['Id'], $map[(int)$r['LineId']]];
        }
    }
    if ($data !== []) { $ask('parts', 'Singing parts', $why, $data, ['run' => $steps]); }
}

/**
 * What a version that stays, and is not the same as the kept one, takes with it unlisted elsewhere.
 * `$keptId` is the kept song's version from the same source: line timings it already has, on the
 * same words, are not left behind (#2572).
 */
function duplicateMergeVersionStays(\mysqli $db, int $lyricsId, \Closure $say, ?int $keptId = null): void
{
    $timed = static fn(int $id): array => array_map('serialize', duplicateMergeRows($db, 'SELECT `LineText`, `StartTimeMs`, `EndTimeMs`
        FROM `tblLyricLines` WHERE `LyricsId` = ? AND (`StartTimeMs` IS NOT NULL OR `EndTimeMs` IS NOT NULL)', 'i', $id));
    $have = $keptId === null ? [] : array_count_values($timed($keptId));
    foreach (array_count_values($timed($lyricsId)) as $line => $n) {
        if ($n > ($have[$line] ?? 0)) {
            $say('stay', 'Line timings', 'line_timings');
            break;
        }
    }
    if (duplicateMergeTableExists($db, 'tblLyricsSourceDocuments')
        && duplicateMergeRows($db, 'SELECT 1 FROM `tblLyricsSourceDocuments` WHERE `LyricsId` = ? LIMIT 1', 'i', $lyricsId) !== []) {
        $say('stay', 'Source documents', 'source_documents');
    }
}

/**
 * What to list as left on the other copy, on top of the words and the marks on its lines
 * (those are listed by comparing what each song holds after the merge).
 *
 * @param array{stay:list<string>} $plan from duplicateMergeDetailsChoose()
 * @return list<string>
 */
function duplicateMergeDetailsLeft(array $plan): array
{
    return array_values(array_filter($plan['stay'],
        static fn(string $what): bool => !preg_match('/^(Line translations|Notes on lines)( \(\d+\))?$/', $what)));
}

/**
 * Key, tempo and time signature (one tblSongKeys row a song). Where the kept song has no
 * row, the other copy's row moves with the merge's other records; that is only right when
 * the kept song has no chords of its own for the key to describe.
 */
function duplicateMergeKeyPlan(\mysqli $db, string $survivor, string $duplicate, bool $keptChords, \Closure $say, array &$later,
    \Closure $run, \Closure $ask): void
{
    if (!duplicateMergeTableExists($db, 'tblSongKeys')) { return; }
    $of = static fn(string $id): ?array => duplicateMergeRows($db,
        'SELECT `OriginalKey`, `Tempo`, `TimeSignature` FROM `tblSongKeys` WHERE `SongId` = ?', 's', $id)[0] ?? null;
    $s = $of($survivor);
    $d = $of($duplicate);
    if ($d === null) { return; }
    $key = trim((string)$d['OriginalKey']);
    if ($s === null) {
        if (!$keptChords || $key === '') { $say('copy', 'Key, tempo and time signature', 'key'); return; }
        /* A row of its own stops the other copy's row (and its key) moving across. */
        $later[] = $run('INSERT INTO `tblSongKeys` (`SongId`, `Tempo`, `TimeSignature`) VALUES (?, ?, ?)',
            'sis', $survivor, $d['Tempo'], $d['TimeSignature']);
        $say('copy', 'Tempo and time signature', 'tempo');
        $ask('key', "Key: {$key}", 'the chords of the song you keep will be shown as this key', $key,
            ['late' => [$run('UPDATE `tblSongKeys` SET `OriginalKey` = ? WHERE `SongId` = ?', 'ss', $key, $survivor)]]);
        return;
    }
    if ($d['Tempo'] !== null && $d['Tempo'] !== $s['Tempo']) {
        if ($s['Tempo'] === null) {
            $later[] = $run('UPDATE `tblSongKeys` SET `Tempo` = ? WHERE `SongId` = ?', 'is', (int)$d['Tempo'], $survivor);
            $say('copy', 'Tempo', 'tempo');
        } else {
            $say('stay', "Tempo: {$d['Tempo']}", 'tempo');
        }
    }
    if ($key !== '' && $key !== trim((string)$s['OriginalKey'])) {
        if (trim((string)$s['OriginalKey']) !== '') {
            $say('stay', "Key: {$key}", 'key');
        } elseif ($keptChords) {
            $ask('key', "Key: {$key}", 'the chords of the song you keep will be shown as this key', $key,
                ['late' => [$run('UPDATE `tblSongKeys` SET `OriginalKey` = ? WHERE `SongId` = ?', 'ss', $key, $survivor)]]);
        } else {
            $later[] = $run('UPDATE `tblSongKeys` SET `OriginalKey` = ? WHERE `SongId` = ?', 'ss', $key, $survivor);
            $say('copy', 'Key', 'key');
        }
    }
    if ($d['TimeSignature'] !== $s['TimeSignature'] && $d['TimeSignature'] !== '4/4') {
        /* 4/4 is what an unanswered field holds, so it cannot be told apart. */
        if ($s['TimeSignature'] === '4/4') {
            $ask('time_signature', "Time signature: {$d['TimeSignature']}", 'the song you keep says 4/4, which may only be the default',
                $d['TimeSignature'], ['run' => [$run('UPDATE `tblSongKeys` SET `TimeSignature` = ? WHERE `SongId` = ?', 'ss', $d['TimeSignature'], $survivor)]]);
        } else {
            $say('stay', "Time signature: {$d['TimeSignature']}", 'time_signature');
        }
    }
}

/**
 * The details linked songs share, decided by the same rule that copies them between
 * linked songs (linkedDetailsPlan(): offered, and ticked). No second rule here.
 */
function duplicateMergeLinkedPlan(\mysqli $db, string $survivor, string $duplicate, ?int $userId, \Closure $say, array &$later, \Closure $ask,
    array $held, bool &$holdersStay): void
{
    /* A copyright line that names the holder rows, and the wording and years beside them. */
    $withHolders = static fn(array $value): string => $held['holders']
        . duplicateMergeValueText('copyright', ['holders' => []] + $value);
    $loaded = linkedDetailsLoad($db, [$survivor, $duplicate]);
    $source = $loaded['songs'][$duplicate] ?? null;
    $target = $loaded['songs'][$survivor] ?? null;
    if ($source === null || $target === null) { return; }
    $target['answers'] = ['against' => $duplicate] + linkedDetailsAnswer($source, $target, $loaded['translations'], $loaded['answers']);
    $plan = linkedDetailsPlan($source, [$target], null)[$survivor] ?? [];
    foreach (linkedDetailsFields() as $field) {
        $key = $field['key'];
        $r = $plan[$key] ?? null;
        if ($r === null || !in_array($key, DUPLICATE_MERGE_LINKED_FIELDS, true)) { continue; }
        $sure = in_array($r['action'], ['fill', 'add'], true);
        $offer = isset($r['offers']['fill']) ? 'fill' : (isset($r['offers']['add']) ? 'add' : null);
        if (!$sure && $offer === null) {
            if (!linkedDetailsBlank($key, $source['values'][$key]) && !linkedDetailsSameValue($key, $source, $target)) {
                /* The kept song's own copyright is listed as staying, so no holder row may move:
                   its shown line puts holders ahead of the wording. */
                if ($key === 'copyright') { $holdersStay = true; }
                $say('stay', $key === 'copyright' && $held['holders'] !== '' ? $withHolders($source['values'][$key])
                    : $field['label'] . duplicateMergeValueText($key, $source['values'][$key]), "field_{$key}");
            }
            continue;
        }
        $after = $sure ? $r['after'] : $r['offers'][$offer];
        if ($key === 'copyright') {
            /* The holder rows move with the merge's other records. Replacing them here
               would remove the rows that just arrived, so only the wording is copied. */
            $after['holders'] = $r['before']['holders'];
            if ($after['statement'] === $r['before']['statement'] && $after['years'] === $r['before']['years']) { continue; }
        }
        $step = static function () use ($db, $survivor, $field, $r, $after, $userId): void {
            $removed = [];
            linkedDetailsWrite($db, $survivor, $field, $r['before'], $after, $userId, $removed, false);
        };
        if ($sure) {
            $later[] = $step;
            $say('copy', $field['label'], "field_{$key}");
        } else {
            /* The question names what it decides: the holders and titles too, as their rows follow the answer. */
            $name = $key === 'copyright' && $held['holders'] !== '' ? $withHolders($after) : $field['label'] . duplicateMergeValueText($key,
                $key === 'altTitles' ? array_slice($after, count($r['before'])) : $after);
            $ask("field_{$key}", $name, $r['warning'] ?? 'the two songs may not share this detail',
                $key === 'copyright' ? [$after, $held['holders']] : $after, ['late' => [$step]]);
        }
    }
}

/** A detail's value as it follows its name in a list: ": 1901". '' when there is nothing short to show. */
function duplicateMergeValueText(string $key, mixed $value): string
{
    $text = match (true) {
        is_scalar($value) => (string)$value,
        $key === 'altTitles' => implode(', ', array_column((array)$value, 'title')),
        $key === 'copyright' => implode(', ', array_filter([(string)($value['statement'] ?? ''), (string)($value['years'] ?? ''),
            implode(', ', array_column($value['holders'] ?? [], 'name'))], 'strlen')),
        default => (string)($value['name'] ?? ''),
    };
    return trim($text) === '' ? '' : ": {$text}";
}

/** @param list<int|string> $ids work ids */
function duplicateMergeWorkLabel(\mysqli $db, array $ids): string
{
    $names = !duplicateMergeTableExists($db, 'tblWorks') ? [] : array_column(
        $db->query('SELECT `Title` FROM `tblWorks` WHERE `Id` IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY `Id`')
            ->fetch_all(MYSQLI_ASSOC), 'Title');
    return 'The work a section comes from' . ($names === [] ? '' : ': ' . implode(', ', $names));
}

/**
 * The rows that follow a question's answer rather than moving with the merge's other
 * records: the other copy's alternative titles and copyright holders, named.
 *
 * @return array{titles:string,holders:string}
 */
function duplicateMergeHeld(\mysqli $db, string $duplicate): array
{
    $of = static fn(string $table, string $sql): array => duplicateMergeTableExists($db, $table)
        ? array_column(duplicateMergeRows($db, $sql, 's', $duplicate), 'n') : [];
    $titles = $of('tblSongAlternativeTitles', 'SELECT `Title` AS `n` FROM `tblSongAlternativeTitles` WHERE `SongId` = ? ORDER BY `SortOrder`, `Title`');
    $holders = !duplicateMergeTableExists($db, 'tblPublishers') ? [] : $of('tblSongCopyrightHolders',
        'SELECT p.`Name` AS `n` FROM `tblSongCopyrightHolders` h JOIN `tblPublishers` p ON p.`Id` = h.`PublisherId`
          WHERE h.`SongId` = ? ORDER BY h.`SortOrder`, h.`Id`');
    return ['titles' => $titles === [] ? '' : 'Alternative titles: ' . implode(', ', $titles),
        'holders' => $holders === [] ? '' : 'Copyright (holders: ' . implode(', ', $holders) . ')'];
}

/**
 * Which of those rows stay on the other copy. A "no" keeps them there, even when the
 * question has since gone. Holders also stay when a copyright question was shown but is no
 * longer current (an earlier merge in the run filled it: the first one is used). A question
 * never shown changes nothing.
 *
 * @param list<string> $current the keys of the questions as they are now
 * @return array{titles:bool,holders:bool}
 */
function duplicateMergeHolds(array $shown, array $copy, array $current): array
{
    $of = static fn(array $keys, string $kind): array => array_values(array_filter($keys,
        static fn(string $k): bool => str_starts_with($k, "{$kind}:")));
    $holders = $of($shown, 'field_copyright');
    return ['titles' => array_diff($of($shown, 'field_altTitles'), $copy) !== [],
        'holders' => $holders !== [] && array_intersect($holders, $copy, $current) === []];
}

/** `$stay` without the headings a question covers ("Key" also covers "Key: G"). */
function duplicateMergeUnstay(array $stay, array $names): array
{
    return array_values(array_filter($stay, static fn(string $line): bool => array_filter($names,
        static fn(string $n): bool => $line === $n || str_starts_with($line, "{$n}:")) === []));
}

/**
 * What stays whatever the answers are, for the question box: nothing a question asks about.
 *
 * @return list<string>
 */
function duplicateMergeStayEitherWay(array $plan, array $words): array
{
    $asked = [];
    foreach ($plan['asks'] as $a) {
        $plan['stay'] = duplicateMergeUnstay($plan['stay'], $a['unstay']);
        array_push($asked, ...($a['chords']['lost'] ?? []));
    }
    return array_values(array_unique(array_merge($words['lostLines'], duplicateMergeDetailsLeft($plan),
        array_diff($words['chordsLost'], $asked))));
}

/**
 * Names, languages, work, presenter notes and chords, through the one writer of lines.
 * The sections go back with their ids and the same words, so every line keeps its identity.
 * A key that does not change is left out where the writer keeps what is stored.
 *
 * @param array<int,array<string,mixed>> $changes kept section id => new values
 * @param array<int,mixed> $chords kept line id => chords (D-237)
 */
function duplicateMergeSectionsWrite(\mysqli $db, string $survivor, array $changes, array $chords): void
{
    $sections = [];
    foreach (lyricLinesEditableComponents($db, $survivor) as $c) {
        $new = $changes[$c['id']] ?? [];
        $languages = $c['languages'];
        if (isset($new['languages'])) {
            $languages = array_map(static fn(int $i): mixed => $new['languages'][$i] ?? $c['languages'][$i] ?? null, array_keys($c['lines']));
        }
        $section = ['id' => $c['id'], 'type' => $c['type'], 'number' => $c['number'],
            'language' => $new['language'] ?? $c['language'], 'languages' => $languages, 'lines' => $c['lines']];
        if ($chords !== []) {
            $section['chords'] = array_map(static fn(int $id): mixed => $chords[$id] ?? null, $c['lineIds']);
        }
        if (isset($new['notes'])) {
            $section['notes'] = array_map(static fn(int $i): mixed => $new['notes'][$i] ?? $c['notes'][$i] ?? null, array_keys($c['lines']));
        }
        foreach (['label', 'sourceWorkId'] as $k) {
            if (isset($new[$k])) { $section[$k] = $new[$k]; }
        }
        $sections[] = $section;
    }
    lyricLinesWriteComponents($db, $survivor, $sections);
}

/**
 * The merge has locked both songs before this is called.
 *
 * @param array{run:list<\Closure>, sections:array{song:string,changes:array<int,array<string,mixed>>,chords:array<int,mixed>}} $plan
 */
function duplicateMergeDetailsApply(\mysqli $db, array $plan): void
{
    /* Written first, through the one writer of lines, before the columns below are set. */
    ['song' => $song, 'changes' => $changes, 'chords' => $chords] = $plan['sections'];
    if ($changes !== [] || $chords !== []) { duplicateMergeSectionsWrite($db, $song, $changes, $chords); }
    foreach ($plan['run'] as $step) { $step(); }
}

/** What must wait until the other records have moved. @param array{late:list<\Closure>} $plan */
function duplicateMergeDetailsApplyLate(array $plan): void
{
    foreach ($plan['late'] as $step) { $step(); }
}
