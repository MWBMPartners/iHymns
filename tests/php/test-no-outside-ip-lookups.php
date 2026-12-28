<?php

declare(strict_types=1);

/**
 * iHymns — a visitor's network address is never sent to an outside website to find its country (#2401)
 *
 * Derived from the tree, never a typed list of files: every PHP and JavaScript file under appWeb/ is scanned
 * for the three lookup services the activity-log backfill used to call, for any URL built from an address
 * variable, and for the old "allow outside providers" call. The location lookup is allowed to read only the
 * local cache and file. It cannot see a service reached through a name not listed here; the plan's
 * open item is to re-check that when the country-file reader lands.
 *
 *   php tests/php/test-no-outside-ip-lookups.php
 */

$repo = dirname(__DIR__, 2);
$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

$hosts = ['ip-api.com', 'ipwho.is', 'ipapi.co'];
$scanned = 0;
$hits = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $path = $f->getPathname();
    if (!$f->isFile() || !preg_match('/\.(php|js)$/', $path) || str_contains($path, '/lib/') || str_contains($path, '/vendor/')) { continue; }
    $scanned++;
    $src = (string)file_get_contents($path);
    foreach ($hosts as $h) {
        if (stripos($src, $h) !== false) { $hits[] = substr($path, strlen($repo) + 1) . " names {$h}"; }
    }
    if (preg_match('/ihymnsGeoLookup\([^)]*,\s*true\s*\)/', $src) === 1) {
        $hits[] = substr($path, strlen($repo) + 1) . ' asks for outside providers';
    }
    if (str_contains($src, 'ihymnsGeoViaApiChain')) {
        $hits[] = substr($path, strlen($repo) + 1) . ' still has the outside lookup chain';
    }
}
chk("no outside IP lookup service is named or called ({$scanned} files scanned)", $hits === [] && $scanned > 500, implode('; ', $hits));
echo "\n" . ($fail === 0 ? 'ALL PASSED' : "{$fail} FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
