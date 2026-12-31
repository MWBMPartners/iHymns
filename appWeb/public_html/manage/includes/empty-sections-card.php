<?php

declare(strict_types=1);

/**
 * iHymns — the "Empty copies of sections" card on Database setup (#2506, D-224)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: the card counts the songs with an empty copy of a verse or chorus and
 * lists them. Pressing the button backs the database up first, then removes
 * only what was listed. If the backup fails, nothing is removed.
 *
 * @see appWeb/public_html/includes/empty_section_cleanup.php  decides what may be removed
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'empty_section_cleanup.php';

/** How many songs' rows the card lists; the rest are counted and still removed. */
const EMPTY_SECTIONS_CARD_ROWS = 200;

/**
 * Make a backup with the same script as "Run Backup". It removes no older
 * backup. Returns the file name; throws when no backup was made.
 */
function emptySectionsBackup(string $sqlDir): string
{
    if (!defined('IHYMNS_SETUP_DASHBOARD')) {
        define('IHYMNS_SETUP_DASHBOARD', true);   /* backup.php then sends no headers of its own */
    }
    $_noPrune = true;
    $finalFile = null;
    ob_start();   /* its progress list is not shown here */
    try {
        $script = $sqlDir . DIRECTORY_SEPARATOR . 'backup.php';
        if (!is_file($script)) {
            throw new \RuntimeException('the backup script is missing.');
        }
        require $script;
    } finally {
        ob_end_clean();
    }
    if (!is_string($finalFile) || !is_file($finalFile)) {
        throw new \RuntimeException('no backup file was written.');
    }
    return basename($finalFile);
}

/**
 * Back up, then remove what was shown. The caller has checked the sign-in,
 * the permissions and the form code.
 *
 * @return array{ok:bool,message:string}
 */
function emptySectionsCardAction(\mysqli $db, string $shownFingerprint, string $sqlDir): array
{
    @set_time_limit(0);
    @ignore_user_abort(true);
    try {
        $scan = emptySectionScan($db);
        if ($scan['remove'] === []) {
            return ['ok' => true, 'message' => 'There is nothing to remove.'];
        }
        if (!hash_equals($scan['fingerprint'], $shownFingerprint)) {
            return ['ok' => false, 'message' => 'The list has changed since it was shown, so nothing was removed. Check the new list and try again.'];
        }
        try {
            $backup = emptySectionsBackup($sqlDir);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'The backup did not complete, so nothing was removed: ' . $e->getMessage()];
        }
        $done = emptySectionRemove($db, $shownFingerprint);
    } catch (\Throwable $e) {
        error_log('[empty-sections] ' . $e->getMessage());
        logActivity('setup.empty_sections.run', 'database', '', ['error' => $e->getMessage()], 'error');
        return ['ok' => false, 'message' => 'It stopped with an error. Songs already done stay done; check the list and run it again. ' . $e->getMessage()];
    }
    logActivity('setup.empty_sections.run', 'database', '', $done + ['backup' => $backup]);
    return ['ok' => true, 'message' => "Removed {$done['sections']} empty section(s) from {$done['songs']} song(s). Backup made first: {$backup}."];
}

/** Draw the card. Looking changes nothing. */
function emptySectionsCardRender(\mysqli $db, string $csrf, ?array $result): void
{
    $e = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    try {
        $scan = emptySectionScan($db);
    } catch (\Throwable $error) {
        error_log('[empty-sections] could not count: ' . $error->getMessage());
        $scan = null;
    }
    $list = static function (array $rows) use ($e): void {
        echo '<ul class="small mb-2">';
        foreach (array_slice($rows, 0, EMPTY_SECTIONS_CARD_ROWS) as $row) {
            echo '<li>' . $e($row['songId'] . ' · ' . $row['title']) . ': ' . $e(ucfirst($row['type']) . ' ' . $row['number']) . '</li>';
        }
        if (count($rows) > EMPTY_SECTIONS_CARD_ROWS) {
            echo '<li>and ' . (count($rows) - EMPTY_SECTIONS_CARD_ROWS) . ' more</li>';
        }
        echo '</ul>';
    };
    ?>
    <div class="col-12" id="empty-sections">
        <div class="card bg-body-tertiary border-secondary h-100">
            <div class="card-body">
                <h5 class="card-title">Empty copies of sections</h5>
                <p class="card-text text-secondary small">
                    An old fault in merging duplicate songs gave some songs a second verse or chorus heading with no words.
                    This removes such a heading only when another section of the same song has the same name, number and
                    place, has words, and the empty one holds nothing of its own. A backup is made first.
                </p>
                <?php if ($result !== null): ?>
                    <div class="alert <?= $result['ok'] ? 'alert-success' : 'alert-danger' ?> small" role="status"><?= $e($result['message']) ?></div>
                <?php endif; ?>
                <?php if ($scan === null): ?>
                    <p class="small mb-0">The songs could not be checked. The reason is in the server's error log.</p>
                <?php else: ?>
                    <p class="mb-2"><strong><?= (int)$scan['songs'] ?></strong> song(s) have an empty copy that can be removed
                        (<?= count($scan['remove']) ?> section(s)).</p>
                    <?php if ($scan['remove'] !== []): ?>
                        <details class="mb-2"><summary>What would be removed</summary><?php $list($scan['remove']); ?></details>
                    <?php endif; ?>
                    <?php if ($scan['kept'] !== []): ?>
                        <details class="mb-2"><summary><?= count($scan['kept']) ?> empty section(s) that are kept, because they hold something of their own</summary>
                            <p class="small mb-1">For example old words that differ. Check these in the song editor.</p><?php $list($scan['kept']); ?></details>
                    <?php endif; ?>
                    <?php if ($scan['remove'] !== []): ?>
                        <form method="post" action="#empty-sections" data-unsaved="off" data-unsaved-reason="Clean-up action: no record fields to lose"
                              data-confirm="Back up the database, then remove the listed empty sections?" data-confirm-label="Back up and remove">
                            <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
                            <input type="hidden" name="action" value="remove-empty-sections">
                            <input type="hidden" name="shown" value="<?= $e($scan['fingerprint']) ?>">
                            <button type="submit" class="btn btn-outline-warning btn-action">Back up, then remove</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php
}
