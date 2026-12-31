<?php
/**
 * Guard: a restore's snapshot never lets backup retention remove the file being restored.
 * Tree-derived from the two scripts' source text; mutation-proven by removing either line.
 */
$root = dirname(__DIR__, 2) . '/appWeb/.sql/';
$restore = file_get_contents($root . 'restore.php');
$backup  = file_get_contents($root . 'backup.php');
$fail = 0;
$check = function (bool $ok, string $what) use (&$fail) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) { $fail++; }
};
$posKeep = strpos($restore, '$_keepBackup = $source;');
$posInc  = strpos($restore, "include __DIR__ . DIRECTORY_SEPARATOR . 'backup.php'");
$check($posKeep !== false && $posInc !== false && $posKeep < $posInc, 'restore names its source before running the snapshot');
$posRet  = strpos($backup, 'ihymnsBackupsToPrune($backups)');
$posSkip = strpos($backup, 'realpath($old) === realpath($_keepBackup)');
$posDel  = strpos($backup, 'unlink($old)');
$check($posRet !== false && $posSkip !== false && $posDel !== false && $posRet < $posSkip && $posSkip < $posDel, 'retention skips the named file before deleting');
echo $fail ? "FAILED\n" : "ALL PASS\n";
exit($fail ? 1 : 0);
