<?php

declare(strict_types=1);

/**
 * church_service_extras_gate.php - the per-site switch for the church service extras
 * ============================================================================
 * Live services review, issue #2423 (decisions D-135 answers 4 and 5).
 *
 * ELI5
 * ----
 * Two new things for a church service are built but must not appear until an
 * admin chooses: (1) the church's big screen can show the words of the song, with
 * a small joining code in the corner, and (2) the leader can run the service from
 * a set list (Previous song / Next song, "Song 3 of 7"). iHymns runs as three
 * copies of the site (live, beta and dev) that share ONE database, so this is one
 * tick per copy. It starts OFF everywhere; while off, every church service page
 * behaves exactly as it did before.
 *
 * Detailed
 * --------
 *  - Setting: `church_service_extras_channels`, the comma list of sites it is ON
 *    for (the shared shape in includes/channel_switch.php). The key and default
 *    live here ONCE (rule #35); the settings card only ever uses the constants.
 *  - Default with no row: 'none' (off everywhere). If it cannot be read: OFF.
 *  - Nothing ticked stores the word `none` (never an empty string).
 *  - NOT a secret.
 *
 * @see includes/channel_switch.php   the shared switch shape
 * @see includes/device_signin_gate.php  the file this one is modelled on
 * @see tests/php/test-church-service-extras-gate.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'channel_switch.php';

/** The settings key, defined ONCE (rule #35). */
const CHURCH_SERVICE_EXTRAS_SETTING_KEY = 'church_service_extras_channels';

/** Default when no row exists: OFF on every site. */
const CHURCH_SERVICE_EXTRAS_DEFAULT = 'none';

/**
 * Are the church service extras (words on the big screen, run from a set list) switched on for THIS
 * copy of the site right now? Fails closed: any trouble reading the setting means "off".
 *
 * @param ?callable $reader  test hook (see channelSwitchEnabledHere())
 * @param ?string   $channel test hook
 */
function churchServiceExtrasEnabledHere(?callable $reader = null, ?string $channel = null): bool
{
    return channelSwitchEnabledHere(CHURCH_SERVICE_EXTRAS_SETTING_KEY, CHURCH_SERVICE_EXTRAS_DEFAULT, false, $reader, $channel);
}
