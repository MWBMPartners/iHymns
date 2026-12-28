<?php
/**
 * Guard (#2395, rule #29/#34): every admin form POST uses the ONE shared CSRF
 * check, validateCsrfRequest(). A bare validateCsrf() call (the old
 * hidden-code-only check) is what made forms fail with "session expired" while
 * the person was still signed in. The list of files comes from the tree, and
 * only real code is read (comments are stripped with the PHP tokenizer).
 *
 * Allowed: includes/auth.php (the definition and arm (a)) and login.php (it adds
 * its own same-origin fallback because no session exists yet).
 *
 * Usage: php tests/php/test-csrf-one-check.php
 */
$root  = dirname(__DIR__, 2) . '/appWeb/public_html';
$allow = ['manage/includes/auth.php', 'manage/login.php'];
$bad   = [];
$seen  = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if (!$file->isFile() || substr($file->getFilename(), -4) !== '.php') { continue; }
    $rel = ltrim(substr($file->getPathname(), strlen($root)), '/');
    $src = (string)file_get_contents($file->getPathname());
    if (strpos($src, 'validateCsrf') === false) { continue; }
    $seen++;
    $code = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) {
            if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT || $t[0] === T_INLINE_HTML) { continue; }
            $code .= $t[1];
        } else { $code .= $t; }
    }
    if (preg_match('/(?<![A-Za-z_>:\$])validateCsrf\s*\(/', $code) && !preg_match('/function\s+validateCsrf\s*\(/', $code)
        && !in_array($rel, $allow, true)) {
        $bad[] = $rel;
    }
}
if ($seen < 10) { fwrite(STDERR, "FAIL: only $seen files scanned — the scan is broken.\n"); exit(1); }
if ($bad) {
    fwrite(STDERR, "FAIL: bare validateCsrf() (stale-code-only) in: " . implode(', ', $bad) . "\nUse validateCsrfRequest().\n");
    exit(1);
}
echo "PASS: no bare validateCsrf() outside auth.php/login.php ($seen files mention it).\n";
