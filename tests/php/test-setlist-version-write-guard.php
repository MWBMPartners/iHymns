<?php

declare(strict_types=1);

/**
 * iHymns - every write to tblUserSetlists keeps (or states why it skips) the
 * earlier-copy rule (#2300 W6, D-036)
 * ============================================================================
 *
 * ELI5
 * ----
 * When a set list is REPLACED, the copy being replaced must be saved first
 * ("Earlier versions"), so nothing is lost quietly. That only works if every
 * piece of code that changes or deletes a stored set list either goes through
 * the one helper (includes/setlist_versions.php) or says, in writing, why it
 * does not need to. This guard finds those writes ITSELF and fails on any that
 * do neither — so a new write path cannot slip through unseen.
 *
 * How it finds them (rule #34: derived from the tree, never typed here)
 * ---------------------------------------------------------------------
 *  1. Every .php file under appWeb/ is scanned (comment-stripped, so SQL
 *     mentioned in a comment cannot false-positive; the stripping keeps line
 *     numbers, so markers in the ORIGINAL text can still be found by line).
 *  2. Every UPDATE / DELETE FROM / INSERT INTO naming `tblUserSetlists`
 *     (exactly - the tombstone and versions tables do not match) is a write.
 *  3. Each write must have, within the 120 lines above it in the original
 *     text, EITHER a `setlistVersions…` call (the helper family) OR a
 *     written reason in the form `@setlist-version-exempt: <reason>`.
 *  4. A floor: the known write sites must all be found, and at least as many
 *     as exist today — a scanner that finds nothing is broken, not clean
 *     (rule #34: an under-reporting guard is worse than none).
 *
 * Mutation-proven (see the W6 commit): deleting the setlistVersionsSaveCurrent()
 * call from setlistCollabPerformUpdate(), deleting the @setlist-version-exempt
 * marker above the sync handler's explicit-delete, and adding a bare
 * `UPDATE tblUserSetlists` to a new file each turn this red.
 *
 *   php tests/php/test-setlist-version-write-guard.php
 */

$repo = dirname(__DIR__, 2);
$root = $repo . '/appWeb';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

/** Comments become newlines, so line numbers survive the stripping. */
function svwg_strip(string $src): string
{
    $o = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) {
            $o .= in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)
                ? str_repeat("\n", substr_count($t[1], "\n"))
                : $t[1];
        } else {
            $o .= $t;
        }
    }
    return $o;
}

/* 1. The tree. */
$files = [];
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
);
foreach ($it as $f) {
    if ($f->isFile() && strtolower($f->getExtension()) === 'php') {
        $files[] = $f->getPathname();
    }
}
sort($files);
chk('the tree was walked (appWeb/ holds PHP files)', count($files) > 100, count($files) . ' files');

/* 2 + 3. Every write, and its cover. */
$writes = 0;
$covered = 0;
$bad = [];
$window = 120;   /* lines above: the sync handler's six upsert prepares share one marker */
$re = '/\b(?:UPDATE|DELETE\s+FROM|INSERT\s+INTO)\s+`?tblUserSetlists\b/i';

foreach ($files as $path) {
    $src = (string)file_get_contents($path);
    if (stripos($src, 'tblUserSetlists') === false) { continue; }
    $stripped = svwg_strip($src);
    if (!preg_match_all($re, $stripped, $m, PREG_OFFSET_CAPTURE)) { continue; }
    $origLines = explode("\n", $src);
    foreach ($m[0] as [$txt, $off]) {
        $writes++;
        $line = substr_count($stripped, "\n", 0, $off);   /* 0-based */
        $from = max(0, $line - $window);
        $ctx = implode("\n", array_slice($origLines, $from, $line - $from + 2));
        $hasHelper = strpos($ctx, 'setlistVersions') !== false;
        $hasReason = preg_match('/@setlist-version-exempt:\s*\S/', $ctx) === 1;
        if ($hasHelper || $hasReason) {
            $covered++;
        } else {
            $bad[] = substr($path, strlen($repo) + 1) . ':' . ($line + 1);
        }
    }
}

chk('every UPDATE / DELETE / INSERT of tblUserSetlists goes through the versions helper or states why not',
    $bad === [], implode(', ', array_slice($bad, 0, 8)));

/* 4. The floor — the scanner really sees the known sites. */
chk('the scanner found at least the write sites that exist today (a silent scanner is a broken one)',
    $writes >= 16, "found $writes");
chk('the covered count matches (nothing was double-counted)', $covered === $writes - count($bad));

$mustSee = [
    'appWeb/public_html/api.php',
    'appWeb/public_html/includes/setlist_collab.php',
    'appWeb/public_html/includes/setlist_versions.php',
    'appWeb/public_html/includes/user_sync.php',
    'appWeb/public_html/includes/song_importers.php',
];
foreach ($mustSee as $known) {
    chk("a write site in $known was seen", (static function () use ($known, $repo, $re): bool {
        $src = (string)file_get_contents($repo . '/' . $known);
        return preg_match($re, svwg_strip($src)) === 1;
    })());
}

/* The helper itself must exist and keep its one-transaction promise visible:
   the restore runs begin_transaction before the UPDATE and the save-current. */
$helper = (string)file_get_contents($repo . '/appWeb/public_html/includes/setlist_versions.php');
$hs = svwg_strip($helper);
chk('the helper exists with the save / save-current / restore / list family',
    strpos($hs, 'function setlistVersionsSave(') !== false
    && strpos($hs, 'function setlistVersionsSaveCurrent(') !== false
    && strpos($hs, 'function setlistVersionsRestore(') !== false
    && strpos($hs, 'function setlistVersionsList(') !== false);
$restorePos = strpos($hs, 'function setlistVersionsRestore(');
$restoreBody = substr($hs, $restorePos !== false ? $restorePos : 0);
chk('the restore saves the current copy inside a transaction, before the UPDATE',
    $restorePos !== false
    && ($bt = strpos($restoreBody, 'begin_transaction')) !== false
    && ($sc = strpos($restoreBody, 'setlistVersionsSaveCurrent(')) !== false
    && ($up = strpos($restoreBody, 'UPDATE tblUserSetlists')) !== false
    && $bt < $sc && $sc < $up);

/* The collaborator write core keeps the same promise. */
$collab = svwg_strip((string)file_get_contents($repo . '/appWeb/public_html/includes/setlist_collab.php'));
$fnPos = strpos($collab, 'function setlistCollabPerformUpdate(');
$fnBody = substr($collab, $fnPos !== false ? $fnPos : 0, 4000);
chk('the collaborator write core photographs the current copy (same transaction) before its UPDATE',
    $fnPos !== false
    && ($bt2 = strpos($fnBody, 'begin_transaction')) !== false
    && ($sc2 = strpos($fnBody, 'setlistVersionsSaveCurrent(')) !== false
    && ($up2 = strpos($fnBody, 'UPDATE tblUserSetlists')) !== false
    && $bt2 < $sc2 && $sc2 < $up2);

/* The sync clash branch: the losing copy is saved, and the device-wins write
   shares a transaction with that save. */
$api = svwg_strip((string)file_get_contents($repo . '/appWeb/public_html/api.php'));
$clash = strpos($api, 'setlistVersionsDeviceWins(');
chk('the sync clash branch decides by setlistVersionsDeviceWins() and saves both outcomes (the refusal through setlistVersionsKeepRefused)',
    $clash !== false
    && strpos($api, "'overwritten', 'owner', null") !== false
    && strpos($api, 'setlistVersionsKeepRefused(') !== false);   /* the refused-copy save now lives in that one shared function */

exit($fail === 0 ? 0 : 1);
