<?php

declare(strict_types=1);

/**
 * iHymns — the three-site check is really asked (#2459)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: reads the code, not the database. It fails if a reading could start
 * without asking, if something else could start one, or if an admin page stops
 * recording that this site is ready.
 *
 * The stamp also promises the switch-on rule. That is covered elsewhere and not
 * written twice: test-import-book-open-db.php lists every writer of IsDisabled
 * and refuses to switch on an unfinished book.
 *
 *   php tests/php/test-site-ready-guard.php
 */

$failures = 0;
function check(string $label, bool $cond, string $detail = ''): void
{
    global $failures;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $failures++; }
}

$appWeb = dirname(__DIR__, 2) . '/appWeb';
$stripped = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appWeb, FilesystemIterator::SKIP_DOTS)) as $f) {
    $rel = substr($f->getPathname(), strlen($appWeb) + 1);
    if ($f->getExtension() !== 'php' || preg_match('~(^|/)vendor/|^private_html/lib/~', $rel)) { continue; }
    $code = '';
    foreach (PhpToken::tokenize((string)file_get_contents($f->getPathname())) as $t) {
        $code .= $t->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $t->text;
    }
    $stripped[$rel] = $code;
}
check('files were read', count($stripped) > 200, (string)count($stripped));

$store = $stripped['public_html/includes/import_inbox_store.php'] ?? '';
$start = preg_match('/\bfunction importRunStart\(.*?(?=\nfunction |\z)/s', $store, $m) ? $m[0] : '';
$asks = preg_match('/(\$\w+)\s*=\s*siteReadyMissing\(\$db, \'import_guard\'\)/', $start, $a, PREG_OFFSET_CAPTURE) ? $a : null;
$insert = strpos($start, 'INSERT INTO `tblImportRuns`');
check('importRunStart() asks whether the sites are ready, before it adds the run',
    $asks !== null && $insert !== false && $asks[0][1] < $insert);
check('...and refuses on the answer', $asks !== null
    && preg_match('/if \(' . preg_quote($asks[1][0], '/') . ' !== \[\]\) \{\s*return importRefusal\(409, \'sites_not_ready\'/', $start) === 1);

$inserters = [];
foreach ($stripped as $rel => $code) {
    $n = preg_match_all('/\b(?:INSERT(?:\s+IGNORE)?|REPLACE)\s+INTO\s+`?tblImportRuns\b/i', $code);
    if ($n > 0) { $inserters[$rel] = $n; }
}
check('nothing else adds a reading', $inserters === ['public_html/includes/import_inbox_store.php' => 1], json_encode($inserters));

check('an admin page records that this site is ready',
    preg_match('/\bsiteReadyStamp\(getDbMysqli\(\), \'import_guard\'\)/', $stripped['public_html/manage/includes/admin-nav.php'] ?? '') === 1);

echo "\n" . ($failures === 0 ? 'All three-site guard checks passed.' : "$failures check(s) FAILED.") . "\n";
exit($failures === 0 ? 0 : 1);
