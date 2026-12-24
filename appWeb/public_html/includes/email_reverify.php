<?php

declare(strict_types=1);

/**
 * iHymns — Ask for proof again where an address is marked verified without any
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: "verified" should mean somebody showed they can read mail at that
 * address. This finds accounts where nothing on record shows that, lets a
 * global admin look at the list, and marks the chosen ones unverified.
 *
 * The one page that uses this is manage/email-reverify.php. Nothing here runs
 * on its own and nothing here sends mail.
 *
 * WHAT COUNTS AS PROOF, always for the address the account has NOW:
 *   - a verification link that was used, issued for that address;
 *   - a successful e-mail code or link sign-in to the account at that address
 *     (from tblActivityLog — NOT from tblEmailLoginTokens, where "Used" also
 *     means "replaced by a newer code", and used rows are cleared away), or a
 *     linked sign-in provider with that address, which the provider marked
 *     verified — but ONLY when the first of these happened as the account was
 *     made.
 * Why the timing: signing up by code or provider records it in the same request
 * as the account. A first record made later does not show that the person who
 * made the account proved the address, so the account is listed, unticked, for
 * an administrator to look at.
 * A missing record is not proof of anything wrong: logs can be pruned. That is
 * why some accounts are listed but not ticked (see EMAIL_REVERIFY_FLAGS).
 *
 * UNDO: each run stores the account ids with a hash of the address (never the
 * address) in tblAppSettings. Undo restores only accounts still unverified and
 * still on that address. Erasing an account removes its entry (the hash is
 * still derived from the address).
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'email_change.php';

const EMAIL_REVERIFY_RUN_PREFIX = 'email_reverify_run_';
const EMAIL_REVERIFY_CHUNK      = 400;

/* How long after the account was made a first code sign-in or provider link
   still counts as part of signing up. Both are written by the same request as
   the account, seconds apart, so five minutes only allows for a slow server
   and is still far shorter than the life of an ordinary account. */
const EMAIL_REVERIFY_SIGNUP_SECONDS = 300;

/** Why an account is listed unticked. Key => what the page says. */
const EMAIL_REVERIFY_FLAGS = [
    'later_proof' => 'The only proof is an e-mail code sign-in or linked provider from after the account was made. That does not show that the person who made the account proved this address.',
    'locked_out'  => 'No password and no linked sign-in: once unverified, its way back in is “Forgot password”.',
    'staff'       => 'Has an editor or admin role.',
    'relay'       => 'Apple private relay address.',
    'log_gap'     => 'The activity log does not reach back to when this account was made, so proof may have been pruned.',
    'you'         => 'This is your own account. It is never changed here.',
];

function emailReverifyTableExists(\mysqli $db, string $table): bool
{
    $stmt = $db->prepare(
        'SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1'
    );
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $exists;
}

/**
 * What is on record for each account's current address.
 *
 * @param int $onlyId limit to one account (0 = all)
 * @return array<int, bool> account id => true when that settles it; false when
 *         the only proof came after the account was made. No entry = no proof.
 */
function emailReverifyProof(\mysqli $db, int $onlyId = 0): array
{
    $proof = [];
    $run = static function (string $sql) use ($db, $onlyId): array {
        $stmt = $db->prepare($sql);
        $stmt->bind_param('ii', $onlyId, $onlyId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    };
    /* Once settled, a later record cannot unsettle it: so the EARLIEST one
       that was made at sign-up wins. */
    $note = static function (array $row, bool $settles) use (&$proof): void {
        $id         = (int)$row['Id'];
        $proof[$id] = ($proof[$id] ?? false) || $settles;
    };
    $atSignUp = static fn(array $row): bool => (int)$row['Gap'] <= EMAIL_REVERIFY_SIGNUP_SECONDS;

    if (emailVerificationTableExists($db)) {
        foreach ($run(
            'SELECT DISTINCT u.Id FROM tblEmailVerificationTokens t
               JOIN tblUsers u ON u.Id = t.UserId AND u.Email = t.Email
              WHERE t.Used = 1 AND (? = 0 OR u.Id = ?)'
        ) as $row) {
            $note($row, true);
        }
    }

    if (emailReverifyTableExists($db, 'tblActivityLog')) {
        foreach ($run(
            "SELECT u.Id, TIMESTAMPDIFF(SECOND, u.CreatedAt, MIN(l.CreatedAt)) AS Gap
               FROM tblActivityLog l
               JOIN tblUsers u ON u.Id = l.UserId
              WHERE l.Action = 'auth.login_email_verify' AND l.Result = 'success'
                AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(l.Details, '$.email'))) = LOWER(u.Email)
                AND (? = 0 OR u.Id = ?)
              GROUP BY u.Id, u.CreatedAt"
        ) as $row) {
            $note($row, $atSignUp($row));
        }
    }

    if (emailReverifyTableExists($db, 'tblUserAuthProviders')) {
        foreach ($run(
            'SELECT u.Id, p.IdentityJson, TIMESTAMPDIFF(SECOND, u.CreatedAt, p.CreatedAt) AS Gap
               FROM tblUserAuthProviders p
               JOIN tblUsers u ON u.Id = p.UserId AND LOWER(u.Email) = LOWER(p.Email)
              WHERE (? = 0 OR u.Id = ?)'
        ) as $row) {
            $identity = json_decode((string)$row['IdentityJson'], true);
            if (is_array($identity) && in_array($identity['email_verified'] ?? null, [true, 'true'], true)) {
                $note($row, $atSignUp($row));
            }
        }
    }

    return $proof;
}

/**
 * The preview. Changes nothing. Candidates are in account-id order, which the
 * page relies on to page through them.
 *
 * @return array{verified:int, proven:int, pruning:bool,
 *               candidates: list<array{id:int, username:string, email:string, role:string,
 *                                      flags:list<string>, ticked:bool}>}
 */
function emailReverifyPreview(\mysqli $db, int $actingUserId): array
{
    $proof = emailReverifyProof($db);

    $hasProvider = [];
    if (emailReverifyTableExists($db, 'tblUserAuthProviders')) {
        $res = $db->query('SELECT DISTINCT UserId FROM tblUserAuthProviders');
        while ($row = $res->fetch_row()) {
            $hasProvider[(int)$row[0]] = true;
        }
        $res->close();
    }

    $logStarts = null;
    if (emailReverifyTableExists($db, 'tblActivityLog')) {
        $res       = $db->query('SELECT MIN(CreatedAt) FROM tblActivityLog');
        $logStarts = $res->fetch_row()[0] ?? null;
        $res->close();
    }
    $res     = $db->query("SELECT SettingValue FROM tblAppSettings WHERE SettingKey = 'activity_log_retention_days'");
    $pruning = (int)($res->fetch_row()[0] ?? 0) > 0;
    $res->close();

    $verified   = 0;
    $candidates = [];
    $res = $db->query(
        "SELECT Id, Username, Email, Role, PasswordHash, CreatedAt FROM tblUsers
          WHERE EmailVerified = 1 AND Email <> '' AND Status <> 'deleted'
          ORDER BY Id"
    );
    while ($row = $res->fetch_assoc()) {
        $verified++;
        $id = (int)$row['Id'];
        if ($proof[$id] ?? false) {
            continue;
        }
        $flags = [];
        if (isset($proof[$id])) {
            $flags[] = 'later_proof';
        }
        if ((string)$row['PasswordHash'] === '' && !isset($hasProvider[$id])) {
            $flags[] = 'locked_out';
        }
        if ((string)$row['Role'] !== 'user') {
            $flags[] = 'staff';
        }
        if (str_ends_with(strtolower((string)$row['Email']), '@privaterelay.appleid.com')) {
            $flags[] = 'relay';
        }
        if ($logStarts === null || (string)$row['CreatedAt'] < (string)$logStarts) {
            $flags[] = 'log_gap';
        }
        if ($id === $actingUserId) {
            $flags[] = 'you';
        }
        $candidates[] = [
            'id'       => $id,
            'username' => (string)$row['Username'],
            'email'    => (string)$row['Email'],
            'role'     => (string)$row['Role'],
            'flags'    => $flags,
            'ticked'   => $flags === [],
        ];
    }
    $res->close();

    return [
        'verified'   => $verified,
        'proven'     => $verified - count($candidates),
        'pruning'    => $pruning,
        'candidates' => $candidates,
    ];
}

/**
 * Mark the chosen accounts unverified. Each is checked again, locked, first:
 * one that gained proof, moved address or is the acting admin's is left alone.
 * Outstanding links and codes for a changed account stop working.
 *
 * @param list<int> $ids
 * @return array{changed:int, skipped:int, run:string}
 */
function emailReverifyApply(\mysqli $db, array $ids, int $actingUserId): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
    $run = EMAIL_REVERIFY_RUN_PREFIX . gmdate('YmdHis') . '_' . bin2hex(random_bytes(3));

    return emailDbRetry($db, static function () use ($db, $ids, $actingUserId, $run): array {
        $done = [];
        foreach ($ids as $id) {
            if ($id === $actingUserId) {
                continue;
            }
            $stmt = $db->prepare(
                "SELECT Email FROM tblUsers
                  WHERE Id = ? AND EmailVerified = 1 AND Email <> '' AND Status <> 'deleted' FOR UPDATE"
            );
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_row();
            $stmt->close();
            if ($row === null || (emailReverifyProof($db, $id)[$id] ?? false)) {
                continue;
            }
            $email = (string)$row[0];

            $stmt = $db->prepare('UPDATE tblUsers SET EmailVerified = 0 WHERE Id = ? AND Email = ?');
            $stmt->bind_param('is', $id, $email);
            $stmt->execute();
            $stmt->close();

            emailDiscardUnusedLinks($db, $id);
            $stmt = $db->prepare('UPDATE tblEmailLoginTokens SET Used = 1 WHERE Used = 0 AND (UserId = ? OR Email = ?)');
            $stmt->bind_param('is', $id, $email);
            $stmt->execute();
            $stmt->close();

            $done[] = ['id' => $id, 'h' => hash('sha256', mb_strtolower($email))];
        }

        foreach (array_chunk($done, EMAIL_REVERIFY_CHUNK) as $n => $chunk) {
            $key   = $run . '_' . $n;
            $value = json_encode($chunk, JSON_THROW_ON_ERROR);
            $note  = 'Accounts marked unverified by /manage/email-reverify; used to undo that run.';
            $stmt  = $db->prepare('INSERT INTO tblAppSettings (SettingKey, SettingValue, Description) VALUES (?, ?, ?)');
            $stmt->bind_param('sss', $key, $value, $note);
            $stmt->execute();
            $stmt->close();
        }

        return ['changed' => count($done), 'skipped' => count($ids) - count($done), 'run' => $done === [] ? '' : $run];
    });
}

/** @return array<string, int> run name => how many accounts it changed */
function emailReverifyRuns(\mysqli $db): array
{
    $runs = [];
    $res  = $db->query(
        "SELECT SettingKey, SettingValue FROM tblAppSettings
          WHERE SettingKey LIKE 'email\\_reverify\\_run\\_%' ORDER BY SettingKey DESC"
    );
    while ($row = $res->fetch_assoc()) {
        $run        = preg_replace('/_\d+$/', '', (string)$row['SettingKey']);
        $runs[$run] = ($runs[$run] ?? 0) + count((array)json_decode((string)$row['SettingValue'], true));
    }
    $res->close();
    return $runs;
}

/**
 * Take one account out of the stored runs, as part of erasing it. Runs inside
 * the caller's transaction; a run left with no accounts is removed.
 */
function emailReverifyForgetAccount(\mysqli $db, int $userId): void
{
    $res = $db->query(
        "SELECT SettingKey, SettingValue FROM tblAppSettings
          WHERE SettingKey LIKE 'email\\_reverify\\_run\\_%' FOR UPDATE"
    );
    $rows = $res->fetch_all(MYSQLI_ASSOC);
    $res->close();

    foreach ($rows as $row) {
        $entries = (array)json_decode((string)$row['SettingValue'], true);
        $left    = array_values(array_filter($entries, static fn($e): bool => (int)($e['id'] ?? 0) !== $userId));
        if (count($left) === count($entries)) {
            continue;
        }
        $key = (string)$row['SettingKey'];
        if ($left === []) {
            $stmt = $db->prepare('DELETE FROM tblAppSettings WHERE SettingKey = ?');
            $stmt->bind_param('s', $key);
        } else {
            $value = json_encode($left, JSON_THROW_ON_ERROR);
            $stmt  = $db->prepare('UPDATE tblAppSettings SET SettingValue = ? WHERE SettingKey = ?');
            $stmt->bind_param('ss', $value, $key);
        }
        $stmt->execute();
        $stmt->close();
    }
}

/**
 * Put one run back. Only an account still unverified and still on the same
 * address is restored, so running this twice changes nothing more.
 */
function emailReverifyUndo(\mysqli $db, string $run): int
{
    if (!preg_match('/^' . EMAIL_REVERIFY_RUN_PREFIX . '\d{14}_[0-9a-f]{6}$/', $run)) {
        return 0;
    }
    return emailDbRetry($db, static function () use ($db, $run): int {
        $like = str_replace('_', '\\_', $run) . '\\_%';
        $stmt = $db->prepare('SELECT SettingValue FROM tblAppSettings WHERE SettingKey LIKE ?');
        $stmt->bind_param('s', $like);
        $stmt->execute();
        $chunks = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $restored = 0;
        foreach ($chunks as $chunk) {
            foreach ((array)json_decode((string)$chunk['SettingValue'], true) as $entry) {
                $id   = (int)($entry['id'] ?? 0);
                $stmt = $db->prepare("SELECT Email FROM tblUsers WHERE Id = ? AND EmailVerified = 0 AND Status <> 'deleted' FOR UPDATE");
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_row();
                $stmt->close();
                if ($row === null || !hash_equals((string)($entry['h'] ?? ''), hash('sha256', mb_strtolower((string)$row[0])))) {
                    continue;
                }
                $stmt = $db->prepare('UPDATE tblUsers SET EmailVerified = 1 WHERE Id = ?');
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $restored += $stmt->affected_rows;
                $stmt->close();
            }
        }
        return $restored;
    });
}
