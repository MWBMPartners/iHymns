<?php

declare(strict_types=1);

/**
 * iHymns — Admin: Duplicate & Counterpart Review (#1064 / #1215)
 *
 * The single review surface for "are these the same hymn?" — it absorbed the
 * old /manage/song-link-suggestions page (#807/#808). A curator triages
 * candidate groups that the engine flags, then **Links** them as cross-book
 * counterparts, **Merges** true duplicates, or **Dismisses** false positives.
 *
 * The three lists (#2441, docs/plans/title-and-words-matching-2441.md):
 *   agree  — songs whose words are the same, or partly the same;
 *   check  — cannot tell (same title, words not comparable, and the like);
 *   differ — one exact title, different words: Dismiss only.
 * The pairs and the grouping are duplicateSongListData() and
 * duplicateSongGroups(); this page has no grouping of its own. Only the cards
 * on the shown page have their words read (rule #17), and each song's line is
 * that fresh comparison. A score only orders a list.
 *
 * Actions (POST, CSRF-gated; per-action entitlements):
 *   - merge   (manage_duplicate_songs) — moves what can move to the song
 *     kept and puts the other on the Deleted songs list (#2508). Nothing is
 *     deleted. Same-official-songbook pairs require force=1 (#1218).
 *   - link    (edit_songs) — write tblSongLinks counterpart group (#1219). Never
 *     two songs of one songbook (D-193): the page offers Merge or Dismiss instead.
 *   - unlink  (edit_songs) — remove ONE song from its tblSongLinks group,
 *     cleaning up an orphaned singleton (#1629 — the editor's link CRUD
 *     had no home outside the editor before this; retiring v1 api.php
 *     would have made links append-only without it).
 *   - dismiss (edit_songs) — write tblSongLinkSuggestionsDismissed (#1219).
 *   - rebuild (edit_songs) — re-run the fuzzy suggestion builder (#1219).
 *
 * Gating: page view = edit_songs (curators); merge = manage_duplicate_songs.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'config.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'song_redirects.php';   /* #1343 */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'song_soft_delete.php';   /* #1694 */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'song_external_ids.php';   /* #1749 — merge must MOVE store rows, not let the FK cascade eat them (#1755) */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'duplicate_merge_music.php';   /* D-236 */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'duplicate_song_admin.php'; /* #1969 API-coverage Batch 5 — merge/rebuild/auto_link core, shared with api.php's admin_song_merge/_suggestions_rebuild/_auto_link */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'song_link_admin.php';      /* #2441 — the one link/unlink core, shared with api2.php and api.php */

/* @disabled-visible: admin surface (#1765) — this ENTIRE page (detection,
   link/unlink, dismiss, rebuild, merge) is gated edit_songs / manage_duplicate_songs
   and disabled songbooks stay fully visible/editable in /manage (owner
   decision): a curator must be able to spot, link, or merge duplicates
   inside a book that has been disabled from the public site just as freely
   as any other book. Every raw tblSongs/tblSongbooks read in this file is
   covered by this ONE marker (file-scope unit). */
adminRequireSignedIn();
$currentUser = getCurrentUser();
$role        = $currentUser['role'] ?? null;
/* Page view is curator-level (the suggestions page it absorbed was edit_songs);
   the destructive Merge stays admin-level. */
if (!$currentUser || !userHasEntitlement('edit_songs', $role)) {
    adminDenyEntitlement('edit_songs');
}
$canMerge = userHasEntitlement('manage_duplicate_songs', $role);
$activePage = 'duplicate-songs';

$db   = getDbMysqli();
$csrf = csrfToken();

/* The FK-repoint table lists + the whole merge transaction moved to the
   shared core (#1969 API-coverage Batch 5, rule #22) —
   includes/duplicate_song_admin.php's DUPLICATE_SONG_MERGE_FK_TABLES_SINGLE
   / _PAIR / _SOFT_REFS + duplicateSongMergeExecute(), reused verbatim by
   api.php's admin_song_merge so a native app merges through the SAME code. */

/* ----------------------------------------------------------------------
 * POST dispatcher — JSON in / JSON out.
 * ---------------------------------------------------------------------- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');

    /* Robust same-origin check (not the stale-prone baked token) so a long-open
       duplicates page never sporadically 403s a legit merge/delete (owner report;
       the client now also sends X-Requested-With). A valid token still passes. */
    if (!validateCsrfRequest((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['error' => 'CSRF check failed — please retry.']);
        exit;
    }
    $action = (string)($_POST['action'] ?? '');

    /* D-236, D-238 — what would arrive, and what must be asked, before merging. Changes nothing. */
    if ($action === 'merge_preview') {
        if (!$canMerge) {
            http_response_code(403);
            echo json_encode(['error' => 'Merge requires the manage_duplicate_songs entitlement.']);
            exit;
        }
        try {
            $preview = duplicateMergePreview($db,
                trim((string)($_POST['survivor_id'] ?? '')), trim((string)($_POST['duplicate_id'] ?? '')),
                (int)($currentUser['id'] ?? 0) ?: null);
            if (isset($preview['reason'])) {
                http_response_code($preview['status']);
                echo json_encode(['error' => $preview['error'], 'reason' => $preview['reason']]);
                exit;
            }
            echo activityLogJsonEncode(['success' => true] + $preview);
        } catch (\Throwable $e) {
            error_log('[duplicate merge preview] ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Could not check what this merge would move. Nothing was changed.']);
        }
        exit;
    }

    /* -------- merge (admin only) -------- */
    if ($action === 'merge') {
        if (!$canMerge) {
            http_response_code(403);
            echo json_encode(['error' => 'Merge requires the manage_duplicate_songs entitlement.']);
            exit;
        }
        $survivor  = trim((string)($_POST['survivor_id'] ?? ''));
        $duplicate = trim((string)($_POST['duplicate_id'] ?? ''));
        $force     = (string)($_POST['force'] ?? '') === '1';
        $mergeBy   = (int)($currentUser['id'] ?? 0) ?: null;
        if ($survivor === '' || $duplicate === '' || $survivor === $duplicate) {
            http_response_code(400);
            echo json_encode(['error' => 'Pick at least two songs to merge: the one to keep and at least one other.']);
            exit;
        }

        /* #1969 API-coverage Batch 5 — the entire validate + #1218 guard +
           transaction now lives in the ONE shared core (rule #22),
           reused verbatim by api.php's admin_song_merge. Every status code
           and error string below is byte-identical to what this block
           always returned (rule #35 — status is the contract). */
        /* #2441 step 5 — the second yes for different words; `force` does not stand in for it. */
        $confirmDifferent = ($_POST['confirmDifferent'] ?? '') === '1';
        /* #2508 — accepted and ignored: a merge deletes nothing. Kept for older callers. */
        $confirmWordsLost = ($_POST['confirmWordsLost'] ?? '') === '1';
        /* D-236 — "yes, what is arriving is public domain too", with the keys that were shown.
           Saying so confirms, so it needs the confirm entitlement. */
        $arrivingYes = ($_POST['arrivingPublicDomain'] ?? '') === 'yes'
            ? array_values(array_filter(explode(',', (string)($_POST['arrivingShown'] ?? '')), 'strlen')) : null;
        if ($arrivingYes !== null && !userHasEntitlement('confirm_public_domain', $role)) {
            http_response_code(403);
            echo json_encode(['error' => 'Saying music is public domain needs the confirm_public_domain entitlement. Nothing was changed.']);
            exit;
        }
        $confirmChordsLost = ($_POST['confirmChordsLost'] ?? '') === '1';
        /* D-238 — the questions shown, and those answered yes. Keys have no commas. */
        $keysOf = static fn(string $field): array => array_values(array_filter(explode(',', (string)($_POST[$field] ?? '')), 'strlen'));
        $verdict = duplicateSongMergeExecute($db, $survivor, $duplicate, $force, $mergeBy, $confirmDifferent, $confirmWordsLost, $arrivingYes, $confirmChordsLost,
            $keysOf('detailsShown'), $keysOf('detailsCopy'));
        if (!$verdict['ok']) {
            http_response_code($verdict['status']);
            echo json_encode(['error' => $verdict['error']] + array_intersect_key($verdict, ['reason' => 1, 'lost' => 1, 'chordsLost' => 1, 'arriving' => 1, 'details' => 1]));
            exit;
        }

        if (function_exists('logActivity')) {
            try {
                logActivity('song.merge', 'song', $verdict['survivorId'], [
                    'merged_from' => $verdict['mergedFrom'],
                    'tables'      => $verdict['tables'],
                ]);
            } catch (\Throwable $_e) { /* audit best-effort */ }
        }
        echo activityLogJsonEncode(['success' => true, 'survivorId' => $verdict['survivorId'], 'mergedFrom' => $verdict['mergedFrom']]
            + array_intersect_key($verdict, ['wordsConfirmationRemoved' => 1, 'musicConfirmationRemoved' => 1, 'leftOnRemoved' => 1,
                'detailsCopied' => 1, 'details' => 1]));
        exit;
    }

    /* -------- link (curator) — bulk cross-book counterpart link (#1219) -------- */
    if ($action === 'link') {
        $ids = array_values(array_unique(array_filter(array_map('trim',
            explode(',', (string)($_POST['song_ids'] ?? ''))))));
        if (count($ids) < 2) {
            http_response_code(400);
            echo json_encode(['error' => 'Pick at least two songs to link.']);
            exit;
        }
        try {
            /* Checks, writes and suggestion clean-up are the one core (#2441). */
            $createdBy = (int)($currentUser['id'] ?? 0) ?: null;
            $verdict = songLinkSet($db, $ids, $createdBy);
            if (!$verdict['ok']) {
                http_response_code($verdict['status']);
                /* This page's own wording: its Unlink buttons are how to fix it (#1629). */
                echo json_encode(['error' => $verdict['status'] === 409
                    ? 'These songs are already in different counterpart groups. Click "Unlink" next to one of them below, then Link again.'
                    : $verdict['error']]);
                exit;
            }
            ['groupId' => $groupId, 'added' => $added] = $verdict;

            if (function_exists('logActivity')) {
                try { logActivity('song.link', 'song', (string)$ids[0], ['group' => $groupId, 'members' => $ids, 'added' => $added]); }
                catch (\Throwable $_e) {}
            }
            echo activityLogJsonEncode(['success' => true, 'groupId' => $groupId, 'added' => $added]);
            exit;
        } catch (\Throwable $e) {
            try { $db->rollback(); } catch (\Throwable $_) {}
            http_response_code(500);
            echo json_encode(['error' => 'Link failed: ' . $e->getMessage()]);
            exit;
        }
    }

    /* -------- unlink (curator) — remove ONE song from its existing
       counterpart group (#1629).
       ELI5: takes one song out of its "these are the same hymn" group so
       it's free to join a different group.

       WHY THIS EXISTS: nothing outside the editor could remove a
       tblSongLinks row — the `link` action above refuses to combine two
       songs that are already in DIFFERENT groups with the 409 above, and
       until now the only way to clear that conflict was the editor's
       remove_song_link (v1 api.php:692, editor.js:3176-3459). Retiring v1
       (the v2 editor cutover, #1601) would have made counterpart links
       APPEND-ONLY with no way to fix a bad link short of a DB console —
       so this ports the same delete-then-singleton-cleanup logic here,
       the one place left that needs it. This also resolves #1608: the
       editor's inline suggestions panel can retire only once unlink has
       another home, and this is that home.

       Entitlement: edit_songs — the SAME gate as link/dismiss above (the
       page-level check at the top of this file), deliberately NOT
       manage_duplicate_songs. Unlinking doesn't delete a song or lose
       data (the group row is the only thing removed, and Link can always
       recreate it) — merge is the one irreversible, admin-only action
       here.
       CSRF: validateCsrfRequest() already gated this whole POST
       dispatcher above (line ~98) — same same-origin check (rule #29),
       never a baked $_SESSION token compared with validateCsrf() alone. */
    if ($action === 'unlink') {
        $songId = trim((string)($_POST['song_id'] ?? ''));
        if ($songId === '') {
            http_response_code(400);
            echo json_encode(['error' => 'song_id is required.']);
            exit;
        }
        try {
            /* #1969 API-coverage Batch 5 — the find-then-delete-then-
               singleton-cleanup logic now lives in the ONE shared per-song
               core (includes/song_link_admin.php, songLinkRemove()) — the
               SAME function api.php's new admin_song_unlink action calls
               (rule #22: one remove implementation for this batch's
               scope). That core's own doc-block mirrors — but, per this
               batch's explicit constraints, does not re-point —
               manage/editor/api2.php's identical song_link_remove case. */
            $result = songLinkRemove($db, null, $songId);
            if (!$result['ok']) {
                http_response_code($result['status']);
                echo json_encode(['error' => $result['error']]);
                exit;
            }
            /* `groupId` present only when a row was actually found — matches
               this block's original log gate (no log on an already-gone
               double-click). */
            if (array_key_exists('groupId', $result) && function_exists('logActivity')) {
                try { logActivity('song.unlink', 'song', $songId, ['group' => $result['groupId']]); }
                catch (\Throwable $_e) {}
            }
            echo activityLogJsonEncode(['success' => true, 'deleted' => $result['deleted']]);
            exit;
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Unlink failed: ' . $e->getMessage()]);
            exit;
        }
    }

    /* -------- dismiss (curator) — mark a group reviewed / not-the-same (#1219) -------- */
    if ($action === 'dismiss') {
        /* `blocks` is "A,B|C": songs whose words agree sit together and are NOT
           dismissed against each other; only pairs between blocks are (#2441).
           One block (or plain `song_ids`) dismisses every pair in it. */
        $blocks = [];
        $includeAgreeing = (string)($_POST['include_agreeing'] ?? '') === '1';
        foreach (explode('|', (string)($_POST['blocks'] ?? $_POST['song_ids'] ?? '')) as $part) {
            $block = array_values(array_unique(array_filter(array_map('trim', explode(',', $part)))));
            if ($block !== []) { $blocks[] = $block; }
        }
        $ids = array_values(array_unique(array_merge([], ...$blocks)));
        if (count($ids) < 2) {
            http_response_code(400);
            echo json_encode(['error' => 'Need at least two songs to dismiss as a group.']);
            exit;
        }
        try {
            $by = (int)($currentUser['id'] ?? 0) ?: null;
            $reason = 'reviewed: not the same hymn';
            /* Canonical SongIdA < SongIdB. */
            $insD = $db->prepare(
                'INSERT INTO tblSongLinkSuggestionsDismissed (SongIdA, SongIdB, DismissedBy, Reason)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE DismissedBy = VALUES(DismissedBy),
                                         Reason = VALUES(Reason),
                                         DismissedAt = CURRENT_TIMESTAMP'
            );
            $delS = $db->prepare('DELETE FROM tblSongLinkSuggestions WHERE SongIdA = ? AND SongIdB = ?');
            /* One block: every song stands alone, so every pair is written. */
            $between = count($blocks) >= 2;
            if (!$between) { $blocks = array_chunk($ids, 1); }
            $kept = 0;
            $pairs = [];
            foreach ($blocks as $i => $block) {
                foreach (array_slice($blocks, $i + 1) as $other) {
                    foreach ($block as $a) {
                        foreach ($other as $b) { if ($a !== $b) { $pairs[duplicateSongPairKey($a, $b)] = true; } }
                    }
                }
            }
            foreach (array_keys($pairs) as $key) {
                [$a, $b] = explode('|', (string)$key, 2);
                /* "These groups differ" never throws away a pair whose words agree, unless the card
                   holds nothing else and the curator was told so. */
                if ($between && !$includeAgreeing && duplicateSongStoredPairAgrees($db, $a, $b)) { $kept++; continue; }
                $insD->bind_param('ssis', $a, $b, $by, $reason);
                $insD->execute();
                $delS->bind_param('ss', $a, $b);
                $delS->execute();
            }
            $insD->close();
            $delS->close();
            echo activityLogJsonEncode(['success' => true, 'kept' => $kept]);
            exit;
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Dismiss failed: ' . $e->getMessage()]);
            exit;
        }
    }

    /* -------- rebuild (curator) — re-run the fuzzy suggestion builder (#1219) -------- */
    if ($action === 'rebuild') {
        /* #1969 API-coverage Batch 5 — the ob_start()/require/ob_get_clean()
           dance now lives in the shared core (duplicateSongRebuildSuggestions()),
           reused verbatim by api.php's admin_song_suggestions_rebuild. */
        $verdict = duplicateSongRebuildSuggestions();
        if (!$verdict['ok']) {
            http_response_code($verdict['status']);
            echo json_encode(['error' => $verdict['error']]);
            exit;
        }
        echo activityLogJsonEncode(['success' => true, 'message' => $verdict['message']]);
        exit;
    }

    /* -------- auto_link (admin) — bulk-link cross-book songs sharing a hard id (#1125) --------
       A shared ISWC/CCLI/ISRC across different songbooks is a strong sign of the
       same hymn, but not proof. Without `groups` this only lists the groups; the
       ones the curator ticked are then linked, and a group whose words differ is
       refused (#2441 step 6). Gated on manage_duplicate_songs (a bulk write,
       stricter than the single-cluster `link`). The matching and writing live in
       includes/tools/auto-link-hard-id-counterparts.php. */
    if ($action === 'auto_link') {
        if (!$canMerge) {
            http_response_code(403);
            echo json_encode(['error' => 'Auto-link requires the manage_duplicate_songs entitlement.']);
            exit;
        }
        /* #1969 API-coverage Batch 5 — thin try/catch wrapper now lives in
           the shared core (duplicateSongAutoLink()), reused verbatim by
           api.php's admin_song_auto_link. */
        $createdBy = (int)($currentUser['id'] ?? 0) ?: null;
        /* #2441 step 6 — no `groups` lists; `groups` links what was ticked. */
        $groups = isset($_POST['groups']) ? array_values(array_filter(explode(',', (string)$_POST['groups']))) : null;
        $verdict   = duplicateSongAutoLink($db, $createdBy, $groups);
        if (!$verdict['ok']) {
            http_response_code($verdict['status']);
            echo json_encode(['error' => $verdict['error']] + array_intersect_key($verdict, ['reason' => 1]));
            exit;
        }
        $r = array_diff_key($verdict, ['ok' => 1]);
        if ($groups !== null && function_exists('logActivity')) {
            try { logActivity('song.link.auto', 'song', '', $r); } catch (\Throwable $_e) {}
        }
        echo activityLogJsonEncode(['success' => true] + $r);
        exit;
    }

    http_response_code(400);
    echo json_encode(['error' => 'Unknown action.']);
    exit;
}

/* ----------------------------------------------------------------------
 * GET — one page of one list.
 * ---------------------------------------------------------------------- */

const DUPLICATE_SONG_CARDS_PER_PAGE = 25;
const DUPLICATE_SONG_BLOCKS_PER_CARD = 12;

$lists = [
    'agree'  => ['Words agree', 'Songs whose words are the same, or partly the same.'],
    'check'  => ['Cannot tell', 'The same title or another reason, but the words could not settle it. Songs whose words agree sit together as one group.'],
    'differ' => ['Same title, different words', 'One group for each set of words. These are not counted as duplicates.'],
];
$list = (string)(is_string($_GET['list'] ?? null) ? $_GET['list'] : '');
if (!isset($lists[$list])) { $list = 'agree'; }
$page = (int)(is_string($_GET['page'] ?? null) && ctype_digit($_GET['page']) ? $_GET['page'] : 1);

/* The DB layer runs mysqli under MYSQLI_REPORT_STRICT, so a missing table THROWS.
   The reads probe each optional table, and this catch turns anything else into a
   card that says what to do, never a blank page (#1228). */
$detectError = null;
$data = ['songs' => [], 'groups' => ['agree' => [], 'check' => [], 'differ' => []], 'stored' => [], 'agreeing' => [], 'dismissed' => [], 'groupOf' => [],
    'index' => ['ready' => true, 'built' => 1, 'outdated' => 0, 'titlesTooCommon' => 0]];
$shown = [];
$compared = [];
$lyricsCount = [];
$pageCount = 1;
/* A card with many groups is shown a part at a time: ?card=<its first song>&part=N. */
$partCard = (string)(is_string($_GET['card'] ?? null) ? $_GET['card'] : '');
$partAsked = (int)(is_string($_GET['part'] ?? null) && ctype_digit($_GET['part']) ? $_GET['part'] : 1);
$tooLarge = false;
try {
    $data = duplicateSongListData($db);
    $pageCount = max(1, (int)ceil(count($data['groups'][$list]) / DUPLICATE_SONG_CARDS_PER_PAGE));
    if ($page < 1 || $page > $pageCount) { $page = 1; }
    foreach (array_slice($data['groups'][$list], ($page - 1) * DUPLICATE_SONG_CARDS_PER_PAGE, DUPLICATE_SONG_CARDS_PER_PAGE) as $card) {
        /* Every part starts with the card's first group, so each is compared (and can be
           dismissed) against the same copy and every group is reachable. */
        $parts = count($card) <= DUPLICATE_SONG_BLOCKS_PER_CARD ? 1 : (int)ceil((count($card) - 1) / (DUPLICATE_SONG_BLOCKS_PER_CARD - 1));
        $id = $card[0][0];
        $part = ($partCard === $id && $partAsked >= 1 && $partAsked <= $parts) ? $partAsked : 1;
        $blocks = $parts === 1 ? $card : array_merge([$card[0]],
            array_slice($card, 1 + ($part - 1) * (DUPLICATE_SONG_BLOCKS_PER_CARD - 1), DUPLICATE_SONG_BLOCKS_PER_CARD - 1));
        $shown[] = ['blocks' => $blocks, 'id' => $id, 'part' => $part, 'parts' => $parts, 'groups' => count($card)];
    }
    $cards = array_column($shown, 'blocks');
    $compared = duplicateSongCompareShown($db, $cards);
    $ids = [];
    foreach ($cards as $card) { foreach ($card as $block) { array_push($ids, ...$block); } }
    foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        /* @lyrics-version-exempt: (#2076) a raw count of every tblLyrics row, an
           admin "how many versions exist" signal, not a pick of the current one. */
        $stmt = $db->prepare("SELECT SongId, COUNT(*) FROM tblLyrics WHERE SongId IN ({$ph}) GROUP BY SongId");
        $stmt->bind_param(str_repeat('s', count($chunk)), ...$chunk);
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as [$sid, $n]) { $lyricsCount[(string)$sid] = (int)$n; }
        $stmt->close();
    }
} catch (\Throwable $e) {
    $tooLarge = $e instanceof \OverflowException;
    $detectError = $e->getMessage();
    $shown = [];
    error_log('[duplicate-songs] detection failed: ' . $e->getMessage());
}
$songs = $data['songs'];
$index = $data['index'];

/* ---- Render helpers ---- */
$songLabel = static function (array $s): string {
    $num = ($s['Number'] !== null && $s['Number'] !== '') ? (' #' . (int)$s['Number']) : '';
    return htmlspecialchars((string)$s['SongId'] . ' · ' . (string)$s['Title']
        . ' [' . (string)$s['SongbookAbbr'] . $num . ']', ENT_QUOTES);
};

require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Find Duplicates — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
</head>
<body>
<?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

<div class="container-fluid py-4">
    <div class="mb-3 d-flex flex-wrap justify-content-between align-items-start gap-2">
        <div>
            <h1 class="h3 mb-1"><i aria-hidden="true" class="bi bi-git-compare me-2"></i>Find Duplicates</h1>
            <p class="text-secondary small mb-0" style="max-width:60rem;">
                Songs that might be the same hymn. A shared title alone is not enough: the words are
                compared. <strong>Link</strong> the same hymn in different songbooks;
                <strong>Merge</strong> two records that are truly the same into one (nothing is
                deleted: the other goes to Deleted songs); <strong>Dismiss</strong> songs that are not a match.
                No song is ticked for you: tick <strong>Pick</strong> beside each song you mean to Link or
                Merge (at least two, including the one you keep when merging).
            </p>
            <?php if ($canMerge): ?>
            <div class="form-check small mt-2">
                <input class="form-check-input dup-copy-unsure" type="checkbox" id="dup-copy-unsure" autocomplete="off">
                <label class="form-check-label" for="dup-copy-unsure">Copy unsure details without asking, for merges until I leave this page</label>
            </div>
            <?php endif; ?>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-sm btn-outline-primary" href="/manage/linked-songs">
                <i aria-hidden="true" class="bi bi-link me-1"></i>Linked songs: compare details
            </a>
            <?php if ($canMerge): ?>
            <button type="button" class="btn btn-sm btn-outline-success dup-autolink-btn"
                    title="List cross-book songs that share an exact ISWC / CCLI / ISRC code, then link the groups you tick. Respects dismissals and existing links; never merges.">
                <i aria-hidden="true" class="bi bi-magic me-1"></i>Auto-link by shared ID
            </button>
            <?php endif; ?>
            <button type="button" class="btn btn-sm btn-outline-primary dup-rebuild-btn"
                    title="Re-run the fuzzy similarity engine across the whole catalogue">
                <i aria-hidden="true" class="bi bi-arrow-clockwise me-1"></i>Rebuild suggestions
            </button>
        </div>
    </div>

    <?php if ($canMerge): ?><div class="dup-autolink-panel mb-3" hidden></div><?php endif; ?>

    <?php if ($tooLarge): ?>
        <div class="alert alert-danger" role="alert"><?= htmlspecialchars((string)$detectError, ENT_QUOTES) ?> Ask whoever runs the server to raise PHP's memory limit.</div>
    <?php elseif ($detectError !== null): ?>
        <div class="alert alert-danger" role="alert">
            <i aria-hidden="true" class="bi bi-exclamation-octagon me-1"></i>
            <strong>Duplicate detection couldn't run.</strong>
            This usually means a database migration for this feature hasn't been applied on this
            environment yet. Open <a href="/manage/setup-database" class="alert-link">Setup&nbsp;Database</a>,
            apply any pending migrations, then reload this page.
            <div class="small text-muted mt-2">Detail: <code><?= htmlspecialchars($detectError, ENT_QUOTES) ?></code></div>
        </div>
    <?php else: ?>
        <?php if (!$index['ready']): ?>
            <div class="alert alert-warning" role="status">The words of songs are not being compared yet. Run the "Linked song details" card on <a href="/manage/setup-database" class="alert-link">Setup Database</a>, then press <strong>Rebuild suggestions</strong>.</div>
        <?php elseif ($index['built'] === 0): ?>
            <div class="alert alert-warning" role="status">The match index has not been built yet. Press <strong>Rebuild suggestions</strong>.</div>
        <?php elseif ($index['outdated'] > 0): ?>
            <div class="alert alert-warning" role="status">The match index is from older matching rules. Press <strong>Rebuild suggestions</strong>.</div>
        <?php endif; ?>
        <?php if ($index['titlesTooCommon'] > 0): ?>
            <div class="alert alert-info" role="status"><?= (int)$index['titlesTooCommon'] ?> title(s) are shared by more than <?= SONG_MATCH_TITLE_LIMIT ?> songs, too many to compare by title.</div>
        <?php endif; ?>

        <nav aria-label="Lists of possible duplicates">
            <ul class="nav nav-tabs mb-2">
            <?php foreach ($lists as $key => [$name]): ?>
                <li class="nav-item"><a class="nav-link<?= $key === $list ? ' active' : '' ?>"<?= $key === $list ? ' aria-current="page"' : '' ?> href="?list=<?= $key ?>"><?= htmlspecialchars($name, ENT_QUOTES) ?> (<?= count($data['groups'][$key]) ?>)</a></li>
            <?php endforeach; ?>
            </ul>
        </nav>
        <h2 class="h5"><?= htmlspecialchars($lists[$list][0], ENT_QUOTES) ?></h2>
        <p class="text-secondary small"><?= htmlspecialchars($lists[$list][1], ENT_QUOTES) ?></p>
        <?php if ($shown === []): ?>
            <div class="alert alert-success" role="status"><i aria-hidden="true" class="bi bi-check-circle me-1"></i>Nothing in this list.</div>
        <?php endif; ?>
    <?php endif; ?>

    <?php
    $actions = $list !== 'differ';
    foreach ($shown as $card) {
        $blocks = $card['blocks'];
        $first = $blocks[0][0];
        $members = array_merge(...$blocks);
        /* Two songs of one published songbook: merging needs the kept id typed (#1218). */
        $books = [];
        foreach ($members as $sid) {
            if ((int)$songs[$sid]['IsOfficial'] === 1) { $books[] = (string)$songs[$sid]['SongbookAbbr']; }
        }
        $guarded = count($books) !== count(array_unique($books));
    /* Counterparts are in different songbooks (D-193): nothing to link when the card holds one book only. */
    $linkable = count(array_unique(array_map(static fn(string $sid): string => (string)$songs[$sid]['SongbookAbbr'], $members))) > 1;
    /* Is every pair this card's Dismiss would separate one whose words agree? Then the button says so. */
    $open = 0;
    $openAgreeing = 0;
    foreach ($blocks as $i => $block) {
        foreach (array_slice($blocks, $i + 1) as $other) {
            foreach ($block as $a) {
                foreach ($other as $b) {
                    $key = duplicateSongPairKey($a, $b);
                    if (isset($data['dismissed'][$key])) { continue; }
                    $open++;
                    $openAgreeing += isset($data['agreeing'][$key]) ? 1 : 0;
                }
            }
        }
    }

        echo '<div class="card mb-2 dup-cluster" data-list="' . $list . '"><div class="card-body py-2">';
        echo '<h3 class="h6 mb-2">' . htmlspecialchars((string)$songs[$first]['Title'], ENT_QUOTES) . '</h3>';
        if ($guarded) {
            echo '<p class="text-warning-emphasis small mb-2"><i aria-hidden="true" class="bi bi-exclamation-triangle me-1"></i>'
               . 'Some of these are in the same published songbook. A hymnal rarely lists one hymn twice, so look carefully before merging.</p>';
        }
        echo '<form class="dup-form" data-blocks="' . htmlspecialchars(implode('|', array_map(static fn(array $b): string => implode(',', $b), $blocks)), ENT_QUOTES) . '"'
       . ($open > 0 && $open === $openAgreeing ? ' data-only-agreeing="1"' : '') . '>';
        echo '<table class="table table-sm mb-2 admin-table-responsive"><thead><tr>';
        if ($actions && $canMerge) { echo '<th scope="col" title="Survivor (the song to keep on merge)">Keep</th>'; }
        if ($actions) { echo '<th scope="col" title="Include in the action">Pick</th>'; }
        echo '<th scope="col" data-col-priority="primary">Song</th>';
        echo '<th scope="col" data-col-priority="secondary">Verified</th>';
        echo '<th scope="col" data-col-priority="tertiary">Lyrics</th>';
        echo '<th scope="col" data-col-priority="secondary">Codes</th>';
        echo '</tr></thead>';

        foreach ($blocks as $n => $block) {
            echo '<tbody>';
            if (count($blocks) > 1) {
                /* Say the words agree only when every pair was known to and they still do (a
                   group of already linked songs was put together by a person, not by its words). */
                $note = '';
                if (count($block) > 1) {
                    $proven = true;
                    foreach ($block as $i => $a) {
                        foreach (array_slice($block, $i + 1) as $b) { $proven = $proven && isset($data['agreeing'][duplicateSongPairKey($a, $b)]); }
                        if ($i > 0) { $proven = $proven && in_array($compared[$block[0]][$a]['cmp']['words'] ?? '', ['same', 'altered'], true); }
                    }
                    $linkedAll = !in_array(0, array_map(static fn(string $sid): int => $data['groupOf'][$sid] ?? 0, $block), true);
                    $note = $proven ? ': the words of these ' . count($block) . ' agree' : ($linkedAll ? ': already linked' : '');
                }
                echo '<tr><th scope="rowgroup" colspan="' . (4 + ($actions ? ($canMerge ? 2 : 1) : 0)) . '" class="small text-secondary">Group '
                   . ($n + 1) . $note . '</th></tr>';
            }
            foreach ($block as $sid) {
                $s = $songs[$sid];
                $abbr = (string)$s['SongbookAbbr'];
                $official = (int)$s['IsOfficial'] === 1;
                /* #1150/#1151 — a column heading is not an accessible name, so each
                   control says which song it is (WCAG 4.1.2). */
                $ariaSongLabel = $songLabel($s);
                echo '<tr data-song="' . htmlspecialchars($sid, ENT_QUOTES) . '">';
                if ($actions && $canMerge) {
                    echo '<td><input type="radio" name="survivor" value="' . htmlspecialchars($sid, ENT_QUOTES) . '"' . ($sid === $first ? ' checked' : '') . ' aria-label="Keep ' . $ariaSongLabel . ' as the survivor"></td>';
                }
                /* No box arrives ticked: the curator ticks what they mean to Link or Merge. */
                if ($actions) {
                    echo '<td><input type="checkbox" class="dup-pick" value="' . htmlspecialchars($sid, ENT_QUOTES) . '" data-book="' . htmlspecialchars($abbr, ENT_QUOTES) . '" data-official="' . ($official ? '1' : '0') . '" aria-label="Include ' . $ariaSongLabel . ' in this action"></td>';
                }
                echo '<td data-col-priority="primary"><a href="/manage/editor/?song=' . urlencode($sid) . '" target="_blank" rel="noopener">' . $songLabel($s) . '</a>';
                /* #1629 — already linked: offer Unlink here, since that membership
                   is what makes Link refuse to combine two groups. */
                $existingGroup = $data['groupOf'][$sid] ?? 0;
                if ($existingGroup > 0) {
                    echo ' <span class="badge bg-info-subtle text-info-emphasis" title="Already linked as a counterpart, group #' . $existingGroup . '">linked</span>'
                       . ' <button type="button" class="btn btn-sm btn-outline-secondary dup-unlink-btn py-0 px-1" '
                       . 'data-song-id="' . htmlspecialchars($sid, ENT_QUOTES) . '" '
                       . 'title="Remove this song from counterpart group #' . $existingGroup . ' so it can join a different one">'
                       . '<i aria-hidden="true" class="bi bi-x-circle"></i> Unlink</button>';
                }
                if ($sid === $first) {
                    $line = 'First copy on this card; the others are compared with it.';
                } elseif (!isset($compared[$first][$sid])) {
                    $line = '';
                } else {
                    $c = $compared[$first][$sid];
                    $line = duplicateSongLabel($c['cmp'], $c['empty'], $c['firstEmpty'], $abbr === (string)$songs[$first]['SongbookAbbr']);
                    $was = $data['stored'][duplicateSongPairKey($first, $sid)] ?? '';
                    if ($was !== '' && $index['ready'] && $was !== $c['cmp']['words']) { $line .= ' Words changed since the last rebuild.'; }
                }
                echo '<div class="small dup-why">' . preg_replace('/different words/i', '<strong>$0</strong>', htmlspecialchars($line, ENT_QUOTES)) . '</div>';
                echo '</td>';
                echo '<td data-col-priority="secondary">' . ((int)$s['Verified'] === 1 ? '<span class="badge bg-success">verified</span>' : '<span class="badge bg-warning text-dark">unverified</span>') . '</td>';
                echo '<td data-col-priority="tertiary">' . (int)($lyricsCount[$sid] ?? 0) . '</td>';
                $codes = array_filter([
                    trim((string)($s['Iswc'] ?? '')) !== '' ? 'ISWC' : '',
                    trim((string)($s['Ccli'] ?? '')) !== '' ? 'CCLI' : '',
                    trim((string)($s['Isrc'] ?? '')) !== '' ? 'ISRC' : '',
                ]);
                echo '<td data-col-priority="secondary"><span class="small text-secondary">' . htmlspecialchars(implode(' ', $codes), ENT_QUOTES) . '</span></td>';
                echo '</tr>';
            }
            echo '</tbody>';
        }
        echo '</table>';
        if ($card['parts'] > 1) {
            $to = static fn(int $p): string => '?list=' . $list . '&amp;page=' . $page . '&amp;card=' . urlencode($card['id']) . '&amp;part=' . $p;
            echo '<p class="small text-secondary">This card has ' . (int)$card['groups'] . ' groups, shown in ' . (int)$card['parts']
               . ' parts; Group 1 is on each. Dismiss covers only the songs shown. Part ' . (int)$card['part'] . ' of ' . (int)$card['parts'] . '.'
               . ($card['part'] > 1 ? ' <a href="' . $to($card['part'] - 1) . '">Previous groups</a>' : '')
               . ($card['part'] < $card['parts'] ? ' <a href="' . $to($card['part'] + 1) . '">Next groups</a>' : '') . '</p>';
        }

        echo '<div class="d-flex flex-wrap gap-2 align-items-center">';
        if ($actions) {
            if ($linkable) {
                echo '<button type="button" class="btn btn-sm btn-outline-success dup-link-btn" title="Link the ticked songs as counterparts">'
                   . '<i aria-hidden="true" class="bi bi-link-45deg me-1"></i>Link picked as counterparts</button>';
            }
            echo '<span class="small text-secondary dup-onebook-note" role="status"' . ($linkable ? ' hidden' : '') . '>'
               . 'Songs in the same songbook cannot be linked as counterparts: Merge them if they are one song, or Dismiss.</span>';
            if ($canMerge && $guarded) {
                /* Type the kept song id to arm the button; the request then
                   carries force=1 to clear the server block (#1218). */
                echo '<span class="small text-secondary">If these really are one hymn, type the kept song-id to enable merge:</span>';
                echo '<input type="text" class="form-control form-control-sm dup-confirm-input" style="max-width:11rem" '
                   . 'placeholder="e.g. ' . htmlspecialchars($first, ENT_QUOTES) . '" autocomplete="off" spellcheck="false" aria-label="Type the kept song id to confirm merge">';
                echo '<button type="button" class="btn btn-sm btn-outline-danger dup-merge-btn" data-force="1" disabled>'
                   . '<i aria-hidden="true" class="bi bi-union me-1"></i>Merge picked into kept</button>';
            } elseif ($canMerge) {
                echo '<button type="button" class="btn btn-sm btn-outline-danger dup-merge-btn">'
                   . '<i aria-hidden="true" class="bi bi-union me-1"></i>Merge picked into kept</button>';
            }
        }
        echo '<button type="button" class="btn btn-sm btn-outline-secondary dup-dismiss-btn ms-auto" '
           . 'title="Mark as reviewed: not the same hymn">'
           . '<i aria-hidden="true" class="bi bi-x-lg me-1"></i>Dismiss</button>';
        echo '</div></form></div></div>';
    }
    ?>
    <?php if ($pageCount > 1): ?>
        <nav aria-label="Pages" class="d-flex gap-3 align-items-center mt-3">
            <?php if ($page > 1): ?><a href="?list=<?= $list ?>&amp;page=<?= $page - 1 ?>">Previous page</a><?php endif; ?>
            <span aria-current="page">Page <?= $page ?> of <?= $pageCount ?></span>
            <?php if ($page < $pageCount): ?><a href="?list=<?= $list ?>&amp;page=<?= $page + 1 ?>">Next page</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</div>

<script>
(function () {
    'use strict';
    var CSRF = <?= json_encode($csrf) ?>;
    var CAN_CONFIRM = <?= json_encode(userHasEntitlement('confirm_public_domain', $role)) ?>;
    function toast(msg, ok) { window.iHymnsToast.show(msg, ok ? 'success' : 'error'); }

    /* Counterparts are in different songbooks (D-193): true when two ticked songs share one. */
    function sharesABook(form) {
        var books = Array.prototype.map.call(form.querySelectorAll('.dup-pick:checked'), function (c) { return c.dataset.book; });
        return books.some(function (b, i) { return books.indexOf(b) !== i; });
    }
    var oneBookMessage = 'Two of the ticked songs are in the same songbook, so they cannot be linked. Merge them if they are one song, or Dismiss.';

    /* For such picks only Merge and Dismiss are offered. */
    document.querySelectorAll('.dup-form').forEach(function (form) {
        var link = form.querySelector('.dup-link-btn');
        var note = form.querySelector('.dup-onebook-note');
        if (!link || !note) { return; }
        form.addEventListener('change', function () {
            var same = sharesABook(form);
            link.hidden = same;
            note.hidden = !same;
        });
    });

    /* Merge: keep the survivor (radio), merge every PICKED other member into it.
       §2 buttons carry data-force="1" to clear the same-official-songbook guard. */
    document.querySelectorAll('.dup-merge-btn').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            var form = btn.closest('.dup-form');
            var force = btn.dataset.force === '1';
            var keep = form.querySelector('input[name="survivor"]:checked');
            if (!keep) { toast('Choose which song to keep.', false); return; }
            var survivor = keep.value;
            var picked = Array.prototype.map.call(form.querySelectorAll('.dup-pick:checked'), function (c) { return c.value; });
            if (picked.length < 2) { toast('Pick at least two songs to merge: tick the song you are keeping and each one to merge into it.', false); return; }
            /* Nothing is ticked for the curator, so the pre-selected Keep song may not be one they chose. */
            if (picked.indexOf(survivor) === -1) { toast('Tick the song you are keeping as well, or choose Keep on one of the ticked songs.', false); return; }
            var dups = picked.filter(function (id) { return id !== survivor; });
            if (!(await window.iHymnsConfirm.confirm({ body: 'Merge ' + dups.length + ' song(s) into ' + survivor + '? What can move goes to the song you keep. The other song(s) go to Deleted songs, where you can restore them; nothing is deleted. Anything that does not move stays on them.', confirmLabel: 'Merge' }))) { return; }
            btn.disabled = true;
            function nameOf(id) {
                var row = Array.prototype.find.call(form.querySelectorAll('tr[data-song]'), function (r) { return r.dataset.song === id; });
                var a = row ? row.querySelector('a') : null;
                if (!a) { return id; }
                var text = a.textContent.trim();
                return text.indexOf('(' + id + ')') === -1 && text.indexOf(id + ' ') !== 0 ? text + ' (' + id + ')' : text;
            }
            function send(params) {
                return fetch('/manage/duplicate-songs', { method: 'POST', body: new URLSearchParams(params), credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            }
            /* D-236 — the person's answer about arriving files and chords: null = not asked,
               { yes: false }, or { yes: true, keys: what they were shown }. */
            /* `theirs`: the removed copy's music was confirmed too. */
            async function askArriving(dup, items, theirs) {
                var choices = [{ id: 'no', label: 'No, or not sure', primary: true }, { id: 'stay', label: 'Do not merge' }];
                if (CAN_CONFIRM) { choices.unshift({ id: 'yes', label: 'Yes, these too' }); }
                var choice = await window.iHymnsConfirm.choose({
                    title: 'Are these out of copyright too?',
                    body: 'The music of ' + nameOf(survivor) + ' is confirmed as out of copyright, so anyone can get it. '
                        + (theirs ? 'The music of ' + nameOf(dup) + ' was confirmed as out of copyright too. ' : '')
                        + 'Merging ' + nameOf(dup) + ' moves these onto it:\n\n'
                        + items.map(function (a) { return a.label; }).join('\n')
                        + '\n\nIf you answer no, they still move, but the music confirmation is removed until someone confirms it again.',
                    choices: choices
                });
                if (choice === 'stay') { return false; }
                return choice === 'yes' ? { yes: true, keys: items.map(function (a) { return a.key; }) } : { yes: false };
            }
            async function preview(dup) {
                var r = await send({ action: 'merge_preview', survivor_id: survivor, duplicate_id: dup, csrf_token: CSRF });
                var j = await r.json();
                if (!r.ok || !j.success) { throw new Error(j.error || 'Merge failed'); }
                return j;
            }
            /* D-238 — the chords arrive only if their own question was answered yes. */
            async function arrivingFor(dup, j, details) {
                theirMusic = !!j.removedMusicConfirmed;
                var items = j.arriving.filter(function (a) { return !a.detail || details.copy.indexOf(a.detail) !== -1; });
                return items.length ? askArriving(dup, items, theirMusic) : null;
            }
            var theirMusic = false;

            /* D-238, D-239 — the details nobody can be sure belong on the kept song. An answer is
               { shown: question keys, copy: those to copy }; false means "do not merge". */
            var quick = document.querySelector('.dup-copy-unsure');
            function keysOf(list) { return list.map(function (q) { return q.key; }); }
            function listed(questions, stays) {
                var text = questions.map(function (q) { return '• ' + q.label + (q.why ? ' (' + q.why + ')' : ''); }).join('\n');
                return stays.length ? text + '\nStays on the removed copy either way:\n' + stays.map(function (x) { return x.label; }).join('\n') : text;
            }
            /* Two songs offering one detail: the first merged fills it, the next keeps its own.
                   Alternative titles are added to, so both are used. */
            function shared(found) {
                var seen = {};
                return dups.some(function (id) {
                    return found[id] && found[id].details.ask.some(function (q) {
                        if (q.kind === 'field_altTitles') { return false; }
                        if (seen[q.kind] && seen[q.kind] !== id) { return true; }
                        seen[q.kind] = id;
                        return false;
                    });
                });
            }
            var onlyFirst = '';
            /* A question asked again replaces the earlier answers of its kind. The others are
               still sent, so a "no" is not forgotten when its question has gone. */
            function keepEarlier(before, now) {
                var kind = function (k) { return k.split(':')[0]; };
                var kinds = now.shown.map(kind);
                var older = before.shown.filter(function (k) { return kinds.indexOf(kind(k)) === -1; });
                return { shown: now.shown.concat(older),
                    copy: now.copy.concat(before.copy.filter(function (k) { return older.indexOf(k) !== -1; })) };
            }
            async function askOne(dup, details) {
                var choice = await window.iHymnsConfirm.choose({
                    title: 'Copy these details from ' + nameOf(dup) + '?',
                    body: 'It is not certain they belong on ' + nameOf(survivor) + '.\n\n' + listed(details.ask, details.stay)
                        + '\n\nWhat is not copied stays on ' + nameOf(dup) + ', in Deleted songs.' + onlyFirst,
                    choices: [{ id: 'all', label: 'Copy these' }, { id: 'none', label: 'Do not copy', primary: true }, { id: 'stay', label: 'Do not merge this one' }]
                });
                if (choice === 'stay') { return false; }
                return { shown: keysOf(details.ask), copy: choice === 'all' ? keysOf(details.ask) : [] };
            }
            /* One dialog for the whole run. Returns { song id: answer or false }. */
            async function askRun(found) {
                var answers = {};
                var asking = dups.filter(function (id) { return found[id].details.ask.length; });
                dups.forEach(function (id) { answers[id] = { shown: keysOf(found[id].details.ask), copy: [] }; });
                if (!asking.length) { return answers; }
                onlyFirst = shared(found) ? '\n\nWhere two of these songs offer the same detail, only the first one\'s is used.' : '';
                var choice = 'all';
                if (!quick || !quick.checked) {
                    var choices = [{ id: 'all', label: 'Copy all' }];
                    if (asking.length > 1) { choices.push({ id: 'each', label: 'Decide song by song' }); }
                    choices.push({ id: 'none', label: 'Copy none', primary: true }, { id: 'stay', label: 'Do not merge' });
                    choice = await window.iHymnsConfirm.choose({
                        title: 'Copy these details too?',
                        body: 'It is not certain these belong on ' + nameOf(survivor) + '.\n\n'
                            + asking.map(function (id) { return nameOf(id) + ':\n' + listed(found[id].details.ask, found[id].details.stay); }).join('\n\n')
                            + '\n\nWhat is not copied stays on the removed copy, in Deleted songs.' + onlyFirst,
                        choices: choices
                    });
                }
                if (choice === 'stay') { return false; }
                for (var i = 0; i < asking.length; i++) {
                    var id = asking[i];
                    if (choice === 'all') { answers[id].copy = answers[id].shown; }
                    if (choice === 'each') { answers[id] = await askOne(id, found[id].details); }
                }
                return answers;
            }
            function mergeOne(dup, confirmDifferent, answer, details) {
                var params = { action: 'merge', survivor_id: survivor, duplicate_id: dup, csrf_token: CSRF };
                if (answer && answer.yes) { params.arrivingPublicDomain = 'yes'; params.arrivingShown = answer.keys.join(','); }
                if (details.shown.length) { params.detailsShown = details.shown.join(','); params.detailsCopy = details.copy.join(','); }
                if (force) { params.force = '1'; }
                if (confirmDifferent) { params.confirmDifferent = '1'; }
                return send(params)
                    .then(function (r) { return r.json().then(function (j) { return { ok: r.ok && !!j.success, reason: j.reason, error: j.error, details: j.details, lost: j.lost || [], chordsLost: j.chordsLost || [], stayed: j.leftOnRemoved || [], copied: j.detailsCopied || [], arriving: j.arriving || [], unconfirmed: !!j.wordsConfirmationRemoved, musicUnconfirmed: !!j.musicConfirmationRemoved }; }); });
            }
            var merged = 0, left = 0, unconfirmed = false, wordsGone = false, musicGone = false, stayed = [], copied = [];
            /* #2508 — what did not move is still on the removed copy. It stays on the page. */
            function sayStayed(before) {
                var note = document.createElement('div');
                note.className = 'alert alert-info';
                note.setAttribute('role', 'status');
                note.style.whiteSpace = 'pre-line';
                note.textContent = [
                    copied.length ? 'Also copied to ' + survivor + ':\n' + copied.join('\n') : '',
                    stayed.length ? 'These did not move to ' + survivor + '. They are still on the removed copy, in Deleted songs:\n' + stayed.join('\n') : ''
                ].filter(Boolean).join('\n\n');
                before.parentNode.insertBefore(note, before);
            }
            /* #2508 — stays on the page: a toast or a reload would take it away. */
            function sayUnconfirmed(before) {
                var note = document.createElement('div');
                note.className = 'alert alert-warning';
                note.setAttribute('role', 'alert');
                note.textContent = [
                    wordsGone ? 'The words of ' + survivor + ' are no longer confirmed as public domain, because words nobody had confirmed were merged into it. Confirm them again if they are public domain.' : '',
                    musicGone ? 'The music of ' + survivor + ' is no longer confirmed as public domain, because files or chords nobody had confirmed were merged into it. Confirm it again if they are public domain.' : ''
                ].filter(Boolean).join(' ');
                before.parentNode.insertBefore(note, before);
                return note;
            }
            try {
                /* Every ticked song is looked at first, so the questions come in one go. */
                var found = {};
                for (var p = 0; p < dups.length; p++) {
                    var seen = await preview(dups[p]);
                    seen.details = seen.details || { ask: [], stay: [] };
                    found[dups[p]] = seen;
                }
                var answers = await askRun(found);
                if (answers === false) { btn.disabled = false; return; }
                for (var i = 0; i < dups.length; i++) {
                    var details = answers[dups[i]];
                    if (details === false) { left++; continue; }
                    /* Once a song has been merged, what is arriving is looked at again. */
                    var answer = await arrivingFor(dups[i], merged ? await preview(dups[i]) : found[dups[i]], details);
                    if (answer === false) { left++; continue; }
                    var res = await mergeOne(dups[i], false, answer, details);
                    /* Different words: ask once more, naming both songs (#2441). */
                    var yesDifferent = false, declined = false, askedAgain = 0;
                    while (!res.ok && (res.reason === 'arriving_changed' || (res.reason === 'words_differ' && !yesDifferent)
                        || (res.reason === 'details_ask' && askedAgain < 3))) {
                        /* D-236 — more arrived after they answered: ask again with the new list. */
                        if (res.reason === 'arriving_changed') {
                            answer = await askArriving(dups[i], res.arriving, theirMusic);
                            if (answer === false) { declined = true; break; }
                            res = await mergeOne(dups[i], yesDifferent, answer, details);
                            continue;
                        }
                        /* D-238 — a question changed since it was asked: ask again for this song only. */
                        if (res.reason === 'details_ask') {
                            askedAgain++;
                            var again = quick && quick.checked
                                ? { shown: keysOf(res.details.ask), copy: keysOf(res.details.ask) }
                                : await askOne(dups[i], res.details);
                            if (again === false) { declined = true; break; }
                            details = keepEarlier(details, again);
                            answer = await arrivingFor(dups[i], await preview(dups[i]), details);
                            if (answer === false) { declined = true; break; }
                            res = await mergeOne(dups[i], yesDifferent, answer, details);
                            continue;
                        }
                        var ask = 'The words of ' + nameOf(dups[i]) + ' and ' + nameOf(survivor) + ' are different. '
                            + 'Merging moves ' + nameOf(dups[i]) + ' to Deleted songs, and its words stay with it.';
                        var staying = res.lost.concat(res.chordsLost);
                        if (staying.length) { ask += '\n\nThese stay only on ' + nameOf(dups[i]) + ':\n' + staying.join('\n'); }
                        if (!(await window.iHymnsConfirm.confirm({ body: ask + '\n\nMerge them anyway?', confirmLabel: 'Merge anyway' }))) { declined = true; break; }
                        yesDifferent = true;
                        res = await mergeOne(dups[i], true, answer, details);
                    }
                    if (declined) { left++; continue; }
                    if (!res.ok) { throw new Error(res.error || 'Merge failed'); }
                    merged++;
                    stayed = stayed.concat(res.stayed);
                    copied = copied.concat(res.copied);
                    if (res.unconfirmed) { unconfirmed = true; wordsGone = true; }
                    if (res.musicUnconfirmed) { unconfirmed = true; musicGone = true; }
                }
            } catch (e) {
                btn.disabled = false;
                if (unconfirmed) { sayUnconfirmed(btn.closest('.dup-cluster') || form); }
                if (stayed.length || copied.length) { sayStayed(btn.closest('.dup-cluster') || form); }
                toast(e.message || 'Merge failed.', false);
                return;
            }
            if (!left) {
                toast('Merged into ' + survivor + '.', true);
                var card = btn.closest('.dup-cluster');
                if (unconfirmed) { sayUnconfirmed(card || form); }
                if (stayed.length || copied.length) { sayStayed(card || form); }
                if (card) { card.remove(); }
                return;
            }
            if (!merged) { btn.disabled = false; return; }
            if (unconfirmed || stayed.length || copied.length) {
                var here = btn.closest('.dup-cluster') || form;
                if (stayed.length || copied.length) { sayStayed(here); }
                var note;
                if (unconfirmed) {
                    note = sayUnconfirmed(here);
                } else {
                    note = document.createElement('div');
                    note.className = 'alert alert-info';
                    here.parentNode.insertBefore(note, here);
                }
                note.appendChild(document.createTextNode(' Merged ' + merged + ' song(s) into ' + survivor + '; ' + left + ' left as they were. Reload the page to see the list as it is now.'));
                return;
            }
            toast('Merged ' + merged + ' song(s) into ' + survivor + '; ' + left + ' left as they were. Reloading…', true);
            setTimeout(function () { location.reload(); }, 1500);
        });
    });

    /* §2 type-to-confirm: arm the guarded merge button only while the typed
       value matches the selected survivor's song-id (case-insensitive). */
    function syncConfirm(form) {
        var input = form.querySelector('.dup-confirm-input');
        var btn   = form.querySelector('.dup-merge-btn[data-force="1"]');
        if (!input || !btn) { return; }
        var keep = form.querySelector('input[name="survivor"]:checked');
        var want = keep ? keep.value.trim().toLowerCase() : '';
        btn.disabled = !(want && input.value.trim().toLowerCase() === want);
    }
    document.querySelectorAll('.dup-form').forEach(function (form) {
        var input = form.querySelector('.dup-confirm-input');
        if (!input) { return; }
        input.addEventListener('input', function () { syncConfirm(form); });
        form.querySelectorAll('input[name="survivor"]').forEach(function (r) {
            r.addEventListener('change', function () { syncConfirm(form); });
        });
    });

    /* Shared POST helper → JSON, throwing on any non-success. */
    function postAction(params) {
        params.csrf_token = CSRF;
        return fetch('/manage/duplicate-songs', { method: 'POST', body: new URLSearchParams(params), credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json().then(function (j) { if (!r.ok || !j.success) { throw new Error(j.error || 'Action failed'); } return j; }); });
    }

    /* Link the PICKED members as cross-book counterparts (one tblSongLinks group). */
    document.querySelectorAll('.dup-link-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var form = btn.closest('.dup-form');
            var ids = Array.prototype.map.call(form.querySelectorAll('.dup-pick:checked'), function (c) { return c.value; });
            if (ids.length < 2) { toast('Pick at least two songs to link: tick Pick beside each one.', false); return; }
            if (sharesABook(form)) { toast(oneBookMessage, false); return; }
            btn.disabled = true;
            postAction({ action: 'link', song_ids: ids.join(',') }).then(function () {
                /* The card gives way to a line that says what happened and offers the next step (#2441). */
                var done = document.createElement('div');
                done.className = 'alert alert-success';
                done.setAttribute('role', 'status');
                done.tabIndex = -1;
                done.appendChild(document.createTextNode('Linked ' + ids.length + ' songs as counterparts. '));
                var compare = document.createElement('a');
                compare.className = 'alert-link d-inline-block py-2';
                compare.href = '/manage/linked-songs?song=' + encodeURIComponent(ids[0]);
                compare.textContent = 'Compare details';
                done.appendChild(compare);
                var card = btn.closest('.dup-cluster');
                if (card) { card.replaceWith(done); done.focus(); }
                else { toast('Linked ' + ids.length + ' songs as counterparts.', true); }
            }).catch(function (e) { btn.disabled = false; toast(e.message || 'Link failed.', false); });
        });
    });

    /* Unlink ONE song from its existing counterpart group (#1629) — the
       button next to a row already tagged "linked". This is what the
       409 error above (from .dup-link-btn) now points curators at,
       replacing the dead-end "in the editor" message. Reloads on
       success rather than removing just the card, because freeing a
       song from its old group can change which OTHER clusters are
       eligible to link (a cluster is filtered out server-side only
       while ALL its members share one group — see the $groups check
       above the render pass) — a full reload keeps that in sync rather
       than the page silently going stale. */
    document.querySelectorAll('.dup-unlink-btn').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            var songId = btn.dataset.songId;
            if (!songId) return;
            if (!(await window.iHymnsConfirm.confirm({ body: 'Remove ' + songId + ' from its existing counterpart group?', confirmLabel: 'Remove' }))) { return; }
            btn.disabled = true;
            postAction({ action: 'unlink', song_id: songId }).then(function () {
                toast('Unlinked ' + songId + '. Reloading…', true);
                setTimeout(function () { location.reload(); }, 1500);
            }).catch(function (e) { btn.disabled = false; toast(e.message || 'Unlink failed.', false); });
        });
    });

    /* Dismiss the card: between its groups, or every pair when it has one group. */
    document.querySelectorAll('.dup-dismiss-btn').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            var form = btn.closest('.dup-form');
            var blocks = form.dataset.blocks || '';
            var agreeing = form.dataset.onlyAgreeing === '1';
            var note = blocks.indexOf('|') === -1
                ? 'Mark these songs as not the same hymn? They will stop appearing here.'
                : (agreeing
                    ? 'The words of the songs left to separate on this card agree. Dismiss them as not the same hymn anyway?'
                    : 'Mark these groups as not the same hymn as each other? Songs inside one group are not affected, and pairs whose words agree are kept.');
            if (!(await window.iHymnsConfirm.confirm({ body: note, confirmLabel: 'Dismiss', danger: false }))) { return; }
            btn.disabled = true;
            var params = { action: 'dismiss', blocks: blocks };
            if (agreeing) { params.include_agreeing = '1'; }
            postAction(params).then(function (j) {
                if (j.kept) {
                    toast('Dismissed. ' + j.kept + ' pair(s) whose words agree are kept. Reloading…', true);
                    setTimeout(function () { location.reload(); }, 1500);
                    return;
                }
                toast('Dismissed.', true);
                var card = btn.closest('.dup-cluster'); if (card) { card.remove(); }
            }).catch(function (e) { btn.disabled = false; toast(e.message || 'Dismiss failed.', false); });
        });
    });

    /* Rebuild the fuzzy suggestion table, then reload to show fresh candidates. */
    var rb = document.querySelector('.dup-rebuild-btn');
    if (rb) {
        rb.addEventListener('click', function () {
            var orig = rb.innerHTML;
            rb.disabled = true; rb.innerHTML = '<i aria-hidden="true" class="bi bi-arrow-clockwise me-1"></i>Rebuilding…';
            postAction({ action: 'rebuild' }).then(function (j) {
                toast('Rebuilt: ' + (j.message || 'done') + '. Reloading…', true);
                setTimeout(function () { location.reload(); }, 1500);
            }).catch(function (e) { rb.disabled = false; rb.innerHTML = orig; toast(e.message || 'Rebuild failed.', false); });
        });
    }

    /* Auto-link by shared ID (#1125): the first press only lists (#2441 step 6).
       Nothing in the list is ticked. Titles go in as text, never as HTML. */
    var al = document.querySelector('.dup-autolink-btn');
    var panel = document.querySelector('.dup-autolink-panel');
    var answers = { same: 'same words as ', altered: 'some of the words are the same as ', different: 'different words from ', unknown: 'words could not be compared with ' };
    /* What the server left out of the list. It counts once for each shared code. */
    var leftOut = {
        skippedDismissed: 'Left out because a curator has dismissed the match',
        skippedConflict: 'Left out because the songs are already in different linked groups',
        skippedNotCounterpart: 'Left out because linked songs must be in different songbooks',
        skippedSuspect: 'Left out because the code looks like a stand-in, not a real code',
        skippedLinked: 'Already linked, so nothing to do'
    };
    function make(tag, cls, text) {
        var el = document.createElement(tag);
        if (cls) { el.className = cls; }
        if (text !== undefined) { el.textContent = text; }
        return el;
    }
    function drawGroups(groups, counts) {
        panel.textContent = '';
        panel.hidden = false;
        var heading = make('h2', 'h5', 'Songs sharing a code: ' + groups.length + ' group(s)');
        heading.tabIndex = -1;
        panel.appendChild(heading);
        Object.keys(leftOut).forEach(function (k) {
            if (counts[k]) { panel.appendChild(make('p', 'small text-secondary mb-1', leftOut[k] + ': ' + counts[k] + '.')); }
        });
        if (!groups.length) { panel.appendChild(make('p', '', 'There is nothing to link.')); heading.focus(); return; }
        panel.appendChild(make('p', 'small text-secondary', 'Tick the groups to link as counterparts, then press Link ticked groups. Nothing is merged.'));
        groups.forEach(function (g, n) {
            var box = make('fieldset', 'border rounded p-2 mb-2');
            box.appendChild(make('legend', 'fs-6 fw-semibold mb-1', 'Group ' + (n + 1) + ': shared ' + g.codes.join(', ').toUpperCase()));
            var label = make('label', 'd-block');
            var tick = make('input', 'form-check-input me-2 dup-autolink-pick');
            tick.type = 'checkbox';
            tick.value = g.key;
            tick.disabled = !g.linkable;
            label.appendChild(tick);
            label.appendChild(document.createTextNode('Link group ' + (n + 1)));
            box.appendChild(label);
            if (!g.linkable) { box.appendChild(make('p', 'small text-danger-emphasis mb-1', 'Cannot be linked here: some of these songs have different words.')); }
            var list = make('ul', 'small mb-0');
            g.songs.forEach(function (s, i) {
                var item = make('li');
                var link = make('a', '', s.title + ' (' + s.songbook + ', ' + s.id + ')');
                link.href = '/manage/editor/?song=' + encodeURIComponent(s.id);
                link.target = '_blank';
                link.rel = 'noopener';
                item.appendChild(link);
                if (s.linked) { item.appendChild(document.createTextNode(' already linked')); }
                g.pairs.forEach(function (p) {
                    if (p.b !== s.id) { return; }
                    /* Against the first song always; against any other when the answer is in doubt. */
                    var first = p.a === g.songs[0].id;
                    if (first || p.words === 'different' || p.words === 'unknown') { item.appendChild(document.createTextNode((first ? ': ' : '; ') + answers[p.words] + p.a)); }
                });
                list.appendChild(item);
            });
            box.appendChild(list);
            panel.appendChild(box);
        });
        var go = make('button', 'btn btn-sm btn-success dup-autolink-go', 'Link ticked groups');
        go.type = 'button';
        go.addEventListener('click', function () {
            var keys = Array.prototype.map.call(panel.querySelectorAll('.dup-autolink-pick:checked'), function (c) { return c.value; });
            if (!keys.length) { toast('Tick at least one group to link.', false); return; }
            go.disabled = true;
            postAction({ action: 'auto_link', groups: keys.join(',') }).then(function (j) {
                var msg = 'Linked ' + j.songsLinked + ' song(s): ' + j.groupsCreated + ' new group(s)';
                if (j.joined) { msg += ', ' + j.joined + ' joined existing'; }
                if (j.failed) { msg += '; ' + j.failed + ' group(s) failed (' + ((j.failures || [])[0] || 'see the log') + ')'; }
                toast(msg + '. Reloading…', !j.failed);
                setTimeout(function () { location.reload(); }, 1500);
            }).catch(function (e) { go.disabled = false; toast(e.message || 'Link failed.', false); });
        });
        panel.appendChild(go);
        heading.focus();
    }
    if (al && panel) {
        al.addEventListener('click', function () {
            al.disabled = true;
            postAction({ action: 'auto_link' }).then(function (j) { al.disabled = false; drawGroups(j.groups || [], j.counts || {}); })
                .catch(function (e) { al.disabled = false; toast(e.message || 'Auto-link failed.', false); });
        });
    }
})();
</script>

<?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
