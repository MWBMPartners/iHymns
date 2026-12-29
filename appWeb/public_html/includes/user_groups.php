<?php

declare(strict_types=1);

/**
 * iHymns - user groups: several groups per person, group abilities, one membership core (#2419 phase 2a, D-131)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a person can be in several groups ("Developers", "MWBM Insiders", a choir ...). A group can carry
 * abilities, today one: "may take screenshots of protected content". Anything that needs to know "is this person
 * in that group?" or "does this person get that ability?" asks THIS file. Nothing else reads the group tables.
 *
 * Detailed:
 *  - The ability list is ONE PHP constant, GROUP_CAPS (the same idea as TIER_CAPS, rule #28/#20). A new ability is
 *    one line there, never a new column. The values live in the JSON column tblUserGroups.Capabilities.
 *  - A PROTECTED ability (an exception to a protection, such as screenshots) can only be given, or a member added to
 *    a group that carries it, by someone holding the `manage_capture_exceptions` permission (global admins). Ordinary
 *    admins may manage groups (`manage_user_groups`) but could otherwise grant the exception by adding a member
 *    (D-131). The page and the API both call userGroupMembershipChangeAllowed() / userGroupCapsChangeAllowed(), so
 *    there is one rule and no second copy (rules #22, #48).
 *  - The answer to "does this person get the ability?" FAILS CLOSED: a missing table, an unreadable value or any
 *    error means "no". This is the opposite of content locking on purpose: it is an exception to a protection.
 *  - Memberships end by themselves at EndsAt, and end at once when the person is removed (the row is deleted), so a
 *    permission never outlives the group that gives it.
 *  - tblUsers.GroupId is kept as a mirror of the person's first live group so older code that still reads it keeps
 *    working while the three sites update at different times (they share one database). Nothing is removed.
 *  - Before the migration has been applied (userGroupsReady() false) the old single-group behaviour is used and no
 *    ability is ever granted.
 *
 * This file does NOT build the screenshot feature (#2418) or the Access page (phase 3).
 *
 * @see appWeb/.sql/migrate-user-groups-multi.php
 * @see docs/decisions/131-groups-testers-developers-and-screenshot-permission-rules.md
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'entitlements.php';

/** The three sites, by the name the rest of the code uses (ihymns_environment()). */
const USER_GROUP_SITES = ['alpha', 'beta', 'production'];

/**
 * THE one list of group abilities. Key = the name stored in tblUserGroups.Capabilities.
 * `protected` = an exception to a protection: giving it, or adding a member to a group that carries it, needs the
 * `manage_capture_exceptions` permission.
 */
const GROUP_CAPS = [
    'CanCaptureProtected' => [
        'label'     => 'May take screenshots of copyrighted lyrics and sheet music',
        'protected' => true,
    ],
];

/** Forget what userGroupsReady() learned (tests change the database underneath it). */
function userGroupsResetCache(): void
{
    userGroupsReady(null, true);
}

/** Is the multi-group storage in place (table, all three columns, the key index)? Cached for the request. */
function userGroupsReady(?\mysqli $db, bool $reset = false): bool
{
    static $ready = null;
    if ($reset) {
        $ready = null;
        return false;
    }
    if ($ready !== null) {
        return $ready;
    }
    if ($db === null) {
        return false;
    }
    try {
        $r = $db->query(
            "SELECT
               (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUserGroupMemberships') AS t,
               (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUserGroups'
                   AND COLUMN_NAME IN ('GroupKey','Capabilities','CapSites')) AS c"
        );
        $row = $r->fetch_assoc();
        $ready = ((int)($row['t'] ?? 0) === 1 && (int)($row['c'] ?? 0) === 3);
    } catch (\Throwable $e) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_check_failure.php';
        accessCheckFailed($e);   /* D-178 */
        $ready = false;
    }
    return $ready;
}

/** SQL fragment: a membership alias that has not ended. */
function userGroupsLiveSql(string $alias = 'm'): string
{
    return "({$alias}.`EndsAt` IS NULL OR {$alias}.`EndsAt` > UTC_TIMESTAMP())";
}

/**
 * Parse stored abilities into a clean name => bool map. Unknown names are dropped; anything unreadable gives [].
 *
 * @return array<string,bool>
 */
function userGroupCapsParse($raw): array
{
    if (is_array($raw)) {
        $data = $raw;
    } else {
        $data = json_decode((string)$raw, true);
    }
    if (!is_array($data)) {
        return [];
    }
    $out = [];
    foreach (GROUP_CAPS as $name => $_def) {
        if (array_key_exists($name, $data) && ($data[$name] === 1 || $data[$name] === true || $data[$name] === '1')) {
            $out[$name] = true;
        }
    }
    return $out;
}

/** Parse the CapSites text into a list of known sites. NULL / empty = all three. */
function userGroupSitesParse(?string $raw): array
{
    $raw = trim((string)$raw);
    if ($raw === '') {
        return USER_GROUP_SITES;
    }
    $out = [];
    foreach (explode(',', $raw) as $s) {
        $s = trim($s);
        if (in_array($s, USER_GROUP_SITES, true)) {
            $out[$s] = $s;
        }
    }
    return array_values($out);
}

/**
 * The groups a person is in right now (memberships that have not ended), oldest first.
 *
 * @return list<array{id:int,key:?string,name:string,addedAt:?string,endsAt:?string}>
 */
function userGroupsOf(\mysqli $db, int $userId): array
{
    try {
        if (userGroupsReady($db)) {
            $st = $db->prepare(
                'SELECT g.`Id`, g.`GroupKey`, g.`Name`, m.`AddedAt`, m.`EndsAt`
                   FROM `tblUserGroupMemberships` m
                   JOIN `tblUserGroups` g ON g.`Id` = m.`GroupId`
                  WHERE m.`UserId` = ? AND ' . userGroupsLiveSql('m') . '
                  ORDER BY m.`AddedAt` ASC, g.`Id` ASC'
            );
        } else {
            /* Not migrated yet: the one old group. */
            $st = $db->prepare(
                'SELECT g.`Id`, NULL AS `GroupKey`, g.`Name`, NULL AS `AddedAt`, NULL AS `EndsAt`
                   FROM `tblUsers` u JOIN `tblUserGroups` g ON g.`Id` = u.`GroupId`
                  WHERE u.`Id` = ?'
            );
        }
        $st->bind_param('i', $userId);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
    } catch (\Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id'      => (int)$r['Id'],
            'key'     => $r['GroupKey'] !== null ? (string)$r['GroupKey'] : null,
            'name'    => (string)$r['Name'],
            'addedAt' => $r['AddedAt'] !== null ? (string)$r['AddedAt'] : null,
            'endsAt'  => $r['EndsAt'] !== null ? (string)$r['EndsAt'] : null,
        ];
    }
    return $out;
}

/** Is the person in this group now? $group is the fixed key (string) or the numeric id (int). Error = false. */
function userInGroup(\mysqli $db, int $userId, string|int $group): bool
{
    foreach (userGroupsOf($db, $userId) as $g) {
        if (is_int($group) ? $g['id'] === $group : ($g['key'] !== null && $g['key'] === $group)) {
            return true;
        }
    }
    return false;
}

/**
 * Does a group the person is in give them this ability (optionally: on this site)? FAILS CLOSED.
 * This looks at GROUPS only. Whether a global admin counts automatically is the caller's rule (D-131 gives it to
 * global admins for screenshots), so it is not hidden in here.
 *
 * @param string|null $site alpha | beta | production, or null = on any site
 */
function userHasGroupCapability(\mysqli $db, int $userId, string $cap, ?string $site = null): bool
{
    if (!isset(GROUP_CAPS[$cap]) || ($site !== null && !in_array($site, USER_GROUP_SITES, true))) {
        return false;
    }
    try {
        if (!userGroupsReady($db)) {
            return false;
        }
        $st = $db->prepare(
            'SELECT g.`Capabilities`, g.`CapSites`
               FROM `tblUserGroupMemberships` m
               JOIN `tblUserGroups` g ON g.`Id` = m.`GroupId`
              WHERE m.`UserId` = ? AND ' . userGroupsLiveSql('m') . ' AND g.`Capabilities` IS NOT NULL'
        );
        $st->bind_param('i', $userId);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        foreach ($rows as $r) {
            $caps = userGroupCapsParse($r['Capabilities']);
            if (empty($caps[$cap])) {
                continue;
            }
            if ($site === null || in_array($site, userGroupSitesParse($r['CapSites'] !== null ? (string)$r['CapSites'] : null), true)) {
                return true;
            }
        }
    } catch (\Throwable $e) {
        return false;
    }
    return false;
}

/**
 * Every live membership that gives a person this ability on this site, with its end date (#2418). The screenshot
 * core needs the END DATES, which userHasGroupCapability() does not give. Same rules as that function: memberships
 * that have ended are not listed, the group must carry the ability and cover the site, and any error or a missing
 * table gives an empty list (FAILS CLOSED). Only THIS file reads the membership table.
 *
 * @return list<array{name:string,endsAt:?string}> endsAt = UTC "Y-m-d H:i:s", or null for no end date
 */
function userGroupCapabilityGrants(\mysqli $db, int $userId, string $cap, string $site): array
{
    if (!isset(GROUP_CAPS[$cap]) || !in_array($site, USER_GROUP_SITES, true)) {
        return [];
    }
    try {
        if (!userGroupsReady($db)) {
            return [];
        }
        $st = $db->prepare(
            'SELECT g.`Name`, g.`Capabilities`, g.`CapSites`, m.`EndsAt`
               FROM `tblUserGroupMemberships` m
               JOIN `tblUserGroups` g ON g.`Id` = m.`GroupId`
              WHERE m.`UserId` = ? AND ' . userGroupsLiveSql('m') . ' AND g.`Capabilities` IS NOT NULL'
        );
        $st->bind_param('i', $userId);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        $out = [];
        foreach ($rows as $r) {
            $caps = userGroupCapsParse($r['Capabilities']);
            if (empty($caps[$cap])) { continue; }
            if (!in_array($site, userGroupSitesParse($r['CapSites'] !== null ? (string)$r['CapSites'] : null), true)) { continue; }
            $out[] = ['name' => (string)$r['Name'], 'endsAt' => $r['EndsAt'] !== null ? (string)$r['EndsAt'] : null];
        }
        return $out;
    } catch (\Throwable $e) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_check_failure.php';
        accessCheckFailed($e);   /* D-178 */
        return [];
    }
}

/**
 * Everyone who holds an ability through a group right now (active accounts, memberships that have not ended, groups that
 * carry the ability), with the group, its sites and since when (#2418 review: the exceptions page lists them). Read-only.
 * Only THIS file reads the membership table. Returns null when it cannot be read (the caller says so; it is NOT "nobody").
 *
 * @return list<array{userId:int,username:string,displayName:string,groupName:string,sites:list<string>,addedAt:string,endsAt:?string}>|null
 */
function userGroupCapabilityHolders(\mysqli $db, string $cap): ?array
{
    if (!isset(GROUP_CAPS[$cap])) {
        return [];
    }
    try {
        if (!userGroupsReady($db)) {
            return [];
        }
        $st = $db->prepare(
            'SELECT u.`Id` AS UserId, u.`Username`, u.`DisplayName`, g.`Name`, g.`Capabilities`, g.`CapSites`, m.`AddedAt`, m.`EndsAt`
               FROM `tblUserGroupMemberships` m
               JOIN `tblUserGroups` g ON g.`Id` = m.`GroupId`
               JOIN `tblUsers` u ON u.`Id` = m.`UserId`
              WHERE ' . userGroupsLiveSql('m') . ' AND g.`Capabilities` IS NOT NULL AND u.`IsActive` = 1
              ORDER BY u.`Username` ASC, g.`Name` ASC'
        );
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        $out = [];
        foreach ($rows as $r) {
            $caps = userGroupCapsParse($r['Capabilities']);
            if (empty($caps[$cap])) { continue; }
            $out[] = [
                'userId' => (int)$r['UserId'], 'username' => (string)$r['Username'], 'displayName' => (string)$r['DisplayName'],
                'groupName' => (string)$r['Name'],
                'sites' => userGroupSitesParse($r['CapSites'] !== null ? (string)$r['CapSites'] : null),
                'addedAt' => (string)$r['AddedAt'], 'endsAt' => $r['EndsAt'] !== null ? (string)$r['EndsAt'] : null,
            ];
        }
        return $out;
    } catch (\Throwable $e) {
        return null;
    }
}

/**
 * Is the person in a group that has this site ticked (Alpha / Beta)? Used by the invite-only gate (#2419, D-133).
 * Looks at memberships that have not ended. Before the several-groups migration it falls back to the person's one
 * old group. FAILS CLOSED: any error means "no".
 *
 * @param string $site alpha | beta (the only sites that can be invite-only)
 */
function userGroupAllowsSite(\mysqli $db, int $userId, string $site): bool
{
    /* The column name comes from this fixed map, never from the caller. */
    $col = ['alpha' => 'AccessAlpha', 'beta' => 'AccessBeta'][$site] ?? null;
    if ($col === null || $userId <= 0) {
        return false;
    }
    try {
        if (userGroupsReady($db)) {
            $sql = 'SELECT 1 FROM `tblUserGroupMemberships` m JOIN `tblUserGroups` g ON g.`Id` = m.`GroupId`
                     WHERE m.`UserId` = ? AND ' . userGroupsLiveSql('m') . " AND g.`{$col}` = 1 LIMIT 1";
        } else {
            $sql = "SELECT 1 FROM `tblUsers` u JOIN `tblUserGroups` g ON g.`Id` = u.`GroupId`
                     WHERE u.`Id` = ? AND g.`{$col}` = 1 LIMIT 1";
        }
        $st = $db->prepare($sql);
        $st->bind_param('i', $userId);
        $st->execute();
        $found = $st->get_result()->fetch_row() !== null;
        $st->close();
        return $found;
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * Do the groups the person is in allow a yes/no group setting? D-131: a person gets everything ANY of their groups
 * allows, so a setting is "on" when at least one of their live groups has it on. Returns null when the person is in
 * no group (nothing to say) or the setting is unknown / unreadable (the caller decides its own safe default).
 *
 * @param string $flag a column of tblUserGroups from the fixed list below, never from a caller's text
 */
function userGroupsAnyAllow(\mysqli $db, int $userId, string $flag): ?bool
{
    if (!in_array($flag, ['AllowCardReorder'], true) || $userId <= 0) {
        return null;
    }
    try {
        $ids = array_column(userGroupsOf($db, $userId), 'id');
        if (!$ids) {
            return null;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT COUNT(*) FROM `tblUserGroups` WHERE `Id` IN ({$ph}) AND `{$flag}` = 1");
        $st->bind_param(str_repeat('i', count($ids)), ...$ids);
        $st->execute();
        $n = (int)($st->get_result()->fetch_row()[0] ?? 0);
        $st->close();
        return $n > 0;
    } catch (\Throwable $e) {
        return null;
    }
}

/**
 * The access settings of every group the person is in (Alpha / Beta / RC / RTW flags), for the user_access API.
 * Memberships that have ended are left out; before the several-groups migration it is the one old group. Error = [].
 *
 * @return list<array<string,mixed>> rows with id, name, accessAlpha, accessBeta, accessRc, accessRtw
 */
function userGroupAccessRowsOf(\mysqli $db, int $userId): array
{
    try {
        $ids = array_column(userGroupsOf($db, $userId), 'id');
        if (!$ids) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare(
            "SELECT g.`Id` AS id, g.`Name` AS name, g.`AccessAlpha` AS accessAlpha, g.`AccessBeta` AS accessBeta,
                    g.`AccessRc` AS accessRc, g.`AccessRtw` AS accessRtw
               FROM `tblUserGroups` g WHERE g.`Id` IN ({$ph}) ORDER BY g.`Name` ASC"
        );
        $st->bind_param(str_repeat('i', count($ids)), ...$ids);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        return $rows;
    } catch (\Throwable $e) {
        return [];
    }
}

/**
 * Every person's group names, as "A, B" (live memberships only), for the admin user list.
 * Before the several-groups migration it is the one old group. Error = [].
 *
 * @return array<int,string> user id => names
 */
function userGroupNamesByUser(\mysqli $db): array
{
    try {
        if (userGroupsReady($db)) {
            $res = $db->query(
                'SELECT m.`UserId`, g.`Name` FROM `tblUserGroupMemberships` m JOIN `tblUserGroups` g ON g.`Id` = m.`GroupId`
                  WHERE ' . userGroupsLiveSql('m') . ' ORDER BY m.`AddedAt` ASC, g.`Id` ASC'
            );
        } else {
            $res = $db->query('SELECT u.`Id` AS `UserId`, g.`Name` FROM `tblUsers` u JOIN `tblUserGroups` g ON g.`Id` = u.`GroupId`');
        }
        $out = [];
        foreach ($res->fetch_all(MYSQLI_ASSOC) as $r) {
            $out[(int)$r['UserId']] = isset($out[(int)$r['UserId']]) ? $out[(int)$r['UserId']] . ', ' . $r['Name'] : (string)$r['Name'];
        }
        return $out;
    } catch (\Throwable $e) {
        return [];
    }
}

/**
 * The abilities one group carries (name => true). Not set up yet = none (no ability can exist). An ERROR gives
 * null, never "none": the is-this-allowed functions below treat null as a refusal (fail closed, review item 3),
 * so a database hiccup can never read as "this group carries nothing, go ahead".
 */
function userGroupCapsOf(\mysqli $db, int $groupId): ?array
{
    try {
        if (!userGroupsReady($db)) {
            return [];
        }
        $st = $db->prepare('SELECT `Capabilities` FROM `tblUserGroups` WHERE `Id` = ?');
        $st->bind_param('i', $groupId);
        $st->execute();
        $row = $st->get_result()->fetch_row();
        $st->close();
        return $row ? userGroupCapsParse($row[0]) : [];
    } catch (\Throwable $e) {
        return null;
    }
}

/** True if the abilities include one marked protected in GROUP_CAPS. */
function userGroupCapsIncludeProtected(array $caps): bool
{
    foreach ($caps as $name => $on) {
        if ($on && !empty(GROUP_CAPS[$name]['protected'])) {
            return true;
        }
    }
    return false;
}

/**
 * May this actor add a member to (or lengthen a membership in) this group? One rule for the page and the API.
 * A group that carries a protected ability needs `manage_capture_exceptions`. A group that cannot be read at all
 * is refused (fail closed). Removing a member is never refused here: it only takes an ability away.
 *
 * @return array{ok:bool,status:int,error:string}
 */
function userGroupMembershipChangeAllowed(\mysqli $db, ?string $actorRole, int $groupId): array
{
    return userGroupProtectedChangeAllowed($db, $actorRole, $groupId, 'add people to it');
}

/**
 * May this actor rename or delete this group, or change its access ticks? Same rule as adding a member (plan 4.3,
 * D-131): a group that carries the screenshot exception needs `manage_capture_exceptions`, because deleting or
 * renaming it quietly changes who has the exception. One rule for the page and the API.
 *
 * @return array{ok:bool,status:int,error:string}
 */
function userGroupRenameOrDeleteAllowed(\mysqli $db, ?string $actorRole, int $groupId): array
{
    return userGroupProtectedChangeAllowed($db, $actorRole, $groupId, 'rename it, change it or delete it');
}

/**
 * The ONE check behind both: a group that carries a protected ability may only be changed by someone with
 * `manage_capture_exceptions`. A group that cannot be read is refused (fail closed).
 *
 * @return array{ok:bool,status:int,error:string}
 */
function userGroupProtectedChangeAllowed(\mysqli $db, ?string $actorRole, int $groupId, string $what): array
{
    try {
        $st = $db->prepare('SELECT `Id` FROM `tblUserGroups` WHERE `Id` = ?');
        $st->bind_param('i', $groupId);
        $st->execute();
        $exists = $st->get_result()->fetch_row() !== null;
        $st->close();
    } catch (\Throwable $e) {
        return ['ok' => false, 'status' => 500, 'error' => 'Could not check the group.'];
    }
    if (!$exists) {
        return ['ok' => false, 'status' => 404, 'error' => 'Group not found.'];
    }
    $groupCaps = userGroupCapsOf($db, $groupId);
    if ($groupCaps === null) {
        return ['ok' => false, 'status' => 500, 'error' => 'Could not check what this group allows, so nothing was changed.'];
    }
    if (userGroupCapsIncludeProtected($groupCaps) && !userHasEntitlement('manage_capture_exceptions', $actorRole)) {
        return ['ok' => false, 'status' => 403,
                'error' => 'This group gives the screenshot exception, so only a global admin can ' . $what . '.'];
    }
    return ['ok' => true, 'status' => 200, 'error' => ''];
}

/**
 * May this actor set these abilities on this group? Needs `manage_capture_exceptions` when the group carries a
 * protected ability now OR would after the change (so an ordinary admin cannot give it, take it, or re-aim it).
 *
 * @param array<string,mixed> $newCaps name => on
 * @return array{ok:bool,status:int,error:string}
 */
function userGroupCapsChangeAllowed(\mysqli $db, ?string $actorRole, int $groupId, array $newCaps): array
{
    $now = userGroupCapsOf($db, $groupId);
    if ($now === null) {
        return ['ok' => false, 'status' => 500, 'error' => 'Could not check what this group allows, so nothing was changed.'];
    }
    $touchesProtected = userGroupCapsIncludeProtected($now) || userGroupCapsIncludeProtected(userGroupCapsParse($newCaps));
    if ($touchesProtected && !userHasEntitlement('manage_capture_exceptions', $actorRole)) {
        return ['ok' => false, 'status' => 403, 'error' => 'Only a global admin can change who gets the screenshot exception.'];
    }
    return ['ok' => true, 'status' => 200, 'error' => ''];
}

/**
 * Save a group's abilities and sites. The caller has already checked the actor (userGroupCapsChangeAllowed).
 *
 * @param array<string,mixed> $caps  name => on (unknown names are ignored)
 * @param list<string>        $sites sites the abilities apply on; all three = every site (stored NULL). When an ability
 *                                   is being set, at least one KNOWN site must be given: none, or only unknown names,
 *                                   is refused (400) instead of quietly meaning "every site" (review item 4).
 * @return array{ok:bool,status:int,error:string}
 */
function userGroupSetCapabilities(\mysqli $db, int $groupId, array $caps, array $sites): array
{
    if (!userGroupsReady($db)) {
        return ['ok' => false, 'status' => 409, 'error' => 'Several groups per person is not set up yet (run the card on Database setup).'];
    }
    $clean = userGroupCapsParse($caps);
    $json = $clean ? json_encode(array_fill_keys(array_keys($clean), 1)) : null;
    $siteList = [];
    foreach ($sites as $s) {
        if (in_array($s, USER_GROUP_SITES, true)) {
            $siteList[$s] = $s;
        }
    }
    if ($clean && !$siteList) {
        return ['ok' => false, 'status' => 400, 'error' => 'Tick at least one site (alpha, beta or live) for this ability.'];
    }
    $siteText = (!$siteList || count($siteList) === count(USER_GROUP_SITES)) ? null : implode(',', array_values($siteList));
    try {
        $st = $db->prepare('UPDATE `tblUserGroups` SET `Capabilities` = ?, `CapSites` = ? WHERE `Id` = ?');
        $st->bind_param('ssi', $json, $siteText, $groupId);
        $st->execute();
        $st->close();
    } catch (\Throwable $e) {
        return ['ok' => false, 'status' => 500, 'error' => 'Could not save the group abilities.'];
    }
    return ['ok' => true, 'status' => 200, 'error' => ''];
}

/** How many people are in a group (any membership row, ended or not, plus the old single column). */
function userGroupMemberCount(\mysqli $db, int $groupId): int
{
    try {
        if (userGroupsReady($db)) {
            $st = $db->prepare('SELECT COUNT(*) FROM `tblUserGroupMemberships` WHERE `GroupId` = ?');
        } else {
            $st = $db->prepare('SELECT COUNT(*) FROM `tblUsers` WHERE `GroupId` = ?');
        }
        $st->bind_param('i', $groupId);
        $st->execute();
        $n = (int)($st->get_result()->fetch_row()[0] ?? 0);
        $st->close();
        return $n;
    } catch (\Throwable $e) {
        return 0;
    }
}

/** Keep tblUsers.GroupId equal to the person's first live group (or NULL). Never throws. */
function userGroupsMirror(\mysqli $db, int $userId): void
{
    try {
        $first = userGroupsOf($db, $userId)[0]['id'] ?? null;
        $st = $db->prepare('UPDATE `tblUsers` SET `GroupId` = ?, `UpdatedAt` = CURRENT_TIMESTAMP WHERE `Id` = ?');
        $st->bind_param('ii', $first, $userId);
        $st->execute();
        $st->close();
    } catch (\Throwable $e) {
        error_log('[user_groups] mirror failed: ' . $e->getMessage());
    }
}

/**
 * Turn an optional end date into a UTC DATETIME text, or null = no end. Accepts YYYY-MM-DD (end of that day)
 * or YYYY-MM-DD HH:MM[:SS]. Returns false when it is not a real date or is not in the future.
 *
 * @return string|null|false
 */
function userGroupEndsAtParse(?string $raw): string|null|false
{
    $raw = trim((string)$raw);
    if ($raw === '') {
        return null;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
        $raw .= ' 23:59:59';
    }
    $d = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', strlen($raw) === 16 ? $raw . ':00' : $raw, new \DateTimeZone('UTC'));
    $problems = \DateTimeImmutable::getLastErrors();
    if ($d === false || ($problems !== false && ($problems['warning_count'] > 0 || $problems['error_count'] > 0))) {
        return false;   // not a real date (a 30th of February rolls over with a warning)
    }
    if ($d <= new \DateTimeImmutable('now', new \DateTimeZone('UTC'))) {
        return false;
    }
    return $d->format('Y-m-d H:i:s');
}

/**
 * Put a person in a group (or change the end date of an existing membership). Checks nothing about WHO is
 * asking: the caller must have passed userGroupMembershipChangeAllowed() first.
 *
 * @return array{ok:bool,status:int,error:string}
 */
function userGroupAddMember(\mysqli $db, int $groupId, int $userId, ?string $endsAtRaw = null, ?int $addedBy = null): array
{
    $endsAt = userGroupEndsAtParse($endsAtRaw);
    if ($endsAt === false) {
        return ['ok' => false, 'status' => 400, 'error' => 'The end date must be a real date in the future (YYYY-MM-DD).'];
    }
    try {
        $st = $db->prepare('SELECT 1 FROM `tblUserGroups` WHERE `Id` = ?');
        $st->bind_param('i', $groupId);
        $st->execute();
        $hasGroup = $st->get_result()->fetch_row() !== null;
        $st->close();
        if (!$hasGroup) {
            return ['ok' => false, 'status' => 404, 'error' => 'Group not found.'];
        }
        $st = $db->prepare('SELECT 1 FROM `tblUsers` WHERE `Id` = ?');
        $st->bind_param('i', $userId);
        $st->execute();
        $hasUser = $st->get_result()->fetch_row() !== null;
        $st->close();
        if (!$hasUser) {
            return ['ok' => false, 'status' => 404, 'error' => 'User not found.'];
        }

        if (!userGroupsReady($db)) {
            if ($endsAt !== null) {
                return ['ok' => false, 'status' => 409, 'error' => 'End dates need the "Several groups per person" card on Database setup first.'];
            }
            /* Old behaviour: one group, replaced. */
            $st = $db->prepare('UPDATE `tblUsers` SET `GroupId` = ?, `UpdatedAt` = CURRENT_TIMESTAMP WHERE `Id` = ?');
            $st->bind_param('ii', $groupId, $userId);
            $st->execute();
            $st->close();
            return ['ok' => true, 'status' => 200, 'error' => ''];
        }

        $st = $db->prepare(
            'INSERT INTO `tblUserGroupMemberships` (`UserId`, `GroupId`, `AddedAt`, `AddedBy`, `EndsAt`)
             VALUES (?, ?, UTC_TIMESTAMP(), ?, ?)
             ON DUPLICATE KEY UPDATE `EndsAt` = VALUES(`EndsAt`), `AddedBy` = VALUES(`AddedBy`)'
        );
        $st->bind_param('iiis', $userId, $groupId, $addedBy, $endsAt);
        $st->execute();
        $st->close();
    } catch (\Throwable $e) {
        error_log('[user_groups] add failed: ' . $e->getMessage());
        return ['ok' => false, 'status' => 500, 'error' => 'Could not add the member to the group.'];
    }
    userGroupsMirror($db, $userId);
    return ['ok' => true, 'status' => 200, 'error' => ''];
}

/**
 * Take a person out of one group, or out of every group when $groupId is null. Ends the permission at once.
 *
 * @return array{ok:bool,status:int,error:string,removed:int}
 */
function userGroupRemoveMember(\mysqli $db, int $userId, ?int $groupId = null): array
{
    try {
        $st = $db->prepare('SELECT 1 FROM `tblUsers` WHERE `Id` = ?');
        $st->bind_param('i', $userId);
        $st->execute();
        $hasUser = $st->get_result()->fetch_row() !== null;
        $st->close();
        if (!$hasUser) {
            return ['ok' => false, 'status' => 404, 'error' => 'User not found.', 'removed' => 0];
        }
        if (!userGroupsReady($db)) {
            $st = $db->prepare('UPDATE `tblUsers` SET `GroupId` = NULL, `UpdatedAt` = CURRENT_TIMESTAMP WHERE `Id` = ? AND (? IS NULL OR `GroupId` = ?)');
            $st->bind_param('iii', $userId, $groupId, $groupId);
            $st->execute();
            $n = $st->affected_rows;
            $st->close();
            return ['ok' => true, 'status' => 200, 'error' => '', 'removed' => max(0, (int)$n)];
        }
        if ($groupId === null) {
            $st = $db->prepare('DELETE FROM `tblUserGroupMemberships` WHERE `UserId` = ?');
            $st->bind_param('i', $userId);
        } else {
            $st = $db->prepare('DELETE FROM `tblUserGroupMemberships` WHERE `UserId` = ? AND `GroupId` = ?');
            $st->bind_param('ii', $userId, $groupId);
        }
        $st->execute();
        $n = (int)$st->affected_rows;
        $st->close();
    } catch (\Throwable $e) {
        error_log('[user_groups] remove failed: ' . $e->getMessage());
        return ['ok' => false, 'status' => 500, 'error' => 'Could not remove the member from the group.', 'removed' => 0];
    }
    userGroupsMirror($db, $userId);
    return ['ok' => true, 'status' => 200, 'error' => '', 'removed' => $n];
}

/**
 * Everyone in a group with their end dates (for the group page). Includes ended memberships, marked.
 *
 * @return list<array<string,mixed>>
 */
function userGroupMembers(\mysqli $db, int $groupId): array
{
    try {
        if (userGroupsReady($db)) {
            $st = $db->prepare(
                'SELECT u.`Id`, u.`Username`, u.`DisplayName`, u.`Role`, u.`IsActive`, m.`AddedAt`, m.`EndsAt`,
                        (m.`EndsAt` IS NOT NULL AND m.`EndsAt` <= UTC_TIMESTAMP()) AS `Ended`
                   FROM `tblUserGroupMemberships` m JOIN `tblUsers` u ON u.`Id` = m.`UserId`
                  WHERE m.`GroupId` = ? ORDER BY u.`Username` ASC'
            );
        } else {
            $st = $db->prepare(
                'SELECT u.`Id`, u.`Username`, u.`DisplayName`, u.`Role`, u.`IsActive`, NULL AS `AddedAt`, NULL AS `EndsAt`, 0 AS `Ended`
                   FROM `tblUsers` u WHERE u.`GroupId` = ? ORDER BY u.`Username` ASC'
            );
        }
        $st->bind_param('i', $groupId);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        return $rows;
    } catch (\Throwable $e) {
        return [];
    }
}
