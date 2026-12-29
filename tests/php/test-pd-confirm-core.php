<?php

declare(strict_types=1);

/**
 * test-pd-confirm-core.php — public-domain confirmation core (#2280, D-018)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: proves (1) the who/when rule is right for every case of a flag changing, and
 * (2) every place in the code that writes the two public-domain flags also runs the
 * ONE reconcile function, so a funnel can never forget to record (or clear) the stamp.
 * The file list in (2) is derived from the tree, never typed (rule #34).
 *
 * Real-database coverage (IHYMNS_TEST_DSN) is NOT RUN here: this machine has no database.
 *
 * MUTATIONS RUN (each makes this test fail, then was restored):
 *   M1 pdConfirmDecide: return 'stamp' for an importer (canConfirm=false) 0->1 -> case 3 fails.
 *   M2 pdConfirmDecide: 'keep' becomes 'stamp' for 1->1 -> case 4 fails (re-save would restamp).
 *   M3 remove the reconcile call from save_song_core.php -> section 2 fails naming the file.
 *   M4 add an unreconciled `UPDATE tblSongs SET LyricsPublicDomain=1` in a scratch file -> fails.
 */

require_once dirname(__DIR__, 2) . '/appWeb/public_html/includes/pd_confirm.php';

$fail = 0;
function t(string $name, bool $ok): void { global $fail; echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . "\n"; if (!$ok) { $fail++; } }

echo "1. decision truth table\n";
t('flag cleared -> clear (any actor)',               pdConfirmDecide(1, 0, true) === 'clear' && pdConfirmDecide(0, 0, false) === 'clear');
t('0->1 by a confirmer -> stamp',                    pdConfirmDecide(0, 1, true) === 'stamp');
t('0->1 by an importer/other -> clear, never stamp', pdConfirmDecide(0, 1, false) === 'clear');
t('1->1 re-save changes nothing -> keep',            pdConfirmDecide(1, 1, true) === 'keep' && pdConfirmDecide(1, 1, false) === 'keep');

echo "2. every writer of the flags runs the reconcile (derived from the tree)\n";
$root = dirname(__DIR__, 2) . '/appWeb/public_html';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$writers = [];
foreach ($it as $f) {
    $p = $f->getPathname();
    if (substr($p, -4) !== '.php' || str_contains($p, '/vendor/') || str_contains($p, '/private_html/')) { continue; }
    $src = (string)file_get_contents($p);
    /* A WRITE of a flag: a SQL assignment (or ON DUPLICATE KEY VALUES()) to the column,
       or an INSERT column list that names it. Reads (AS alias, WHERE x = 1) do not match. */
    $writes = (bool)preg_match('/\b(?:UPDATE|INSERT\s+INTO)\b[^;]{0,400}?\b(?:Lyrics|Music)PublicDomain\b/is', $src)
           || (bool)preg_match('/\b(?:Lyrics|Music)PublicDomain\s*=\s*(?:\?|VALUES\()/i', $src)
           || (bool)preg_match("/'(?:Lyrics|Music)PublicDomain'\s*,\s*'HasAudio'/", $src)
           || (bool)preg_match("/=>\s*\['(?:Lyrics|Music)PublicDomain',\s*'i'\]/", $src);   /* api2 field map */
    if ($writes && !str_contains($p, 'includes/pd_confirm.php') && !str_contains($p, 'migration-registry.php')) {
        $writers[$p] = $src;
    }
}
/* Three since #1601 (D-173): the fourth was the old editor's API (manage/editor/api.php),
   deleted with that editor. The others are the importers and the two save paths. */
t('the walker found the known writers (floor of 3)', count($writers) >= 3);
foreach ($writers as $p => $src) {
    t('reconciles: ' . substr($p, strlen($root) + 1), str_contains($src, 'pdConfirmReconcileAfterFlagWrite('));
}

echo "3. the entitlement exists and is not editor-wide\n";
$ent = (string)file_get_contents($root . '/includes/entitlements.php');
t('confirm_public_domain is registered', (bool)preg_match("/'confirm_public_domain'\s*=>\s*\[([^\]]*)\]/", $ent, $m));
t('an editor may not confirm by default', isset($m[1]) && !str_contains($m[1], "'editor'"));

echo $fail === 0 ? "\nAll pd-confirm assertions passed.\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
