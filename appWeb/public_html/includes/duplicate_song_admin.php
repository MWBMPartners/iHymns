<?php

declare(strict_types=1);

/* @pd-scope-exempt-file: staff duplicate review; curators see every song (#2280). */

/**
 * iHymns — Duplicate-songs admin core: merge / rebuild-suggestions /
 * auto-link (API-coverage Batch 5, A10, `.claude/api-coverage-2026-08-28.md`
 * §4.3/§9).
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * This is the "actually do it" half of the Duplicate & Counterpart Review
 * page (`/manage/duplicate-songs`, #1215) for its three heaviest actions —
 * permanently combining two song records (merge), re-scoring every possible
 * duplicate pair (rebuild), and auto-linking songs that share a hard
 * identifier like an ISWC (auto-link). Pulling this logic out of the page
 * means the JSON API (`api.php`'s `admin_song_merge` /
 * `admin_song_suggestions_rebuild` / `admin_song_auto_link`) can offer the
 * SAME behaviour to a native app, without a second copy of the merge's
 * transaction to keep in sync (rule #22).
 *
 * DETAILED
 * --------
 * `duplicateSongMergeExecute()` is a byte-identical extraction of the page's
 * former `case 'merge'` body (commit history: manage/duplicate-songs.php,
 * #1064/#1218/#1343/#1749) — every FK-repoint table list, the #1218
 * same-official-songbook force-guard, the #1749 external-id move, and the
 * #1343 redirect chain are unchanged, just moved into one callable that
 * returns a verdict (`['ok'=>bool,'status'=>int,...]`, the `songRestore()`/
 * `songPurge()` shape from `song_soft_delete.php`) instead of writing
 * `http_response_code()`/`echo json_encode()` itself — so a caller (the page
 * OR the API) decides how to present the result, and `logActivity()` stays
 * at the CALL SITE (mirrors `musicianMergeExecute()`, #1785 C4, so each
 * caller can log its own action-key convention).
 *
 * `duplicateSongRebuildSuggestions()` / `duplicateSongAutoLink()` are thin
 * wrappers: the heavy lifting already lived in its own file
 * (`includes/tools/build-song-link-suggestions.php` /
 * `includes/tools/auto-link-hard-id-counterparts.php`) — these just give
 * both callers ONE place to invoke it and translate a thrown exception into
 * the same verdict shape, rather than each caller writing its own
 * try/catch/ob_start dance.
 *
 * Deliberately NOT extracted here (kept page-only, per the batch-5 task
 * scope): the page's `link` / `unlink` / `dismiss` actions. `unlink` is a
 * single-song operation whose algorithm is ALREADY identical to
 * `manage/editor/api2.php`'s `song_link_remove` (that page was out of
 * scope for this batch, see `includes/song_link_admin.php`'s own
 * doc-block) — the page's `unlink` case now delegates to the ONE
 * `songLinkRemove()` core in `includes/song_link_admin.php`, which the
 * new `admin_song_unlink` API action also calls (rule #22 — reuse the
 * per-song core, never duplicate the SQL a THIRD time within this
 * batch's own scope). The page's `link`/`dismiss` actions are whole-SET
 * (N-song, all-or-nothing) algorithms that pre-date this batch and are
 * functionally DIFFERENT from api2's pairwise
 * `song_link_add`/`song_link_suggestion_dismiss` (a sequential pairwise
 * replay is not behaviour-equivalent to the page's atomic whole-cluster
 * validate-then-insert), so touching them was out of scope for this pass
 * — the new `admin_song_link` action instead reuses the SAME per-song
 * `songLinkAdd()` core (`includes/song_link_admin.php`, a behavioural
 * MIRROR of api2.php's `song_link_add`, not an extraction of it — api2.php
 * itself was untouched this batch), applied pairwise, which is the
 * "cluster-batch" shape the API-coverage plan asked for without risking a
 * behaviour change to the page's own long-standing algorithm.
 *
 * Direct access is blocked (the same guard every other includes/*.php
 * helper carries).
 *
 * @see appWeb/public_html/manage/duplicate-songs.php   the page this was extracted from
 * @see appWeb/public_html/includes/song_link_admin.php the per-song link/unlink core (reused by admin_song_link/unlink)
 * @see appWeb/public_html/api.php                       admin_song_merge / admin_song_suggestions_rebuild / admin_song_auto_link
 * @see .claude/api-coverage-2026-08-28.md §4.3/§9 A10    the plan this implements
 * @see CLAUDE.md rule #22                                the ONE duplicate-detection scorer discipline this batch extends to the WRITE side
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_soft_delete.php';   /* songVisibleSql() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_similarity.php';    /* ihymns_sim_compare() / _kind() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'title_normalize.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'identifier_normalize.php'; /* ihymns_canonical_isrc() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_match_index.php';   /* songMatchLoad(), the title limit */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_song_groups.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_merge_words.php';  /* #2441 — the words, never dropped unasked */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_merge_records.php';  /* #2520 — records that move with the song */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_merge_links.php';    /* D-238 — links to lines and sections */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_merge_details.php';  /* D-238 — details copied when certain */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'php_limits.php';         /* phpEnsureMemoryFor() for a large catalogue */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_redirects.php';     /* #1343 — permalink forwarding on merge */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_external_ids.php';  /* #1749 — move the store's rows to the kept song */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_public_id.php';     /* #1343-B — keep the /song/<PublicId> permalink alive too */

/**
 * Every table that references tblSongs.SongId (authoritative, from
 * schema.sql). A merge re-points each to the survivor; a row that cannot move
 * (the kept song has its own) stays with the hidden copy (D-238). tblLyrics and
 * tblSongComponents are NOT here: see duplicate_merge_words.php (#2441). Table + column names
 * are fixed constants from THIS source (never user input) — safe to
 * interpolate; the SongId VALUES are always bound (rule #5).
 */
const DUPLICATE_SONG_MERGE_FK_TABLES_SINGLE = [
    'tblSongbookEntries', 'tblSongWriters', 'tblSongComposers', 'tblSongArrangers',
    'tblSongAdaptors', 'tblSongTranslators', 'tblSongArtists', 'tblUserFavorites', 'tblSongKeys', 'tblSongHistory', 'tblSongTagMap',
    'tblSongLinks', 'tblCatalogueSongs', 'tblSongExternalLinks', 'tblSongAlternativeTitles',
    'tblSongLanguages', 'tblSongMedia', 'tblWorkSongs',
];
const DUPLICATE_SONG_MERGE_FK_TABLES_PAIR = [
    'tblSongTranslations'    => ['SourceSongId', 'TranslatedSongId'],
    'tblSongLinkSuggestions' => ['SongIdA', 'SongIdB'],
];
const DUPLICATE_SONG_MERGE_SOFT_REFS = [
    'tblSongRequests'                 => ['ResolvedSongId'],
    'tblSongLinkSuggestionsDismissed' => ['SongIdA', 'SongIdB'],
];

/**
 * Everything else in schema.sql that names a song, as `table.column`.
 * tests/php/test-duplicate-merge-song-keys.php derives that list from the
 * schema and fails on one that is in none of these three places.
 *
 * Moved by other code than the lists above, with the file that does it.
 */
const DUPLICATE_SONG_MERGE_MOVED_ELSEWHERE = [
    'tblSongComponents.SongId'              => 'duplicate_merge_words.php',   /* only with words that move */
    'tblLyrics.SongId'                      => 'duplicate_merge_words.php',   /* what does not move stays on the hidden copy */
    'tblSongArrangements.SongId'            => 'duplicate_merge_words.php',   /* with words that move, or as a detail (D-238) */
    'tblUserSongMarkup.SongId'              => 'duplicate_merge_links.php',
    'tblLyricsReviewQueue.SongId'           => 'duplicate_merge_words.php',   /* follows its words */
    'tblVocalPartSuggestions.SongId'        => 'duplicate_merge_words.php',   /* follows its words */
    'tblSongExternalIds.SongId'             => 'duplicate_song_admin.php',
    'tblImportItems.SongId'                 => 'duplicate_merge_links.php',   /* follows its words */
    'tblImportItems.MatchSongId'            => 'duplicate_merge_links.php',
    'tblSongDetailBatches.SourceSongId'     => 'duplicate_song_admin.php',
    'tblSongDetailBatchItems.SongId'        => 'duplicate_song_admin.php',
    'tblSongRedirects.NewSongId'            => 'song_redirects.php',
    'tblSongUsageEvents.SongId'             => 'duplicate_merge_records.php',
    'tblSongRequests.SongId'                => 'duplicate_merge_records.php',
    'tblSongCopyrightHolders.SongId'        => 'duplicate_merge_records.php',
    'tblSongRoyaltyIds.SongId'              => 'duplicate_merge_records.php',
    'tblLyricsConflicts.SongId'             => 'duplicate_merge_links.php',   /* follows its words */
    'tblSongIdentityMap.SongId'             => 'duplicate_merge_records.php',
    'tblIaImportCandidates.BestSongId'      => 'duplicate_merge_records.php',
    'tblLiveFollowSessions.CurrentSongId'   => 'duplicate_merge_records.php',
    'tblSongScriptureRefs.SongId'           => 'duplicate_merge_links.php',
    'tblPresentationThemeAssignments.SongId' => 'duplicate_merge_links.php',
    'tblSongPresentationCues.SongId'        => 'duplicate_merge_records.php',
    'tblContentRestrictions.EntityId'       => 'duplicate_merge_records.php', /* rules that restrict, copied */
];
/** Not moved, and why that is right. Nothing here is removed: it stays with the hidden copy. */
const DUPLICATE_SONG_MERGE_LEFT = [
    'tblSongs.SongId'                       => 'the hidden copy itself',
    'tblSongRevisions.SongId'               => 'the hidden copy\'s own history',
    'tblSongRedirects.OldSongId'            => 'the old address; the merge writes forwarding notes for it, and the mark of what it saw about the words',
    'tblSongUsageEvents.KeptSongId'         => 'a plain copy kept for reports, never a link; refreshed from the song at deletion (#2523)',
    'tblSongQualityFindings.SongId'         => 'worked out from the removed copy; says nothing about the kept one',
    'tblSongEmbeddings.SongId'              => 'worked out from the removed copy',
    'tblSongMatchKeys.SongId'               => 'worked out from the removed copy',
    'tblSongMatchState.SongId'              => 'worked out from the removed copy',
    'tblSongDetailDifferences.SongId'       => 'accepted differences were about the removed copy\'s values',
    'tblSongLinkAnswers.SongIdA'            => 'answers were about the removed copy\'s words',
    'tblSongLinkAnswers.SongIdB'            => 'answers were about the removed copy\'s words',
    'tblContentRestrictions.TargetId'       => 'names who a rule is for, never a song',
    'tblActivityLog.EntityId'               => 'history: what happened at the time',
    'tblWebhookEvents.EntityId'             => 'history: what happened at the time',
    'tblBulkImportJobs.SkippedSongIdsJson'  => 'history of one import run',
    'tblImportItemEvents.SongIdText'        => 'history, kept as text on purpose',
    'tblUserSetlists.SongsJson'             => 'a person\'s own list; the old address leads to the kept song',
    'tblUserSetlistVersions.SongsJson'      => 'a saved copy of a list; the old address leads to the kept song',
    'tblUserSyncTombstones.ItemId'          => 'records a removal; re-pointed, it would remove the kept song on other devices',
];

/** Credit tables: the kept song's own row for a name stays, the other copy's stays with it. */
const DUPLICATE_SONG_MERGE_CREDIT_TABLES = [
    'tblSongWriters', 'tblSongComposers', 'tblSongArrangers', 'tblSongAdaptors', 'tblSongTranslators', 'tblSongArtists',
];

/**
 * How many rows each song column the merge can move holds for this song, keyed
 * `table.column`. Taken before and after a merge, the difference is what moved.
 * A table that is not there yet is left out.
 *
 * @return array<string,int>
 */
function duplicateMergeSongCounts(\mysqli $db, string $songId): array
{
    $present = [];
    foreach ($db->query('SELECT `TABLE_NAME`, `COLUMN_NAME` FROM INFORMATION_SCHEMA.COLUMNS WHERE `TABLE_SCHEMA` = DATABASE()')->fetch_all(MYSQLI_NUM) as $c) {
        $present[$c[0] . '.' . $c[1]] = true;
    }
    $keys = array_keys(DUPLICATE_SONG_MERGE_MOVED_ELSEWHERE);
    foreach (DUPLICATE_SONG_MERGE_FK_TABLES_SINGLE as $t) { $keys[] = "{$t}.SongId"; }
    foreach (DUPLICATE_SONG_MERGE_FK_TABLES_PAIR + DUPLICATE_SONG_MERGE_SOFT_REFS as $t => $columns) {
        foreach ($columns as $c) { $keys[] = "{$t}.{$c}"; }
    }
    $out = [];
    foreach ($keys as $key) {
        /* Access rules are copied, and a forwarding note is written, not moved. */
        if (!isset($present[$key]) || in_array($key, ['tblContentRestrictions.EntityId', 'tblSongRedirects.NewSongId'], true)) { continue; }
        [$table, $column] = explode('.', $key);
        /* Both names come from the fixed lists above. */
        $out[$key] = (int)(duplicateMergeRows($db, "SELECT COUNT(*) AS `N` FROM `{$table}` WHERE `{$column}` = ?", 's', $songId)[0]['N'] ?? 0);
    }
    return $out;
}

/**
 * Copies the store of outside codes back over the kept song's recording code (ISRC) field,
 * without losing the code the field already holds (#2572). Where the store would pick another
 * code, the field's code gets the mark that puts it first (a new row if it has none). Rows with
 * other codes are kept. A hand-added row that gets the mark is never deleted by a later edit
 * (songExternalIdMirrorIsrc()).
 *
 * The field is left as it is when the code's row has a source reference of its own, which the
 * mark would overwrite, or when the field holds no letters or digits and the store has no code.
 */
function duplicateMergeSyncIsrc(\mysqli $db, string $songId): void
{
    /* @deleted-visible: a merge reads both songs whatever their state.
       @disabled-visible: the same, whatever their songbook. */
    $typed = trim((string)(duplicateMergeRows($db, 'SELECT `Isrc` FROM `tblSongs` WHERE `SongId` = ?', 's', $songId)[0]['Isrc'] ?? ''));
    $picked = static fn(): ?string => duplicateMergeRows($db, songExternalIdIsrcProjectionSql('?'), 's', $songId)[0]['IdValue'] ?? null;
    $code = ihymns_canonical_isrc($typed);
    if ($typed !== '' && $code === '' && $picked() === null) { return; }
    if ($code !== '' && $picked() !== $code) {
        $mark = SONG_EXTERNAL_ID_ISRC_MIRROR_SOURCE_REF;
        /* A marked row the program made holding the same code typed another way (hyphens) is
           replaced by the plain one written below, so clearing the field cannot bring it back. */
        foreach (duplicateMergeRows($db, "SELECT `Id`, `IdValue` FROM `tblSongExternalIds`
            WHERE `SongId` = ? AND `IdType` = 'isrc' AND `SourceRef` = ? AND `IdValue` <> ?
              AND `Source` IN ('ihymns-mirror', 'ihymns-ingest', 'ihymns-backfill')", 'sss', $songId, $mark, $code) as $old) {
            if (ihymns_canonical_isrc((string)$old['IdValue']) !== $code) { continue; }
            duplicateMergeRun($db, 'DELETE FROM `tblSongExternalIds` WHERE `Id` = ?', 'i', (int)$old['Id']);
        }
        duplicateMergeRun($db, "UPDATE `tblSongExternalIds` SET `SourceRef` = NULL
            WHERE `SongId` = ? AND `IdType` = 'isrc' AND `SourceRef` = ? AND `IdValue` <> ?", 'sss', $songId, $mark, $code);
        if ($picked() !== $code) {
            $row = duplicateMergeRows($db, "SELECT `Id`, `SourceRef` FROM `tblSongExternalIds`
                WHERE `SongId` = ? AND `IdType` = 'isrc' AND `IdValue` = ? LIMIT 1", 'ss', $songId, $code)[0] ?? null;
            if ($row === null) {
                songExternalIdMirrorIsrc($db, $songId, $code);
            } elseif ((string)$row['SourceRef'] !== '') {
                return;
            } else {
                duplicateMergeRun($db, 'UPDATE `tblSongExternalIds` SET `SourceRef` = ? WHERE `Id` = ?', 'si', $mark, (int)$row['Id']);
            }
        }
    }
    songExternalIdSyncIsrcDenorm($db, $songId);
}

/** Plain names for what moved, for the log and the Deleted songs page. */
function duplicateMergeMovedSummary(array $before, array $after): array
{
    $names = [
        'tblSongWriters' => 'writers', 'tblSongComposers' => 'composers', 'tblSongArrangers' => 'arrangers',
        'tblSongAdaptors' => 'adaptors', 'tblSongTranslators' => 'translators', 'tblSongArtists' => 'artists',
        'tblUserFavorites' => 'favourites', 'tblSongTagMap' => 'themes', 'tblSongMedia' => 'files',
        'tblLyrics' => 'versions of the words', 'tblSongComponents' => 'sections', 'tblSongArrangements' => 'running orders',
        'tblSongbookEntries' => 'songbook entries', 'tblSongExternalLinks' => 'links', 'tblSongExternalIds' => 'recording ids',
        'tblUserSongMarkup' => 'private notes', 'tblSongUsageEvents' => 'usage records', 'tblSongRequests' => 'requests',
    ];
    $out = [];
    foreach ($before as $key => $count) {
        $moved = $count - ($after[$key] ?? 0);
        if ($moved <= 0) { continue; }
        [$table] = explode('.', $key);
        $name = $names[$table] ?? 'other records';
        $out[$name] = ($out[$name] ?? 0) + $moved;
    }
    return $out;
}

/**
 * iHymns — merge $duplicate into $survivor: re-point what can move, forward the
 * old addresses, then HIDE the duplicate. No row is removed (D-238): the other
 * copy goes to Deleted songs with reason `merged`, holding whatever could not be
 * moved, and can be restored or purged there.
 *
 * Refused (409 `not_migrated`) where a song cannot be hidden or its old address
 * cannot be kept: there is no falling back to a delete.
 *
 * Songs whose words are different need `$confirmDifferent`, a second and
 * separate yes that `$force` does not give; if the words cannot be compared,
 * nothing is merged (#2441 step 5, D-188). The words alone are compared, so a
 * recorded translation asks too.
 *
 * A kept song with no words takes the merged song's. Words, notes, singing parts,
 * chords and the like that are not copied stay on the hidden copy and are listed
 * in `leftOnRemoved`.
 *
 * `$confirmWordsLost` and `$confirmChordsLost` are accepted and ignored: nothing
 * is lost any more, so nothing is asked.
 *
 * Details that might belong on the kept song are questions (D-238), one for each kind:
 * `$detailsShown` holds the keys the person was shown and `$detailsCopy` those they
 * accepted; a shown key not accepted is a "no". A question that was not shown, because
 * the caller never asked or because the songs changed since, is 409 `details_ask` with
 * `details`, and nothing is changed. D-239: these answers do not stand for the answers
 * about different words or about arriving files.
 *
 * Every validation step returns its status/error text verbatim (rule #35 —
 * status is the contract).
 *
 * @return array{
 *   ok: bool, status?: int, error?: string, reason?: string,
 *   survivorId?: string, mergedFrom?: string, tables?: int, leftOnRemoved?: list<string>
 * } `tables` (present only on success) is the FK-table count, carried so a
 *   caller's own logActivity() can report it exactly as the page always did.
 *   `wordsConfirmationRemoved` (only when true): the kept song's words are no longer confirmed
 *   as public domain (#2508); the caller must tell the person.
 *   `musicConfirmationRemoved` (only when true): the same for the music (#2508, D-236).
 *
 * `$arrivingPublicDomain`: null = no answer, or "no". A list = the person said the arriving
 * files and chords are public domain too, and these are the keys they were shown
 * (includes/duplicate_merge_music.php). If more is arriving, 409 `arriving_changed`.
 *
 * `details` (in the result): `{copy, ask, stay}` of `{kind, label}` (`ask` is empty).
 */
function duplicateSongMergeExecute(\mysqli $db, string $survivor, string $duplicate, bool $force, ?int $userId, bool $confirmDifferent = false, bool $confirmWordsLost = false, ?array $arrivingPublicDomain = null, bool $confirmChordsLost = false,
    ?array $detailsShown = null, array $detailsCopy = []): array
{
    /* @disabled-visible: admin surface (#1765) — this whole curator merge
       workflow (the page it was extracted from, manage/duplicate-songs.php,
       and this core alike) stays fully visible/editable for a song in a
       disabled songbook; a curator must be able to merge duplicates inside
       a disabled book exactly as freely as any other. Every tblSongs/
       tblSongbooks read in this function is covered by this ONE marker. */
    $survivor  = trim($survivor);
    $duplicate = trim($duplicate);
    if ($survivor === '' || $duplicate === '') {
        return ['ok' => false, 'status' => 400, 'error' => 'survivor_id and duplicate_id are required.'];
    }
    if ($survivor === $duplicate) {
        return ['ok' => false, 'status' => 400, 'error' => 'A song cannot be merged into itself.'];
    }

    /* D-238 — the other copy is hidden, never removed, and its old address must keep working.
       Where either cannot be done, nothing is merged. */
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_public_id.php';
    if (!songSoftDeleteReady($db) || !songRedirectsTableReady($db) || !songPublicId_columnReady($db)) {
        return ['ok' => false, 'status' => 409, 'reason' => 'not_migrated', 'error' =>
            'Not merged: this site cannot yet hide a song and keep its old address. '
            . 'Run the database updates on the Setup page, then try again. Nothing was changed.'];
    }

    /* Both must exist AND be visible (#1694) — a soft-deleted song is never
       OFFERED for merge, so a merge naming one is a stale request. */
    $chk = $db->prepare('SELECT `SongId` FROM `tblSongs` WHERE `SongId` IN (?, ?) AND ' . songVisibleSql($db, ''));
    $chk->bind_param('ss', $survivor, $duplicate);
    $chk->execute();
    $found = [];
    $r = $chk->get_result();
    while ($row = $r->fetch_assoc()) { $found[(string)$row['SongId']] = true; }
    $chk->close();
    if (!isset($found[$survivor]) || !isset($found[$duplicate])) {
        return ['ok' => false, 'status' => 400, 'error' => 'Both songs must exist.'];
    }

    /* #1218 guard — two songs in the SAME official songbook with the same
       title are almost always DIFFERENT hymns. Refuse unless force=1. */
    if (!$force) {
        $bstmt = $db->prepare(
            'SELECT s.`SongId`, s.`SongbookAbbr`, COALESCE(sb.`IsOfficial`, 0) AS `IsOfficial`
               FROM `tblSongs` s
               LEFT JOIN `tblSongbooks` sb ON sb.`Abbreviation` = s.`SongbookAbbr`
              WHERE s.`SongId` IN (?, ?)'
        );
        $bstmt->bind_param('ss', $survivor, $duplicate);
        $bstmt->execute();
        $books = [];
        $br = $bstmt->get_result();
        while ($row = $br->fetch_assoc()) { $books[(string)$row['SongId']] = $row; }
        $bstmt->close();
        $sa = $books[$survivor]  ?? null;
        $sd = $books[$duplicate] ?? null;
        if ($sa && $sd
            && (string)$sa['SongbookAbbr'] === (string)$sd['SongbookAbbr']
            && (int)$sa['IsOfficial'] === 1) {
            return ['ok' => false, 'status' => 409, 'error' =>
                'Both songs are in the same official songbook (' . (string)$sa['SongbookAbbr']
                . ') — almost certainly different hymns that share a title. Merge is blocked here; '
                . 'use the type-to-confirm control if you are certain.'];
        }
    }

    /* #2410 S1 — the songbooks of BOTH songs, read before the merge, so
       their stored counts can be refreshed afterwards (a merge
       that hides a book's last song must make the book "not found"). */
    $bookAbbrs = [];
    $bk = $db->prepare('SELECT `SongbookAbbr` FROM `tblSongs` WHERE `SongId` IN (?, ?)');
    $bk->bind_param('ss', $survivor, $duplicate);
    $bk->execute();
    $bkr = $bk->get_result();
    while ($row = $bkr->fetch_assoc()) { $bookAbbrs[] = (string)$row['SongbookAbbr']; }
    $bk->close();

    /* D-193 — the merge must not carry the duplicate's link over to a song whose songbook the group already
       holds: that would be a new link between two songs of one book. Refused, so nothing is lost. */
    $st = $db->prepare(
        'SELECT m.`SongId`, o.`SongbookAbbr`
           FROM `tblSongLinks` d
           JOIN `tblSongLinks` l ON l.`GroupId` = d.`GroupId` AND l.`SongId` <> d.`SongId`
           JOIN `tblSongs` m ON m.`SongId` = l.`SongId`
           JOIN `tblSongs` o ON o.`SongId` = d.`SongId`
           JOIN `tblSongs` s ON s.`SongId` = ?
          WHERE d.`SongId` = ? AND m.`SongbookAbbr` = s.`SongbookAbbr` AND o.`SongbookAbbr` <> s.`SongbookAbbr`
            AND m.`SongId` <> s.`SongId`
            AND NOT EXISTS (SELECT 1 FROM `tblSongLinks` x WHERE x.`SongId` = s.`SongId`)
          LIMIT 1'
    );
    $st->bind_param('ss', $survivor, $duplicate);
    $st->execute();
    $clash = $st->get_result()->fetch_assoc();
    $st->close();
    if ($clash !== null) {
        return ['ok' => false, 'status' => 409, 'reason' => 'same_songbook', 'error' =>
            "Not merged: {$duplicate} is linked with {$clash['SongId']}, which is in the same songbook as {$survivor}. "
            . "Unlink {$duplicate} first, or keep {$duplicate} instead."];
    }

    /* #2441 — a last look at the words as they are now, inside the merge's own
       transaction. A failure here refuses: nothing has been checked. */
    $db->begin_transaction();
    try {
        $st = $db->prepare('SELECT `SongId` FROM `tblSongs` WHERE `SongId` IN (?, ?) ORDER BY `SongId` FOR UPDATE');
        $st->bind_param('ss', $survivor, $duplicate);
        $st->execute();
        $st->get_result()->free();
        $st->close();
        $pair = songMatchLoad($db, [$survivor, $duplicate]);
        if (!isset($pair[$survivor], $pair[$duplicate])) { throw new \RuntimeException('a song could not be read'); }
        $words = ihymns_sim_compare($pair[$duplicate], $pair[$survivor])['words'];
        $plan  = duplicateMergeWordsPlan($db, $survivor, $duplicate);
        $clash = duplicateMergeRulesClash($db, $survivor, $duplicate);
        /* D-238 — what is certain enough to copy, and what to ask, decided before anything moves. */
        $details = duplicateMergeDetailsPlan($db, $survivor, $duplicate, $plan, $userId);
    } catch (\JsonException $e) {
        try { $db->rollback(); } catch (\Throwable $_) {}
        return duplicateMergeUnreadable($e);
    } catch (\Throwable $e) {
        try { $db->rollback(); } catch (\Throwable $_) {}
        error_log('[duplicate merge] words not compared: ' . $e->getMessage());
        return ['ok' => false, 'status' => 500, 'reason' => 'words_unchecked',
            'error' => 'Not merged: the words of the two songs could not be compared. Nothing was changed.'];
    }
    if ($clash !== null) {
        $db->rollback();
        return ['ok' => false, 'status' => 409, 'reason' => 'access_rules', 'error' => $clash];
    }
    if ($words === 'different' && !$confirmDifferent) {
        $db->rollback();
        /* Chords the person has already said yes to are not listed as staying behind. */
        $staying = $plan['chordsLost'];
        foreach (array_intersect($detailsCopy, $detailsShown ?? []) as $key) {
            $staying = array_values(array_diff($staying, $details['asks'][$key]['chords']['lost'] ?? []));
        }
        return ['ok' => false, 'status' => 409, 'reason' => 'words_differ',
            'error' => "Not merged: {$survivor} and {$duplicate} have different words.", 'lost' => $plan['lost'],
            'chordsLost' => $staying];
    }
    /* D-238 — every question must have been shown. */
    $keys = array_column($details['ask'], 'key');
    if (array_diff($keys, $detailsShown ?? []) !== []) {
        $db->rollback();
        return ['ok' => false, 'status' => 409, 'reason' => 'details_ask',
            'error' => "Not merged: some details of {$duplicate} need an answer first.",
            'details' => duplicateMergeDetailsPublic($details['copy'], $details['ask'], duplicateMergeStayEitherWay($details, $plan),
                duplicateMergeKinds($details, $plan))];
    }
    $holds = duplicateMergeHolds($detailsShown ?? [], $detailsCopy, $keys);
    $holds['holders'] = $holds['holders'] || $details['holdersStay'];
    $details = duplicateMergeDetailsChoose($details, array_values(array_intersect($detailsCopy, $detailsShown ?? [], $keys)));
    /* Rows that stay are listed by name, unless the question's own line already says so. */
    $stayTables = [];
    foreach (['titles' => ['tblSongAlternativeTitles', 'Alternative titles'], 'holders' => ['tblSongCopyrightHolders', 'Copyright']] as $what => [$table, $heading]) {
        $line = $details['held'][$what];
        if (!$holds[$what] || $line === '') { continue; }
        $stayTables[] = $table;
        if ($what === 'holders') {
            /* A line that already starts with the holders may go on to give the wording and years. */
            if (array_filter($details['stay'], static fn(string $s): bool => str_starts_with($s, $line)) === []) {
                $details['stay'] = [...duplicateMergeUnstay($details['stay'], [$heading]), $line];
            }
        } elseif (duplicateMergeUnstay($details['stay'], [$heading]) === $details['stay']) {
            $details['stay'][] = $line;
        }
    }
    if ($details['chords'] !== null) {
        $plan['chordsOnto'] = $details['chords']['onto'];
        $plan['chordsFrom'] = $details['chords']['from'];
        $plan['chordsLost'] = array_values(array_diff($plan['chordsLost'], $details['chords']['lost']));
    }
    try {
        /* D-236 — what would come under a music confirmation, read under the same lock. */
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_merge_music.php';
        $arriving = duplicateMergeMusicConfirmed($db, $survivor) ? duplicateMergeArriving($db, $duplicate, $plan) : [];
    } catch (\Throwable $e) {
        try { $db->rollback(); } catch (\Throwable $_) {}
        error_log('[duplicate merge] arriving files not read: ' . $e->getMessage());
        return ['ok' => false, 'status' => 500, 'error' => 'Not merged: what would move could not be read. Nothing was changed.'];
    }
    /* D-236 — a yes covers only what was shown. */
    if ($arrivingPublicDomain !== null
        && array_diff(array_column($arriving, 'key'), $arrivingPublicDomain) !== []) {
        $db->rollback();
        return ['ok' => false, 'status' => 409, 'reason' => 'arriving_changed',
            'error' => "Not merged: {$duplicate} now has files or chords you were not shown.", 'arriving' => $arriving];
    }

    try {
        /* D-238 — a copy of BOTH songs as they were, before anything moves. */
        ed2_touchRevision($db, $survivor, $userId, 'before-merge', true, true);
        ed2_touchRevision($db, $duplicate, $userId, 'before-merge', true, true);
        /* Which line and section of one is certainly which of the other: before anything moves. */
        $pairs = duplicateMergeCounterparts($db, $survivor, $duplicate);
        $before = duplicateMergeSongCounts($db, $duplicate);
        $ccli = duplicateMergeCcli($db, $survivor, $duplicate, $userId);   /* #2520 */
        /* Which words differ, before any of them move: for words sent again later. */
        $differ = duplicateMergeWordsDiffer($db, $survivor, $duplicate);
        $unconfirmed = duplicateMergeWordsApply($db, $survivor, $duplicate, $plan);
        duplicateMergeDetailsApply($db, $details);
        /* Words or notes added with a yes to confirmed words take the confirmation off. */
        if ($details['unconfirm'] && pdUnconfirm($db, [$survivor], 'lyrics') !== []) { $unconfirmed = true; }
        /* Anything swapped ONTO the hidden copy has not been confirmed there. */
        if ($plan['moveIn'] || $plan['remove'] !== []) { pdUnconfirm($db, [$duplicate], 'both'); }
        /* D-236 — no yes: they still move, but the music is no longer confirmed. */
        $musicUnconfirmed = $arriving !== [] && $arrivingPublicDomain === null
            && pdUnconfirm($db, [$survivor], 'music') !== [];
        /* #2520 — records that are not in the lists below. */
        $notKept = array_merge($ccli['notKept'], duplicateMergeRecordsApply($db, $survivor, $duplicate,
            !in_array('tblSongCopyrightHolders', $stayTables, true)));

        /* A person who had both keeps one favourite, with the themes of both. */
        $tags = static fn(?string $json): array => is_array($list = json_decode((string)$json, true)) ? $list : [];
        foreach (duplicateMergeRows($db, 'SELECT k.`UserId`, k.`Tags` AS `KeptTags`, d.`Tags` FROM `tblUserFavorites` d
              JOIN `tblUserFavorites` k ON k.`UserId` = d.`UserId` AND k.`SongId` = ? WHERE d.`SongId` = ?',
              'ss', $survivor, $duplicate) as $r) {
            $joined = array_values(array_unique(array_merge($tags($r['KeptTags']), $tags($r['Tags']))));
            if ($joined === $tags($r['KeptTags'])) { continue; }
            duplicateMergeRun($db, 'UPDATE `tblUserFavorites` SET `Tags` = ? WHERE `UserId` = ? AND `SongId` = ?', 'sis',
                (string)json_encode($joined, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (int)$r['UserId'], $survivor);
        }

        /* Single-column FK tables. A row that cannot move (the kept song has its own) stays. */
        foreach (DUPLICATE_SONG_MERGE_FK_TABLES_SINGLE as $t) {
            if (in_array($t, $stayTables, true)) { continue; }   /* the person said no */
            if (in_array($t, DUPLICATE_SONG_MERGE_CREDIT_TABLES, true)) {
                /* No unique key here, so a name the kept song already has is not added twice. */
                $sql = "UPDATE `{$t}` d LEFT JOIN `{$t}` k ON k.`SongId` = ? AND BINARY k.`Name` = BINARY d.`Name`
                           SET d.`SongId` = ? WHERE d.`SongId` = ? AND k.`SongId` IS NULL";
                duplicateMergeRun($db, $sql, 'sss', $survivor, $survivor, $duplicate);
                continue;
            }
            /* The hidden copy keeps its own place in its home songbook. */
            $home = $t === 'tblSongbookEntries' ? ' AND `IsHome` = 0' : '';
            duplicateMergeRun($db, "UPDATE IGNORE `{$t}` SET `SongId` = ? WHERE `SongId` = ?{$home}", 'ss', $survivor, $duplicate);
        }

        /* #1749 — the store is the recording-ID authority; move the
           duplicate's tblSongExternalIds rows to the survivor. The
           duplicate's own ISRC-mirror MARKER row, if it has one, is demoted
           to a plain second-recording row (SourceRef -> NULL) as part of the
           SAME UPDATE, so the survivor never ends up with TWO marker rows. */
        if (songExternalIdsTableExists($db)) {
            $isrcMirrorSourceRef = SONG_EXTERNAL_ID_ISRC_MIRROR_SOURCE_REF;
            $extIdMove = $db->prepare(
                "UPDATE IGNORE `tblSongExternalIds`
                    SET `SongId` = ?,
                        `SourceRef` = IF(`IdType` = 'isrc' AND `SourceRef` <=> ?, NULL, `SourceRef`)
                  WHERE `SongId` = ?"
            );
            $extIdMove->bind_param('sss', $survivor, $isrcMirrorSourceRef, $duplicate);
            $extIdMove->execute();
            $extIdMove->close();
            /* D-1: re-project the survivor's now-possibly-changed set of
               isrc rows into its tblSongs.Isrc column, never losing the code
               the column already holds (#2572). */
            duplicateMergeSyncIsrc($db, $survivor);
        }

        duplicateMergeDetailsApplyLate($details);

        /* Translation links. One between the two songs stays as it is: re-pointed, it would
           name the kept song twice. */
        foreach (['SourceSongId' => 'TranslatedSongId', 'TranslatedSongId' => 'SourceSongId'] as $column => $other) {
            duplicateMergeRun($db, "UPDATE IGNORE `tblSongTranslations` SET `{$column}` = ? WHERE `{$column}` = ? AND `{$other}` NOT IN (?, ?)",
                'ssss', $survivor, $duplicate, $survivor, $duplicate);
        }
        /* #2441 — pairs are stored lower id first; one that cannot move stays. */
        foreach (['tblSongLinkSuggestions', 'tblSongLinkSuggestionsDismissed'] as $t) {
            foreach (duplicateMergeRows($db, "SELECT `Id`, `SongIdA`, `SongIdB` FROM `{$t}` WHERE `SongIdA` = ? OR `SongIdB` = ?",
                    'ss', $duplicate, $duplicate) as $r) {
                $other = (string)($r['SongIdA'] === $duplicate ? $r['SongIdB'] : $r['SongIdA']);
                if ($other === $survivor || $other === $duplicate) { continue; }
                [$a, $b] = strcmp($survivor, $other) < 0 ? [$survivor, $other] : [$other, $survivor];
                duplicateMergeRun($db, "UPDATE IGNORE `{$t}` SET `SongIdA` = ?, `SongIdB` = ? WHERE `Id` = ?", 'ssi', $a, $b, (int)$r['Id']);
            }
        }
        duplicateMergeRun($db, 'UPDATE `tblSongRequests` SET `ResolvedSongId` = ? WHERE `ResolvedSongId` = ?', 'ss', $survivor, $duplicate);

        /* #2441 — the record of details copied between linked songs follows the
           kept song. Those rows are marked `merged`: the values in them were the
           other song's, so undo must never write them onto the kept one.
           Answers and accepted differences about the duplicate are NOT moved (they
           were about other words and values). */
        if ($db->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE `TABLE_SCHEMA` = DATABASE()
                         AND `TABLE_NAME` = 'tblSongDetailBatchItems'")->fetch_row() !== null) {
            $u = $db->prepare("UPDATE `tblSongDetailBatchItems`
                                  SET `SongId` = ?, `UndoStatus` = IF(`UndoStatus` = 'restored', 'restored', 'merged')
                                WHERE `SongId` = ?");
            $u->bind_param('ss', $survivor, $duplicate);
            $u->execute();
            $u->close();
            $u = $db->prepare('UPDATE `tblSongDetailBatches` SET `SourceSongId` = ? WHERE `SourceSongId` = ?');
            $u->bind_param('ss', $survivor, $duplicate);
            $u->execute();
            $u->close();
        }

        /* Notes, Bible references, themes, timings, conflicts and inbox items: each must point
           at something in its own song now. */
        $notKept = array_merge($notKept, duplicateMergeLinksApply($db, $survivor, $duplicate, $pairs));
        $moved = duplicateMergeMovedSummary($before, duplicateMergeSongCounts($db, $duplicate));

        /* #1343 — keep the duplicate's permalink alive. Earlier redirects AT the duplicate are
           left as they are: they are followed through it, and restoring it then works again.
           #1343-B: its opaque PublicId address too. D-243: and the mark of what this merge
           saw about the words, keyed on that id, so a copy without one is given one. */
        $mp = $db->prepare('SELECT `PublicId` FROM `tblSongs` WHERE `SongId` = ? LIMIT 1');
        $mp->bind_param('s', $duplicate);
        $mp->execute();
        $dupPubId = (string)($mp->get_result()->fetch_assoc()['PublicId'] ?? '');
        $mp->close();
        if ($dupPubId === '') {
            $dupPubId = songPublicId_mintUnique($db);
            duplicateMergeRun($db, "UPDATE `tblSongs` SET `PublicId` = ? WHERE `SongId` = ? AND (`PublicId` IS NULL OR `PublicId` = '')",
                'ss', $dupPubId, $duplicate);
        }
        songRedirectWrite($db, $duplicate, $survivor, 'merge', $userId);
        songRedirectWrite($db, $dupPubId, $survivor, 'merge', $userId);
        songMergeMarkWrite($db, $duplicate, $survivor, $differ['words'], $differ['none'], $userId);

        /* Finally hide the duplicate song. */
        $hidden = songSoftDeleteApply($db, $duplicate, $userId, 'merged', "Merged into {$survivor}");
        if (!$hidden['ok']) { throw new \RuntimeException($hidden['error']); }

        /* #2410 S1 — refresh the stored count of every book involved (inside
           the transaction, so a failure rolls the whole merge back rather than
           leaving a count that disagrees with the songs). */
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'songbook_count.php';
        songbookRecomputeSongCount($db, ...$bookAbbrs);
        /* Listed from what each song holds now, so nothing copied is called left behind. */
        $kinds = duplicateMergeKinds($details, $plan);
        $left = array_values(array_unique(array_merge($plan['lostLines'],
            duplicateMergeExtrasLost(duplicateMergeLineExtras($db, $plan['droppedIds']), duplicateMergeLineExtras($db, $plan['heldIds']), $kinds),
            duplicateMergeDetailsLeft($details), $plan['chordsLost'])));
        if ($ccli['carried'] || $details['copy'] !== [] || $plan['chordsOnto'] !== []) { ed2_touchRevision($db, $survivor, $userId, 'merge', true, true); }

        $db->commit();
        /* The kept song may now have audio or sheet music it did not have. Never throws. */
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_media_flags.php';
        songMediaRecomputeFlags($db, $survivor);
        songMediaRecomputeFlags($db, $duplicate);
        /* The number files the song with other versions of the same work (#1860). */
        if ($ccli['carried']) { ed2_songWorkAutolink($db, $survivor); }
        duplicateMergeRecordsLog($survivor, $duplicate, $notKept, $userId);
        foreach ($details['rights'] as $part => $key) { ed2_songRightsFactLog($survivor, $part, $key, $userId); }
        /* What the Deleted songs page reads back when the hidden copy is restored. */
        if (function_exists('logActivity')) {
            try {
                logActivity('song.merged_away', 'song', $duplicate, ['into' => $survivor, 'moved' => $moved], 'success', $userId);
            } catch (\Throwable $_) { /* the log is best effort */ }
        }
        /* #1909 — to a partner the other copy is gone, as with any deletion. */
        webhookEmitSongEvent($db, 'song.deleted', $duplicate,
            ['title' => (string)($hidden['title'] ?? ''), 'songbook_abbr' => (string)($hidden['songbook'] ?? '')],
            ['source' => 'merge', 'actor_user_id' => $userId]);
        /* #2508, D-203 — removing a confirmation is an action of its own in the log. */
        if ($unconfirmed && function_exists('logActivity')) {
            try {
                logActivity('song.merge_pd_removed', 'song', $survivor, ['merged_from' => $duplicate], 'success', $userId);
            } catch (\Throwable $_) { /* the log is best effort */ }
        }

        /* D-236, D-203 — what was done about the music confirmation. */
        if ($arriving !== [] && function_exists('logActivity')) {
            try {
                logActivity($musicUnconfirmed ? 'song.merge_music_pd_removed' : 'song.merge_music_pd_kept', 'song', $survivor,
                    ['merged_from' => $duplicate, 'arriving' => array_column($arriving, 'label')], 'success', $userId);
            } catch (\Throwable $_) { /* the log is best effort */ }
        }

        return [
            'ok'         => true,
            'survivorId' => $survivor,
            'mergedFrom' => $duplicate,
            'tables'     => count(DUPLICATE_SONG_MERGE_FK_TABLES_SINGLE)
                          + count(DUPLICATE_SONG_MERGE_FK_TABLES_PAIR)
                          + count(DUPLICATE_SONG_MERGE_SOFT_REFS),
            'details'    => duplicateMergeDetailsPublic($details['copy'], [], $left, $kinds),
        ] + ($left !== [] ? ['leftOnRemoved' => $left] : [])
          + ($details['copy'] !== [] ? ['detailsCopied' => $details['copy']] : [])
          + ($unconfirmed ? ['wordsConfirmationRemoved' => true] : [])
          + ($musicUnconfirmed ? ['musicConfirmationRemoved' => true] : []);
    } catch (\Throwable $e) {
        try { $db->rollback(); } catch (\Throwable $_) {}
        return ['ok' => false, 'status' => 500, 'error' => 'Merge failed (rolled back): ' . $e->getMessage()];
    }
}

/**
 * iHymns — re-run the fuzzy suggestion builder (#1219). Byte-identical
 * extraction of manage/duplicate-songs.php's former `case 'rebuild'`: same
 * output-buffer capture + HTML-to-plain-text fold of the builder script's
 * progress lines, just returned instead of echoed directly.
 *
 * @return array{ok: bool, status?: int, error?: string, message?: string}
 */
function duplicateSongRebuildSuggestions(): array
{
    ob_start();
    try {
        require __DIR__ . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'build-song-link-suggestions.php';
        $out = (string)ob_get_clean();
        return ['ok' => true, 'message' => trim(strip_tags(str_replace('<br>', ' · ', $out)))];
    } catch (\Throwable $e) {
        if (ob_get_level() > 0) { ob_end_clean(); }
        return ['ok' => false, 'status' => 500, 'error' => 'Rebuild failed: ' . $e->getMessage()];
    }
}

/** WordsMatch arrived with the "linked song details" migration. */
function duplicateSongHasWordsColumn(\mysqli $db): bool
{
    return $db->query("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE `TABLE_SCHEMA` = DATABASE()
        AND `TABLE_NAME` = 'tblSongLinkSuggestions' AND `COLUMN_NAME` = 'WordsMatch'")->fetch_row() !== null;
}

/** Memory to allow for each listed pair (gathering and grouping), and how often to ask for it. */
const DUPLICATE_SONG_PAIR_BYTES = 1536;
const DUPLICATE_SONG_PAIR_STEP = 5000;

/**
 * Everything Find Duplicates lists, grouped. Words are not read here.
 *
 * ELI5: gather every reason two songs might be the same hymn, then let
 * duplicateSongGroups() put them in cards.
 *
 * DETAILED: the stored answer of each pair (ihymns_sim_kind() of what the last
 * rebuild wrote), plus songs sharing an exact title, a code or a web link,
 * which are "cannot tell" unless a stored answer says more (#2441). A title or
 * code shared by more than SONG_MATCH_TITLE_LIMIT songs is chained rather than
 * paired with every other, which connects the same songs without a huge list.
 * Each optional table is probed, so an un-migrated install still works (#1228).
 *
 * A pair answered `none`, or already dismissed, is dropped as it is read, and a
 * title or code pair that a stored answer already covers is not made again, so a
 * large catalogue fits in memory.
 *
 * @return array{songs:array<string,array>, groups:array, stored:array<string,string>,
 *               agreeing:array<string,true>, dismissed:array<string,true>,
 *               groupOf:array<string,int>, index:array{ready:bool,built:int,outdated:int,titlesTooCommon:int}}
 *   `stored` is the words answer of each listed stored pair and `agreeing` the pairs
 *   known to agree, both keyed by duplicateSongPairKey().
 * @throws \OverflowException when this server cannot give the memory the list needs.
 */
function duplicateSongListData(\mysqli $db): array
{
    $has = static function (string $table, ?string $column = null) use ($db): bool {
        $sql = $column === null
            ? 'SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? LIMIT 1'
            : 'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ? LIMIT 1';
        $st = $db->prepare($sql);
        if ($column === null) { $st->bind_param('s', $table); } else { $st->bind_param('ss', $table, $column); }
        $st->execute();
        $yes = $st->get_result()->fetch_row() !== null;
        $st->close();
        return $yes;
    };

    /* @disabled-visible: admin surface (#1765) — curators see every book. */
    $songs = [];
    $res = $db->query(
        'SELECT s.`SongId`, s.`Title`, s.`NormalizedTitle`, s.`SongbookAbbr`, s.`Number`, s.`Verified`,
                s.`Isrc`, s.`Iswc`, s.`Ccli`, COALESCE(sb.`IsOfficial`, 0) AS `IsOfficial`
           FROM `tblSongs` s
           LEFT JOIN `tblSongbooks` sb ON sb.`Abbreviation` = s.`SongbookAbbr`
          WHERE ' . songVisibleSql($db, 's')   /* #1694 — a hidden song is never offered */
    );
    $titles = [];   // song id => its exact title fold
    while ($row = $res->fetch_assoc()) {
        $id = (string)$row['SongId'];
        $songs[$id] = $row;
        $titles[$id] = (string)($row['NormalizedTitle'] ?? '') ?: ihymns_normalize_title((string)$row['Title']);
    }
    $res->close();

    $dismissed = [];
    if ($has('tblSongLinkSuggestionsDismissed')) {
        foreach ($db->query('SELECT `SongIdA`, `SongIdB` FROM `tblSongLinkSuggestionsDismissed`')->fetch_all(MYSQLI_NUM) as [$a, $b]) {
            $dismissed[duplicateSongPairKey((string)$a, (string)$b)] = true;
        }
    }
    $groupOf = [];
    $linked = [];
    if ($has('tblSongLinks')) {
        foreach ($db->query('SELECT `SongId`, `GroupId` FROM `tblSongLinks` ORDER BY `GroupId`, `SongId`')->fetch_all(MYSQLI_NUM) as [$id, $group]) {
            if (!isset($songs[$id])) { continue; }
            $groupOf[(string)$id] = (int)$group;
            $linked[(int)$group][] = (string)$id;
        }
    }

    $pairs = [];
    $stored = [];
    $agreeing = [];
    /* Ask for more memory in steps, BEFORE it is needed: running out is a fatal error no catch can turn into a message. */
    $room = static function () use (&$pairs): void {
        $n = count($pairs);
        if ($n % DUPLICATE_SONG_PAIR_STEP === 0 && !phpEnsureMemoryFor(($n + DUPLICATE_SONG_PAIR_STEP) * DUPLICATE_SONG_PAIR_BYTES)) {
            throw new \OverflowException('There are too many possible matches to list in the memory this server allows.');
        }
    };
    $exact = static fn(string $a, string $b): string => $titles[$a] === $titles[$b] ? $titles[$a] : '';

    if ($has('tblSongLinkSuggestions')) {
        /* "Same title" for the answer also counts an article and another title. */
        $known = [];
        foreach ($songs as $id => $row) { $known[$id][ihymns_sim_normalise((string)$row['Title'])] = true; }
        if ($has('tblSongAlternativeTitles')) {
            foreach ($db->query('SELECT `SongId`, `Title` FROM `tblSongAlternativeTitles`')->fetch_all(MYSQLI_NUM) as [$id, $title]) {
                if (isset($known[$id])) { $known[$id][ihymns_sim_normalise((string)$title)] = true; }
            }
        }
        $words  = duplicateSongHasWordsColumn($db) ? 's.WordsMatch' : "'unknown'";
        $signal = $has('tblSongLinkSuggestions', 'Signal') ? 's.`Signal`' : "'fuzzy'";
        /* Read row by row (MYSQLI_USE_RESULT): a buffered copy of a large table counts against the memory limit. */
        $res = $db->query("SELECT s.`SongIdA`, s.`SongIdB`, s.`Score`, {$signal} AS Sig, {$words} AS Words FROM `tblSongLinkSuggestions` s", MYSQLI_USE_RESULT);
        while ($r = $res->fetch_assoc()) {
            $a = (string)$r['SongIdA'];
            $b = (string)$r['SongIdB'];
            $key = duplicateSongPairKey($a, $b);
            if (!isset($songs[$a], $songs[$b]) || isset($dismissed[$key])) { continue; }
            $same = array_diff_key(array_intersect_key($known[$a], $known[$b]), ['' => true]) !== [];
            $score = (float)$r['Score'];
            $kind = ihymns_sim_kind((string)$r['Words'], ((string)$r['Sig'] ?: 'fuzzy') !== 'fuzzy', $same, $score);
            if ($kind === 'none') { continue; }
            $room();
            $pairs[] = ['a' => $a, 'b' => $b, 'score' => $score, 'title' => $exact($a, $b), 'kind' => $kind];
            $stored[$key] = (string)$r['Words'];
            if ($kind === 'agree') { $agreeing[$key] = true; }
        }
        $res->close();
    }

    /* Songs sharing something: "cannot tell" unless a stored answer above says more. */
    $shared = static function (array $ids) use (&$pairs, &$stored, $dismissed, $exact, $room): void {
        $n = count($ids);
        $all = $n <= SONG_MATCH_TITLE_LIMIT;
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < ($all ? $n : min($n, $i + 2)); $j++) {
                $key = duplicateSongPairKey($ids[$i], $ids[$j]);
                if (isset($stored[$key]) || isset($dismissed[$key])) { continue; }
                $room();
                $pairs[] = ['a' => $ids[$i], 'b' => $ids[$j], 'kind' => null, 'title' => $exact($ids[$i], $ids[$j])];
            }
        }
    };
    $by = [];
    foreach ($songs as $id => $row) {
        if ($titles[$id] !== '') { $by['title:' . $titles[$id]][] = (string)$id; }
        foreach (['Isrc', 'Iswc', 'Ccli'] as $code) {
            $v = mb_strtolower(trim((string)($row[$code] ?? '')), 'UTF-8');
            if ($v !== '') { $by[$code . ':' . $v][] = (string)$id; }
        }
    }
    foreach ($by as $ids) { $shared($ids); }
    if ($has('tblSongExternalLinks')) {   /* optional table (#833) */
        $res = $db->query('SELECT GROUP_CONCAT(x.`SongId`) FROM `tblSongExternalLinks` x
                            GROUP BY x.`LinkTypeId`, x.`Url` HAVING COUNT(DISTINCT x.`SongId`) > 1 LIMIT 1000');
        while ($row = $res->fetch_row()) {
            $shared(array_values(array_filter(array_unique(explode(',', (string)$row[0])), static fn(string $id): bool => isset($songs[$id]))));
        }
        $res->close();
    }

    $index = ['ready' => songMatchReady($db), 'built' => 0, 'outdated' => 0, 'titlesTooCommon' => 0];
    if ($index['ready']) {
        $version = SONG_MATCH_RULES_VERSION;
        $st = $db->prepare('SELECT COUNT(*), COALESCE(SUM(`RulesVersion` <> ?), 0) FROM `tblSongMatchState`');
        $st->bind_param('i', $version);
        $st->execute();
        [$built, $old] = $st->get_result()->fetch_row();
        $st->close();
        $limit = SONG_MATCH_TITLE_LIMIT;
        $st = $db->prepare("SELECT COUNT(*) FROM (SELECT `KeyHash` FROM `tblSongMatchKeys` WHERE `KeyType` = 'title' GROUP BY `KeyHash` HAVING COUNT(*) > ?) t");
        $st->bind_param('i', $limit);
        $st->execute();
        $index = ['ready' => true, 'built' => (int)$built, 'outdated' => (int)$old, 'titlesTooCommon' => (int)$st->get_result()->fetch_row()[0]];
        $st->close();
    }

    return ['songs' => $songs, 'groups' => duplicateSongGroups($pairs, array_values($linked), $dismissed),
        'stored' => $stored, 'agreeing' => $agreeing, 'dismissed' => $dismissed, 'groupOf' => $groupOf, 'index' => $index];
}

/**
 * Do the words of this stored pair agree? Asked before a card's Dismiss writes it.
 *
 * ELI5: "these groups are different" must not also throw away a pair that matches.
 */
function duplicateSongStoredPairAgrees(\mysqli $db, string $a, string $b): bool
{
    $has = $db->query("SELECT `COLUMN_NAME` FROM INFORMATION_SCHEMA.COLUMNS WHERE `TABLE_SCHEMA` = DATABASE()
        AND `TABLE_NAME` = 'tblSongLinkSuggestions'")->fetch_all(MYSQLI_NUM);
    $has = array_column($has, 0);
    if (!in_array('WordsMatch', $has, true)) { return false; }
    $signal = in_array('Signal', $has, true) ? '`Signal`' : "'fuzzy'";
    [$a, $b] = explode('|', duplicateSongPairKey($a, $b), 2);
    $st = $db->prepare("SELECT `WordsMatch`, {$signal}, `Score` FROM `tblSongLinkSuggestions` WHERE `SongIdA` = ? AND `SongIdB` = ?");
    $st->bind_param('ss', $a, $b);
    $st->execute();
    $row = $st->get_result()->fetch_row();
    $st->close();
    /* The title never decides `agree`, so it need not be looked up. */
    return $row !== null && ihymns_sim_kind((string)$row[0], ((string)$row[1] ?: 'fuzzy') !== 'fuzzy', false, (float)$row[2]) === 'agree';
}

/**
 * Compare each song on the shown cards with the first copy on its card, and with
 * the first of its own group, reading the words as they are now.
 *
 * @param list<list<list<string>>> $cards The shown cards, already cut to size.
 * @return array<string, array<string, array{cmp:array, empty:bool, firstEmpty:bool}>>
 *         [first song id][song id]
 */
function duplicateSongCompareShown(\mysqli $db, array $cards): array
{
    $ids = [];
    foreach ($cards as $card) { foreach ($card as $block) { array_push($ids, ...$block); } }
    $ids = array_values(array_unique($ids));
    $songs = [];
    $translated = [];
    $translations = $db->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE `TABLE_SCHEMA` = DATABASE()
        AND `TABLE_NAME` = 'tblSongTranslations'")->fetch_row() !== null;
    foreach (array_chunk($ids, SONG_MATCH_BATCH) as $chunk) {
        $songs += songMatchLoad($db, $chunk);
        if (!$translations) { continue; }
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("SELECT `SourceSongId`, `TranslatedSongId` FROM `tblSongTranslations` WHERE `SourceSongId` IN ({$ph})");
        $st->bind_param(str_repeat('s', count($chunk)), ...$chunk);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_NUM) as [$a, $b]) { $translated[duplicateSongPairKey((string)$a, (string)$b)] = true; }
        $st->close();
    }
    $out = [];
    foreach ($cards as $card) {
        $first = $card[0][0];
        foreach ($card as $block) {
            foreach ($block as $id) {
                foreach (array_unique([$first, $block[0]]) as $with) {
                    if ($id === $with || isset($out[$with][$id]) || !isset($songs[$with], $songs[$id])) { continue; }
                    $translation = ['translation' => isset($translated[duplicateSongPairKey($with, $id)])];
                    $out[$with][$id] = ['cmp' => ihymns_sim_compare($songs[$id] + $translation, $songs[$with]),
                        'empty' => $songs[$id]['lines'] === [], 'firstEmpty' => $songs[$with]['lines'] === []];
                }
            }
        }
    }
    return $out;
}

/**
 * iHymns — link cross-book songs sharing a hard id (ISWC/CCLI/ISRC, #1125),
 * in two presses (#2441 step 6). With no `$groups` it lists what could be
 * linked and writes nothing; with the ticked groups' keys it links those.
 *
 * @param list<string>|null $groups null to list.
 * @return array the verdict: `ok`, then `listed`, `groups` and `counts`, or
 *   the counts of what was linked, or `status`, `error` and `reason`.
 */
function duplicateSongAutoLink(\mysqli $db, ?int $createdBy, ?array $groups): array
{
    try {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'auto-link-hard-id-counterparts.php';
        if ($groups === null) {
            return ['ok' => true, 'listed' => true] + autoLinkListHardIdGroups($db);
        }
        return autoLinkHardIdGroups($db, array_values(array_filter($groups, 'is_string')), $createdBy);
    } catch (\Throwable $e) {
        return ['ok' => false, 'status' => 500, 'error' => 'Auto-link failed: ' . $e->getMessage()];
    }
}
