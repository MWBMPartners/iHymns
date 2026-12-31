<?php

declare(strict_types=1);

/**
 * iHymns — the "Backup encryption" card on /manage/setup-database (#2521)
 * =====================================================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: shows whether backups are encrypted, lets a global administrator see
 * the recovery key (after typing their password again), turn encryption on or
 * off, and encrypt the older unencrypted backups after seeing the list (D-218).
 *
 * The page (setup-database.php) checks the token and the role and names each
 * action; the work is here and in appWeb/.sql/lib/backup-crypto.php. The
 * recovery key is never logged, emailed or stored by any of it.
 *
 * Needs lib/db-dump.php loaded (which loads backup-crypto.php).
 *
 * @see docs/plans/backup-encryption-2521.md
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/** How many letters of the end of the recovery key must be typed to show it was saved. */
const IHYMNS_BACKUP_KEY_END = 8;

/** One line in the activity log. Never any key. Best effort. */
function backupEncryptionLog(string $what, array $details = []): void
{
    if (function_exists('logActivity')) {
        try {
            logActivity($what, 'backup', '', $details);
        } catch (\Throwable $e) {
            /* the log only */
        }
    }
}

/**
 * The signed-in person's password, typed again: five wrong tries in 15 minutes
 * locks this out. Returns why not, or null when it is right.
 */
function backupEncryptionPasswordRefusal(\mysqli $db, int $userId, #[\SensitiveParameter] string $password, string $ip): ?string
{
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'rate_limit.php';
    if (!checkRateLimit('backup_recovery_key', $ip, 5, 900, false, $userId)) {
        return 'Too many wrong passwords. Wait 15 minutes.';
    }
    $stmt = $db->prepare('SELECT `PasswordHash` FROM `tblUsers` WHERE `Id` = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $hash = (string)($stmt->get_result()->fetch_row()[0] ?? '');
    $stmt->close();
    if ($hash === '') {
        return 'This account has no password. Set one in your account settings first.';
    }
    if (!password_verify($password, $hash)) {
        recordRateLimitHit('backup_recovery_key', rateLimitKey($ip, $userId), false);
        backupEncryptionLog('backup.recovery_key_refused');
        return 'That password is not right.';
    }
    return null;
}

/**
 * What the card shows.
 *
 * @return array{on: bool, supported: bool, keyId: ?string, problem: ?string, savedKeyCurrent: bool, plain: list<string>}
 */
function backupEncryptionState(string $backupDir, string $keyFile): array
{
    $mark = ihymnsBackupSwitchRead($backupDir);
    $supported = ihymnsBackupEncryptionSupported();
    $master = ihymnsBackupMasterKeys($keyFile);
    $problem = null;
    if (!$supported) {
        $problem = 'This server cannot encrypt: PHP\'s sodium or zlib is missing.';
    } elseif ($master === null) {
        $problem = 'There is no usable master key file (.auth/secrets_master_key.php). The Secret encryption panel on this page says how to add one.';
    }
    $current = $master === null ? null : ihymnsBackupKeyFromMaster($master['keys'][$master['active']]);
    return [
        'on'              => $mark !== null,
        'supported'       => $supported,
        'keyId'           => $master['active'] ?? null,
        'problem'         => $problem,
        'savedKeyCurrent' => $mark !== null && $current !== null && ($mark['check'] ?? null) === ihymnsBackupKeyCheck($current),
        'plain'           => ihymnsBackupPlainFiles($backupDir),
    ];
}

/**
 * Delete one backup, whose name the caller has already checked. It takes the
 * restore lock first, so no file goes while a restore is using the folder, and
 * changes nothing when that cannot be known (#2540).
 *
 * @param null|callable(): \mysqli $connect null when no database is set up, so no restore can run
 * @return string '' when the file was deleted, otherwise why it was not
 */
function backupDeleteFile(string $backupDir, string $name, ?callable $connect): string
{
    $lock = null;
    if ($connect !== null) {
        try {
            $lock = $connect();
            if ((int)$lock->query("SELECT GET_LOCK(CONCAT('ihymns_restore_', MD5(LOWER(DATABASE()))), 0)")->fetch_row()[0] !== 1) {
                return 'A restore is running, so nothing has been deleted. Try again when it has finished.';
            }
        } catch (\Throwable $e) {
            error_log('[backup-delete] ' . $e->getMessage());
            return 'The database cannot be reached, so it is not known whether a restore is running. Nothing has been deleted.';
        }
    }
    try {
        $refusal = ihymnsBackupDeleteRefusal($backupDir, $name);
        if ($refusal !== null) {
            return $refusal;
        }
        return @unlink($backupDir . DIRECTORY_SEPARATOR . $name) ? '' : 'Could not delete the backup file (check filesystem permissions).';
    } finally {
        $lock?->close();
    }
}

/**
 * Carry out one of the card's actions, and record a refusal as a failed request.
 *
 * @param array<string, mixed> $post
 * @param callable(): \mysqli $connect a NEW database connection
 * @return array{message: string, error: string, recovery: ?array{text: string, keyId: string}}
 */
function backupEncryptionAction(
    string $action,
    #[\SensitiveParameter] array $post,
    int $userId,
    string $username,
    string $backupDir,
    string $keyFile,
    string $databaseName,
    callable $connect,
    string $ip
): array {
    $answer = backupEncryptionPerform($action, $post, $userId, $username, $backupDir, $keyFile, $databaseName, $connect, $ip);
    if ($answer['error'] !== '' && function_exists('activityLogOutcome')) {
        activityLogOutcome('failure', 'refused');   /* the page itself answers 200 */
    }
    return $answer;
}

/**
 * The work behind backupEncryptionAction().
 *
 * @param array<string, mixed> $post
 * @param callable(): \mysqli $connect
 * @return array{message: string, error: string, recovery: ?array{text: string, keyId: string}}
 */
function backupEncryptionPerform(
    string $action,
    #[\SensitiveParameter] array $post,
    int $userId,
    string $username,
    string $backupDir,
    string $keyFile,
    string $databaseName,
    callable $connect,
    string $ip
): array {
    $out = ['message' => '', 'error' => '', 'recovery' => null];
    $text = static fn(string $name): string => is_string($post[$name] ?? null) ? $post[$name] : '';
    try {
        if ($action === 'backup-encryption-off') {
            $refusal = backupEncryptionPasswordRefusal($connect(), $userId, $text('password'), $ip);
            if ($refusal !== null) {
                $out['error'] = $refusal;
                return $out;
            }
            ihymnsBackupSwitchOff($backupDir);
            backupEncryptionLog('backup.encryption_off');
            $out['message'] = 'Backup encryption is off. New backups are not encrypted. Encrypted backups you already have still need the key.';
            return $out;
        }

        /* Everything else needs a server that can encrypt and a usable key. */
        $state = backupEncryptionState($backupDir, $keyFile);
        if ($state['problem'] !== null) {
            $out['error'] = $state['problem'];
            return $out;
        }
        $master = ihymnsBackupMasterKeys($keyFile);
        $keyId = $master['active'];
        $key = ihymnsBackupKeyFromMaster($master['keys'][$keyId]);

        if ($action === 'backup-recovery-key') {
            $refusal = backupEncryptionPasswordRefusal($connect(), $userId, $text('password'), $ip);
            if ($refusal !== null) {
                $out['error'] = $refusal;
                return $out;
            }
            backupEncryptionLog('backup.recovery_key_shown', ['keyId' => $keyId]);
            $out['recovery'] = ['text' => ihymnsBackupRecoveryText($key), 'keyId' => $keyId];
            return $out;
        }

        if ($action === 'backup-encryption-on') {
            $typed = strtolower(str_replace(['-', ' '], '', $text('key_end')));
            if (strlen($typed) !== IHYMNS_BACKUP_KEY_END || !hash_equals(substr(bin2hex($key), -IHYMNS_BACKUP_KEY_END), $typed)) {
                $out['error'] = 'Those are not the last ' . IHYMNS_BACKUP_KEY_END . ' characters of the recovery key, so nothing has been changed.';
                return $out;
            }
            if (!$state['on']) {
                /* A real backup, encrypted and read back, before the switch goes on. */
                @set_time_limit(0);
                if (!is_dir($backupDir)) {
                    @mkdir($backupDir, 0755, true);
                }
                $db = $connect();
                $made = ihymnsDumpMakeFile($db, $databaseName, $backupDir, date('Ymd-His'), static function (): void {
                }, ['keyId' => $keyId, 'key' => $key]);
                $db->close();
                $message = 'Backup encryption is on. A first encrypted backup was made and read back: ' . basename($made['path']) . '.';
            } else {
                $message = 'Recorded: the recovery key you saved is the current one.';
            }
            ihymnsBackupSwitchOn($backupDir, $keyId, $key, $username);
            $out['message'] = $message;   /* only once the switch is really written */
            backupEncryptionLog('backup.encryption_on', ['keyId' => $keyId]);
            return $out;
        }

        if ($action === 'backup-encrypt-old') {
            if (!$state['on']) {
                $out['error'] = 'Turn encryption on first.';
                return $out;
            }
            /* D-217: no plain file is removed while the key that would open its copy is not saved. */
            /* Compared with the very key about to be used, not with a second reading of the key file. */
            if ((ihymnsBackupSwitchRead($backupDir)['check'] ?? null) !== ihymnsBackupKeyCheck($key)) {
                $out['error'] = 'Save the current recovery key and confirm it first. Nothing has been changed.';
                return $out;
            }
            if ($text('confirm_word') !== 'ENCRYPT') {
                $out['error'] = 'The word ENCRYPT was not typed, so nothing has been changed.';
                return $out;
            }
            $names = array_values(array_filter((array)($post['files'] ?? []), 'is_string'));
            /* The restore lock, so no file is removed while a restore is reading it. */
            $lock = $connect();
            $lock->query('SET SESSION wait_timeout = 28800');   /* it sits idle while the files are read */
            if ((int)$lock->query("SELECT GET_LOCK(CONCAT('ihymns_restore_', MD5(LOWER(DATABASE()))), 0)")->fetch_row()[0] !== 1) {
                $out['error'] = 'A restore is running. Nothing has been changed.';
                return $out;
            }
            @set_time_limit(0);
            ignore_user_abort(true);
            $held = static fn(): bool => (int)$lock->query(
                "SELECT IS_USED_LOCK(CONCAT('ihymns_restore_', MD5(LOWER(DATABASE())))) = CONNECTION_ID()"
            )->fetch_row()[0] === 1;
            $result = ihymnsBackupEncryptPlain($backupDir, $names, ['keyId' => $keyId, 'key' => $key], $held);
            $lock->close();
            backupEncryptionLog('backup.encrypt_old', ['encrypted' => array_keys($result['done']), 'failed' => array_keys($result['failed'])]);
            if ($result['done'] !== []) {
                $out['message'] = count($result['done']) . ' backup(s) encrypted, checked, and the unencrypted copies deleted.';
            }
            foreach ($result['failed'] as $name => $why) {
                $out['error'] .= ($out['error'] === '' ? 'Left as they were: ' : '; ') . basename((string)$name) . ' (' . $why . ')';
            }
            return $out;
        }
        $out['error'] = 'Unknown action.';
    } catch (\Throwable $e) {
        error_log('[backup-encryption] ' . $e->getMessage());
        /* Our own refusals are written for people; anything else stays in the server's log. */
        $out['error'] = $e instanceof IhymnsDumpError
            ? 'That did not work: ' . $e->getMessage()
            : 'That did not work. The details are in the server\'s error log.';
    }
    return $out;
}

/**
 * The card.
 *
 * @param array{message: string, error: string, recovery: ?array{text: string, keyId: string}}|null $result
 */
function backupEncryptionRender(string $backupDir, string $keyFile, string $csrf, ?array $result): void
{
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $state = backupEncryptionState($backupDir, $keyFile);
    $open = static function (string $action) use ($h, $csrf): void {
        echo '<form data-unsaved="off" data-unsaved-reason="Backup encryption action: no record fields to lose" action="" method="post" class="mb-3">'
            . '<input type="hidden" name="csrf_token" value="' . $h($csrf) . '">'
            . '<input type="hidden" name="action" value="' . $h($action) . '">';
    };
    ?>
    <div class="col-md-6">
        <div class="card bg-body-tertiary border-secondary h-100" id="backup-encryption">
            <div class="card-body">
                <h5 class="card-title">Backup encryption</h5>
                <p class="card-text small">
                    <?php if (!$state['on']): ?>
                        <span class="badge text-bg-secondary">Not encrypted</span>
                        New backups can be read by anyone who gets a copy of the file.
                    <?php elseif ($state['problem'] === null): ?>
                        <span class="badge text-bg-success">Encrypted</span>
                        New backups can only be opened with this server's key or the recovery key.
                    <?php else: ?>
                        <span class="badge text-bg-danger">Backups are failing</span>
                        Encryption is on but cannot be done, so no backup is made, and updates and restores
                        that need one stop.
                    <?php endif; ?>
                </p>
                <?php if ($state['problem'] !== null): ?>
                    <div class="alert alert-warning py-2 small" role="alert"><?= $h($state['problem']) ?></div>
                <?php endif; ?>
                <?php if ($result !== null && $result['message'] !== ''): ?>
                    <div class="alert alert-success py-2 small" role="status"><?= $h($result['message']) ?></div>
                <?php endif; ?>
                <?php if ($result !== null && $result['error'] !== ''): ?>
                    <div class="alert alert-danger py-2 small" role="alert"><?= $h($result['error']) ?></div>
                <?php endif; ?>
                <?php if ($result !== null && $result['recovery'] !== null): ?>
                    <div class="alert alert-info py-2 small" role="status">
                        <strong>Recovery key</strong> (master key "<?= $h($result['recovery']['keyId']) ?>"):
                        <code class="d-block user-select-all text-break my-1"><?= $h($result['recovery']['text']) ?></code>
                        Save it in your password manager, and keep a second copy somewhere else safe. It opens
                        backups. It is not shown again until you ask.
                    </div>
                <?php endif; ?>
                <?php $unusable = ihymnsBackupProblemFiles($backupDir); ?>
                <?php if ($unusable !== []): ?>
                    <div class="alert alert-warning py-2 small" role="status">
                        <strong>Files in the backups folder that cannot be used as they are:</strong>
                        <ul class="mb-0">
                            <?php foreach ($unusable as $name => $why): ?>
                                <li><code><?= $h($name) ?></code>: <?= $h($why) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
                <p class="small text-secondary">
                    If this server's key and the recovery key are both lost, encrypted backups can never be opened.
                    Encryption covers the backup files this page makes and keeps. It does not cover the hosting
                    company's own database copies, files already downloaded before now, or other files on the server.
                </p>

                <?php if ($state['problem'] === null): ?>
                    <?php $open('backup-recovery-key'); ?>
                        <label class="form-label small mb-1" for="backup-key-password">Show the recovery key (type your password again):</label>
                        <div class="d-flex gap-2 flex-wrap">
                            <input type="password" name="password" id="backup-key-password" required autocomplete="current-password"
                                   class="form-control form-control-sm" style="flex:1 1 180px">
                            <button type="submit" class="btn btn-sm btn-outline-info">Show recovery key</button>
                        </div>
                    </form>

                    <?php if (!$state['on'] || !$state['savedKeyCurrent']): ?>
                        <?php if ($state['on']): ?>
                            <div class="alert alert-warning py-2 small" role="alert">
                                The master key has changed since the recovery key was saved. The saved key does not open
                                backups made now. Show the recovery key, save it, and confirm it below. Keep the old one too.
                            </div>
                        <?php else: ?>
                            <p class="small text-secondary mb-1">
                                Turn this on only when every site sharing the backups has this version: an older
                                version writes unencrypted files and does not list encrypted ones.
                            </p>
                        <?php endif; ?>
                        <?php $open('backup-encryption-on'); ?>
                            <label class="form-label small mb-1" for="backup-key-end">
                                Type the last <?= IHYMNS_BACKUP_KEY_END ?> characters of the recovery key, to show you saved it:
                            </label>
                            <div class="d-flex gap-2 flex-wrap">
                                <input type="text" name="key_end" id="backup-key-end" required autocomplete="off" spellcheck="false"
                                       class="form-control form-control-sm" style="flex:1 1 180px">
                                <button type="submit" class="btn btn-sm btn-success">
                                    <?= $state['on'] ? 'Confirm saved key' : 'Turn encryption on' ?>
                                </button>
                            </div>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if ($state['on']): ?>
                    <?php if ($state['plain'] !== [] && $state['savedKeyCurrent'] && $state['problem'] === null): ?>
                        <hr class="my-2">
                        <p class="small mb-1">
                            <strong><?= count($state['plain']) ?> unencrypted backup(s)</strong> are still on the server. For each
                            one below, an encrypted copy is made and checked to hold exactly the same, and only then the
                            unencrypted file is deleted. Files not listed here are not touched.
                        </p>
                        <?php $open('backup-encrypt-old'); ?>
                            <ul class="small mb-2" style="max-height:10rem;overflow:auto">
                                <?php foreach ($state['plain'] as $name): ?>
                                    <li><code><?= $h($name) ?></code><input type="hidden" name="files[]" value="<?= $h($name) ?>"></li>
                                <?php endforeach; ?>
                            </ul>
                            <div class="d-flex gap-2 flex-wrap">
                                <input type="text" name="confirm_word" required autocomplete="off" class="form-control form-control-sm"
                                       aria-label="To encrypt these files, type ENCRYPT" placeholder="Type ENCRYPT" style="flex:1 1 140px">
                                <button type="submit" class="btn btn-sm btn-outline-warning">Encrypt these and delete the unencrypted copies</button>
                            </div>
                        </form>
                    <?php endif; ?>
                    <hr class="my-2">
                    <?php $open('backup-encryption-off'); ?>
                        <label class="form-label small mb-1" for="backup-off-password">Turn encryption off (type your password again):</label>
                        <div class="d-flex gap-2 flex-wrap">
                            <input type="password" name="password" id="backup-off-password" required autocomplete="current-password"
                                   class="form-control form-control-sm" style="flex:1 1 180px">
                            <button type="submit" class="btn btn-sm btn-outline-danger">Turn off</button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php
}
