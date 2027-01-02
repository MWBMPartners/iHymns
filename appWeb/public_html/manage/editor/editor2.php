<?php

declare(strict_types=1);

/**
 * iHymns — Song Editor v2 (#1200, Phase 5)
 *
 * The current editor: a song-list sidebar (api2.php load_index) + a tabbed
 * editor that loads songs on click WITHOUT a full page reload — each switch
 * tears down the current tab instances, re-hydrates the reactive store from
 * load_song, and remounts the tabs for the new song. New / Delete / Import /
 * Paste & Reflow / Export live in the toolbar. Every edit still saves instantly,
 * atomically + granularly through the clean v2 API (api2.php).
 *
 * Open: /manage/editor/editor2.php   (optionally ?song=<SongId> to deep-link)
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';

adminRequireSignedIn();
$u = getCurrentUser();
if (!$u || !hasRole((string)($u['role'] ?? ''), 'editor')) {
    adminDenyRole('editor');
}

/* CSRF token api2.php validates (X-CSRF-Token header), emitted as a <meta> for
   the v2 api-client. */
$csrf   = csrfToken();

/* `?song=` — and `?open=` as an alias (#1680).
   v1 keeps that alias deliberately (editor.js:6234): /manage/revisions linked
   with `?open=` for its whole life while the editor read only `?song=`, so
   "Open in editor" silently did nothing (#1623). The alias exists so a
   bookmarked or pasted link from that era still works instead of failing the
   same invisible way — which means v2 needs it too, or the flip re-breaks
   exactly the links the alias was created to rescue. */
$songId = preg_replace('/[^A-Za-z0-9\-]/', '', (string)($_GET['song'] ?? $_GET['open'] ?? ''));
/* #1783 — ?duplicate=<sourceId>: cold-load entry to duplicate a song (a handled
   param; no in-tree emitter beyond the editor's own button yet — safe under
   rule #33, the reverse is the bug). Same sanitiser as ?song=. The confirm in
   runDuplicate() converts a forced top-level navigation into intent, so this
   GET-triggered write can't silently mint rows in a signed-in curator's name. */
$duplicateSource = preg_replace('/[^A-Za-z0-9\-]/', '', (string)($_GET['duplicate'] ?? ''));

/**
 * Missing-Numbers prefill: `?songbook=<ABBR>` + `?number=N` or `#number=N` (#1680).
 *
 * ELI5: a link can say "start a new song, in this book, at this number".
 *
 * `manage/missing-numbers.php:236` emits exactly this shape, using the FRAGMENT
 * form. v1 honours both forms (editor.js:6257-6262). Without it here, flipping
 * `/manage/editor/` to v2 would make that page's "Open in editor" button load
 * the editor and do nothing at all — no prefill, no draft, no error. That is
 * #1623's failure re-created on a different button, which is precisely the
 * class this cutover keeps producing.
 *
 * The fragment is NOT sent to the server by the browser, so the number can only
 * be read client-side; the songbook is read here so an invalid one never
 * reaches the JS. Abbreviation charset is the SongId-prefix charset (rule #27):
 * alphanumeric, <= 10.
 */
/* #2605 — keep the link's spelling: a book may be written "Misc", and upper-casing
   it here made the "already exists" check below miss. */
$prefillBook = preg_replace('/[^A-Za-z0-9]/', '', (string)($_GET['songbook'] ?? ''));
if (strlen($prefillBook) > 10) { $prefillBook = ''; }
$prefillNum  = (string)($_GET['number'] ?? '');
$prefillNum  = ctype_digit($prefillNum) ? $prefillNum : '';

/**
 * `?tab=` deep-link (#1628 item 1).
 *
 * ELI5: a link can say which tab to open, not just which song.
 *
 * WHY THIS IS NOT OPTIONAL FOR THE #1601 FLIP
 * -------------------------------------------
 * `manage/revisions.php` links "Open in editor" as
 * `/manage/editor/?song=<id>&tab=history`. v1 honours `tab` (editor.js:6250);
 * this shell read only `song` and ignored `tab` entirely.
 *
 * That link was JUST fixed in #1623 — it previously said `?open=`, which the
 * editor has no handler for, so it was silently ignored: the editor loaded fine
 * and simply never selected anything. Flipping the default to v2 without `tab`
 * support would reintroduce the identical failure, in the identical invisible
 * way, on the identical button. Hence it ships with the parity work rather than
 * as a follow-up.
 *
 * The map is an exact allow-list, not a sanitised passthrough: the value is
 * interpolated into a CSS selector below, and an allow-list means the selector
 * can only ever be one of eight literals this file wrote itself.
 *
 * `history` is v1's name for what v2 calls the Revisions tab — accepted as an
 * alias so existing links keep working, alongside every real pane name so
 * `?tab=metadata` and friends work too.
 */
$_ED2_TABS = [
    'structure' => 'structure',
    'metadata'  => 'metadata',
    'credits'   => 'credits',
    'links'     => 'links',
    'tags'      => 'tags',
    'media'     => 'media',
    'preview'   => 'preview',
    'revisions' => 'revisions',
    'history'   => 'revisions',   // v1 alias — revisions.php + any bookmarked link
];
$tabParam   = strtolower(trim((string)($_GET['tab'] ?? '')));
$initialTab = $_ED2_TABS[$tabParam] ?? '';

/* External-link type registry for the Links tab, shipped via window._iHymnsLinkTypes. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'external_link_helpers.php';
$linkTypesForSong = loadExternalLinkTypesFor(getDbMysqli(), 'song');

/**
 * #1741 P5b — the recording/release/product external-ID vocabulary for the
 * Metadata tab's external-ids-panel.js, shipped the SAME way the Links tab's
 * window._iHymnsLinkTypes is (rule #35's "server-derive the vocab, no second
 * list" applied here): the panel builds its add-row dropdown from THIS
 * object, never from a hand-typed provider list of its own.
 *
 * ELI5: this is the list of "Spotify / ISRC / MusicBrainz / …" choices the
 * "Add external id" dropdown offers — generated from the SAME registry
 * api2.php's song_external_id_add validates against, so the dropdown can
 * never offer a provider the server would then 422 on.
 *
 * ONLY `label` + `scope` are shipped — deliberately NOT the PCRE `validate`
 * patterns (media_identifiers.php's RECORDING_EXTERNAL_ID_TYPES also carries
 * those). PHP's PCRE and JavaScript's RegExp use different delimiter/flag
 * conventions; a half-translated pattern shipped to the client would be a
 * SECOND, silently-divergent validator. The server's 422 on
 * mediaIdentifierValidateValue() stays the ONE shape check — the client only
 * needs to know WHAT to offer and WHAT to call it, never whether a value is
 * valid before asking the server.
 *
 * @link .claude/catalogue-1741-P5-plan.md §2.3
 * @link appWeb/public_html/includes/media_identifiers.php mediaIdentifierRecordingTypes() / RECORDING_EXTERNAL_ID_TYPES
 * @link appWeb/public_html/manage/editor/v2/external-ids-panel.js the sole consumer
 */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'media_identifiers.php';
$recordingIdTypesForJs = array_map(
    static fn(array $t): array => ['label' => $t['label'], 'scope' => $t['scope']],
    mediaIdentifierRecordingTypes()
);

/* #1769 P4 — the licence vocabulary for the Metadata tab's rights-panel.js,
   shipped the SAME way the two registries above are (rule #35's "server-derive
   the vocab, no second list"): the panel builds its two rights pickers from
   THIS map (key => {label, description}), never a hand-typed licence list, so
   it can never offer a key api2.php's rights branch would then 422 on. On an
   un-migrated install licenceTypesForPicker() falls back to the byte-exact P1
   seeds (licence_registry.php), so the pickers still populate. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'licence_registry.php';
$licenceTypesForJs = licenceTypesForPicker(getDbMysqli());

/* #1869 (epic #1863, rule #43's LAST item — registry SOURCING, not a
   typeahead) — the song-part type vocabulary for the Structure tab's section
   <select> (structure-tab.js), shipped the SAME "server-derive the vocab"
   convention as the three registries above. songPartTypesForPicker() is
   existence-gated (rule #19/#20) and returns [] — never throws — on an
   un-migrated install, in which case structure-tab.js falls back to its own
   small built-in list rather than this file carrying a second copy of it
   (see includes/song_part_type_helpers.php's header for why the fallback
   lives client-side only). */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'song_part_type_helpers.php';
$songPartTypesForJs = songPartTypesForPicker(getDbMysqli());

/* #2073 commit 7 — the served voice-part vocabulary for the Structure
   tab's "Who sings" panel (v2/voices-panel.js), shipped the SAME
   "server-derive the vocab, no second list" convention as the registries
   above (rule #35/#43): the panel's part `<select>` is built ONLY from
   THIS list, never a hand-typed kind list of its own, so it can never
   offer a kind `vocalPartsUpsert()` would then 400 on.
   `vocalPartsKindsProjection()` (includes/vocal_parts.php) is a pure,
   DB-free function — it always returns the full kind list regardless of
   migration state, but a curator must not be able to PICK any of them on
   an un-migrated install (every write would just 409), so this is gated
   on `vocalPartsTablesReady()` the same way this file's own Structure-tab
   hooks gate the whole panel — `[]` here is exactly what makes the panel
   render its calm "not available on this install yet" notice instead of
   a populated-but-doomed picker (mirrors `$songPartTypesForJs`'s own
   un-migrated-install posture two lines up). */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'vocal_parts.php';
$vocalPartKindsForJs = vocalPartsTablesReady(getDbMysqli()) ? vocalPartsKindsProjection() : [];

/* #2544 — the editor offers "keep my capitals" only where the column exists. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'song_title_store.php';
$titleAsTypedReady = songTitleAsTypedReady(getDbMysqli());

/* #1862 (epic #1863) — server-derived config for the Metadata tab's
   public-domain suggestion hint, shipped the SAME "server-derive the vocab/
   config, no second list" convention as the three registries above
   (rule #35): the life-plus term is the ONE code constant
   (includes/pd_suggest.php's IHYMNS_PD_LIFE_PLUS_YEARS, decision D4) and the
   publication-year fallback threshold is the plain app setting
   'pd_publication_year_threshold' (configurable at /manage/configuration,
   default 1900, decision D3) — metadata-tab.js reads both from here rather
   than hardcoding either, so the hint text and the server's own fold
   (includes/pd_suggest.php's pdSuggestFold()) can never silently disagree. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'pd_suggest.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'maintenance.php';
$pdSuggestForJs = [
    'lifePlusYears'        => IHYMNS_PD_LIFE_PLUS_YEARS,
    'publicationThreshold' => (int)getAppSetting(
        IHYMNS_PD_PUBLICATION_THRESHOLD_SETTING_KEY,
        (string)IHYMNS_PD_PUBLICATION_THRESHOLD_DEFAULT
    ),
];
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
    <title>Song Editor v2</title>
    <?php
    /* #1676 — Bootstrap CSS from the shared emitter, NOT hardcoded here.
       ELI5: this page used to type the Bootstrap address itself, and had quietly
       lost the "check this file hasn't been tampered with" attribute.
       Detail: these two <link>s were pinned to 5.3.3 with NO `integrity`, while
       APP_CONFIG says 5.3.6 and every page using head-libs.php loads that with
       SRI. Third-party CSS inside an authenticated admin session with no
       integrity check is the #1587 hazard — and #1601 promotes THIS page to the
       default song editor, so it would have become the most-used admin page in
       the app while being the least protected. */
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap_assets.php';
    echo ihymns_bootstrap_css_links();
    $_pubRoot = dirname(__DIR__, 2);
    ?>
    <link rel="stylesheet" href="/css/app.css?v=<?= filemtime($_pubRoot . '/css/app.css') ?>">
    <link rel="stylesheet" href="/css/admin.css?v=<?= filemtime($_pubRoot . '/css/admin.css') ?>">
    <!-- Accessibility modes (#1643). This shell includes admin-theme-init.php
         below, so it DOES stamp data-ihymns-contrast / data-ihymns-cvd on <html>
         — without this link it stamps an intent it then ships no CSS to honour.
         Must stay after admin.css so the high-contrast !important rules win. -->
    <link rel="stylesheet" href="/css/accessibility.css?v=<?= filemtime($_pubRoot . '/css/accessibility.css') ?>">
    <?php
    $themeInit = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-theme-init.php';
    if (is_file($themeInit)) { include $themeInit; }
    ?>
    <?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
</head>
<body class="p-0">
    <!-- a11y audit L8 (WCAG 2.4.1 Bypass Blocks, 2026-08-30): this shell
         already had an <h1> (below) but no skip link — same standalone-
         shell reasoning as other standalone admin shells (this page
         deliberately doesn't include admin-nav.php, see the comment
         below). -->
    <a href="#v2-main"
       class="visually-hidden-focusable position-absolute top-0 start-0 p-3 bg-primary text-white z-3"
       id="skip-nav">
        Skip to main content
    </a>
    <?php
    /* Slim editor navbar (Issue A, #1856) — adapted from the old editor's
       minus its Save/Revisions/Import
       actions, which live in the v2 toolbar inside <main> instead.
       Deliberately NOT admin-nav.php: the editor is a focused full-screen
       tool (same call the old editor made); .navbar-editor is the shared
       class the admin.css narrow-viewport rules (<576px) already compact. */
    ?>
    <nav class="navbar navbar-editor d-flex align-items-center">
        <a class="navbar-brand d-flex align-items-center gap-2" href="/manage/"
           title="Back to Admin Dashboard">
            <i aria-hidden="true" class="bi bi-music-note-beamed"></i>
            <span class="navbar-brand-text">iHymns Song Editor</span>
        </a>
        <div class="d-flex align-items-center gap-2 me-auto ms-2">
            <a href="/manage/" class="btn btn-sm btn-outline-secondary" title="Back to Admin Dashboard">
                <i aria-hidden="true" class="bi bi-speedometer2 me-1"></i>Dashboard
            </a>
            <a href="/" class="btn btn-sm btn-outline-secondary" title="Back to the iHymns app home">
                <i aria-hidden="true" class="bi bi-house me-1"></i>Home
            </a>
        </div>
        <div class="d-flex align-items-center gap-2">
            <?php if (hasRole((string)($u['role'] ?? ''), 'admin')): ?>
            <a href="/manage/users" class="btn btn-sm btn-outline-secondary me-1" title="User management">
                <i aria-hidden="true" class="bi bi-people me-1"></i>Users
            </a>
            <?php endif; ?>
            <span class="text-muted small d-none d-md-inline me-1"><?= htmlspecialchars((string)($u['display_name'] ?? $u['username'] ?? '')) ?></span>
            <a href="/manage/logout" class="btn btn-sm btn-outline-secondary" title="Sign out">
                <i aria-hidden="true" class="bi bi-box-arrow-right me-1"></i>Logout
            </a>
        </div>
    </nav>
    <?php
    /* #1845 — the song-list aside becomes a Bootstrap 5.3 responsive
       offcanvas (`.offcanvas-lg`): in-flow content at >=992px (unchanged from
       before), a slide-in drawer below it (opened by the hamburger button in
       the header rail, see below). The MOUNT target for sidebar.js stays the
       INNER `#v2-sidebar` div, not the offcanvas panel itself — sidebar.js
       does `container.className = 'd-flex flex-column h-100'`, which would
       strip the `.offcanvas-lg`/`.offcanvas-start` classes right back off if
       it ran on the panel node. Sizing/background/cursor that used to be
       inline style="" here now live in admin.css's `#v2-shell`/`#v2-sidebar-
       panel`/`#v2-grip` rules (search "v2 SONG EDITOR SHELL"). */
    ?>
    <div id="v2-shell" class="d-flex">
        <aside id="v2-sidebar-panel" class="offcanvas-lg offcanvas-start" tabindex="-1" aria-labelledby="v2-sidebar-title">
            <div class="offcanvas-header border-bottom">
                <h2 class="offcanvas-title h6" id="v2-sidebar-title"><i class="bi bi-music-note-list me-1" aria-hidden="true"></i>Songs</h2>
                <button type="button" class="btn-close" data-bs-dismiss="offcanvas" data-bs-target="#v2-sidebar-panel" aria-label="Close song list"></button>
            </div>
            <div class="offcanvas-body">
                <div id="v2-sidebar"></div>
            </div>
        </aside>
        <div id="v2-grip" class="border-end border-start d-none d-lg-block" title="Drag to resize"></div>

        <main class="flex-grow-1 overflow-auto p-3" style="min-width: 0;" id="v2-main" tabindex="-1">
            <div class="d-flex align-items-center gap-2 mb-2 flex-wrap">
                <?php /* #1845 — below lg the song list is the offcanvas drawer above,
                         not in-flow content; this is its only way in. Bootstrap's own
                         data-bs-toggle/data-bs-target wiring (no custom JS needed to
                         OPEN it — only to close it programmatically, see the boot
                         script's hideSidebarPanel() below). */ ?>
                <button type="button" class="btn btn-sm btn-outline-secondary d-lg-none" data-bs-toggle="offcanvas" data-bs-target="#v2-sidebar-panel" aria-controls="v2-sidebar-panel"><i class="bi bi-list" aria-hidden="true"></i><span class="ms-1">Songs</span></button>
                <h1 class="h5 mb-0"><i aria-hidden="true" class="bi bi-music-note-list me-2"></i>Song Editor <span class="badge bg-info">v2</span></h1>
                <div class="ms-auto d-flex gap-2 flex-wrap">
                    <?php /* #1846 — manual Save: flushes every tab's pending DEBOUNCED
                             writes early + confirms once they've settled. Autosave keeps
                             working unchanged underneath — this is additive, not a
                             replacement. Starts disabled: it's meaningless with no song
                             loaded, and is enabled in loadSong() alongside the Duplicate
                             button reveal a few lines below. */ ?>
                    <button id="v2-save-btn" type="button" class="btn btn-sm btn-outline-success" disabled><i class="bi bi-check2-all me-1" aria-hidden="true"></i>Save</button>
                    <?php /* #2287 — "Unsaved changes" / "Saving…" / "Saved 14:05 UTC" (js/modules/unsaved-changes.js renderSaveStatus). */ ?>
                    <span id="v2-save-state" class="small text-body-secondary align-self-center" role="status"></span>
                    <?php /* #2441 step 14 — a quiet line after a save: the same hymn in other songbooks. */ ?>
                    <span id="v2-linked-line" class="small text-body-secondary align-self-center" hidden></span>
                    <button id="v2-new-btn" type="button" class="btn btn-sm btn-primary"><i aria-hidden="true" class="bi bi-plus-lg me-1"></i>New</button>
                    <!-- #1997 — guided alternative to the plain New-song modal above,
                         built on the shared stepper (js/modules/admin-wizard.js,
                         #1992; see manage/venues.php's #1995 wizard for the closest
                         analog). SEPARATE button + SEPARATE modal (#v2-new-wizard-
                         modal, below) — #v2-new-btn/#v2-new-modal stay byte-
                         identical, untouched by this addition. -->
                    <button id="v2-new-wizard-btn" type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#v2-new-wizard-modal" title="Guided, step-by-step new song"><i aria-hidden="true" class="bi bi-magic me-1"></i>Guided</button>
                    <!-- #1783 — Duplicate the open song as a starting point for a new
                         songbook. Hidden until a song is loaded (shown in loadSong). -->
                    <button id="v2-duplicate-btn" type="button" class="btn btn-sm btn-outline-primary d-none" title="Duplicate this song as a starting point for a new songbook"><i aria-hidden="true" class="bi bi-files me-1"></i>Duplicate</button>
                    <a href="/manage/editor/import2.php" class="btn btn-sm btn-outline-secondary"><i aria-hidden="true" class="bi bi-upload me-1"></i>Import</a>
                    <button id="v2-reflow-btn" type="button" class="btn btn-sm btn-outline-secondary"><i aria-hidden="true" class="bi bi-text-paragraph me-1"></i>Reflow</button>
                    <div class="dropdown">
                        <button id="v2-export-btn" type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i aria-hidden="true" class="bi bi-download me-1"></i>Export</button>
                        <ul class="dropdown-menu dropdown-menu-end" id="v2-export-menu"></ul>
                    </div>
                    <?php /* #1601 D — a whole songbook, without selecting its songs one by one. */ ?>
                    <button id="v2-book-export" type="button" class="btn btn-sm btn-outline-secondary"><i aria-hidden="true" class="bi bi-journal-arrow-down me-1"></i>Export songbook…</button>
                    <button id="v2-delete-btn" type="button" class="btn btn-sm btn-outline-danger"><i aria-hidden="true" class="bi bi-trash me-1"></i>Delete</button>
                </div>
            </div>
            <div id="v2-status" class="alert alert-secondary py-2 small" role="status">Loading…</div>

            <!-- Bulk-actions bar (shown when songs are selected in the sidebar's Select mode) -->
            <div id="v2-bulk-bar" class="alert alert-info py-2 px-3 d-none d-flex align-items-center gap-2 flex-wrap">
                <span id="v2-bulk-count" class="small fw-semibold"></span>
                <button id="v2-bulk-verify" type="button" class="btn btn-sm btn-outline-secondary"><i aria-hidden="true" class="bi bi-check2-circle me-1"></i>Mark verified</button>
                <button id="v2-bulk-tag" type="button" class="btn btn-sm btn-outline-secondary"><i aria-hidden="true" class="bi bi-tag me-1"></i>Add tag…</button>
                <button id="v2-bulk-untag" type="button" class="btn btn-sm btn-outline-secondary"><i aria-hidden="true" class="bi bi-tag-fill me-1"></i>Remove tag…</button>
                <!-- #1628 item 3 — the two remaining v1 bulk actions v2 was
                     missing (move to a different songbook, delete) + a bulk
                     Export so a curator can pull a format bundle for exactly
                     the songs they've selected. -->
                <button id="v2-bulk-move" type="button" class="btn btn-sm btn-outline-secondary"><i aria-hidden="true" class="bi bi-arrow-left-right me-1"></i>Move…</button>
                <button id="v2-bulk-export" type="button" class="btn btn-sm btn-outline-secondary"><i aria-hidden="true" class="bi bi-download me-1"></i>Export…</button>
                <button id="v2-bulk-delete" type="button" class="btn btn-sm btn-outline-danger"><i aria-hidden="true" class="bi bi-trash me-1"></i>Delete…</button>
                <button id="v2-bulk-clear" type="button" class="btn btn-sm btn-outline-secondary ms-auto">Clear</button>
            </div>

            <?php /* #1845 — flex-nowrap + overflow-x-auto: eight icon+label tabs
                     wrapped to 3 rows on a phone-width nav-tabs before this;
                     now they're one horizontally-scrollable row instead. */ ?>
            <ul class="nav nav-tabs mb-3 flex-nowrap overflow-x-auto" role="tablist">
                <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#pane-structure" type="button"><i aria-hidden="true" class="bi bi-list-ol me-1"></i>Structure</button></li>
                <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#pane-metadata" type="button"><i aria-hidden="true" class="bi bi-info-circle me-1"></i>Metadata</button></li>
                <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#pane-credits" type="button"><i aria-hidden="true" class="bi bi-people me-1"></i>Credits</button></li>
                <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#pane-links" type="button"><i aria-hidden="true" class="bi bi-link-45deg me-1"></i>Links</button></li>
                <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#pane-tags" type="button"><i aria-hidden="true" class="bi bi-tags me-1"></i>Tags</button></li>
                <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#pane-media" type="button"><i aria-hidden="true" class="bi bi-collection-play me-1"></i>Media</button></li>
                <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#pane-preview" type="button"><i aria-hidden="true" class="bi bi-eye me-1"></i>Preview</button></li>
                <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#pane-revisions" type="button"><i aria-hidden="true" class="bi bi-clock-history me-1"></i>Revisions</button></li>
            </ul>
            <div class="tab-content">
                <div class="tab-pane fade show active" id="pane-structure"><div id="v2-structure"></div><div id="v2-arrangement" class="mt-3"></div></div>
                <div class="tab-pane fade" id="pane-metadata"><div id="v2-metadata"></div></div>
                <div class="tab-pane fade" id="pane-credits"><div id="v2-credits"></div></div>
                <div class="tab-pane fade" id="pane-links"><div id="v2-links"></div><div id="v2-counterparts" class="mt-4"></div><div id="v2-translations" class="mt-4"></div></div>
                <div class="tab-pane fade" id="pane-tags"><div id="v2-tags"></div></div>
                <div class="tab-pane fade" id="pane-media"><div id="v2-media"></div></div>
                <div class="tab-pane fade" id="pane-preview"><div id="v2-preview"></div></div>
                <div class="tab-pane fade" id="pane-revisions"><div id="v2-revisions"></div></div>
            </div>
        </main>
    </div>

    <!-- New song modal -->
    <!-- a11y audit M6 (WCAG 4.1.2/2.4.6, 2026-08-30): this modal had a
         .modal-title heading but no id on it and no aria-labelledby on the
         dialog — a screen reader entering it announced only "dialog" with
         no name. Same fix as the three other plain modals below. -->
    <div class="modal fade" id="v2-new-modal" tabindex="-1" aria-hidden="true" aria-labelledby="v2-new-modal-label">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title h6" id="v2-new-modal-label"><i aria-hidden="true" class="bi bi-plus-lg me-1"></i>New song</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-2">
                        <label class="form-label small mb-1" for="v2-new-songbook">Songbook</label>
                        <select class="form-select form-select-sm" id="v2-new-songbook"></select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small mb-1" for="v2-new-title">Title</label>
                        <input type="text" class="form-control form-control-sm" id="v2-new-title" placeholder="Song title" maxlength="500">
                    </div>
                    <div id="v2-new-err" class="text-danger small"></div>
                    <p class="text-muted small mb-0">The song is only made when you first press Save; the server then assigns its id (<code>&lt;ABBR&gt;-NNNNNN</code>).</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-sm btn-primary" id="v2-new-create">Start</button>
                </div>
            </div>
        </div>
    </div>

    <?php /* #1997 — guided "New song" wizard. Server-rendered [data-wiz-step]
             panes per js/modules/admin-wizard.js's markup contract (module
             doc-block): each pane carries data-wiz-heading + a role="alert"
             data-wiz-alert slot; [data-wiz-progress]/[data-wiz-next]/
             [data-wiz-back] are the stepper's own generated trail + nav.
             All domain logic (population, validation, the Finish sequence)
             lives in manage/editor/v2/new-song-wizard.js — this markup is
             deliberately inert without it (rule: framework here, behaviour
             there). Inputs are id-prefixed (v2-nsw-*) and carry NO name=
             attribute — nothing here is ever submitted as a classic HTML
             form; every value is read by the module via getElementById. */ ?>
    <div class="modal fade" id="v2-new-wizard-modal" tabindex="-1" aria-hidden="true" aria-labelledby="v2-new-wizard-modal-label" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title h6" id="v2-new-wizard-modal-label"><i aria-hidden="true" class="bi bi-magic me-1"></i>New song — guided</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div data-wiz-progress class="mb-3"></div>

                    <section data-wiz-step data-wiz-label="Songbook">
                        <h3 data-wiz-heading class="h6 mb-3">1. Which songbook?</h3>
                        <div role="alert" data-wiz-alert class="alert alert-danger py-2" hidden></div>
                        <div class="mb-0">
                            <label class="form-label small mb-1" for="v2-nsw-songbook">Songbook</label>
                            <select class="form-select form-select-sm" id="v2-nsw-songbook"></select>
                        </div>
                    </section>

                    <section data-wiz-step data-wiz-label="Number" hidden>
                        <h3 data-wiz-heading class="h6 mb-3">2. Song number <span class="text-muted small">(optional)</span></h3>
                        <div role="alert" data-wiz-alert class="alert alert-danger py-2" hidden></div>
                        <div class="mb-2">
                            <label class="form-label small mb-1" for="v2-nsw-number">Number</label>
                            <div class="d-flex gap-2 align-items-center flex-wrap">
                                <input type="number" min="1" step="1" class="form-control form-control-sm" style="max-width: 9rem;" id="v2-nsw-number">
                                <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap" id="v2-nsw-next-free">Use next free</button>
                            </div>
                        </div>
                        <div id="v2-nsw-avail" class="small" aria-live="polite" hidden></div>
                    </section>

                    <section data-wiz-step data-wiz-label="Title" hidden>
                        <h3 data-wiz-heading class="h6 mb-3">3. Title</h3>
                        <div role="alert" data-wiz-alert class="alert alert-danger py-2" hidden></div>
                        <div class="mb-3">
                            <label class="form-label small mb-1" for="v2-nsw-title">Title</label>
                            <input type="text" class="form-control form-control-sm" id="v2-nsw-title" maxlength="500" placeholder="Song title" aria-required="true">
                        </div>
                        <div class="mb-0">
                            <label class="form-label small mb-1" for="v2-nsw-alt-title-input">Also known as <span class="text-muted small">(optional)</span></label>
                            <div class="d-flex gap-2">
                                <input type="text" class="form-control form-control-sm" id="v2-nsw-alt-title-input" maxlength="500" placeholder="Another title this song is known by">
                                <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap" id="v2-nsw-alt-title-add">Add</button>
                            </div>
                            <ul class="list-unstyled d-flex flex-wrap gap-1 mt-2 mb-0" id="v2-nsw-alt-titles"></ul>
                        </div>
                    </section>

                    <section data-wiz-step data-wiz-label="Structure" hidden>
                        <h3 data-wiz-heading class="h6 mb-3">4. Starting structure <span class="text-muted small">(optional)</span></h3>
                        <div role="alert" data-wiz-alert class="alert alert-danger py-2" hidden></div>
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label small mb-1" for="v2-nsw-verses">Verses</label>
                                <input type="number" min="0" max="10" step="1" class="form-control form-control-sm" id="v2-nsw-verses" value="3">
                            </div>
                            <div class="col-md-4 d-flex align-items-end">
                                <div class="form-check">
                                    <input type="checkbox" class="form-check-input" id="v2-nsw-chorus" checked>
                                    <label class="form-check-label small" for="v2-nsw-chorus">Chorus</label>
                                </div>
                            </div>
                            <div class="col-md-4 d-flex align-items-end">
                                <div class="form-check">
                                    <input type="checkbox" class="form-check-input" id="v2-nsw-bridge">
                                    <label class="form-check-label small" for="v2-nsw-bridge">Bridge</label>
                                </div>
                            </div>
                        </div>
                        <p class="form-text small mb-0">Blank sections are added in order (Verse 1, Chorus, Verse 2…) — edit, reorder or add more on the Structure tab afterwards.</p>
                    </section>

                    <section data-wiz-step data-wiz-label="Review" hidden>
                        <h3 data-wiz-heading class="h6 mb-3">5. Review &amp; start</h3>
                        <div role="alert" data-wiz-alert class="alert alert-danger py-2" hidden></div>
                        <dl class="row small mb-0" id="v2-nsw-review"></dl>
                    </section>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-wiz-back hidden>Back</button>
                    <button type="button" class="btn btn-sm btn-primary" data-wiz-next>Next</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Bulk move modal (#1628 item 3) -->
    <!-- a11y audit M6 — see the #v2-new-modal comment above. -->
    <div class="modal fade" id="v2-bulk-move-modal" tabindex="-1" aria-hidden="true" aria-labelledby="v2-bulk-move-modal-label">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title h6" id="v2-bulk-move-modal-label"><i aria-hidden="true" class="bi bi-arrow-left-right me-1"></i>Move songs to a different songbook</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p id="v2-bulk-move-count" class="small mb-2"></p>
                    <div class="mb-2">
                        <label class="form-label small mb-1" for="v2-bulk-move-songbook">Move to songbook</label>
                        <select class="form-select form-select-sm" id="v2-bulk-move-songbook"></select>
                    </div>
                    <div class="alert alert-warning small py-2 mb-0">
                        <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
                        Numbers will be cleared — renumber afterwards. Song ids change; old links redirect.
                    </div>
                    <div id="v2-bulk-move-err" class="text-danger small mt-2"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-sm btn-primary" id="v2-bulk-move-go">Move</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Bulk export modal (#1628 item 3) -->
    <!-- a11y audit M6 — see the #v2-new-modal comment above. -->
    <div class="modal fade" id="v2-bulk-export-modal" tabindex="-1" aria-hidden="true" aria-labelledby="v2-bulk-export-modal-label">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title h6" id="v2-bulk-export-modal-label"><i aria-hidden="true" class="bi bi-download me-1"></i>Export selected songs</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p id="v2-bulk-export-count" class="small mb-2"></p>
                    <div class="mb-2">
                        <label class="form-label small mb-1" for="v2-bulk-export-format">Format</label>
                        <select class="form-select form-select-sm" id="v2-bulk-export-format"></select>
                    </div>
                    <div id="v2-bulk-export-progress" class="text-muted small"></div>
                    <div id="v2-bulk-export-err" class="text-danger small mt-2"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-sm btn-primary" id="v2-bulk-export-go">Export</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Whole-songbook export modal (#1601 D) -->
    <div class="modal fade" id="v2-book-export-modal" tabindex="-1" aria-hidden="true" aria-labelledby="v2-book-export-modal-label">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title h6" id="v2-book-export-modal-label"><i aria-hidden="true" class="bi bi-journal-arrow-down me-1"></i>Export a whole songbook</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-2">
                        <label class="form-label small mb-1" for="v2-book-export-book">Songbook</label>
                        <select class="form-select form-select-sm" id="v2-book-export-book"></select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small mb-1" for="v2-book-export-format">Format</label>
                        <select class="form-select form-select-sm" id="v2-book-export-format"></select>
                    </div>
                    <p class="small text-body-secondary mb-0">The file holds the saved songs. Unsaved changes are not included.</p>
                    <div id="v2-book-export-progress" class="text-muted small" role="status"></div>
                    <div id="v2-book-export-err" class="text-danger small mt-2" role="alert"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-sm btn-primary" id="v2-book-export-go">Export</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Bulk result modal — shared per-song failure list for Move / Delete /
         Export (#1628 item 3). One modal rather than three near-identical
         ones: the failure SHAPE ({id,error,status}) is the same across all
         three actions. -->
    <!-- a11y audit M6 — the heading id already existed (v2-bulk-result-
         title, filled in by JS per action); it just wasn't wired to the
         dialog itself via aria-labelledby. -->
    <div class="modal fade" id="v2-bulk-result-modal" tabindex="-1" aria-hidden="true" aria-labelledby="v2-bulk-result-title">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title h6" id="v2-bulk-result-title"></h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <ul id="v2-bulk-result-list" class="small mb-0 ps-3"></ul>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-primary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <?php /* Bootstrap JS is emitted ONCE, by admin-footer.php below (#1676's
             shared emitter) — re-emitting here would double-load the bundle
             and double-register its delegated data-API listeners (#1856). */ ?>

    <!-- Shared external-links modules (#833/#845) — classic globals the Links tab reuses.
         #1950 — cache-bust with filemtime like every OTHER consumer of this pair
         (editor/index.php:1698-1699, organisations.php, songbooks.php, musicians.php,
         venues.php, works.php all do — see the #1594 note on place-search.js just
         below). These two were the odd ones out with no `?v=` at all: a curator
         with this file already cached kept running the stale copy across every
         deploy, silently, with nothing to grep for. -->
    <script>window._iHymnsLinkTypes = <?= json_encode($linkTypesForSong, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <script src="/js/modules/external-link-detect.js?v=<?= filemtime($_pubRoot . '/js/modules/external-link-detect.js') ?>"></script>
    <script src="/js/modules/external-links-editor.js?v=<?= filemtime($_pubRoot . '/js/modules/external-links-editor.js') ?>"></script>

    <!-- #1741 P5b — recording/release/product external-ID vocabulary (slug -> {label,scope}
         only, no validate patterns — see the PHP-side doc-block above) for the Metadata
         tab's external-ids-panel.js "Add external id" dropdown. Same emit shape + flags as
         window._iHymnsLinkTypes just above, on purpose (one convention for "a registry map
         shipped to a classic global"). -->
    <script>window._iHymnsRecordingIdTypes = <?= json_encode($recordingIdTypesForJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>

    <!-- #1769 P4 — licence vocabulary (key -> {label,description}) for the Metadata tab's
         rights-panel.js pickers. Same emit shape + flags + "classic global registry map"
         convention as the two above. -->
    <!-- #2544 — whether this site can store "keep my capitals exactly as typed". -->
    <script>window._iHymnsTitleAsTypedReady = <?= $titleAsTypedReady ? 'true' : 'false' ?>;</script>

    <script>window._iHymnsLicenceTypes = <?= json_encode($licenceTypesForJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>

    <!-- #1869 — song-part type vocabulary (list of {slug,name}, SortOrder-ordered) for
         the Structure tab's section-type <select> (structure-tab.js). Same emit shape +
         flags + "classic global registry map" convention as the three above. Emitted
         BEFORE the `<script type="module">` block below (structure-tab.js reads this at
         module-evaluation time, top-level) — [] on an un-migrated install, which
         structure-tab.js treats as "use my own built-in fallback list", never an error. -->
    <script>window._iHymnsSongPartTypes = <?= json_encode($songPartTypesForJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>

    <!-- #2073 commit 7 — voice-part kind vocabulary (list of
         {key,label,description,gender,marker}, map order) for the Structure
         tab's "Who sings" panel (v2/voices-panel.js). Same emit shape +
         flags + "classic global registry map" convention as the four above
         — [] on an un-migrated install, which the panel shows as its own
         calm "not available on this install yet" notice, never an error. -->
    <script>window._iHymnsVocalPartKinds = <?= json_encode($vocalPartKindsForJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>

    <!-- #1862 — public-domain suggestion config (life-plus term + publication-year
         fallback threshold) for the Metadata tab's PD hint. Same emit shape + flags
         + "classic global registry map" convention as the three registries above. -->
    <script>window._iHymnsPdSuggest = <?= json_encode($pdSuggestForJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>

    <!-- Place-search (geocoder) for the Composition-origin picker — window.iHymnsPlaceSearch.
         #1594 part 2 — cache-bust with filemtime like every OTHER consumer of this file
         (editor/index.php, organisations.php, songbooks.php, musicians.php, venues.php,
         works.php all do). This one script tag was the odd one out with no `?v=` at all —
         a real staleness vector: an admin with this file already cached would silently keep
         running a stale place-search.js across deploys instead of picking up the fix. -->
    <script src="/js/modules/place-search.js?v=<?= filemtime(dirname(__DIR__, 2) . '/js/modules/place-search.js') ?>"></script>

    <!-- #1594 part 2 — shared combobox keyboard + ARIA helper (window.iHymnsComboboxA11y),
         consumed by editor/v2/tags-tab.js's Tab-add-tag typeahead. This page has no
         head-libs.php (bespoke <head>, see editor/index.php's identical note), so it's
         loaded explicitly here rather than relying solely on tags-tab.js's own
         side-effect `import` (belt-and-braces: keeps the global available even if a
         future consumer on this page wants it before that module executes). -->
    <script src="/js/modules/combobox-a11y.js?v=<?= filemtime(dirname(__DIR__, 2) . '/js/modules/combobox-a11y.js') ?>"></script>

    <!-- Export serializers (reused by export.js). propresenter-export.js first (format-export reuses its ZIP writer).
         #1567 — protobuf.min.js loaded FIRST: propresenter-export.js's ProPresenter
         7+ (.pro) encoder reads the `window.protobuf` global via its getProtobuf()
         helper (mirrors the v1 editor's index.php load order, #887); v2's export.js
         (ITEMS registry, mounted below via mountExportMenu) calls into the same
         window.iHymnsProPresenter this pair exposes, so without it PP7 export
         throws "protobufjs runtime not found" the first time it's invoked.
         #1788 — pp7-proto-static.js (CSP-safe `pbjs -t static` schema) loads
         between the runtime and the exporter; the exporter prefers it over the
         old reflection descriptor whose lazy codegen the nonce CSP #117 refuses.

         #1950 — ALL FOUR of these were loaded with no `?v=` at all (unlike every
         sibling tag on this page). A shipped fix to propresenter-export.js (this
         exact file) landed on the server but a returning curator's browser kept
         serving its cached pre-fix copy indefinitely — the export "didn't work"
         even though the deploy had gone out, because nothing ever told the
         browser the file had changed. filemtime() matches the established
         convention immediately above (place-search.js / combobox-a11y.js) and
         every sibling admin page (#1594): the query string changes whenever this
         directory is redeployed, so a fixed export script actually reaches
         browsers that already cached the old one. Order is unchanged — load
         order (protobuf -> pp7-proto-static -> propresenter-export, #1567) is
         independent of the query string appended to each src. -->
    <script src="vendor/protobuf.min.js?v=<?= filemtime(__DIR__ . '/vendor/protobuf.min.js') ?>"></script>
    <script src="protos/pp7-proto-static.js?v=<?= filemtime(__DIR__ . '/protos/pp7-proto-static.js') ?>"></script>
    <!-- The Album box text (#2486), then the looks and remembered choices the exporter reads (#2296). -->
    <script src="pp7-album-text.js?v=<?= filemtime(__DIR__ . '/pp7-album-text.js') ?>"></script>
    <!-- The person's churches, shared by the export settings, and lines per slide (#2569). -->
    <script src="export-churches.js?v=<?= filemtime(__DIR__ . '/export-churches.js') ?>"></script>
    <script src="slide-lines.js?v=<?= filemtime(__DIR__ . '/slide-lines.js') ?>"></script>
    <script src="pp7-looks.js?v=<?= filemtime(__DIR__ . '/pp7-looks.js') ?>"></script>
    <script src="propresenter-export.js?v=<?= filemtime(__DIR__ . '/propresenter-export.js') ?>"></script>
    <script src="format-export.js?v=<?= filemtime(__DIR__ . '/format-export.js') ?>"></script>

    <script type="module">
        import { createStore }       from './v2/store.js';
        import { readSavePolicy }    from '/js/modules/save-policy.js';
        import { registerSource, guardAction, renderSaveStatus, armDocument } from '/js/modules/unsaved-changes.js';
        import { writeDraft, readDraft, removeDraft, listDrafts, DRAFT_WRITE_DELAY_MS } from '/js/modules/local-draft.js';
        import { confirmDialog }     from '/js/utils/confirm-dialog.js';
        import { formatInstant }     from '/js/utils/datetime.js';
        import { editorApi }         from './v2/api-client.js';
        import { mountSidebar }      from './v2/sidebar.js';
        import { mountStructureTab } from './v2/structure-tab.js';
        import { mountArrangementEditor } from './v2/arrangement-editor.js';
        import { mountMetadataTab }  from './v2/metadata-tab.js';
        import { bootIetfLanguagePicker } from '/js/modules/ietf-language-picker.js';
        import { mountCreditsTab }   from './v2/credits-tab.js';
        import { mountLinksTab }     from './v2/links-tab.js';
        import { mountCounterpartsPanel } from './v2/counterparts-panel.js';
        import { mountTranslationsPanel } from './v2/translations-panel.js';
        import { mountTagsTab }      from './v2/tags-tab.js';
        import { pressMark }         from './v2/pending-writes.js';
        import { createLinkedLine }  from './v2/linked-line.js';   // #2441 step 14
        import { apiFetch }          from '/js/utils/api-client.js';
        import { setPendingHost }    from './v2/pending-host.js';   // #2287 P8: lets the panels inside the Metadata tab join the Save list
        import { mountMediaTab }     from './v2/media-tab.js';
        import { mountPreviewTab }   from './v2/preview-tab.js';
        import { mountReflowModal }  from './v2/reflow-modal.js';
        import { mountExportMenu, experimentalLabel }   from './v2/export.js';
        import { saveNotes } from './v2/ui-helpers.js';
        import { bookExportFormats, exportWholeSongbook } from './v2/book-export.js';   // #1601 D
        import { mountSlideLines, slideLinesFor, slideLinesNote } from '/js/modules/slide-lines-control.js';   // #2569
        import { exportSongsFor }          from './v2/export-check.js';   // #2439
        import { everyDetailFile, downloadEveryDetail } from './v2/every-detail.js';   // #1601, D-174
        import { showLeftOut }             from '/js/modules/export-left-out.js';
        import { mountPp7Options }    from '/js/modules/pp7-options.js';   // #2296 step 7
        import { mountRevisionsTab } from './v2/revisions-tab.js';
        import { mountNewSongWizard } from './v2/new-song-wizard.js';
        import { makeDraft, normaliseStoredDraft, draftIsDirty, draftToRequest, draftSaveProblem, draftRecordKey, isDraftId, mountDraftPanel, mountDraftPlaceholders } from './v2/draft-song.js';   // #2287 P9: a new song is a draft until its first Save

        const byId = (id) => document.getElementById(id);
        const initialSongId = <?= json_encode($songId) ?>;
        const duplicateSource = <?= json_encode($duplicateSource) ?>;   // #1783 — ?duplicate=<sourceId>

        /* ?tab= deep-link (#1628 item 1). Consumed ONCE, after the first song
           finishes loading — the tab panes exist from page load, but their
           contents are mounted by mountTabs(), so activating earlier would show
           an empty Revisions pane and look like the feature is broken. */
        let pendingInitialTab = <?= json_encode($initialTab) ?>;
        function consumeInitialTab() {
            const want = pendingInitialTab;
            pendingInitialTab = '';                       // once only — a later song switch must not re-jump
            if (!want) { return; }
            /* `want` is one of eight literals from the PHP allow-list above, so
               this selector cannot be attacker-shaped. */
            const btn = document.querySelector('[data-bs-target="#pane-' + want + '"]');
            if (!btn || !window.bootstrap || !window.bootstrap.Tab) { return; }
            window.bootstrap.Tab.getOrCreateInstance(btn).show();
        }

        const statusEl = byId('v2-status');
        function status(msg, kind) {
            statusEl.textContent = msg;
            statusEl.className = 'alert py-2 small alert-' +
                (kind === 'danger' ? 'danger' : (kind === 'success' ? 'success' : 'secondary'));
        }
        /* Transient outcome notifications ride the app-standard bottom-right
           toast (window.iHymnsToast, loaded by admin-footer.php below); the
           #v2-status strip stays the PERSISTENT editor-state line (Loading… /
           Editing "X" / Saving…). Tab-module type vocab (danger|success|
           warning|info) maps 1:1 onto toast.js — no translation. Falls back to
           the status strip if toast.js failed to load (#1856). */
        const toast = (msg, type) => {
            if (window.iHymnsToast && typeof window.iHymnsToast.show === 'function') {
                window.iHymnsToast.show(msg, type);
            } else {
                status(msg, type);
            }
        };

        /* #2441 step 14 — the line beside the save state. It only reads, and says nothing when in doubt. */
        const linkedSongs = createLinkedLine({
            load: async (id) => {
                const song = encodeURIComponent(id);
                const r = await apiFetch('/api?action=admin_linked_details&song=' + song + '&source=' + song, { credentials: 'same-origin' });
                return { status: r.status, data: await r.json().catch(() => null) };
            },
            show: (text, id) => {
                const box = byId('v2-linked-line');
                box.hidden = !text;
                box.textContent = text ? text + ' ' : '';
                if (!text) { return; }
                const a = document.createElement('a');
                a.href = '/manage/linked-songs?song=' + encodeURIComponent(id) + '&source=' + encodeURIComponent(id);
                a.target = '_blank';
                a.rel = 'noopener';
                a.textContent = 'Compare';
                box.appendChild(a);
            },
            current: () => currentSongId,
        });

        /* One store for the whole shell; slices are replaced on each song switch.
           lineTranslations / lineAnnotations (#1627 item 3) hold api2.php
           load_song's per-line enrichment rows (#1235 P3 / #1088) — a separate
           concern from `components` (the lyric content itself), same as `media`
           is separate from the song scalars. structure-tab.js's per-component
           enrichment panel (enrichment-panel.js) reads + writes these two
           slices directly. */
        const store = createStore({ song: {}, components: [], credits: {}, tags: [], links: [], media: [], lineTranslations: [], lineAnnotations: [], vocalParts: null, songbookRightsDefaults: null, pdConfirmation: null, pendingDuplicate: false, copyrightHolders: [], songbookMaxNumber: 0, songbookDetails: null, songbookIsOfficial: false, musicDetails: null });
        let teardowns = [];
        /* #1846 — flush functions registered by whichever mounted tabs hold a
           pending DEBOUNCED save (metadata / structure / credits / links /
           media — see each tab's own registerFlush() call). Same lifecycle as
           `teardowns` immediately above: rebuilt fresh by mountTabs() on every
           song switch, reset to empty by teardownTabs() so a remount can never
           flush a torn-down tab's stale timers. A plain injected callback
           (ctx.registerFlush), not a DOM event — rule #35/#1581 bans a new
           event-name literal for something a function reference already does. */
        let flushers = [];
        /* #2287 — the pending-writes queues (v2/pending-writes.js) of the mounted tabs,
           handed over by each tab through ctx.registerPending. Same lifecycle as
           `flushers`: reset by teardownTabs() on every song switch. The Save button
           still runs `flushers` (ctx.registerFlush stays the single send path);
           these queues are only asked "anything unsaved?", "snapshot for the private
           draft" and "discard". */
        let pendings = [];
        let currentSongId = null;
        /* #2287/#2288 P9 — a NEW song is a draft held here (and as a private copy in this browser)
           until its first Save; nothing is in the database before that. At most one is open;
           `knownDrafts` also holds unsaved drafts found in this browser (listed in the sidebar). */
        let currentDraft = null;
        let draftPanel = null;
        let removePlaceholders = null;
        const knownDrafts = new Map();
        let loadSeq = 0;   // monotonic token: only the latest load/delete applies (drops out-of-order results)

        /* ===== Save coordinator (#2287, #2288, D-024) =====
           ELI5: edits wait in each tab's list until Save / Ctrl+S (or, when an admin
           has switched auto-save on, until the chosen quiet time). This block counts
           what is waiting, draws "Unsaved changes", runs Save one at a time, keeps a
           private copy in this browser in case the window closes, and offers it back. */
        const savePolicy = readSavePolicy(document);
        const draftStorage = (() => { try { return window.localStorage; } catch (_e) { return null; } })();
        const stateEl = byId('v2-save-state');
        let draftTimer = null;
        let saveChain = Promise.resolve();
        let lastSavedAt = null;
        let lastFailed = 0;
        const pendingTotal = () => pendings.reduce((n, pw) => n + pw.size(), 0);
        const isDirty = () => pendingTotal() > 0 || (currentDraft !== null && draftIsDirty(currentDraft));
        function showSaveState(state) { renderSaveStatus(stateEl, state, state === 'saved' ? lastSavedAt : undefined); }
        function refreshSaveState() {
            if (!currentSongId && !currentDraft) { showSaveState('clean'); return; }
            if (isDirty()) { showSaveState(lastFailed ? 'partial' : 'dirty'); }
            else { showSaveState(lastSavedAt ? 'saved' : 'clean'); }
        }
        /* ---- the new-song draft's own private copy (#2287 P9) ---- */
        function syncDraftRows() { try { sidebar.setDrafts(Array.from(knownDrafts.values())); } catch (_e) { /* sidebar not mounted yet */ } }
        function persistDraft(d) {
            if (!draftStorage || !savePolicy.userId) { return; }
            if (draftIsDirty(d)) {
                writeDraft(draftStorage, savePolicy.userId, 'song', draftRecordKey(d), { page: window.location.pathname, entries: [{ key: 'draft', base: null, value: d }] });
            } else {
                removeDraft(draftStorage, savePolicy.userId, 'song', draftRecordKey(d));
            }
        }
        /** Forget a draft completely: its private copy and its sidebar row. */
        function dropDraftRecord(d) {
            if (draftTimer !== null) { clearTimeout(draftTimer); draftTimer = null; }
            if (draftStorage && savePolicy.userId) { removeDraft(draftStorage, savePolicy.userId, 'song', draftRecordKey(d)); }
            knownDrafts.delete(d.id);
            syncDraftRows();
        }
        function scheduleDraft() {
            if (currentDraft) {
                if (draftTimer !== null) { clearTimeout(draftTimer); }
                const forDraft = currentDraft;
                draftTimer = setTimeout(() => {
                    draftTimer = null;
                    if (forDraft !== currentDraft) { return; }
                    persistDraft(forDraft);
                    syncDraftRows();
                }, DRAFT_WRITE_DELAY_MS);
                return;
            }
            if (!draftStorage || !savePolicy.userId || !currentSongId) { return; }
            if (draftTimer !== null) { clearTimeout(draftTimer); }
            const forSong = currentSongId;
            draftTimer = setTimeout(() => {
                draftTimer = null;
                if (forSong !== currentSongId) { return; }
                writeDraft(draftStorage, savePolicy.userId, 'song', forSong, {
                    page: window.location.pathname,
                    entries: pendings.flatMap((pw) => pw.snapshot()),
                });
            }, DRAFT_WRITE_DELAY_MS);
        }
        function dropDraft(id) {
            if (draftTimer !== null) { clearTimeout(draftTimer); draftTimer = null; }
            if (draftStorage && savePolicy.userId && id) { removeDraft(draftStorage, savePolicy.userId, 'song', id); }
        }
        function onPendingChange() { refreshSaveState(); scheduleDraft(); }

        /** Send everything waiting, one tab after another in mount order (structure first, so new sections get ids before anything else). Resolves true when nothing failed. */
        function saveNow() {
            const pressedAt = pressMark();   // taken now: this Save may wait behind one already running
            const run = async () => {
                if (currentDraft) { return saveDraft(); }   // #2287 P9 — the first Save of a new song makes it
                if (!currentSongId) { return true; }
                const forSong = currentSongId;
                const btn = byId('v2-save-btn');
                if (btn) { btn.disabled = true; }
                showSaveState('saving');
                status('Saving…');
                let failed = 0;
                let held = [];
                try {
                    /* 1. content: every tab's plain edits, in mount order. */
                    for (const fn of flushers.slice()) {
                        failed += Number(await Promise.resolve(fn({ pressedAt })).catch(() => 1)) || 0;
                    }
                    /* 2. registry (#2287 P7): tune, holders, work link. These can CREATE a record, so they
                       run only on a real Save and only when content had no failure. 3. identity: songbook
                       and number, last, because they can re-key the SongId and re-open the song. */
                    for (const phase of ['registry', 'identity']) {
                        const queues = pendings.filter((q) => q.phase === phase);
                        if (failed) {
                            if (queues.some((q) => q.size() > 0)) { held.push(phase === 'registry' ? 'tune, holder, work and singer' : 'songbook and number'); }
                            continue;
                        }
                        for (const pwq of queues) { failed += Number(await pwq.flush({ pressedAt })) || 0; }
                    }
                } finally {
                    if (btn && currentSongId) { btn.disabled = false; }
                }
                lastFailed = failed;
                if (failed) {
                    status('Some changes were not saved (' + failed + '). Press Save to try again.'
                        + (held.length ? ' Held back until then: ' + held.join(' and ') + '.' : ''), 'danger');
                } else {
                    lastSavedAt = Date.now();
                    if (forSong === currentSongId) { dropDraft(forSong); }
                    status('All changes saved.', 'success');
                    /* #1601 — reminders only: the save has already happened. */
                    for (const note of saveNotes(store.get('song'), store.get('components'), store.get('songbookIsOfficial'))) { toast(note, 'warning'); }
                    linkedSongs.saved(forSong);
                }
                refreshSaveState();
                return failed === 0;
            };
            const p = saveChain.then(run, run);   // #1178 — one Save at a time; a second press waits its turn
            saveChain = p.then(() => undefined, () => undefined);
            return p;
        }

        /** Auto-save (only when an admin switched it on): sends the 'content' queues, never the registry or identity ones. */
        function autoSave() {
            const run = async () => {
                const forSong = currentSongId;
                const sending = pendings.some((q) => q.phase === 'content' && q.size() > 0);
                for (const pw of pendings.filter((q) => q.phase === 'content')) {
                    lastFailed += await pw.flush({ auto: true });   // never a change held for the person to decide
                }
                if (!pendings.some((q) => q.phase === 'content' && q.size() > 0)) { lastFailed = 0; }
                if (sending && !lastFailed) { linkedSongs.saved(forSong); }
                /* #2287 P7 — registry and identity changes never go out from a timer. Say what is waiting. */
                const waiting = [];
                if (pendings.some((q) => q.phase === 'registry' && q.size() > 0)) { waiting.push('tune, holder, work, singer'); }
                if (pendings.some((q) => q.phase === 'identity' && q.size() > 0)) { waiting.push('songbook, number'); }
                if (waiting.length) { status('Waiting for Save: ' + waiting.join(', ') + '.', 'info'); }
                refreshSaveState();
            };
            saveChain = saveChain.then(run, run);
            return saveChain;
        }

        /** The first Save of a new song: ONE request that makes the whole song, or none of it (api2 create_song_from_draft). */
        async function saveDraft() {
            const d = currentDraft;
            if (!d) { return true; }
            const btn = byId('v2-save-btn');
            if (btn) { btn.disabled = true; }
            showSaveState('saving');
            status('Saving…');
            try {
                const res = await editorApi.createSongFromDraft(draftToRequest(d));
                /* The song exists now. Everything below is tidy-up and must not undo that. */
                dropDraftRecord(d);
                currentDraft = null;
                const book = sidebar.getSongbooks().find((b) => b.abbr === res.songbook);
                sidebar.addSong({ id: res.songId, number: res.number, title: res.title, songbook: res.songbook, songbookName: book ? book.name : res.songbook });
                await loadSong(res.songId, { force: true });
                /* #2544 — say so when the server changed the capitals. */
                const typedTitle = String(d.title || '').trim();
                toast('Saved. "' + res.title + '" is now in ' + res.songbook + '.'
                    + (typedTitle !== '' && typedTitle !== res.title ? ' The title was put into Title Case.' : ''), 'success');
                return true;
            } catch (e) {
                const problem = draftSaveProblem(e, d);
                lastFailed = 1;
                if (draftPanel && currentDraft === d) { draftPanel.showProblem(problem.text, problem.field); }
                status(problem.text, 'danger');
                toast(problem.text, 'danger');
                refreshSaveState();
                return false;
            } finally {
                if (btn) { btn.disabled = !(currentSongId || currentDraft); }
            }
        }

        /** Open a new song as a draft. Asks about unsaved work first (Save / Discard / Stay); false = the person chose Stay. */
        function openDraft(seed) { return guardAction(async () => { startDraft(seed); }); }

        function startDraft(seed) {
            const d = (seed && isDraftId(seed.id)) ? seed : makeDraft(seed || {});
            leaveDraft();
            teardownTabs();   // also removes an earlier draft's panel
            loadSeq++;        // a load that is still in flight must not paint over the draft
            currentDraft = d;
            currentSongId = null;
            knownDrafts.set(d.id, d);
            removePlaceholders = mountDraftPlaceholders(byId);
            draftPanel = mountDraftPanel({ structure: byId('v2-structure'), metadata: byId('v2-metadata') }, {
                draft: d,
                getSongbooks: () => sidebar.getSongbooks(),
                whenSongbooksReady: () => sidebar.whenLoaded(),
                findByBookAndNumber: (abbr, n) => sidebar.findByBookAndNumber(abbr, n),
                bootLanguagePicker: bootIetfLanguagePicker,
                onChange: () => { refreshSaveState(); scheduleDraft(); },
                onDiscard: () => { discardDraftFromButton(); },
            });
            lastSavedAt = null; lastFailed = 0;
            syncDraftRows();
            sidebar.setActiveDraft(d.id);
            try { history.replaceState(null, '', window.location.pathname); } catch (_e) {}
            { const b = byId('v2-save-btn'); if (b) { b.disabled = false; } }
            { const b = byId('v2-duplicate-btn'); if (b) { b.classList.add('d-none'); } }
            { const b = byId('v2-delete-btn'); if (b) { b.classList.add('d-none'); } }
            status('New song (not saved yet) — fill it in, then press Save (or Ctrl/Cmd+S) to create it.', 'success');
            refreshSaveState();
            const metaTab = document.querySelector('[data-bs-target="#pane-metadata"]');
            if (metaTab && window.bootstrap && window.bootstrap.Tab) { window.bootstrap.Tab.getOrCreateInstance(metaTab).show(); }
        }

        /** The open draft stops being the open thing. A draft with typed work is kept (private copy + sidebar row); an untouched one is forgotten. */
        function leaveDraft() {
            const d = currentDraft;
            if (!d) { return; }
            currentDraft = null;
            draftPanel = null;
            if (draftIsDirty(d)) {
                if (draftTimer !== null) { clearTimeout(draftTimer); draftTimer = null; }
                persistDraft(d);
                syncDraftRows();
            } else {
                dropDraftRecord(d);
            }
            try { sidebar.setActiveDraft(null); } catch (_e) {}
            { const b = byId('v2-delete-btn'); if (b) { b.classList.remove('d-none'); } }
        }

        /** Throw the open draft away and show the empty editor (used by Discard). */
        function closeDraft() {
            const d = currentDraft;
            if (!d) { return; }
            dropDraftRecord(d);
            currentDraft = null;
            draftPanel = null;
            teardownTabs();
            sidebar.setActiveDraft(null);
            lastSavedAt = null; lastFailed = 0;
            { const b = byId('v2-save-btn'); if (b) { b.disabled = true; } }
            { const b = byId('v2-delete-btn'); if (b) { b.classList.remove('d-none'); } }
            status('Pick a song from the list, create a New one, or try Guided for a step-by-step start.');
            refreshSaveState();
        }
        async function discardDraftFromButton() {
            if (!currentDraft) { return; }
            if (!draftIsDirty(currentDraft)) { closeDraft(); return; }
            await guardAction(async () => { closeDraft(); });   // Save / Discard / Stay; closeDraft does nothing if the draft was just saved
        }

        function discardPending() {
            if (currentDraft) { closeDraft(); return; }
            const id = currentSongId;
            pendings.forEach((pw) => pw.discard());
            lastFailed = 0;
            dropDraft(id);
            refreshSaveState();
        }

        registerSource({
            id: 'editor-v2', kind: 'editor', label: 'Song editor',
            isDirty: () => isDirty(),
            save: () => saveNow(),
            discard: () => discardPending(),
        });
        armDocument(document, window, { toast: (m) => toast(m, 'info'), userId: savePolicy.userId, storage: draftStorage });

        /** Offer back a private copy kept in this browser. Restore puts the changes back as unsaved edits; it never saves. */
        function offerDraft(id) {
            if (!draftStorage || !savePolicy.userId) { return; }
            const d = readDraft(draftStorage, savePolicy.userId, 'song', id);
            if (!d || !d.entries.length) { return; }
            const clash = pendings.flatMap((pw) => pw.conflicts(d.entries));
            const f = formatInstant(d.savedAt / 1000, { style: 'readable' });
            const bar = document.createElement('div');
            bar.id = 'v2-draft-banner';
            bar.className = 'alert alert-warning d-flex flex-wrap gap-2 align-items-center py-2 small';
            bar.setAttribute('role', 'status');
            const text = document.createElement('span');
            text.textContent = 'You have unsaved changes from ' + (f ? f.text : 'earlier') + ' on this device.'
                + (clash.length ? ' Restoring will overwrite changes made since: ' + clash.join(', ') + '.' : '');
            const restore = document.createElement('button');
            restore.type = 'button'; restore.className = 'btn btn-sm btn-primary'; restore.textContent = 'Restore';
            const del = document.createElement('button');
            del.type = 'button'; del.className = 'btn btn-sm btn-outline-secondary'; del.textContent = 'Delete';
            restore.addEventListener('click', () => {
                pendings.forEach((pw) => pw.restore(d.entries));
                bar.remove();
                refreshSaveState();
                toast('Restored. Nothing is saved until you press Save.', 'info');
            });
            del.addEventListener('click', () => { dropDraft(id); bar.remove(); });
            bar.append(text, restore, del);
            statusEl.insertAdjacentElement('afterend', bar);
        }

        function teardownTabs() {
            teardowns.forEach((fn) => { try { if (typeof fn === 'function') { fn(); } } catch (_e) {} });
            teardowns = [];
            linkedSongs.clear();   // #2441 — the line belongs to the song being left
            flushers = [];   // #1846 — same reset-on-remount lifecycle as teardowns above
            pendings = [];   // #2287 — same lifecycle
            setPendingHost(null);   // #2287 P8
            if (draftTimer !== null) { clearTimeout(draftTimer); draftTimer = null; }   // a switch must not write the OLD song's draft late
            const old = document.getElementById('v2-draft-banner'); if (old) { old.remove(); }
            /* #2287 P9 — the new-song draft's panels and the "Save the song first" notes live in the same panes. */
            if (draftPanel) { try { draftPanel.teardown(); } catch (_e) {} }
            if (removePlaceholders) { try { removePlaceholders(); } catch (_e) {} removePlaceholders = null; }
        }
        /* #1679 — a songbook change re-keys the SongId server-side, so the id the
           tabs, the ?song= URL and the sidebar hold is dead the instant the move
           lands. Re-open under the new id: sidebar.refresh() re-pulls the index so
           the row shows the new id, loadSong() tears the tabs down, re-hydrates the
           store and history-replaces the URL. Passed to every tab as a callback
           (metadata-tab.js is the only caller today) rather than dispatched as a
           DOM event — no event-name literal to keep in sync (rule #35 / #1581). */
        function onSongIdChange(previousId, newId) {
            if (!newId || newId === previousId) { return; }
            status('Moved songbook — this song is now ' + newId + '.', 'success');
            try { sidebar.refresh(); } catch (_e) {}
            /* #2287 P7 — nothing is flushed first any more: the songbook move and number change are
               the LAST phase of Save, so every content and registry change was already sent under
               the old id, and only an identity entry that is still queued is dropped by the re-open. */
            loadSong(newId, { force: true });
        }

        function mountTabs(songId) {
            /* #1679 H1 — getSongbooks is the sidebar's songbook list (the one the
               New-song modal already uses), handed to the metadata tab so its
               songbook control is a closed <select> rather than a free-text box
               whose every keystroke pause re-keyed the song. Since #1679 A2 that
               list is the REAL catalogue from load_index, so a book with no songs
               yet is still a legal move target.

               whenSongbooksReady is the other half, and the arrow alone was NOT
               it: an earlier comment here claimed the arrow made the list
               "resolve at RENDER time", which is true and useless, because
               render() only runs when the `song` store slice changes and there is
               exactly ONE production `store.set('song', …)` — immediately before
               mountTabs(). The sidebar fetches its index in parallel, so a deep
               link (?song=…) reliably mounted the tabs first and the select froze
               holding one option. sidebar.whenLoaded() resolves once the index has
               landed OR failed, and the tab re-fills its options then. */
            const ctx = {
                store, api: editorApi, songId, toast, onSongIdChange, isDirty,
                getSongbooks: () => sidebar.getSongbooks(),
                whenSongbooksReady: () => sidebar.whenLoaded(),
                /* #1608 — the counterparts panel's add-by-SongId datalist reads
                   the sidebar's already-loaded slim index rather than fetching
                   its own copy (mirrors getSongbooks() above; sidebar.js's
                   getAllSongs() is the read-only accessor). */
                getSongs: () => sidebar.getAllSongs(),
                /* #1846 — a tab with a pending debounced save calls this ONCE at
                   mount time to hand back a "flush me now" function; the Save
                   button's click handler (below, wired once — not inside
                   mountTabs()) awaits every registered flusher. Pushes onto the
                   CURRENT `flushers` array by closure, so it's always the live
                   array for whichever song is presently mounted. */
                registerFlush: (fn) => { if (typeof fn === 'function') { flushers.push(fn); } },
                /* #2287 — each tab's waiting list, plus the policy the lists obey. */
                registerPending: (pw) => { if (pw && typeof pw.size === 'function') { pendings.push(pw); } },
                pendingOptions: { policy: savePolicy, onChange: onPendingChange, onAutoSave: autoSave },
                /* #1601 / D-144 — the revisions tab asks Save / Discard / Stay before a restore replaces the song. */
                guardAction,
            };
            setPendingHost(ctx);   // #2287 P8: alternative titles and recording IDs (mounted from the Metadata tab) join the Save list
            teardowns = [
                mountStructureTab(byId('v2-structure'), ctx),
                /* #1627 item 2 — below the section cards, mirroring v1's own
                   placement (editor.js's arrangement editor sits under the
                   component list in the same Structure pane). */
                mountArrangementEditor(byId('v2-arrangement'), ctx),
                mountMetadataTab(byId('v2-metadata'), ctx),
                mountCreditsTab(byId('v2-credits'), ctx),
                mountLinksTab(byId('v2-links'), ctx),
                /* #1608 — counterparts (cross-book "same hymn" links + fuzzy
                   suggestions) mounts INTO the same Links pane, below the
                   external-links editor — one tab for "everything that
                   connects this song to other things", per the plan; no new
                   nav-tabs entry. */
                mountCounterpartsPanel(byId('v2-counterparts'), ctx),
                /* #1601 / D-144 — the same hymn in other languages (translation links). */
                mountTranslationsPanel(byId('v2-translations'), ctx),
                mountTagsTab(byId('v2-tags'), ctx),
                mountMediaTab(byId('v2-media'), ctx),
                mountPreviewTab(byId('v2-preview'), ctx),
                mountRevisionsTab(byId('v2-revisions'), ctx),
                mountReflowModal(byId('v2-reflow-btn'), ctx),
                mountExportMenu(byId('v2-export-menu'), ctx),
            ];
        }

        /* Load-on-select: tear down the current song's tabs, re-hydrate the store
           from load_song, remount for the new song. No full page reload. */
        async function loadSong(id, o) {
            if (!id) { return; }
            /* #2287 / D-024 — anything still waiting for Save is NOT sent behind the
               person's back. Ask first: Save, Discard or Stay. `force` is for the
               callers that have already dealt with it (after the question, or the
               re-key below). */
            if (!(o && o.force) && isDirty()) {
                const ran = await guardAction(() => loadSong(id, { force: true }));
                if (!ran && currentSongId) { sidebar.setActive(currentSongId); }
                else if (!ran && currentDraft) { sidebar.setActiveDraft(currentDraft.id); }
                return;
            }
            const seq = ++loadSeq;
            status('Loading…');
            try {
                const data = await editorApi.loadSong(id);
                if (seq !== loadSeq) { return; }   // a newer load/delete superseded this — drop the stale result
                leaveDraft();   // #2287 P9 — before teardownTabs(), which stops the draft's private-copy timer
                teardownTabs();
                store.set('song', data.song || {});
                store.set('components', (data.components || []).map((c, i) => Object.assign({ _key: 'c' + i + '_' + (c.id || 'x') }, c)));
                store.set('credits', data.credits || {});
                store.set('copyrightHolders', data.copyrightHolders || []);
                store.set('songbookMaxNumber', data.songbookMaxNumber || 0);
                /* #2486 — kept with the book they were read for, so a book changed on screen does not borrow them. */
                store.set('songbookDetails', {
                    abbr: (data.song || {}).SongbookAbbr || '',
                    songbookName: data.songbookName || '',
                    songbookDisplayAbbr: data.songbookDisplayAbbr || '',
                    songbookPublisher: data.songbookPublisher || '',
                    songbookYear: data.songbookYear || '',
                });
                store.set('songbookIsOfficial', !!data.songbookIsOfficial);
                store.set('musicDetails', data.musicDetails || null);
                store.set('tags', data.tags || []);
                store.set('links', data.links || []);
                store.set('media', data.media || []);
                /* #1627 item 3 — api2 load_song already returns these top-level
                   (see api2.php's load_song case); this shell used to drop them
                   on the floor, which is the ONE thing blocking the v2 Structure
                   tab's per-line enrichment panel from having anything to show. */
                store.set('lineTranslations', data.lineTranslations || []);
                store.set('lineAnnotations', data.lineAnnotations || []);
                /* #2073 commit 7 — the "who sings this line" bulk payload
                   (parts/lineAssignments/spans/rounds, `ready`/`spansReady`/
                   `roundsReady` gates), api2.php's `load_song` sidecar
                   right next to `lineAnnotations` above (see that case's
                   own doc-comment). `null` before the first load and on a
                   response that somehow omits the key — voices-panel.js's
                   own `vp()` already degrades a non-object slice to the
                   all-empty, `ready:false` shape, so this never has to
                   guess a default shape here. */
                store.set('vocalParts', data.vocalParts || null);
                /* #1769 P4 — the songbook's default rights keys, a prefill HINT
                   for the Metadata tab's rights panel (D4). null on an
                   un-migrated install, so the panel simply shows no hint. */
                store.set('songbookRightsDefaults', data.songbookRightsDefaults || null);
                /* #2280 — who confirmed each public-domain tick (null when the install has no migration). */
                store.set('pdConfirmation', data.pdConfirmation || null);
                /* #1783 — a not-yet-assigned duplicate lives in the hidden staging
                   book; the Metadata tab reads this to render the Songbook + Number
                   fields EMPTY (the "Assign to songbook" panel). */
                store.set('pendingDuplicate', !!data.isPendingDuplicate);
                currentSongId = id;
                lastSavedAt = null; lastFailed = 0;
                mountTabs(id);
                refreshSaveState();
                offerDraft(id);
                try { history.replaceState(null, '', '?song=' + encodeURIComponent(id)); } catch (_e) {}
                sidebar.setActive(id);
                /* #1783 — the Duplicate button acts on the open song, so reveal it now. */
                { const dupBtn = byId('v2-duplicate-btn'); if (dupBtn) { dupBtn.classList.remove('d-none'); } }
                /* #1846 — the Save button acts on the open song too; enable it now
                   (it starts `disabled` — meaningless with nothing loaded). */
                { const saveBtn = byId('v2-save-btn'); if (saveBtn) { saveBtn.disabled = false; } }
                if (data.isPendingDuplicate) {
                    status('Duplicated song — assign it a songbook and number (both are empty) on the Metadata tab, then it becomes a new song. Edit anything first.', 'success');
                } else {
                status('Editing "' + ((data.song && data.song.Title) || id) + '" — '
                    + (savePolicy.autoSave
                        ? 'changes save by themselves after ' + Math.round(savePolicy.delayMs / 1000) + ' quiet seconds, or press Save.'
                        : 'press Save (or Ctrl/Cmd+S) to save your changes.'), 'success');
                }
                consumeInitialTab();   /* #1628 — after mountTabs(), so the pane has content */
            } catch (e) {
                if (seq !== loadSeq) { return; }   // don't surface a stale error after a newer switch
                status('Load failed: ' + e.message, 'danger');
            }
        }

        const bulkBar = byId('v2-bulk-bar');
        const bulkCount = byId('v2-bulk-count');
        function onSelChange(n) {
            bulkBar.classList.toggle('d-none', n === 0);
            bulkCount.textContent = n + ' song' + (n === 1 ? '' : 's') + ' selected';
        }
        /* #1845 — below lg the song list is a responsive-offcanvas drawer;
           picking a song must dismiss it or the editor stays hidden behind it.
           Gated on .show so it's a no-op on desktop (or when the drawer is
           already closed). Global window.bootstrap, same as the Tab/Modal usage
           elsewhere on this page — never a module import. */
        function hideSidebarPanel() {
            const el = byId('v2-sidebar-panel');
            if (!el || !el.classList.contains('show')) { return; }
            if (window.bootstrap && window.bootstrap.Offcanvas) {
                window.bootstrap.Offcanvas.getOrCreateInstance(el).hide();
            }
        }
        /* Rotating a tablet from portrait (<992px, drawer open) to landscape
           (>=992px) can strand Bootstrap's JS-inserted backdrop; hide-on-cross
           cleans it up. The 992 MUST match the .offcanvas-lg breakpoint. */
        try { window.matchMedia('(min-width: 992px)').addEventListener('change', (e) => { if (e.matches) { hideSidebarPanel(); } }); } catch (_e) {}

        const sidebar = mountSidebar(byId('v2-sidebar'), {
            api: editorApi, toast, onSelect: (id) => { hideSidebarPanel(); loadSong(id); }, onSelectionChange: onSelChange,
            /* #2287 P9 — unsaved new songs listed above the saved ones: open one, or delete it (after asking when it holds typed work). */
            onSelectDraft: async (id) => {
                const d = knownDrafts.get(id);
                if (!d || (currentDraft && currentDraft.id === id)) { return; }
                hideSidebarPanel();
                const ran = await openDraft(d);
                if (!ran) { if (currentSongId) { sidebar.setActive(currentSongId); } else if (currentDraft) { sidebar.setActiveDraft(currentDraft.id); } }
            },
            onDeleteDraft: async (id) => {
                const d = knownDrafts.get(id);
                if (!d) { return; }
                if (draftIsDirty(d) && !(await confirmDialog({ title: 'Delete this unsaved song?', body: 'It has not been saved anywhere except this browser. Deleting it cannot be undone.', confirmLabel: 'Delete' }))) { return; }
                if (currentDraft && currentDraft.id === id) { closeDraft(); } else { dropDraftRecord(d); }
            },
        });
        /* #2287 P9 — unsaved new songs kept in this browser from an earlier visit (only this person's, only the new-song ones). */
        try {
            if (draftStorage && savePolicy.userId) {
                listDrafts(draftStorage, savePolicy.userId).filter((x) => x.scope === 'song' && String(x.record).startsWith('new:')).forEach((x) => {
                    const e = x.draft && Array.isArray(x.draft.entries) ? x.draft.entries[0] : null;
                    const d = e ? normaliseStoredDraft(e.value) : null;
                    if (d) { knownDrafts.set(d.id, d); }
                });
                syncDraftRows();
            }
        } catch (_e) { /* a damaged private copy must never stop the editor opening */ }

        /* #1997 — guided "New song" wizard. Mounted ONCE here (boot-level,
           like mountSidebar() immediately above — NOT inside mountTabs(),
           which re-runs per open song). ctx hands the wizard the SAME
           sidebar accessors + loadSong the manual New-song handler and
           runPrefill() already use below — it makes no server call this
           file doesn't already make elsewhere. */
        mountNewSongWizard({
            api: editorApi,
            getSongbooks: () => sidebar.getSongbooks(),
            whenSongbooksReady: () => sidebar.whenLoaded(),
            findByBookAndNumber: (abbr, num) => sidebar.findByBookAndNumber(abbr, num),
            openDraft: (seed) => openDraft(seed),   // #2287 P9 — the wizard opens a draft; the first Save makes the song
            loadSong: (id) => loadSong(id),
            toast,
            status,
        });

        /* ---- bulk actions (multi-select) ---- */
        byId('v2-bulk-clear').addEventListener('click', () => sidebar.clearSelection());
        byId('v2-bulk-verify').addEventListener('click', async () => {
            const ids = sidebar.getSelectedIds();
            if (!ids.length) { return; }
            try {
                await editorApi.bulkVerify(ids, true);
                toast('Marked ' + ids.length + ' song(s) verified.', 'success');
                sidebar.clearSelection();
            } catch (e) { toast('Bulk verify failed: ' + e.message, 'danger'); }
        });
        byId('v2-bulk-tag').addEventListener('click', async () => {
            const ids = sidebar.getSelectedIds();
            if (!ids.length) { return; }
            const name = window.prompt('Tag to add to ' + ids.length + ' selected song(s):', '');
            if (name === null || name.trim() === '') { return; }
            try {
                const r = await editorApi.bulkTagAttach(ids, name.trim());
                toast('Tagged ' + (r.attached || 0) + ' of ' + ids.length + ' song(s) with "' + (r.tag ? r.tag.name : name.trim()) + '".', 'success');
                sidebar.clearSelection();
            } catch (e) { toast('Bulk tag failed: ' + e.message, 'danger'); }
        });

        /* Remove a tag from the selection — the other half of bulk tagging.
           v1's single `bulk_tag` action took add[] AND remove[]; v2 shipped only
           attach, so a curator who bulk-tagged 200 songs with the wrong tag had
           no way back except one song at a time. The server side landed in
           `33f583e1`; this button is what makes it reachable.

           Detaching a tag nothing carries is a successful no-op server-side, so
           `detached: 0` is reported as an outcome ("none of them had it"), not
           an error — the curator's intent is satisfied either way. */
        byId('v2-bulk-untag').addEventListener('click', async () => {
            const ids = sidebar.getSelectedIds();
            if (!ids.length) { return; }
            const name = window.prompt('Tag to remove from ' + ids.length + ' selected song(s):', '');
            if (name === null || name.trim() === '') { return; }
            try {
                const r = await editorApi.bulkTagDetach(ids, name.trim());
                const n = r.detached || 0;
                const label = (r.tag && r.tag.name) ? r.tag.name : name.trim();
                toast(n === 0
                    ? 'None of the ' + ids.length + ' selected song(s) had the tag "' + label + '".'
                    : 'Removed "' + label + '" from ' + n + ' of ' + ids.length + ' song(s).',
                    n === 0 ? 'info' : 'success');
                sidebar.clearSelection();
            } catch (e) { toast('Bulk untag failed: ' + e.message, 'danger'); }
        });

        /* ---- bulk move / delete / export (#1628 item 3) ----
           The two remaining bulk actions v1 had that v2 shipped without,
           plus a bulk Export the old editor never had at all. Both bulkMove
           and bulkDelete answer PER-SONG verdicts (never all-or-nothing —
           see api2.php's doc-block), so a partial failure on a 300-song
           batch is visible rather than a single opaque error. */

        const bulkResultModalEl = byId('v2-bulk-result-modal');
        const bulkResultModal = (window.bootstrap && window.bootstrap.Modal) ? new window.bootstrap.Modal(bulkResultModalEl) : null;

        /**
         * Word one `failed[]` entry ({id,error,status}) for the shared result
         * modal. Branches on `status` — the CONTRACT (rule #35) — never on
         * the server's exact sentence, so a reworded error message can never
         * silently degrade this to a blank/confusing line.
         */
        function bulkFailureWording(f) {
            if (f.status === 404) { return 'not found (may already be gone)'; }
            if (f.status === 409) { return 'not available on this install yet (needs a migration)'; }
            return f.error || ('failed (HTTP ' + (f.status || '?') + ')');
        }
        function showBulkFailures(title, failed) {
            byId('v2-bulk-result-title').textContent = title;
            const list = byId('v2-bulk-result-list');
            list.innerHTML = '';
            (failed || []).forEach((f) => {
                const li = document.createElement('li');
                li.textContent = f.id + ' — ' + bulkFailureWording(f);
                list.appendChild(li);
            });
            if (bulkResultModal) { bulkResultModal.show(); }
        }

        /* ---- bulk move ---- */
        const bulkMoveModalEl = byId('v2-bulk-move-modal');
        const bulkMoveModal = (window.bootstrap && window.bootstrap.Modal) ? new window.bootstrap.Modal(bulkMoveModalEl) : null;
        byId('v2-bulk-move').addEventListener('click', () => {
            const ids = sidebar.getSelectedIds();
            if (!ids.length) { return; }
            byId('v2-bulk-move-count').textContent = ids.length + ' song' + (ids.length === 1 ? '' : 's') + ' selected.';
            const sel = byId('v2-bulk-move-songbook');
            sel.innerHTML = '';
            sidebar.getSongbooks().forEach((b) => {
                const o = document.createElement('option');
                o.value = b.abbr;
                o.textContent = b.name + ' (' + b.abbr + ')';
                sel.appendChild(o);
            });
            byId('v2-bulk-move-err').textContent = '';
            if (bulkMoveModal) { bulkMoveModal.show(); }
        });
        byId('v2-bulk-move-go').addEventListener('click', async () => {
            const ids = sidebar.getSelectedIds();
            const target = byId('v2-bulk-move-songbook').value;
            const errEl = byId('v2-bulk-move-err');
            errEl.textContent = '';
            if (!ids.length) { return; }
            if (!target) { errEl.textContent = 'Pick a songbook.'; return; }
            try {
                const r = await editorApi.bulkMove(ids, target);
                if (bulkMoveModal) { bulkMoveModal.hide(); }
                const movedN = (r.moved || []).length;
                const failedN = (r.failed || []).length;
                toast(
                    'Moved ' + movedN + ' of ' + ids.length + ' song(s) to ' + target + '.'
                        + (failedN ? ' ' + failedN + ' failed.' : ''),
                    failedN ? 'danger' : 'success'
                );
                /* #1628/A2 — option B RE-KEYS every moved SongId, so every id
                   still in the selection is now stale. Clear it AND refresh
                   the slim index UNCONDITIONALLY (not only on full success):
                   a stale sidebar showing dead ids after a re-key is a
                   silent data hazard, not a cosmetic one. */
                sidebar.clearSelection();
                try { await sidebar.refresh(); } catch (_e) {}
                if (failedN) { showBulkFailures('Some songs could not be moved', r.failed); }
            } catch (e) {
                errEl.textContent = e.message;
            }
        });

        /* ---- bulk delete ---- */
        byId('v2-bulk-delete').addEventListener('click', async () => {
            const ids = sidebar.getSelectedIds();
            if (!ids.length) { return; }
            if (!(await confirmDialog({
                body: 'Delete ' + ids.length + ' selected song(s)?\n\n'
                    + 'They move to Deleted songs — restorable from /manage/deleted-songs; nothing is permanently removed.',
                confirmLabel: 'Delete',
            }))) { return; }
            try {
                const r = await editorApi.bulkDelete(ids);
                const deletedN = (r.deleted || []).length;
                const failedN = (r.failed || []).length;
                toast(
                    'Deleted ' + deletedN + ' of ' + ids.length + ' song(s).'
                        + (failedN ? ' ' + failedN + ' failed.' : ''),
                    failedN ? 'danger' : 'success'
                );
                sidebar.clearSelection();
                try { await sidebar.refresh(); } catch (_e) {}
                if (failedN) { showBulkFailures('Some songs could not be deleted', r.failed); }
            } catch (e) {
                toast('Bulk delete failed: ' + e.message, 'danger');
            }
        });

        /* ---- bulk export ----
           Bounded by construction: the selection can never exceed the
           sidebar's own RENDER_CAP (300, sidebar.js), and the songs are
           asked for 50 at a time, each read on its own — never a corpus or
           whole-songbook read (rule #17). */
        const bulkExportModalEl = byId('v2-bulk-export-modal');
        const bulkExportModal = (window.bootstrap && window.bootstrap.Modal) ? new window.bootstrap.Modal(bulkExportModalEl) : null;

        /* "openSong" -> "Open Song" — a GENERIC camelCase -> Title Case
           transform, not a typed format list: the picker's options come
           from window.iHymnsFormatExport's OWN keys, never a name list this
           file invents (mirrors format-export.js's own key set — never a
           second copy of it). */
        function prettyFormatKey(key) {
            return String(key).replace(/([a-z0-9])([A-Z])/g, '$1 $2').replace(/^./, (c) => c.toUpperCase());
        }

        byId('v2-bulk-export').addEventListener('click', () => {
            const ids = sidebar.getSelectedIds();
            if (!ids.length) { return; }
            byId('v2-bulk-export-count').textContent = ids.length + ' song' + (ids.length === 1 ? '' : 's') + ' selected.';
            const sel = byId('v2-bulk-export-format');
            sel.innerHTML = '';
            const fmt = (window.iHymnsFormatExport && typeof window.iHymnsFormatExport === 'object') ? window.iHymnsFormatExport : {};
            Object.keys(fmt)
                .filter((k) => k !== '_internal' && fmt[k] && typeof fmt[k].exportSongbook === 'function')
                .forEach((k) => {
                    const o = document.createElement('option');
                    o.value = k;
                    o.textContent = experimentalLabel(prettyFormatKey(k), k);
                    sel.appendChild(o);
                });
            /* "Every detail" (D-174) is not one of the shared formats: it is the whole record, for keeping. */
            const all = document.createElement('option');
            all.value = 'every-detail';
            all.textContent = 'Every detail (JSON; cannot be imported)';
            sel.appendChild(all);
            byId('v2-bulk-export-progress').textContent = '';
            const errEl = byId('v2-bulk-export-err');
            errEl.textContent = sel.options.length ? '' : 'No bulk-capable export format is loaded.';
            const progress = byId('v2-bulk-export-progress');
            mountSlideLines(progress.parentElement, { before: progress });
            if (bulkExportModal) { bulkExportModal.show(); }
        });

        byId('v2-bulk-export-go').addEventListener('click', async () => {
            const ids = sidebar.getSelectedIds();
            const key = byId('v2-bulk-export-format').value;
            const progressEl = byId('v2-bulk-export-progress');
            const errEl = byId('v2-bulk-export-err');
            errEl.textContent = '';
            if (!ids.length || !key) { return; }
            const everyDetail = key === 'every-detail';
            const fmt = window.iHymnsFormatExport && window.iHymnsFormatExport[key];
            if (!everyDetail && (!fmt || typeof fmt.exportSongbook !== 'function')) { errEl.textContent = 'That format is not available.'; return; }

            const goBtn = byId('v2-bulk-export-go');
            goBtn.disabled = true;
            /* #2439 — the songs come from the server's export read (at most 50 a time), which leaves out
               what this account may not export and takes the music off words-only songs. */
            progressEl.textContent = 'Loading ' + ids.length + ' songs…';
            let got;
            try {
                got = await exportSongsFor(ids, { details: everyDetail });
            } catch (e) {
                progressEl.textContent = '';
                errEl.textContent = e.message;
                return;
            } finally {
                goBtn.disabled = false;
            }
            const songs  = got.songs;
            const failed = got.checked ? [] : got.leftOut.songs.map((s) => ({ id: s.id, error: 'could not be read' }));
            if (got.checked && got.leftOut.count) {
                const titles = {};
                sidebar.getAllSongs().forEach((s) => { titles[s.id] = s.title; });
                if (!(await showLeftOut(got.leftOut, { total: ids.length, kept: songs.length, titles: titles }))) {
                    progressEl.textContent = '';
                    return;
                }
            }

            if (!songs.length) {
                progressEl.textContent = '';
                errEl.textContent = 'None of the selected songs could be loaded.';
                return;
            }
            try {
                /* Lines per slide, from the box in this modal (#2569). */
                const slides = await slideLinesFor(byId('v2-bulk-export-progress').parentElement);
                let r;
                if (everyDetail) {
                    r = everyDetailFile(songs, sidebar.getAllSongs(), sidebar.getSongbooks(), new Date().toISOString().slice(0, 10));
                    downloadEveryDetail(r);
                } else {
                    r = fmt.exportSongbook(songs, { maxLinesPerSlide: slides.lines, slideLeftover: slides.leftover });
                }
                progressEl.textContent = '';
                if (bulkExportModal) { bulkExportModal.hide(); }
                toast(
                    'Exported ' + r.filename + ' (' + songs.length + ' song(s))'
                        + (failed.length ? ', ' + failed.length + ' skipped' : '') + '.'
                        + (slideLinesNote(key, slides) ? ' ' + slideLinesNote(key, slides) : ''),
                    failed.length ? 'danger' : 'success'
                );
                if (failed.length) { showBulkFailures('Some songs could not be loaded for export', failed); }
            } catch (e) {
                progressEl.textContent = '';
                errEl.textContent = 'Export failed: ' + e.message;
            }
        });

        /* ---- whole-songbook export (#1601 D) ---- */
        const bookExportModalEl = byId('v2-book-export-modal');
        const bookExportModal = (window.bootstrap && window.bootstrap.Modal) ? new window.bootstrap.Modal(bookExportModalEl) : null;
        const fillSelect = (sel, pairs) => {
            sel.innerHTML = '';
            pairs.forEach(([value, label]) => {
                const o = document.createElement('option');
                o.value = value;
                o.textContent = label;
                sel.appendChild(o);
            });
        };
        byId('v2-book-export').addEventListener('click', async () => {
            await sidebar.whenLoaded();
            fillSelect(byId('v2-book-export-book'), sidebar.getSongbooks().map((b) => [b.abbr, b.name + ' (' + b.abbr + ')']));
            fillSelect(byId('v2-book-export-format'), bookExportFormats());
            const open = (store.get('song') || {}).SongbookAbbr;
            if (open) { byId('v2-book-export-book').value = open; }
            byId('v2-book-export-progress').textContent = '';
            byId('v2-book-export-err').textContent = '';
            /* The ProPresenter choices, under the format list (#2296). */
            const formatList = byId('v2-book-export-format');
            mountSlideLines(formatList.parentElement);
            mountPp7Options(formatList.parentElement, { showFor: { select: formatList, value: 'proPresenter7' } });
            if (bookExportModal) { bookExportModal.show(); }
        });
        byId('v2-book-export-go').addEventListener('click', async () => {
            const abbr = byId('v2-book-export-book').value;
            const key = byId('v2-book-export-format').value;
            if (!abbr || !key) { return; }
            const book = sidebar.getSongbooks().find((b) => b.abbr === abbr) || {};
            const goBtn = byId('v2-book-export-go');
            const errEl = byId('v2-book-export-err');
            errEl.textContent = '';
            goBtn.disabled = true;
            byId('v2-book-export-progress').textContent = 'Preparing the export…';
            try {
                const songCount = sidebar.getAllSongs().filter((s) => (s.songbook || s.SongbookAbbr) === abbr).length;
                const slides = await slideLinesFor(byId('v2-book-export-format').parentElement);
                const done = await exportWholeSongbook({ api: editorApi, abbr: abbr, name: book.name || abbr, key: key, songCount: songCount, toast: toast, slides: slides });
                if (done && bookExportModal) { bookExportModal.hide(); }
            } catch (e) {
                errEl.textContent = 'Export failed: ' + e.message;
            } finally {
                goBtn.disabled = false;
                byId('v2-book-export-progress').textContent = '';
            }
        });

        /* ---- resizable sidebar (#1193) — drag the grip; width persists ----
           #1845 — retargeted from #v2-sidebar (the inner mount div, now sized
           by its offcanvas-body flex parent) to #v2-sidebar-panel (the actual
           flex item in #v2-shell). The saved width still lands as an INLINE
           flex-basis on that item, which wins over admin.css's `flex: 0 0
           300px` default at >=lg (inline style beats a stylesheet rule of
           equal specificity) — and is simply inert below lg, where the grip
           itself is `d-none` so these listeners can never fire in the first
           place (verified: grip has zero hit-area while hidden). */
        (function () {
            const aside = byId('v2-sidebar-panel');
            const grip = byId('v2-grip');
            const KEY = 'ihymns_editor_sidebar_w';
            const clampW = (w) => Math.max(200, Math.min(w, Math.round(window.innerWidth * 0.6)));
            const saved = parseInt(window.localStorage.getItem(KEY), 10);
            if (!isNaN(saved) && saved > 0) { aside.style.flexBasis = clampW(saved) + 'px'; }
            let dragging = false;
            grip.addEventListener('mousedown', (e) => { dragging = true; e.preventDefault(); document.body.style.userSelect = 'none'; });
            window.addEventListener('mousemove', (e) => {
                if (!dragging) { return; }
                aside.style.flexBasis = clampW(e.clientX - aside.getBoundingClientRect().left) + 'px';
            });
            window.addEventListener('mouseup', () => {
                if (!dragging) { return; }
                dragging = false;
                document.body.style.userSelect = '';
                const w = parseInt(aside.style.flexBasis, 10);
                if (!isNaN(w)) { try { window.localStorage.setItem(KEY, String(w)); } catch (_e) {} }
            });
        })();

        /* ---- New song ---- */
        const newModal = (window.bootstrap && window.bootstrap.Modal) ? new window.bootstrap.Modal(byId('v2-new-modal')) : null;
        byId('v2-new-btn').addEventListener('click', () => {
            const sel = byId('v2-new-songbook');
            sel.innerHTML = '';
            const books = sidebar.getSongbooks();
            if (!books.length) {
                const o = document.createElement('option');
                o.value = ''; o.textContent = '(song list still loading…)';
                sel.appendChild(o);
            } else {
                books.forEach((b) => {
                    const o = document.createElement('option');
                    o.value = b.abbr;
                    o.textContent = b.name + ' (' + b.abbr + ')';
                    sel.appendChild(o);
                });
            }
            byId('v2-new-title').value = '';
            byId('v2-new-err').textContent = '';
            if (newModal) { newModal.show(); }
        });
        byId('v2-new-create').addEventListener('click', async () => {
            const sb = byId('v2-new-songbook').value;
            const title = byId('v2-new-title').value.trim();
            const errEl = byId('v2-new-err');
            errEl.textContent = '';
            if (!sb) { errEl.textContent = 'Pick a songbook.'; return; }
            /* #2287/#2288 P9 — opens a DRAFT. Nothing is made in the database until the first Save.
               openDraft() asks about unsaved work in the open song first (Save / Discard / Stay). */
            try {
                if (await openDraft({ songbook: sb, title: title })) { if (newModal) { newModal.hide(); } }
            } catch (e) {
                errEl.textContent = e.message;
            }
        });

        /* ---- Duplicate current song (#1783) ----
           Copies the open song into the hidden staging book and re-opens the
           duplicate, which the Metadata tab shows with empty Songbook + Number.
           A confirm converts a navigation (or a click) into intent — the
           `?duplicate=` deep-link below routes through the SAME function, so a
           forced top-level navigation can't silently mint rows. */
        async function runDuplicate(sourceId) {
            if (!sourceId) { return; }
            if (!(await confirmDialog({ body: 'Duplicate this song as a starting point for a new songbook?\n\nThe copy opens with an empty Songbook and Song number for you to set, and you can change anything before saving it as a new song.', confirmLabel: 'Duplicate', danger: false }))) { return; }
            if (!(await guardAction(async () => {}))) { return; }   // #2287 — unsaved work in the open song: Save / Discard / Stay first
            status('Duplicating…');
            try {
                const res = await editorApi.duplicateSong(sourceId);
                try { sidebar.refresh(); } catch (_e) {}
                loadSong(res.songId);
            } catch (e) {
                status('Could not duplicate: ' + e.message, 'danger');
            }
        }
        byId('v2-duplicate-btn').addEventListener('click', () => { runDuplicate(currentSongId); });

        /* ---- Manual Save (#1846) ----
           ELI5: edits wait until you press this (or Ctrl/Cmd+S), unless an
           admin switched auto-save on (#2287, D-024); it sends what is waiting
           and tells you when it is done.

           Wired ONCE here (not inside mountTabs()) so the listener survives a
           song switch — it reads the CURRENT `flushers` array by closure on
           every click, which mountTabs()/teardownTabs() keep pointed at
           whichever song is presently mounted. Each registered flusher already
           settles (resolve, never reject — see each tab's own flushPending()),
           so the outer try/catch is a belt-and-braces guard against a flusher
           that somehow still throws, not the normal path.

           #1851 — flushPending() used to be fired purely for its side effect
           (`.catch(() => {})` swallowed EVERY outcome, success or failure)
           and this handler then reported "All changes saved." unconditionally
           — even when a flusher's inner save had already toasted a failure.
           The toast scrolled past unnoticed and the status bar lied. Each
           tab's flushPending() now RESOLVES TO THE COUNT of saves that
           failed during that flush (0 = all ok; see each tab's contract
           doc-comment on its own flushPending()), so this sums those counts
           and reports the real outcome instead of a fixed success string. */
        {
            const saveBtn = byId('v2-save-btn');
            if (saveBtn) {
                /* #2287 — one Save at a time (saveNow() joins the serial chain); it sends every
                   tab's waiting changes in mount order and reports the real outcome. */
                saveBtn.addEventListener('click', () => { saveNow().catch(() => {}); });
            }
        }

        /* ---- Delete current song ---- */
        byId('v2-delete-btn').addEventListener('click', async () => {
            if (!currentSongId) { toast(currentDraft ? 'This song is only a draft: use "Discard this draft".' : 'No song open to delete.', currentDraft ? 'info' : 'danger'); return; }
            const name = (store.get('song') && store.get('song').Title) || currentSongId;
            /* SOFT delete since #1694 — honest copy: the song is hidden and
               restorable; only the admin-only Purge on /manage/deleted-songs
               is permanent. */
            if (!(await confirmDialog({ body: 'Delete "' + name + '"?\n\nThis moves the song to Deleted songs: it disappears from the catalogue and every listing, but nothing is permanently removed. An admin can restore it — or permanently purge it — from /manage/deleted-songs.', confirmLabel: 'Delete' }))) { return; }
            const gone = currentSongId;
            loadSeq++;   // invalidate any in-flight loadSong so it can't repaint the deleted song
            try {
                await editorApi.deleteSong(gone);
                /* #1851 FIX #1 — discard (not flush) the deleted song's
                   pending edits: teardownTabs() runs BEFORE the next-song
                   load or the empty-list branch, so loadSong()'s own
                   top-of-function flush (see FIX #1's comment there) finds
                   `flushers` already reset to [] and has nothing stale left
                   to fire against a song that no longer exists. */
                dropDraft(gone);
                teardownTabs();
                sidebar.removeSong(gone);
                currentSongId = null;
                const next = sidebar.getFirstId();
                if (next) { loadSong(next); }
                else {
                    status('Song moved to Deleted songs (restorable). Create a New song, pick one, or try Guided for a step-by-step start.', 'success');
                    /* #1851 FIX #7 — loadSong() enables Save + reveals
                       Duplicate for the song it loads, but nothing reversed
                       that after deleting the LAST song: both stayed
                       active/visible with no song open to act on. */
                    { const b = byId('v2-save-btn'); if (b) { b.disabled = true; } }
                    { const d = byId('v2-duplicate-btn'); if (d) { d.classList.add('d-none'); } }
                }
            } catch (e) {
                toast('Delete failed: ' + e.message, 'danger');
            }
        });

        /**
         * Missing-Numbers prefill (#1680) — ?songbook=<ABBR> + ?number=N | #number=N
         *
         * ELI5: land ready to type lyrics for song N of book XX, instead of an
         * empty list and having to re-discover what to enter.
         *
         * The number may arrive as a query param OR as the FRAGMENT, because
         * missing-numbers.php emits the fragment form and the browser never
         * sends a fragment to the server — so PHP can pre-validate the songbook
         * but only JS can see the number. v1 accepts both shapes; so does this.
         *
         * If that (songbook, number) ALREADY exists, open it rather than
         * creating a duplicate. v1 checks this too, and it matters: Missing
         * Numbers is a list of gaps, and a gap that was filled since the page
         * was rendered would otherwise silently mint a second song on the same
         * number.
         *
         * Since #2287 P9 this opens a DRAFT carrying the number; the first Save sends the whole
         * draft to create_song_from_draft in one transaction (id, number and all).
         */
        const prefillBook = <?= json_encode($prefillBook) ?>;
        function prefillNumber() {
            const qs = <?= json_encode($prefillNum) ?>;
            if (qs) { return qs; }
            const hash = String(window.location.hash || '').replace(/^#/, '');
            const m = /^number=(\d+)$/.exec(hash);
            return m ? m[1] : '';
        }

        async function runPrefill(book, numStr) {
            const num = parseInt(numStr, 10);
            status('Preparing ' + book + ' ' + num + '…');

            /* Already exists? Open it — never mint a duplicate on the same number. */
            const existing = sidebar.findByBookAndNumber(book, num);
            if (existing) {
                status('Song ' + num + ' already exists in ' + book + ' — opening it.', 'success');
                loadSong(existing);
                return;
            }

            /* #2287 P9 — a draft, not a database row: the number is already on it, and the first
               Save makes the song (409 number_taken if somebody used the number meanwhile). */
            try {
                await openDraft({ songbook: book, number: num, title: '' });
            } catch (e) {
                status('Could not start ' + book + ' ' + num + ': ' + e.message, 'danger');
            }
        }

        /* ---- initial ---- */
        if (duplicateSource) {
            /* #1783 — cold ?duplicate= entry. runDuplicate() confirms first, then
               mints the copy and opens it (empty Songbook + Number on Metadata). */
            runDuplicate(duplicateSource);
        } else if (initialSongId) {
            loadSong(initialSongId);
        } else if (prefillBook && prefillNumber()) {
            /* Wait for the index: findByBookAndNumber and getSongbooks both need
               it, and mountSidebar's load() is async. */
            sidebar.whenLoaded().then(() => runPrefill(prefillBook, prefillNumber()));
        } else {
            status('Pick a song from the list, create a New one, or try Guided for a step-by-step start.');
        }
    </script>
    <?php $GLOBALS['_adminUnsavedSelfArmed'] = true; /* this page arms the unsaved-changes warning itself (#2288) */ ?>
    <?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
