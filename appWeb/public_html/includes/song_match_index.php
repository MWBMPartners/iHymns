<?php

declare(strict_types=1);

/* @pd-scope-exempt-file: staff tooling that compares every song for curators (#2280). */

/**
 * iHymns — match keys and the rebuild of counterpart suggestions (#2441 step 6)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: each song gets a few labels (its title, its first line, bits of its
 * words). Only songs that share a label are compared. Matches are written down
 * for a curator; nothing is ever linked here.
 *
 * DETAILED: keys live in tblSongMatchKeys, rebuilt only for songs whose
 * fingerprint in tblSongMatchState changed. Scoring is the one scorer
 * (ihymns_sim_compare(), rule #22). A full run gives every pair it sees its
 * run id and removes the others only when it has finished, so a run that fails
 * leaves the earlier list. Words are read through lyric_lines_read.php (rule
 * #25), a batch of songs at a time (rule #17), and are used to compare only.
 *
 * @link https://en.wikipedia.org/wiki/Record_linkage#Blocking
 * @link https://dev.mysql.com/doc/refman/8.0/en/locking-functions.html
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_song_groups.php';   /* duplicateSongPairKey() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_similarity.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_soft_delete.php';   /* songVisibleSql() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lyric_lines_read.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'transaction_fatal.php';   /* dbTransactionIsOpen() */

/* Raise when the keys or the fingerprint are built differently: every song is then redone. */
const SONG_MATCH_RULES_VERSION = 2;
/* A key more songs than this share says nothing (a one-word title): it is skipped and counted.
   A whole title is allowed more (#2441): a shared title is a question the words answer. */
const SONG_MATCH_KEY_LIMIT = 60;
const SONG_MATCH_TITLE_LIMIT = 200;
const SONG_MATCH_PHRASE_KEYS = 24;
const SONG_MATCH_BATCH = 500;

/** Are the tables and columns of the "linked song details" migration here? */
function songMatchReady(\mysqli $db): bool
{
    static $ready = [];
    $id = spl_object_id($db);
    if (empty($ready[$id])) {
        $r = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND ((TABLE_NAME = 'tblSongMatchKeys' AND COLUMN_NAME = 'KeyHash')
              OR (TABLE_NAME = 'tblSongMatchState' AND COLUMN_NAME = 'SourceHash')
              OR (TABLE_NAME = 'tblSongLinkSuggestions' AND COLUMN_NAME = 'RunId'))");
        $ready[$id] = (int)$r->fetch_row()[0] === 3 && lyricLinesMirrorPresent($db);
    }
    return $ready[$id];
}

/** How many songs may share a key of this type before it is left out. */
function songMatchKeyLimit(string $type): int
{
    return $type === 'title' ? SONG_MATCH_TITLE_LIMIT : SONG_MATCH_KEY_LIMIT;
}

/**
 * The keys of one song (#2441 section 3.1). Pure.
 *
 * Titles and opening lines share the `opening` type, which is what lets a song
 * named by its first line meet the other book's first line; a line gives one
 * key for each opening run of 4 to 16 words.
 *
 * @param array $s The ihymns_sim_compare() shape, plus `workIds`.
 * @return list<array{0:string,1:string}> [key type, md5]
 */
function songMatchKeysFor(array $s): array
{
    $keys = [];
    $add = static function (string $type, string $value) use (&$keys): void {
        if ($value !== '') { $keys[$type . ':' . md5($value)] = [$type, md5($value)]; }
    };
    foreach (array_merge([$s['title'] ?? ''], (array)($s['altTitles'] ?? [])) as $title) {
        $t = ihymns_sim_normalise((string)$title);
        $add('title', $t);
        if ($t !== '' && count(explode(' ', $t)) >= 4) { $add('opening', $t); }
    }
    foreach ([$s['firstLine'] ?? '', $s['chorusLine'] ?? ''] as $line) {
        $line = ihymns_sim_normalise((string)$line);
        $words = $line === '' ? [] : explode(' ', $line);
        for ($n = 4, $max = min(16, count($words)); $n <= $max; $n++) {
            $add('opening', implode(' ', array_slice($words, 0, $n)));
        }
    }
    $words = ihymns_sim_words(array_values((array)($s['lines'] ?? [])));
    $add('words', $words['key']);
    $phrases = array_map('md5', array_map('strval', array_keys($words['phrases'])));
    sort($phrases, SORT_STRING);
    foreach (array_slice($phrases, 0, SONG_MATCH_PHRASE_KEYS) as $hash) {
        $keys['phrase:' . $hash] = ['phrase', $hash];
    }
    if ((int)($s['tuneId'] ?? 0) > 0) { $add('tune', (string)(int)$s['tuneId']); }
    foreach ((array)($s['workIds'] ?? []) as $work) { $add('work', (string)(int)$work); }
    foreach (['iswc', 'ccli', 'isrc'] as $id) {
        /* Case is the only difference the scorer forgives in an identifier. */
        $add($id, strtolower(trim((string)($s[$id] ?? ''))));
    }
    return array_values($keys);
}

/**
 * Read songs in the shape the scorer takes. Removed songs are left out.
 *
 * @param list<string> $ids At most SONG_MATCH_BATCH.
 * @return array<string,array> SongId => song
 */
function songMatchLoad(\mysqli $db, array $ids): array
{
    if ($ids === []) { return []; }
    $ph    = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('s', count($ids));
    $rows = static function (string $sql) use ($db, $ids, $types): array {
        $st = $db->prepare($sql);
        $st->bind_param($types, ...$ids);
        $st->execute();
        $all = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        return $all;
    };
    $has = static function (string $table, string $column) use ($db): bool {
        $st = $db->prepare('SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
        $st->bind_param('ss', $table, $column);
        $st->execute();
        $yes = $st->get_result()->fetch_row() !== null;
        $st->close();
        return $yes;
    };

    $songs = [];
    $tune = $has('tblSongs', 'TuneId') ? 's.TuneId, s.TuneName,' : "0 AS TuneId, '' AS TuneName,";
    /* @disabled-visible: admin surface (#1765) — a disabled songbook's songs are still compared. */
    foreach ($rows("SELECT s.SongId, s.Title, s.SongbookAbbr, {$tune} s.Iswc, s.Ccli, s.Isrc
                      FROM tblSongs s WHERE s.SongId IN ({$ph}) AND " . songVisibleSql($db, 's')) as $r) {
        $songs[(string)$r['SongId']] = [
            'title' => (string)$r['Title'], 'songbook' => (string)$r['SongbookAbbr'],
            'tuneId' => (int)$r['TuneId'], 'tuneName' => (string)$r['TuneName'],
            'iswc' => trim((string)$r['Iswc']), 'ccli' => trim((string)$r['Ccli']), 'isrc' => trim((string)$r['Isrc']),
            'altTitles' => [], 'writers' => [], 'composers' => [], 'arrangers' => [], 'adaptors' => [], 'translators' => [], 'workIds' => [],
            'lines' => [], 'firstLine' => '', 'chorusLine' => '',
        ];
    }
    foreach ([['tblSongWriters', 'Name', 'writers'], ['tblSongComposers', 'Name', 'composers'],
              ['tblSongArrangers', 'Name', 'arrangers'], ['tblSongAdaptors', 'Name', 'adaptors'], ['tblSongTranslators', 'Name', 'translators'],
              ['tblSongAlternativeTitles', 'Title', 'altTitles'], ['tblWorkSongs', 'WorkId', 'workIds']] as [$table, $column, $key]) {
        if (!$has($table, $column)) { continue; }
        foreach ($rows("SELECT SongId, `{$column}` AS v FROM `{$table}` WHERE SongId IN ({$ph}) ORDER BY SongId, `{$column}`") as $r) {
            if (isset($songs[$r['SongId']])) { $songs[$r['SongId']][$key][] = (string)$r['v']; }
        }
    }
    foreach (lyricLinesAssembleComponentsMap($db, array_keys($songs)) as $sid => $components) {
        foreach ($components as $c) {
            $lines = array_values(array_filter(array_map(static fn($l) => trim((string)$l), (array)($c['lines'] ?? [])), static fn($l) => $l !== ''));
            if ($lines === []) { continue; }
            if ($songs[$sid]['firstLine'] === '') { $songs[$sid]['firstLine'] = $lines[0]; }
            if ($songs[$sid]['chorusLine'] === '' && in_array($c['type'] ?? '', ['chorus', 'refrain'], true)) { $songs[$sid]['chorusLine'] = $lines[0]; }
            array_push($songs[$sid]['lines'], ...$lines);
        }
    }
    return $songs;
}

/**
 * Bring the keys of these songs up to date.
 *
 * @param list<string> $ids At most SONG_MATCH_BATCH.
 * @return int How many songs' keys were rebuilt.
 */
function songMatchRefreshKeys(\mysqli $db, array $ids): int
{
    $songs = songMatchLoad($db, $ids);
    if ($songs === []) { return 0; }
    $ph = implode(',', array_fill(0, count($songs), '?'));
    $st = $db->prepare("SELECT SongId, SourceHash, RulesVersion FROM tblSongMatchState WHERE SongId IN ({$ph})");
    $st->bind_param(str_repeat('s', count($songs)), ...array_map('strval', array_keys($songs)));
    $st->execute();
    $state = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) { $state[$r['SongId']] = $r['RulesVersion'] . ':' . $r['SourceHash']; }
    $st->close();

    $changed = 0;
    foreach ($songs as $sid => $song) {
        $sid  = (string)$sid;
        $hash = md5((string)json_encode($song, JSON_INVALID_UTF8_SUBSTITUTE));
        if (($state[$sid] ?? '') === SONG_MATCH_RULES_VERSION . ':' . $hash) { continue; }
        $db->begin_transaction();
        try {
            $del = $db->prepare('DELETE FROM tblSongMatchKeys WHERE SongId = ?');
            $del->bind_param('s', $sid);
            $del->execute();
            $del->close();
            $ins = $db->prepare('INSERT INTO tblSongMatchKeys (SongId, KeyType, KeyHash) VALUES (?, ?, ?)');
            foreach (songMatchKeysFor($song) as [$type, $keyHash]) {
                $ins->bind_param('sss', $sid, $type, $keyHash);
                $ins->execute();
            }
            $ins->close();
            $version = SONG_MATCH_RULES_VERSION;
            $up = $db->prepare('INSERT INTO tblSongMatchState (SongId, SourceHash, RulesVersion, BuiltAt) VALUES (?, ?, ?, UTC_TIMESTAMP())
                ON DUPLICATE KEY UPDATE SourceHash = VALUES(SourceHash), RulesVersion = VALUES(RulesVersion), BuiltAt = VALUES(BuiltAt)');
            $up->bind_param('ssi', $sid, $hash, $version);
            $up->execute();
            $up->close();
            $db->commit();
        } catch (\Throwable $e) {
            if (songRelocateIsTransactionFatal($e)) { throw $e; }
            $db->rollback();
            throw $e;
        }
        $changed++;
    }
    return $changed;
}

/**
 * Score pairs and write those worth showing under this run id. Pairs already
 * linked, or dismissed by a curator, are not written. Pairs in one songbook are
 * written too (#2441): a screen that offers a cross-book link leaves them out.
 *
 * @param list<array{0:string,1:string}> $pairs Candidate pairs, lower id first.
 * @return array{high:int, medium:int, low:int}
 */
function songMatchStorePairs(\mysqli $db, array $pairs, string $runId, float $minScore): array
{
    $counts = ['high' => 0, 'medium' => 0, 'low' => 0];
    $cache  = [];
    foreach (array_chunk($pairs, SONG_MATCH_BATCH / 2) as $chunk) {
        $ids = array_values(array_unique(array_merge(array_column($chunk, 0), array_column($chunk, 1))));
        $missing = array_values(array_diff($ids, array_map('strval', array_keys($cache))));
        if (count($cache) + count($missing) > 4 * SONG_MATCH_BATCH) { $cache = []; $missing = $ids; }
        $cache += songMatchLoad($db, $missing);

        $ph = implode(',', array_fill(0, count($ids), '?'));
        $types = str_repeat('s', count($ids));
        $q = static function (string $sql, string $t, array $args) use ($db): array {
            $st = $db->prepare($sql);
            $st->bind_param($t, ...$args);
            $st->execute();
            $all = $st->get_result()->fetch_all(MYSQLI_NUM);
            $st->close();
            return $all;
        };
        $group = $dismissed = $translated = [];
        foreach ($q("SELECT SongId, GroupId FROM tblSongLinks WHERE SongId IN ({$ph})", $types, $ids) as [$s, $g]) { $group[$s] = $g; }
        foreach ($q("SELECT SongIdA, SongIdB FROM tblSongLinkSuggestionsDismissed WHERE SongIdA IN ({$ph})", $types, $ids) as [$a, $b]) { $dismissed[duplicateSongPairKey((string)$a, (string)$b)] = true; }
        foreach ($q("SELECT SourceSongId, TranslatedSongId FROM tblSongTranslations WHERE SourceSongId IN ({$ph}) OR TranslatedSongId IN ({$ph})", $types . $types, array_merge($ids, $ids)) as [$a, $b]) {
            $translated["{$a}|{$b}"] = $translated["{$b}|{$a}"] = true;
        }

        $ins = $db->prepare(
            'INSERT INTO tblSongLinkSuggestions
                (SongIdA, SongIdB, Score, TitleScore, LyricsScore, AuthorsScore, Confidence, `Signal`, ReasonsJson, WordsMatch, MusicMatch, RunId)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE Score = VALUES(Score), TitleScore = VALUES(TitleScore), LyricsScore = VALUES(LyricsScore),
                 AuthorsScore = VALUES(AuthorsScore), Confidence = VALUES(Confidence), `Signal` = VALUES(`Signal`),
                 ReasonsJson = VALUES(ReasonsJson), WordsMatch = VALUES(WordsMatch), MusicMatch = VALUES(MusicMatch),
                 RunId = VALUES(RunId), ComputedAt = CURRENT_TIMESTAMP'
        );
        foreach ($chunk as [$a, $b]) {
            $sa = $cache[$a] ?? null;
            $sb = $cache[$b] ?? null;
            if ($sa === null || $sb === null) { continue; }
            if (isset($group[$a], $group[$b]) && $group[$a] === $group[$b]) { continue; }
            if (isset($dismissed["{$a}|{$b}"])) { continue; }
            $translation = ['translation' => isset($translated["{$a}|{$b}"])];
            $new = ihymns_sim_compare($sa + $translation, $sb);
            if ($new['confidence'] === 'none' || $new['score'] < $minScore) { continue; }
            /* The three part-scores the review screens show are today's formula. */
            $old = ihymns_sim_score(...array_map(static fn(array $s): array => [
                'normTitle' => ihymns_sim_normalise($s['title']), 'normFirstLine' => ihymns_sim_normalise($s['firstLine']),
                'authors' => ihymns_sim_author_list(array_merge($s['writers'], $s['composers'])),
                'iswc' => $s['iswc'], 'ccli' => $s['ccli'], 'isrc' => $s['isrc'],
            ], [$sa, $sb]));
            $score = $new['score'];
            $confidence = $new['confidence'];
            $reasons = (string)json_encode($new['reasons'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $ins->bind_param('ssddddssssss', $a, $b, $score, $old['title'], $old['lyrics'], $old['authors'], $confidence,
                $old['signal'], $reasons, $new['words'], $new['music'], $runId);
            $ins->execute();
            $counts[$confidence]++;
        }
        $ins->close();
    }
    return $counts;
}

/** One rebuild or refresh at a time on this database, so a run cannot remove rows another is writing. */
function songMatchLock(\mysqli $db, bool $take): bool
{
    $fn = $take ? "GET_LOCK(CONCAT('songmatch:', MD5(DATABASE())), 0)" : "RELEASE_LOCK(CONCAT('songmatch:', MD5(DATABASE())))";
    return (int)$db->query("SELECT {$fn}")->fetch_row()[0] === 1;
}

/**
 * The full rebuild. Throws on failure, leaving the earlier suggestions.
 *
 * @return array{ran:bool, songs:int, refreshed:int, pairs:int, skippedKeys:int, titlesTooCommon:int, high:int, medium:int, low:int, removed:int}
 *   `titlesTooCommon` counts the skipped keys that were titles.
 */
function songMatchRebuild(\mysqli $db, float $minScore = 0.60): array
{
    $report = ['ran' => false, 'songs' => 0, 'refreshed' => 0, 'pairs' => 0, 'skippedKeys' => 0, 'titlesTooCommon' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'removed' => 0];
    if (!songMatchLock($db, true)) { return $report; }
    try {
        /* @disabled-visible: admin surface (#1765) — a disabled songbook's songs are compared too.
           A removed song keeps no keys. */
        foreach (['tblSongMatchKeys', 'tblSongMatchState'] as $table) {
            $db->query("DELETE k FROM {$table} k JOIN tblSongs s ON s.SongId = k.SongId WHERE NOT (" . songVisibleSql($db, 's') . ')');
        }
        $ids = array_column($db->query('SELECT s.SongId FROM tblSongs s WHERE ' . songVisibleSql($db, 's') . ' ORDER BY s.SongId')->fetch_all(MYSQLI_NUM), 0);
        $report['songs'] = count($ids);
        foreach (array_chunk($ids, SONG_MATCH_BATCH) as $chunk) {
            $report['refreshed'] += songMatchRefreshKeys($db, $chunk);
        }

        /* Songs under one key follow each other, so only one key's songs are held at a time. */
        $shared = [];
        $members = [];
        $last = '';
        $lastType = '';
        $flush = static function () use (&$shared, &$members, &$lastType, &$report): void {
            $n = count($members);
            if ($n > songMatchKeyLimit($lastType)) {
                $report['skippedKeys']++;
                if ($lastType === 'title') { $report['titlesTooCommon']++; }
            } else {
                /* A pair needs one shared key, or three shared phrases. */
                $weight = $lastType === 'phrase' ? 1 : 3;
                for ($i = 0; $i < $n; $i++) {
                    for ($j = $i + 1; $j < $n; $j++) {
                        $pair = $members[$i] . '|' . $members[$j];
                        $shared[$pair] = ($shared[$pair] ?? 0) + $weight;
                    }
                }
            }
            $members = [];
        };
        /* A shared tune alone never makes a pair, so tune keys are not read. */
        $res = $db->query("SELECT KeyType, KeyHash, SongId FROM tblSongMatchKeys WHERE KeyType <> 'tune' ORDER BY KeyType, KeyHash, SongId");
        while ($row = $res->fetch_row()) {
            $key = $row[0] . $row[1];
            if ($key !== $last) { $flush(); $last = $key; $lastType = $row[0]; }
            if (count($members) <= songMatchKeyLimit($lastType)) { $members[] = $row[2]; }
        }
        $flush();
        $res->free();

        $pairs = [];
        foreach ($shared as $pair => $weight) {
            if ($weight >= 3) {
                [$a, $b] = explode('|', (string)$pair, 2);
                $pairs[] = strcmp($a, $b) > 0 ? [$b, $a] : [$a, $b];
            }
        }
        unset($shared);
        sort($pairs);
        $report['pairs'] = count($pairs);

        $runId = bin2hex(random_bytes(16));
        $report = array_merge($report, songMatchStorePairs($db, $pairs, $runId, $minScore));
        /* Only now, with every pair written, do the ones this run did not see go. */
        $del = $db->prepare('DELETE FROM tblSongLinkSuggestions WHERE RunId IS NULL OR RunId <> ?');
        $del->bind_param('s', $runId);
        $del->execute();
        $report['removed'] = $del->affected_rows;
        $del->close();
        $report['ran'] = true;
        return $report;
    } finally {
        songMatchLock($db, false);
    }
}

/**
 * One song's keys and pairs, after it was saved or imported. Does nothing when
 * nothing it is compared on changed, or while a full rebuild is running (the
 * next rebuild catches it up). Never throws: a save must not fail for this.
 */
function songMatchRefreshSong(\mysqli $db, string $songId): void
{
    try {
        /* Starting a transaction commits one already open (a request that died half
           way through a save), so work only when none is, and never when that
           cannot be told. */
        if (dbTransactionIsOpen($db) !== false || !songMatchReady($db) || !songMatchLock($db, true)) { return; }
        try {
            if (songMatchRefreshKeys($db, [$songId]) === 0) { return; }
            $own = $db->prepare("SELECT KeyType, KeyHash FROM tblSongMatchKeys WHERE SongId = ? AND KeyType <> 'tune'");
            $own->bind_param('s', $songId);
            $own->execute();
            $keys = $own->get_result()->fetch_all(MYSQLI_NUM);
            $own->close();

            $weights = [];
            $find = $db->prepare('SELECT SongId FROM tblSongMatchKeys WHERE KeyType = ? AND KeyHash = ? LIMIT ?');
            foreach ($keys as [$type, $hash]) {
                $limit = songMatchKeyLimit((string)$type);
                $most = $limit + 1;
                $find->bind_param('ssi', $type, $hash, $most);
                $find->execute();
                $others = $find->get_result()->fetch_all(MYSQLI_NUM);
                if (count($others) > $limit) { continue; }
                foreach ($others as [$other]) {
                    if ($other !== $songId) { $weights[$other] = ($weights[$other] ?? 0) + ($type === 'phrase' ? 1 : 3); }
                }
            }
            $find->close();
            $pairs = [];
            foreach ($weights as $other => $weight) {
                $other = (string)$other;
                if ($weight >= 3) { $pairs[] = strcmp($songId, $other) > 0 ? [$other, $songId] : [$songId, $other]; }
            }

            $runId = bin2hex(random_bytes(16));
            songMatchStorePairs($db, $pairs, $runId, 0.60);
            $del = $db->prepare('DELETE FROM tblSongLinkSuggestions WHERE (SongIdA = ? OR SongIdB = ?) AND (RunId IS NULL OR RunId <> ?)');
            $del->bind_param('sss', $songId, $songId, $runId);
            $del->execute();
            $del->close();
        } finally {
            songMatchLock($db, false);
        }
    } catch (\Throwable $e) {
        error_log('[songMatchRefreshSong ' . $songId . '] ' . $e->getMessage());
    }
}

/**
 * Note a saved or imported song; its refresh happens after the response has
 * gone, once per song. A large import gets songMatchFlushSeconds() and no more:
 * the next rebuild does the rest.
 */
function songMatchQueueRefresh(string $songId): void
{
    static $registered = false;
    $GLOBALS['_songMatchQueue'][$songId] = true;
    if (!$registered) {
        $registered = true;
        register_shutdown_function(static function (): void {
            /* The person's other requests must not wait behind the session lock. */
            if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
            $sentEarly = function_exists('fastcgi_finish_request');
            if ($sentEarly) { fastcgi_finish_request(); }
            if (function_exists('getDbMysqli')) {
                try { songMatchFlushQueue(getDbMysqli(), songMatchFlushSeconds($sentEarly, PHP_SAPI)); } catch (\Throwable $e) { error_log('[songMatchQueueRefresh] ' . $e->getMessage()); }
            }
        });
    }
}

/**
 * How long the refresh may run. Where the reply cannot be sent first (no
 * fastcgi_finish_request) the person is waiting, so it gets two seconds, enough
 * for a saved song. It is not skipped: only a curator's Rebuild would otherwise
 * bring the index up to date.
 */
function songMatchFlushSeconds(bool $replySentEarly, string $sapi): float
{
    return $replySentEarly || $sapi === 'cli' ? 10.0 : 2.0;
}

/** Refresh the queued songs, for at most this long. */
function songMatchFlushQueue(\mysqli $db, float $seconds = 10.0): void
{
    $until = microtime(true) + $seconds;
    foreach (array_keys($GLOBALS['_songMatchQueue'] ?? []) as $songId) {
        unset($GLOBALS['_songMatchQueue'][$songId]);
        songMatchRefreshSong($db, (string)$songId);
        if (microtime(true) > $until) { break; }
    }
    $GLOBALS['_songMatchQueue'] = [];
}
