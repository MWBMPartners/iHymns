<?php

declare(strict_types=1);

/**
 * iHymns - the settings of the export rule (#2439, D-148, D-151)
 * ============================================================================
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * Three site settings and one organisation choice, read in one place:
 *   export_rule_channels        which sites the export rule is ON for ('none' = nowhere). Missing or unreadable
 *                               means ON. Only a Global Admin may change it.
 *   export_pd_basis             'confirmed' (a person checked the song) or 'flagged' (marked, perhaps only by an
 *                               importer). Missing, unknown or unreadable means 'confirmed'.
 *   export_pd_basis_org_choice  'none', 'selected' or 'all' organisations may choose for their own members.
 *                               Missing, unknown or unreadable means 'none'.
 * A person in several organisations gets the strictest choice among those allowed to choose that have chosen.
 *
 * These are separate from content locking and from the public-domain viewing rule: those are about reading on
 * screen, and the ready-made access choices (D-132, D-137) must not change these.
 *
 * NOT YET IN FORCE: EXPORT_RULE_RELEASED stays false until every export and print path goes through
 * includes/export_scope.php (plan step 8), so no release can enforce the rule on some paths only.
 *
 * @see tests/php/test-export-scope-core.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'maintenance.php';   /* getAppSettingStrict(), setAppSetting() */

/** Flip to true in the same commit that brings the LAST export or print path under the core. */
const EXPORT_RULE_RELEASED = false;

const EXPORT_RULE_SITES_KEY    = 'export_rule_channels';
const EXPORT_PD_BASIS_KEY      = 'export_pd_basis';
const EXPORT_PD_ORG_CHOICE_KEY = 'export_pd_basis_org_choice';

const EXPORT_RULE_SITES     = ['alpha', 'beta', 'production'];
const EXPORT_PD_BASES       = ['confirmed', 'flagged'];
const EXPORT_PD_ORG_CHOICES = ['none', 'selected', 'all'];

/** Is the rule part of this release? (The global is for tests only; no request can set it.) */
function exportRuleReleased(): bool
{
    return (bool)($GLOBALS['ihymnsExportRuleReleased'] ?? EXPORT_RULE_RELEASED);
}

/** PURE: the sites the stored switch means. Nothing stored, or nothing readable in it, means every site. */
function exportRuleSitesFromStored(?string $stored): array
{
    if ($stored === null) { return EXPORT_RULE_SITES; }
    if (strtolower(trim($stored)) === 'none') { return []; }
    $sites = ihymns_parse_channels_csv($stored);
    return $sites === [] ? EXPORT_RULE_SITES : $sites;
}

/** Is the export rule in force on this copy of the site? An unreadable setting means yes. */
function exportRuleOnHere(\mysqli $db): bool
{
    if (!exportRuleReleased()) { return false; }
    try {
        return in_array(ihymns_environment(), exportRuleSitesFromStored(getAppSettingStrict(EXPORT_RULE_SITES_KEY, null, $db)), true);
    } catch (\Throwable $e) {
        error_log('[export_settings] the export switch could not be read, treating as on: ' . $e->getMessage());
        return true;
    }
}

/** One setting limited to a list of words; anything else, or a failed read, gives the safe word. */
function _exportSettingWord(\mysqli $db, string $key, array $words, string $safe): string
{
    try {
        $v = strtolower(trim((string)getAppSettingStrict($key, $safe, $db)));
        return in_array($v, $words, true) ? $v : $safe;
    } catch (\Throwable $e) {
        return $safe;
    }
}

function exportPdBasisGlobal(\mysqli $db): string
{
    return _exportSettingWord($db, EXPORT_PD_BASIS_KEY, EXPORT_PD_BASES, 'confirmed');
}

function exportPdOrgChoiceMode(\mysqli $db): string
{
    return _exportSettingWord($db, EXPORT_PD_ORG_CHOICE_KEY, EXPORT_PD_ORG_CHOICES, 'none');
}

/** Have the two organisation columns been added on this database? */
function exportPdOrgColumnsReady(\mysqli $db): bool
{
    $r = $db->query(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblOrganisations'
            AND COLUMN_NAME IN ('ExportPdBasis', 'ExportPdBasisAllowed')"
    );
    return (int)$r->fetch_row()[0] === 2;
}

/**
 * Which songs count as public domain for THIS person's exports: 'confirmed' or 'flagged'.
 * Organisations the person belongs to directly; any failure gives 'confirmed'.
 */
function exportPdBasisFor(\mysqli $db, ?int $userId): string
{
    try {
        $global = exportPdBasisGlobal($db);
        if ($userId === null) { return $global; }
        $mode = exportPdOrgChoiceMode($db);
        if ($mode === 'none' || !exportPdOrgColumnsReady($db)) { return $global; }
        $st = $db->prepare(
            'SELECT o.`ExportPdBasis`, o.`ExportPdBasisAllowed`
               FROM `tblOrganisationMembers` m JOIN `tblOrganisations` o ON o.`Id` = m.`OrgId`
              WHERE m.`UserId` = ? AND o.`IsActive` = 1'
        );
        $st->bind_param('i', $userId);
        $st->execute();
        $choices = [];
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            if ($mode === 'selected' && (int)$row['ExportPdBasisAllowed'] !== 1) { continue; }
            $v = strtolower(trim((string)($row['ExportPdBasis'] ?? '')));
            if ($v === '') { continue; }
            $choices[] = in_array($v, EXPORT_PD_BASES, true) ? $v : 'confirmed';
        }
        $st->close();
        if ($choices === []) { return $global; }
        return in_array('confirmed', $choices, true) ? 'confirmed' : 'flagged';
    } catch (\Throwable $e) {
        error_log('[export_settings] public-domain choice could not be read, using confirmed: ' . $e->getMessage());
        return 'confirmed';
    }
}

/*
 * THE WRITERS. Each takes the acting person's role and refuses anybody but a Global Admin (D-148, D-151). The page
 * that calls them also logs the change and, for turning the switch off, asks for a typed confirmation.
 */

/** @param list<string> $sites the sites the rule should be ON for */
function exportRuleSetSites(\mysqli $db, array $sites, string $actorRole): bool
{
    if ($actorRole !== 'global_admin') { return false; }
    $clean = array_values(array_intersect(EXPORT_RULE_SITES, array_map(static fn($s): string => strtolower(trim((string)$s)), $sites)));
    setAppSetting($db, 'export_rule_channels', $clean === [] ? 'none' : implode(',', $clean));
    return true;
}

function exportPdBasisSet(\mysqli $db, string $basis, string $actorRole): bool
{
    if ($actorRole !== 'global_admin' || !in_array($basis, EXPORT_PD_BASES, true)) { return false; }
    setAppSetting($db, 'export_pd_basis', $basis);
    return true;
}

function exportPdOrgChoiceSet(\mysqli $db, string $mode, string $actorRole): bool
{
    if ($actorRole !== 'global_admin' || !in_array($mode, EXPORT_PD_ORG_CHOICES, true)) { return false; }
    setAppSetting($db, 'export_pd_basis_org_choice', $mode);
    return true;
}
