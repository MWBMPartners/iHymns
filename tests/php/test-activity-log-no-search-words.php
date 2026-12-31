<?php

declare(strict_types=1);

/**
 * iHymns — no code path writes a typed search word into tblActivityLog (#2401)
 *
 * The list of places is DERIVED FROM THE TREE, never typed here (rule #34):
 *   1. every file under appWeb/ that INSERTs into tblActivityLog is found; each must be on a short list that
 *      says why it is safe (the one writer, or a one-off migration that writes fixed words).
 *   2. every logActivity()/logActivityError() call is found with a token scan; if its argument text names a
 *      free-text key (query, q, term, search, keyword, text, words) it must also pass through
 *      activityLogScrubQuery().
 *   3. the Referer header may be read for the log only through activityLogScrubReferrer().
 *
 * It cannot see a search word placed in a variable-named key or built at run time; the real-database test
 * tests/php/test-activity-log-retention.php covers the one request line the site writes.
 *
 *   php tests/php/test-activity-log-no-search-words.php
 */

$repo = dirname(__DIR__, 2);
$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->isFile() && substr($f->getFilename(), -4) === '.php' && !str_contains($f->getPathname(), '/lib/')) {
        $files[] = $f->getPathname();
    }
}
sort($files);

/* 1. Who inserts into tblActivityLog. Each entry says why it is safe. */
$writers = [
    'appWeb/public_html/includes/activity_log.php' => 'the one writer; its request line passes through activityLogScrubQuery()',
    'appWeb/public_html/includes/activity_log_pending.php' => 'moves lines the one writer already cleaned and kept while the database was down (#2497)',
    'appWeb/public_html/includes/lyric_lines_sync.php' => 'writes a fixed audit action with a song id, never typed words',
    'appWeb/public_html/manage/notifications.php' => 'writes a fixed audit action with ids, never typed words',
    'appWeb/public_html/manage/setup-database.php' => 'writes fixed backup audit actions with file names, never typed words',
    'appWeb/.sql/migrate-backfill-song-language-from-songbook.php' => 'one-off migration writing a fixed audit line with counts',
];
$found = [];
foreach ($files as $path) {
    $src = (string)file_get_contents($path);
    if (preg_match('/INSERT\s+INTO\s+`?tblActivityLog`?\s*\(/i', $src) === 1) {
        $found[] = substr($path, strlen($repo) + 1);
    }
}
foreach ($found as $rel) {
    chk("INSERT INTO tblActivityLog in {$rel} is a known, reasoned writer", isset($writers[$rel]), 'add it to the list with a reason, after checking it never stores typed words');
}
chk('the list has no stale entry', array_values(array_diff(array_keys($writers), $found)) === [], implode(', ', array_diff(array_keys($writers), $found)));

/* 2. logActivity calls naming a free-text key. */
$bad = 0; $seen = 0;
foreach ($files as $path) {
    $src = (string)file_get_contents($path);
    if (!preg_match('/logActivity(Error)?\s*\(/', $src)) { continue; }
    $tokens = token_get_all($src);
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING || !in_array($tokens[$i][1], ['logActivity', 'logActivityError'], true)) { continue; }
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) { $j++; }
        if (!isset($tokens[$j]) || $tokens[$j] !== '(') { continue; }
        if ($i > 0 && is_array($tokens[$i - 1]) && $tokens[$i - 1][0] === T_FUNCTION) { continue; }
        $depth = 0; $span = '';
        for ($k = $j; $k < $n; $k++) {
            $t = $tokens[$k];
            $txt = is_array($t) ? $t[1] : $t;
            if ($txt === '(') { $depth++; }
            if ($txt === ')') { $depth--; }
            $span .= $txt;
            if ($depth === 0) { break; }
        }
        $seen++;
        if (preg_match('/[\'"](query|q|term|search|searchterm|search_term|keyword|keywords|text)[\'"]\s*=>/i', $span) === 1
            && !str_contains($span, 'activityLogScrubQuery')) {
            $bad++;
            chk('log call in ' . substr($path, strlen($repo) + 1) . ' names a free-text key without the scrubber', false, substr($span, 0, 120));
        }
    }
}
chk("no logActivity call names a free-text key without the scrubber ({$seen} calls scanned)", $bad === 0 && $seen > 100);

/* 3. The Referer for the log goes through the scrubber. */
$alog = (string)file_get_contents($repo . '/appWeb/public_html/includes/activity_log.php');
preg_match_all('/HTTP_REFERER/', $alog, $m);
chk('activity_log.php reads the Referer exactly once, inside the scrubber call', count($m[0]) === 1 && str_contains($alog, "activityLogScrubReferrer((string)(\$_SERVER['HTTP_REFERER']"));

echo "\n" . ($fail === 0 ? 'ALL PASSED' : "{$fail} FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
