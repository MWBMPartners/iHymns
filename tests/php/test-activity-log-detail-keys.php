<?php

declare(strict_types=1);

/**
 * iHymns — every person-like key written to the audit log is on the clean-up's removal list (#2401, R4)
 *
 * ELI5: the 90-day clean-up removes names, emails and account numbers from old log lines, but only the keys it
 * knows about. This test reads every logActivity() call in the code, collects the keys of its Details array,
 * and fails if a key that looks like it holds a person (username, email, by, actor, owner, ...) is missing from
 * the removal list, unless it is on a short allow-list below with a written reason.
 *
 * DETAIL: tree-derived (the calls are found with PHP's own tokenizer, never from a list typed here) and
 * mutation-proven (see the self-check at the end: take a real key off the list in memory, the check must fail).
 * Covers logActivity() (4th argument), logActivityError() (5th) and any file that writes to tblActivityLog with a
 * raw INSERT (its json_encode([...]) arrays).
 *
 *   php tests/php/test-activity-log-detail-keys.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb';
require_once $web . '/public_html/includes/log_scrub.php';
require_once $web . '/public_html/includes/activity_log_retention.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

/** Keys of an array literal in a token list, as `parent.key` paths (top level has no parent). */
function detailKeysOfTokens(array $toks): array
{
    $out = []; $stack = []; $pending = null; $n = count($toks);
    $txt = static fn($x) => is_array($x) ? $x[1] : $x;
    for ($i = 0; $i < $n; $i++) {
        $x = $toks[$i]; $s = $txt($x);
        if (is_array($x) && $x[0] === T_WHITESPACE) { continue; }
        if (is_array($x) && $x[0] === T_CONSTANT_ENCAPSED_STRING) {
            $j = $i + 1;
            while ($j < $n && is_array($toks[$j]) && $toks[$j][0] === T_WHITESPACE) { $j++; }
            if ($j < $n && is_array($toks[$j]) && $toks[$j][0] === T_DOUBLE_ARROW) {
                $key = trim($s, "'\"");
                $out[] = ltrim(implode('.', array_merge($stack, [$key])), '.');
                $pending = $key;
            }
            continue;
        }
        if ($s === ',' || $s === '?' || $s === ':') { $pending = null; continue; }
        if ($s === '[' || $s === '(') { $stack[] = $pending ?? ''; $pending = null; continue; }
        if ($s === ']' || $s === ')') { array_pop($stack); }
    }
    return $out;
}

/** Details keys of every logActivity()/logActivityError() call in a file. */
function detailKeysInSource(string $src): array
{
    $t = token_get_all($src); $n = count($t); $out = [];
    $txt = static fn($x) => is_array($x) ? $x[1] : $x;
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($t[$i]) || $t[$i][0] !== T_STRING || !in_array($t[$i][1], ['logActivity', 'logActivityError'], true)) { continue; }
        $p = $i - 1;
        while ($p >= 0 && is_array($t[$p]) && $t[$p][0] === T_WHITESPACE) { $p--; }
        if ($p >= 0 && is_array($t[$p]) && in_array($t[$p][0], [T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) { continue; }
        $j = $i + 1;
        while ($j < $n && is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) { $j++; }
        if ($txt($t[$j]) !== '(') { continue; }
        $depth = 0; $args = [[]];
        for ($k = $j + 1; $k < $n; $k++) {
            $s = $txt($t[$k]);
            if ($s === '(' || $s === '[' || $s === '{') { $depth++; }
            elseif ($s === ')' || $s === ']' || $s === '}') { if ($depth === 0) { break; } $depth--; }
            elseif ($s === ',' && $depth === 0) { $args[] = []; continue; }
            $args[count($args) - 1][] = $t[$k];
        }
        $idx = $t[$i][1] === 'logActivity' ? 3 : 4;
        if (isset($args[$idx])) { $out = array_merge($out, detailKeysOfTokens($args[$idx])); }
    }
    return $out;
}

/** Keys of every json_encode([...]) array in a file that also writes straight into tblActivityLog. */
function rawInsertKeysInSource(string $src): array
{
    if (!str_contains($src, 'INTO tblActivityLog')) { return []; }
    $t = token_get_all($src); $n = count($t); $out = [];
    $txt = static fn($x) => is_array($x) ? $x[1] : $x;
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($t[$i]) || $t[$i][0] !== T_STRING || $t[$i][1] !== 'json_encode') { continue; }
        $j = $i + 1;
        while ($j < $n && is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) { $j++; }
        if ($txt($t[$j]) !== '(') { continue; }
        $depth = 0; $arg = [];
        for ($k = $j + 1; $k < $n; $k++) {
            $s = $txt($t[$k]);
            if ($s === '(' || $s === '[' || $s === '{') { $depth++; }
            elseif ($s === ')' || $s === ']' || $s === '}') { if ($depth === 0) { break; } $depth--; }
            elseif ($s === ',' && $depth === 0) { break; }
            $arg[] = $t[$k];
        }
        $out = array_merge($out, detailKeysOfTokens($arg));
    }
    return $out;
}

/** Does a key (path) look like it holds who a person is? Looks at the last part, camelCase turned into snake_case. */
function keyLooksPersonal(string $path): bool
{
    $leaf = substr(strrchr('.' . $path, '.'), 1);
    $leaf = strtolower((string)preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $leaf));
    if (in_array($leaf, ['by', 'user', 'admin', 'lookup', 'attempted', 'identifier', 'login', 'actor', 'member_id'], true)) { return true; }
    return preg_match('/(^|_)(username|email|login|actor|owner|collaborator|editor|created_by|display_name|name_used|user_id|member_id)(_|$)/', $leaf) === 1;
}

/** Is the key covered: its top-level name is on the removal list, or its whole path is on the nested list? */
function keyCovered(string $path, array $topKeys, array $paths): bool
{
    if (str_contains($path, '.')) {
        return in_array($path, $paths, true);
    }
    return in_array($path, $topKeys, true);
}

/* Person-like keys that are NOT removed, each with the reason that is true today. */
$allow = [
    'email_ok'         => 'a yes/no: whether an email was sent',
    'email_provider'   => 'the name of the mail service (a company), not a person',
    'email_restored'   => 'a yes/no: whether an old email address was put back',
    'has_email'        => 'a yes/no: whether the account has an email',
    'editor_v2_default' => 'a site setting that picks which editor opens; the word "editor" is part of the setting name',
];

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
foreach ($it as $fi) {
    $pp = $fi->getPathname();
    if ($fi->isFile() && preg_match('/\.php$/', $pp) && !str_contains($pp, '/lib/') && !str_contains($pp, '/vendor/')) { $files[] = $pp; }
}
sort($files);

$found = [];   /* path => list of files */
foreach ($files as $f) {
    $src = (string)file_get_contents($f);
    if (!str_contains($src, 'logActivity') && !str_contains($src, 'INTO tblActivityLog')) { continue; }
    foreach (array_merge(detailKeysInSource($src), rawInsertKeysInSource($src)) as $k) {
        $found[$k][] = substr($f, strlen($repo) + 1);
    }
}

echo "The scan\n";
chk('the scan found a realistic number of Details keys (tree-derived, not a typed list)', count($found) > 150, (string)count($found));
foreach (['username', 'before.username', 'by', 'attempted', 'actor', 'created_by', 'collaborator_username'] as $mustSee) {
    chk("the scan sees the real key '{$mustSee}'", isset($found[$mustSee]));
}

$top = ACTIVITY_LOG_RETENTION_DETAIL_KEYS;
$paths = ACTIVITY_LOG_RETENTION_DETAIL_PATHS;
$bad = [];
foreach ($found as $k => $where) {
    if (!keyLooksPersonal($k)) { continue; }
    $leaf = substr(strrchr('.' . $k, '.'), 1);
    if (keyCovered($k, $top, $paths) || isset($allow[$k]) || isset($allow[$leaf])) { continue; }
    /* member_id and identifier are deliberately kept on musician and songbook lines; they are still on the list. */
    $bad[] = $k . ' (' . implode(', ', array_unique($where)) . ')';
}
echo "\nThe check\n";
chk('every person-like Details key is removed by the clean-up, or allowed with a reason', $bad === [], implode('; ', $bad));
chk('every allow-list entry has a written reason', !in_array('', $allow, true));
$stale = array_filter(array_keys($allow), static fn(string $a): bool => !isset($found[$a]) && !array_filter(array_keys($found), static fn(string $k): bool => substr(strrchr('.' . $k, '.'), 1) === $a));
chk('no allow-list entry is stale (each is still written somewhere)', $stale === [], implode(', ', $stale));

/* ---- mutation proof: the check really can fail ---- */
echo "\nMutation proof\n";
$mut = array_values(array_diff($top, ['by']));
$mutBad = [];
foreach ($found as $k => $where) {
    $leaf = substr(strrchr('.' . $k, '.'), 1);
    if (keyLooksPersonal($k) && !keyCovered($k, $mut, $paths) && !isset($allow[$k]) && !isset($allow[$leaf])) { $mutBad[] = $k; }
}
chk("taking 'by' off the removal list makes the check fail", in_array('by', $mutBad, true));
$mutPaths = array_values(array_diff($paths, ['before.username']));
$mutBad2 = [];
foreach ($found as $k => $where) {
    $leaf = substr(strrchr('.' . $k, '.'), 1);
    if (keyLooksPersonal($k) && !keyCovered($k, $top, $mutPaths) && !isset($allow[$k]) && !isset($allow[$leaf])) { $mutBad2[] = $k; }
}
chk("taking 'before.username' off the nested list makes the check fail", in_array('before.username', $mutBad2, true));
chk('a made-up person-like key is caught by the scanner on a sample', (function (): bool {
    $keys = detailKeysInSource("<?php logActivity('x', 'y', '1', ['owner_name' => 'a', 'inner' => ['added_by' => 1]]);");
    return $keys === ['owner_name', 'inner', 'inner.added_by'];
})());

echo "\n" . ($fail === 0 ? 'ALL PASSED' : "{$fail} FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
