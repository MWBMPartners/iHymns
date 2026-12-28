<?php

declare(strict_types=1);

/**
 * test-pd-scope-guard.php — every public song read carries the public-domain rule (#2280, D-017)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the rule only works if EVERY place that lists or fetches songs applies it. This test walks
 * the whole public web tree and finds every hand-written song query (anything built with
 * songVisibleSql(), the marker the "hidden songs" census #1694 put on each one). Each must either
 * carry the public-domain predicate beside it, or say why not with an `@pd-scope-exempt:` marker.
 * The list of sites is read from the tree, never typed here, so a NEW query without the predicate
 * fails the build.
 *
 * Staff pages under manage/ are skipped on purpose (curators must see what they curate), as are
 * the SongData methods that go through SongData::_visible() (covered by test-pd-scope-core.php).
 *
 * MUTATIONS RUN (each fails this test, then restored):
 *   M1 theme_index.php: drop songAudienceSql from $servable            -> section 1 names theme_index.php
 *   M2 api.php tag-songs query: drop songAudienceSql                   -> section 1 names api.php
 *   Section 3 plants a leaking query in a scratch folder and proves the scan reports it.
 */

$root = dirname(__DIR__, 2) . '/appWeb/public_html';
$fail = 0;
function t(string $name, bool $ok): void { global $fail; echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . "\n"; if (!$ok) { $fail++; } }

/** Strip nothing: markers live in comments on purpose. Returns the lines of a file. */
function pdg_lines(string $path): array { return preg_split('/\R/', (string)file_get_contents($path)) ?: []; }

/**
 * Sites: lines that CALL songVisibleSql( (not its definition, not a docblock mention).
 * A site is covered when, within WINDOW lines either side, there is a PD predicate call or an exempt marker.
 */
function pdg_scan(string $root, int $window = 12): array
{
    $bad = []; $count = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $p = $f->getPathname();
        if (substr($p, -4) !== '.php') { continue; }
        $rel = ltrim(substr($p, strlen($root)), '/');
        if (strpos($rel, 'manage/') === 0) { continue; }                 // staff surfaces
        if ($rel === 'includes/songbook_visibility.php' || $rel === 'includes/song_soft_delete.php') { continue; } // the definitions
        $L = pdg_lines($p);
        if (preg_match('/@pd-scope-exempt-file:\s*\S.{14,}/', (string)file_get_contents($p))) { continue; }
        foreach ($L as $i => $line) {
            if (!preg_match('/songVisibleSql\s*\(\s*\$/', $line)) { continue; }
            $t = ltrim($line);
            if ($t[0] === '*' || strpos($t, '/*') === 0 || strpos($t, '//') === 0) { continue; }   // comment mention
            if (preg_match('/function\s+songVisibleSql/', $line)) { continue; }
            $count++;
            $lo = max(0, $i - $window); $hi = min(count($L) - 1, $i + $window);
            $ok = false;
            for ($j = $lo; $j <= $hi; $j++) {
                if (preg_match('/songAudienceSql\s*\(|songMusicAudienceSql\s*\(|pdScopeRuleOn\s*\(|sitemapPdScopeClause\s*\(|@pd-scope-exempt:/', $L[$j])) { $ok = true; break; }
            }
            if (!$ok) { $bad[] = $rel . ':' . ($i + 1); }
        }
    }
    return [$count, $bad];
}

echo "1. every public song query carries the rule (tree-derived)\n";
[$count, $bad] = pdg_scan($root);
t("found a plausible number of public song queries ($count, floor 20)", $count >= 20);
t('no public song query is missing the predicate' . ($bad ? ' — ' . implode(', ', $bad) : ''), $bad === []);

echo "2. the exempt markers carry a reason\n";
$noReason = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (substr($f->getPathname(), -4) !== '.php') { continue; }
    foreach (pdg_lines($f->getPathname()) as $n => $line) {
        if (preg_match('/@pd-scope-exempt:\s*(.*)$/', $line, $m) && strlen(trim(preg_replace('/\*\/.*$/', '', $m[1]))) < 15) {
            $noReason[] = basename($f->getPathname()) . ':' . ($n + 1);
        }
    }
}
t('every @pd-scope-exempt: marker explains itself' . ($noReason ? ' — ' . implode(', ', $noReason) : ''), $noReason === []);

echo "3. the scan can fail (self-check on a planted file)\n";
$tmp = sys_get_temp_dir() . '/pdg_' . getmypid();
@mkdir($tmp . '/includes', 0777, true);
file_put_contents($tmp . '/includes/leak.php', "<?php\n\$sql = 'SELECT 1 FROM tblSongs s WHERE ' . songVisibleSql(\$db, 's');\n");
[$c2, $b2] = pdg_scan($tmp);
t('a planted query with no predicate is reported', $c2 === 1 && $b2 === ['includes/leak.php:2']);
file_put_contents($tmp . '/includes/leak.php', "<?php\n\$sql = 'SELECT 1 FROM tblSongs s WHERE ' . songVisibleSql(\$db, 's') . ' AND ' . songAudienceSql(\$db, 's');\n");
[$c3, $b3] = pdg_scan($tmp);
t('the same query with the predicate passes', $c3 === 1 && $b3 === []);
@unlink($tmp . '/includes/leak.php'); @rmdir($tmp . '/includes'); @rmdir($tmp);

echo $fail === 0 ? "\nAll PD scope guard assertions passed.\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
