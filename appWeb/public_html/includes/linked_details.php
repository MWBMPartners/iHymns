<?php

declare(strict_types=1);

/* @pd-scope-exempt-file: staff administration of linked song copies (#2441). */

/**
 * iHymns — details shared by the copies of a hymn (#2441)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * When two songbooks hold the same hymn, this says whether their words and
 * their music are the same, and remembers what a person answered about that.
 *
 * DETAILED (plan sections 15.3 to 15.6)
 * --------------------------------------
 * "Same words?" and "same music?" come from two places only: a person's
 * recorded answer about THOSE TWO songs, then a plain fact (identical words,
 * or the same tune record). Never a score: D-183 bars untested scores, so
 * this file calls no scoring function and reads no suggestion.
 * `tblSongLinkAnswers` is written only here, and it is the ONLY thing this file
 * writes: no song detail changes here.
 *
 * linkedDetailsLoad() reads the copies, linkedDetailsCompare() says what differs,
 * and the pure linkedDetailsPlan() says what each tick would change. Preview and
 * apply use the same planner, so a preview cannot promise something else.
 *
 * @link https://github.com/MWBMPartners/iHymns/issues/2441
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_similarity.php';  /* ihymns_sim_words() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_match_index.php'; /* songMatchLoad() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'activity_log.php';     /* logActivity() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_alt_titles.php';  /* songAltTitleIsRedundant() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'identifier_normalize.php'; /* ihymns_canonical_iswc() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'media_language.php';   /* mediaLanguageGroup() */

/** What a person may answer. `unknown` takes an earlier answer away. */
const LINKED_DETAILS_ANSWERS = [
    'words' => ['same', 'altered', 'different', 'unknown'],
    'music' => ['same', 'different', 'unknown'],
];

/** Identical words count as a fact only from this many words up. */
const LINKED_DETAILS_MIN_WORDS = 30;

/** Has the "linked song details" card been run? */
function linkedDetailsAnswersReady(\mysqli $db): bool
{
    return $db->query("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                          AND TABLE_NAME = 'tblSongLinkAnswers' AND COLUMN_NAME = 'HashB'")->fetch_row() !== null;
}

/**
 * What a person looks at when answering, as a short fingerprint. When it
 * changes, the answer no longer counts.
 *
 * @param array $song `lines` (list of lyric lines) and `tuneId`.
 */
function linkedDetailsAnswerHash(array $song, string $kind): string
{
    if ($kind === 'music') {
        return md5('tune:' . max(0, (int)($song['tuneId'] ?? 0)));
    }
    $key = ihymns_sim_words(array_values((array)($song['lines'] ?? [])))['key'];
    return $key !== '' ? $key : md5('no-lyrics');
}

/**
 * Are the words and the music of two copies the same? Pure. The first rule
 * that applies wins: translation (words only), a person's answer that still
 * holds, a plain fact, unknown. The two songs are compared directly: answers
 * about A and B, and B and C, say nothing about A and C.
 *
 * @param array $source       `songId`, `lines`, `tuneId`.
 * @param array $target       The same shape.
 * @param list<array{SourceSongId:string,TranslatedSongId:string}> $translations
 * @param list<array{SongIdA:string,SongIdB:string,Kind:string,Answer:string,HashA:string,HashB:string}> $answers
 * @return array{words:array{answer:string,from:string,lapsed:bool},music:array{answer:string,from:string,lapsed:bool}}
 *   `lapsed`: a person answered before, but the words (or the tune) of one of
 *   the two have changed since.
 */
function linkedDetailsAnswer(array $source, array $target, array $translations, array $answers): array
{
    $a = (string)$source['songId'];
    $b = (string)$target['songId'];
    $result = static fn(string $answer, string $from, bool $lapsed = false): array
        => ['answer' => $answer, 'from' => $from, 'lapsed' => $lapsed];

    $out = [];
    foreach (['words', 'music'] as $kind) {
        if ($kind === 'words') {
            foreach ($translations as $t) {
                $pair = [(string)$t['SourceSongId'], (string)$t['TranslatedSongId']];
                if ($pair === [$a, $b] || $pair === [$b, $a]) {
                    $out[$kind] = $result('translation', 'translation');
                    continue 2;
                }
            }
        }

        $lapsed = false;
        foreach ($answers as $row) {
            $pair = [(string)$row['SongIdA'], (string)$row['SongIdB']];
            if ((string)$row['Kind'] !== $kind || ($pair !== [$a, $b] && $pair !== [$b, $a])) { continue; }
            if ($row['Answer'] === 'unknown' || !in_array($row['Answer'], LINKED_DETAILS_ANSWERS[$kind], true)) { continue; }
            [$mine, $theirs] = $pair === [$a, $b] ? ['HashA', 'HashB'] : ['HashB', 'HashA'];
            if ($row[$mine] === linkedDetailsAnswerHash($source, $kind)
                && $row[$theirs] === linkedDetailsAnswerHash($target, $kind)) {
                $out[$kind] = $result((string)$row['Answer'], 'person');
                continue 2;
            }
            $lapsed = true;
        }

        if ($kind === 'words') {
            $wa = ihymns_sim_words(array_values((array)($source['lines'] ?? [])));
            $wb = ihymns_sim_words(array_values((array)($target['lines'] ?? [])));
            $out[$kind] = $wa['key'] !== '' && $wa['key'] === $wb['key']
                    && $wa['count'] >= LINKED_DETAILS_MIN_WORDS && $wb['count'] >= LINKED_DETAILS_MIN_WORDS
                ? $result('same', 'identical', $lapsed)
                : $result('unknown', 'none', $lapsed);
        } else {
            $ta = (int)($source['tuneId'] ?? 0);
            $tb = (int)($target['tuneId'] ?? 0);
            $out[$kind] = $ta > 0 && $tb > 0
                ? $result($ta === $tb ? 'same' : 'different', 'tune', $lapsed)
                : $result('unknown', 'none', $lapsed);
        }
    }
    return $out;
}

/**
 * Record (or, with `unknown`, take away) a person's answer about two linked
 * songs. The only writer of tblSongLinkAnswers. It opens its own transaction,
 * so the caller must not have one open.
 *
 * The pair is stored with the smaller id first. A moved song can change that
 * order, so both orders are read and removed before the new row is written.
 *
 * @return array{ok:bool,status?:int,reason?:string,error?:string,old?:string,answer?:string}
 *   Refusals: 422 `bad_answer`, 409 `not_linked`, 404 `not_found` (removed
 *   song), 409 `not_ready` (the database card has not been run).
 */
function linkedDetailsSetAnswer(\mysqli $db, string $sourceId, string $songId, string $kind, string $answer, ?int $userId): array
{
    $no = static fn(int $status, string $reason, string $error): array
        => ['ok' => false, 'status' => $status, 'reason' => $reason, 'error' => $error];

    $sourceId = trim($sourceId);
    $songId   = trim($songId);
    if ($sourceId === '' || $songId === '' || strcasecmp($sourceId, $songId) === 0) {
        return $no(422, 'bad_answer', 'Choose two different songs.');
    }
    if (!in_array($answer, LINKED_DETAILS_ANSWERS[$kind] ?? [], true)) {
        return $no(422, 'bad_answer', 'That is not an answer that can be saved.');
    }
    if (!linkedDetailsAnswersReady($db)) {
        return $no(409, 'not_ready', 'Run the "Linked song details" card on the database setup page first.');
    }
    [$a, $b] = strcmp($sourceId, $songId) < 0 ? [$sourceId, $songId] : [$songId, $sourceId];

    $db->begin_transaction();
    try {
        /* Locked, so the two cannot be unlinked, or answered by someone else, while this is written. */
        $st = $db->prepare('SELECT `GroupId` FROM `tblSongLinks` WHERE `SongId` IN (?, ?) ORDER BY `SongId` FOR UPDATE');
        $st->bind_param('ss', $a, $b);
        $st->execute();
        $groups = array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'GroupId');
        $st->close();
        if (count($groups) !== 2 || (int)$groups[0] !== (int)$groups[1]) {
            $db->rollback();
            return $no(409, 'not_linked', 'These two songs are not linked as the same hymn.');
        }
        $songs = songMatchLoad($db, [$a, $b]);
        if (!isset($songs[$a], $songs[$b])) {
            $db->rollback();
            return $no(404, 'not_found', 'One of these songs has been removed.');
        }

        $pairSql = '((`SongIdA` = ? AND `SongIdB` = ?) OR (`SongIdA` = ? AND `SongIdB` = ?)) AND `Kind` = ?';
        $st = $db->prepare("SELECT `Answer` FROM `tblSongLinkAnswers` WHERE {$pairSql} ORDER BY `AnsweredAt` DESC, `Id` DESC FOR UPDATE");
        $st->bind_param('sssss', $a, $b, $b, $a, $kind);
        $st->execute();
        $old = (string)($st->get_result()->fetch_row()[0] ?? 'unknown');
        $st->close();

        $st = $db->prepare("DELETE FROM `tblSongLinkAnswers` WHERE {$pairSql}");
        $st->bind_param('sssss', $a, $b, $b, $a, $kind);
        $st->execute();
        $st->close();

        if ($answer !== 'unknown') {
            $hashA = linkedDetailsAnswerHash($songs[$a], $kind);
            $hashB = linkedDetailsAnswerHash($songs[$b], $kind);
            $st = $db->prepare('INSERT INTO `tblSongLinkAnswers` (`SongIdA`, `SongIdB`, `Kind`, `Answer`, `HashA`, `HashB`, `AnsweredBy`)
                                VALUES (?, ?, ?, ?, ?, ?, ?)');
            $st->bind_param('ssssssi', $a, $b, $kind, $answer, $hashA, $hashB, $userId);
            $st->execute();
            $st->close();
        }
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        throw $e;
    }

    logActivity('admin.song.link_answer', 'song', $songId,
        ['source' => $sourceId, 'kind' => $kind, 'old' => $old, 'new' => $answer], 'success', $userId);

    return ['ok' => true, 'old' => $old, 'answer' => $answer];
}

/* ---- the field map, compare and planner (plan 15.5, 15.6) ------------- */

/** One source and fifty copies. */
const LINKED_DETAILS_MAX_SONGS = 51;

/**
 * The details that can be copied between linked songs, in screen order. The one
 * list: screens are sent this, never a second copy of it (rule #35).
 *
 * `side`: whose "same" matters (`words`, `music`, `both`). `mode`: `single`
 * value, `people` list, `add` only, or `unit` (parts always written together).
 * `tick`: the answers that must be `same` before a blank starts ticked; null
 * never starts ticked. `writers`: what step 10 calls.
 *
 * @return list<array{key:string,label:string,side:string,mode:string,credit:?string,writers:list<string>,tick:?list<string>}>
 */
function linkedDetailsFields(): array
{
    $f = static fn(string $key, string $label, string $side, string $mode, ?array $tick, array $writers, ?string $credit = null): array
        => compact('key', 'label', 'side', 'mode', 'credit', 'writers', 'tick');
    $people = ['ed2_creditApply', 'ed2_creditRemove'];
    $shared = ['ed2_songSharedFieldClean', 'ed2_songSharedFieldApply'];
    return [
        $f('writers', 'Writers', 'words', 'people', ['words'], $people, 'tblSongWriters'),
        $f('adaptors', 'Adaptors', 'words', 'people', ['words'], $people, 'tblSongAdaptors'),
        $f('translators', 'Translators', 'words', 'people', ['words'], $people, 'tblSongTranslators'),
        $f('composers', 'Composers', 'music', 'people', ['music'], $people, 'tblSongComposers'),
        $f('tune', 'Tune', 'music', 'single', ['music'], ['ed2_songTuneApply']),
        $f('arrangers', 'Arrangers', 'music', 'people', null, $people, 'tblSongArrangers'),
        $f('firstPublishedYear', 'First published year', 'both', 'single', ['words'], $shared),
        $f('copyright', 'Copyright', 'both', 'unit', null, array_merge($shared, ['songCopyrightHoldersReplace'])),
        $f('iswc', 'ISWC', 'both', 'single', ['words', 'music'], $shared),
        $f('ccli', 'CCLI number', 'both', 'single', null, $shared),
        $f('originCity', 'Origin city', 'both', 'unit', ['words', 'music'], $shared),
        $f('themes', 'Themes', 'words', 'add', ['words'], ['ed2_songTagAdd']),
        $f('altTitles', 'Alternative titles', 'words', 'add', ['words'], ['songAltTitleAdd']),
    ];
}

/** An empty value of one detail. */
function linkedDetailsEmpty(string $key): mixed
{
    return match ($key) {
        'tune'               => ['name' => '', 'id' => 0],
        'firstPublishedYear' => null,
        'iswc', 'ccli'       => '',
        'copyright'          => ['statement' => '', 'years' => '', 'holders' => []],
        'originCity'         => ['name' => '', 'cityId' => null],
        default              => [],
    };
}

/** Is there nothing in this detail? */
function linkedDetailsBlank(string $key, mixed $value): bool
{
    return match ($key) {
        'tune'               => trim((string)$value['name']) === '' && (int)$value['id'] <= 0,
        'firstPublishedYear' => (int)$value === 0,
        'iswc', 'ccli'       => trim((string)$value) === '',
        'copyright'          => trim((string)$value['statement']) === '' && trim((string)$value['years']) === '' && $value['holders'] === [],
        'originCity'         => trim((string)$value['name']) === '' && (int)$value['cityId'] <= 0,
        default              => $value === [],
    };
}

/**
 * Is this person already in the list? `exact` ignoring capitals, `words` when
 * only the order of the name differs ("Newton, John"), else null. Never a
 * likeness score.
 *
 * @param list<string> $names
 */
function linkedDetailsHasPerson(array $names, string $name): ?string
{
    $words = static function (string $n): string {
        $t = ihymns_sim_name_tokens($n);
        sort($t);
        return implode(' ', $t);
    };
    $plain = mb_strtolower(trim($name));
    foreach ($names as $other) {
        if (mb_strtolower(trim($other)) === $plain) { return 'exact'; }
    }
    $mine = $words($name);
    foreach ($names as $other) {
        if ($mine !== '' && $words($other) === $mine) { return 'words'; }
    }
    return null;
}

/** The source's people who are not in the target's list, in the source's order. */
function linkedDetailsMissingPeople(array $from, array $to): array
{
    $missing = [];
    foreach ($from as $name) {
        if (linkedDetailsHasPerson(array_merge($to, $missing), $name) === null) { $missing[] = $name; }
    }
    return $missing;
}

/** A recorded language, or null when it is not known: blank, `und` or not a real tag. */
function linkedDetailsLanguage(?string $tag): ?string
{
    $tag = trim((string)$tag);
    return in_array(mediaLanguageGroup($tag), ['', 'und'], true) ? null : $tag;
}

/**
 * How the database compares this title. Two titles with one key cannot both be
 * kept on a song (`uq_song_title` ignores capitals and most accents, and a
 * second one is silently ignored). linkedDetailsLoad() asks the database for
 * the keys; without them only capitals are ignored.
 */
function linkedDetailsTitleKey(array $song, string $title): string
{
    return $song['titleKeys'][$title] ?? mb_strtolower($title);
}

/**
 * The titles a copy is known by: its own, in the song's language, then its
 * alternative ones, each in its own recorded language. Never one language for
 * another's title (MWBM-MEDIA-LANG, LANG-003).
 *
 * @return list<array{title:string,language:?string}>
 */
function linkedDetailsTitles(array $song): array
{
    $own = [['title' => (string)$song['title'], 'language' => (string)$song['language']]];
    $out = [];
    foreach (array_merge($own, $song['values']['altTitles']) as $t) {
        $title = trim((string)$t['title']);
        if ($title !== '' && mb_strlen($title) <= 255) {
            $out[] = ['title' => $title, 'language' => linkedDetailsLanguage($t['language'])];
        }
    }
    return $out;
}

/**
 * The titles to add to the target: the source's titles that the target does not
 * have and could keep (plan 15.5).
 */
function linkedDetailsNewTitles(array $source, array $target): array
{
    $have = [];
    foreach ($target['values']['altTitles'] as $t) { $have[linkedDetailsTitleKey($target, trim($t['title']))] = true; }
    $new = [];
    foreach (linkedDetailsTitles($source) as $t) {
        $key = linkedDetailsTitleKey($source, $t['title']);
        /* The main title is not under the unique key, so only an exact restatement of it is skipped. */
        if (isset($have[$key]) || songAltTitleIsRedundant($t['title'], (string)$target['title'])) { continue; }
        $have[$key] = true;
        $new[] = $t;
    }
    return $new;
}

/** Do two copies hold the same thing in this detail? */
function linkedDetailsSameValue(string $key, array $source, array $target): bool
{
    $a = $source['values'][$key];
    $b = $target['values'][$key];
    switch ($key) {
        case 'writers': case 'adaptors': case 'translators': case 'composers': case 'arrangers':
            return linkedDetailsMissingPeople($a, $b) === [] && linkedDetailsMissingPeople($b, $a) === [];
        case 'tune':
            /* A tune record on the source and only its name, typed, on the copy: the record is worth copying. */
            if ((int)$a['id'] > 0) { return (int)$a['id'] === (int)$b['id']; }
            return mb_strtolower(trim((string)$a['name'])) === mb_strtolower(trim((string)$b['name']));
        case 'iswc':
            $x = ihymns_canonical_iswc((string)$a);
            $y = ihymns_canonical_iswc((string)$b);
            return $x !== null && $y !== null ? $x === $y : (string)$a === (string)$b;
        case 'copyright':
            $holders = static fn(array $l): array => array_map(static fn(array $h): array => [mb_strtolower($h['name']), $h['role']], $l);
            return $a['statement'] === $b['statement'] && $a['years'] === $b['years'] && $holders($a['holders']) === $holders($b['holders']);
        case 'originCity':
            /* Only the source lacks the place id: copying it would take the copy's id away and add nothing. */
            if ((int)$a['cityId'] <= 0 && (int)$b['cityId'] > 0) {
                return mb_strtolower((string)$a['name']) === mb_strtolower((string)$b['name']);
            }
            return (string)$a['name'] === (string)$b['name'] && (int)$a['cityId'] === (int)$b['cityId'];
        case 'themes':
            $ids = static function (array $l): array { $x = array_map('intval', array_column($l, 'id')); sort($x); return $x; };
            return $ids($a) === $ids($b);
        case 'altTitles':
            $keys = static fn(array $s): array => array_map(static fn(array $t): string => linkedDetailsTitleKey($s, $t['title']), linkedDetailsTitles($s));
            $x = $keys($source);
            $y = $keys($target);
            return array_diff($x, $y) === [] && array_diff($y, $x) === [];
        default:
            return (string)$a === (string)$b;
    }
}

/**
 * What can be done to one detail of one copy. Pure.
 *
 * @return array{offers:array<string,mixed>, reason:?array{0:string,1:string}, note:?string}
 *   `offers`: action => what the detail would become, the usual choice first.
 *   `reason`: why nothing is offered.
 */
function linkedDetailsOffers(array $field, array $source, array $target, string $music): array
{
    $key  = $field['key'];
    $from = $source['values'][$key];
    $to   = $target['values'][$key];
    $note = null;
    if ($field['mode'] === 'people') {
        foreach ($from as $name) {
            if (linkedDetailsHasPerson($to, $name) === 'words') { $note = 'Same person written differently'; break; }
        }
    }
    if ($key === 'tune' && (int)$from['id'] > 0 && (int)$to['id'] <= 0
        && mb_strtolower(trim((string)$from['name'])) === mb_strtolower(trim((string)$to['name']))) {
        $note = 'Same tune name, not yet linked to the tune record';
    }
    $no = static fn(string $code, string $text): array => ['offers' => [], 'reason' => [$code, $text], 'note' => $note];

    if (isset($target['unavailable'][$key])) { return $no('not_ready', $target['unavailable'][$key]); }
    if (linkedDetailsBlank($key, $from) && $key !== 'altTitles') {
        return $no('blank_source', 'The copy you are copying from has nothing here.');
    }
    if ($key === 'translators') {
        $a = mediaLanguageGroup((string)$source['language']);
        $b = mediaLanguageGroup((string)$target['language']);
        if (linkedDetailsLanguage($source['language']) !== null && linkedDetailsLanguage($target['language']) !== null && $a !== $b) {
            return $no('other_language', 'These two copies are in different languages.');
        }
    }
    if (($key === 'composers' || $key === 'arrangers') && $music === 'different') {
        return $no('different_music', 'The music of these two copies is different.');
    }
    if ($key === 'firstPublishedYear' && ((int)$from < 500 || (int)$from > 2100)) {
        return $no('bad_source_year', 'The year in the copy you are copying from is not a real year.');
    }
    if ($key === 'iswc' && ihymns_canonical_iswc((string)$from) === null) {
        return $no('bad_source_iswc', 'The ISWC number in the copy you are copying from is not in the usual form.');
    }
    /* The tune is written by its name, so a tune with no name cannot be copied. */
    if ($key === 'tune' && trim((string)$from['name']) === '') {
        return $no('blank_source', 'The copy you are copying from has nothing here.');
    }

    $same = ['offers' => [], 'reason' => ['no_difference', 'There is nothing to change.'], 'note' => $note];
    $blank = linkedDetailsBlank($key, $to);
    if ($field['mode'] === 'add') {
        $new = $key === 'themes'
            ? array_values(array_filter($from, static fn(array $t): bool => !in_array((int)$t['id'], array_map('intval', array_column($to, 'id')), true)))
            : linkedDetailsNewTitles($source, $target);
        return $new === [] ? $same : ['offers' => ['add' => array_merge($to, $new)], 'reason' => null, 'note' => $note];
    }
    if ($key === 'copyright') {
        /* A blank part of the source leaves that part of the copy alone. */
        $after = $to;
        foreach (['statement', 'years'] as $part) {
            if (trim((string)$from[$part]) !== '') { $after[$part] = $from[$part]; }
        }
        if ($from['holders'] !== []) { $after['holders'] = $from['holders']; }
        if (linkedDetailsSameValue($key, ['values' => [$key => $after]], $target)) { return $same; }
        return ['offers' => [$blank ? 'fill' : 'replace' => $after], 'reason' => null, 'note' => $note];
    }
    if (linkedDetailsSameValue($key, $source, $target)) { return $same; }
    /* A name written twice on the source is copied once, as "add" does. */
    if ($field['mode'] === 'people') { $from = linkedDetailsMissingPeople($from, []); }
    if ($blank) { return ['offers' => ['fill' => $from], 'reason' => null, 'note' => $note]; }
    $offers = [];
    if ($field['mode'] === 'people') {
        $missing = linkedDetailsMissingPeople($from, $to);
        if ($missing !== []) { $offers['add'] = array_merge($to, $missing); }
    }
    $offers['replace'] = $from;
    return ['offers' => $offers, 'reason' => null, 'note' => $note];
}

/** The warning to show beside something that is offered: [code, sentence], or null. */
function linkedDetailsWarning(string $key, array $source, array $target, string $words, string $music, bool $blank): ?array
{
    $unknownLanguage = static fn(array $s): bool => linkedDetailsLanguage($s['language']) === null;
    switch ($key) {
        case 'writers': case 'adaptors':
            return $words === 'same' ? null : ['words_may_differ', 'The words may differ in this book'];
        case 'translators':
            return $unknownLanguage($source) || $unknownLanguage($target)
                ? ['unknown_language', 'The language of one copy is not known'] : null;
        case 'composers':
            return $music === 'same' ? null : ['other_tune', 'This book may use a different tune'];
        case 'tune':
            return $blank && $music === 'same' ? null : ['other_tune', 'This book may use a different tune'];
        case 'arrangers':
            return ['own_arrangement', 'Arrangements often belong to one book'];
        case 'firstPublishedYear':
            $year = (int)$target['values'][$key];
            return $year !== 0 && ($year < 500 || $year > 2100) ? ['odd_year', 'The year here looks wrong'] : null;
        case 'copyright':
            return ['own_copyright', 'This book may have its own copyright'];
        case 'iswc':
            return $blank && $words === 'same' && $music === 'same'
                ? null : ['exact_combination', 'This number belongs to one exact combination of words and music'];
        case 'ccli':
            return ['number_may_differ', 'This number can differ for a translation or arrangement'];
        default:
            return null;
    }
}

/**
 * What would change. Pure: preview and apply both use it.
 *
 * A target's `answers` (words and music, and `against` the source they were
 * worked out for) come from linkedDetailsCompare(). Without them, or for another
 * source, both count as not known, which ticks nothing that needs them.
 *
 * @param array      $source  A song as linkedDetailsCompare() returns it.
 * @param array      $targets The same, one per copy to change.
 * @param ?array     $choices [songId][fieldKey] => `fill`, `add` or `replace`.
 *                            null uses the starting ticks; [] ticks nothing.
 * @return array<string,array<string,array{before:mixed,after:mixed,action:string,tick:bool,offers:array<string,mixed>,warningCode:?string,warning:?string,note:?string}>>
 *   [songId][fieldKey]. `action` is `none`, `fill`, `add`, `replace` or
 *   `blocked`; `after` is what the detail will hold once that action is done.
 *   `tick` is how the row starts. A choice for a song or detail that is not
 *   here comes back as `blocked`, never dropped.
 */
function linkedDetailsPlan(array $source, array $targets, ?array $choices): array
{
    $row = static fn(mixed $before): array => ['before' => $before, 'after' => $before, 'action' => 'none', 'tick' => false,
        'offers' => [], 'warningCode' => null, 'warning' => null, 'note' => null];
    $plan = [];
    foreach ($targets as $target) {
        $id = (string)$target['songId'];
        if ($id === (string)$source['songId']) { continue; }
        $answers = ($target['answers']['against'] ?? null) === $source['songId'] ? $target['answers'] : [];
        $words = (string)($answers['words']['answer'] ?? 'unknown');
        $music = (string)($answers['music']['answer'] ?? 'unknown');

        foreach (linkedDetailsFields() as $field) {
            $key = $field['key'];
            $r   = $row($target['values'][$key]);
            $can = linkedDetailsOffers($field, $source, $target, $music);
            $r['offers'] = $can['offers'];
            $r['note']   = $can['note'];
            $blank = linkedDetailsBlank($key, $r['before']);

            if ($can['offers'] !== []) {
                $r['tick'] = $blank && $field['tick'] !== null;
                foreach ((array)$field['tick'] as $kind) {
                    if (($kind === 'words' ? $words : $music) !== 'same') { $r['tick'] = false; }
                }
                $warning = linkedDetailsWarning($key, $source, $target, $words, $music, $blank);
                if (($warning[0] ?? '') === 'unknown_language') { $r['tick'] = false; }
                [$r['warningCode'], $r['warning']] = $warning ?? [null, null];
            } elseif (!in_array($can['reason'][0], ['blank_source', 'no_difference'], true)) {
                [$r['warningCode'], $r['warning']] = $can['reason'];
            }

            $choice = $choices === null ? ($r['tick'] ? array_key_first($r['offers']) : null) : ($choices[$id][$key] ?? null);
            if ($choice !== null) {
                if (is_string($choice) && array_key_exists($choice, $r['offers'])) {
                    $r['action'] = $choice;
                    $r['after']  = $r['offers'][$choice];
                } else {
                    $r['action'] = 'blocked';
                    [$r['warningCode'], $r['warning']] = $choice === 'fill' && isset($r['offers']['replace'])
                        ? ['not_blank', 'This copy already has something here, so it can only be replaced.']
                        : ($can['reason'] ?? ['not_offered', 'That cannot be done here.']);
                }
            }
            $plan[$id][$key] = $r;
        }
    }
    foreach ((array)$choices as $id => $picked) {
        foreach ((array)$picked as $key => $choice) {
            if (isset($plan[$id][$key])) { continue; }
            $plan[$id][$key] = array_merge($row(null), ['action' => 'blocked', 'warningCode' => 'not_offered', 'warning' => 'That cannot be done here.']);
        }
    }
    return $plan;
}

/**
 * Read the copies: every shared value, their lyric lines and group, the
 * translation links and the stored answers. Removed songs are left out. Reads
 * only, a batch at a time.
 *
 * Every link and answer that names one of these songs is read, so that a song's
 * fingerprint does not depend on which other songs were read with it.
 *
 * @param list<string> $songIds At most LINKED_DETAILS_MAX_SONGS.
 * @return array{songs:array<string,array>, translations:list<array>, answers:list<array>}
 * @throws \InvalidArgumentException For too many songs.
 */
function linkedDetailsLoad(\mysqli $db, array $songIds): array
{
    $ids = array_values(array_unique(array_map(static fn($i): string => trim((string)$i), $songIds)));
    if (count($ids) > LINKED_DETAILS_MAX_SONGS) {
        throw new \InvalidArgumentException('At most ' . LINKED_DETAILS_MAX_SONGS . ' songs can be compared at once.');
    }
    $none = ['songs' => [], 'translations' => [], 'answers' => []];
    if ($ids === []) { return $none; }
    $matched = songMatchLoad($db, $ids);
    if ($matched === []) { return $none; }
    $ids = array_map('strval', array_keys($matched));

    $have = [];
    foreach ($db->query('SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()')->fetch_all(MYSQLI_NUM) as [$t, $c]) {
        $have[$t][$c] = true;
    }
    $ph    = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('s', count($ids));
    $rows = static function (string $sql, int $lists = 1) use ($db, $ids, $types): array {
        $args = array_merge(...array_fill(0, $lists, $ids));
        $st = $db->prepare($sql);
        $st->bind_param(str_repeat($types, $lists), ...$args);
        $st->execute();
        $all = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        return $all;
    };

    /* Columns and tables a site may not have yet. */
    $unavailable = [];
    $columns = ['firstPublishedYear' => ['FirstPublishedYear'], 'iswc' => ['Iswc'], 'ccli' => ['Ccli'],
        'copyright' => ['Copyright', 'CopyrightYears'], 'originCity' => ['OriginCity', 'OriginCityId']];
    foreach ($columns as $key => $wanted) {
        foreach ($wanted as $column) {
            if (!isset($have['tblSongs'][$column])) { $unavailable[$key] = 'This needs a database card to be run on the database setup page first.'; }
        }
    }
    if (!isset($have['tblSongCopyrightHolders'], $have['tblPublishers'])) {
        $unavailable['copyright'] = 'Run the copyright holders card on the database setup page first';
    }
    foreach (linkedDetailsFields() as $field) {
        if ($field['credit'] !== null && !isset($have[$field['credit']])) { $unavailable[$field['key']] = 'This needs a database card to be run on the database setup page first.'; }
    }
    foreach (['themes' => 'tblSongTagMap', 'altTitles' => 'tblSongAlternativeTitles'] as $key => $table) {
        if (!isset($have[$table])) { $unavailable[$key] = 'This needs a database card to be run on the database setup page first.'; }
    }

    $select = 's.`SongId`, s.`Number`, s.`Language`, s.`Verified`';
    foreach (['Copyright', 'CopyrightYears', 'CopyrightHolder', 'CopyrightHolderId', 'FirstPublishedYear', 'OriginCity', 'OriginCityId', 'Iswc', 'Ccli'] as $column) {
        $select .= isset($have['tblSongs'][$column]) ? ", s.`{$column}`" : ", NULL AS `{$column}`";
    }
    $songs = [];
    $holderText = [];
    $holderId = [];
    /* @disabled-visible: admin surface (#1765) — staff compare a disabled songbook's copies too. */
    foreach ($rows("SELECT {$select} FROM `tblSongs` s WHERE s.`SongId` IN ({$ph}) AND " . songVisibleSql($db, 's')) as $r) {
        $sid = (string)$r['SongId'];
        $m   = $matched[$sid];
        $values = [];
        foreach (linkedDetailsFields() as $field) { $values[$field['key']] = linkedDetailsEmpty($field['key']); }
        $values['tune'] = ['name' => trim($m['tuneName']), 'id' => $m['tuneId']];
        $values['firstPublishedYear'] = (int)$r['FirstPublishedYear'] > 0 ? (int)$r['FirstPublishedYear'] : null;
        $values['iswc'] = trim((string)$r['Iswc']);
        $values['ccli'] = trim((string)$r['Ccli']);
        $values['copyright'] = ['statement' => trim((string)$r['Copyright']), 'years' => trim((string)$r['CopyrightYears']), 'holders' => []];
        $values['originCity'] = ['name' => trim((string)$r['OriginCity']), 'cityId' => (int)$r['OriginCityId'] > 0 ? (int)$r['OriginCityId'] : null];
        $holderText[$sid] = trim((string)$r['CopyrightHolder']);
        $holderId[$sid] = (int)$r['CopyrightHolderId'] > 0 ? (int)$r['CopyrightHolderId'] : null;
        $songs[$sid] = [
            'songId' => $sid, 'songbook' => $m['songbook'], 'number' => (int)$r['Number'], 'title' => $m['title'],
            'language' => trim((string)$r['Language']), 'verified' => (bool)$r['Verified'],
            'groupId' => null, 'linkOrigin' => null, 'lines' => $m['lines'], 'tuneId' => $m['tuneId'],
            'values' => $values, 'unavailable' => $unavailable,
        ];
    }

    /* People in their stored order (songMatchLoad() sorts them by name). */
    foreach (linkedDetailsFields() as $field) {
        $table = $field['credit'];
        if ($table === null || !isset($have[$table])) { continue; }
        foreach ($rows("SELECT `SongId`, `Name` FROM `{$table}` WHERE `SongId` IN ({$ph}) ORDER BY `SongId`, `Id`") as $r) {
            if (isset($songs[$r['SongId']])) { $songs[$r['SongId']]['values'][$field['key']][] = (string)$r['Name']; }
        }
    }
    if (isset($have['tblSongCopyrightHolders'], $have['tblPublishers'])) {
        foreach ($rows("SELECT h.`SongId`, h.`PublisherId`, h.`Role`, p.`Name` FROM `tblSongCopyrightHolders` h
                          JOIN `tblPublishers` p ON p.`Id` = h.`PublisherId`
                         WHERE h.`SongId` IN ({$ph}) ORDER BY h.`SongId`, h.`SortOrder`, h.`Id`") as $r) {
            if (isset($songs[$r['SongId']])) {
                $songs[$r['SongId']]['values']['copyright']['holders'][] = ['name' => (string)$r['Name'], 'role' => (string)$r['Role'], 'publisherId' => (int)$r['PublisherId']];
            }
        }
    }
    /* A holder still only written on the song itself is a holder all the same. */
    foreach ($songs as $sid => $song) {
        if ($song['values']['copyright']['holders'] === [] && $holderText[$sid] !== '') {
            $songs[$sid]['values']['copyright']['holders'] = [['name' => $holderText[$sid], 'role' => 'holder', 'publisherId' => $holderId[$sid]]];
        }
    }
    if (isset($have['tblSongTagMap'])) {
        foreach ($rows("SELECT m.`SongId`, t.`Id`, t.`Name` FROM `tblSongTagMap` m JOIN `tblSongTags` t ON t.`Id` = m.`TagId`
                         WHERE m.`SongId` IN ({$ph}) ORDER BY m.`SongId`, t.`Name`, t.`Id`") as $r) {
            if (isset($songs[$r['SongId']])) { $songs[$r['SongId']]['values']['themes'][] = ['id' => (int)$r['Id'], 'name' => (string)$r['Name']]; }
        }
    }
    if (isset($have['tblSongAlternativeTitles'])) {
        foreach ($rows("SELECT `SongId`, `Title`, `Language` FROM `tblSongAlternativeTitles`
                         WHERE `SongId` IN ({$ph}) ORDER BY `SongId`, `SortOrder`, `Title`") as $r) {
            if (isset($songs[$r['SongId']])) {
                $songs[$r['SongId']]['values']['altTitles'][] = ['title' => (string)$r['Title'], 'language' => $r['Language'] === null || $r['Language'] === '' ? null : (string)$r['Language']];
            }
        }
    }
    /* Each title's key in the database's own comparison, a batch in one query. */
    $titles = [];
    foreach ($songs as $song) {
        foreach (linkedDetailsTitles($song) as $t) { $titles[$t['title']] = true; }
    }
    $titleKeys = [];
    foreach (array_chunk(array_map('strval', array_keys($titles)), 500) as $batch) {
        $st = $db->prepare('SELECT ' . implode(', ', array_fill(0, count($batch), 'HEX(WEIGHT_STRING(CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci))')));
        $st->bind_param(str_repeat('s', count($batch)), ...$batch);
        $st->execute();
        $titleKeys += array_combine($batch, $st->get_result()->fetch_row());
        $st->close();
    }
    foreach ($songs as $sid => $song) {
        foreach (linkedDetailsTitles($song) as $t) { $songs[$sid]['titleKeys'][$t['title']] = $titleKeys[$t['title']]; }
    }
    if (isset($have['tblSongLinks'])) {
        $origin = isset($have['tblSongLinks']['Origin']) ? '`Origin`' : "'manual' AS `Origin`";
        foreach ($rows("SELECT `SongId`, `GroupId`, {$origin} FROM `tblSongLinks` WHERE `SongId` IN ({$ph})") as $r) {
            if (isset($songs[$r['SongId']])) {
                $songs[$r['SongId']]['groupId']    = (int)$r['GroupId'];
                $songs[$r['SongId']]['linkOrigin'] = (string)$r['Origin'];
            }
        }
    }
    $translations = isset($have['tblSongTranslations'])
        ? $rows("SELECT `SourceSongId`, `TranslatedSongId` FROM `tblSongTranslations`
                  WHERE `SourceSongId` IN ({$ph}) OR `TranslatedSongId` IN ({$ph}) ORDER BY `SourceSongId`, `TranslatedSongId`", 2)
        : [];
    $answers = linkedDetailsAnswersReady($db)
        ? $rows("SELECT `SongIdA`, `SongIdB`, `Kind`, `Answer`, `HashA`, `HashB` FROM `tblSongLinkAnswers`
                  WHERE `SongIdA` IN ({$ph}) OR `SongIdB` IN ({$ph}) ORDER BY `SongIdA`, `SongIdB`, `Kind`, `Id`", 2)
        : [];

    return ['songs' => $songs, 'translations' => $translations, 'answers' => $answers];
}

/**
 * One hash of everything about a copy that a preview was built from. When it
 * changes, the preview is out of date.
 */
function linkedDetailsFingerprint(array $song, array $translations, array $answers): string
{
    $id = $song['songId'];
    $mine = static fn(array $row, string $a, string $b): bool => $row[$a] === $id || $row[$b] === $id;
    return md5((string)json_encode([
        $song['values'], $song['title'], $song['language'], $song['groupId'], $song['tuneId'],
        linkedDetailsAnswerHash($song, 'words'),
        array_values(array_filter($translations, static fn(array $r): bool => $mine($r, 'SourceSongId', 'TranslatedSongId'))),
        array_values(array_filter($answers, static fn(array $r): bool => $mine($r, 'SongIdA', 'SongIdB'))),
    ], JSON_INVALID_UTF8_SUBSTITUTE));
}

/**
 * Compare the copies of one hymn. Reads only.
 *
 * @param list<string> $songIds Two or more songs of one link group.
 * @param ?string      $sourceId The copy to compare against; null takes the suggested one.
 * @return array{ok:bool,status?:int,reason?:string,error?:string,sourceId?:string,suggestedSourceId?:string,songs?:array<string,array>,differences?:array<string,list<string>>,offerable?:array<string,list<string>>}
 *   Each song has `values`, `unavailable`, `fingerprint`, `note` and, unless it
 *   is the source, `answers`. `differences`: per copy, the details that do not
 *   match the source. That does not mean they can be copied (the source may be
 *   blank, or the music different): `offerable` is, per copy, the details where
 *   the planner offers something. Refusals: 422 `bad_request` or `too_many`, 404
 *   `not_found`, 409 `not_linked`.
 */
function linkedDetailsCompare(\mysqli $db, array $songIds, ?string $sourceId = null): array
{
    $no = static fn(int $status, string $reason, string $error): array
        => ['ok' => false, 'status' => $status, 'reason' => $reason, 'error' => $error];

    $wanted = [];
    foreach ($songIds as $i) {
        $i = trim((string)$i);
        if ($i !== '') { $wanted[mb_strtolower($i)] = $i; }
    }
    if (count($wanted) < 2) { return $no(422, 'bad_request', 'Choose two or more songs.'); }
    if (count($wanted) > LINKED_DETAILS_MAX_SONGS) {
        return $no(422, 'too_many', 'At most ' . (LINKED_DETAILS_MAX_SONGS - 1) . ' copies can be compared with one song at a time.');
    }
    ['songs' => $songs, 'translations' => $translations, 'answers' => $answers] = linkedDetailsLoad($db, array_values($wanted));
    if (count($songs) !== count($wanted)) { return $no(404, 'not_found', 'One of these songs has been removed.'); }
    $groups = array_unique(array_column($songs, 'groupId'), SORT_REGULAR);
    if (count($groups) !== 1 || reset($groups) === null) { return $no(409, 'not_linked', 'These songs are not all linked as the same hymn.'); }

    /* Most details filled in, then Verified, then the smallest id. */
    $filled = static fn(array $s): int => count(array_filter(array_keys($s['values']), static fn(string $k): bool => !linkedDetailsBlank($k, $s['values'][$k])));
    $ranked = array_values($songs);
    usort($ranked, static fn(array $a, array $b): int
        => [$filled($b), $b['verified']] <=> [$filled($a), $a['verified']] ?: strnatcasecmp($a['songId'], $b['songId']));
    $suggested = $ranked[0]['songId'];

    $source = $suggested;
    if ($sourceId !== null && trim($sourceId) !== '') {
        $source = '';
        foreach ($songs as $s) {
            if (strcasecmp($s['songId'], trim($sourceId)) === 0) { $source = $s['songId']; }
        }
        if ($source === '') { return $no(422, 'bad_request', 'The song to copy from is not one of those being compared.'); }
    }

    $differences = [];
    $offerable = [];
    foreach ($songs as $sid => $song) {
        $songs[$sid]['fingerprint'] = linkedDetailsFingerprint($song, $translations, $answers);
        $songs[$sid]['note'] = str_starts_with((string)$song['linkOrigin'], 'auto') ? 'Linked automatically' : null;
    }
    foreach ($songs as $sid => $song) {
        if ($song['songId'] === $source) { continue; }
        $songs[$sid]['answers'] = ['against' => $source] + linkedDetailsAnswer($songs[$source], $song, $translations, $answers);
        $differences[$sid] = [];
        $offerable[$sid] = [];
        foreach (linkedDetailsFields() as $field) {
            $key = $field['key'];
            if (!isset($song['unavailable'][$key]) && !linkedDetailsSameValue($key, $songs[$source], $song)) { $differences[$sid][] = $key; }
            if (linkedDetailsOffers($field, $songs[$source], $song, $songs[$sid]['answers']['music']['answer'])['offers'] !== []) { $offerable[$sid][] = $key; }
        }
    }
    /* The words were needed for the answers only. */
    foreach ($songs as $sid => $song) { unset($songs[$sid]['lines']); }

    return ['ok' => true, 'sourceId' => $source, 'suggestedSourceId' => $suggested, 'songs' => $songs, 'differences' => $differences, 'offerable' => $offerable];
}
