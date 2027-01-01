<?php

/**
 * iHymns — Settings Page Template
 *
 * PURPOSE:
 * User settings and preferences page. Allows users to configure:
 *   - Theme (light, dark, high contrast, system)
 *   - Motion/animation preferences
 *   - Font size
 *   - Data & cache management
 *   - About information
 *
 * Settings are stored in localStorage and managed by settings.js.
 *
 * Loaded via AJAX: api.php?page=settings
 */

declare(strict_types=1);

/**
 * Variables provided by the calling context (api.php / index.php
 * before this template is included). Declared here so intelephense
 * can resolve the references in the body of the file (#634); the
 * runtime injection itself is unchanged.
 *
 * @var array $app  Parsed iHymns application metadata from
 *                  /includes/infoAppVer.php — keys read below
 *                  include Application.Name, Application.Version,
 *                  Application.Vendor.Name, Application.License.User
 *                  and Application.Version.Repo.Commit.
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'settings_badges.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'avatar.php';   /* #2300 W11: the one list of avatar choices */

?>

<!-- ================================================================
     SETTINGS PAGE — User preferences and app information
     ================================================================ -->
<section class="page-settings" aria-label="Settings">

    <h1 class="h4 mb-4">
        <i class="fa-solid fa-gear me-2" aria-hidden="true"></i>
        Settings
    </h1>

    <a class="visually-hidden-focusable settings-skip" href="#settings-content">Skip the section links</a>
    <nav class="settings-jump mb-4" aria-label="Settings sections">
        <ul class="settings-jump-list">
            <li><a class="settings-jump-link" href="#settings-account" data-settings-jump="account">Account</a></li>
            <li><a class="settings-jump-link" href="#settings-security" data-settings-jump="security">Security and devices</a></li>
            <li><a class="settings-jump-link" href="#settings-sync" data-settings-jump="sync">Sync</a></li>
            <li><a class="settings-jump-link" href="#settings-appearance" data-settings-jump="appearance">Appearance</a></li>
            <li><a class="settings-jump-link" href="#settings-reading" data-settings-jump="reading">Reading</a></li>
            <li><a class="settings-jump-link" href="#settings-search" data-settings-jump="search">Search and home</a></li>
            <li><a class="settings-jump-link" href="#settings-offline" data-settings-jump="offline">Offline and this device</a></li>
            <li><a class="settings-jump-link" href="#settings-exporting" data-settings-jump="exporting">Exporting</a></li>
            <li><a class="settings-jump-link" href="#settings-notifications" data-settings-jump="notifications">Notifications</a></li>
            <li><a class="settings-jump-link" href="#settings-privacy" data-settings-jump="privacy">Privacy and history</a></li>
            <li><a class="settings-jump-link" href="#settings-data" data-settings-jump="data">Your data</a></li>
            <li><a class="settings-jump-link" href="#settings-about" data-settings-jump="about">About</a></li>
        </ul>
    </nav>

    <div id="settings-content" tabindex="-1">

    <span id="tab-profile" class="settings-anchor"></span>
    <section class="settings-section" id="settings-account" aria-labelledby="settings-account-title">
        <h2 class="h5 settings-section-title" id="settings-account-title" tabindex="-1">
            <i class="fa-solid fa-user me-2" aria-hidden="true"></i>Account
        </h2>
    <!-- ============================================================
         ACCOUNT SECTION — User authentication for cross-device sync
         ============================================================ -->
    <div class="card card-settings mb-3">
        <div class="card-body">

            <!-- #2300 W5: the sync status line. Nothing personal is in this HTML (the page is a shared copy): the words are put in by
                 js/modules/sync-status.js, and the line stays hidden until somebody is signed in. -->
            <div class="d-none mb-3" data-sync-status>
                <p class="small text-muted d-flex align-items-center gap-2 flex-wrap mb-0">
                    <i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>
                    <span data-sync-status-text></span>
                    <button type="button" class="btn btn-sm btn-outline-primary sync-status-retry d-none" data-sync-retry data-settings-exempt="Retry button of the sync status line; it is not a setting.">Retry</button>
                </p>
            </div>

            <!--
                Both states default to d-none so that if JS fails to toggle
                (e.g. module load error, service worker cache stale),
                we show nothing rather than the wrong thing. settings.js
                reveals the correct one via refreshAccountSection(), and
                re-applies whenever ihymns:auth-changed fires.
            -->
            <!-- Logged-out state -->
            <div id="auth-logged-out" class="d-none">
                <p class="text-muted small mb-3">
                    Sign in to sync your set lists across devices. Your favourites
                    and settings stay on this device.
                </p>
                <div class="settings-item d-flex gap-2" data-settings-item="sign-in">
                    <button type="button" class="btn btn-primary btn-sm" id="btn-auth-login">
                        <i class="fa-solid fa-right-to-bracket me-1" aria-hidden="true"></i>
                        Sign In
                    </button>
                    <button type="button" class="btn btn-outline-primary btn-sm" id="btn-auth-register">
                        <i class="fa-solid fa-user-plus me-1" aria-hidden="true"></i>
                        Create Account
                    </button>
                
<div class="settings-item-badge mt-2"><?= settingsBadge('account-action', 'Signs you in or makes an account; it is not a preference.') ?></div>
</div>
            </div>

            <!-- Logged-in state -->
            <div id="auth-logged-in" class="d-none">
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <div>
                        <strong id="auth-display-name-text"></strong>
                        <small class="text-muted d-block" id="auth-username-text"></small>
                    </div>
                    <span class="badge bg-success"><i class="fa-solid fa-check me-1" aria-hidden="true"></i>Signed In</span>
                </div>

                <!-- Profile edit form — display name + email -->
                <form id="profile-form" class="settings-item mb-3" autocomplete="off" data-settings-item="profile">
                    <div id="profile-msg" class="alert d-none py-2 small" role="alert"></div>

                    <div class="mb-2">
                        <label for="profile-username" class="form-label small mb-1">Username</label>
                        <input type="text" id="profile-username" class="form-control" readonly>
                    </div>

                    <div class="mb-2">
                        <label for="profile-display-name" class="form-label small mb-1">Display name</label>
                        <input type="text" id="profile-display-name" class="form-control"
                               maxlength="100" autocomplete="name">
                    </div>

                    <div class="mb-2">
                        <label for="profile-email" class="form-label small mb-1">Email address</label>
                        <input type="email" id="profile-email" class="form-control"
                               maxlength="255" autocomplete="email">
                        <div id="profile-email-status" class="form-text d-none"></div>
                    </div>

                    <!-- Shown only once the email address has been edited (#2300): changing it asks for the current password. -->
                    <div class="mb-2 d-none" id="profile-password-row">
                        <label for="profile-current-password" class="form-label small mb-1">Current password</label>
                        <input type="password" id="profile-current-password" class="form-control"
                               maxlength="255" autocomplete="current-password">
                        <div class="form-text">Needed to change your email address. The new address will show as not confirmed until you open the link we email to it; we also tell the old address.</div>
                    </div>

                    <button type="submit" class="btn btn-primary btn-sm" id="profile-save-btn">
                        <i class="fa-solid fa-floppy-disk me-1" aria-hidden="true"></i>
                        Save profile
                    </button>
                
<div class="settings-item-badge mt-2"><?= settingsBadge('account-action', 'Edits the name and email on your account; it is not a preference.') ?></div>
</form>

                <!-- Picture (#616, #2300 W11). The list of choices is NOT typed here: it comes from
                     userAvatarServices() in includes/avatar.php, the one list (the browser's twin is
                     js/modules/avatar-services.js, kept in step by tests/php/test-avatar-services-lockstep.php).
                     Stored on tblUsers.AvatarService; no choice means initials, so nobody contacts an
                     outside service unless they chose one. The photo (kept on this site) is handled by
                     js/modules/settings.js + js/modules/avatar-crop.js. -->
                <form id="avatar-form" class="settings-item mb-3 pt-3 border-top" autocomplete="off" data-settings-item="avatar-source">
                    <h3 class="h6 mb-1">Picture</h3>
                    <p class="text-muted small mb-2">
                        The round picture shown for you when you're signed in. Unless you choose otherwise it is
                        your initials, drawn on this device. Choosing an outside service sends that service a
                        scrambled form of your email address.
                    </p>
                    <div id="avatar-msg" class="alert d-none py-2 small" role="alert"></div>

                    <?php foreach (userAvatarServices() as $avKey => $avDef): ?>
                    <?php if (!$avDef['selectable']) { continue; } ?>
                    <div class="form-check small">
                        <input class="form-check-input" type="radio" name="avatar_service" value="<?= htmlspecialchars($avKey) ?>" id="avatar-svc-<?= htmlspecialchars($avKey) ?>">
                        <label class="form-check-label" for="avatar-svc-<?= htmlspecialchars($avKey) ?>">
                            <strong><?= htmlspecialchars($avDef['label']) ?></strong>
                            — <?= htmlspecialchars($avDef['note']) ?>
                        </label>
                    </div>
                    <?php endforeach; ?>

                    <div id="avatar-photo-panel" class="d-none border rounded p-2 mt-2 small">
                        <label class="form-label mb-1" for="avatar-photo-file">Choose a picture (JPEG, PNG or WebP, up to 5 MB)</label>
                        <input type="file" class="form-control form-control-sm mb-2" id="avatar-photo-file" accept="image/jpeg,image/png,image/webp">
                        <div id="avatar-crop-area" class="d-none">
                            <canvas id="avatar-crop-canvas" width="256" height="256" class="rounded-circle border d-block mb-2" role="img" aria-label="Preview of your picture, cropped to a circle"></canvas>
                            <label class="form-label mb-0" for="avatar-crop-zoom">Zoom</label>
                            <input type="range" class="form-range" id="avatar-crop-zoom" min="1" max="3" step="0.05" value="1">
                            <label class="form-label mb-0" for="avatar-crop-x">Move left or right</label>
                            <input type="range" class="form-range" id="avatar-crop-x" min="0" max="1" step="0.01" value="0.5">
                            <label class="form-label mb-0" for="avatar-crop-y">Move up or down</label>
                            <input type="range" class="form-range" id="avatar-crop-y" min="0" max="1" step="0.01" value="0.5">
                            <button type="button" class="btn btn-primary btn-sm mt-1" id="avatar-photo-use">Use this photo</button>
                        </div>
                        <button type="button" class="btn btn-outline-danger btn-sm mt-1 d-none" id="avatar-photo-remove">Remove my photo</button>
                    </div>

                    <button type="submit" class="btn btn-primary btn-sm mt-2" id="avatar-save-btn">
                        <i class="fa-solid fa-floppy-disk me-1" aria-hidden="true"></i>
                        Save picture choice
                    </button>
                
<div class="settings-item-badge mt-2"><?= settingsBadge('account-action', 'Stored on your account profile, not in the settings list.') ?></div>
</form>

                <!-- Public profile (#2300 W12). OFF until switched on. The handle rules and the reserved list live
                     in includes/public_profile.php (the one place); this form holds none of them. Behaviour is wired
                     by js/modules/public-profile.js, imported from router.js's afterPageLoad(), which finds this form by
                     [data-public-profile-card]. The module reveals it once it has read the person's own settings. -->
                <form id="public-profile-form" class="settings-item mb-3 pt-3 border-top d-none" autocomplete="off" data-settings-item="public-profile" data-public-profile-card>
                    <h3 class="h6 mb-1">Public profile</h3>
                    <p class="text-muted small mb-2">
                        A small public page with your name, your picture and the set lists you choose to show. It is
                        off until you switch it on. Anyone with the address can see it; search engines are asked not
                        to list it. Your email address and sign-in username are never shown.
                    </p>
                    <div id="public-profile-msg" class="alert d-none py-2 small" role="alert"></div>
                    <div id="public-profile-hidden" class="alert alert-warning d-none py-2 small" role="alert"></div>

                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="public-profile-on">
                        <label class="form-check-label" for="public-profile-on">Show my public page</label>
                    </div>

                    <label class="form-label mb-1 small" for="public-profile-handle">Handle (the name in your page's address)</label>
                    <input type="text" class="form-control form-control-sm mb-1" id="public-profile-handle" maxlength="30" autocapitalize="none" spellcheck="false" aria-describedby="public-profile-handle-help">
                    <div id="public-profile-handle-help" class="form-text mb-2">
                        3 to 30 letters, numbers, hyphens or underscores. Please do not use your sign-in username: it would tell everyone part of how to sign in to your account.
                    </div>
                    <div id="public-profile-accept-wrap" class="form-check small mb-2 d-none">
                        <input class="form-check-input" type="checkbox" id="public-profile-accept">
                        <label class="form-check-label" for="public-profile-accept">I understand, and I want to use my sign-in username as my handle</label>
                    </div>
                    <p id="public-profile-url" class="small text-break d-none mb-2"></p>

                    <fieldset class="mb-2">
                        <legend class="form-label small mb-1">Set lists to show</legend>
                        <div id="public-profile-links"></div>
                        <p id="public-profile-links-none" class="text-muted small mb-0">You have no shared set lists yet. Share a set list with a view link (in Set Lists), then come back to show it here.</p>
                    </fieldset>

                    <button type="submit" class="btn btn-primary btn-sm" id="public-profile-save">
                        <i class="fa-solid fa-floppy-disk me-1" aria-hidden="true"></i>
                        Save public profile
                    </button>
                
<div class="settings-item-badge mt-2"><?= settingsBadge('account-action', 'Stored on your account profile, not in the settings list.') ?></div>
</form>

                <div class="settings-item d-flex gap-2" data-settings-item="account-buttons">
                    <button type="button" class="btn btn-outline-primary btn-sm" id="btn-auth-sync">
                        <i class="fa-solid fa-arrows-rotate me-1" aria-hidden="true"></i>
                        Sync Set Lists
                    </button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="btn-auth-logout">
                        <i class="fa-solid fa-right-from-bracket me-1" aria-hidden="true"></i>
                        Sign Out
                    </button>
                
<div class="settings-item-badge mt-2"><?= settingsBadge('account-action', 'Syncs your set lists now or signs you out of this device.') ?></div>
</div>
            </div>
        </div>
    </div>

    </section>
    <section class="settings-section" id="settings-security" aria-labelledby="settings-security-title">
        <h2 class="h5 settings-section-title" id="settings-security-title" tabindex="-1">
            <i class="fa-solid fa-shield-halved me-2" aria-hidden="true"></i>Security and devices
        </h2>
        <p class="text-muted small d-none" id="auth-security-out">Sign in to change your password, link other accounts and see the devices signed in to your account.</p>
    <div class="card card-settings mb-3 d-none" id="auth-security-in">
        <div class="card-body">
            <h3 class="h6 mb-3">
                <i class="fa-solid fa-key me-2" aria-hidden="true"></i>
                Sign-in details
            </h3>
                <!-- Change username form — separate because it requires
                     the current password and has its own validation rules. -->
                <form id="username-form" class="settings-item mb-3" autocomplete="off" data-settings-item="username">
                    <h4 class="h6 mb-2">Change username</h4>
                    <div id="username-msg" class="alert d-none py-2 small" role="alert"></div>

                    <div class="mb-2">
                        <label for="username-new" class="form-label small mb-1">New username</label>
                        <input type="text" id="username-new" class="form-control"
                               minlength="3" maxlength="100" pattern="[a-z0-9_.\-]+"
                               autocapitalize="none" autocomplete="off" spellcheck="false">
                        <small class="text-muted d-block mt-1">
                            Lowercase letters, numbers, dots, dashes and underscores only.
                            Must be unique.
                        </small>
                    </div>
                    <div class="mb-2">
                        <label for="username-current-password" class="form-label small mb-1">
                            Confirm with current password
                        </label>
                        <input type="password" id="username-current-password" class="form-control"
                               autocomplete="current-password">
                    </div>

                    <button type="submit" class="btn btn-outline-primary btn-sm" id="username-save-btn">
                        <i class="fa-solid fa-at me-1" aria-hidden="true"></i>
                        Change username
                    </button>
                
<div class="settings-item-badge mt-2"><?= settingsBadge('account-action', 'Changes the username on your account; it is not a preference.') ?></div>
</form>

                <!-- Change password form -->
                <form id="password-form" class="settings-item mb-3" autocomplete="off" data-settings-item="password">
                    <h4 class="h6 mb-2">Change password</h4>
                    <div id="password-msg" class="alert d-none py-2 small" role="alert"></div>

                    <div class="mb-2">
                        <label for="password-current" class="form-label small mb-1">Current password</label>
                        <input type="password" id="password-current" class="form-control"
                               autocomplete="current-password">
                    </div>
                    <div class="mb-2">
                        <label for="password-new" class="form-label small mb-1">New password</label>
                        <input type="password" id="password-new" class="form-control"
                               minlength="8" maxlength="128" autocomplete="new-password">
                    </div>
                    <div class="mb-2">
                        <label for="password-confirm" class="form-label small mb-1">Confirm new password</label>
                        <input type="password" id="password-confirm" class="form-control"
                               minlength="8" maxlength="128" autocomplete="new-password">
                    </div>

                    <button type="submit" class="btn btn-outline-primary btn-sm" id="password-save-btn">
                        <i class="fa-solid fa-key me-1" aria-hidden="true"></i>
                        Change password
                    </button>
                
<div class="settings-item-badge mt-2"><?= settingsBadge('account-action', 'Changes the password on your account; it is not a preference.') ?></div>
</form>

                <!-- Connected accounts (#1479 W3) — linked external identity
                     providers (Sign in with Apple today). DORMANT by default:
                     hidden until settings.js confirms
                     app_status.appleWebLoginEnabled === true, matching the
                     auth modal's Apple button gating. The list itself is
                     populated from ?action=auth_providers_list, which
                     already returns a MASKED email — never render anything
                     here except escaped, server-supplied strings. -->
                <div id="auth-connected-accounts" class="settings-item mb-3 pt-3 border-top d-none" data-settings-item="connected-accounts">
                    <h4 class="h6 mb-2">Connected accounts</h4>
                    <div id="auth-connected-accounts-msg" class="alert d-none py-2 small" role="alert"></div>
                    <div id="auth-connected-accounts-list" class="mb-2">
                        <p class="text-muted small mb-0">No connected accounts yet.</p>
                    </div>
                    <button type="button" class="btn btn-dark btn-sm" id="btn-auth-apple-link">
                        <i class="fa-brands fa-apple me-1" aria-hidden="true"></i>
                        Link Apple ID
                    </button>
                
<div class="settings-item-badge mt-2"><?= settingsBadge('account-action', 'Links other sign-in providers to your account.') ?></div>
</div>


        </div>
    </div>
    <div class="settings-item" data-settings-item="devices">
    <!-- ============================================================
         SIGNED-IN DEVICES (#1409 server / #1671 F1 UI)

         ELI5: the list of phones, tablets and computers currently signed
         in to this account, with a button to sign any one of them out.

         Detail: `?action=devices_list` and `?action=device_signout` have
         been complete and hardened server-side since #1409/#1511 — CSRF
         gate, per-USER (not per-IP) rate limit, own-tokens-only DELETE —
         and had ZERO callers on web, Apple and Android alike. This card
         is the first one they have ever had.

         Everything below is EMPTY MARKUP on purpose. There is no inline
         <script> here and there can never be one: the document sends an
         enforcing nonce CSP (#117), this fragment is a separate HTTP
         response that never sees the per-request nonce, and the browser
         refuses a nonce-less inline script SILENTLY — the feature looks
         alive and dies on click (#1565, rule #30). Behaviour is wired by
         js/modules/devices.js, imported from router.js's afterPageLoad().
         CI guard: tests/php/test-fragment-inline-scripts.php.

         `data-devices-card` is the module's DOM-first hook — the module
         reads the card out of the DOM rather than being told an id, the
         same contract .page-song[data-song-id] gives export-ui.js.

         Hidden by default (`d-none`) because the whole card is
         meaningless to a signed-out visitor; devices.js reveals it on
         EVT_AUTH_CHANGED and hides it again on sign-out.
         ============================================================ -->
    <div class="card card-settings mb-3 d-none" id="settings-devices-card" data-devices-card>
        <div class="card-body">
            <h3 class="h6 mb-3">
                <i class="fa-solid fa-mobile-screen-button me-2" aria-hidden="true"></i>
                Signed-in devices
            </h3>
            <p class="text-muted small">
                Devices currently signed in to your account. Signing one out
                immediately ends its session — it will need to sign in again.
            </p>
            <!-- role="alert" so a failure is ANNOUNCED, not merely displayed
                 (WCAG 4.1.3 Status Messages). Successes are announced through
                 the shared announcer in js/utils/announce.js instead, so a
                 destructive action confirms itself audibly. -->
            <div id="devices-msg" class="alert d-none py-2 small" role="alert"></div>
            <div id="devices-list" class="mb-2">
                <p class="text-muted small mb-0">Loading your devices…</p>
            </div>
            <button type="button" class="btn btn-outline-secondary btn-sm" id="devices-refresh-btn">
                <i class="fa-solid fa-arrows-rotate me-1" aria-hidden="true"></i>
                Refresh
            </button>

            <!-- PR 3 H6 (one sign-in per device). Hidden until devices.js sees that this site has
                 device sign-in switched on (config.deviceSignin.enabled); with it off the card is exactly
                 what it was. The two button names are kept in js/modules/devices.js
                 (SIGN_OUT_EVERYWHERE_LABEL, TURN_OFF_AUTO_SIGN_IN_LABEL) and the privacy page names them
                 word for word (guard: tests/php/test-privacy-page-promises.php). -->
            <div id="devices-everywhere" class="d-none mt-3 pt-3 border-top" data-devices-everywhere>
                <div id="devices-keys-row" class="d-none mb-3">
                    <div class="d-flex align-items-center gap-2">
                        <span class="small flex-grow-1">Automatic sign-in for new Apple devices is on. Signing out any one of your devices cancels the current key.</span>
                        <button type="button" class="btn btn-outline-secondary btn-sm flex-shrink-0" id="devices-keys-off-btn">Turn off</button>
                    </div>
                </div>
                <button type="button" class="btn btn-outline-danger btn-sm" id="devices-everywhere-btn">
                    <i class="fa-solid fa-right-from-bracket me-1" aria-hidden="true"></i>Sign out everywhere
                </button>
                <p class="text-muted small mt-2 mb-0">
                    Signs out every device on your account, including this one. Each will need to sign in again.
                </p>
            </div>
        </div>
    </div>
    <div class="settings-item-badge settings-item-badge--after-card mt-2"><?= settingsBadge('account-action', 'Signs devices in and out of your account; it is not a preference.') ?></div>
    </div>

    <div class="card card-settings mb-3 d-none" id="reset-help-card">
        <div class="card-body">
            <div class="settings-item" data-settings-item="reset-help">
                <h3 class="h6 mb-2" id="reset-help-heading">Who can help me back in</h3>
                <p class="text-muted small" id="reset-help-note">Loading&hellip;</p>
                <div id="reset-help-list" aria-labelledby="reset-help-heading"></div>
                <div id="reset-help-cancel-row" class="d-none mt-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="reset-help-cancel-btn">Cancel a waiting reset link</button>
                    <p class="text-muted small mt-1 mb-0">If someone made you a one-use link and you did not ask for it, cancel it here.</p>
                </div>
                <div class="settings-item-badge mt-2"><?= settingsRegistryBadge('privacy.resetHelpAsked') ?></div>
            </div>
        </div>
    </div>
    </section>
    <section class="settings-section" id="settings-sync" aria-labelledby="settings-sync-title">
        <h2 class="h5 settings-section-title" id="settings-sync-title" tabindex="-1">
            <i class="fa-solid fa-arrows-rotate me-2" aria-hidden="true"></i>Sync
        </h2>
    <!-- ============================================================
         SYNC SECTION — Cross-device sync preferences (#284)
         ============================================================ -->
    <div class="card card-settings mb-3" id="settings-sync-card">
        <div class="card-body">
            <div class="settings-item form-check form-switch mb-2" data-settings-item="sync-favourites">
                <input class="form-check-input"
                       type="checkbox"
                       id="setting-sync-favorites"
                       role="switch"
                       checked
                       aria-label="Sync favourites across devices">
                <label class="form-check-label" for="setting-sync-favorites">
                    <strong>Sync favourites across devices</strong>
                    <small class="form-text text-muted d-block">
                        When signed in, your favourites will be synced to the server.
                    </small>
                </label>
            
<div class="settings-item-badge mt-2"><?= settingsBadge('device', 'Whether this browser syncs favourites is kept in this browser.') ?></div>
</div>

            <div class="settings-item form-check form-switch mb-3" data-settings-item="sync-app-settings">
                <input class="form-check-input"
                       type="checkbox"
                       id="setting-sync-app-settings"
                       role="switch"
                       checked
                       aria-label="Sync app settings across devices">
                <label class="form-check-label" for="setting-sync-app-settings">
                    <strong>Sync app settings across devices</strong>
                    <small class="form-text text-muted d-block">
                        When signed in, your theme, font size, accessibility and
                        other UI preferences follow you to other devices.
                        Device-specific settings (offline downloads, analytics
                        consent) stay local.
                    </small>
                </label>
            
<div class="settings-item-badge mt-2"><?= settingsBadge('device', 'Whether this browser syncs its settings is kept in this browser.') ?></div>
</div>

            <!-- #2177: only shown (by js/modules/settings.js) where the new account sync is on for this site.
                 Off by default; what you searched for stays on this device unless you switch it on. -->
            <div class="settings-item form-check form-switch mt-2 mb-3 d-none" id="setting-sync-search-history-wrap" data-settings-item="sync-search-history">
                <input class="form-check-input"
                       type="checkbox"
                       id="setting-sync-search-history"
                       role="switch"
                       aria-label="Keep my recent searches in my account">
                <label class="form-check-label" for="setting-sync-search-history">
                    <strong>Keep my recent searches in my account</strong>
                    <small class="form-text text-muted d-block">
                        Off unless you switch it on. When on, your last few searches
                        follow you to your other devices. Switching it off removes
                        them from your account (the ones on this device stay).
                    </small>
                </label>
            
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('privacy.syncSearchHistory') ?></div>
</div>
        </div>
    </div>

    </section>
    <span id="tab-app" class="settings-anchor"></span>
    <section class="settings-section" id="settings-appearance" aria-labelledby="settings-appearance-title">
        <h2 class="h5 settings-section-title" id="settings-appearance-title" tabindex="-1">
            <i class="fa-solid fa-palette me-2" aria-hidden="true"></i>Appearance
        </h2>
    <!-- ============================================================
         APPEARANCE SECTION
         ============================================================ -->
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h3 class="h6 mb-3">
                <i class="fa-solid fa-palette me-2" aria-hidden="true"></i>
                Look and motion
            </h3>

            <!-- Theme selection -->
            <div class="settings-item mb-3" data-settings-item="theme">
                <label class="form-label fw-semibold">Theme</label>
                <?php /* a11y audit M5 (2026-08-28): role="radiogroup" requires role="radio"
                         children with aria-checked — these are plain aria-pressed toggle
                         buttons, so AT announced a radio group whose members weren't radios
                         (broken group-position + selection semantics, arrow-key nav expected
                         but absent). role="group" is the valid ARIA pattern for a set of
                         aria-pressed buttons — no change to the JS state-syncing below. */ ?>
                <div class="d-flex flex-wrap gap-2 theme-option-group" role="group" aria-label="Theme selection">
                    <button type="button" class="btn btn-theme-option" data-setting-theme="light" aria-pressed="false">
                        <i class="fa-solid fa-sun me-1" aria-hidden="true"></i> Light
                    </button>
                    <button type="button" class="btn btn-theme-option" data-setting-theme="dark" aria-pressed="false">
                        <i class="fa-solid fa-moon me-1" aria-hidden="true"></i> Dark
                    </button>
                    <button type="button" class="btn btn-theme-option" data-setting-theme="high-contrast" aria-pressed="false">
                        <i class="fa-solid fa-eye me-1" aria-hidden="true"></i> High Contrast
                    </button>
                    <button type="button" class="btn btn-theme-option" data-setting-theme="system" aria-pressed="false">
                        <i class="fa-solid fa-desktop me-1" aria-hidden="true"></i> System
                    </button>
                </div>
                <small class="text-muted mt-1 d-block">
                    High Contrast mode provides enhanced visibility for colour vision deficiencies.
                </small>
            
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('appearance.theme') ?></div>
</div>

            <!-- Colour vision mode (#319) -->
            <div class="settings-item mb-3" data-settings-item="cvd">
                <label for="setting-cvd-mode" class="form-label fw-semibold">
                    Colour Vision Mode
                </label>
                <select class="form-select" id="setting-cvd-mode" aria-label="Colour vision deficiency correction">
                    <option value="">None (default colours)</option>
                    <option value="protanopia">Protanopia (red-blind)</option>
                    <option value="deuteranopia">Deuteranopia (green-blind)</option>
                    <option value="tritanopia">Tritanopia (blue-blind)</option>
                    <option value="achromatopsia">Achromatopsia (monochrome)</option>
                </select>
                <small class="text-muted mt-1 d-block">
                    Adjusts the colour palette for users with colour vision deficiencies.
                </small>
            
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('appearance.cvd') ?></div>
</div>

            <!-- Accessible links — opt-in at-rest cue (#1984 S1; underline added #2027/D1
                 so the mode reaches WCAG AA — colour alone couldn't on card surfaces). -->
            <div class="settings-item mb-3" data-settings-item="link-emphasis">
                <div class="form-check form-switch">
                    <input class="form-check-input"
                           type="checkbox"
                           id="setting-link-emphasis"
                           role="switch"
                           aria-label="Emphasise links with an accent colour and underline">
                    <label class="form-check-label" for="setting-link-emphasis">
                        <strong>Emphasise Links</strong>
                        <small class="text-muted d-block">
                            Show links in an accent colour and underline them, so they stand out
                            clearly from ordinary text. Off by default; links are otherwise
                            identified by a colour shift on hover.
                        </small>
                    </label>
                </div>
            
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('appearance.linkEmphasis') ?></div>
</div>

            <!-- Font size -->
            <div class="settings-item mb-3" data-settings-item="font-size">
                <label for="setting-font-size" class="form-label fw-semibold">
                    Lyrics Font Size
                </label>
                <div class="d-flex align-items-center gap-3">
                    <span class="small" aria-hidden="true">A</span>
                    <input type="range"
                           class="form-range flex-grow-1"
                           id="setting-font-size"
                           min="14"
                           max="28"
                           step="2"
                           value="18"
                           aria-label="Lyrics font size"
                           aria-valuemin="14"
                           aria-valuemax="28">
                    <span class="h5 mb-0" aria-hidden="true">A</span>
                    <span class="badge bg-body-secondary" id="font-size-value">18px</span>
                </div>
            
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('appearance.fontSize') ?></div>
</div>

<!-- Reduce motion toggle -->
            <div class="settings-item form-check form-switch mb-3" data-settings-item="reduce-motion">
                <input class="form-check-input"
                       type="checkbox"
                       id="setting-reduce-motion"
                       role="switch"
                       aria-label="Reduce motion and animations">
                <label class="form-check-label" for="setting-reduce-motion">
                    <strong>Reduce Motion</strong>
                    <small class="text-muted d-block">
                        Disables page transitions and animations. Recommended for users who experience
                        motion sensitivity. Enabled by default.
                    </small>
                </label>
            
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('appearance.reduceMotion') ?></div>
</div>

            <!-- Page transition style (#106) -->
            <div class="settings-item mb-3" data-settings-item="transition">
                <label for="setting-transition" class="form-label fw-semibold">
                    Page Transition
                </label>
                <select class="form-select" id="setting-transition" aria-label="Page transition style">
                    <option value="none">None — instant</option>
                    <optgroup label="Classic">
                        <option value="fade">Fade — opacity with subtle vertical drift</option>
                        <option value="crossfade">Crossfade — pure opacity, no motion</option>
                        <option value="slide">Slide — directional horizontal slide</option>
                    </optgroup>
                    <optgroup label="Modern">
                        <option value="scale">Scale — gentle zoom with fade</option>
                        <option value="lift">Lift — page rises from below</option>
                        <option value="depth">Depth — cinematic recede &amp; emerge</option>
                        <option value="blur">Blur — cinematic dissolve</option>
                    </optgroup>
                </select>
                <small class="text-muted mt-1 d-block">
                    Overridden by Reduce Motion when enabled. Modern types use the
                    View Transitions API for fluid, simultaneous old / new motion;
                    they fall back to the Classic timing on older browsers.
                </small>
            
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('appearance.transition') ?></div>
</div>

            <!-- Reduce transparency toggle -->
            <div class="settings-item form-check form-switch mb-3" data-settings-item="reduce-transparency">
                <input class="form-check-input"
                       type="checkbox"
                       id="setting-reduce-transparency"
                       role="switch"
                       aria-label="Reduce transparency effects">
                <label class="form-check-label" for="setting-reduce-transparency">
                    <strong>Reduce Transparency</strong>
                    <small class="text-muted d-block">
                        Removes glass-like blur effects for improved readability.
                    </small>
                </label>
            
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('appearance.reduceTransparency') ?></div>
</div>

            
        </div>
    </div>

    </section>
    <section class="settings-section" id="settings-reading" aria-labelledby="settings-reading-title">
        <h2 class="h5 settings-section-title" id="settings-reading-title" tabindex="-1">
            <i class="fa-solid fa-book-open me-2" aria-hidden="true"></i>Reading
        </h2>
    <!-- ============================================================
         LANGUAGE PREFERENCES SECTION (#736)
         ============================================================ -->
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h3 class="h6 mb-3">
                <i class="fa-solid fa-language me-2" aria-hidden="true"></i>
                Language Preferences
            </h3>
<div class="settings-item" data-settings-item="language-filter">

            <p class="small text-muted mb-3">
                <?php /* #2137 review round 5 — the site uses at most 32
                         preferred languages; the picker below refuses a 33rd
                         (js/modules/settings-language-filter.js), so say so
                         up front. */ ?>
                Choose up to 32 languages you want to see across songbooks
                and song listings. Songbooks and songs without a
                language tag always remain visible.
                <?php if (!empty($currentUser)): ?>
                Your selection saves to your account and syncs across
                devices.
                <?php else: ?>
                <a href="/login" data-navigate="login">Sign in</a> to
                sync your selection across devices.
                <?php endif; ?>
            </p>

            <div data-settings-language-filter
                 aria-label="Show only these languages"
                 class="mb-2">
                <!-- Populated client-side by /js/modules/settings-language-filter.js -->
                <p class="small text-muted">
                    <i class="fa-solid fa-spinner fa-spin me-1" aria-hidden="true"></i>
                    Loading available languages…
                </p>
            </div>
        
<div class="settings-item-badge mt-2"><?= settingsBadge('account', 'Saved to your account through its own language sync when signed in; kept in this browser otherwise.') ?></div>
</div>
        </div>
    </div>
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h3 class="h6 mb-3">
                <i class="fa-solid fa-book-open me-2" aria-hidden="true"></i>
                Reading and following along
            </h3>
            <div class="settings-item mb-3" data-settings-item="lyric-display" data-settings-note>
                <p class="mb-1"><strong>Lyric display</strong></p>
                <p class="small text-muted mb-1">Text size, line spacing, verse numbers, chorus highlight and scroll speed are changed with the display controls on a song page.</p>
                <div class="settings-item-badge mt-2"><?= settingsRegistryBadge('reading.display') ?></div>
            </div>

<!-- Keyboard shortcuts toggle (#406) -->
            <div class="settings-item form-check form-switch mb-3" data-settings-item="keyboard-shortcuts">
                <input class="form-check-input"
                       type="checkbox"
                       id="setting-keyboard-shortcuts"
                       role="switch"
                       aria-label="Enable keyboard shortcuts">
                <label class="form-check-label" for="setting-keyboard-shortcuts">
                    <strong>Keyboard Shortcuts</strong>
                    <small class="text-muted d-block">
                        Press <kbd>?</kbd> to view all shortcuts, <kbd>/</kbd> to focus search,
                        arrow keys to navigate songs, and more.
                    </small>
                </label>
            
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('input.keyboardShortcuts') ?></div>
</div>

            <!-- Web MIDI foot-pedal input toggle (#1267). Mirrors the
                 keyboard-shortcuts switch above exactly; settings.js hides
                 this whole row (adds d-none) in browsers without
                 navigator.requestMIDIAccess — the same
                 hidden-when-unsupported posture audio.js already uses for
                 its playback buttons (#602) — rather than showing a dead
                 control. Default OFF: turning it ON is what triggers the
                 browser's MIDI permission prompt (js/modules/midi-input.js),
                 so nothing asks for that unprompted. -->
            <div class="settings-item form-check form-switch mb-3" data-settings-item="midi-pedal">
                <input class="form-check-input"
                       type="checkbox"
                       id="setting-midi-pedal"
                       role="switch"
                       aria-label="Enable Web MIDI foot pedal input">
                <label class="form-check-label" for="setting-midi-pedal">
                    <strong>Foot Pedal / MIDI Input</strong>
                    <small class="text-muted d-block">
                        Advance to the next or previous lyric section with a Bluetooth foot pedal or
                        MIDI sustain pedal while reading or presenting. Asks for browser permission
                        the first time you turn this on.
                    </small>
                </label>
            
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('device.midiPedal') ?></div>
</div>

            <!-- What a pedal or key press does in a running service
                 (#2305, D-038 item 4). Only used while a service is running
                 (Set Lists -> Start service); everywhere else a pedal keeps
                 turning verses (#1267). -->
            <div class="settings-item mt-3" data-settings-item="pedal-turn">
                <label for="setting-pedal-turn" class="form-label fw-semibold">
                    Pedal and keys in a service
                </label>
                <select class="form-select" id="setting-pedal-turn" aria-label="What a pedal or key press does during a service">
                    <option value="screen">Scroll a screenful, then press again for the next song</option>
                    <option value="section">Jump verse by verse</option>
                </select>
                <small class="text-muted mt-1 d-block">
                    Applies to a pedal, a clicker, Page Down, Space and the arrow keys while
                    a service is running.
                </small>
            
<div class="settings-item-badge mt-2"><?= settingsBadge('device', 'The pedal and key choice for a service is kept in this browser; it has no entry in the shared list yet.') ?></div>
</div>

<!-- Live Follow leader-idle timeout (#1770 §4.7) -->
            <div class="settings-item mb-3" data-settings-item="live-idle">
                <label for="setting-live-idle-timeout-mins" class="form-label fw-semibold">
                    Go Live idle timeout
                </label>
                <div class="d-flex align-items-center gap-2">
                    <input type="number"
                           class="form-control"
                           style="max-width: 8rem;"
                           id="setting-live-idle-timeout-mins"
                           min="5"
                           max="240"
                           step="1"
                           placeholder="default"
                           aria-label="Minutes of inactivity before a Go Live session auto-closes">
                    <span class="small text-muted">minutes</span>
                </div>
                <small class="text-muted mt-1 d-block">
                    When you "Go Live" for congregants to follow, the session auto-closes after this
                    many minutes with no genuine interaction from you (just having the app open
                    doesn't count). Leave blank to use the default — your organisation may enforce
                    its own value.
                </small>
            
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('live.idleTimeoutMins') ?></div>
</div>

            
        </div>
    </div>

    </section>
    <section class="settings-section" id="settings-search" aria-labelledby="settings-search-title">
        <h2 class="h5 settings-section-title" id="settings-search-title" tabindex="-1">
            <i class="fa-solid fa-magnifying-glass me-2" aria-hidden="true"></i>Search and home
        </h2>
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h3 class="h6 mb-3">
                <i class="fa-solid fa-magnifying-glass me-2" aria-hidden="true"></i>
                Finding songs
            </h3>
<!-- Default songbook (#96) -->
            <div class="settings-item mb-3" data-settings-item="default-songbook">
                <label for="setting-default-songbook" class="form-label fw-semibold">
                    Default Songbook
                </label>
                <select class="form-select" id="setting-default-songbook" aria-label="Default songbook for quick-jump">
                    <option value="">None (ask each time)</option>
                    <?php
                        $settingSongbooks = $songData->getSongbooks();
                        foreach ($settingSongbooks as $book):
                            if (($book['songCount'] ?? 0) > 0):
                    ?>
                        <option value="<?= htmlspecialchars($book['id']) ?>">
                            <?= htmlspecialchars($book['name']) ?> (<?= htmlspecialchars($book['id']) ?>)
                        </option>
                    <?php
                            endif;
                        endforeach;
                    ?>
                </select>
                <small class="text-muted mt-1 d-block">
                    Used for keyboard quick-jump, number search, and shuffle mode.
                </small>
            
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('library.defaultSongbook') ?></div>
</div>

            
<!-- Numpad live search toggle -->
            <div class="settings-item mb-3" data-settings-item="numpad-live-search">
                <div class="form-check form-switch">
                    <input class="form-check-input"
                           type="checkbox"
                           id="setting-numpad-live-search"
                           role="switch"
                           aria-label="Enable live search in number search">
                    <label class="form-check-label" for="setting-numpad-live-search">
                        <strong>Live number search</strong>
                        <small class="text-muted d-block">
                            Show matching songs as you type numbers. When off, press the Go button to navigate.
                        </small>
                    </label>
                </div>
            
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('search.numpadLiveSearch') ?></div>
</div>

            
            <div class="settings-item mb-3" data-settings-item="search-lyrics" data-settings-note>
                <p class="mb-1"><strong>Search inside lyrics</strong></p>
                <p class="small text-muted mb-1">Switch this on or off with the lyrics tick box on the Search page.</p>
                <div class="settings-item-badge mt-2"><?= settingsRegistryBadge('search.includeLyrics') ?></div>
            </div>
            <div class="settings-item mb-3" data-settings-item="most-viewed-period" data-settings-note>
                <p class="mb-1"><strong>Most viewed period</strong></p>
                <p class="small text-muted mb-1">Choose the period on the Home page, above the most viewed songs.</p>
                <div class="settings-item-badge mt-2"><?= settingsRegistryBadge('home.mostViewedPeriod') ?></div>
            </div>

        </div>
    </div>

    </section>
    <section class="settings-section" id="settings-offline" aria-labelledby="settings-offline-title">
        <h2 class="h5 settings-section-title" id="settings-offline-title" tabindex="-1">
            <i class="fa-solid fa-cloud-arrow-down me-2" aria-hidden="true"></i>Offline and this device
        </h2>
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h3 class="h6 mb-3">
                <i class="fa-solid fa-cloud-arrow-down me-2" aria-hidden="true"></i>
                Saved songs and this device
            </h3>
<!-- Download songs for offline -->
            <div class="settings-item mb-3" data-settings-item="offline-songs">
                <label class="form-label fw-semibold">Offline Songs</label>

                <!-- Per-songbook download options (#356, #357) -->
                <div class="mb-2" id="offline-songbook-list">
                    <?php
                        $offlineSongbooks = $songData->getSongbooks();
                        $avgBytesPerSong = 4096; /* ~4 KB per cached song page */
                        $totalSongs = 0;
                        $totalEstBytes = 0;
                        foreach ($offlineSongbooks as $book):
                            $count = (int)($book['songCount'] ?? 0);
                            if ($count > 0):
                                $estBytes = $count * $avgBytesPerSong;
                                $totalSongs += $count;
                                $totalEstBytes += $estBytes;
                                if ($estBytes >= 1048576) {
                                    $estSize = round($estBytes / 1048576, 1) . ' MB';
                                } else {
                                    $estSize = round($estBytes / 1024) . ' KB';
                                }
                    ?>
                    <div class="offline-songbook-row">
                        <span class="badge songbook-badge" data-songbook="<?= htmlspecialchars($book['id']) ?>">
                            <?= htmlspecialchars($book['id']) ?>
                        </span>
                        <div class="offline-songbook-info">
                            <span class="small"><?= htmlspecialchars($book['name']) ?></span>
                            <span class="text-muted small">(<?= $count ?> <?= (int)$count === 1 ? 'song' : 'songs' ?>)</span>
                        </div>
                        <span class="text-muted small offline-songbook-size">~<?= $estSize ?></span>
                        <span class="small text-muted offline-songbook-status" data-songbook="<?= htmlspecialchars($book['id']) ?>"></span>
                        <button type="button"
                                class="btn btn-outline-success btn-sm btn-download-songbook"
                                data-songbook-id="<?= htmlspecialchars($book['id']) ?>"
                                aria-label="Download <?= htmlspecialchars($book['name']) ?> for offline use">
                            <i class="fa-solid fa-cloud-arrow-down" aria-hidden="true"></i>
                        </button>
                        <!-- Per-songbook eviction button (#401). Hidden until
                             updateSongbookCacheStatus() detects cached entries. -->
                        <button type="button"
                                class="btn btn-outline-warning btn-sm btn-evict-songbook d-none"
                                data-songbook-id="<?= htmlspecialchars($book['id']) ?>"
                                aria-label="Remove <?= htmlspecialchars($book['name']) ?> from offline cache">
                            <i class="fa-solid fa-trash" aria-hidden="true"></i>
                        </button>
                    </div>
                    <?php
                            endif;
                        endforeach;
                        /* Format total estimate */
                        if ($totalEstBytes >= 1048576) {
                            $totalEstSize = round($totalEstBytes / 1048576, 1) . ' MB';
                        } else {
                            $totalEstSize = round($totalEstBytes / 1024) . ' KB';
                        }
                    ?>
                </div>

                <!-- Download all button -->
                <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                    <button type="button" class="btn btn-outline-success btn-sm" id="download-all-songs-btn"
                            aria-label="Download all songs for offline use">
                        <i class="fa-solid fa-cloud-arrow-down me-1" aria-hidden="true"></i>
                        Download All Songbooks
                    </button>
                    <span class="text-muted small">~<?= $totalEstSize ?></span>
                    <span id="download-songs-status" class="small text-muted"></span>
                </div>

                <!-- Progress bar (shared across all download operations) -->
                <div class="progress mt-2 d-none progress-thin" id="download-songs-progress">
                    <div class="progress-bar progress-bar-striped progress-bar-animated"
                         id="download-songs-bar" role="progressbar"
                         aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
                </div>
                <!-- Audio pre-cache progress line (#401) -->
                <small class="text-muted d-block mt-1" id="download-audio-status"></small>
                <small class="text-muted mt-1 d-block">
                    Save songs to your device for offline access. Download individual songbooks or all at once.
                </small>

                
<div class="settings-item-badge mt-2"><?= settingsBadge('device', 'Saved songs live in this browser on this device.') ?></div>
</div>

            
<!-- Offline audio bulk download (#401).
                     Enabled by default; pulls /api?action=bulk_audio&songbook=<id>
                     and asks the service worker to pre-cache every audio URL so
                     playback works offline without first needing to play online. -->
                <div class="settings-item form-check form-switch mt-2" data-settings-item="offline-audio">
                    <input class="form-check-input" type="checkbox"
                           id="setting-include-audio-offline" role="switch"
                           aria-label="Include audio in offline downloads">
                    <label class="form-check-label" for="setting-include-audio-offline">
                        <strong>Include audio in offline downloads</strong>
                        <small class="text-muted d-block">
                            When downloading a songbook, also pre-cache every available
                            audio file. Significantly larger but means audio plays
                            offline without needing to play once online first.
                        </small>
                    </label>
                
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('device.offlineIncludeAudio') ?></div>
</div>

            <!-- Mobile data for offline downloads (#2416, D-128 answer 1). Only this device. -->
            <div class="settings-item mt-2" data-settings-item="offline-mobile-data">
                <label class="form-label mb-1" for="setting-offline-mobile-data">
                    <strong>Downloads on mobile data</strong>
                </label>
                <select class="form-select" id="setting-offline-mobile-data">
                    <option value="words-any">Song words on any connection; audio and sheet music on Wi-Fi only</option>
                    <option value="all">Everything, even on mobile data</option>
                    <option value="wifi-only">Wi-Fi only, for everything</option>
                </select>
                <small class="text-muted d-block mt-1">
                    Some browsers (such as Safari and Firefox) cannot tell iHymns which kind of connection is
                    in use, so there this choice cannot be applied.
                </small>
                <div class="settings-item-badge mt-2"><?= settingsBadge('device', 'This choice applies to this browser on this device.') ?></div>
            </div>

            <!-- "Tell me when it finishes" (#2416 W4, D-128 answer 5). OFF unless turned on; the browser's permission question is asked only now. -->
            <div class="settings-item form-check form-switch mt-2" data-settings-item="offline-finish-alert">
                <input class="form-check-input" type="checkbox" id="setting-offline-finish-alert" role="switch"
                       aria-describedby="setting-offline-finish-alert-help setting-offline-finish-alert-note">
                <label class="form-check-label" for="setting-offline-finish-alert">
                    <strong>Tell me when a download finishes</strong>
                    <small class="text-muted d-block" id="setting-offline-finish-alert-help">
                        Shows a short notice on this device when a songbook has finished saving and iHymns is not open.
                        Your browser asks for permission when you turn this on. Nothing is sent to us.
                    </small>
                </label>
                <div class="small text-danger" id="setting-offline-finish-alert-note" role="status"></div>
                <div class="settings-item-badge mt-2"><?= settingsRegistryBadge('offline.finishAlert') ?></div>
            </div>

            <!-- The download progress card on a Lock Screen (#2416 W4, D-128 answer 4). OFF unless turned on. The website only stores the choice. -->
            <div class="settings-item form-check form-switch mt-2" data-settings-item="offline-progress-push">
                <input class="form-check-input" type="checkbox" id="setting-offline-progress-push" role="switch"
                       aria-describedby="setting-offline-progress-push-help">
                <label class="form-check-label" for="setting-offline-progress-push">
                    <strong>Let iHymns update the download card on my phone&rsquo;s Lock Screen</strong>
                    <small class="text-muted d-block" id="setting-offline-progress-push-help">
                        For the iHymns app on iPhone and iPad. If you turn this on, the app will tell our server which songbook is
                        downloading, how many songs are saved and the address Apple gives for that card (never song titles).
                        Until the apps do this, turning it on only saves your choice, and nothing is sent to us for it.
                        The website does not use this choice.
                    </small>
                </label>
                <div class="settings-item-badge mt-2"><?= settingsRegistryBadge('offline.progressPush') ?></div>
            </div>

                <!-- Auto-update toggle (#132) -->
                <div class="settings-item form-check form-switch mt-2" data-settings-item="auto-update-songs">
                    <input class="form-check-input"
                           type="checkbox"
                           id="setting-auto-update-songs"
                           role="switch"
                           aria-label="Automatically update offline songs">
                    <label class="form-check-label" for="setting-auto-update-songs">
                        <strong>Auto-update offline songs</strong>
                        <small class="text-muted d-block">
                            Automatically download updates for saved songs when connected.
                            When off, you will be notified of available updates.
                        </small>
                    </label>
                
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('library.autoUpdateSongs') ?></div>
</div>
            
<!-- Cache info -->
            <div class="settings-item mb-3" data-settings-item="offline-cache">
                <p class="mb-2">
                    <strong>Offline Cache:</strong>
                    <span id="cache-status" class="badge bg-body-secondary">Checking...</span>
                </p>
                <button type="button"
                        class="btn btn-outline-warning btn-sm"
                        id="clear-cache-btn"
                        aria-label="Clear offline cache">
                    <i class="fa-solid fa-broom me-1" aria-hidden="true"></i>
                    Clear Cache
                </button>
            
<div class="settings-item-badge mt-2"><?= settingsBadge('device', 'The offline cache is stored in this browser.') ?></div>
</div>

            
<!-- Usage statistics link (#120) -->
            <div class="settings-item" data-settings-item="usage-stats">
                <a href="/stats"
                   class="btn btn-outline-info btn-sm"
                   data-navigate="stats"
                   aria-label="View usage statistics">
                    <i class="fa-solid fa-chart-simple me-1" aria-hidden="true"></i>
                    Usage Statistics
                </a>
            
<div class="settings-item-badge mt-2"><?= settingsBadge('device', 'The statistics page shows what this browser has recorded.') ?></div>
</div>

            
<!-- Reset settings -->
            <div class="settings-item" data-settings-item="reset-settings">
                <button type="button"
                        class="btn btn-outline-danger btn-sm"
                        id="reset-settings-btn"
                        aria-label="Reset all settings to defaults">
                    <i class="fa-solid fa-rotate-left me-1" aria-hidden="true"></i>
                    Reset All Settings
                </button>
            
<div class="settings-item-badge mt-2"><?= settingsBadge('device', 'Puts the settings in this browser back to their defaults; your account is not touched.') ?></div>
</div>

        </div>
    </div>

    </section>
    <section class="settings-section" id="settings-exporting" aria-labelledby="settings-exporting-title">
        <h2 class="h5 settings-section-title" id="settings-exporting-title" tabindex="-1">
            <i class="fa-solid fa-file-export me-2" aria-hidden="true"></i>Exporting
        </h2>
    <div class="card card-settings mb-3">
        <div class="card-body">
            <div class="settings-item mb-3" data-settings-item="lines-per-slide">
                <p class="small text-muted mb-2">How many lines go on each slide when you download a song for presentation software.</p>
                <!-- Filled by js/modules/slide-lines-control.js (#2569). -->
                <div id="setting-lines-per-slide"></div>
                <div class="settings-item-badge mt-2"><?= settingsRegistryBadge('export.linesPerSlide') ?></div>
            </div>
            <div class="settings-item" data-settings-item="pp7-album">
                <p class="small text-muted mb-2">What the Album box says in a ProPresenter file you download.</p>
                <!-- Filled by js/modules/pp7-options.js (#2486). -->
                <div id="setting-pp7-album"></div>
                <div class="settings-item-badge mt-2"><?= settingsRegistryBadge('export.pp7Album') ?></div>
            </div>
        </div>
    </div>
    </section>
    <section class="settings-section" id="settings-notifications" aria-labelledby="settings-notifications-title">
        <h2 class="h5 settings-section-title" id="settings-notifications-title" tabindex="-1">
            <i class="fa-solid fa-bell me-2" aria-hidden="true"></i>Notifications
        </h2>
    <!-- ============================================================
         PUSH NOTIFICATIONS (#311 server / #1671 F6 UI)

         ELI5: turn on notifications for this device, and choose which
         kinds of message you want.

         Detail: tblPushSubscriptions, `?action=push_subscribe` and
         `?action=push_unsubscribe` have existed since #311 and NOTHING
         HAS EVER SENT A PUSH — there was no VAPID keypair, no RFC 8291
         payload encryption, and no service-worker `push` handler. This
         card is the first caller those endpoints have ever had.

         THE TWO data-* ATTRIBUTES ARE THE WHOLE SERVER CONTRACT, and
         both are here rather than behind an API action on purpose:

           - data-vapid-key is the application-server PUBLIC key. It is
             designed to be handed to every browser (it is exactly what
             `PushManager.subscribe({applicationServerKey})` takes), so
             it is not a secret and needs no endpoint of its own. Its
             private half lives in tblAppSettings, encrypted at rest via
             secretSettingKeys() (#1466), and never leaves the server.
           - data-push-kinds is webPushKinds() rendered as JSON. The
             client builds ONE checkbox per entry from it, which is what
             makes "adding a kind is one line in the PHP registry"
             literally true rather than aspirational (rule #35 — a
             mechanism, not a comment).

         An EMPTY data-vapid-key means no operator has generated a
         keypair yet; the module then explains that rather than offering
         a button that cannot work.

         This fragment is NOT in api.php's $_cacheablePages (settings is
         user-specific), so emitting per-request server state here is
         legitimate — unlike home/song/songbook, where rule #6 forbids it.

         There is no inline <script> here and there can never be one: the
         document sends an enforcing nonce CSP (#117), this fragment is a
         separate HTTP response that never sees the per-request nonce, and
         the browser refuses a nonce-less inline script SILENTLY (#1565,
         rule #30). Behaviour is wired by js/modules/push-notifications.js,
         imported from router.js's afterPageLoad().
         ============================================================ -->
    <?php
        /* Loaded here rather than at the top of the file so a fragment that is
           never rendered for a signed-out visitor still costs nothing. Both
           reads are plain settings lookups; getAppSetting() returns its default
           on ANY database error, so a wobble renders the card as "not
           configured" instead of throwing inside a fragment. */
        require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web_push.php';
        $pushVapidPublic = (string)(getAppSetting('webpush_vapid_public', '') ?? '');
        /* #1695 — a kind may name an entitlement its recipients must hold
           (`song_deleted` needs `purge_songs`), because offering a regular user
           a switch for a notification they can never receive is a promise the
           app cannot keep.

           THE FILTER IS APPLIED CLIENT-SIDE, DELIBERATELY — but NOT because the
           viewer is unresolvable. `$currentUser` IS now resolved by api.php for
           non-cacheable fragments (settings is one — #1710), so the language-sync
           copy below correctly distinguishes signed-in from signed-out. When
           #1695 first shipped this, api.php set no `$currentUser` at all, so
           every reference here was undefined; filtering on that always-null value
           would have hidden the switch from EVERYONE, admins included — the
           silent-no-op class rule #30 exists about. The push-kind filter stays
           client-side even now: push-notifications.js knows the LIVE
           entitlement/subscription state (not just the coarse `Role` on
           `$currentUser`), and re-architecting a working client-side control onto
           the server is out of scope for #1710. So the server states the
           REQUIREMENT and the client, which knows the full auth state, applies
           it (push-notifications.js). */
        $pushKindsJson   = (string)json_encode(
            array_map(
                static fn(array $k): array => [
                    'label'       => $k[0],
                    'description' => $k[1],
                    'default'     => (bool)$k[2],
                    /* null = everyone; a string = the entitlement required. */
                    'requires'    => $k[3] ?? null,
                ],
                webPushKinds()
            ),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    ?>
    <div class="card card-settings mb-3 d-none" id="settings-push-card" data-push-card
         data-vapid-key="<?= htmlspecialchars($pushVapidPublic, ENT_QUOTES, 'UTF-8') ?>"
         data-push-kinds="<?= htmlspecialchars($pushKindsJson, ENT_QUOTES, 'UTF-8') ?>">
        <div class="card-body">
<div class="settings-item" data-settings-item="push">
            <p class="text-muted small">
                Get a notification on this device when something you care about
                happens. You can turn this off at any time, here or in your
                browser's site settings.
            </p>
            <!-- role="alert" so a failure is ANNOUNCED, not merely displayed
                 (WCAG 4.1.3 Status Messages). Successes go through the shared
                 announcer in js/utils/announce.js. -->
            <div id="push-msg" class="alert d-none py-2 small" role="alert"></div>
            <div id="push-status" class="mb-2">
                <p class="text-muted small mb-0">Checking notification support…</p>
            </div>
            <div id="push-kinds" class="mb-2"></div>
            <button type="button" class="btn btn-outline-secondary btn-sm d-none" id="push-toggle-btn"></button>
        
<div class="settings-item-badge mt-2"><?= settingsBadge('device', 'A notification subscription belongs to one browser on one device.') ?></div>
</div>
        </div>
    </div>
        <p class="text-muted small settings-empty-note">Notification choices appear here when this browser supports them.</p>

    </section>
    <section class="settings-section" id="settings-privacy" aria-labelledby="settings-privacy-title">
        <h2 class="h5 settings-section-title" id="settings-privacy-title" tabindex="-1">
            <i class="fa-solid fa-user-shield me-2" aria-hidden="true"></i>Privacy and history
        </h2>
    <!-- ============================================================
         PRIVACY SECTION — Analytics consent management
         ============================================================ -->
    <?php
        $settingsHasGa4     = !empty(APP_CONFIG['analytics']['google_analytics_id']);
        $settingsHasClarity = !empty(APP_CONFIG['analytics']['clarity_id']);
        $settingsHasPlausible = !empty(APP_CONFIG['analytics']['plausible_domain']);
        /* Every configured service, so that the switch is there to turn any of them off. */
        $settingsAnalyticsNames = array_keys(array_filter([
            'Google Analytics'  => $settingsHasGa4,
            'Microsoft Clarity' => $settingsHasClarity,
            'Plausible'         => $settingsHasPlausible,
            'Matomo'            => !empty(APP_CONFIG['analytics']['matomo_url']) && !empty(APP_CONFIG['analytics']['matomo_site_id']),
            'Fathom'            => !empty(APP_CONFIG['analytics']['fathom_site_id']),
            'our statistics service' => !empty(APP_CONFIG['analytics']['custom_endpoint']),
        ]));
        $settingsNeedsConsent = $settingsAnalyticsNames !== [];
    ?>
    
    <?php if ($settingsNeedsConsent): ?>
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h3 class="h6 mb-3">
                <i class="fa-solid fa-shield-halved me-2" aria-hidden="true"></i>
                Privacy
            </h3>

            <!-- Analytics consent toggle -->
            <div class="settings-item form-check form-switch mb-3" data-settings-item="analytics-consent">
                <input class="form-check-input"
                       type="checkbox"
                       id="setting-analytics-consent"
                       role="switch"
                       aria-label="Allow analytics">
                <label class="form-check-label" for="setting-analytics-consent">
                    <strong>Analytics</strong>
                    <span id="analytics-consent-status" class="privacy-consent-status text-muted ms-2">Not set</span>
                    <small class="text-muted d-block">
                        Allow <?= htmlspecialchars(implode(' and ', $settingsAnalyticsNames)) ?> to collect usage data.
                        This includes your network address, details of your browser and device, and what you do on our pages.
                    </small>
                </label>
            
<div class="settings-item-badge mt-2"><?= settingsRegistryBadge('device.analyticsConsent') ?></div>
</div>

            <?php if (defined('USER_DNT') && USER_DNT): ?>
            <div class="alert alert-info small mb-3" role="alert">
                <i class="fa-solid fa-eye-slash me-1" aria-hidden="true"></i>
                Your browser's <strong>Do Not Track</strong> setting is active. Analytics tracking is
                automatically restricted regardless of the toggle above.
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    <!-- ============================================================
         VIEWING HISTORY (#2300 W14)

         ELI5: two controls over the "Recently viewed" list. Pause stops new
         songs being added (and the site leaves your name off new views,
         which still count for the song). Clear empties the list. Behaviour is
         wired by js/modules/history-controls-row.js, imported from settings.js
         (rule #30: no script in a fragment).
         ============================================================ -->
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h3 class="h6 mb-3">
                <i class="fa-solid fa-clock-rotate-left me-2" aria-hidden="true"></i>
                Viewing history
            </h3>
            <div class="settings-item form-check form-switch mb-3" data-settings-item="pause-history">
                <input class="form-check-input"
                       type="checkbox"
                       id="setting-pause-history"
                       role="switch"
                       aria-label="Pause history">
                <label class="form-check-label" for="setting-pause-history">
                    <strong>Pause history</strong>
                    <small class="form-text text-muted d-block">
                        While this is on, the songs you open are not added to your
                        Recently Viewed list. A song still counts your visit in its
                        totals, but not your name. Songs already in the list stay
                        until you clear them.
                    </small>
                </label>
                <div class="settings-item-badge mt-2"><?= settingsRegistryBadge('privacy.pauseHistory') ?></div>
            </div>
            <div class="settings-item" data-settings-item="clear-history">
                <button type="button" class="btn btn-outline-danger btn-sm" id="setting-clear-history-btn">
                    <i class="fa-solid fa-eraser me-1" aria-hidden="true"></i>
                    Clear history
                </button>
                <small class="text-muted mt-1 d-block" id="setting-clear-history-note">
                    Empties your Recently Viewed list on this device and on your account. Song totals are not affected.
                </small>
                <div class="settings-item-badge mt-2"><?= settingsBadge('account-action', 'Empties your viewing history on your account as well as on this device; it is not a preference.') ?></div>
            </div>
        </div>
    </div>
    <div class="card card-settings mb-3">
        <div class="card-body">
            <div class="settings-item" data-settings-item="privacy-policy">
                <a href="/privacy" data-navigate="privacy" class="btn btn-outline-secondary btn-sm">
                    <i class="fa-solid fa-file-lines me-1" aria-hidden="true"></i>
                    Privacy Policy
                </a>
                <div class="settings-item-badge mt-2"><?= settingsBadge('site', 'The privacy policy is the same for everyone who uses this site.') ?></div>
            </div>
        </div>
    </div>

    </section>
    <section class="settings-section" id="settings-data" aria-labelledby="settings-data-title">
        <h2 class="h5 settings-section-title" id="settings-data-title" tabindex="-1">
            <i class="fa-solid fa-file-arrow-down me-2" aria-hidden="true"></i>Your data
        </h2>
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h3 class="h6 mb-3">
                <i class="fa-solid fa-file-export me-2" aria-hidden="true"></i>
                Favourites and set lists
            </h3>
<!-- Import/Export (#103) -->
            <div class="settings-item mb-3" data-settings-item="import-export">
                <label class="form-label fw-semibold">Favourites &amp; Set Lists</label>
                <div class="d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-outline-primary btn-sm" id="export-data-btn">
                        <i class="fa-solid fa-file-export me-1" aria-hidden="true"></i>
                        Export Data
                    </button>
                    <label class="btn btn-outline-secondary btn-sm mb-0" for="import-data-input">
                        <i class="fa-solid fa-file-import me-1" aria-hidden="true"></i>
                        Import Data
                    </label>
                    <input type="file" id="import-data-input" accept=".json" class="d-none"
                           aria-label="Import favourites and set lists from JSON file">
                </div>
                <small class="text-muted mt-1 d-block">
                    Back up or restore your favourites and set lists as a JSON file.
                </small>
            
<div class="settings-item-badge mt-2"><?= settingsBadge('device', 'The file is made from, and put back onto, the favourites and set lists on this device.') ?></div>
</div>

            
        </div>
    </div>
    <div class="settings-item" data-settings-item="account-data">
    <!-- ============================================================
         YOUR DATA (PR 2c, epic #2180)

         ELI5: a button that downloads one file with everything the site
         keeps about you, and a delete-my-account panel that asks twice.

         Empty of script on purpose (rule #30): behaviour is wired by
         js/modules/account-data.js, imported from router.js's
         afterPageLoad(), which finds this card by [data-account-data-card].
         Hidden until signed in (the module reveals it). Not behind the
         account sync switch: the file only holds the signed-in person's
         own data.
         ============================================================ -->
    <div class="card card-settings mb-3 d-none" id="settings-account-data-card" data-account-data-card>
        <div class="card-body">
            <h3 class="h6 mb-3">
                <i class="fa-solid fa-file-arrow-down me-2" aria-hidden="true"></i>
                Your data
            </h3>
            <p class="text-muted small">
                Download one file that holds everything we keep about your
                account: your details, favourites, set lists, settings and
                history. Passwords, sign-in codes and keys are never in it.
            </p>
            <div id="account-data-msg" class="alert d-none py-2 small"></div>
            <button type="button" class="btn btn-outline-primary btn-sm" id="account-export-btn">
                <i class="fa-solid fa-download me-1" aria-hidden="true"></i>
                Download everything we hold about you
            </button>

            <!-- DELETE MY ACCOUNT (PR 2c-2). A panel, not a pop-up, so it is easy to reach with a keyboard.
                 Nothing is sent until the person has typed DELETE and given their password or an email code.
                 The typed word is checked HERE, in the page: the server (account_delete) re-checks the password or
                 the code, and only looks at a typed "DELETE" for an account that has no password, no email and no
                 Apple sign-in to prove itself with (it does not re-check it for everybody else). -->
            <hr class="my-3">
            <h3 class="h6 text-danger">Delete my account</h3>
            <p class="text-muted small">
                Deleting your account removes your favourites, set lists, settings and history, and signs you out
                everywhere. Once the account has been deleted it cannot be undone; if you choose to delete in 30 days,
                signing in again before the date cancels it. Set lists you have already shared with other people stay
                visible to them, but can no longer be changed.
            </p>
            <button type="button" class="btn btn-outline-danger btn-sm" id="account-delete-open" aria-expanded="false" aria-controls="account-delete-panel">
                <i class="fa-solid fa-trash me-1" aria-hidden="true"></i>
                Delete my account&hellip;
            </button>
            <div id="account-delete-msg" class="alert d-none py-2 small mt-3"></div>
            <div id="account-delete-panel" class="d-none mt-3" role="group" aria-labelledby="account-delete-heading">
                <p class="small fw-semibold mb-2" id="account-delete-heading">To delete your account, prove it is you and confirm.</p>
                <p class="small mb-2">Download your data first.</p>
                <fieldset class="mb-3" id="account-delete-when-set">
                    <legend class="form-label small fw-semibold mb-1">When should it be deleted?</legend>
                    <div class="form-check d-none" id="account-delete-grace-row">
                        <input class="form-check-input" type="radio" name="account-delete-when" id="account-delete-when-grace" value="grace" checked>
                        <label class="form-check-label small" for="account-delete-when-grace"><strong>Delete in 30 days</strong> (recommended). You are signed out everywhere now. Signing in again before then cancels it.</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="account-delete-when" id="account-delete-when-now" value="now">
                        <label class="form-check-label small" for="account-delete-when-now"><strong>Delete now</strong>. This cannot be undone.</label>
                    </div>
                </fieldset>
                <div class="mb-2">
                    <label for="account-delete-password" class="form-label small mb-1">Your password</label>
                    <input type="password" class="form-control form-control-sm" id="account-delete-password" autocomplete="current-password">
                </div>
                <details class="mb-2">
                    <summary class="small">I do not have a password</summary>
                    <div class="mt-2">
                        <label for="account-delete-email" class="form-label small mb-1">Email address on your account</label>
                        <input type="email" class="form-control form-control-sm mb-2" id="account-delete-email" autocomplete="email">
                        <button type="button" class="btn btn-outline-secondary btn-sm mb-2" id="account-delete-send-code">Email me a code</button>
                        <label for="account-delete-code" class="form-label small mb-1">The 6-digit code</label>
                        <input type="text" class="form-control form-control-sm" id="account-delete-code" inputmode="numeric" autocomplete="one-time-code" maxlength="6">
                    </div>
                </details>
                <p class="text-muted small mb-2">
                    Your account only signs in with Apple, and has no password or email address? This page cannot confirm
                    it is you. Please delete your account in the iHymns app for iPhone, iPad or Apple TV instead
                    (Account, then Danger Zone).
                </p>
                <div class="mb-3">
                    <label for="account-delete-typed" class="form-label small mb-1">Type <strong>DELETE</strong> to confirm</label>
                    <input type="text" class="form-control form-control-sm" id="account-delete-typed" autocomplete="off" autocapitalize="characters" spellcheck="false">
                </div>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-danger btn-sm" id="account-delete-go" disabled>Delete my account for good</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="account-delete-cancel">Cancel</button>
                </div>
            </div>
        </div>
    </div>
    <div class="settings-item-badge settings-item-badge--after-card mt-2"><?= settingsBadge('account-action', 'Downloads or deletes what your account holds; it is not a preference.') ?></div>
    </div>

    </section>
    <section class="settings-section" id="settings-about" aria-labelledby="settings-about-title">
        <h2 class="h5 settings-section-title" id="settings-about-title" tabindex="-1">
            <i class="fa-solid fa-circle-info me-2" aria-hidden="true"></i>About
        </h2>
    <!-- ============================================================
         ABOUT SECTION
         ============================================================ -->
    <div class="card card-settings mb-3">
        <div class="card-body">
<div class="settings-item" data-settings-item="about">
            <dl class="row mb-0 about-list">
                <dt class="col-sm-4">Application</dt>
                <dd class="col-sm-8"><?= htmlspecialchars($app["Application"]["Name"]) ?></dd>

                <?php /* Version / Build / Channel / Commit / Date — the owner display
                        contract's five labelled About rows (the versioning-scheme
                        split + deliberate patch releases; see rule #46 in
                        .claude/CLAUDE.md for the full contract). Version is now the
                        bare marketing MAJOR.MINOR.PATCH — the channel badge that used
                        to sit on this row moved to its own dedicated Channel row below
                        so each row answers exactly one question. */ ?>
                <dt class="col-sm-4">Version</dt>
                <dd class="col-sm-8"><?= htmlspecialchars($app["Application"]["Version"]["Number"]) ?></dd>

                <?php /* The per-commit build number, fully separate from the marketing
                        Version above — it is NOT encoded in the version string any more
                        (rule #35: two different views, read straight from Build.Number
                        rather than re-parsed out of the version). NULL-guarded so it
                        renders nothing on an un-injected checkout (local dev). */ ?>
                <?php if (!empty($app["Application"]["Version"]["Build"]["Number"])): ?>
                    <dt class="col-sm-4">Build</dt>
                    <dd class="col-sm-8"><?= htmlspecialchars((string)$app["Application"]["Version"]["Build"]["Number"]) ?></dd>
                <?php endif; ?>

                <?php /* Channel — which deploy environment this copy is running on.
                        "Production" is not a Development.Status VALUE (that field is
                        NULL there, see infoAppVer.php) — it's what this row says on
                        NULL, mirroring the admin footer's identical fallback. */ ?>
                <dt class="col-sm-4">Channel</dt>
                <dd class="col-sm-8">
                    <?php if ($app["Application"]["Version"]["Development"]["Status"]): ?>
                        <span class="badge bg-warning text-dark">
                            <?= htmlspecialchars($app["Application"]["Version"]["Development"]["Status"]) ?>
                        </span>
                    <?php else: ?>
                        Production
                    <?php endif; ?>
                </dd>

                <dt class="col-sm-4">Developer</dt>
                <dd class="col-sm-8"><?= htmlspecialchars($app["Application"]["Vendor"]["Name"]) ?></dd>

                <dt class="col-sm-4">Licence</dt>
                <dd class="col-sm-8">
                    <?= htmlspecialchars($app["Application"]["License"]["User"]["Type"]) ?>
                    (<?= htmlspecialchars($app["Application"]["License"]["User"]["Cost"]) ?>)
                </dd>

                <?php if ($app["Application"]["Version"]["Repo"]["Commit"]["SHA"]["Short"]): ?>
                    <?php /* #1963 — relabelled "Build" -> "Commit". This row is the git
                            commit SHA (linked to the commit on GitHub); it is DISTINCT from
                            the numeric per-commit "Build" row added above. Two rows both
                            labelled "Build" read as a bug — the SHA is the commit, so it is
                            labelled as such. */ ?>
                    <dt class="col-sm-4">Commit</dt>
                    <dd class="col-sm-8">
                        <?php if ($app["Application"]["Version"]["Repo"]["Commit"]["URL"]): ?>
                            <a href="<?= htmlspecialchars($app["Application"]["Version"]["Repo"]["Commit"]["URL"]) ?>"
                               target="_blank"
                               rel="noopener noreferrer">
                                <?= htmlspecialchars($app["Application"]["Version"]["Repo"]["Commit"]["SHA"]["Short"]) ?>
                            </a>
                        <?php else: ?>
                            <?= htmlspecialchars($app["Application"]["Version"]["Repo"]["Commit"]["SHA"]["Short"]) ?>
                        <?php endif; ?>
                    </dd>
                <?php endif; ?>

                <?php
                    /* Date — the deploy commit timestamp, relocated here from the public
                       footer (where it used to show as a raw 14-digit blob) and rendered
                       human-formatted. deploy.yml injects Repo.Commit.Date as
                       "Y-m-d H:i:s" (step "Inject build info into infoAppVer.php"); parse
                       that EXACT shape and fall back to the raw string if it ever changes
                       (degrade, never blank). NULL-guarded like Commit above — both read
                       the same deploy-injected field, so both go missing together on an
                       un-injected local checkout. */
                    $_aboutCommitDate = $app["Application"]["Version"]["Repo"]["Commit"]["Date"] ?? null;
                    if ($_aboutCommitDate !== null):
                        $_aboutDt = \DateTime::createFromFormat('Y-m-d H:i:s', (string)$_aboutCommitDate);
                        $_aboutDateDisplay = $_aboutDt ? $_aboutDt->format('j M Y, H:i') : (string)$_aboutCommitDate;
                ?>
                    <dt class="col-sm-4">Date</dt>
                    <dd class="col-sm-8"><?= htmlspecialchars($_aboutDateDisplay) ?></dd>
                <?php endif; ?>
            </dl>
        
<div class="settings-item-badge mt-2"><?= settingsBadge('site', 'The version details describe this copy of the site.') ?></div>
</div>
        </div>
    </div>

    </section>

    </div>

</section>
