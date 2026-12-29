<?php

declare(strict_types=1);

/**
 * account_deletion_gate.php - the per-channel switch for "delete my account in 30 days"
 * ============================================================================
 * Account/profile rewrite, phase W10 (#2300). A copy of the shape of includes/device_signin_gate.php.
 *
 * ELI5
 * ----
 * The three copies of the site (live, beta, dev) share ONE database. The 30-day deletion only works
 * when a daily job is set up, and every copy of the site must already know how to cancel a waiting
 * deletion when somebody signs in. So the option is OFF everywhere until the owner has set up the
 * daily job and ticked a site here. Until then "Delete my account" works exactly as before.
 *
 * Detailed
 * --------
 *  - Setting: `account_deletion_channels`, a comma list of the channels that are ON (the shared shape
 *    in includes/channel_switch.php). The key and the default live here ONCE (rule #35).
 *  - DEFAULT with no row: `'none'` (off everywhere). IF IT CANNOT BE READ: off (fails closed).
 *  - Nothing ticked stores the text `none` (never an empty string: setAppSetting() reads '' as unset).
 *  - The runner key setting `account_deletion_runner_key` is a SECRET (registered in
 *    secretSettingKeys(), encrypted at rest). Its name lives here once.
 *  - "Active" means: the switch is ticked here AND the three deletion columns exist AND a runner key
 *    is set AND the daily run has succeeded at least once. A refusal is a `409` with a `reason`.
 *  - Turning the switch OFF stops NEW requests only. Deletions already waiting still finish, or can
 *    be cancelled; cancelling is never switched off.
 *
 * @see includes/channel_switch.php        the shared switch shape
 * @see includes/device_signin_gate.php    the file this one is modelled on
 * @see includes/account_deletion.php      the core
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'channel_switch.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'account_deletion.php';

/** The settings key of the switch, defined ONCE (rule #35). */
const ACCOUNT_DELETION_SETTING_KEY = 'account_deletion_channels';

/** Default when no row exists: OFF on every channel. */
const ACCOUNT_DELETION_DEFAULT = 'none';

/** The secret key the daily job sends in a header. */
const ACCOUNT_DELETION_RUNNER_KEY = 'account_deletion_runner_key';

/** Reason code: the 30-day option is not available on this site (off, or not set up). */
const ACCOUNT_DELETION_UNAVAILABLE_REASON = 'grace_unavailable';

/** PURE: does this comma list switch the 30-day deletion ON for the given channel? */
function accountDeletionAllows(string $csv, string $channel): bool
{
    return channelSwitchAllows($csv, $channel);
}

/**
 * Is the switch ticked for THIS copy of the site? Fails closed.
 *
 * @param ?callable $reader  test hook (see channelSwitchEnabledHere())
 * @param ?string   $channel test hook
 */
function accountDeletionSwitchOnHere(?callable $reader = null, ?string $channel = null): bool
{
    return channelSwitchEnabledHere(ACCOUNT_DELETION_SETTING_KEY, ACCOUNT_DELETION_DEFAULT, false, $reader, $channel);
}

/**
 * Is the 30-day deletion offered on THIS site right now? The switch is checked first, so while it is off
 * (the default) no database question is asked. Any trouble counts as "not offered".
 */
function accountDeletionActiveHere(?\mysqli $db = null): bool
{
    if (!accountDeletionSwitchOnHere()) {
        return false;
    }
    try {
        $db = $db ?? getDbMysqli();
        if (!accountDeletionColumnsReady($db)) {
            return false;
        }
        if ((string)(getAppSettingStrict(ACCOUNT_DELETION_RUNNER_KEY, '') ?? '') === '') {
            return false;
        }
        return accountDeletionLastRunTs() !== null;
    } catch (\Throwable $_e) {
        /* @lock-check-ignore: whether delayed account deletion is offered. */
        return false;
    }
}

/** The JSON body of a refusal because the 30-day option is not available. Nothing is deleted. */
function accountDeletionUnavailableBody(): array
{
    return [
        'error'  => 'Deleting after 30 days is not available on this site right now.',
        'reason' => ACCOUNT_DELETION_UNAVAILABLE_REASON,
    ];
}
