<?php

declare(strict_types=1);

/**
 * iHymns — sign everyone out after a database restore (#2375, D-201)
 * =================================================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: a restore brings back the sign-ins of the day the backup was taken, so
 * a device signed out since then (perhaps a lost phone) would work again. After
 * a restore every sign-in is ended, on the apps and in the admin pages.
 *
 * Two parts:
 *   1. App and website sign-ins are ended by apiTokenRevokeAllForUser(), the one
 *      function that does that job (rule #55).
 *   2. An admin page session lives in PHP, not the database, so a new mark is
 *      written to tblAppSettings; initSession() in manage/includes/auth.php ends
 *      any signed-in session that does not carry it.
 *
 * Loaded by restore.php. The folder of shared files is passed in, because the
 * public folder is named differently on each site (rule #41).
 *
 * @see appWeb/public_html/includes/api_tokens.php
 */

/**
 * @param string $includesDir the site's includes folder
 * @return int how many people had a stored sign-in of some kind
 */
function ihymnsRestoreSignEveryoneOut(\mysqli $db, string $includesDir): int
{
    if (is_file($includesDir . '/api_tokens.php')) {
        require_once $includesDir . '/api_tokens.php';
    }

    $has = static function (string $table) use ($db): bool {
        $stmt = $db->prepare('SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?');
        $stmt->bind_param('s', $table);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        return $found;
    };
    $tables = array_values(array_filter(['tblApiTokens', 'tblAccountEnrolKeys', 'tblApnsTokens'], $has));
    $people = [];
    if ($tables !== []) {
        $union = implode(' UNION ', array_map(static fn(string $t): string => "SELECT `UserId` FROM `{$t}`", $tables));
        $result = $db->query($union);
        while ($row = $result->fetch_row()) {
            if ($row[0] !== null) {
                $people[] = (int)$row[0];
            }
        }
        $result->free();
    }

    if (function_exists('apiTokenRevokeAllForUser')) {
        foreach ($people as $userId) {
            apiTokenRevokeAllForUser($db, $userId, null, 'database_restore');
        }
    } else {
        /* A site that does not have that function yet: it has no automatic
           sign-in keys either, so removing the stored sign-ins is all of it. */
        foreach (array_intersect($tables, ['tblApiTokens', 'tblApnsTokens']) as $table) {
            $db->query("DELETE FROM `{$table}`");
        }
    }

    $key = 'signed_out_by_restore';
    $mark = bin2hex(random_bytes(8));
    $stmt = $db->prepare('INSERT INTO `tblAppSettings` (`SettingKey`, `SettingValue`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `SettingValue` = VALUES(`SettingValue`)');
    $stmt->bind_param('ss', $key, $mark);
    $stmt->execute();
    $stmt->close();

    return count($people);
}
