<?php

declare(strict_types=1);

/**
 * iHymns — Admin: Songbooks
 *
 * CRUD surface for `tblSongbooks`. Gated by the `manage_songbooks`
 * entitlement. Safe-guards:
 *   - Abbreviation is the natural key on tblSongs.SongbookAbbr — renaming
 *     it is opt-in and cascades via an explicit "also rename song refs"
 *     checkbox.
 *   - Delete refuses if any song still references the abbreviation.
 *   - DisplayOrder is seeded by migrate-account-sync.php; the UI writes
 *     back whole-table updates so reordering is atomic.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
/* #1694 — soft-delete visibility predicate for the admin list's ActualSongCount. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'song_soft_delete.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'songbook-palette.php';
/* Shared validators (#719 PR 2a) — same rules used by the admin_songbook_*
   API endpoints in /api.php. Single source of truth so a tweak to the
   abbrev / colour / IETF-tag grammar lands on both surfaces in one go. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'songbook_validation.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'media_language.php';   /* #2137 — the shared language rules (mediaLanguageTagForStorage() for the bulk song-language action) */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'external_link_helpers.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'language_names.php'; /* also: bcp47SubtagSearch() — BCP 47 registry plan §4.3 */
/* #1765 — PUBLICATION_IDENTIFIER_TYPES + mediaIdentifierPublicationClean(),
   the ONE validator for the ark_id / openlibrary_work_id /
   openlibrary_edition_id fields below (Feature 3). Never hand-roll a
   second copy of the shape check. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'media_identifiers.php';
/* #93 — IHYMNS_PUBLISHER_ROLES vocabulary for the multi-publisher picker's
   per-row Role dropdown + its server-side validation (VARCHAR not ENUM,
   rule #20). One map, PHP + JS both read it; never a hand-rolled role list. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'publisher_helpers.php';
/* Places registry helper — exposes placeColumnExists() so the
   create / update paths can persist PublicationCityId alongside
   the legacy PublicationCity display string only when the
   places-adoption migration has landed. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'places.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'ilyrics_id.php';   /* #1860 go-live — ilidStampNewRow() for the create + quick-create (MARCXML) actions below */
/* Licence vocabulary (#1769 P4 Commit C) — the ONE registry the songbook
   default rights-key pickers draw from + validate against (rule #35, no second
   list). Falls back to the byte-exact P1 seeds on an un-migrated install. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'licence_registry.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'webhooks.php';   /* #1909 — webhookEmitSongbookEvent(), fired beside the songbook.create/edit/delete logActivity (dormant no-op) */
/* #1993 (rule #22) — the shared songbook CREATE validate+write core. The
   `create` case below and the new guided-wizard `wizard_create_songbook`
   case both delegate to songbookAdminValidateCreate()/…Create() — the SAME
   functions api.php's admin_songbook_create API twin now calls too — so
   the three create funnels can never drift apart again. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'songbook_admin.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'time_display.php'; /* #2290 shared <time> element, viewer-local via js/utils/datetime.js */
/* #1999 — the shared "Get started" empty-state launcher, rendered in the
   list table's empty row below (points at the SAME guided wizard the
   header button above already opens — rule #1, one shared partial). */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'wizard-empty-state.php';

adminRequireSignedIn();
$currentUser = getCurrentUser();
if (!$currentUser || !userHasEntitlement('manage_songbooks', $currentUser['role'] ?? null)) {
    adminDenyEntitlement('manage_songbooks');
}
$activePage = 'songbooks';

$error   = '';
$success = '';
/* #782 phase E — populated by the `family_manifest` POST action below.
   When non-null the page renders the plan table at the bottom of the
   admin surface so the curator can review before a confirmed re-submit. */
$manifestPreview = null;
$db      = getDbMysqli();

/* ---- GET ?action=pick_colour&abbr=XX (#772) -----------------------------
 * JSON helper for the edit-songbook modal's "Pick distinctive colour"
 * button. Calls pickAutoSongbookColour() to choose a hex that isn't
 * already in use by any other songbook (the picker reads tblSongbooks
 * itself to compute the avoid-set, so the result is guaranteed
 * distinctive across the live catalogue). Empty / missing abbr falls
 * back to a generic seed so a brand-new songbook in the create form
 * can still get a suggestion.
 *
 * Admin role required — same gate as the bulk auto-colour actions.
 * ----------------------------------------------------------------------- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && ($_GET['action'] ?? '') === 'pick_colour'
) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    if (!in_array(($currentUser['role'] ?? ''), ['admin', 'global_admin'], true)) {
        http_response_code(403);
        echo json_encode(['error' => 'Admin role required.']);
        exit;
    }
    $abbr = trim((string)($_GET['abbr'] ?? ''));
    if ($abbr === '') {
        /* Use a 6-char random seed so a fresh-songbook caller still
           gets a distinctive suggestion via the hash fallback path. */
        $abbr = substr(bin2hex(random_bytes(3)), 0, 6);
    }
    try {
        require_once __DIR__ . DIRECTORY_SEPARATOR
            . 'includes' . DIRECTORY_SEPARATOR
            . 'songbook-palette.php';
        $hex = pickAutoSongbookColour($db, $abbr);
        echo json_encode(['colour' => $hex]);
    } catch (\Throwable $e) {
        error_log('[manage songbooks pick_colour] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Could not pick a colour.']);
    }
    exit;
}

/* ---- GET ?action=marcxml_export&abbr=XX (#1765 Feature 5) ---------------
 * Streams the songbook as a downloadable MARCXML (library-catalogue
 * interchange) file via the shared helper. Admin-gated like the other GET
 * endpoints; read-only; emitted BEFORE any page HTML. SELECT * so the two
 * OpenLibrary columns are picked up only when the migration has landed
 * (`?? ''` drops any absent column) — degrade-safe on an un-migrated
 * install. @disabled-visible: admin surface (#1765) — a disabled songbook
 * is still exportable by an admin. */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && ($_GET['action'] ?? '') === 'marcxml_export'
) {
    if (!in_array(($currentUser['role'] ?? ''), ['admin', 'global_admin'], true)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Admin role required.';
        exit;
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'marcxml_admin.php';
    $abbr = trim((string)($_GET['abbr'] ?? ''));
    $stmt = $db->prepare('SELECT * FROM tblSongbooks WHERE Abbreviation = ? LIMIT 1');
    $stmt->bind_param('s', $abbr);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Songbook not found.';
        exit;
    }
    marcxmlAdmin_sendExport([
        'Name'                 => $row['Name'] ?? '',
        'Publisher'            => $row['Publisher'] ?? '',
        'PublicationYear'      => $row['PublicationYear'] ?? '',
        'Isbn'                 => $row['Isbn'] ?? '',
        'Lccn'                 => $row['Lccn'] ?? '',
        'OclcNumber'           => $row['OclcNumber'] ?? '',
        'Language'             => $row['Language'] ?? '',
        'ArkId'                => $row['ArkId'] ?? '',
        'OpenLibraryWorkId'    => $row['OpenLibraryWorkId'] ?? '',
        'OpenLibraryEditionId' => $row['OpenLibraryEditionId'] ?? '',
        'WikipediaUrl'         => $row['WikipediaUrl'] ?? '',
    ], [], [], 'songbook', (string)($row['Abbreviation'] ?? 'songbook'));
}

/* ---- GET ?action=script_search&q=… (#681 / renamed table in #738) ------
 * JSON typeahead for the IETF BCP 47 picker's Script field. LEGACY ALIAS
 * (BCP 47 registry plan §4.3, rule #33 — links outlive code): the picker
 * itself moved to the public `/api?action=script_search` action, but this
 * admin-only URL stays live for anyone still linking to it. Delegates to
 * the SAME shared core the public action uses (bcp47SubtagSearch(),
 * includes/language_names.php — rule #22, never a second copy of the
 * dual-table-name probe / query shape).
 * ----------------------------------------------------------------------- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && ($_GET['action'] ?? '') === 'script_search'
) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    $q     = trim((string)($_GET['q'] ?? ''));
    $limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));
    try {
        echo json_encode(bcp47SubtagSearch($db, 'script', $q, $limit), JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        error_log('[script_search] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Search failed.']);
    }
    exit;
}

/* ---- GET ?action=region_search&q=… (#681) ------------------------------
 * Same shape as script_search, against tblRegions. LEGACY ALIAS — see the
 * script_search comment immediately above; delegates to the same shared
 * bcp47SubtagSearch() core.
 * ----------------------------------------------------------------------- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && ($_GET['action'] ?? '') === 'region_search'
) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    $q     = trim((string)($_GET['q'] ?? ''));
    $limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));
    try {
        echo json_encode(bcp47SubtagSearch($db, 'region', $q, $limit), JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        error_log('[region_search] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Search failed.']);
    }
    exit;
}

/* ---- GET ?action=affiliation_search&q=… (#670) -------------------------
 * JSON typeahead endpoint for the Songbook edit modal's Affiliation
 * field. Returns up to `limit` matching rows from
 * tblSongbookAffiliations, ranked by current usage in tblSongbooks
 * (most-cited first) so a curator's recent additions surface
 * straight away. Same auth gate as the page itself
 * (`manage_songbooks` entitlement); returns an empty list rather
 * than 4xx when the query is empty so the caller's onInput handler
 * stays trivial. Exits early so no page HTML follows.
 * ----------------------------------------------------------------------- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && ($_GET['action'] ?? '') === 'affiliation_search'
) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    $q     = trim((string)($_GET['q'] ?? ''));
    $limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));

    /* Empty query → empty list. We don't 400 because the typeahead
       calls this on every keystroke, including the first one before
       the user has typed anything. */
    if ($q === '') {
        echo json_encode(['suggestions' => []]);
        exit;
    }

    /* Probe whether the registry table exists yet. New deployments
       that haven't run migrate-songbook-affiliations.php should not
       see a 500 — return an empty list and log a server-side note so
       the migration prompt on /manage/setup-database is the cure. */
    $hasRegistry = false;
    try {
        $probe = $db->prepare(
            "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'tblSongbookAffiliations' LIMIT 1"
        );
        $probe->execute();
        $hasRegistry = $probe->get_result()->fetch_row() !== null;
        $probe->close();
    } catch (\Throwable $e) {
        error_log('[affiliation_search] probe failed: ' . $e->getMessage());
    }
    if (!$hasRegistry) {
        echo json_encode([
            'suggestions' => [],
            'note'        => 'tblSongbookAffiliations not yet created — run /manage/setup-database',
        ]);
        exit;
    }

    /* Substring match anywhere in the name (LIKE %q%). Real-world
       affiliation strings are short enough that ranking by current
       usage in tblSongbooks (a LEFT JOIN + COUNT) is fine; the
       registry will be small (low hundreds at most). */
    try {
        $like = '%' . $q . '%';
        /* @disabled-visible: admin surface (#1765) — affiliation typeahead on the
           songbooks management page; the usage count spans all books regardless
           of public disabled state (disabled books are still managed here). */
        $stmt = $db->prepare(
            'SELECT a.Name AS name,
                    (SELECT COUNT(*) FROM tblSongbooks b WHERE b.Affiliation = a.Name) AS songbookCount
               FROM tblSongbookAffiliations a
              WHERE a.Name LIKE ?
              ORDER BY songbookCount DESC, a.Name ASC
              LIMIT ?'
        );
        $stmt->bind_param('si', $like, $limit);
        $stmt->execute();
        $res = $stmt->get_result();
        $suggestions = [];
        while ($row = $res->fetch_assoc()) {
            $suggestions[] = [
                'name'          => (string)$row['name'],
                'songbookCount' => (int)$row['songbookCount'],
            ];
        }
        $stmt->close();
        echo json_encode(['suggestions' => $suggestions], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        error_log('[affiliation_search] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Search failed.']);
    }
    exit;
}

/* ---- GET ?action=parent_search&q=…&exclude_id=… (#782 phase B) --------
 * JSON typeahead for the edit-modal's "Parent songbook" picker. Returns
 * matching rows from tblSongbooks ranked by usage (most-cited as a
 * parent first, then alphabetical) so the Christ in Song / Mission
 * Praise heads surface above one-off siblings.
 *
 * `exclude_id` is the row currently being edited. We omit it from the
 * results AND recursively omit every descendant of it — picking a
 * descendant as the new parent would create a cycle, and showing it
 * in the dropdown only to reject on save is a worse UX than just
 * not offering it. (Phase B "light" cycle detection still runs on the
 * server-side update path as a defence-in-depth — a curator hitting the
 * endpoint directly can't smuggle a cycle in.)
 *
 * Pre-migration safe: probes for the ParentSongbookId column and
 * returns an empty list with a `note` if the schema isn't there yet,
 * so the admin page renders cleanly on a deployment that hasn't run
 * migrate-parent-songbooks.php.
 * ----------------------------------------------------------------------- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && ($_GET['action'] ?? '') === 'parent_search'
) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    $q         = trim((string)($_GET['q'] ?? ''));
    $limit     = max(1, min(50, (int)($_GET['limit'] ?? 20)));
    $excludeId = (int)($_GET['exclude_id'] ?? 0);

    $hasParentCol = false;
    try {
        $probe = $db->prepare(
            "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME   = 'tblSongbooks'
                AND COLUMN_NAME  = 'ParentSongbookId'
              LIMIT 1"
        );
        $probe->execute();
        $hasParentCol = $probe->get_result()->fetch_row() !== null;
        $probe->close();
    } catch (\Throwable $e) {
        error_log('[parent_search] probe failed: ' . $e->getMessage());
    }
    if (!$hasParentCol) {
        echo json_encode([
            'suggestions' => [],
            'note'        => 'tblSongbooks.ParentSongbookId not yet present — run /manage/setup-database',
        ]);
        exit;
    }

    /* Build the descendant-of-exclude set so the typeahead never
       offers a child as a candidate parent. BFS against the ParentFK,
       capped at 32 levels to bound the walk in pathological data
       (real catalogues never go more than ~3 deep). */
    $descendants = [];
    if ($excludeId > 0) {
        $descendants[$excludeId] = true;
        $frontier = [$excludeId];
        $depth    = 0;
        $stmt     = $db->prepare(
            'SELECT Id FROM tblSongbooks WHERE ParentSongbookId = ?'
        );
        while ($frontier && $depth < 32) {
            $next = [];
            foreach ($frontier as $parentId) {
                $stmt->bind_param('i', $parentId);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($row = $res->fetch_row()) {
                    $cid = (int)$row[0];
                    if (!isset($descendants[$cid])) {
                        $descendants[$cid] = true;
                        $next[] = $cid;
                    }
                }
            }
            $frontier = $next;
            $depth++;
        }
        $stmt->close();
    }

    /* Empty query → still return the top-N most-used parents so the
       picker shows something useful as soon as the field is focused.
       This mirrors what curators expect from the affiliation typeahead. */
    try {
        $like   = '%' . $q . '%';
        $excl   = array_keys($descendants);
        /* Build the IN(...) placeholders from the descendant count.
           Always at least one placeholder so the prepared SQL stays
           constant-shape when nothing is excluded — bind a sentinel 0. */
        $exclPh = $excl ? implode(',', array_fill(0, count($excl), '?')) : '0';

        if ($q === '') {
            $sql = "SELECT b.Id, b.Abbreviation, b.Name, b.Language,
                           (SELECT COUNT(*) FROM tblSongbooks c WHERE c.ParentSongbookId = b.Id) AS childCount
                      FROM tblSongbooks b
                     WHERE b.Id NOT IN ($exclPh)
                     ORDER BY childCount DESC, b.Name ASC
                     LIMIT ?";
            $stmt = $db->prepare($sql);
            $types = str_repeat('i', count($excl) ?: 1) . 'i';
            $args  = $excl ?: [0];
            $args[] = $limit;
            $stmt->bind_param($types, ...$args);
        } else {
            $sql = "SELECT b.Id, b.Abbreviation, b.Name, b.Language,
                           (SELECT COUNT(*) FROM tblSongbooks c WHERE c.ParentSongbookId = b.Id) AS childCount
                      FROM tblSongbooks b
                     WHERE b.Id NOT IN ($exclPh)
                       AND (b.Name LIKE ? OR b.Abbreviation LIKE ?)
                     ORDER BY childCount DESC, b.Name ASC
                     LIMIT ?";
            $stmt = $db->prepare($sql);
            $types = str_repeat('i', count($excl) ?: 1) . 'ssi';
            $args  = $excl ?: [0];
            $args[] = $like;
            $args[] = $like;
            $args[] = $limit;
            $stmt->bind_param($types, ...$args);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        $suggestions = [];
        while ($row = $res->fetch_assoc()) {
            $suggestions[] = [
                'id'           => (int)$row['Id'],
                'abbreviation' => (string)$row['Abbreviation'],
                'name'         => (string)$row['Name'],
                'language'     => (string)($row['Language'] ?? ''),
                'childCount'   => (int)$row['childCount'],
            ];
        }
        $stmt->close();
        echo json_encode(['suggestions' => $suggestions], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        error_log('[parent_search] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Search failed.']);
    }
    exit;
}

/* ---- GET ?action=compiler_search&q=… (#831) ---------------------------
 * JSON typeahead for the edit-modal Compilers picker. Returns rows
 * from tblMusicians matching the query, preferring people who are
 * already cited in the catalogue (name appears in any of the song-
 * credit tables) — keeps real contributors above bare registry rows.
 *
 * Empty `q` returns the most-cited people so the field surfaces useful
 * candidates as soon as it's focused, mirroring the affiliation +
 * parent typeaheads.
 *
 * Pre-migration safe: no schema dependency on tblSongbookCompilers
 * itself (we're searching the existing tblMusicians), so the
 * endpoint works as soon as the musicians registry has rows.
 * ----------------------------------------------------------------------- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && ($_GET['action'] ?? '') === 'compiler_search'
) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    $q     = trim((string)($_GET['q'] ?? ''));
    $limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));

    /* tblMusicians is the registry; safe to assume it exists at
       this point (it's part of the core schema since #545 / install).
       Defensive fallback — if it really isn't there, return empty. */
    try {
        $probe = $db->query(
            "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblMusicians' LIMIT 1"
        );
        if (!$probe || $probe->fetch_row() === null) {
            echo json_encode([
                'suggestions' => [],
                'note'        => 'tblMusicians not yet created — run /manage/setup-database',
            ]);
            exit;
        }
    } catch (\Throwable $e) {
        error_log('[compiler_search] probe failed: ' . $e->getMessage());
    }

    try {
        if ($q === '') {
            $sql = 'SELECT Id, Name, Slug FROM tblMusicians
                     WHERE COALESCE(IsSpecialCase, 0) = 0
                     ORDER BY Name ASC
                     LIMIT ?';
            $stmt = $db->prepare($sql);
            $stmt->bind_param('i', $limit);
        } else {
            $like = '%' . $q . '%';
            $sql  = 'SELECT Id, Name, Slug FROM tblMusicians
                      WHERE Name LIKE ?
                        AND COALESCE(IsSpecialCase, 0) = 0
                      ORDER BY Name ASC
                      LIMIT ?';
            $stmt = $db->prepare($sql);
            $stmt->bind_param('si', $like, $limit);
        }
        $stmt->execute();
        $res  = $stmt->get_result();
        $sugg = [];
        while ($row = $res->fetch_assoc()) {
            $sugg[] = [
                'id'   => (int)$row['Id'],
                'name' => (string)$row['Name'],
                'slug' => (string)($row['Slug'] ?? ''),
            ];
        }
        $stmt->close();
        echo json_encode(['suggestions' => $sugg], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        error_log('[compiler_search] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Search failed.']);
    }
    exit;
}

/* ---- GET ?action=publisher_search&q=… (#93) --------------------------
 * JSON typeahead for BOTH the free-text Publisher field (datalist, create
 * + edit) and the edit-modal multi-publisher registry picker. Returns
 * active tblPublishers rows matching the query. Pre-migration safe — an
 * INFORMATION_SCHEMA probe returns [] (not a 500) when tblPublishers
 * hasn't been created yet, so the field degrades to a plain text box.
 * ----------------------------------------------------------------------- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && ($_GET['action'] ?? '') === 'publisher_search'
) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    $q     = trim((string)($_GET['q'] ?? ''));
    $limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));
    try {
        /* #1864 — pre-check kept (rather than folded into the shared core's
           own silent [] degradation) so this page's distinct "run
           /manage/setup-database" CTA note survives the refactor; the row
           SELECT itself now delegates to the ONE shared query core
           (rule #22) instead of a second inline copy. */
        if (!publisherTableExists($db)) {
            echo json_encode(['suggestions' => [], 'note' => 'tblPublishers not yet created — run /manage/setup-database']);
            exit;
        }
        $sugg = publisherSearchRows($db, $q, $limit);
        echo json_encode(['suggestions' => $sugg], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        error_log('[publisher_search] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Search failed.']);
    }
    exit;
}

/* ---- GET ?action=apply_song_language_count&songbook_id=… (#873) -------
 * JSON impact-preview for the "Apply this language to all songs in this
 * songbook" cleanup action. Returns:
 *   - untagged: count of songs in the book with no Language set
 *   - tagged:   count of songs already carrying a Language tag
 *   - distinct_old_tags: up to 10 example old tags (for the confirm
 *                        dialog: "7 already-tagged songs will be
 *                        overwritten — current tags: en, en-GB, …")
 * Lets the JS handler render an honest confirm dialog before any
 * destructive UPDATE runs. Editor+ role required (matches the rest
 * of the songbook write path).
 * ----------------------------------------------------------------------- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && ($_GET['action'] ?? '') === 'apply_song_language_count'
) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    if (!in_array(($currentUser['role'] ?? ''), ['editor', 'admin', 'global_admin'], true)) {
        http_response_code(403);
        echo json_encode(['error' => 'Editor role required.']);
        exit;
    }
    $songbookId = (int)($_GET['songbook_id'] ?? 0);
    if ($songbookId <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'songbook_id required.']);
        exit;
    }
    try {
        /* Resolve the songbook abbreviation — tblSongs joins by
           SongbookAbbr (string), not SongbookId (int). 404 if the
           id doesn't exist. */
        $stmt = $db->prepare('SELECT Abbreviation FROM tblSongbooks WHERE Id = ? LIMIT 1');
        $stmt->bind_param('i', $songbookId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            http_response_code(404);
            echo json_encode(['error' => 'Songbook not found.']);
            exit;
        }
        $abbr = (string)$row['Abbreviation'];

        /* @deleted-visible: this preview must count the SAME rows the bulk
           `UPDATE tblSongs SET Language …` below will touch — and that write
           is deliberately unfiltered (#1694: writing a hidden row is harmless
           and restore-preserving). A filtered preview would under-state what
           the confirm dialog is confirming. */
        $stmt = $db->prepare(
            "SELECT
                SUM(CASE WHEN Language IS NULL OR Language IN ('', 'und') THEN 1 ELSE 0 END) AS untagged,
                SUM(CASE WHEN Language IS NOT NULL AND Language NOT IN ('', 'und') THEN 1 ELSE 0 END) AS tagged
              FROM tblSongs
             WHERE SongbookAbbr = ?"
        );
        $stmt->bind_param('s', $abbr);
        $stmt->execute();
        $counts = $stmt->get_result()->fetch_assoc() ?: ['untagged' => 0, 'tagged' => 0];
        $stmt->close();

        /* Sample distinct existing tags for the confirm dialog —
           the curator wants to know what they're about to overwrite.
           Capped at 10 so the dialog stays readable. */
        /* @deleted-visible: same reason as the counts above — the sample
           shows what the unfiltered overwrite would replace. */
        $stmt = $db->prepare(
            "SELECT DISTINCT Language
               FROM tblSongs
              WHERE SongbookAbbr = ?
                AND Language IS NOT NULL
                AND Language NOT IN ('', 'und')
              ORDER BY Language ASC
              LIMIT 10"
        );
        $stmt->bind_param('s', $abbr);
        $stmt->execute();
        $tagsRes = $stmt->get_result();
        $tags = [];
        while ($t = $tagsRes->fetch_row()) $tags[] = (string)$t[0];
        $stmt->close();

        echo json_encode([
            'songbook_id'        => $songbookId,
            'abbreviation'       => $abbr,
            'untagged'           => (int)($counts['untagged'] ?? 0),
            'tagged'             => (int)($counts['tagged']   ?? 0),
            'distinct_old_tags'  => $tags,
        ], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        error_log('[apply_song_language_count] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Could not count songs.']);
    }
    exit;
}

/* ---- POST ?action=apply_song_language (#873) ---------------------------
 * Performs the bulk UPDATE: sets tblSongs.Language = $language for
 * every song in the songbook. Two modes:
 *   overwrite=0 (default): only fills untagged songs
 *                          (no Language, or 'und' = not set)
 * Titles are then adjusted to the new language (#2544, D-232); the changes are
 * listed under one batch on the clean-up page, where they can be undone.
 *   overwrite=1:           overwrites every song's Language regardless
 *
 * Logs to tblActivityLog as 'songbook.apply_song_language' with the
 * affected count + mode + new language for after-the-fact review.
 * Editor+ role required, CSRF validated.
 * ----------------------------------------------------------------------- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && ($_GET['action'] ?? '') === 'apply_song_language'
) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    if (!validateCsrfRequest((string)($_POST['csrf_token'] ?? ''))) {
        /* Keep this endpoint's own {"error": …} shape (its client reads
           `.error`); only the wording changes to the friendlier one. */
        adminDenyCsrf([
            'format' => 'json',
            'json'   => ['error' => 'Your session expired. Reload the page and try again.'],
        ]);
    }
    if (!in_array(($currentUser['role'] ?? ''), ['editor', 'admin', 'global_admin'], true)) {
        http_response_code(403);
        echo json_encode(['error' => 'Editor role required.']);
        exit;
    }

    $songbookId = (int)($_POST['songbook_id'] ?? 0);
    $language   = trim((string)($_POST['language'] ?? ''));
    $overwrite  = !empty($_POST['overwrite']);

    if ($songbookId <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'songbook_id required.']);
        exit;
    }
    if ($language === '') {
        http_response_code(400);
        echo json_encode(['error' => 'language required — songbook has no Language set.']);
        exit;
    }
    /* #2137 — the shared policy rule decides (MWBM-MEDIA-LANG LANG-001): the
       tag is tidied (letter case, retired codes) and a value that is not a
       language tag, or is too long for the column, is refused with the same
       plain sentence every other form uses. This replaced a loose local
       pattern that even let an underscore through ("pt_BR"), which is not a
       language tag at all. */
    try {
        $canonicalLanguage = mediaLanguageTagForStorage($language);
    } catch (\RuntimeException $e) {
        http_response_code(503);
        echo json_encode(['error' => $e->getMessage()]);
        exit;
    }
    if (!is_string($canonicalLanguage)) {
        http_response_code(400);
        echo json_encode(['error' => mediaLanguageRefusalMessage($language)]);
        exit;
    }
    $language = $canonicalLanguage;

    try {
        /* Resolve abbreviation. */
        $stmt = $db->prepare('SELECT Abbreviation FROM tblSongbooks WHERE Id = ? LIMIT 1');
        $stmt->bind_param('i', $songbookId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            http_response_code(404);
            echo json_encode(['error' => 'Songbook not found.']);
            exit;
        }
        $abbr = (string)$row['Abbreviation'];

        /* Only-fill-untagged path adds an extra WHERE clause. 'und' is how a song
           with no language is stored, so it is filled too. */
        $where = $overwrite
            ? 'SongbookAbbr = ?'
            : "SongbookAbbr = ? AND (Language IS NULL OR Language IN ('', 'und'))";
        require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'song_title_language.php';
        $batch = bin2hex(random_bytes(16));
        @set_time_limit(300);   // every filled song's title is looked at

        /* One transaction: the languages and the titles change together or not at all. */
        $db->begin_transaction();
        try {
            /* @deleted-visible: the same rows the unfiltered UPDATE below writes. */
            /* @disabled-visible: staff write, any songbook (#1765). */
            $stmt = $db->prepare("SELECT SongId, Language FROM tblSongs WHERE {$where} FOR UPDATE");
            $stmt->bind_param('s', $abbr);
            $stmt->execute();
            $before = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'Language', 'SongId');
            $stmt->close();

            $stmt = $db->prepare("UPDATE tblSongs SET Language = ? WHERE {$where}");
            $stmt->bind_param('ss', $language, $abbr);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();

            $followed = songTitlesFollowLanguage($db, $before, [], (int)($currentUser['id'] ?? 0) ?: null, $batch);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
        songTitlesFollowLog($followed, $batch);

        if (function_exists('logActivity')) {
            logActivity(
                'songbook.apply_song_language',
                'songbook',
                (string)$songbookId,
                [
                    'abbreviation' => $abbr,
                    'language'     => $language,
                    'mode'         => $overwrite ? 'overwrite' : 'fill_only',
                    'affected'     => $affected,
                ]
            );
        }

        echo activityLogJsonEncode([
            'ok'           => true,
            'affected'     => (int)$affected,
            'mode'         => $overwrite ? 'overwrite' : 'fill_only',
            'language'     => $language,
            'abbreviation' => $abbr,
            'titlesAdjusted' => count($followed['changed']),
            'titlesToCheck'  => count($followed['check']),
        ], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        error_log('[apply_song_language] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Update failed.']);
    }
    exit;
}

/* ---- Cycle-detection helper for #782 phase B --------------------------
 * Walks ParentSongbookId upward from $candidateParent and returns true
 * if the chain hits $rowId — i.e. setting that parent would create a
 * cycle. Capped at 64 hops to bound pathological data (the FK chain
 * never legitimately goes more than ~3 deep — English CIS → vernacular
 * CIS, MP1 → MP2 → MP-Combined). NULL parent terminates cleanly.
 * ----------------------------------------------------------------------- */
function _wouldCreateParentCycle(mysqli $db, int $rowId, int $candidateParent): bool
{
    /* @disabled-visible: admin surface (#1765) — parent-cycle guard for the
       songbook hierarchy editor; walks all books regardless of public disabled
       state (a disabled book is still a valid parent/child in admin). */
    if ($candidateParent <= 0 || $rowId <= 0) return false;
    if ($candidateParent === $rowId)          return true;
    $current = $candidateParent;
    $stmt    = $db->prepare('SELECT ParentSongbookId FROM tblSongbooks WHERE Id = ?');
    $hops    = 0;
    while ($current > 0 && $hops < 64) {
        $stmt->bind_param('i', $current);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        if (!$row) break;
        $next = $row[0] !== null ? (int)$row[0] : 0;
        if ($next === $rowId) { $stmt->close(); return true; }
        $current = $next;
        $hops++;
    }
    $stmt->close();
    return false;
}

/* Local closures over $db that wrap the shared helpers in
   includes/songbook_validation.php. The shared helpers are plain
   functions (no captured state); these wrappers exist solely so the
   call sites below can keep their existing `$registerAffiliation(...)`
   / `$validateAbbr(...)` syntax without re-piping $db through every
   call. (#719 PR 2a) */
$registerAffiliation = function (?string $name) use ($db): void {
    registerSongbookAffiliation($db, $name);
};
$validateAbbr   = fn(string $abbr): ?string => validateSongbookAbbr($abbr);
$validateColour = fn(string $c): ?string    => validateSongbookColour($c);

/* Probe for the series schema BEFORE the POST handler so the
   series-membership reconciliation block inside it can gate on
   $hasSeriesSchema. Without this hoist the variable was first
   defined ~1000 lines down (in the dashboard render section)
   AFTER the POST handler had already returned, so every save
   silently skipped its series block. The data-fetch (allSeries +
   sbSeriesMap) stays down with the render where it's actually
   consumed. */
$hasSeriesSchema = false;
try {
    $probeSeries = $db->prepare(
        "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
          WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME   = 'tblSongbookSeries'
          LIMIT 1"
    );
    $probeSeries->execute();
    $hasSeriesSchema = $probeSeries->get_result()->fetch_row() !== null;
    $probeSeries->close();
} catch (\Throwable $_e) { /* probe failure → series UI stays hidden */ }

/* Probe for tblSongbookCompilers (#831). Same hoist rationale as
   $hasSeriesSchema — the POST handler's reconciliation block needs
   the flag, so we can't defer the probe to the render section. */
$hasCompilersSchema = false;
try {
    $probeComp = $db->prepare(
        "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
          WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME   = 'tblSongbookCompilers'
          LIMIT 1"
    );
    $probeComp->execute();
    $hasCompilersSchema = $probeComp->get_result()->fetch_row() !== null;
    $probeComp->close();
} catch (\Throwable $_e) { /* probe failure → compilers UI stays hidden */ }

/* Probe for tblSongbookPublishers (#93) — the multi-publisher M:N. Same hoist
   rationale as $hasCompilersSchema: the POST handler's reconciliation block +
   the render map both need the flag. Pre-migration deployments skip the whole
   publisher picker silently and the free-text Publisher field stays authoritative. */
$hasPublishersSchema = false;
try {
    $probePub = $db->prepare(
        "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
          WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME   = 'tblSongbookPublishers'
          LIMIT 1"
    );
    $probePub->execute();
    $hasPublishersSchema = $probePub->get_result()->fetch_row() !== null;
    $probePub->close();
} catch (\Throwable $_e) { /* probe failure → publisher picker stays hidden */ }

/* Probe for tblSongbookAlternativeTitles (#832). Same hoist
   rationale as $hasSeriesSchema — POST handler needs the gate. */
$hasAltNamesSchema = false;
try {
    $probeAlt = $db->prepare(
        "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
          WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME   = 'tblSongbookAlternativeTitles'
          LIMIT 1"
    );
    $probeAlt->execute();
    $hasAltNamesSchema = $probeAlt->get_result()->fetch_row() !== null;
    $probeAlt->close();
} catch (\Throwable $_e) { /* probe failure → alt-names UI stays hidden */ }

/* Probe for the external-links schema (#833). Same hoist rationale —
   POST handler's reconciliation block needs the gate. */
$hasExtLinksSchema = false;
try {
    $probeEx = $db->prepare(
        "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
          WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME   = 'tblSongbookExternalLinks'
          LIMIT 1"
    );
    $probeEx->execute();
    $hasExtLinksSchema = $probeEx->get_result()->fetch_row() !== null;
    $probeEx->close();
} catch (\Throwable $_e) { /* probe failure → external-links UI stays hidden */ }

/* #1765 — Feature 1 (disable toggle) / Feature 2 (public-domain checkbox) /
   Feature 3 (OpenLibrary identifier pair). Same hoist rationale as the four
   probes above — both the POST handler (the new 'toggle_disable' action +
   the create/update handlers' schema-tolerant secondary UPDATEs) and the
   render section below need these flags, so they're computed once here
   rather than twice. Each is independently probed (mirrors
   SongData::_songbookFlagsSelect()'s / _songbookOpenLibrarySelect()'s own
   lockstep pattern) via the already-generic placeColumnExists() helper
   (includes/places.php — despite the file name it's a plain cached
   INFORMATION_SCHEMA probe already reused for the unrelated DisplayAbbr
   column above; this is its third consumer, not a new mechanism). */
$hasDisableCol      = placeColumnExists($db, 'tblSongbooks', 'IsDisabled');
$hasPubDomainCol    = placeColumnExists($db, 'tblSongbooks', 'IsPublicDomain');
$hasOpenLibraryCols = placeColumnExists($db, 'tblSongbooks', 'OpenLibraryWorkId')
                   && placeColumnExists($db, 'tblSongbooks', 'OpenLibraryEditionId');

/* ----- POST actions ----- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfRequest((string)($_POST['csrf_token'] ?? ''))) {
        adminDenyCsrf();
    }

    $action = (string)($_POST['action'] ?? '');

    try {
        switch ($action) {
            case 'create': {
                /* #1993 (rule #22) — re-pointed onto the shared
                   songbookAdminValidateCreate()/…Create() core
                   (includes/songbook_admin.php). The field-parsing +
                   validation + row-write moved there VERBATIM (byte-
                   identical behaviour); everything that stays PER-FUNNEL —
                   the logActivity() shape, the affiliation-registry sync,
                   the songs-cache maintenance sweep, and this success
                   banner — stays here, reading from $fields (the
                   validated/normalised shape Validate() returns) exactly
                   as the pre-#1993 inline code read its own local vars. */
                [$fields, $err, $errStatus, $errField] = songbookAdminValidateCreate($db, $_POST);
                if ($err !== null) { $error = $err; break; }

                try {
                    $created = songbookAdminCreate($db, $fields, [
                        'hasPublishersSchema' => $hasPublishersSchema,
                        'hasPubDomainCol'     => $hasPubDomainCol,
                        'hasOpenLibraryCols'  => $hasOpenLibraryCols,
                    ]);
                } catch (SongbookAdminDuplicateAbbreviationException $e) {
                    /* #1993 — the INSERT's own 1062 (a curator-vs-curator
                       race past the Validate() pre-check) surfaces the SAME
                       friendly banner the pre-check gives, instead of
                       falling through to this file's generic "Database
                       error" catch further down. */
                    $error = $e->getMessage();
                    break;
                }
                $newId  = $created['id'];
                $colour = $created['colour'];
                $createPublisherId = $created['publisherId'];

                logActivity('songbook.create', 'songbook', (string)$newId, [
                    'abbreviation'    => $fields['abbr'],
                    'name'            => $fields['name'],
                    'display_order'   => $fields['order'] ?: 0,
                    'colour'          => $colour,
                    'is_official'     => (bool)$fields['isOfficial'],
                    'publisher'       => $fields['publisher'],
                    /* #1865 — only logged when tblSongbookPublishers exists,
                       matching the schema-tolerant write in the core. */
                    'publisher_id'    => $hasPublishersSchema ? $createPublisherId : null,
                    'publication_year'=> $fields['pubYear'],
                    'copyright'       => $fields['copyright'],
                    'affiliation'     => $fields['affiliation'],
                    'language'        => $fields['language'],
                    /* #1765 Feature 2 — only logged when the column exists,
                       matching the schema-tolerant write in the core. */
                    'is_public_domain'=> $hasPubDomainCol ? (bool)$fields['isPublicDomain'] : null,
                    /* #672 — log only the keys that have a value, so
                       empty bibliographic blocks don't bloat the
                       activity-log row. */
                    'bibliographic'   => array_filter([
                        'website_url'           => $fields['websiteUrl'],
                        'wikipedia_url'         => $fields['wikipediaUrl'],
                        'wikidata_id'           => $fields['wikidataId'],
                        'oclc_number'           => $fields['oclcNumber'],
                        'ocn_number'            => $fields['ocnNumber'],
                        'lcp_number'            => $fields['lcpNumber'],
                        'isbn'                  => $fields['isbn'],
                        'ark_id'                => $fields['arkId'],
                        /* #1765 Feature 3 */
                        'openlibrary_work_id'   => $fields['olWorkId'],
                        'openlibrary_edition_id'=> $fields['olEditionId'],
                        'isni_id'               => $fields['isniId'],
                        'viaf_id'               => $fields['viafId'],
                        'lccn'                  => $fields['lccn'],
                        'lc_class'              => $fields['lcClass'],
                    ], fn($v) => $v !== null && $v !== ''),
                ]);
                /* Self-populate the affiliation registry so the next
                   open of the typeahead surfaces this value (#670). */
                $registerAffiliation($fields['affiliation']);
                /* #961 — post-write songbook maintenance (orphan SongId-
                   prefix sweep — see includes/songbook_maintenance.php's
                   own doc-block; WS-J #1020 removed the old JSON-cache
                   step this comment used to describe). Best-effort — a
                   regen failure must not undo the create that just
                   committed. */
                require_once dirname(__DIR__) . DIRECTORY_SEPARATOR
                    . 'includes' . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                songbookMaintenanceRun($db, 'songbooks.create');
                $success = "Songbook '{$fields['abbr']}' created.";
                break;
            }

            /* #1993 — the guided "New Songbook" wizard's JSON-in/JSON-out
               AJAX branch, built on the shared stepper (js/modules/admin-
               wizard.js, #1992). An ORDINARY case in this SAME switch —
               simpler than external-link-types.php's wizard, because this
               page's WHOLE POST handler already gates every action behind
               the top-of-handler validateCsrfRequest() (same-origin
               X-Requested-With, rule #29) — nothing bespoke needed here.
               Delegates to the EXACT SAME songbookAdminValidateCreate()/
               …Create() core the 'create' case above and the API twin
               (api.php admin_songbook_create) call (rule #22) — never a
               fourth copy of the field-parsing/INSERT. Its own try/catch
               ends in exit() so a failure here is ALWAYS JSON, never falls
               through to this file's generic HTML error catch below. */
            case 'wizard_create_songbook': {
                header('Content-Type: application/json; charset=UTF-8');
                try {
                    [$fields, $err, $errStatus, $errField] = songbookAdminValidateCreate($db, $_POST);
                    if ($err !== null) {
                        http_response_code($errStatus);
                        echo json_encode(['error' => $err, 'field' => $errField]);
                        exit;
                    }

                    try {
                        $created = songbookAdminCreate($db, $fields, [
                            'hasPublishersSchema' => $hasPublishersSchema,
                            'hasPubDomainCol'     => $hasPubDomainCol,
                            'hasOpenLibraryCols'  => $hasOpenLibraryCols,
                        ]);
                    } catch (SongbookAdminDuplicateAbbreviationException $e) {
                        http_response_code(409);
                        echo json_encode(['error' => $e->getMessage(), 'field' => 'abbreviation']);
                        exit;
                    }

                    logActivity('songbook.create', 'songbook', (string)$created['id'], [
                        'abbreviation' => $fields['abbr'],
                        'name'         => $fields['name'],
                        'is_official'  => (bool)$fields['isOfficial'],
                        'via'          => 'wizard',
                    ]);
                    $registerAffiliation($fields['affiliation']);
                    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR
                        . 'includes' . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                    songbookMaintenanceRun($db, 'songbooks.wizard_create');

                    echo activityLogJsonEncode([
                        'ok'           => true,
                        'id'           => $created['id'],
                        'abbreviation' => $fields['abbr'],
                        'name'         => $fields['name'],
                        'colour'       => $created['colour'],
                        'displayAbbr'  => $fields['displayAbbr'],
                    ]);
                } catch (\Throwable $e) {
                    error_log('[songbooks wizard_create_songbook] ' . $e->getMessage());
                    http_response_code(500);
                    echo json_encode(['error' => 'Could not create songbook.']);
                }
                exit;
            }

            case 'marcxml_import': {
                /* #1765 Feature 5 — create a songbook from an uploaded MARCXML
                   file. MARCXML carries no Abbreviation (the SongId prefix,
                   rule #27), so the curator supplies it; the title (245 $a)
                   and bibliographic fields/identifiers come from the file. A
                   slightly-off identifier is skipped, not fatal.
                   #1993 — deliberately OUT of the new includes/songbook_admin.php
                   core (see that file's own "SCOPE — MARCXML stays OUT" doc-
                   block): this funnel's field set + 4-column INSERT differ
                   materially from the 23-bind create shape. Folding this in
                   (and its api.php admin_songbook_marcxml_import sibling) is
                   a tracked follow-up, not done opportunistically here —
                   tests/php/test-songbook-wizard.php's INSERT-singleton
                   guard (b) enumerates this case + the API sibling + the
                   core file as the three honest `INSERT INTO tblSongbooks`
                   sites tree-wide, so a stray 4th copy fails the build. */
                require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'marcxml_admin.php';
                $parsed = marcxmlAdmin_parseUpload($_FILES['marcxml_file'] ?? [], 'songbook');
                if (!$parsed['ok']) { $error = $parsed['error']; break; }
                $abbr = strtoupper(trim((string)($_POST['abbreviation'] ?? '')));
                $name = mb_substr(trim((string)($parsed['fields']['Name'] ?? '')), 0, 255);
                if ($name === '') { $error = 'The MARCXML record has no title (245 $a) to create a songbook from.'; break; }
                if ($e = $validateAbbr($abbr)) { $error = $e; break; }

                /* @disabled-visible: admin surface (#1765) — the abbreviation
                   uniqueness pre-check spans ALL songbooks regardless of public
                   disabled state (a disabled book's abbreviation is still taken),
                   exactly like the create handler's own uniqueness check. */
                $chk = $db->prepare('SELECT Id FROM tblSongbooks WHERE Abbreviation = ?');
                $chk->bind_param('s', $abbr);
                $chk->execute();
                $dupe = $chk->get_result()->fetch_row() !== null;
                $chk->close();
                if ($dupe) { $error = "A songbook with abbreviation '{$abbr}' already exists."; break; }

                [$ids, $skipped] = marcxmlAdmin_cleanPublicationIdentifiers($parsed['fields'], [
                    'Isbn' => 'isbn', 'ArkId' => 'ark',
                    'OpenLibraryWorkId' => 'openlibrary-work', 'OpenLibraryEditionId' => 'openlibrary-edition',
                ]);
                $imPublisher = mb_substr((string)($parsed['fields']['Publisher'] ?? ''), 0, 255) ?: null;
                $imYear      = mb_substr((string)($parsed['fields']['PublicationYear'] ?? ''), 0, 50) ?: null;
                $imLang      = mb_substr((string)($parsed['fields']['Language'] ?? ''), 0, 35) ?: null;
                $imLccn      = mb_substr((string)($parsed['fields']['Lccn'] ?? ''), 0, 20) ?: null;   /* tblSongbooks.Lccn VARCHAR(20) — cap matches the column, not 30 (#1765 review) */
                $imOclc      = mb_substr((string)($parsed['fields']['OclcNumber'] ?? ''), 0, 30) ?: null; /* OclcNumber VARCHAR(30) */
                $imIsbn      = $ids['Isbn']; $imArk = $ids['ArkId'];

                $colour = pickAutoSongbookColour($db, $abbr);
                $ins = $db->prepare('INSERT INTO tblSongbooks (Abbreviation, Name, DisplayOrder, Colour) VALUES (?, ?, 0, ?)');
                $ins->bind_param('sss', $abbr, $name, $colour);
                $ins->execute();
                $newSongbookId = (int)$db->insert_id;
                $ins->close();
                /* #1860 go-live — mint this songbook's permanent IL-id (ILB…). */
                ilidStampNewRow($db, 'songbook', $newSongbookId);

                /* Bibliographic columns (all pre-#1765, present wherever the
                   create form's own binds are — same assumption as 'create'). */
                $upd = $db->prepare(
                    'UPDATE tblSongbooks
                        SET Publisher = ?, PublicationYear = ?, Language = ?, Isbn = ?, ArkId = ?, Lccn = ?, OclcNumber = ?
                      WHERE Abbreviation = ?'
                );
                $upd->bind_param('ssssssss', $imPublisher, $imYear, $imLang, $imIsbn, $imArk, $imLccn, $imOclc, $abbr);
                $upd->execute();
                $upd->close();

                if ($hasOpenLibraryCols) {
                    $imOlW = $ids['OpenLibraryWorkId']; $imOlE = $ids['OpenLibraryEditionId'];
                    $upd2 = $db->prepare('UPDATE tblSongbooks SET OpenLibraryWorkId = ?, OpenLibraryEditionId = ? WHERE Abbreviation = ?');
                    $upd2->bind_param('sss', $imOlW, $imOlE, $abbr);
                    $upd2->execute();
                    $upd2->close();
                }

                logActivity('songbook.marcxml_import', 'songbook', $abbr, ['name' => $name, 'abbreviation' => $abbr]);
                require_once dirname(__DIR__) . DIRECTORY_SEPARATOR
                    . 'includes' . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                songbookMaintenanceRun($db, 'songbooks.marcxml_import');

                $notes = [];
                if ($skipped) { $notes[] = 'skipped invalid identifier(s): ' . implode(', ', $skipped); }
                if (!empty($parsed['unmapped'])) { $notes[] = 'unmapped MARC tag(s): ' . implode(', ', array_slice($parsed['unmapped'], 0, 12)); }
                $success = "Songbook '{$abbr}' created from MARCXML."
                    . ($notes ? ' — ' . implode('; ', $notes) : '');
                break;
            }

            case 'update': {
                /* @disabled-visible: admin surface (#1765) — the songbooks
                   management API loads the current row (incl. a disabled book,
                   which stays fully editable) before applying the edit. */
                $id          = (int)($_POST['id'] ?? 0);
                $name        = trim((string)($_POST['name']         ?? ''));
                $colour      = trim((string)($_POST['colour']       ?? ''));
                $order       = (int)($_POST['display_order']        ?? 0);
                $newAbbr     = trim((string)($_POST['new_abbreviation'] ?? ''));
                $alsoRename  = !empty($_POST['rename_song_refs']);
                /* #502 — basic metadata columns. */
                $isOfficial  = !empty($_POST['is_official']) ? 1 : 0;
                $publisher   = trim((string)($_POST['publisher']        ?? '')) ?: null;
                $pubYear     = trim((string)($_POST['publication_year'] ?? '')) ?: null;
                $copyright   = trim((string)($_POST['copyright']        ?? '')) ?: null;
                $affiliation = trim((string)($_POST['affiliation']      ?? '')) ?: null;
                /* #1332 — optional free-text display label (any chars, ≤30); '' → NULL. */
                $displayAbbr = trim((string)($_POST['display_abbr']     ?? ''));
                $displayAbbr = $displayAbbr !== '' ? mb_substr($displayAbbr, 0, 30) : null;

                /* #1769 P4 Commit C — songbook DEFAULT rights keys. '' → NULL,
                   else must be a live licence key (validated against the ONE
                   registry, never a hand-typed list — rule #35). $applyRights
                   drives the fill-NULL-only sweep further down. */
                /* What the book holds now: a switched-off key may be kept, and a
                   form that does not send the field leaves it as it is. */
                $storedRights = ['lyrics' => '', 'music' => ''];
                if (placeColumnExists($db, 'tblSongbooks', 'DefaultLyricsRightsLicenceKey')
                    && placeColumnExists($db, 'tblSongbooks', 'DefaultMusicRightsLicenceKey')) {
                    $stmt = $db->prepare(
                        'SELECT DefaultLyricsRightsLicenceKey, DefaultMusicRightsLicenceKey
                           FROM tblSongbooks WHERE Id = ?'
                    );
                    $stmt->bind_param('i', $id);
                    $stmt->execute();
                    $storedRow = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                    $storedRights = [
                        'lyrics' => (string)($storedRow['DefaultLyricsRightsLicenceKey'] ?? ''),
                        'music'  => (string)($storedRow['DefaultMusicRightsLicenceKey']  ?? ''),
                    ];
                }
                $defLyricsRights = trim((string)($_POST['default_lyrics_rights'] ?? $storedRights['lyrics']));
                $defMusicRights  = trim((string)($_POST['default_music_rights']  ?? $storedRights['music']));
                $applyRights     = !empty($_POST['apply_rights_to_songs']);
                foreach ([['lyrics', $defLyricsRights], ['music', $defMusicRights]] as [$_side, $_val]) {
                    if ($_val !== '' && !licenceKeyMayBeSaved($db, $_val, $storedRights[$_side])) {
                        $error = "Default {$_side} rights key '{$_val}' is not a defined licence type.";
                        break 2;
                    }
                }
                $defLyricsRights = $defLyricsRights === '' ? null : $defLyricsRights;
                $defMusicRights  = $defMusicRights  === '' ? null : $defMusicRights;
                /* A switched-off key stays on the book but is not given to more songs.
                   Asked here, before the save's transaction starts. */
                $applyLyricsRights = $defLyricsRights !== null && licenceKeyMayBeSaved($db, $defLyricsRights);
                $applyMusicRights  = $defMusicRights  !== null && licenceKeyMayBeSaved($db, $defMusicRights);
                /* Places adoption sweep — display string + FK. */
                $publicationCity   = trim((string)($_POST['publication_city']    ?? '')) ?: null;
                $publicationCityId = (int)($_POST['publication_city_id'] ?? 0) ?: null;
                /* #673 / #681 / #2137 — optional language; the shared policy rule
                   tidies it (letter case fixed, never cut short) or refuses it. */
                [$language, $e] = normaliseSongbookLanguage((string)($_POST['language'] ?? ''));
                if ($e !== null) { $error = $e; break; }

                /* #672 — bibliographic + authority-control identifiers.
                   #1765 Feature 7 — $iaUrl is no longer read from $_POST
                   (the input was removed from the edit modal); it's set
                   further down, once $beforeRow is available, to the
                   EXISTING stored value so the UPDATE below is a
                   self-referential no-op on this one column rather than
                   reworking its carefully-counted 23-param bind_param()
                   — see that call's own #694 comment for why a stray
                   count mismatch is exactly the failure mode to avoid. */
                $websiteUrl   = trim((string)($_POST['website_url']         ?? '')) ?: null;
                $wikipediaUrl = trim((string)($_POST['wikipedia_url']       ?? '')) ?: null;
                $wikidataId   = trim((string)($_POST['wikidata_id']         ?? '')) ?: null;
                $oclcNumber   = trim((string)($_POST['oclc_number']         ?? '')) ?: null;
                $ocnNumber    = trim((string)($_POST['ocn_number']          ?? '')) ?: null;
                $lcpNumber    = trim((string)($_POST['lcp_number']          ?? '')) ?: null;
                $isbn         = trim((string)($_POST['isbn']                ?? '')) ?: null;
                /* #1765 Feature 3 — validated via the ONE shared validator,
                   mediaIdentifierPublicationClean(); never a hand-rolled
                   regex. Non-empty + malformed → friendly error (#672
                   shipped this field with no validation at all). */
                $arkClean = mediaIdentifierPublicationClean('ark', (string)($_POST['ark_id'] ?? ''));
                if ($arkClean['error'] !== null) { $error = $arkClean['error']; break; }
                $arkId    = $arkClean['value'];
                $isniId       = trim((string)($_POST['isni_id']             ?? '')) ?: null;
                $viafId       = trim((string)($_POST['viaf_id']             ?? '')) ?: null;
                $lccn         = trim((string)($_POST['lccn']                ?? '')) ?: null;
                $lcClass      = trim((string)($_POST['lc_class']            ?? '')) ?: null;

                /* #1765 Feature 2 — public-domain flag (informational only,
                   never a content gate). Feature 3 — OpenLibrary Work/
                   Edition id pair, same validated-via-shared-helper shape
                   as ArkId above. Both written in a schema-tolerant
                   secondary UPDATE further down (same pattern as
                   PublicationCityId/DisplayAbbr), never folded into the
                   main 23-param bind. */
                $isPublicDomain = !empty($_POST['is_public_domain']) ? 1 : 0;
                $olWorkClean = mediaIdentifierPublicationClean('openlibrary-work', (string)($_POST['openlibrary_work_id'] ?? ''));
                if ($olWorkClean['error'] !== null) { $error = $olWorkClean['error']; break; }
                $olWorkId    = $olWorkClean['value'];
                $olEditionClean = mediaIdentifierPublicationClean('openlibrary-edition', (string)($_POST['openlibrary_edition_id'] ?? ''));
                if ($olEditionClean['error'] !== null) { $error = $olEditionClean['error']; break; }
                $olEditionId    = $olEditionClean['value'];

                /* #782 phase B — Parent songbook fields. Curator picks
                   a parent via the typeahead which fills `parent_songbook_id`
                   (hidden int) plus `parent_relationship` (enum dropdown).
                   Both fields are optional: a NULL parent means "standalone"
                   (or peer-grouped via the series tables, which is phase C
                   territory). Posted blank → null on both. The relationship
                   is force-cleared when the parent is, so we can't leave a
                   stranded "translation" label without a target. */
                $parentIdRaw   = trim((string)($_POST['parent_songbook_id']  ?? ''));
                $parentRelRaw  = trim((string)($_POST['parent_relationship'] ?? ''));
                $parentId      = ($parentIdRaw === '' || $parentIdRaw === '0') ? null : (int)$parentIdRaw;
                $parentRel     = $parentRelRaw === '' ? null : $parentRelRaw;
                if ($parentId === null) {
                    $parentRel = null;
                }
                if ($parentRel !== null
                    && !in_array($parentRel, ['translation', 'edition', 'abridgement'], true)
                ) {
                    $error = 'Parent relationship must be translation, edition, or abridgement.';
                    break;
                }

                /* Probe whether the #782 phase A columns are live. A
                   deployment that hasn't yet run migrate-parent-songbooks.php
                   should still let curators edit songbooks — the parent
                   fields just stay invisible to the audit diff + the
                   secondary UPDATE below skips. */
                $hasParentCols = false;
                try {
                    $probe = $db->prepare(
                        "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE()
                            AND TABLE_NAME   = 'tblSongbooks'
                            AND COLUMN_NAME  = 'ParentSongbookId'
                          LIMIT 1"
                    );
                    $probe->execute();
                    $hasParentCols = $probe->get_result()->fetch_row() !== null;
                    $probe->close();
                } catch (\Throwable $_e) { /* probe failure → fall through */ }

                /* Fetch the full before-row so the audit log carries
                   a complete diff of which fields actually changed
                   (#535) — otherwise the timeline reader has to
                   guess. SELECT extended for #672 metadata so the
                   diff covers the new identifier columns too. The
                   #782 parent fields are appended only when the
                   schema probe above said they exist. */
                $parentSelect = $hasParentCols
                    ? ', ParentSongbookId, ParentRelationship'
                    : '';
                $existing = $db->prepare(
                    'SELECT Abbreviation, Name, DisplayOrder, Colour, IsOfficial,
                            Publisher, PublicationYear, Copyright, Affiliation,
                            Language,
                            WebsiteUrl, InternetArchiveUrl, WikipediaUrl, WikidataId,
                            OclcNumber, OcnNumber, LcpNumber, Isbn, ArkId, IsniId,
                            ViafId, Lccn, LcClass' . $parentSelect . '
                       FROM tblSongbooks WHERE Id = ?'
                );
                $existing->bind_param('i', $id);
                $existing->execute();
                $beforeRow = $existing->get_result()->fetch_assoc() ?: null;
                $existing->close();
                $oldAbbr = $beforeRow ? (string)$beforeRow['Abbreviation'] : '';
                if ($oldAbbr === '') { $error = 'Songbook not found.'; break; }

                /* #1765 Feature 7 — round-trip the EXISTING InternetArchiveUrl
                   value back into the same column (see the read-side
                   comment above for why this is a deliberate no-op write
                   rather than a removed column). */
                $iaUrl = $beforeRow['InternetArchiveUrl'] ?? null;

                if ($name === '')                  { $error = 'Name is required.'; break; }
                if ($e = $validateColour($colour)) { $error = $e; break; }

                /* Handle optional abbreviation change */
                $abbrChanged = $newAbbr !== '' && $newAbbr !== $oldAbbr;
                if ($abbrChanged) {
                    if ($e = $validateAbbr($newAbbr)) { $error = $e; break; }
                    $dup = $db->prepare('SELECT Id FROM tblSongbooks WHERE Abbreviation = ? AND Id <> ?');
                    $dup->bind_param('si', $newAbbr, $id);
                    $dup->execute();
                    $dupExists = $dup->get_result()->fetch_row() !== null;
                    $dup->close();
                    if ($dupExists) { $error = 'That abbreviation is already taken.'; break; }
                }

                /* #782 phase B — cycle guard. The typeahead already
                   excludes self + descendants from the suggestions, but
                   a curator hitting POST directly could still try to
                   smuggle one in. Walk upward from the candidate; abort
                   if the chain hits this row. Self-as-parent and any
                   loop both surface as the same friendly error. */
                if ($hasParentCols && $parentId !== null) {
                    if ($parentId === $id) {
                        $error = 'A songbook cannot be its own parent.';
                        break;
                    }
                    if (_wouldCreateParentCycle($db, $id, $parentId)) {
                        $error = 'That parent would create a loop in the songbook hierarchy.';
                        break;
                    }
                }

                $db->begin_transaction();
                try {
                    $stmt = $db->prepare(
                        'UPDATE tblSongbooks
                            SET Name = ?, Colour = ?, DisplayOrder = ?,
                                IsOfficial = ?, Publisher = ?,
                                PublicationYear = ?, Copyright = ?, Affiliation = ?,
                                Language = ?,
                                WebsiteUrl = ?, InternetArchiveUrl = ?,
                                WikipediaUrl = ?, WikidataId = ?,
                                OclcNumber = ?, OcnNumber = ?, LcpNumber = ?,
                                Isbn = ?, ArkId = ?, IsniId = ?,
                                ViafId = ?, Lccn = ?, LcClass = ?
                          WHERE Id = ?'
                    );
                    /* Types breakdown:
                         Name(s), Colour(s), Order(i),                   3
                         IsOfficial(i), Publisher(s), Year(s), Copy(s),
                           Affiliation(s),                               5
                         Language(s) — #673                              1
                         13 × bibliographic-identifier strings           13
                         Id(i)                                            1
                                                                        ----
                                                                         23 */
                    $orderInt = (int)($order ?: 0);
                    /* Type string is exactly 23 chars to match the 23
                       bound values: ssi (Name,Colour,Order) + issss
                       (IsOfficial,Publisher,Year,Copyright,Affiliation) +
                       s (Language) + 13 × s (bibliographic) + i (Id).
                       The earlier 24-char form had one stray trailing
                       's' so every PHP 8.5 mysqli execute() threw
                       "Number of variables doesn't match number of
                       parameters" — surfaced to the curator as the
                       generic "Database error — check server logs"
                       banner whenever they touched the new
                       bibliographic / Language fields. (#694) */
                    $stmt->bind_param(
                        'ssiissssssssssssssssssi',
                        $name, $colour, $orderInt,
                        $isOfficial, $publisher, $pubYear, $copyright, $affiliation,
                        $language,
                        $websiteUrl, $iaUrl, $wikipediaUrl, $wikidataId,
                        $oclcNumber, $ocnNumber, $lcpNumber, $isbn, $arkId, $isniId,
                        $viafId, $lccn, $lcClass,
                        $id
                    );
                    $stmt->execute();
                    $stmt->close();

                    if ($abbrChanged) {
                        $stmt = $db->prepare('UPDATE tblSongbooks SET Abbreviation = ? WHERE Id = ?');
                        $stmt->bind_param('si', $newAbbr, $id);
                        $stmt->execute();
                        $stmt->close();
                        if ($alsoRename) {
                            $stmt = $db->prepare('UPDATE tblSongs SET SongbookAbbr = ? WHERE SongbookAbbr = ?');
                            $stmt->bind_param('ss', $newAbbr, $oldAbbr);
                            $stmt->execute();
                            $stmt->close();

                            /* Also re-prefix the SongId itself so a future
                               import of the original abbreviation (e.g.
                               renaming HA → HAOLD to free `HA` for a fresh
                               scrape) doesn't collide on the PK with the
                               old HA-XXXX rows that survived the rename
                               with their SongId prefix intact. All 18 child
                               tables that FK to tblSongs.SongId carry
                               ON UPDATE CASCADE (the four that didn't —
                               tblSongExternalLinks, tblSongAlternativeTitles,
                               tblSongMedia, tblWorkSongs — were retro-fitted
                               via migrate-songid-prefix-fixup.php), so a
                               single UPDATE on tblSongs propagates atomically
                               to every child row.

                               The match pattern is the anchored prefix
                               "<oldAbbr>-%" so a SongId like HABA-0001 isn't
                               accidentally rewritten when renaming HA. */
                            $oldPrefix    = $oldAbbr . '-';
                            $newPrefix    = $newAbbr . '-';
                            $oldPrefixLen = strlen($oldPrefix);
                            $likeOld      = $oldPrefix . '%';
                            $stmt = $db->prepare(
                                "UPDATE tblSongs
                                    SET SongId = CONCAT(?, SUBSTRING(SongId, ? + 1))
                                  WHERE SongbookAbbr = ?
                                    AND SongId LIKE ?"
                            );
                            $stmt->bind_param('siss', $newPrefix, $oldPrefixLen, $newAbbr, $likeOld);
                            $stmt->execute();
                            $stmt->close();
                        }
                    }

                    /* #782 phase B — write the parent-songbook fields in
                       a separate small UPDATE so the existing 23-param
                       bind on the big UPDATE above stays untouched (one
                       fewer place to mis-count types — see #694). Skipped
                       silently when the schema columns aren't live yet. */
                    if ($hasParentCols) {
                        $stmt = $db->prepare(
                            'UPDATE tblSongbooks
                                SET ParentSongbookId = ?, ParentRelationship = ?
                              WHERE Id = ?'
                        );
                        /* Bind NULLs explicitly via mysqli_stmt::send_long_data?
                           No — for INT/string params, binding a PHP null with
                           type 'i' / 's' sends SQL NULL on PHP 8+, which is
                           exactly what we want for the optional FK / enum. */
                        $stmt->bind_param('isi', $parentId, $parentRel, $id);
                        $stmt->execute();
                        $stmt->close();
                    }

                    /* Places adoption — write the publication city
                       FK + display string in a separate small UPDATE
                       so the main 23-param bind stays untouched.
                       Skipped on pre-adoption-migration installs. */
                    if (placeColumnExists($db, 'tblSongbooks', 'PublicationCityId')) {
                        $stmt = $db->prepare(
                            'UPDATE tblSongbooks
                                SET PublicationCity = ?, PublicationCityId = ?
                              WHERE Id = ?'
                        );
                        $stmt->bind_param('sii', $publicationCity, $publicationCityId, $id);
                        $stmt->execute();
                        $stmt->close();
                    }

                    /* #1332 — display label, schema-tolerant separate UPDATE. */
                    if (placeColumnExists($db, 'tblSongbooks', 'DisplayAbbr')) {
                        $stmt = $db->prepare('UPDATE tblSongbooks SET DisplayAbbr = ? WHERE Id = ?');
                        $stmt->bind_param('si', $displayAbbr, $id);
                        $stmt->execute();
                        $stmt->close();
                    }

                    /* #1765 Feature 2 — public-domain flag, schema-tolerant
                       separate UPDATE (skipped pre-migration). */
                    if ($hasPubDomainCol) {
                        $stmt = $db->prepare('UPDATE tblSongbooks SET IsPublicDomain = ? WHERE Id = ?');
                        $stmt->bind_param('ii', $isPublicDomain, $id);
                        $stmt->execute();
                        $stmt->close();
                    }
                    /* #1765 Feature 3 — OpenLibrary Work/Edition id pair,
                       same schema-tolerant pattern, written together. */
                    if ($hasOpenLibraryCols) {
                        $stmt = $db->prepare(
                            'UPDATE tblSongbooks SET OpenLibraryWorkId = ?, OpenLibraryEditionId = ? WHERE Id = ?'
                        );
                        $stmt->bind_param('ssi', $olWorkId, $olEditionId, $id);
                        $stmt->execute();
                        $stmt->close();
                    }
                    /* #1769 P4 Commit C — songbook DEFAULT rights keys, schema-
                       tolerant separate UPDATE (the columns land with the
                       gating-facts card, later than tblSongbooks itself). */
                    $rightsColsLive = placeColumnExists($db, 'tblSongbooks', 'DefaultLyricsRightsLicenceKey')
                        && placeColumnExists($db, 'tblSongbooks', 'DefaultMusicRightsLicenceKey');
                    if ($rightsColsLive) {
                        $stmt = $db->prepare(
                            'UPDATE tblSongbooks
                                SET DefaultLyricsRightsLicenceKey = ?, DefaultMusicRightsLicenceKey = ?
                              WHERE Id = ?'
                        );
                        $stmt->bind_param('ssi', $defLyricsRights, $defMusicRights, $id);
                        $stmt->execute();
                        $stmt->close();

                        /* Apply-to-songs (D4): fill ONLY songs that carry no
                           rights key yet — the `IS NULL` clause is the whole
                           safety promise, so it never overwrites a song a curator
                           already set. Song-column-gated (they arrive with the
                           same card). Counts drive the audit + toast. Never an
                           automatic write: it runs only when the curator ticked
                           the box AND a default is set for that side. */
                        $rightsAppliedLyrics = 0;
                        $rightsAppliedMusic  = 0;
                        $songRightsColsLive  = placeColumnExists($db, 'tblSongs', 'LyricsRightsLicenceKey')
                            && placeColumnExists($db, 'tblSongs', 'MusicRightsLicenceKey');
                        if ($applyRights && $songRightsColsLive) {
                            if ($applyLyricsRights) {
                                $stmt = $db->prepare(
                                    'UPDATE tblSongs SET LyricsRightsLicenceKey = ?
                                      WHERE SongbookAbbr = ? AND LyricsRightsLicenceKey IS NULL'
                                );
                                $stmt->bind_param('ss', $defLyricsRights, $oldAbbr);
                                $stmt->execute();
                                $rightsAppliedLyrics = $stmt->affected_rows;
                                $stmt->close();
                            }
                            if ($applyMusicRights) {
                                $stmt = $db->prepare(
                                    'UPDATE tblSongs SET MusicRightsLicenceKey = ?
                                      WHERE SongbookAbbr = ? AND MusicRightsLicenceKey IS NULL'
                                );
                                $stmt->bind_param('ss', $defMusicRights, $oldAbbr);
                                $stmt->execute();
                                $rightsAppliedMusic = $stmt->affected_rows;
                                $stmt->close();
                            }
                        }
                    }

                    /* #782 phase C — reconcile series memberships for this
                       songbook. The edit modal posts a checkbox group
                       `series_membership_ids[]` containing the series ids
                       this songbook should belong to after the save. We
                       (1) delete any existing membership not in the post
                       and (2) insert any post id not already on disk. We
                       deliberately leave SortOrder + Note untouched on
                       rows that were already present — those are managed
                       on /manage/songbook-series, not from here.

                       Schema-gated by $hasSeriesSchema (probed at page
                       load) so a deployment that hasn't run
                       migrate-parent-songbooks.php (#782 phase A) sees
                       no UI block + skips this code path entirely. */
                    if ($hasSeriesSchema) {
                        $postedSeriesIds = $_POST['series_membership_ids'] ?? [];
                        if (!is_array($postedSeriesIds)) $postedSeriesIds = [];
                        $postedSeriesIds = array_values(array_unique(array_map('intval', $postedSeriesIds)));
                        $postedSeriesIds = array_values(array_filter(
                            $postedSeriesIds,
                            static fn(int $v): bool => $v > 0
                        ));

                        if ($postedSeriesIds) {
                            /* DELETE rows whose SeriesId is not in the posted set. */
                            $ph    = implode(',', array_fill(0, count($postedSeriesIds), '?'));
                            $sql   = "DELETE FROM tblSongbookSeriesMembership
                                       WHERE SongbookId = ?
                                         AND SeriesId NOT IN ($ph)";
                            $stmt  = $db->prepare($sql);
                            $types = 'i' . str_repeat('i', count($postedSeriesIds));
                            $args  = array_merge([$id], $postedSeriesIds);
                            $stmt->bind_param($types, ...$args);
                            $stmt->execute();
                            $stmt->close();

                            /* INSERT IGNORE for the upsert side — composite
                               PK (SeriesId, SongbookId) makes a duplicate
                               insert a no-op, which is what we want for
                               toggles that were already on. SortOrder
                               defaults to 0 for fresh rows; the series
                               page is the canonical place to tweak it. */
                            $stmt = $db->prepare(
                                'INSERT IGNORE INTO tblSongbookSeriesMembership
                                     (SeriesId, SongbookId, SortOrder)
                                  VALUES (?, ?, 0)'
                            );
                            foreach ($postedSeriesIds as $sid) {
                                $stmt->bind_param('ii', $sid, $id);
                                $stmt->execute();
                            }
                            $stmt->close();
                        } else {
                            /* No checkboxes ticked → strip every membership
                               for this songbook. */
                            $stmt = $db->prepare(
                                'DELETE FROM tblSongbookSeriesMembership WHERE SongbookId = ?'
                            );
                            $stmt->bind_param('i', $id);
                            $stmt->execute();
                            $stmt->close();
                        }
                    }

                    /* #831 — reconcile compiler credits for this songbook.
                       The edit modal posts three parallel arrays:
                         compiler_person_ids[]   — musicians FKs
                         compiler_notes[]        — optional per-row note
                       Position N in each array is the same compiler row;
                       array index also drives SortOrder so a curator's
                       drag-reorder persists.
                       Reconciliation: replace the row's full compiler
                       set on every save (DELETE-then-INSERT in one
                       transaction). Cheaper than diff-then-update and
                       avoids edge cases when the same person appears
                       twice with different SortOrder.
                       Schema-gated by $hasCompilersSchema so a
                       pre-migration deployment skips silently. */
                    $postedCompilerSet = [];
                    if ($hasCompilersSchema) {
                        $rawIds   = $_POST['compiler_person_ids'] ?? [];
                        $rawNotes = $_POST['compiler_notes']      ?? [];
                        if (!is_array($rawIds))   $rawIds   = [];
                        if (!is_array($rawNotes)) $rawNotes = [];
                        $compilerRows = [];
                        $seenIds      = [];
                        foreach ($rawIds as $idx => $rawPid) {
                            $pid = (int)$rawPid;
                            if ($pid <= 0)              continue;
                            if (isset($seenIds[$pid]))  continue;   /* de-dup */
                            $seenIds[$pid] = true;
                            $note = trim((string)($rawNotes[$idx] ?? ''));
                            $compilerRows[] = [
                                'pid'   => $pid,
                                'note'  => ($note !== '' ? mb_substr($note, 0, 255) : null),
                                'order' => count($compilerRows),  /* sequential */
                            ];
                        }

                        $stmt = $db->prepare('DELETE FROM tblSongbookCompilers WHERE SongbookId = ?');
                        $stmt->bind_param('i', $id);
                        $stmt->execute();
                        $stmt->close();

                        if ($compilerRows) {
                            $stmt = $db->prepare(
                                'INSERT INTO tblSongbookCompilers
                                     (SongbookId, MusicianId, SortOrder, Note)
                                  VALUES (?, ?, ?, ?)'
                            );
                            foreach ($compilerRows as $cr) {
                                $stmt->bind_param('iiis', $id, $cr['pid'], $cr['order'], $cr['note']);
                                $stmt->execute();
                                $postedCompilerSet[] = $cr['pid'];
                            }
                            $stmt->close();
                        }
                    }

                    /* #93 — reconcile the multi-publisher registry links for
                       this songbook. The edit modal posts three parallel
                       arrays: publisher_ids[] (tblPublishers FKs),
                       publisher_roles[] (an IHYMNS_PUBLISHER_ROLES key) and
                       publisher_notes[]. DELETE-then-INSERT in this same
                       transaction (like compilers). De-dup by (id, role) — the
                       uq_book_pub_role UNIQUE allows one publisher in several
                       roles but never the same role twice. Schema-gated by
                       $hasPublishersSchema. When the picker is non-empty the
                       free-text tblSongbooks.Publisher denorm is re-synced to
                       the FIRST (primary) publisher's name so the display mirror
                       follows the registry (TuneName<->TuneId pattern); an empty
                       picker leaves the curator's typed Publisher string as-is. */
                    $postedPublisherSet = [];
                    if ($hasPublishersSchema) {
                        $rawPubIds   = $_POST['publisher_ids']   ?? [];
                        $rawPubRoles = $_POST['publisher_roles'] ?? [];
                        $rawPubNotes = $_POST['publisher_notes'] ?? [];
                        if (!is_array($rawPubIds))   $rawPubIds   = [];
                        if (!is_array($rawPubRoles)) $rawPubRoles = [];
                        if (!is_array($rawPubNotes)) $rawPubNotes = [];
                        $publisherRows = [];
                        $seenPubKeys   = [];
                        foreach ($rawPubIds as $idx => $rawPid) {
                            $ppid = (int)$rawPid;
                            if ($ppid <= 0) continue;
                            $role = (string)($rawPubRoles[$idx] ?? 'publisher');
                            if (!array_key_exists($role, IHYMNS_PUBLISHER_ROLES)) $role = 'publisher';
                            $key = $ppid . "\0" . $role;
                            if (isset($seenPubKeys[$key])) continue;   /* de-dup (id, role) */
                            $seenPubKeys[$key] = true;
                            $note = trim((string)($rawPubNotes[$idx] ?? ''));
                            $publisherRows[] = [
                                'pid'   => $ppid,
                                'role'  => $role,
                                'note'  => ($note !== '' ? mb_substr($note, 0, 255) : null),
                                'order' => count($publisherRows),
                            ];
                        }

                        $stmt = $db->prepare('DELETE FROM tblSongbookPublishers WHERE SongbookId = ?');
                        $stmt->bind_param('i', $id);
                        $stmt->execute();
                        $stmt->close();

                        if ($publisherRows) {
                            $stmt = $db->prepare(
                                'INSERT INTO tblSongbookPublishers
                                     (SongbookId, PublisherId, Role, SortOrder, Note)
                                  VALUES (?, ?, ?, ?, ?)'
                            );
                            foreach ($publisherRows as $pr) {
                                $stmt->bind_param('iisis', $id, $pr['pid'], $pr['role'], $pr['order'], $pr['note']);
                                $stmt->execute();
                                $postedPublisherSet[] = $pr['pid'];
                            }
                            $stmt->close();

                            /* Denorm sync — the free-text Publisher mirror
                               follows the primary (first-listed) publisher. */
                            $primaryPid  = $publisherRows[0]['pid'];
                            $nameStmt = $db->prepare('SELECT Name FROM tblPublishers WHERE Id = ?');
                            $nameStmt->bind_param('i', $primaryPid);
                            $nameStmt->execute();
                            $primaryName = $nameStmt->get_result()->fetch_assoc()['Name'] ?? null;
                            $nameStmt->close();
                            if ($primaryName !== null) {
                                $upd = $db->prepare('UPDATE tblSongbooks SET Publisher = ? WHERE Id = ?');
                                $upd->bind_param('si', $primaryName, $id);
                                $upd->execute();
                                $upd->close();
                            }
                        }
                    }

                    /* #832 — reconcile songbook alternative names. The edit
                       modal posts parallel arrays:
                         alt_name_titles[]  — the alt name string
                         alt_name_notes[]   — optional per-row note
                       Position N in each array is the same alt-name row;
                       array index drives SortOrder. Empty / blank titles
                       are dropped before insert.
                       Schema-gated by $hasAltNamesSchema; pre-migration
                       deployments skip this block silently. */
                    $postedAltNames = [];
                    if ($hasAltNamesSchema) {
                        $rawT = $_POST['alt_name_titles'] ?? [];
                        $rawN = $_POST['alt_name_notes']  ?? [];
                        if (!is_array($rawT)) $rawT = [];
                        if (!is_array($rawN)) $rawN = [];
                        $altRows = [];
                        $seen    = [];
                        foreach ($rawT as $idx => $rawTitle) {
                            $title = trim((string)$rawTitle);
                            if ($title === '')              continue;
                            $title = mb_substr($title, 0, 255);
                            $key   = mb_strtolower($title);
                            if (isset($seen[$key]))         continue;  /* de-dup case-insensitive */
                            $seen[$key] = true;
                            $note = trim((string)($rawN[$idx] ?? ''));
                            $altRows[] = [
                                'title' => $title,
                                'note'  => ($note !== '' ? mb_substr($note, 0, 255) : null),
                                'order' => count($altRows),
                            ];
                        }

                        $stmt = $db->prepare('DELETE FROM tblSongbookAlternativeTitles WHERE SongbookId = ?');
                        $stmt->bind_param('i', $id);
                        $stmt->execute();
                        $stmt->close();

                        if ($altRows) {
                            $stmt = $db->prepare(
                                'INSERT INTO tblSongbookAlternativeTitles
                                     (SongbookId, Title, SortOrder, Note)
                                  VALUES (?, ?, ?, ?)'
                            );
                            foreach ($altRows as $a) {
                                $stmt->bind_param('isis', $id, $a['title'], $a['order'], $a['note']);
                                $stmt->execute();
                                $postedAltNames[] = $a['title'];
                            }
                            $stmt->close();
                        }
                    }

                    /* #833 — reconcile external links via the shared
                       saver helper. DELETE-then-INSERT runs inside this
                       transaction so any downstream failure rolls back
                       cleanly with the parent UPDATE.
                       Schema-gated by $hasExtLinksSchema. */
                    $postedLinkCount = 0;
                    if ($hasExtLinksSchema) {
                        $postedLinkCount = saveExternalLinksForRow(
                            $db,
                            'tblSongbookExternalLinks',
                            'SongbookId',
                            $id,
                            $_POST['ext_link_type_ids'] ?? [],
                            $_POST['ext_link_urls']     ?? [],
                            $_POST['ext_link_notes']    ?? [],
                            $_POST['ext_link_verified'] ?? []
                        );
                    }

                    $db->commit();

                    /* Audit (#535) — compute the changed-fields list
                       explicitly so the row stays small (the full
                       before-row is on $beforeRow and we don't need
                       to dump every key). Extended for #672 to cover
                       the 13 new identifier columns. */
                    $afterRow = [
                        'Abbreviation'      => $abbrChanged ? $newAbbr : $oldAbbr,
                        'Name'              => $name,
                        'DisplayOrder'      => $order ?: 0,
                        'Colour'            => $colour,
                        'IsOfficial'        => $isOfficial,
                        'Publisher'         => $publisher,
                        'PublicationYear'   => $pubYear,
                        'Copyright'         => $copyright,
                        'Affiliation'       => $affiliation,
                        'Language'          => $language,
                        'WebsiteUrl'        => $websiteUrl,
                        'InternetArchiveUrl'=> $iaUrl,
                        'WikipediaUrl'      => $wikipediaUrl,
                        'WikidataId'        => $wikidataId,
                        'OclcNumber'        => $oclcNumber,
                        'OcnNumber'         => $ocnNumber,
                        'LcpNumber'         => $lcpNumber,
                        'Isbn'              => $isbn,
                        'ArkId'             => $arkId,
                        'IsniId'            => $isniId,
                        'ViafId'            => $viafId,
                        'Lccn'              => $lccn,
                        'LcClass'           => $lcClass,
                    ];
                    if ($hasParentCols) {
                        $afterRow['ParentSongbookId']   = $parentId;
                        $afterRow['ParentRelationship'] = $parentRel;
                    }
                    $changed = [];
                    foreach ($afterRow as $k => $v) {
                        if (!array_key_exists($k, $beforeRow ?? [])) continue;
                        if ((string)$beforeRow[$k] !== (string)$v) $changed[] = $k;
                    }
                    /* #782 phase C — also note the post-save series
                       membership ids on the activity row so the audit
                       trail captures membership churn even though the
                       membership table doesn't appear in $beforeRow /
                       $afterRow. Cheap (small int array); kept inside
                       the optional schema gate. */
                    $auditExtras = [];
                    if ($hasSeriesSchema) {
                        $auditExtras['series_membership_ids'] = $postedSeriesIds ?? [];
                    }
                    if ($hasCompilersSchema) {
                        $auditExtras['compiler_person_ids'] = $postedCompilerSet;
                    }
                    if ($hasPublishersSchema) {
                        $auditExtras['publisher_ids'] = $postedPublisherSet;
                    }
                    if ($hasAltNamesSchema) {
                        $auditExtras['alternative_names'] = $postedAltNames;
                    }
                    if ($hasExtLinksSchema) {
                        $auditExtras['external_link_count'] = $postedLinkCount;
                    }
                    /* #1765 Feature 2/3 — IsPublicDomain/OpenLibrary ids
                       aren't in $beforeRow (the $existing SELECT above
                       predates this epic and wasn't widened for it — see
                       the #694-driven reluctance to keep growing that
                       fragile bind elsewhere in this handler), so they
                       ride $auditExtras like the series/compiler/alt-name
                       counts above rather than the $beforeRow/$afterRow
                       diff mechanism. */
                    if ($hasPubDomainCol) {
                        $auditExtras['is_public_domain'] = (bool)$isPublicDomain;
                    }
                    if ($hasOpenLibraryCols) {
                        $auditExtras['openlibrary_work_id']    = $olWorkId;
                        $auditExtras['openlibrary_edition_id'] = $olEditionId;
                    }
                    /* #1769 P4 Commit C — record the default rights keys + any
                       fill-NULL-only sweep counts in the audit (owner directive:
                       every gating action is logged). Gated on the columns being
                       live so a pre-migration edit logs exactly as before. */
                    if ($rightsColsLive ?? false) {
                        $auditExtras['default_lyrics_rights'] = $defLyricsRights;
                        $auditExtras['default_music_rights']  = $defMusicRights;
                        if ($applyRights) {
                            $auditExtras['rights_applied_lyrics'] = $rightsAppliedLyrics ?? 0;
                            $auditExtras['rights_applied_music']  = $rightsAppliedMusic ?? 0;
                        }
                    }
                    /* #1909 — partner webhook (dormant no-op; helper resolves
                       name + official flag from the just-updated row). */
                    webhookEmitSongbookEvent($db, 'songbook.updated', (string)($afterRow['Abbreviation'] ?? ''),
                        [], ['source' => 'admin']);
                    logActivity('songbook.edit', 'songbook', (string)$id, array_merge([
                        'fields'             => $changed,
                        'before'             => array_intersect_key($beforeRow, array_flip($changed)),
                        'after'              => array_intersect_key($afterRow,  array_flip($changed)),
                        'songs_renamed_too'  => $alsoRename && $abbrChanged,
                    ], $auditExtras));
                    /* Keep the affiliation registry in sync — only when the
                       value actually changed and is non-empty (#670). */
                    if (in_array('Affiliation', $changed, true)) {
                        $registerAffiliation($affiliation);
                    }

                    /* #961 — refresh the on-disk songs cache so the
                       Song Editor's IsOfficial-aware validator (and
                       every other client-side consumer) sees the
                       fresh flag value on next load. Best-effort. */
                    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR
                        . 'includes' . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                    songbookMaintenanceRun($db, 'songbooks.update');
                    $success = $abbrChanged
                        ? "Songbook '{$oldAbbr}' → '{$newAbbr}'" . ($alsoRename ? ' (song references updated).' : ' (song references kept — resolve manually).')
                        : "Songbook '{$oldAbbr}' updated.";
                    /* Surface the fill-NULL-only sweep result so the curator sees
                       exactly how many songs the defaults reached. */
                    if (($rightsColsLive ?? false) && $applyRights
                        && (($rightsAppliedLyrics ?? 0) > 0 || ($rightsAppliedMusic ?? 0) > 0)) {
                        $success .= ' Applied rights defaults to '
                            . (int)($rightsAppliedLyrics ?? 0) . ' lyrics + '
                            . (int)($rightsAppliedMusic ?? 0) . ' music song-field(s) with no key set.';
                    }
                } catch (\Throwable $e) {
                    $db->rollback();
                    throw $e;
                }
                break;
            }

            case 'toggle_disable': {
                /* Feature 1 (#1765) — reversible per-row disable/enable.
                   A disabled book is hidden from every public read
                   (SongData::_bookVisible() / songbookVisibleSql(),
                   Commit 3) but stays fully visible + editable here in
                   /manage — this action only ever flips the one flag and
                   logs who/when via the existing songbook.* activity-log
                   convention this file already uses for create/edit/
                   delete/reorder above. CSRF is the same top-of-handler
                   validateCsrfRequest() gate every action on this page
                   already goes through (rule #29) — nothing bespoke here.
                   @disabled-visible: admin surface — resolves the target
                   row by id regardless of its current disabled state, so
                   toggling back on (re-enable) works the same way as
                   disabling. */
                if (!$hasDisableCol) {
                    $error = 'Disable/enable is not available yet — the publication-metadata migration has not been run on this install.';
                    break;
                }
                $id = (int)($_POST['id'] ?? 0);
                if ($id <= 0) { $error = 'Songbook id is required.'; break; }

                $stmt = $db->prepare('SELECT Abbreviation, IsDisabled FROM tblSongbooks WHERE Id = ?');
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (!$row) { $error = 'Songbook not found.'; break; }

                $wasDisabled = (int)$row['IsDisabled'] === 1;
                $newState    = $wasDisabled ? 0 : 1;

                /* #1766 step 3h — the one switch, shared with the API. It refuses to
                   switch on a book whose import still has songs to decide. */
                require_once dirname(__DIR__) . DIRECTORY_SEPARATOR
                    . 'includes' . DIRECTORY_SEPARATOR . 'songbook_visibility.php';
                $switched = songbookSetDisabled($db, $id, $newState === 1, (int)($currentUser['Id'] ?? 0) ?: null);
                if ($switched['status'] !== 200) { $error = (string)$switched['body']['error']; break; }

                logActivity(
                    $newState === 1 ? 'songbook.disable' : 'songbook.enable',
                    'songbook',
                    (string)$id,
                    ['abbreviation' => $row['Abbreviation']]
                );

                /* #961 — refresh the on-disk songs cache so admin
                   surfaces that mirror songbook metadata pick up the
                   new state, same as every other write action below. */
                require_once dirname(__DIR__) . DIRECTORY_SEPARATOR
                    . 'includes' . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                songbookMaintenanceRun($db, 'songbooks.toggle_disable');

                $success = $newState === 1
                    ? "Songbook '{$row['Abbreviation']}' disabled — hidden from the public site everywhere; still visible and editable here."
                    : "Songbook '{$row['Abbreviation']}' re-enabled — visible to the public again.";
                break;
            }

            case 'reorder': {
                /* Posted as display_order[id] = integer */
                $orders = $_POST['display_order'] ?? [];
                if (!is_array($orders)) { $error = 'Invalid reorder payload.'; break; }

                $db->begin_transaction();
                try {
                    $stmt = $db->prepare('UPDATE tblSongbooks SET DisplayOrder = ? WHERE Id = ?');
                    foreach ($orders as $id => $value) {
                        $valueInt = (int)$value;
                        $idInt    = (int)$id;
                        $stmt->bind_param('ii', $valueInt, $idInt);
                        $stmt->execute();
                    }
                    $stmt->close();
                    $db->commit();

                    /* Single audit row for the bulk reorder rather
                       than one per row — the activity-log viewer
                       wants the high-level operation, not 6
                       near-identical entries. (#535) */
                    logActivity('songbook.reorder', 'songbook', '', [
                        'count' => count($orders),
                        'order' => array_map(fn($v) => (int)$v, (array)$orders),
                    ]);

                    /* Reorder changes DisplayOrder on every row in the
                       tile grid, so the cached songs.json must be
                       regenerated for the public site to pick up the new
                       sort. (Auto-maintenance hook — same as create /
                       update / delete.) */
                    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR
                        . 'includes' . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                    songbookMaintenanceRun($db, 'songbooks.reorder');

                    $success = 'Display order saved.';
                } catch (\Throwable $e) {
                    $db->rollback();
                    throw $e;
                }
                break;
            }

            case 'delete': {
                /* @disabled-visible: admin surface (#1765) — resolves the target
                   book by id regardless of public disabled state (a disabled
                   book can still be deleted by an admin). */
                $id = (int)($_POST['id'] ?? 0);

                $stmt = $db->prepare('SELECT Abbreviation FROM tblSongbooks WHERE Id = ?');
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_row();
                $stmt->close();
                $abbr = (string)($row[0] ?? '');
                if ($abbr === '') { $error = 'Songbook not found.'; break; }

                /* @deleted-visible: PHYSICAL row count (#1694) — the FK on
                   SongbookAbbr is ON DELETE RESTRICT, so the refusal must
                   count every row that would block the delete, hidden ones
                   included. Mirrors api.php's admin_songbook_delete. */
                $stmt = $db->prepare('SELECT COUNT(*) FROM tblSongs WHERE SongbookAbbr = ?');
                $stmt->bind_param('s', $abbr);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_row();
                $stmt->close();
                $songCount = (int)($row[0] ?? 0);
                if ($songCount > 0) {
                    $error = "Cannot delete '{$abbr}': {$songCount} song(s) still reference it. Reassign them first, OR use the cascade-delete option (admin/global_admin only).";
                    break;
                }

                $stmt = $db->prepare('DELETE FROM tblSongbooks WHERE Id = ?');
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $stmt->close();

                /* Audit (#535) — capturing abbreviation in Details
                   means the row remains useful even after the FK
                   nulls out / the songbook is gone. */
                /* #1909 — partner webhook (dormant no-op; the row is gone so the
                   payload carries the abbr only). */
                webhookEmitSongbookEvent($db, 'songbook.deleted', $abbr, [], ['source' => 'admin']);
                logActivity('songbook.delete', 'songbook', (string)$id, [
                    'abbreviation' => $abbr,
                ]);

                /* #961 — refresh the songs cache so the deleted
                   songbook stops appearing in the Song Editor's
                   dropdown on next load. */
                require_once dirname(__DIR__) . DIRECTORY_SEPARATOR
                    . 'includes' . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                songbookMaintenanceRun($db, 'songbooks.delete');

                $success = "Songbook '{$abbr}' deleted.";
                break;
            }

            case 'delete_cascade': {
                /* @disabled-visible: admin surface (#1765) — cascade delete
                   resolves the target book regardless of public disabled state. */
                /* Cascade delete: removes a songbook AND every song in
                   it AND every credit / chord / tag / translation / etc.
                   that referenced those songs. Admin / global_admin only.
                   Two-step typed-confirmation gated. (#706)

                   Why this works without manually deleting from every
                   child table: the FKs to tblSongs.SongId are
                   `ON DELETE CASCADE` or `SET NULL` (licence-usage records
                   are kept, #2523). MySQL handles this automatically
                   when we DELETE FROM tblSongs. The FK from
                   tblSongs.SongbookAbbr → tblSongbooks.Abbreviation is
                   `ON DELETE RESTRICT`, so we MUST delete the songs
                   first; then the songbook row goes cleanly. */
                if (!in_array(($currentUser['role'] ?? ''), ['admin', 'global_admin'], true)) {
                    $error = 'Admin role required for cascade delete.';
                    break;
                }
                $id = (int)($_POST['id'] ?? 0);
                $stmt = $db->prepare('SELECT Abbreviation FROM tblSongbooks WHERE Id = ?');
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_row();
                $stmt->close();
                $abbr = (string)($row[0] ?? '');
                if ($abbr === '') { $error = 'Songbook not found.'; break; }

                /* Server-side typed-confirmation gate. The client side
                   modal has the same check, but defence in depth. */
                $typed = trim((string)($_POST['confirm_abbr'] ?? ''));
                if ($typed !== $abbr) {
                    $error = "Cascade delete cancelled — the typed confirmation must match the songbook abbreviation '{$abbr}' exactly.";
                    break;
                }

                /* Count how many songs we're about to delete so we can
                   report it in the success banner + Activity Log. */
                /* @deleted-visible: PHYSICAL row count (#1694) — reports how
                   many rows the cascade DELETE below will destroy, hidden
                   ones included. Mirrors api.php's _cascade handler. */
                $stmt = $db->prepare('SELECT COUNT(*) FROM tblSongs WHERE SongbookAbbr = ?');
                $stmt->bind_param('s', $abbr);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_row();
                $stmt->close();
                $songCount = (int)($row[0] ?? 0);

                require_once dirname(__DIR__) . DIRECTORY_SEPARATOR
                    . 'includes' . DIRECTORY_SEPARATOR . 'usage_records.php';
                $db->begin_transaction();
                try {
                    /* #2523, D-216: the songs' usage records keep their details. */
                    usageRecordsKeepDetails($db, usageRecordsSongIdsInBook($db, $abbr));

                    /* DELETE the songs — cascades to every credit / tag /
                       chord / translation / artist / request-resolved
                       reference / etc. via the FK ON DELETE CASCADE rules. */
                    $stmt = $db->prepare('DELETE FROM tblSongs WHERE SongbookAbbr = ?');
                    $stmt->bind_param('s', $abbr);
                    $stmt->execute();
                    $stmt->close();

                    /* Then the songbook row itself. */
                    $stmt = $db->prepare('DELETE FROM tblSongbooks WHERE Id = ?');
                    $stmt->bind_param('i', $id);
                    $stmt->execute();
                    $stmt->close();

                    $db->commit();

                    /* #1909 — partner webhook (dormant no-op; row gone → abbr only).
                       Per-song song.deleted events are deliberately NOT emitted for
                       a cascade — one songbook.deleted summarises it (design §A.9). */
                    webhookEmitSongbookEvent($db, 'songbook.deleted', $abbr, [], ['source' => 'admin']);
                    logActivity('songbook.delete_cascade', 'songbook', (string)$id, [
                        'abbreviation' => $abbr,
                        'song_count'   => $songCount,
                    ]);

                    /* #961 — cascade-delete removed many songs + a
                       songbook from the catalogue. Regenerate the
                       cache so the public site stops serving the
                       phantom rows. */
                    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR
                        . 'includes' . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                    songbookMaintenanceRun($db, 'songbooks.delete_cascade');

                    $success = "Songbook '{$abbr}' deleted along with {$songCount} song"
                             . ($songCount === 1 ? '' : 's')
                             . ' and every credit / tag / chord / translation that referenced them.'
                             . ' Licence-usage records are kept.';
                } catch (UsageRecordsNotReady $e) {
                    $db->rollback();
                    http_response_code(409);
                    $error = $e->getMessage();
                } catch (\Throwable $e) {
                    $db->rollback();
                    throw $e;
                }
                break;
            }

            case 'auto_colour_fill':
            case 'auto_colour_reassign': {
                /* @disabled-visible: admin surface (#1765) — bulk colour reassign
                   spans every book regardless of public disabled state. */
                /* Bulk auto-colour action (#716). Two modes:
                     fill      — only rows where Colour IS NULL or '' get a
                                 newly-picked palette colour. Existing values
                                 left alone.
                     reassign  — every row gets a fresh colour. Destructive,
                                 hence the confirm-by-typing-REASSIGN-ALL gate
                                 enforced both client-side AND server-side.
                   Admin / global_admin only. */
                if (!in_array(($currentUser['role'] ?? ''), ['admin', 'global_admin'], true)) {
                    $error = 'Admin role required for the auto-colour bulk action.';
                    break;
                }
                $mode = $action === 'auto_colour_reassign' ? 'reassign' : 'fill';
                if ($mode === 'reassign') {
                    /* Server-side typed-confirmation gate — even if the
                       client-side disable was bypassed, the action only
                       runs when the curator typed the literal phrase. */
                    $typed = trim((string)($_POST['confirm_phrase'] ?? ''));
                    if ($typed !== 'REASSIGN ALL') {
                        $error = 'Reassign-all needs the phrase REASSIGN ALL typed exactly.';
                        break;
                    }
                }
                /* Walk every songbook abbreviation, pick a colour, write back.
                   Uses pickAutoSongbookColour() which reads the in-use set
                   from tblSongbooks AS WE WRITE — so each successive pick
                   factors in the colours the loop has just assigned. */
                $stmt = $db->prepare('SELECT Id, Abbreviation, Colour FROM tblSongbooks ORDER BY Id');
                $stmt->execute();
                $books = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmt->close();

                $db->begin_transaction();
                $changed = 0;
                try {
                    $up = $db->prepare('UPDATE tblSongbooks SET Colour = ? WHERE Id = ?');
                    foreach ($books as $b) {
                        $existing = trim((string)($b['Colour'] ?? ''));
                        $needsAssign = $mode === 'reassign'
                            ? true
                            : !preg_match('/^#[0-9A-Fa-f]{6}$/', $existing);
                        if (!$needsAssign) continue;
                        $newColour = pickAutoSongbookColour($db, (string)$b['Abbreviation']);
                        $bookId    = (int)$b['Id'];
                        $up->bind_param('si', $newColour, $bookId);
                        $up->execute();
                        $changed++;
                    }
                    $up->close();
                    $db->commit();

                    logActivity(
                        $mode === 'reassign'
                            ? 'songbook.auto_colour_reassign'
                            : 'songbook.auto_colour_fill',
                        'songbook', '',
                        ['count' => $changed, 'mode' => $mode]
                    );
                    /* Colour reassignment changes tblSongbooks.Colour
                       on possibly-many rows; the home tiles + public
                       reads consume Colour from the cache, so regen. */
                    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR
                        . 'includes' . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                    songbookMaintenanceRun($db, 'songbooks.auto_colour');

                    $success = $mode === 'reassign'
                        ? "Reassigned colours on {$changed} songbook"
                          . ($changed === 1 ? '' : 's') . '.'
                        : "Auto-coloured {$changed} songbook"
                          . ($changed === 1 ? '' : 's') . ' that had no colour set.';
                } catch (\Throwable $e) {
                    $db->rollback();
                    throw $e;
                }
                break;
            }

            case 'family_manifest': {
                /* @disabled-visible: admin surface (#1765) — family manifest spans
                   the whole songbook hierarchy regardless of public disabled state. */
                /* #782 phase E — apply / preview a family-manifest JSON
                   file (the one ChristInSong.app.py emits as
                   `_family-manifest.json` after a scrape). Two modes
                   gated by `confirm`:
                     - confirm absent → preview-only; build the plan
                       and stash it on $manifestPreview for the page
                       render to display the table. No DB writes.
                     - confirm = '1'  → preview AND apply: walk the
                       same plan and run the parent-link UPDATE for
                       each row tagged 'will_link' / 'will_relink'.
                   Re-uploadable: skipped rows ("already correct",
                   "child missing", etc.) are surfaced in the result
                   so a curator can fix the catalogue and re-upload. */
                if (!in_array(($currentUser['role'] ?? ''), ['admin', 'global_admin'], true)) {
                    $error = 'Admin role required to apply a family manifest.';
                    break;
                }
                /* Local schema probe — the `update` case has its own
                   $hasParentCols scoped to that case, and we don't want
                   to lift it out just for one extra consumer. Same
                   INFORMATION_SCHEMA query, instance-cached costs are
                   negligible on the rare admin-only manifest path. */
                $hasParentCols = false;
                try {
                    $probe = $db->prepare(
                        "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE()
                            AND TABLE_NAME   = 'tblSongbooks'
                            AND COLUMN_NAME  = 'ParentSongbookId'
                          LIMIT 1"
                    );
                    $probe->execute();
                    $hasParentCols = $probe->get_result()->fetch_row() !== null;
                    $probe->close();
                } catch (\Throwable $_e) { /* fall through to false */ }
                if (!$hasParentCols) {
                    $error = 'Parent-songbook schema (#782 phase A) is not installed yet — run /manage/setup-database first.';
                    break;
                }
                $upload = $_FILES['manifest'] ?? null;
                if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    $error = 'No manifest file received (or upload failed). Pick a JSON file and try again.';
                    break;
                }
                if (($upload['size'] ?? 0) > 1024 * 1024) {
                    /* Real manifests are tiny (a few KB). 1 MB is a
                       generous cap that stops a runaway file from
                       chewing memory in json_decode. */
                    $error = 'Manifest file is too large (>1 MB). Are you sure this is a family manifest?';
                    break;
                }
                $raw = file_get_contents($upload['tmp_name']);
                if ($raw === false || $raw === '') {
                    $error = 'Could not read the uploaded manifest file.';
                    break;
                }
                $manifest = json_decode($raw, true);
                if (!is_array($manifest)) {
                    $error = 'Manifest is not valid JSON.';
                    break;
                }
                if ((int)($manifest['schema_version'] ?? 0) !== 1) {
                    $error = 'Unsupported manifest schema_version (this admin only knows version 1).';
                    break;
                }
                $families = $manifest['families'] ?? [];
                if (!is_array($families) || !$families) {
                    $error = 'Manifest has no `families` entries to process.';
                    break;
                }

                /* Pull every (Id, Abbreviation, ParentSongbookId) once so
                   the plan loop is in-memory only. Catalogues are small
                   enough that this beats one round-trip per child. */
                $books = [];
                $stmt  = $db->prepare(
                    'SELECT Id, Abbreviation, ParentSongbookId, ParentRelationship
                       FROM tblSongbooks'
                );
                $stmt->execute();
                $res = $stmt->get_result();
                while ($brow = $res->fetch_assoc()) {
                    $books[strtoupper((string)$brow['Abbreviation'])] = [
                        'id'           => (int)$brow['Id'],
                        'parentId'     => isset($brow['ParentSongbookId']) ? (int)$brow['ParentSongbookId'] : 0,
                        'relationship' => (string)($brow['ParentRelationship'] ?? ''),
                    ];
                }
                $stmt->close();

                /* Build the plan: one row per child across every family.
                   Action codes:
                     'will_link'    — child has no parent yet → set parent
                     'will_relink'  — child has a parent that doesn't match the manifest → flagged but ONLY applied with `relink_existing=1`
                     'already_ok'   — child already points at the right parent with the right relationship → skipped
                     'parent_miss'  — manifest's parent.abbreviation isn't in the catalogue → cannot link, log + skip
                     'child_miss'   — manifest's child isn't in the catalogue → log + skip
                     'self'         — manifest claims child === parent → log + skip (defensive) */
                $plan = [];
                $relinkExisting = !empty($_POST['relink_existing']);
                foreach ($families as $fam) {
                    $parent = $fam['parent']  ?? null;
                    $kids   = $fam['children'] ?? [];
                    if (!is_array($parent) || !is_array($kids)) continue;
                    $parentAbbr = strtoupper(trim((string)($parent['abbreviation'] ?? '')));
                    if ($parentAbbr === '' || !isset($books[$parentAbbr])) {
                        foreach ((array)$kids as $kid) {
                            if (!is_array($kid)) continue;
                            $plan[] = [
                                'child'        => strtoupper((string)($kid['abbreviation'] ?? '')),
                                'parent'       => $parentAbbr,
                                'relationship' => (string)($kid['relationship'] ?? ''),
                                'action'       => 'parent_miss',
                                'note'         => "Parent `{$parentAbbr}` is not in the catalogue.",
                            ];
                        }
                        continue;
                    }
                    $parentId = $books[$parentAbbr]['id'];
                    foreach ($kids as $kid) {
                        if (!is_array($kid)) continue;
                        $childAbbr = strtoupper(trim((string)($kid['abbreviation'] ?? '')));
                        $rel       = (string)($kid['relationship'] ?? 'translation');
                        if (!in_array($rel, ['translation','edition','abridgement'], true)) {
                            $rel = 'translation';
                        }
                        if ($childAbbr === '') continue;
                        if ($childAbbr === $parentAbbr) {
                            $plan[] = ['child' => $childAbbr, 'parent' => $parentAbbr,
                                       'relationship' => $rel, 'action' => 'self',
                                       'note' => 'Manifest lists the parent as its own child — skipped.'];
                            continue;
                        }
                        if (!isset($books[$childAbbr])) {
                            $plan[] = ['child' => $childAbbr, 'parent' => $parentAbbr,
                                       'relationship' => $rel, 'action' => 'child_miss',
                                       'note' => "Child `{$childAbbr}` is not in the catalogue (was it imported?)."];
                            continue;
                        }
                        $current = $books[$childAbbr];
                        if ($current['parentId'] === 0) {
                            $plan[] = ['child' => $childAbbr, 'parent' => $parentAbbr,
                                       'relationship' => $rel, 'action' => 'will_link',
                                       'note' => ''];
                        } elseif ($current['parentId'] === $parentId
                                  && $current['relationship'] === $rel) {
                            $plan[] = ['child' => $childAbbr, 'parent' => $parentAbbr,
                                       'relationship' => $rel, 'action' => 'already_ok',
                                       'note' => 'Already linked to this parent with this relationship.'];
                        } else {
                            $plan[] = ['child' => $childAbbr, 'parent' => $parentAbbr,
                                       'relationship' => $rel, 'action' => 'will_relink',
                                       'note' => 'Currently links to a different parent / relationship. '
                                                . 'Tick "Relink existing" to overwrite.'];
                        }
                    }
                }

                /* Apply step (only when confirm=1). For will_relink rows
                   we additionally require relink_existing — keeps the
                   destructive overwrite behind a second tick so a hasty
                   double-click doesn't silently rewire half the catalogue. */
                $applied = 0;
                $skipped = 0;
                $confirm = !empty($_POST['confirm']);
                if ($confirm) {
                    $db->begin_transaction();
                    try {
                        $up = $db->prepare(
                            'UPDATE tblSongbooks
                                SET ParentSongbookId = ?, ParentRelationship = ?
                              WHERE Abbreviation = ?'
                        );
                        foreach ($plan as &$p) {
                            $shouldApply = ($p['action'] === 'will_link')
                                || ($p['action'] === 'will_relink' && $relinkExisting);
                            if (!$shouldApply) {
                                if (in_array($p['action'], ['will_link', 'will_relink'], true)) {
                                    $skipped++;
                                }
                                continue;
                            }
                            $parentAbbr  = $p['parent'];
                            $parentId    = $books[$parentAbbr]['id'];
                            $rel         = $p['relationship'];
                            $childAbbr   = $p['child'];
                            /* The UPDATE filters on Abbreviation rather
                               than Id so the SQL stays readable; types
                               are 'i' (parent id), 's' (relationship enum),
                               's' (child abbreviation). */
                            $up->bind_param('iss', $parentId, $rel, $childAbbr);
                            $up->execute();
                            $applied++;
                            $p['action'] = $p['action'] === 'will_relink' ? 'relinked' : 'linked';
                        }
                        unset($p);
                        $up->close();
                        $db->commit();
                        if (function_exists('logActivity')) {
                            logActivity('songbook.family_manifest_apply', 'songbook', '', [
                                'scraper'        => (string)($manifest['scraper'] ?? ''),
                                'applied'        => $applied,
                                'skipped'        => $skipped,
                                'plan_size'      => count($plan),
                                'relink_existing'=> $relinkExisting,
                            ]);
                        }
                        /* Parent-link manifest can change ParentSongbookId
                           on many rows; songs.json carries parent metadata
                           consumed by the home / songbooks pages. */
                        require_once dirname(__DIR__) . DIRECTORY_SEPARATOR
                            . 'includes' . DIRECTORY_SEPARATOR . 'songbook_maintenance.php';
                        songbookMaintenanceRun($db, 'songbooks.manifest_apply');

                        $success = "Applied {$applied} parent link(s) from the manifest"
                                 . ($skipped > 0 ? "; {$skipped} link(s) skipped (see table for why)." : '.');
                    } catch (\Throwable $e) {
                        $db->rollback();
                        throw $e;
                    }
                } else {
                    $countByAction = array_count_values(array_column($plan, 'action'));
                    $success = 'Manifest parsed — preview below. Tick "Confirm" + re-submit to apply '
                             . (int)($countByAction['will_link'] ?? 0) . ' new link(s)'
                             . (isset($countByAction['will_relink']) ? ' (or also tick "Relink existing" to overwrite '
                                . (int)$countByAction['will_relink'] . ' diverging row(s))' : '')
                             . '.';
                }

                /* Stash for the page-template render block lower down. */
                $manifestPreview = [
                    'plan'            => $plan,
                    'applied'         => $applied,
                    'skipped'         => $skipped,
                    'confirmed'       => $confirm,
                    'relink_existing' => $relinkExisting,
                    'meta'            => [
                        'scraper'         => (string)($manifest['scraper']         ?? ''),
                        'scraper_version' => (string)($manifest['scraper_version'] ?? ''),
                        'generated_at'    => (string)($manifest['generated_at']    ?? ''),
                    ],
                ];
                break;
            }

            default:
                $error = 'Unknown action.';
        }
    } catch (\Throwable $e) {
        error_log('[manage/songbooks.php] ' . $e->getMessage());
        /* Surface the failure in the in-app Activity Log too, so a
           curator who hits this banner can see what actually went
           wrong without SSH'ing the host (#695). The action ties
           every failed admin save under one searchable verb so the
           viewer's "show errors" filter is one click. */
        logActivityError('admin.songbooks.save', 'songbook',
            (string)($_POST['id'] ?? ''), $e, [
                'action' => $_POST['action'] ?? null,
            ]);
        $error = $error ?: 'Database error — check server logs for details.';
    }
}

/* ----- Songbook series catalogue (#782 phase C) —————————————————————
 *       Pulled once per page-load + handed into the edit modal as a
 *       checkbox list so curators can attach a songbook to one or more
 *       series (Songs of Fellowship volumes, themed compilations) without
 *       having to bounce over to /manage/songbook-series.
 *
 *       The series CRUD itself lives on /manage/songbook-series — this
 *       page only exposes membership toggles. Sort-order + Note edits
 *       on a per-membership basis stay on the series page (asymmetry
 *       on purpose: from the songbook side, only "is it in?" matters).
 *
 *       Schema-conditional: if tblSongbookSeries hasn't been migrated
 *       yet the section is silently absent and $allSeries / $sbSeriesMap
 *       stay empty.
 *
 *       $hasSeriesSchema is probed earlier in the file (just before
 *       the POST handler) so the membership-reconciliation block
 *       inside the POST path can gate on it. Don't re-probe here.
 * ----- */
$allSeries       = [];
$sbSeriesMap     = []; /* SongbookId => [SeriesId, ...] */
if ($hasSeriesSchema) {
    try {
        $res = $db->query('SELECT Id, Name, Slug FROM tblSongbookSeries ORDER BY Name ASC');
        if ($res) {
            while ($srow = $res->fetch_assoc()) {
                $allSeries[] = [
                    'id'   => (int)$srow['Id'],
                    'name' => (string)$srow['Name'],
                    'slug' => (string)$srow['Slug'],
                ];
            }
            $res->close();
        }
        $res = $db->query('SELECT SeriesId, SongbookId FROM tblSongbookSeriesMembership');
        if ($res) {
            while ($mrow = $res->fetch_assoc()) {
                $sb = (int)$mrow['SongbookId'];
                if (!isset($sbSeriesMap[$sb])) $sbSeriesMap[$sb] = [];
                $sbSeriesMap[$sb][] = (int)$mrow['SeriesId'];
            }
            $res->close();
        }
    } catch (\Throwable $e) {
        error_log('[manage/songbooks.php series fetch] ' . $e->getMessage());
        /* Reset to safe defaults so the modal still opens. */
        $allSeries   = [];
        $sbSeriesMap = [];
    }
}

/* ----- Compiler-credits map for the edit modal (#831) -----------------
 *       SongbookId => [{personId, personName, sortOrder, note}, …]
 *       Joined to tblMusicians so the edit-modal payload can render
 *       chips with the person's display name without a second client
 *       round-trip. Schema-conditional via $hasCompilersSchema (probed
 *       earlier alongside $hasSeriesSchema) so a pre-migration
 *       deployment loads the page with the section silently empty.
 * ----- */
$sbCompilersMap = []; /* SongbookId => [{...}, ...] in SortOrder asc */
if ($hasCompilersSchema) {
    try {
        $res = $db->query(
            'SELECT c.SongbookId, c.MusicianId, c.SortOrder, c.Note,
                    p.Name AS PersonName, p.Slug AS PersonSlug
               FROM tblSongbookCompilers c
               JOIN tblMusicians     p ON p.Id = c.MusicianId
              ORDER BY c.SongbookId ASC, c.SortOrder ASC, p.Name ASC'
        );
        if ($res) {
            while ($crow = $res->fetch_assoc()) {
                $sb = (int)$crow['SongbookId'];
                if (!isset($sbCompilersMap[$sb])) $sbCompilersMap[$sb] = [];
                $sbCompilersMap[$sb][] = [
                    'person_id'   => (int)$crow['MusicianId'],
                    'person_name' => (string)$crow['PersonName'],
                    'person_slug' => (string)($crow['PersonSlug'] ?? ''),
                    'sort_order'  => (int)$crow['SortOrder'],
                    'note'        => (string)($crow['Note'] ?? ''),
                ];
            }
            $res->close();
        }
    } catch (\Throwable $e) {
        error_log('[manage/songbooks.php compilers fetch] ' . $e->getMessage());
        $sbCompilersMap = [];
    }
}

/* ----- Publishers map (#93) -------------------------------------------
 *       SongbookId => [{publisher_id, publisher_name, publisher_slug,
 *       role, sort_order, note}, …] in SortOrder asc. Single batch fetch
 *       per page-load (like $sbCompilersMap). Schema-conditional via
 *       $hasPublishersSchema; a pre-migration deployment loads the page
 *       with the multi-publisher section silently empty and the free-text
 *       Publisher field authoritative. ----- */
$sbPublishersMap = [];
if ($hasPublishersSchema) {
    try {
        $res = $db->query(
            'SELECT sp.SongbookId, sp.PublisherId, sp.Role, sp.SortOrder, sp.Note,
                    p.Name AS PublisherName, p.Slug AS PublisherSlug
               FROM tblSongbookPublishers sp
               JOIN tblPublishers p ON p.Id = sp.PublisherId
              ORDER BY sp.SongbookId ASC, sp.SortOrder ASC, p.Name ASC'
        );
        if ($res) {
            while ($prow = $res->fetch_assoc()) {
                $sb = (int)$prow['SongbookId'];
                if (!isset($sbPublishersMap[$sb])) $sbPublishersMap[$sb] = [];
                $sbPublishersMap[$sb][] = [
                    'publisher_id'   => (int)$prow['PublisherId'],
                    'publisher_name' => (string)$prow['PublisherName'],
                    'publisher_slug' => (string)($prow['PublisherSlug'] ?? ''),
                    'role'           => (string)$prow['Role'],
                    'sort_order'     => (int)$prow['SortOrder'],
                    'note'           => (string)($prow['Note'] ?? ''),
                ];
            }
            $res->close();
        }
    } catch (\Throwable $e) {
        error_log('[manage/songbooks.php publishers fetch] ' . $e->getMessage());
        $sbPublishersMap = [];
    }
}

/* ----- Alternative-names map (#832) -----------------------------------
 *       SongbookId => [{title, sortOrder, note}, …] in SortOrder asc.
 *       Same caching strategy as $sbSeriesMap — single batch fetch
 *       per page-load. Schema-conditional via $hasAltNamesSchema.
 * ----- */
$sbAltNamesMap = [];
if ($hasAltNamesSchema) {
    try {
        $res = $db->query(
            'SELECT SongbookId, Title, SortOrder, Note
               FROM tblSongbookAlternativeTitles
              ORDER BY SongbookId ASC, SortOrder ASC, Title ASC'
        );
        if ($res) {
            while ($arow = $res->fetch_assoc()) {
                $sb = (int)$arow['SongbookId'];
                if (!isset($sbAltNamesMap[$sb])) $sbAltNamesMap[$sb] = [];
                $sbAltNamesMap[$sb][] = [
                    'title'      => (string)$arow['Title'],
                    'sort_order' => (int)$arow['SortOrder'],
                    'note'       => (string)($arow['Note'] ?? ''),
                ];
            }
            $res->close();
        }
    } catch (\Throwable $e) {
        error_log('[manage/songbooks.php alt-names fetch] ' . $e->getMessage());
        $sbAltNamesMap = [];
    }
}

/* ----- External-links registry + per-songbook map (#833) -----
 *       $linkTypesForSongbook — every active link type whose
 *       AppliesTo set includes 'songbook'. Drives the type dropdown
 *       in the edit-modal card-list.
 *       $sbLinksMap — SongbookId => [{type_id, slug, name, url,
 *       note, verified, sort_order}, …]. Same caching strategy as
 *       the series map.
 *       Schema-conditional via $hasExtLinksSchema. */
$linkTypesForSongbook = [];
$sbLinksMap           = [];
if ($hasExtLinksSchema) {
    try {
        /* #841/#845 — shared loader returns the registry with URL →
           provider patterns already attached, ready to ship as
           window._iHymnsLinkTypes for the shared editor module. */
        $linkTypesForSongbook = loadExternalLinkTypesFor($db, 'songbook');

        $res = $db->query(
            'SELECT el.SongbookId, el.LinkTypeId, el.Url, el.Note, el.SortOrder, el.Verified,
                    t.Slug, t.Name, t.Category, t.IconClass
               FROM tblSongbookExternalLinks el
               JOIN tblExternalLinkTypes t ON t.Id = el.LinkTypeId
              ORDER BY el.SongbookId ASC, t.Category, el.SortOrder ASC, t.Name ASC'
        );
        if ($res) {
            while ($lrow = $res->fetch_assoc()) {
                $sb = (int)$lrow['SongbookId'];
                if (!isset($sbLinksMap[$sb])) $sbLinksMap[$sb] = [];
                $sbLinksMap[$sb][] = [
                    'type_id'    => (int)$lrow['LinkTypeId'],
                    'slug'       => (string)$lrow['Slug'],
                    'name'       => (string)$lrow['Name'],
                    'category'   => (string)$lrow['Category'],
                    'icon_class' => (string)($lrow['IconClass'] ?? ''),
                    'url'        => (string)$lrow['Url'],
                    'note'       => (string)($lrow['Note'] ?? ''),
                    'verified'   => (int)$lrow['Verified'],
                    'sort_order' => (int)$lrow['SortOrder'],
                ];
            }
            $res->close();
        }
    } catch (\Throwable $e) {
        error_log('[manage/songbooks.php external-links fetch] ' . $e->getMessage());
        $linkTypesForSongbook = [];
        $sbLinksMap           = [];
    }
}

/* ----- GET: list ----- */
$rows = [];
try {
    /* Probe whether the #672 columns exist before SELECTing them.
       A deployment that hasn't run migrate-songbook-bibliographic.php
       yet should still render the songbook list — the new fields are
       just absent from the edit-modal payload until the migration
       runs. Cheaper than a try/catch + retry. */
    $hasBibCols = false;
    try {
        $probe = $db->prepare(
            "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME   = 'tblSongbooks'
                AND COLUMN_NAME  = 'WikidataId'
              LIMIT 1"
        );
        $probe->execute();
        $hasBibCols = $probe->get_result()->fetch_row() !== null;
        $probe->close();
    } catch (\Throwable $_e) { /* probe failure → fall through to base SELECT */ }

    /* #1765 Feature 7 — InternetArchiveUrl dropped from this SELECT: the
       admin form no longer has an input for it (IA links now go through
       the external-links card-list), so nothing on this page reads
       $r['InternetArchiveUrl'] any more. The column itself stays on the
       table (dormant) — see the create/update handlers' own #1765
       comments for how existing values are preserved on save. */
    $bibSelect = $hasBibCols
        ? ', b.WebsiteUrl, b.WikipediaUrl, b.WikidataId,
             b.OclcNumber, b.OcnNumber, b.LcpNumber, b.Isbn, b.ArkId, b.IsniId,
             b.ViafId, b.Lccn, b.LcClass'
        : '';

    /* #1765 — Feature 1 (IsDisabled) / Feature 2 (IsPublicDomain) /
       Feature 3 (OpenLibrary id pair). $hasDisableCol/$hasPubDomainCol/
       $hasOpenLibraryCols were already probed above the POST handler
       (hoisted for dual use — see that block's own comment); reused here
       rather than re-probed. */
    $pubMetaSelect = ($hasDisableCol ? ', b.IsDisabled' : '')
                    . ($hasPubDomainCol ? ', b.IsPublicDomain' : '')
                    . ($hasOpenLibraryCols ? ', b.OpenLibraryWorkId, b.OpenLibraryEditionId' : '');

    /* Same probe-then-conditional-SELECT pattern for the #673
       Language column. A deployment that hasn't run
       migrate-songbook-language.php yet renders without the
       column; the edit-modal payload defaults Language to ''. */
    $hasLangCol = false;
    try {
        $probe = $db->prepare(
            "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME   = 'tblSongbooks'
                AND COLUMN_NAME  = 'Language'
              LIMIT 1"
        );
        $probe->execute();
        $hasLangCol = $probe->get_result()->fetch_row() !== null;
        $probe->close();
    } catch (\Throwable $_e) { /* probe failure → fall through */ }
    $langSelect = $hasLangCol ? ', b.Language' : '';

    /* Places adoption — surface the FK + display string to the row
       payload so the edit modal can pre-fill both halves. */
    $hasPlaceCols = placeColumnExists($db, 'tblSongbooks', 'PublicationCityId');
    $placeSelect  = $hasPlaceCols
        ? ', b.PublicationCity, b.PublicationCityId'
        : ', NULL AS PublicationCity, NULL AS PublicationCityId';

    /* #1332 — optional free-text display label, shown in place of the
       abbreviation. NULL AS … keeps $r['DisplayAbbr'] always set pre-migration. */
    $displayAbbrSelect = placeColumnExists($db, 'tblSongbooks', 'DisplayAbbr')
        ? ', b.DisplayAbbr'
        : ', NULL AS DisplayAbbr';

    /* #1769 P4 Commit C — songbook DEFAULT rights keys (a prefill hint the song
       editor's rights panel adopts). NULL AS … keeps the payload keys present on
       an un-migrated install so the edit modal stays openable. */
    $hasRightsDefaultCols = placeColumnExists($db, 'tblSongbooks', 'DefaultLyricsRightsLicenceKey')
        && placeColumnExists($db, 'tblSongbooks', 'DefaultMusicRightsLicenceKey');
    $rightsSelect = $hasRightsDefaultCols
        ? ', b.DefaultLyricsRightsLicenceKey, b.DefaultMusicRightsLicenceKey'
        : ', NULL AS DefaultLyricsRightsLicenceKey, NULL AS DefaultMusicRightsLicenceKey';
    /* Licence vocab for the two default-rights pickers in the edit modal. */
    $licenceRightsPicker = licenceTypesForPicker($db);

    /* Same probe pattern for the #782 phase A parent columns. When
       the schema is live, also LEFT JOIN to the parent row so the
       list-page Parent column can render abbreviation + name in one
       query. The join-aliased columns come back as ParentAbbr /
       ParentName / ParentRelationship to avoid clobbering b.* keys. */
    $hasParentCol = false;
    try {
        $probe = $db->prepare(
            "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME   = 'tblSongbooks'
                AND COLUMN_NAME  = 'ParentSongbookId'
              LIMIT 1"
        );
        $probe->execute();
        $hasParentCol = $probe->get_result()->fetch_row() !== null;
        $probe->close();
    } catch (\Throwable $_e) { /* probe failure → fall through */ }
    $parentSelect = $hasParentCol
        ? ', b.ParentSongbookId, b.ParentRelationship,
             p.Abbreviation AS ParentAbbreviation, p.Name AS ParentName'
        : '';
    $parentJoin   = $hasParentCol
        ? ' LEFT JOIN tblSongbooks p ON p.Id = b.ParentSongbookId'
        : '';

    $stmt = $db->prepare(
        'SELECT b.Id, b.Abbreviation, b.Name, b.SongCount, b.DisplayOrder, b.Colour,
                b.IsOfficial, b.Publisher, b.PublicationYear,
                b.Copyright, b.Affiliation' . $langSelect . $placeSelect . $bibSelect . $parentSelect . $displayAbbrSelect . $pubMetaSelect . $rightsSelect . ',
                COUNT(s.Id) AS ActualSongCount
           FROM tblSongbooks b
           LEFT JOIN tblSongs s ON s.SongbookAbbr = b.Abbreviation
                               AND ' . songVisibleSql($db, 's') . $parentJoin . '
          GROUP BY b.Id
          ORDER BY b.DisplayOrder ASC, b.Name ASC'
    );   /* #1694 — ActualSongCount counts VISIBLE songs, matching the D1
            definition the cached SongCount now carries (predicate lives in the
            LEFT JOIN ON clause so bookless rows still list) */
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} catch (\Throwable $e) {
    error_log('[manage/songbooks.php] ' . $e->getMessage());
    logActivityError('admin.songbooks.list', 'songbook', '', $e);
    $where = $e->getFile() ? (' (' . basename($e->getFile()) . ':' . $e->getLine() . ')') : '';
    $error = $error ?: 'Could not load songbooks: ' . $e->getMessage() . $where;
}

$csrf = csrfToken();

/* #1993 — seed for the guided "New Songbook" wizard's live abbreviation-
   availability check. Same shape as external-link-types.php's
   window._iHymnsLinkTypes seed: derived from the SAME $rows this page
   already fetched for the list table, never a second query. The server
   stays authoritative (Validate()'s own uniqueness pre-check + the
   INSERT's UNIQUE-key race guard) — this is a same-page UX nicety, not
   the source of truth. */
$wizardAbbrs = array_values(array_map(
    static fn(array $r): string => (string)$r['Abbreviation'],
    $rows
));

/* Cache-busted import path for the shared stepper module (#1992/#1993) —
   same filemtime-as-version-query pattern external-link-types.php and
   head-libs.php use for every other admin JS load. */
$_adminWizardPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'admin-wizard.js';
$adminWizardVer   = is_file($_adminWizardPath) ? (string)filemtime($_adminWizardPath) : '1';
$_ietfPickerPath  = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'ietf-language-picker.js';
$ietfPickerVer    = is_file($_ietfPickerPath) ? (string)filemtime($_ietfPickerPath) : '1';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Songbooks — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
</head>
<body>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

    <div class="container-admin py-4">

        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
            <div>
                <h1 class="h4 mb-1"><i aria-hidden="true" class="bi bi-book me-2"></i>Songbooks</h1>
                <p class="text-secondary small mb-0">
                    Add, rename, reorder and remove the songbooks people see in filters,
                    search and the Song Editor. Each song is tied to its songbook by a
                    short code, so changing that code is a deliberate step rather than
                    something that happens automatically.
                </p>
            </div>
            <?php /* #1993 — the guided-wizard trigger. The modal markup + its
                     own wiring script sit further down this page, right after
                     the manual "Add a songbook"/MARCXML forms (rule #22 —
                     grouped with the other create funnels) — see the
                     "New Songbook wizard" comment block below. */ ?>
            <button type="button" class="btn btn-primary text-nowrap" data-bs-toggle="modal" data-bs-target="#songbookWizardModal">
                <i aria-hidden="true" class="bi bi-magic me-1"></i>New songbook (guided)
            </button>
        </div>

        <?php if ($success): ?>
            <div class="alert alert-success py-2" role="status"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger py-2" role="alert"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <!-- List + reorder -->
        <form data-unsaved="off" data-unsaved-reason="Button-only action: nothing is typed into this form, so nothing can be lost" method="POST" class="card-admin p-3 mb-4" id="songbook-list-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="reorder">

            <!-- #674 — quick-sort presets. Renumber DisplayOrder in 10-spaced
                 steps based on the chosen field; the user can review the
                 new order and hit "Save display order" to persist (or
                 navigate away to back out). Leading "The "/"A "/"An "
                 are stripped for the Name sort so "The Church Hymnal"
                 sorts among the C's, not the T's. -->
            <?php if ($rows): ?>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <small class="text-muted me-1">Quick sort:</small>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-sort-preset="name:asc">
                    <i aria-hidden="true" class="bi bi-sort-alpha-down me-1"></i>Name A→Z
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-sort-preset="name:desc">
                    <i aria-hidden="true" class="bi bi-sort-alpha-up-alt me-1"></i>Name Z→A
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-sort-preset="abbr:asc">
                    <i aria-hidden="true" class="bi bi-sort-alpha-down me-1"></i>Abbr A→Z
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-sort-preset="abbr:desc">
                    <i aria-hidden="true" class="bi bi-sort-alpha-up-alt me-1"></i>Abbr Z→A
                </button>
                <small class="text-muted ms-1">— preview applied; hit <em>Save display order</em> to persist.</small>
            </div>
            <?php endif; ?>

            <table class="table table-sm mb-2 align-middle cp-sortable admin-table-responsive" id="songbook-list-table">
                <thead>
                    <tr class="text-muted small">
                        <th scope="col" data-col-priority="tertiary"  style="width:1.5rem" aria-label="Drag to reorder"></th>
                        <th scope="col" data-col-priority="tertiary"  style="width:6rem">Order</th>
                        <th scope="col" data-col-priority="primary"   data-sort-key="abbr" data-sort-type="text">Abbr</th>
                        <th scope="col" data-col-priority="primary"   data-sort-key="name" data-sort-type="text">Name</th>
                        <th scope="col" data-col-priority="secondary" class="text-center" data-sort-key="official" data-sort-type="text" title="Official published hymnal (#502)">Official</th>
                        <th scope="col" data-col-priority="primary"   class="text-center" data-sort-key="songs" data-sort-type="number">Songs</th>
                        <th scope="col" data-col-priority="secondary" data-sort-key="language" data-sort-type="text" title="IETF BCP 47 language tag — empty means multi-lingual / not specified (#778)">Languages</th>
                        <th scope="col" data-col-priority="tertiary"  data-sort-key="parent" data-sort-type="text" title="Canonical parent songbook — translations / editions point upward to their source (#782)">Parent</th>
                        <th scope="col" data-col-priority="tertiary"  data-sort-key="colour" data-sort-type="text">Colour</th>
                        <th scope="col" data-col-priority="secondary" data-sort-key="status" data-sort-type="text" title="Public visibility — a disabled book is hidden from every public page but stays fully editable here (#1765)">Status</th>
                        <th scope="col" data-col-priority="primary"   class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    /* Labels for stored default rights keys that are switched off. */
                    $rightsForRows = licenceTypesForEditForm($db, array_merge(
                        array_column($rows, 'DefaultLyricsRightsLicenceKey'),
                        array_column($rows, 'DefaultMusicRightsLicenceKey')
                    ));
                    ?>
                    <?php foreach ($rows as $r): ?>
                        <tr class="songbook-row"
                            data-row-id="<?= (int)$r['Id'] ?>"
                            data-sort-name="<?= htmlspecialchars($r['Name']) ?>"
                            data-sort-abbr="<?= htmlspecialchars($r['Abbreviation']) ?>">
                            <td data-col-priority="tertiary" class="text-center align-middle">
                                <span class="songbook-drag-handle" title="Drag to reorder" aria-hidden="true">
                                    <i aria-hidden="true" class="bi bi-grip-vertical"></i>
                                </span>
                            </td>
                            <td data-col-priority="tertiary">
                                <input type="number" min="0"
                                       class="form-control form-control-sm"
                                       name="display_order[<?= (int)$r['Id'] ?>]"
                                       value="<?= (int)$r['DisplayOrder'] ?>">
                            </td>
                            <td data-col-priority="primary"><code><?= htmlspecialchars($r['Abbreviation']) ?></code></td>
                            <td data-col-priority="primary"><?= htmlspecialchars($r['Name']) ?></td>
                            <td data-col-priority="secondary" class="text-center">
                                <?php if ((int)$r['IsOfficial'] === 1): ?>
                                    <span class="badge bg-info" title="Official published hymnal">
                                        <i class="bi bi-patch-check-fill" aria-hidden="true"></i> Yes
                                    </span>
                                <?php else: ?>
                                    <small class="text-muted" title="Curated grouping / pseudo-songbook">—</small>
                                <?php endif; ?>
                            </td>
                            <td data-col-priority="primary" class="text-center"><?= number_format((int)$r['ActualSongCount']) ?></td>
                            <td data-col-priority="secondary">
                                <?php
                                    /* Languages column (#778 v1). Renders the
                                       songbook's stored Language as an uppercase
                                       primary-subtag badge — same shape as the
                                       public-site songbook-tile-language-badge.
                                       Empty Language stays an em-dash; the
                                       absence is meaningful (multi-lingual or
                                       not-yet-tagged). v2 will swap this for a
                                       chip-list when multi-language support
                                       lands. */
                                    $bookLang = trim((string)($r['Language'] ?? ''));
                                ?>
                                <?php if ($bookLang !== ''): ?>
                                    <?php
                                        /* Show the full tag (e.g. en-GB, zh-Hans-CN)
                                           but render only the primary subtag in
                                           the badge for compactness, matching the
                                           public-site badge convention. The title
                                           composes the resolved English name
                                           ("English (United Kingdom)") with the
                                           raw tag in parens for power-users —
                                           gives both audiences the right level
                                           of detail (#856). */
                                        $primary    = strtoupper(preg_replace('/-.*$/', '', $bookLang) ?: $bookLang);
                                        $resolvedLn = resolveLanguageName($bookLang);
                                        $titleAttr  = ($resolvedLn !== '' && strtoupper($resolvedLn) !== strtoupper($bookLang))
                                                    ? $resolvedLn . ' (' . $bookLang . ')'
                                                    : $bookLang;
                                    ?>
                                    <span class="badge bg-info text-dark"
                                          style="font-size: 0.7rem; font-weight: 600;"
                                          title="<?= htmlspecialchars($titleAttr, ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars($primary, ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                <?php else: ?>
                                    <small class="text-muted">—</small>
                                <?php endif; ?>
                            </td>
                            <td data-col-priority="tertiary">
                                <?php
                                    /* Parent column (#782 phase B). When the row
                                       has a parent, render a chip with the parent
                                       abbreviation + an icon picked from the
                                       relationship: bi-translate (translation),
                                       bi-bookmark (edition), bi-scissors
                                       (abridgement). The full parent name + the
                                       relationship word go in the title for hover.
                                       Empty parent → em-dash (the row stands alone
                                       or is peer-grouped via series, not handled
                                       in phase B). */
                                    $parentAbbr = trim((string)($r['ParentAbbreviation'] ?? ''));
                                    $parentRel  = trim((string)($r['ParentRelationship'] ?? ''));
                                    $parentName = trim((string)($r['ParentName']         ?? ''));
                                    $relIcon    = match ($parentRel) {
                                        'translation' => 'bi-translate',
                                        'edition'     => 'bi-bookmark',
                                        'abridgement' => 'bi-scissors',
                                        default       => 'bi-link-45deg',
                                    };
                                ?>
                                <?php if ($parentAbbr !== ''): ?>
                                    <span class="badge bg-secondary"
                                          style="font-size: 0.7rem; font-weight: 600;"
                                          title="<?= htmlspecialchars($parentName . ($parentRel !== '' ? ' — ' . $parentRel : ''), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="bi <?= htmlspecialchars($relIcon, ENT_QUOTES, 'UTF-8') ?> me-1" aria-hidden="true"></i><?= htmlspecialchars($parentAbbr, ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                <?php else: ?>
                                    <small class="text-muted">—</small>
                                <?php endif; ?>
                            </td>
                            <td data-col-priority="tertiary">
                                <?php if ($r['Colour']): ?>
                                    <span class="d-inline-block me-1" style="width:1rem;height:1rem;border-radius:50%;background:<?= htmlspecialchars($r['Colour']) ?>"></span>
                                    <small class="text-muted"><?= htmlspecialchars($r['Colour']) ?></small>
                                <?php else: ?>
                                    <small class="text-muted">—</small>
                                <?php endif; ?>
                            </td>
                            <td data-col-priority="secondary">
                                <?php
                                    /* Feature 1 (#1765) — reversible disable state.
                                       $hasDisableCol gates BOTH this badge and the
                                       toggle button below so a pre-migration install
                                       shows a plain em-dash (nothing to toggle). */
                                    $rIsDisabled = $hasDisableCol && (int)($r['IsDisabled'] ?? 0) === 1;
                                ?>
                                <?php if ($rIsDisabled): ?>
                                    <span class="badge bg-warning text-dark" title="Hidden from the public site everywhere; still visible and editable here">
                                        <i class="bi bi-eye-slash me-1" aria-hidden="true"></i>Disabled
                                    </span>
                                <?php else: ?>
                                    <small class="text-muted">—</small>
                                <?php endif; ?>
                            </td>
                            <td data-col-priority="primary" class="text-end">
                                <?php
                                    /* Build the row payload once, then escape for
                                       HTML attribute embedding (#774). The earlier
                                       form embedded raw json_encode() output inside
                                       a single-quoted onclick attribute — apostrophes
                                       in a Name (e.g. "Ogotera kw'ogotogia Nyasae"
                                       for OKON; many Polynesian / French / Slavic
                                       names contain them) terminated the attribute
                                       early and the click handler became malformed
                                       silently, so the modal never opened. The
                                       htmlspecialchars(ENT_QUOTES) wrap encodes
                                       the apostrophe as &#039; — the browser
                                       unescapes on attribute read and the JSON
                                       arrives intact. */
                                    $editRowJson = json_encode([
                                        'id'                  => (int)$r['Id'],
                                        'abbreviation'        => $r['Abbreviation'],
                                        'name'                => $r['Name'],
                                        'colour'              => $r['Colour'],
                                        'display_order'       => (int)$r['DisplayOrder'],
                                        'song_count'          => (int)$r['ActualSongCount'],
                                        'is_official'         => (int)$r['IsOfficial'] === 1,
                                        'publisher'           => $r['Publisher']       ?? '',
                                        'publication_year'    => $r['PublicationYear'] ?? '',
                                        'publication_city'    => $r['PublicationCity']   ?? '',
                                        'publication_city_id' => $r['PublicationCityId'] ?? null,
                                        'copyright'           => $r['Copyright']       ?? '',
                                        'affiliation'         => $r['Affiliation']     ?? '',
                                        /* #673 — Language defaults to '' so the dropdown
                                           picks "— Not specified —" when absent. */
                                        'language'            => $r['Language']        ?? '',
                                        /* #672 — fields default to '' so a row from a
                                           pre-migration deployment renders cleanly
                                           (the bibSelect probe above gates the SELECT).
                                           #1765 Feature 7 — internet_archive_url is
                                           deliberately absent: the edit modal no longer
                                           has an input for it (see the SELECT-side
                                           comment above); nothing in openEditModal()
                                           reads this key any more either. */
                                        'website_url'         => $r['WebsiteUrl']         ?? '',
                                        'wikipedia_url'       => $r['WikipediaUrl']       ?? '',
                                        'wikidata_id'         => $r['WikidataId']         ?? '',
                                        'oclc_number'         => $r['OclcNumber']         ?? '',
                                        'ocn_number'          => $r['OcnNumber']          ?? '',
                                        'lcp_number'          => $r['LcpNumber']          ?? '',
                                        'isbn'                => $r['Isbn']               ?? '',
                                        'ark_id'              => $r['ArkId']              ?? '',
                                        /* #1765 Feature 3 — OpenLibrary Work/Edition ids;
                                           absent (not '') pre-migration, matching the
                                           pattern the modal's JS already expects for
                                           every other optional-column field (`row.x || ''`). */
                                        'openlibrary_work_id'   => $r['OpenLibraryWorkId']   ?? '',
                                        'openlibrary_edition_id'=> $r['OpenLibraryEditionId'] ?? '',
                                        'isni_id'             => $r['IsniId']             ?? '',
                                        'viaf_id'             => $r['ViafId']             ?? '',
                                        'lccn'                => $r['Lccn']               ?? '',
                                        'lc_class'            => $r['LcClass']            ?? '',
                                        /* #1332 — optional display label (free text shown in place of the abbreviation). */
                                        'display_abbr'        => $r['DisplayAbbr']         ?? '',
                                        /* #1765 Feature 1/2 — disabled state + public-domain
                                           flag, both booleans, both absent(→false) pre-migration. */
                                        'is_disabled'         => $hasDisableCol   && (int)($r['IsDisabled']    ?? 0) === 1,
                                        'is_public_domain'    => $hasPubDomainCol && (int)($r['IsPublicDomain'] ?? 0) === 1,
                                        /* #1769 P4 Commit C — songbook default rights keys ('' when unset
                                           or pre-migration; the SELECT NULL-fills the columns either way). */
                                        'default_lyrics_rights' => $r['DefaultLyricsRightsLicenceKey'] ?? '',
                                        'default_music_rights'  => $r['DefaultMusicRightsLicenceKey']  ?? '',
                                        'rights_switched_off'   => array_map(
                                            static fn(array $d): string => $d['label'],
                                            array_filter(
                                                array_intersect_key($rightsForRows, array_flip(array_filter([
                                                    (string)($r['DefaultLyricsRightsLicenceKey'] ?? ''),
                                                    (string)($r['DefaultMusicRightsLicenceKey']  ?? ''),
                                                ]))),
                                                static fn(array $d): bool => !empty($d['off'])
                                            )
                                        ),
                                        /* #782 phase B — parent fields. Defaults
                                           keep the modal openable on a pre-migration
                                           deployment (the LEFT JOIN above only
                                           runs when the columns exist). */
                                        'parent_songbook_id'  => isset($r['ParentSongbookId']) ? (int)$r['ParentSongbookId'] : 0,
                                        'parent_relationship' => $r['ParentRelationship']  ?? '',
                                        'parent_abbreviation' => $r['ParentAbbreviation']  ?? '',
                                        'parent_name'         => $r['ParentName']          ?? '',
                                        /* #782 phase C — series the songbook is currently a
                                           member of. Empty array on a pre-migration deploy
                                           or for songbooks not in any series. */
                                        'series_membership_ids' => $sbSeriesMap[(int)$r['Id']] ?? [],
                                        /* #831 — compiler credits attached to this songbook,
                                           in SortOrder. Each item carries person_id, person_name,
                                           person_slug, note. Empty list pre-migration or for
                                           songbooks with no compilers. */
                                        'compilers'             => $sbCompilersMap[(int)$r['Id']] ?? [],
                                        /* #93 — publisher registry links attached to this
                                           songbook, in SortOrder. Each item carries
                                           publisher_id, publisher_name, publisher_slug, role,
                                           note. Empty list pre-migration or for songbooks with
                                           no registry publishers. */
                                        'publishers'            => $sbPublishersMap[(int)$r['Id']] ?? [],
                                        /* #832 — alternative names attached to this songbook,
                                           in SortOrder. Each item carries title + note. Empty
                                           list pre-migration or for songbooks with no alts. */
                                        'alternative_names'     => $sbAltNamesMap[(int)$r['Id']] ?? [],
                                        /* #833 — external links attached to this songbook,
                                           in the saved order. Empty list pre-migration. */
                                        'external_links'        => $sbLinksMap[(int)$r['Id']] ?? [],
                                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                ?>
                                <button type="button" class="btn btn-sm btn-outline-info"
                                        onclick="openEditModal(<?= htmlspecialchars((string)$editRowJson, ENT_QUOTES, 'UTF-8') ?>)"
                                        title="Edit songbook">
                                    <i aria-hidden="true" class="bi bi-pencil"></i>
                                </button>
                                <!-- #1765 Feature 5 — export this songbook as a MARCXML file. -->
                                <a class="btn btn-sm btn-outline-secondary"
                                   href="?action=marcxml_export&amp;abbr=<?= urlencode((string)$r['Abbreviation']) ?>"
                                   title="Export this songbook as MARCXML" download>
                                    <i class="bi bi-filetype-xml" aria-hidden="true"></i>
                                    <span class="visually-hidden">Export MARCXML</span>
                                </a>
                                <?php if ($hasDisableCol): ?>
                                <!-- Feature 1 (#1765) — reversible per-row disable/enable.
                                     A plain POST form (matches the reorder/auto-colour
                                     forms elsewhere on this page) through the same
                                     top-of-handler validateCsrfRequest() gate (rule #29)
                                     every other action here already uses — nothing
                                     bespoke. Fully reversible: clicking again flips it
                                     back (see the 'toggle_disable' case). -->
                                <form method="POST" class="d-inline"
                                      data-confirm="<?= $rIsDisabled
                                          ? 'Re-enable ' . htmlspecialchars($r['Abbreviation'], ENT_QUOTES) . '? It will become visible to the public again.'
                                          : 'Disable ' . htmlspecialchars($r['Abbreviation'], ENT_QUOTES) . '? It will disappear from every public page until re-enabled. It stays visible and editable here.'
                                      ?>"
                                      data-confirm-label="<?= $rIsDisabled ? 'Re-enable' : 'Disable' ?>" data-confirm-safe="<?= $rIsDisabled ? '1' : '0' ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                                    <input type="hidden" name="action" value="toggle_disable">
                                    <input type="hidden" name="id" value="<?= (int)$r['Id'] ?>">
                                    <button type="submit"
                                            class="btn btn-sm btn-outline-<?= $rIsDisabled ? 'success' : 'warning' ?>"
                                            title="<?= $rIsDisabled
                                                ? 'Re-enable — make visible to the public again'
                                                : 'Disable — hide from every public page (stays editable here)'
                                            ?>">
                                        <i aria-hidden="true" class="bi bi-<?= $rIsDisabled ? 'eye' : 'eye-slash' ?>"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                                <?php
                                    /* Export bundle button (#883 follow-up). Streams every
                                       song that references this Abbreviation as a single
                                       JSON document, named "<Title> (<ABBR>) [Bundle].json"
                                       per the shared export-filename convention. The
                                       click handler is wired in inline JS at the bottom
                                       of this file; it calls the DB-direct
                                       /api?action=songbook_export&abbr=… public endpoint
                                       (WS-J #1020; repointed off the retiring editor
                                       endpoint by #1629 — see that script block for the
                                       content-gating caveat), which returns only this
                                       songbook's songs — no client-side corpus filter. */
                                ?>
                                <button type="button" class="btn btn-sm btn-outline-secondary songbook-export-btn"
                                        data-songbook-abbrev="<?= htmlspecialchars($r['Abbreviation'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-songbook-name="<?= htmlspecialchars($r['Name'], ENT_QUOTES, 'UTF-8') ?>"
                                        title="Export every song in this songbook as a JSON bundle (filename: &quot;&lt;Title&gt; (&lt;ABBR&gt;) [Bundle].json&quot;).">
                                    <i aria-hidden="true" class="bi bi-box-arrow-down"></i>
                                </button>
                                <?php
                                    /* Three states for the delete button (#706):
                                       1. No songs                          → enabled, plain delete modal
                                       2. Has songs + admin/global_admin    → enabled, cascade modal (typed-confirm)
                                       3. Has songs + editor                → disabled (current behaviour preserved) */
                                    $songCnt = (int)$r['ActualSongCount'];
                                    $isAdmin = in_array(($currentUser['role'] ?? ''), ['admin', 'global_admin'], true);
                                ?>
                                <?php
                                    /* Same htmlspecialchars wrap as the Edit button
                                       above — protects the inline JSON against
                                       apostrophes / quotes in Abbreviation. (#774) */
                                    $deleteRowJson = json_encode([
                                        'id'           => (int)$r['Id'],
                                        'abbreviation' => $r['Abbreviation'],
                                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                    $cascadeRowJson = json_encode([
                                        'id'           => (int)$r['Id'],
                                        'abbreviation' => $r['Abbreviation'],
                                        'song_count'   => $songCnt,
                                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                ?>
                                <?php if ($songCnt === 0): ?>
                                <button type="button" class="btn btn-sm btn-outline-danger"
                                        onclick="openDeleteModal(<?= htmlspecialchars((string)$deleteRowJson, ENT_QUOTES, 'UTF-8') ?>)"
                                        title="Delete songbook (no songs reference it)">
                                    <i aria-hidden="true" class="bi bi-trash"></i>
                                </button>
                                <?php elseif ($isAdmin): ?>
                                <button type="button" class="btn btn-sm btn-outline-danger"
                                        onclick="openCascadeDeleteModal(<?= htmlspecialchars((string)$cascadeRowJson, ENT_QUOTES, 'UTF-8') ?>)"
                                        title="Cascade-delete: songbook + <?= $songCnt ?> song(s) + every reference to them">
                                    <i aria-hidden="true" class="bi bi-trash"></i>
                                </button>
                                <?php else: ?>
                                <button type="button" class="btn btn-sm btn-outline-secondary" disabled
                                        title="<?= $songCnt ?> song(s) still reference this abbreviation — admin/global_admin role required for cascade delete">
                                    <i aria-hidden="true" class="bi bi-trash"></i>
                                </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$rows): ?>
                        <tr><td colspan="11" class="p-0 border-0">
                            <?php /* #1999 — empty-state "Get started" launcher, keeping the
                                     11-column table shape (this <tbody> is #songbook-list-table's
                                     JS reorder anchor) intact. $error-aware: on a load failure
                                     there is nothing to "get started" with, so fall back to a
                                     plain note rather than pointing at a wizard that can't save
                                     until the underlying error is fixed. */ ?>
                            <?php if (!$error): ?>
                                <?= ihymns_wizard_empty_state([
                                    'icon'        => 'bi-book',
                                    'heading'     => 'No songbooks yet',
                                    'body'        => 'Songbooks group the songs people browse, search and print — add your first one to get started.',
                                    'modalId'     => 'songbookWizardModal',
                                    'buttonLabel' => 'New songbook (guided)',
                                    'wrap'        => 'bare',
                                    'hint'        => 'Prefer to type it yourself? Use the manual "Add a songbook" form below.',
                                ]) ?>
                            <?php else: ?>
                                <span class="text-muted text-center d-block py-4">No songbooks to show.</span>
                            <?php endif; ?>
                        </td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php if ($rows): ?>
                <button type="submit" class="btn btn-sm btn-amber-solid">
                    <i aria-hidden="true" class="bi bi-save me-1"></i>Save display order
                </button>
                <small class="text-muted ms-2">Lower numbers render first. Any non-negative integer is fine — gaps of 10 between rows give you room to slot in a new book later, but you can use 1, 2, 3, … or anything else (#672).</small>
            <?php endif; ?>
        </form>

        <?php if (in_array(($currentUser['role'] ?? ''), ['admin', 'global_admin'], true)): ?>
        <!-- Auto-colour bulk action panel (#716). Admin / global_admin only.
             Two modes: fill (only rows with no colour set) and reassign
             (every row, gated by typed-confirmation). -->
        <div class="card-admin p-3 mb-4">
            <h2 class="h6 mb-3"><i aria-hidden="true" class="bi bi-palette me-2"></i>Auto-colour songbooks</h2>
            <p class="small text-muted mb-3">
                Pick palette colours from the active theme so the catalogue stays visually consistent. Existing curator-typed colours are preserved unless the destructive Reassign mode is used.
            </p>
            <div class="d-flex flex-wrap gap-2 align-items-end">
                <form method="POST" class="d-inline-block"
                      data-confirm="Auto-colour every songbook that currently has no colour assigned?" data-confirm-label="Auto-colour" data-confirm-safe="1">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="auto_colour_fill">
                    <button type="submit" class="btn btn-amber btn-sm">
                        <i aria-hidden="true" class="bi bi-droplet-half me-1"></i>Fill missing colours
                    </button>
                </form>
                <form method="POST" class="d-inline-flex align-items-end gap-2"
                      onsubmit="
                        /* Second pass after the dialog said yes: let the form go through. */
                        if (this.dataset.confirmed === '1') { this.dataset.confirmed = ''; return true; }
                        event.preventDefault();
                        if (this.querySelector('input[name=confirm_phrase]').value !== 'REASSIGN ALL') {
                            window.iHymnsToast.show('Type the phrase REASSIGN ALL to enable this destructive action.', 'warning');
                            return false;
                        }
                        const form = this;
                        window.iHymnsConfirm.confirm({ body: 'REASSIGN colours on EVERY songbook? Existing curator-typed values will be overwritten. This cannot be undone.', confirmLabel: 'Reassign' })
                            .then((ok) => { if (ok) { form.dataset.confirmed = '1'; form.requestSubmit(); } });
                        return false;
                      ">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="auto_colour_reassign">
                    <input type="text" name="confirm_phrase" class="form-control form-control-sm"
                           placeholder="Type: REASSIGN ALL" autocomplete="off"
                           style="max-width: 11rem;">
                    <button type="submit" class="btn btn-outline-danger btn-sm">
                        <i aria-hidden="true" class="bi bi-shuffle me-1"></i>Reassign all (destructive)
                    </button>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <?php if (in_array(($currentUser['role'] ?? ''), ['admin', 'global_admin'], true)): ?>
        <!-- Family-manifest uploader (#782 phase E). Admin / global_admin
             only. Curators upload the JSON file written by a scraper
             (e.g. .importers/scrapers/ChristInSong.app.py emits
             `_family-manifest.json` at the top of .SourceSongData/) to
             bulk-link vernacular hymnals to their canonical parent
             without hand-editing 22 rows on the songbooks list above.

             Two-step flow: upload + click "Preview plan" → review the
             plan table that renders below → tick "Confirm" + re-upload
             the same file to actually apply. The destructive overwrite
             ("Relink existing") sits behind a second tick so a hasty
             double-click can't silently rewire a row that already
             pointed at a different parent. -->
        <div class="card-admin p-3 mb-4">
            <h2 class="h6 mb-2"><i aria-hidden="true" class="bi bi-diagram-3 me-2"></i>Apply family manifest</h2>
            <p class="small text-muted mb-3">
                Upload a JSON file produced by a scraper (e.g. <code>_family-manifest.json</code>
                from <code>ChristInSong.app.py</code>) to bulk-link vernacular / edition / abridgement
                rows to their canonical parent songbook. Preview-only by default — tick
                <strong>Confirm</strong> below the preview to apply.
            </p>
            <form data-unsaved method="POST" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                <input type="hidden" name="action"     value="family_manifest">
                <div class="row g-2 align-items-end">
                    <div class="col-sm-6">
                        <label class="form-label small" for="family-manifest-file">Manifest file (JSON, ≤ 1 MB)</label>
                        <input type="file" name="manifest" id="family-manifest-file"
                               class="form-control form-control-sm"
                               accept="application/json,.json" required>
                    </div>
                    <div class="col-sm-3 d-flex align-items-end gap-2">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox"
                                   name="confirm" value="1" id="manifest-confirm">
                            <label class="form-check-label small" for="manifest-confirm">
                                Confirm — apply the plan
                            </label>
                        </div>
                    </div>
                    <div class="col-sm-3 d-flex align-items-end gap-2">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox"
                                   name="relink_existing" value="1" id="manifest-relink">
                            <label class="form-check-label small" for="manifest-relink">
                                Relink existing
                                <small class="text-muted d-block">overwrite rows that already point elsewhere</small>
                            </label>
                        </div>
                    </div>
                </div>
                <button type="submit" class="btn btn-amber btn-sm mt-3">
                    <i aria-hidden="true" class="bi bi-eye me-1"></i>Preview / Apply
                </button>
            </form>

            <?php if ($manifestPreview !== null): ?>
                <hr class="my-3">
                <?php
                    $meta = $manifestPreview['meta'];
                    $countByAction = array_count_values(array_column($manifestPreview['plan'], 'action'));
                    /* Action label + Bootstrap badge class lookup —
                       pre-computed so the table loop stays compact. */
                    $actionMeta = [
                        'will_link'   => ['Will link',          'bg-info'],
                        'will_relink' => ['Would relink',       'bg-warning text-dark'],
                        'already_ok'  => ['Already correct',    'bg-success'],
                        'parent_miss' => ['Parent missing',     'bg-secondary'],
                        'child_miss'  => ['Child missing',      'bg-secondary'],
                        'self'        => ['Self-parent',        'bg-danger'],
                        'linked'      => ['Linked',             'bg-success'],
                        'relinked'    => ['Relinked',           'bg-success'],
                    ];
                ?>
                <div class="small text-muted mb-2">
                    Manifest from
                    <code><?= htmlspecialchars($meta['scraper'] ?: 'unknown') ?></code>
                    <?php if ($meta['scraper_version']): ?>
                        v<?= htmlspecialchars($meta['scraper_version']) ?>
                    <?php endif; ?>
                    <?php if ($meta['generated_at']): ?>
                        · generated <?= ihymnsTimeHtml($meta['generated_at']) ?>
                    <?php endif; ?>
                    · <?= count($manifestPreview['plan']) ?> row(s).
                </div>
                <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr class="text-muted small">
                            <th scope="col">Child</th>
                            <th scope="col">Parent</th>
                            <th scope="col">Relationship</th>
                            <th scope="col">Action</th>
                            <th scope="col">Note</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($manifestPreview['plan'] as $p):
                            [$lbl, $cls] = $actionMeta[$p['action']] ?? [$p['action'], 'bg-secondary'];
                        ?>
                            <tr>
                                <td><code><?= htmlspecialchars($p['child']) ?></code></td>
                                <td><code><?= htmlspecialchars($p['parent']) ?></code></td>
                                <td><small><?= htmlspecialchars($p['relationship']) ?></small></td>
                                <td><span class="badge <?= htmlspecialchars($cls) ?>"><?= htmlspecialchars($lbl) ?></span></td>
                                <td><small class="text-muted"><?= htmlspecialchars($p['note']) ?></small></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php if (!$manifestPreview['confirmed']): ?>
                    <p class="small text-muted mt-3 mb-0">
                        Re-upload the same file with <strong>Confirm</strong> ticked to apply
                        <?= (int)($countByAction['will_link'] ?? 0) ?> new link(s)<?php
                        if (!empty($countByAction['will_relink'])):
                            ?> (or also tick <strong>Relink existing</strong> to overwrite
                            <?= (int)$countByAction['will_relink'] ?> diverging row(s))<?php
                        endif; ?>.
                    </p>
                <?php else: ?>
                    <p class="small text-muted mt-3 mb-0">
                        Applied <?= (int)$manifestPreview['applied'] ?>;
                        skipped <?= (int)$manifestPreview['skipped'] ?> writable row(s).
                    </p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Create -->
        <form data-unsaved data-draft="songbook:new" method="POST" class="card-admin p-3 mb-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="create">
            <h2 class="h6 mb-3"><i aria-hidden="true" class="bi bi-plus-circle me-2"></i>Add a songbook</h2>

            <div class="mb-3">
                <label class="form-label small" for="create-abbreviation">Abbreviation</label>
                <input type="text" name="abbreviation" id="create-abbreviation" class="form-control form-control-sm"
                       pattern="[A-Za-z0-9]+" maxlength="10" required
                       placeholder="e.g. CP">
            </div>

            <?php
                /* Shared songbook editable-fields partial (#1765, rule #22 —
                   Add/Edit form parity). Renders Name through Authority
                   identifiers — every field the Edit modal below also
                   renders via the exact same require, so the two can never
                   drift again. See the partial's own doc-block for the
                   full contract + what deliberately stays outside it. */
                $sbfMode               = 'create';
                $sbfShowPickColourBtn  = false;
                $sbfHasPubDomainCol    = $hasPubDomainCol;
                $sbfHasOpenLibraryCols = $hasOpenLibraryCols;
                require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'songbook-form-fields.php';
                unset($sbfMode, $sbfShowPickColourBtn, $sbfHasPubDomainCol, $sbfHasOpenLibraryCols);
            ?>

            <button type="submit" class="btn btn-amber-solid btn-sm mt-3">
                <i aria-hidden="true" class="bi bi-plus me-1"></i>Create songbook
            </button>
        </form>

        <!-- #1765 Feature 5 — create a songbook from an uploaded MARCXML file. -->
        <form data-unsaved method="POST" class="card-admin p-3 mb-4" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="marcxml_import">
            <h2 class="h6 mb-2"><i class="bi bi-upload me-1" aria-hidden="true"></i>Import from MARCXML</h2>
            <p class="form-text small mt-0 mb-2">
                Upload a MARCXML record to create a new songbook. MARCXML carries no abbreviation
                (the song-URL code), so enter one below; the title and any bibliographic fields
                (ISBN / ARK / OpenLibrary / LCCN / OCLC / publisher / year / language) are read from the file.
            </p>
            <div class="row g-2 align-items-end">
                <div class="col-sm-4">
                    <label class="form-label small" for="import-abbreviation">Abbreviation</label>
                    <input type="text" class="form-control form-control-sm" id="import-abbreviation"
                           name="abbreviation" maxlength="10" required
                           pattern="[A-Za-z0-9]+" placeholder="e.g. SSS"
                           oninput="this.value = this.value.toUpperCase()">
                </div>
                <div class="col-sm-5">
                    <label class="form-label small" for="songbook-marcxml-file">MARCXML file</label>
                    <input type="file" class="form-control form-control-sm" id="songbook-marcxml-file"
                           name="marcxml_file" accept=".xml,application/xml,application/marcxml+xml" required>
                </div>
                <div class="col-sm-3">
                    <button type="submit" class="btn btn-amber-solid btn-sm w-100">
                        <i class="bi bi-upload me-1" aria-hidden="true"></i>Import songbook
                    </button>
                </div>
            </div>
        </form>

    </div>

    <?php /* =====================================================================
             #1993 — guided "New Songbook" wizard: the Bootstrap-modal markup,
             the window._iHymnsSongbookWizard seed for its live abbreviation-
             availability check, and the wizard's own wiring. Grouped here
             with the other two create funnels above (manual form + MARCXML
             form) per rule #22 — all three, plus the API twin
             (api.php admin_songbook_create), delegate to the SAME
             songbookAdminValidateCreate()/…Create() core
             (includes/songbook_admin.php). Placed BEFORE the page's later
             non-module <script> blocks (affiliation datalist, publisher
             search boot, IETF picker boot) so those position-order-
             dependent querySelectorAll() wireups already see this modal's
             elements in the DOM by the time they run. */ ?>
    <script>
    /* Seeded abbreviation set for the wizard's live availability check —
       same shape/purpose as external-link-types.php's window._iHymnsLinkTypes
       seed: derived from the SAME $rows this page already fetched, never a
       second query. The server (Validate()'s uniqueness pre-check + the
       INSERT's own UNIQUE-key race guard) stays authoritative either way —
       this is a same-page nicety, not the source of truth. */
    window._iHymnsSongbookWizard = {
        abbrs: <?= json_encode($wizardAbbrs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        csrf: <?= json_encode($csrf, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        hasPublishers: <?= $hasPublishersSchema ? 'true' : 'false' ?>
    };
    </script>

    <div class="modal fade" id="songbookWizardModal" tabindex="-1" aria-hidden="true" aria-labelledby="songbookWizardModalLabel" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content" id="songbookWizardRoot">
                <div class="modal-header">
                    <h2 class="modal-title h5 mb-0" id="songbookWizardModalLabel">New songbook — guided</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div data-wiz-progress class="mb-3"></div>

                    <!-- Step 1 — Identity -->
                    <section data-wiz-step data-wiz-label="Identity">
                        <h3 data-wiz-heading class="h6 mb-3">1. What's it called?</h3>
                        <div role="alert" data-wiz-alert class="alert alert-danger py-2" hidden></div>
                        <div class="mb-3">
                            <label class="form-label" for="sbwiz-name">Name</label>
                            <input type="text" class="form-control" id="sbwiz-name" maxlength="255" placeholder="e.g. Christian Praise" aria-required="true">
                        </div>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="sbwiz-is-official">
                            <label class="form-check-label" for="sbwiz-is-official">Official published hymnal</label>
                        </div>
                        <div class="form-text small">
                            Leave unticked for a curated grouping / pseudo-songbook (rule #24) — tick it only for a
                            genuine published hymnal.
                        </div>
                    </section>

                    <!-- Step 2 — Code (the highest-value step: rule #27) -->
                    <section data-wiz-step data-wiz-label="Code" hidden>
                        <h3 data-wiz-heading class="h6 mb-3">2. Its short code</h3>
                        <div role="alert" data-wiz-alert class="alert alert-danger py-2" hidden></div>
                        <div class="mb-2">
                            <label class="form-label" for="sbwiz-abbreviation">Abbreviation</label>
                            <input type="text" class="form-control" id="sbwiz-abbreviation"
                                   maxlength="10" pattern="[A-Za-z0-9]+" placeholder="e.g. CP" autocomplete="off"
                                   aria-required="true" aria-describedby="sbwiz-abbr-status">
                            <div class="form-text small" id="sbwiz-abbr-status" role="status">
                                Letters and numbers only, up to 10 characters. We'll suggest one from the name above.
                            </div>
                        </div>
                        <div class="alert alert-secondary py-2 small mb-3" role="status">
                            <i aria-hidden="true" class="bi bi-info-circle me-1"></i>
                            This code becomes part of every song's web address in this songbook (e.g.
                            <code>CP-101</code>) — it's effectively permanent, since renaming it later means
                            updating every song that uses it. The display label below is just what people
                            <em>see</em> instead of the code, and you can change that any time.
                        </div>
                        <div class="mb-1">
                            <label class="form-label" for="sbwiz-display-abbr">
                                Display label <span class="text-muted">(optional)</span>
                            </label>
                            <input type="text" class="form-control" id="sbwiz-display-abbr" maxlength="30"
                                   placeholder="e.g. AH-OLD — shown instead of the abbreviation">
                            <div class="form-text small">Leave blank to just show the abbreviation itself.</div>
                        </div>
                    </section>

                    <!-- Step 3 — Details (all optional: rule #44 lean subset) -->
                    <section data-wiz-step data-wiz-label="Details" hidden>
                        <h3 data-wiz-heading class="h6 mb-3">3. A few more details <span class="text-muted small">(all optional)</span></h3>
                        <div role="alert" data-wiz-alert class="alert alert-danger py-2" hidden></div>
                        <div class="mb-3">
                            <label class="form-label" for="sbwiz-publisher">Publisher</label>
                            <input type="text" class="form-control" id="sbwiz-publisher" maxlength="255"
                                   placeholder="e.g. Praise Trust" autocomplete="off">
                            <input type="hidden" id="sbwiz-publisher-id" value="">
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label" for="sbwiz-publication-year">Publication year / edition</label>
                                <input type="text" class="form-control" id="sbwiz-publication-year" maxlength="50"
                                       placeholder="e.g. 1986">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="sbwiz-affiliation">Affiliation</label>
                                <input type="text" class="form-control js-affiliation-input" id="sbwiz-affiliation"
                                       list="affiliations-datalist" autocomplete="off" maxlength="120"
                                       placeholder="e.g. Non-denominational">
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="sbwiz-copyright">Copyright</label>
                            <input type="text" class="form-control" id="sbwiz-copyright" maxlength="500"
                                   placeholder="e.g. © 2012 Praise Trust, All Rights Reserved">
                        </div>
                        <?php
                            /* #681 — reuse the SAME shared IETF BCP 47 composite
                               picker partial the manual create form + edit modal
                               use (rule #22 — a third hand-rolled language input
                               is exactly what this partial exists to prevent).
                               $name is a dummy id — never read server-side; the
                               wizard's own save() reads the composed tag straight
                               off this instance via bootIetfLanguagePicker()'s
                               returned getTag(), so this hidden field carries no
                               real name= (rule #43's "no name= on wizard inputs"
                               — the ONE name this partial itself always emits is
                               deliberately routed to an inert key, never a real
                               POST field, so it can never collide with the
                               shared songbook-form-fields.php partial's OWN
                               `language` field the parity guard polices). */
                            $idPrefix = 'sbwiz-songbook';
                            $name     = 'sbwiz_language_unused';
                            $tag      = '';
                            $label    = 'Language (IETF BCP 47, optional)';
                            $help     = 'Empty = "not specified" (multi-lingual collection).';
                            require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'ietf-language-picker.php';
                            unset($idPrefix, $name, $tag, $label, $help);
                        ?>
                    </section>

                    <!-- Step 4 — Review -->
                    <section data-wiz-step data-wiz-label="Review" hidden>
                        <h3 data-wiz-heading class="h6 mb-3">4. Review &amp; create</h3>
                        <div role="alert" data-wiz-alert class="alert alert-danger py-2" hidden></div>
                        <dl class="row small mb-0" id="sbwiz-review-summary"></dl>
                    </section>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-wiz-back hidden>Back</button>
                    <button type="button" class="btn btn-amber" data-wiz-next>Next</button>
                </div>
            </div>
        </div>
    </div>

    <script type="module">
    /* #1993 — guided "New Songbook" wizard wiring, built on the shared
       stepper (js/modules/admin-wizard.js, #1992). Domain logic only — the
       framework itself knows nothing about songbooks (module doc-block).
       Mirrors manage/external-link-types.php's wizard shape; the one
       structural difference is CSRF — this page's WHOLE POST handler
       already gates on validateCsrfRequest() (rule #29), so save() below
       needs no bespoke CSRF branch, just the X-Requested-With header every
       fetch() from this module sends. */
    import { createWizard } from '/js/modules/admin-wizard.js?v=<?= htmlspecialchars($adminWizardVer, ENT_QUOTES) ?>';
    import { bootIetfLanguagePicker } from '/js/modules/ietf-language-picker.js?v=<?= htmlspecialchars($ietfPickerVer, ENT_QUOTES) ?>';

    (function () {
        'use strict';
        const modalEl = document.getElementById('songbookWizardModal');
        if (!modalEl) { return; }

        const csrfToken = (window._iHymnsSongbookWizard && window._iHymnsSongbookWizard.csrf) || '';
        const seededAbbrs = (window._iHymnsSongbookWizard && window._iHymnsSongbookWizard.abbrs) || [];

        const nameInput        = document.getElementById('sbwiz-name');
        const isOfficialEl     = document.getElementById('sbwiz-is-official');
        const abbrInput        = document.getElementById('sbwiz-abbreviation');
        const abbrStatusEl     = document.getElementById('sbwiz-abbr-status');
        const displayAbbrInput = document.getElementById('sbwiz-display-abbr');
        const publisherInput   = document.getElementById('sbwiz-publisher');
        const publisherIdInput = document.getElementById('sbwiz-publisher-id');
        const pubYearInput     = document.getElementById('sbwiz-publication-year');
        const copyrightInput   = document.getElementById('sbwiz-copyright');
        const affiliationInput = document.getElementById('sbwiz-affiliation');
        const reviewSummary    = document.getElementById('sbwiz-review-summary');
        const nextBtn          = modalEl.querySelector('[data-wiz-next]');

        let abbrManuallyEdited = false;

        function escapeHtml(s) {
            return String(s)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        /* ---- Publisher live-search (rule #43) — mirrors the create form's
           own attach() call below in this file exactly (pickMode:'value',
           the SAME ?action=publisher_search endpoint). ---- */
        if (window.iHymnsPlaceSearch && publisherInput && publisherIdInput) {
            window.iHymnsPlaceSearch.attach(publisherInput, {
                hiddenIdInput: publisherIdInput,
                minChars: 2,
                pickMode: 'value',
                noun: { singular: 'publisher', plural: 'publishers' },
                searchUrl: (q) => '/manage/songbooks?action=publisher_search&q=' + encodeURIComponent(q) + '&limit=10',
                parseResults: (d) => (d.suggestions || []).map((s) => ({
                    id: s.id,
                    display_name: s.name,
                    hint: s.kind || '',
                })),
            });
        }

        /* ---- the wizard's own IETF picker instance ---- */
        const sbwizLangRoot = modalEl.querySelector('[data-ietf-picker-id="sbwiz-songbook"]');
        const sbwizLangPicker = sbwizLangRoot ? bootIetfLanguagePicker(sbwizLangRoot) : null;

        /* ---- Name → Abbreviation auto-suggest ---- */
        function suggestAbbrFromName(name) {
            const words = String(name || '').trim().split(/\s+/).filter(Boolean);
            if (words.length === 0) { return ''; }
            if (words.length === 1) {
                return words[0].replace(/[^A-Za-z0-9]/g, '').slice(0, 4).toUpperCase();
            }
            return words.map((w) => w.charAt(0)).join('').replace(/[^A-Za-z0-9]/g, '').slice(0, 10).toUpperCase();
        }
        nameInput.addEventListener('input', function () {
            if (!abbrManuallyEdited) {
                abbrInput.value = suggestAbbrFromName(nameInput.value);
                checkAbbr();
            }
        });

        /* ---- Abbreviation validation — mirrors validateSongbookAbbr()
           (includes/songbook_validation.php) + ilidAbbrIsReserved()
           (includes/ilyrics_id.php) exactly, plus the seeded-set live
           uniqueness check and a NON-BLOCKING digit warning (rule #27 —
           a digit code still validates server-side but silently degrades
           the router / favorites / related-songs / OG-image consumers
           that assume letters-only). The server stays authoritative
           either way: a genuine collision still comes back 409 from
           save(). ---- */
        function abbrValidate(raw) {
            const v = String(raw || '').trim();
            if (v === '') {
                return { ok: false, level: 'error', message: 'Abbreviation is required.' };
            }
            if (v.length > 10) {
                return { ok: false, level: 'error', message: 'Abbreviation must be 10 characters or fewer.' };
            }
            if (!/^[A-Za-z0-9]+$/.test(v)) {
                return { ok: false, level: 'error', message: 'Letters and numbers only — no spaces or punctuation.' };
            }
            if (/^IL[A-Za-z]?$/i.test(v)) {
                return { ok: false, level: 'error', message: '"IL" and "IL" plus one letter are reserved for iLyrics internal IDs.' };
            }
            const upper = v.toUpperCase();
            if (seededAbbrs.some((a) => String(a).toUpperCase() === upper)) {
                return { ok: false, level: 'error', message: 'That abbreviation is already in use — pick another.' };
            }
            if (/[0-9]/.test(v)) {
                return {
                    ok: true, level: 'warn',
                    message: 'A digit in the code can trip up a few features that assume letters-only (favorites, related songs, share images). It will still work — letters-only is just the safest choice.',
                };
            }
            return { ok: true, level: 'ok', message: 'Available.' };
        }

        function checkAbbr() {
            abbrInput.value = abbrInput.value.toUpperCase();
            const result = abbrValidate(abbrInput.value);
            if (!abbrStatusEl) { return result; }
            const icon = result.level === 'ok' ? '✅' : (result.level === 'warn' ? '⚠️' : '❌');
            abbrStatusEl.textContent = icon + ' ' + result.message;
            abbrStatusEl.className = 'form-text small ' +
                (result.level === 'ok' ? 'text-success-emphasis' : (result.level === 'warn' ? 'text-warning-emphasis' : 'text-danger-emphasis'));
            return result;
        }
        abbrInput.addEventListener('input', function () {
            abbrManuallyEdited = true;
            checkAbbr();
        });

        /* ---- review ---- */
        function updateReview() {
            if (!reviewSummary) { return; }
            const language = sbwizLangPicker ? sbwizLangPicker.getTag() : '';
            reviewSummary.innerHTML =
                '<dt class="col-sm-4">Name</dt><dd class="col-sm-8">' + escapeHtml(nameInput.value) + '</dd>' +
                '<dt class="col-sm-4">Abbreviation</dt><dd class="col-sm-8"><code>' + escapeHtml(abbrInput.value) + '</code>' +
                '<div class="text-muted">This code is permanent — the display label is not.</div></dd>' +
                (displayAbbrInput.value.trim() !== ''
                    ? '<dt class="col-sm-4">Display label</dt><dd class="col-sm-8">' + escapeHtml(displayAbbrInput.value) + '</dd>' : '') +
                '<dt class="col-sm-4">Official hymnal</dt><dd class="col-sm-8">' + (isOfficialEl.checked ? 'Yes' : 'No — curated grouping') + '</dd>' +
                (publisherInput.value.trim() !== ''
                    ? '<dt class="col-sm-4">Publisher</dt><dd class="col-sm-8">' + escapeHtml(publisherInput.value) + '</dd>' : '') +
                (pubYearInput.value.trim() !== ''
                    ? '<dt class="col-sm-4">Publication year</dt><dd class="col-sm-8">' + escapeHtml(pubYearInput.value) + '</dd>' : '') +
                (affiliationInput.value.trim() !== ''
                    ? '<dt class="col-sm-4">Affiliation</dt><dd class="col-sm-8">' + escapeHtml(affiliationInput.value) + '</dd>' : '') +
                (language ? '<dt class="col-sm-4">Language</dt><dd class="col-sm-8">' + escapeHtml(language) + '</dd>' : '');
        }

        /* ---- the wizard itself ---- */
        const wizard = createWizard(modalEl, {
            host: 'bootstrap-modal',
            validateStep: function (index) {
                if (index === 0) {
                    if (!nameInput.value.trim()) {
                        return { ok: false, message: 'Name is required.', focus: nameInput };
                    }
                    return true;
                }
                if (index === 1) {
                    const result = checkAbbr();
                    if (!result.ok) {
                        return { ok: false, message: result.message, focus: abbrInput };
                    }
                    return true;
                }
                if (index === 2) {
                    updateReview();
                    return true;
                }
                return true;
            },
            onStepChange: function (from, to) {
                if (nextBtn) { nextBtn.textContent = (to === 3) ? 'Create songbook' : 'Next'; }
                if (to === 3) { updateReview(); }
            },
            onFinish: save,
        });

        /* Step routing for a server-side rejection (rule #35 — branch on
           the structured `field`/status the server sends, never match the
           error PROSE). */
        const FIELD_TO_STEP = { name: 0, abbreviation: 1, colour: 1, language: 2 };
        function showStepError(index, message) {
            const panes = modalEl.querySelectorAll('[data-wiz-step]');
            const pane = panes[index];
            if (!pane) { return; }
            const alertEl = pane.querySelector('[data-wiz-alert]');
            if (alertEl) {
                alertEl.hidden = false;
                alertEl.textContent = message;
                alertEl.focus();
            }
        }

        function collectFormBody() {
            const body = new URLSearchParams();
            body.set('action', 'wizard_create_songbook');
            body.set('csrf_token', csrfToken);
            body.set('name', nameInput.value.trim());
            body.set('is_official', isOfficialEl.checked ? '1' : '');
            body.set('abbreviation', abbrInput.value.trim());
            body.set('display_abbr', displayAbbrInput.value.trim());
            body.set('publisher', publisherInput.value.trim());
            body.set('publisher_id', publisherIdInput.value || '');
            body.set('publication_year', pubYearInput.value.trim());
            body.set('copyright', copyrightInput.value.trim());
            body.set('affiliation', affiliationInput.value.trim());
            body.set('language', sbwizLangPicker ? sbwizLangPicker.getTag() : '');
            return body;
        }

        function save() {
            if (nextBtn) { nextBtn.disabled = true; }
            fetch(window.location.pathname, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: collectFormBody(),
            }).then(function (res) {
                return res.json().then(function (data) { return { status: res.status, data: data }; })
                    .catch(function () { return { status: res.status, data: null }; });
            }).then(function (result) {
                if (result.data && result.data.ok) {
                    window.location.reload();
                    return;
                }
                /* A non-JSON response (e.g. a text/plain 403 from a CSRF
                   failure) lands here with data === null. */
                const message = (result.data && result.data.error) || 'Could not create songbook — please retry.';
                if (result.status === 409) {
                    wizard.goTo(1);
                    showStepError(1, message);
                } else if (result.status === 400 && result.data && result.data.field && FIELD_TO_STEP[result.data.field] !== undefined) {
                    const step = FIELD_TO_STEP[result.data.field];
                    wizard.goTo(step);
                    showStepError(step, message);
                } else {
                    window.iHymnsToast.show(message, 'warning');
                }
            }).catch(function () {
                window.iHymnsToast.show('Could not reach the server. Please try again.', 'error');
            }).finally(function () {
                if (nextBtn) { nextBtn.disabled = false; }
            });
        }

        /* Reset to a clean slate every time the modal is opened again. */
        modalEl.addEventListener('hidden.bs.modal', function () {
            modalEl.querySelectorAll('[data-wiz-alert]').forEach(function (el) { el.hidden = true; el.textContent = ''; });
            nameInput.value = '';
            isOfficialEl.checked = false;
            abbrInput.value = '';
            abbrManuallyEdited = false;
            if (abbrStatusEl) {
                abbrStatusEl.textContent = 'Letters and numbers only, up to 10 characters. We\'ll suggest one from the name above.';
                abbrStatusEl.className = 'form-text small';
            }
            displayAbbrInput.value = '';
            publisherInput.value = '';
            publisherIdInput.value = '';
            pubYearInput.value = '';
            copyrightInput.value = '';
            affiliationInput.value = '';
            if (sbwizLangPicker) { sbwizLangPicker.setTag(''); }
            if (nextBtn) { nextBtn.textContent = 'Next'; }
            wizard.goTo(0);
        });
    })();
    </script>

    <!-- Edit Modal -->
    <!-- a11y audit G2 follow-up (2026-08-30, M6 pattern): wire the modal-title heading to the dialog. -->
    <div class="modal fade" id="editModal" tabindex="-1" aria-labelledby="editModal-label">
        <div class="modal-dialog">
            <div class="modal-content" style="background: var(--ih-surface); color: var(--ih-text); border-color: var(--ih-border);">
                <form method="POST" id="songbook-edit-form" data-unsaved data-unsaved-label="Songbook details" data-edit-guard="songbooks">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="id" id="edit-id">
                    <div class="modal-header" style="border-color: var(--ih-border);">
                        <h5 class="modal-title" id="editModal-label">
                            <i aria-hidden="true" class="bi bi-pencil me-2"></i>Edit songbook — <code id="edit-abbr-label"></code>
                            <!-- Feature 1 (#1765) — read-only reflection of the current
                                 disable state (populated by openEditModal()); the
                                 actual toggle lives on the list row so the one
                                 reversible, audited action stays in exactly one
                                 place (see the partial's own doc-block). -->
                            <span class="badge bg-warning text-dark ms-2" id="edit-disabled-badge" style="display:none;">
                                <i class="bi bi-eye-slash me-1" aria-hidden="true"></i>Disabled — hidden from the public site
                            </span>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <?php
                            /* Shared songbook editable-fields partial (#1765, rule
                               #22 — Add/Edit form parity). Renders Name through
                               Authority identifiers — the exact same require as
                               the create form above, so the two can never drift
                               again. See the partial's own doc-block for the full
                               contract + what deliberately stays outside it
                               (parent/series/compilers/alt-names/external-links/
                               new-abbreviation below all stay here — they need an
                               existing songbook Id). */
                            $sbfMode               = 'edit';
                            $sbfShowPickColourBtn  = true;
                            $sbfHasPubDomainCol    = $hasPubDomainCol;
                            $sbfHasOpenLibraryCols = $hasOpenLibraryCols;
                            require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'songbook-form-fields.php';
                            unset($sbfMode, $sbfShowPickColourBtn, $sbfHasPubDomainCol, $sbfHasOpenLibraryCols);
                        ?>

                        <?php if ($hasRightsDefaultCols ?? false): ?>
                        <!-- #1769 P4 Commit C — songbook DEFAULT rights keys. A prefill
                             HINT the song editor's Rights panel offers per song (D4);
                             setting one here NEVER rewrites any song by itself — the
                             "Apply to songs" button below fills only songs that have no
                             rights key yet. Edit-modal only (needs an existing songbook Id);
                             stays outside the shared Add/Edit partial by design (#1765 rule
                             #22 — the create form has no songs to apply defaults to). */ -->
                        <div class="mb-3 border-top pt-2" role="group" aria-labelledby="edit-default-rights-label">
                            <label class="form-label small text-muted d-block mb-1" id="edit-default-rights-label">
                                <i aria-hidden="true" class="bi bi-patch-check me-1"></i>Default rights (prefill hint for songs in this book)
                            </label>
                            <div class="row g-2">
                                <div class="col-12 col-md-6">
                                    <label class="form-label small mb-1" for="edit-default-lyrics-rights">Lyrics rights</label>
                                    <select class="form-select form-select-sm" name="default_lyrics_rights" id="edit-default-lyrics-rights">
                                        <option value="">— none —</option>
                                        <?php foreach (($licenceRightsPicker ?? []) as $lk => $ld): ?>
                                            <option value="<?= htmlspecialchars((string)$lk) ?>"><?= htmlspecialchars((string)($ld['label'] ?? $lk)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="form-label small mb-1" for="edit-default-music-rights">Music rights</label>
                                    <select class="form-select form-select-sm" name="default_music_rights" id="edit-default-music-rights">
                                        <option value="">— none —</option>
                                        <?php foreach (($licenceRightsPicker ?? []) as $lk => $ld): ?>
                                            <option value="<?= htmlspecialchars((string)$lk) ?>"><?= htmlspecialchars((string)($ld['label'] ?? $lk)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="form-check mt-2">
                                <input class="form-check-input" type="checkbox" value="1"
                                       name="apply_rights_to_songs" id="edit-apply-rights-to-songs">
                                <label class="form-check-label small" for="edit-apply-rights-to-songs">
                                    On save, apply these defaults to songs in this book that have <strong>no</strong> rights key yet
                                </label>
                                <div class="form-text small">Never overwrites a song that already has a rights key. Nothing is enforced yet.</div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <!-- #873 — "Apply this language to all songs in this
                             songbook" cleanup action. Pushes the songbook's
                             current Language to tblSongs.Language for every
                             contained song. Default mode fills only untagged
                             songs (safe); ticking the overwrite checkbox
                             updates everything. The button is disabled when
                             the songbook has no Language picked yet — there's
                             nothing to push.
                             Wired to JS at the bottom of this file (search
                             "apply-song-language"). -->
                        <div class="mb-3 border-top pt-2" id="edit-apply-song-language-block">
                            <details>
                                <summary class="form-label small text-muted" style="cursor:pointer;">
                                    <i aria-hidden="true" class="bi bi-translate me-1"></i>Apply this language to all songs in this songbook
                                </summary>
                                <div class="mt-2 small">
                                    <p class="text-muted mb-2">
                                        Bulk-set <code>tblSongs.Language</code> to the picker's value for
                                        every song in <strong id="edit-apply-song-language-abbr">…</strong>.
                                        Useful after a multilingual import (#778) when many songs are
                                        untagged or carrying stale tags from the source files.
                                    </p>
                                    <div class="form-check small mb-2">
                                        <input class="form-check-input" type="checkbox"
                                               id="edit-apply-song-language-overwrite">
                                        <label class="form-check-label" for="edit-apply-song-language-overwrite">
                                            Also overwrite songs that already have a language tag
                                            <span class="text-warning">(destructive — review the count first)</span>
                                        </label>
                                    </div>
                                    <button type="button"
                                            class="btn btn-sm btn-outline-info"
                                            id="edit-apply-song-language-btn"
                                            disabled>
                                        <i aria-hidden="true" class="bi bi-arrow-down-circle me-1"></i>
                                        <span id="edit-apply-song-language-label">Apply to songs</span>
                                    </button>
                                    <span id="edit-apply-song-language-status"
                                          class="ms-2 text-muted small"></span>
                                </div>
                            </details>
                        </div>

                        <!-- #782 phase B — Parent songbook picker. Two visible
                             inputs (text typeahead + relationship enum) plus a
                             hidden parent_songbook_id that gets set when the
                             curator picks a row from the typeahead. The Clear
                             button wipes both fields. The typeahead boot lives
                             at the bottom of the page (search "parent-typeahead"). -->
                        <div class="row g-2 mb-3" id="edit-parent-block">
                            <div class="col-sm-7">
                                <label class="form-label" for="edit-parent-search">Parent songbook (optional)</label>
                                <input type="hidden" name="parent_songbook_id" id="edit-parent-id" value="">
                                <div class="d-flex gap-1">
                                    <input type="text"
                                           class="form-control"
                                           id="edit-parent-search"
                                           list="edit-parent-datalist"
                                           autocomplete="off"
                                           maxlength="120"
                                           placeholder="Type to search — leave blank if standalone">
                                    <button type="button"
                                            class="btn btn-outline-secondary"
                                            id="edit-parent-clear"
                                            title="Clear parent"
                                            aria-label="Clear parent songbook">
                                        <i class="bi bi-x-lg" aria-hidden="true"></i>
                                    </button>
                                </div>
                                <datalist id="edit-parent-datalist"></datalist>
                                <div class="form-text small">
                                    Pick the canonical parent for translations
                                    (Spanish CIS → English CIS), editions
                                    (Mission Praise 2 → Mission Praise 1), or
                                    abridgements. Series/volumes use a different
                                    mechanism (phase C, #782).
                                </div>
                            </div>
                            <div class="col-sm-5">
                                <label class="form-label" for="edit-parent-relationship">Relationship</label>
                                <select class="form-select"
                                        name="parent_relationship"
                                        id="edit-parent-relationship">
                                    <option value="">— Select —</option>
                                    <option value="translation">Translation of parent</option>
                                    <option value="edition">Edition of parent</option>
                                    <option value="abridgement">Abridgement of parent</option>
                                </select>
                                <div class="form-text small">
                                    Required when a parent is set; cleared
                                    automatically when the parent is removed.
                                </div>
                            </div>
                        </div>

                        <?php if ($hasSeriesSchema): ?>
                        <!-- #782 phase C — Series memberships. A simple
                             checkbox group rather than a typeahead since
                             series counts stay small (Songs of Fellowship,
                             Mission Praise, etc. — hand-counted dozens
                             at most). For richer per-membership editing
                             (sort-order, note) curators use the dedicated
                             /manage/songbook-series page. -->
                        <div class="mb-3" id="edit-series-block">
                            <div class="form-label d-flex justify-content-between align-items-center">
                                <span>Series memberships</span>
                                <a href="/manage/songbook-series" class="small text-info"
                                   title="Manage series — names, slugs, sort order, member adds">
                                    <i class="bi bi-collection me-1" aria-hidden="true"></i>Manage series
                                </a>
                            </div>
                            <?php if (!$allSeries): ?>
                                <div class="form-text small">
                                    No series defined yet. <a href="/manage/songbook-series">Create one</a>
                                    on the series page, then return here to attach this songbook.
                                </div>
                            <?php else: ?>
                                <div class="d-flex flex-wrap gap-2"
                                     id="edit-series-checkbox-group"
                                     role="group" aria-label="Series memberships">
                                    <?php foreach ($allSeries as $s): ?>
                                        <div class="form-check">
                                            <input class="form-check-input"
                                                   type="checkbox"
                                                   name="series_membership_ids[]"
                                                   value="<?= (int)$s['id'] ?>"
                                                   id="edit-series-cb-<?= (int)$s['id'] ?>">
                                            <label class="form-check-label small"
                                                   for="edit-series-cb-<?= (int)$s['id'] ?>">
                                                <?= htmlspecialchars($s['name']) ?>
                                            </label>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="form-text small">
                                    Tick to attach this songbook to one or more series. Sort
                                    order within each series is set on the series page.
                                </div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>

                        <?php if ($hasCompilersSchema): ?>
                        <!-- #831 — Compiler / Editor credits. Multi-row picker
                             where each row pairs a tblMusicians entry with
                             an optional note (edition / co-compiler context).
                             Drag-handle reorder persists via array-index ⇒
                             SortOrder on save. The hidden inputs are named
                             compiler_person_ids[] / compiler_notes[] in
                             parallel arrays. -->
                        <div class="mb-3" id="edit-compilers-block">
                            <div class="form-label d-flex justify-content-between align-items-center">
                                <span>Compilers / Editors</span>
                                <a href="/manage/musicians" class="small text-info"
                                   title="Manage credit people — add a person, set bio, slug, …">
                                    <i class="bi bi-person-badge me-1" aria-hidden="true"></i>Manage people
                                </a>
                            </div>
                            <div class="form-text small mb-2">
                                The person(s) who compiled / edited this hymnal —
                                e.g. <em>Mission Praise</em> by Peter Horrobin &amp; Greg Leavers.
                                Distinct from per-song writer / composer credits.
                            </div>

                            <!-- Existing rows render here (one chip card per
                                 compiler). The boot script clears + repopulates
                                 from row.compilers when the modal opens. -->
                            <div id="edit-compilers-rows" class="vstack gap-2 mb-2"></div>

                            <!-- Add-by-typeahead input. Picking a name from the
                                 datalist commits the hidden id and appends a new
                                 row to #edit-compilers-rows. -->
                            <div class="row g-2 align-items-end">
                                <div class="col-md-8">
                                    <label class="form-label small" for="edit-compiler-add-search">Add a compiler</label>
                                    <input type="text"
                                           class="form-control form-control-sm"
                                           id="edit-compiler-add-search"
                                           list="edit-compiler-datalist"
                                           placeholder="Type a name from Musicians"
                                           autocomplete="off">
                                    <datalist id="edit-compiler-datalist"></datalist>
                                </div>
                                <div class="col-md-4">
                                    <button type="button"
                                            class="btn btn-sm btn-outline-info w-100"
                                            id="edit-compiler-add-btn">
                                        <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add
                                    </button>
                                </div>
                            </div>
                            <div class="form-text small text-muted mt-1">
                                Person must already exist in Musicians. Use
                                <a href="/manage/musicians">Manage musicians</a>
                                to add a new compiler before adding them here.
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if ($hasPublishersSchema): ?>
                        <!-- #93 — Publishers (registry). Multi-row picker where
                             each row pairs a tblPublishers entry with a Role
                             (publisher / co-publisher / distributor / …) and an
                             optional note. Array-index ⇒ SortOrder on save; the
                             hidden inputs are publisher_ids[] / publisher_roles[]
                             / publisher_notes[] in parallel arrays. The FIRST row
                             is the primary publisher and re-syncs the free-text
                             Publisher field above on save. -->
                        <div class="mb-3" id="edit-publishers-block">
                            <div class="form-label d-flex justify-content-between align-items-center">
                                <span>Publishers <span class="text-muted small">(registry)</span></span>
                                <a href="/manage/publishers" class="small text-info"
                                   title="Manage publishers — add a company/person, set imprint parent, aliases, …">
                                    <i class="bi bi-building me-1" aria-hidden="true"></i>Manage publishers
                                </a>
                            </div>
                            <div class="form-text small mb-2">
                                One or more publishers for this book (multi-publisher copyright). The
                                first-listed publisher becomes the primary and updates the free-text
                                <em>Publisher</em> field above when you save. Leave empty to keep the
                                free-text value as typed.
                            </div>

                            <!-- Existing rows render here; the boot script clears +
                                 repopulates from row.publishers when the modal opens. -->
                            <div id="edit-publishers-rows" class="vstack gap-2 mb-2"></div>

                            <div class="row g-2 align-items-end">
                                <div class="col-md-8">
                                    <label class="form-label small" for="edit-publisher-add-search">Add a publisher</label>
                                    <input type="text"
                                           class="form-control form-control-sm"
                                           id="edit-publisher-add-search"
                                           list="edit-publisher-add-datalist"
                                           placeholder="Type a publisher name from the registry"
                                           autocomplete="off">
                                    <datalist id="edit-publisher-add-datalist"></datalist>
                                </div>
                                <div class="col-md-4">
                                    <button type="button"
                                            class="btn btn-sm btn-outline-info w-100"
                                            id="edit-publisher-add-btn">
                                        <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add
                                    </button>
                                </div>
                            </div>
                            <div class="form-text small text-muted mt-1">
                                Publisher must already exist in the registry. Use
                                <a href="/manage/publishers">Manage publishers</a> to register a new one first.
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if ($hasAltNamesSchema): ?>
                        <!-- #832 — Alternative songbook names. Multi-row chip list:
                             each row pairs an alt-title with an optional Note
                             ("vernacular", "older form", "transliteration", …).
                             Reorder via drag handle persists via array index ⇒
                             SortOrder on save. -->
                        <div class="mb-3" id="edit-alt-names-block" role="group" aria-labelledby="edit-alt-names-label">
                            <label class="form-label" id="edit-alt-names-label">Alternative names <span class="text-muted small">(optional)</span></label>
                            <div class="form-text small mb-2">
                                "Also known as …" — vernacular names, older spellings,
                                or originals. Searched alongside the canonical name and
                                emitted as JSON-LD <code>alternateName</code> for SEO.
                            </div>
                            <div id="edit-alt-names-rows" class="vstack gap-2 mb-2"></div>
                            <div class="row g-2 align-items-end">
                                <div class="col-md-9">
                                    <input type="text"
                                           class="form-control form-control-sm"
                                           id="edit-alt-name-add-input"
                                           placeholder="Type an alternative name and press Enter"
                                           maxlength="255"
                                           autocomplete="off">
                                </div>
                                <div class="col-md-3">
                                    <button type="button"
                                            class="btn btn-sm btn-outline-info w-100"
                                            id="edit-alt-name-add-btn">
                                        <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add
                                    </button>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if ($hasExtLinksSchema): ?>
                        <!-- #833 — External-links system.
                             Renders the shared partial; the row builder
                             behaviour comes from /js/modules/external-links-editor.js. -->
                        <div class="mb-3" id="edit-ext-links-block">
                            <?php
                                $containerId = 'edit-ext-links-rows';
                                $addBtnId    = 'edit-ext-link-add-btn';
                                $heading     = 'External links';
                                $helpText    = 'Hymnary.org · Internet Archive scans · Wikipedia · Wikidata · YouTube performances · Spotify recordings · etc. Provider auto-detects from the pasted URL. Multiple links of the same type are allowed where the type permits. Verified means a curator has eyeballed the URL and confirmed it\'s correct.';
                                require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'external-links-section.php';
                            ?>
                            <!-- Curated link-type registry (#833 seed list). Pre-loaded so
                                 the shared row-builder doesn't need an AJAX round-trip. -->
                            <script>
                                window._iHymnsLinkTypes = <?= json_encode($linkTypesForSongbook, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                            </script>
                        </div>
                        <?php endif; ?>

                        <!-- #672/#1765 — "Online links" + "Authority identifiers" now
                             render via the shared songbook-form-fields.php partial
                             above (rule #22 — Add/Edit form parity); this used to be
                             a second hand-typed copy of those same ~20 fields. -->

                        <hr>
                        <div class="mb-3">
                            <label class="form-label" for="edit-new-abbr">New abbreviation (optional)</label>
                            <input type="text" class="form-control" name="new_abbreviation" id="edit-new-abbr"
                                   pattern="[A-Za-z0-9]+" maxlength="10"
                                   placeholder="Leave blank to keep current">
                            <div class="form-text">
                                Abbreviation is the natural key. Renaming will <strong>not</strong> update songs by default.
                            </div>
                        </div>
                        <div class="form-check" id="edit-rename-refs-wrap">
                            <input class="form-check-input" type="checkbox" name="rename_song_refs" id="edit-rename-refs" value="1">
                            <label class="form-check-label" for="edit-rename-refs">
                                Also update <span id="edit-song-count">0</span> song(s) that reference the old abbreviation.
                            </label>
                        </div>
                    </div>
                    <div class="modal-footer" style="border-color: var(--ih-border);">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-amber-solid">Save changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Delete Modal -->
    <!-- a11y audit G2 follow-up (2026-08-30) — see the editModal comment above. -->
    <div class="modal fade" id="deleteModal" tabindex="-1" aria-labelledby="deleteModal-label">
        <div class="modal-dialog">
            <div class="modal-content" style="background: var(--ih-surface); color: var(--ih-text); border-color: var(--ih-border);">
                <form data-unsaved="off" data-unsaved-reason="Button-only action: nothing is typed into this form, so nothing can be lost" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" id="delete-id">
                    <div class="modal-header" style="border-color: var(--ih-border);">
                        <h5 class="modal-title" id="deleteModal-label"><i aria-hidden="true" class="bi bi-trash me-2"></i>Delete — <code id="delete-abbr-label"></code></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <p>Remove this songbook? This is only allowed if no songs reference the abbreviation.</p>
                    </div>
                    <div class="modal-footer" style="border-color: var(--ih-border);">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger">Delete</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Cascade-delete modal (#706) — admin / global_admin only.
         Two-step confirmation: (1) the user reads the song count + scary
         red text, (2) types the songbook abbreviation back into a field
         that gates the Delete button. The submit button stays disabled
         until window.cascadeDeleteAbbr === the typed value. -->
    <!-- a11y audit G2 follow-up (2026-08-30) — see the editModal comment above. -->
    <div class="modal fade" id="cascadeDeleteModal" tabindex="-1" aria-labelledby="cascadeDeleteModal-label">
        <div class="modal-dialog">
            <div class="modal-content" style="background: var(--ih-surface); color: var(--ih-text); border-color: var(--ih-border);">
                <form method="POST" id="cascadeDeleteForm">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="delete_cascade">
                    <input type="hidden" name="id" id="cascade-delete-id">
                    <div class="modal-header" style="border-color: var(--ih-border); background: rgba(220,53,69,0.15);">
                        <h5 class="modal-title" id="cascadeDeleteModal-label">
                            <i aria-hidden="true" class="bi bi-exclamation-triangle-fill me-2 text-danger"></i>
                            Cascade delete — <code id="cascade-delete-abbr-label"></code>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-danger">
                            <strong>This is destructive and cannot be undone.</strong>
                        </p>
                        <p>
                            You're about to delete the songbook
                            <code id="cascade-delete-abbr-display"></code>
                            <strong>and every song in it</strong>
                            (<span id="cascade-delete-song-count">0</span> songs)
                            <strong>and every credit / chord / tag / translation</strong>
                            that referenced those songs. Licence-usage records are kept,
                            so CCLI reports still count these songs.
                        </p>
                        <hr>
                        <p class="mb-2">To confirm, type the abbreviation
                            <code id="cascade-delete-abbr-echo"></code>
                            into the field below:
                        </p>
                        <input type="text" name="confirm_abbr" id="cascade-delete-confirm"
                               class="form-control" autocomplete="off" placeholder="Abbreviation"
                               oninput="window.cascadeDeleteSyncConfirm && window.cascadeDeleteSyncConfirm()">
                    </div>
                    <div class="modal-footer" style="border-color: var(--ih-border);">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger" id="cascade-delete-submit" disabled>
                            <i aria-hidden="true" class="bi bi-trash me-1"></i>Delete songbook + all songs
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        function openEditModal(row) {
            document.getElementById('edit-id').value                = row.id;
            document.getElementById('edit-abbr-label').textContent  = row.abbreviation;
            /* Feature 1 (#1765) — read-only disabled-state reflection. */
            var _editDisabledBadge = document.getElementById('edit-disabled-badge');
            if (_editDisabledBadge) { _editDisabledBadge.style.display = row.is_disabled ? '' : 'none'; }
            document.getElementById('edit-name').value              = row.name;
            /* #1332 — pre-fill the optional display label so saving the form
               doesn't blank it. Empty string when unset. */
            var _editDisplayAbbr = document.getElementById('edit-display-abbr');
            if (_editDisplayAbbr) { _editDisplayAbbr.value = row.display_abbr || ''; }
            /* The colour field is now wrapped in the shared colour-picker
               partial (#715), which gives the text input the id
               edit-songbook-colour-text and adds a sibling swatch.
               Setting the text input's value also fires an `input` event
               so the boot-script's text→swatch sync handler updates the
               native picker preview to match. */
            (function () {
                const colourText   = document.getElementById('edit-songbook-colour-text');
                const colourSwatch = document.querySelector(
                    '[data-colour-picker-id="edit-songbook-colour"] .colour-picker-swatch'
                );
                const v = row.colour || '';
                if (colourText) {
                    colourText.value = v;
                    colourText.dispatchEvent(new Event('input', { bubbles: true }));
                }
                if (colourSwatch && /^#[0-9A-Fa-f]{6}$/.test(v)) {
                    colourSwatch.value = v.toLowerCase();
                }
            })();
            document.getElementById('edit-order').value             = row.display_order || 0;

            /* #502 metadata fields */
            document.getElementById('edit-is-official').checked     = !!row.is_official;
            document.getElementById('edit-publisher').value         = row.publisher        || '';
            document.getElementById('edit-publication-year').value  = row.publication_year || '';
            document.getElementById('edit-publication-city').value  = row.publication_city || '';
            document.getElementById('edit-publication-city-id').value = row.publication_city_id ? String(row.publication_city_id) : '';
            document.getElementById('edit-copyright').value         = row.copyright        || '';
            document.getElementById('edit-affiliation').value       = row.affiliation      || '';
            /* Feature 2 (#1765) — public-domain checkbox. Null-guarded:
               the field is schema-gated (only rendered when
               $sbfHasPubDomainCol), so a pre-migration install has no
               element to populate here. */
            var _editIsPublicDomain = document.getElementById('edit-is-public-domain');
            if (_editIsPublicDomain) { _editIsPublicDomain.checked = !!row.is_public_domain; }

            /* #1769 P4 Commit C — default rights pickers (present only when the
               gating-facts columns are migrated). Pre-select the saved defaults;
               always reset the apply-to-songs checkbox so a re-open never re-runs
               a fill the curator didn't ask for this time. */
            /* A stored key that is switched off gets its own option, so it stays
               selected and is sent back; the option leaves with this book. */
            [['edit-default-lyrics-rights', row.default_lyrics_rights],
             ['edit-default-music-rights', row.default_music_rights]].forEach(function (pair) {
                var sel = document.getElementById(pair[0]);
                if (!sel) { return; }
                sel.querySelectorAll('option[data-off]').forEach(function (o) { o.remove(); });
                var label = pair[1] && row.rights_switched_off ? row.rights_switched_off[pair[1]] : null;
                if (label) {
                    var opt = new Option(label, pair[1]);
                    opt.dataset.off = '1';
                    sel.add(opt);
                }
                sel.value = pair[1] || '';
            });
            var _art = document.getElementById('edit-apply-rights-to-songs');
            if (_art) { _art.checked = false; }

            /* #681 — IETF BCP 47 composite picker. The picker's
               setTag() decomposes the saved tag and pre-fills the
               three inputs (with friendly names looked up from the
               typeahead endpoints). Falls through silently if the
               picker isn't booted yet — an empty saved tag opens
               the modal with all three fields blank. */
            const languageFilled = (typeof window.editIetfPicker?.setTag === 'function')
                ? window.editIetfPicker.setTag(row.language || '')
                : null;

            /* #873 — wire the "Apply this language to all songs" block.
               Stash the row metadata on the button so the click handler
               below has the songbook id + abbr + name without needing
               another DOM round-trip.

               #876: the button is enabled iff the songbook contains
               songs. We deliberately don't gate on the picker's
               composed tag here, because editIetfPicker.setTag() above
               is async (it awaits loadLanguages() + a region lookup)
               and getTag() returns '' until those resolve — which
               left the button stuck disabled even when the songbook
               had a saved language. The click handler validates the
               picker tag at click time and surfaces "Pick a language
               first." cleanly. */
            (function () {
                const btn   = document.getElementById('edit-apply-song-language-btn');
                const lbl   = document.getElementById('edit-apply-song-language-label');
                const abbr  = document.getElementById('edit-apply-song-language-abbr');
                const stat  = document.getElementById('edit-apply-song-language-status');
                const over  = document.getElementById('edit-apply-song-language-overwrite');
                if (!btn || !lbl || !abbr || !stat || !over) return;
                btn.dataset.songbookId   = row.id || '';
                btn.dataset.songbookAbbr = row.abbreviation || '';
                btn.dataset.songbookName = row.name || '';
                abbr.textContent = (row.abbreviation || '') +
                    (row.name ? ' (' + row.name + ')' : '');
                stat.textContent = '';
                /* Reset to default each open. */
                over.checked = false;
                /* Initial label uses the song-count from the row payload. */
                const count = parseInt(row.song_count || '0', 10) || 0;
                lbl.textContent = count > 0
                    ? 'Apply to ' + count + ' song' + (count === 1 ? '' : 's')
                    : 'Apply to songs';
                /* Only disable for the legitimate "nothing to update"
                   case — empty songbook. The picker-tag check happens
                   inside the click handler. */
                btn.disabled = (count === 0);
            })();

            /* #672 — bibliographic + authority-control identifiers. The
               row payload normalises every key to '' when the source
               column was NULL (or missing entirely on a pre-migration
               deployment) so each input always receives a string.
               #1765 Feature 7 — internet_archive_url is deliberately
               absent here: the input was removed from this modal (IA
               links now go through the external-links card-list below). */
            document.getElementById('edit-website-url').value          = row.website_url          || '';
            document.getElementById('edit-wikipedia-url').value        = row.wikipedia_url        || '';
            document.getElementById('edit-wikidata-id').value          = row.wikidata_id          || '';
            document.getElementById('edit-oclc-number').value          = row.oclc_number          || '';
            document.getElementById('edit-ocn-number').value           = row.ocn_number           || '';
            document.getElementById('edit-lcp-number').value           = row.lcp_number           || '';
            document.getElementById('edit-isbn').value                 = row.isbn                 || '';
            document.getElementById('edit-ark-id').value               = row.ark_id               || '';
            /* #1765 Feature 3 — OpenLibrary Work/Edition ids. Null-guarded:
               schema-gated ($sbfHasOpenLibraryCols), so a pre-migration
               install has no elements to populate. */
            var _editOlWork    = document.getElementById('edit-openlibrary-work-id');
            var _editOlEdition = document.getElementById('edit-openlibrary-edition-id');
            if (_editOlWork)    { _editOlWork.value    = row.openlibrary_work_id    || ''; }
            if (_editOlEdition) { _editOlEdition.value = row.openlibrary_edition_id || ''; }
            document.getElementById('edit-isni-id').value              = row.isni_id              || '';
            document.getElementById('edit-viaf-id').value              = row.viaf_id              || '';
            document.getElementById('edit-lccn').value                 = row.lccn                 || '';
            document.getElementById('edit-lc-class').value             = row.lc_class             || '';

            document.getElementById('edit-new-abbr').value          = '';
            document.getElementById('edit-rename-refs').checked     = false;
            document.getElementById('edit-song-count').textContent  = row.song_count;
            document.getElementById('edit-rename-refs-wrap').style.display = row.song_count > 0 ? '' : 'none';

            /* #782 phase B — pre-fill the parent picker. Hidden id +
               relationship come from the row payload; the visible search
               input shows "Name (ABBR)" so the curator sees what's bound
               in the same shape used elsewhere on the site (canonical
               full-name-then-abbr pattern). The boot script below scopes
               the typeahead to the row currently being edited
               (exclude_id) so descendants of this row never appear as
               candidates. */
            (function () {
                const idInput  = document.getElementById('edit-parent-id');
                const txtInput = document.getElementById('edit-parent-search');
                const relSel   = document.getElementById('edit-parent-relationship');
                if (idInput)  idInput.value  = row.parent_songbook_id ? String(row.parent_songbook_id) : '';
                if (txtInput) {
                    const a = (row.parent_abbreviation || '').toString();
                    const n = (row.parent_name        || '').toString();
                    txtInput.value = n ? (a ? (n + ' (' + a + ')') : n) : a;
                }
                if (relSel)   relSel.value   = row.parent_relationship || '';
                /* Stash the row id so the typeahead can pass exclude_id
                   on every fetch — the server then strips this row + all
                   descendants from suggestions. */
                document.getElementById('editModal').dataset.editId = row.id || '';
            })();

            /* #782 phase C — pre-tick series-membership checkboxes from
               the row payload. The checkbox group is only present when
               the schema is live; uncheck-all first so opening row B
               after row A doesn't carry over A's ticks. */
            (function () {
                const group = document.getElementById('edit-series-checkbox-group');
                if (!group) return;
                group.querySelectorAll('input[type=checkbox]').forEach(cb => {
                    cb.checked = false;
                });
                const ids = Array.isArray(row.series_membership_ids) ? row.series_membership_ids : [];
                ids.forEach(sid => {
                    const cb = group.querySelector('input[value="' + Number(sid) + '"]');
                    if (cb) cb.checked = true;
                });
            })();

            /* #831 — populate the Compilers list from row.compilers.
               The container is only present when $hasCompilersSchema is
               true (so a pre-migration deployment skips this entire
               block silently). Each item gets a row with hidden
               person-id, visible name+slug, optional note, drag handle
               and remove button. The row builder is shared by the
               typeahead-add handler below. */
            (function () {
                const container = document.getElementById('edit-compilers-rows');
                if (!container) return;
                container.innerHTML = '';
                const compilers = Array.isArray(row.compilers) ? row.compilers : [];
                compilers.forEach(c => {
                    container.appendChild(window._iHymnsBuildCompilerRow({
                        personId:   c.person_id || 0,
                        personName: c.person_name || '',
                        personSlug: c.person_slug || '',
                        note:       c.note || '',
                    }));
                });
                /* Clear the add-search field too so reopening the modal
                   doesn't leave a stale half-typed name behind. */
                const addInput = document.getElementById('edit-compiler-add-search');
                if (addInput) addInput.value = '';
            })();

            /* #93 — populate the publishers picker from row.publishers.
               Container only exists when the schema probe says yes; clear +
               repopulate on every open so opening row B after row A doesn't
               carry A's publishers over. */
            (function () {
                const container = document.getElementById('edit-publishers-rows');
                if (!container || !window._iHymnsBuildPublisherRow) return;
                container.innerHTML = '';
                const pubs = Array.isArray(row.publishers) ? row.publishers : [];
                pubs.forEach(p => {
                    container.appendChild(window._iHymnsBuildPublisherRow({
                        publisherId:   p.publisher_id || 0,
                        publisherName: p.publisher_name || '',
                        publisherSlug: p.publisher_slug || '',
                        role:          p.role || 'publisher',
                        note:          p.note || '',
                    }));
                });
                const addInput = document.getElementById('edit-publisher-add-search');
                if (addInput) addInput.value = '';
            })();

            /* #832 — populate the alternative-names list from
               row.alternative_names. Container only exists when the
               schema probe says yes; clear + repopulate on every
               open so opening row B after row A doesn't carry A's
               alts over. */
            (function () {
                const container = document.getElementById('edit-alt-names-rows');
                if (!container) return;
                container.innerHTML = '';
                const alts = Array.isArray(row.alternative_names) ? row.alternative_names : [];
                alts.forEach(a => {
                    container.appendChild(window._iHymnsBuildAltNameRow({
                        title: a.title || '',
                        note:  a.note  || '',
                    }));
                });
                const addInput = document.getElementById('edit-alt-name-add-input');
                if (addInput) addInput.value = '';
            })();

            /* #833 — populate the external-links list from
               row.external_links via the shared editor module.
               Schema-gated container; clear + repopulate every open. */
            if (window._iHymnsSongbookExtLinksEditor) {
                window._iHymnsSongbookExtLinksEditor.setRows(
                    (Array.isArray(row.external_links) ? row.external_links : []).map(function (l) {
                        return {
                            typeId:   l.type_id || 0,
                            url:      l.url || '',
                            note:     l.note || '',
                            verified: !!l.verified,
                        };
                    })
                );
            }

            /* Stash the current row's abbreviation on the modal for the
               "Pick distinctive colour" button below — the button reads
               it and POSTs to /manage/songbooks?action=pick_colour. */
            const modalEl = document.getElementById('editModal');
            modalEl.dataset.editAbbr = row.abbreviation || '';
            /* #2579 — the language boxes are filled after a lookup. Take the "nothing
               changed yet" state only once they are in (or after 3 seconds), then show. */
            Promise.race([Promise.resolve(languageFilled).catch(() => {}), new Promise((done) => setTimeout(done, 3000))])
                .then(() => {
                    if (!songbookEditGuard && window.iHymnsEditGuard) {
                        /* userId 0: warn only, no on-device draft for this box. */
                        songbookEditGuard = window.iHymnsEditGuard.attachEditGuard(document.getElementById('songbook-edit-form'), modalEl, {
                            scope: 'songbooks', kind: 'modal', userId: 0,
                        });
                    }
                    if (songbookEditGuard) songbookEditGuard.opened(row.id);
                    /* One instance per pop-up, or the X and Cancel stop working on the second open. */
                    bootstrap.Modal.getOrCreateInstance(modalEl).show();
                });
        }
        let songbookEditGuard = null;

        /* Per-songbook auto-colour button (#772). Wires once on DOM
           ready; reads the current edit-modal's data-edit-abbr to know
           which row it's running for, then POSTs to
           /manage/songbooks?action=pick_colour. The handler echoes a
           hex; we write it into the colour-picker text input and fire
           an `input` event so the picker partial's swatch + preview
           update via the same path manual edits use. */
        document.addEventListener('DOMContentLoaded', function () {
            var btn = document.getElementById('edit-pick-colour-btn');
            if (!btn) return;
            btn.addEventListener('click', async function () {
                var modal = document.getElementById('editModal');
                var abbr = modal?.dataset?.editAbbr || '';
                btn.disabled = true;
                var originalHtml = btn.innerHTML;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>';
                try {
                    var url = '/manage/songbooks?action=pick_colour'
                            + (abbr ? ('&abbr=' + encodeURIComponent(abbr)) : '');
                    var r = await fetch(url, { credentials: 'same-origin' });
                    var d = await r.json().catch(function () { return {}; });
                    if (!r.ok || !d || !d.colour) {
                        window.iHymnsToast.show((d && d.error) || 'Could not pick a colour.', 'error');
                        return;
                    }
                    var colourText = document.querySelector(
                        '[data-colour-picker-id="edit-songbook-colour"] .colour-picker-text'
                    );
                    var colourSwatch = document.querySelector(
                        '[data-colour-picker-id="edit-songbook-colour"] .colour-picker-swatch'
                    );
                    if (colourText) {
                        colourText.value = d.colour;
                        colourText.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                    if (colourSwatch && /^#[0-9A-Fa-f]{6}$/.test(d.colour)) {
                        colourSwatch.value = d.colour.toLowerCase();
                    }
                } catch (err) {
                    console.error('[songbooks pick_colour]', err);
                    window.iHymnsToast.show('Could not pick a colour.', 'error');
                } finally {
                    btn.disabled = false;
                    btn.innerHTML = originalHtml;
                }
            });
        });

        function openDeleteModal(row) {
            document.getElementById('delete-id').value = row.id;
            document.getElementById('delete-abbr-label').textContent = row.abbreviation;
            new bootstrap.Modal(document.getElementById('deleteModal')).show();
        }

        /* Cascade-delete modal opener (#706). Stashes the expected
           abbreviation on window so the input's `oninput` handler can
           gate the submit button until the typed value matches exactly. */
        function openCascadeDeleteModal(row) {
            window.cascadeDeleteAbbr = row.abbreviation;
            document.getElementById('cascade-delete-id').value = row.id;
            document.getElementById('cascade-delete-abbr-label').textContent   = row.abbreviation;
            document.getElementById('cascade-delete-abbr-display').textContent = row.abbreviation;
            document.getElementById('cascade-delete-abbr-echo').textContent    = row.abbreviation;
            document.getElementById('cascade-delete-song-count').textContent   = row.song_count;
            document.getElementById('cascade-delete-confirm').value            = '';
            document.getElementById('cascade-delete-submit').disabled          = true;
            new bootstrap.Modal(document.getElementById('cascadeDeleteModal')).show();
        }

        /* Submit-gate sync — called by the typed-confirm input's oninput.
           The submit button only enables when the typed value matches the
           expected abbreviation EXACTLY (case-sensitive). */
        window.cascadeDeleteSyncConfirm = function () {
            var typed   = document.getElementById('cascade-delete-confirm').value;
            var expect  = window.cascadeDeleteAbbr || '';
            var submit  = document.getElementById('cascade-delete-submit');
            submit.disabled = typed !== expect;
        };
    </script>

    <script type="module" src="/js/modules/edit-form-guard.js?v=<?= filemtime(dirname(__DIR__) . '/js/modules/edit-form-guard.js') ?>"></script>

    <!-- Sortable table headers (#644). -->
    <script type="module">
        import { bootSortableTables } from '/js/modules/admin-table-sort.js?v=<?= filemtime(dirname(__DIR__) . '/js/modules/admin-table-sort.js') ?>';
        bootSortableTables();
    </script>

    <!-- IETF BCP 47 composite language picker (#681). Boots the
         create-form picker on page load (always blank initially)
         and the edit-modal picker on first edit click — exposing
         the latter as window.editIetfPicker so openEditModal() can
         call setTag() with the row's saved tag. -->
    <script type="module">
        import { bootIetfLanguagePicker } from '/js/modules/ietf-language-picker.js?v=<?= filemtime(dirname(__DIR__) . '/js/modules/ietf-language-picker.js') ?>';
        const createPicker = document.querySelector('[data-ietf-picker-id="create-songbook"]');
        if (createPicker) bootIetfLanguagePicker(createPicker);
        const editPicker   = document.querySelector('[data-ietf-picker-id="edit-songbook"]');
        if (editPicker)   window.editIetfPicker = bootIetfLanguagePicker(editPicker);
    </script>

    <!-- #873 — "Apply this language to all songs" cleanup action. Wires
         the click handler that:
           1. Reads the current composed tag from the IETF picker.
           2. Fetches a count of untagged + tagged songs in this book.
           3. Shows an honest confirm dialog with the impact.
           4. POSTs to ?action=apply_song_language with CSRF.
           5. Surfaces affected count in a status line; modal stays open. -->
    <script>
    (function () {
        const btn  = document.getElementById('edit-apply-song-language-btn');
        if (!btn) return;
        const stat = document.getElementById('edit-apply-song-language-status');
        const over = document.getElementById('edit-apply-song-language-overwrite');
        const csrf = document.querySelector('input[name="csrf_token"]')?.value || '';

        btn.addEventListener('click', async function () {
            if (btn.disabled) return;
            const songbookId   = btn.dataset.songbookId;
            const songbookAbbr = btn.dataset.songbookAbbr;
            const songbookName = btn.dataset.songbookName;
            /* Compose the language fresh from the picker each click —
               the curator may have just changed it in this same modal
               session and we should respect the in-memory state. */
            const language = (typeof window.editIetfPicker?.getTag === 'function')
                ? (window.editIetfPicker.getTag() || '')
                : '';
            if (!language) {
                stat.className = 'ms-2 small text-warning';
                stat.textContent = 'Pick a language first.';
                return;
            }

            /* Count impact. */
            stat.className = 'ms-2 small text-muted';
            stat.textContent = 'Counting affected songs…';
            let countData;
            try {
                const r = await fetch('/manage/songbooks?action=apply_song_language_count'
                    + '&songbook_id=' + encodeURIComponent(songbookId), {
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!r.ok) throw new Error('HTTP ' + r.status);
                countData = await r.json();
                if (countData.error) throw new Error(countData.error);
            } catch (err) {
                stat.className = 'ms-2 small text-danger';
                stat.textContent = 'Count failed: ' + (err.message || 'unknown error');
                return;
            }

            const overwrite = !!over.checked;
            const willTouchUntagged = countData.untagged;
            const willTouchTagged   = overwrite ? countData.tagged : 0;
            const total             = willTouchUntagged + willTouchTagged;
            if (total === 0) {
                stat.className = 'ms-2 small text-muted';
                stat.textContent = overwrite
                    ? 'No songs in this songbook to update.'
                    : 'No untagged songs left — tick the overwrite box to update tagged ones too.';
                return;
            }

            /* Build the confirm message. Show distinct old tags when
               we're about to overwrite, since that's the destructive
               case the curator most needs to eyeball. */
            const lines = [
                'Apply Language="' + language + '" to ' + total + ' song'
                    + (total === 1 ? '' : 's') + ' in ' + songbookName + ' (' + songbookAbbr + ')?',
                ''
            ];
            if (willTouchUntagged > 0) {
                lines.push('• ' + willTouchUntagged + ' untagged song'
                    + (willTouchUntagged === 1 ? '' : 's') + ' will be set to "' + language + '"');
            }
            if (overwrite && willTouchTagged > 0) {
                const old = (countData.distinct_old_tags || []).join(', ');
                lines.push('• ' + willTouchTagged + ' already-tagged song'
                    + (willTouchTagged === 1 ? '' : 's') + ' will be overwritten'
                    + (old ? ' (current tags: ' + old + ')' : ''));
            }
            lines.push('', 'Titles will be adjusted to match the language. You can undo that under Data cleanup.');
            if (!(await window.iHymnsConfirm.confirm({ body: lines.join('\n'), confirmLabel: 'Apply', danger: false }))) { return; }

            /* Execute. */
            stat.className = 'ms-2 small text-muted';
            stat.textContent = 'Updating…';
            btn.disabled = true;
            try {
                const fd = new FormData();
                fd.append('csrf_token', csrf);
                fd.append('songbook_id', songbookId);
                fd.append('language', language);
                if (overwrite) fd.append('overwrite', '1');
                const r = await fetch('/manage/songbooks?action=apply_song_language', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: fd,
                });
                const j = await r.json().catch(() => ({}));
                if (!r.ok || j.error) {
                    stat.className = 'ms-2 small text-danger';
                    stat.textContent = 'Update failed: ' + (j.error || 'HTTP ' + r.status);
                } else {
                    stat.className = 'ms-2 small text-success';
                    stat.textContent = 'Updated ' + j.affected + ' song'
                        + (j.affected === 1 ? '' : 's') + '. ' + j.titlesAdjusted + ' title'
                        + (j.titlesAdjusted === 1 ? '' : 's') + ' adjusted, ' + j.titlesToCheck + ' to check.';
                }
            } catch (err) {
                stat.className = 'ms-2 small text-danger';
                stat.textContent = 'Network error: ' + (err.message || 'unknown');
            } finally {
                btn.disabled = false;
            }
        });
    })();
    </script>

    <!-- Colour picker boot (#715). Wires the native swatch ↔ hex
         text two-way binding for every .colour-picker on the page —
         currently the create form's Colour field + the edit modal's
         Colour field. Both render via the shared
         manage/includes/partials/colour-picker.php. -->
    <script type="module">
        import { bootColourPickers } from '/js/modules/colour-picker.js?v=<?= filemtime(dirname(__DIR__) . '/js/modules/colour-picker.js') ?>';
        bootColourPickers();
    </script>

    <!-- Drag-and-drop reorder + Sort by Name/Abbr presets (#674).
         Vanilla HTML5 Drag-and-Drop on the songbook list table; no
         third-party library. Touch users can still type a number into
         each row's Order input + hit Save (the existing path) — a
         touch-driven reorder UX would need significantly more code
         and isn't blocking. The four sort-preset buttons renumber
         in 10-spaced steps without saving so the curator can review
         and back out. -->
    <style>
        .songbook-drag-handle {
            cursor: grab;
            color: var(--text-muted);
            font-size: 1.05rem;
            /* Vendor-prefixed user-select to suppress text selection
               on Safari/iOS during a drag — same 4-line convention
               used elsewhere (see admin.css drag-handle, #668). */
            -webkit-user-select: none;
            -moz-user-select: none;
            -ms-user-select: none;
            user-select: none;
        }
        .songbook-drag-handle:hover { color: var(--accent-solid); }
        .songbook-row.dragging { opacity: 0.4; }
        .songbook-row.drop-above td { box-shadow: 0 -2px 0 var(--accent-solid) inset; }
        .songbook-row.drop-below td { box-shadow: 0  2px 0 var(--accent-solid) inset; }
    </style>
    <script>
    (function () {
        const tbody = document.querySelector('#songbook-list-table tbody');
        if (!tbody) return;

        /* Live snapshot of the current row order. Recomputed on every
           DOM read because drag-drop reshuffles in place. */
        const rows = () => Array.from(tbody.querySelectorAll('tr.songbook-row'));

        /* Renumber the DisplayOrder <input>s in 10-spaced steps based
           on the current visual row order. The "Save display order"
           submit button picks them up via display_order[<id>]. */
        const renumber = () => {
            rows().forEach((tr, i) => {
                const input = tr.querySelector('input[name^="display_order"]');
                if (input) input.value = (i + 1) * 10;
            });
        };

        /* ----- Sort presets ----- */
        /* Strip a leading "The "/"A "/"An " (case-insensitive, with
           trailing whitespace) so "The Church Hymnal" sorts among the
           C's. Same convention as libraries / WikiData / iTunes.
           Other-language articles (Spanish "El", French "Le/La", …)
           are out of scope for v1; flag in the issue comment if a
           curator hits the limit (#674). */
        const stripArticle = (s) =>
            (s || '').replace(/^\s*(the|an|a)\s+/i, '').toLowerCase();

        /* "Miscellaneous" (abbreviation: Misc) is a catch-all for
           orphan / outside-canon songs. It must always sit at the
           bottom of every name- or abbr-sort regardless of direction
           — otherwise it ends up among the M's (asc) or at the very
           top (desc) and confuses curators. (#717) */
        const isMiscRow = (tr) =>
            (tr.dataset.sortAbbr || '').toLowerCase() === 'misc';

        const sortByKey = (keyFn, dir) => {
            const sorted = rows().sort((a, b) => {
                /* Misc-pinned-bottom rule: any Misc row always sorts
                   AFTER any non-Misc row. Two Misc rows fall back to
                   the regular key compare (rare in practice — there's
                   normally only one Misc songbook). */
                const aMisc = isMiscRow(a);
                const bMisc = isMiscRow(b);
                if (aMisc && !bMisc) return 1;
                if (!aMisc && bMisc) return -1;
                const cmp = keyFn(a).localeCompare(keyFn(b));
                return dir === 'asc' ? cmp : -cmp;
            });
            sorted.forEach(tr => tbody.appendChild(tr));
            renumber();
        };
        document.querySelectorAll('[data-sort-preset]').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                const [field, dir] = btn.dataset.sortPreset.split(':');
                const keyFn = field === 'name'
                    ? (tr) => stripArticle(tr.dataset.sortName)
                    : (tr) => (tr.dataset.sortAbbr || '').toLowerCase();
                sortByKey(keyFn, dir);
            });
        });

        /* ----- Drag and drop -----
           HTML5 D&D: source row gets draggable=true while the user is
           pressing the handle, source emits dragstart, every other
           row's dragover decides whether to insert above or below
           the cursor based on the row's vertical midpoint. Visual
           feedback via .drop-above / .drop-below pseudo-classes that
           paint a 2px accent bar on the relevant edge. */
        let draggedRow = null;
        const clearDropMarkers = () => {
            rows().forEach(tr => tr.classList.remove('drop-above', 'drop-below'));
        };

        rows().forEach(tr => {
            const handle = tr.querySelector('.songbook-drag-handle');
            if (!handle) return;

            /* Only enable draggable while the user is pressing the
               handle so clicking elsewhere on the row (e.g. into the
               Order input) doesn't kick off an accidental drag. */
            handle.addEventListener('mousedown', () => { tr.draggable = true; });
            tr.addEventListener('mouseup',   () => { tr.draggable = false; });

            tr.addEventListener('dragstart', (e) => {
                draggedRow = tr;
                tr.classList.add('dragging');
                e.dataTransfer.effectAllowed = 'move';
                /* Set a payload so Firefox actually fires drag events. */
                e.dataTransfer.setData('text/plain', tr.dataset.rowId || '');
            });

            tr.addEventListener('dragover', (e) => {
                if (!draggedRow || draggedRow === tr) return;
                e.preventDefault();
                e.dataTransfer.dropEffect = 'move';
                const rect = tr.getBoundingClientRect();
                const above = e.clientY < (rect.top + rect.height / 2);
                clearDropMarkers();
                tr.classList.add(above ? 'drop-above' : 'drop-below');
            });

            tr.addEventListener('drop', (e) => {
                if (!draggedRow || draggedRow === tr) return;
                e.preventDefault();
                const rect = tr.getBoundingClientRect();
                const above = e.clientY < (rect.top + rect.height / 2);
                if (above)  tr.parentNode.insertBefore(draggedRow, tr);
                else        tr.parentNode.insertBefore(draggedRow, tr.nextSibling);
            });

            tr.addEventListener('dragend', () => {
                if (draggedRow) draggedRow.classList.remove('dragging');
                draggedRow = null;
                tr.draggable = false;
                clearDropMarkers();
                renumber();
            });
        });
    })();
    </script>

    <!-- Affiliation typeahead (#670).
         A single <datalist> shared by every input.js-affiliation-input on
         the page (the create form's affiliation field + the edit modal's
         affiliation field). Each `input` event runs the same debounced
         fetch against /manage/songbooks?action=affiliation_search and
         rebuilds the datalist <option>s. The browser handles the dropdown
         UI natively, so there's no third-party autocomplete library and
         the user can still type a brand-new value if no match exists —
         it lands in Affiliation on save and the server-side handler
         self-registers it in tblSongbookAffiliations for next time. -->
    <datalist id="affiliations-datalist"></datalist>
    <script>
    (function () {
        const inputs   = document.querySelectorAll('.js-affiliation-input');
        const datalist = document.getElementById('affiliations-datalist');
        if (!inputs.length || !datalist) return;

        let debounceTimer = null;
        let inflight      = null;
        const lookup = (query) => {
            if (inflight) inflight.abort();
            const ac = new AbortController();
            inflight = ac;
            const url = '/manage/songbooks?action=affiliation_search&q=' +
                        encodeURIComponent(query) + '&limit=20';
            fetch(url, { credentials: 'same-origin', signal: ac.signal })
                .then(r => r.ok ? r.json() : { suggestions: [] })
                .then(data => {
                    const list = Array.isArray(data.suggestions) ? data.suggestions : [];
                    /* Rebuild the datalist with one <option> per match.
                       The `value` is what the input gets when picked;
                       the `label` carries the usage count so curators
                       can see how often each affiliation is in play. */
                    datalist.innerHTML = list.map(s => {
                        const v = (s.name || '').replace(/"/g, '&quot;');
                        const c = (typeof s.songbookCount === 'number') ? s.songbookCount : 0;
                        const tag = c > 0 ? ' (' + c + ' songbook' + (c === 1 ? '' : 's') + ')' : '';
                        return '<option value="' + v + '" label="' + v + tag + '"></option>';
                    }).join('');
                })
                .catch(err => {
                    if (err.name !== 'AbortError') {
                        /* Silent — the typeahead is a nicety, not critical
                           path. Server-side errors are already in error_log
                           via affiliation_search. */
                    }
                });
        };

        inputs.forEach(input => {
            input.addEventListener('input', () => {
                const q = input.value.trim();
                /* Clear datalist when the input is empty so the dropdown
                   doesn't show stale matches from a prior word. */
                if (q === '') {
                    datalist.innerHTML = '';
                    return;
                }
                clearTimeout(debounceTimer);
                /* 200 ms is the same debounce the editor's tag-search and
                   credit-search use — feels instant but coalesces typing
                   bursts into a single request. */
                debounceTimer = setTimeout(() => lookup(q), 200);
            });
            /* Also trigger on focus when there's already a value (e.g.
               opening the edit modal on a row that has an affiliation
               populated) so the dropdown shows immediately on click. */
            input.addEventListener('focus', () => {
                if (input.value.trim() !== '') lookup(input.value.trim());
            });
        });
    })();
    </script>

    <!-- Parent-songbook typeahead (#782 phase B / parent-typeahead).
         Same shape as the affiliation typeahead above: <datalist>
         driven by a debounced fetch against
         /manage/songbooks?action=parent_search. The picker carries
         two pieces of state — the visible "ABBR — Name" string in
         #edit-parent-search and the hidden numeric id in
         #edit-parent-id. When the curator picks an option from the
         datalist (or types a value matching one), the input event
         hands the option's data-id back into the hidden field; if
         they then keep typing the parent_id resets to '' so a
         half-typed name can't masquerade as a saved selection.
         The Clear button wipes both fields + the relationship enum. -->
    <script>
    (function () {
        const txt = document.getElementById('edit-parent-search');
        const hid = document.getElementById('edit-parent-id');
        const rel = document.getElementById('edit-parent-relationship');
        const clr = document.getElementById('edit-parent-clear');
        const dl  = document.getElementById('edit-parent-datalist');
        if (!txt || !hid || !dl) return;

        /* Map of the most recent suggestion list by visible label.
           When the user picks an option, the input event fires with
           input.value === one of these labels — we look up the id
           in this map and write it into the hidden field. */
        let labelToId = new Map();
        let inflight  = null;
        let debounce  = null;

        const lookup = (query) => {
            if (inflight) inflight.abort();
            const ac = new AbortController();
            inflight = ac;
            const excludeId = document.getElementById('editModal')?.dataset?.editId || '';
            const url = '/manage/songbooks?action=parent_search'
                      + '&q=' + encodeURIComponent(query)
                      + '&exclude_id=' + encodeURIComponent(excludeId)
                      + '&limit=20';
            fetch(url, { credentials: 'same-origin', signal: ac.signal })
                .then(r => r.ok ? r.json() : { suggestions: [] })
                .then(data => {
                    const list = Array.isArray(data.suggestions) ? data.suggestions : [];
                    labelToId = new Map();
                    /* Format suggestions as "Full Name (ABBR)" — same shape used
                       elsewhere on the site for songbook references. (was the
                       reverse "ABBR — Full Name" which the user reported as
                       inconsistent with the rest of the UI.) */
                    dl.innerHTML = list.map(s => {
                        const a   = (s.abbreviation || '').replace(/"/g, '&quot;');
                        const n   = (s.name         || '').replace(/"/g, '&quot;');
                        const cc  = (typeof s.childCount === 'number') ? s.childCount : 0;
                        const lbl = n ? (a ? (n + ' (' + a + ')') : n) : a;
                        labelToId.set(lbl, String(s.id));
                        const tail = cc > 0 ? ' — ' + cc + ' child' + (cc === 1 ? '' : 'ren') : '';
                        return '<option value="' + lbl + '" label="' + lbl + tail + '"></option>';
                    }).join('');
                })
                .catch(err => { if (err.name !== 'AbortError') { /* silent */ } });
        };

        txt.addEventListener('input', () => {
            const v = txt.value.trim();
            /* Picked-from-datalist sync: an exact label match means the
               curator selected one of the suggestions, so commit its id
               to the hidden field. Anything else clears the id so we
               never save a parent_songbook_id that doesn't match what's
               visible to the curator. */
            const id = labelToId.get(v);
            hid.value = id || '';
            if (v === '') {
                dl.innerHTML = '';
                return;
            }
            clearTimeout(debounce);
            debounce = setTimeout(() => lookup(v), 200);
        });
        txt.addEventListener('focus', () => {
            /* Always run an empty-query lookup on focus — surfaces the
               top-N most-used parents as soon as the picker opens, even
               before the curator types anything. */
            lookup(txt.value.trim());
        });

        if (clr) {
            clr.addEventListener('click', () => {
                txt.value = '';
                hid.value = '';
                if (rel) rel.value = '';
                dl.innerHTML = '';
                txt.focus();
            });
        }
    })();
    </script>

    <!-- Compilers picker (#831). Reuses the parent-typeahead's pattern
         (debounced fetch → datalist) but instead of a single binding
         it appends one row per pick to #edit-compilers-rows. Each row
         carries hidden compiler_person_ids[] / compiler_notes[] inputs
         plus a per-row note input + remove button. SortOrder is
         derived from DOM index on save (the POST handler treats array
         index as the order). -->
    <script>
    (function () {
        const addInput = document.getElementById('edit-compiler-add-search');
        const addBtn   = document.getElementById('edit-compiler-add-btn');
        const dl       = document.getElementById('edit-compiler-datalist');
        const rowsEl   = document.getElementById('edit-compilers-rows');
        if (!addInput || !rowsEl) return;  /* schema not live → block absent */

        /* Live-fetch suggestions as the curator types. Map of
           visible label → person id captured per fetch so the
           "Add" button can resolve the typed value. */
        let labelToId = new Map();
        let inflight  = null;
        let debounce  = null;

        const lookup = (query) => {
            if (inflight) inflight.abort();
            const ac = new AbortController();
            inflight = ac;
            const url = '/manage/songbooks?action=compiler_search'
                      + '&q=' + encodeURIComponent(query)
                      + '&limit=20';
            fetch(url, { credentials: 'same-origin', signal: ac.signal })
                .then(r => r.ok ? r.json() : { suggestions: [] })
                .then(data => {
                    const list = Array.isArray(data.suggestions) ? data.suggestions : [];
                    labelToId = new Map();
                    dl.innerHTML = list.map(s => {
                        const n = (s.name || '').replace(/"/g, '&quot;');
                        labelToId.set(n, { id: s.id, slug: s.slug || '' });
                        return '<option value="' + n + '"></option>';
                    }).join('');
                })
                .catch(err => { if (err.name !== 'AbortError') { /* silent */ } });
        };

        addInput.addEventListener('input', () => {
            const v = addInput.value.trim();
            if (v === '') { dl.innerHTML = ''; return; }
            clearTimeout(debounce);
            debounce = setTimeout(() => lookup(v), 200);
        });
        addInput.addEventListener('focus', () => lookup(addInput.value.trim()));

        /* Add button — commits the currently-typed name (must be an
           exact match against one of the fetched suggestions; we never
           save a free-text id-less compiler since the FK requires a
           real tblMusicians row). */
        const commitAdd = () => {
            const v = addInput.value.trim();
            if (v === '') return;
            const hit = labelToId.get(v);
            if (!hit) {
                /* Soft warn — don't trap the curator. They can either
                   pick from the dropdown or visit Manage People to
                   register the name first. */
                addInput.classList.add('is-invalid');
                setTimeout(() => addInput.classList.remove('is-invalid'), 1500);
                return;
            }
            /* Skip if already added — UNIQUE (SongbookId, MusicianId)
               on the table would catch it but we may as well be friendly. */
            const existing = rowsEl.querySelector('input[name="compiler_person_ids[]"][value="' + Number(hit.id) + '"]');
            if (existing) {
                addInput.value = '';
                return;
            }
            rowsEl.appendChild(window._iHymnsBuildCompilerRow({
                personId:   hit.id,
                personName: v,
                personSlug: hit.slug,
                note:       '',
            }));
            addInput.value = '';
            dl.innerHTML = '';
        };
        if (addBtn) addBtn.addEventListener('click', commitAdd);
        /* Enter inside the input also commits (matches the shape of the
           tag chip-list in the Song Editor). Suppress the form submit
           that Enter would otherwise trigger on a modal form. */
        addInput.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                commitAdd();
            }
        });

        /* Row builder — exposed on window so openEditModal() above can
           use it too without re-defining the markup. Kept inside this
           IIFE's closure-free namespace by attaching to window. */
        window._iHymnsBuildCompilerRow = function (data) {
            const card = document.createElement('div');
            card.className = 'card bg-body-tertiary border-secondary';
            const pid = Number(data.personId) || 0;
            const nm  = String(data.personName || '');
            const sl  = String(data.personSlug || '');
            const nt  = String(data.note || '');
            const personLink = sl
                ? '<a href="/musician/' + encodeURIComponent(sl) + '" target="_blank" rel="noopener" class="text-info text-decoration-none">'
                  + escapeHtml(nm) + ' <i class="bi bi-box-arrow-up-right small" aria-hidden="true"></i></a>'
                : escapeHtml(nm);
            card.innerHTML =
                '<div class="card-body py-2">' +
                  '<div class="d-flex align-items-center gap-2">' +
                    '<i class="bi bi-grip-vertical text-muted" aria-hidden="true"></i>' +
                    '<div class="flex-grow-1">' +
                      '<div class="small fw-semibold">' + personLink + '</div>' +
                      '<input type="hidden" name="compiler_person_ids[]" value="' + pid + '">' +
                      '<input type="text" class="form-control form-control-sm mt-1" ' +
                              'name="compiler_notes[]" placeholder="Optional note (e.g. \'5th edition\')" ' +
                              'maxlength="255" value="' + escapeHtml(nt) + '">' +
                    '</div>' +
                    '<button type="button" class="btn btn-sm btn-outline-danger" ' +
                            'data-action="remove-compiler" title="Remove this compiler">' +
                      '<i aria-hidden="true" class="bi bi-x-lg"></i>' +
                    '</button>' +
                  '</div>' +
                '</div>';
            card.querySelector('[data-action=remove-compiler]')
                .addEventListener('click', () => card.remove());
            return card;
        };

        /* Tiny shared escapeHtml — local copy to avoid pulling in a
           module dependency for this one inline script. */
        function escapeHtml(s) {
            return String(s)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }
    })();
    </script>

    <!-- Publishers registry picker (#93). Multi-row picker: each row pairs a
         tblPublishers entry with a Role and an optional note. Hidden inputs
         publisher_ids[] / publisher_roles[] / publisher_notes[] in parallel
         arrays; DOM order ⇒ SortOrder on save; the first row is the primary
         and re-syncs the free-text Publisher field on save. -->
    <script>
    (function () {
        const addInput = document.getElementById('edit-publisher-add-search');
        const addBtn   = document.getElementById('edit-publisher-add-btn');
        const dl       = document.getElementById('edit-publisher-add-datalist');
        const rowsEl   = document.getElementById('edit-publishers-rows');
        if (!addInput || !rowsEl) return;  /* schema not live → block absent */

        const PUB_ROLES = <?= json_encode(IHYMNS_PUBLISHER_ROLES, JSON_UNESCAPED_UNICODE) ?>;

        let labelToId = new Map();
        let inflight  = null;
        let debounce  = null;

        const lookup = (query) => {
            if (inflight) inflight.abort();
            const ac = new AbortController();
            inflight = ac;
            const url = '/manage/songbooks?action=publisher_search&q=' + encodeURIComponent(query) + '&limit=20';
            fetch(url, { credentials: 'same-origin', signal: ac.signal })
                .then(r => r.ok ? r.json() : { suggestions: [] })
                .then(data => {
                    const list = Array.isArray(data.suggestions) ? data.suggestions : [];
                    labelToId = new Map();
                    dl.innerHTML = list.map(s => {
                        const n = (s.name || '').replace(/"/g, '&quot;');
                        labelToId.set(s.name, { id: s.id, slug: s.slug || '' });
                        return '<option value="' + n + '"></option>';
                    }).join('');
                })
                .catch(err => { if (err.name !== 'AbortError') { /* silent */ } });
        };

        addInput.addEventListener('input', () => {
            const v = addInput.value.trim();
            if (v === '') { dl.innerHTML = ''; return; }
            clearTimeout(debounce);
            debounce = setTimeout(() => lookup(v), 200);
        });
        addInput.addEventListener('focus', () => lookup(addInput.value.trim()));

        const commitAdd = () => {
            const v = addInput.value.trim();
            if (v === '') return;
            const hit = labelToId.get(v);
            if (!hit) {
                /* Soft warn — a publisher must exist in the registry (the FK
                   needs a real tblPublishers row). Curator picks from the
                   dropdown or registers it first on /manage/publishers. */
                addInput.classList.add('is-invalid');
                setTimeout(() => addInput.classList.remove('is-invalid'), 1500);
                return;
            }
            /* Skip only if the SAME publisher is already present — the table
               allows one publisher in several roles, but a plain re-add of the
               same name in the default role is almost always a mistake. */
            const existing = rowsEl.querySelector('input[name="publisher_ids[]"][value="' + Number(hit.id) + '"]');
            if (existing) { addInput.value = ''; return; }
            rowsEl.appendChild(window._iHymnsBuildPublisherRow({
                publisherId: hit.id, publisherName: v, publisherSlug: hit.slug, role: 'publisher', note: '',
            }));
            addInput.value = '';
            dl.innerHTML = '';
        };
        if (addBtn) addBtn.addEventListener('click', commitAdd);
        addInput.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') { e.preventDefault(); commitAdd(); }
        });

        window._iHymnsBuildPublisherRow = function (data) {
            const card = document.createElement('div');
            card.className = 'card bg-body-tertiary border-secondary';
            const pid  = Number(data.publisherId) || 0;
            const nm   = String(data.publisherName || '');
            const sl   = String(data.publisherSlug || '');
            const nt   = String(data.note || '');
            const role = String(data.role || 'publisher');
            const pubLink = sl
                ? '<a href="/publisher/' + encodeURIComponent(sl) + '" target="_blank" rel="noopener" class="text-info text-decoration-none">'
                  + escapeHtmlPub(nm) + ' <i class="bi bi-box-arrow-up-right small" aria-hidden="true"></i></a>'
                : escapeHtmlPub(nm);
            let roleOpts = '';
            Object.keys(PUB_ROLES).forEach(k => {
                roleOpts += '<option value="' + k + '"' + (k === role ? ' selected' : '') + '>' + escapeHtmlPub(PUB_ROLES[k]) + '</option>';
            });
            card.innerHTML =
                '<div class="card-body py-2">' +
                  '<div class="d-flex align-items-center gap-2">' +
                    '<i class="bi bi-grip-vertical text-muted" aria-hidden="true"></i>' +
                    '<div class="flex-grow-1">' +
                      '<div class="small fw-semibold">' + pubLink + '</div>' +
                      '<input type="hidden" name="publisher_ids[]" value="' + pid + '">' +
                      '<div class="row g-1 mt-1">' +
                        '<div class="col-5">' +
                          '<select class="form-select form-select-sm" name="publisher_roles[]">' + roleOpts + '</select>' +
                        '</div>' +
                        '<div class="col-7">' +
                          '<input type="text" class="form-control form-control-sm" name="publisher_notes[]" ' +
                                  'placeholder="Optional note" maxlength="255" value="' + escapeHtmlPub(nt) + '">' +
                        '</div>' +
                      '</div>' +
                    '</div>' +
                    '<button type="button" class="btn btn-sm btn-outline-danger" ' +
                            'data-action="remove-publisher" title="Remove this publisher">' +
                      '<i aria-hidden="true" class="bi bi-x-lg"></i>' +
                    '</button>' +
                  '</div>' +
                '</div>';
            card.querySelector('[data-action=remove-publisher]').addEventListener('click', () => card.remove());
            return card;
        };

        function escapeHtmlPub(s) {
            return String(s)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }
    })();
    </script>

    <!-- Alternative-names chip-list editor (#832). Pure-text picker —
         no FK, no typeahead — just type-and-Enter to add. Each row
         carries hidden alt_name_titles[] / alt_name_notes[] inputs,
         a Note input, and a remove button. -->
    <script>
    (function () {
        const addInput = document.getElementById('edit-alt-name-add-input');
        const addBtn   = document.getElementById('edit-alt-name-add-btn');
        const rowsEl   = document.getElementById('edit-alt-names-rows');
        if (!addInput || !rowsEl) return;  /* schema not live → block absent */

        const commitAdd = () => {
            const v = addInput.value.trim();
            if (v === '') return;
            /* Skip if already added (case-insensitive). UNIQUE
               (SongbookId, Title) on the table would catch it but a
               soft client-side guard is friendlier. */
            const existing = Array.from(rowsEl.querySelectorAll('input[name="alt_name_titles[]"]'))
                .map(i => (i.value || '').toLowerCase());
            if (existing.includes(v.toLowerCase())) {
                addInput.classList.add('is-invalid');
                setTimeout(() => addInput.classList.remove('is-invalid'), 1500);
                return;
            }
            rowsEl.appendChild(window._iHymnsBuildAltNameRow({
                title: v,
                note:  '',
            }));
            addInput.value = '';
        };
        if (addBtn) addBtn.addEventListener('click', commitAdd);
        addInput.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                commitAdd();
            }
        });

        /* Shared row-builder, also used by openEditModal() above to
           rebuild the list on modal-open. */
        window._iHymnsBuildAltNameRow = function (data) {
            const card = document.createElement('div');
            card.className = 'card bg-body-tertiary border-secondary';
            const t  = String(data.title || '');
            const nt = String(data.note  || '');
            card.innerHTML =
                '<div class="card-body py-2">' +
                  '<div class="d-flex align-items-center gap-2">' +
                    '<i class="bi bi-grip-vertical text-muted" aria-hidden="true"></i>' +
                    '<div class="flex-grow-1">' +
                      '<input type="text" class="form-control form-control-sm fw-semibold" ' +
                              'name="alt_name_titles[]" maxlength="255" required value="' + escapeHtml(t) + '">' +
                      '<input type="text" class="form-control form-control-sm mt-1" ' +
                              'name="alt_name_notes[]" placeholder="Optional note (e.g. \'older spelling\')" ' +
                              'maxlength="255" value="' + escapeHtml(nt) + '">' +
                    '</div>' +
                    '<button type="button" class="btn btn-sm btn-outline-danger" ' +
                            'data-action="remove-alt-name" title="Remove this alt name">' +
                      '<i aria-hidden="true" class="bi bi-x-lg"></i>' +
                    '</button>' +
                  '</div>' +
                '</div>';
            card.querySelector('[data-action=remove-alt-name]')
                .addEventListener('click', () => card.remove());
            return card;
        };

        function escapeHtml(s) {
            return String(s)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }
    })();
    </script>

    <!-- External-links card-list editor (#833) — now driven entirely by
         /js/modules/external-links-editor.js. The shared module builds
         the dropdown, wires Add/Remove, and attaches auto-detect to
         every row. The previous ~120 lines of inline row-builder code
         are now in the shared module. -->
    <script>
    (function () {
        const addBtn = document.getElementById('edit-ext-link-add-btn');
        const rowsEl = document.getElementById('edit-ext-links-rows');
        if (!addBtn || !rowsEl) return;  /* schema not live → block absent */
        if (!window.iHymnsExtLinksEditor) return;
        window._iHymnsSongbookExtLinksEditor = window.iHymnsExtLinksEditor.mount({
            rowsEl: rowsEl,
            addBtnEl: addBtn,
            notePlaceholder: "Optional note (e.g. '1900 first edition')",
        });
    })();
    </script>

    <!-- Songbook bundle-export wiring (#883 follow-up). Each
         .songbook-export-btn carries data-songbook-abbrev /
         data-songbook-name; on click we fetch the songbook's songs and
         trigger a download using the shared filename helper so the
         convention stays consistent with the editor's per-song /
         bulk-export flows.

         ELI5: clicking the button asks the server for every song in this
         songbook and saves them as one JSON file.

         WHY THE PUBLIC ENDPOINT, NOT THE EDITOR'S (#1629): this button
         lives on the admin Songbooks page, not the editor, and the v1
         editor api.php it used to call is being retired (the v2 editor
         cutover, #1601). The public /api?action=songbook_export
         (api.php:~1079) is DB-direct, scoped to one songbook (never the
         whole corpus — CLAUDE.md #17) and returns the SAME { songs,
         songbook } shape the editor's endpoint did, so this is a pure
         repoint with no shape adaptation.

         WHICH SONGS COME OUT (#2439): the public endpoint asks the one
         export check (includes/export_scope.php). Admins and global admins
         are exempt from the export rule and from the special rules, so
         their words come whole. Two things can still leave a song out for
         them: the public-domain viewing rule where it restricts the request,
         and a failed check. With content locking on, the lists of attached
         files still follow what the admin's own account may see. Whatever is
         left out is in `leftOut`, shown by export-left-out.js below. -->
    <script type="module">
    import {
        songbookExportFilename,
    } from '/js/modules/export-filename.js';
    import { showLeftOut, leftOutCount } from '/js/modules/export-left-out.js';

    document.querySelectorAll('.songbook-export-btn').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const abbr = btn.dataset.songbookAbbrev || '';
            const name = btn.dataset.songbookName  || abbr;
            if (!abbr) return;

            const original = btn.innerHTML;
            btn.disabled  = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>';

            try {
                /* DB-direct per-songbook export (WS-J #1020): the server
                   returns only this songbook's songs (+ its record), so we
                   no longer download and filter the whole corpus. Repointed
                   from the retiring editor endpoint to the public one
                   (#1629) — see the gating caveat in the comment above. */
                const res = await fetch(
                    '/api?action=songbook_export&abbr=' + encodeURIComponent(abbr),
                    { credentials: 'same-origin' },
                );
                if (!res.ok) throw new Error('HTTP ' + res.status);
                const data = await res.json();

                const songs = data.songs || [];
                /* #2439 — show what was left out before saving; if that was
                   every song, stop there (the pop-up has said why). */
                if (leftOutCount(data.leftOut)
                    && !(await showLeftOut(data.leftOut, { total: songs.length + leftOutCount(data.leftOut), kept: songs.length }))) {
                    return;
                }
                if (songs.length === 0) {
                    window.iHymnsToast.show('No songs reference "' + abbr + '" — nothing to export.', 'warning');
                    return;
                }

                /* The server returns the songbook record so the bundle's
                   filename uses the canonical display name (accents, casing)
                   rather than the row's DOM copy. */
                const sb = data.songbook || { id: abbr, name: name };

                const filename = songbookExportFilename(sb) + '.json';
                const blob     = new Blob(
                    [JSON.stringify({ songs: songs }, null, 2)],
                    { type: 'application/json' }
                );
                const url = URL.createObjectURL(blob);
                const a   = document.createElement('a');
                a.href     = url;
                a.download = filename;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                URL.revokeObjectURL(url);
            } catch (err) {
                console.warn('[songbook export]', err);
                window.iHymnsToast.show('Songbook export failed: ' + (err && err.message ? err.message : err), 'error');
            } finally {
                btn.disabled  = false;
                btn.innerHTML = original;
            }
        });
    });
    </script>

    <!-- Live location autocomplete on the Publication city field (both
         create form + edit modal). Wires through /manage/places-api.php
         to Photon + Nominatim and upserts into tblPlaces. -->
    <script src="/js/modules/place-search.js?v=<?= filemtime(dirname(__DIR__) . '/js/modules/place-search.js') ?>"></script>
    <script>
        (function () {
            if (!window.iHymnsPlaceSearch) return;
            const pairs = [
                ['create-publication-city', 'create-publication-city-id'],
                ['edit-publication-city',   'edit-publication-city-id'],
            ];
            pairs.forEach(([inputId, hiddenId]) => {
                const visible = document.getElementById(inputId);
                const hidden  = document.getElementById(hiddenId);
                if (visible && hidden) {
                    window.iHymnsPlaceSearch.attach(visible, { hiddenIdInput: hidden });
                }
            });
        })();
    </script>

    <!-- #1865 (rule #37/#43) — Publisher picker, CREATE form only. Mirrors
         the Works Tune Name / Copyright Holder pickers (#1864): pickMode:
         'value' makes NO network call on pick — it just fills the input +
         the sibling hidden publisher_id, and free-typing over a pick clears
         that hidden id again (place-search.js's own contract). Persistence
         is the form POST itself, which the 'create' handler resolves through
         publisherResolvePickedOrCreate() (rule #37 — a verified pick wins
         over a name-only resolve, since tblPublishers has no uq_Name). The
         Edit modal's richer multi-publisher picker (with roles) is the
         structured-link surface there and is unchanged by this block. -->
    <script>
    (function () {
        if (!window.iHymnsPlaceSearch) return;
        const input  = document.getElementById('create-publisher');
        const hidden = document.getElementById('create-publisher-id');
        if (input && hidden) {
            window.iHymnsPlaceSearch.attach(input, {
                hiddenIdInput: hidden,
                minChars: 2,
                pickMode: 'value',
                noun: { singular: 'publisher', plural: 'publishers' },
                /* This page's own ?action=publisher_search, which delegates
                   to the shared publisherSearchRows() core (rule #22). */
                searchUrl: (q) => '/manage/songbooks?action=publisher_search&q=' + encodeURIComponent(q) + '&limit=10',
                parseResults: (d) => (d.suggestions || []).map((s) => ({
                    id: s.id,
                    display_name: s.name,
                    hint: s.kind || '',
                })),
            });
        }
    })();
    </script>

    <!-- #93 — registry-backed datalist typeahead on the free-text Publisher
         field (Edit modal only — #1865 moved the create form's instance to
         the iHymnsPlaceSearch picker above). Debounced fetch of
         ?action=publisher_search fills the field's own datalist.
         Pre-migration returns [] so the field stays a plain text box. -->
    <script>
    (function () {
        document.querySelectorAll('input.js-publisher-search').forEach(function (input) {
            const dl = document.getElementById(input.getAttribute('list'));
            if (!dl) return;
            let debounce = null;
            let inflight = null;
            function lookup(q) {
                if (inflight) inflight.abort();
                const ac = new AbortController();
                inflight = ac;
                fetch('/manage/songbooks?action=publisher_search&q=' + encodeURIComponent(q) + '&limit=20',
                      { credentials: 'same-origin', signal: ac.signal })
                    .then(function (r) { return r.ok ? r.json() : { suggestions: [] }; })
                    .then(function (data) {
                        const list = Array.isArray(data.suggestions) ? data.suggestions : [];
                        dl.innerHTML = list.map(function (s) {
                            return '<option value="' + (s.name || '').replace(/"/g, '&quot;') + '"></option>';
                        }).join('');
                    })
                    .catch(function (err) { if (err.name !== 'AbortError') { /* silent */ } });
            }
            input.addEventListener('input', function () {
                const q = input.value.trim();
                if (q === '') { dl.innerHTML = ''; return; }
                clearTimeout(debounce);
                debounce = setTimeout(function () { lookup(q); }, 200);
            });
            input.addEventListener('focus', function () { lookup(input.value.trim()); });
        });
    })();
    </script>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
