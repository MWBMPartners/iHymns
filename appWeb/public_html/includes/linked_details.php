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
 * DETAILED (plan sections 15.3 and 15.4)
 * --------------------------------------
 * "Same words?" and "same music?" come from two places only: a person's
 * recorded answer about THOSE TWO songs, then a plain fact (identical words,
 * or the same tune record). Never a score: D-183 bars untested scores, so
 * this file calls no scoring function and reads no suggestion.
 * `tblSongLinkAnswers` is written only here.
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
