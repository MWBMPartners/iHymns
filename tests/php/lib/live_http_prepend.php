<?php
/**
 * iHymns - test-only start-up file for the pretend-phones test (#2423, phase 0)
 * ============================================================================
 * ELI5: the pretend-phones test starts a small web server on this computer and
 * talks to the real api.php over real requests. This file is loaded before every
 * request and does three things the real site gets from its own set-up: tells the
 * site which test database to use, which of the three sites (alpha, beta, live)
 * this server pretends to be, and which network address the caller pretends to
 * come from. It is never deployed (it lives under tests/ only) and does nothing
 * unless the test harness has set LH_DB_NAME.
 */
if (!defined('DB_HOST') && getenv('LH_DB_NAME') !== false && getenv('LH_DB_NAME') !== '') {
    define('DB_HOST', (string)getenv('LH_DB_HOST'));
    define('DB_PORT', (int)getenv('LH_DB_PORT'));
    define('DB_USER', (string)getenv('LH_DB_USER'));
    define('DB_PASS', (string)getenv('LH_DB_PASS'));
    define('DB_NAME', (string)getenv('LH_DB_NAME'));
    $lhChannel = (string)getenv('LH_CHANNEL');
    $lhDir = $lhChannel === 'alpha' ? 'public_html_dev' : ($lhChannel === 'beta' ? 'public_html_beta' : 'public_html');
    $_SERVER['DOCUMENT_ROOT'] = '/srv/test/' . $lhDir;
    if (isset($_SERVER['HTTP_X_TEST_REMOTE_ADDR'])) {
        $_SERVER['REMOTE_ADDR'] = (string)$_SERVER['HTTP_X_TEST_REMOTE_ADDR'];
    }
    /* #2613: a test key, so signed audio links can be exercised (the real one is a file outside the web root). */
    if (getenv('LH_AUDIO_KEY') !== false && getenv('LH_AUDIO_KEY') !== '') {
        define('AUDIO_SIGNING_KEY', (string)getenv('LH_AUDIO_KEY'));
    }
    /* #2439: lets a test run the export rule before it is part of a release (includes/export_settings.php). */
    if (getenv('LH_EXPORT_RULE') === '1') {
        $GLOBALS['ihymnsExportRuleReleased'] = true;
    }
}
