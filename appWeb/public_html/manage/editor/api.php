<?php

declare(strict_types=1);

/**
 * ============================================================================
 * iHymns Song Editor — API Endpoint (#154, #227, #275)
 * ============================================================================
 *
 * Provides PHP-powered read/write access to song data via MySQL.
 * Protected by session-based authentication — only authenticated
 * admin users can access this endpoint.
 *
 * ENDPOINTS (all DB-direct — no songs.json file cache as of WS-J #1020):
 *   GET  ?action=load_index       — slim song index for the sidebar
 *   GET  ?action=load_song&id=…   — one full editable record
 *   GET  ?action=load_songs       — batch full records for bulk ops
 *   GET  ?action=songbook_export&abbr=…  — one songbook's songs as a bundle
 *   POST ?action=save_song        — write one song's edits to MySQL
 *
 * SECURITY:
 *   - Requires authenticated session (via /manage/ auth system)
 *   - All MySQL queries use MySQLi with prepared statements
 *   - Input validation on save: must be valid JSON with required structure
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 * @license Proprietary — All rights reserved
 * @requires PHP 8.1+ with mysqli extension
 * ============================================================================
 */

/* =========================================================================
 * AUTHENTICATION
 * ========================================================================= */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
/* apiTokenResolveBearerUser() — the shared Authorization: Bearer verification
   core (includes/api_tokens.php; `.claude/api-coverage-2026-08-28.md` §3 X1),
   the SAME function manage/editor/api2.php's seam delegates to (rule #22 —
   one verification core, not a second one forked per file). auth.php only
   loads this file lazily inside one of its own functions, so it is required
   unconditionally here (require_once dedupes either way). */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'api_tokens.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';

/* Verify authentication and editor+ role — return 401/403 JSON for AJAX.
 *
 * BEARER-THEN-COOKIE (`.claude/api-coverage-2026-08-28.md` §3 X1 — native
 * curator apps have no cookie jar): a Bearer token is tried FIRST and
 * entirely independently of the cookie/session path below — on a miss (no
 * header, malformed, expired, unknown, inactive user) apiTokenResolveBearerUser()
 * returns null and control falls through to EXACTLY the pre-existing
 * isAuthenticated()/getCurrentUser() cookie check, unchanged in every
 * particular, so an existing web-editor request that carries no
 * Authorization header runs through the SAME code path it always did.
 * $edLegacyBearerAuthed is read by the CSRF gate further down. */
$edLegacyBearerUser   = apiTokenResolveBearerUser(getDbMysqli());
$edLegacyBearerAuthed = ($edLegacyBearerUser !== null);
if ($edLegacyBearerAuthed) {
    $currentUser = $edLegacyBearerUser;
} else {
    if (!isAuthenticated()) {
        header('Content-Type: application/json; charset=UTF-8');
        http_response_code(401);
        echo json_encode(['error' => 'Authentication required.']);
        exit;
    }
    $currentUser = getCurrentUser();
}
if (!$currentUser || !hasRole($currentUser['role'], 'editor')) {
    header('Content-Type: application/json; charset=UTF-8');
    http_response_code(403);
    echo json_encode(['error' => 'Editor access required.']);
    exit;
}

/* =========================================================================
 * BOOTSTRAP — Load MySQL connection and SongData
 * ========================================================================= */

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'config.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'SongData.php';
/* #1694 — song soft-delete predicate. Filtered sites below degrade to '1=1'
   un-migrated; the delete/restore-adjacent reads stay deliberately unfiltered
   (see their @deleted-visible markers). */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'song_soft_delete.php';
/* Places adoption helper — exposes placeColumnExists() so the
   save_song path persists OriginCityId alongside the legacy
   OriginCity display string only when the places-adoption
   migration has landed. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'places.php';
/* logActivity / logActivityError — needed by every action that
   wants to write a tblActivityLog row (save_song, bulk_import_*,
   load failure path). Was previously imported transitively in
   some call sites and absent in others; pulling it here means
   `function_exists('logActivity')` is always true inside this
   endpoint and the helper is available unconditionally. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'activity_log.php';
/* The ONE in-app notification writer (#1638) — notifyUser(). Replaces this
   file's hand-rolled INSERT INTO tblNotifications. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'notifications.php';
/* Mirror every uncaught \Throwable + PHP fatal in any editor-API
   case (save_song, bulk_import_*, typeaheads, load) into
   tblActivityLog. Per-case try/catches still write their own
   contextual rows — this is the safety net for failures that
   escape them entirely. */
installGlobalActivityLogHandlers('editor_api');

/* _songArtistsTableExists() — the tblSongArtists existence probe (#587) — moved
   to save_song_core.php (#1200), its only remaining consumer, when the whole-song
   save was extracted into the shared editorSaveSongCore(). It is defined there
   under a function_exists() guard, so it is available to BOTH editor APIs without
   a redeclaration collision. */

/* Bulk-import parsers + universal saver + the two shared validators
   (_ietfBcp47Validate / _sanitiseArrangement) + the BULK_IMPORT_* constants now
   live in includes/song_importers.php so the clean v2 editor API (api2.php)
   reuses the SAME parser code instead of forking it (#1200 Phase 4b). Required
   ABOVE the switch so the constants are defined before any handler runs. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'song_importers.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'song_media_visibility.php';   /* #1968 P4 — read-only Visibility badge on the (retiring) v1 media list */
/* #1235 P3 / #1253 — the per-line-language column readiness probe
   (lyricLinesComponentsLangReady) + the shared LanguagesJson builder
   (lineEnrichmentBuildLanguagesJson), so save_song persists per-line language
   overrides and load_song surfaces them — the SAME shared layer api2.php uses. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'lyric_lines_sync.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'line_enrichment.php';
/* #2073 — vocalPartsForSong(), the "who sings what" read-back load_song
   attaches below, next to lineTranslations/lineAnnotations. ELI5: this one
   function already knows how to fetch every vocal-part fact about a song
   (parts, which lines they're on, echo spans, rounds) and hand it back as
   one tidy bundle — we just need its function definition loaded before the
   load_song case below can call it. Detail: same file line_enrichment.php
   models its own doc-block on (both throw \InvalidArgumentException/
   \RuntimeException the same way and both fold to an empty/false shape on
   an un-migrated install instead of throwing — see vocal_parts.php's own
   header). Required here, ABOVE the switch, for the same reason as its
   neighbours on this line: a require's effect (the function becoming
   callable) only has to happen before the CALL runs, but every other
   shared-core include in this file already lives up here, so a new one
   joins the same list rather than starting a second convention. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'vocal_parts.php';
require_once dirname(dirname(__DIR__)) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'csv_safe.php'; // ihymns_fputcsv() — CSV formula-injection neutraliser
/* _ewExport_rtfEscape() / _ewExport_buildRtf() / _ewExport_writeDb() — the
   EasyWorship Songs.db builder (#1059) the `easyworship_export` case below
   calls. Moved to includes/easyworship_export.php (#1678) so api2.php reuses
   the SAME implementation instead of forking it. Required ABOVE the switch,
   same reasoning as song_importers.php just above: the functions must exist
   before any handler runs, not merely before this file's own text position. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'easyworship_export.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'ilyrics_id.php';   /* #1860 go-live — ilidStampNewRow() for the legacy media-upload case below */
/* #1862 — songMediaRecomputeFlags() (HasAudio/HasSheetMusic derivation) for
   the legacy song_media_upload/song_media_delete hooks below; pdRecomputeForSong()
   for the legacy revision-restore hook. Same pair api2.php requires (rule #22 —
   never a second copy of either fold). */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'song_media_flags.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'pd_suggest.php';

/* =========================================================================
 * REQUEST HANDLING
 * ========================================================================= */

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

/* CSRF: every state-changing POST must be a same-origin request (security sweep).
   validateCsrfRequest (auth.php) accepts a valid token OR the X-Requested-With
   same-origin signal — robust + never stale. GET reads are unaffected.
   BEARER EXEMPTION (`.claude/api-coverage-2026-08-28.md` §3 X1): a
   Bearer-authenticated POST carries no ambient browser credential at all —
   the Authorization header is an explicit, out-of-band value a cross-site
   page cannot attach to a forged request (unlike a cookie, which the
   browser attaches automatically), so it is CSRF-immune BY CONSTRUCTION,
   the same way a hand-typed API key on curl is. validateCsrfRequest() is
   therefore skipped entirely for a Bearer-authed request ($edLegacyBearerAuthed
   === true, set by the guard above) — it only ever runs for the COOKIE path. */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && !$edLegacyBearerAuthed
    && !validateCsrfRequest($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
    header('Content-Type: application/json; charset=UTF-8');
    http_response_code(403);
    echo json_encode(['error' => 'CSRF check failed — please retry.']);
    exit;
}

$action = $_GET['action'] ?? '';

/**
 * GET-safe READ actions — mirrors api2.php's ED2_GET_SAFE_ACTIONS gate
 * (CONFIRMED-Low finding, security review 2026-08-28). The CSRF check just
 * above ran only inside `if (... === 'POST')`, but the action switch below
 * executes on ANY method — so an action with no per-case method guard of
 * its own would reach its handler on a plain cross-site GET / top-level
 * navigation (the `ihymns_auth` cookie is SameSite=Lax, so isAuthenticated()
 * still adopts it). In THIS file almost every write case already carries
 * its own `if ($_SERVER['REQUEST_METHOD'] !== 'POST')` guard (add_song_link,
 * bulk_tag, restore_revision, every bulk_import_*, the song_media_* actions,
 * delete_song, and save_song via editorSaveSongCore()'s own check) — but
 * that is a per-instance pattern, not a mechanism: a future case added
 * without its own inline guard reopens this exact class silently. This
 * blanket gate makes POST the default for every action, so a missing
 * per-case guard degrades to "the action doesn't work over GET", never to
 * "the action is CSRF-forgeable".
 *
 * Built the same two ways as api2.php's list (see that file's doc-block for
 * the full method): (a) the case body performs NO state change (no INSERT/
 * UPDATE/DELETE/REPLACE, no logActivity()/logActivityError() write, no file
 * write); (b) the client reaches the action via GET — editor.js's plain
 * `fetch()` call sites, index.php's inline `<a href>` triggers for the two
 * server-generated downloads, and the `poll_url`/`skipped_csv_url` links
 * api.php itself hands back from bulk_import_zip / bulk_import_status.
 * `user_search`, `org_search` and `song_media_list` are pure reads by (a)
 * but have NO live caller reaching THIS file any more (their callers moved
 * to api2.php, or never existed) — left off the list and therefore
 * POST-required, per this fix's own resolution for "the client never GETs
 * it": nothing currently calls them, so nothing breaks, and re-adding one
 * to the allow-list needs a live GET call site re-verified first. `save`
 * is dead code (always 410) with no caller either way — same treatment.
 *
 * `songbook_export`'s catch block calls logActivityError() on a failed
 * export, which is itself a logActivity() write (an audit-log INSERT) —
 * technically at odds with (a)'s letter. Included anyway: it is a
 * diagnostics-only side effect on an exceptional path (not song data), it
 * has a live GET caller (index.php's Songbooks export), and forcing it to
 * POST would break that feature for no CSRF-relevant gain — an attacker
 * gains nothing by forging an audit-log row about their own failed read.
 */
const IHYMNS_EDITOR_API_GET_SAFE_ACTIONS = [
    'songbook_export', 'load_index', 'load_song',
    'get_song_links', 'suggest_song_links',
    'song_tags', 'tag_search', 'credit_search',
    'list_revisions',
    'easyworship_export', 'bulk_import_status', 'bulk_import_skipped_csv',
];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST'
    && !in_array($action, IHYMNS_EDITOR_API_GET_SAFE_ACTIONS, true)) {
    http_response_code(405);
    echo json_encode(['error' => 'POST required for this action.']);
    exit;
}

switch ($action) {

    /* -----------------------------------------------------------------
     * SONGBOOK_EXPORT — full song bundle for ONE songbook (WS-J #1020)
     *
     * Replaces the old whole-corpus 'load' case that /manage/songbooks.php
     * downloaded and filtered client-side (~140 MB via the songs.json file
     * cache). Now a DB-direct per-songbook query: SongData::getSongs($abbr)
     * returns exactly the same rich per-song shape exportAsJson() produced,
     * scoped to one songbook, so the export bundle is byte-equivalent without
     * materialising the corpus. The songbook record (for the canonical export
     * filename) is returned alongside.
     *
     * GET ?action=songbook_export&abbr=CP
     * ----------------------------------------------------------------- */
    case 'songbook_export':
        $abbr = isset($_GET['abbr']) ? strtoupper(trim((string)$_GET['abbr'])) : '';
        if ($abbr === '' || !preg_match('/^[A-Z0-9]{1,20}$/', $abbr)) {
            http_response_code(400);
            echo json_encode(['error' => 'A valid songbook abbreviation is required.']);
            break;
        }
        try {
            header('X-Content-Type-Options: nosniff');
            /* #1601 D — the ONE editor bundle, shared with api2's songbook_export. */
            require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'songbook_export_bundle.php';
            $problem = editorSongbookExportProblem($abbr);
            if ($problem !== null) {
                http_response_code($problem['status']);
                echo json_encode(['error' => $problem['error']]);
                break;
            }
            foreach (editorSongbookExportParts($abbr, false, editorExportViewer($currentUser)) as $part) { echo $part; }
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[iHymns Editor] songbook_export failed: ' . $e->getMessage());
            logActivityError('editor.songbook_export_failed', 'songbook', $abbr, $e, [
                'trace' => mb_substr($e->getTraceAsString(), 0, 4096),
            ]);
            echo json_encode([
                'error'  => 'Failed to export songbook.',
                'detail' => get_class($e) . ': ' . $e->getMessage(),
            ]);
        }
        break;

    /* -----------------------------------------------------------------
     * LOAD_INDEX — lightweight slim index for the editor sidebar (#1016)
     *
     * id/number/title/songbook/songbookName per song, NO lyrics or
     * components. Replaces the whole-corpus 'load' on editor open so the
     * editor stops downloading the ~140 MB corpus; the full per-song
     * record is fetched on demand via 'load_song'. Returns the same
     * { meta, songbooks, songs } envelope the client already consumes,
     * just with lightweight song rows.
     * ----------------------------------------------------------------- */
    case 'load_index':
        try {
            /* #1765 Feature 1 — admin surface: the editor sidebar must keep
               listing songs/songbooks that have been disabled from the
               public site. */
            $songData = SongData::forAdmin();
            echo json_encode([
                'meta'      => $songData->getMeta(),
                'songbooks' => $songData->getSongbooks(),
                'songs'     => $songData->getSongsSlimIndex(),
            ]);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[iHymns Editor] load_index failed: ' . $e->getMessage());
            echo json_encode([
                'error'  => 'Failed to load song index.',
                'detail' => get_class($e) . ': ' . $e->getMessage(),
            ]);
        }
        break;

    /* -----------------------------------------------------------------
     * LOAD_SONG — full editable record for ONE song (#1016)
     *
     * Per-record live fetch used when the curator opens a song from the
     * sidebar. Returns the same rich shape the corpus used to carry
     * (components + every credit type + tags + translations + alt titles
     * + external links + works + media), via SongData::getSongById().
     * ----------------------------------------------------------------- */
    case 'load_song':
        $songId = isset($_GET['id']) ? trim((string)$_GET['id']) : '';
        if ($songId === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Song id is required.']);
            break;
        }
        try {
            /* #1765 Feature 1 — admin surface: opening a song that lives in
               a disabled songbook must still work in the editor. */
            $songData = SongData::forAdmin();
            $song = $songData->getSongById($songId);
            if ($song === null) {
                http_response_code(404);
                echo json_encode(['error' => 'Song not found: ' . $songId]);
            } else {
                /* #2296 — the key, tune metre and highest number an export from this editor needs. */
                require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'export_scope.php';
                $song = exportAttachSongKeys(getDbMysqli(), [$song])[0];
                /* #1235 P3 — attach the RAW per-line language overrides
                   (tblSongComponents.LanguagesJson) so the editor edits overrides
                   directly; getSongById only emits the EFFECTIVE per-line language
                   for rendering. Zipped by component order — both getSongById's
                   _getComponents and this read order by SortOrder. Guarded for
                   un-migrated installs. */
                if (is_array($song['components'] ?? null)) {
                    $db = getDbMysqli();
                    if (lyricLinesComponentsLangReady($db)) {
                        $langsByIdx = [];
                        $lr = $db->prepare(
                            "SELECT LanguagesJson FROM tblSongComponents
                              WHERE SongId = ? ORDER BY SortOrder, Id"
                        );
                        $lr->bind_param('s', $songId);
                        $lr->execute();
                        $lres = $lr->get_result();
                        while ($lrow = $lres->fetch_assoc()) {
                            $langsByIdx[] = $lrow['LanguagesJson'] !== null
                                ? json_decode((string)$lrow['LanguagesJson'], true) : null;
                        }
                        $lr->close();
                        foreach ($song['components'] as $ci => &$cref) {
                            $cref['languages'] = $langsByIdx[$ci] ?? null;
                        }
                        unset($cref);
                    } else {
                        /* #1235 P4/C6 — post-drop: tblSongComponents.LanguagesJson is gone,
                           so DERIVE the per-line override array from the EFFECTIVE per-line
                           language getSongById already assembled from the authoritative
                           tblLyricLines (comp.lineLanguages). effective ≡ override under the
                           inherit rule (a line whose effective language differs from the
                           component default WAS an override; equal = inherit = null). Keeps
                           the legacy editor's per-line language editing working after the
                           drop instead of silently dropping the overrides. */
                        foreach ($song['components'] as &$cref) {
                            $compLang = (isset($cref['language']) && $cref['language'] !== '') ? $cref['language'] : null;
                            $eff = is_array($cref['lineLanguages'] ?? null) ? $cref['lineLanguages'] : null;
                            if ($eff === null) { $cref['languages'] = null; continue; }
                            $override = [];
                            $any = false;
                            foreach ($eff as $lv) {
                                $ov = ($lv !== null && $lv !== $compLang) ? $lv : null;
                                $override[] = $ov;
                                if ($ov !== null) { $any = true; }
                            }
                            $cref['languages'] = $any ? $override : null;
                        }
                        unset($cref);
                    }
                    /* #1235 P3 / #1088 — attach per-line translations + annotations
                       (the editor edits them by tblLyricLines.Id, which the
                       components now expose as lineIds). Nested INTO the song so
                       _loadSongFull (which returns d.song) carries them. Empty
                       arrays on an un-migrated install. */
                    $enr = lineEnrichmentForSong(getDbMysqli(), $songId);
                    $song['lineTranslations'] = $enr['translations'];
                    $song['lineAnnotations']  = $enr['annotations'];

                    /* #2073 — the "who sings what" sidecar: the SAME
                       whole-song read-back (`vocalPartsForSong()`) that
                       manage/editor/api2.php's `load_song` attaches as
                       `vocalParts`, added in the SAME place, under the SAME
                       key, right after the sibling sidecar two lines up
                       (rule #35 — two payloads that must agree need to
                       actually agree, not just both look plausible).
                       READ-ONLY here on purpose: the "Who sings" panel that
                       WRITES this data (assign a part to a run of lines,
                       mark an echo span, build a round) is a v2-only
                       Editor2 control — this classic (v1) API has no
                       matching UI and gains none of the eight write actions
                       (`vocal_part_upsert`, `round_upsert`, and the rest,
                       all api2.php-only). But v1's load_song has
                       always carried v2-only sidecars for READING regardless
                       (lineTranslations/lineAnnotations, two lines up, are
                       the same shape: no v1 panel edits them either) so a
                       script, report, or future v1 screen that reads a song
                       through the classic API sees the complete picture
                       instead of a silent gap. `vocalPartsForSong()` never
                       throws — it folds to `ready:false` with empty
                       lists/maps on an un-migrated install (see its own
                       doc-block in includes/vocal_parts.php), so nothing
                       here needs its own try/catch or 409 branch. */
                    $song['vocalParts'] = vocalPartsForSong(getDbMysqli(), $songId);
                }
                echo json_encode(['song' => $song]);
            }
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[iHymns Editor] load_song failed: ' . $e->getMessage());
            echo json_encode([
                'error'  => 'Failed to load song.',
                'detail' => get_class($e) . ': ' . $e->getMessage(),
            ]);
        }
        break;

    /* -----------------------------------------------------------------
     * LOAD_SONGS — batch full-record fetch (#1016)
     *
     * POST { ids: [...] }. Returns the full editable record for each id,
     * so the multi-select bulk operations (verify / move / export) work
     * on COMPLETE songs. Without this, a bulk edit would mutate a slim
     * sidebar stub and save_song would then DELETE-then-INSERT empty
     * credits/components — wiping the song's lyrics + credits. Bounded so
     * a pathological request can't fan out unboundedly.
     * ----------------------------------------------------------------- */
    case 'load_songs':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        $body = json_decode((string)file_get_contents('php://input'), true);
        $ids  = (is_array($body) && isset($body['ids']) && is_array($body['ids'])) ? $body['ids'] : [];
        if (empty($ids)) {
            echo json_encode(['songs' => []]);
            break;
        }
        if (count($ids) > 2000) {
            $ids = array_slice($ids, 0, 2000);
        }
        try {
            /* #1765 Feature 1 — admin surface: bulk operations must reach
               songs in a disabled songbook too. */
            $songData = SongData::forAdmin();
            $out = [];
            foreach ($ids as $rawId) {
                $id = trim((string)$rawId);
                if ($id === '') {
                    continue;
                }
                $song = $songData->getSongById($id);
                if ($song !== null) {
                    $out[] = $song;
                }
            }
            echo json_encode(['songs' => $out]);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[iHymns Editor] load_songs failed: ' . $e->getMessage());
            echo json_encode([
                'error'  => 'Failed to load songs.',
                'detail' => get_class($e) . ': ' . $e->getMessage(),
            ]);
        }
        break;

    /* -----------------------------------------------------------------
     * SAVE — RETIRED (#1016)
     *
     * The whole-corpus save (TRUNCATE-all + re-INSERT-all) was dead code
     * — the editor saves per record via save_song — and a data-loss
     * footgun: a malformed or partial POST body would wipe every song,
     * songbook, credit, and component row. Per-record save_song is the
     * only write path now. Kept as a guarded 410 so any stray caller
     * gets a clear, safe error instead of silently destroying data.
     * ----------------------------------------------------------------- */
    case 'save':
        http_response_code(410);
        echo json_encode([
            'error'  => 'The whole-corpus save endpoint has been retired (#1016). '
                      . 'Use save_song for per-record writes.',
            'action' => 'save_song',
        ]);
        break;

    /* -----------------------------------------------------------------
     * GET_SONG_LINKS — Cross-book counterparts for one song (#807)
     *
     * Returns every other tblSongs row that shares this song's
     * tblSongLinks.GroupId — i.e. every counterpart appearance of
     * the same hymn in a different songbook. The old get_translations/
     * add_translation/remove_translation v1 trio (#352) was removed by
     * remediation X1 (2026-07-30): the legacy editor's Translations panel
     * never called them (#1626 — see test-song-translations-roundtrip.js),
     * and per-song translation links are now the public `song_translations`
     * action, which is live. Distinct from the songbook-level parent link
     * (#782 phase D).
     * ----------------------------------------------------------------- */
    case 'get_song_links':
        /* @disabled-visible: admin editor API (#1765) — lists a song's links for
           the editor; operates on songs/songbooks regardless of public disabled
           state (the whole editor API is admin/entitlement-gated). */
        $songId = isset($_GET['id']) ? trim($_GET['id']) : '';
        if ($songId === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Song ID is required.']);
            break;
        }
        try {
            $db = getDbMysqli();
            /* Two-step: find this song's GroupId (if any), then list
               every OTHER member of that group. Returning the GroupId
               itself lets the editor UI distinguish "no group yet" from
               "in a group but I'm the only member" — both render as an
               empty list, but the second case shouldn't happen and is
               worth surfacing if it does. */
            $stmt = $db->prepare('SELECT GroupId FROM tblSongLinks WHERE SongId = ? LIMIT 1');
            $stmt->bind_param('s', $songId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $groupId = $row ? (int)$row['GroupId'] : 0;

            $links = [];
            if ($groupId > 0) {
                $stmt = $db->prepare(
                    'SELECT l.Id          AS id,
                            l.SongId      AS songId,
                            l.Note        AS note,
                            l.Verified    AS verified,
                            s.Title       AS title,
                            s.Number      AS number,
                            s.SongbookAbbr AS songbook,
                            sb.Name       AS songbookName,
                            s.Language    AS language
                       FROM tblSongLinks l
                       JOIN tblSongs s      ON s.SongId = l.SongId
                       JOIN tblSongbooks sb ON sb.Abbreviation = s.SongbookAbbr
                      WHERE l.GroupId = ?
                        AND l.SongId  <> ?
                        AND ' . songVisibleSql($db, 's') . '
                      ORDER BY s.SongbookAbbr ASC, s.Number ASC'
                );   /* #1694 — hidden counterparts stay off the editor panel */
                $stmt->bind_param('is', $groupId, $songId);
                $stmt->execute();
                $links = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmt->close();
                foreach ($links as &$ln) {
                    $ln['id']       = (int)$ln['id'];
                    $ln['verified'] = (bool)$ln['verified'];
                    $ln['number']   = ($ln['number'] === null) ? null : (int)$ln['number'];
                }
                unset($ln);
            }
            echo json_encode([
                'groupId' => $groupId,
                'links'   => $links,
            ]);
        } catch (\Throwable $e) {
            error_log('[iHymns Editor] get_song_links failed: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Failed to load song links.']);
        }
        break;

    /* -----------------------------------------------------------------
     * ADD_SONG_LINK — Link two songs as cross-book counterparts (#807)
     *
     * Body: { sourceSongId, targetSongId, note? }
     *
     * Behaviour:
     *   - If neither song is in a group, mint a new GroupId and add
     *     both rows under it.
     *   - If exactly one song is in a group, add the other to it.
     *   - If both songs are already in the SAME group, no-op.
     *   - If the two songs are in DIFFERENT groups, refuse — curator
     *     must explicitly merge or unlink first (prevents accidental
     *     loss of a multi-member group).
     * ----------------------------------------------------------------- */
    case 'add_song_link':
        /* @disabled-visible: admin editor API (#1765) — cross-book link write;
           both endpoints may live in a disabled book, which stays fully editable. */
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        $body = json_decode(file_get_contents('php://input'), true);
        $srcId = trim((string)($body['sourceSongId'] ?? ''));
        $tgtId = trim((string)($body['targetSongId'] ?? ''));
        $note  = trim((string)($body['note'] ?? ''));
        if ($srcId === '' || $tgtId === '') {
            http_response_code(400);
            echo json_encode(['error' => 'sourceSongId and targetSongId are required.']);
            break;
        }
        if ($srcId === $tgtId) {
            http_response_code(400);
            echo json_encode(['error' => 'A song cannot be linked to itself.']);
            break;
        }

        try {
            $db = getDbMysqli();

            /* Validate both songs exist before we mutate anything —
               cheaper than catching an FK violation after a partial
               INSERT. */
            $probe = $db->prepare(
                /* #1694 — filtered: a hidden song cannot be LINKED to (it is
                   not offered anywhere, so a link request naming one is stale
                   — refuse with the existing not-found answer; restore first). */
                'SELECT SongId FROM tblSongs WHERE SongId IN (?, ?) AND ' . songVisibleSql($db, '')
            );
            $probe->bind_param('ss', $srcId, $tgtId);
            $probe->execute();
            $found = [];
            $res = $probe->get_result();
            while ($r = $res->fetch_assoc()) $found[] = $r['SongId'];
            $probe->close();
            if (count($found) < 2) {
                http_response_code(404);
                echo json_encode(['error' => 'One or both songs were not found.']);
                break;
            }

            /* Look up each side's existing group, if any. */
            $lookup = $db->prepare(
                'SELECT SongId, GroupId FROM tblSongLinks WHERE SongId IN (?, ?)'
            );
            $lookup->bind_param('ss', $srcId, $tgtId);
            $lookup->execute();
            $existing = [];
            $res = $lookup->get_result();
            while ($r = $res->fetch_assoc()) $existing[$r['SongId']] = (int)$r['GroupId'];
            $lookup->close();

            $srcGroup = $existing[$srcId] ?? 0;
            $tgtGroup = $existing[$tgtId] ?? 0;

            $createdBy = isset($currentUser['id']) ? (int)$currentUser['id'] : null;

            if ($srcGroup > 0 && $tgtGroup > 0) {
                if ($srcGroup === $tgtGroup) {
                    /* Already linked — refresh the note on the target row
                       so the curator sees their annotation persisted, but
                       don't error. */
                    if ($note !== '') {
                        $upd = $db->prepare(
                            'UPDATE tblSongLinks SET Note = ? WHERE SongId = ?'
                        );
                        $upd->bind_param('ss', $note, $tgtId);
                        $upd->execute();
                        $upd->close();
                    }
                    echo json_encode(['success' => true, 'groupId' => $srcGroup, 'noop' => true]);
                    break;
                }
                /* Two different groups — refuse. The curator can unlink
                   one side first, or we can add a separate "merge groups"
                   admin action later. */
                http_response_code(409);
                echo json_encode([
                    'error' => 'Both songs are already in different counterpart groups. Unlink one before linking, or use the merge tool.',
                ]);
                break;
            }

            if ($srcGroup === 0 && $tgtGroup === 0) {
                /* Neither in a group — mint a new GroupId.
                   MAX(GroupId)+1 is fine here: tblSongLinks is small,
                   curator-edited, and AUTO_INCREMENT on GroupId would
                   complicate the merge-groups operation. */
                $r = $db->query('SELECT COALESCE(MAX(GroupId), 0) + 1 AS NextId FROM tblSongLinks');
                $newGroup = $r ? (int)$r->fetch_assoc()['NextId'] : 1;
                if ($r) $r->close();

                $ins = $db->prepare(
                    'INSERT INTO tblSongLinks (GroupId, SongId, Note, CreatedBy)
                     VALUES (?, ?, ?, ?), (?, ?, ?, ?)'
                );
                $emptyNote = '';
                /* #1739 — bind types MUST match the 8 values in order:
                   GroupId(int), SongId(VARCHAR string, e.g. "MP-1008" — rule #27),
                   Note(string), CreatedBy(int) — twice. The old 'issiisis'
                   transposed the last pair: it bound $note (the counterpart note)
                   as an INT — silently coercing it to 0/'' so the note was DROPPED —
                   and $createdBy as a string. Correct string is 'issiissi'. The
                   sibling single-row INSERT below already binds 'issi' correctly;
                   only this two-row branch had the transposition. */
                $ins->bind_param(
                    'issiissi',
                    $newGroup, $srcId, $emptyNote, $createdBy,
                    $newGroup, $tgtId, $note,      $createdBy
                );
                $ins->execute();
                $ins->close();
                echo json_encode(['success' => true, 'groupId' => $newGroup, 'created' => true]);
                break;
            }

            /* Exactly one side already in a group — extend it. */
            $joinGroup = $srcGroup > 0 ? $srcGroup : $tgtGroup;
            $newSongId = $srcGroup > 0 ? $tgtId    : $srcId;
            $ins = $db->prepare(
                'INSERT INTO tblSongLinks (GroupId, SongId, Note, CreatedBy)
                 VALUES (?, ?, ?, ?)'
            );
            $ins->bind_param('issi', $joinGroup, $newSongId, $note, $createdBy);
            $ins->execute();
            $ins->close();
            echo json_encode(['success' => true, 'groupId' => $joinGroup, 'extended' => true]);
        } catch (\Throwable $e) {
            error_log('[iHymns Editor] add_song_link failed: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Failed to add song link.']);
        }
        break;

    /* -----------------------------------------------------------------
     * REMOVE_SONG_LINK — Drop one song from its group (#807)
     *
     * Body: { id?: int, songId?: string }  (either identifier works)
     *
     * If removing leaves the group with only one remaining member, the
     * remaining row is also dropped — a singleton group is meaningless
     * and would otherwise show up as "no counterparts" forever while
     * still occupying a UNIQUE slot.
     * ----------------------------------------------------------------- */
    case 'remove_song_link':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        $body     = json_decode(file_get_contents('php://input'), true);
        $removeId = (int)($body['id'] ?? 0);
        $songId   = trim((string)($body['songId'] ?? ''));
        if ($removeId <= 0 && $songId === '') {
            http_response_code(400);
            echo json_encode(['error' => 'id or songId is required.']);
            break;
        }

        try {
            $db = getDbMysqli();

            /* Resolve the row + its GroupId before deleting so we can
               clean up an orphaned singleton in the same transaction. */
            if ($removeId > 0) {
                $stmt = $db->prepare('SELECT Id, GroupId FROM tblSongLinks WHERE Id = ?');
                $stmt->bind_param('i', $removeId);
            } else {
                $stmt = $db->prepare('SELECT Id, GroupId FROM tblSongLinks WHERE SongId = ?');
                $stmt->bind_param('s', $songId);
            }
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                /* Already gone — return success rather than 404 so a
                   double-click on the remove button doesn't surface a
                   spurious error. */
                echo json_encode(['success' => true, 'deleted' => 0]);
                break;
            }

            $groupId = (int)$row['GroupId'];

            $del = $db->prepare('DELETE FROM tblSongLinks WHERE Id = ?');
            $del->bind_param('i', $row['Id']);
            $del->execute();
            $deleted = $del->affected_rows;
            $del->close();

            /* If the group now has fewer than two members, drop the
               remainder. A singleton group is meaningless. */
            $r = $db->prepare('SELECT COUNT(*) AS n FROM tblSongLinks WHERE GroupId = ?');
            $r->bind_param('i', $groupId);
            $r->execute();
            $remaining = (int)$r->get_result()->fetch_assoc()['n'];
            $r->close();
            if ($remaining < 2) {
                $cleanup = $db->prepare('DELETE FROM tblSongLinks WHERE GroupId = ?');
                $cleanup->bind_param('i', $groupId);
                $cleanup->execute();
                $cleanup->close();
            }

            echo json_encode(['success' => true, 'deleted' => $deleted]);
        } catch (\Throwable $e) {
            error_log('[iHymns Editor] remove_song_link failed: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Failed to remove song link.']);
        }
        break;

    /* -----------------------------------------------------------------
     * SUGGEST_SONG_LINKS — Top similar-title pairs for one song (#808)
     *
     * Returns up to 5 highest-scoring pending suggestions involving
     * the open song, used by the editor sidebar's inline
     * "Suggested counterparts" panel. Same data the
     * /manage/duplicate-songs review page lists, scoped to a
     * single song.
     * ----------------------------------------------------------------- */
    case 'suggest_song_links':
        /* @disabled-visible: admin editor API (#1765) — suggestion review over all
           songs regardless of public disabled state (admin/entitlement-gated). */
        $songId = isset($_GET['id']) ? trim($_GET['id']) : '';
        if ($songId === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Song ID is required.']);
            break;
        }
        try {
            $db = getDbMysqli();

            /* Probe the suggestion table — it might not exist yet on
               deployments that haven't run the migration. Returning an
               empty list (rather than 500ing) keeps the editor working
               while the migration's still pending. */
            $probe = $db->query(
                "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
                  WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME   = 'tblSongLinkSuggestions' LIMIT 1"
            );
            $hasTable = $probe && $probe->fetch_row() !== null;
            if ($probe) $probe->close();
            if (!$hasTable) {
                echo json_encode(['suggestions' => [], 'tableMissing' => true]);
                break;
            }

            $stmt = $db->prepare(
                'SELECT s.Id        AS id,
                        s.SongIdA   AS songIdA,
                        s.SongIdB   AS songIdB,
                        s.Score     AS score,
                        s.TitleScore AS titleScore,
                        s.LyricsScore AS lyricsScore,
                        a.Title     AS titleA,
                        a.Number    AS numberA,
                        a.SongbookAbbr AS songbookA,
                        b.Title     AS titleB,
                        b.Number    AS numberB,
                        b.SongbookAbbr AS songbookB
                   FROM tblSongLinkSuggestions s
                   JOIN tblSongs a ON a.SongId = s.SongIdA AND ' . songVisibleSql($db, 'a') . '
                   JOIN tblSongs b ON b.SongId = s.SongIdB AND ' . songVisibleSql($db, 'b') . '
                  WHERE (s.SongIdA = ? OR s.SongIdB = ?)
                    AND NOT EXISTS (
                        SELECT 1 FROM tblSongLinkSuggestionsDismissed d
                         WHERE d.SongIdA = s.SongIdA AND d.SongIdB = s.SongIdB
                    )
                    /* Skip pairs where both songs are already in the
                       same counterpart group — they\'re already linked. */
                    AND NOT EXISTS (
                        SELECT 1
                          FROM tblSongLinks la
                          JOIN tblSongLinks lb ON la.GroupId = lb.GroupId
                         WHERE la.SongId = s.SongIdA AND lb.SongId = s.SongIdB
                    )
                  ORDER BY s.Score DESC
                  LIMIT 5'
            );
            $stmt->bind_param('ss', $songId, $songId);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            /* Normalise the response so the "other side" is always in
               a single `other` field, regardless of which slot the
               current song was found in. */
            $suggestions = [];
            foreach ($rows as $r) {
                $isA = ($r['songIdA'] === $songId);
                $suggestions[] = [
                    'id'          => (int)$r['id'],
                    'score'       => (float)$r['score'],
                    'titleScore'  => (float)$r['titleScore'],
                    'lyricsScore' => (float)$r['lyricsScore'],
                    'other' => [
                        'songId'   => $isA ? $r['songIdB']  : $r['songIdA'],
                        'title'    => $isA ? $r['titleB']   : $r['titleA'],
                        'number'   => $isA ? $r['numberB']  : $r['numberA'],
                        'songbook' => $isA ? $r['songbookB']: $r['songbookA'],
                    ],
                ];
            }
            echo json_encode(['suggestions' => $suggestions]);
        } catch (\Throwable $e) {
            error_log('[iHymns Editor] suggest_song_links failed: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Failed to load suggestions.']);
        }
        break;

    /* -----------------------------------------------------------------
     * DISMISS_SONG_LINK_SUGGESTION — Curator says "no, different hymns" (#808)
     *
     * Body: { songIdA, songIdB, reason? }  (canonical order enforced
     *       server-side so callers needn't pre-sort)
     * ----------------------------------------------------------------- */
    case 'dismiss_song_link_suggestion':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        $body = json_decode(file_get_contents('php://input'), true);
        $a    = trim((string)($body['songIdA'] ?? ''));
        $b    = trim((string)($body['songIdB'] ?? ''));
        $reason = trim((string)($body['reason'] ?? ''));
        if ($a === '' || $b === '' || $a === $b) {
            http_response_code(400);
            echo json_encode(['error' => 'songIdA and songIdB are required and must differ.']);
            break;
        }
        /* Canonicalise: SongIdA < SongIdB lexicographically, matching
           the build-script invariant. */
        if ($a > $b) { [$a, $b] = [$b, $a]; }

        try {
            $db = getDbMysqli();
            $dismissedBy = isset($currentUser['id']) ? (int)$currentUser['id'] : null;
            $stmt = $db->prepare(
                'INSERT INTO tblSongLinkSuggestionsDismissed (SongIdA, SongIdB, DismissedBy, Reason)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE Reason = VALUES(Reason),
                                         DismissedBy = VALUES(DismissedBy),
                                         DismissedAt = CURRENT_TIMESTAMP'
            );
            $stmt->bind_param('ssis', $a, $b, $dismissedBy, $reason);
            $stmt->execute();
            $stmt->close();

            /* Drop the matching pending suggestion so it disappears
               from every consumer immediately. */
            $del = $db->prepare(
                'DELETE FROM tblSongLinkSuggestions WHERE SongIdA = ? AND SongIdB = ?'
            );
            $del->bind_param('ss', $a, $b);
            $del->execute();
            $del->close();

            echo json_encode(['success' => true]);
        } catch (\Throwable $e) {
            error_log('[iHymns Editor] dismiss_song_link_suggestion failed: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Failed to dismiss suggestion.']);
        }
        break;

    /* -----------------------------------------------------------------
     * SAVE_SONG — Write a single song's data (#394)
     *
     * UPSERT of one song + its child rows (writers/composers/components)
     * plus an audit row in tblSongRevisions (#400). Much cheaper than
     * the full-corpus `save` action and safe to call from the editor's
     * debounced auto-save every few seconds.
     *
     * Body: a single song object matching the data/songs.json shape.
     * ----------------------------------------------------------------- */
    case 'save_song':
        /* #1200 — the whole-song save now lives in the shared editorSaveSongCore()
           so the legacy api.php and the v2 api2.php run the SAME primary save path
           (CLAUDE.md modularity rule — no forked save logic). The core returns the
           HTTP status + JSON body; this endpoint emits it in its house style. */
        require_once __DIR__ . '/save_song_core.php';
        /* #1601 — a song with no history gets its original saved first, as in api2.php. The closure
           keeps api2.php's own variables out of this file's. */
        try {
            (static function (): void {
                define('IHYMNS_ED2_LIBRARY', true);
                require_once __DIR__ . DIRECTORY_SEPARATOR . 'api2.php';
                $sent = json_decode(file_get_contents('php://input') ?: '', true);
                ed2_baselineBeforeWrite(getDbMysqli(), 'save_song', is_array($sent) ? $sent : [], []);
            })();
        } catch (\Throwable $e) {
            logActivityError('song.revision.baseline', 'song', '', $e);
            http_response_code(500);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['reason' => 'baseline_copy_failed', 'error' => 'A copy of the song as it is now could not be saved first, so nothing was changed.']);
            break;
        }
        $r = editorSaveSongCore();
        http_response_code($r['status']);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($r['body']);
        break;

    /* -----------------------------------------------------------------
     * SONG_TAGS (#496) — return the tags currently assigned to a song
     *
     * GET parameters:
     *   id — song id (e.g. CP-0001)
     *
     * Response: { tags: [{id, name, slug, description}, ...] }
     *
     * Used by the editor's Tags tab to render the per-song chip list
     * when a song is selected.
     * ----------------------------------------------------------------- */
    case 'song_tags':
        $songId = trim((string)($_GET['id'] ?? ''));
        if ($songId === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Song id is required.']);
            break;
        }
        try {
            $db = getDbMysqli();
            $stmt = $db->prepare(
                'SELECT t.Id AS id, t.Name AS name, t.Slug AS slug,
                        t.Description AS description
                 FROM tblSongTagMap m
                 JOIN tblSongTags t ON t.Id = m.TagId
                 WHERE m.SongId = ?
                 ORDER BY t.Name ASC'
            );
            $stmt->bind_param('s', $songId);
            $stmt->execute();
            $result = $stmt->get_result();
            $tags = [];
            while ($row = $result->fetch_assoc()) {
                $row['id'] = (int)$row['id'];
                $tags[] = $row;
            }
            $stmt->close();
            echo json_encode(['tags' => $tags]);
        } catch (\Throwable $e) {
            error_log('[editor song_tags] ' . $e->getMessage());
            echo json_encode(['tags' => []]);
        }
        break;

    /* -----------------------------------------------------------------
     * TAG_SEARCH (#496) — autocomplete for existing tag names
     *
     * GET parameters:
     *   q — partial name, case-insensitive substring match (optional;
     *       if empty, returns the most-used tags — useful for the
     *       "start typing" empty-state list)
     *   limit — max 20 suggestions (default 10)
     *
     * Response: { suggestions: [{id, name, slug, usage}, ...] }
     *   usage — number of songs currently carrying this tag, so popular
     *           tags sort first and admins don't accidentally coin a
     *           near-duplicate of an existing one.
     * ----------------------------------------------------------------- */
    case 'tag_search':
        $q     = trim((string)($_GET['q'] ?? ''));
        $limit = max(1, min(20, (int)($_GET['limit'] ?? 10)));
        try {
            $db = getDbMysqli();
            if ($q === '') {
                $sql = 'SELECT t.Id AS id, t.Name AS name, t.Slug AS slug,
                               COUNT(m.TagId) AS usage
                        FROM tblSongTags t
                        LEFT JOIN tblSongTagMap m ON m.TagId = t.Id
                        GROUP BY t.Id
                        ORDER BY usage DESC, t.Name ASC
                        LIMIT ?';
                $stmt = $db->prepare($sql);
                $stmt->bind_param('i', $limit);
            } else {
                $like = '%' . $q . '%';
                $sql = 'SELECT t.Id AS id, t.Name AS name, t.Slug AS slug,
                               COUNT(m.TagId) AS usage
                        FROM tblSongTags t
                        LEFT JOIN tblSongTagMap m ON m.TagId = t.Id
                        WHERE t.Name LIKE ?
                        GROUP BY t.Id
                        ORDER BY usage DESC, t.Name ASC
                        LIMIT ?';
                $stmt = $db->prepare($sql);
                $stmt->bind_param('si', $like, $limit);
            }
            $stmt->execute();
            $result = $stmt->get_result();
            $suggestions = [];
            while ($row = $result->fetch_assoc()) {
                $suggestions[] = [
                    'id'    => (int)$row['id'],
                    'name'  => $row['name'],
                    'slug'  => $row['slug'],
                    'usage' => (int)$row['usage'],
                ];
            }
            $stmt->close();
            echo json_encode(['suggestions' => $suggestions]);
        } catch (\Throwable $e) {
            error_log('[editor tag_search] ' . $e->getMessage());
            echo json_encode(['suggestions' => []]);
        }
        break;

    /* -----------------------------------------------------------------
     * POST api.php?action=bulk_tag   (#399)
     * Add and/or remove a set of tag names across a list of songs.
     * Body: { songIds: [...], add: [tagNames], remove: [tagNames] }
     * Response: { songsAffected, added, removed }
     * ----------------------------------------------------------------- */
    case 'bulk_tag':
        /* @disabled-visible: admin editor API (#1765) — bulk tag write over the
           selected songs regardless of their book's public disabled state. */
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST required.']);
            break;
        }
        $rawBody = file_get_contents('php://input');
        $payload = json_decode($rawBody ?: '', true);
        if (!is_array($payload) || !isset($payload['songIds']) || !is_array($payload['songIds'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing songIds array.']);
            break;
        }
        $songIds = array_values(array_filter(array_map('strval', $payload['songIds']), function ($id) {
            return $id !== '' && preg_match('/^[A-Za-z0-9_-]{1,32}$/', $id);
        }));
        /* `bulk_edit_songs` entitlement — but ONLY for a genuinely bulk call
           (#1590, entitlement truth-up E1).
           ELI5: tagging one song is not a bulk edit, so the "Bulk-edit songs"
           permission should not decide whether you can do it.
           Detail: this endpoint is shaped for many songs, but the legacy editor's
           only two callers (editor.js addSongTag / removeSongTag) pass a SINGLE
           id — it is how a curator adds one tag chip to the song in front of
           them. Gating that on `bulk_edit_songs` would mean an operator revoking
           bulk editing also silently broke single-song tagging, i.e. the
           checkbox would not do what its label says. The >1 test keeps the gate
           honest, and is a no-op for both shipped callers.
           EQUIVALENCE: the file-level gate at :47 requires editor+, and the
           default `bulk_edit_songs` map is now exactly {editor, admin,
           global_admin} (aligned to reality — see includes/entitlements.php), so
           no role loses access today. */
        if (count($songIds) > 1
            && !userHasEntitlement('bulk_edit_songs', $currentUser['role'] ?? null)) {
            http_response_code(403);
            echo json_encode(['error' => 'The bulk_edit_songs entitlement is required to tag more than one song at a time.']);
            break;
        }
        $addTags = is_array($payload['add'] ?? null) ? $payload['add'] : [];
        $remTags = is_array($payload['remove'] ?? null) ? $payload['remove'] : [];
        /* Tag normalisation (#762):
           - trim
           - collapse internal whitespace runs to single spaces
           - cap at 50 chars (matches tblSongTags.Name VARCHAR(50))
           - Title-Case so 'worship' / 'WORSHIP' / 'Worship' all resolve
             to the same canonical 'Worship' row, both for matching
             (case-insensitive in DB collation, but defensive on PHP
             side too) and for storage / display. */
        $normaliseTag = function ($name) {
            $trimmed = trim((string)$name);
            $trimmed = preg_replace('/\s+/u', ' ', $trimmed);
            if ($trimmed === null || $trimmed === '') return null;
            $titled = mb_convert_case($trimmed, MB_CASE_TITLE_SIMPLE, 'UTF-8');
            return mb_substr($titled, 0, 50);
        };
        $addTags = array_values(array_unique(array_filter(array_map($normaliseTag, $addTags))));
        $remTags = array_values(array_unique(array_filter(array_map($normaliseTag, $remTags))));

        if (empty($songIds) || (empty($addTags) && empty($remTags))) {
            http_response_code(400);
            echo json_encode(['error' => 'No valid songIds or tag changes supplied.']);
            break;
        }

        $totalAdded = 0;
        $totalRemoved = 0;
        $missingSongs   = []; /* IDs the client sent that aren't in tblSongs (FK would fail) */
        $alreadyTagged  = []; /* (songId, tagName) pairs the request was a no-op for (duplicate PK) */
        try {
            $db = getDbMysqli();
            $db->begin_transaction();

            /* Pre-validate songIds against tblSongs so a missing row
               surfaces as a real diagnostic instead of being
               silently swallowed by INSERT IGNORE downstream
               (which would just bump affected_rows=0 and trigger the
               misleading "Save the song first" toast even when the
               song WAS saved but its persisted SongId differs from
               the editor's local copy). #960-follow-up */
            if (!empty($songIds)) {
                /* @deleted-visible: write-path FK pre-check (#1694) — tagging a
                   hidden row is harmless and restore-preserving; filtering here
                   would misreport a real row as "missing" mid-save. */
                $place      = implode(',', array_fill(0, count($songIds), '?'));
                $checkStmt  = $db->prepare("SELECT SongId FROM tblSongs WHERE SongId IN ($place)");
                $checkStmt->bind_param(str_repeat('s', count($songIds)), ...$songIds);
                $checkStmt->execute();
                $found = [];
                $res   = $checkStmt->get_result();
                while ($r = $res->fetch_assoc()) { $found[$r['SongId']] = true; }
                $checkStmt->close();
                foreach ($songIds as $sid) {
                    if (!isset($found[$sid])) { $missingSongs[] = $sid; }
                }
            }

            /* Resolve / create tag rows for each ADD name. Keep a map of
               Name -> Id so we can insert mapping rows. The
               ON DUPLICATE KEY clause now also pulls the existing
               row's Name up to the new (Title-Cased) form via
               VALUES(Name) — so a curator who lands on an existing
               row whose stored Name is non-canonical (e.g. "worship"
               from before #762) re-canonicalises it on the next
               upsert without a separate backfill round-trip. */
            $addIds = [];
            foreach ($addTags as $name) {
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
                $slug = trim($slug, '-');
                if ($slug === '') { continue; }
                $stmt = $db->prepare(
                    'INSERT INTO tblSongTags (Name, Slug) VALUES (?, ?) ' .
                    'ON DUPLICATE KEY UPDATE Id = LAST_INSERT_ID(Id), Name = VALUES(Name)'
                );
                $stmt->bind_param('ss', $name, $slug);
                $stmt->execute();
                $addIds[$name] = (int)$db->insert_id;
                $stmt->close();
            }

            /* Insert mapping rows (ignore duplicates). Skip songIds
               we already know are missing from tblSongs — INSERT
               IGNORE would just no-op on them and inflate the false
               "tag couldn't be applied" hit. TaggedBy is bound as a
               nullable INT (not 0) so a request from a session with
               no resolved user id doesn't trip fk_TagMap_User on
               servers where Id=0 doesn't exist. */
            if (!empty($addIds) && !empty($songIds)) {
                $userId    = isset($currentUser['id']) ? (int)$currentUser['id'] : null;
                $stmt      = $db->prepare(
                    'INSERT IGNORE INTO tblSongTagMap (SongId, TagId, TaggedBy) VALUES (?, ?, ?)'
                );
                /* Reverse-lookup so a 0-affected-rows result can be
                   reported back to the client as "this song already
                   has this tag" instead of the generic save-first
                   toast. */
                $tagNameById = array_flip($addIds);
                foreach ($songIds as $sid) {
                    if (in_array($sid, $missingSongs, true)) continue;
                    foreach ($addIds as $tagId) {
                        $stmt->bind_param('sii', $sid, $tagId, $userId);
                        $stmt->execute();
                        if ($db->affected_rows > 0) {
                            $totalAdded++;
                        } else {
                            $alreadyTagged[] = [
                                'songId'  => $sid,
                                'tagName' => $tagNameById[$tagId] ?? (string)$tagId,
                            ];
                        }
                    }
                }
                $stmt->close();
            }

            /* Remove mapping rows. Resolve tag Ids by Name first (only
               delete if the tag exists — names that don't match anything
               are silently ignored). The Name comparison runs through
               the column's utf8mb4_unicode_ci collation so a curator
               removing 'worship' still hits the canonical 'Worship'
               row (the input here is already Title-Cased by
               $normaliseTag, but case-folded matching is the right
               default for any future caller). */
            if (!empty($remTags) && !empty($songIds)) {
                $remIds = [];
                $nameStmt = $db->prepare('SELECT Id FROM tblSongTags WHERE Name = ? LIMIT 1');
                foreach ($remTags as $name) {
                    $nameStmt->bind_param('s', $name);
                    $nameStmt->execute();
                    $row = $nameStmt->get_result()->fetch_assoc();
                    if ($row) { $remIds[] = (int)$row['Id']; }
                }
                $nameStmt->close();
                if (!empty($remIds)) {
                    $delStmt = $db->prepare(
                        'DELETE FROM tblSongTagMap WHERE SongId = ? AND TagId = ?'
                    );
                    foreach ($songIds as $sid) {
                        foreach ($remIds as $tagId) {
                            $delStmt->bind_param('si', $sid, $tagId);
                            $delStmt->execute();
                            $totalRemoved += $db->affected_rows > 0 ? 1 : 0;
                        }
                    }
                    $delStmt->close();
                }
            }

            $db->commit();
            echo json_encode([
                'songsAffected' => count($songIds),
                'added'         => $totalAdded,
                'removed'       => $totalRemoved,
                /* #960-follow-up — diagnostics so the client can
                   tell apart the three "0 added" failure modes
                   (song missing in DB / already tagged / nothing
                   asked for) instead of falling back to a generic
                   "Save the song first" toast. Empty arrays when
                   nothing went wrong. */
                'missingSongs'  => $missingSongs,
                'alreadyTagged' => $alreadyTagged,
            ]);
        } catch (\Throwable $e) {
            if (isset($db) && $db instanceof mysqli) {
                try { $db->rollback(); } catch (\Throwable $_) {}
            }
            http_response_code(500);
            error_log('[editor bulk_tag] ' . $e->getMessage());
            echo json_encode(['error' => 'Failed to apply bulk tag changes. Check server logs.']);
        }
        break;

    /* -----------------------------------------------------------------
     * GET api.php?action=list_revisions&songId=X   (#400)
     * Returns revision rows for a single song, newest first.
     * Response: { revisions: [{id, action, createdAt, userId, username, previousData, newData}, ...] }
     * ----------------------------------------------------------------- */
    case 'list_revisions':
        $songId = (string)($_GET['songId'] ?? '');
        if ($songId === '' || !preg_match('/^[A-Za-z0-9_-]{1,32}$/', $songId)) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing or invalid songId.']);
            break;
        }
        $limit = (int)($_GET['limit'] ?? 50);
        if ($limit < 1 || $limit > 200) { $limit = 50; }
        try {
            $db = getDbMysqli();
            $stmt = $db->prepare(
                'SELECT r.Id, r.Action, r.CreatedAt, r.UserId, u.Username,
                        r.PreviousData, r.NewData
                   FROM tblSongRevisions r
                   LEFT JOIN tblUsers u ON u.Id = r.UserId
                  WHERE r.SongId = ?
                  ORDER BY r.CreatedAt DESC, r.Id DESC
                  LIMIT ?'
            );
            $stmt->bind_param('si', $songId, $limit);
            $stmt->execute();
            $res = $stmt->get_result();
            $rows = [];
            while ($r = $res->fetch_assoc()) {
                $rows[] = [
                    'id'           => (int)$r['Id'],
                    'action'       => $r['Action'],
                    'createdAt'    => $r['CreatedAt'],
                    'userId'       => $r['UserId'] !== null ? (int)$r['UserId'] : null,
                    'username'     => $r['Username'],
                    'previousData' => $r['PreviousData'] !== null ? json_decode($r['PreviousData'], true) : null,
                    'newData'      => $r['NewData']      !== null ? json_decode($r['NewData'],      true) : null,
                ];
            }
            $stmt->close();
            echo json_encode(['revisions' => $rows]);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[editor list_revisions] ' . $e->getMessage());
            echo json_encode(['error' => 'Failed to load revisions. Check server logs.']);
        }
        break;

    /* -----------------------------------------------------------------
     * POST api.php?action=restore_revision   (#400)
     * Restore a song to the PreviousData snapshot of the given revision.
     * Body: { revisionId: N }
     * Writes a NEW revision row with Action='restore' capturing the
     * before/after pair so the audit log stays linear. The tblSongs
     * row and its dependent rows (tblSongComponents, tblSongTagMap is
     * untouched — tags are not serialised in the revision JSON) are
     * replaced via the same code path save_song uses.
     * ----------------------------------------------------------------- */
    case 'restore_revision':
        /* @disabled-visible: admin editor API (#1765) — revision restore loads the
           song row regardless of its book's public disabled state. */
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST required.']);
            break;
        }
        $rawBody = file_get_contents('php://input');
        $payload = json_decode($rawBody ?: '', true);
        $revisionId = (int)($payload['revisionId'] ?? 0);
        if ($revisionId <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing revisionId.']);
            break;
        }
        try {
            $db = getDbMysqli();
            $sel = $db->prepare('SELECT SongId, PreviousData, NewData FROM tblSongRevisions WHERE Id = ? LIMIT 1');
            $sel->bind_param('i', $revisionId);
            $sel->execute();
            $row = $sel->get_result()->fetch_assoc();
            $sel->close();
            if (!$row) {
                http_response_code(404);
                echo json_encode(['error' => 'Revision not found.']);
                break;
            }
            $songId = (string)$row['SongId'];
            /* We restore to PreviousData — the state the song was in
               BEFORE this revision was created. That's what a user
               means when they click "Restore this version" on a row
               that represents a change they want to undo. */
            $restorePayload = $row['PreviousData'] !== null
                ? json_decode($row['PreviousData'], true)
                : null;
            if (!is_array($restorePayload)) {
                http_response_code(409);
                echo json_encode(['error' => 'This revision has no prior state to restore (likely the initial create).']);
                break;
            }

            /* #1743 — three snapshot shapes coexist in tblSongRevisions.NewData
               (and, since #1743-C2, chained PreviousData can now legitimately be
               any of them): (1) editor-payload lowercase-keys {id,title,...}; (2)
               v2 full-snapshot {song:{<Uppercase tblSongs row>}, components,
               credits, tags, links} (ed2_buildSongSnapshot()); (3) bare
               tblSongs-row Uppercase keys. This restore's scalar path below
               only understands shapes (1)/(3) — Uppercase 'Title' present at the
               top level. Unwrap shape (2) the same way ed2_applySongSnapshot()
               does at api2.php ~:1604 ($songRow = $snap['song'] ?? $snap) so a
               chained v2 full snapshot restores its scalars through the
               existing isset($restorePayload['Title']) path below unchanged. */
            if (is_array($restorePayload['song'] ?? null)) {
                $restorePayload = $restorePayload['song'];
            }

            /* #1743 — shape guard. Before this guard, an editor-payload-shaped
               (shape 1, lowercase 'title') PreviousData silently skipped the
               entire scalar UPDATE below (isset($restorePayload['Title']) is
               false for lowercase keys) yet the endpoint still answered
               ok:true — a rule #30/#33 silent-no-op: the caller is told the
               restore succeeded and nothing was written. Close that hole with
               an honest 409 instead of a false success. */
            if (!isset($restorePayload['Title'])) {
                http_response_code(409);
                echo json_encode(['error' => "This revision's snapshot is stored in the v2 editor format and cannot be restored here — use the v2 editor's Revisions tab."]);
                break;
            }

            /* Capture the current state so the new revision row's
               PreviousData matches reality (not the stale PreviousData
               from the chosen row). */
            /* @deleted-visible: revision-restore snapshot capture (#1694) —
               repairing a hidden song's data must keep working; the editor's
               LISTS go dark instead (restore-first workflow). */
            $cur = $db->prepare('SELECT * FROM tblSongs WHERE SongId = ? LIMIT 1');
            $cur->bind_param('s', $songId);
            $cur->execute();
            $currentRow = $cur->get_result()->fetch_assoc();
            $cur->close();

            $db->begin_transaction();

            /* Minimal rewrite: update tblSongs fields directly from the
               restore payload. The payload was serialised from tblSongs
               by save_song, so column names match 1:1 for the core row.
               Components table is replaced from the lyrics text when
               the restore payload carries one; otherwise we leave
               components alone (safer than wiping them on a partial). */
            if (isset($restorePayload['Title'])) {
                $title = (string)$restorePayload['Title'];
                /* Same NULL/''/'0'/0 normalisation as save_song (#797).
                   A revision row whose stored Number is 0 (legacy data
                   from before the convention was enforced) restores to
                   NULL — round-tripping the 0 would defeat the fix. */
                $rawRestoreNumber = $restorePayload['Number'] ?? null;
                $number = ($rawRestoreNumber === null || $rawRestoreNumber === '' || (int)$rawRestoreNumber <= 0)
                    ? null
                    : (int)$rawRestoreNumber;
                $verified = (int)($restorePayload['Verified']           ?? 0);
                $lyricsPD = (int)($restorePayload['LyricsPublicDomain'] ?? 0);
                $musicPD  = (int)($restorePayload['MusicPublicDomain']  ?? 0);
                $hasAudio = (int)($restorePayload['HasAudio']           ?? 0);
                $hasSheet = (int)($restorePayload['HasSheetMusic']      ?? 0);
                $lyrics   = (string)($restorePayload['LyricsText']      ?? '');
                $copyr    = (string)($restorePayload['Copyright']       ?? '');
                $ccli     = (string)($restorePayload['CCLI']            ?? '');
                /* #1679 — SongbookAbbr is NOT restored (the v2 restore path,
                   ed2_applySongSnapshot(), makes the same exclusion for the same
                   reason).

                   ELI5: putting the old words back must not also pick the song up
                   and drop it into a songbook it has since left.

                   Detail: the abbreviation IS the SongId prefix (rule #27). This
                   restore writes SCALARS only — it cannot re-key the id, cascade
                   the ~25 FK children or write the permalink redirect — so
                   restoring an old abbreviation would leave the id claiming one
                   book and the column another: exactly the mismatch #1679 exists
                   to remove, produced as a SIDE EFFECT of an action aimed at the
                   lyrics. A restore keeps the song's current home; moving books is
                   an explicit act that funnels through songRelocate(). */
                /* #2280 — a restore never confirms public domain; keep the stamp only if
                   the flag is unchanged (the ONE core, includes/pd_confirm.php). */
                require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'pd_confirm.php';
                $pdRestorePrev = pdConfirmFlagsFor($db, $songId);
                $upd = $db->prepare(
                    'UPDATE tblSongs SET Title=?, Number=?, Verified=?,
                        LyricsPublicDomain=?, MusicPublicDomain=?, HasAudio=?,
                        HasSheetMusic=?, LyricsText=?, Copyright=?, CCLI=?
                     WHERE SongId=?'
                );
                $upd->bind_param(
                    'siiiiiissss',
                    $title, $number, $verified, $lyricsPD, $musicPD, $hasAudio,
                    $hasSheet, $lyrics, $copyr, $ccli, $songId
                );
                $upd->execute();
                $upd->close();
                pdConfirmReconcileAfterFlagWrite($db, $songId, $pdRestorePrev, null, false);

                /* #1039 Part A — a restore is a LyricsText + Title write funnel:
                   fold the restored values into the search mirror (and repair
                   NormalizedTitle, which this v1 restore path never maintained)
                   in the SAME transaction. Dormant + fail-open no-op when the
                   fold schema isn't live. */
                require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'search_fold.php';
                searchFoldSyncSong($db, $songId, $title, $lyrics);
            }

            /* Log the restore as its own revision row so the audit
               trail stays linear. */
            $editor = getCurrentUser();
            $userId = $editor['id'] ?? null;
            $userIdParam = $userId !== null ? (int)$userId : null;
            $prevJson = $currentRow ? json_encode($currentRow, JSON_UNESCAPED_UNICODE) : null;
            $newJson = json_encode($restorePayload, JSON_UNESCAPED_UNICODE);
            $action = 'restore';
            $rev = $db->prepare(
                'INSERT INTO tblSongRevisions
                    (SongId, UserId, Action, PreviousData, NewData, Status, ReviewNote)
                 VALUES (?, ?, ?, ?, ?, "approved", ?)'
            );
            $note = 'Restored from revision #' . $revisionId;
            $rev->bind_param('sissss', $songId, $userIdParam, $action, $prevJson, $newJson, $note);
            $rev->execute();
            $newRevId = (int)$db->insert_id;
            $rev->close();

            $db->commit();

            /* #1862 — the restore above keeps writing the SNAPSHOT's own
               HasAudio/HasSheetMusic scalars (a restore should reproduce the
               snapshot) — then live media truth immediately re-wins via a
               post-commit recompute, same "restore keeps the snapshot, then
               truth wins" contract v2's revision_restore uses. Also
               recomputes the PD-suggestion denorm, since a restore can
               reintroduce/remove credits. Both own their failure boundary,
               neither ever throws. */
            songMediaRecomputeFlags($db, $songId);
            pdRecomputeForSong($db, $songId);

            echo json_encode([
                'ok'            => true,
                'songId'        => $songId,
                'newRevisionId' => $newRevId,
            ]);
        } catch (\Throwable $e) {
            if (isset($db) && $db instanceof mysqli) {
                try { $db->rollback(); } catch (\Throwable $_) {}
            }
            http_response_code(500);
            error_log('[editor restore_revision] ' . $e->getMessage());
            echo json_encode(['error' => 'Failed to restore revision. Check server logs.']);
        }
        break;

    /* -----------------------------------------------------------------
     * CREDIT_SEARCH (#495) — live-search distinct credit names
     *
     * GET parameters:
     *   q    — partial name, case-insensitive substring match
     *   kind — writer | composer | arranger | adaptor | translator | any
     *          (default: any; "any" unions all five tables so the same
     *          canonical spelling is surfaced regardless of which role
     *          the user is typing into)
     *   limit — max 50 suggestions (default 20)
     *
     * Returns: { suggestions: [{name, usage, kinds:["writer",...]}, ...] }
     *   * usage — total song-count across the chosen kind(s), so popular
     *             spellings sort first.
     *   * kinds — which tables the name appears in; useful for the UI
     *             to signal "this name is already used as an arranger".
     * ----------------------------------------------------------------- */
    case 'credit_search':
        $q     = trim((string)($_GET['q'] ?? ''));
        $kind  = strtolower(trim((string)($_GET['kind'] ?? 'any')));
        $limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));

        if ($q === '' || strlen($q) < 1) {
            echo json_encode(['suggestions' => []]);
            break;
        }

        $kindToTable = [
            'writer'     => 'tblSongWriters',
            'composer'   => 'tblSongComposers',
            'arranger'   => 'tblSongArrangers',
            'adaptor'    => 'tblSongAdaptors',
            'translator' => 'tblSongTranslators',
        ];

        $tablesToSearch = $kind === 'any'
            ? $kindToTable
            : (isset($kindToTable[$kind]) ? [$kind => $kindToTable[$kind]] : []);

        if (empty($tablesToSearch)) {
            http_response_code(400);
            echo json_encode(['error' => 'Unknown kind. Use writer|composer|arranger|adaptor|translator|any.']);
            break;
        }

        try {
            $db   = getDbMysqli();
            $like = '%' . $q . '%';

            /* Build a UNION ALL across the selected tables, grouping by
               name so the same "Fanny Crosby" from three different
               tables collapses to a single suggestion with a combined
               song count and the list of kinds it appears in. */
            $unionParts = [];
            $params     = [];
            $types      = '';
            foreach ($tablesToSearch as $kindLabel => $table) {
                $unionParts[] = "SELECT Name, '{$kindLabel}' AS kindLabel, COUNT(*) AS cnt
                                 FROM {$table}
                                 WHERE Name LIKE ?
                                 GROUP BY Name";
                $params[] = $like;
                $types   .= 's';
            }
            /* When the caller searches "any" role (the default for the
               editor's chip autocomplete), also surface registry rows
               from tblMusicians — pre-registered names that no song
               currently cites still need to be selectable. The
               synthesized 'registry' kindLabel collapses via the outer
               GROUP BY, so a registry-only name lands as a single
               suggestion with usage=0. The role-specific searches
               (kind=writer / composer / etc.) intentionally exclude
               the registry — those callers want to know how this
               person is currently credited, not whether their name
               exists in the catalogue. (#545) */
            if ($kind === 'any') {
                $unionParts[] = "SELECT Name, 'registry' AS kindLabel, 0 AS cnt
                                 FROM tblMusicians
                                 WHERE Name LIKE ?";
                $params[] = $like;
                $types   .= 's';

                /* AKA / aliases — when the typed query matches an alias,
                   surface the CANONICAL parent name (not the alias) so
                   clicking the suggestion still chips in the canonical
                   form. The 'alias' kindLabel signals to the client UI
                   that this row was matched via an alternative name —
                   the chip can render a small "via AKA: <alias>" hint
                   if it wants. Schema-tolerant: silently skipped on
                   installs where tblMusicianAliases isn't present. */
                require_once dirname(dirname(__DIR__)) . '/includes/musician_helpers.php';
                if (musicianAliasesTableExists($db)) {
                    $unionParts[] = "SELECT cp.Name, 'alias' AS kindLabel, 0 AS cnt
                                     FROM tblMusicianAliases a
                                     JOIN tblMusicians cp ON cp.Id = a.MusicianId
                                     WHERE a.Name LIKE ?";
                    $params[] = $like;
                    $types   .= 's';
                }
            }
            /* `usage` is a MySQL reserved word, so backtick it explicitly
               to avoid any edge-case parser drift between server versions
               or strict-mode configurations. (#593)

               #960 — when the FirstNames/Surname/Suffix columns from
               PR #935 exist, LEFT JOIN tblMusicians so a
               registry-matched name surfaces its structured parts in
               the response. The chip-list editor uses these to
               populate all three inputs on suggestion click,
               preferring curated parts over a client-side decompose
               of the composed Name. Pre-migration installs return
               NULLs and the client falls back to decomposing. */
            require_once dirname(dirname(__DIR__)) . '/includes/musician_helpers.php';
            $partsCols = musicianNamePartsColumnsExist($db);
            $partsSelect  = $partsCols
                ? ', cp.FirstNames AS first_names, cp.Surname AS surname, cp.Suffix AS suffix'
                : '';
            $partsJoin    = $partsCols
                ? 'LEFT JOIN tblMusicians cp ON cp.Name = u.Name'
                : '';
            /* ONLY_FULL_GROUP_BY requires every non-aggregated select
               column to appear in GROUP BY. Group on the raw column
               refs (not the aliased forms). */
            $partsGroupBy = $partsCols
                ? ', cp.FirstNames, cp.Surname, cp.Suffix'
                : '';
            $sql = "SELECT u.Name, GROUP_CONCAT(DISTINCT u.kindLabel) AS kinds, SUM(u.cnt) AS `usage`{$partsSelect}
                    FROM (" . implode(' UNION ALL ', $unionParts) . ") u
                    {$partsJoin}
                    GROUP BY u.Name{$partsGroupBy}
                    ORDER BY `usage` DESC, u.Name ASC
                    LIMIT ?";
            $types   .= 'i';
            $params[] = $limit;

            $stmt = $db->prepare($sql);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $res = $stmt->get_result();
            $suggestions = [];
            while ($row = $res->fetch_assoc()) {
                $entry = [
                    'name'  => $row['Name'],
                    'usage' => (int)$row['usage'],
                    'kinds' => $row['kinds'] !== null ? explode(',', $row['kinds']) : [],
                ];
                if ($partsCols) {
                    /* Only emit parts keys when the registry row actually
                       had any — keeps the payload light and lets the
                       client choose between server parts and a
                       client-side decompose. */
                    if (($row['first_names'] ?? '') !== '' || ($row['surname'] ?? '') !== '' || ($row['suffix'] ?? '') !== '') {
                        $entry['first']   = (string)($row['first_names'] ?? '');
                        $entry['surname'] = (string)($row['surname']     ?? '');
                        $entry['suffix']  = (string)($row['suffix']      ?? '');
                    }
                }
                $suggestions[] = $entry;
            }
            $stmt->close();
            echo json_encode(['suggestions' => $suggestions]);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[editor credit_search] ' . $e->getMessage());
            echo json_encode(['error' => 'Credit search failed.']);
        }
        break;

    /* -----------------------------------------------------------------
     * USER_SEARCH (#498) — live-search users by display name / username
     *
     * Used by the /manage/restrictions name-first picker to resolve a
     * human-friendly user label ("Lance Manasse · @admin") to the
     * canonical tblUsers.Id on save. Admin-gated like every endpoint
     * in this file.
     *
     * GET parameters:
     *   q     — partial match against DisplayName OR Username (LIKE %q%)
     *   limit — max 20 suggestions (default 10)
     *
     * Response: { suggestions: [{id, label, hint}, ...] }
     * ----------------------------------------------------------------- */
    case 'user_search':
        $q     = trim((string)($_GET['q'] ?? ''));
        $limit = max(1, min(20, (int)($_GET['limit'] ?? 10)));
        if ($q === '') {
            echo json_encode(['suggestions' => []]);
            break;
        }
        try {
            $db = getDbMysqli();
            $like = '%' . $q . '%';
            $stmt = $db->prepare(
                'SELECT Id, DisplayName, Username, Role
                 FROM tblUsers
                 WHERE DisplayName LIKE ? OR Username LIKE ?
                 ORDER BY DisplayName ASC
                 LIMIT ?'
            );
            $stmt->bind_param('ssi', $like, $like, $limit);
            $stmt->execute();
            $res = $stmt->get_result();
            $suggestions = [];
            while ($row = $res->fetch_assoc()) {
                $suggestions[] = [
                    'id'    => (int)$row['Id'],
                    'label' => $row['DisplayName'] ?: $row['Username'],
                    'hint'  => '@' . $row['Username'] . ' · ' . $row['Role'],
                ];
            }
            $stmt->close();
            echo json_encode(['suggestions' => $suggestions]);
        } catch (\Throwable $e) {
            error_log('[editor user_search] ' . $e->getMessage());
            echo json_encode(['suggestions' => []]);
        }
        break;

    /* -----------------------------------------------------------------
     * ORG_SEARCH (#498) — live-search organisations by name
     * ----------------------------------------------------------------- */
    case 'org_search':
        $q     = trim((string)($_GET['q'] ?? ''));
        $limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));
        try {
            $db = getDbMysqli();
            if ($q === '') {
                $stmt = $db->prepare(
                    'SELECT Id, Name, Slug, LicenceType FROM tblOrganisations
                     WHERE IsActive = 1
                     ORDER BY Name ASC
                     LIMIT ?'
                );
                $stmt->bind_param('i', $limit);
            } else {
                $like = '%' . $q . '%';
                $stmt = $db->prepare(
                    'SELECT Id, Name, Slug, LicenceType FROM tblOrganisations
                     WHERE IsActive = 1 AND (Name LIKE ? OR Slug LIKE ?)
                     ORDER BY Name ASC
                     LIMIT ?'
                );
                $stmt->bind_param('ssi', $like, $like, $limit);
            }
            $stmt->execute();
            $res = $stmt->get_result();
            $suggestions = [];
            while ($row = $res->fetch_assoc()) {
                $suggestions[] = [
                    'id'    => (int)$row['Id'],
                    'label' => $row['Name'],
                    'hint'  => 'licence: ' . ($row['LicenceType'] ?: 'none') . ' · slug: ' . $row['Slug'],
                ];
            }
            $stmt->close();
            echo json_encode(['suggestions' => $suggestions]);
        } catch (\Throwable $e) {
            error_log('[editor org_search] ' . $e->getMessage());
            echo json_encode(['suggestions' => []]);
        }
        break;

    /* -----------------------------------------------------------------
     * BULK_IMPORT_ZIP — bulk-load songs and songbooks from a ZIP that
     * mirrors the .SourceSongData/ folder layout (#664).
     *
     * Multipart upload, single field `zip`. The archive is expected to
     * contain one folder per songbook named "<Hymnal Name> [<ABBREV>]/"
     * holding one .txt file per song named
     * "<#> (<ABBREV>) - <Title>.txt" in the established source format
     * (title line, blank, alternating section markers + lyric blocks).
     *
     * Each parsed song is UPSERTed via _bulkImport_saveSong() — the
     * same write path used by the save_song action (tblSongs + child
     * tables + revision audit + activity log) so an imported row is
     * indistinguishable from a hand-edited one.
     *
     * Returns a JSON summary; never aborts the batch on a single bad
     * file (errors are collected and reported per-entry).
     * ----------------------------------------------------------------- */
    case 'bulk_import_zip':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        /* #1051 — opt-in title dedupe (default off = INSERT-only, backward
           compatible for direct API callers that don't send the field). */
        _bulkImport_dedupeMode((string)($_POST['dedupeMode'] ?? 'off'));
        if (!class_exists('ZipArchive')) {
            http_response_code(500);
            echo json_encode(['error' => 'Server is missing the PHP zip extension.']);
            break;
        }
        if (phpDiscardedOversizedPost($_SERVER, $_POST, $_FILES)) {
            http_response_code(413);
            echo json_encode(['error' => importServerLimitMessage()]);
            break;
        }
        if (!isset($_FILES['zip']) || ($_FILES['zip']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = $_FILES['zip']['error'] ?? UPLOAD_ERR_NO_FILE;
            $msg = 'Upload failed.';
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $msg = 'Uploaded file is larger than the server limit.';
            } elseif ($err === UPLOAD_ERR_NO_FILE) {
                $msg = 'No file received — expected a multipart upload with a "zip" field.';
            }
            http_response_code(400);
            echo json_encode(['error' => $msg, 'phpError' => $err]);
            break;
        }

        /* Hard size cap as a second line of defence in case php.ini is
           generous. 100 MB covers a full multi-hymnal CIS bundle (~1.3
           MB compressed) with three orders of magnitude of headroom. */
        $sizeBytes = (int)($_FILES['zip']['size'] ?? 0);
        $problem = importUploadProblem('zip', $sizeBytes);
        if ($problem !== null) {
            http_response_code($problem['status']);
            echo json_encode(['error' => $problem['error']]);
            break;
        }

        /* Async path (#676). Move the upload out of php's tmp dir so
           it survives the request close, create a job row, return
           {job_id} to the browser immediately, then call
           fastcgi_finish_request() to release the HTTP connection
           and continue processing in the freed worker. The browser
           polls bulk_import_status?job_id=N for live progress.

           If fastcgi_finish_request() isn't available (CLI, non-FPM
           SAPI), fall back to the synchronous path — the polling
           UI just sees status='running' flip straight to 'completed'
           in one tick. */
        $tmpPath = (string)$_FILES['zip']['tmp_name'];
        $origName = (string)($_FILES['zip']['name'] ?? 'upload.zip');
        $userId   = isset($currentUser['id']) ? (int)$currentUser['id'] : null;

        /* EasyWorship (#1058): an EW export zip carries a Songs.db (+ maybe
           SongWords.db) rather than the .SourceSongData / OpenSong / OpenLyrics
           song-file layout. Detect it and hand the whole archive to the
           EasyWorship SQLite reader instead of the per-entry loop, so an EW
           two-file export "just works" through this same Import button. */
        try {
            $ewProbe = new \ZipArchive();
            if ($ewProbe->open($tmpPath) === true) {
                $hasSongsDb = false;
                for ($zi = 0; $zi < $ewProbe->numFiles; $zi++) {
                    if (strtolower(basename((string)$ewProbe->getNameIndex($zi))) === 'songs.db') {
                        $hasSongsDb = true;
                        break;
                    }
                }
                $ewProbe->close();
                if ($hasSongsDb) {
                    $summary = _bulkImport_processEasyWorship($tmpPath, $origName);
                    if (!($summary['ok'] ?? false)) {
                        http_response_code(400);
                    } elseif (($summary['songs_created'] ?? 0) > 0) {
                        require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
                            . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                        $_maint = songbookMaintenanceRun(getDbMysqli(), 'bulk_import_zip_easyworship');
                        if ($_maint['rewritten'] > 0 || $_maint['deferred']) {
                            $summary['maintenance'] = $_maint;
                        }
                    }
                    echo json_encode($summary, JSON_UNESCAPED_UNICODE);
                    break;
                }
            }
        } catch (\Throwable $ewE) {
            error_log('[bulk_import_zip] EasyWorship probe failed: ' . $ewE->getMessage());
        }

        /* Pre-flight: tblBulkImportJobs must exist. If migrate-bulk-
           import-jobs.php hasn't run yet we fall back to the
           synchronous behaviour and the response shape stays the
           old-style summary so the existing client keeps working. */
        $jobsTableReady = false;
        try {
            $db = getDbMysqli();
            $probe = $db->prepare(
                "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
                  WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME = 'tblBulkImportJobs' LIMIT 1"
            );
            $probe->execute();
            $jobsTableReady = $probe->get_result()->fetch_row() !== null;
            $probe->close();
        } catch (\Throwable $e) {
            error_log('[bulk_import_zip] tblBulkImportJobs probe failed: ' . $e->getMessage());
        }

        if (!$jobsTableReady) {
            /* Synchronous fallback — keeps the old contract for any
               deployment that hasn't run card 3p. Mirrors the
               pre-#676 flow exactly. */
            try {
                $summary = _bulkImport_processZip($tmpPath);
                if ((int)($summary['songs_created'] ?? 0) > 0) {
                    /* Auto-maintenance: cache regen + stale-prefix
                       probe-and-fixup. The probe is cheap on a clean
                       catalogue; if it finds rows that need re-prefixing
                       (e.g. import after a pre-#997 rename), it fixes
                       them inline up to the cap, otherwise defers to
                       the explicit migration. */
                    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
                        . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                    $_maint = songbookMaintenanceRun($db, 'bulk_import_zip.sync');
                    if ($_maint['rewritten'] > 0 || $_maint['deferred']) {
                        $summary['maintenance'] = $_maint;
                    }
                }
                echo json_encode($summary, JSON_UNESCAPED_UNICODE);
            } catch (\Throwable $e) {
                http_response_code(500);
                error_log('[bulk_import_zip] ' . $e->getMessage());
                echo json_encode(['error' => 'Import failed: ' . $e->getMessage()]);
            }
            break;
        }

        /* Move the upload to a known durable spot so the temp file
           survives the request close. PHP's default upload_tmp_dir
           is supposed to survive, but `move_uploaded_file` to a
           known path inside our app dir is safer + makes cleanup
           predictable. The dir lives outside public_html so a curious
           HTTP request can't enumerate / fetch zips uploaded by
           other users. */
        $persistDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '.bulk_import_uploads';
        if (!is_dir($persistDir)) {
            @mkdir($persistDir, 0700, true);
        }
        $persistPath = $persistDir . DIRECTORY_SEPARATOR
                     . 'job-' . bin2hex(random_bytes(8))
                     . '-' . preg_replace('/[^A-Za-z0-9._-]/', '_', $origName);
        if (!@move_uploaded_file($tmpPath, $persistPath)) {
            /* move_uploaded_file fails if the upload was already
               moved or if persistDir is unwritable. Fall back to
               the sync path so the import still succeeds. */
            error_log('[bulk_import_zip] move_uploaded_file failed; falling back to sync path');
            try {
                $summary = _bulkImport_processZip($tmpPath);
                if ((int)($summary['songs_created'] ?? 0) > 0) {
                    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
                        . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                    $_maint = songbookMaintenanceRun($db, 'bulk_import_zip.sync_fallback');
                    if ($_maint['rewritten'] > 0 || $_maint['deferred']) {
                        $summary['maintenance'] = $_maint;
                    }
                }
                echo json_encode($summary, JSON_UNESCAPED_UNICODE);
            } catch (\Throwable $e) {
                http_response_code(500);
                error_log('[bulk_import_zip] sync fallback failed: ' . $e->getMessage());
                echo json_encode(['error' => 'Import failed: ' . $e->getMessage()]);
            }
            break;
        }
        @chmod($persistPath, 0600);

        /* Create the job row. */
        $jobId = null;
        try {
            $stmt = $db->prepare(
                'INSERT INTO tblBulkImportJobs
                    (UserId, Filename, TempPath, SizeBytes, Status)
                 VALUES (?, ?, ?, ?, "queued")'
            );
            $stmt->bind_param('issi', $userId, $origName, $persistPath, $sizeBytes);
            $stmt->execute();
            $jobId = (int)$db->insert_id;
            $stmt->close();
        } catch (\Throwable $e) {
            @unlink($persistPath);
            http_response_code(500);
            error_log('[bulk_import_zip] could not create job row: ' . $e->getMessage());
            echo json_encode(['error' => 'Could not start import job.']);
            break;
        }

        /* Hand the browser its tracking handle. The frontend's
           progress widget reads `job_id` and starts polling. */
        echo json_encode([
            'ok'         => true,
            'async'      => true,
            'job_id'     => $jobId,
            'status'     => 'queued',
            'poll_url'   => '/manage/editor/api?action=bulk_import_status&job_id=' . $jobId,
        ], JSON_UNESCAPED_UNICODE);

        /* Release the HTTP connection so the browser can fire its
           first poll. session_write_close so a parallel poll request
           can read the session lock; ignore_user_abort so the worker
           keeps running even if the curator closes the tab. */
        @session_write_close();
        @ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        } else {
            /* Plain CGI / mod_php — best we can do is flush the
               output and hope the worker continues. The job table
               update path still runs; the frontend just sees the
               status flip from queued → completed in one tick. */
            if (ob_get_level() > 0) {
                @ob_end_flush();
            }
            @flush();
        }

        /* Worker section — runs after the HTTP connection has been
           released to the client. Bumps Status to 'running', calls
           the existing _bulkImport_processZip on the persisted file,
           writes the summary back to the job row, deletes the temp
           file, fires a notification. Wrapped in try/catch so a
           crash leaves the row in 'failed' (with the error message)
           rather than stuck in 'running' forever. */
        try {
            /* Re-grab the DB connection — fastcgi_finish_request can
               occasionally invalidate the prior handle on some FPM
               builds. Cheap to redo. */
            $db = getDbMysqli();
            _bulkImport_jobMark($db, $jobId, 'running', ['StartedAt' => 'NOW()']);
            $summary = _bulkImport_processZip($persistPath, $db, $jobId);
            /* #906 — persist the per-songbook breakdown alongside the
               aggregate counts when the schema carries the column.
               _bulkImport_jobMark()'s schema-probe + extras-merge
               handles a pre-migration deploy gracefully (the unknown
               column is dropped from the UPDATE). */
            $completedExtras = [
                'CompletedAt'           => 'NOW()',
                'SongbooksCreatedJson'  => json_encode($summary['songbooks_created']  ?? [], JSON_UNESCAPED_UNICODE),
                'SongbooksExistingJson' => json_encode($summary['songbooks_existing'] ?? [], JSON_UNESCAPED_UNICODE),
                'SongsCreated'          => (int)($summary['songs_created'] ?? 0),
                'SongsSkippedExisting'  => (int)($summary['songs_skipped_existing'] ?? 0),
                'SongsFailed'           => (int)($summary['songs_failed'] ?? 0),
                'ErrorsJson'            => json_encode(_bulkImport_jobMessages($summary), JSON_UNESCAPED_UNICODE),
                'SkippedSongIdsJson'    => json_encode($summary['skipped_song_ids'] ?? [], JSON_UNESCAPED_UNICODE),
                'PerSongbookJson'       => json_encode($summary['per_songbook'] ?? [], JSON_UNESCAPED_UNICODE),
                'PhaseLabel'            => 'completed',
                'TempPath'              => '',
            ];
            _bulkImport_jobMark($db, $jobId, 'completed', $completedExtras);
            @unlink($persistPath);

            /* Regenerate the on-disk songs cache (#932) when the worker
               actually wrote new songs. Skipped if the import was
               all-existing or all-failed — nothing to refresh. */
            if ((int)($summary['songs_created'] ?? 0) > 0) {
                require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
                    . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                $_maint = songbookMaintenanceRun($db, 'bulk_import_zip.async');
                if ($_maint['rewritten'] > 0 || $_maint['deferred']) {
                    $summary['maintenance'] = $_maint;
                }
            }

            /* Notify the curator so they find the result on their
               next page-load even if they walked away. Best-effort —
               a tblNotifications failure must not poison the import
               result.

               #1638 — that best-effort contract is exactly the precedent the
               shared includes/notifications.php helper was built on, so this
               call site now delegates to it instead of carrying its own copy
               of the INSERT + try/catch. */
            if ($userId !== null) {
                $created  = (int)($summary['songs_created'] ?? 0);
                $skipped  = (int)($summary['songs_skipped_existing'] ?? 0);
                $failed   = (int)($summary['songs_failed'] ?? 0);
                notifyUser(
                    $db,
                    $userId,
                    'bulk_import_complete',
                    "Import finished: {$created} new, {$skipped} skipped"
                        . ($failed > 0 ? ", {$failed} failed" : ''),
                    "Bulk import of \"{$origName}\" completed.",
                    '/manage/editor/'
                );
            }

            /* #908 — top-level summary row in tblActivityLog so the
               activity-log viewer surfaces "Bulk import N: 3,321 new,
               1,137 skipped, 4 failed" entries by default. Per-failure
               rows (`import.bulk_entry_failed`) are written inside
               _bulkImport_processZip; this is the "header" admins drill
               from. Best-effort — a logActivity failure must not
               poison the import result. */
            if (function_exists('logActivity')) {
                try {
                    logActivity(
                        'import.bulk_complete',
                        'bulk_import_job',
                        (string)$jobId,
                        [
                            'filename'             => $origName,
                            'songs_created'        => (int)($summary['songs_created'] ?? 0),
                            'songs_skipped'        => (int)($summary['songs_skipped_existing'] ?? 0),
                            'songs_failed'         => (int)($summary['songs_failed'] ?? 0),
                            'songbooks_created'    => $summary['songbooks_created'] ?? [],
                            'songbooks_existing'   => $summary['songbooks_existing'] ?? [],
                            'logged_failures'      => (int)($summary['logged_failures'] ?? 0),
                            'omitted_failure_rows' => (int)($summary['omitted_failure_rows'] ?? 0),
                        ],
                        ((int)($summary['songs_failed'] ?? 0) > 0) ? 'failure' : 'success'
                    );
                } catch (\Throwable $_e) {
                    error_log('[bulk_import_zip] activity log skipped: ' . $_e->getMessage());
                }
            }
        } catch (\Throwable $e) {
            error_log('[bulk_import_zip async worker] ' . $e->getMessage());
            try {
                _bulkImport_jobMark($db, $jobId, 'failed', [
                    'CompletedAt' => 'NOW()',
                    'ErrorsJson'  => json_encode(
                        [['entry' => '', 'error' => $e->getMessage()]],
                        JSON_UNESCAPED_UNICODE
                    ),
                ]);
            } catch (\Throwable $_) { /* DB itself is unreachable */ }
            /* #908 — activity-log row for the worker-fatal case so
               admins see the failure in the audit trail. */
            if (function_exists('logActivity')) {
                try {
                    logActivity(
                        'import.bulk_worker_failed',
                        'bulk_import_job',
                        (string)$jobId,
                        ['filename' => $origName, 'error' => $e->getMessage()],
                        'error'
                    );
                } catch (\Throwable $_) { /* best-effort */ }
            }
            @unlink($persistPath);
        }
        return; /* worker is done; no further switch processing needed */

    /* -----------------------------------------------------------------
     * BULK_IMPORT_VIDEOPSALM — single-file VideoPsalm songbook import
     * (#883).
     *
     * VideoPsalm distributes whole hymnals as one .json document with
     * a top-level `Songs[]` array. The editor frontend detects that
     * shape on file pick (importJsonCorpus → VideoPsalm branch) and
     * posts the file as multipart/form-data with the `videopsalm`
     * field name. Synchronous: a whole hymnal parses in well under
     * a second, no need for the async / progress-widget machinery
     * that bulk_import_zip uses for multi-MB archives.
     *
     * Returns the same summary shape as bulk_import_zip's sync
     * fallback so the frontend's success / error handlers stay
     * format-agnostic.
     * ----------------------------------------------------------------- */
    case 'bulk_import_videopsalm':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        _bulkImport_dedupeMode((string)($_POST['dedupeMode'] ?? 'off'));  /* #1051 */
        if (phpDiscardedOversizedPost($_SERVER, $_POST, $_FILES)) {
            http_response_code(413);
            echo json_encode(['error' => importServerLimitMessage()]);
            break;
        }
        if (!isset($_FILES['videopsalm']) || ($_FILES['videopsalm']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = $_FILES['videopsalm']['error'] ?? UPLOAD_ERR_NO_FILE;
            $msg = 'Upload failed.';
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $msg = 'Uploaded file is larger than the server limit.';
            } elseif ($err === UPLOAD_ERR_NO_FILE) {
                $msg = 'No file received — expected a multipart upload with a "videopsalm" field.';
            }
            http_response_code(400);
            echo json_encode(['error' => $msg, 'phpError' => $err]);
            break;
        }

        /* Hard size cap mirrors the ZIP path's per-entry limit (5 MiB)
           — no real VideoPsalm songbook approaches this. The full
           bundle of free songbooks on the publisher's site is well
           under this size in total. */
        $sizeBytes = (int)($_FILES['videopsalm']['size'] ?? 0);
        $problem = importUploadProblem('videopsalm', $sizeBytes);
        if ($problem !== null) {
            http_response_code($problem['status']);
            echo json_encode(['error' => $problem['error']]);
            break;
        }

        try {
            $tmpPath  = (string)$_FILES['videopsalm']['tmp_name'];
            $origName = (string)($_FILES['videopsalm']['name'] ?? 'songbook.json');
            $body     = (string)file_get_contents($tmpPath);
            if ($body === '') {
                http_response_code(400);
                echo json_encode(['error' => 'Uploaded file is empty.']);
                break;
            }
            $summary = _bulkImport_processVideoPsalm($body, $origName);
            if (!($summary['ok'] ?? false)) {
                http_response_code(400);
            } elseif (($summary['songs_created'] ?? 0) > 0) {
                /* Songs were actually written — run the stale-prefix probe as a
                   belt-and-braces sweep (the songs.json cache was removed in
                   WS-J #1020, so there's nothing to regenerate). Best-effort.
                   FIX: this case never assigned $db, so the previous
                   songbookMaintenanceRun($db, …) threw a TypeError on a
                   successful import (undefined → non-nullable \mysqli param). */
                require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
                    . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                $_maint = songbookMaintenanceRun(getDbMysqli(), 'bulk_import_videopsalm');
                if ($_maint['rewritten'] > 0 || $_maint['deferred']) {
                    $summary['maintenance'] = $_maint;
                }
            }
            echo json_encode($summary, JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[bulk_import_videopsalm] ' . $e->getMessage());
            echo json_encode(['error' => 'Import failed: ' . $e->getMessage()]);
        }
        break;

    /* -----------------------------------------------------------------
     * BULK_IMPORT_PPTX — PowerPoint worship deck import (#1095).
     *   multipart field "pptx" = one .pptx deck.
     * Parses slide text + segments into songs (PptxImporter); resolves each
     * song's songbook from its "# <num>-<Songbook>" ref (existing songs dedup
     * automatically). Decks not using that layout return ok:false + a warning
     * so the frontend can offer submit-for-analysis (#1109). Same summary shape
     * as the other importers. Legacy binary .ppt is rejected with guidance.
     * ----------------------------------------------------------------- */
    case 'bulk_import_pptx':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        _bulkImport_dedupeMode((string)($_POST['dedupeMode'] ?? 'off'));
        if (phpDiscardedOversizedPost($_SERVER, $_POST, $_FILES)) {
            http_response_code(413);
            echo json_encode(['error' => importServerLimitMessage()]);
            break;
        }
        if (!isset($_FILES['pptx']) || ($_FILES['pptx']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = $_FILES['pptx']['error'] ?? UPLOAD_ERR_NO_FILE;
            $msg = ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE)
                 ? 'Uploaded file is larger than the server limit.'
                 : ($err === UPLOAD_ERR_NO_FILE ? 'No file received — expected a multipart upload with a "pptx" field.' : 'Upload failed.');
            http_response_code(400);
            echo json_encode(['error' => $msg, 'phpError' => $err]);
            break;
        }
        $problem = importUploadProblem('pptx', (int)($_FILES['pptx']['size'] ?? 0));
        if ($problem !== null) {
            http_response_code($problem['status']);
            echo json_encode(['error' => $problem['error']]);
            break;
        }
        try {
            $tmpPath  = (string)$_FILES['pptx']['tmp_name'];
            $origName = (string)($_FILES['pptx']['name'] ?? 'deck.pptx');
            /* Legacy binary .ppt is a different (OLE) format — guide the user. */
            if (preg_match('/\.ppt$/i', $origName)) {
                http_response_code(400);
                echo json_encode(['error' => 'Legacy .ppt is not supported. Please re-save the deck as .pptx (PowerPoint / Keynote / Google Slides → export as .pptx) and upload again.']);
                break;
            }
            $summary = _bulkImport_processPptx($tmpPath, $origName);
            if (!($summary['ok'] ?? false)) {
                http_response_code(400);
            }
            echo json_encode($summary, JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[bulk_import_pptx] ' . $e->getMessage());
            echo json_encode(['error' => 'Import failed: ' . $e->getMessage()]);
        }
        break;

    /* -----------------------------------------------------------------
     * BULK_IMPORT_OPENLP — single OpenLyrics OR OpenSong (.xml) song
     * import (#1052, auto-routing added #882).
     *
     * POST /manage/editor/api?action=bulk_import_openlp
     *   multipart field "openlp" = one OpenLyrics or OpenSong .xml
     *   document. The action name and the "openlp" field name predate
     *   #882 and are KEPT as-is — editor.js's .xml upload branch and any
     *   other caller already point here (CLAUDE.md rule #33: a URL/field
     *   name other code links to is a contract, not a naming mistake to
     *   "fix" out from under them).
     *
     * #882 fix: this used to call _bulkImport_processOpenLp() directly,
     * which only ever tries the OpenLyrics parser — so a real OpenSong
     * file (no OpenLyrics <properties>/<songbooks> structure) always
     * failed with OpenLyrics' own confusing "no <title> element" error.
     * It now calls the shared _bulkImport_processXmlAuto() router
     * (includes/song_importers.php), which content-sniffs the body via
     * _bulkImport_looksLikeOpenLyrics() — the SAME discriminator the ZIP
     * import loop already uses for its own .xml entries, so this
     * single-file path and a ZIP entry can never disagree about the same
     * file — and tries the other parser once if the sniffed-primary one
     * fails to parse. The resolved format rides back in the summary's
     * `parsed_by_format` key exactly as it did before.
     *
     * OpenLP "Export songs" writes one OpenLyrics .xml per song, each
     * carrying its own <songbook name="…" entry="N"/> — so for OpenLyrics
     * the songbook is derived from the file, not a folder convention.
     * OpenSong XML carries no songbook metadata of its own, so a lone
     * OpenSong file is filed under a fixed "OpenSong Import" (abbr "OS")
     * songbook (see _bulkImport_processOpenSong()'s doc-block). A whole
     * FOLDER of either dialect exported as a .zip goes through the
     * normal bulk_import_zip endpoint, which already content-sniffs
     * .xml entries via the same discriminator (no folder convention
     * required for OpenLyrics; OpenSong ZIP entries still need the
     * "<Title> [<ABBR>]/" folder convention for their songbook name).
     *
     * Insert-only — existing rows report as "skipped (existing)". Honours
     * the #1051 dedupeMode flag. Returns the same summary shape as
     * bulk_import_videopsalm so the frontend stays format-agnostic.
     * ----------------------------------------------------------------- */
    case 'bulk_import_openlp':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        _bulkImport_dedupeMode((string)($_POST['dedupeMode'] ?? 'off'));  /* #1051 */
        if (phpDiscardedOversizedPost($_SERVER, $_POST, $_FILES)) {
            http_response_code(413);
            echo json_encode(['error' => importServerLimitMessage()]);
            break;
        }
        if (!isset($_FILES['openlp']) || ($_FILES['openlp']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = $_FILES['openlp']['error'] ?? UPLOAD_ERR_NO_FILE;
            $msg = 'Upload failed.';
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $msg = 'Uploaded file is larger than the server limit.';
            } elseif ($err === UPLOAD_ERR_NO_FILE) {
                $msg = 'No file received — expected a multipart upload with an "openlp" field.';
            }
            http_response_code(400);
            echo json_encode(['error' => $msg, 'phpError' => $err]);
            break;
        }

        /* A single OpenLyrics/OpenSong song is a few KiB; cap at the same
           5 MiB ceiling the other single-file paths use. */
        $sizeBytes = (int)($_FILES['openlp']['size'] ?? 0);
        $problem = importUploadProblem('openlp', $sizeBytes);
        if ($problem !== null) {
            http_response_code($problem['status']);
            echo json_encode(['error' => $problem['error']]);
            break;
        }

        try {
            $tmpPath  = (string)$_FILES['openlp']['tmp_name'];
            $origName = (string)($_FILES['openlp']['name'] ?? 'song.xml');
            $body     = (string)file_get_contents($tmpPath);
            if ($body === '') {
                http_response_code(400);
                echo json_encode(['error' => 'Uploaded file is empty.']);
                break;
            }
            /* #882 — routed through the shared auto-router so a real
               OpenSong file no longer dies against the OpenLyrics-only
               parser. See _bulkImport_processXmlAuto()'s doc-block. */
            $summary = _bulkImport_processXmlAuto($body, $origName);
            if (!($summary['ok'] ?? false)) {
                http_response_code(400);
            } elseif (($summary['songs_created'] ?? 0) > 0) {
                require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
                    . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                $_maint = songbookMaintenanceRun(getDbMysqli(), 'bulk_import_openlp');
                if ($_maint['rewritten'] > 0 || $_maint['deferred']) {
                    $summary['maintenance'] = $_maint;
                }
            }
            echo json_encode($summary, JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[bulk_import_openlp] ' . $e->getMessage());
            echo json_encode(['error' => 'Import failed: ' . $e->getMessage()]);
        }
        break;

    /* -----------------------------------------------------------------
     * BULK_IMPORT_PRO6 — single ProPresenter 6 (.pro6) song import (#1057).
     *
     * POST /manage/editor/api?action=bulk_import_pro6
     *   multipart field "pro6" = one .pro6 XML document.
     *
     * A .pro6 presentation is one song; it carries no songbook, so the
     * song is filed under a single "ProPresenter Import" (PP6) songbook.
     * Slide text is base64 RTF — decoded + flattened by the parser. A ZIP
     * of .pro6 files goes through bulk_import_zip (handled inline there).
     *
     * Insert-only; honours the #1051 dedupeMode flag. Same summary shape
     * as the other single-file import endpoints.
     * ----------------------------------------------------------------- */
    case 'bulk_import_pro6':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        _bulkImport_dedupeMode((string)($_POST['dedupeMode'] ?? 'off'));  /* #1051 */
        if (phpDiscardedOversizedPost($_SERVER, $_POST, $_FILES)) {
            http_response_code(413);
            echo json_encode(['error' => importServerLimitMessage()]);
            break;
        }
        if (!isset($_FILES['pro6']) || ($_FILES['pro6']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = $_FILES['pro6']['error'] ?? UPLOAD_ERR_NO_FILE;
            $msg = 'Upload failed.';
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $msg = 'Uploaded file is larger than the server limit.';
            } elseif ($err === UPLOAD_ERR_NO_FILE) {
                $msg = 'No file received — expected a multipart upload with a "pro6" field.';
            }
            http_response_code(400);
            echo json_encode(['error' => $msg, 'phpError' => $err]);
            break;
        }

        /* A .pro6 can embed media references but the text doc itself is
           small; cap at the same 5 MiB ceiling as the other single-file
           paths. */
        $sizeBytes = (int)($_FILES['pro6']['size'] ?? 0);
        $problem = importUploadProblem('pro6', $sizeBytes);
        if ($problem !== null) {
            http_response_code($problem['status']);
            echo json_encode(['error' => $problem['error']]);
            break;
        }

        try {
            $tmpPath  = (string)$_FILES['pro6']['tmp_name'];
            $origName = (string)($_FILES['pro6']['name'] ?? 'song.pro6');
            $body     = (string)file_get_contents($tmpPath);
            if ($body === '') {
                http_response_code(400);
                echo json_encode(['error' => 'Uploaded file is empty.']);
                break;
            }
            $summary = _bulkImport_processPro6($body, $origName);
            if (!($summary['ok'] ?? false)) {
                http_response_code(400);
            } elseif (($summary['songs_created'] ?? 0) > 0) {
                require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
                    . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                $_maint = songbookMaintenanceRun(getDbMysqli(), 'bulk_import_pro6');
                if ($_maint['rewritten'] > 0 || $_maint['deferred']) {
                    $summary['maintenance'] = $_maint;
                }
            }
            echo json_encode($summary, JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[bulk_import_pro6] ' . $e->getMessage());
            echo json_encode(['error' => 'Import failed: ' . $e->getMessage()]);
        }
        break;

    /* -----------------------------------------------------------------
     * BULK_IMPORT_PRO7 — single ProPresenter 7+ (.pro) song import
     * (epic #1968 / #885, plan .claude/propresenter-interop-1968-plan.md §3.2).
     *
     * POST /manage/editor/api?action=bulk_import_pro7
     *   multipart field "pro7" = one .pro protobuf document.
     *
     * A .pro presentation is one song; it carries no songbook, so the song
     * is filed under "ProPresenter 7 Import" (PP7), unless the file name
     * points at a songbook we already have (_bulkImport_pp7ChooseBook()). Slide
     * text is a dual-dialect RTF blob inside the protobuf — decoded +
     * flattened by the parser (_bulkImport_parsePro7(), which itself sits on
     * the pure wire-walker in includes/propresenter7_decode.php). A ZIP of
     * .pro files goes through bulk_import_zip (handled inline there via the
     * three-way content sniff, _bulkImport_sniffProDialect()).
     *
     * '.pro' is genuinely ambiguous with ChordPro's own use of the same
     * extension — the CLIENT (editor.js) content-sniffs before choosing this
     * action vs. bulk_import_chordpro vs. bulk_import_pro6, but that sniff is
     * only a convenience: _bulkImport_parsePro7() below re-decodes the
     * protobuf itself and rejects anything that isn't one, so a spoofed or
     * simply wrong client route can never corrupt data (plan §3.1's "the
     * server re-sniffs authoritatively" contract).
     *
     * Insert-only; honours the #1051 dedupeMode flag. Same summary shape as
     * the other single-file import endpoints. No bespoke auth/CSRF gate is
     * added here — this file's top-of-file session + hasRole('editor') gate
     * (L39-52) and the file-wide POST validateCsrfRequest() gate (L131-137,
     * rule #29) already cover every case in this switch, this one included.
     * ----------------------------------------------------------------- */
    case 'bulk_import_pro7':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        _bulkImport_dedupeMode((string)($_POST['dedupeMode'] ?? 'off'));  /* #1051 */
        if (phpDiscardedOversizedPost($_SERVER, $_POST, $_FILES)) {
            http_response_code(413);
            echo json_encode(['error' => importServerLimitMessage()]);
            break;
        }
        if (!isset($_FILES['pro7']) || ($_FILES['pro7']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = $_FILES['pro7']['error'] ?? UPLOAD_ERR_NO_FILE;
            $msg = 'Upload failed.';
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $msg = 'Uploaded file is larger than the server limit.';
            } elseif ($err === UPLOAD_ERR_NO_FILE) {
                $msg = 'No file received — expected a multipart upload with a "pro7" field.';
            }
            http_response_code(400);
            echo json_encode(['error' => $msg, 'phpError' => $err]);
            break;
        }

        /* A real .pro protobuf is 1-30 KB (plan §8.1's fixture corpus); 10 MiB
           is ~300x headroom over the largest real sample while still refusing
           anything wildly oversized. */
        $sizeBytes = (int)($_FILES['pro7']['size'] ?? 0);
        $problem = importUploadProblem('pro7', $sizeBytes);
        if ($problem !== null) {
            http_response_code($problem['status']);
            echo json_encode(['error' => $problem['error']]);
            break;
        }

        try {
            $tmpPath  = (string)$_FILES['pro7']['tmp_name'];
            $origName = (string)($_FILES['pro7']['name'] ?? 'song.pro');
            $body     = (string)file_get_contents($tmpPath);
            if ($body === '') {
                http_response_code(400);
                echo json_encode(['error' => 'Uploaded file is empty.']);
                break;
            }
            /* #1968 P4 — a bare .pro warns (true) when it references media it
               can't bring across; a container passes false (it resolves+ingests). */
            $summary = _bulkImport_processPro7($body, $origName, true);
            if (!($summary['ok'] ?? false)) {
                http_response_code(400);
            } elseif (($summary['songs_created'] ?? 0) > 0) {
                require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
                    . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                $_maint = songbookMaintenanceRun(getDbMysqli(), 'bulk_import_pro7');
                if ($_maint['rewritten'] > 0 || $_maint['deferred']) {
                    $summary['maintenance'] = $_maint;
                }
            }
            echo json_encode($summary, JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[bulk_import_pro7] ' . $e->getMessage());
            echo json_encode(['error' => 'Import failed: ' . $e->getMessage()]);
        }
        break;

    /* -----------------------------------------------------------------
     * BULK_IMPORT_PROBUNDLE — ProPresenter 7+ bundle (.probundle) import
     * (epic #1968 P2, plan .claude/propresenter-interop-1968-plan.md §4.2).
     * Mirrors the bulk_import_pro7 case immediately above, field-for-field
     * — the ONE difference is the upload field name, the larger size cap
     * (a genuine bundle carries media alongside its .pro(s)), and the
     * processor function.
     *
     * POST /manage/editor/api?action=bulk_import_probundle
     *   multipart field "probundle" = one .probundle ZIP.
     *
     * A `.probundle` is a ZIP (opened via the tolerant reader in
     * includes/propresenter7_zip.php — real ProPresenter exports are
     * ZIP64 with a broken end-of-central-directory record that
     * \ZipArchive rejects outright, see that file's doc-block) holding one
     * or more `.pro` presentations at its ROOT plus whatever media those
     * presentations reference. _bulkImport_processProbundle() imports
     * EVERY `.pro` entry through the exact same single-file pipeline a
     * standalone `.pro` upload already uses (one _bulkImport_processPro7()
     * call per entry, aggregated) and reports every media filename it saw
     * — media ingest itself is a later phase (plan §6 / P4), so nothing is
     * ingested here, but nothing is silently dropped either.
     *
     * Insert-only; honours the #1051 dedupeMode flag (threaded through by
     * the SAME per-song _bulkImport_saveSong() every `.pro` entry reaches).
     * Same summary shape as bulk_import_pro7, plus media_present/media_files.
     * No bespoke auth/CSRF gate is added here — this file's top-of-file
     * session + hasRole('editor') gate (L39-52) and the file-wide POST
     * validateCsrfRequest() gate (L131-137, rule #29) already cover every
     * case in this switch, this one included.
     * ----------------------------------------------------------------- */
    case 'bulk_import_probundle':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        _bulkImport_dedupeMode((string)($_POST['dedupeMode'] ?? 'off'));  /* #1051 */
        if (phpDiscardedOversizedPost($_SERVER, $_POST, $_FILES)) {
            http_response_code(413);
            echo json_encode(['error' => importServerLimitMessage()]);
            break;
        }
        if (!isset($_FILES['probundle']) || ($_FILES['probundle']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = $_FILES['probundle']['error'] ?? UPLOAD_ERR_NO_FILE;
            $msg = 'Upload failed.';
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $msg = 'Uploaded file is larger than the server limit.';
            } elseif ($err === UPLOAD_ERR_NO_FILE) {
                $msg = 'No file received — expected a multipart upload with a "probundle" field.';
            }
            http_response_code(400);
            echo json_encode(['error' => $msg, 'phpError' => $err]);
            break;
        }

        /* A `.probundle` carries media alongside its `.pro`(s), so it needs
           real headroom over a bare .pro (10 MiB) — 100 MiB covers a modest
           set of background images/short clips without opening the door to
           an unbounded upload; the ZIP reader's own whole-input/per-entry
           (100 MiB, #1977 aligned it to this upload cap) and entry-count (4096)
           caps (includes/propresenter7_zip.php) apply on top regardless. */
        $sizeBytes = (int)($_FILES['probundle']['size'] ?? 0);
        $problem = importUploadProblem('probundle', $sizeBytes);
        if ($problem !== null) {
            http_response_code($problem['status']);
            echo json_encode(['error' => $problem['error']]);
            break;
        }

        try {
            $tmpPath  = (string)$_FILES['probundle']['tmp_name'];
            $origName = (string)($_FILES['probundle']['name'] ?? 'bundle.probundle');
            $body     = (string)file_get_contents($tmpPath);
            if ($body === '') {
                http_response_code(400);
                echo json_encode(['error' => 'Uploaded file is empty.']);
                break;
            }
            /* #1968 P4 — thread the curator's user id so ingested media rows
               record UploadedBy (dormant until pp7_media_ingest_enabled). */
            $importingUserId = isset($currentUser['id']) ? (int)$currentUser['id'] : 0;
            $summary = _bulkImport_processProbundle($body, $origName, $importingUserId > 0 ? $importingUserId : null);
            if (!($summary['ok'] ?? false)) {
                http_response_code(400);
            } elseif (($summary['songs_created'] ?? 0) > 0) {
                require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
                    . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                $_maint = songbookMaintenanceRun(getDbMysqli(), 'bulk_import_probundle');
                if ($_maint['rewritten'] > 0 || $_maint['deferred']) {
                    $summary['maintenance'] = $_maint;
                }
            }
            echo json_encode($summary, JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[bulk_import_probundle] ' . $e->getMessage());
            echo json_encode(['error' => 'Import failed: ' . $e->getMessage()]);
        }
        break;

    /* -----------------------------------------------------------------
     * BULK_IMPORT_PROPLAYLIST — ProPresenter 7+ playlist (.proplaylist)
     * import -> ONE iHymns set list (epic #1968 PR-3,
     * plan .claude/propresenter-interop-1968-plan.md §5.1).
     *
     * POST /manage/editor/api?action=bulk_import_proplaylist
     *   multipart field "proplaylist" = one .proplaylist ZIP.
     *
     * A `.proplaylist` is a ZIP (opened via the SAME tolerant reader
     * `bulk_import_probundle` uses — real ProPresenter exports share the
     * broken-EOCD ZIP64 quirk, includes/propresenter7_zip.php) holding one
     * `data` entry (the service order itself) plus one `.pro` per embedded
     * song plus whatever media those songs use. `_bulkImport_processProplaylist()`
     * imports every embedded `.pro` through the EXACT SAME single-file
     * pipeline `bulk_import_pro7` uses, resolves a referenced-but-not-
     * embedded song against the existing catalogue by title, and writes ONE
     * new `tblUserSetlists` row for the IMPORTING CURATOR — D2 (plan §12.3,
     * owner decision UNANSWERED — used as directed, curator-first, no
     * public surface this phase): this import CREATES SONGS, so it stays
     * on the same editor-gated surface as `bulk_import_pro7`/
     * `bulk_import_probundle`, never a public upload.
     *
     * Insert-only for the songs (honours the #1051 dedupeMode flag, exactly
     * like every other single-file import endpoint); the set list itself is
     * always a fresh INSERT (a new server-minted SetlistId per import — see
     * `_bulkImport_proplaylistMintSetlistId()`'s doc-block). $currentUser['id']
     * (this file's own top-of-file session resolution, L46) is threaded in
     * as the set list's owner — the ONE place in this whole call chain that
     * reads the authenticated session, per `_bulkImport_processProplaylist()`'s
     * own "no session access, by design" doc-block note.
     *
     * Same summary shape as bulk_import_probundle, plus `setlists_created`/
     * `setlist`. No bespoke auth/CSRF gate is added here — this file's
     * top-of-file session + hasRole('editor') gate (L39-52) and the
     * file-wide POST validateCsrfRequest() gate (L131-137, rule #29)
     * already cover every case in this switch, this one included.
     * ----------------------------------------------------------------- */
    case 'bulk_import_proplaylist':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        _bulkImport_dedupeMode((string)($_POST['dedupeMode'] ?? 'off'));  /* #1051 */
        if (phpDiscardedOversizedPost($_SERVER, $_POST, $_FILES)) {
            http_response_code(413);
            echo json_encode(['error' => importServerLimitMessage()]);
            break;
        }
        if (!isset($_FILES['proplaylist']) || ($_FILES['proplaylist']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = $_FILES['proplaylist']['error'] ?? UPLOAD_ERR_NO_FILE;
            $msg = 'Upload failed.';
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $msg = 'Uploaded file is larger than the server limit.';
            } elseif ($err === UPLOAD_ERR_NO_FILE) {
                $msg = 'No file received — expected a multipart upload with a "proplaylist" field.';
            }
            http_response_code(400);
            echo json_encode(['error' => $msg, 'phpError' => $err]);
            break;
        }

        /* Same headroom rationale as bulk_import_probundle immediately
           above — a `.proplaylist` carries its embedded songs' media
           alongside them. */
        $sizeBytes = (int)($_FILES['proplaylist']['size'] ?? 0);
        $problem = importUploadProblem('proplaylist', $sizeBytes);
        if ($problem !== null) {
            http_response_code($problem['status']);
            echo json_encode(['error' => $problem['error']]);
            break;
        }

        try {
            $tmpPath  = (string)$_FILES['proplaylist']['tmp_name'];
            $origName = (string)($_FILES['proplaylist']['name'] ?? 'playlist.proplaylist');
            $body     = (string)file_get_contents($tmpPath);
            if ($body === '') {
                http_response_code(400);
                echo json_encode(['error' => 'Uploaded file is empty.']);
                break;
            }
            $importingUserId = isset($currentUser['id']) ? (int)$currentUser['id'] : 0;
            $summary = _bulkImport_processProplaylist($importingUserId, $body, $origName);
            if (!($summary['ok'] ?? false)) {
                http_response_code(400);
            } elseif (($summary['songs_created'] ?? 0) > 0) {
                require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
                    . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                $_maint = songbookMaintenanceRun(getDbMysqli(), 'bulk_import_proplaylist');
                if ($_maint['rewritten'] > 0 || $_maint['deferred']) {
                    $summary['maintenance'] = $_maint;
                }
            }
            echo json_encode($summary, JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[bulk_import_proplaylist] ' . $e->getMessage());
            echo json_encode(['error' => 'Import failed: ' . $e->getMessage()]);
        }
        break;

    /* -----------------------------------------------------------------
     * BULK_IMPORT_EASYWORSHIP — EasyWorship 6/7 SQLite import (#1058).
     *
     * POST /manage/editor/api?action=bulk_import_easyworship
     *   multipart field "easyworship" = a Songs.db, OR a .zip containing
     *   Songs.db (+ optional SongWords.db).
     *
     * Lyrics are RTF inside a SQLite `word` table; songs file under an
     * "EasyWorship Import" (EW) songbook. Insert-only; honours #1051
     * dedupeMode. Unlike the XML/JSON paths this passes the temp-file PATH
     * to the processor (SQLite3 opens a file, not a string).
     * ----------------------------------------------------------------- */
    case 'bulk_import_easyworship':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        _bulkImport_dedupeMode((string)($_POST['dedupeMode'] ?? 'off'));  /* #1051 */
        if (phpDiscardedOversizedPost($_SERVER, $_POST, $_FILES)) {
            http_response_code(413);
            echo json_encode(['error' => importServerLimitMessage()]);
            break;
        }
        if (!isset($_FILES['easyworship']) || ($_FILES['easyworship']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = $_FILES['easyworship']['error'] ?? UPLOAD_ERR_NO_FILE;
            $msg = 'Upload failed.';
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $msg = 'Uploaded file is larger than the server limit.';
            } elseif ($err === UPLOAD_ERR_NO_FILE) {
                $msg = 'No file received — expected a multipart upload with an "easyworship" field.';
            }
            http_response_code(400);
            echo json_encode(['error' => $msg, 'phpError' => $err]);
            break;
        }

        /* A full EasyWorship library can be larger than a single song file;
           allow up to 64 MiB for the SQLite db / zip. */
        $sizeBytes = (int)($_FILES['easyworship']['size'] ?? 0);
        $problem = importUploadProblem('easyworship', $sizeBytes);
        if ($problem !== null) {
            http_response_code($problem['status']);
            echo json_encode(['error' => $problem['error']]);
            break;
        }

        try {
            $tmpPath  = (string)$_FILES['easyworship']['tmp_name'];
            $origName = (string)($_FILES['easyworship']['name'] ?? 'Songs.db');
            if (!is_uploaded_file($tmpPath)) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid upload.']);
                break;
            }
            $summary = _bulkImport_processEasyWorship($tmpPath, $origName);
            if (!($summary['ok'] ?? false)) {
                http_response_code(400);
            } elseif (($summary['songs_created'] ?? 0) > 0) {
                require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
                    . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                $_maint = songbookMaintenanceRun(getDbMysqli(), 'bulk_import_easyworship');
                if ($_maint['rewritten'] > 0 || $_maint['deferred']) {
                    $summary['maintenance'] = $_maint;
                }
            }
            echo json_encode($summary, JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[bulk_import_easyworship] ' . $e->getMessage());
            echo json_encode(['error' => 'Import failed: ' . $e->getMessage()]);
        }
        break;

    /* -----------------------------------------------------------------
     * BULK_IMPORT_PROCLAIM — single Proclaim text/RTF song import (#1062).
     *
     * POST /manage/editor/api?action=bulk_import_proclaim
     *   multipart field "proclaim" = one .txt or .rtf song export.
     *
     * Proclaim has no rich structured export, so one file = one song. Files
     * under a "Proclaim Import" (PC) songbook. Insert-only; honours #1051.
     * ----------------------------------------------------------------- */
    /* -----------------------------------------------------------------
     * BULK_IMPORT_CHORDPRO — single ChordPro (.cho/.pro/.chopro/.crd/.chord)
     * song import (#1264). multipart field "chordpro" = one ChordPro document
     * (covers WorshipTools' hand-copied-from-Chords-tab export shape, OnSong /
     * OpenSong / SongBeamer / Planning Center interchange). Lyrics + section
     * structure + header metadata; inline [chord] markers are parsed out (per-
     * line chord STORAGE deferred to #299/#1094 — see
     * _bulkImport_chordProStripChords()). One file = one song, filed under a
     * "ChordPro Import" (CHORDPRO) book unless the filename uses the
     * "<#> (<ABBR>) - <Title>" convention. Insert-only; honours #1051. Round-
     * trips with the lyrics-only ChordPro exporter (PR #1277).
     * ----------------------------------------------------------------- */
    case 'bulk_import_chordpro':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        _bulkImport_dedupeMode((string)($_POST['dedupeMode'] ?? 'off'));  /* #1051 */
        if (phpDiscardedOversizedPost($_SERVER, $_POST, $_FILES)) {
            http_response_code(413);
            echo json_encode(['error' => importServerLimitMessage()]);
            break;
        }
        if (!isset($_FILES['chordpro']) || ($_FILES['chordpro']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = $_FILES['chordpro']['error'] ?? UPLOAD_ERR_NO_FILE;
            $msg = 'Upload failed.';
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $msg = 'Uploaded file is larger than the server limit.';
            } elseif ($err === UPLOAD_ERR_NO_FILE) {
                $msg = 'No file received — expected a multipart upload with a "chordpro" field.';
            }
            http_response_code(400);
            echo json_encode(['error' => $msg, 'phpError' => $err]);
            break;
        }
        $sizeBytes = (int)($_FILES['chordpro']['size'] ?? 0);
        $problem = importUploadProblem('chordpro', $sizeBytes);
        if ($problem !== null) {
            http_response_code($problem['status']);
            echo json_encode(['error' => $problem['error']]);
            break;
        }
        try {
            $tmpPath  = (string)$_FILES['chordpro']['tmp_name'];
            $origName = (string)($_FILES['chordpro']['name'] ?? 'song.cho');
            $body     = (string)file_get_contents($tmpPath);
            if (trim($body) === '') {
                http_response_code(400);
                echo json_encode(['error' => 'Uploaded file is empty.']);
                break;
            }
            $summary = _bulkImport_processChordPro($body, $origName);
            if (!($summary['ok'] ?? false)) {
                http_response_code(400);
            } elseif (($summary['songs_created'] ?? 0) > 0) {
                require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
                    . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                $_maint = songbookMaintenanceRun(getDbMysqli(), 'bulk_import_chordpro');
                if ($_maint['rewritten'] > 0 || $_maint['deferred']) {
                    $summary['maintenance'] = $_maint;
                }
            }
            echo json_encode($summary, JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[bulk_import_chordpro] ' . $e->getMessage());
            echo json_encode(['error' => 'Import failed: ' . $e->getMessage()]);
        }
        break;

    case 'bulk_import_proclaim':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        _bulkImport_dedupeMode((string)($_POST['dedupeMode'] ?? 'off'));  /* #1051 */
        if (phpDiscardedOversizedPost($_SERVER, $_POST, $_FILES)) {
            http_response_code(413);
            echo json_encode(['error' => importServerLimitMessage()]);
            break;
        }
        if (!isset($_FILES['proclaim']) || ($_FILES['proclaim']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = $_FILES['proclaim']['error'] ?? UPLOAD_ERR_NO_FILE;
            $msg = 'Upload failed.';
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $msg = 'Uploaded file is larger than the server limit.';
            } elseif ($err === UPLOAD_ERR_NO_FILE) {
                $msg = 'No file received — expected a multipart upload with a "proclaim" field.';
            }
            http_response_code(400);
            echo json_encode(['error' => $msg, 'phpError' => $err]);
            break;
        }

        $sizeBytes = (int)($_FILES['proclaim']['size'] ?? 0);
        $problem = importUploadProblem('proclaim', $sizeBytes);
        if ($problem !== null) {
            http_response_code($problem['status']);
            echo json_encode(['error' => $problem['error']]);
            break;
        }

        try {
            $tmpPath  = (string)$_FILES['proclaim']['tmp_name'];
            $origName = (string)($_FILES['proclaim']['name'] ?? 'song.txt');
            $body     = (string)file_get_contents($tmpPath);
            if (trim($body) === '') {
                http_response_code(400);
                echo json_encode(['error' => 'Uploaded file is empty.']);
                break;
            }
            $summary = _bulkImport_processProclaim($body, $origName);
            if (!($summary['ok'] ?? false)) {
                http_response_code(400);
            } elseif (($summary['songs_created'] ?? 0) > 0) {
                require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
                    . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                $_maint = songbookMaintenanceRun(getDbMysqli(), 'bulk_import_proclaim');
                if ($_maint['rewritten'] > 0 || $_maint['deferred']) {
                    $summary['maintenance'] = $_maint;
                }
            }
            echo json_encode($summary, JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[bulk_import_proclaim] ' . $e->getMessage());
            echo json_encode(['error' => 'Import failed: ' . $e->getMessage()]);
        }
        break;

    /* -----------------------------------------------------------------
     * BULK_IMPORT_FREESHOW — single FreeShow (.show) song import (#884).
     *
     * POST /manage/editor/api?action=bulk_import_freeshow
     *   multipart field "freeshow" = one .show JSON document.
     *
     * One .show is one song; it carries no songbook, so it files under a
     * "FreeShow Import" (FS) songbook. Round-trips with the FreeShow exporter
     * (#1056). A ZIP of .show files goes through bulk_import_zip (inline).
     * Insert-only; honours #1051.
     * ----------------------------------------------------------------- */
    case 'bulk_import_freeshow':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        _bulkImport_dedupeMode((string)($_POST['dedupeMode'] ?? 'off'));  /* #1051 */
        if (phpDiscardedOversizedPost($_SERVER, $_POST, $_FILES)) {
            http_response_code(413);
            echo json_encode(['error' => importServerLimitMessage()]);
            break;
        }
        if (!isset($_FILES['freeshow']) || ($_FILES['freeshow']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = $_FILES['freeshow']['error'] ?? UPLOAD_ERR_NO_FILE;
            $msg = 'Upload failed.';
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $msg = 'Uploaded file is larger than the server limit.';
            } elseif ($err === UPLOAD_ERR_NO_FILE) {
                $msg = 'No file received — expected a multipart upload with a "freeshow" field.';
            }
            http_response_code(400);
            echo json_encode(['error' => $msg, 'phpError' => $err]);
            break;
        }

        $sizeBytes = (int)($_FILES['freeshow']['size'] ?? 0);
        $problem = importUploadProblem('freeshow', $sizeBytes);
        if ($problem !== null) {
            http_response_code($problem['status']);
            echo json_encode(['error' => $problem['error']]);
            break;
        }

        try {
            $tmpPath  = (string)$_FILES['freeshow']['tmp_name'];
            $origName = (string)($_FILES['freeshow']['name'] ?? 'song.show');
            $body     = (string)file_get_contents($tmpPath);
            if (trim($body) === '') {
                http_response_code(400);
                echo json_encode(['error' => 'Uploaded file is empty.']);
                break;
            }
            $summary = _bulkImport_processFreeShow($body, $origName);
            if (!($summary['ok'] ?? false)) {
                http_response_code(400);
            } elseif (($summary['songs_created'] ?? 0) > 0) {
                require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
                    . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                $_maint = songbookMaintenanceRun(getDbMysqli(), 'bulk_import_freeshow');
                if ($_maint['rewritten'] > 0 || $_maint['deferred']) {
                    $summary['maintenance'] = $_maint;
                }
            }
            echo json_encode($summary, JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[bulk_import_freeshow] ' . $e->getMessage());
            echo json_encode(['error' => 'Import failed: ' . $e->getMessage()]);
        }
        break;

    /* -----------------------------------------------------------------
     * EASYWORSHIP_EXPORT — build + stream an EasyWorship Songs.db (#1059).
     *
     * GET /manage/editor/api?action=easyworship_export&abbr=XX[&maxLinesPerSlide=N]
     *   or &id=<SongId> for a single song. Streams a SQLite Songs.db
     *   (song + word[RTF] tables) as a download.
     *
     * BETA / unverified: produces the core two-table schema the iHymns
     * EasyWorship importer (#1058) round-trips; whether a live EasyWorship
     * install reads it has not been confirmed.
     * ----------------------------------------------------------------- */
    case 'easyworship_export':
        $abbr     = strtoupper(trim((string)($_GET['abbr'] ?? '')));
        $oneId    = trim((string)($_GET['id'] ?? ''));
        $maxLines = max(0, (int)($_GET['maxLinesPerSlide'] ?? 0));
        try {
            /* #1765 Feature 1 — admin surface: exporting must reach a
               disabled songbook's songs. */
            $songData = SongData::forAdmin();
            $songs    = [];
            $stem     = 'EasyWorship';
            if ($oneId !== '') {
                $one = $songData->getSongById($oneId);
                if ($one !== null) { $songs = [$one]; $stem = (string)($one['title'] ?? $oneId); }
            } elseif ($abbr !== '') {
                $songs = $songData->getSongs($abbr);
                $stem  = $abbr;
            }
            if (empty($songs)) {
                http_response_code(404);
                echo json_encode(['error' => 'No songs found to export (pass ?abbr=<songbook> or ?id=<SongId>).']);
                break;
            }
            /* #2439 — only admins may export every song. */
            require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'songbook_export_bundle.php';
            $leftOut = [];
            $allowed = [];
            foreach (editorExportAllowedPages(array_chunk($songs, EDITOR_EXPORT_PAGE_SIZE), editorExportViewer($currentUser), $leftOut) as $page) {
                array_push($allowed, ...$page);
            }
            $songs = $allowed;
            if (empty($songs)) {
                http_response_code(403);
                echo json_encode(['error' => 'None of these songs can be exported with your account.', 'reason' => 'songs_not_allowed', 'leftOut' => editorExportLeftOut($leftOut)]);
                break;
            }
            $tmp = tempnam(sys_get_temp_dir(), 'ewexp_');
            $n   = _ewExport_writeDb($tmp, $songs, $maxLines);
            $fname = trim((string)preg_replace('/[^A-Za-z0-9 _\-]/', '', $stem));
            if ($fname === '') { $fname = 'EasyWorship'; }
            $fname .= ' Songs.db';
            header('Content-Type: application/x-sqlite3');
            header('Content-Disposition: attachment; filename="' . $fname . '"');
            header('Content-Length: ' . filesize($tmp));
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('X-Song-Count: ' . $n);
            header('X-Left-Out-Count: ' . count($leftOut));
            readfile($tmp);
            @unlink($tmp);
            /* Streamed a binary file — don't fall through to the JSON default. */
            return;
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[easyworship_export] ' . $e->getMessage());
            echo json_encode(['error' => 'Export failed: ' . $e->getMessage()]);
        }
        break;

    /* -----------------------------------------------------------------
     * BULK_IMPORT_STATUS — poll one async-import job (#676).
     *
     * GET /manage/editor/api?action=bulk_import_status&job_id=N
     *   → { ok: true, job: {
     *         id, status, filename, size_bytes,
     *         total_entries, processed_entries, percent,
     *         songs_created, songs_skipped_existing, songs_failed,
     *         songbooks_created, songbooks_existing,
     *         errors,
     *         started_at, completed_at, created_at, updated_at,
     *       } }
     *
     * Auth: editor+ (matches the rest of this file). The query also
     * gates WHERE UserId = ? so a curator can only poll their OWN
     * jobs — the row is invisible to anyone else even though
     * /manage/editor/api.php is shared.
     *
     * Pre-migration deployments (no tblBulkImportJobs) return a 404
     * with `migration_needed: true` so the frontend can fall back
     * to the synchronous flow without surprising the user.
     * ----------------------------------------------------------------- */
    case 'bulk_import_status':
        $jobId = (int)($_GET['job_id'] ?? 0);
        if ($jobId <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'job_id required.']);
            break;
        }

        try {
            $db = getDbMysqli();
            $probe = $db->prepare(
                "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
                  WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME = 'tblBulkImportJobs' LIMIT 1"
            );
            $probe->execute();
            $jobsTableReady = $probe->get_result()->fetch_row() !== null;
            $probe->close();

            if (!$jobsTableReady) {
                http_response_code(404);
                echo json_encode([
                    'error'             => 'Bulk-import job tracking is not enabled on this deployment.',
                    'migration_needed'  => true,
                ]);
                break;
            }

            $userId = isset($currentUser['id']) ? (int)$currentUser['id'] : 0;
            /* #906 / #907 — schema-probe for newer columns so a pre-
               migration deploy returns a clean response without 1054.
               Both probes are request-cached via static so a polling
               client doesn't fire fresh probes per request. */
            static $hasPerSongbookCol = null;
            static $hasPhaseLabelCol  = null;
            if ($hasPerSongbookCol === null) {
                try {
                    $probeCol = $db->query(
                        "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE()
                            AND TABLE_NAME   = 'tblBulkImportJobs'
                            AND COLUMN_NAME  = 'PerSongbookJson' LIMIT 1"
                    );
                    $hasPerSongbookCol = $probeCol && $probeCol->fetch_row() !== null;
                    if ($probeCol) $probeCol->close();
                } catch (\Throwable $_e) { $hasPerSongbookCol = false; }
            }
            if ($hasPhaseLabelCol === null) {
                try {
                    $probeCol = $db->query(
                        "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE()
                            AND TABLE_NAME   = 'tblBulkImportJobs'
                            AND COLUMN_NAME  = 'PhaseLabel' LIMIT 1"
                    );
                    $hasPhaseLabelCol = $probeCol && $probeCol->fetch_row() !== null;
                    if ($probeCol) $probeCol->close();
                } catch (\Throwable $_e) { $hasPhaseLabelCol = false; }
            }
            $perSongbookSelect = $hasPerSongbookCol ? ', PerSongbookJson' : ', NULL AS PerSongbookJson';
            $phaseLabelSelect  = $hasPhaseLabelCol  ? ', PhaseLabel'      : ', NULL AS PhaseLabel';
            $stmt = $db->prepare(
                'SELECT Id, UserId, Filename, SizeBytes, Status,
                        TotalEntries, ProcessedEntries,
                        SongbooksCreatedJson, SongbooksExistingJson,
                        SongsCreated, SongsSkippedExisting, SongsFailed,
                        ErrorsJson' . $perSongbookSelect . $phaseLabelSelect . ',
                        StartedAt, CompletedAt, CreatedAt, UpdatedAt
                   FROM tblBulkImportJobs
                  WHERE Id = ? AND UserId = ?
                  LIMIT 1'
            );
            $stmt->bind_param('ii', $jobId, $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row) {
                http_response_code(404);
                echo json_encode(['error' => 'Job not found.']);
                break;
            }

            /* Decode the JSON columns lazily so the frontend gets
               structured arrays instead of JSON strings. NULL on
               either side stays NULL on the wire. */
            $decode = static fn($s) => $s === null ? null : json_decode($s, true);

            $total      = (int)$row['TotalEntries'];
            $processed  = (int)$row['ProcessedEntries'];
            $percent    = $total > 0 ? round(($processed / $total) * 100, 1) : 0;

            echo json_encode([
                'ok'  => true,
                'job' => [
                    'id'                      => (int)$row['Id'],
                    'status'                  => (string)$row['Status'],
                    'filename'                => (string)$row['Filename'],
                    'size_bytes'              => (int)$row['SizeBytes'],
                    'total_entries'           => $total,
                    'processed_entries'       => $processed,
                    'percent'                 => $percent,
                    'songs_created'           => (int)$row['SongsCreated'],
                    'songs_skipped_existing'  => (int)$row['SongsSkippedExisting'],
                    'songs_failed'            => (int)$row['SongsFailed'],
                    'songbooks_created'       => $decode($row['SongbooksCreatedJson'])  ?? [],
                    'songbooks_existing'      => $decode($row['SongbooksExistingJson']) ?? [],
                    'errors'                  => _bulkImport_splitJobMessages($decode($row['ErrorsJson']) ?? [])[0],
                    'warnings'                => _bulkImport_splitJobMessages($decode($row['ErrorsJson']) ?? [])[1],
                    /* #906 — per-songbook breakdown of created / skipped /
                       failed counts so the frontend can render a per-book
                       table without re-deriving from `errors[]` heuristics.
                       Pre-migration deploys return null (column read as
                       NULL via `, NULL AS PerSongbookJson` above). */
                    'per_songbook'            => $decode($row['PerSongbookJson'])       ?? null,
                    /* Skip reason is uniform today — every skip means the
                       SongId already existed in tblSongs (INSERT-only
                       contract). Future skip classes (parse-fail, invalid-
                       songbook) would surface as 'failed' under the
                       current pipeline, not 'skipped', so this string is
                       safe as a static label for now. The completion
                       notification renders it inline so the curator never
                       has to guess what the aggregate "X skipped" count
                       means. */
                    'skip_reason'             => 'existing-in-db',
                    /* URL the frontend's "Download skipped SongIds"
                       button POSTs to. Resolves on the server side to
                       SkippedSongIdsJson + a lookup against tblSongs
                       to add the canonical Title and Songbook columns.
                       Empty string when the import had zero skips. */
                    'skipped_csv_url'         => (int)$row['SongsSkippedExisting'] > 0
                        ? '/manage/editor/api?action=bulk_import_skipped_csv&job_id=' . (int)$row['Id']
                        : '',
                    /* #907 — current worker phase: walking-zip / parsing-songs /
                       flushing-songbooks / completed. Pre-migration deploys
                       return null and the frontend hides the phase label. */
                    'phase_label'             => $row['PhaseLabel']                     ?? null,
                    'started_at'              => $row['StartedAt'],
                    'completed_at'            => $row['CompletedAt'],
                    'created_at'              => $row['CreatedAt'],
                    'updated_at'              => $row['UpdatedAt'],
                ],
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            error_log('[bulk_import_status] ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Status query failed.']);
        }
        break;

    /* -----------------------------------------------------------------
     * BULK_IMPORT_SKIPPED_CSV — stream a CSV of every SongId the worker
     * skipped on a completed bulk-import job, joined to tblSongs for the
     * canonical Title + Songbook columns. Powers the "Download skipped
     * SongIds" button on the completion notification so a curator can
     * audit exactly which rows the import refused to overwrite.
     *
     * Every skip in today's pipeline is "SongId already exists in DB"
     * (INSERT-only contract on _bulkImport_saveSong) — reflected in the
     * static "existing-in-db" string in the Reason column. If future
     * skip classes are introduced, expand SkippedSongIdsJson to a
     * keyed-object shape and surface the per-row reason here.
     *
     * GET /manage/editor/api?action=bulk_import_skipped_csv&job_id=N
     *
     * 403 if the calling user doesn't own the job (matches
     * bulk_import_status's ownership check).
     * 404 if the job doesn't exist, hasn't completed, or its
     *      SkippedSongIdsJson column is empty/null.
     * 410 if the deployment hasn't run the
     *      migrate-bulk-import-skipped-songids.php migration yet.
     * ----------------------------------------------------------------- */
    case 'bulk_import_skipped_csv':
        /* @disabled-visible: admin editor API (#1765) — CSV of skipped-import rows
           spans all songs/songbooks regardless of public disabled state. */
        $jobId = (int)($_GET['job_id'] ?? 0);
        if ($jobId <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'job_id required.']);
            break;
        }
        try {
            $db = getDbMysqli();

            /* Schema-probe — pre-migration deploys return a clear 410
               instead of a 500 with a missing-column error. */
            $probe = $db->query(
                "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME   = 'tblBulkImportJobs'
                    AND COLUMN_NAME  = 'SkippedSongIdsJson' LIMIT 1"
            );
            $hasCol = $probe && $probe->fetch_row() !== null;
            if ($probe) $probe->close();
            if (!$hasCol) {
                http_response_code(410);
                echo json_encode([
                    'error'            => 'Skipped-CSV download requires migrate-bulk-import-skipped-songids.php.',
                    'migration_needed' => true,
                ]);
                break;
            }

            $userId = isset($currentUser['id']) ? (int)$currentUser['id'] : 0;
            $stmt = $db->prepare(
                'SELECT Filename, Status, SkippedSongIdsJson
                   FROM tblBulkImportJobs
                  WHERE Id = ? AND UserId = ? LIMIT 1'
            );
            $stmt->bind_param('ii', $jobId, $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                http_response_code(404);
                echo json_encode(['error' => 'Job not found.']);
                break;
            }
            if ((string)$row['Status'] !== 'completed') {
                http_response_code(409);
                echo json_encode(['error' => 'Job is not yet completed.']);
                break;
            }
            $skipped = json_decode((string)($row['SkippedSongIdsJson'] ?? '[]'), true);
            if (!is_array($skipped) || !$skipped) {
                http_response_code(404);
                echo json_encode(['error' => 'No skipped SongIds recorded for this job.']);
                break;
            }

            /* Look up Title + Songbook for each SongId in one bound IN()
               query. Preserve the original skip-order in the CSV so the
               curator sees rows in the same order the worker processed
               them. */
            $placeholders = implode(',', array_fill(0, count($skipped), '?'));
            $types        = str_repeat('s', count($skipped));
            /* @deleted-visible: audit CSV (#1694) — a skip happened because
               the row EXISTED at import time; resolving its title must not
               depend on later visibility. */
            $look = $db->prepare(
                "SELECT s.SongId, s.Title, s.SongbookAbbr, sb.Name AS SongbookName
                   FROM tblSongs s
                   LEFT JOIN tblSongbooks sb ON sb.Abbreviation = s.SongbookAbbr
                  WHERE s.SongId IN ({$placeholders})"
            );
            $look->bind_param($types, ...$skipped);
            $look->execute();
            $rowsBySongId = [];
            $res = $look->get_result();
            while ($r = $res->fetch_assoc()) {
                $rowsBySongId[(string)$r['SongId']] = $r;
            }
            $look->close();

            /* CSV streaming. fputcsv on php://output handles RFC 4180
               quoting + UTF-8. ihymns_csv_output_begin() (#1908 Commit 4)
               opens the stream AND writes the BOM prefix that gets Excel
               to treat the file as UTF-8 instead of mojibake-decoding it
               as Windows-1252 — replaces the old inline echo BOM + fopen()
               pair (never both — see the double-BOM ban in
               test-csv-bom.php). */
            $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '_',
                          'skipped-songids-job-' . $jobId . '-' . pathinfo((string)$row['Filename'], PATHINFO_FILENAME) . '.csv'
                        ) ?? 'skipped-songids.csv';
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $safeName . '"');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            $out = ihymns_csv_output_begin();
            ihymns_fputcsv($out, ['SongId', 'Title', 'SongbookAbbr', 'SongbookName', 'Reason']);
            foreach ($skipped as $sid) {
                $sid = (string)$sid;
                $r   = $rowsBySongId[$sid] ?? null;
                ihymns_fputcsv($out, [
                    $sid,
                    $r ? (string)$r['Title'] : '',
                    $r ? (string)$r['SongbookAbbr'] : '',
                    $r ? (string)$r['SongbookName'] : '',
                    'existing-in-db',
                ]);
            }
            fclose($out);
            /* Don't fall through to the JSON-encoding default at the
               bottom of the switch — we've already streamed a CSV. */
            return;
        } catch (\Throwable $e) {
            error_log('[bulk_import_skipped_csv] ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Skipped-CSV download failed.']);
        }
        break;

    /* -----------------------------------------------------------------
     * SONG_MEDIA_LIST — return the media rows attached to a song so the
     * Song Editor's chip-list editor (#853 phase C) can render existing
     * uploads on modal-open. Schema-probed: a pre-migration deploy
     * returns an empty list rather than 500ing. Bytes are NEVER
     * included in this payload — the editor surfaces filename,
     * kind, mime, size, annotation; the bytes only travel via the
     * /song-media/<id> streaming endpoint (phase E).
     * ----------------------------------------------------------------- */
    case 'song_media_list':
        $songId = trim((string)($_GET['song_id'] ?? ''));
        if ($songId === '') {
            http_response_code(400);
            echo json_encode(['error' => 'song_id required.']);
            break;
        }
        try {
            $db = getDbMysqli();
            if (!_songMedia_tableExists($db)) {
                /* Pre-migration deploy → empty list. */
                echo json_encode(['ok' => true, 'media' => []]);
                break;
            }
            $stmt = $db->prepare(
                'SELECT Id, Kind, StorageBackend, FileName, MimeType, SizeBytes,
                        Annotation, SortOrder, UploadedBy, UploadedAt'
                 . songMediaVisibilitySelectFragment($db) . '
                   FROM tblSongMedia
                  WHERE SongId = ?
                  ORDER BY Kind ASC, SortOrder ASC, Id ASC'
            );
            $stmt->bind_param('s', $songId);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            $media = array_map(
                static fn(array $r): array => [
                    'id'             => (int)$r['Id'],
                    'kind'           => (string)$r['Kind'],
                    'storage_backend'=> (string)$r['StorageBackend'],
                    'file_name'      => (string)$r['FileName'],
                    'mime_type'      => (string)$r['MimeType'],
                    'size_bytes'     => (int)$r['SizeBytes'],
                    'annotation'     => (string)($r['Annotation'] ?? ''),
                    'sort_order'     => (int)$r['SortOrder'],
                    'uploaded_by'    => isset($r['UploadedBy']) ? (int)$r['UploadedBy'] : null,
                    'uploaded_at'    => (string)$r['UploadedAt'],
                    'stream_url'     => '/song-media/' . (int)$r['Id'],
                    /* #1968 P4 — read-only badge on the retiring v1 editor; 'public'
                       pre-migration (the fragment was ''). The WRITE control is v2-only. */
                    'visibility'     => (string)($r['Visibility'] ?? 'public'),
                ],
                $rows
            );
            echo json_encode(['ok' => true, 'media' => $media], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[song_media_list] ' . $e->getMessage());
            echo json_encode(['error' => 'Could not fetch media.']);
        }
        break;

    /* -----------------------------------------------------------------
     * SONG_MEDIA_UPLOAD — accept a single uploaded file for a song.
     *
     * Multipart fields:
     *   song_id     — target SongId (must exist in tblSongs)
     *   kind        — one of audio | sheet-music | midi | musicxml
     *   annotation  — optional curator note (≤255 chars)
     *   file        — the upload itself
     *
     * Pipeline:
     *   1. requireEditor (already enforced globally at the top of the
     *      file); upload-rights = editor / admin / global_admin.
     *   2. Validate kind, song existence, $_FILES error code.
     *   3. SongMediaStorage::validateUpload() — sniffs the MIME on
     *      bytes (not the upload's declared content-type) + caps size
     *      against per-kind SIZE_CAPS.
     *   4. SongMediaStorage::stage() — writes to disk for FS kinds,
     *      returns bytes for DB kinds. Handles dir mkdir + chmod.
     *   5. INSERT tblSongMedia row, with SortOrder = (max+1) for the
     *      same (song, kind) so new uploads land at the bottom.
     *   6. On INSERT failure for an FS kind: unlink the staged file
     *      so it doesn't orphan.
     *   7. logActivity('song-media.upload', 'song', $songId, ...).
     * ----------------------------------------------------------------- */
    case 'song_media_upload':
        /* @disabled-visible: admin editor API (#1765) — media upload existence
           check over all songs regardless of public disabled state. */
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR
            . 'includes' . DIRECTORY_SEPARATOR . 'SongMediaStorage.php';

        $songId     = trim((string)($_POST['song_id'] ?? ''));
        $kind       = trim((string)($_POST['kind'] ?? ''));
        $annotation = trim((string)($_POST['annotation'] ?? ''));

        if ($songId === '' || !in_array($kind, SongMediaStorage::allKinds(), true)) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing or invalid song_id / kind.']);
            break;
        }
        if ($annotation !== '' && function_exists('mb_substr')) {
            $annotation = mb_substr($annotation, 0, 255);
        }

        if (!isset($_FILES['file']) || ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = $_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE;
            $msg = match ($err) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File exceeds the server upload size limit.',
                UPLOAD_ERR_NO_FILE                        => 'No file received — expected multipart with a "file" field.',
                UPLOAD_ERR_PARTIAL                        => 'Upload was interrupted.',
                default                                   => 'Upload failed.',
            };
            http_response_code(400);
            echo json_encode(['error' => $msg, 'phpError' => $err]);
            break;
        }

        $tmpPath  = (string)$_FILES['file']['tmp_name'];
        $origName = (string)($_FILES['file']['name'] ?? 'upload');
        $size     = (int)($_FILES['file']['size'] ?? 0);

        try {
            $db = getDbMysqli();
            if (!_songMedia_tableExists($db)) {
                http_response_code(503);
                echo json_encode(['error' => 'Song Media migration has not been run.']);
                break;
            }

            /* Song must exist — gives a clean 404 instead of an FK violation.
               @deleted-visible: write-path FK pre-check (#1694) — media attached
               to a hidden row survives restore; the FK holds either way. */
            $stmt = $db->prepare('SELECT 1 FROM tblSongs WHERE SongId = ? LIMIT 1');
            $stmt->bind_param('s', $songId);
            $stmt->execute();
            $exists = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            if (!$exists) {
                http_response_code(404);
                echo json_encode(['error' => 'Song not found.']);
                break;
            }

            /* MIME sniff + size cap. Returns canonical extension/mime. */
            $meta = SongMediaStorage::validateUpload($tmpPath, $kind, $size);

            /* Read bytes once + stage. FS kinds get a path back; DB
               kinds get the bytes for binding inline. */
            $bytes = file_get_contents($tmpPath);
            if ($bytes === false) {
                throw new \RuntimeException('Could not read upload tempfile.');
            }
            $staged = SongMediaStorage::stage($bytes, $kind, $meta['extension']);

            /* Sanitise the filename we record — keep just the basename
               + clamp length so a curator-pasted weirdness doesn't end
               up in our Content-Disposition header later. */
            $cleanName = basename($origName);
            $cleanName = preg_replace('/[\x00-\x1f\x7f]/', '', $cleanName) ?? 'upload';
            $cleanName = function_exists('mb_substr')
                ? mb_substr($cleanName, 0, 255)
                : substr($cleanName, 0, 255);

            /* SortOrder = (current max + 1) for this (song, kind) so
               new uploads append; the curator can drag-reorder later. */
            $stmt = $db->prepare(
                'SELECT COALESCE(MAX(SortOrder), -1) AS m FROM tblSongMedia WHERE SongId = ? AND Kind = ?'
            );
            $stmt->bind_param('ss', $songId, $kind);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $nextOrder = (int)($row['m'] ?? -1) + 1;

            $uploadedBy = isset($currentUser['id']) ? (int)$currentUser['id'] : null;
            $annotationOrNull = ($annotation !== '') ? $annotation : null;

            /* Insert. Note: bind_param 's' for the BLOB content works
               for our sub-16MB cap — mysqli is binary-safe; send_long_data
               isn't required here. */
            try {
                $stmt = $db->prepare(
                    'INSERT INTO tblSongMedia
                         (SongId, Kind, StorageBackend, FileName, MimeType, SizeBytes,
                          Sha256, Content, StoragePath, Annotation, SortOrder, UploadedBy)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->bind_param(
                    'sssssissssii',
                    $songId,
                    $kind,
                    $staged['backend'],
                    $cleanName,
                    $meta['mime'],
                    $size,
                    $staged['sha256'],
                    $staged['content'],
                    $staged['path'],
                    $annotationOrNull,
                    $nextOrder,
                    $uploadedBy
                );
                $stmt->execute();
                $newId = (int)$db->insert_id;
                $stmt->close();
                /* #1860 go-live — mint this media row's permanent IL-id (ILD…). */
                ilidStampNewRow($db, 'document', $newId);
            } catch (\Throwable $insertErr) {
                /* Roll back the staged file so it doesn't orphan. */
                if ($staged['backend'] === 'filesystem' && $staged['path'] !== null) {
                    SongMediaStorage::deleteStorage([
                        'StorageBackend' => 'filesystem',
                        'StoragePath'    => $staged['path'],
                    ]);
                }
                throw $insertErr;
            }

            /* #1862 — a new media row can flip HasAudio/HasSheetMusic; recompute
               the derived UNION (own failure boundary, never throws — see
               song_media_flags.php's header). Tree-derived wiring guard:
               tests/php/test-editor2-metadata-1862.php scans every
               `INSERT INTO tblSongMedia` and asserts this hook is referenced. */
            songMediaRecomputeFlags($db, $songId);

            if (function_exists('logActivity')) {
                logActivity(
                    'song-media.upload',
                    'song',
                    $songId,
                    [
                        'media_id'   => $newId,
                        'kind'       => $kind,
                        'backend'    => $staged['backend'],
                        'file_name'  => $cleanName,
                        'mime'       => $meta['mime'],
                        'size_bytes' => $size,
                        'sha256'     => $staged['sha256'],
                    ]
                );
            }

            echo json_encode([
                'ok'    => true,
                'media' => [
                    'id'              => $newId,
                    'kind'            => $kind,
                    'storage_backend' => $staged['backend'],
                    'file_name'       => $cleanName,
                    'mime_type'       => $meta['mime'],
                    'size_bytes'      => $size,
                    'annotation'      => $annotation,
                    'sort_order'      => $nextOrder,
                    'uploaded_by'     => $uploadedBy,
                    'uploaded_at'     => date('Y-m-d H:i:s'),
                    'stream_url'      => '/song-media/' . $newId,
                ],
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            /* SongMediaStorage throws \RuntimeException for user-fixable
               problems (wrong mime, oversize, empty); 400 those.
               Anything else is server-side → 500. */
            $userFacing = $e instanceof \RuntimeException || $e instanceof \InvalidArgumentException;
            http_response_code($userFacing ? 400 : 500);
            error_log('[song_media_upload] ' . $msg);
            echo json_encode(['error' => $userFacing ? $msg : 'Upload failed.']);
        }
        break;

    /* -----------------------------------------------------------------
     * SONG_MEDIA_UPDATE — patch the annotation on an existing row.
     * Only Annotation is mutable post-upload — kind / file / mime /
     * size are immutable (delete + re-upload to change them).
     *
     * POST: media_id, annotation
     * ----------------------------------------------------------------- */
    case 'song_media_update':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        $mediaId    = (int)($_POST['media_id'] ?? 0);
        $annotation = trim((string)($_POST['annotation'] ?? ''));
        if ($mediaId <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'media_id required.']);
            break;
        }
        if ($annotation !== '' && function_exists('mb_substr')) {
            $annotation = mb_substr($annotation, 0, 255);
        }
        $annotationOrNull = ($annotation !== '') ? $annotation : null;
        try {
            $db = getDbMysqli();
            if (!_songMedia_tableExists($db)) {
                http_response_code(404);
                echo json_encode(['error' => 'Media not found.']);
                break;
            }
            $stmt = $db->prepare(
                'UPDATE tblSongMedia SET Annotation = ? WHERE Id = ?'
            );
            $stmt->bind_param('si', $annotationOrNull, $mediaId);
            $stmt->execute();
            $touched = $stmt->affected_rows;
            $stmt->close();
            if ($touched === 0) {
                http_response_code(404);
                echo json_encode(['error' => 'Media not found.']);
                break;
            }
            if (function_exists('logActivity')) {
                logActivity(
                    'song-media.update',
                    'song-media',
                    (string)$mediaId,
                    ['annotation' => $annotation]
                );
            }
            echo json_encode(['ok' => true, 'media_id' => $mediaId]);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[song_media_update] ' . $e->getMessage());
            echo json_encode(['error' => 'Update failed.']);
        }
        break;

    /* -----------------------------------------------------------------
     * SONG_MEDIA_DELETE — remove a single media row (and its underlying
     * storage). FS-backed: unlinks the file too. DB-backed: blob goes
     * with the row.
     *
     * POST: media_id
     * ----------------------------------------------------------------- */
    case 'song_media_delete':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR
            . 'includes' . DIRECTORY_SEPARATOR . 'SongMediaStorage.php';

        $mediaId = (int)($_POST['media_id'] ?? 0);
        if ($mediaId <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'media_id required.']);
            break;
        }

        try {
            $db = getDbMysqli();
            if (!_songMedia_tableExists($db)) {
                http_response_code(404);
                echo json_encode(['error' => 'Media not found.']);
                break;
            }
            $stmt = $db->prepare(
                'SELECT Id, SongId, Kind, StorageBackend, StoragePath, FileName
                   FROM tblSongMedia WHERE Id = ? LIMIT 1'
            );
            $stmt->bind_param('i', $mediaId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                http_response_code(404);
                echo json_encode(['error' => 'Media not found.']);
                break;
            }

            /* Unlink first, then delete the row. If the unlink fails
               we still proceed — orphan files on disk are recoverable;
               leaving the row alive after a "delete me" is worse. */
            SongMediaStorage::deleteStorage([
                'StorageBackend' => (string)$row['StorageBackend'],
                'StoragePath'    => (string)($row['StoragePath'] ?? ''),
            ]);

            $stmt = $db->prepare('DELETE FROM tblSongMedia WHERE Id = ?');
            $stmt->bind_param('i', $mediaId);
            $stmt->execute();
            $stmt->close();

            /* #1862 — a removed media row can flip HasAudio/HasSheetMusic;
               recompute the derived UNION (own failure boundary, never throws).
               Tree-derived wiring guard: tests/php/test-editor2-metadata-1862.php
               scans every `DELETE FROM tblSongMedia` and asserts this reference. */
            songMediaRecomputeFlags($db, (string)$row['SongId']);

            if (function_exists('logActivity')) {
                logActivity(
                    'song-media.delete',
                    'song',
                    (string)$row['SongId'],
                    [
                        'media_id'  => $mediaId,
                        'kind'      => (string)$row['Kind'],
                        'backend'   => (string)$row['StorageBackend'],
                        'file_name' => (string)$row['FileName'],
                    ]
                );
            }

            echo json_encode(['ok' => true, 'deleted' => $mediaId]);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[song_media_delete] ' . $e->getMessage());
            echo json_encode(['error' => 'Delete failed.']);
        }
        break;

    /* -----------------------------------------------------------------
     * SONG_MEDIA_REORDER — rewrite SortOrder for one (song, kind)
     * group. The UI posts the new ordered list; we treat array index
     * as the new SortOrder and write each row in a single transaction.
     *
     * POST:
     *   song_id
     *   kind
     *   ids[] — list of media row Ids in the new order
     * ----------------------------------------------------------------- */
    case 'song_media_reorder':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST method required.']);
            break;
        }
        require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR
            . 'includes' . DIRECTORY_SEPARATOR . 'SongMediaStorage.php';

        $songId = trim((string)($_POST['song_id'] ?? ''));
        $kind   = trim((string)($_POST['kind'] ?? ''));
        $rawIds = $_POST['ids'] ?? [];
        if (!is_array($rawIds)) $rawIds = [];

        if ($songId === '' || !in_array($kind, SongMediaStorage::allKinds(), true)) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing or invalid song_id / kind.']);
            break;
        }

        $orderedIds = [];
        foreach ($rawIds as $raw) {
            $id = (int)$raw;
            if ($id > 0 && !in_array($id, $orderedIds, true)) $orderedIds[] = $id;
        }
        if (empty($orderedIds)) {
            echo json_encode(['ok' => true, 'reordered' => 0]);
            break;
        }

        try {
            $db = getDbMysqli();
            if (!_songMedia_tableExists($db)) {
                http_response_code(503);
                echo json_encode(['error' => 'Song Media migration has not been run.']);
                break;
            }
            $db->begin_transaction();
            try {
                /* UPDATE one row at a time, scoped to (song, kind, id)
                   so a curator can't accidentally reorder rows from
                   another song or another kind by passing the wrong
                   ids — the WHERE clause is the safety net. */
                $stmt = $db->prepare(
                    'UPDATE tblSongMedia SET SortOrder = ?
                      WHERE Id = ? AND SongId = ? AND Kind = ?'
                );
                $written = 0;
                foreach ($orderedIds as $i => $id) {
                    $stmt->bind_param('iiss', $i, $id, $songId, $kind);
                    $stmt->execute();
                    $written += $stmt->affected_rows;
                }
                $stmt->close();
                $db->commit();
            } catch (\Throwable $txErr) {
                try { $db->rollback(); } catch (\Throwable $_) {}
                throw $txErr;
            }

            if (function_exists('logActivity')) {
                logActivity(
                    'song-media.reorder',
                    'song',
                    $songId,
                    [
                        'kind'         => $kind,
                        'ordered_ids'  => $orderedIds,
                    ]
                );
            }

            echo json_encode(['ok' => true, 'reordered' => $written]);
        } catch (\Throwable $e) {
            http_response_code(500);
            error_log('[song_media_reorder] ' . $e->getMessage());
            echo json_encode(['error' => 'Reorder failed.']);
        }
        break;

    /* -----------------------------------------------------------------
     * delete_song (#1200 Phase 0 → SOFT delete since #1694 commit 4).
     * Originally the first real server-side delete (the legacy editor's
     * deleteSong() was CLIENT-ONLY and its toast lied, #1010) — a single
     * cascade DELETE. That destructive body now lives ONCE, in songPurge()
     * (includes/song_soft_delete.php), admin-only and reachable only from the
     * deleted state on /manage/deleted-songs; this endpoint hides the song
     * instead (IsDeleted = 1 + who/when/why, restorable). It previously
     * existed near-identically HERE and in api2.php — the modularity rule's
     * worst case for an irreversible operation — so both now delegate to the
     * ONE songSoftDelete() core. Still guarded by the #1200 CSRF gate + the
     * delete_songs entitlement; still never a false success.
     * ----------------------------------------------------------------- */
    case 'delete_song':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'POST method required.']);
            break;
        }
        /* CSRF — via validateCsrfRequest(), the shared same-origin check
           (rule #29). The editor posts JSON, so a token may ride an explicit
           X-CSRF-Token header; the header route is accepted too.

           WHY THIS CHANGED (#1695, 2026-07-31). It used to call
           `validateCsrf()` ALONE, which the review red-flag list names
           explicitly: a per-render baked `$_SESSION['csrf_token']` rotates,
           gets GC'd and differs across tabs, so a legitimate delete from a
           long-open editor tab is rejected with a bare "Invalid or missing
           CSRF token" — the SPORADIC failure rule #29 exists to remove.

           Two facts make the stricter check pointless rather than valuable:

           1. IT ADDED NO SECURITY. The file-level gate at the top of this
              file ALREADY requires validateCsrfRequest() for every POST, so
              no request reaches here without passing it. The inner check
              could only ever REJECT a request the outer one had accepted —
              i.e. contribute failures, never protection.

           2. THE ENDPOINT IS NO LONGER DESTRUCTIVE. This was defensible when
              delete_song ran a cascade DELETE. Since #1694 it performs a SOFT
              delete: the song is hidden and restorable in one click. The
              irreversible operation is `songPurge()`, which lives behind its
              own `purge_songs` entitlement and a server-enforced
              type-to-confirm on /manage/deleted-songs.

           The security sweep that found this deliberately did NOT change it,
           on the reasoning that loosening a destructive endpoint mid-sweep
           was not its call — correct at the time, and #1694/#1695 have since
           removed the premise. #1695 also widened `delete_songs` to editor+,
           so the stale-token failure now reaches many more people. */
        if (!validateCsrfRequest($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Invalid or missing CSRF token.']);
            break;
        }
        /* `delete_songs` entitlement (#1590, entitlement truth-up E1).
           ELI5: /manage/entitlements has a "Delete songs" checkbox. Until now
           nothing looked at it, so ticking or unticking it did nothing at all.
           This is the line that makes it mean something.
           Placed AFTER the CSRF check on purpose: request authenticity is
           established first, so a request that fails both is told about the
           forgery rather than about the permission map.
           EQUIVALENCE (no live behaviour change): the file-level gate at :47
           already requires `hasRole($role, 'editor')`, i.e. exactly
           {editor, admin, global_admin}. The default map for `delete_songs` is
           now the same three roles (it was admin+ only, which described the
           REVIEW page's wish rather than this endpoint's behaviour — see the
           note in includes/entitlements.php). So every role that reached this
           line yesterday still reaches it today; the only new outcome is that an
           operator who UNTICKS a role now gets what they asked for.
           @see appWeb/public_html/includes/entitlements.php */
        if (!userHasEntitlement('delete_songs', $currentUser['role'] ?? null)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'The delete_songs entitlement is required.']);
            break;
        }
        $delBody   = json_decode(file_get_contents('php://input') ?: '', true);
        $delSongId = trim((string)(is_array($delBody) ? ($delBody['songId'] ?? $delBody['id'] ?? '') : ($_GET['id'] ?? '')));
        /* `redirectTo` is ACCEPTED AND IGNORED (#1694, deliberately — the
           response says so rather than silently dropping it). A soft delete
           writes NOTHING to tblSongRedirects: a songRedirectRepoint() cannot
           be un-written, so restore must be a no-op on redirect state (the
           #1679 stranded-chain class). The relink happens at PURGE
           (/manage/deleted-songs), where the old redirect dance runs unchanged. */
        $delRedirectTo = trim((string)(is_array($delBody) ? ($delBody['redirectTo'] ?? '') : ''));
        /* Optional vocabulary (#1694): a songDeleteReasons() key + free note.
           An unknown reason refuses 422 (allow-list, rule #20; status is the
           contract, rule #35). */
        $delReason = trim((string)(is_array($delBody) ? ($delBody['reason'] ?? '') : ''));
        $delNote   = trim((string)(is_array($delBody) ? ($delBody['note'] ?? '') : ''));
        if ($delSongId === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'songId is required.']);
            break;
        }
        try {
            $db = getDbMysqli();
            /* song_soft_delete.php is a top-of-file require (:64) — the ONE
               lifecycle core both editor APIs delegate to. */
            $delBy   = (int)($currentUser['id'] ?? 0) ?: null;
            $verdict = songSoftDelete($db, $delSongId, $delBy, $delReason === '' ? null : $delReason, $delNote);
            if (!$verdict['ok']) {
                /* 400 empty id / 404 absent / 409 un-migrated or already
                   deleted / 422 unknown reason — relayed as-is. */
                http_response_code($verdict['status']);
                echo json_encode(['ok' => false, 'error' => $verdict['error'], 'deleted' => 0]);
                break;
            }
            logActivity('song.soft_delete', 'song', $delSongId, [
                'title'    => (string)($verdict['title'] ?? ''),
                'songbook' => (string)($verdict['songbook'] ?? ''),
                'reason'   => $delReason === '' ? null : $delReason,
                'note'     => $delNote,
            ]);
            echo json_encode([
                'ok'          => true,
                'deleted'     => 1,        /* back-compat: the one song left the catalogue */
                'softDeleted' => true,     /* NEW — restorable from /manage/deleted-songs */
                'songId'      => $delSongId,
                'redirectTo'  => null,     /* no redirect is ever written at soft-delete time */
            ] + ($delRedirectTo !== '' ? [
                'notice' => 'redirectTo is ignored on a soft delete — choose the relink target when the song is purged from /manage/deleted-songs (#1694).',
            ] : []));
        } catch (\Throwable $e) {
            error_log('[delete_song] ' . $e->getMessage());
            http_response_code(500);
            $delIsAdmin = isset($currentUser['role']) && hasRole($currentUser['role'], 'admin');
            echo json_encode([
                'ok'           => false,
                'error'        => 'Delete failed.',
                'error_detail' => $delIsAdmin ? $e->getMessage() : null,
            ]);
        }
        break;

    /* -----------------------------------------------------------------
     * Unknown action
     * ----------------------------------------------------------------- */
    default:
        http_response_code(400);
        echo json_encode(['error' => 'Unknown action. Use: load, save, save_song, save_song_tags, tag_search, credit_search, bulk_tag, list_revisions, restore_revision, get_song_links, add_song_link, remove_song_link, suggest_song_links, dismiss_song_link_suggestion, bulk_import_zip, bulk_import_status, song_media_list, song_media_upload, song_media_delete, song_media_reorder, delete_song']);
        break;
}


/* ===========================================================================
 * BULK_IMPORT_ZIP helpers (#664)
 *
 * Kept at the bottom of this file rather than in a new module: every other
 * editor write path lives in this same file (save / save_song / restore
 * etc.) and the helpers here are not used outside of `bulk_import_zip`.
 *
 * The folder + filename layout mirrors what the .importers/scrapers/* tools
 * emit into .SourceSongData/, so this is also the format curators see when
 * comparing source-of-truth lyrics to the live database row.
 * =========================================================================== */

/* ===========================================================================
 *  EasyWorship export (#1059)
 * ---------------------------------------------------------------------------
 * Builds an EasyWorship-style SQLite Songs.db: a `song` table (title /
 * author / copyright / reference_number) + a `word` table (song_id, words)
 * whose `words` column is RTF (slides separated by \par\par, lines by \par).
 * Written with the SQLite3 class (not PDO). NOTE: this produces the core
 * two-table schema the iHymns EasyWorship importer (#1058) round-trips; real
 * EasyWorship may expect additional index/FTS tables, so "does EW itself read
 * it" should be confirmed against a live EasyWorship install.
 *
 * _ewExport_rtfEscape() / _ewExport_buildRtf() / _ewExport_writeDb() moved to
 * includes/easyworship_export.php (#1678) so the v2 editor API
 * (manage/editor/api2.php) can reuse the SAME implementation instead of
 * forking it — epic #1601 is retiring this file, and the #1629 audit that
 * inventoried v1-only endpoints still in use by v2 missed this one.
 * `require_once`'d near the top of this file, ABOVE the switch (alongside
 * song_importers.php), NOT here — a require placed after the switch would
 * not have run yet when the `easyworship_export` case above executes.
 * =========================================================================== */
