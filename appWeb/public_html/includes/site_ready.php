<?php

declare(strict_types=1);

/**
 * iHymns — have all three sites got a rule yet? (#2459)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the alpha, beta and main sites share one database. A site still running
 * older code ignores newer rules, so each deployed site writes down, once, that
 * it has one, and the work that depends on it waits for all three.
 *
 * `import_guard` is the rule that a songbook with an unfinished imported book
 * cannot be switched on (songbookSetDisabled()). No book is read until all three
 * sites have it. The mark is written when an admin page is opened there
 * (manage/includes/admin-nav.php).
 *
 * Limits:
 *   - A mark means the code WAS there. Putting older code back on a site does not
 *     remove it: do not do that while an imported book is hidden.
 *   - Restoring an older backup can remove the marks. Reading then stops until an
 *     admin page is opened on each site again. That is the safe way round.
 *   - Book import cannot be tried on the alpha site until beta and main are
 *     updated too. Use a test copy for trials.
 *
 * Plan: docs/plans/book-import-safety-2457-2459.md part 1.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'secret_crypto.php';   /* setAppSetting() needs it */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'maintenance.php';     /* getAppSettingStrict(), setAppSetting() */

/* The rules that can be waited for. A name that is not here throws. */
const SITE_READY_RULES = ['import_guard'];
const SITE_READY_CHANNELS = ['alpha', 'beta', 'production'];

/** ELI5: was this copy put on a server by the deploy? A developer's or test copy was not. */
function siteReadyDeployed(?string $webRoot = null): bool
{
    /* The deploy always writes .env-channel into the web folder; it is never in the repo. */
    return is_file(($webRoot ?? dirname(__DIR__)) . DIRECTORY_SEPARATOR . '.env-channel')
        || in_array(ihymns_environment(), ['alpha', 'beta'], true);
}

function _siteReadyKey(string $what, string $channel): string
{
    if (!in_array($what, SITE_READY_RULES, true) || !in_array($channel, SITE_READY_CHANNELS, true)) {
        throw new \InvalidArgumentException("Unknown site-ready rule or site: {$what}, {$channel}");
    }
    return "site_ready_{$what}_{$channel}";
}

/** ELI5: "this site has the rule", written once. A database problem is logged and the page carries on. */
function siteReadyStamp(\mysqli $db, string $what, ?string $webRoot = null, ?string $channel = null): void
{
    $key = _siteReadyKey($what, $channel ?? ihymns_environment()); /* outside the try: a mistyped name must show */
    if (!siteReadyDeployed($webRoot)) {
        return;
    }
    try {
        if (getAppSettingStrict($key, null, $db) === null) {
            setAppSetting($db, $key, gmdate('Y-m-d H:i:s'));
        }
    } catch (\Throwable $e) {
        error_log('[site ready] ' . $e->getMessage());
    }
}

/**
 * ELI5: which sites have not said they have the rule?
 *
 * Empty on a copy that was not deployed and shares its database with none that
 * was. A failed read THROWS: the caller refuses, and never reads it as "ready".
 *
 * @return list<string> in the order alpha, beta, production
 */
function siteReadyMissing(\mysqli $db, string $what, ?string $webRoot = null): array
{
    $missing = [];
    foreach (SITE_READY_CHANNELS as $channel) {
        if (getAppSettingStrict(_siteReadyKey($what, $channel), null, $db) === null) {
            $missing[] = $channel;
        }
    }
    return !siteReadyDeployed($webRoot) && $missing === SITE_READY_CHANNELS ? [] : $missing;
}

/**
 * The sentence shown to an administrator. The production site is called "main".
 *
 * @param non-empty-list<string> $missing
 */
function siteReadySentence(array $missing): string
{
    $names = array_map(static fn(string $c): string => $c === 'production' ? 'main' : $c, $missing);
    $last = array_pop($names);
    return $names === []
        ? "The {$last} site does not have this yet. Update it, then open any admin page there once."
        : 'The ' . implode(', ', $names) . " and {$last} sites do not have this yet. Update them, then open any admin page on each once.";
}
