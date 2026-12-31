<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns - several groups per person, group abilities, and the three starting groups (#2419 phase 2a, D-131)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE (plain words):
 * Until now a person could be in ONE user group (tblUsers.GroupId). D-131 says several. This ONE additive,
 * idempotent migration (rules #19 and #20, plan section 3.5):
 *
 *   1. adds three columns to tblUserGroups:
 *        GroupKey      a fixed key so a group can be renamed without losing what it is
 *        Capabilities  JSON of the group's abilities (one list in PHP: GROUP_CAPS, includes/user_groups.php)
 *        CapSites      which sites the abilities apply on (NULL = all three)
 *   2. creates tblUserGroupMemberships (one row per person per group, with an optional end date);
 *   3. copies every existing single-group membership into it, ONCE (nobody loses their group), but never into a
 *      group that gives a protected ability (review S1: an old site could otherwise be used to climb into one);
 *   4. ONCE (sentinel setting user_groups_multi_seeded) makes sure three starting groups exist:
 *        'MWBM Team'      all three sites
 *        'Developers'     all three sites (the old seeded row is reused when it exists)
 *        'MWBM Insiders'  alpha and beta only (the testers)
 *      WITHOUT adding anybody to them. The screenshot ability is put on a group ONLY while the group
 *      has no members, so applying this card can never hand an ability to somebody already in a group.
 *
 * tblUsers.GroupId STAYS and is kept as the person's first group (a mirror), so nothing that still reads it
 * breaks while the three sites update at different times. Nothing is removed.
 *
 * Additive, IDEMPOTENT, dormant. Pure DDL and SQL: no shared include (rule #41).
 *
 * @migration-adds tblUserGroups.GroupKey
 * @migration-adds tblUserGroups.Capabilities
 * @migration-adds tblUserGroups.CapSites
 * @migration-adds tblUserGroupMemberships.UserId
 *
 * LINK NAMES: the foreign keys are fk_UGMembership_*, not fk_UGM_*. Upgraded databases still hold the
 * old table tblUserGroupMembers with fk_Ugm_User / fk_Ugm_Group, and MySQL ignores capitals in these
 * names, so the shorter names failed with "Duplicate foreign key constraint name". A failed earlier run
 * left the new columns but no table; running the card again finishes the job.
 *
 * SCHEMA MIRROR: every column, index and the table are byte-identical (whitespace aside) in appWeb/.sql/schema.sql.
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-user-groups-multi.php
 *   Web:  /manage/setup-database -> "Several groups per person" button
 *
 * @requires PHP 8.1+ with mysqli
 * @see docs/plans/admin-gating-ux-review-2419.md  section 3.4
 * @see appWeb/public_html/includes/user_groups.php  the ONE core that reads and writes this
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

/* The abilities that count as protected (the same names as GROUP_CAPS with 'protected' => true in
   includes/user_groups.php; a guard test keeps the two in step). Not an include: rule #41. */
if (!defined('GROUP_CAPS_MIG_PROTECTED')) {
    define('GROUP_CAPS_MIG_PROTECTED', ['CanCaptureProtected']);
}

if (!function_exists('_migUGM_out')) {
    function _migUGM_out(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) { flush(); } }
    function _migUGM_colExists(\mysqli $db, string $t, string $c): bool
    {
        $s = $db->prepare('SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
        $s->bind_param('ss', $t, $c);
        $s->execute();
        $e = $s->get_result()->fetch_row() !== null;
        $s->close();
        return $e;
    }
    function _migUGM_tableExists(\mysqli $db, string $t): bool
    {
        $s = $db->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
        $s->bind_param('s', $t);
        $s->execute();
        $e = $s->get_result()->fetch_row() !== null;
        $s->close();
        return $e;
    }
    function _migUGM_indexExists(\mysqli $db, string $t, string $i): bool
    {
        $s = $db->prepare('SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1');
        $s->bind_param('ss', $t, $i);
        $s->execute();
        $e = $s->get_result()->fetch_row() !== null;
        $s->close();
        return $e;
    }
}

if (!defined('DB_HOST')) {
    $credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
    if (!file_exists($credFile)) { _migUGM_out('ERROR: MySQL credentials not found. Run install.php first.'); return; }
    require_once $credFile;
}

_migUGM_out('');
_migUGM_out('=== iHymns - several groups per person (#2419 phase 2a) ===');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, defined('DB_PORT') ? (int)DB_PORT : 3306);
    $mysql->set_charset('utf8mb4');
} catch (\mysqli_sql_exception $e) { _migUGM_out('ERROR: MySQL connection failed: ' . $e->getMessage()); return; }
_migUGM_out('Connected to MySQL: ' . DB_NAME);

try {
    /* ---- 1. columns on tblUserGroups ---- */
    $cols = [
        'GroupKey'     => "ADD COLUMN `GroupKey` VARCHAR(40) NULL DEFAULT NULL COMMENT 'Fixed key (mwbm-team, developers, mwbm-insiders) so a group can be renamed and still be recognised. App-validated, never an ENUM (rule #20)'",
        'Capabilities' => "ADD COLUMN `Capabilities` JSON NULL COMMENT 'Group abilities as named keys (GROUP_CAPS in includes/user_groups.php), e.g. CanCaptureProtected. A new ability is one PHP line, never a new column (rule #20)'",
        'CapSites'     => "ADD COLUMN `CapSites` VARCHAR(100) NULL DEFAULT NULL COMMENT 'Comma-separated sites the abilities apply on: alpha, beta, production. NULL = all three'",
    ];
    foreach ($cols as $c => $ddl) {
        if (_migUGM_colExists($mysql, 'tblUserGroups', $c)) {
            _migUGM_out("  [SKIP] tblUserGroups.{$c} already present.");
        } else {
            $mysql->query("ALTER TABLE `tblUserGroups` {$ddl}");
            _migUGM_out("  [OK]   Added tblUserGroups.{$c}.");
        }
    }
    if (_migUGM_indexExists($mysql, 'tblUserGroups', 'uq_GroupKey')) {
        _migUGM_out('  [SKIP] tblUserGroups.uq_GroupKey already present.');
    } else {
        $mysql->query('ALTER TABLE `tblUserGroups` ADD UNIQUE INDEX `uq_GroupKey` (`GroupKey`)');
        _migUGM_out('  [OK]   Added unique index uq_GroupKey (several NULLs are allowed).');
    }

    /* ---- 2. the membership table ---- */
    if (_migUGM_tableExists($mysql, 'tblUserGroupMemberships')) {
        _migUGM_out('  [SKIP] tblUserGroupMemberships already present.');
    } else {
        $mysql->query(<<<'SQL'
CREATE TABLE tblUserGroupMemberships (
    UserId     INT UNSIGNED NOT NULL COMMENT 'The person (tblUsers.Id). Their membership is erased with the account',
    GroupId    INT UNSIGNED NOT NULL COMMENT 'The group (tblUserGroups.Id). Deleting a group removes its memberships',
    AddedAt    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'UTC time the person was put in the group',
    AddedBy    INT UNSIGNED NULL DEFAULT NULL COMMENT 'The admin who added them (soft link to tblUsers.Id, NULL = copied from the old single group)',
    EndsAt     DATETIME     NULL DEFAULT NULL COMMENT 'UTC time the membership ends by itself (NULL = no end date). Removal also ends it at once',
    PRIMARY KEY (UserId, GroupId),
    INDEX idx_GroupId (GroupId),
    INDEX idx_EndsAt (EndsAt),
    CONSTRAINT fk_UGMembership_User  FOREIGN KEY (UserId)  REFERENCES tblUsers(Id)      ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_UGMembership_Group FOREIGN KEY (GroupId) REFERENCES tblUserGroups(Id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which people are in which user groups, with an optional end date (#2419, D-131). Replaces the one-group-per-person column tblUsers.GroupId, which is kept as a mirror of the first group.'
SQL);
        _migUGM_out('  [OK]   Added tblUserGroupMemberships.');
    }

    /* ---- 3. copy the old single group of every person: ONCE, and never into a group with a protected ability.
       Why (review S1): a site that has not updated yet still runs the old "set the one group" code, which lets an
       ordinary admin put somebody in ANY group. If this step copied on every run, that choice would turn into a
       real membership of a screenshot-exception group the next time somebody pressed "Apply all". So: once only
       (behind the same marker as step 4), and a group that carries a protected ability is skipped with a note. */
    $seeded = false;
    $s = $mysql->prepare("SELECT `SettingValue` FROM `tblAppSettings` WHERE `SettingKey` = 'user_groups_multi_seeded' LIMIT 1");
    $s->execute();
    $row = $s->get_result()->fetch_row();
    $s->close();
    $seeded = $row !== null && (string)$row[0] === '1';

    if ($seeded) {
        _migUGM_out('  [SKIP] Old single groups were already copied once; later changes are made through the group pages only.');
    } else {
        $skipSql = '';
        foreach (GROUP_CAPS_MIG_PROTECTED as $capName) {
            /* Capabilities is JSON text: a group that names a protected ability is skipped (a stored 0 is skipped too, the safe side). */
            $skipSql .= " AND NOT EXISTS (SELECT 1 FROM `tblUserGroups` g WHERE g.`Id` = u.`GroupId` AND g.`Capabilities` IS NOT NULL AND g.`Capabilities` LIKE '%\"" . $mysql->real_escape_string($capName) . "\"%')";
        }
        $r = $mysql->query('SELECT COUNT(*) FROM `tblUsers` u WHERE u.`GroupId` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `tblUserGroupMemberships` m WHERE m.`UserId` = u.`Id` AND m.`GroupId` = u.`GroupId`)');
        $wouldCopy = (int)$r->fetch_row()[0];
        $mysql->query('INSERT IGNORE INTO `tblUserGroupMemberships` (`UserId`, `GroupId`, `AddedAt`, `AddedBy`, `EndsAt`)
                       SELECT u.`Id`, u.`GroupId`, UTC_TIMESTAMP(), NULL, NULL FROM `tblUsers` u WHERE u.`GroupId` IS NOT NULL' . $skipSql);
        $copied = (int)$mysql->affected_rows;
        _migUGM_out('  [OK]   Copied ' . $copied . ' existing single-group membership(s).');
        if ($wouldCopy > $copied) {
            _migUGM_out('  [NOTE] ' . ($wouldCopy - $copied) . ' old single-group choice(s) point at a group that gives the screenshot exception, so they were NOT copied. A global admin must add those people on the User Groups page if they should be there.');
        }
    }

    /* ---- 4. the three starting groups, once ---- */
    if ($seeded) {
        _migUGM_out('  [SKIP] Starting groups were already created once (they are not re-created if an admin deleted one).');
    } else {
        $abil = '{"CanCaptureProtected": 1}';
        $starting = [
            // key, name, description, sites, Access flags (alpha, beta, rc, rtw)
            ['mwbm-team',      'MWBM Team',     'The MWBM Partners team. May take screenshots of protected content on all three sites.', 'alpha,beta,production', [1, 1, 1, 1]],
            ['developers',     'Developers',    'Full access to all release channels including Alpha builds',                              'alpha,beta,production', [1, 1, 1, 1]],
            ['mwbm-insiders',  'MWBM Insiders', 'Private testers. May take screenshots of protected content on alpha and beta.',         'alpha,beta',            [1, 1, 1, 1]],
        ];
        foreach ($starting as [$key, $name, $desc, $sites, $acc]) {
            /* Which row is this group? An existing row with the key, else one with the same name. */
            $s = $mysql->prepare('SELECT `Id`, `GroupKey`, `Capabilities` FROM `tblUserGroups` WHERE `GroupKey` = ? OR `Name` = ? ORDER BY (`GroupKey` = ?) DESC LIMIT 1');
            $s->bind_param('sss', $key, $name, $key);
            $s->execute();
            $g = $s->get_result()->fetch_assoc();
            $s->close();

            if (!$g) {
                $s = $mysql->prepare('INSERT INTO `tblUserGroups` (`Name`, `Description`, `AccessAlpha`, `AccessBeta`, `AccessRc`, `AccessRtw`, `GroupKey`, `Capabilities`, `CapSites`)
                                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $s->bind_param('ssiiiisss', $name, $desc, $acc[0], $acc[1], $acc[2], $acc[3], $key, $abil, $sites);
                $s->execute();
                $s->close();
                _migUGM_out("  [OK]   Created group '{$name}' (no members).");
                continue;
            }

            $gid = (int)$g['Id'];
            if ($g['GroupKey'] === null) {
                $s = $mysql->prepare('UPDATE `tblUserGroups` SET `GroupKey` = ? WHERE `Id` = ? AND `GroupKey` IS NULL');
                $s->bind_param('si', $key, $gid);
                $s->execute();
                $s->close();
            }
            if ($g['Capabilities'] === null) {
                $s = $mysql->prepare('SELECT COUNT(*) FROM `tblUserGroupMemberships` WHERE `GroupId` = ?');
                $s->bind_param('i', $gid);
                $s->execute();
                $members = (int)($s->get_result()->fetch_row()[0] ?? 0);
                $s->close();
                if ($members === 0) {
                    $s = $mysql->prepare('UPDATE `tblUserGroups` SET `Capabilities` = ?, `CapSites` = ? WHERE `Id` = ? AND `Capabilities` IS NULL');
                    $s->bind_param('ssi', $abil, $sites, $gid);
                    $s->execute();
                    $s->close();
                    _migUGM_out("  [OK]   Group '{$name}' already existed with no members: ability added.");
                } else {
                    _migUGM_out("  [NOTE] Group '{$name}' already has {$members} member(s), so NO ability was added to it. A global admin must review the members and then tick the ability on the User Groups page.");
                }
            } else {
                _migUGM_out("  [SKIP] Group '{$name}' already has abilities set; left alone.");
            }
        }
        $mysql->query("INSERT INTO `tblAppSettings` (`SettingKey`, `SettingValue`, `Description`)
                       VALUES ('user_groups_multi_seeded', '1', 'The three starting user groups (MWBM Team, Developers, MWBM Insiders) were created once (#2419)')
                       ON DUPLICATE KEY UPDATE `SettingValue` = '1'");
    }

    _migUGM_out('');
    _migUGM_out('=== Done. People can now be in several groups. Old single-group choices were copied once (never into a group that gives the screenshot exception), and this card added nobody to the three starting groups. ===');
} catch (\mysqli_sql_exception $e) {
    _migUGM_out('ERROR: migration failed: ' . $e->getMessage());
    _migUGM_out('Run the card again to carry on: every step checks before it changes anything.');
    return;
}
