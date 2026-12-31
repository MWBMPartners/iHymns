<?php

declare(strict_types=1);

/**
 * iHymns — every erasure is noted outside the database (#2491)
 * ============================================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: whatever erases an account must also note it, or a restore of an older
 * backup would bring it back. The list of places that erase is found in the
 * code, not typed here. The behaviour itself is checked with a real database in
 * test-backup-restore-roundtrip-db.php.
 *
 * DB-free.  php tests/php/test-account-erasure-record.php
 */

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$repo = dirname(__DIR__, 2);
/** A file's code without its comments. */
$code = static function (string $path): string {
    $out = '';
    foreach (token_get_all((string)file_get_contents($path)) as $token) {
        if (!is_array($token)) { $out .= $token; }
        elseif ($token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT) { $out .= $token[1]; }
    }
    return $out;
};

$callers = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb/public_html', FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if ($file->getExtension() !== 'php' || $file->getFilename() === 'account_erasure_record.php') { continue; }
    if (preg_match('/(?<!function )\baccountErase\(\s*\$/', $code($file->getPathname())) === 1) {
        $callers[] = $file->getPathname();
    }
}
chk('the places that erase an account were found', count($callers) >= 3, (string)count($callers));
foreach ($callers as $path) {
    $text = $code($path);
    chk(basename($path) . ' notes the account after erasing it',
        preg_match('/\baccountErase\(\s*\$.*\baccountErasureRemember\(\$/s', $text) === 1);
}

require $repo . '/appWeb/public_html/includes/account_erasure_record.php';
$dir = sys_get_temp_dir() . '/ihymns-erasure-' . getmypid();
mkdir($dir, 0700);
chk('no record yet is an empty record', accountErasureRecorded($dir) === []);
file_put_contents($dir . '/erased-accounts.txt', "7 100\n7 200\nnot a line\n8 300\n");
chk('reads each number with its creation times', accountErasureRecorded($dir) === [7 => [100 => true, 200 => true], 8 => [300 => true]]);
chk('and counts the lines it cannot read', accountErasureUnreadableLines($dir) === 1);
unlink($dir . '/erased-accounts.txt');
rmdir($dir);

$privacy = (string)file_get_contents($repo . '/appWeb/public_html/includes/pages/privacy.php');
chk('the privacy page says what is noted', str_contains((string)preg_replace('/\s+/', ' ', $privacy), 'we note its account number and the time it was made (nothing else)'));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
