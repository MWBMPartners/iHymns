<?php

declare(strict_types=1);

/**
 * iHymns — everything that writes a song's sections back locks the song first (#2506, #2552)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: whoever reads a song's sections and writes them back must hold the song
 * while doing it, or somebody else's save in between is lost.
 *
 * DETAILED: the callers of lyricLinesWriteComponents() are found in the code, not
 * listed here. A caller is in order when one of these is true:
 *   - it takes the lock (lyricLinesLockSongSections(), or the song's own row
 *     FOR UPDATE) before it first reads sections or passes them on;
 *   - it says the song was just inserted (the last argument is a literal `true`);
 *   - it is a function that takes no lock itself and every one of ITS callers is
 *     in order (they are then checked the same way);
 *   - it carries `@section-lock-exempt: <reason>`.
 * It cannot see whether a transaction is open; the two-connection tests do that.
 *
 *   php tests/php/test-section-lock-order.php
 */

require_once __DIR__ . '/lib/php_source_units.php';

const SECTION_WRITER = 'lyricLinesWriteComponents';

/**
 * @param array<string,string> $sources file name => PHP source
 * @return array{checked:list<string>, faults:list<string>}
 */
function sectionLockCheck(array $sources): array
{
    $units = [];                      /* "file :: unit" => unit */
    foreach ($sources as $file => $src) {
        if (stripos($src, 'Components') === false && stripos($src, 'Snapshot') === false) { continue; }
        foreach (phpSourceUnits($src) as $name => $unit) {
            $units["{$file} :: {$name}"] = $unit + ['name' => $name];
        }
    }

    $callsTo = static function (string $code, string $fn): array {
        preg_match_all('/(?<!function )\b' . preg_quote($fn, '/') . '\s*\(/', $code, $m, PREG_OFFSET_CAPTURE);
        return $m[0];
    };
    /* Is the last argument of the call starting at $at the word `true`? */
    $forNewSong = static function (string $code, int $at): bool {
        for ($i = (int)strpos($code, '(', $at), $depth = 0, $n = strlen($code); $i < $n; $i++) {
            $depth += $code[$i] === '(' ? 1 : ($code[$i] === ')' ? -1 : 0);
            if ($depth === 0) { return preg_match('/,\s*true\s*$/', substr($code, $at, $i - $at)) === 1; }
        }
        return false;
    };
    $lockAt = static function (array $unit): ?int {
        $code = $unit['code'];
        $found = [];
        if (preg_match('/\blyricLinesLockSongSections\s*\(/', $code, $m, PREG_OFFSET_CAPTURE)) { $found[] = $m[0][1]; }
        /* The song's own row, held by hand: its SELECT (perhaps with a helper's text joined into it) ends FOR UPDATE. */
        $strings = $unit['strings'];
        foreach ($strings as $k => $sql) {
            if (preg_match('/^\s*SELECT\b.*\bFROM\s+`?tblSongs`?\b/is', $sql)
                && stripos(implode(' ', array_slice($strings, $k, 3)), 'FOR UPDATE') !== false) {
                $at = strpos($code, '@SQL:SELECT:tblSongs@');
                if ($at !== false) { $found[] = $at; }
                break;
            }
        }
        return $found === [] ? null : min($found);
    };

    $checked = [];
    $faults  = [];
    $queue   = [SECTION_WRITER];
    $seen    = [SECTION_WRITER => true];
    while ($queue !== []) {
        $fn = array_shift($queue);
        $callers = 0;
        foreach ($units as $id => $unit) {
            foreach ($callsTo($unit['code'], $fn) as [, $at]) {
                $callers++;
                $checked[$id] = true;
                if ($forNewSong($unit['code'], $at)) { continue; }
                if (preg_match('/@section-lock-exempt:\s*\S/', implode("\n", $unit['comments']))) { continue; }
                $lock = $lockAt($unit);
                if ($lock !== null) {
                    preg_match('/\b(lyricLinesEditableComponents|ed2_currentComponents)\s*\(|@SQL:SELECT:tblSongComponents@/',
                        $unit['code'], $read, PREG_OFFSET_CAPTURE);
                    if ($lock > min($at, $read[0][1] ?? $at)) { $faults[] = "{$id}: reads or writes sections before it locks"; }
                    continue;
                }
                /* A named function may leave the lock to its callers. */
                $name = $unit['name'];
                if (preg_match('/^[A-Za-z_]\w*$/', $name)) {
                    if (!isset($seen[$name])) { $seen[$name] = true; $queue[] = $name; }
                    continue;
                }
                $faults[] = "{$id}: calls {$fn}() without locking the song";
            }
        }
        if ($callers === 0) { $faults[] = "{$fn}(): takes no lock and no caller was found"; }
    }
    return ['checked' => array_keys($checked), 'faults' => array_values(array_unique($faults))];
}

$pass = 0; $fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$appWeb  = dirname(__DIR__, 2) . '/appWeb';
$sources = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appWeb, FilesystemIterator::SKIP_DOTS)) as $file) {
    $path = (string)$file;
    if (str_ends_with($path, '.php') && !preg_match('~/(vendor|private_html)/~', $path)) {
        $sources[substr($path, strlen($appWeb) + 1)] = (string)file_get_contents($path);
    }
}
$r = sectionLockCheck($sources);
chk('every writer of sections locks the song first', $r['faults'] === [], "\n    " . implode("\n    ", $r['faults']));
chk('the search found callers', count($r['checked']) >= 10, implode(', ', $r['checked']));

/* The check must be able to fail. */
$faults = static fn(string $body): int => count(sectionLockCheck(['x.php' => "<?php {$body}"])['faults']);
$write  = 'lyricLinesWriteComponents($db, $id, $c);';
$read   = '$c = lyricLinesEditableComponents($db, $id);';
$lock   = 'lyricLinesLockSongSections($db, $id);';
chk('locked before reading passes', $faults("function a(\$db, \$id) { {$lock} {$read} {$write} }") === 0);
chk('no lock and no caller fails', $faults("function a(\$db, \$id) { {$read} {$write} }") > 0);
chk('locked after reading fails', $faults("function a(\$db, \$id) { {$read} {$lock} {$write} }") > 0);
chk('a lock only mentioned in a comment fails', $faults("function a(\$db, \$id) { /* {$lock} */ {$read} {$write} }") > 0);
chk('a new caller of a wrapper is checked too', $faults("function w(\$db, \$id, \$c) { {$write} }
    function good(\$db, \$id) { {$lock} {$read} w(\$db, \$id, \$c); }
    function bad(\$db, \$id) { {$read} w(\$db, \$id, \$c); }") > 0);
chk('a new song needs no lock', $faults('function a($db, $id, $c) { lyricLinesWriteComponents($db, $id, $c, true); }') === 0);
chk('the song row FOR UPDATE counts', $faults("function a(\$db, \$id) { \$db->prepare('SELECT `SongId` FROM `tblSongs` WHERE `SongId` = ? FOR UPDATE'); {$read} {$write} }") === 0);
chk('...a plain read of it does not', $faults("function a(\$db, \$id) { \$db->prepare('SELECT `SongId` FROM `tblSongs` WHERE `SongId` = ?'); {$read} {$write} }") > 0);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
