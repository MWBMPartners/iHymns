<?php

declare(strict_types=1);

/**
 * iHymns — encrypted database backups (#2521, decision D-214)
 * ===========================================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: a copied backup file must be useless without the key. This file makes
 * the key, locks a backup with it, opens it again, and remembers whether
 * encryption is switched on.
 *
 * THE FILE (everything after the header is libsodium "secretstream", made for
 * long files):
 *
 *   8 bytes   "IHYMNSBK"          the marker (files are recognised by it, not by name)
 *   1 byte    format number (1)
 *   1 byte    length of the key id
 *   n bytes   the key id (which master key; never the key itself)
 *   24 bytes  secretstream's own header
 *   pieces    64 KB of the gzip-compressed SQL each, plus 17 bytes of proof;
 *             the last one is marked "final" and may be shorter
 *
 * The first four parts are also given to every piece as "additional data", so
 * changing any of them makes the file refuse to open.
 *
 * THE KEY is worked out (HKDF) from the master key file
 * appWeb/.auth/secrets_master_key.php, which the web cannot fetch. The result,
 * the RECOVERY KEY, opens backups but cannot be turned back into the master key.
 *
 * Loaded by lib/db-dump.php (which defines IhymnsDumpError). Loads nothing from
 * the public folder, so restore scripts work whatever that folder is called.
 *
 * @see docs/plans/backup-encryption-2521.md
 * @link https://doc.libsodium.org/secret-key_cryptography/secretstream
 * @link https://www.php.net/manual/en/function.hash-hkdf.php
 */

const IHYMNS_BACKUP_MAGIC = 'IHYMNSBK';
const IHYMNS_BACKUP_FORMAT = 1;
/** How much compressed SQL goes in one encrypted piece. */
const IHYMNS_BACKUP_PIECE = 65536;
/** Makes a backup key different from anything else worked out from the master key. */
const IHYMNS_BACKUP_KEY_PURPOSE = 'ihymns-backup-v1';
/** The "on" mark, a small file in the shared backup folder (a restore cannot bring an old one back). */
const IHYMNS_BACKUP_SWITCH_FILE = 'encryption-on.json';

/* =========================================================================
 * NAMES
 * ========================================================================= */

/** Is this a name our backups are kept under? The ONE rule: list, delete, download, upload, restore and tidy-up all use it. */
function ihymnsBackupNameValid(string $name): bool
{
    return preg_match('/^ihymns-backup-[0-9-]+\.sql(?:\.gz(?:\.enc)?)?\z/', $name) === 1;
}

/** Can this server make and open encrypted backups? There is no home-made replacement for sodium. */
function ihymnsBackupEncryptionSupported(): bool
{
    return function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')
        && function_exists('deflate_init') && function_exists('inflate_init');
}

/* =========================================================================
 * KEYS
 * ========================================================================= */

/**
 * The master key file's contents, checked by the SAME rules as
 * includes/secret_crypto.php (a test holds the two together). Null when the
 * file is missing, unreadable or holds no usable key.
 *
 * @return array{active: string, keys: array<string, string>}|null
 */
function ihymnsBackupMasterKeys(string $keyFile): ?array
{
    if (!is_file($keyFile) || !is_readable($keyFile)) {
        return null;
    }
    /* A damaged file (its opening tag lost) would be printed by require, key and all. */
    ob_start();
    try {
        $raw = require $keyFile;
    } catch (\Throwable $e) {
        return null;
    } finally {
        ob_end_clean();
    }
    return ihymnsBackupNormaliseKeys($raw);
}

/** @return array{active: string, keys: array<string, string>}|null */
function ihymnsBackupNormaliseKeys(mixed $raw): ?array
{
    if (!is_array($raw) || !isset($raw['keys']) || !is_array($raw['keys'])) {
        return null;
    }
    $keys = [];
    foreach ($raw['keys'] as $id => $hex) {
        if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1) {
            continue;
        }
        /* 64 hex characters, and not the placeholder kind (one character repeated). */
        if (!is_string($hex) || preg_match('/^[0-9a-fA-F]{64}$/', $hex) !== 1
            || preg_match('/^([0-9a-fA-F])\1{63}$/', $hex) === 1) {
            continue;
        }
        $keys[$id] = strtolower($hex);
    }
    if ($keys === []) {
        return null;
    }
    $active = $raw['active'] ?? null;
    if (!is_string($active) || !isset($keys[$active])) {
        $active = (string)array_key_last($keys);
    }
    return ['active' => $active, 'keys' => $keys];
}

/** The 32-byte backup key that belongs to one master key. One way: it does not reveal the master key. */
function ihymnsBackupKeyFromMaster(#[\SensitiveParameter] string $masterHex): string
{
    return hash_hkdf('sha256', (string)hex2bin($masterHex), 32, IHYMNS_BACKUP_KEY_PURPOSE);
}

/** The recovery key as people copy it: 64 characters in eight groups. */
function ihymnsBackupRecoveryText(#[\SensitiveParameter] string $key): string
{
    return implode('-', str_split(bin2hex($key), 8));
}

/** A typed or pasted recovery key back to 32 bytes; null when it is not one. Spaces and dashes are ignored. */
function ihymnsBackupParseRecoveryKey(#[\SensitiveParameter] string $text): ?string
{
    $hex = str_replace(['-', ' ', "\t", "\r", "\n"], '', $text);
    return preg_match('/^[0-9a-fA-F]{64}$/', $hex) === 1 ? (string)hex2bin($hex) : null;
}

/**
 * A recovery key from a file (--key-file): the first line that is not empty and
 * does not start with #. The key is never taken as a command-line argument,
 * which other programs on the server can read.
 */
function ihymnsBackupReadKeyFile(string $path): string
{
    $lines = is_file($path) ? @file($path, FILE_IGNORE_NEW_LINES) : false;
    if ($lines === false) {
        throw new IhymnsDumpError('The key file cannot be read.');
    }
    foreach ($lines as $line) {
        /* Windows Notepad may put an invisible mark at the start of a file. */
        $line = trim(str_starts_with($line, "\xEF\xBB\xBF") ? substr($line, 3) : $line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $key = ihymnsBackupParseRecoveryKey($line);
        if ($key !== null) {
            return $key;
        }
        break;
    }
    throw new IhymnsDumpError('The key file does not hold a recovery key (64 letters and digits).');
}

/** A short, one-way mark of a key, to notice that the key has changed. */
function ihymnsBackupKeyCheck(#[\SensitiveParameter] string $key): string
{
    return substr(hash('sha256', 'ihymns-backup-check' . $key), 0, 16);
}

/**
 * The keys a run may try, read once at the start so that a restore cannot fail
 * half way for want of one. Never printed: there is deliberately no way to dump it.
 */
final class IhymnsBackupKeys
{
    /** @param array<string, string> $byId key id => 32-byte backup key */
    public function __construct(
        #[\SensitiveParameter] private array $byId = [],
        #[\SensitiveParameter] private ?string $given = null
    ) {
    }

    /** The server's own keys, plus (optionally) a recovery key typed for one file. */
    public static function fromServer(string $masterKeyFile, #[\SensitiveParameter] ?string $given = null): self
    {
        $byId = [];
        foreach (ihymnsBackupMasterKeys($masterKeyFile)['keys'] ?? [] as $id => $hex) {
            $byId[(string)$id] = ihymnsBackupKeyFromMaster($hex);
        }
        return new self($byId, $given);
    }

    /** @return list<string> keys worth trying for a file made with key $id */
    public function candidates(string $id): array
    {
        $out = [];
        if ($this->given !== null) {
            $out[] = $this->given;
        }
        if (isset($this->byId[$id]) && $this->byId[$id] !== $this->given) {
            $out[] = $this->byId[$id];
        }
        return $out;
    }

    /** @return array<string, never> */
    public function __debugInfo(): array
    {
        return [];
    }
}

/* =========================================================================
 * THE SWITCH
 * ========================================================================= */

function ihymnsBackupSwitchPath(string $backupDir): string
{
    return $backupDir . DIRECTORY_SEPARATOR . IHYMNS_BACKUP_SWITCH_FILE;
}

/**
 * Null when encryption is off. A mark that exists but cannot be read still means
 * ON (an empty list): a damaged file must never lead to a plain backup.
 *
 * @return array<string, mixed>|null
 */
function ihymnsBackupSwitchRead(string $backupDir): ?array
{
    $path = ihymnsBackupSwitchPath($backupDir);
    clearstatcache(true, $path);
    if (!file_exists($path) && !is_link($path)) {
        return null;
    }
    $data = json_decode((string)@file_get_contents($path), true);
    return is_array($data) ? $data : [];
}

/** Turn encryption on (or record which recovery key was saved). */
function ihymnsBackupSwitchOn(string $backupDir, string $keyId, #[\SensitiveParameter] string $key, string $by): void
{
    $path = ihymnsBackupSwitchPath($backupDir);
    $json = json_encode([
        'format' => 1,
        'since'  => gmdate('c'),
        'keyId'  => $keyId,
        'check'  => ihymnsBackupKeyCheck($key),
        'by'     => $by,
    ], JSON_PRETTY_PRINT);
    $part = $path . '.tmp';
    if (@file_put_contents($part, $json . "\n") !== strlen($json) + 1 || !@rename($part, $path)) {
        @unlink($part);
        throw new IhymnsDumpError('The switch could not be saved (is data_share/backups/ writable?).');
    }
}

function ihymnsBackupSwitchOff(string $backupDir): void
{
    $path = ihymnsBackupSwitchPath($backupDir);
    if (file_exists($path) && !@unlink($path)) {
        throw new IhymnsDumpError('The switch could not be removed.');
    }
}

/**
 * The key a NEW backup must use: null when encryption is off.
 *
 * @return array{keyId: string, key: string}|null
 * @throws IhymnsDumpError when encryption is on but cannot be done. The caller
 *         must then make no backup at all, never a plain one.
 */
function ihymnsBackupEncryptionNow(string $backupDir, string $masterKeyFile): ?array
{
    if (ihymnsBackupSwitchRead($backupDir) === null) {
        return null;
    }
    if (!ihymnsBackupEncryptionSupported()) {
        throw new IhymnsDumpError('Backup encryption is switched on, but this server cannot encrypt (PHP\'s sodium or zlib is missing). No unencrypted backup is made.');
    }
    $master = ihymnsBackupMasterKeys($masterKeyFile);
    if ($master === null) {
        throw new IhymnsDumpError('Backup encryption is switched on, but the master key file (.auth/secrets_master_key.php) is missing or damaged. No unencrypted backup is made.');
    }
    return ['keyId' => $master['active'], 'key' => ihymnsBackupKeyFromMaster($master['keys'][$master['active']])];
}

/* =========================================================================
 * WRITING
 * ========================================================================= */

/** Takes already-compressed bytes and writes the encrypted file to an open handle. */
final class IhymnsBackupEncryptor
{
    /** @var resource */
    private $handle;
    private string $state;
    private string $prefix;
    private string $waiting = '';

    /** @param resource $handle open for binary writing, empty */
    public function __construct($handle, string $keyId, #[\SensitiveParameter] string $key)
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $keyId) !== 1) {
            throw new IhymnsDumpError('The key id cannot be used in a backup.');
        }
        $this->handle = $handle;
        $this->prefix = IHYMNS_BACKUP_MAGIC . chr(IHYMNS_BACKUP_FORMAT) . chr(strlen($keyId)) . $keyId;
        [$this->state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $this->put($this->prefix . $header);
    }

    public function write(string $bytes): void
    {
        $this->waiting .= $bytes;
        /* Keep the last piece back: only finish() knows which one is last. */
        $at = 0;
        while (strlen($this->waiting) - $at > IHYMNS_BACKUP_PIECE) {
            $this->piece(substr($this->waiting, $at, IHYMNS_BACKUP_PIECE), SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            $at += IHYMNS_BACKUP_PIECE;
        }
        if ($at > 0) {
            $this->waiting = substr($this->waiting, $at);
        }
    }

    public function finish(): void
    {
        $this->piece($this->waiting, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        $this->waiting = '';
    }

    private function piece(string $plain, int $tag): void
    {
        $this->put(sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $plain, $this->prefix, $tag));
    }

    private function put(string $bytes): void
    {
        if (@fwrite($this->handle, $bytes) !== strlen($bytes)) {
            throw new IhymnsDumpError('The backup file could not be written (is the disk full?).');
        }
    }
}

/** Takes plain SQL text, compresses it and hands it to the encryptor. */
final class IhymnsBackupGzipEncryptor
{
    private \DeflateContext $deflate;

    public function __construct(private IhymnsBackupEncryptor $out)
    {
        $deflate = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        if ($deflate === false) {
            throw new IhymnsDumpError('The backup cannot be compressed on this server.');
        }
        $this->deflate = $deflate;
    }

    public function write(string $text): void
    {
        $this->add($text, ZLIB_NO_FLUSH);
    }

    public function finish(): void
    {
        $this->add('', ZLIB_FINISH);
        $this->out->finish();
    }

    private function add(string $text, int $flush): void
    {
        $packed = deflate_add($this->deflate, $text, $flush);
        if ($packed === false) {
            throw new IhymnsDumpError('The backup could not be compressed.');
        }
        if ($packed !== '') {
            $this->out->write($packed);
        }
    }
}

/* =========================================================================
 * READING
 * ========================================================================= */

/** Does the file start with our marker? The name is not trusted. */
function ihymnsBackupIsEncrypted(string $path): bool
{
    $head = is_file($path) ? @file_get_contents($path, false, null, 0, strlen(IHYMNS_BACKUP_MAGIC)) : false;
    return $head === IHYMNS_BACKUP_MAGIC;
}

/** The id of the key an encrypted file was made with, or null when the header is not ours. */
function ihymnsBackupKeyIdOf(string $path): ?string
{
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        return null;
    }
    $head = (string)fread($handle, 10 + 64);
    fclose($handle);
    if (strlen($head) < 11 || !str_starts_with($head, IHYMNS_BACKUP_MAGIC) || ord($head[8]) !== IHYMNS_BACKUP_FORMAT) {
        return null;
    }
    $length = ord($head[9]);
    return $length >= 1 && $length <= 64 && strlen($head) >= 10 + $length ? substr($head, 10, $length) : null;
}

/** Read exactly $length bytes unless the file ends first. */
function ihymnsBackupReadExactly($handle, int $length): string
{
    $out = '';
    while (strlen($out) < $length && !feof($handle)) {
        $piece = fread($handle, $length - strlen($out));
        if ($piece === false) {
            throw new IhymnsDumpError('The backup file cannot be read.');
        }
        $out .= $piece;
    }
    return $out;
}

/**
 * The compressed bytes inside an encrypted backup, a piece at a time. Every
 * piece is proved before it is given out; a cut-short file, swapped pieces,
 * extra bytes after the end and a wrong key all throw.
 *
 * @return \Generator<int, string>
 */
function ihymnsBackupOpen(string $path, IhymnsBackupKeys $keys): \Generator
{
    if (!ihymnsBackupEncryptionSupported()) {
        throw new IhymnsDumpError('This server cannot open encrypted backups: PHP\'s sodium or zlib is missing.');
    }
    $handle = is_file($path) ? @fopen($path, 'rb') : false;
    if ($handle === false) {
        throw new IhymnsDumpError('The backup file cannot be opened.');
    }
    try {
        $start = ihymnsBackupReadExactly($handle, 10);
        if (strlen($start) !== 10 || !str_starts_with($start, IHYMNS_BACKUP_MAGIC)) {
            throw new IhymnsDumpError('The file is not an encrypted backup.');
        }
        if (ord($start[8]) !== IHYMNS_BACKUP_FORMAT) {
            throw new IhymnsDumpError('This encrypted backup was made by a newer version of the site. Update the site first.');
        }
        $length = ord($start[9]);
        $keyId = ihymnsBackupReadExactly($handle, max(1, $length));
        if ($length < 1 || $length > 64 || strlen($keyId) !== $length || preg_match('/^[A-Za-z0-9_-]+$/', $keyId) !== 1) {
            throw new IhymnsDumpError('The encrypted backup is damaged: its header cannot be read.');
        }
        $prefix = $start . $keyId;
        $header = ihymnsBackupReadExactly($handle, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        if (strlen($header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
            throw new IhymnsDumpError('The backup file is cut short.');
        }
        $candidates = $keys->candidates($keyId);
        if ($candidates === []) {
            throw new IhymnsDumpError("This backup was encrypted with the key \"{$keyId}\", which this server does not have. Give its recovery key.");
        }

        $full = IHYMNS_BACKUP_PIECE + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
        $sealed = ihymnsBackupReadExactly($handle, $full);
        $state = null;
        $opened = false;
        foreach ($candidates as $key) {
            $try = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
            if (strlen($sealed) >= SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
                $opened = sodium_crypto_secretstream_xchacha20poly1305_pull($try, $sealed, $prefix);
            }
            if ($opened !== false) {
                $state = $try;
                break;
            }
        }
        if ($state === null) {
            throw new IhymnsDumpError('The encrypted backup cannot be opened: the key is wrong, or the file is damaged. '
                . "If the key \"{$keyId}\" on this server has been replaced since the backup was made, give the recovery key saved at that time.");
        }

        while (true) {
            [$plain, $tag] = $opened;
            if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                if (fread($handle, 1) !== '' || !feof($handle)) {
                    throw new IhymnsDumpError('The encrypted backup has extra bytes after its end.');
                }
                if ($plain !== '') {
                    yield $plain;
                }
                return;
            }
            if ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE || strlen($plain) !== IHYMNS_BACKUP_PIECE) {
                throw new IhymnsDumpError('The encrypted backup is damaged.');
            }
            yield $plain;
            $sealed = ihymnsBackupReadExactly($handle, $full);
            if (strlen($sealed) < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
                throw new IhymnsDumpError('The backup file is cut short.');
            }
            $opened = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $sealed, $prefix);
            if ($opened === false) {
                throw new IhymnsDumpError('The encrypted backup is damaged or cut short.');
            }
        }
    } finally {
        fclose($handle);
    }
}

/* =========================================================================
 * ENCRYPTING AN EXISTING FILE (an upload, and the old plain backups, D-218)
 * ========================================================================= */

/** The name an encrypted copy of a plain backup gets (before any -2, -3 for a clash). */
function ihymnsBackupEncryptedName(string $name): string
{
    return preg_replace('/\.sql(?:\.gz(?:\.enc)?)?\z/', '', $name) . '.sql.gz.enc';
}

/** A file that is already compressed is encrypted byte for byte; a plain one is compressed first. */
function ihymnsBackupFileIsGzip(string $path): bool
{
    return @file_get_contents($path, false, null, 0, 2) === "\x1f\x8b";
}

/** Does the encrypted file $copy hold exactly what $source holds? */
function ihymnsBackupCopyMatches(string $source, string $copy, IhymnsBackupKeys $keys): bool
{
    $want = hash_init('sha256');
    if (!hash_update_file($want, $source)) {
        return false;
    }
    $got = hash_init('sha256');
    $inflate = ihymnsBackupFileIsGzip($source) ? null : inflate_init(ZLIB_ENCODING_GZIP);
    try {
        foreach (ihymnsBackupOpen($copy, $keys) as $piece) {
            if ($inflate !== null) {
                $piece = @inflate_add($inflate, $piece);
                if ($piece === false) {
                    return false;
                }
            }
            hash_update($got, $piece);
        }
    } catch (IhymnsDumpError $e) {
        return false;
    }
    if ($inflate !== null && inflate_get_status($inflate) !== ZLIB_STREAM_END) {
        return false;
    }
    return hash_equals(hash_final($want), hash_final($got));
}

/**
 * Write an encrypted copy of $source at $dest, which must not exist. It is made
 * under a ".part" name, read back and compared with $source, and only then
 * given its name. $source is not touched.
 *
 * @param array{keyId: string, key: string} $encryption
 */
function ihymnsBackupEncryptFile(string $source, string $dest, #[\SensitiveParameter] array $encryption): void
{
    $in = @fopen($source, 'rb');
    if ($in === false) {
        throw new IhymnsDumpError('The file to encrypt cannot be opened.');
    }
    $part = $dest . '.part';
    $out = file_exists($dest) ? false : @fopen($part, 'xb');
    if ($out === false) {
        fclose($in);
        throw new IhymnsDumpError('The encrypted copy cannot be created (a file of that name may be there already).');
    }
    try {
        $encryptor = new IhymnsBackupEncryptor($out, $encryption['keyId'], $encryption['key']);
        $writer = ihymnsBackupFileIsGzip($source) ? $encryptor : new IhymnsBackupGzipEncryptor($encryptor);
        while (!feof($in)) {
            $piece = fread($in, IHYMNS_BACKUP_PIECE);
            if ($piece === false) {
                throw new IhymnsDumpError('The file to encrypt cannot be read.');
            }
            $writer->write($piece);
        }
        $writer->finish();
        /* On the disk, not only in memory: the original may be deleted next. */
        if (!fflush($out) || !fsync($out) || !fclose($out)) {
            throw new IhymnsDumpError('The encrypted copy could not be finished (is the disk full?).');
        }
        $out = null;
        if (!ihymnsBackupCopyMatches($source, $part, new IhymnsBackupKeys([$encryption['keyId'] => $encryption['key']]))) {
            throw new IhymnsDumpError('The encrypted copy did not read back the same as the original.');
        }
        /* Claim the name first ("x" fails if anything has it), so the rename replaces only our own empty file. */
        $claim = @fopen($dest, 'xb');
        if ($claim === false) {
            throw new IhymnsDumpError('The encrypted copy could not be given its name.');
        }
        fclose($claim);
        if (!@rename($part, $dest)) {
            @unlink($dest);
            throw new IhymnsDumpError('The encrypted copy could not be given its name.');
        }
    } finally {
        fclose($in);
        if (is_resource($out)) {
            fclose($out);
        }
        if (is_file($part)) {
            @unlink($part);
        }
    }
}

/** A free name for the encrypted copy of $name in $backupDir. */
function ihymnsBackupFreeEncryptedPath(string $backupDir, string $name): string
{
    $wanted = ihymnsBackupEncryptedName($name);
    $stem = substr($wanted, 0, -strlen('.sql.gz.enc'));
    for ($n = 1; $n <= 1000; $n++) {
        $path = $backupDir . DIRECTORY_SEPARATOR . ($n === 1 ? $wanted : "{$stem}-{$n}.sql.gz.enc");
        /* A ".part" left by a stopped run holds its name until tidy-up removes it. */
        if (!file_exists($path) && !file_exists($path . '.part')) {
            return $path;
        }
    }
    throw new IhymnsDumpError('No free name for the encrypted copy.');
}

/**
 * A file named ".enc" without the marker is a damaged encrypted file, and one
 * that cannot be read is unknown: neither is listed as unencrypted. Nor is an
 * empty file, which is not a backup. ihymnsBackupProblemFiles() reports them.
 *
 * @return list<string> the backup files in $backupDir that are NOT encrypted, newest name first
 */
function ihymnsBackupPlainFiles(string $backupDir): array
{
    $out = [];
    foreach (is_dir($backupDir) ? (scandir($backupDir) ?: []) : [] as $name) {
        $path = $backupDir . DIRECTORY_SEPARATOR . $name;
        if (ihymnsBackupNameValid($name) && !str_ends_with($name, '.enc') && ihymnsBackupLooksUsable($path) && !ihymnsBackupIsEncrypted($path)) {
            $out[] = $name;
        }
    }
    rsort($out);
    return $out;
}

/**
 * D-218: for each named plain backup, make an encrypted copy, check it holds
 * exactly the same, and only then delete the plain one. Only the names given
 * (the list the administrator was shown) are touched. A copy made by an
 * earlier run that stopped before deleting is used again after checking.
 *
 * The caller holds the restore lock, and $mayDelete says whether it still does:
 * it is asked again before each plain file is deleted.
 *
 * @param list<string> $names
 * @param array{keyId: string, key: string} $encryption
 * @return array{done: array<string, string>, failed: array<string, string>}
 */
function ihymnsBackupEncryptPlain(string $backupDir, array $names, #[\SensitiveParameter] array $encryption, ?callable $mayDelete = null): array
{
    $done = [];
    $failed = [];
    $keys = new IhymnsBackupKeys([$encryption['keyId'] => $encryption['key']]);
    $plain = ihymnsBackupPlainFiles($backupDir);
    foreach ($names as $name) {
        if (!in_array($name, $plain, true)) {
            $failed[$name] = 'it is no longer an unencrypted backup in the folder';
            continue;
        }
        $source = $backupDir . DIRECTORY_SEPARATOR . $name;
        try {
            $copy = $backupDir . DIRECTORY_SEPARATOR . ihymnsBackupEncryptedName($name);
            if (!is_file($copy) || !ihymnsBackupCopyMatches($source, $copy, $keys)) {
                $copy = ihymnsBackupFreeEncryptedPath($backupDir, $name);
                ihymnsBackupEncryptFile($source, $copy, $encryption);
            }
            $changed = filemtime($source);
            @chmod($copy, 0640);
            /* Tidy-up never removes a file changed in the last week: keep the copy
               "new" until the original has gone, so one of the two always remains. */
            @touch($copy);
            clearstatcache(true, $copy);
            $size = filesize($copy);
            if ($mayDelete !== null && !$mayDelete()) {
                throw new IhymnsDumpError('the encrypted copy was made, but the unencrypted file was kept: the restore lock was lost');
            }
            clearstatcache(true, $copy);
            /* The size too: touch() makes an empty file where one has just been deleted. */
            if (!is_file($copy) || $size === false || $size === 0 || filesize($copy) !== $size) {
                throw new IhymnsDumpError('the encrypted copy was removed by something else, so the unencrypted file was kept');
            }
            if (!@unlink($source)) {
                throw new IhymnsDumpError('the encrypted copy was made, but the unencrypted file could not be deleted');
            }
            /* The copy takes the original's date, so tidy-up treats it the same. */
            if ($changed !== false) {
                @touch($copy, $changed);
            }
            $done[$name] = basename($copy);
        } catch (\Throwable $e) {
            $failed[$name] = $e->getMessage();
        }
    }
    return ['done' => $done, 'failed' => $failed];
}

/* =========================================================================
 * THE FOLDER (the Setup page's list, delete, download and upload)
 * ========================================================================= */

/** @return list<string> every backup file in $backupDir, newest name first */
function ihymnsBackupList(string $backupDir): array
{
    $out = [];
    foreach (is_dir($backupDir) ? (scandir($backupDir) ?: []) : [] as $name) {
        if (ihymnsBackupNameValid($name)) {
            $out[] = $name;
        }
    }
    rsort($out);
    return $out;
}

/**
 * A quick look, not a full check: the file can be read, holds something, and
 * one named ".enc" starts like an encrypted backup. A file cut short part way
 * passes this; only a restore's full check finds that.
 */
function ihymnsBackupLooksUsable(string $path): bool
{
    clearstatcache(true, $path);
    return is_file($path) && is_readable($path) && filesize($path) > 0
        && (!str_ends_with($path, '.enc') || ihymnsBackupIsEncrypted($path));
}

/**
 * Files in the folder that look like backups but cannot be used as they are,
 * so that the Setup page can say so.
 *
 * @return array<string, string> name => what is wrong, newest name first
 */
function ihymnsBackupProblemFiles(string $backupDir): array
{
    $out = [];
    foreach (is_dir($backupDir) ? (scandir($backupDir) ?: []) : [] as $name) {
        $path = $backupDir . DIRECTORY_SEPARATOR . $name;
        if (str_ends_with($name, '.part') && ihymnsBackupNameValid(substr($name, 0, -5))) {
            $out[$name] = 'left by a run that stopped, or one still running';
        } elseif (ihymnsBackupNameValid($name) && !ihymnsBackupLooksUsable($path)) {
            clearstatcache(true, $path);
            $out[$name] = !is_readable($path) ? 'it cannot be read'
                : (filesize($path) === 0 ? 'it is empty' : 'it is named as encrypted but is damaged or is not');
        }
    }
    krsort($out);
    return $out;
}

/** Why this backup must not be deleted, or null: at least one usable backup stays. */
function ihymnsBackupDeleteRefusal(string $backupDir, string $name): ?string
{
    if (!ihymnsBackupLooksUsable($backupDir . DIRECTORY_SEPARATOR . $name)) {
        return null;
    }
    foreach (ihymnsBackupList($backupDir) as $other) {
        if ($other !== $name && ihymnsBackupLooksUsable($backupDir . DIRECTORY_SEPARATOR . $other)) {
            return null;
        }
    }
    return 'Refusing to delete the only remaining backup that can be used — at least one must stay on disk as a recovery point.';
}

/**
 * Keep an uploaded backup. With encryption on, an unencrypted upload is
 * encrypted straight from PHP's temporary file, read back and compared, so no
 * unencrypted copy ever lands in the backups folder. An encrypted file is kept
 * as it is. No upload ever replaces an existing file: it gets "-2" and so on.
 *
 * @param array{keyId: string, key: string}|null $encryption see ihymnsBackupEncryptionNow()
 * @param callable(string, string): bool $move move_uploaded_file() on the Setup page
 * @return string the name it was stored under
 */
function ihymnsBackupStoreUpload(string $from, string $name, string $backupDir, #[\SensitiveParameter] ?array $encryption, callable $move): string
{
    if (!ihymnsBackupNameValid($name)) {
        throw new IhymnsDumpError('Filename must match ihymns-backup-YYYYMMDD-HHMMSS.sql, .sql.gz or .sql.gz.enc.');
    }
    $encrypted = ihymnsBackupIsEncrypted($from);
    if (!$encrypted && str_ends_with($name, '.enc')) {
        throw new IhymnsDumpError('That file is named as an encrypted backup but is not one.');
    }
    if (!$encrypted && $encryption !== null) {
        $dest = ihymnsBackupFreeEncryptedPath($backupDir, $name);
        ihymnsBackupEncryptFile($from, $dest, $encryption);
        @chmod($dest, 0640);
        return basename($dest);
    }
    if ($encrypted && !str_ends_with($name, '.enc')) {
        $name = ihymnsBackupEncryptedName($name);
    }
    $stem = preg_replace('/\.sql(?:\.gz(?:\.enc)?)?\z/', '', $name);
    $ending = substr($name, strlen($stem));
    $dest = $backupDir . DIRECTORY_SEPARATOR . $name;
    /* Making the empty file ("x") claims the name, so two uploads cannot take the same one. */
    for ($n = 2; file_exists($dest . '.part') || ($claim = @fopen($dest, 'xb')) === false; $n++) {
        if ($n > 1000) {
            throw new IhymnsDumpError('Could not save the uploaded file.');
        }
        $dest = $backupDir . DIRECTORY_SEPARATOR . "{$stem}-{$n}{$ending}";
    }
    fclose($claim);
    if (!$move($from, $dest)) {
        @unlink($dest);
        throw new IhymnsDumpError('Could not save the uploaded file.');
    }
    @chmod($dest, 0640);
    return basename($dest);
}
