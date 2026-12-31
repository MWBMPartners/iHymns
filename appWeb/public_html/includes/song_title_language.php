<?php

declare(strict_types=1);

/**
 * iHymns — titles follow a language that is set or changed later (#2544, D-232)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * A song with no language gets a capital on every word (D-231). When somebody
 * later says which language it is, the title is adjusted to that language's
 * rule, starting again from the wording that was typed. A wrong language is put
 * right by setting the right one.
 *
 * Every place that writes a song's or an alternative title's language calls
 * songTitlesFollowLanguage() inside its own transaction, after the write
 * (tests/php/test-title-language-writers.php checks that).
 *
 * A site whose card has no `TitleTyped` column changes nothing here: there is
 * nothing to start again from, and nothing to put the old title back with.
 *
 * @see docs/plans/title-case-song-titles.md section 9
 *
 * @pd-scope-exempt-file: staff writes to stored titles; nothing is shown to the public
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_title_store.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'title_case_cleanup.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_soft_delete.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'transaction_fatal.php';

/**
 * What one title becomes for a new language. Pure.
 *
 * @return array{title:string,typed:?string,check:bool} `typed` is the wording to keep
 *   when the title changes; `check` means a person should look at the capitals
 */
function songTitleForNewLanguage(string $title, ?string $typed, string $language): array
{
    $trusted = songTitleTrustedTyped($typed, $title);
    $keep    = static fn(string $new, bool $check = false): array
        => ['title' => $new, 'typed' => $trusted ?? $title, 'check' => $check];
    if (songTitleCaseLanguage($language) === null) { return $keep($title); }   // not a language code: change nothing
    if (songTitleCaseSmallWords($language) !== null) { return $keep(songTitleCase($trusted ?? $title, $language)); }
    /* German, Turkish, Azerbaijani: titles stay as typed (D-228). Put the typed wording
       back only when it reads properly; all capitals or all small letters would be worse
       than what is there (D-226). */
    $mixed = $trusted !== null && preg_match('/\p{Ll}/u', $trusted) === 1 && preg_match('/[\p{Lu}\p{Lt}]/u', $trusted) === 1;
    return $mixed ? $keep($trusted) : $keep($title, true);
}

/** Do two language values get different title rules? */
function songTitleLanguageDiffers(?string $before, ?string $after): bool
{
    return songTitleCaseLanguage((string)$before) !== songTitleCaseLanguage((string)$after);
}

/**
 * The one language the songs of a work share, leaving out those with none, or null.
 *
 * @param array<int|string,string> $languages
 */
function songWorkSharedLanguage(array $languages): ?string
{
    $known = [];
    foreach ($languages as $language) {
        $code = songTitleCaseLanguage((string)$language);
        if ($code !== IHYMNS_LANGUAGE_UNKNOWN) { $known[$code ?? (string)$language] = true; }
    }
    return count($known) === 1 ? (string)array_key_first($known) : null;
}

/**
 * Adjust titles after a language has been written. Call inside the caller's
 * transaction; anything it throws must roll the whole write back.
 *
 * Which titles follow a song: its main title, and its alternative titles with no
 * language of their own. A work follows only when all its songs with a known
 * language now share one they did not share before. A ticked title never moves.
 *
 * @param array<string,?string> $songsBefore song id => its language before the write
 * @param array<int,?string>    $altsBefore  alternative title id => its OWN language before
 * @param int|null    $userId who did it, for the list of changes
 * @param string|null $batch  give 32 characters when many songs change together: each change
 *   is then listed in tblTitleCaseChanges, where the clean-up page can undo it
 * @param list<string> $titleJustGiven songs whose main title a person gave in this same
 *   write: it is already right for the new language and is left alone
 * @return array{changed:list<array<string,string>>,check:list<array<string,?string>>,clashes:list<array<string,string>>}
 */
function songTitlesFollowLanguage(\mysqli $db, array $songsBefore, array $altsBefore = [], ?int $userId = null, ?string $batch = null, array $titleJustGiven = []): array
{
    $out = ['changed' => [], 'check' => [], 'clashes' => []];
    if (!songTitleTypedReady($db) || !songTitleTypedReady($db, 'tblSongAlternativeTitles') || !songTitleTypedReady($db, 'tblWorks')) {
        return $out;
    }

    /* One title, already locked. */
    $adjust = static function (string $kind, array $row, string $songId, string $from, string $to) use ($db, &$out, $userId, $batch): void {
        if ((int)$row['TitleAsTyped'] === 1) { return; }
        $old  = (string)$row['Title'];
        $next = songTitleForNewLanguage($old, $row['TitleTyped'], $to);
        $id   = (string)$row['Id'];
        if ($next['check']) {
            $out['check'][] = ['kind' => $kind, 'id' => $id, 'songId' => $songId, 'title' => $old,
                'typed' => songTitleTrustedTyped($row['TitleTyped'], $old)];
        }
        if ($next['title'] === $old) { return; }
        try {
            titleCleanupWrite($db, $kind, $id, $next['title']);
        } catch (\mysqli_sql_exception $e) {
            if (songRelocateIsTransactionFatal($e)) { throw $e; }
            /* 1062 = this song already has that title. Only this statement is undone. */
            if ($e->getCode() !== 1062) { throw $e; }
            $out['clashes'][] = ['songId' => $songId, 'title' => $old, 'new' => $next['title']];
            return;
        }
        songTitleSetTyped($db, ['song' => 'tblSongs', 'alt' => 'tblSongAlternativeTitles', 'work' => 'tblWorks'][$kind], $id, $next['typed']);
        if ($batch !== null) {
            $log = $db->prepare('INSERT INTO `tblTitleCaseChanges` (`Batch`, `Kind`, `RecordId`, `OldTitle`, `NewTitle`, `ChangedBy`) VALUES (?, ?, ?, ?, ?, ?)');
            $log->bind_param('sssssi', $batch, $kind, $id, $old, $next['title'], $userId);
            $log->execute();
            $log->close();
        }
        $out['changed'][] = ['kind' => $kind, 'id' => $id, 'songId' => $songId, 'old' => $old, 'new' => $next['title'],
            'languageBefore' => $from, 'languageAfter' => $to];
    };

    $songNow = static function (string $songId) use ($db): ?array {
        /* @deleted-visible: a hidden song still gets the title its language asks for. */
        /* @disabled-visible: staff write, any songbook (#1765). */
        $st = $db->prepare('SELECT `SongId` AS `Id`, `Title`, `TitleTyped`, `TitleAsTyped`, `Language` FROM `tblSongs` WHERE `SongId` = ? FOR UPDATE');
        $st->bind_param('s', $songId);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        return $row;
    };

    $altsDone = [];
    $moved    = [];   // song ids whose language now means other rules
    foreach ($songsBefore as $songId => $before) {
        $songId = (string)$songId;
        $song   = $songNow($songId);
        if ($song === null || !songTitleLanguageDiffers($before, $song['Language'])) { continue; }
        $moved[$songId] = true;
        $to = (string)$song['Language'];
        if (!in_array($songId, $titleJustGiven, true)) { $adjust('song', $song, $songId, (string)$before, $to); }

        $st = $db->prepare("SELECT `Id`, `Title`, `TitleTyped`, `TitleAsTyped` FROM `tblSongAlternativeTitles`
                             WHERE `SongId` = ? AND (`Language` IS NULL OR `Language` = '') FOR UPDATE");
        $st->bind_param('s', $songId);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $alt) {
            if (array_key_exists((int)$alt['Id'], $altsBefore)) { continue; }   // had a language of its own: below
            $altsDone[(int)$alt['Id']] = true;
            $adjust('alt', $alt, $songId, (string)$before, $to);
        }
        $st->close();
    }

    foreach ($altsBefore as $altId => $own) {
        $altId = (int)$altId;
        if (isset($altsDone[$altId])) { continue; }
        $st = $db->prepare('SELECT `Id`, `SongId`, `Title`, `TitleTyped`, `TitleAsTyped`, `Language` FROM `tblSongAlternativeTitles` WHERE `Id` = ? FOR UPDATE');
        $st->bind_param('i', $altId);
        $st->execute();
        $alt = $st->get_result()->fetch_assoc();
        $st->close();
        if ($alt === null) { continue; }
        $songId = (string)$alt['SongId'];
        $songLanguage = (string)($songNow($songId)['Language'] ?? '');
        $from = (string)($own ?? '') !== '' ? (string)$own : (string)($songsBefore[$songId] ?? $songLanguage);
        $to   = (string)($alt['Language'] ?? '') !== '' ? (string)$alt['Language'] : $songLanguage;
        if (songTitleLanguageDiffers($from, $to)) { $adjust('alt', $alt, $songId, $from, $to); }
    }

    if ($moved === []) { return $out; }
    $ids   = array_map('strval', array_keys($moved));
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT DISTINCT `WorkId` FROM `tblWorkSongs` WHERE `SongId` IN ({$marks})");
    $st->bind_param(str_repeat('s', count($ids)), ...$ids);
    $st->execute();
    $works = array_map('intval', array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'WorkId'));
    $st->close();
    $visible = songVisibleSql($db, 's');
    foreach ($works as $workId) {
        /* @disabled-visible: staff write, any songbook (#1765). */
        $st = $db->prepare("SELECT s.`SongId`, s.`Language` FROM `tblWorkSongs` ws JOIN `tblSongs` s ON s.`SongId` = ws.`SongId` WHERE ws.`WorkId` = ? AND {$visible}");
        $st->bind_param('i', $workId);
        $st->execute();
        $now = array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'Language', 'SongId');
        $st->close();
        $then = $now;
        foreach ($then as $songId => $language) {
            if (array_key_exists($songId, $songsBefore)) { $then[$songId] = (string)$songsBefore[$songId]; }
        }
        $shared = songWorkSharedLanguage($now);
        if ($shared === null || $shared === songWorkSharedLanguage($then)) { continue; }
        $st = $db->prepare('SELECT `Id`, `Title`, `TitleTyped`, `TitleAsTyped` FROM `tblWorks` WHERE `Id` = ? FOR UPDATE');
        $st->bind_param('i', $workId);
        $st->execute();
        $work = $st->get_result()->fetch_assoc();
        $st->close();
        if ($work !== null) { $adjust('work', $work, '', (string)songWorkSharedLanguage($then), $shared); }
    }
    return $out;
}

/**
 * What a save's answer says about one song's main title: `title` and `previousTitle`
 * when it was adjusted; `titleCheck` when a person should look at its capitals, with
 * `titleTyped` when there is typed wording that was not used.
 *
 * @param array{changed:list<array<string,string>>,check:list<array<string,?string>>,clashes:list<array<string,string>>} $result
 * @return array<string,string|bool>
 */
function songTitlesFollowAnswer(array $result, string $songId): array
{
    foreach ($result['changed'] as $c) {
        if ($c['kind'] === 'song' && $c['songId'] === $songId) { return ['title' => $c['new'], 'previousTitle' => $c['old']]; }
    }
    foreach ($result['check'] as $c) {
        if ($c['kind'] !== 'song' || $c['songId'] !== $songId) { continue; }
        return ['titleCheck' => true]
            + ($c['typed'] !== null && $c['typed'] !== $c['title'] ? ['titleTyped' => (string)$c['typed']] : []);
    }
    return [];
}

/**
 * The activity log for what songTitlesFollowLanguage() did. Call after the commit.
 * One song: one entry per changed title, with old, new and both languages. A batch:
 * one entry holding the counts.
 *
 * @param array{changed:list<array<string,string>>,check:list<array<string,?string>>,clashes:list<array<string,string>>} $result
 */
function songTitlesFollowLog(array $result, ?string $batch = null): void
{
    if (!function_exists('logActivity') || $result['changed'] === [] && $result['clashes'] === []) { return; }
    if ($batch !== null) {
        logActivity('song.title_case.language', 'songbook', '', ['batch' => $batch,
            'changed' => count($result['changed']), 'check' => count($result['check']), 'clashes' => count($result['clashes'])]);
        return;
    }
    foreach ($result['changed'] as $c) {
        logActivity('song.title_case.language', $c['kind'] === 'work' ? 'work' : 'song', $c['kind'] === 'work' ? $c['id'] : $c['songId'],
            ['kind' => $c['kind'], 'old' => $c['old'], 'new' => $c['new'], 'languageBefore' => $c['languageBefore'], 'languageAfter' => $c['languageAfter']]);
    }
}
