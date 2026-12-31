<?php

declare(strict_types=1);

/**
 * iHymns — Entitlements Editor (#407)
 *
 * Admin page for reassigning which roles hold each entitlement. The
 * hardcoded map in appWeb/public_html/includes/entitlements.php sets
 * the defaults; this page writes a full override to
 * tblAppSettings.SettingKey = 'entitlements_overrides' which the
 * helper merges on top.
 *
 * Access: the `manage_entitlements` entitlement (default: global_admin).
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';

adminRequireSignedIn();
$currentUser = getCurrentUser();
if (!$currentUser || !userHasEntitlement('manage_entitlements', $currentUser['role'] ?? null)) {
    adminDenyEntitlement('manage_entitlements');
}

$activePage = 'access'; /* Staff permissions are reached from the Access page (#2419) */

$ROLES = ['user', 'editor', 'admin', 'global_admin'];
$saved = false;
$error = '';

/* ---------- POST: persist new mapping ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    /* CSRF check (#1769 P0, rule #29: same-origin-aware). Still accepts the
       token minted by csrfToken() and stored in the admin session, but ALSO the
       never-stale X-Requested-With + host-match route, so this long-lived matrix
       page doesn't throw a spurious CSRF error when its baked token rotates. */
    if (!validateCsrfRequest((string)($_POST['csrf_token'] ?? ''))) {
        adminDenyCsrf();
    }
    $submitted = $_POST['ent'] ?? [];
    if (!is_array($submitted)) $submitted = [];

    /* Build the new map from the posted checkboxes. Only consider keys
       that exist in the defaults — unknown keys are dropped. */
    $newMap = [];
    foreach (ENTITLEMENTS as $name => $_default) {
        $roles = $submitted[$name] ?? [];
        if (!is_array($roles)) $roles = [];
        $newMap[$name] = array_values(array_intersect($ROLES, $roles));
        /* #2418 review / D-172: locked permissions keep their fixed roles whatever is posted (the boxes are locked
           on the page, and a hand-made request cannot change them either). */
        if (in_array($name, ENTITLEMENTS_LOCKED, true)) {
            $newMap[$name] = ENTITLEMENTS[$name];
        }
        /* Safety: manage_entitlements must always retain at least one
           global_admin, otherwise the edit page becomes unreachable. */
        if ($name === 'manage_entitlements' && !in_array('global_admin', $newMap[$name], true)) {
            $newMap[$name][] = 'global_admin';
        }
    }

    /* Invite-only is now one tick per site (#2419, D-133). The form carries a marker field with the
       section; a stale page without it must leave the gate exactly as it is (null = do not touch), and
       the map and the ticks are saved together or not at all. */
    $gateSites = null;
    if (($_POST['channel_gate_present'] ?? '') === '1') {
        $gateSites = isset($_POST['channel_gate_sites']) && is_array($_POST['channel_gate_sites']) ? $_POST['channel_gate_sites'] : [];
    }
    require_once __DIR__ . '/../includes/channel_gate_sites.php';
    if (channelGateSaveWithEntitlements(getDbMysqli(), $newMap, $gateSites)) {
        $saved = true;
    } else {
        $error = 'Nothing was saved — the database write failed. Your permission map and the invite-only ticks are both unchanged.';
    }
}

/* ---------- GET: render ---------- */
$effective = effectiveEntitlements();

/* Group entitlements for readability. Anything not in a listed group
   falls into "Other" so newly-added entitlements still appear. */
$groups = [
    'Song data' => ['edit_songs', 'delete_songs', 'purge_songs', 'bulk_edit_songs', 'verify_songs', 'confirm_public_domain', 'import_scanned_books', 'review_lyrics_queue'],
    'User management' => ['view_users', 'edit_users', 'change_user_roles', 'assign_global_admin', 'delete_users'],
    'Database & operations' => ['view_admin_dashboard', 'view_analytics', 'run_db_install', 'run_db_migrate', 'run_db_backup', 'run_db_restore', 'drop_legacy_tables', 'manage_configuration', 'manage_notifications', 'view_diagnostics', 'view_activity_log'],
    'Content moderation' => ['review_song_requests'],
    /* #1698 — both are about SOMEBODY ELSE'S set-list template: the admin
       override that makes an authorless template manageable again, and the gate
       on publishing one to every user of the app. */
    'Set-list templates' => ['manage_setlist_templates', 'publish_public_templates'],
    /* #1590 E2 — the curation surfaces that shipped after this grouping was
       written landed in the catch-all "Other" bucket, so an operator looking for
       "who can manage Works?" had to scan an unsorted list. Grouped here with
       the surfaces they sit beside in the admin nav. */
    'Content structure'  => ['manage_songbooks', 'manage_user_groups', 'manage_capture_exceptions', 'manage_organisations', 'manage_own_organisation', 'manage_musicians', 'manage_languages', 'manage_tags', 'manage_works', 'manage_tunes', 'manage_publishers', 'manage_external_link_types', 'manage_duplicate_songs'],
    'Content gating'     => ['manage_content_restrictions', 'manage_access_tiers', 'assign_user_tier', 'manage_licence_types', 'manage_feature_gating'],
    'Licensing'          => ['manage_org_licences', 'manage_user_licences', 'view_licence_audit', 'view_ccli_report', 'view_org_ccli_report'],
    'API access'         => ['view_api_docs', 'request_api_keys', 'manage_api_keys', 'manage_webhooks'],
    'Personalisation'    => ['manage_default_card_layout', 'customise_own_card_layout'],
    'Channel access'     => ['access_alpha', 'access_beta'],
    'Meta' => ['manage_entitlements'],
];
$grouped  = [];
$seen     = [];
foreach ($groups as $g => $names) {
    foreach ($names as $n) {
        if (isset(ENTITLEMENTS[$n])) { $grouped[$g][] = $n; $seen[$n] = true; }
    }
}
foreach (ENTITLEMENTS as $n => $_) {
    if (empty($seen[$n])) { $grouped['Other'][] = $n; }
}

/* Human-readable labels per entitlement. Missing entries fall back to
   a humanised version of the machine key so shipping a new entitlement
   is non-fatal — but every existing one should have a label here. */
$ENTITLEMENT_LABELS = [
    'edit_songs'                => ['Edit songs',                    'Create + edit songs, metadata, arrangements'],
    /* #1694 — deletion split in two: delete_songs is now the RECOVERABLE soft
       delete (and the Restore on /manage/deleted-songs); the irreversible
       purge has its own key below. The old description ("Permanently remove")
       would overstate this checkbox — the same species of lie the #1590
       truth-up removed from this list. */
    'delete_songs'              => ['Delete songs',                  'Move a song to Deleted songs (hidden, restorable) — and restore it'],
    'purge_songs'               => ['Purge deleted songs',           'Permanently destroy a soft-deleted song and its whole history — irreversible'],
    /* Descriptions corrected in the #1590 truth-up: each one now names what the
       checkbox actually decides, because as of this pass they decide something.
       A description that overstates a permission is the same species of lie the
       whole batch is fixing. */
    'bulk_edit_songs'           => ['Bulk-edit songs',               'Tag or verify many songs at once from a multi-select'],
    'confirm_public_domain'     => ['Confirm public domain',          'Confirm that a song\'s words or music are public domain (decides what signed-out visitors and store apps may see)'],
    'import_scanned_books'      => ['Import scanned books',           'Import and compare openly downloadable books. Fixed: Admins and Global Admins only'],
    'review_lyrics_queue'       => ['Review proposed corrections',    'See and approve corrections waiting in the review list. Fixed: Admins and Global Admins only'],
    'verify_songs'              => ['Verify songs',                  'Mark a song as editorially reviewed'],
    'view_users'                => ['View users',                    'Open the Users page'],
    'edit_users'                => ['Edit users',                    'Change a user\'s profile, username, password or active state'],
    'change_user_roles'         => ['Change user roles',             'Promote or demote another user (below own level)'],
    'assign_global_admin'       => ['Assign Global Admin',           'Grant the highest role — Global Admin only'],
    'delete_users'              => ['Delete users',                  'Permanently remove a user account'],
    'view_admin_dashboard'      => ['Reach the Admin dashboard',     'Land on /manage/ and see any admin card'],
    'view_analytics'            => ['View analytics',                'Open the analytics dashboard'],
    'run_db_install'            => ['Install / migrate database',    'Create or upgrade schema — Global Admin only'],
    'run_db_migrate'            => ['Run database migrations',       'Apply schema migrations'],
    'run_db_backup'             => ['Back up database',              'Download a SQL snapshot'],
    'run_db_restore'            => ['Restore database from backup',  'Overwrite the live DB from a snapshot'],
    'drop_legacy_tables'        => ['Drop legacy tables',            'Retire obsolete tables — Global Admin only'],
    'review_song_requests'      => ['Review song requests',          'Triage submissions from the public queue'],
    'manage_setlist_templates'  => ['Manage any set-list template',  'Edit or delete a template you did not create — including one whose author’s account has closed'],
    'publish_public_templates'  => ['Publish public templates',      'Mark a set-list template public, so every user of the app can see it'],
    'manage_songbooks'          => ['Manage songbooks',              'CRUD over the songbook catalogue'],
    'manage_user_groups'        => ['Manage user groups',            'CRUD over groups + channel-access toggles'],
    'manage_capture_exceptions' => ['Manage the screenshot exception', 'Add people to a group that may take screenshots of copyrighted lyrics, and choose which groups carry that exception'],
    'manage_organisations'      => ['Manage organisations',          'CRUD over orgs + licence metadata + members'],
    'manage_musicians'      => ['Manage musicians',                'Edit / merge / rename people credited on songs (#545, renamed by #1741 P2-B)'],
    'manage_languages'          => ['Manage languages',                'CRUD over the IETF BCP 47 language registry (tblLanguages)'],
    'manage_tags'               => ['Manage tags & themes',            'CRUD + merge over the song-tag registry (#770)'],
    'manage_content_restrictions' => ['Manage content restrictions', 'Per-song / per-songbook gating rules'],
    'manage_access_tiers'       => ['Manage access tiers',           'Define tiers that gate audio / MIDI / PDF / offline'],
    'assign_user_tier'          => ['Assign a user\'s access tier',  'Move users between tiers'],
    'manage_default_card_layout'=> ['Manage default card layout',    'Set the site-wide dashboard / home layout'],
    'customise_own_card_layout' => ['Customise own layout',          'Personalise your own dashboard / home order'],
    'access_alpha'              => ['Reach the Alpha channel',       'No longer decides who gets in: invite-only access is decided by user groups (kept so saved maps still load)'],
    'access_beta'               => ['Reach the Beta channel',        'No longer decides who gets in: invite-only access is decided by user groups (kept so saved maps still load)'],
    'view_activity_log'         => ['View activity log',             'Open the audit-trail viewer (#535)'],
    'manage_entitlements'       => ['Manage entitlements',           'Edit this map itself — Global Admin only'],
    'manage_configuration'      => ['Manage system configuration',   'Email service, system flags — Global Admin only (#768)'],
    'manage_notifications'      => ['Manage notifications',          'Compose & broadcast in-app notifications — Global Admin only (#813)'],
    'view_diagnostics'          => ['View SQL Diagnostics',           'SELECT-only read access to tblSongs/tblSongbooks/etc — Global Admin only'],
    'view_api_docs'             => ['View API docs',                  'Browse the OpenAPI spec via Swagger UI at /manage/api-docs'],

    /* ---------------------------------------------------------------------
     * #1590 E2 — the eleven keys that were ENFORCED but had no label.
     *
     * ELI5: the code was already checking these permissions, but this page had
     * no friendly name for them, so they rendered as a machine key with no
     * explanation. An operator could not tell what they were turning off.
     *
     * WHY IT MATTERED MORE THAN IT LOOKS: this is the mirror image of the
     * decorative-entitlement problem the rest of this batch fixes. There, the
     * label existed and the check did not; here, the check existed and the
     * label did not. Both leave the operator unable to reason about the map —
     * and the unlabelled direction is also invisible to
     * tests/php/test-orphan-inventory.php, whose CHECK 4 walks the KEYS OF THIS
     * ARRAY. An enforced-but-unlabelled key is simply not examined, which is how
     * `manage_org_licences` (decorative, and not on the remediation plan's list
     * of nine) stayed unnoticed until this pass.
     *
     * Friendly wording only — CLAUDE.md rule #10 keeps technical detail behind
     * the global_admin "Technical notes" disclosure above, not in these strings.
     * ------------------------------------------------------------------- */
    'manage_works'              => ['Manage works',                   'Group songs into a composition and edit its details (#840)'],
    'manage_tunes'               => ['Manage tunes', 'Edit / merge hymn tunes and their credits, aliases and links (#1748)'],
    'manage_publishers'          => ['Manage publishers', 'Edit / merge songbook publishers (persons + companies), their imprints and aliases (#93)'],
    'manage_external_link_types'=> ['Manage external-link types',     'Curate the providers behind every "Find this elsewhere" panel'],
    'manage_duplicate_songs'    => ['Merge duplicate songs',          'Review suggested duplicates and permanently merge two songs'],
    'manage_own_organisation'   => ['Manage your own organisation',   'Administer an organisation you own or admin, without a site-wide role'],
    'manage_feature_gating'     => ['Define gateable features',       'Create the capabilities that access tiers switch on and off'],
    'manage_licence_types'      => ['Manage licence types',           'Define the licence vocabulary (CCLI, MRL, …), what each covers, and any tier it confers'],
    'manage_org_licences'       => ['Manage organisation licences',   'Add, change or remove an organisation\'s CCLI / streaming licences'],
    'manage_user_licences'      => ['Manage user licences',           'Attach or remove a licence held by an individual user'],
    'view_licence_audit'        => ['View licence audit',             'See how a user\'s effective licences were worked out'],
    'view_ccli_report'          => ['View CCLI usage report',         'Export the annual song-usage return as CSV (#317)'],
    'view_org_ccli_report'      => ['View own organisation\'s CCLI report', 'Pull the CCLI usage return for an organisation you own or admin (#1861)'],
    'request_api_keys'          => ['Request an API key',             'Ask for a machine-to-machine key; a Global Admin approves it'],
    'manage_api_keys'           => ['Manage API keys',                'Mint, approve and revoke machine-to-machine API keys'],
    'manage_webhooks'           => ['Manage webhooks',                'Register, verify and triage outbound partner-event webhooks (#1909)'],
];

$entLabel = static function (string $key) use ($ENTITLEMENT_LABELS): array {
    if (isset($ENTITLEMENT_LABELS[$key])) return $ENTITLEMENT_LABELS[$key];
    /* Fallback: humanise the snake_case key. */
    return [ucfirst(str_replace('_', ' ', $key)), ''];
};

$isGlobalAdmin = ($currentUser['role'] ?? '') === 'global_admin';

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Role Permissions — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <style>
        .ent-grid th, .ent-grid td { vertical-align: middle; }
        .ent-grid td.role-col { text-align: center; }
        .ent-name { font-family: 'Menlo','Consolas',monospace; font-size: 0.85em; }
    </style>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
</head>
<body>

<?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

<div class="container-admin py-4">

    <h1 class="h4 mb-3">Role Permissions</h1>
    <p class="text-secondary small mb-4">
        Choose what each type of user is allowed to do. A tick in a cell
        means users with that role can do the named action; an empty
        cell takes it away. Changes take effect straight away — nobody
        needs to sign out and back in.
    </p>

    <?php if ($isGlobalAdmin): ?>
    <details class="mb-4">
        <summary class="text-muted small" style="cursor:pointer;">
            <i class="bi bi-wrench me-1" aria-hidden="true"></i>Technical notes (Global Admin)
        </summary>
        <div class="small text-muted mt-2 ps-3 border-start">
            Server-side checks always re-evaluate this map, so every
            request reads the current state. A client-side mirror lives
            in <code>js/modules/entitlements.js</code> (defaults only;
            admin overrides apply only after the user's next page
            load). Full help lives in the developer documentation.
        </div>
    </details>
    <?php endif; ?>

    <?php if ($saved): ?>
        <div class="alert alert-success py-2" role="status">Entitlement map saved.</div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-danger py-2" role="alert"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form data-unsaved method="post" action="">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">

        <div class="card-admin p-3 mb-3">
            <h2 class="h6 mb-2">Invite-only gating</h2>
            <input type="hidden" name="channel_gate_present" value="1">
            <?php
            require_once __DIR__ . '/../includes/channel_gate_sites.php';
            $gateNow = channelGateSitesNow();
            ?>
            <p class="small mb-2">
                <strong>Connected.</strong> Off for both sites until you tick them. When a site is ticked, only
                global admins and people in a <a href="/manage/groups">user group</a> that has that site
                ticked (for example MWBM Insiders) can open it; everyone else sees a sign-in page.
                This hides the <strong>web pages</strong> only. The app's data service (the API) and
                downloadable files are not behind it, so it is a way to keep a test site private from
                casual visitors, not protection for the songs' data. The live site is never affected.
            </p>
            <?php foreach (CHANNEL_GATE_SITE_LABELS as $gateSite => $gateLabel): ?>
                <div class="form-check form-switch">
                    <input type="checkbox" class="form-check-input"
                           id="channel_gate_<?= htmlspecialchars($gateSite) ?>"
                           name="channel_gate_sites[]"
                           value="<?= htmlspecialchars($gateSite) ?>"
                           <?= in_array($gateSite, $gateNow, true) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="channel_gate_<?= htmlspecialchars($gateSite) ?>">
                        Invite-only on <?= htmlspecialchars($gateLabel) ?>
                        (<?= in_array($gateSite, $gateNow, true) ? 'on now' : 'off now' ?>)
                    </label>
                </div>
            <?php endforeach; ?>
            <p class="text-secondary small mb-0 mt-2">
                The old "can reach alpha / beta" rows further down this page no longer decide who gets in;
                the user groups do.
            </p>
        </div>

        <?php foreach ($grouped as $groupName => $ents): ?>
            <div class="card-admin p-3 mb-3">
                <h2 class="h6 mb-3"><?= htmlspecialchars($groupName) ?></h2>
                <div class="table-responsive">
                    <table class="table table-sm ent-grid mb-0 cp-sortable">
                        <thead>
                            <tr class="text-muted small">
                                <th scope="col" data-sort-key="capability" data-sort-type="text">Capability</th>
                                <?php foreach ($ROLES as $r): ?>
                                    <th scope="col" class="role-col"><?= htmlspecialchars(roleLabel($r)) ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($ents as $ent): ?>
                            <?php
                                $current = $effective[$ent] ?? ENTITLEMENTS[$ent];
                                [$entLbl, $entDesc] = $entLabel($ent);
                            ?>
                            <tr>
                                <td data-sort-value="<?= htmlspecialchars($entLbl, ENT_QUOTES) ?>">
                                    <div class="fw-semibold"><?= htmlspecialchars($entLbl) ?></div>
                                    <?php if ($entDesc !== ''): ?>
                                        <div class="small text-muted"><?= htmlspecialchars($entDesc) ?></div>
                                    <?php endif; ?>
                                    <?php if ($isGlobalAdmin): ?>
                                        <code class="small text-muted"><?= htmlspecialchars($ent) ?></code>
                                    <?php endif; ?>
                                </td>
                                <?php foreach ($ROLES as $r): ?>
                                    <?php $checked = in_array($r, $current, true) ? 'checked' : ''; ?>
                                    <td class="role-col">
                                        <input type="checkbox"
                                               class="form-check-input"
                                               name="ent[<?= htmlspecialchars($ent) ?>][]"
                                               value="<?= htmlspecialchars($r) ?>"
                                               <?= $checked ?>
                                               <?= in_array($ent, ENTITLEMENTS_LOCKED, true) ? 'disabled' : '' ?>
                                               aria-label="<?= htmlspecialchars(roleLabel($r) . ' — ' . $entLbl) ?>">
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endforeach; ?>

        <div class="d-flex gap-2 mt-3">
            <button type="submit" class="btn btn-amber-solid">
                <i aria-hidden="true" class="bi bi-save me-1"></i>Save Mapping
            </button>
            <a href="?reset=1" class="btn btn-outline-secondary"
               data-confirm="Clear admin overrides and restore defaults?">
                Restore Defaults
            </a>
        </div>
    </form>

    <?php if (isset($_GET['reset']) && $_GET['reset'] === '1'): ?>
        <?php saveEntitlementOverrides([]); ?>
        <script>location.replace('/manage/entitlements');</script>
    <?php endif; ?>

    <p class="text-secondary text-center small mt-4">
        Overrides live in <code>tblAppSettings.SettingKey = 'entitlements_overrides'</code>.
        The default map (restored by "Restore Defaults") is hardcoded in
        <code>includes/entitlements.php</code>.
    </p>

</div>

<!-- Sortable table headers (#1786 sweep). Only the Capability column is
     orderable — the role columns are a checkbox matrix, not per-row data,
     the same shape already established on tiers.php's per-capability
     columns (#1786). -->
<script type="module">
    import { bootSortableTables } from '/js/modules/admin-table-sort.js?v=<?= filemtime(dirname(__DIR__) . '/js/modules/admin-table-sort.js') ?>';
    bootSortableTables();
</script>

<?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
