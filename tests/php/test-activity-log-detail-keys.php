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

/** Split the arguments of the call whose opening bracket is at token $j (whitespace dropped). @return list<list<mixed>> */
function callArgsAt(array $t, int $j): array
{
    $n = count($t); $depth = 0; $args = [[]];
    $txt = static fn($x) => is_array($x) ? $x[1] : $x;
    for ($k = $j + 1; $k < $n; $k++) {
        $s = $txt($t[$k]);
        if ($s === '(' || $s === '[' || $s === '{') { $depth++; }
        elseif ($s === ')' || $s === ']' || $s === '}') { if ($depth === 0) { break; } $depth--; }
        elseif ($s === ',' && $depth === 0) { $args[] = []; continue; }
        if (is_array($t[$k]) && $t[$k][0] === T_WHITESPACE) { continue; }
        $args[count($args) - 1][] = $t[$k];
    }
    return $args;
}

/**
 * Functions and closures that only pass their own $details parameter on to logActivity() (a "wrapper"). Found from the
 * tree: the wrapper's name (a function name, or the variable a closure is assigned to, with its `$`) and the position
 * of the parameter that becomes Details. @return array<string,int>
 */
function wrapperDefsInSource(string $src): array
{
    if (!str_contains($src, 'logActivity')) { return []; }
    $t = token_get_all($src); $n = count($t); $out = [];
    $txt = static fn($x) => is_array($x) ? $x[1] : $x;
    $nextSig = static function (array $t, int $i): int { $n = count($t); $i++; while ($i < $n && is_array($t[$i]) && in_array($t[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $i++; } return $i; };
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($t[$i]) || $t[$i][0] !== T_FUNCTION) { continue; }
        $j = $nextSig($t, $i);
        if ($txt($t[$j]) === '&') { $j = $nextSig($t, $j); }
        $name = null;
        if (is_array($t[$j]) && $t[$j][0] === T_STRING) { $name = $t[$j][1]; $j = $nextSig($t, $j); }
        else {
            for ($b = $i - 1; $b >= 0; $b--) {
                if (is_array($t[$b]) && in_array($t[$b][0], [T_WHITESPACE, T_STATIC], true)) { continue; }
                if ($txt($t[$b]) === '=') {
                    for ($c = $b - 1; $c >= 0; $c--) {
                        if (is_array($t[$c]) && $t[$c][0] === T_WHITESPACE) { continue; }
                        if (is_array($t[$c]) && $t[$c][0] === T_VARIABLE) { $name = $t[$c][1]; }
                        break;
                    }
                }
                break;
            }
        }
        if ($name === null || $txt($t[$j]) !== '(') { continue; }
        $params = []; $depth = 0;
        for ($k = $j + 1; $k < $n; $k++) {
            $s = $txt($t[$k]);
            if ($s === '(' || $s === '[') { $depth++; }
            elseif ($s === ')' || $s === ']') { if ($depth === 0) { break; } $depth--; }
            elseif (is_array($t[$k]) && $t[$k][0] === T_VARIABLE && $depth === 0) { $params[] = $t[$k][1]; }
        }
        $bodyStart = null;
        for ($m = $k + 1; $m < $n; $m++) { if ($txt($t[$m]) === '{') { $bodyStart = $m; break; } if ($txt($t[$m]) === ';') { break; } }
        if ($bodyStart === null) { continue; }
        $d = 0; $bodyEnd = $n;
        for ($m = $bodyStart; $m < $n; $m++) { $s = $txt($t[$m]); if ($s === '{') { $d++; } elseif ($s === '}') { $d--; if ($d === 0) { $bodyEnd = $m; break; } } }
        for ($m = $bodyStart; $m < $bodyEnd; $m++) {
            if (!is_array($t[$m]) || $t[$m][0] !== T_STRING || !in_array($t[$m][1], ['logActivity', 'logActivityError'], true)) { continue; }
            $q = $nextSig($t, $m);
            if ($txt($t[$q]) !== '(') { continue; }
            $args = callArgsAt($t, $q);
            $idx = $t[$m][1] === 'logActivity' ? 3 : 4;
            if (isset($args[$idx]) && count($args[$idx]) === 1 && is_array($args[$idx][0]) && $args[$idx][0][0] === T_VARIABLE) {
                $pos = array_search($args[$idx][0][1], $params, true);
                if ($pos !== false) { $out[$name] = (int)$pos; }
            }
        }
    }
    return $out;
}

/** Details keys written through the given wrappers (calls found in this source). @param array<string,int> $wrappers */
function wrapperCallKeysInSource(string $src, array $wrappers): array
{
    $t = token_get_all($src); $n = count($t); $out = [];
    foreach ($t as $i => $tok) {
        if (!is_array($tok) || !in_array($tok[0], [T_STRING, T_VARIABLE], true) || !isset($wrappers[$tok[1]])) { continue; }
        if ($tok[0] === T_STRING) {
            $p = $i - 1;
            while ($p >= 0 && is_array($t[$p]) && $t[$p][0] === T_WHITESPACE) { $p--; }
            if ($p >= 0 && is_array($t[$p]) && in_array($t[$p][0], [T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) { continue; }
        }
        $j = $i + 1;
        while ($j < $n && is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) { $j++; }
        if ($j >= $n || (is_array($t[$j]) ? $t[$j][1] : $t[$j]) !== '(') { continue; }
        $args = callArgsAt($t, $j);
        if (isset($args[$wrappers[$tok[1]]])) { $out = array_merge($out, detailKeysOfTokens($args[$wrappers[$tok[1]]])); }
    }
    return $out;
}

/** Does a key (path) look like it holds who a person is? Looks at the last part, camelCase turned into snake_case. */
function keyLooksPersonal(string $path): bool
{
    $leaf = substr(strrchr('.' . $path, '.'), 1);
    $leaf = strtolower((string)preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $leaf));
    if (in_array($leaf, ['by', 'user', 'admin', 'lookup', 'attempted', 'identifier', 'login', 'actor', 'member_id', 'target_id'], true)) { return true; }
    if (preg_match('/_by$/', $leaf) === 1) { return true; }   /* any "..._by" (created_by, uploaded_by, added_by ...) names a person */
    return preg_match('/(^|_)(username|email|login|actor|owner|collaborator|editor|created_by|display_name|name_used|user_id|member_id)(_|$)/', $leaf) === 1;
}

/** Is the key covered: its top-level name is on the removal list, or its whole path is on the nested list? */
function keyCovered(string $path, array $topKeys, array $paths): bool
{
    if (str_contains($path, '.')) {
        return in_array($path, $paths, true);
    }
    return in_array($path, $topKeys, true) || in_array($path, ACTIVITY_LOG_RETENTION_USER_LINE_KEYS, true);
}

/* Person-like keys that are NOT removed, each with the reason that is true today. */
$allow = [
    'email_ok'         => 'a yes/no: whether an email was sent',
    'email_provider'   => 'the name of the mail service (a company), not a person',
    'email_restored'   => 'a yes/no: whether an old email address was put back',
    'has_email'        => 'a yes/no: whether the account has an email',
    'ranBy'            => 'the word "web" or "command line" (how a database script was started), not a person',
    'editor_v2_default' => 'a site setting that picks which editor opens; the word "editor" is part of the setting name',
];

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
foreach ($it as $fi) {
    $pp = $fi->getPathname();
    if ($fi->isFile() && preg_match('/\.php$/', $pp) && !str_contains($pp, '/lib/') && !str_contains($pp, '/vendor/')) { $files[] = $pp; }
}
sort($files);

$srcs = [];
$namedWrappers = [];   /* function name => position of its details parameter, whole tree */
$closureWrappers = []; /* file => [ '$closure' => position ] (a closure is only callable in its own file) */
foreach ($files as $f) {
    $src = (string)file_get_contents($f);
    $srcs[$f] = $src;
    foreach (wrapperDefsInSource($src) as $nm => $pos) {
        if ($nm[0] === '$') { $closureWrappers[$f][$nm] = $pos; } else { $namedWrappers[$nm] = $pos; }
    }
}
$found = [];   /* path => list of files */
foreach ($files as $f) {
    $src = $srcs[$f];
    $mine = array_merge($namedWrappers, $closureWrappers[$f] ?? []);
    $keys = array_merge(
        str_contains($src, 'logActivity') || str_contains($src, 'INTO tblActivityLog') ? array_merge(detailKeysInSource($src), rawInsertKeysInSource($src)) : [],
        $mine !== [] && preg_match('/\b(' . implode('|', array_map(static fn(string $w): string => preg_quote(ltrim($w, '$'), '/'), array_keys($mine))) . ')\b/', $src) === 1 ? wrapperCallKeysInSource($src, $mine) : []
    );
    foreach ($keys as $k) {
        $found[$k][] = substr($f, strlen($repo) + 1);
    }
}

echo "The scan\n";
chk('the scan found a realistic number of Details keys (tree-derived, not a typed list)', count($found) > 150, (string)count($found));
$wrapNames = array_merge(array_keys($namedWrappers), array_merge(...array_map('array_keys', array_values($closureWrappers) ?: [[]])));
foreach (['resetHelpLog', '$logTag', '$logLanguage', '$logMusician', '$logDupe', '$logKey', '$logWebhook'] as $mustWrap) {
    chk("the scan finds the logging wrapper {$mustWrap} from the tree", in_array($mustWrap, $wrapNames, true));
}
chk('keys written only through a wrapper are seen (resetHelpLog passes actor_id and target_id)', isset($found['actor_id']) && isset($found['target_id']) && in_array('appWeb/public_html/includes/password_reset_admin.php', $found['target_id'], true));
chk('the raw upload line key uploaded_by is seen', isset($found['uploaded_by']));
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
chk('a wrapper is found from a sample, with the position of its details parameter, and its call keys are read', (function (): bool {
    $src = "<?php function wl(string \$a, array \$d, int \$u) { logActivity('x.' . \$a, 'y', '1', \$d); } \$lg = static function (string \$a, array \$details): void { logActivity(\$a, 'z', '', \$details); };"
         . " wl('go', ['added_by' => 1], 2); \$lg('go', ['owner_name' => 'a']);";
    $w = wrapperDefsInSource($src);
    return $w === ['wl' => 1, '$lg' => 1] && wrapperCallKeysInSource($src, $w) === ['added_by', 'owner_name'];
})());
chk('"_by" keys are person-like, and a made-up one is caught when it is not on the list', keyLooksPersonal('added_by') && keyLooksPersonal('inner.uploaded_by') && !keyCovered('added_by', $top, $paths));
$mutUp = array_values(array_diff($top, ['uploaded_by']));
chk("taking 'uploaded_by' off the removal list makes the check fail", keyLooksPersonal('uploaded_by') && !keyCovered('uploaded_by', $mutUp, $paths));
$mutUser = [];
chk("target_id is covered only because the user-line list names it", keyCovered('target_id', $top, $paths) && !in_array('target_id', $top, true) && in_array('target_id', ACTIVITY_LOG_RETENTION_USER_LINE_KEYS, true));
chk('a made-up person-like key is caught by the scanner on a sample', (function (): bool {
    $keys = detailKeysInSource("<?php logActivity('x', 'y', '1', ['owner_name' => 'a', 'inner' => ['added_by' => 1]]);");
    return $keys === ['owner_name', 'inner', 'inner.added_by'];
})());

echo "\n" . ($fail === 0 ? 'ALL PASSED' : "{$fail} FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
