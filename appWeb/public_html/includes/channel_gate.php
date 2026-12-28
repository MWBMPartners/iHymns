<?php

declare(strict_types=1);

/**
 * iHymns — Channel Access Gate (#407)
 *
 * Makes the alpha / beta sites invite-only, by user group, when an admin
 * has switched that on for the site (#2419, D-133). Production
 * (`ihymns.app`) is always open. Called from index.php after auth and
 * entitlement helpers are loaded.
 *
 * Behaviour:
 *   - Production channel:                      do nothing.
 *   - Invite-only off for this site (default): do nothing.
 *   - Global admin, or in an allowed group:    do nothing.
 *   - Anyone else:                             render the gate page + exit.
 *
 * The gate page explains that this is a pre-release build and offers
 * a sign-in link. Requests for the API, service worker, og-image,
 * sitemap, manifest and static assets pass through untouched so that
 * the sign-in round-trip + magic-link flow still works.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'entitlements.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'channel_gate_sites.php';  /* the switch + the pure who-passes rule, #2419 */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'manage' . DIRECTORY_SEPARATOR
          . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';

/**
 * Resolve the signed-in person from the bearer-cookie set by the public API.
 * Returns [id, role], or [null, null] for guests. Kept intentionally minimal:
 * index.php needs only the id (for the group check) and the role.
 *
 * @return array{0:?int,1:?string}
 */
function _channelGateCurrentWho(): array
{
    /* Cookie issued by api.php on auth_login/register/magic-link (#390) */
    $token = $_COOKIE['ihymns_auth'] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/i', $token)) {
        return [null, null];
    }
    try {
        $db = getDbMysqli();
        $stmt = $db->prepare(
            'SELECT u.Id, u.Role
               FROM tblApiTokens t
               JOIN tblUsers u ON u.Id = t.UserId
              WHERE t.Token = ? AND t.ExpiresAt > ? AND u.IsActive = 1'
        );
        $tokenHash = hash('sha256', $token);
        $now       = gmdate('Y-m-d H:i:s');
        $stmt->bind_param('ss', $tokenHash, $now);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? [(int)$row['Id'], (string)$row['Role']] : [null, null];
    } catch (\Throwable $_e) {
        return [null, null];
    }
}

/**
 * Main entry point. $devStatus is 'Alpha', 'Beta', or null (production).
 *
 * Reconnected in #2419 (D-133). Off by default: nothing happens until an admin switches
 * invite-only on for this site. When it is on, a global admin always passes, a person in
 * a user group that has this site ticked passes, and everyone else sees the sign-in page.
 * The rules live in includes/channel_gate_sites.php; this function only asks.
 */
function enforceChannelGate(?string $devStatus): void
{
    if ($devStatus !== 'Alpha' && $devStatus !== 'Beta') {
        return; /* Production — never gated. */
    }
    $site = strtolower($devStatus);

    /* Switched off for this site (the starting state), or unreadable: open. */
    if (!channelGateOnFor($site)) {
        return;
    }

    [$userId, $role] = _channelGateCurrentWho();

    /* A global admin passes before any group is looked at, so a wrong group setting can
       never lock the top-level admin out of the very sites they administer. */
    $inGroup = false;
    if ($role !== 'global_admin' && $userId !== null) {
        try {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'user_groups.php';
            $inGroup = userGroupAllowsSite(getDbMysqli(), $userId, $site);
        } catch (\Throwable $_e) {
            $inGroup = false; /* cannot tell: a non-admin does not pass */
        }
    }

    if (channelGateDecide(true, $role, $inGroup) !== 'deny') {
        return;
    }

    /* Render the gate page and short-circuit index.php. */
    _renderChannelGate($role !== null);
    exit;
}

function _renderChannelGate(bool $signedIn = false): void
{
    http_response_code(401);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');

    ?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>iHymns — Sign in</title>
    <link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
    <link rel="icon" type="image/png" sizes="32x32" href="/assets/icon-32.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/assets/apple-touch-icon.png">
    <meta name="robots" content="noindex, nofollow">
    <?php
    /* #1676 — Bootstrap CSS from the shared emitter, with `integrity`.
       ELI5: this sign-in page was loading Bootstrap from the internet without
       checking the file was the one we expect.
       Detail: it hardcoded 5.3.6 (a THIRD version — the editors were on 5.3.3,
       the registry on 5.3.6) and carried no SRI at all. This one matters beyond
       the admin pages because it is the gate every alpha/beta visitor without an
       entitlement sees, including while they type a password into the form
       below. Icons are skipped: the gate renders no bi-* class, so pulling the
       icon webfont here would be dead weight on the one page a first-time
       visitor loads cold. */
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'bootstrap_assets.php';
    echo ihymns_bootstrap_css_links(false);
    ?>
    <link rel="stylesheet" href="/css/app.css?v=<?= filemtime(dirname(__DIR__) . "/css/app.css") ?>">
    <style>
        body { min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 1rem; }
        .gate-card {
            background-color: var(--surface-card);
            border: 1px solid var(--card-border);
            border-radius: var(--radius-md);
            box-shadow: var(--card-shadow);
            max-width: 460px;
            width: 100%;
            padding: 2rem;
            text-align: center;
        }
        h1 { font-size: 1.5rem; margin: 1rem 0 0.5rem; }
    </style>
</head>
<body>
    <div class="gate-card">
        <h1>Restricted access</h1>
        <p class="text-muted">
            Please sign in to continue.
        </p>
        <div id="gate-msg" class="alert d-none py-2" role="alert"></div>

        <form id="gate-login-form" class="d-grid gap-2 text-start">
            <label for="gate-username" class="form-label small mb-0">Username</label>
            <input type="text" id="gate-username" class="form-control" required
                   autocomplete="username" autocapitalize="none" spellcheck="false">

            <label for="gate-password" class="form-label small mb-0 mt-1">Password</label>
            <input type="password" id="gate-password" class="form-control" required
                   autocomplete="current-password">

            <button type="submit" class="btn btn-primary mt-2">
                Sign in
            </button>
        </form>

        <a class="btn btn-link btn-sm mt-2" href="https://ihymns.app/">Go to the stable site</a>
    </div>

<script>
(function () {
    const msg  = document.getElementById('gate-msg');
    const show = (text, kind) => {
        msg.className = 'alert py-2 alert-' + kind;
        msg.textContent = text;
        msg.classList.remove('d-none');
    };
    const form = document.getElementById('gate-login-form');

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const username = document.getElementById('gate-username').value.trim();
        const password = document.getElementById('gate-password').value;
        if (!username || !password) return;
        try {
            const res = await fetch('/api?action=auth_login', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ username, password }),
            });
            const data = await res.json();
            if (!res.ok) throw new Error(data.error || 'Sign-in failed.');
            /* Server has set the HttpOnly auth cookie; reload and the
               gate will re-evaluate against the new session. */
            show('Signed in. Redirecting…', 'success');
            setTimeout(() => window.location.reload(), 400);
        } catch (err) {
            show(err.message, 'danger');
        }
    });
})();
</script>

</body>
</html>
    <?php
}
