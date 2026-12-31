<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns — open an encrypted backup with its recovery key (#2521)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: turns an encrypted backup file back into plain SQL, so it can be read
 * or loaded somewhere else. It needs no database and no server key: only the
 * file and the recovery key.
 *
 * The WHOLE file is proved first (nothing changed, removed or added). Only then
 * is anything written, so a spoilt file or a wrong key writes nothing at all.
 *
 * USAGE (command line only):
 *   php appWeb/.sql/decrypt-backup.php FILE.sql.gz.enc --key-file=PATH --out=FILE.sql
 *   php appWeb/.sql/decrypt-backup.php FILE.sql.gz.enc --key-file=PATH > FILE.sql
 *
 * PATH is a text file holding the recovery key (lines starting # are ignored).
 * The key is never taken as an argument, so it stays out of the command history.
 * --out makes a new file only its owner can read, and never replaces one.
 * The result is the whole database, unencrypted: delete it when finished.
 *
 * @see docs/plans/backup-encryption-2521.md
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Command line only.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'db-dump.php';

$_decryptFail = static function (string $message): never {
    fwrite(STDERR, 'ERROR: ' . $message . PHP_EOL);
    if (function_exists('activityLogOutcome')) {
        activityLogOutcome('error', 'script_error');
    }
    exit(1);
};

$file = null;
$keyPath = null;
$outPath = null;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--key-file=')) {
        $keyPath = substr($argument, 11);
    } elseif (str_starts_with($argument, '--out=')) {
        $outPath = substr($argument, 6);
    } elseif (str_starts_with($argument, '--') || $file !== null) {
        /* Not repeated back: it may be a key typed by mistake. */
        $_decryptFail('Unknown argument. Use: decrypt-backup.php FILE --key-file=PATH [--out=PATH]');
    } else {
        $file = $argument;
    }
}
if ($file === null || $keyPath === null) {
    $_decryptFail('Use: decrypt-backup.php FILE --key-file=PATH [--out=PATH]');
}
if (!is_file($file) || !is_readable($file)) {
    $_decryptFail('That backup file cannot be read.');
}
if (!ihymnsBackupIsEncrypted($file)) {
    $_decryptFail('That file is not an encrypted iHymns backup.');
}

$made = false;
try {
    $keys = new IhymnsBackupKeys([], ihymnsBackupReadKeyFile($keyPath));
    foreach (ihymnsDumpChunks($file, 65536, $keys) as $_piece) {
        /* the proving pass: nothing is written until every byte has been checked */
    }
    if ($outPath === null) {
        $out = STDOUT;
    } else {
        $oldMask = umask(0177);
        $out = @fopen($outPath, 'xb');
        umask($oldMask);
        if ($out === false) {
            $_decryptFail('The output file cannot be made (it must not exist already).');
        }
        $made = true;
    }
    foreach (ihymnsDumpChunks($file, 65536, $keys) as $piece) {
        /* fwrite, not echo: the data must not pass through anything that reads output. */
        if (fwrite($out, $piece) !== strlen($piece)) {
            throw new IhymnsDumpError('Could not write all of it. Is the disk full?');
        }
    }
    if ($outPath !== null && !fclose($out)) {
        throw new IhymnsDumpError('Could not write all of it. Is the disk full?');
    }
} catch (\Throwable $e) {
    if ($made) {
        @unlink($outPath);
    }
    $_decryptFail($e->getMessage());
}
if ($outPath !== null) {
    fwrite(STDERR, 'Written, unencrypted: ' . $outPath . PHP_EOL);
}
