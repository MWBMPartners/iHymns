<?php

declare(strict_types=1);

/**
 * iHymns — reading PHP's own limits (memory, upload size) and asking for more memory
 *
 * ELI5: PHP has a ceiling on how much memory one request may use and how big an upload
 * may be. This file is the one place that reads those ceilings, so a large file is
 * refused with a clear message instead of the request dying half way.
 *
 * Detail: moved out of includes/avatar.php (userAvatarMemoryLimitBytes) when the song
 * importers needed the same reading (#1601, D-144, plan section C). Running out of
 * memory is a fatal error that no try/catch can turn into a message, so the check has
 * to happen BEFORE the work.
 *
 * @see https://www.php.net/manual/en/ini.core.php#ini.memory-limit
 * @see https://www.php.net/manual/en/ini.core.php#ini.post-max-size
 * @see https://www.php.net/manual/en/faq.using.php#faq.using.shorthandbytes
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/** A php.ini size such as "128M", "2G" or "1048576" in bytes. 0 means "no limit" ('' / -1 / 0). */
function phpIniSizeBytes(string $value): int
{
    $v = trim($value);
    if ($v === '' || $v === '-1') {
        return 0;
    }
    $n = (int)$v;
    if ($n <= 0) {
        return 0;
    }
    return match (strtolower(substr($v, -1))) {
        'g' => $n * 1024 * 1024 * 1024,
        'm' => $n * 1024 * 1024,
        'k' => $n * 1024,
        default => $n,
    };
}

/** The PHP memory limit in bytes, or 0 for "no limit". */
function phpMemoryLimitBytes(): int
{
    return phpIniSizeBytes((string)ini_get('memory_limit'));
}

/**
 * Make sure this request can use $extraBytes more memory than it does now.
 * Raises memory_limit for THIS request only when the host allows it (no server setting
 * is changed). Returns false when the memory cannot be had, so the caller can refuse.
 */
function phpEnsureMemoryFor(int $extraBytes): bool
{
    $limit = phpMemoryLimitBytes();
    $need  = memory_get_usage(true) + max(0, $extraBytes);
    if ($limit === 0 || $need <= $limit) {
        return true;
    }
    /* Some shared hosts disable ini_set() or cap it; read the value back rather than trust the return. */
    if (function_exists('ini_set')) {
        @ini_set('memory_limit', (string)((int)ceil($need / 1048576)) . 'M');
    }
    $after = phpMemoryLimitBytes();
    return $after === 0 || $after >= $need;
}

/**
 * The largest upload PHP itself will accept, in bytes (0 = no limit of its own):
 * the smaller of upload_max_filesize and post_max_size.
 */
function phpUploadLimitBytes(): int
{
    $limits = array_filter([
        phpIniSizeBytes((string)ini_get('upload_max_filesize')),
        phpIniSizeBytes((string)ini_get('post_max_size')),
    ]);
    return $limits === [] ? 0 : (int)min($limits);
}

/**
 * Did PHP throw the whole upload away because it was over post_max_size? When that
 * happens $_POST and $_FILES are both EMPTY and nothing says why, so the handler would
 * otherwise answer "no file received". Only meaningful for a multipart upload handler.
 *
 * @see https://www.php.net/manual/en/ini.core.php#ini.post-max-size
 */
function phpDiscardedOversizedPost(array $server, array $post, array $files): bool
{
    return strtoupper((string)($server['REQUEST_METHOD'] ?? '')) === 'POST'
        && (int)($server['CONTENT_LENGTH'] ?? 0) > 0
        && $post === []
        && $files === [];
}
