<?php

declare(strict_types=1);

/**
 * iHymns — Service Projection (Service Mode Phase 2b, #1335)
 *
 * The web-runnable PROJECTOR page (operator is web-only on shared DreamHost —
 * this is a browser tab the worship leader opens on the projector / foldback
 * laptop). It starts a venue/service session and displays a large, rotating
 * JOIN CODE that congregants enter in iHymns to follow the service (Phase 2c)
 * — and, once CCLI-gated, get a temporary presence unlock (Phase 3).
 *
 * Auth: a manage operator carries the same-origin `ihymns_auth` cookie, which
 * api.php's getAuthBearerToken() accepts — so this page's JS calls the
 * service_* operator endpoints (api.php) with just the X-Requested-With CSRF
 * header (the #293 pattern); the cookie authenticates. The page itself is gated
 * to global_admin/admin or an org-admin/owner (userIsOrgAdminOf).
 *
 * Reuses the shared admin chrome for the SETUP view; projection mode is a
 * full-bleed, high-contrast overlay. Beside the large rotating join code it
 * now also renders a scannable QR of the join URL (#1339, the "buildable
 * half" — see renderQr() below), served by the same-origin /qr endpoint
 * which generates it via our CueRCode service server-side (owner directive
 * 2026-08-05 — QR via CueRCode; the secret key never reaches this page). The QR
 * is an ACCELERATOR, not a replacement: the typed code stays the primary,
 * always-visible fallback for a congregant without a working camera (or a
 * screen reader — the QR carries no information the code text doesn't
 * already, so it's marked aria-hidden), and any QR generation failure
 * degrades to a plain-text notice beside the still-working code — never a
 * blank box. NOT covered here: the live multi-device SCAN verification
 * (the other half of #1339) — that needs real phones and has never once
 * been run; do not treat this file as proof it works on real hardware.
 *
 * Broadcaster (#1335): once a session is live, a dockable OPERATOR CONSOLE
 * (the shared js/modules/service-broadcast.js — same core the leader-device
 * page uses) lets the worship leader drive the congregation's current song +
 * section from this laptop. It's collapsible for a clean code-only screen; a
 * handheld leader who'd rather not show controls on the projector uses the
 * separate /manage/service-lead page instead (both POST `service_broadcast`).
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'entitlements.php';
/* #1840 — Projector corner bug (Option B): ihymnsOrgLogoResolveThemedAsset()
   + orgLogoListForOrg()/orgLogoTableExists(), used below to resolve each
   venue's org logo ONCE, server-side (org + theme are both known here —
   the overlay's ground is fixed dark, rule #16 does not even arise). */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'org_logo_helpers.php';

/* #2423 (D-135): the church service extras (words on the big screen, run from a set list) are OFF until an admin ticks
   this site on /manage/configuration; while off, this page is exactly what it was. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'church_service_extras_gate.php';
$extrasOn = churchServiceExtrasEnabledHere();

adminRequireSignedIn();
$currentUser = getCurrentUser();
$role   = (string)($currentUser['role'] ?? '');
$userId = (int)($currentUser['id'] ?? $currentUser['Id'] ?? 0);
/* Entitlement, not a hardcoded role list (#1648 item 1, rule #1587).
   ELI5: check the permission the menu advertises, not two role names.
   Detail: `manage_organisations` defaults to ['admin','global_admin'] — exactly
   the list this replaces — so behaviour is unchanged until an admin overrides
   it via /manage/entitlements, which is the point of having that UI.
   NOTE the org-admin branch below is deliberately KEPT: someone who administers
   an organisation but holds neither super role still needs this page, and the
   entitlement alone cannot express that. Replacing the whole gate with the
   entitlement would have locked those users out — a functional regression
   dressed as a security fix. */
$isSuper = userHasEntitlement('manage_organisations', $role);
$adminOrgIds = $isSuper ? [] : userCanLeadServicesOf($userId); /* church admins plus people marked Service leader (D-135) */
if (!$isSuper && empty($adminOrgIds)) {
    adminDeny(403, "You need to be a church admin or a Service leader to run a church service. Ask a church admin if you need access.", ['title' => "You don't have access"]);
}
$activePage = 'service-projection';
$db = getDbMysqli();

/* Schema-presence guard — Service Mode tables may not be migrated on this env
   yet (migrations aren't auto-applied). Themed card instead of a white-screen. */
function _svcProjTableExists(\mysqli $db, string $t): bool
{
    try {
        $stmt = $db->prepare("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1");
        $stmt->bind_param('s', $t);
        $stmt->execute();
        $ok = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        return $ok;
    } catch (\Throwable $e) { return false; }
}
$schemaReady = _svcProjTableExists($db, 'tblOrgVenues') && _svcProjTableExists($db, 'tblLiveFollowJoinCodes');

/* Load venues (+ their schedules) the operator may run, for the picker. */
$venues = [];
if ($schemaReady) {
    try {
        if ($isSuper) {
            $res = $db->query('SELECT Id, OrgId, Name, TimeZone FROM tblOrgVenues WHERE IsActive = 1 ORDER BY Name ASC');
            $venues = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
        } else {
            /* Constant-count placeholder string from the admin-org id list (rule #5). */
            $ph = implode(',', array_fill(0, count($adminOrgIds), '?'));
            $types = str_repeat('i', count($adminOrgIds));
            $stmt = $db->prepare("SELECT Id, OrgId, Name, TimeZone FROM tblOrgVenues WHERE IsActive = 1 AND OrgId IN ($ph) ORDER BY Name ASC");
            $stmt->bind_param($types, ...$adminOrgIds);
            $stmt->execute();
            $venues = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        }
        /* Attach each venue's active schedules. */
        foreach ($venues as &$v) {
            $sstmt = $db->prepare("SELECT Id, Title, DayOfWeek, StartTime, DurationMins FROM tblOrgServiceSchedules WHERE VenueId = ? AND IsActive = 1 ORDER BY DayOfWeek, StartTime");
            $vid = (int)$v['Id'];
            $sstmt->bind_param('i', $vid);
            $sstmt->execute();
            $v['schedules'] = $sstmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $sstmt->close();
        }
        unset($v);
    } catch (\Throwable $e) {
        error_log('[manage/service-projection.php] load: ' . $e->getMessage());
        $schemaReady = false;
    }
}

/* #1840 §6.1 — resolve each DISTINCT org's projector corner-bug logo ONCE,
   server-side (org known per venue; the overlay's ground is fixed dark
   #0b1020, so theme is hardcoded 'dark' — never a client-side resolve, rule
   #16 does not even arise here). Attached to every venue row as
   `OrgLogoUrl`, riding the existing VENUES JSON below. Un-migrated / no
   active logo for that org -> null -> the client shows nothing (§9's
   dormancy matrix); a DB blip here degrades the SAME way, never a fatal on
   the projector's setup screen. */
if ($schemaReady && $venues) {
    $orgLogoUrlByOrg = [];
    foreach ($venues as $v) {
        $vOrgId = (int)$v['OrgId'];
        if (array_key_exists($vOrgId, $orgLogoUrlByOrg)) {
            continue; // already resolved this org for an earlier venue
        }
        $orgLogoUrlByOrg[$vOrgId] = null;
        if (!orgLogoTableExists($db)) {
            continue;
        }
        try {
            $activeRows = array_values(array_filter(
                orgLogoListForOrg($db, $vOrgId),
                static fn(array $r): bool => (int)$r['IsActive'] === 1
            ));
            $shaByKindVariant = [];
            foreach ($activeRows as $r) {
                $shaByKindVariant[$r['Kind'] . '|' . $r['Variant']] = (string)$r['Sha256'];
            }
            $asset = ihymnsOrgLogoResolveThemedAsset(
                array_map(
                    static fn(array $r): array => ['kind' => (string)$r['Kind'], 'variant' => (string)$r['Variant']],
                    $activeRows
                ),
                'projector',
                'dark'
            );
            if ($asset !== null) {
                $sha = $shaByKindVariant[$asset['kind'] . '|' . $asset['variant']] ?? '';
                /* "/org-logo", never "/org-logo.php" — the extensionless
                   .htaccess alias (rules #33/#38/#42) is the ONLY reachable
                   route: a literal ".php" in the raw request line trips the
                   "block direct PHP access" rule before org-logo.php's own
                   code ever runs, so a ".php" src here would 404 silently. */
                $orgLogoUrlByOrg[$vOrgId] = '/org-logo?org=' . $vOrgId
                    . '&kind=' . rawurlencode($asset['kind'])
                    . '&variant=' . rawurlencode($asset['variant'])
                    . '&v=' . rawurlencode($sha);
            }
        } catch (\Throwable $e) {
            error_log('[manage/service-projection.php] org-logo resolve: ' . $e->getMessage());
            /* leave null — the client simply shows no corner bug */
        }
    }
    foreach ($venues as &$v) {
        $v['OrgLogoUrl'] = $orgLogoUrlByOrg[(int)$v['OrgId']] ?? null;
    }
    unset($v);
}

/* #2423 (D-141): the church's CCLI licence number is NOT put in this page's venue list. The screen asks for it from the
   server (service_code_current&licence=1) only when it starts to show the words, and only for its own church. */

/* Public join base — the host the congregant app lives on (same origin). */
$joinBase = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://')
          . preg_replace('/[^a-zA-Z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'ihymns.app'));
$DOW = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

/* #1770 §4.6 — "Presentation-app control" card: mint/list/revoke durable
   driver keys for an external presentation app (ProPresenter-class shim,
   a Stream Deck script, a Companion webhook) to drive THIS org's Service
   Mode sessions via the api.php `service_drive` action. Own probe — the
   #1770 C1 batch is a SEPARATE migration from the #1335 Phase-2 tables
   $schemaReady already gates on, so a $schemaReady install can still be
   pre-#1770 (the page's existing pattern: probe-gate, don't assume). */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'service_driver_keys.php';
$driverKeysReady = _svcProjTableExists($db, 'tblServiceDriverKeys');
/* Orgs to offer in the picker: every org that has at least one venue THIS
   operator can already see above (never a superset of what they can drive —
   the server-side org-admin gate on the mint/revoke/list endpoints is the
   real authority, this is just what the picker offers). */
$driverKeyOrgs = [];
if ($driverKeysReady && $venues) {
    $orgIdsForKeys = array_values(array_unique(array_map(static fn(array $v): int => (int)$v['OrgId'], $venues)));
    if ($orgIdsForKeys) {
        $ph = implode(',', array_fill(0, count($orgIdsForKeys), '?'));
        $types = str_repeat('i', count($orgIdsForKeys));
        $stmt = $db->prepare("SELECT Id, Name FROM tblOrganisations WHERE Id IN ($ph) ORDER BY Name ASC");
        $stmt->bind_param($types, ...$orgIdsForKeys);
        $stmt->execute();
        $driverKeyOrgs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Church service screen — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
    <style>
        /* Full-bleed projection overlay — high-contrast, theme-independent. */
        /* #2423: the End confirmation is a Bootstrap dialog (z-index 1055); the full-screen overlay below is 2000, so lift the dialog above it. */
        .modal { z-index: 2100; }
        .modal-backdrop { z-index: 2090; }
        #svc-projection { position: fixed; inset: 0; z-index: 2000; background: #0b1020; color: #fff;
            display: none; flex-direction: column; align-items: center; justify-content: center; text-align: center; padding: 4vmin; }
        #svc-projection.active { display: flex; }
        .svc-proj-venue { font-size: 3.2vmin; opacity: .8; margin-bottom: 1vmin; }
        .svc-proj-instr { font-size: 3.6vmin; opacity: .9; margin-bottom: 3vmin; }
        .svc-proj-code { font-size: 22vmin; font-weight: 800; letter-spacing: .08em; line-height: 1;
            font-family: ui-monospace, "SFMono-Regular", Menlo, Consolas, monospace; }
        /* Code + QR sit side by side on a wide projector, stack on a narrow
           preview — flex-wrap does the responsive work for free. The QR
           always gets its own solid-white card: the overlay's dark
           background (#0b1020, fixed regardless of the admin's own
           data-bs-theme — this is a projection surface, not admin chrome)
           would otherwise sit directly behind the QR's transparent SVG
           corners and starve it of the light quiet-zone real scanners
           expect around the dark modules. */
        .svc-proj-join { display: flex; align-items: center; justify-content: center;
            gap: 4vmin; flex-wrap: wrap; }
        #svc-proj-qr-wrap { flex: 0 0 auto; width: 26vmin; height: 26vmin; min-width: 160px; min-height: 160px;
            background: #fff; border-radius: 1.2vmin; padding: 1.6vmin; box-shadow: 0 6px 22px rgba(0,0,0,.4);
            display: flex; align-items: center; justify-content: center; }
        #svc-proj-qr-wrap.d-none { display: none; }
        #svc-proj-qr { width: 100%; height: 100%; }
        #svc-proj-qr svg { display: block; width: 100%; height: 100%; }
        .svc-proj-url { font-size: 4vmin; margin-top: 4vmin; opacity: .85; }
        .svc-proj-qr-fallback { font-size: 2.6vmin; opacity: .85; margin-top: 1.5vmin; max-width: 70ch; }
        .svc-proj-qr-fallback.d-none { display: none; }
        .svc-proj-foot { position: absolute; bottom: 3vmin; font-size: 2.4vmin; opacity: .6; }
        #svc-end-btn { position: absolute; top: 3vmin; right: 3vmin; }
        /* #1840 §6.2/§6.3 — org corner bug: TOP-LEFT is the one always-free
           corner (End button owns top-right, foot text bottom-centre, the
           operator console bottom-centre up to 720px wide). Low opacity so it
           reads as signage, never content; pointer-events:none so it can
           never eat a click aimed at anything layered nearby. */
        #svc-proj-logo { position: absolute; top: 3vmin; left: 3vmin;
            max-height: 8vmin; max-width: 20vmin; object-fit: contain;
            opacity: .35; pointer-events: none; }
        /* Operator console — docked bottom-left of the projection overlay so the
           worship leader can drive songs from the projection laptop. Light card
           on the dark overlay so the Bootstrap controls keep normal contrast.
           Toggleable to hidden for a clean code-only screen. */
        #svc-op-console { position: absolute; left: 2vmin; right: 2vmin; bottom: 2vmin;
            max-width: 720px; margin: 0 auto; background: rgba(255,255,255,.96); color: #1b1f29;
            border-radius: .6rem; padding: .75rem .9rem; box-shadow: 0 6px 24px rgba(0,0,0,.45);
            text-align: left; max-height: 62vh; overflow-y: auto; font-size: 1rem; }
        #svc-op-console.collapsed #svc-op-body { display: none; }
        #svc-op-console .svc-op-head { display: flex; align-items: center; justify-content: space-between; gap: .5rem; }
        #svc-op-console .svc-op-title { font-weight: 600; font-size: .95rem; }
        .sb-now-title { font-size: 1.05rem; }
        /* #2423 (D-135 answer 5): "Words" mode. Only used when the church service extras are on. The joining code and
           its QR picture stay on screen in BOTH modes; in words mode they shrink to the bottom-right corner. */
        #svc-words-stage { display: none; }
        #svc-projection.svc-words-mode { justify-content: flex-start; align-items: stretch; }
        #svc-projection.svc-words-mode #svc-words-stage { display: block; position: absolute; inset: 3vmin 3vmin 17vmin 3vmin; }
        #svc-projection.svc-words-mode .svc-proj-venue,
        #svc-projection.svc-words-mode .svc-proj-instr,
        #svc-projection.svc-words-mode .svc-proj-url,
        #svc-projection.svc-words-mode #svc-foot-note,
        #svc-projection.svc-words-mode #svc-proj-qr-fallback { display: none; }
        #svc-projection.svc-words-mode .svc-proj-join { position: absolute; right: 3vmin; bottom: 3vmin; gap: 1.5vmin; flex-wrap: nowrap; }
        #svc-projection.svc-words-mode .svc-proj-code { font-size: 5vmin; letter-spacing: .05em; }
        #svc-projection.svc-words-mode #svc-proj-qr-wrap { width: 12vmin; height: 12vmin; min-width: 80px; min-height: 80px; padding: 1vmin; }
        .svc-words { position: relative; width: 100%; height: 100%; }
        .svc-words-body { width: 100%; height: 100%; overflow: hidden; font-weight: 700; line-height: 1.22; text-align: center;
            display: flex; flex-direction: column; justify-content: center; column-gap: 6vmin; }
        .svc-words-body[data-columns="2"] { display: block; text-align: left; }
        .svc-words-line { break-inside: avoid; }
        .svc-words-message { font-size: 4.2vmin; font-weight: 400; opacity: .8; }
        .svc-words-cue { font-size: 12vmin; }
        .svc-words-credit { position: absolute; left: 0; bottom: -1vmin; max-width: 70%; font-size: 2vmin; opacity: .7; text-align: left; }
        #svc-projection[data-display="blackout"] #svc-words-stage { visibility: hidden; }
        #svc-projection[data-display="logo"] #svc-words-stage { visibility: hidden; }
        #svc-projection[data-display="logo"] #svc-proj-logo { max-height: 40vmin; max-width: 60vmin; opacity: 1; top: 50%; left: 50%; transform: translate(-50%, -50%); }
        #svc-words-status { position: absolute; left: 3vmin; bottom: 1vmin; font-size: 1.8vmin; opacity: .6; }
        #svc-op-console.collapsed #svc-op-extra { display: none; }
    </style>
</head>
<body>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

    <div class="container-admin py-4">
        <h1 class="h4 mb-2"><i aria-hidden="true" class="bi bi-projector me-2"></i>Church service screen</h1>
        <p class="text-secondary small mb-4" style="max-width: 62ch;">
            Start a live service and project a join code your congregation enters in iHymns to follow along.
            Open this on the screen the congregation can see. The code rotates automatically.
        </p>

        <?php if (!$schemaReady): ?>
            <div class="card border-warning"><div class="card-body">
                <h2 class="h6 text-warning-emphasis"><i aria-hidden="true" class="bi bi-database-exclamation me-1"></i>Church services are not set up on this site yet</h2>
                <p class="small mb-2">The church service tables don't exist on this site yet (database updates aren't applied automatically).</p>
                <a class="btn btn-sm btn-amber-solid" href="/manage/setup-database"><i aria-hidden="true" class="bi bi-database-gear me-1"></i>Run “Church service sessions” in Database Setup</a>
            </div></div>
        <?php elseif (!$venues): ?>
            <div class="alert alert-info" role="status">No venues to run yet. Add a venue + service times under <a href="/manage/venues">Venues</a> first.</div>
        <?php else: ?>
            <div class="card" style="max-width: 560px;">
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="svc-venue">Venue</label>
                        <select id="svc-venue" class="form-select"></select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="svc-schedule">Service</label>
                        <select id="svc-schedule" class="form-select"></select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="svc-date">Date</label>
                        <input type="date" id="svc-date" class="form-control">
                    </div>
                    <!-- #1840 §6.4 — projector corner-bug operator toggle. Per-DEVICE
                         preference (localStorage on THIS projection screen, not an
                         org setting) — a projection laptop is stable and venue-bound,
                         so "this screen, this room" is how the preference is
                         actually exercised. Default ON (§6.4's justification). -->
                    <div class="mb-3 form-check">
                        <input class="form-check-input" type="checkbox" id="svc-logo-toggle-setup" checked>
                        <label class="form-check-label small" for="svc-logo-toggle-setup">
                            Show your organisation's logo on the projection
                        </label>
                    </div>
                    <?php if ($extrasOn): ?>
                    <!-- #2423 (D-135 answer 5): what the big screen shows. Per-device, like the logo switch. -->
                    <fieldset class="mb-3">
                        <legend class="form-label small fw-semibold">What this screen shows</legend>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="svc-show" id="svc-show-code" value="code">
                            <label class="form-check-label small" for="svc-show-code">Code only</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="svc-show" id="svc-show-words" value="words">
                            <label class="form-check-label small" for="svc-show-words">Words, with a small code in the corner</label>
                        </div>
                    </fieldset>
                    <?php endif; ?>
                    <!-- #2423 (D-135 answer 5, step 0): say plainly what the screen shows. Hidden by the page script
                         only while the optional "Words" choice is selected (church service extras, off by default). -->
                    <p id="svc-codeonly-note" class="small text-secondary">This screen shows the joining code only. It does not show the words of the songs.</p>
                    <button type="button" id="svc-start-btn" class="btn btn-amber-solid"><i aria-hidden="true" class="bi bi-play-fill me-1"></i>Start &amp; project</button>
                    <div id="svc-start-error" class="text-danger small mt-2" role="alert"></div>
                </div>
            </div>
        <?php endif; ?>

        <!-- ===========================
             PRESENTATION-APP CONTROL (#1770 §4.6) — durable driver keys for
             an external presentation app (ProPresenter-class shim, a Stream
             Deck script, a Companion webhook) to drive church services
             without a human clicking here. Own probe from $schemaReady above
             — #1770 C1 is a separate migration.
             =========================== -->
        <?php if ($schemaReady): ?>
        <div class="card mt-4" style="max-width: 720px;">
            <div class="card-body">
                <h2 class="h6 mb-2"><i aria-hidden="true" class="bi bi-key me-2"></i>Presentation-app control</h2>
                <p class="small text-secondary mb-3">
                    Mint a durable key so an external presentation app can drive this organisation's
                    live session — advance the song and section — without a person clicking here.
                    The key is shown once; paste it straight into the shim's config.
                </p>
                <?php if (!$driverKeysReady): ?>
                    <div class="alert alert-warning small mb-0" role="alert">
                        <i aria-hidden="true" class="bi bi-database-exclamation me-1"></i>Not migrated yet on this environment.
                        <a href="/manage/setup-database">Run “Go Live: capable quick sessions” in Database Setup</a>.
                    </div>
                <?php elseif (!$driverKeyOrgs): ?>
                    <div class="alert alert-info small mb-0" role="status">
                        Add a venue under <a href="/manage/venues">Venues</a> first — a driver key belongs to the
                        organisation that owns a venue.
                    </div>
                <?php else: ?>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="dk-org">Organisation</label>
                        <select id="dk-org" class="form-select form-select-sm" style="max-width: 320px;">
                            <?php foreach ($driverKeyOrgs as $o): ?>
                                <option value="<?= (int)$o['Id'] ?>"><?= htmlspecialchars((string)$o['Name'], ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div id="dk-list-wrap" class="mb-3">
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead>
                                    <tr class="text-secondary small">
                                        <th scope="col">Label</th><th scope="col">Prefix</th><th scope="col">Venue</th><th scope="col">Protocol</th>
                                        <th scope="col">Last used</th><th scope="col" class="text-end">Actions</th>
                                    </tr>
                                </thead>
                                <tbody id="dk-list-body">
                                    <tr><td colspan="6" class="text-secondary small">Loading…</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <form id="dk-mint-form" class="row g-2 align-items-end">
                        <div class="col-sm-4">
                            <label class="form-label small" for="dk-label">Label</label>
                            <input type="text" id="dk-label" class="form-control form-control-sm"
                                   placeholder="e.g. Sanctuary ProPresenter" maxlength="120" required>
                        </div>
                        <div class="col-sm-3">
                            <label class="form-label small" for="dk-venue">Venue <span class="text-secondary">(optional)</span></label>
                            <select id="dk-venue" class="form-select form-select-sm">
                                <option value="">Any venue of this org</option>
                            </select>
                        </div>
                        <div class="col-sm-3">
                            <label class="form-label small" for="dk-protocol">Protocol</label>
                            <select id="dk-protocol" class="form-select form-select-sm">
                                <?php foreach (SERVICE_DRIVER_KEY_PROTOCOLS as $proto): ?>
                                    <option value="<?= htmlspecialchars($proto, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst($proto), ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-sm-2">
                            <button type="submit" class="btn btn-sm btn-amber-solid w-100"><i aria-hidden="true" class="bi bi-key me-1"></i>Mint</button>
                        </div>
                    </form>
                    <div id="dk-mint-result" class="small mt-2"></div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Full-bleed projection overlay -->
    <div id="svc-projection" role="dialog" aria-label="Service join code">
        <button type="button" id="svc-end-btn" class="btn btn-outline-light btn-sm"><i aria-hidden="true" class="bi bi-x-lg me-1"></i>End service</button>
        <!-- #1840 §6.2 — org corner bug. alt="" + aria-hidden: purely decorative
             signage, mirrors the QR's own accessibility posture above. Hidden by
             default (d-none) until a src is set AND loads successfully — never a
             broken-image glyph on a wall (§6.2/§A "Projector <img> failure"). -->
        <img id="svc-proj-logo" class="d-none" alt="" aria-hidden="true">
        <?php if ($extrasOn): ?>
        <!-- #2423: the words (filled in by js/modules/service-screen-words.js, textContent only). -->
        <div id="svc-words-stage"></div>
        <div id="svc-words-status" role="status" aria-live="polite"></div>
        <?php endif; ?>
        <div class="svc-proj-venue" id="svc-proj-venue"></div>
        <div class="svc-proj-instr">Scan the QR, or in iHymns tap <strong>Join live</strong> and enter:</div>
        <div class="svc-proj-join">
            <!-- aria-hidden: purely a visual accelerator for a phone camera —
                 the typed code alongside it (and read via svc-proj-code below)
                 already conveys everything a screen reader needs (#1339). -->
            <div id="svc-proj-qr-wrap" class="d-none" aria-hidden="true">
                <div id="svc-proj-qr"></div>
            </div>
            <div class="svc-proj-code" id="svc-proj-code">······</div>
        </div>
        <div class="svc-proj-url" id="svc-proj-url"></div>
        <!-- Shown only when QR generation fails (both CDN + vendored copy) —
             the typed code above keeps working on its own either way. -->
        <div id="svc-proj-qr-fallback" class="svc-proj-qr-fallback d-none" role="status"></div>
        <div id="svc-foot-note" class="svc-proj-foot">The code changes regularly — the latest one always works.</div>
        <!-- #2423 (D-135): when this service ends, with Add time. Server-owned; shown to the operator only. -->
        <div id="svc-end-bar-mount" class="svc-proj-foot"></div>
        <div id="svc-end-err" class="svc-proj-foot" role="alert"></div>

        <!-- Operator console (#1335): drive the congregation's current song from
             the projection laptop. Mounts the shared ServiceBroadcaster. -->
        <div id="svc-op-console">
            <div class="svc-op-head">
                <span class="svc-op-title"><i aria-hidden="true" class="bi bi-music-note-list me-1"></i>Drive songs</span>
                <!-- #1425 — the numeric session id, for typing into the iHymns
                     app (TV Remote → Congregant Mirror, PR-14) so the LAN TV
                     state also mirrors to this Service session. Set on start;
                     display-only. -->
                <span id="svc-op-session" class="small text-secondary" title="Enter this number in the iHymns app (TV Remote → Congregant Mirror) to mirror the TV to congregants"></span>
                <!-- #1840 §6.4 — flip the corner-bug preference mid-service without
                     ending the session. Drives the SAME localStorage state as the
                     setup-card checkbox above. -->
                <button type="button" id="svc-op-logo-toggle" class="btn btn-sm btn-outline-dark">Logo</button>
                <?php if ($extrasOn): ?>
                <button type="button" id="svc-op-show" class="btn btn-sm btn-outline-dark" aria-pressed="false">Words</button>
                <?php endif; ?>
                <button type="button" id="svc-op-toggle" class="btn btn-sm btn-outline-dark">Hide</button>
            </div>
            <!-- #2423: in Words mode the end-time bar moves in here, so the screen stays clean. -->
            <div id="svc-op-extra"></div>
            <div id="svc-op-body"></div>
            <!-- #2073 — rounds/canon "drive a round" strip. Additive to the
                 shared ServiceBroadcaster console above it, never a fork of
                 it (js/modules/service-broadcast.js is untouched): this
                 page already OWNS the apiCall() the broadcaster calls
                 through, so it observes that SAME function to learn which
                 song/section is currently live, then asks the ONE public
                 song-page endpoint for that song's rounds — no new API
                 action, no schema change. Hidden until the live song
                 actually has a round; see wireRoundPanel() below. -->
            <div id="svc-round-panel" class="d-none mt-2 pt-2 border-top">
                <div class="d-flex align-items-center flex-wrap gap-2">
                    <span class="small text-secondary"><i aria-hidden="true" class="bi bi-arrow-repeat me-1"></i>Round:</span>
                    <select id="svc-round-select" class="form-select form-select-sm w-auto" aria-label="Which round to drive"></select>
                    <button type="button" id="svc-round-prev" class="btn btn-outline-dark btn-sm">◀ Step</button>
                    <button type="button" id="svc-round-play" class="btn btn-outline-dark btn-sm">Play</button>
                    <button type="button" id="svc-round-next" class="btn btn-outline-dark btn-sm">Step ▶</button>
                    <span id="svc-round-counter" class="small text-secondary"></span>
                </div>
            </div>
        </div>
    </div>

    <?php if ($schemaReady && $venues): ?>
    <script type="module">
        /* Module so it can import the shared broadcaster (#1335 rule #26 — the
           projection laptop + the leader device share ONE driver core). */
        import { ServiceBroadcaster } from '/js/modules/service-broadcast.js';
        import { createServiceEndBar } from '/js/modules/service-end-bar.js';
        /* #2073 — rounds/canon "drive a round" strip. Reuses the SAME pure
           timeline function present-mode.js's own projector uses (rule
           #22 — never a third hand-written copy of this maths); see
           wireRoundPanel() below for the full "why". */
        import { roundTimeline, createRoundAutoAdvance } from '/js/modules/present-mode.js';
        /* #2079 — a projector display going to sleep mid-service is the
           single worst version of the "screen goes dark" fault this whole
           feature exists to fix, so this page is one of the two remaining
           surfaces it's wired into. Same shared helper present-mode.js
           already uses (rule #22) — never a local re-implementation. */
        import { acquireWakeLock, releaseWakeLock } from '/js/utils/wake-lock.js';
        import { formatInstant } from '/js/utils/datetime.js';

        /* JSON_HEX_* so an org-admin-controlled venue/schedule Name containing a
           script-closing sequence (or < > & ' ") can't break out of this inline
           module — the established convention (tiers.php, musicians.php).
           NOTE: this comment must not write that closing sequence literally
           either; the HTML parser terminates the <script> on the raw bytes
           regardless of JS comment syntax. */
        const VENUES = <?= json_encode($venues, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const DOW = <?= json_encode($DOW, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const JOIN_BASE = <?= json_encode($joinBase, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        /* QR is now served by the same-origin /qr endpoint (CueRCode-backed,
           owner directive 2026-08-05) — no client-side QR library is loaded here
           any more; renderQr() below just points an <img> at it. */
        const ROTATE_MS = 30000;
        /* #2423: the church service extras (words on this screen, run from a set list). false = exactly the old page. */
        const EXTRAS = <?= json_encode($extrasOn) ?>;
        let session = null, rotateTimer = null, broadcaster = null;

        /* #2073 — round-driver state. `service-broadcast.js` (untouched by
           this feature — see its own file for why) is the only thing that
           knows which song/section is currently live; this page learns it
           by OBSERVING the same `apiCall()` it already owns and passes into
           that console (apiCallForBroadcaster() below), rather than forking
           any of the broadcaster's own logic. */
        let roundActiveSongId = null, roundLastSongId = null, roundLastComponentIndex = null;
        let roundList = [], roundActiveRound = null, roundActiveTimeline = null, roundStep = 0, roundPlayer = null, roundFetchToken = 0;

        const venueSel = document.getElementById('svc-venue');
        const schedSel = document.getElementById('svc-schedule');
        const dateInp  = document.getElementById('svc-date');
        const startBtn = document.getElementById('svc-start-btn');
        const startErr = document.getElementById('svc-start-error');
        const overlay  = document.getElementById('svc-projection');
        const console_ = document.getElementById('svc-op-console');
        const consoleBody = document.getElementById('svc-op-body');
        const toggleBtn = document.getElementById('svc-op-toggle');

        /* #1840 §6.4 — projector corner-bug operator toggle. PER-DEVICE
           localStorage (this projection screen, not an org setting) — a
           projection laptop is stable/venue-bound, so "this screen, this
           room" matches how the preference is actually exercised. Default
           ON: uploading a resolvable logo is already the org's deliberate
           opt-in (no logo = the toggle changes nothing), and a default-OFF
           toggle on a screen operators rarely explore is the
           undiscovered-feature failure class this repo documents
           elsewhere (rule #30's lesson, generalised). Wrapped in try/catch
           (private-window safe), falling back to ON on any storage error. */
        const LOGO_PREF_KEY = 'ihymns_svcproj_logo';
        function logoPrefGet() {
            try {
                const v = localStorage.getItem(LOGO_PREF_KEY);
                return v === null ? true : v === '1';
            } catch (_e) { return true; }
        }
        function logoPrefSet(on) {
            try { localStorage.setItem(LOGO_PREF_KEY, on ? '1' : '0'); } catch (_e) { /* private window — no-op */ }
        }

        /* #2423 (D-135 answer 5): "Words" mode. The modules are loaded only when the extras are on, so with them off
           this page loads and runs exactly as before. */
        let EX = null;
        let showMode = 'code', screenWords = null, screenFeed = null, restoreCookie = null;
        if (EXTRAS) {
            const mods = await Promise.all([
                import('/js/modules/service-screen-words.js'),
                import('/js/modules/service-screen-feed.js'),
                import('/js/utils/presence-identity.js'),
            ]);
            EX = { words: mods[0], feed: mods[1], ident: mods[2] };
            showMode = EX.words.showPrefGet();
        }
        const stageEl = document.getElementById('svc-words-stage');
        const wordsStatusEl = document.getElementById('svc-words-status');
        const showBtn = document.getElementById('svc-op-show');
        const showRadios = { code: document.getElementById('svc-show-code'), words: document.getElementById('svc-show-words') };
        const codeOnlyNote = document.getElementById('svc-codeonly-note');
        const endBarMountEl = document.getElementById('svc-end-bar-mount');
        const endErrEl = document.getElementById('svc-end-err');
        const opExtraEl = document.getElementById('svc-op-extra');

        /** Where the end-time bar lives: on the screen in code mode, inside the (collapsed) console in words mode. */
        function placeEndBar() {
            if (!EXTRAS || !opExtraEl) { return; }
            if (showMode === 'words') {
                opExtraEl.appendChild(endBarMountEl);
                opExtraEl.appendChild(endErrEl);
            } else {
                overlay.appendChild(endBarMountEl);
                overlay.appendChild(endErrEl);
            }
        }
        function reflectShowControls() {
            if (!EXTRAS) { return; }
            if (showRadios.code) { showRadios.code.checked = showMode === 'code'; }
            if (showRadios.words) { showRadios.words.checked = showMode === 'words'; }
            if (showBtn) {
                showBtn.classList.toggle('active', showMode === 'words');
                showBtn.setAttribute('aria-pressed', showMode === 'words' ? 'true' : 'false');
            }
            /* Step 0: the "code only" sentence is shown whenever the words are not (always, with the extras off). */
            if (codeOnlyNote) { codeOnlyNote.hidden = showMode === 'words'; }
            EX.words.applyShowMode(overlay, showMode);
            placeEndBar();
        }
        /** The words stage: draws what the service is on, from its OWN pass into the service. */
        function startWords() {
            if (!EXTRAS || showMode !== 'words' || !session || screenFeed) { return; }
            const myFeedSession = session;
            let licence = null;   /* the church's CCLI number, asked for from the server now (D-141); null = no licence line */
            screenWords = EX.words.createScreenWords({
                mount: stageEl,
                fetchSong: function (id) {
                    /* Only a clear "no" (404, 410, or a song with nothing to show) is "can't be shown". A blink, a 503 or a
                       429 rejects, and the words screen tries again with a pause (review fix S4). */
                    return apiCallRaw('song_detail', { method: 'GET', query: '&id=' + encodeURIComponent(id) }).then(function (r) {
                        if (r.status === 404 || r.status === 410) { return null; }
                        if (r.status < 200 || r.status >= 300) { throw new Error('http ' + r.status); }
                        /* A 200 whose body cannot be read, or that has no song, is a blink too: retry, never "can't be shown" (review round 2). */
                        if (!r.parsed || !r.data || !r.data.song) { throw new Error('unreadable song answer'); }
                        return r.data.song;
                    });
                },
                getLicence: function () { return licence; },
                onDisplayState: function (st) { overlay.setAttribute('data-display', st); },
            });
            screenFeed = EX.feed.createScreenFeed({
                getCode: function () { const c = document.getElementById('svc-proj-code').textContent; return /^[A-Z0-9]{4,12}$/.test(c) ? c : ''; },
                onUpdate: function (d) { if (screenWords) { screenWords.update(d); } },
                onToken: function (t) {
                    /* The licence pass: the song reader looks at this one cookie. Borrow it for the screen's pass, and give the
                       browser's earlier value back when words stop (switch-off, service end, page close). */
                    if (restoreCookie) { restoreCookie(); }
                    restoreCookie = EX.ident.swapPresenceCookie(t);
                },
                onStatus: function (t) { if (wordsStatusEl) { wordsStatusEl.textContent = t; } },
                onEnded: function () {
                    stopWords();
                    /* Say so, and offer to start again: never a silent blank screen (review fix M4). */
                    if (wordsStatusEl) { wordsStatusEl.textContent = 'The words have stopped. Press Words to start them again.'; }
                },
            });
            const feed = screenFeed;
            /* The words start at once: the licence question must never hold them up. The licence line is asked for in the
               background (5 s limit); if it did not come, ask once more a little later, and the next picture shows it. */
            const feed = screenFeed;
            const askLicence = function (isRetry) {
                let finished = false;
                const give = function () {
                    if (finished) { return; }
                    finished = true;
                    if (!isRetry && screenFeed === feed && licence === null) { setTimeout(function () { if (screenFeed === feed && licence === null) { askLicence(true); } }, 15000); }
                };
                const timer = setTimeout(give, 5000);
                apiCall('service_code_current', { method: 'GET', query: '&sessionId=' + encodeURIComponent(String(myFeedSession.sessionId)) + '&licence=1' })
                    .then(function (d) {
                        if (screenFeed !== feed) { return; }
                        if (d && d.ok && typeof d.ccliNumber === 'string') { licence = d.ccliNumber; finished = true; if (screenWords) { screenWords.refit(); } }
                    })
                    .catch(function () { /* no licence line yet */ })
                    .then(function () { clearTimeout(timer); give(); });
            };
            feed.start();
            askLicence(false);
        }
        function stopWords() {
            if (!EXTRAS) { return; }
            if (screenFeed) { screenFeed.stop(); screenFeed = null; }
            if (restoreCookie) { restoreCookie(); restoreCookie = null; }
            if (screenWords) { screenWords.destroy(); screenWords = null; }
            if (wordsStatusEl) { wordsStatusEl.textContent = ''; }
            overlay.removeAttribute('data-display');
        }
        function setShowMode(mode) {
            if (!EXTRAS) { return; }
            showMode = mode === 'words' ? 'words' : 'code';
            EX.words.showPrefSet(showMode);
            reflectShowControls();
            if (showMode === 'words') {
                if (session) { console_.classList.add('collapsed'); toggleBtn.textContent = 'Drive songs'; }
                startWords();
            } else {
                stopWords();
            }
        }

        const logoImg = document.getElementById('svc-proj-logo');
        const logoSetupCheck = document.getElementById('svc-logo-toggle-setup');
        const logoOpToggle = document.getElementById('svc-op-logo-toggle');
        /* Set by the start handler below to whichever venue is live, so the
           operator-console toggle (which has no venue context of its own)
           can re-apply it. null while no session is active. */
        let currentVenueForLogo = null;

        /** Reflect the CURRENT stored preference onto both controls (setup
         *  checkbox + operator button) — called on boot and after either
         *  control changes it, so the two never disagree. */
        function logoPrefReflectControls() {
            const on = logoPrefGet();
            if (logoSetupCheck) { logoSetupCheck.checked = on; }
            if (logoOpToggle) {
                logoOpToggle.classList.toggle('active', on);
                logoOpToggle.setAttribute('aria-pressed', on ? 'true' : 'false');
            }
        }

        /** Show/hide #svc-proj-logo for the CURRENT session's venue, honouring
         *  the toggle. `<img onerror>`/`onload` — never a broken-image glyph
         *  on a wall (§6.2/§A of the plan); called on session start AND
         *  whenever the operator flips the toggle mid-service. */
        function logoApplyForVenue(venue) {
            if (!logoImg) { return; }
            const url = venue && venue.OrgLogoUrl;
            if (!logoPrefGet() || !url) {
                logoImg.classList.add('d-none');
                logoImg.removeAttribute('src');
                return;
            }
            if (logoImg.getAttribute('src') !== url) {
                logoImg.src = url;
            }
            /* If already loaded (cached), the load/error handlers below have
               already fired once — re-check readiness directly. */
            if (logoImg.complete && logoImg.naturalWidth > 0) {
                logoImg.classList.remove('d-none');
            }
        }
        if (logoImg) {
            logoImg.addEventListener('load', function () { logoImg.classList.remove('d-none'); });
            logoImg.addEventListener('error', function () {
                logoImg.classList.add('d-none');
                logoImg.removeAttribute('src');
            });
        }
        logoPrefReflectControls();
        if (logoSetupCheck) {
            logoSetupCheck.addEventListener('change', function () {
                logoPrefSet(logoSetupCheck.checked);
                logoPrefReflectControls();
            });
        }
        if (logoOpToggle) {
            logoOpToggle.addEventListener('click', function () {
                logoPrefSet(!logoPrefGet());
                logoPrefReflectControls();
                logoApplyForVenue(currentVenueForLogo);
            });
        }

        /* #2423: the "what this screen shows" choice, from the set-up card and from the operator console. */
        if (EXTRAS) {
            reflectShowControls();
            if (showRadios.code) { showRadios.code.addEventListener('change', function () { if (showRadios.code.checked) { setShowMode('code'); } }); }
            if (showRadios.words) { showRadios.words.addEventListener('change', function () { if (showRadios.words.checked) { setShowMode('words'); } }); }
            if (showBtn) {
                showBtn.addEventListener('click', function () {
                    /* In words mode with nothing running (the words stopped by themselves), the button starts them again. */
                    if (showMode === 'words' && !screenFeed && session) { startWords(); return; }
                    setShowMode(showMode === 'words' ? 'code' : 'words');
                });
            }
            /* The browser's earlier licence pass goes back if this tab borrowed it and never gave it back (a crash, a reload). */
            EX.ident.recoverBorrowedPresenceCookie();
            /* The browser's earlier licence pass goes back if the page is closed or hidden for good, and the words start
               again if the page comes back from the browser's back-forward cache. */
            window.addEventListener('pagehide', function () { stopWords(); });
            window.addEventListener('pageshow', function (ev) { if (ev && ev.persisted && showMode === 'words' && session) { startWords(); } });
        }

        /* Default date = today (LOCAL, #1576). ELI5: `toISOString()` always
           reports the UTC calendar date, not the operator's own "today" —
           for a venue WEST of UTC (most of the Americas), local evening
           already falls on the NEXT UTC calendar day (e.g. 7pm US Eastern
           is already after midnight UTC), so an operator starting an
           evening service saw TOMORROW's date pre-filled instead of
           today's. DETAILED: `toLocaleDateString('en-CA')` happens to
           render as 'YYYY-MM-DD' (the en-CA locale's format, and exactly
           the shape an <input type="date"> value needs) but — unlike
           `toISOString()` — it's computed from the browser's LOCAL
           clock/timezone, not UTC. See
           https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Date/toLocaleDateString */
        dateInp.value = new Date().toLocaleDateString('en-CA');

        VENUES.forEach(function (v) {
            const o = document.createElement('option');
            o.value = String(v.Id); o.textContent = v.Name;
            venueSel.appendChild(o);
        });
        function fillSchedules() {
            schedSel.innerHTML = '';
            const v = VENUES.find(function (x) { return String(x.Id) === venueSel.value; });
            const none = document.createElement('option'); none.value = ''; none.textContent = '— ad-hoc (no set time) —'; schedSel.appendChild(none);
            (v && v.schedules || []).forEach(function (s) {
                const o = document.createElement('option'); o.value = String(s.Id);
                const d = DOW[String(s.DayOfWeek)] || '';
                o.textContent = (s.Title || 'Service') + (d ? ' · ' + d : '') + ' ' + String(s.StartTime || '').slice(0, 5);
                schedSel.appendChild(o);
            });
        }
        venueSel.addEventListener('change', fillSchedules);
        fillSchedules();

        /* Shared call shape the ServiceBroadcaster expects: (action, {method,query,body}).
           Cookie-authed (same-origin); X-Requested-With satisfies the CSRF guard. */
        /* The same call, but the answer also says the HTTP status: { status, data }. (#2423: the words screen must tell a clear
           "no" (404/410) from a blink (a network error, 503, 429), so it needs the status. A network failure rejects.) */
        function apiCallRaw(action, opts) {
            opts = opts || {};
            const init = { method: opts.method || 'GET', headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store' };
            if (opts.body) { init.headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(opts.body); }
            return fetch('/api?action=' + action + (opts.query || ''), init).then(function (r) {
                return r.json().then(function (data) { return { status: r.status, data: data, parsed: true }; }, function () { return { status: r.status, data: {}, parsed: false }; });
            });
        }
        function apiCall(action, opts) {
            return apiCallRaw(action, opts).then(function (r) { return r.data; });
        }

        /* #2073 — the SAME call shape as apiCall() above, wrapped so this page
           can OBSERVE every `service_broadcast` the console makes (song id +
           section) without altering what it sends or how it behaves — passed
           to `new ServiceBroadcaster({apiCall: …})` below INSTEAD of the bare
           apiCall, never a change to service-broadcast.js itself. */
        function apiCallForBroadcaster(action, opts) {
            if (action === 'service_broadcast' && opts && opts.body) {
                if (opts.body.componentIndex !== undefined) { roundLastComponentIndex = opts.body.componentIndex; }
                if (opts.body.songId) {
                    roundLastSongId = opts.body.songId;
                    onRoundDriverSongChanged(opts.body.songId);
                } else if (!opts.body.state || !opts.body.state.round) {
                    /* Moving to a step card (no song): stop any round that is still auto-playing (#2423, review fix M3). */
                    roundLastSongId = null;
                    onRoundDriverSongChanged(null);
                }
            }
            return apiCall(action, opts);
        }

        /* ---- Rounds/canon driver strip (#2073) ------------------------------
           A round is several voices singing the SAME words, staggered. The
           step-by-step schedule is public data already on the song page
           itself (`.page-song[data-voice-rounds]`, server-rendered by
           includes/voice_parts_render.php) — this fetches that SAME public
           fragment the congregation's own browsers already load
           (`/api?page=song`, no new API surface) whenever the console
           changes song, and offers Prev/Play/Next controls that broadcast
           `state.round` through the EXISTING service_broadcast action (the
           StateJson `round` key includes/service_mode.php's
           serviceMode_cleanState() already validates). Entirely additive:
           a song with no round leaves this panel hidden and the ordinary
           console untouched. */
        const roundPanelEl = document.getElementById('svc-round-panel');
        const roundSelectEl = document.getElementById('svc-round-select');
        const roundPrevBtn = document.getElementById('svc-round-prev');
        const roundPlayBtn = document.getElementById('svc-round-play');
        const roundNextBtn = document.getElementById('svc-round-next');
        const roundCounterEl = document.getElementById('svc-round-counter');

        function stopRoundPanelPlayback() {
            if (roundPlayer) { roundPlayer.stop(); roundPlayer = null; }
        }

        function computeRoundTimeline(round) {
            /* `.page-song[data-voice-rounds]` is deliberately sparse today
               (see present-mode.js's own header) — the same defaulting
               applies here so this panel and the projector can never
               disagree about what a given round/step means. */
            const voicesForTimeline = (round.voices || []).map(function (v) {
                return {
                    number: v.number,
                    entryBasis: (v.entryMs !== null && v.entryMs !== undefined) ? 'ms' : 'lines',
                    entryLines: v.entryLines || 0,
                    entryBeats: null,
                    entryMs: (v.entryMs !== null && v.entryMs !== undefined) ? v.entryMs : null,
                    timesThrough: null,
                };
            });
            return roundTimeline(
                { timesThrough: null, endingMode: round.endingMode, bpm: null, beatsPerLine: null, codaLineIds: round.codaLineIds || [] },
                voicesForTimeline,
                round.lineIds,
                {},
                {}
            );
        }

        function roundKindLabel(round) {
            return round.label || ({ round: 'Round', canon: 'Canon', 'partner-song': 'Partner song' }[round.kind] || 'Round');
        }

        function updateRoundCounter() {
            const total = roundActiveTimeline ? roundActiveTimeline.steps.length : 0;
            roundCounterEl.textContent = total > 0 ? ('Step ' + (roundStep + 1) + ' of ' + total) : '';
            roundPrevBtn.disabled = roundStep <= 0;
            roundNextBtn.disabled = total === 0 || roundStep >= total - 1;
            roundPlayBtn.disabled = !roundActiveTimeline || roundActiveTimeline.basis === 'lines' || total < 2;
            roundPlayBtn.textContent = roundPlayer ? 'Pause' : 'Play';
            roundPlayBtn.setAttribute('aria-pressed', roundPlayer ? 'true' : 'false');
        }

        function broadcastRoundStep() {
            if (!session || !roundActiveRound || !broadcaster) { return; }
            /* #2423: the round goes through the broadcaster's ONE state builder (setRound), which resends the SAME
               song and section with it and queues behind any change already waiting. The page no longer posts its own
               state, which used to replace everything else the service state held (the set-list place). */
            broadcaster.setRound({ id: roundActiveRound.id, step: roundStep, playing: !!roundPlayer, startedAt: null, layout: 'split' });
            updateRoundCounter();
        }

        function selectRound(round) {
            stopRoundPanelPlayback();
            roundActiveRound = round;
            roundActiveTimeline = computeRoundTimeline(round);
            roundStep = 0;
            broadcastRoundStep();
        }

        function showRoundPanel(rounds) {
            roundList = rounds;
            roundSelectEl.innerHTML = '';
            rounds.forEach(function (r, i) {
                const opt = document.createElement('option');
                opt.value = String(i);
                opt.textContent = roundKindLabel(r);
                roundSelectEl.appendChild(opt);
            });
            roundSelectEl.value = '0';
            roundPanelEl.classList.remove('d-none');
            selectRound(rounds[0]);
        }

        function hideRoundPanel() {
            stopRoundPanelPlayback();
            roundList = [];
            roundActiveRound = null;
            roundActiveTimeline = null;
            roundPanelEl.classList.add('d-none');
        }

        /* Fetches the SAME public song fragment the congregation's own
           browsers load, purely to read its (deliberately public, non-
           secret) `data-voice-rounds` attribute — never a new API action.
           `roundFetchToken` discards a slow response for a song the
           operator has already moved past (the console can advance songs
           faster than this fetch resolves on a slow venue connection). */
        function onRoundDriverSongChanged(songId) {
            if (songId === roundActiveSongId) { return; }
            roundActiveSongId = songId;
            hideRoundPanel();
            const myToken = ++roundFetchToken;
            if (!songId) { return; }   /* a step card (Prayer...) or nothing showing: no round, and no auto-play left running (#2423) */
            fetch('/api?page=song&id=' + encodeURIComponent(songId), { credentials: 'same-origin' })
                .then(function (r) { return r.text(); })
                .then(function (html) {
                    if (myToken !== roundFetchToken) { return; }   // superseded by a newer song change
                    const doc = new DOMParser().parseFromString(html, 'text/html');
                    const el = doc.querySelector('.page-song[data-voice-rounds]');
                    if (!el) { return; }
                    const parsed = JSON.parse(el.getAttribute('data-voice-rounds'));
                    const rounds = Array.isArray(parsed)
                        ? parsed.filter(function (r) { return r && Array.isArray(r.lineIds) && r.lineIds.length > 0 && Array.isArray(r.voices) && r.voices.length > 0; })
                        : [];
                    if (myToken === roundFetchToken && rounds.length > 0) { showRoundPanel(rounds); }
                })
                .catch(function () { /* no rounds panel this song — the ordinary console keeps working */ });
        }

        roundSelectEl.addEventListener('change', function () {
            const idx = parseInt(roundSelectEl.value, 10);
            if (Number.isInteger(idx) && roundList[idx]) { selectRound(roundList[idx]); }
        });
        roundPrevBtn.addEventListener('click', function () {
            if (roundStep > 0) { stopRoundPanelPlayback(); roundStep--; broadcastRoundStep(); }
        });
        roundNextBtn.addEventListener('click', function () {
            const total = roundActiveTimeline ? roundActiveTimeline.steps.length : 0;
            if (roundStep < total - 1) { stopRoundPanelPlayback(); roundStep++; broadcastRoundStep(); }
        });
        roundPlayBtn.addEventListener('click', function () {
            if (roundPlayer) { stopRoundPanelPlayback(); updateRoundCounter(); return; }
            if (!roundActiveTimeline || roundActiveTimeline.basis === 'lines' || roundActiveTimeline.steps.length < 2) { return; }
            if (roundStep >= roundActiveTimeline.steps.length - 1) { roundStep = 0; }
            roundPlayer = createRoundAutoAdvance(roundActiveTimeline.steps, {
                onStep: function (i) {
                    roundStep = i;
                    broadcastRoundStep();
                    if (i >= roundActiveTimeline.steps.length - 1) { stopRoundPanelPlayback(); updateRoundCounter(); }
                },
            });
            roundPlayer.start(roundStep);
            broadcastRoundStep();
        });

        /* ---- QR join code (#1339 "buildable half") -------------------------
           Renders a scannable QR of the join URL beside the typed code — an
           ACCELERATOR, never a replacement (rule from the issue brief): the
           typed code is the authoritative, always-visible, screen-reader
           fallback whether or not the QR ever renders.

           QR source: the same-origin /qr endpoint, which generates the code
           via our CueRCode service server-side (owner directive 2026-08-05 — QR
           via CueRCode across iHymns; the secret key never reaches this page).
           This replaced the old client-side vendored `qrcode-generator` dynamic
           import. /qr answers 503 when CueRCode isn't configured/reachable,
           so the <img> simply fails to load and the typed-code fallback shows —
           and a new code rotation (30s later) issues a fresh <img> that retries. */
        const qrWrap = document.getElementById('svc-proj-qr-wrap');
        const qrBox = document.getElementById('svc-proj-qr');
        const qrFallback = document.getElementById('svc-proj-qr-fallback');

        /* The real join route (js/modules/service-follow.js's joinService() +
           the anonymous POST-only `service_join` action in api.php) never
           auto-joins from a URL — a congregant types the code into the
           "Join a live service" prompt. Scanning this URL saves the trip to
           find the site + the button: it opens straight to the app (same
           origin this session is bound to, so the #1268/rule-#26 Channel
           wall is automatic). #1770 C6 — `service-follow.js`'s init() now
           READS this `svc_code` param (it didn't for the QR's first ~5
           weeks live, #1339→#1770 — the standing rule-#33 gap the #1770
           plan's analysis flagged): it strips the param, validates it with
           the same fold a typed code goes through, and opens a one-tap
           CONFIRM prompt pre-filled with the code — never an auto-join
           (anti-probe + no join-on-prefetch/link-preview). */
        function joinUrlFor(code) {
            return JOIN_BASE + '/?svc_code=' + encodeURIComponent(code);
        }

        function renderQr(code) {
            if (!qrBox || !qrWrap || !qrFallback || !code) return;
            /* SVG scales, so a fixed 512 canvas is crisp at any projector size. */
            /* "/qr", never "/qr.php" — the extensionless .htaccess alias
               (rules #33/#38) is the only reachable route; see .htaccess. */
            const src = '/qr?data=' + encodeURIComponent(joinUrlFor(code)) + '&format=svg&size=512';
            const img = document.createElement('img');
            img.alt = 'QR code to join the service';
            img.className = 'img-fluid';
            /* Listeners attached BEFORE src is set (below) so a cached instant
               load can't fire before we're listening. */
            img.addEventListener('load', function () {
                qrWrap.classList.remove('d-none');
                qrFallback.classList.add('d-none');
                qrFallback.textContent = '';
            });
            img.addEventListener('error', function () {
                /* Never a blank box — hide the QR card and point at the still-
                   working typed code. /qr answers 503 when CueRCode isn't
                   configured/reachable. console.error so /manage/*'s error
                   monitor (#1599) surfaces it even though nobody watches the
                   projector's console. */
                console.error('[service-projection] QR image failed to load from /qr');
                qrBox.innerHTML = '';
                qrWrap.classList.add('d-none');
                qrFallback.classList.remove('d-none');
                qrFallback.textContent = 'QR code unavailable right now — use the code above.';
            });
            qrBox.innerHTML = '';
            qrBox.appendChild(img);
            img.src = src;
        }

        /* #2423 (D-135): the end time and Add time. The server owns the end; this only shows what it last said. */
        const endBar = createServiceEndBar({
            mount: document.getElementById('svc-end-bar-mount'),
            apiCall: apiCall,
            getSessionId: function () { return session ? session.sessionId : 0; },
            onEnded: function () { teardown(); }
        });

        /* Reads a code answer: ONLY the reason word session_ended means the service is over (#2423 R5/R6). */
        function applyCodeAnswer(d) {
            if (d && d.reason === 'session_ended') { startErr.textContent = 'The service has ended.'; teardown(); return; }
            if (d && d.ok && d.code) { showCode(d.code); endBar.update(d.endsAt); }
        }

        function showCode(code) {
            document.getElementById('svc-proj-code').textContent = code || '······';
            document.getElementById('svc-proj-url').textContent = JOIN_BASE.replace(/^https?:\/\//, '') + '  ·  Join live';
            renderQr(code);
        }
        function startRotate() {
            if (rotateTimer) clearInterval(rotateTimer);
            rotateTimer = setInterval(function () {
                if (!session) return;
                apiCall('service_code_rotate', { method: 'POST', body: { sessionId: session.sessionId } }).then(applyCodeAnswer).catch(function () {});
            }, ROTATE_MS);
        }

        function teardown() {
            /* Let the screen sleep normally again (#2079) — unconditional and
               first, mirroring present-mode.js's own close(), because this
               is the ONE place every end-of-session path funnels through
               (the End button below AND the broadcaster's own
               onSessionEnded callback). Safe to call even when no session
               was ever started: releaseWakeLock() is documented as safe to
               call more times than acquire was — the count never drops
               below zero, so this is a genuine no-op in that case. */
            releaseWakeLock();
            stopWords();
            if (rotateTimer) { clearInterval(rotateTimer); rotateTimer = null; }
            if (broadcaster) { broadcaster.destroy(); broadcaster = null; }
            /* #2073 — the round panel's own auto-advance timer is the OTHER
               live timer this page can start; rule #32's sibling in
               .claude/CLAUDE.md applies here exactly as it does to
               present-mode.js's projector. */
            hideRoundPanel();
            roundActiveSongId = null;
            roundLastSongId = null;
            roundLastComponentIndex = null;
            session = null;
            endBar.setEnded();
            overlay.classList.remove('active');
            /* #1840 — clear the corner bug with everything else; the NEXT
               session re-applies logoApplyForVenue() for its own venue. */
            currentVenueForLogo = null;
            if (logoImg) { logoImg.classList.add('d-none'); logoImg.removeAttribute('src'); }
        }

        startBtn.addEventListener('click', function () {
            startErr.textContent = '';
            startBtn.disabled = true;
            const v = VENUES.find(function (x) { return String(x.Id) === venueSel.value; });
            apiCall('service_session_start', { method: 'POST', body: {
                venueId: parseInt(venueSel.value, 10),
                scheduleId: schedSel.value ? parseInt(schedSel.value, 10) : 0,
                occurrenceDate: dateInp.value
            } }).then(function (d) {
                startBtn.disabled = false;
                if (!d || !d.ok) { startErr.textContent = (d && d.error) || 'Could not start the service.'; return; }
                session = d;
                endBar.update(d.occurrenceEnd ? d.occurrenceEnd.replace(' ', 'T') + 'Z' : '');
                document.getElementById('svc-proj-venue').textContent = (v ? v.Name : '');
                /* #1425 — surface the numeric session id for the app mirror. */
                document.getElementById('svc-op-session').textContent = 'Session #' + session.sessionId;
                showCode(d.code);
                overlay.classList.add('active');
                /* Keep the screen awake for as long as this projector is
                   driving a live service (#2079). Paired with the release in
                   teardown() above. Deliberately NOT awaited — the request
                   can be refused (an unsupported browser, an OS/battery
                   policy) and the projection must carry on exactly the same
                   either way; the always-visible typed join code is the
                   fallback either way, same as the QR image. */
                acquireWakeLock();
                /* #1840 §6.1/§6.4 — apply the server-resolved corner-bug URL
                   for THIS venue, honouring the operator's current toggle. */
                currentVenueForLogo = v || null;
                logoApplyForVenue(currentVenueForLogo);
                startRotate();
                /* Mount the song-driver console (the projection-laptop broadcaster). */
                broadcaster = new ServiceBroadcaster({
                    apiCall: apiCallForBroadcaster,
                    sessionId: session.sessionId,
                    mount: consoleBody,
                    onSessionEnded: function () { teardown(); },
                    runEnabled: EXTRAS,   /* #2423: "Choose a set list" (off until the extras are switched on) */
                });
                broadcaster.init();
                if (EXTRAS) {
                    reflectShowControls();
                    /* Words mode starts with the console folded away, so the screen is clean for the room. */
                    if (showMode === 'words') { console_.classList.add('collapsed'); toggleBtn.textContent = 'Drive songs'; startWords(); }
                }
            }).catch(function () { startBtn.disabled = false; startErr.textContent = 'Network error.'; });
        });

        toggleBtn.addEventListener('click', function () {
            const collapsed = console_.classList.toggle('collapsed');
            toggleBtn.textContent = collapsed ? 'Drive songs' : 'Hide';
        });

        document.getElementById('svc-end-btn').addEventListener('click', async function () {
            if (!session) { teardown(); return; }
            /* #2423: ask first (a stray tap used to end the service for everyone), and only close the screen when
               the server confirms, so the leader's screen never looks ended while the service is still live. */
            if (!(await window.iHymnsConfirm.confirm({ body: 'End the service for everyone following it?', confirmLabel: 'End service' }))) { return; }
            document.getElementById('svc-end-err').textContent = '';
            let answer = null;
            try { answer = await apiCall('service_session_end', { method: 'POST', body: { sessionId: session.sessionId } }); } catch (_e) { answer = null; }
            if (!answer || !answer.ok) {
                document.getElementById('svc-end-err').textContent = 'The service could not be ended just now. Check your connection and try again.';
                return;
            }
            teardown();
        });

        // Re-fetch the current code when the tab regains focus (timers throttle when hidden).
        document.addEventListener('visibilitychange', function () {
            if (!document.hidden && session) {
                apiCall('service_code_current', { method: 'GET', query: '&sessionId=' + session.sessionId })
                    .then(applyCodeAnswer).catch(function () {});
            }
        });

        /* ---- Presentation-app control (#1770 §4.6) ------------------------
           Only present in the DOM when $driverKeysReady && $driverKeyOrgs
           (PHP-gated above), so this whole block is a no-op elsewhere.
           Same-origin AJAX via the SAME apiCall() helper above — the
           X-Requested-With header alone satisfies validateCsrfRequest()
           (rule #29) for the two writers (mint/revoke). */
        const dkOrgSel = document.getElementById('dk-org');
        if (dkOrgSel) {
            const dkVenueSel   = document.getElementById('dk-venue');
            const dkListBody   = document.getElementById('dk-list-body');
            const dkMintForm   = document.getElementById('dk-mint-form');
            const dkMintResult = document.getElementById('dk-mint-result');

            const dkEsc = function (s) {
                return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
                    return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
                });
            };
            const dkFmtDate = function (s) {
                if (!s) return '—';
                const f = formatInstant(s, { style: 'readable' });
                return f === null ? dkEsc(s) : dkEsc(f.text);
            };

            function dkFillVenues() {
                const orgId = dkOrgSel.value;
                dkVenueSel.innerHTML = '<option value="">Any venue of this org</option>';
                VENUES.filter(function (v) { return String(v.OrgId) === orgId; }).forEach(function (v) {
                    const o = document.createElement('option');
                    o.value = String(v.Id); o.textContent = v.Name;
                    dkVenueSel.appendChild(o);
                });
            }

            function dkRenderList(keys) {
                dkListBody.innerHTML = '';
                if (!keys.length) {
                    dkListBody.innerHTML = '<tr><td colspan="6" class="text-secondary small">No driver keys yet.</td></tr>';
                    return;
                }
                keys.forEach(function (k) {
                    const venue = k.venueId ? (VENUES.find(function (v) { return v.Id === k.venueId; }) || {}).Name || ('#' + k.venueId) : 'Any';
                    const tr = document.createElement('tr');
                    if (!k.active) { tr.classList.add('text-secondary'); }
                    tr.innerHTML = '<td>' + dkEsc(k.label) + '</td>'
                        + '<td><code>' + dkEsc(k.prefix) + '…</code></td>'
                        + '<td>' + dkEsc(venue) + '</td>'
                        + '<td>' + dkEsc(k.protocol) + '</td>'
                        + '<td>' + dkFmtDate(k.lastUsedAt) + '</td>'
                        + '<td class="text-end"></td>';
                    if (k.active) {
                        const revokeBtn = document.createElement('button');
                        revokeBtn.type = 'button';
                        revokeBtn.className = 'btn btn-sm btn-outline-danger';
                        revokeBtn.textContent = 'Revoke';
                        revokeBtn.addEventListener('click', function () { dkRevoke(k.id); });
                        tr.lastElementChild.appendChild(revokeBtn);
                    } else {
                        tr.lastElementChild.textContent = 'revoked';
                    }
                    dkListBody.appendChild(tr);
                });
            }

            function dkLoadList() {
                dkListBody.innerHTML = '<tr><td colspan="6" class="text-secondary small">Loading…</td></tr>';
                apiCall('service_driver_key_list', { method: 'GET', query: '&orgId=' + encodeURIComponent(dkOrgSel.value) })
                    .then(function (d) { dkRenderList((d && d.keys) || []); })
                    .catch(function () { dkListBody.innerHTML = '<tr><td colspan="6" class="text-danger small">Could not load keys.</td></tr>'; });
            }

            async function dkRevoke(id) {
                if (!(await window.iHymnsConfirm.confirm({ body: 'Revoke this driver key? Anything using it stops working immediately.', confirmLabel: 'Revoke' }))) { return; }
                apiCall('service_driver_key_revoke', { method: 'POST', body: { id: id, orgId: parseInt(dkOrgSel.value, 10) } })
                    .then(function () { dkLoadList(); });
            }

            dkOrgSel.addEventListener('change', function () { dkFillVenues(); dkLoadList(); });
            dkFillVenues();
            dkLoadList();

            dkMintForm.addEventListener('submit', function (e) {
                e.preventDefault();
                dkMintResult.innerHTML = '';
                const label = document.getElementById('dk-label').value.trim();
                if (!label) { return; }
                const body = {
                    orgId: parseInt(dkOrgSel.value, 10),
                    label: label,
                    protocol: document.getElementById('dk-protocol').value,
                };
                const venueVal = dkVenueSel.value;
                if (venueVal) { body.venueId = parseInt(venueVal, 10); }
                apiCall('service_driver_key_mint', { method: 'POST', body: body }).then(function (d) {
                    if (!d || !d.ok) {
                        dkMintResult.innerHTML = '<span class="text-danger">' + dkEsc((d && d.error) || 'Could not mint the key.') + '</span>';
                        return;
                    }
                    /* The RAW key is shown here ONCE — the server never stores
                       it (only its SHA-256 hash), so this is the only chance
                       to copy it. user-select:all makes triple-click select
                       the whole thing. */
                    dkMintResult.innerHTML = '<div class="alert alert-warning py-2 px-3 mb-0" role="alert">'
                        + '<strong>Copy this key now — it will not be shown again:</strong><br>'
                        + '<code style="user-select:all;">' + dkEsc(d.key) + '</code></div>';
                    document.getElementById('dk-label').value = '';
                    dkLoadList();
                }).catch(function () {
                    dkMintResult.innerHTML = '<span class="text-danger">Network error.</span>';
                });
            });
        }
    </script>
    <?php endif; ?>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
