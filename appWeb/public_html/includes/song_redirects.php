<?php

declare(strict_types=1);

/**
 * iHymns — Song permalink redirects (#1343)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Resolve + write tblSongRedirects so a shared permalink (/song/<SongId>) keeps
 * working after a song is merged, deleted or renamed — a 301 to the replacement,
 * or a friendly "removed" tombstone, instead of a dead 404.
 *
 * Resolution is TRANSITIVE (A->B, B->C ⇒ A resolves to C) and CYCLE-GUARDED.
 * The follow logic is a PURE function (songRedirectFollow) so it is unit-testable
 * without a DB; the DB driver (songRedirectResolve) just supplies the lookup.
 * Every reader is gated on the table existing (songRedirectsTableReady), so the
 * app works whether or not the migration has run (the #1228 STRICT-mode lesson).
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/* #2137 review round 7 (the sixth independent review) — songRelocateIsTransactionFatal(),
   the ONE list of database errors that have already ended the caller's whole
   transaction (a deadlock, a lock wait timeout, MariaDB's 1020). Every catch in
   this file that a song save, the v2 editor, the works or songbooks admin page
   or an importer can reach from inside its transaction starts by passing those
   back to its caller (the full list is in DEV_NOTES.md). Loaded here, at the
   top, so that check can always be a catch's first line. It lives in
   transaction_fatal.php, which loads nothing else (song_relocate.php, its old
   home, also loads the database layer). */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'transaction_fatal.php';

require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_mysql.php';

/**
 * Is tblSongRedirects migrated on THIS env? Probed once per request (static).
 *
 * ELI5: ask the database whether the forwarding-notes table exists yet. `$strict`
 * is for the one caller that must NOT be told "no" when the honest answer is
 * "I could not find out".
 *
 * Detail (#1679 A13b): the default (`$strict = false`) is right for a READER — a
 * redirect that cannot be looked up costs a visitor a 404, which is bad but not
 * corrupting, so the reader degrades quietly. It is WRONG for a WRITER that is
 * about to issue a permanent id: `songRelocateIdTaken()` treats "no redirect
 * table" as "no redirect claims this id", so a probe that failed for an unrelated
 * reason (permissions, a dropped connection) would silently switch the M1 claim
 * check off and let a mint re-issue an id a live redirect still forwards away
 * from — 200 OK with the WRONG SONG on an old bookmark. This is the same
 * reasoning that made `songRelocateTableExists()` (song_relocate.php) a separate,
 * non-swallowing probe rather than a reuse of this one; `$strict` closes the gap
 * for the one helper that genuinely needs both behaviours from one memo.
 *
 * A FAILED probe is deliberately NOT memoised (only a successful one is): a
 * transient failure must not disable the redirect layer for the rest of the
 * request, and a strict caller must be able to fail loudly even if a lenient
 * caller ran first.
 *
 * @param bool $strict TRUE = re-throw the probe failure instead of answering false.
 * @throws \RuntimeException only when $strict and the probe itself failed.
 * @see https://dev.mysql.com/doc/refman/8.0/en/information-schema-tables-table.html
 */
function songRedirectsTableReady(\mysqli $db, bool $strict = false): bool
{
    static $ready = null;
    if ($ready !== null) { return $ready; }
    try {
        $stmt = $db->prepare(
            "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
              WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblSongRedirects' LIMIT 1"
        );
        $stmt->execute();
        $ready = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
    } catch (\Throwable $e) {
        if (songRelocateIsTransactionFatal($e)) { throw $e; }   /* #2137 review round 7: never swallow an error that has ended the transaction */
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_check_failure.php';
        accessCheckFailed($e);   /* D-178 */
        if ($strict) {
            throw new \RuntimeException(
                'songRedirectsTableReady: could not determine whether tblSongRedirects exists — '
                . $e->getMessage(),
                0,
                $e
            );
        }
        return false;   /* NOT memoised — see the doc-block. */
    }
    return $ready;
}

/**
 * PURE transitive-follow over a redirect map (no DB) — unit-testable.
 *
 * @param callable $lookup  fn(string $id): false|null|string —
 *                          FALSE = no redirect row for $id (a live id / dead end);
 *                          NULL  = a tombstone row (removed, no replacement);
 *                          string = the NewSongId to follow.
 * @return array{redirected:bool, target:?string, tombstone:bool, cycle?:bool, maxed?:bool}
 *         redirected=false → $oldId has no redirect at all (caller treats as live/404).
 *         target=<id> → the final live SongId to 301 to. tombstone=true → render "removed".
 */
function songRedirectFollow(callable $lookup, string $oldId, int $maxHops = 16): array
{
    $cur  = $oldId;
    $seen = [];
    for ($hop = 0; $hop < $maxHops; $hop++) {
        $next = $lookup($cur);
        if ($next === false) {
            /* No redirect for $cur. If we've already followed ≥1 hop, $cur is the
               resolved live target; at hop 0 the original id simply isn't redirected. */
            return $hop === 0
                ? ['redirected' => false, 'target' => null, 'tombstone' => false]
                : ['redirected' => true,  'target' => $cur, 'tombstone' => false];
        }
        if ($next === null) {
            return ['redirected' => true, 'target' => null, 'tombstone' => true];
        }
        if (isset($seen[$next])) {
            return ['redirected' => true, 'target' => null, 'tombstone' => true, 'cycle' => true];
        }
        $seen[$cur] = true;
        $cur = (string)$next;
    }
    return ['redirected' => true, 'target' => null, 'tombstone' => true, 'maxed' => true];
}

/**
 * The one-hop lookup `songRedirectFollow()` needs, bound to a live connection.
 *
 * ELI5: "does the forwarding-notes table say anything about this id?" — hands
 * back a little function that answers that question one id at a time.
 *
 * Extracted (#1689) so the DB-backed callers share ONE spelling of the query.
 * It was previously a closure inside `songRedirectResolve()`, which was fine
 * while that was the only caller; a second caller would have meant two copies of
 * a query whose result shape is load-bearing — `false` and `null` mean genuinely
 * different things here and a divergent copy would be a silent behaviour change
 * (rule #35: cross-file agreement needs a mechanism, not a comment).
 *
 * THE THREE-VALUED RETURN IS THE CONTRACT, and it is why this cannot be
 * simplified to a nullable string:
 *   - `false`  — no row at all; this id has never been redirected.
 *   - `null`   — a TOMBSTONE row: the song was removed with no replacement.
 *   - string   — the id it forwards to.
 *
 * @param  \mysqli $db Live connection from getDbMysqli().
 * @return callable(string):(string|null|false)
 */
function songRedirectLookup(\mysqli $db): callable
{
    return static function (string $id) use ($db) {
        /* A merge mark (below) is a record, not an address (#2572). */
        $st = $db->prepare("SELECT `NewSongId` FROM `tblSongRedirects` WHERE `OldSongId` = ? AND `Reason` <> 'merge-words' LIMIT 1");
        $st->bind_param('s', $id);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        if ($row === null) { return false; }       // no row
        return $row['NewSongId'];                    // null (tombstone) or string
    };
}

/**
 * Does a redirect CLAIM this id, whatever it forwards to? — PURE.
 *
 * ELI5: "has this id been spoken for?" — true whether it points somewhere new or
 * just says the song is gone.
 *
 * Pure (the lookup is injected) so `tests/php/test-song-redirect-claim.php` can
 * CALL it across all four shapes instead of grepping a file for the right words.
 * That is not tidiness: four consecutive rounds on this branch shipped a guard
 * that was green while the thing it guarded was broken, every one of them because
 * source inspection was used as evidence for a property that had a runtime handle
 * (`tests/php/test-transaction-fatal.php` documents the regress).
 *
 * A TOMBSTONE COUNTS AS A CLAIM, and that is the whole subtlety. "This song was
 * removed" is every bit as definite a statement as "it moved to X" — arguably
 * more so — and the caller this exists for (#1689) uses it to suppress a
 * heuristic. Answering `false` for a tombstone would let the heuristic resurrect
 * a DIFFERENT song in the removed one's place, which is the exact outcome the
 * check is there to prevent. A cycle and a hop-limit exhaustion are reported by
 * `songRedirectFollow()` as `redirected` too, and are likewise claims: a
 * malformed redirect chain is still a statement that this id is not free.
 *
 * @param callable(string):(string|null|false) $lookup One-hop lookup.
 * @param string                               $songId The id being asked about.
 * @return bool TRUE when the redirect layer has something to say about $songId.
 */
function songRedirectClaims(callable $lookup, string $songId): bool
{
    if ($songId === '') { return false; }
    return (bool)(songRedirectFollow($lookup, $songId)['redirected'] ?? false);
}

/**
 * DB-backed "is this id spoken for?" — the driver for `songRedirectClaims()`.
 *
 * ELI5: same question as above, but it goes and asks the database.
 *
 * FAILS OPEN, DELIBERATELY, and this is the opposite call from the one
 * `songRelocateIdTaken()` makes eight functions up — so the reasoning is worth
 * stating rather than leaving to be re-derived. That helper is about to MINT a
 * permanent id, so "I could not check" must never read as "nothing claims it"
 * and it uses the strict probe. This one merely decides whether a READ may fall
 * back to a number match, so an un-migrated install (where no redirect can
 * exist) and a transient probe failure both correctly degrade to the behaviour
 * that shipped before #1689 rather than turning a working page into a 404.
 *
 * @param \mysqli $db     Live connection from getDbMysqli().
 * @param string  $songId The id being asked about.
 * @return bool TRUE when a redirect row claims $songId.
 */
function songRedirectClaimsId(\mysqli $db, string $songId): bool
{
    if ($songId === '' || !songRedirectsTableReady($db)) { return false; }
    return songRedirectClaims(songRedirectLookup($db), $songId);
}

/** DB-backed transitive resolve for one old SongId. */
function songRedirectResolve(\mysqli $db, string $oldId): array
{
    if ($oldId === '' || !songRedirectsTableReady($db)) {
        return ['redirected' => false, 'target' => null, 'tombstone' => false];
    }
    return songRedirectFollow(songRedirectLookup($db), $oldId);
}

/**
 * Upsert a redirect: OldSongId -> NewSongId (or NULL for a tombstone).
 *
 * Reason is merge, delete, move, rename, or merge-words (D-243: not an address,
 * see the merge mark below). Caller MUST ensure $newId exists in tblSongs or is
 * null (NewSongId is an FK). No-ops if the table isn't migrated, or for an empty
 * or self-referential redirect.
 */
function songRedirectWrite(\mysqli $db, string $oldId, ?string $newId, string $reason, ?int $userId, string $note = ''): bool
{
    if ($oldId === '' || $oldId === $newId || !songRedirectsTableReady($db)) { return false; }
    $stmt = $db->prepare(
        'INSERT INTO `tblSongRedirects` (`OldSongId`, `NewSongId`, `Reason`, `Note`, `CreatedBy`)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE `NewSongId` = VALUES(`NewSongId`), `Reason` = VALUES(`Reason`),
                                 `Note` = VALUES(`Note`), `CreatedBy` = VALUES(`CreatedBy`)'
    );
    $stmt->bind_param('ssssi', $oldId, $newId, $reason, $note, $userId);
    $stmt->execute();
    $stmt->close();
    return true;
}

/**
 * An import has taken a permanently removed song's number (D-268): take away the
 * note that said the number leads nowhere, and keep it in the activity log.
 *
 * ELI5: the number belongs to the new song now, so the old "removed" sign comes
 * down. What the sign said is written in the log.
 *
 * Detail: left in place it would answer "gone" whenever the new song is hidden
 * from somebody, and for anything later forwarded to the new song. Only a row
 * that forwards nowhere is removed. The removed song's permanent-link row and
 * its `song.purge` log line stay as they are. No such row: nothing happens.
 */
function songRedirectReleaseRemoved(\mysqli $db, string $songId): void
{
    if ($songId === '' || !songRedirectsTableReady($db)) { return; }
    $st = $db->prepare("SELECT `Reason`, `Note`, `CreatedBy`, `CreatedAt` FROM `tblSongRedirects`
        WHERE `OldSongId` = ? AND `NewSongId` IS NULL AND `Reason` <> 'merge-words' FOR UPDATE");
    $st->bind_param('s', $songId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if ($row === null) { return; }
    $st = $db->prepare('DELETE FROM `tblSongRedirects` WHERE `OldSongId` = ?');
    $st->bind_param('s', $songId);
    $st->execute();
    $st->close();
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'activity_log.php';
    logActivity('song.number_reused', 'song', $songId, [
        'reason'     => (string)$row['Reason'],
        'note'       => (string)$row['Note'],
        'removed_by' => $row['CreatedBy'] === null ? null : (int)$row['CreatedBy'],
        'removed_at' => (string)$row['CreatedAt'],
    ], exemptFromCap: true);   /* the row is gone: a large import must still record it */
}

/*
 * #2508, D-243 — THE MERGE MARK: what a merge saw about the removed copy's words, kept
 * with the kept song. One extra tblSongRedirects row per merge:
 *   OldSongId `mw:` + the copy's PublicId (never an address), NewSongId the kept song
 *   (so a renumbered kept song carries it along), Reason `merge-words`, Note
 *   {"id":"<the copy's number at the merge>","words":[...],"none":[...]}.
 * `words`: sources where both held words that differed, plus those of the marks that
 * already pointed at the copy. `none`: sources the kept song held and the copy did not.
 * "*" (or a note that cannot be read) means every source. Renaming a songbook or
 * purging the copy changes neither the key nor what it points at.
 */

/** The mark's key for this song, or null when it has no public id. */
function songMergeMarkKey(\mysqli $db, string $songId): ?string
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_public_id.php';
    if ($songId === '' || !songPublicId_columnReady($db)) { return null; }
    /* @deleted-visible: the song asked about is usually the hidden copy.
       @disabled-visible: identity resolver — the same song, whatever its book. */
    $st = $db->prepare('SELECT `PublicId` FROM `tblSongs` WHERE `SongId` = ? LIMIT 1');
    $st->bind_param('s', $songId);
    $st->execute();
    $publicId = (string)($st->get_result()->fetch_row()[0] ?? '');
    $st->close();
    return $publicId === '' ? null : 'mw:' . $publicId;
}

/** Does the note name this source in `words` or `none`? What cannot be read counts as yes. PURE. */
function songMergeMarkHas(string $note, string $list, string $source): bool
{
    $named = json_decode($note, true)[$list] ?? null;
    return !is_array($named) || in_array(mb_strtolower($source, 'UTF-8'), $named, true);
}

/** The note as it is stored. A list is sources, or "*"; too long for the column is "*" for both. PURE. */
function songMergeMarkNote(string $id, array|string $words, array|string $none): string
{
    $list = static fn(array|string $v): array|string => is_array($v)
        ? array_values(array_unique(array_map(static fn($x): string => mb_strtolower((string)$x, 'UTF-8'), $v))) : '*';
    $json = static fn(array $v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $note = $json(['id' => $id, 'words' => $list($words), 'none' => $list($none)]);
    return mb_strlen($note, 'UTF-8') > 255 ? $json(['id' => $id, 'words' => '*', 'none' => '*']) : $note;
}

/**
 * Is there a merged copy under this kept song that has no mark (merged by an unreleased
 * build)? It counts as "differs, every source". A merge that deleted its copy, as on
 * the live sites, leaves no hidden song and so does not count.
 */
function songMergeUnmarkedCopy(\mysqli $db, string $kept): bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_soft_delete.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_public_id.php';
    if (!songSoftDeleteReady($db) || !songPublicId_columnReady($db)) { return false; }
    /* @deleted-visible: merged copies are what is asked for.
       @disabled-visible: identity resolver — the same song, whatever its book. */
    $st = $db->prepare("SELECT 1 FROM `tblSongRedirects` r
          JOIN `tblSongs` s ON s.`PublicId` = r.`OldSongId` AND s.`IsDeleted` = 1 AND s.`DeletedReason` = 'merged'
          LEFT JOIN `tblSongRedirects` m ON m.`OldSongId` = CONCAT('mw:', s.`PublicId`) AND m.`Reason` = 'merge-words'
         WHERE r.`NewSongId` = ? AND r.`Reason` = 'merge' AND m.`OldSongId` IS NULL LIMIT 1");
    $st->bind_param('s', $kept);
    $st->execute();
    $found = $st->get_result()->fetch_row() !== null;
    $st->close();
    return $found;
}

/** The marks pointing at a song, as `key => note`. */
function songMergeMarksAt(\mysqli $db, string $kept): array
{
    if ($kept === '' || !songRedirectsTableReady($db)) { return []; }
    $st = $db->prepare("SELECT `OldSongId`, `Note` FROM `tblSongRedirects` WHERE `NewSongId` = ? AND `Reason` = 'merge-words'");
    $st->bind_param('s', $kept);
    $st->execute();
    $rows = array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'Note', 'OldSongId');
    $st->close();
    return array_map('strval', $rows);
}

/**
 * Write the mark for one merge, inside the merge's transaction. What was recorded about
 * copies that had gone into $duplicate is carried up to $survivor.
 *
 * @param list<string> $words
 * @param list<string> $none
 * @throws \RuntimeException when it cannot be written: the merge must then roll back.
 */
function songMergeMarkWrite(\mysqli $db, string $duplicate, string $survivor, array $words, array $none, ?int $userId): void
{
    foreach (songMergeMarksAt($db, $duplicate) as $note) {
        $earlier = json_decode($note, true)['words'] ?? null;
        if (!is_array($earlier)) { $words = '*'; break; }
        $words = array_merge($words, $earlier);
    }
    if (songMergeUnmarkedCopy($db, $duplicate)) { $words = '*'; }
    $key = songMergeMarkKey($db, $duplicate);
    /* OldSongId holds 20 characters; a cut-off key would be another song's. */
    if ($key === null || strlen($key) > 20
        || !songRedirectWrite($db, $key, $survivor, 'merge-words', $userId, songMergeMarkNote($duplicate, $words, $none))) {
        throw new \RuntimeException("the merge warning for {$duplicate} could not be kept");
    }
}

/**
 * Did any copy merged into $kept hold different words from this source? It does not ask
 * whether the copy still exists.
 */
function songMergeClash(\mysqli $db, string $kept, string $source): bool
{
    foreach (songMergeMarksAt($db, $kept) as $note) {
        if (songMergeMarkHas($note, 'words', $source)) { return true; }
    }
    return $kept !== '' && songRedirectsTableReady($db) && songMergeUnmarkedCopy($db, $kept);
}

/**
 * Follow a hidden merged copy to the song that holds its words now, through any number
 * of merges. `differ`: some step saw other words, or none, from this source (or left no
 * mark). `kept` is null when there is no song to follow to.
 *
 * @return array{kept: ?string, differ: bool}
 */
function songMergeKept(\mysqli $db, string $songId, string $source): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_soft_delete.php';
    if (!songRedirectsTableReady($db)) { return ['kept' => null, 'differ' => false]; }
    /* @deleted-visible: the question is whether the song reached is itself a merged copy.
       @disabled-visible: identity resolver — the same song, whatever its book. */
    $merged = $db->prepare("SELECT 1 FROM `tblSongs` WHERE `SongId` = ? AND `IsDeleted` = 1 AND `DeletedReason` = 'merged' LIMIT 1");
    $read = $db->prepare("SELECT `Note` FROM `tblSongRedirects` WHERE `OldSongId` = ? AND `Reason` = 'merge-words' LIMIT 1");
    $cur = $songId;
    $seen = [];
    $differ = false;
    for ($step = 0; $step < 16; $step++) {
        $seen[$cur] = true;
        $key = songMergeMarkKey($db, $cur);
        $note = null;
        if ($key !== null) {
            $read->bind_param('s', $key);
            $read->execute();
            $note = $read->get_result()->fetch_row()[0] ?? null;
        }
        $differ = $differ || $note === null
            || songMergeMarkHas((string)$note, 'words', $source) || songMergeMarkHas((string)$note, 'none', $source);
        $next = songMergedInto($db, $cur);
        if ($next === null) { return ['kept' => null, 'differ' => $differ]; }
        if (isset($seen[$next])) { break; }
        $merged->bind_param('s', $next);
        $merged->execute();
        if ($merged->get_result()->fetch_row() === null) { return ['kept' => $next, 'differ' => $differ]; }
        $cur = $next;
    }
    return ['kept' => null, 'differ' => true];
}

/**
 * A song that is about to be purged to $target has marks pointing at it (D-243). If
 * $target is the song it was itself merged into, what it saw is added to them. Any other
 * song was never merged with these copies: `words` is emptied, or that song's own
 * corrections by recording code would be refused for ever, and `none` becomes "every
 * source", so words sent for a hidden copy still count as different. Call before the
 * marks are repointed. The purged song's own mark is left alone.
 */
function songMergeMarksPurging(\mysqli $db, string $purged, string $target, bool $wasMergedIntoTarget): void
{
    $marks = songMergeMarksAt($db, $purged);
    if ($marks === []) { return; }
    $own = null;
    if ($wasMergedIntoTarget && ($key = songMergeMarkKey($db, $purged)) !== null) {
        $st = $db->prepare("SELECT `Note` FROM `tblSongRedirects` WHERE `OldSongId` = ? AND `Reason` = 'merge-words' LIMIT 1");
        $st->bind_param('s', $key);
        $st->execute();
        $own = json_decode((string)($st->get_result()->fetch_row()[0] ?? ''), true);
        $st->close();
    }
    $join = static fn(mixed $a, mixed $b): array|string => is_array($a) && is_array($b) ? array_merge($a, $b) : '*';
    $st = $db->prepare('UPDATE `tblSongRedirects` SET `Note` = ? WHERE `OldSongId` = ?');
    foreach ($marks as $key => $note) {
        $was = json_decode($note, true);
        $new = songMergeMarkNote((string)($was['id'] ?? ''),
            $wasMergedIntoTarget ? $join($was['words'] ?? null, $own['words'] ?? null) : [],
            $join($was['none'] ?? null, $own['none'] ?? null));
        $key = (string)$key;
        $st->bind_param('ss', $new, $key);
        $st->execute();
    }
    $st->close();
}

/**
 * Repoint every redirect that currently targets $from so it targets $to instead
 * (used by purge: before deleting a song, forward its inbound redirects to the
 * replacement so chains survive). No-op if the table isn't migrated.
 */
function songRedirectRepoint(\mysqli $db, string $from, string $to): void
{
    if ($from === '' || $to === '' || $from === $to || !songRedirectsTableReady($db)) { return; }
    $stmt = $db->prepare('UPDATE `tblSongRedirects` SET `NewSongId` = ? WHERE `NewSongId` = ?');
    $stmt->bind_param('ss', $to, $from);
    $stmt->execute();
    $stmt->close();
}
