<?php

declare(strict_types=1);

/**
 * iHymns — offline download reply caching (#2416 step S1)
 *
 * The `bulk_songs` reply differs by reader once content gating OR the
 * public-domain rule is on. A stored copy made for one kind of reader must not
 * be reused for another, so the reply is marked private in either case. This
 * proves the one decision function, and that api.php's bulk_songs case uses it
 * instead of its own inline test.
 *
 *   php tests/php/test-offline-cache-control.php
 */

$root = dirname(__DIR__, 2) . '/appWeb/public_html';
require_once $root . '/includes/offline_download.php';

$passed = 0;
$failed = 0;
$check = function (string $name, bool $ok) use (&$passed, &$failed): void {
    if ($ok) { $passed++; echo "  ok   $name\n"; } else { $failed++; echo "  FAIL $name\n"; }
};

$check('both rules off => shareable', offlineBulkCacheControl(false, false) === 'public, max-age=3600, must-revalidate');
$check('gating on => private', offlineBulkCacheControl(true, false) === 'private, max-age=3600, must-revalidate');
$check('public-domain rule on => private (F1)', offlineBulkCacheControl(false, true) === 'private, max-age=3600, must-revalidate');
$check('both on => private', offlineBulkCacheControl(true, true) === 'private, max-age=3600, must-revalidate');

/* Wiring: the bulk_songs case must call the helper, with the public-domain answer. */
$api = (string)file_get_contents($root . '/api.php');
$start = strpos($api, "case 'bulk_songs':");
$end = strpos($api, "case 'bulk_audio':");
$block = ($start !== false && $end !== false) ? substr($api, $start, $end - $start) : '';
$check('bulk_songs case found', $block !== '');
$check('bulk_songs uses offlineBulkCacheControl()', str_contains($block, 'offlineBulkCacheControl('));
$check('bulk_songs passes pdScopeRuleOn()', str_contains($block, 'pdScopeRuleOn()'));
$check('bulk_songs has no inline public max-age', !str_contains($block, "'public, max-age=3600"));

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
