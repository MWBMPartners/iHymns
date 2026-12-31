<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns - Accounts plan database additions (#2300, phase W1)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * ONE additive, idempotent, dormant batch (rules #19 and #20) holding every
 * database object the accounts plan (docs/plans/accounts-ux-2300.md) needs, so
 * no later phase has to come back with a second ALTER:
 *
 *   tblUserSetlistVersions          earlier copies of a set list (phases W6, W7)
 *   tblAccountSecurityTokens        hashed one-use links in security emails (W4)
 *   tblUserAvatars                  one uploaded picture per person (W11)
 *   tblUserPublicProfiles           the optional public page, off by default (W12)
 *   tblUsers.DeletionRequestedAt / DeletionDueAt / DeletionReminderSentAt
 *                                   the 30-day wait before an account is erased (W10)
 *   tblSharedSetlists.ShowOnProfile             (W12)
 *   tblSongRequests.MessageToRequester / NotifyRequester / StatusChangedAt /
 *                   RequesterSeenAt / NotifiedAt        (W13)
 *   tblPasswordResetTokens.IssuedByUserId / Kind        (W3)
 *   tblOrganisationMembers.ResetHelpAllowedAt           (W3; the member says yes first)
 *
 * DORMANT: nothing reads or writes any of it yet. Every column added to an
 * existing table is optional or has a default, so older code running against
 * the shared database (three sites, one database) behaves exactly as before.
 *
 * Wordlists (Reason, Event, Kind, ChangedByKind) are VARCHAR checked in PHP,
 * never ENUM (rule #20). Times are DATETIME in UTC. Every name is backticked
 * in hand-written SQL where the code builds it; the DDL below is the same text
 * that schema.sql carries.
 *
 * @migration-adds tblUserSetlistVersions.UserId
 * @migration-adds tblAccountSecurityTokens.TokenHash
 * @migration-adds tblUserAvatars.UserId
 * @migration-adds tblUserPublicProfiles.UserId
 * @migration-adds tblUsers.DeletionRequestedAt
 * @migration-adds tblUsers.DeletionDueAt
 * @migration-adds tblUsers.DeletionReminderSentAt
 * @migration-adds tblSharedSetlists.ShowOnProfile
 * @migration-adds tblSongRequests.MessageToRequester
 * @migration-adds tblSongRequests.NotifyRequester
 * @migration-adds tblSongRequests.StatusChangedAt
 * @migration-adds tblSongRequests.RequesterSeenAt
 * @migration-adds tblSongRequests.NotifiedAt
 * @migration-adds tblPasswordResetTokens.IssuedByUserId
 * @migration-adds tblPasswordResetTokens.Kind
 * @migration-adds tblOrganisationMembers.ResetHelpAllowedAt
 *
 * SCHEMA MIRROR: the four CREATE TABLE statements, every column and the
 * indexes and links below are mirrored in appWeb/.sql/schema.sql (tables as
 * full blocks, columns inline in their table block), byte for byte including
 * COMMENT text. tests/php/test-accounts-ux-schema.php compares the two and
 * checks the registry probe names every object.
 *
 * NO SHARED INCLUDE. This is pure DDL: it requires no file under a docroot's
 * includes/ folder, so rule #41's IHYMNS_INCLUDES_DIR resolution is not needed
 * and no literal docroot path appears here.
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-accounts-ux.php
 *   Web:  /manage/setup-database -> "Accounts plan database additions" button
 *
 * @requires PHP 8.1+ with mysqli
 * @see docs/plans/accounts-ux-2300.md  W1
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

function _migAcctUx_out(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) flush(); }

function _migAcctUx_tableExists(\mysqli $db, string $t): bool
{
    $stmt = $db->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
    $stmt->bind_param('s', $t);
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $exists;
}

function _migAcctUx_columnExists(\mysqli $db, string $t, string $c): bool
{
    $stmt = $db->prepare('SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
    $stmt->bind_param('ss', $t, $c);
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $exists;
}

function _migAcctUx_indexExists(\mysqli $db, string $t, string $i): bool
{
    $stmt = $db->prepare('SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1');
    $stmt->bind_param('ss', $t, $i);
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $exists;
}

$credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (!file_exists($credFile)) { _migAcctUx_out('ERROR: MySQL credentials not found. Run install.php first.'); return; }
require_once $credFile;

_migAcctUx_out('');
_migAcctUx_out('=== iHymns - Accounts plan database additions (#2300, W1) ===');
_migAcctUx_out('');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
    $mysql->set_charset(defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4');
} catch (\mysqli_sql_exception $e) {
    _migAcctUx_out('ERROR: MySQL connection failed: ' . $e->getMessage());
    return;
}
_migAcctUx_out('Connected to MySQL: ' . DB_NAME);

/* Every object, in the order they are created. [kind, table, name, SQL].
   kind 'link' = an index plus its foreign key in ONE statement (all or nothing),
   present when the named index is present. Written ONCE here; schema.sql carries
   the same text (see the header). */
$steps = [
    ['table', 'tblUserSetlistVersions', null, <<<'SQL'
CREATE TABLE tblUserSetlistVersions (
    Id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    UserId           INT UNSIGNED    NOT NULL COMMENT 'FK tblUsers.Id - whose set list this copy belongs to',
    SetlistId        VARCHAR(100)    NOT NULL COMMENT 'The client-generated id of the set list (tblUserSetlists.SetlistId)',
    Name             VARCHAR(200)    NOT NULL COMMENT 'The set list name at the time the copy was saved',
    SongsJson        MEDIUMTEXT      NOT NULL COMMENT 'The songs of the saved copy, as in tblUserSetlists.SongsJson',
    SlotsJson        JSON            NULL DEFAULT NULL COMMENT 'The service plan of the saved copy, as in tblUserSetlists.SlotsJson. NULL = no plan',
    SetlistExpiresAt DATETIME        NULL DEFAULT NULL COMMENT 'The expiry the set list had when the copy was saved, UTC. NULL = none',
    Reason           VARCHAR(20)     NOT NULL DEFAULT 'overwritten' COMMENT 'overwritten | refused | deleted | expired - why the copy was kept. App-validated, VARCHAR not ENUM (rule #20)',
    ChangedByKind    VARCHAR(20)     NOT NULL DEFAULT 'owner' COMMENT 'owner | collaborator | share_link - what kind of writer replaced this copy. App-validated, VARCHAR not ENUM (rule #20)',
    ChangedByUserId  INT UNSIGNED    NULL DEFAULT NULL COMMENT 'FK tblUsers.Id - the account that wrote the change that replaced this copy. NULL = the owner, a share link or an erased account',
    SavedAt          DATETIME        NOT NULL COMMENT 'UTC time the copy was saved',
    KeepUntil        DATETIME        NOT NULL COMMENT 'UTC time after which the copy may be tidied away',

    INDEX idx_UserSetlist (UserId, SetlistId, SavedAt),
    INDEX idx_KeepUntil (KeepUntil),
    INDEX idx_ChangedBy (ChangedByUserId),

    CONSTRAINT fk_SetlistVersions_User
        FOREIGN KEY (UserId) REFERENCES tblUsers(Id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_SetlistVersions_ChangedBy
        FOREIGN KEY (ChangedByUserId) REFERENCES tblUsers(Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Earlier copies of a set list, kept for a limited time so a replaced or deleted list can be brought back (accounts plan, #2300). Dormant until the set-list history code uses it.'
SQL],
    ['table', 'tblAccountSecurityTokens', null, <<<'SQL'
CREATE TABLE tblAccountSecurityTokens (
    TokenHash     CHAR(64)     NOT NULL PRIMARY KEY COMMENT 'sha256 of the link token. The token itself is never stored',
    UserId        INT UNSIGNED NOT NULL COMMENT 'FK tblUsers.Id - whose account the notice was about',
    Event         VARCHAR(30)  NOT NULL COMMENT 'password_change | email_change | username_change | deletion_request - which change the notice was sent for. App-validated, VARCHAR not ENUM (rule #20)',
    PreviousEmail VARCHAR(255) NULL DEFAULT NULL COMMENT 'The address before an email change, so it can be put back. NULL for other events',
    CreatedAt     DATETIME     NOT NULL COMMENT 'UTC time the link was made',
    ExpiresAt     DATETIME     NOT NULL COMMENT 'UTC time the link stops working',
    UsedAt        DATETIME     NULL DEFAULT NULL COMMENT 'UTC time the link was used. Non-NULL = used once, never again',

    INDEX idx_User (UserId),
    INDEX idx_Expires (ExpiresAt),

    CONSTRAINT fk_SecurityTokens_User
        FOREIGN KEY (UserId) REFERENCES tblUsers(Id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Hashed one-use links sent in account security emails (accounts plan, #2300). Dormant until the security-notice code uses it.'
SQL],
    ['table', 'tblUserAvatars', null, <<<'SQL'
CREATE TABLE tblUserAvatars (
    UserId        INT UNSIGNED  NOT NULL PRIMARY KEY COMMENT 'FK tblUsers.Id - whose picture this is (one per person)',
    PublicId      VARCHAR(32)   NOT NULL COMMENT 'Random id used in the picture address, so the address never shows the account number',
    ImageData     MEDIUMBLOB    NULL DEFAULT NULL COMMENT 'The redrawn picture bytes. NULL once the picture has been removed',
    ContentType   VARCHAR(30)   NOT NULL DEFAULT 'image/jpeg' COMMENT 'Type of the stored picture (image/jpeg, image/png or image/webp). App-validated, VARCHAR not ENUM (rule #20)',
    Sha256        CHAR(64)      NOT NULL DEFAULT '' COMMENT 'sha256 of the stored bytes, used for caching',
    ByteSize      INT UNSIGNED  NOT NULL DEFAULT 0 COMMENT 'Size of the stored bytes',
    UploadedAt    DATETIME      NOT NULL COMMENT 'UTC time the picture was uploaded',
    RemovedAt     DATETIME      NULL DEFAULT NULL COMMENT 'UTC time an administrator removed the picture. NULL = in place',
    RemovedBy     INT UNSIGNED  NULL DEFAULT NULL COMMENT 'FK tblUsers.Id - the administrator who removed the picture',
    RemovedReason VARCHAR(255)  NULL DEFAULT NULL COMMENT 'The reason given for the removal',

    UNIQUE KEY uq_PublicId (PublicId),
    INDEX idx_RemovedBy (RemovedBy),

    CONSTRAINT fk_UserAvatars_User
        FOREIGN KEY (UserId) REFERENCES tblUsers(Id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_UserAvatars_RemovedBy
        FOREIGN KEY (RemovedBy) REFERENCES tblUsers(Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One uploaded picture per person (accounts plan, #2300). Dormant until the avatar code uses it.'
SQL],
    ['table', 'tblUserPublicProfiles', null, <<<'SQL'
CREATE TABLE tblUserPublicProfiles (
    UserId       INT UNSIGNED NOT NULL PRIMARY KEY COMMENT 'FK tblUsers.Id - whose public page this is (one per person)',
    Handle       VARCHAR(40)  NOT NULL COMMENT 'The chosen name in the page address. Unique, compared without regard to capitals',
    IsPublic     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = the page is switched on by its owner. Off by default',
    CreatedAt    DATETIME     NOT NULL COMMENT 'UTC time the page was set up',
    UpdatedAt    DATETIME     NOT NULL COMMENT 'UTC time the page was last changed',
    HiddenAt     DATETIME     NULL DEFAULT NULL COMMENT 'UTC time an administrator hid the page. NULL = not hidden',
    HiddenBy     INT UNSIGNED NULL DEFAULT NULL COMMENT 'FK tblUsers.Id - the administrator who hid the page',
    HiddenReason VARCHAR(255) NULL DEFAULT NULL COMMENT 'The reason given for hiding the page',

    UNIQUE KEY uq_Handle (Handle),
    INDEX idx_HiddenBy (HiddenBy),

    CONSTRAINT fk_PublicProfiles_User
        FOREIGN KEY (UserId) REFERENCES tblUsers(Id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_PublicProfiles_HiddenBy
        FOREIGN KEY (HiddenBy) REFERENCES tblUsers(Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='The optional public profile page of a person, off until they switch it on (accounts plan, #2300). Dormant until the profile page code uses it.'
SQL],
    ['column', 'tblUsers', 'DeletionRequestedAt', <<<'SQL'
ALTER TABLE tblUsers ADD COLUMN DeletionRequestedAt DATETIME NULL DEFAULT NULL COMMENT 'UTC time the person asked for the account to be deleted after the waiting period. NULL = no request'
SQL],
    ['column', 'tblUsers', 'DeletionDueAt', <<<'SQL'
ALTER TABLE tblUsers ADD COLUMN DeletionDueAt DATETIME NULL DEFAULT NULL COMMENT 'UTC time the account will be erased unless the person signs in first. NULL = no request'
SQL],
    ['column', 'tblUsers', 'DeletionReminderSentAt', <<<'SQL'
ALTER TABLE tblUsers ADD COLUMN DeletionReminderSentAt DATETIME NULL DEFAULT NULL COMMENT 'UTC time the reminder before erasure was sent. NULL = not sent'
SQL],
    ['index', 'tblUsers', 'idx_DeletionDue', <<<'SQL'
ALTER TABLE tblUsers ADD KEY idx_DeletionDue (DeletionDueAt)
SQL],
    ['column', 'tblSharedSetlists', 'ShowOnProfile', <<<'SQL'
ALTER TABLE tblSharedSetlists ADD COLUMN ShowOnProfile TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = a view link shown on its owner public profile page. Off by default'
SQL],
    ['column', 'tblSongRequests', 'MessageToRequester', <<<'SQL'
ALTER TABLE tblSongRequests ADD COLUMN MessageToRequester TEXT NULL DEFAULT NULL COMMENT 'Message from the reviewers that the requester can see. Separate from AdminNotes, which stays private'
SQL],
    ['column', 'tblSongRequests', 'NotifyRequester', <<<'SQL'
ALTER TABLE tblSongRequests ADD COLUMN NotifyRequester TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = the requester asked to be told when this request changes. Off by default'
SQL],
    ['column', 'tblSongRequests', 'StatusChangedAt', <<<'SQL'
ALTER TABLE tblSongRequests ADD COLUMN StatusChangedAt DATETIME NULL DEFAULT NULL COMMENT 'UTC time the status or the message to the requester last changed'
SQL],
    ['column', 'tblSongRequests', 'RequesterSeenAt', <<<'SQL'
ALTER TABLE tblSongRequests ADD COLUMN RequesterSeenAt DATETIME NULL DEFAULT NULL COMMENT 'UTC time the requester last opened the update. NULL = not seen'
SQL],
    ['column', 'tblSongRequests', 'NotifiedAt', <<<'SQL'
ALTER TABLE tblSongRequests ADD COLUMN NotifiedAt DATETIME NULL DEFAULT NULL COMMENT 'UTC time the requester was last emailed about a change. NULL = not emailed'
SQL],
    ['column', 'tblPasswordResetTokens', 'IssuedByUserId', <<<'SQL'
ALTER TABLE tblPasswordResetTokens ADD COLUMN IssuedByUserId INT UNSIGNED NULL DEFAULT NULL COMMENT 'FK tblUsers.Id - the administrator who issued the link. NULL = the person asked for it themselves'
SQL],
    ['column', 'tblPasswordResetTokens', 'Kind', <<<'SQL'
ALTER TABLE tblPasswordResetTokens ADD COLUMN Kind VARCHAR(20) NOT NULL DEFAULT 'email' COMMENT 'email | church_admin | site_admin - who issued the link. App-validated, VARCHAR not ENUM (rule #20)'
SQL],
    ['link', 'tblPasswordResetTokens', 'idx_IssuedBy', <<<'SQL'
ALTER TABLE tblPasswordResetTokens ADD KEY idx_IssuedBy (IssuedByUserId), ADD CONSTRAINT fk_ResetTokens_IssuedBy FOREIGN KEY (IssuedByUserId) REFERENCES tblUsers(Id) ON DELETE SET NULL ON UPDATE CASCADE
SQL],
    ['column', 'tblOrganisationMembers', 'ResetHelpAllowedAt', <<<'SQL'
ALTER TABLE tblOrganisationMembers ADD COLUMN ResetHelpAllowedAt DATETIME NULL DEFAULT NULL COMMENT 'UTC time the member said their church administrator may help them back into their account. NULL = has not said yes'
SQL],
];

try {
    foreach ($steps as [$kind, $table, $name, $sql]) {
        if (!_migAcctUx_tableExists($mysql, $table) && $kind !== 'table') {
            _migAcctUx_out("ERROR: table {$table} not found. Run the earlier migrations / install.php first.");
            return;
        }
        $label = $kind === 'table' ? $table : "{$table}.{$name}";
        $present = match ($kind) {
            'table'          => _migAcctUx_tableExists($mysql, $table),
            'column'         => _migAcctUx_columnExists($mysql, $table, (string)$name),
            'index', 'link'  => _migAcctUx_indexExists($mysql, $table, (string)$name),
        };
        if ($present) {
            _migAcctUx_out("  [SKIP] {$label} already present.");
            continue;
        }
        $mysql->query($sql);
        _migAcctUx_out("  [OK]   Added {$label}.");
    }
    _migAcctUx_out('');
    _migAcctUx_out('=== Done. The accounts plan database additions are in place (dormant). ===');
} catch (\mysqli_sql_exception $e) {
    _migAcctUx_out('ERROR: migration failed: ' . $e->getMessage());
    _migAcctUx_out('Run the card again to carry on: every object is created only if it is missing.');
    return;
}
