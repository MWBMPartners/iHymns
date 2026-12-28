<?php

declare(strict_types=1);

/**
 * iHymns — ready-made access choices, with a preview and an Undo (#2419, D-132)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: instead of finding and setting each switch yourself, an admin picks one
 * of three ready-made choices for one or more sites (alpha, beta, live):
 *
 *   Open                        everyone sees everything
 *   Public domain for visitors  people without a licence see only songs confirmed
 *                               as public domain; licensed churches see all their
 *                               licence covers
 *   Licensed and by level       the above, plus membership levels decide audio,
 *                               downloads and offline
 *
 * Choosing shows EXACTLY what would change, site by site, before anything is
 * written. Applying keeps the earlier values so ONE click puts them back. The
 * single settings stay available and nothing here is the only way to set them.
 *
 * Detail (the rules this file keeps):
 *  - A choice is a pair of facts per site: "content locking" (includes/
 *    content_lock_sites.php) and "the public-domain rule" (pd_scope_channels,
 *    includes/pd_scope.php). Those two files remain the ONLY writers of those
 *    two settings; this file calls them. No third copy of either (rules #22, #35).
 *  - A mixture that matches none of the three reads "Custom". "Locking on but the
 *    public-domain rule off" is Custom: it is a real state, but not a ready-made one.
 *  - PURE planning (accessPresetPlan) is separate from the writing, so the preview
 *    and the apply can never disagree: apply plans again from the live state and
 *    writes exactly that plan.
 *  - SAFETY, as for the guided wizard (includes/gating_wizard.php): anything that
 *    switches a protection ON needs the typed word ENFORCE (and, for locking, the
 *    same readiness checks and acknowledged warnings the wizard asks for). Anything
 *    that only switches things OFF (the Open choice) never needs a check, so an
 *    emergency off always works.
 *  - UNDO keeps ONE record (`access_preset_undo`): what was on before, what this
 *    choice set, who and when. Undo restores the "before" only if the settings are
 *    still exactly what this choice set; if someone changed them since, Undo
 *    refuses (409 `changed_since`) rather than overwrite their newer change.
 *  - Failure answers carry an HTTP status AND a one-word `reason` (rule #35); the
 *    page and the API twin both read those, never the sentence.
 *
 * @see includes/content_lock_sites.php   locking, one site at a time
 * @see includes/pd_scope.php             the public-domain rule per site
 * @see includes/gating_wizard.php        the readiness checks reused for "locking on"
 * @see tests/php/test-access-presets.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_lock_sites.php';  /* the per-site locking core */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_scope.php';            /* pdScopeSitesNow() / pdScopeSetSites() */

/** The three ready-made choices. Typed ONCE; the page, the API and the tests all read this. */
const ACCESS_PRESETS = [
    'open' => [
        'label'    => 'Open',
        'lock'     => false,
        'pd'       => false,
        'sentence' => 'Everyone sees everything. Membership levels and special rules do not count, and the public-domain rule is off.',
    ],
    'public_domain' => [
        'label'    => 'Public domain for visitors',
        'lock'     => false,
        'pd'       => true,
        'sentence' => 'People without a licence see only songs confirmed as public domain. Licensed churches see everything their licence covers. Membership levels still do not decide anything.',
    ],
    'licensed' => [
        'label'    => 'Licensed and by level',
        'lock'     => true,
        'pd'       => true,
        'sentence' => 'The public-domain rule, and in addition each membership level decides what its members may hear, download and save for offline use. Special rules count.',
    ],
];

/** Plain names for the two settings a choice sets (shown in the preview). */
const ACCESS_PRESET_SETTING_LABELS = [
    'lock' => 'Content locking (membership levels and special rules count)',
    'pd'   => 'Public-domain rule for visitors',
];

/** The one record that makes Undo possible. */
const ACCESS_PRESET_UNDO_KEY = 'access_preset_undo';

/** The word that has to be typed to switch protection ON (the same word the guided wizard uses). */
const ACCESS_PRESET_CONFIRM_WORD = 'ENFORCE';

/** PURE: which ready-made choice do these two facts add up to? 'custom' when none. */
function accessPresetClassify(bool $lock, bool $pd): string
{
    foreach (ACCESS_PRESETS as $key => $p) {
        if ($p['lock'] === $lock && $p['pd'] === $pd) {
            return $key;
        }
    }
    return 'custom';
}

/** PURE: plain label for a classification ('Custom' for none). */
function accessPresetLabel(string $key): string
{
    return ACCESS_PRESETS[$key]['label'] ?? 'Custom';
}

/**
 * PURE: the state of every site from the two site lists.
 *
 * @param list<string> $lockSites sites locking is on for
 * @param list<string> $pdSites   sites the public-domain rule is ticked for
 * @return array<string, array{site:string,label:string,lock:bool,pd:bool,preset:string,presetLabel:string}>
 */
function accessPresetStateFromLists(array $lockSites, array $pdSites): array
{
    $out = [];
    foreach (CONTENT_LOCK_ALL_SITES as $site) {
        $lock = in_array($site, $lockSites, true);
        $pd   = in_array($site, $pdSites, true);
        $key  = accessPresetClassify($lock, $pd);
        $out[$site] = [
            'site'        => $site,
            'label'       => CONTENT_LOCK_SITE_LABELS[$site],
            'lock'        => $lock,
            'pd'          => $pd,
            'preset'      => $key,
            'presetLabel' => accessPresetLabel($key),
        ];
    }
    return $out;
}

/** The live state of every site (reads the shared database). */
function accessPresetStateNow(): array
{
    return accessPresetStateFromLists(contentLockSitesNow(), pdScopeSitesNow());
}

/**
 * PURE: exactly what choosing `$preset` for `$sites` would change.
 *
 * @param array<string, array> $state  from accessPresetStateFromLists()
 * @param list<string>         $sites  the sites the person ticked
 * @return ?array{preset:string,presetLabel:string,sentence:string,sites:list<string>,rows:list<array>,changeCount:int,noChange:bool,turnsLockOn:bool,turnsPdOn:bool,turnsOn:bool}
 *         null when the choice is unknown or no real site was ticked
 */
function accessPresetPlan(array $state, string $preset, array $sites): ?array
{
    if (!isset(ACCESS_PRESETS[$preset])) {
        return null;
    }
    $sites = contentLockNormaliseSites($sites);
    if ($sites === []) {
        return null;
    }
    $want = ACCESS_PRESETS[$preset];
    $rows = [];
    $count = 0;
    $turnsLockOn = false;
    $turnsPdOn = false;
    foreach ($sites as $site) {
        $cur = $state[$site];
        $changes = [];
        foreach (['lock', 'pd'] as $k) {
            if ($cur[$k] !== $want[$k]) {
                $changes[] = ['setting' => $k, 'settingLabel' => ACCESS_PRESET_SETTING_LABELS[$k], 'from' => $cur[$k], 'to' => $want[$k]];
                $count++;
                if ($want[$k] && $k === 'lock') { $turnsLockOn = true; }
                if ($want[$k] && $k === 'pd')   { $turnsPdOn = true; }
            }
        }
        $rows[] = [
            'site'        => $site,
            'label'       => CONTENT_LOCK_SITE_LABELS[$site],
            'before'      => $cur['preset'],
            'beforeLabel' => $cur['presetLabel'],
            'after'       => $preset,
            'afterLabel'  => $want['label'],
            'changes'     => $changes,
        ];
    }
    return [
        'preset'      => $preset,
        'presetLabel' => $want['label'],
        'sentence'    => $want['sentence'],
        'sites'       => $sites,
        'rows'        => $rows,
        'changeCount' => $count,
        'noChange'    => $count === 0,
        'turnsLockOn' => $turnsLockOn,
        'turnsPdOn'   => $turnsPdOn,
        'turnsOn'     => $turnsLockOn || $turnsPdOn,
    ];
}

/**
 * PURE: the two site lists after a plan is applied to the current lists.
 *
 * @param list<string> $lockSites
 * @param list<string> $pdSites
 * @return array{lock:list<string>,pd:list<string>}
 */
function accessPresetListsAfter(array $lockSites, array $pdSites, string $preset, array $sites): array
{
    $sites = contentLockNormaliseSites($sites);
    $want = ACCESS_PRESETS[$preset];
    $lock = array_values(array_diff($lockSites, $sites));
    $pd   = array_values(array_diff($pdSites, $sites));
    if ($want['lock']) { $lock = array_merge($lock, $sites); }
    if ($want['pd'])   { $pd = array_merge($pd, $sites); }
    return ['lock' => contentLockNormaliseSites($lock), 'pd' => contentLockNormaliseSites($pd)];
}

/** The stored Undo record, or null when there is none (or it cannot be read). */
function accessPresetUndoRecord(?\mysqli $db = null): ?array
{
    if (!function_exists('getAppSetting')) {
        return null;
    }
    /* With a connection: read straight from the database (used by Undo, under the lock). */
    $raw = $db !== null
        ? (string)(getAppSettingStrict(ACCESS_PRESET_UNDO_KEY, '', $db) ?? '')
        : (string)(getAppSetting(ACCESS_PRESET_UNDO_KEY, '') ?? '');
    if ($raw === '') {
        return null;
    }
    $rec = json_decode($raw, true);
    if (!is_array($rec) || !is_array($rec['before'] ?? null) || !is_array($rec['after'] ?? null)) {
        return null;
    }
    return $rec;
}

/** @return array{status:int,ok:bool,reason:string,message:string}+array */
function accessPresetFail(int $status, string $reason, string $message, array $extra = []): array
{
    return ['ok' => false, 'status' => $status, 'reason' => $reason, 'message' => $message] + $extra;
}

/**
 * The two lists read STRAIGHT from the database, on the given connection, with no memory of this
 * request and no silent default: a read that fails THROWS, so nothing is ever planned or applied
 * from a guess (D-132 review: use the strict reader before writing).
 *
 * @return array{lock:list<string>,pd:list<string>}
 */
function accessPresetStateStrict(\mysqli $db): array
{
    $pdCsv  = (string)(getAppSettingStrict(PD_SCOPE_SETTING_KEY, PD_SCOPE_DEFAULT_CSV, $db) ?? PD_SCOPE_DEFAULT_CSV);
    return [
        'lock' => contentLockSitesStrict($db),
        'pd'   => contentLockNormaliseSites(ihymns_parse_channels_csv($pdCsv)),
    ];
}

/** PURE: a short fingerprint of the two lists, so Apply can tell whether anything changed since the preview. */
function accessPresetFingerprint(array $lock, array $pd): string
{
    return substr(hash('sha256', contentLockCsv($lock) . '|' . contentLockCsv($pd)), 0, 16);
}

/**
 * Run $work while holding the one lock that serialises every Apply and Undo (the three sites share
 * one database, and two admins pressing Apply together must not interleave). Answers 409 'busy' when
 * the lock cannot be had within ten seconds; always releases it.
 */
function accessPresetWithLock(\mysqli $db, callable $work): array
{
    $got = null;
    try {
        $wait = (int)(defined('ACCESS_PRESET_LOCK_WAIT_SECONDS') ? ACCESS_PRESET_LOCK_WAIT_SECONDS : 10);
        $r    = $db->query("SELECT GET_LOCK('ihymns_access_preset', {$wait})");
        $got = $r ? (int)($r->fetch_row()[0] ?? 0) : 0;
    } catch (\Throwable $_e) {
        $got = 0;
    }
    if ($got !== 1) {
        return accessPresetFail(409, 'busy', 'Someone else is changing these settings right now. Nothing was changed; please try again in a moment.');
    }
    try {
        return $work();
    } finally {
        try { $db->query("SELECT RELEASE_LOCK('ihymns_access_preset')"); } catch (\Throwable $_e) { /* the lock ends with the connection anyway */ }
    }
}

/**
 * Everything the page and the API show: the three choices, the state of each site and whether Undo is available.
 *
 * @return array{presets:array,sites:list<array>,undo:?array}
 */
function accessPresetOverview(): array
{
    $presets = [];
    foreach (ACCESS_PRESETS as $key => $p) {
        $presets[] = ['key' => $key, 'label' => $p['label'], 'sentence' => $p['sentence'], 'lock' => $p['lock'], 'pd' => $p['pd']];
    }
    $rec = accessPresetUndoRecord();
    $undo = null;
    if ($rec !== null) {
        $now = ['lock' => contentLockSitesNow(), 'pd' => pdScopeSitesNow()];
        $undo = [
            'preset'      => (string)($rec['preset'] ?? ''),
            'presetLabel' => accessPresetLabel((string)($rec['preset'] ?? '')),
            'sites'       => array_values((array)($rec['sites'] ?? [])),
            'at'          => (string)($rec['at'] ?? ''),
            'by'          => isset($rec['by']) ? (int)$rec['by'] : null,
            'stillCurrent' => $now['lock'] === contentLockNormaliseSites((array)($rec['after']['lock'] ?? []))
                           && $now['pd']   === contentLockNormaliseSites((array)($rec['after']['pd'] ?? [])),
        ];
    }
    return ['presets' => $presets, 'sites' => array_values(accessPresetStateNow()), 'undo' => $undo];
}

/**
 * The guided wizard's readiness checks, asked on their own (no typed word): are the tables there,
 * and is anything worth a warning (no church holds a live CCLI licence, rules exist but nobody
 * could satisfy them)? Used by the preview so the person sees them BEFORE confirming.
 *
 * @return array{blockerCodes:list<string>,blockers:list<string>,warningCodes:list<string>,warnings:list<string>}
 */
function accessPresetReadiness(\mysqli $db): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'gating_wizard.php';
    $schemaReady   = gatingWizardTablesExist($db, GATING_WIZARD_SCHEMA_TABLES);
    $tierCapsReady = gatingWizardColumnExists($db, 'tblAccessTiers', 'Capabilities');
    $holders       = gatingWizardLiveCcliHolders($db);
    $liveHolders   = count($holders['orgs']) + $holders['personalCount'];
    $stats         = gatingWizardPreviewStats($db);
    $requireRows   = (int)($stats['restrictions']['byType']['require_licence'] ?? 0);
    $eval = gatingWizardEvaluatePreconditions($schemaReady, $tierCapsReady, $liveHolders, $requireRows, true, ACCESS_PRESET_CONFIRM_WORD);
    return [
        'blockerCodes' => $eval['blockers'],
        'blockers'     => array_map('gatingWizardBlockerMessage', $eval['blockers']),
        'warningCodes' => $eval['warnings'],
        'warnings'     => array_map('gatingWizardWarningMessage', $eval['warnings']),
    ];
}

/** Preview: what would change. Reads only; writes nothing. */
function accessPresetPreview(\mysqli $db, string $preset, array $sites): array
{
    try {
        $strict = accessPresetStateStrict($db);
    } catch (\Throwable $_e) {
        return accessPresetFail(503, 'unreadable', 'The current settings could not be read, so nothing can be previewed right now.');
    }
    $plan = accessPresetPlan(accessPresetStateFromLists($strict['lock'], $strict['pd']), $preset, $sites);
    if ($plan === null) {
        return accessPresetFail(
            422,
            isset(ACCESS_PRESETS[$preset]) ? 'no_sites' : 'unknown_preset',
            isset(ACCESS_PRESETS[$preset]) ? 'Pick at least one site.' : 'That ready-made choice does not exist.'
        );
    }
    return [
        'ok'           => true,
        'status'       => 200,
        'plan'         => $plan,
        'needsConfirm' => $plan['turnsOn'] && !$plan['noChange'],
        'confirmWord'  => ACCESS_PRESET_CONFIRM_WORD,
        'fingerprint'  => accessPresetFingerprint($strict['lock'], $strict['pd']),
        'readiness'    => $plan['turnsLockOn'] ? accessPresetReadiness($db) : null,
    ];
}

/**
 * Apply a choice. Plans again from the LIVE state, checks what must be checked, keeps the Undo
 * record, then writes through the two single writers.
 *
 * @param \mysqli $db
 * @param ?int    $userId     who is doing it (kept in the Undo record and the log)
 * @param string  $confirm    the typed word; required only when something is switched ON
 * @param bool    $ackWarnings the person has read the readiness warnings (locking on only)
 */
function accessPresetApply(\mysqli $db, string $preset, array $sites, ?int $userId, string $confirm, bool $ackWarnings, ?string $fingerprint = null): array
{
    return accessPresetWithLock($db, static function () use ($db, $preset, $sites, $userId, $confirm, $ackWarnings, $fingerprint): array {
        return accessPresetApplyLocked($db, $preset, $sites, $userId, $confirm, $ackWarnings, $fingerprint);
    });
}

/** The body of Apply, run while holding the lock. Reads fresh, checks, then writes everything in ONE transaction. */
function accessPresetApplyLocked(\mysqli $db, string $preset, array $sites, ?int $userId, string $confirm, bool $ackWarnings, ?string $fingerprint): array
{
    try {
        $strict = accessPresetStateStrict($db);
    } catch (\Throwable $_e) {
        return accessPresetFail(503, 'unreadable', 'The current settings could not be read, so nothing was changed.');
    }
    $state = accessPresetStateFromLists($strict['lock'], $strict['pd']);

    /* The person confirmed a PREVIEW. If the settings are not what that preview saw, refuse and make them look again. */
    if ($fingerprint !== null && !hash_equals(accessPresetFingerprint($strict['lock'], $strict['pd']), $fingerprint)) {
        return accessPresetFail(409, 'changed_since_preview', 'These settings changed after you previewed this choice, so nothing was changed. Please preview it again.');
    }

    $plan = accessPresetPlan($state, $preset, $sites);
    if ($plan === null) {
        return accessPresetFail(
            422,
            isset(ACCESS_PRESETS[$preset]) ? 'no_sites' : 'unknown_preset',
            isset(ACCESS_PRESETS[$preset]) ? 'Pick at least one site.' : 'That ready-made choice does not exist.'
        );
    }
    if ($plan['noChange']) {
        return ['ok' => true, 'status' => 200, 'changed' => false, 'plan' => $plan, 'state' => array_values($state)];
    }

    /* Switching protection ON needs the typed word; switching locking on also needs the guided
       wizard's readiness checks (tables present, warnings acknowledged). Switching OFF needs nothing. */
    if ($plan['turnsOn']) {
        if ($plan['turnsLockOn']) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'gating_wizard.php';
            $schemaReady   = gatingWizardTablesExist($db, GATING_WIZARD_SCHEMA_TABLES);
            $tierCapsReady = gatingWizardColumnExists($db, 'tblAccessTiers', 'Capabilities');
            $holders       = gatingWizardLiveCcliHolders($db);
            $liveHolders   = count($holders['orgs']) + $holders['personalCount'];
            $stats         = gatingWizardPreviewStats($db);
            $requireRows   = (int)($stats['restrictions']['byType']['require_licence'] ?? 0);
            $eval = gatingWizardEvaluatePreconditions($schemaReady, $tierCapsReady, $liveHolders, $requireRows, $ackWarnings, $confirm);
            if (!$eval['ok']) {
                $reason = in_array('schema_unmigrated', $eval['blockers'], true) ? 'not_ready'
                        : (in_array('confirm_mismatch', $eval['blockers'], true) ? 'confirm_required' : 'warnings_unacknowledged');
                return accessPresetFail(409, $reason, 'It is not safe to switch this on yet.', [
                    'blockerCodes' => $eval['blockers'],
                    'blockers'     => array_map('gatingWizardBlockerMessage', $eval['blockers']),
                    'warningCodes' => $eval['warnings'],
                    'warnings'     => array_map('gatingWizardWarningMessage', $eval['warnings']),
                    'plan'         => $plan,
                ]);
            }
        } elseif ($confirm !== ACCESS_PRESET_CONFIRM_WORD) {
            return accessPresetFail(409, 'confirm_required', 'Type ' . ACCESS_PRESET_CONFIRM_WORD . ' to confirm.', ['plan' => $plan]);
        }
    }

    $beforeLock = $strict['lock'];
    $beforePd   = $strict['pd'];
    $after      = accessPresetListsAfter($beforeLock, $beforePd, $preset, $sites);

    $record = [
        'id'     => bin2hex(random_bytes(8)),
        'at'     => gmdate('Y-m-d\TH:i:s\Z'),
        'by'     => $userId,
        'preset' => $preset,
        'sites'  => $plan['sites'],
        'before' => ['lock' => $beforeLock, 'pd' => $beforePd],
        'after'  => $after,
    ];

    /* The Undo record and BOTH settings are written in ONE transaction: either all three are stored
       or none is, so a failure part-way never leaves a half-applied choice (and the message is true). */
    $nowLock = $nowPd = [];
    try {
        $db->begin_transaction();
        setAppSetting($db, ACCESS_PRESET_UNDO_KEY, json_encode($record, JSON_UNESCAPED_SLASHES));
        $nowLock = contentLockSetSites($db, $after['lock']);
        $nowPd   = pdScopeSetSites($db, $after['pd']);
        $db->commit();
    } catch (\Throwable $e) {
        try { $db->rollback(); } catch (\Throwable $_e) { /* nothing more to undo */ }
        error_log('[access_preset apply] ' . $e->getMessage());
        return accessPresetFail(500, 'apply_failed', 'Something went wrong while saving. Nothing was changed.');
    }

    if (function_exists('logActivity')) {
        logActivity('admin.access_preset.apply', 'app_setting', 'access_preset', [
            'preset' => $preset,
            'sites'  => $plan['sites'],
            'before' => ['lock' => $beforeLock, 'pd' => $beforePd],
            'after'  => ['lock' => $nowLock, 'pd' => $nowPd],
        ], 'success');
    }

    /* Read back what is really stored (rule #35), never what we meant to store. */
    return ['ok' => true, 'status' => 200, 'changed' => true, 'plan' => $plan, 'state' => array_values(accessPresetStateNow()), 'undoAvailable' => true];
}

/**
 * Undo the last choice. Never needs a confirmation word (putting things back must always work),
 * but refuses if the settings were changed by someone since, so a newer change is never overwritten.
 */
function accessPresetUndo(\mysqli $db, ?int $userId): array
{
    return accessPresetWithLock($db, static function () use ($db, $userId): array {
        try {
            $rec = accessPresetUndoRecord($db);
        } catch (\Throwable $_e) {
            return accessPresetFail(503, 'unreadable', 'The current settings could not be read, so nothing was changed.');
        }
        if ($rec === null) {
            return accessPresetFail(404, 'nothing_to_undo', 'There is nothing to undo.');
        }
        try {
            $strict = accessPresetStateStrict($db);
        } catch (\Throwable $_e) {
            return accessPresetFail(503, 'unreadable', 'The current settings could not be read, so nothing was changed.');
        }
        $afterLock = contentLockNormaliseSites((array)($rec['after']['lock'] ?? []));
        $afterPd   = contentLockNormaliseSites((array)($rec['after']['pd'] ?? []));
        if ($strict['lock'] !== $afterLock || $strict['pd'] !== $afterPd) {
            return accessPresetFail(409, 'changed_since', 'These settings were changed after that choice, so Undo would overwrite a newer change. Use the single settings instead.');
        }
        $beforeLock = contentLockNormaliseSites((array)($rec['before']['lock'] ?? []));
        $beforePd   = contentLockNormaliseSites((array)($rec['before']['pd'] ?? []));
        try {
            $db->begin_transaction();
            $nowLock = contentLockSetSites($db, $beforeLock);
            $nowPd   = pdScopeSetSites($db, $beforePd);
            /* Clear the record. setAppSetting reads '' as unset, which is exactly "no undo available". */
            setAppSetting($db, ACCESS_PRESET_UNDO_KEY, '');
            $db->commit();
        } catch (\Throwable $e) {
            try { $db->rollback(); } catch (\Throwable $_e) { /* nothing more to undo */ }
            error_log('[access_preset undo] ' . $e->getMessage());
            return accessPresetFail(500, 'apply_failed', 'Something went wrong while saving. Nothing was changed.');
        }
        if (function_exists('logActivity')) {
            logActivity('admin.access_preset.undo', 'app_setting', 'access_preset', [
                'undid'  => (string)($rec['preset'] ?? ''),
                'sites'  => array_values((array)($rec['sites'] ?? [])),
                'after'  => ['lock' => $nowLock, 'pd' => $nowPd],
            ], 'success');
        }
        return ['ok' => true, 'status' => 200, 'state' => array_values(accessPresetStateNow()), 'undoAvailable' => false];
    });
}
