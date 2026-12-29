<?php

declare(strict_types=1);

/**
 * iHymns — Shared Admin Footer
 *
 * Renders the same small copyright / version / Terms-Privacy strip
 * that lives at the bottom of the main app pages (index.php line
 * 911), adapted for the static layout of the /manage/ pages — no
 * fixed-position, no tab buttons, just the info line.
 *
 * USAGE:
 *   // Near the bottom of any /manage/*.php page (before </body>):
 *   require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php';
 */

/* Prevent direct access */
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/* Access area (#2419): when an old page is drawn inside /manage/access, the Access frame
   supplies the page frame, so this partial draws nothing. */
if (!empty($GLOBALS['_ihymnsAccessEmbed'])) {
    return;
}

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'infoAppVer.php';

/* Owner display contract: "iHymns v<MAJOR.MINOR.PATCH> ·
   build <commit-count> · <channel>" — channel ALWAYS shown on the admin
   footer, "Production" when Development.Status is NULL. Kept in lockstep
   with index.php's $versionDisplay by tests/test-versioning-pipeline.js
   (the " · build " literal + Build.Number read are asserted in BOTH files —
   rule #35: this comment is no longer the only thing holding them together).
   @see .claude/CLAUDE.md rule #46 (the full versioning contract) */
$_adminFooterVersion = 'iHymns v' . ($app['Application']['Version']['Number'] ?? '');
if (!empty($app['Application']['Version']['Build']['Number'])) {
    $_adminFooterVersion .= ' · build ' . $app['Application']['Version']['Build']['Number'];
}
$_adminFooterVersion .= ' · ' . ($app['Application']['Version']['Development']['Status'] ?? 'Production');
?>
<?php
/* Close the admin-layout flex wrapper opened by admin-nav.php (#460).
   Guarded: login.php / setup.php / editor/index.php call this footer
   without going through admin-nav.php, so the flag prevents closing
   containers that were never opened. */
if (!empty($GLOBALS['_adminLayoutOpen'])):
?>
    </main>
</div> <!-- /.admin-layout -->
<?php endif; ?>
<?php
/* Editor save policy (#2287, D-024): ONE JSON note read by js/modules/save-policy.js.
   ELI5: tells the browser whether auto-save is on for this site and how long it
   waits. JSON_HEX_* flags keep it safe inside a <script> element. Fails closed. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'editor_save_policy.php';
$_savePolicy = editorSavePolicy();
$_savePolicy['userId'] = (int)(($currentUser['id'] ?? 0));
?>
<script type="application/json" id="ihymns-save-policy"><?= json_encode($_savePolicy, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?></script>
<footer class="footer-info admin-footer-static" role="contentinfo">
    <small>
        <?= $app['Application']['Copyright']['Full'] ?? '' ?>
        &nbsp;|&nbsp;
        <?= htmlspecialchars($_adminFooterVersion) ?>
        &nbsp;|&nbsp;
        <a href="/terms" class="footer-link">Terms</a>
        &nbsp;|&nbsp;
        <a href="/privacy" class="footer-link">Privacy</a>
    </small>
</footer>

<!-- Bootstrap bundle — needed by the shared admin nav (hamburger
     offcanvas, brand dropdown, theme dropdown, user avatar dropdown)
     and any per-page modals. Loaded here so every /manage/* page
     picks it up regardless of whether the page template remembered.
     Sourced from APP_CONFIG['libraries']['bootstrap'] so the version
     stays in lock-step with head-libs.php (which loads the matching
     CSS). #527 closes the drift that previously had setup-database.php
     loading 5.3.6 CSS while this script loaded 5.3.3 JS. -->
<?php
    /* #1676 — emitted by the ONE shared helper, which the four bespoke-<head>
       pages (editor/index.php, editor2.php, import2.php, channel_gate.php) also
       call. Previously each of those hardcoded its own copy and drifted. */
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap_assets.php';
    echo ihymns_bootstrap_js_script();
?>

<?php
    /* Cross-page admin utilities — load AFTER Bootstrap so they can
       use bootstrap.Toast. Loaded on every /manage/* page so any
       surface that wants to fire a toast or wire duplicate-link
       detection just calls into window.iHymnsToast /
       window.iHymnsExtLinkDupeDetect without re-declaring the helper. */
    $_toastModulePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'toast.js';
    $_toastVersion = is_file($_toastModulePath) ? (string)filemtime($_toastModulePath) : '1';
    $_dupeModulePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'external-link-dupe-detect.js';
    $_dupeVersion = is_file($_dupeModulePath) ? (string)filemtime($_dupeModulePath) : '1';
?>
<script src="/js/modules/toast.js?v=<?= htmlspecialchars($_toastVersion, ENT_QUOTES) ?>"></script>
<script src="/js/modules/external-link-dupe-detect.js?v=<?= htmlspecialchars($_dupeVersion, ENT_QUOTES) ?>"></script>

<?php
    /* Persistent bulk-import progress widget (#676). Boots on every
       /manage/* page so a curator who started an import on
       /manage/editor and navigated to /manage/songbooks (or any
       other admin page) still sees the live progress. The module
       is idempotent: if no job is tracked in localStorage, it
       does nothing. */
    $_bulkImportModulePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'bulk-import-progress.js';
    $_bulkImportVersion = is_file($_bulkImportModulePath) ? (string)filemtime($_bulkImportModulePath) : '1';
?>
<script type="module">
    import { bootBulkImportProgressWidget }
        from '/js/modules/bulk-import-progress.js?v=<?= htmlspecialchars($_bulkImportVersion, ENT_QUOTES) ?>';
    bootBulkImportProgressWidget();
    /* iOS shows a pressed (:active) look only where something listens for touches (#2312). */
    document.addEventListener('touchstart', () => {}, { passive: true });
</script>

<?php
    /* #2290 / D-026 — show every <time data-ihymns-time> in the viewer's own
       time zone (UTC, labelled, when the zone cannot be read). One shared
       upgrader; storage stays UTC. */
    $_dtModulePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'utils' . DIRECTORY_SEPARATOR . 'datetime.js';
    $_dtVersion = is_file($_dtModulePath) ? (string)filemtime($_dtModulePath) : '1';
?>
<script type="module">
    import { installTimeUpgrader }
        from '/js/utils/datetime.js?v=<?= htmlspecialchars($_dtVersion, ENT_QUOTES) ?>';
    installTimeUpgrader(document);
</script>

<?php
    /* #2288 / #2289 / D-025 — ONE shared confirm and Save/Discard/Stay dialog.
       Exposes window.iHymnsConfirm for pages and modules that are not ES
       modules, and turns `data-confirm="…"` on forms, buttons and links into a
       proper dialog instead of the browser's native confirm(). */
    $_cdModulePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'utils' . DIRECTORY_SEPARATOR . 'confirm-dialog.js';
    $_cdVersion = is_file($_cdModulePath) ? (string)filemtime($_cdModulePath) : '1';
?>
<script type="module">
    import { confirmDialog, chooseDialog, installConfirmDelegation }
        from '/js/utils/confirm-dialog.js?v=<?= htmlspecialchars($_cdVersion, ENT_QUOTES) ?>';
    window.iHymnsConfirm = { confirm: confirmDialog, choose: chooseDialog };
    installConfirmDelegation(document);
</script>

<?php
    /* #2395 — shared "you were signed out" handling for admin scripts. Exposes
       window.iHymnsAdminFetch (a fetch() that reports a sign-out instead of
       treating the sign-in page as a successful answer). */
    $_afPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'utils' . DIRECTORY_SEPARATOR . 'admin-fetch.js';
    $_afVersion = is_file($_afPath) ? (string)filemtime($_afPath) : '1';
?>
<script type="module" src="/js/utils/admin-fetch.js?v=<?= htmlspecialchars($_afVersion, ENT_QUOTES) ?>"></script>

<?php
    /* #2289 / D-025 item 9 — Undo for deletes. Loaded on every admin page so the
       musician, tune and publisher pages and the shared links editor can call
       window.iHymnsUndo (a delete waits ten seconds with an Undo button). */
    $_udModulePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'undo-delete.js';
    $_udVersion = is_file($_udModulePath) ? (string)filemtime($_udModulePath) : '1';
?>
<script type="module" src="/js/modules/undo-delete.js?v=<?= htmlspecialchars($_udVersion, ENT_QUOTES) ?>"></script>

<?php
    /* #2288 / D-025 — arm the unsaved-changes warning ONCE per page, from this
       single place. It arms every form[data-unsaved] (data-unsaved="off" stays
       unarmed) and offers back local drafts on form[data-draft]. Runs after the
       confirm dialog above, which it uses for Save / Discard / Stay.
       The v2 editor arms itself with its own save source, so it sets
       $_adminUnsavedSelfArmed before requiring this footer and is skipped here
       (arming twice would register the page listeners twice).
       On the sign-in page after a sign-out (login.php sets
       $_adminClearDraftsOnLoad) every private draft kept in this browser is
       cleared, so the next person on a shared computer sees nothing. */
    $_selfArmed = !empty($GLOBALS['_adminUnsavedSelfArmed']) || !empty($_adminUnsavedSelfArmed);
    $_clearDrafts = !empty($GLOBALS['_adminClearDraftsOnLoad']) || !empty($_adminClearDraftsOnLoad);
    $_usModulePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'unsaved-changes.js';
    $_usVersion = is_file($_usModulePath) ? (string)filemtime($_usModulePath) : '1';
    $_ldModulePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'local-draft.js';
    $_ldVersion = is_file($_ldModulePath) ? (string)filemtime($_ldModulePath) : '1';
?>
<?php if ($_clearDrafts): ?>
<script type="module">
    import { clearAdminDrafts }
        from '/js/modules/local-draft.js?v=<?= htmlspecialchars($_ldVersion, ENT_QUOTES) ?>';
    try { clearAdminDrafts(window.localStorage); } catch (e) { /* storage blocked: nothing to clear */ }
</script>
<?php endif; ?>
<?php if (!$_selfArmed): ?>
<script type="module">
    import { armDocument }
        from '/js/modules/unsaved-changes.js?v=<?= htmlspecialchars($_usVersion, ENT_QUOTES) ?>';
    var policyNote = document.getElementById('ihymns-save-policy');
    var armUserId = 0;
    try { armUserId = parseInt(JSON.parse(policyNote ? policyNote.textContent : '{}').userId, 10) || 0; } catch (e) { armUserId = 0; }
    armDocument(document, window, { userId: armUserId });
</script>
<?php endif; ?>

<?php
    /* Reading-progress bar on every /manage/* page (#751). The public
       site wires this through its router on every navigation;
       /manage/* pages are full-page reloads, so we boot the module
       once on DOMContentLoaded. The module is shared with the public
       site (single source of truth) and the bar's mechanics are
       identical: position:fixed at the top of the viewport, fills as
       the user scrolls, hidden on short pages, defaults to
       --bs-primary on admin pages where there's no songbook context. */
    $_readingProgressPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'reading-progress.js';
    $_readingProgressVersion = is_file($_readingProgressPath) ? (string)filemtime($_readingProgressPath) : '1';
?>
<script type="module">
    import { ReadingProgress }
        from '/js/modules/reading-progress.js?v=<?= htmlspecialchars($_readingProgressVersion, ENT_QUOTES) ?>';
    /* Standalone instance — no parent app on /manage/* surfaces, so we
       pass null. The module only reads `this.app` for hooks the admin
       surface doesn't use. */
    const rp = new ReadingProgress(null);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => rp.initOnAnyPage());
    } else {
        rp.initOnAnyPage();
    }
</script>

