<?php

declare(strict_types=1);

/**
 * iHymns — encrypted backups (#2521)
 * ==================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: make keys, lock backup files with them, then try every way of spoiling
 * a file and make sure it is refused. Also: with encryption switched on and no
 * key, no unencrypted backup may be written anywhere. No database is needed
 * (the round trip through a real one is in test-backup-restore-roundtrip-db).
 *
 *   php tests/php/test-backup-encryption.php
 *
 * @see appWeb/.sql/lib/backup-crypto.php
 */

$repo = dirname(__DIR__, 2);
require_once $repo . '/appWeb/.sql/lib/db-dump.php';
require_once $repo . '/appWeb/public_html/includes/secret_crypto.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}
/** The message a refused action threw, or null when it was accepted. */
function refused(callable $action): ?string
{
    try { $action(); } catch (IhymnsDumpError $e) { return $e->getMessage(); }
    return null;
}

if (!ihymnsBackupEncryptionSupported()) {
    echo "  SKIP  no sodium here - NOT RUN. This is a gap, not a pass.\n";
    exit(0);
}

$dir = sys_get_temp_dir() . '/ihymns-enc-' . getmypid();
$site = $dir . '/site/appWeb';
$backups = $site . '/data_share/backups';
foreach ([$backups, $site . '/.auth', $site . '/.sql/lib'] as $d) { mkdir($d, 0700, true); }
register_shutdown_function(static function () use ($dir): void {
    $remove = static function (string $d) use (&$remove): void {
        foreach (scandir($d) as $n) {
            if ($n === '.' || $n === '..') { continue; }
            $p = $d . '/' . $n;
            if (is_dir($p)) { $remove($p); } else { unlink($p); }
        }
        rmdir($d);
    };
    $remove($dir);
});

/* Marker values: they must never turn up anywhere but where they were put. */
$masterHex = hash('sha256', 'ihymns test master key one');
$otherHex  = hash('sha256', 'ihymns test master key two');
$keyFile = $site . '/.auth/secrets_master_key.php';
$writeKeys = static function (string $active, array $keys) use ($keyFile): void {
    file_put_contents($keyFile, "<?php\nreturn " . var_export(['active' => $active, 'keys' => $keys], true) . ";\n");
    if (function_exists('opcache_invalidate')) { opcache_invalidate($keyFile, true); }
};
$writeKeys('k1', ['k1' => $masterHex]);

$key = ihymnsBackupKeyFromMaster($masterHex);
$enc = ['keyId' => 'k1', 'key' => $key];
$server = static fn(?string $given = null): IhymnsBackupKeys => IhymnsBackupKeys::fromServer($keyFile, $given);

echo "keys\n";
chk('the backup key is not the master key, and each master key gives its own', strlen($key) === 32 && bin2hex($key) !== $masterHex
    && ihymnsBackupKeyFromMaster($otherHex) !== $key);
$text = ihymnsBackupRecoveryText($key);
chk('the recovery key reads back, with or without its dashes, in capitals too', ihymnsBackupParseRecoveryKey($text) === $key
    && ihymnsBackupParseRecoveryKey(' ' . strtoupper(str_replace('-', ' ', $text)) . "\n") === $key
    && ihymnsBackupParseRecoveryKey('short') === null && ihymnsBackupParseRecoveryKey($text . 'ab') === null);
$cases = [
    'good' => ['active' => 'k1', 'keys' => ['k1' => $masterHex, 'k2' => $otherHex]],
    'active missing' => ['keys' => ['k1' => $masterHex, 'k2' => $otherHex]],
    'active wrong' => ['active' => 'nope', 'keys' => ['k1' => $masterHex]],
    'placeholder' => ['active' => 'k1', 'keys' => ['k1' => str_repeat('0', 64)]],
    'short' => ['active' => 'k1', 'keys' => ['k1' => 'abcd']],
    'not hex' => ['active' => 'k1', 'keys' => ['k1' => str_repeat('zy', 32)]],
    'numeric id' => ['keys' => ['2026' => $masterHex]],
    'colon id' => ['keys' => ['k1:x' => $masterHex]],
    'long id' => ['keys' => [str_repeat('a', 65) => $masterHex]],
    'upper case' => ['keys' => ['k1' => strtoupper($masterHex)]],
    'no keys' => ['active' => 'k1'],
    'not an array' => 'nonsense',
];
$differ = [];
foreach ($cases as $label => $raw) {
    if (ihymnsBackupNormaliseKeys($raw) !== _secretCryptoNormalise($raw)) { $differ[] = $label; }
}
chk('the key file is read by the same rules as includes/secret_crypto.php', $differ === [], implode(', ', $differ));
chk('the key file is the one secret_crypto.php uses', str_ends_with(secretCryptoKeyFilePath(), '.auth/secrets_master_key.php'));
ob_start();
var_dump($server());
print_r($server($key));
$dumped = (string)ob_get_clean();
chk('dumping the key holder shows no key', !str_contains($dumped, $key) && !str_contains($dumped, $masterHex) && !str_contains($dumped, bin2hex($key)));

echo "\nnames\n";
foreach (['ihymns-backup-20260101-101010.sql', 'ihymns-backup-20260101-101010.sql.gz', 'ihymns-backup-20260101-101010-2.sql.gz.enc'] as $n) {
    chk("$n is a backup name", ihymnsBackupNameValid($n));
}
foreach (['ihymns-backup-x.sql', '../ihymns-backup-1.sql', "ihymns-backup-1.sql\n", 'ihymns-backup-1.sql.enc.php', 'ihymns-backup-1.sql.gz.part', 'encryption-on.json', 'ihymns-backup-1.sql.gz.enc.part'] as $n) {
    chk(json_encode($n) . ' is not', !ihymnsBackupNameValid($n));
}

/* A backup with several encrypted pieces: random text does not compress away. */
$sqlText = "-- iHymns Database Backup\n-- Format: 2\nSET NAMES utf8mb4;\nDROP TABLE IF EXISTS `t`;\nCREATE TABLE `t` (`v` text);\n";
$rows = 0;
while (strlen($sqlText) < 400000) {
    $sqlText .= "INSERT INTO `t` (`v`) VALUES\n('" . base64_encode(random_bytes(3000)) . "');\n";
    $rows++;
}
$sqlText .= "SET FOREIGN_KEY_CHECKS = 1;\n-- Rows: t {$rows}\n-- End of backup\n";
$make = static function (string $path, string $sql, array $enc): void {
    $h = fopen($path, 'wb');
    $w = new IhymnsBackupGzipEncryptor(new IhymnsBackupEncryptor($h, $enc['keyId'], $enc['key']));
    foreach (str_split($sql, 7000) as $piece) { $w->write($piece); }
    $w->finish();
    fclose($h);
};
$good = $backups . '/ihymns-backup-20260101-000001.sql.gz.enc';
$make($good, $sqlText, $enc);
$bytes = (string)file_get_contents($good);
$read = static fn(string $path, IhymnsBackupKeys $keys): string => implode('', iterator_to_array(ihymnsDumpChunks($path, 65536, $keys), false));

echo "\nreading\n";
$headLength = 8 + 1 + 1 + 2 + 24;
$full = IHYMNS_BACKUP_PIECE + 17;
chk('the file has several pieces', strlen($bytes) > $headLength + 3 * $full, (string)strlen($bytes));
chk('it holds no readable SQL', !str_contains($bytes, 'CREATE TABLE') && !str_contains($bytes, $key));
chk('the header names the key and no more', ihymnsBackupIsEncrypted($good) && ihymnsBackupKeyIdOf($good) === 'k1');
chk("the server's key opens it", $read($good, $server()) === $sqlText);
chk('and so does the recovery key alone', $read($good, new IhymnsBackupKeys([], $key)) === $sqlText);
chk('the check accepts it', ihymnsDumpCheck($good, 65536, $server())['tables'] === ['t' => $rows]);
chk('a wrong recovery key does not stop the right server key', $read($good, $server(random_bytes(32))) === $sqlText);
$disguised = $backups . '/disguised.sql';
copy($good, $disguised);
chk('it is recognised by its contents, not its name', $read($disguised, $server()) === $sqlText);
unlink($disguised);
chk('the recovery key opens a file of a key id the server does not have', (static function () use ($backups, $make, $sqlText, $otherHex, $read, $server) {
    $k = ihymnsBackupKeyFromMaster($otherHex);
    $p = $backups . '/other.sql.gz.enc';
    $make($p, $sqlText, ['keyId' => 'elsewhere', 'key' => $k]);
    $without = refused(static fn() => $read($p, $server()));
    $ok = $without !== null && str_contains($without, 'elsewhere') && $read($p, new IhymnsBackupKeys([], $k)) === $sqlText;
    unlink($p);
    return $ok;
})());

echo "\nspoilt files are refused\n";
$flip = static function (string $b, int $at): string { $b[$at] = chr(ord($b[$at]) ^ 1); return $b; };
$p1 = $headLength; $p2 = $p1 + $full; $p3 = $p2 + $full;
$spoilt = [
    'the marker changed' => $flip($bytes, 0),
    'the format number changed' => $flip($bytes, 8),
    'the key id length changed' => $flip($bytes, 9),
    'the key id changed' => $flip($bytes, 11),
    'the stream header changed' => $flip($bytes, 14),
    'the first piece changed' => $flip($bytes, $p1 + 100),
    'a middle piece changed' => $flip($bytes, $p2 + 100),
    'the last byte changed' => $flip($bytes, strlen($bytes) - 1),
    'the end removed' => substr($bytes, 0, -5),
    'the last piece removed' => substr($bytes, 0, $p1 + $full * intdiv(strlen($bytes) - $p1 - 1, $full)),
    'cut in the header' => substr($bytes, 0, 20),
    'two pieces swapped' => substr($bytes, 0, $p1) . substr($bytes, $p2, $full) . substr($bytes, $p1, $full) . substr($bytes, $p3),
    'a piece repeated' => substr($bytes, 0, $p2) . substr($bytes, $p1),
    'bytes added after the end' => $bytes . 'x',
    'a second file added after the end' => $bytes . $bytes,
    'nothing but the marker' => IHYMNS_BACKUP_MAGIC,
];
$bad = $backups . '/bad.sql.gz.enc';
foreach ($spoilt as $label => $body) {
    file_put_contents($bad, $body);
    $why = refused(static fn() => ihymnsDumpCheck($bad, 65536, $server()));
    chk($label, $why !== null, 'accepted');
}
file_put_contents($bad, $bytes);
chk('a wrong key', refused(static fn() => ihymnsDumpCheck($bad, 65536, new IhymnsBackupKeys([], random_bytes(32)))) !== null);
chk('no key at all', refused(static fn() => ihymnsDumpCheck($bad)) !== null);
unlink($bad);

echo "\nthe switch\n";
chk('off with no mark', ihymnsBackupEncryptionNow($backups, $keyFile) === null && ihymnsBackupSwitchRead($backups) === null);
ihymnsBackupSwitchOn($backups, 'k1', $key, 'tester');
$now = ihymnsBackupEncryptionNow($backups, $keyFile);
chk('on: new backups use the active key', $now === $enc);
$mark = (string)file_get_contents(ihymnsBackupSwitchPath($backups));
chk('the mark holds no key', !str_contains($mark, bin2hex($key)) && !str_contains($mark, $masterHex) && !str_contains($mark, substr($text, -8))
    && ihymnsBackupSwitchRead($backups)['check'] === ihymnsBackupKeyCheck($key));
file_put_contents(ihymnsBackupSwitchPath($backups), 'garbage');
chk('a damaged mark still means on', ihymnsBackupSwitchRead($backups) === [] && ihymnsBackupEncryptionNow($backups, $keyFile) !== null);
ihymnsBackupSwitchOn($backups, 'k1', $key, 'tester');
$writeKeys('k2', ['k1' => $masterHex, 'k2' => $otherHex]);
chk('a replaced master key: new backups use the new key, old files still open', ihymnsBackupEncryptionNow($backups, $keyFile)['keyId'] === 'k2'
    && $read($good, $server()) === $sqlText);
$writeKeys('k1', ['k1' => $masterHex]);

echo "\nswitched on with no usable key: no backup at all\n";
foreach (['backup.php'] as $f) { copy("$repo/appWeb/.sql/$f", "$site/.sql/$f"); }
foreach (glob("$repo/appWeb/.sql/lib/*.php") as $f) { copy($f, "$site/.sql/lib/" . basename($f)); }
file_put_contents("$site/.auth/db_credentials.php", "<?php\ndefine('DB_HOST','127.0.0.1');define('DB_PORT',1);define('DB_NAME','x');define('DB_USER','x');define('DB_PASS','x');\n");
$run = static function () use ($site): array {
    $p = proc_open([PHP_BINARY, "$site/.sql/backup.php"], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($p), $out];
};
$listing = static fn(): array => array_values(array_diff(scandir($backups), ['.', '..', '.htaccess']));
$before = $listing();
foreach ([
    'missing' => static function () use ($keyFile): void { unlink($keyFile); },
    'damaged' => static function () use ($keyFile): void { file_put_contents($keyFile, "<?php\nreturn ['keys' => ['k1' => 'oops']];\n"); },
] as $label => $spoil) {
    $spoil();
    [$code, $out] = $run();
    chk("key file $label: it fails, says why, and writes nothing (no .part either)", $code === 1 && str_contains($out, 'No unencrypted backup is made')
        && $listing() === $before, $code . ' ' . $out . implode(' ', $listing()));
}
$writeKeys('k1', ['k1' => $masterHex]);
ihymnsBackupSwitchOff($backups);
chk('switching off removes the mark', ihymnsBackupSwitchRead($backups) === null);

echo "\nencrypting the old unencrypted files (D-218)\n";
array_map('unlink', glob("$backups/ihymns-backup-*"));
$plainGz = 'ihymns-backup-20250101-000001.sql.gz';
$plainSql = 'ihymns-backup-20250101-000002.sql';
$damaged = 'ihymns-backup-20250101-000003.sql.gz';
$untold = 'ihymns-backup-20250101-000004.sql.gz';
file_put_contents("$backups/$plainGz", gzencode($sqlText));
file_put_contents("$backups/$plainSql", $sqlText);
file_put_contents("$backups/$damaged", substr((string)gzencode($sqlText), 0, 500));
file_put_contents("$backups/$untold", gzencode('kept'));
foreach ([$plainGz, $plainSql, $damaged] as $n) { touch("$backups/$n", 1_700_000_000); }
chk('the unencrypted files are listed by content', ihymnsBackupPlainFiles($backups) === [$untold, $damaged, $plainSql, $plainGz]);
$originals = ['gz' => (string)file_get_contents("$backups/$plainGz"), 'bad' => (string)file_get_contents("$backups/$damaged")];
$r = ihymnsBackupEncryptPlain($backups, [$plainGz, $plainSql, $damaged, 'ihymns-backup-19990101-000000.sql'], $enc);
chk('the three listed files are converted', array_keys($r['done']) === [$plainGz, $plainSql, $damaged] && count($r['failed']) === 1, json_encode($r));
chk('the plain copies are gone and a file not on the list is left alone', ihymnsBackupPlainFiles($backups) === [$untold] && is_file("$backups/$untold"));
$opened = static fn(string $n): string => implode('', iterator_to_array(ihymnsBackupOpen("$backups/$n", $server()), false));
chk('a compressed file is kept byte for byte', $opened($r['done'][$plainGz]) === $originals['gz']);
chk('even a damaged one is kept byte for byte', $opened($r['done'][$damaged]) === $originals['bad']);
chk('a plain .sql file is compressed, then encrypted', gzdecode($opened($r['done'][$plainSql])) === $sqlText
    && $r['done'][$plainSql] === 'ihymns-backup-20250101-000002.sql.gz.enc');
chk('each copy keeps the date of the original', filemtime("$backups/{$r['done'][$plainGz]}") === 1_700_000_000);
chk('and they restore-check', ihymnsDumpCheck("$backups/{$r['done'][$plainSql]}", 65536, $server())['tables'] === ['t' => $rows]);
/* A run that stopped between making the copy and deleting the original. */
file_put_contents("$backups/$plainGz", $originals['gz']);
$count = count(glob("$backups/ihymns-backup-*"));
$r2 = ihymnsBackupEncryptPlain($backups, [$plainGz], $enc);
chk('a second run uses the checked copy already there', ($r2['done'][$plainGz] ?? '') === $r['done'][$plainGz] && count(glob("$backups/ihymns-backup-*")) === $count - 1, json_encode($r2));
/* A copy that does not match is never trusted, and never written over. */
file_put_contents("$backups/$plainGz", gzencode('different content'));
$r3 = ihymnsBackupEncryptPlain($backups, [$plainGz], $enc);
chk('a copy that does not match is left, and a new one is made', ($r3['done'][$plainGz] ?? '') === 'ihymns-backup-20250101-000001-2.sql.gz.enc'
    && $opened($r['done'][$plainGz]) === $originals['gz'], json_encode($r3));
chk('an existing file is never written over', refused(static fn() => ihymnsBackupEncryptFile("$backups/$untold", "$backups/{$r['done'][$plainGz]}", $enc)) !== null
    && $opened($r['done'][$plainGz]) === $originals['gz'] && is_file("$backups/$untold") && glob("$backups/*.part") === []);

echo "\nan uploaded file\n";
array_map('unlink', glob("$backups/ihymns-backup-*"));
$tmp = $dir . '/upload.tmp';
$move = static fn(string $a, string $b): bool => rename($a, $b);
file_put_contents($tmp, gzencode($sqlText));
$stored = ihymnsBackupStoreUpload($tmp, 'ihymns-backup-20250202-000000.sql.gz', $backups, $enc, static fn(): bool => false);
chk('with encryption on, a plain upload is stored encrypted only', $stored === 'ihymns-backup-20250202-000000.sql.gz.enc'
    && ihymnsBackupPlainFiles($backups) === [] && ihymnsDumpCheck("$backups/$stored", 65536, $server())['tables'] === ['t' => $rows]);
$kept = (string)file_get_contents("$backups/$stored");
copy("$backups/$stored", $tmp);
$second = ihymnsBackupStoreUpload($tmp, $stored, $backups, $enc, $move);
chk('an encrypted upload is kept as it is, never over an existing file', $second !== $stored && file_get_contents("$backups/$stored") === $kept
    && file_get_contents("$backups/$second") === $kept, $second);
file_put_contents($tmp, gzencode($sqlText));
$plain = ihymnsBackupStoreUpload($tmp, 'ihymns-backup-20250203-000000.sql.gz', $backups, null, $move);
chk('with encryption off, a plain upload stays as sent', $plain === 'ihymns-backup-20250203-000000.sql.gz' && !ihymnsBackupIsEncrypted("$backups/$plain"));
file_put_contents($tmp, 'not encrypted');
chk('a plain file named .enc is refused', refused(static fn() => ihymnsBackupStoreUpload($tmp, 'ihymns-backup-20250204-000000.sql.gz.enc', $backups, null, $move)) !== null);
chk('a wrong name is refused', refused(static fn() => ihymnsBackupStoreUpload($tmp, 'evil.php', $backups, null, $move)) !== null && !file_exists("$backups/evil.php"));

echo "\ntidying up counts both kinds\n";
$files = [];
for ($d = 1; $d <= 12; $d++) {
    $files[sprintf('ihymns-backup-202401%02d-000000.sql.gz%s', $d, $d % 2 ? '.enc' : '')] = 1_700_000_000;
}
$gone = ihymnsBackupsToPrune($files);
chk('the newest seven of the two kinds together are kept', count($gone) === 5 && !in_array('ihymns-backup-20240106-000000.sql.gz', $gone, true), implode(' ', $gone));

echo "\nmemory stays small\n";
$big = $dir . '/big.sql.gz.enc';
$handle = fopen($big, 'wb');
$writer = new IhymnsBackupGzipEncryptor(new IhymnsBackupEncryptor($handle, 'k1', $key));
if (function_exists('memory_reset_peak_usage')) { memory_reset_peak_usage(); }
$start = memory_get_peak_usage();
$total = 320 * 1024 * 1024;
/* Half random, so the file on disk is large too. */
for ($done = 0; $done < $total; $done += 65536) { $writer->write(random_bytes(32768) . str_repeat('a', 32768)); }
$writer->finish();
fclose($handle);
$got = 0;
foreach (ihymnsDumpChunks($big, 65536, new IhymnsBackupKeys(['k1' => $key])) as $piece) { $got += strlen($piece); }
$used = memory_get_peak_usage() - $start;
chk('a 320 MB backup is written and read back using little memory', $got === $total && $used < 16 * 1024 * 1024, "got $got, used " . round($used / 1048576, 1) . ' MB');
unlink($big);

echo "\nno other code matches backup names or writes a backup\n";
$offenders = [];
$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS));
foreach ($walk as $file) {
    $path = (string)$file;
    if (!str_ends_with($path, '.php') || str_contains($path, '/vendor/') || str_contains($path, '/private_html/lib/')
        || str_ends_with($path, '/.sql/lib/backup-crypto.php')) {
        continue;
    }
    $code = '';
    foreach (token_get_all((string)file_get_contents($path)) as $t) {
        $code .= is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t;
    }
    /* A file-name pattern written as a regular expression or a glob. */
    if (preg_match('~ihymns-backup-(?:\[|\(|\*|\\\\d)~', $code) === 1) {
        $offenders[] = str_replace($repo . '/', '', $path);
    }
}
sort($offenders);
/* db-dump.php reads the date out of a name to tidy up; backup.php globs, then asks ihymnsBackupNameValid(). */
chk('only the writer and the tidy-up look for backup names themselves', $offenders === ['appWeb/.sql/backup.php', 'appWeb/.sql/lib/db-dump.php'], implode(' ', $offenders));

echo "\nafter the second review\n";
$two = $dir . '/two';
mkdir($two, 0700);
$name = 'ihymns-backup-20260302-000001.sql';
file_put_contents("{$two}/{$name}", 'the only good copy');
file_put_contents("{$two}/upload", 'something else');
$stored = ihymnsBackupStoreUpload("{$two}/upload", $name, $two, null, static fn(string $a, string $b): bool => rename($a, $b));
chk('an unencrypted upload never replaces a file of the same name', file_get_contents("{$two}/{$name}") === 'the only good copy'
    && $stored === 'ihymns-backup-20260302-000001-2.sql' && file_get_contents("{$two}/{$stored}") === 'something else', $stored);
unlink("{$two}/{$stored}");
file_put_contents("{$two}/plain.sql.gz.enc", $sqlText);
chk('plain SQL named ".enc" is refused', refused(static fn() => ihymnsDumpCheck("{$two}/plain.sql.gz.enc")) !== null);
unlink("{$two}/plain.sql.gz.enc");
touch("{$two}/{$name}", 1_500_000_000);
$copy = "{$two}/ihymns-backup-20260302-000001.sql.gz.enc";
$age = null;
$r = ihymnsBackupEncryptPlain($two, [$name], $enc, static function () use ($copy, &$age): bool {
    clearstatcache(true, $copy);
    $age = time() - filemtime($copy);
    unlink($copy);   /* something else removes the copy just before the original would go */
    return true;
});
chk('while the original is still there, tidy-up sees the copy as new', $age !== null && $age < 3600, (string)$age);
chk('if the copy disappears, the original is kept', is_file("{$two}/{$name}") && isset($r['failed'][$name]));
$r = ihymnsBackupEncryptPlain($two, [$name], $enc);
clearstatcache(true, $copy);
chk('afterwards the copy has the original\'s date', !is_file("{$two}/{$name}") && filemtime($copy) === 1_500_000_000, json_encode($r));

echo "\nafter the re-check\n";
$three = $dir . '/three';
mkdir($three, 0700);
$name = 'ihymns-backup-20260303-000001.sql';
file_put_contents("{$three}/{$name}", 'the only good copy');
$copy = "{$three}/ihymns-backup-20260303-000001.sql.gz.enc";
$r = ihymnsBackupEncryptPlain($three, [$name], $enc, static function () use ($copy): bool {
    unlink($copy);
    touch($copy);   /* an empty file where the copy was */
    return true;
});
chk('an emptied copy never lets the original be deleted', is_file("{$three}/{$name}") && isset($r['failed'][$name]));
file_put_contents("{$three}/upload", $sqlText);
$move = static fn(string $a, string $b): bool => rename($a, $b);
chk('plain SQL uploaded under an ".enc" name is refused, with encryption on too', refused(static fn() => ihymnsBackupStoreUpload(
    "{$three}/upload", 'ihymns-backup-20260303-000009.sql.gz.enc', $three, $enc, $move)) !== null
    && !file_exists("{$three}/ihymns-backup-20260303-000009.sql.gz.enc"));
$failed = refused(static fn() => ihymnsBackupStoreUpload("{$three}/upload", 'ihymns-backup-20260303-000008.sql', $three, null, static fn(): bool => false));
chk('an upload that cannot be moved leaves no empty file', $failed !== null && !file_exists("{$three}/ihymns-backup-20260303-000008.sql"));

echo "\nthe encrypted layer on its own (the compression check is not there to catch these)\n";
$layer = $dir . '/layer';
mkdir($layer, 0700);
/* Lengths that fill the last piece exactly, or leave it short. */
foreach (['exact pieces' => 2 * IHYMNS_BACKUP_PIECE, 'a short last piece' => IHYMNS_BACKUP_PIECE + 100] as $label => $length) {
    $data = random_bytes($length);
    $file = "{$layer}/l.enc";
    $h = fopen($file, 'wb');
    $w = new IhymnsBackupEncryptor($h, 'k1', $key);
    $w->write($data);
    $w->finish();
    fclose($h);
    $whole = (string)file_get_contents($file);
    $opens = static function (string $body) use ($file, $server): ?string {
        file_put_contents($file, $body);
        try { return implode('', iterator_to_array(ihymnsBackupOpen($file, $server()), false)); }
        catch (IhymnsDumpError $e) { return null; }
    };
    chk("{$label}: reads back", $opens($whole) === $data);
    chk("{$label}: a byte added after the end is refused", $opens($whole . 'x') === null);
    chk("{$label}: the final piece removed is refused", $opens(substr($whole, 0, 8 + 1 + 1 + 2 + 24 + IHYMNS_BACKUP_PIECE + 17)) === null);
}

echo "\nafter the security review\n";
$rv = $dir . '/review';
mkdir($rv, 0700);
$name = 'ihymns-backup-20260301-000001.sql';
file_put_contents("{$rv}/{$name}", $sqlText);
file_put_contents("{$rv}/ihymns-backup-20260301-000001.sql.gz.enc.part", 'left by a stopped run');
$r = ihymnsBackupEncryptPlain($rv, [$name], $enc, static fn(): bool => false);
chk('a left-over ".part" does not block encrypting again', is_file("{$rv}/ihymns-backup-20260301-000001-2.sql.gz.enc"), json_encode($r));
chk('the plain file is kept when the lock is no longer held', is_file("{$rv}/{$name}") && isset($r['failed'][$name]));
file_put_contents("{$rv}/ihymns-backup-20260301-000002.sql.gz.enc", 'XHYMNSBK damaged start');
chk('a damaged ".enc" file is not offered as unencrypted', ihymnsBackupPlainFiles($rv) === [$name], json_encode(ihymnsBackupPlainFiles($rv)));
file_put_contents("{$rv}/bom.txt", "\xEF\xBB\xBF" . $text . "\r\n");
chk('a key file saved with a byte-order mark is read', ihymnsBackupReadKeyFile("{$rv}/bom.txt") === $key);
file_put_contents("{$rv}/broken-key.php", "return ['active' => 'k1', 'keys' => ['k1' => '{$masterHex}']];\n");
ob_start();
$none = ihymnsBackupMasterKeys("{$rv}/broken-key.php");
$printed = (string)ob_get_clean();
chk('a key file that lost its opening tag is not printed', $none === null && $printed === '');

echo "\nsmaller points (#2540)\n";
$four = $dir . '/four';
mkdir($four, 0700);
$goodName = 'ihymns-backup-20260401-000001.sql';
file_put_contents("{$four}/{$goodName}", $sqlText);
touch("{$four}/ihymns-backup-20260401-000002.sql.gz.enc");   /* a name claimed by a run that then stopped */
file_put_contents("{$four}/ihymns-backup-20260401-000003.sql.gz.enc", 'XHYMNSBK damaged start');
file_put_contents("{$four}/ihymns-backup-20260401-000004.sql.gz.enc.part", 'half');
$problems = ihymnsBackupProblemFiles($four);
chk('empty, damaged and left-over files are reported', array_keys($problems) === [
    'ihymns-backup-20260401-000004.sql.gz.enc.part', 'ihymns-backup-20260401-000003.sql.gz.enc', 'ihymns-backup-20260401-000002.sql.gz.enc'],
    json_encode($problems));
chk('an empty file is not offered for encrypting', ihymnsBackupPlainFiles($four) === [$goodName]);
chk('the only usable backup is not counted as spare', ihymnsBackupDeleteRefusal($four, $goodName) !== null);
chk('an empty or damaged file may be deleted', ihymnsBackupDeleteRefusal($four, 'ihymns-backup-20260401-000002.sql.gz.enc') === null
    && ihymnsBackupDeleteRefusal($four, 'ihymns-backup-20260401-000003.sql.gz.enc') === null);
file_put_contents("{$four}/ihymns-backup-20260401-000005.sql", $sqlText);
chk('with a second usable backup, one may be deleted', ihymnsBackupDeleteRefusal($four, $goodName) === null);
$tidy = [];
for ($d = 1; $d <= 8; $d++) {
    $path = sprintf('%s/ihymns-backup-202405%02d-000000.sql', $four, $d);
    file_put_contents($path, $d > 4 ? '' : 'x');
    $tidy[$path] = 1_700_000_000;
}
chk('empty files do not push good backups out when tidying up', ihymnsBackupsToPrune($tidy) === [], implode(' ', ihymnsBackupsToPrune($tidy)));

$five = $dir . '/five';
mkdir($five, 0700);
file_put_contents("{$five}/{$goodName}", $sqlText);
$writeKeys('k1', ['k1' => $otherHex]);   /* replaced under the same id */
$make("{$five}/old.enc", $sqlText, $enc);
$why = (string)refused(static fn() => ihymnsDumpCheck("{$five}/old.enc", 65536, $server()));
chk('a key replaced under the same id is explained', str_contains($why, 'replaced') && str_contains($why, 'recovery key'), $why);
$writeKeys('k1', ['k1' => $masterHex]);

require_once $repo . '/appWeb/public_html/includes/request_log_start.php';
require_once $repo . '/appWeb/public_html/manage/includes/backup-encryption-card.php';
unset($GLOBALS['_ihymnsRequestOutcome']);
$answer = backupEncryptionAction('backup-encryption-on', ['key_end' => 'wrong'], 1, 'tester', $five, $keyFile, 'none',
    static fn(): \mysqli => throw new RuntimeException('no database is needed'), '127.0.0.1');
chk('a refused card action is logged as a failure', $answer['error'] !== ''
    && ($GLOBALS['_ihymnsRequestOutcome'][0] ?? null) === 'failure', json_encode($GLOBALS['_ihymnsRequestOutcome'] ?? null));

file_put_contents("{$five}/lost-tag.php", "return ['active' => 'k1', 'keys' => ['k1' => '{$masterHex}']];\n");
ob_start();
$none = _secretCryptoLoadFromFile("{$five}/lost-tag.php");
$printed = (string)ob_get_clean();
chk('secret_crypto does not print a key file that lost its opening tag', $none === null && $printed === '');

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  delete while a restore runs - NOT RUN (no IHYMNS_TEST_DSN).\n";
} else {
    $o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
    foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $connect = static fn(): \mysqli => new \mysqli($o['host'], $o['user'], $o['pass'], 'information_schema', (int)$o['port']);
    file_put_contents("{$five}/ihymns-backup-20260401-000009.sql", $sqlText);
    $restore = $connect();
    $restore->query("SELECT GET_LOCK(CONCAT('ihymns_restore_', MD5(LOWER(DATABASE()))), 0)");
    $error = backupDeleteFile($five, $goodName, $connect);
    chk('nothing is deleted while a restore holds its lock', str_contains($error, 'restore') && is_file("{$five}/{$goodName}"), $error);
    $restore->close();
    $error = backupDeleteFile($five, $goodName, $connect);
    chk('and it is deleted once the lock is free', $error === '' && !is_file("{$five}/{$goodName}"), $error);
}

echo "\ndecrypt-backup.php\n";
copy($repo . '/appWeb/.sql/decrypt-backup.php', $site . '/.sql/decrypt-backup.php');
foreach (glob($repo . '/appWeb/.sql/lib/*.php') as $f) { copy($f, $site . '/.sql/lib/' . basename($f)); }
$decrypt = static function (string ...$args) use ($site): array {
    $p = proc_open([PHP_BINARY, $site . '/.sql/decrypt-backup.php', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    return [proc_close($p), $out, $err];
};
$work = $dir . '/decrypt';
mkdir($work, 0700);
$enc1 = $work . '/copy.sql.gz.enc';
$make($enc1, $sqlText, $enc);
$right = $work . '/right.txt';
file_put_contents($right, "# the recovery key\n" . $text . "\n");
$wrong = $work . '/wrong.txt';
file_put_contents($wrong, str_repeat('56', 32) . "\n");
unlink($keyFile);   /* a new machine: only the file and the recovery key */
[$code, $out, $err] = $decrypt($enc1, "--key-file={$right}");
chk('with only the recovery key it gives back the SQL exactly', $code === 0 && $out === $sqlText, $code . ' ' . $err);
[$code, $out, $err] = $decrypt($enc1, "--key-file={$right}", "--out={$work}/plain.sql");
chk('--out writes it to a file only its owner can read', $code === 0 && $out === '' && file_get_contents("{$work}/plain.sql") === $sqlText
    && (fileperms("{$work}/plain.sql") & 0777) === 0600, $code . ' ' . $err);
file_put_contents("{$work}/mine.sql", 'keep me');
[$code, $out, $err] = $decrypt($enc1, "--key-file={$right}", "--out={$work}/mine.sql");
chk('and never replaces a file', $code === 1 && file_get_contents("{$work}/mine.sql") === 'keep me', $err);
[$code, $out, $err] = $decrypt($enc1, "--key-file={$wrong}", "--out={$work}/no.sql");
chk('a wrong key writes nothing', $code === 1 && $out === '' && !file_exists("{$work}/no.sql") && str_contains($err, 'ERROR:'), $err);
$damaged = $work . '/damaged.sql.gz.enc';
file_put_contents($damaged, substr((string)file_get_contents($enc1), 0, -40));
[$code, $out, $err] = $decrypt($damaged, "--key-file={$right}");
chk('a file cut short writes nothing, not even the start', $code === 1 && $out === '' && str_contains($err, 'ERROR:'), $err);
[$code, $out, $err] = $decrypt($enc1, '--' . $text);
chk('a key typed as an argument is not repeated back', $code === 1 && !str_contains($out . $err, $text), $err);
[$code, $out, $err] = $decrypt("{$work}/mine.sql", "--key-file={$right}");
chk('a file that is not encrypted is refused', $code === 1 && $out === '', $err);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
