<?php

declare(strict_types=1);

/**
 * iHymns — password reset links: the one place they are made, checked and used
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE (accounts plan phase W3, issue #2300; decision D-042)
 * Helps a person who has no email address get back into their account.
 *   - A church administrator may make a one-use link for a member of THEIR church, but only
 *     when that member said yes, while signed in, to being helped by that church.
 *   - A site administrator (with the edit_users entitlement) may make one for a person with no email.
 *   - Everyone else is refused.
 *
 * ONE CORE (rule #22). Every reset link, whatever its kind, is made by passwordResetMint() and used
 * through resetPassword() (manage/includes/auth.php). The API actions in api.php only gather the
 * request, ask this file, and report the answer.
 *
 * WHAT IT GUARANTEES
 *   - A link can be used once: it is claimed with one UPDATE that must change exactly one row, in the
 *     same transaction as the new password.
 *   - Making a new link replaces the old one under a row lock, so two quick requests leave one link.
 *   - Every fact about who may help whom is re-read from the database inside the lock, on every call,
 *     and again when the link is used.
 *   - The decision is a pure function (resetHelpDecide / resetHelpRedeemDecide): no database, so a
 *     truth table can prove every condition. A missing or unknown fact means "refuse".
 *   - Links made by an administrator are shown with the secret after "#", which browsers never send
 *     to a server, so it cannot reach access logs. They are built from appCanonicalHost().
 *   - Nothing here ever writes a link, a token or a token hash into a log or a notice.
 *   - Limits are read strictly: if the counter cannot be read, the action refuses (503).
 *
 * Reasons (rule #35: callers branch on status plus reason word, never the sentence):
 *   200 ok | 400 bad_request | 401 reauth_failed | 403 not_allowed | 409 not_eligible | 409 has_email
 *   | 409 not_ready | 429 rate_limited | 503 limit_unavailable | 503 try_again
 *
 * @see https://www.php.net/manual/en/mysqli.begin-transaction.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/** Who made a link. The column is a VARCHAR, not an ENUM (rule #20). */
const RESET_HELP_KIND_EMAIL  = 'email';
const RESET_HELP_KIND_CHURCH = 'church_admin';
const RESET_HELP_KIND_SITE   = 'site_admin';
const RESET_HELP_KINDS = [RESET_HELP_KIND_EMAIL, RESET_HELP_KIND_CHURCH, RESET_HELP_KIND_SITE];

/** The answers of the actions. The browser module keeps the same words; a guard compares them. */
const RESET_HELP_REASONS = [
    'ok', 'bad_request', 'reauth_failed', 'not_allowed', 'not_eligible', 'has_email', 'not_ready',
    'rate_limited', 'limit_unavailable', 'try_again',
];

/** A link works for one hour. */
const RESET_HELP_LINK_SECONDS = 3600;
/** The marker row that tells "Delete now" a person was helped back in (kept out of the reportable events). */
const RESET_HELP_MARKER_EVENT = 'helped_reset';
const RESET_HELP_MARKER_DAYS  = 7;
/** The reason word account_delete answers (409) while the marker is in force. The browser keeps the same word (constants.js). */
const RESET_HELP_RECENT_REASON = 'recent_account_help';

/** Limits (counted before the identity check). */
const RESET_HELP_ACTOR_PER_HOUR = 5;
const RESET_HELP_ACTOR_PER_DAY  = 20;
const RESET_HELP_TARGET_PER_DAY = 3;
/** Wrong identity proofs: this many in 15 minutes locks the actor out for the rest of the window. */
const RESET_HELP_REAUTH_FAILURES = 5;
const RESET_HELP_REAUTH_WINDOW   = 900;

/**
 * Names in the rate counter table (tblLoginAttempts: Username holds the action, IpAddress the key).
 * Each name holds a colon, which a username can never hold, so a counter name can never be somebody's
 * username (and removing an account's own rows never removes a counter).
 */
const RESET_HELP_RATE_ACTOR    = 'reset_help:actor';
const RESET_HELP_RATE_TARGET   = 'reset_help:target';
const RESET_HELP_RATE_REAUTH   = 'reset_help:reauth';

/* =========================================================================
 * THE RULES (pure: no database)
 * ========================================================================= */

/**
 * May this actor make a link for this person right now?
 *
 * Facts (all required; a missing fact refuses):
 *   path                     'church' | 'site'
 *   actor_id, target_id      ints
 *   target_active            bool
 *   target_has_email         bool
 *   church path:  actor_active (bool), actor_org_role (string|null), org_active (bool), target_member_role (string|null),
 *                 target_consent (bool), target_site_role (string), target_admin_elsewhere (bool)
 *   site path:    actor_active (bool), actor_entitled (bool), actor_is_global (bool),
 *                 actor_level (int), target_level (int)
 *
 * @param array<string,mixed> $f
 * @return array{ok:bool,status:int,reason:string}
 */
function resetHelpDecide(array $f): array
{
    $refuse = static fn(int $s, string $r): array => ['ok' => false, 'status' => $s, 'reason' => $r];
    $need = static function (array $keys) use ($f): bool {
        foreach ($keys as $k) {
            if (!array_key_exists($k, $f) || $f[$k] === null) {
                return false;
            }
        }
        return true;
    };
    if (!$need(['path', 'actor_id', 'target_id', 'target_active', 'target_has_email'])) {
        return $refuse(403, 'not_allowed');
    }
    if ((int)$f['actor_id'] <= 0 || (int)$f['target_id'] <= 0 || (int)$f['actor_id'] === (int)$f['target_id']) {
        return $refuse(403, 'not_allowed');
    }

    if ($f['path'] === 'church') {
        if (!$need(['actor_active', 'actor_org_role', 'org_active', 'target_member_role', 'target_consent', 'target_site_role', 'target_admin_elsewhere'])) {
            return $refuse(403, 'not_allowed');
        }
        /* 1. The actor's own account is active, leads that church, and the church is active. */
        if ($f['actor_active'] !== true || !in_array($f['actor_org_role'], ['admin', 'owner'], true) || $f['org_active'] !== true) {
            return $refuse(403, 'not_allowed');
        }
        /* 2-5. ONE refusal for every reason about the person, so a church administrator learns nothing
           about somebody's email or roles in other churches. */
        if ($f['target_member_role'] !== 'member'
            || $f['target_consent'] !== true
            || $f['target_active'] !== true
            || $f['target_has_email'] !== false
            || $f['target_site_role'] !== 'user'
            || $f['target_admin_elsewhere'] !== false) {
            return $refuse(409, 'not_eligible');
        }
        return ['ok' => true, 'status' => 200, 'reason' => 'ok'];
    }

    if ($f['path'] === 'site') {
        if (!$need(['actor_active', 'actor_entitled', 'actor_is_global', 'actor_level', 'target_level'])) {
            return $refuse(403, 'not_allowed');
        }
        if ($f['actor_active'] !== true || $f['actor_entitled'] !== true) {
            return $refuse(403, 'not_allowed');
        }
        /* The existing rank rule: never at or above your own level, unless you are a global administrator. */
        if ((int)$f['target_level'] >= (int)$f['actor_level'] && $f['actor_is_global'] !== true) {
            return $refuse(403, 'not_allowed');
        }
        if ($f['target_active'] !== true) {
            return $refuse(409, 'not_eligible');
        }
        if ($f['target_has_email'] !== false) {
            return $refuse(409, 'has_email');
        }
        return ['ok' => true, 'status' => 200, 'reason' => 'ok'];
    }

    return $refuse(403, 'not_allowed');
}

/**
 * May this already-made link still be used? Same facts as above, read again at the moment of use,
 * for the link's kind. An email link needs nothing more. An unknown kind is refused.
 *
 * Facts: kind, issuer_id, target_id, target_active, target_has_email,
 *   church_admin: issuer_active, issuer_org_role, org_active, target_member_role, target_consent, target_site_role, target_admin_elsewhere
 *   site_admin:   issuer_active, issuer_entitled, issuer_is_global, issuer_level, target_level
 *
 * @param array<string,mixed> $f
 * @return array{ok:bool}
 */
function resetHelpRedeemDecide(array $f): array
{
    $no = ['ok' => false];
    $kind = $f['kind'] ?? null;
    if ($kind === RESET_HELP_KIND_EMAIL) {
        return ['ok' => true];
    }
    if ($kind !== RESET_HELP_KIND_CHURCH && $kind !== RESET_HELP_KIND_SITE) {
        return $no;
    }
    foreach (['issuer_id', 'target_id', 'target_active', 'target_has_email', 'issuer_active'] as $k) {
        if (!array_key_exists($k, $f) || $f[$k] === null) {
            return $no;
        }
    }
    if ($f['issuer_active'] !== true) {
        return $no;
    }
    if ((int)$f['issuer_id'] <= 0 || (int)$f['issuer_id'] === (int)$f['target_id']) {
        return $no;
    }
    if ($f['target_active'] !== true || $f['target_has_email'] !== false) {
        return $no;
    }
    if ($kind === RESET_HELP_KIND_CHURCH) {
        foreach (['issuer_org_role', 'org_active', 'target_member_role', 'target_consent', 'target_site_role', 'target_admin_elsewhere'] as $k) {
            if (!array_key_exists($k, $f) || $f[$k] === null) {
                return $no;
            }
        }
        $ok = in_array($f['issuer_org_role'], ['admin', 'owner'], true)
            && $f['org_active'] === true
            && $f['target_member_role'] === 'member'
            && $f['target_consent'] === true
            && $f['target_site_role'] === 'user'
            && $f['target_admin_elsewhere'] === false;
        return ['ok' => $ok];
    }
    foreach (['issuer_entitled', 'issuer_is_global', 'issuer_level', 'target_level'] as $k) {
        if (!array_key_exists($k, $f) || $f[$k] === null) {
            return $no;
        }
    }
    $ok = $f['issuer_entitled'] === true
        && ((int)$f['target_level'] < (int)$f['issuer_level'] || $f['issuer_is_global'] === true);
    return ['ok' => $ok];
}

/** The link shown to an administrator. The secret is after "#" so no server or log ever sees it. */
function resetHelpLinkFor(string $rawToken): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    return $scheme . '://' . appCanonicalHost() . '/login#reset_token=' . rawurlencode($rawToken);
}

/* =========================================================================
 * COLUMN PROBES (the W1 migration may not have run on every copy)
 * ========================================================================= */

/** True when a column exists. Memoised per request. */
function resetHelpColumnExists(\mysqli $db, string $table, string $column): bool
{
    static $memo = [];
    $key = $table . '.' . $column;
    if (!array_key_exists($key, $memo)) {
        $stmt = $db->prepare(
            'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
        );
        $stmt->bind_param('ss', $table, $column);
        $stmt->execute();
        $memo[$key] = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
    }
    return $memo[$key];
}

/** True when the reset-link columns (who made it, which kind) exist. */
function resetHelpTokenColumnsReady(\mysqli $db): bool
{
    return resetHelpColumnExists($db, 'tblPasswordResetTokens', 'Kind')
        && resetHelpColumnExists($db, 'tblPasswordResetTokens', 'IssuedByUserId');
}

/** True when everything the church path needs exists. */
function resetHelpChurchReady(\mysqli $db): bool
{
    return resetHelpTokenColumnsReady($db)
        && resetHelpColumnExists($db, 'tblOrganisationMembers', 'ResetHelpAllowedAt');
}

/* =========================================================================
 * MAKING A LINK (the only place that writes a reset token)
 * ========================================================================= */

/**
 * Make a reset link for one person. The ONLY function that inserts into tblPasswordResetTokens.
 *
 * In one transaction: lock the person's row, delete their unused links, insert one new link. Only the
 * SHA-256 is stored; the raw token is returned once.
 *
 * @param bool $alreadyInTransaction true when the caller has opened a transaction and holds the row lock
 *                                   (a nested begin_transaction would silently commit the outer one)
 * @return array{token:string,expiresAt:string}
 * @throws \Throwable on any database failure (the caller decides what to tell the person)
 */
function passwordResetMint(\mysqli $db, int $userId, string $kind, ?int $issuedBy, bool $alreadyInTransaction = false): array
{
    if (!in_array($kind, RESET_HELP_KINDS, true)) {
        throw new \InvalidArgumentException('unknown reset link kind');
    }
    $token     = bin2hex(random_bytes(24));
    $hashed    = hash('sha256', $token);
    $expiresAt = gmdate('Y-m-d H:i:s', time() + RESET_HELP_LINK_SECONDS);
    $columns   = resetHelpTokenColumnsReady($db);
    if ($kind !== RESET_HELP_KIND_EMAIL && !$columns) {
        throw new \RuntimeException('reset link columns not ready');
    }

    if (!$alreadyInTransaction) {
        $db->begin_transaction();
    }
    try {
        if (!$alreadyInTransaction) {
            $lock = $db->prepare('SELECT Id FROM tblUsers WHERE Id = ? FOR UPDATE');
            $lock->bind_param('i', $userId);
            $lock->execute();
            $lock->close();
        }
        $del = $db->prepare('DELETE FROM tblPasswordResetTokens WHERE UserId = ? AND Used = 0');
        $del->bind_param('i', $userId);
        $del->execute();
        $del->close();

        if ($columns) {
            $stmt = $db->prepare(
                'INSERT INTO tblPasswordResetTokens (Token, UserId, ExpiresAt, IssuedByUserId, Kind) VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->bind_param('sisis', $hashed, $userId, $expiresAt, $issuedBy, $kind);
        } else {
            $stmt = $db->prepare('INSERT INTO tblPasswordResetTokens (Token, UserId, ExpiresAt) VALUES (?, ?, ?)');
            $stmt->bind_param('sis', $hashed, $userId, $expiresAt);
        }
        $stmt->execute();
        $stmt->close();
        if (!$alreadyInTransaction) {
            $db->commit();
        }
    } catch (\Throwable $e) {
        if (!$alreadyInTransaction) {
            try { $db->rollback(); } catch (\Throwable $_e) { /* nothing more to do */ }
        }
        throw $e;
    }
    return ['token' => $token, 'expiresAt' => $expiresAt];
}

/* =========================================================================
 * READING THE FACTS (always inside the caller's row lock)
 * ========================================================================= */

/** @return array<string,mixed>|null */
function resetHelpReadUser(\mysqli $db, int $userId): ?array
{
    $stmt = $db->prepare('SELECT Id, Username, DisplayName, Email, Role, IsActive FROM tblUsers WHERE Id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** The person's membership of one church and whether that church is active. @return array{role:?string,active:bool,consent:bool,name:string} */
function resetHelpReadMembership(\mysqli $db, int $userId, int $orgId): array
{
    $stmt = $db->prepare(
        'SELECT m.Role, m.ResetHelpAllowedAt, o.IsActive, o.Name
           FROM tblOrganisationMembers m
           JOIN tblOrganisations o ON o.Id = m.OrgId
          WHERE m.UserId = ? AND m.OrgId = ?'
    );
    $stmt->bind_param('ii', $userId, $orgId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return ['role' => null, 'active' => false, 'consent' => false, 'name' => ''];
    }
    return [
        'role'    => (string)$row['Role'],
        'active'  => (int)$row['IsActive'] === 1,
        'consent' => $row['ResetHelpAllowedAt'] !== null && (string)$row['ResetHelpAllowedAt'] !== '',
        'name'    => (string)$row['Name'],
    ];
}

/** Does this person lead any church? */
function resetHelpLeadsAnyChurch(\mysqli $db, int $userId): bool
{
    $stmt = $db->prepare("SELECT 1 FROM tblOrganisationMembers WHERE UserId = ? AND Role IN ('admin','owner') LIMIT 1");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $has = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $has;
}

/** Rank number and "global" flag for a site role, through the existing helpers. @return array{level:int,global:bool,entitled:bool} */
function resetHelpRoleFacts(string $role): array
{
    return [
        'level'    => function_exists('roleLevel') ? roleLevel($role) : 0,
        'global'   => $role === 'global_admin',
        'entitled' => function_exists('userHasEntitlement') ? userHasEntitlement('edit_users', $role) : false,
    ];
}

/**
 * Gather the facts for making a link, from the database, for the pure decision.
 *
 * @return array<string,mixed>|null null when the person does not exist
 */
function resetHelpFactsForIssue(\mysqli $db, string $path, int $actorId, int $targetId, ?int $orgId): ?array
{
    $target = resetHelpReadUser($db, $targetId);
    $actor  = resetHelpReadUser($db, $actorId);
    if ($target === null || $actor === null) {
        return null;
    }
    $f = [
        'path'             => $path,
        'actor_id'         => $actorId,
        'target_id'        => $targetId,
        'target_active'    => (int)$target['IsActive'] === 1,
        'target_has_email' => trim((string)$target['Email']) !== '',
    ];
    if ($path === 'church') {
        $am = resetHelpReadMembership($db, $actorId, (int)$orgId);
        $tm = resetHelpReadMembership($db, $targetId, (int)$orgId);
        $f['actor_active']            = (int)$actor['IsActive'] === 1;
        $f['actor_org_role']          = $am['role'] ?? ''; /* '' = no row (a known fact); null would mean unknown */
        $f['org_active']              = $am['active'];   /* the administrator's own row only: nothing about the person leaks into this fact */
        $f['target_member_role']      = $tm['role'] ?? '';
        $f['target_consent']          = $tm['consent'];
        $f['target_site_role']        = (string)$target['Role'];
        $f['target_admin_elsewhere']  = resetHelpLeadsAnyChurch($db, $targetId);
    } else {
        $a = resetHelpRoleFacts((string)$actor['Role']);
        $t = resetHelpRoleFacts((string)$target['Role']);
        $f['actor_active']   = (int)$actor['IsActive'] === 1;
        $f['actor_entitled'] = $a['entitled'] && in_array((string)$actor['Role'], ['admin', 'global_admin'], true);
        $f['actor_is_global'] = $a['global'];
        $f['actor_level']    = $a['level'];
        $f['target_level']   = $t['level'];
    }
    return $f;
}

/**
 * May this stored link still be used? Re-reads every fact. Called inside resetPassword()'s transaction.
 *
 * @param array<string,mixed> $tokenRow  needs UserId, Kind, IssuedByUserId
 */
function resetHelpRedeemAllowed(\mysqli $db, array $tokenRow): bool
{
    $kind = (string)($tokenRow['Kind'] ?? RESET_HELP_KIND_EMAIL);
    if ($kind === RESET_HELP_KIND_EMAIL) {
        return resetHelpRedeemDecide(['kind' => $kind])['ok'];
    }
    $targetId = (int)$tokenRow['UserId'];
    $issuerId = (int)($tokenRow['IssuedByUserId'] ?? 0);
    $target = resetHelpReadUser($db, $targetId);
    $issuer = $issuerId > 0 ? resetHelpReadUser($db, $issuerId) : null;
    if ($target === null || $issuer === null) {
        return false;
    }
    $f = [
        'kind' => $kind, 'issuer_id' => $issuerId, 'target_id' => $targetId,
        'target_active'    => (int)$target['IsActive'] === 1,
        'target_has_email' => trim((string)$target['Email']) !== '',
    ];
    if ($kind === RESET_HELP_KIND_CHURCH) {
        /* Any active church the issuer still leads where the person is still a consenting member. */
        $stmt = $db->prepare(
            "SELECT m.OrgId
               FROM tblOrganisationMembers m
              WHERE m.UserId = ? AND m.Role IN ('admin','owner')"
        );
        $stmt->bind_param('i', $issuerId);
        $stmt->execute();
        $orgIds = array_map(static fn(array $r): int => (int)$r['OrgId'], $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
        $stmt->close();
        $f['target_site_role']       = (string)$target['Role'];
        $f['target_admin_elsewhere'] = resetHelpLeadsAnyChurch($db, $targetId);
        $f['issuer_active']          = (int)$issuer['IsActive'] === 1;
        foreach ($orgIds as $orgId) {
            $im = resetHelpReadMembership($db, $issuerId, $orgId);
            $tm = resetHelpReadMembership($db, $targetId, $orgId);
            $f['issuer_org_role']     = $im['role'] ?? '';
            $f['org_active']          = $im['active'];
            $f['target_member_role']  = $tm['role'] ?? '';
            $f['target_consent']      = $tm['consent'];
            if (resetHelpRedeemDecide($f)['ok']) {
                return true;
            }
        }
        return false;
    }
    $i = resetHelpRoleFacts((string)$issuer['Role']);
    $t = resetHelpRoleFacts((string)$target['Role']);
    $f['issuer_active']   = (int)$issuer['IsActive'] === 1;
    $f['issuer_entitled'] = $i['entitled'] && in_array((string)$issuer['Role'], ['admin', 'global_admin'], true);
    $f['issuer_is_global'] = $i['global'];
    $f['issuer_level']    = $i['level'];
    $f['target_level']    = $t['level'];
    return resetHelpRedeemDecide($f)['ok'];
}

/* =========================================================================
 * LIMITS (read strictly: a broken counter refuses, it never lets requests through)
 * ========================================================================= */

/** Count rows of one counter inside a window. Throws if the counter cannot be read. */
function resetHelpCount(\mysqli $db, string $action, string $key, int $windowSeconds): int
{
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM tblLoginAttempts WHERE IpAddress = ? AND Username = ? AND AttemptedAt > DATE_SUB(NOW(), INTERVAL ? SECOND)'
    );
    $stmt->bind_param('ssi', $key, $action, $windowSeconds);
    $stmt->execute();
    $n = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    return $n;
}

/** Write one hit. Throws if it cannot be written (so a broken counter cannot be skipped). */
function resetHelpHit(\mysqli $db, string $action, string $key, bool $success = true): void
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'rate_limit.php';
    loginAttemptsInsert($db, $key, $action, $success, $action);
}

/** Pure: given the counts, may the request go on? */
function resetHelpLimitVerdict(int $actorHour, int $actorDay, int $targetDay, int $reauthFailures): string
{
    if ($reauthFailures >= RESET_HELP_REAUTH_FAILURES) {
        return 'rate_limited';
    }
    if ($actorHour >= RESET_HELP_ACTOR_PER_HOUR || $actorDay >= RESET_HELP_ACTOR_PER_DAY || $targetDay >= RESET_HELP_TARGET_PER_DAY) {
        return 'rate_limited';
    }
    return 'ok';
}

/**
 * Count and (if allowed) record the administrator's own request, BEFORE the identity check, so a flood
 * of guesses is limited too. The count and the write happen under one named lock for that administrator,
 * so simultaneous requests are counted one after another. The per-person counter is only READ here: it
 * is written by resetHelpIssue() once a link has actually been made.
 *
 * @return string 'ok' | 'rate_limited' | 'limit_unavailable'
 */
function resetHelpRateGate(\mysqli $db, int $actorId, int $targetId): string
{
    $lockName = 'ihymns:reset_help:actor:' . $actorId;
    $held = false;
    try {
        $lk = $db->prepare('SELECT GET_LOCK(?, 5)');
        $lk->bind_param('s', $lockName);
        $lk->execute();
        $got = (int)($lk->get_result()->fetch_row()[0] ?? 0);
        $lk->close();
        if ($got !== 1) {
            return 'limit_unavailable';
        }
        $held = true;
        $actorKey  = 'user:' . $actorId;
        $targetKey = 'user:' . $targetId;
        $verdict = resetHelpLimitVerdict(
            resetHelpCount($db, RESET_HELP_RATE_ACTOR, $actorKey, 3600),
            resetHelpCount($db, RESET_HELP_RATE_ACTOR, $actorKey, 86400),
            resetHelpCount($db, RESET_HELP_RATE_TARGET, $targetKey, 86400),
            resetHelpCount($db, RESET_HELP_RATE_REAUTH, $actorKey, RESET_HELP_REAUTH_WINDOW)
        );
        if ($verdict !== 'ok') {
            return $verdict;
        }
        resetHelpHit($db, RESET_HELP_RATE_ACTOR, $actorKey);
        return 'ok';
    } catch (\Throwable $e) {
        error_log('[reset_help] limit counter unavailable: ' . $e->getMessage());
        return 'limit_unavailable';
    } finally {
        if ($held) {
            try {
                $rl = $db->prepare('SELECT RELEASE_LOCK(?)');
                $rl->bind_param('s', $lockName);
                $rl->execute();
                $rl->close();
            } catch (\Throwable $_e) { /* the lock also ends with the connection */ }
        }
    }
}

/** Does this administrator lead this active church? A read of their own membership row only. */
function resetHelpActorLeadsChurch(\mysqli $db, int $actorId, int $orgId): bool
{
    $m = resetHelpReadMembership($db, $actorId, $orgId);
    return in_array($m['role'], ['admin', 'owner'], true) && $m['active'] === true;
}

/** A wrong identity proof: counted on its own counter. Best effort (the refusal itself is already decided). */
function resetHelpRecordReauthFailure(\mysqli $db, int $actorId): void
{
    try {
        resetHelpHit($db, RESET_HELP_RATE_REAUTH, 'user:' . $actorId, false);
    } catch (\Throwable $e) {
        error_log('[reset_help] could not record a failed identity check: ' . $e->getMessage());
    }
}

/* =========================================================================
 * ISSUING
 * ========================================================================= */

/** Who a notice names: the church, or a general phrase. Never an administrator's own name. */
function resetHelpNoticeWho(string $churchName): string
{
    return $churchName !== '' ? $churchName : 'an iHymns administrator';
}

/** Wording of the bell notice when a link is made. No link, no token. @return array{title:string,body:string} */
function resetHelpMadeNoticeWords(string $churchName): array
{
    return [
        'title' => 'A link to reset your password was made',
        'body'  => ucfirst(resetHelpNoticeWho($churchName)) . " made a link to reset your password. If you didn't ask for this, cancel it in Settings > Security.",
    ];
}

/** Wording of the bell notice when the link is used. @return array{title:string,body:string} */
function resetHelpUsedNoticeWords(string $churchName): array
{
    return [
        'title' => 'Your password was reset',
        'body'  => 'Your password was reset with a link made by ' . resetHelpNoticeWho($churchName) . '.',
    ];
}

/** The name of a church the issuer leads and the person belongs to (the first by name), or ''. */
function resetHelpSharedChurchName(\mysqli $db, int $issuerId, int $targetId): string
{
    if (!resetHelpColumnExists($db, 'tblOrganisationMembers', 'ResetHelpAllowedAt')) {
        return '';
    }
    /* Only a church that is active and that the person agreed to be helped by. */
    $stmt = $db->prepare(
        "SELECT o.Name FROM tblOrganisationMembers i
           JOIN tblOrganisationMembers t ON t.OrgId = i.OrgId AND t.UserId = ?
           JOIN tblOrganisations o ON o.Id = i.OrgId
          WHERE i.UserId = ? AND i.Role IN ('admin','owner')
            AND o.IsActive = 1 AND t.ResetHelpAllowedAt IS NOT NULL
          ORDER BY o.Name LIMIT 1"
    );
    $stmt->bind_param('ii', $targetId, $issuerId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_row();
    $stmt->close();
    return (string)($row[0] ?? '');
}

/** Write an activity-log line; a logging fault never changes the answer. */
function resetHelpLog(string $action, string $entity, string $id, array $details, string $outcome, int $userId): void
{
    try {
        logActivity($action, $entity, $id, $details, $outcome, $userId);
    } catch (\Throwable $e) {
        error_log('[reset_help] activity log failed: ' . $e->getMessage());
    }
}

/**
 * Make a link for a person who cannot get an email. The ONE issuing function (both API actions call it).
 *
 * Inside one transaction: lock the person's row, read every fact inside the lock, decide, mint, commit.
 * Logging and the bell notice come after the commit.
 *
 * @param string   $path   'church' | 'site'
 * @return array{ok:bool,status:int,reason:string,link?:string,expiresAt?:string}
 */
function resetHelpIssue(\mysqli $db, string $path, int $actorId, int $targetId, ?int $orgId): array
{
    $fail = static fn(int $s, string $r): array => ['ok' => false, 'status' => $s, 'reason' => $r];
    if ($path !== 'church' && $path !== 'site') {
        return $fail(403, 'not_allowed');
    }
    try {
        $ready = $path === 'church' ? resetHelpChurchReady($db) : resetHelpTokenColumnsReady($db);
        if (!$ready) {
            return $fail(409, 'not_ready');
        }
        $db->begin_transaction();
        $lock = $db->prepare('SELECT Id FROM tblUsers WHERE Id = ? FOR UPDATE');
        $lock->bind_param('i', $targetId);
        $lock->execute();
        $exists = $lock->get_result()->fetch_row() !== null;
        $lock->close();
        $facts = $exists ? resetHelpFactsForIssue($db, $path, $actorId, $targetId, $orgId) : null;
        if ($facts === null) {
            $db->rollback();
            /* A person who does not exist looks like any other person who cannot be helped. */
            return $path === 'church' ? $fail(409, 'not_eligible') : $fail(403, 'not_allowed');
        }
        $verdict = resetHelpDecide($facts);
        if (!$verdict['ok']) {
            $db->rollback();
            return $fail($verdict['status'], $verdict['reason']);
        }
        /* The per-person daily limit counts only links actually made: read it here, under the person's
           row lock, and write it only after the link exists (a failure rolls both back). */
        $targetKey = 'user:' . $targetId;
        if (resetHelpCount($db, RESET_HELP_RATE_TARGET, $targetKey, 86400) >= RESET_HELP_TARGET_PER_DAY) {
            $db->rollback();
            return $fail(429, 'rate_limited');
        }
        $kind = $path === 'church' ? RESET_HELP_KIND_CHURCH : RESET_HELP_KIND_SITE;
        $made = passwordResetMint($db, $targetId, $kind, $actorId, true);
        resetHelpHit($db, RESET_HELP_RATE_TARGET, $targetKey);
        $db->commit();
    } catch (\Throwable $e) {
        try { $db->rollback(); } catch (\Throwable $_e) { /* nothing more to do */ }
        error_log('[reset_help] issue failed: ' . $e->getMessage());
        return $fail(503, 'try_again');
    }

    /* After the commit: the link is always returned. The log and the notice never receive the link, the
       token or its hash, and a fault in either never changes the answer. */
    $church = '';
    try {
        $church = $path === 'church' ? resetHelpReadMembership($db, $actorId, (int)$orgId)['name'] : '';
    } catch (\Throwable $e) {
        error_log('[reset_help] church name unavailable: ' . $e->getMessage());
    }
    resetHelpLog('account.reset_help.issue', 'user', (string)$targetId, [
        'actor_id' => $actorId, 'target_id' => $targetId, 'org_id' => $path === 'church' ? (int)$orgId : null, 'kind' => $kind,
    ], 'success', $actorId);
    try {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'notifications.php';
        $words = resetHelpMadeNoticeWords($church);
        notifyUser($db, $targetId, 'reset_help_made', $words['title'], $words['body'], '/settings');
    } catch (\Throwable $e) {
        error_log('[reset_help] notice failed: ' . $e->getMessage());
    }
    return ['ok' => true, 'status' => 200, 'reason' => 'ok', 'link' => resetHelpLinkFor($made['token']), 'expiresAt' => $made['expiresAt']];
}

/* =========================================================================
 * AFTER A LINK IS USED
 * ========================================================================= */

/**
 * Remember that this person was helped back in, so "Delete now" can wait (decision D-049).
 * A separate, internal marker: accountSecurityReport() refuses it, so it can never be reported or cancel anything.
 * Call inside the same transaction as the password change.
 */
function resetHelpWriteMarker(\mysqli $db, int $userId): void
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'account_security_notice.php';
    if (!accountSecurityTableReady($db)) {
        return;
    }
    $hash    = hash('sha256', random_bytes(32));
    $now     = gmdate('Y-m-d H:i:s');
    $expires = gmdate('Y-m-d H:i:s', time() + RESET_HELP_MARKER_DAYS * 86400);
    $event   = RESET_HELP_MARKER_EVENT;
    $stmt = $db->prepare('INSERT INTO tblAccountSecurityTokens (TokenHash, UserId, Event, CreatedAt, ExpiresAt) VALUES (?, ?, ?, ?, ?)');
    $stmt->bind_param('sisss', $hash, $userId, $event, $now, $expires);
    $stmt->execute();
    $stmt->close();
}

/** Was this person helped back in during the last 7 days? (Used by the 30-day deletion phase.) */
function resetHelpRecentlyHelped(\mysqli $db, int $userId): bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'account_security_notice.php';
    if (!accountSecurityTableReady($db)) {
        return false;
    }
    $now   = gmdate('Y-m-d H:i:s');
    $event = RESET_HELP_MARKER_EVENT;
    $stmt = $db->prepare('SELECT 1 FROM tblAccountSecurityTokens WHERE UserId = ? AND Event = ? AND ExpiresAt > ? LIMIT 1');
    $stmt->bind_param('iss', $userId, $event, $now);
    $stmt->execute();
    $has = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $has;
}

/* =========================================================================
 * THE PERSON'S OWN SAY
 * ========================================================================= */

/**
 * Say yes or no to being helped by one church. Only the person's own membership row changes.
 * Turning it off also cancels that person's waiting church-made links.
 *
 * @return array{ok:bool,status:int,reason:string}
 */
function resetHelpSetConsent(\mysqli $db, int $userId, int $orgId, bool $allowed): array
{
    if (!resetHelpColumnExists($db, 'tblOrganisationMembers', 'ResetHelpAllowedAt')) {
        return ['ok' => false, 'status' => 409, 'reason' => 'not_ready'];
    }
    try {
        $db->begin_transaction();
        $stmt = $db->prepare(
            'SELECT m.Role, o.IsActive, u.Email
               FROM tblOrganisationMembers m
               JOIN tblOrganisations o ON o.Id = m.OrgId
               JOIN tblUsers u ON u.Id = m.UserId
              WHERE m.UserId = ? AND m.OrgId = ? FOR UPDATE'
        );
        $stmt->bind_param('ii', $userId, $orgId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            $db->rollback();
            return ['ok' => false, 'status' => 404, 'reason' => 'not_a_member'];
        }
        /* A yes is accepted only from a plain member of an active church, and only from a person with no email
           address (a person with an email uses "forgot password"). Taking a yes back is always allowed. */
        if ($allowed) {
            if ((string)$row['Role'] !== 'member' || (int)$row['IsActive'] !== 1) {
                $db->rollback();
                return ['ok' => false, 'status' => 404, 'reason' => 'not_a_member'];
            }
            if (trim((string)$row['Email']) !== '') {
                $db->rollback();
                return ['ok' => false, 'status' => 409, 'reason' => 'has_email'];
            }
        }
        if ($allowed) {
            $now = gmdate('Y-m-d H:i:s');
            $up = $db->prepare('UPDATE tblOrganisationMembers SET ResetHelpAllowedAt = ? WHERE UserId = ? AND OrgId = ?');
            $up->bind_param('sii', $now, $userId, $orgId);
        } else {
            $up = $db->prepare('UPDATE tblOrganisationMembers SET ResetHelpAllowedAt = NULL WHERE UserId = ? AND OrgId = ?');
            $up->bind_param('ii', $userId, $orgId);
        }
        $up->execute();
        $up->close();
        if (!$allowed && resetHelpTokenColumnsReady($db)) {
            resetHelpCancelWaiting($db, $userId, [RESET_HELP_KIND_CHURCH]);
        }
        $db->commit();
    } catch (\Throwable $e) {
        try { $db->rollback(); } catch (\Throwable $_e) { /* nothing more to do */ }
        error_log('[reset_help] consent change failed: ' . $e->getMessage());
        return ['ok' => false, 'status' => 503, 'reason' => 'try_again'];
    }
    resetHelpLog('account.reset_help.consent', 'organisation', (string)$orgId, ['allowed' => $allowed], 'success', $userId);
    return ['ok' => true, 'status' => 200, 'reason' => 'ok'];
}

/**
 * A person's role in a church really changed: take back their yes to being helped, because it was given for the
 * role they had. The ONE place that knows the column. It does nothing unless `$changedRows` is above zero, so
 * saving the same role again keeps the yes. Does nothing where the column does not exist yet.
 */
function resetHelpClearConsentOnRoleChange(\mysqli $db, int $orgId, int $userId, int $changedRows): void
{
    if ($changedRows <= 0) {
        return;
    }
    if (!resetHelpColumnExists($db, 'tblOrganisationMembers', 'ResetHelpAllowedAt')) {
        return;
    }
    $stmt = $db->prepare('UPDATE tblOrganisationMembers SET ResetHelpAllowedAt = NULL WHERE OrgId = ? AND UserId = ?');
    $stmt->bind_param('ii', $orgId, $userId);
    $stmt->execute();
    $stmt->close();
}

/**
 * Save a role write and, when it really changed something, take back the church-help yes, as ONE unit: both
 * happen or neither does. `$write` runs the role statement and returns its affected-row count.
 * Every role-writing path goes through this.
 *
 * @param callable():int $write
 * @return int rows the role write changed
 */
function resetHelpApplyRoleWrite(\mysqli $db, int $orgId, int $userId, callable $write): int
{
    $db->begin_transaction();
    try {
        $changed = (int)$write();
        resetHelpClearConsentOnRoleChange($db, $orgId, $userId, $changed);
        $db->commit();
        return $changed;
    } catch (\Throwable $e) {
        try { $db->rollback(); } catch (\Throwable $_e) { /* nothing more to do */ }
        throw $e;
    }
}

/**
 * Delete this person's unused links of the given kinds.
 *
 * @param string[] $kinds
 */
function resetHelpCancelWaiting(\mysqli $db, int $userId, array $kinds): int
{
    $kinds = array_values(array_intersect($kinds, RESET_HELP_KINDS));
    if ($kinds === []) {
        return 0;
    }
    $marks = implode(',', array_fill(0, count($kinds), '?'));
    $stmt = $db->prepare("DELETE FROM tblPasswordResetTokens WHERE UserId = ? AND Used = 0 AND Kind IN ($marks)");
    $stmt->bind_param('i' . str_repeat('s', count($kinds)), $userId, ...$kinds);
    $stmt->execute();
    $n = $stmt->affected_rows;
    $stmt->close();
    return max(0, (int)$n);
}

/**
 * The churches this person belongs to (active ones), each with who leads it and the person's current answer.
 *
 * @return list<array{org_id:int,name:string,admins:list<string>,allowed:bool}>
 */
function resetHelpChurchesFor(\mysqli $db, int $userId): array
{
    if (!resetHelpColumnExists($db, 'tblOrganisationMembers', 'ResetHelpAllowedAt')) {
        return [];
    }
    $stmt = $db->prepare(
        "SELECT o.Id, o.Name, m.ResetHelpAllowedAt
           FROM tblOrganisationMembers m JOIN tblOrganisations o ON o.Id = m.OrgId
          WHERE m.UserId = ? AND m.Role = 'member' AND o.IsActive = 1 ORDER BY o.Name"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $out = [];
    foreach ($rows as $r) {
        $orgId = (int)$r['Id'];
        $a = $db->prepare(
            "SELECT u.Username, u.DisplayName FROM tblOrganisationMembers m JOIN tblUsers u ON u.Id = m.UserId
              WHERE m.OrgId = ? AND m.UserId <> ? AND m.Role IN ('admin','owner') AND u.IsActive = 1 ORDER BY u.DisplayName, u.Username LIMIT 10"
        );
        $a->bind_param('ii', $orgId, $userId);
        $a->execute();
        $names = [];
        foreach ($a->get_result()->fetch_all(MYSQLI_ASSOC) as $u) {
            $names[] = (string)($u['DisplayName'] !== '' && $u['DisplayName'] !== null ? $u['DisplayName'] : $u['Username']);
        }
        $a->close();
        $out[] = [
            'org_id'  => $orgId,
            'name'    => (string)$r['Name'],
            'admins'  => $names,
            'allowed' => $r['ResetHelpAllowedAt'] !== null && (string)$r['ResetHelpAllowedAt'] !== '',
        ];
    }
    return $out;
}

/* =========================================================================
 * THE API ENTRANCE (api.php only gathers the request and asks here)
 * ========================================================================= */

/**
 * Make a link on behalf of a signed-in administrator, after the limits and the identity check.
 *
 * Order matters: the limits are counted BEFORE the identity check (so guessing is limited too); the
 * identity check comes before anything is decided or written; the decision is made again inside the
 * row lock by resetHelpIssue().
 *
 * @param string               $path   'church' | 'site'
 * @param array<string,mixed>  $actor  the signed-in user row (needs Id)
 * @param array<string,mixed>  $body   the request body: user_id, org_id (church path), and one identity proof
 * @return array{status:int,body:array<string,mixed>}
 */
function resetHelpApiIssue(\mysqli $db, string $path, array $actor, array $body): array
{
    $reply = static function (int $status, string $reason, array $extra = []): array {
        return ['status' => $status, 'body' => ['ok' => $status === 200, 'reason' => $reason] + $extra];
    };
    $actorId  = (int)($actor['Id'] ?? 0);
    $targetId = (int)($body['user_id'] ?? 0);
    $orgId    = $path === 'church' ? (int)($body['org_id'] ?? 0) : null;
    if ($actorId <= 0 || $targetId <= 0 || ($path === 'church' && (int)$orgId <= 0)) {
        return $reply(400, 'bad_request');
    }

    /* 0. A church path caller who does not lead that active church is refused before any counter is touched. */
    if ($path === 'church') {
        try {
            $leads = resetHelpActorLeadsChurch($db, $actorId, (int)$orgId);
        } catch (\Throwable $e) {
            error_log('[reset_help] church check unavailable: ' . $e->getMessage());
            return $reply(503, 'try_again');
        }
        if (!$leads) {
            return $reply(403, 'not_allowed');
        }
    }

    /* 1. Limits first. A broken counter refuses (it never lets requests through). */
    $gate = resetHelpRateGate($db, $actorId, $targetId);
    if ($gate === 'rate_limited') {
        resetHelpLog('account.reset_help.issue', 'user', (string)$targetId, ['reason' => 'rate_limited', 'actor_id' => $actorId], 'failure', $actorId);
        return $reply(429, 'rate_limited');
    }
    if ($gate !== 'ok') {
        return $reply(503, 'limit_unavailable');
    }

    /* 2. The administrator proves who they are again (password, emailed code or Apple). The
       "type DELETE" shortcut that account deletion allows for an account with no sign-in method is NOT
       accepted here. */
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'account_reauth.php';
    unset($body['confirm']);
    try {
        $stmt = $db->prepare('SELECT PasswordHash, Email, Role FROM tblUsers WHERE Id = ?');
        $stmt->bind_param('i', $actorId);
        $stmt->execute();
        $detail = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$detail) {
            return $reply(401, 'reauth_failed');
        }
        $proof = _accountDeleteReauth($db, $actorId, $detail, $body);
    } catch (\Throwable $e) {
        error_log('[reset_help] identity check unavailable: ' . $e->getMessage());
        return $reply(503, 'try_again');
    }
    if ($proof['ok'] !== true) {
        if (($proof['recordFailure'] ?? false) === true) {
            resetHelpRecordReauthFailure($db, $actorId);
            resetHelpLog('account.reset_help.issue', 'user', (string)$targetId, ['reason' => 'reauth_failed', 'actor_id' => $actorId], 'failure', $actorId);
        }
        return $reply((int)($proof['status'] ?? 401) >= 500 ? 503 : 401, (int)($proof['status'] ?? 401) >= 500 ? 'try_again' : 'reauth_failed');
    }

    /* 3. Decide and make the link, inside the person's row lock. */
    $r = resetHelpIssue($db, $path, $actorId, $targetId, $orgId);
    if (!$r['ok']) {
        resetHelpLog('account.reset_help.issue', 'user', (string)$targetId, ['reason' => $r['reason'], 'actor_id' => $actorId], 'failure', $actorId);
        return $reply($r['status'], $r['reason']);
    }
    return $reply(200, 'ok', ['link' => $r['link'], 'expiresAt' => $r['expiresAt']]);
}
