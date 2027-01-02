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
 * `tblSongLinkAnswers` and `tblSongDetailDifferences` ("this difference is
 * correct") are written only here, and so are the batch tables
 * `tblSongDetailBatches` and `tblSongDetailBatchItems`.
 *
 * linkedDetailsLoad() reads the copies, linkedDetailsCompare() says what differs,
 * and the pure linkedDetailsPlan() says what each tick would change. Preview and
 * apply use the same planner, so a preview cannot promise something else.
 *
 * linkedDetailsApply() and linkedDetailsUndo() (plan section 6) change songs, and
 * only through the editor's own writers (ed2_*, songCopyrightHoldersReplace(),
 * songAltTitleAdd()/Delete()). The one SQL write of their own on a song is its
 * changed time. Neither checks permission: the caller does.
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
 * @param array<string,string> $shown [songId => fingerprint] of both songs, as
 *   linkedDetailsCompare() gave them to the page the person answered on.
 * @return array{ok:bool,status?:int,reason?:string,error?:string,songs?:list<string>,old?:string,answer?:string,fingerprints?:array<string,string>}
 *   `fingerprints`: both songs' new ones, for a further answer from the same page.
 *   A preview made before the answer is out of date: preview again before applying.
 *   Refusals: 422 `bad_answer`, 409 `not_linked`, 404 `not_found` (removed
 *   song), 409 `changed_since_preview` (with `songs`), 409 `not_ready` (the
 *   database card has not been run).
 */
function linkedDetailsSetAnswer(\mysqli $db, string $sourceId, string $songId, string $kind, string $answer, ?int $userId, array $shown): array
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

    $done = linkedDetailsOnPair($db, $sourceId, $songId, $shown, 'Nothing was saved. Look again, then answer.',
        static function (array $source, array $target) use ($db, $kind, $answer, $userId): array {
            /* The smaller id first, as the database writes them: an answer is matched on them exactly. */
            [$first, $second] = strcmp($source['songId'], $target['songId']) < 0 ? [$source, $target] : [$target, $source];
            [$a, $b] = [$first['songId'], $second['songId']];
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
                $hashA = linkedDetailsAnswerHash($first, $kind);
                $hashB = linkedDetailsAnswerHash($second, $kind);
                $st = $db->prepare('INSERT INTO `tblSongLinkAnswers` (`SongIdA`, `SongIdB`, `Kind`, `Answer`, `HashA`, `HashB`, `AnsweredBy`)
                                    VALUES (?, ?, ?, ?, ?, ?, ?)');
                $st->bind_param('ssssssi', $a, $b, $kind, $answer, $hashA, $hashB, $userId);
                $st->execute();
                $st->close();
            }
            return ['ok' => true, 'old' => $old, 'answer' => $answer];
        });
    if ($done['ok']) {
        logActivity('admin.song.link_answer', 'song', $songId,
            ['source' => $sourceId, 'kind' => $kind, 'old' => $done['old'], 'new' => $answer], 'success', $userId);
    }
    return $done;
}

/**
 * The part an answer and an accepted difference share: under a lock, check that
 * the two songs are linked, still there and unchanged since the person looked;
 * then write. It opens its own transaction.
 *
 * @param array<string,string> $shown [songId => fingerprint] of both songs.
 * @param \Closure $write `fn(array $source, array $target): array`, given both
 *   songs as linkedDetailsLoad() reads them. A result without `ok` true is rolled
 *   back and returned as it is.
 * @return array `$write`'s result plus `fingerprints` (both songs' new ones), or
 *   409 `not_linked`, 404 `not_found`, 409 `changed_since_preview` (with `songs`).
 */
function linkedDetailsOnPair(\mysqli $db, string $sourceId, string $songId, array $shown, string $whatNext, \Closure $write): array
{
    $no = static fn(int $status, string $reason, string $error): array
        => ['ok' => false, 'status' => $status, 'reason' => $reason, 'error' => $error];
    $ids = [$sourceId, $songId];

    $db->begin_transaction();
    try {
        /* Locked, so the two cannot be changed, unlinked or marked by someone else while this is written. */
        $groups = linkedDetailsLock($db, $ids);
        if (count($groups) !== 2 || $groups[0] !== $groups[1]) {
            $db->rollback();
            return $no(409, 'not_linked', 'These two songs are not linked as the same hymn.');
        }
        ['songs' => $songs, 'translations' => $translations, 'answers' => $answers] = linkedDetailsLoad($db, $ids);
        $songs = array_change_key_case($songs);
        if (!isset($songs[strtolower($sourceId)], $songs[strtolower($songId)])) {
            $db->rollback();
            return $no(404, 'not_found', 'One of these songs has been removed.');
        }
        $source = $songs[strtolower($sourceId)];
        $target = $songs[strtolower($songId)];
        /* What the person marks is what they SAW, not what is there now. */
        $changed = linkedDetailsChanged(array_column([$source, $target], null, 'songId'), $shown, $translations, $answers);
        if ($changed !== []) {
            $db->rollback();
            return $no(409, 'changed_since_preview', 'Changed since you looked: ' . implode(', ', $changed) . '. ' . $whatNext)
                + ['songs' => $changed];
        }
        $result = $write($source, $target);
        if (!$result['ok']) {
            $db->rollback();
            return $result;
        }
        $new = linkedDetailsLoad($db, $ids);
        $fingerprints = [];
        foreach ($new['songs'] as $sid => $song) { $fingerprints[$sid] = linkedDetailsFingerprint($song, $new['translations'], $new['answers']); }
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        throw $e;
    }
    return $result + ['fingerprints' => $fingerprints];
}

/* ---- "this difference is correct" ------------------------------------- */

/**
 * Is the table of accepted differences there, in the shape that holds one row per
 * pair of values? The first form of the table held one row per song and detail,
 * where marking a second pair failed; the database card replaces that key.
 */
function linkedDetailsDifferencesReady(\mysqli $db): bool
{
    $keys = array_column($db->query("SELECT DISTINCT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
                                        AND TABLE_NAME = 'tblSongDetailDifferences'")->fetch_all(MYSQLI_NUM), 0);
    return in_array('uq_song_field_value', $keys, true) && !in_array('uq_song_field', $keys, true);
}

/**
 * One copy's detail in the plain form an accepted difference is recorded from:
 * how it is written (capitals, order, holder notes, the ISWC's punctuation)
 * does not count.
 */
function linkedDetailsSimpleForm(string $key, array $song): mixed
{
    $value = $song['values'][$key];
    $plain = static fn(mixed $s): string => mb_strtolower(trim((string)$s));
    switch ($key) {
        case 'writers': case 'adaptors': case 'translators': case 'composers': case 'arrangers':
            $names = array_map($plain, array_values($value));
            sort($names, SORT_STRING);
            return $names;
        case 'tune':
            return (int)$value['id'] > 0 ? ['id', (int)$value['id']] : ['name', $plain($value['name'])];
        case 'firstPublishedYear':
            return (int)$value;
        case 'iswc':
            return ihymns_canonical_iswc((string)$value) ?? trim((string)$value);
        case 'ccli':
            return (string)$value;
        case 'copyright':
            return [(string)$value['statement'], (string)$value['years'], linkedDetailsHolders($value['holders'])];
        case 'originCity':
            return [(string)$value['name'], (int)$value['cityId']];
        case 'themes':
            $ids = array_map('intval', array_column($value, 'id'));
            sort($ids);
            return $ids;
        case 'altTitles':
            /* Every title the copy is known by, its own main one included. */
            $titles = array_values(array_unique(array_map(static fn(array $t): string => $plain($t['title']), linkedDetailsTitles($song))));
            sort($titles, SORT_STRING);
            return $titles;
        default:
            throw new \InvalidArgumentException('Not a detail that can be compared: ' . $key);
    }
}

/**
 * What is recorded when a person accepts that two copies differ in one detail:
 * one hash of the two songs, each id beside its own value, the same whichever
 * copy is read first. Pure. It belongs to these two songs, that way round: when
 * either value changes, when the values change places, or when a song is moved
 * to a new id, it no longer matches, so the notice returns.
 */
function linkedDetailsDifferenceHash(string $key, array $songA, array $songB): string
{
    $both = [];
    foreach ([$songA, $songB] as $song) {
        $id = mb_strtolower((string)$song['songId']);
        $both[$id] = [$id, linkedDetailsSimpleForm($key, $song)];
    }
    ksort($both, SORT_STRING);
    return md5("v2\n{$key}\n" . json_encode(array_values($both), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}

/**
 * Has a person accepted the difference these two copies have now? Looks at the
 * marks on the copy, then on the one it is compared with, so that choosing
 * another song to compare with does not lose a mark. Pure.
 *
 * @return ?array{by:?string,at:string}
 */
function linkedDetailsAccepted(string $key, array $source, array $target): ?array
{
    if (($source['accepted'][$key] ?? []) === [] && ($target['accepted'][$key] ?? []) === []) { return null; }
    $hash = linkedDetailsDifferenceHash($key, $source, $target);
    return $target['accepted'][$key][$hash] ?? $source['accepted'][$key][$hash] ?? null;
}

/**
 * Record (or take back) that a difference between two linked copies is correct.
 * The only writer of tblSongDetailDifferences. The mark is kept on `$songId`.
 *
 * @param array<string,string> $shown [songId => fingerprint] of both songs, as shown.
 * @return array{ok:bool,status?:int,reason?:string,error?:string,songs?:list<string>,field?:string,accepted?:bool,fingerprints?:array<string,string>}
 *   Refusals: 422 `bad_request`, `bad_field`, `no_difference` (the two hold the
 *   same, or one cannot be read on this site); 409 `not_ready`, `not_linked`,
 *   `changed_since_preview`; 404 `not_found`.
 */
function linkedDetailsSetAccepted(\mysqli $db, string $sourceId, string $songId, string $field, bool $accepted, ?int $userId, array $shown): array
{
    $no = static fn(int $status, string $reason, string $error): array
        => ['ok' => false, 'status' => $status, 'reason' => $reason, 'error' => $error];

    $sourceId = trim($sourceId);
    $songId   = trim($songId);
    if ($sourceId === '' || $songId === '' || strcasecmp($sourceId, $songId) === 0) {
        return $no(422, 'bad_request', 'Choose two different songs.');
    }
    if (!in_array($field, array_column(linkedDetailsFields(), 'key'), true)) {
        return $no(422, 'bad_field', 'That is not a detail that can be compared.');
    }
    if (!linkedDetailsReady($db)) {
        return $no(409, 'not_ready', 'Run the "Linked song details" card on the database setup page first.');
    }

    $done = linkedDetailsOnPair($db, $sourceId, $songId, $shown, 'Nothing was saved. Look again, then try again.',
        static function (array $source, array $target) use ($db, $field, $accepted, $userId, $no): array {
            if (isset($source['unavailable'][$field]) || isset($target['unavailable'][$field]) || linkedDetailsSameValue($field, $source, $target)) {
                return $no(422, 'no_difference', 'These two copies do not differ in this detail.');
            }
            $hash = linkedDetailsDifferenceHash($field, $source, $target);
            [$from, $to] = [$source['songId'], $target['songId']];
            $st = $db->prepare('DELETE FROM `tblSongDetailDifferences` WHERE `FieldKey` = ? AND `ValueHash` = ? AND `SongId` IN (?, ?)');
            $st->bind_param('ssss', $field, $hash, $from, $to);
            $st->execute();
            $st->close();
            if ($accepted) {
                $st = $db->prepare('INSERT INTO `tblSongDetailDifferences` (`SongId`, `FieldKey`, `ValueHash`, `AcceptedBy`) VALUES (?, ?, ?, ?)');
                $st->bind_param('sssi', $to, $field, $hash, $userId);
                $st->execute();
                $st->close();
            }
            return ['ok' => true, 'field' => $field, 'accepted' => $accepted];
        });
    if ($done['ok']) {
        logActivity('admin.song.link_difference', 'song', $songId,
            ['source' => $sourceId, 'field' => $field, 'accepted' => $accepted], 'success', $userId);
    }
    return $done;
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
    $own = [['title' => (string)$song['title'], 'language' => (string)$song['language'], 'asTyped' => !empty($song['titleAsTyped']), 'typed' => $song['titleTyped'] ?? null]];
    $out = [];
    foreach (array_merge($own, $song['values']['altTitles']) as $t) {
        $title = trim((string)$t['title']);
        if ($title !== '' && mb_strlen($title) <= 255) {
            $out[] = ['title' => $title, 'language' => linkedDetailsLanguage($t['language'])]
                + (empty($t['asTyped']) ? [] : ['asTyped' => true])    /* #2544: the tick travels with the title */
                + (($t['typed'] ?? null) === null ? [] : ['typed' => $t['typed']]);   /* #2553: so does the typed wording */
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
        /* The writer trims a name, so the preview must too. */
        $from = array_values(array_filter(array_map(static fn($n): string => trim((string)$n), $from), static fn(string $n): bool => $n !== ''));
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
        /* A holder's note and rights dates are about that song's copy, and are not copied. */
        if ($from['holders'] !== []) {
            $after['holders'] = array_map(static fn(array $h): array
                => ['name' => trim((string)$h['name']), 'role' => $h['role'], 'publisherId' => $h['publisherId'] ?? null], $from['holders']);
        }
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
 * @return array<string,array<string,array{before:mixed,after:mixed,action:string,tick:bool,offers:array<string,mixed>,warningCode:?string,warning:?string,note:?string,accepted:?array}>>
 *   [songId][fieldKey]. `action` is `none`, `fill`, `add`, `replace` or
 *   `blocked`; `after` is what the detail will hold once that action is done.
 *   `tick` is how the row starts. `accepted`: who said this difference is
 *   correct, and when; such a row is still offered but never starts ticked.
 *   A choice for a song or detail that is not
 *   here comes back as `blocked`, never dropped.
 */
function linkedDetailsPlan(array $source, array $targets, ?array $choices): array
{
    $row = static fn(mixed $before): array => ['before' => $before, 'after' => $before, 'action' => 'none', 'tick' => false,
        'offers' => [], 'warningCode' => null, 'warning' => null, 'note' => null, 'accepted' => null];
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
            if (!isset($target['unavailable'][$key]) && !linkedDetailsSameValue($key, $source, $target)) {
                $r['accepted'] = linkedDetailsAccepted($key, $source, $target);
            }

            if ($can['offers'] !== []) {
                $r['tick'] = $blank && $field['tick'] !== null;
                foreach ((array)$field['tick'] as $kind) {
                    if (($kind === 'words' ? $words : $music) !== 'same') { $r['tick'] = false; }
                }
                $warning = linkedDetailsWarning($key, $source, $target, $words, $music, $blank);
                if (($warning[0] ?? '') === 'unknown_language') { $r['tick'] = false; }
                [$r['warningCode'], $r['warning']] = $warning ?? [null, null];
                if ($r['accepted'] !== null) { $r['tick'] = false; }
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
    foreach (['LyricsPublicDomain', 'LyricsPdConfirmedAt', 'MusicPublicDomain', 'MusicPdConfirmedAt', 'Copyright', 'CopyrightYears', 'CopyrightHolder', 'CopyrightHolderId', 'FirstPublishedYear', 'OriginCity', 'OriginCityId', 'Iswc', 'Ccli'] as $column) {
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
            'songId' => $sid, 'songbook' => $m['songbook'], 'number' => (int)$r['Number'] > 0 ? (int)$r['Number'] : null, 'title' => $m['title'],
            'language' => trim((string)$r['Language']), 'verified' => (bool)$r['Verified'],
            'groupId' => null, 'linkOrigin' => null, 'lines' => $m['lines'], 'tuneId' => $m['tuneId'],
            'values' => $values, 'unavailable' => $unavailable,
            /* [detail][hash] => who accepted a difference, and when. Never sent to a screen. */
            'accepted' => [],
            /* Told to the screens only: copying never confirms or unconfirms anything. */
            'publicDomain' => [
                'words' => ['flag' => (int)$r['LyricsPublicDomain'] === 1, 'confirmed' => (int)$r['LyricsPublicDomain'] === 1 && $r['LyricsPdConfirmedAt'] !== null],
                'music' => ['flag' => (int)$r['MusicPublicDomain'] === 1, 'confirmed' => (int)$r['MusicPublicDomain'] === 1 && $r['MusicPdConfirmedAt'] !== null],
            ],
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
        foreach ($rows("SELECT h.`SongId`, h.`PublisherId`, h.`Role`, h.`Note`, h.`ValidFrom`, h.`ValidTo`, p.`Name` FROM `tblSongCopyrightHolders` h
                          JOIN `tblPublishers` p ON p.`Id` = h.`PublisherId`
                         WHERE h.`SongId` IN ({$ph}) ORDER BY h.`SongId`, h.`SortOrder`, h.`Id`") as $r) {
            if (isset($songs[$r['SongId']])) {
                $songs[$r['SongId']]['values']['copyright']['holders'][] = ['name' => (string)$r['Name'], 'role' => (string)$r['Role'], 'publisherId' => (int)$r['PublisherId']]
                    + array_filter(['note' => $r['Note'], 'validFrom' => $r['ValidFrom'], 'validTo' => $r['ValidTo']], static fn($v): bool => $v !== null);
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
    /* #2544: which songs have their main title ticked "keep my capitals". */
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_title_store.php';
    foreach (songTitleAsTypedSongIds($db, array_keys($songs)) as $sid) {
        if (isset($songs[$sid])) { $songs[$sid]['titleAsTyped'] = true; }
    }
    /* #2553: and the wording each main title was typed in. */
    if ($songs !== [] && songTitleTypedReady($db)) {
        foreach ($rows("SELECT `SongId`, `TitleTyped` FROM `tblSongs` WHERE `SongId` IN ({$ph}) AND `TitleTyped` IS NOT NULL") as $r) {
            if (isset($songs[$r['SongId']])) { $songs[$r['SongId']]['titleTyped'] = (string)$r['TitleTyped']; }
        }
    }
    if (isset($have['tblSongAlternativeTitles'])) {
        /* #2544: the "keep my capitals" tick travels with a copied title. Set only
           when ticked, and left out of the comparisons in linkedDetailsForm(). */
        $tick = songTitleAsTypedReady($db, 'tblSongAlternativeTitles') ? '`TitleAsTyped`' : '0';
        $typed = songTitleTypedReady($db, 'tblSongAlternativeTitles') ? '`TitleTyped`' : 'NULL';
        foreach ($rows("SELECT `SongId`, `Title`, `Language`, {$tick} AS `AsTyped`, {$typed} AS `Typed` FROM `tblSongAlternativeTitles`
                         WHERE `SongId` IN ({$ph}) ORDER BY `SongId`, `SortOrder`, `Title`") as $r) {
            if (isset($songs[$r['SongId']])) {
                $songs[$r['SongId']]['values']['altTitles'][] = ['title' => (string)$r['Title'], 'language' => $r['Language'] === null || $r['Language'] === '' ? null : (string)$r['Language']]
                    + ((int)$r['AsTyped'] === 1 ? ['asTyped' => true] : [])
                    + ($r['Typed'] === null ? [] : ['typed' => (string)$r['Typed']]);
            }
        }
    }
    if (isset($have['tblSongDetailDifferences'])) {
        foreach ($rows("SELECT d.`SongId`, d.`FieldKey`, d.`ValueHash`, d.`AcceptedAt`, COALESCE(NULLIF(u.`DisplayName`, ''), u.`Username`) AS `ByName`
                          FROM `tblSongDetailDifferences` d LEFT JOIN `tblUsers` u ON u.`Id` = d.`AcceptedBy`
                         WHERE d.`SongId` IN ({$ph}) ORDER BY d.`SongId`, d.`FieldKey`, d.`ValueHash`") as $r) {
            if (isset($songs[$r['SongId']])) {
                $songs[$r['SongId']]['accepted'][$r['FieldKey']][$r['ValueHash']] = ['by' => $r['ByName'], 'at' => (string)$r['AcceptedAt']];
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
    $marks = [];
    foreach ($song['accepted'] ?? [] as $key => $hashes) {
        foreach (array_keys($hashes) as $hash) { $marks[] = "{$key}:{$hash}"; }
    }
    sort($marks, SORT_STRING);
    return md5((string)json_encode([
        $song['values'], $song['title'], $song['language'], $song['groupId'], $song['tuneId'],
        linkedDetailsAnswerHash($song, 'words'),
        array_values(array_filter($translations, static fn(array $r): bool => $mine($r, 'SourceSongId', 'TranslatedSongId'))),
        array_values(array_filter($answers, static fn(array $r): bool => $mine($r, 'SongIdA', 'SongIdB'))),
        $marks,
    ], JSON_INVALID_UTF8_SUBSTITUTE));
}

/**
 * Compare the copies of one hymn. Reads only.
 *
 * @param list<string> $songIds Two or more songs of one link group.
 * @param ?string      $sourceId The copy to compare against; null takes the suggested one.
 * @param ?string $wordsId A copy whose words are wanted beside the source's.
 * @return array{ok:bool,status?:int,reason?:string,error?:string,sourceId?:string,suggestedSourceId?:string,songs?:array<string,array>,differences?:array<string,list<string>>,offerable?:array<string,list<string>>,accepted?:array<string,array>,outOfStep?:array<string,list<string>>,words?:array<string,list<string>>}
 *   Each song has `values`, `unavailable`, `fingerprint`, `note`, `publicDomain`
 *   (flag and confirmation, words and music; for showing only) and, unless it
 *   is the source, `answers`. `differences`: per copy, the details that do not
 *   match the source. That does not mean they can be copied (the source may be
 *   blank, or the music different): `offerable` is, per copy, the details where
 *   the planner offers something. `accepted`: per copy, [detail => {by, at}]
 *   for the differences a person has said are correct; `outOfStep`: per copy,
 *   `differences` without those. Refusals: 422 `bad_request` or `too_many`, 404
 *   `not_found`, 409 `not_linked`. With `$wordsId`, `words` holds the source's
 *   lyric lines and that copy's; 422 `bad_request` when it is not another copy
 *   of the comparison. Words are otherwise left out.
 */
function linkedDetailsCompare(\mysqli $db, array $songIds, ?string $sourceId = null, ?string $wordsId = null): array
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
    $loaded = linkedDetailsLoad($db, array_values($wanted));
    if (count($loaded['songs']) !== count($wanted)) { return $no(404, 'not_found', 'One of these songs has been removed.'); }
    return linkedDetailsCompareLoaded($loaded, $sourceId, $wordsId);
}

/**
 * The comparison itself, of songs already read: the one set of compare rules,
 * used for one set and for the list of sets. Pure.
 *
 * @param array $loaded `songs` (two or more, of one link group), `translations`
 *   and `answers`, as linkedDetailsLoad() returns them; rows about other songs
 *   are ignored.
 * @return array As linkedDetailsCompare().
 */
function linkedDetailsCompareLoaded(array $loaded, ?string $sourceId = null, ?string $wordsId = null): array
{
    $no = static fn(int $status, string $reason, string $error): array
        => ['ok' => false, 'status' => $status, 'reason' => $reason, 'error' => $error];
    ['songs' => $songs, 'translations' => $translations, 'answers' => $answers] = $loaded;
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
    $accepted = [];
    $outOfStep = [];
    foreach ($songs as $sid => $song) {
        $songs[$sid]['fingerprint'] = linkedDetailsFingerprint($song, $translations, $answers);
        $songs[$sid]['note'] = str_starts_with((string)$song['linkOrigin'], 'auto') ? 'Linked automatically' : null;
    }
    foreach ($songs as $sid => $song) {
        if ($song['songId'] === $source) { continue; }
        $songs[$sid]['answers'] = ['against' => $source] + linkedDetailsAnswer($songs[$source], $song, $translations, $answers);
        $differences[$sid] = [];
        $offerable[$sid] = [];
        $accepted[$sid] = [];
        foreach (linkedDetailsFields() as $field) {
            $key = $field['key'];
            if (!isset($song['unavailable'][$key]) && !linkedDetailsSameValue($key, $songs[$source], $song)) { $differences[$sid][] = $key; }
            if (linkedDetailsOffers($field, $songs[$source], $song, $songs[$sid]['answers']['music']['answer'])['offers'] !== []) { $offerable[$sid][] = $key; }
        }
        foreach ($differences[$sid] as $key) {
            $mark = linkedDetailsAccepted($key, $songs[$source], $song);
            if ($mark !== null) { $accepted[$sid][$key] = $mark; }
        }
        $outOfStep[$sid] = array_values(array_diff($differences[$sid], array_keys($accepted[$sid])));
    }
    $words = null;
    if ($wordsId !== null && trim($wordsId) !== '') {
        foreach ($songs as $s) {
            if (strcasecmp($s['songId'], trim($wordsId)) === 0 && $s['songId'] !== $source) {
                $words = [$source => $songs[$source]['lines'], $s['songId'] => $s['lines']];
            }
        }
        if ($words === null) { return $no(422, 'bad_request', 'The words asked for are not those of another copy being compared.'); }
    }
    /* The words were needed for the answers only. */
    foreach ($songs as $sid => $song) { unset($songs[$sid]['lines']); }

    return ['ok' => true, 'sourceId' => $source, 'suggestedSourceId' => $suggested, 'songs' => $songs, 'differences' => $differences,
        'offerable' => $offerable, 'accepted' => $accepted, 'outOfStep' => $outOfStep]
        + ($words === null ? [] : ['words' => $words]);
}

/* ---- the list of linked songs (plan linked-details-screens, 2) -------- */

/** Where one call of the list stops: rows returned, songs looked at, seconds. */
const LINKED_DETAILS_LIST_LIMITS = ['rows' => 25, 'songs' => 500, 'seconds' => 3.0];

/**
 * Linked sets whose details are out of step, in link-group order. Reads only.
 * Each set is compared against its suggested copy by the same rules as one set;
 * differences a person has accepted do not count. A set with one song left is
 * skipped. A set over LINKED_DETAILS_MAX_SONGS songs cannot be compared in one
 * go: it is listed, with `tooMany`, whether or not it differs.
 *
 * @param int  $after Carry on after this link group; 0 starts at the beginning.
 * @param bool $all   Also list the sets that match.
 * @param array{rows?:int,songs?:int,seconds?:float} $limits Narrower limits.
 *   Reaching one ends the call after the set in hand.
 * @return array{ok:bool,status?:int,reason?:string,error?:string,groups?:list<array>,checked?:int,next?:?int,fields?:list<array{key:string,label:string}>}
 *   `groups`: `groupId`, `songId` (ask `admin_linked_details` for this one),
 *   `title`, `songs` (songId, songbook, number, title), `differs` (detail keys,
 *   in screen order) and `tooMany`. `checked`: sets looked at in this call.
 *   `next`: give it as `after` for more; null when there are none. 409
 *   `not_ready`.
 */
function linkedDetailsGroups(\mysqli $db, int $after = 0, bool $all = false, array $limits = []): array
{
    if (!linkedDetailsReady($db)
        || $db->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongLinks'")->fetch_row() === null) {
        $no = static fn(int $status, string $reason, string $error): array
            => ['ok' => false, 'status' => $status, 'reason' => $reason, 'error' => $error];
        return $no(409, 'not_ready', 'Run the "Linked song details" card on the database setup page first.');
    }
    $limits += LINKED_DETAILS_LIST_LIMITS;
    $start = microtime(true);
    $fields = array_map(static fn(array $f): array => ['key' => $f['key'], 'label' => $f['label']], linkedDetailsFields());

    /* One more set than a call can reach, to know whether any are left. */
    $take = max(1, (int)ceil($limits['songs'] / 2)) + 1;
    /* @disabled-visible: admin surface (#1765) — staff compare a disabled songbook's copies too. */
    $st = $db->prepare('SELECT l.`GroupId` FROM `tblSongLinks` l JOIN `tblSongs` s ON s.`SongId` = l.`SongId`
                         WHERE l.`GroupId` > ? AND ' . songVisibleSql($db, 's') . '
                         GROUP BY l.`GroupId` HAVING COUNT(*) > 1 ORDER BY l.`GroupId` LIMIT ?');
    $st->bind_param('ii', $after, $take);
    $st->execute();
    $groupIds = array_map('intval', array_column($st->get_result()->fetch_all(MYSQLI_NUM), 0));
    $st->close();

    $members = [];
    if ($groupIds !== []) {
        /* @disabled-visible: admin surface (#1765). */
        $st = $db->prepare('SELECT l.`GroupId`, s.`SongId`, s.`SongbookAbbr`, s.`Number`, s.`Title`
                              FROM `tblSongLinks` l JOIN `tblSongs` s ON s.`SongId` = l.`SongId`
                             WHERE l.`GroupId` IN (' . implode(',', array_fill(0, count($groupIds), '?')) . ') AND ' . songVisibleSql($db, 's') . '
                             ORDER BY l.`GroupId`, s.`SongId`');
        $st->bind_param(str_repeat('i', count($groupIds)), ...$groupIds);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_NUM) as [$g, $sid, $book, $number, $title]) {
            $members[(int)$g][] = ['songId' => (string)$sid, 'songbook' => (string)$book, 'number' => (int)$number > 0 ? (int)$number : null, 'title' => (string)$title];
        }
        $st->close();
    }

    $rows = [];
    $checked = 0;
    $seen = 0;
    $loaded = null;
    $loadedGroups = [];
    foreach ($groupIds as $i => $groupId) {
        if ($checked > 0 && (count($rows) >= $limits['rows'] || $seen >= $limits['songs'] || microtime(true) - $start >= $limits['seconds'])) { break; }
        $songs = $members[$groupId] ?? [];
        $checked++;
        $seen += count($songs);
        $after = $groupId;
        if (count($songs) < 2) { continue; }
        $row = ['groupId' => $groupId, 'songId' => $songs[0]['songId'], 'title' => $songs[0]['title'], 'songs' => $songs, 'differs' => [], 'tooMany' => false];
        if (count($songs) > LINKED_DETAILS_MAX_SONGS) {
            $rows[] = ['tooMany' => true] + $row;
            continue;
        }
        if (!isset($loadedGroups[$groupId])) {
            /* One read for this set and as many of the next ones as fit. */
            $ids = [];
            $loadedGroups = [];
            foreach (array_slice($groupIds, $i) as $next) {
                $more = array_column($members[$next] ?? [], 'songId');
                if (count($ids) + count($more) > LINKED_DETAILS_MAX_SONGS) { break; }
                $ids = array_merge($ids, $more);
                $loadedGroups[$next] = $more;
            }
            $loaded = linkedDetailsLoad($db, $ids);
        }
        $set = array_intersect_key($loaded['songs'], array_flip($loadedGroups[$groupId]));
        /* Removed or unlinked since the list of members was read. */
        $set = array_filter($set, static fn(array $s): bool => $s['groupId'] === $groupId);
        if (count($set) < 2) { continue; }
        $compared = linkedDetailsCompareLoaded(['songs' => $set] + $loaded);
        if (!$compared['ok']) { continue; }
        $differing = $compared['outOfStep'] === [] ? [] : array_merge([], ...array_values($compared['outOfStep']));
        $row['differs'] = array_values(array_intersect(array_column($fields, 'key'), $differing));
        if ($row['differs'] === [] && !$all) { continue; }
        $row['songId'] = (string)$compared['sourceId'];
        $row['title'] = $compared['songs'][$compared['sourceId']]['title'];
        $rows[] = $row;
    }

    return ['ok' => true, 'groups' => $rows, 'checked' => $checked, 'next' => $checked < count($groupIds) ? $after : null, 'fields' => $fields];
}

/* ---- apply and undo (plan section 6) ---------------------------------- */

/**
 * Lock these songs, in SongId order, then their link rows. Every writer here
 * takes them in this order. Locking reads only, so the plain reads that follow
 * see what others committed before the locks were granted.
 *
 * @return list<int> The group of each of them that is in one.
 */
function linkedDetailsLock(\mysqli $db, array $ids): array
{
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $groups = [];
    foreach (['tblSongs', 'tblSongLinks'] as $table) {
        $column = $table === 'tblSongs' ? '0' : '`GroupId`';
        /* @deleted-visible: a lock by direct id, staff write path (#1694). */
        /* @disabled-visible: same reasoning, one predicate over (#1765). */
        $st = $db->prepare("SELECT {$column} FROM `{$table}` WHERE `SongId` IN ({$ph}) ORDER BY `SongId` FOR UPDATE");
        $st->bind_param(str_repeat('s', count($ids)), ...$ids);
        $st->execute();
        $found = $st->get_result()->fetch_all(MYSQLI_NUM);
        $st->close();
        if ($table === 'tblSongLinks') { $groups = array_map(static fn(array $r): int => (int)$r[0], $found); }
    }
    return $groups;
}

/** The songs that no longer match the fingerprint the person was shown (a missing one counts). */
function linkedDetailsChanged(array $songs, array $shown, array $translations, array $answers): array
{
    $shown = array_change_key_case($shown);
    $changed = [];
    foreach ($songs as $sid => $song) {
        $was = $shown[strtolower((string)$sid)] ?? null;
        /* linkedDetailsCompare() has already worked it out, before it dropped the lyric lines. */
        $now = $song['fingerprint'] ?? linkedDetailsFingerprint($song, $translations, $answers);
        if ($was !== $now) { $changed[] = (string)$sid; }
    }
    return $changed;
}

/** Are the batch tables there (the "linked song details" card)? */
function linkedDetailsBatchesReady(\mysqli $db): bool
{
    return (int)$db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()
                               AND TABLE_NAME IN ('tblSongDetailBatches', 'tblSongDetailBatchItems', 'tblSongRevisions')")->fetch_row()[0] === 3;
}

/**
 * Make one detail of one song hold `$wanted`, through the editor's own writers.
 * The caller holds the transaction and the history rows.
 *
 * @param mixed         $now     What the song holds, as linkedDetailsLoad() read it.
 * @param list<string>  $removed Names taken off, for the tidy-up after commit.
 * @param bool          $exact   Undo: put a tune back with exactly its old link, or none.
 */
function linkedDetailsWrite(\mysqli $db, string $songId, array $field, mixed $now, mixed $wanted, ?int $userId, array &$removed, bool $exact): void
{
    $key = $field['key'];
    $shared = static function (string $name, mixed $value) use ($db, $songId): void {
        /* A refused value (a year out of range) is only ever one being put back: `value` still holds it. */
        ed2_songSharedFieldApply($db, $songId, $name, ed2_songSharedFieldClean($name, $value)['value']);
    };
    switch ($key) {
        case 'writers': case 'adaptors': case 'translators': case 'composers': case 'arrangers':
            $table = $field['credit'];
            $add = array_slice($wanted, count($now));
            if (array_slice($wanted, 0, count($now)) !== $now) {
                $st = $db->prepare("SELECT `Id` FROM `{$table}` WHERE `SongId` = ? ORDER BY `Id` FOR UPDATE");
                $st->bind_param('s', $songId);
                $st->execute();
                $rows = $st->get_result()->fetch_all(MYSQLI_NUM);
                $st->close();
                foreach ($rows as [$creditId]) { ed2_creditRemove($db, $songId, $table, (int)$creditId); }
                $removed = array_merge($removed, array_values(array_diff($now, $wanted)));
                $add = $wanted;
            }
            foreach ($add as $name) {
                $entry = creditEntryNormalise((string)$name);
                if ($entry !== null) { ed2_creditApply($db, $songId, $table, 0, mb_substr($entry['name'], 0, 255), $entry); }
            }
            return;
        case 'tune':
            $id = (int)$wanted['id'];
            ed2_songTuneApply($db, $songId, (string)$wanted['name'], $exact || $id > 0 ? $id : null);
            return;
        case 'firstPublishedYear': case 'iswc': case 'ccli':
            $shared($key, $wanted);
            return;
        case 'copyright':
            if ($wanted['statement'] !== $now['statement']) { $shared('copyright', $wanted['statement']); }
            if ($wanted['years'] !== $now['years']) { $shared('copyrightYears', $wanted['years']); }
            /* Replacing rewrites every holder row, so only when the holders themselves differ. */
            $replace = linkedDetailsHolders($wanted['holders']) !== linkedDetailsHolders($now['holders']);
            if ($replace) {
                $result = songCopyrightHoldersReplace($db, $songId, $wanted['holders'], $userId, false);
                if (!$result['ok']) { throw new \RuntimeException('The copyright holders of ' . $songId . ' could not be saved.'); }
            }
            /* Replacing drops each holder's note and rights dates, so undo puts them back. */
            if ($exact && ($replace || linkedDetailsHolderExtras($wanted['holders']) !== linkedDetailsHolderExtras($now['holders']))) {
                songCopyrightHoldersRestoreDetails($db, $songId, $wanted['holders']);
            }
            return;
        case 'originCity':
            $shared('originCity', $wanted['name']);
            $shared('originCityId', $wanted['cityId']);
            return;
        case 'themes':
            $had = array_map('intval', array_column($now, 'id'));
            $want = array_map('intval', array_column($wanted, 'id'));
            foreach (array_diff($had, $want) as $tagId) { ed2_songTagRemove($db, $songId, $tagId); }
            foreach (array_diff($want, $had) as $tagId) { ed2_songTagAdd($db, $songId, $tagId, $userId); }
            return;
        case 'altTitles':
            $had = array_column($now, 'title');
            $gone = array_diff($had, array_column($wanted, 'title'));
            if ($gone !== []) {
                foreach (songAltTitlesList($db, $songId) as $row) {
                    if (in_array($row['title'], $gone, true)) { songAltTitleDelete($db, $songId, (int)$row['id']); }
                }
            }
            foreach ($wanted as $t) {
                /* Each title with its own language, never another's. Stored data is
                   copied exactly as it is (#2544): asked to keep it as typed, then
                   the tick is taken off again unless the source had it. */
                if (!in_array($t['title'], $had, true)) {
                    $added = songAltTitleAdd($db, $songId, $t['title'], $t['language'], null, true);
                    if ($added['created'] && empty($t['asTyped'])) {
                        songTitleSetAsTyped($db, 'tblSongAlternativeTitles', $added['id'], false);
                    }
                    if ($added['created'] && ($t['typed'] ?? null) !== null) {
                        songTitleSetTyped($db, 'tblSongAlternativeTitles', $added['id'], (string)$t['typed']);
                    }
                }
            }
            return;
        default:
            throw new \InvalidArgumentException('Not a detail that can be copied: ' . $key);
    }
}

/** Copyright holders as they are compared: names and roles, ignoring capitals. */
function linkedDetailsHolders(array $holders): array
{
    return array_map(static fn(array $h): array => [mb_strtolower(trim((string)$h['name'])), (string)$h['role']], $holders);
}

/** Each holder's note and rights dates, in order. */
function linkedDetailsHolderExtras(array $holders): array
{
    return array_map(static fn(array $h): array => [$h['note'] ?? null, $h['validFrom'] ?? null, $h['validTo'] ?? null], array_values($holders));
}

/** One value in the form two readings of it are compared in. */
function linkedDetailsForm(string $key, mixed $value): mixed
{
    switch ($key) {
        case 'writers': case 'adaptors': case 'translators': case 'composers': case 'arrangers':
            return array_map('strval', array_values((array)$value));
        case 'tune':
            return [trim((string)$value['name']), (int)$value['id']];
        case 'firstPublishedYear':
            return (int)$value;
        case 'copyright':
            return [(string)$value['statement'], (string)$value['years'], linkedDetailsHolders($value['holders']), linkedDetailsHolderExtras($value['holders'])];
        case 'originCity':
            return [(string)$value['name'], (int)$value['cityId']];
        case 'themes':
            $ids = array_map('intval', array_column($value, 'id'));
            sort($ids);
            return $ids;
        case 'altTitles':
            $titles = array_map(static fn(array $t): array => [(string)$t['title'], (string)$t['language']], $value);
            sort($titles);
            return $titles;
        default:
            return (string)$value;
    }
}

/** Did the write leave what was asked for? `$exact` is for undo. */
function linkedDetailsReached(string $key, mixed $wanted, mixed $stored, bool $exact): bool
{
    switch ($key) {
        case 'writers': case 'adaptors': case 'translators': case 'composers': case 'arrangers':
            /* The writer trims a name and keeps one row per name, so an old list is compared that way. */
            if ($exact) {
                $tidy = static fn(array $l): array => linkedDetailsMissingPeople(array_map(static fn($n): string => trim((string)$n), $l), []);
                return $tidy($wanted) === $tidy($stored);
            }
            break;
        case 'tune':
            /* A tune typed on the source with no record gets one here, as in the editor. */
            if (!$exact && (int)$wanted['id'] <= 0) {
                return mb_strtolower(trim((string)$wanted['name'])) === mb_strtolower(trim((string)$stored['name']));
            }
            break;
        case 'copyright':
            /* A copy keeps its own holder notes and dates when the holders do not change. */
            if (!$exact) { return array_slice(linkedDetailsForm($key, $wanted), 0, 3) === array_slice(linkedDetailsForm($key, $stored), 0, 3); }
            break;
        case 'altTitles':
            /* The writer may tidy a language tag. */
            if (!$exact) {
                $titles = static function (array $l): array { $x = array_column($l, 'title'); sort($x); return $x; };
                return $titles($wanted) === $titles($stored);
            }
            break;
    }
    return linkedDetailsForm($key, $wanted) === linkedDetailsForm($key, $stored);
}

/**
 * Write the details of several songs, with a history row before and after each,
 * and read back what is now stored. The caller holds the transaction and the
 * locks. Undo and apply both come through here.
 *
 * @param array<string,array<string,array{now:mixed,wanted:mixed}>> $work [songId][fieldKey]
 * @return array{stored:array<string,array>, removed:list<string>, missed:list<array{songId:string,field:string,why:string}>}
 *   `missed`: what did not end up as asked, or was refused by a writer (`why`
 *   holds its words; blank otherwise). The caller must then roll back: after a
 *   refusal nothing further is written.
 */
function linkedDetailsWriteAll(\mysqli $db, array $work, ?int $userId, string $action, bool $exact): array
{
    $fields = array_column(linkedDetailsFields(), null, 'key');
    $removed = [];
    ksort($work, SORT_STRING);
    foreach ($work as $sid => $changes) {
        $sid = (string)$sid;
        /* Forced and strict: no copy, no change. */
        ed2_touchRevision($db, $sid, $userId, 'before-' . $action, true, true);
        foreach ($changes as $key => $change) {
            try {
                linkedDetailsWrite($db, $sid, $fields[$key], $change['now'], $change['wanted'], $userId, $removed, $exact);
            } catch (\Throwable $e) {
                if (songRelocateIsTransactionFatal($e)) { throw $e; }
                if (!linkedDetailsIsRefusal($e, $exact)) { throw $e; }
                return ['stored' => [], 'removed' => [], 'missed' => [['songId' => $sid, 'field' => (string)$key, 'why' => $e->getMessage()]]];
            }
        }
        /* A change to a credit alone does not touch the song row, and offline copies look at its changed time. */
        $st = $db->prepare('UPDATE `tblSongs` SET `UpdatedAt` = CURRENT_TIMESTAMP WHERE `SongId` = ?');
        $st->bind_param('s', $sid);
        $st->execute();
        $st->close();
        ed2_touchRevision($db, $sid, $userId, $action, true, true);
    }

    $stored = linkedDetailsLoad($db, array_map('strval', array_keys($work)))['songs'];
    $missed = [];
    foreach ($work as $sid => $changes) {
        foreach ($changes as $key => $change) {
            if (!isset($stored[$sid]) || !linkedDetailsReached($key, $change['wanted'], $stored[$sid]['values'][$key], $exact)) {
                $missed[] = ['songId' => (string)$sid, 'field' => (string)$key, 'why' => ''];
            }
        }
    }
    return ['stored' => $stored, 'removed' => $removed, 'missed' => $missed];
}

/**
 * Did a writer turn this value down (as opposed to the database failing)? Undo
 * also counts an old value the database will not take back.
 */
function linkedDetailsIsRefusal(\Throwable $e, bool $exact): bool
{
    if ($e instanceof \mysqli_sql_exception) {
        /* Duplicate, bad value, bad date, too long, or the record it names is gone. */
        return $exact && in_array((int)$e->getCode(), [1062, 1292, 1366, 1406, 1452], true);
    }
    return $e instanceof \InvalidArgumentException || ($exact && $e instanceof \RuntimeException);
}

/** The writers apply and undo use. Loaded here so that comparing needs none of them. */
function linkedDetailsRequireWriters(): void
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_editor_core.php';
}

/** The ticks in a request, [songId][fieldKey], without the empty ones. Preview and apply read them the same way. */
function linkedDetailsChoices(mixed $raw): array
{
    $choices = [];
    foreach (is_array($raw) ? $raw : [] as $sid => $picked) {
        $picked = array_filter(is_array($picked) ? $picked : [], static fn($c): bool => $c !== null && $c !== '' && $c !== false);
        if ($picked !== []) { $choices[trim((string)$sid)] = $picked; }
    }
    return $choices;
}

/**
 * Copy the chosen details to linked copies. Everything asked for is written, or
 * nothing is. It opens its own transaction.
 *
 * @param array $request `sourceId`; `choices` [songId][fieldKey] => `fill`, `add`
 *   or `replace` (a copy or detail left out is not touched); `fingerprints`
 *   [songId] => the fingerprint the preview showed, for the source and every copy;
 *   `previewKey` as the preview gave it.
 * @return array{ok:bool,status?:int,reason?:string,error?:string,songs?:list<string>,blocked?:list<array>,batchId?:int,changed?:array<string,array<string,string>>}
 *   `changed`: [songId][fieldKey] => action. Refusals: 422 `bad_request`,
 *   `nothing_chosen`, `too_many`, `not_offered` (with `blocked`), `bad_value`,
 *   `would_not_match`; 404 `not_found`; 409 `not_ready`, `not_linked`,
 *   `changed_since_preview` (with `songs`), `not_as_previewed`.
 */
function linkedDetailsApply(\mysqli $db, array $request, ?int $userId): array
{
    $no = static fn(int $status, string $reason, string $error): array
        => ['ok' => false, 'status' => $status, 'reason' => $reason, 'error' => $error];

    $sourceId = is_string($request['sourceId'] ?? null) ? trim($request['sourceId']) : '';
    $shown    = is_array($request['fingerprints'] ?? null) ? $request['fingerprints'] : [];
    $choices  = linkedDetailsChoices($request['choices'] ?? null);
    $previewKey = is_string($request['previewKey'] ?? null) ? $request['previewKey'] : '';
    if ($sourceId === '' || $shown === [] || $previewKey === '') { return $no(422, 'bad_request', 'The song to copy from, or what the preview showed, is missing.'); }
    if ($choices === []) { return $no(422, 'nothing_chosen', 'Nothing was chosen to copy.'); }
    if (count($choices) > LINKED_DETAILS_MAX_SONGS - 1) {
        return $no(422, 'too_many', 'At most ' . (LINKED_DETAILS_MAX_SONGS - 1) . ' copies can be changed at a time.');
    }
    if (!linkedDetailsBatchesReady($db)) {
        return $no(409, 'not_ready', 'Run the "Linked song details" card on the database setup page first.');
    }
    linkedDetailsRequireWriters();
    $ids = [mb_strtolower($sourceId) => $sourceId];
    foreach (array_keys($choices) as $sid) { $ids += [mb_strtolower((string)$sid) => (string)$sid]; }
    $ids = array_values($ids);
    if (count($ids) < 2) { return $no(422, 'bad_request', 'Choose a copy other than the one you are copying from.'); }

    $db->begin_transaction();
    try {
        linkedDetailsLock($db, $ids);
        /* Also checks that every one of them is in the source's group. */
        $now = linkedDetailsCompare($db, $ids, $sourceId);
        if (!$now['ok']) {
            $db->rollback();
            return $now;
        }
        $songs = $now['songs'];
        $sourceId = (string)$now['sourceId'];
        $changed = linkedDetailsChanged($songs, $shown, [], []);
        if ($changed !== []) {
            $db->rollback();
            return $no(409, 'changed_since_preview', 'Changed since the preview: ' . implode(', ', $changed) . '. Nothing was written. Preview again.')
                + ['songs' => $changed];
        }

        /* The ids as the database writes them. */
        $known = [];
        foreach (array_keys($songs) as $sid) { $known[mb_strtolower((string)$sid)] = (string)$sid; }
        $picked = [];
        foreach ($choices as $sid => $rows) { $picked[$known[mb_strtolower((string)$sid)] ?? $sid] = $rows; }

        $targets = $songs;
        unset($targets[$sourceId]);
        $plan = linkedDetailsPlan($songs[$sourceId], array_values(array_intersect_key($targets, $picked)), $picked);
        $work = [];
        $actions = [];
        $blocked = [];
        foreach ($plan as $sid => $rows) {
            foreach ($rows as $key => $row) {
                if ($row['action'] === 'blocked') {
                    $blocked[] = ['songId' => (string)$sid, 'field' => (string)$key, 'why' => (string)$row['warning']];
                } elseif ($row['action'] !== 'none') {
                    $work[$sid][$key] = ['now' => $row['before'], 'wanted' => $row['after']];
                    $actions[$sid][$key] = $row['action'];
                }
            }
        }
        /* A choice for the song being copied from is not in the plan of any copy. */
        if (isset($picked[$sourceId])) {
            foreach (array_keys($picked[$sourceId]) as $key) { $blocked[] = ['songId' => $sourceId, 'field' => (string)$key, 'why' => 'That is the song being copied from.']; }
        }
        if ($blocked !== []) {
            $db->rollback();
            return $no(422, 'not_offered', 'Some of what was chosen cannot be done, so nothing was written.') + ['blocked' => $blocked];
        }
        if ($work === []) {
            $db->rollback();
            return $no(422, 'nothing_chosen', 'Nothing was chosen to copy.');
        }
        /* Worked out again from what is here now, under the lock. */
        if (!hash_equals(linkedDetailsPreviewKey($sourceId, $actions, $songs), $previewKey)) {
            $db->rollback();
            return $no(409, 'not_as_previewed', 'This is not what the preview showed. Nothing was written. Preview again.');
        }

        /* The numbers as they were: a Work only follows a correction of these. */
        $numbersBefore = [];
        foreach ($work as $sid => $changes) {
            if (isset($changes['iswc']) || isset($changes['ccli'])) {
                $sid = (string)$sid;
                /* @deleted-visible: identifier read on an editor write path (#1694).
                   @disabled-visible: same reasoning (#1765). */
                $st = $db->prepare('SELECT `Ccli` AS `ccli`, `Iswc` AS `iswc` FROM `tblSongs` WHERE `SongId` = ?');
                $st->bind_param('s', $sid);
                $st->execute();
                $numbersBefore[$sid] = $st->get_result()->fetch_assoc() ?: null;
                $st->close();
            }
        }

        $result = linkedDetailsWriteAll($db, $work, $userId, 'linked', false);
        if ($result['missed'] !== []) {
            $db->rollback();
            $labels = array_column(linkedDetailsFields(), 'label', 'key');
            $named = implode('; ', array_map(static fn(array $m): string => $m['songId'] . ': ' . $labels[$m['field']], $result['missed']));
            $refused = $result['missed'][0]['why'];
            $what = $refused === ''
                ? "These would not have ended up as the preview showed, so nothing was written: {$named}."
                : "A value was refused for {$named}, so nothing was written: {$refused}";
            return $no(422, $refused === '' ? 'would_not_match' : 'bad_value',
                "{$what} Untick this detail, or correct it on the source song ({$sourceId}), then preview again.") + ['blocked' => $result['missed']];
        }

        $groupId = (int)$songs[$sourceId]['groupId'];
        $st = $db->prepare("INSERT INTO `tblSongDetailBatches` (`Kind`, `SourceSongId`, `GroupId`, `CreatedBy`) VALUES ('details', ?, ?, ?)");
        $st->bind_param('sii', $sourceId, $groupId, $userId);
        $st->execute();
        $batchId = (int)$db->insert_id;
        $st->close();
        $st = $db->prepare('INSERT INTO `tblSongDetailBatchItems` (`BatchId`, `SongId`, `FieldKey`, `BeforeJson`, `AfterJson`) VALUES (?, ?, ?, ?, ?)');
        foreach ($work as $sid => $changes) {
            foreach ($changes as $key => $change) {
                $sid = (string)$sid;
                $before = json_encode($change['now'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                /* What is STORED, so that undo can tell whether anyone has changed it since. */
                $after = json_encode($result['stored'][$sid]['values'][$key], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $st->bind_param('issss', $batchId, $sid, $key, $before, $after);
                $st->execute();
            }
        }
        $st->close();
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        throw $e;
    }

    /* After commit, as the editor does. Each of these keeps its own failures to itself. */
    foreach ($actions as $sid => $rows) {
        $sid = (string)$sid;
        if (isset($rows['iswc']) || isset($rows['ccli'])) { ed2_songWorkAutolink($db, $sid, $numbersBefore[$sid] ?? null); }
        pdRecomputeForSong($db, $sid);
        logActivity('admin.song.linked_details', 'song', $sid,
            ['source' => $sourceId, 'batch' => $batchId, 'fields' => $rows], 'success', $userId);
    }
    foreach (array_unique($result['removed']) as $name) { musicianReapOrphanedAutoRow($db, (string)$name, 0); }

    return ['ok' => true, 'batchId' => $batchId, 'changed' => $actions];
}

/**
 * Put back what one batch changed. A detail changed again since is left alone and
 * named, and so is one that can no longer be written back as it was; the rest is
 * still undone. A partly undone batch can be undone again for what is left. It
 * opens its own transaction.
 *
 * @return array{ok:bool,status?:int,reason?:string,error?:string,batchStatus?:string,restored?:array<string,list<string>>,left?:list<array{songId:string,field:string,why:string}>,notes?:list<string>}
 *   `batchStatus`: `undone`, `partly_undone`, or `applied` when everything has
 *   been changed since. `restored`: what THIS call put back. Refusals: 404
 *   `not_found`; 409 `not_ready`, `already_undone`.
 */
function linkedDetailsUndo(\mysqli $db, int $batchId, ?int $userId): array
{
    $no = static fn(int $status, string $reason, string $error): array
        => ['ok' => false, 'status' => $status, 'reason' => $reason, 'error' => $error];
    if (!linkedDetailsBatchesReady($db)) {
        return $no(409, 'not_ready', 'Run the "Linked song details" card on the database setup page first.');
    }
    linkedDetailsRequireWriters();
    $itemsOf = static function () use ($db, $batchId): array {
        $st = $db->prepare('SELECT `SongId`, `Id`, `FieldKey`, `BeforeJson`, `AfterJson`, `UndoStatus` FROM `tblSongDetailBatchItems` WHERE `BatchId` = ? ORDER BY `Id`');
        $st->bind_param('i', $batchId);
        $st->execute();
        $all = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        return $all;
    };
    $ids = array_values(array_unique(array_column($itemsOf(), 'SongId')));
    $fields = array_column(linkedDetailsFields(), null, 'key');

    /* What could not be written back. Each attempt that finds more is rolled back
       whole and run again without them, so the loop ends. */
    $cannot = [];
    while (true) {
        $db->begin_transaction();
        try {
            if ($ids !== []) { linkedDetailsLock($db, $ids); }
            /* A locking read, so a second undo waits here and then sees what the first did. */
            $st = $db->prepare('SELECT `Kind`, `Status` FROM `tblSongDetailBatches` WHERE `Id` = ? FOR UPDATE');
            $st->bind_param('i', $batchId);
            $st->execute();
            $batch = $st->get_result()->fetch_assoc();
            $st->close();
            if (!$batch || $batch['Kind'] !== 'details') {
                $db->rollback();
                return $no(404, 'not_found', 'There is no such change to undo.');
            }
            if ($batch['Status'] === 'undone') {
                $db->rollback();
                return $no(409, 'already_undone', 'This change has already been undone.');
            }

            $songs = $ids === [] ? [] : linkedDetailsLoad($db, $ids)['songs'];
            $work = [];
            $statuses = [];
            $left = [];
            foreach ($itemsOf() as $item) {
                if ($item['UndoStatus'] === 'restored') { continue; }
                $itemId = (int)$item['Id'];
                $sid = (string)$item['SongId'];
                $key = (string)$item['FieldKey'];
                $label = $fields[$key]['label'] ?? $key;
                $leave = static function (string $status, string $why) use (&$statuses, &$left, $itemId, $sid, $key): void {
                    $statuses[$itemId] = $status;
                    $left[] = ['songId' => $sid, 'field' => $key, 'why' => $why];
                };
                /* A merge moved this row from a song that no longer exists: never written back. */
                if ($item['UndoStatus'] === 'merged') {
                    $left[] = ['songId' => $sid, 'field' => $key, 'why' => "{$label} was copied to a song since merged into {$sid}, so it was left alone."];
                    continue;
                }
                if (!isset($songs[$sid], $fields[$key]) || isset($songs[$sid]['unavailable'][$key])) {
                    $leave('song_removed', "{$label} on {$sid} could not be reached, so it was left alone.");
                    continue;
                }
                $current = $songs[$sid]['values'][$key];
                if (linkedDetailsForm($key, $current) !== linkedDetailsForm($key, json_decode((string)$item['AfterJson'], true))) {
                    $leave('changed', "{$label} on {$sid} was changed since, so it was left alone.");
                    continue;
                }
                $before = json_decode((string)$item['BeforeJson'], true);
                if (isset($cannot[$sid][$key]) || ($key === 'originCity' && !linkedDetailsPlaceExists($db, (int)$before['cityId']))) {
                    $leave('could_not_restore', "{$label} on {$sid} could not be put back as it was, so it was left as it is.");
                    continue;
                }
                $work[$sid][$key] = ['now' => $current, 'wanted' => $before];
                $statuses[$itemId] = 'restored';
            }

            $result = $work === [] ? ['removed' => [], 'missed' => []] : linkedDetailsWriteAll($db, $work, $userId, 'linked-undo', true);
            if ($result['missed'] !== []) {
                $db->rollback();
                foreach ($result['missed'] as $m) {
                    error_log("[linkedDetailsUndo] batch {$batchId}: {$m['songId']} {$m['field']} cannot be restored. {$m['why']}");
                    $cannot[$m['songId']][$m['field']] = true;
                }
                continue;
            }

            $st = $db->prepare('UPDATE `tblSongDetailBatchItems` SET `UndoStatus` = ? WHERE `Id` = ?');
            foreach ($statuses as $itemId => $status) {
                $st->bind_param('si', $status, $itemId);
                $st->execute();
            }
            $st->close();
            $batchStatus = match (true) {
                $left === [] => 'undone',
                $work !== [] || $batch['Status'] === 'partly_undone' || in_array('could_not_restore', $statuses, true) => 'partly_undone',
                default => 'applied',
            };
            if ($work !== [] || $batchStatus !== $batch['Status']) {
                $st = $db->prepare('UPDATE `tblSongDetailBatches` SET `Status` = ?, `UndoneBy` = ?, `UndoneAt` = CURRENT_TIMESTAMP WHERE `Id` = ?');
                $st->bind_param('sii', $batchStatus, $userId, $batchId);
                $st->execute();
                $st->close();
            }
            $db->commit();
            break;
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
    }

    $restored = [];
    $notes = [];
    foreach ($work as $sid => $changes) {
        $sid = (string)$sid;
        $restored[$sid] = array_keys($changes);
        if (isset($changes['iswc']) || isset($changes['ccli'])) {
            $notes[] = "The ISWC or CCLI number on {$sid} was put back. A link to a Work made from it is not removed.";
        }
        pdRecomputeForSong($db, $sid);
        logActivity('admin.song.linked_details_undo', 'song', $sid,
            ['batch' => $batchId, 'fields' => $restored[$sid]], 'success', $userId);
    }
    if ($work !== []) {
        $notes[] = 'A copyright holder that had only been typed, or a publisher or tune renamed since, may come back linked or under its new name.';
        $notes[] = 'A musician record that was made automatically, and has since been removed, may be made again.';
        $notes[] = 'Records made while copying (a tune, publisher or musician) are not removed by undo.';
    }
    foreach (array_unique($result['removed']) as $name) { musicianReapOrphanedAutoRow($db, (string)$name, 0); }

    return ['ok' => true, 'batchStatus' => $batchStatus, 'restored' => $restored, 'left' => $left, 'notes' => $notes];
}

/** Can this origin place still be written? None (0) always can. */
function linkedDetailsPlaceExists(\mysqli $db, int $placeId): bool
{
    if ($placeId <= 0) { return true; }
    /* Locked, so it cannot go between this check and the write. */
    $st = $db->prepare('SELECT 1 FROM `tblPlaces` WHERE `Id` = ? LOCK IN SHARE MODE');
    $st->bind_param('i', $placeId);
    $st->execute();
    $found = $st->get_result()->fetch_row() !== null;
    $st->close();
    return $found;
}

/**
 * The copies made among the songs of one link group, newest first, for the
 * screen that offers to undo them. Reads only.
 *
 * A batch is listed when its source, or any song it changed, is in the group
 * NOW. The group number stored on a batch is not used: joining groups changes a
 * song's number, and a number freed by a group is given to the next one.
 *
 * @return list<array{id:int,sourceSongId:?string,status:string,createdBy:?int,createdByName:?string,createdAt:string,undoneBy:?int,undoneByName:?string,undoneAt:?string,songs:array<string,array<string,string>>}>
 *   `songs`: [songId][fieldKey] => '' (not undone yet), `restored`, `changed`,
 *   `song_removed`, `could_not_restore` or `merged` (came from a song since merged into
 *   this one; never undone). Times are as the database gives them.
 */
function linkedDetailsBatches(\mysqli $db, int $groupId): array
{
    if ($groupId <= 0 || !linkedDetailsBatchesReady($db)
        || $db->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongLinks'")->fetch_row() === null) { return []; }
    $st = $db->prepare("SELECT b.`Id`, b.`SourceSongId`, b.`Status`, b.`CreatedBy`, COALESCE(NULLIF(c.`DisplayName`, ''), c.`Username`), b.`CreatedAt`, b.`UndoneBy`, COALESCE(NULLIF(u.`DisplayName`, ''), u.`Username`), b.`UndoneAt`
                          FROM `tblSongDetailBatches` b
                          LEFT JOIN `tblUsers` c ON c.`Id` = b.`CreatedBy`
                          LEFT JOIN `tblUsers` u ON u.`Id` = b.`UndoneBy`
                         WHERE b.`Kind` = 'details'
                           AND (EXISTS (SELECT 1 FROM `tblSongLinks` l WHERE l.`GroupId` = ? AND l.`SongId` = b.`SourceSongId`)
                             OR EXISTS (SELECT 1 FROM `tblSongDetailBatchItems` i JOIN `tblSongLinks` l ON l.`SongId` = i.`SongId`
                                         WHERE i.`BatchId` = b.`Id` AND l.`GroupId` = ?))
                         ORDER BY b.`Id` DESC LIMIT 50");
    $st->bind_param('ii', $groupId, $groupId);
    $st->execute();
    $batches = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_NUM) as [$id, $source, $status, $by, $byName, $at, $undoneBy, $undoneByName, $undoneAt]) {
        $batches[(int)$id] = ['id' => (int)$id, 'sourceSongId' => $source, 'status' => $status, 'createdBy' => $by === null ? null : (int)$by,
            'createdByName' => $byName, 'createdAt' => $at, 'undoneBy' => $undoneBy === null ? null : (int)$undoneBy,
            'undoneByName' => $undoneByName, 'undoneAt' => $undoneAt, 'songs' => []];
    }
    $st->close();
    if ($batches === []) { return []; }
    $st = $db->prepare('SELECT `BatchId`, `SongId`, `FieldKey`, `UndoStatus` FROM `tblSongDetailBatchItems`
                         WHERE `BatchId` IN (' . implode(',', array_fill(0, count($batches), '?')) . ') ORDER BY `Id`');
    $ids = array_keys($batches);
    $st->bind_param(str_repeat('i', count($ids)), ...$ids);
    $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_NUM) as [$batchId, $songId, $field, $undo]) {
        /* After a merge one song can have two rows for a detail: its own status is the one shown. */
        if ($undo === 'merged' && isset($batches[(int)$batchId]['songs'][$songId][$field])) { continue; }
        if (($batches[(int)$batchId]['songs'][$songId][$field] ?? '') === 'merged') { unset($batches[(int)$batchId]['songs'][$songId][$field]); }
        $batches[(int)$batchId]['songs'][$songId][$field] = $undo;
    }
    $st->close();
    return array_values($batches);
}

/* ---- what a screen or an app is sent (plan section 9) ----------------- */

/** May the screens and the API be used: has the "linked song details" card been run? */
function linkedDetailsReady(\mysqli $db): bool
{
    return linkedDetailsBatchesReady($db) && linkedDetailsAnswersReady($db) && linkedDetailsDifferencesReady($db);
}

/** Is this song there, and not removed? */
function linkedDetailsSongThere(\mysqli $db, string $songId): bool
{
    /* @disabled-visible: admin surface (#1765). */
    $st = $db->prepare('SELECT 1 FROM `tblSongs` s WHERE s.`SongId` = ? AND ' . songVisibleSql($db, 's'));
    $st->bind_param('s', $songId);
    $st->execute();
    $found = $st->get_result()->fetch_row() !== null;
    $st->close();
    return $found;
}

/** The songs of one song's link group, removed songs left out. [] when it is in no group. */
function linkedDetailsMembers(\mysqli $db, string $songId): array
{
    if ($db->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongLinks'")->fetch_row() === null) { return []; }
    /* @disabled-visible: admin surface (#1765) — staff compare a disabled songbook's copies too. */
    $st = $db->prepare('SELECT s.`SongId` FROM `tblSongLinks` mine
                          JOIN `tblSongLinks` l ON l.`GroupId` = mine.`GroupId`
                          JOIN `tblSongs` s ON s.`SongId` = l.`SongId`
                         WHERE mine.`SongId` = ? AND ' . songVisibleSql($db, 's') . ' ORDER BY s.`SongId`');
    $st->bind_param('s', $songId);
    $st->execute();
    $ids = array_map('strval', array_column($st->get_result()->fetch_all(MYSQLI_NUM), 0));
    $st->close();
    return $ids;
}

/** A comparison without what only the server needs. Empty maps stay maps in JSON. */
function linkedDetailsForClient(array $compared): array
{
    foreach ($compared['songs'] as $sid => $song) {
        unset($compared['songs'][$sid]['titleKeys'], $compared['songs'][$sid]['accepted']);
        $compared['songs'][$sid]['unavailable'] = (object)$song['unavailable'];
    }
    $compared['accepted'] = array_map(static fn(array $marks): object => (object)$marks, $compared['accepted']);
    foreach (['differences', 'offerable', 'accepted', 'outOfStep'] as $key) { $compared[$key] = (object)$compared[$key]; }
    return $compared;
}

/**
 * One song's linked copies, compared, with the list of details and the copies
 * made before. Reads only.
 *
 * @param list<string> $songIds Narrows the comparison to these; [] takes the whole group.
 * @return array `ok`, then what linkedDetailsCompare() returns, plus `groupId`,
 *   `fields` (key, label, side, mode) and `batches`. Its refusals, plus 409
 *   `not_ready`; `too_many` also names the group's `members`.
 */
function linkedDetailsView(\mysqli $db, string $songId, ?string $sourceId, array $songIds = [], ?string $wordsId = null): array
{
    $no = static fn(int $status, string $reason, string $error): array
        => ['ok' => false, 'status' => $status, 'reason' => $reason, 'error' => $error];
    if (!linkedDetailsReady($db)) {
        return $no(409, 'not_ready', 'Run the "Linked song details" card on the database setup page first.');
    }
    $songId = trim($songId);
    /* The song asked about must itself be there: its group would still be found through a removed one. */
    if ($songId !== '' && !linkedDetailsSongThere($db, $songId)) {
        return $no(404, 'not_found', 'There is no such song.');
    }
    if ($songIds === []) {
        if ($songId === '') { return $no(422, 'bad_request', 'Say which song.'); }
        $songIds = linkedDetailsMembers($db, $songId);
        if (count($songIds) < 2) { return $no(409, 'not_linked', 'This song is not linked to any other.'); }
    }
    $compared = linkedDetailsCompare($db, $songIds, $sourceId, $wordsId);
    if (!$compared['ok']) {
        return $compared + ($compared['reason'] === 'too_many' ? ['members' => $songIds] : []);
    }
    $groupId = (int)$compared['songs'][$compared['sourceId']]['groupId'];
    $fields = array_map(static fn(array $f): array
        => ['key' => $f['key'], 'label' => $f['label'], 'side' => $f['side'], 'mode' => $f['mode']], linkedDetailsFields());

    return linkedDetailsForClient($compared) + ['groupId' => $groupId, 'fields' => $fields, 'batches' => linkedDetailsBatches($db, $groupId)];
}

/**
 * The warning for copies a person has confirmed as out of copyright, when
 * something is about to be copied onto them (D-194). The confirmation is kept;
 * the person is asked to check it still holds. Themes, alternative titles and
 * the origin city have no bearing on copyright and raise no warning. Pure.
 *
 * @param array<string,array> $songs As linkedDetailsCompare() returns them.
 * @param array<string,array> $plan  As linkedDetailsPlan() returns it.
 * @return list<array{songId:string,code:string,words:bool,music:bool,fields:list<string>,message:string}>
 */
function linkedDetailsPdWarnings(array $songs, array $plan): array
{
    $out = [];
    foreach ($plan as $sid => $rows) {
        $words = (bool)($songs[$sid]['publicDomain']['words']['confirmed'] ?? false);
        $music = (bool)($songs[$sid]['publicDomain']['music']['confirmed'] ?? false);
        $fields = array_keys(array_filter($rows, static fn(array $r): bool => in_array($r['action'], ['fill', 'add', 'replace'], true)));
        $fields = array_values(array_diff($fields, ['themes', 'altTitles', 'originCity']));
        if ((!$words && !$music) || $fields === []) { continue; }
        $what = $words && $music ? 'words and music' : ($words ? 'words' : 'music');
        $out[] = ['songId' => (string)$sid, 'code' => 'confirmed_public_domain', 'words' => $words, 'music' => $music, 'fields' => $fields,
            'message' => "{$sid} is confirmed out of copyright ({$what}). It stays confirmed: check that this is still true with these details copied."];
    }
    return $out;
}

/**
 * One hash of what a preview showed would be done: the song copied from and its
 * fingerprint, each action, and for each copy to be changed its fingerprint and
 * whether a person has confirmed its words or music out of copyright. Apply must
 * be given the same one, so it cannot write a value the preview did not show (a
 * mark gives a page new fingerprints, not a new preview), or write onto a copy
 * confirmed since without the person seeing the warning (D-194). Pure.
 *
 * @param array<string,array<string,string>> $actions [songId][fieldKey] => action.
 * @param array<string,array>                $songs   As linkedDetailsCompare() returns them.
 */
function linkedDetailsPreviewKey(string $sourceId, array $actions, array $songs): string
{
    ksort($actions, SORT_STRING);
    $copies = [];
    foreach ($actions as $sid => $rows) {
        ksort($rows, SORT_STRING);
        $actions[$sid] = $rows;
        $pd = $songs[$sid]['publicDomain'] ?? [];
        $copies[] = [(string)$sid, (string)($songs[$sid]['fingerprint'] ?? ''), (bool)($pd['words']['confirmed'] ?? false), (bool)($pd['music']['confirmed'] ?? false)];
    }
    return md5((string)json_encode([$sourceId, (string)($songs[$sourceId]['fingerprint'] ?? ''), $actions, $copies], JSON_INVALID_UTF8_SUBSTITUTE));
}

/**
 * What applying would do. Writes nothing.
 *
 * @param array $request `sourceId`; `songIds` (the copies; the songs named in
 *   `choices` are added); `choices` as for linkedDetailsApply(), or null to use
 *   the starting ticks.
 * @return array{ok:bool,status?:int,reason?:string,error?:string,sourceId?:string,fingerprints?:array<string,string>,previewKey?:string,plan?:object,choices?:object,changes?:int,blocked?:list<array>,warnings?:list<array>}
 *   Send `sourceId`, `choices`, `fingerprints` and `previewKey` back to apply as
 *   they are.
 */
function linkedDetailsPreview(\mysqli $db, array $request): array
{
    $no = static fn(int $status, string $reason, string $error): array
        => ['ok' => false, 'status' => $status, 'reason' => $reason, 'error' => $error];
    if (!linkedDetailsReady($db)) {
        return $no(409, 'not_ready', 'Run the "Linked song details" card on the database setup page first.');
    }
    $sourceId = is_string($request['sourceId'] ?? null) ? trim($request['sourceId']) : '';
    if ($sourceId === '') { return $no(422, 'bad_request', 'Say which song to copy from.'); }
    $choices = is_array($request['choices'] ?? null) ? linkedDetailsChoices($request['choices']) : null;

    $ids = [mb_strtolower($sourceId) => $sourceId];
    $asked = is_array($request['songIds'] ?? null) ? array_filter($request['songIds'], 'is_string') : [];
    foreach (array_merge($asked, array_map('strval', array_keys((array)$choices))) as $sid) {
        if (trim($sid) !== '') { $ids += [mb_strtolower(trim($sid)) => trim($sid)]; }
    }
    $compared = linkedDetailsCompare($db, array_values($ids), $sourceId);
    if (!$compared['ok']) { return $compared; }
    $songs = $compared['songs'];
    $sourceId = (string)$compared['sourceId'];

    $known = [];
    foreach (array_keys($songs) as $sid) { $known[mb_strtolower((string)$sid)] = (string)$sid; }
    $picked = null;
    if ($choices !== null) {
        $picked = [];
        foreach ($choices as $sid => $rows) { $picked[$known[mb_strtolower((string)$sid)] ?? $sid] = $rows; }
    }
    $targets = $songs;
    unset($targets[$sourceId]);
    $plan = linkedDetailsPlan($songs[$sourceId], array_values($targets), $picked);

    $send = [];
    $blocked = [];
    $changes = 0;
    foreach ($plan as $sid => $rows) {
        foreach ($rows as $key => $row) {
            if ($row['action'] === 'blocked') {
                $blocked[] = ['songId' => (string)$sid, 'field' => (string)$key, 'why' => (string)$row['warning']];
            } elseif ($row['action'] !== 'none') {
                $send[$sid][$key] = $row['action'];
                $changes++;
            }
        }
    }
    if (isset($picked[$sourceId])) {
        foreach (array_keys($picked[$sourceId]) as $key) { $blocked[] = ['songId' => $sourceId, 'field' => (string)$key, 'why' => 'That is the song being copied from.']; }
    }

    return ['ok' => true, 'sourceId' => $sourceId,
        'fingerprints' => array_map(static fn(array $s): string => $s['fingerprint'], $songs),
        'previewKey' => linkedDetailsPreviewKey($sourceId, $send, $songs),
        'plan' => (object)$plan, 'choices' => (object)$send, 'changes' => $changes, 'blocked' => $blocked,
        'warnings' => linkedDetailsPdWarnings($songs, $plan)];
}
