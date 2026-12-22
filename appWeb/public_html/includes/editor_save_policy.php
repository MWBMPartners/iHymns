<?php

declare(strict_types=1);

/**
 * iHymns — Editor save policy: is auto-save on, and how long does it wait? (#2287)
 * ============================================================================
 *
 * ELI5
 * ----
 * Editors used to save by themselves a moment after every change. That wrote
 * half-finished songs, tunes and publishers into the live database. Now an
 * editor saves only when the person presses Save (decision D-024). An admin can
 * switch automatic saving back on for one or more of the three copies of the
 * site (alpha, beta, production), and choose how many seconds it waits after the
 * last change (10 to 120, normally 15). THIS file answers "is it on here, and
 * how long is the wait?". It is OFF everywhere until an admin ticks a channel.
 *
 * DETAILED
 * ----------------------------------------------------------------------------
 * Same house shape as `cross_site_sync.php` (rule #22): one `tblAppSettings` row
 * holds a comma list of the channels the switch is ON for, read through the
 * shared `channelSwitchEnabledHere()`, default `'none'`, FAILS CLOSED (any read
 * error means off). The wait is a second row, shared by all channels, clamped to
 * 10..120 and defaulting to 15 whenever it is missing or junk.
 *
 * Both setting-key literals are written in THIS file only (rule #35); the admin
 * page and the footer use the constants. Neither is a secret.
 *
 * The browser gets the answer from `manage/includes/admin-footer.php`, which
 * emits one JSON element read by `js/modules/save-policy.js`. Nothing reads it
 * yet (the editors are converted in later steps of the plan).
 *
 * @see docs/decisions/024-editor-autosave-off-by-default.md
 * @see docs/plans/editor-safety-and-timezones-2286.md  (sections 2.1 and 3)
 * @see appWeb/public_html/includes/channel_switch.php  the shared switch shape
 * @see appWeb/public_html/js/modules/save-policy.js    the browser reader
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'channel_switch.php'; /* the ONE per-channel switch shape; also loads getAppSetting() */

/** Settings key: the channels auto-save is ON for. Defined ONCE (rule #35). */
const EDITOR_AUTOSAVE_SETTING_KEY = 'editor_autosave_channels';

/** Settings key: seconds to wait after the last change. Defined ONCE (rule #35). */
const EDITOR_AUTOSAVE_DELAY_KEY = 'editor_autosave_delay_seconds';

/** Default when no row exists: auto-save OFF on every channel. */
const EDITOR_AUTOSAVE_DEFAULT = 'none';

/** Wait bounds and default, in seconds. */
const EDITOR_AUTOSAVE_DELAY_MIN     = 10;
const EDITOR_AUTOSAVE_DELAY_MAX     = 120;
const EDITOR_AUTOSAVE_DELAY_DEFAULT = 15;

/**
 * PURE: turn a stored or posted wait into a safe whole number of seconds.
 *
 * ELI5: a missing, non-numeric or silly value becomes 15; a number below 10 or
 * above 120 is pulled back to the nearest limit.
 *
 * @param ?string $raw the stored/posted text
 */
function editorAutosaveDelayClamp(?string $raw): int
{
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^-?\d+$/', $raw)) {
        return EDITOR_AUTOSAVE_DELAY_DEFAULT;
    }
    $n = (int)$raw;
    return max(EDITOR_AUTOSAVE_DELAY_MIN, min(EDITOR_AUTOSAVE_DELAY_MAX, $n));
}

/**
 * The effective policy for THIS copy of the site right now. Fails closed:
 * any error gives auto-save off and the default wait.
 *
 * @return array{autoSave: bool, delaySeconds: int}
 */
function editorSavePolicy(): array
{
    $on = false;
    $delay = EDITOR_AUTOSAVE_DELAY_DEFAULT;
    try {
        $on = channelSwitchEnabledHere(EDITOR_AUTOSAVE_SETTING_KEY, EDITOR_AUTOSAVE_DEFAULT, false);
        $delay = editorAutosaveDelayClamp((string)(getAppSetting(EDITOR_AUTOSAVE_DELAY_KEY, (string)EDITOR_AUTOSAVE_DELAY_DEFAULT) ?? ''));
    } catch (\Throwable $_e) {
        $on = false;
        $delay = EDITOR_AUTOSAVE_DELAY_DEFAULT;
    }
    return ['autoSave' => $on, 'delaySeconds' => $delay];
}
