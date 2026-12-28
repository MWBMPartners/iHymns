<?php

declare(strict_types=1);

/**
 * iHymns - screenshot exceptions: one writer, and only a global admin can change them (#2418, D-136, plan section 9)
 * ============================================================================
 *
 * ELI5: a direct screenshot exception is a permission, so who can hand it out matters. This check reads the whole
 * source tree and fails if somebody (a) writes the exceptions table from anywhere except the one core,
 * (b) calls "save an exception" / "end an exception" / "pause protection" from a page or an API action that does not
 * first ask for `manage_capture_exceptions` (global admins), or (c) lets the migration and schema.sql drift apart.
 *
 * Every list is DERIVED from the tree (rule #34). The "self-tests" at the bottom run each check against a deliberately
 * broken copy of the source to prove it can fail. Pure source reading: no database needed.
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$fail = 0;
function ck(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

/** Every .php file under appWeb, relative path => source (the vendored libraries are not ours). */
function allPhp(string $repo): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $p = $f->getPathname();
        if (!$f->isFile() || !preg_match('/\.php$/', $p) || str_contains($p, '/lib/') || str_contains($p, '/private_html/')) { continue; }
        $out[substr($p, strlen($repo) + 1)] = (string)file_get_contents($p);
    }
    return $out;
}

/** Which files write tblCaptureExceptions (INSERT / UPDATE / DELETE / REPLACE / DROP / ALTER)? Comments are not code. */
function tableWriters(array $files): array
{
    $w = [];
    foreach ($files as $path => $src) {
        $code = preg_replace('~/\*.*?\*/|^\s*//.*$|^\s*\*.*$~ms', '', $src);
        if (preg_match('/\b(INSERT\s+(?:IGNORE\s+)?INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+`?tblCaptureExceptions\b/i', (string)$code) === 1) { $w[] = $path; }
    }
    sort($w);
    return $w;
}

/** Split an api.php-style source into top-level case blocks: name => body. */
function caseBlocks(string $src): array
{
    preg_match_all('/^        case \'([a-z_0-9]+)\':(.*?)(?=^        case \'|\z)/ms', $src, $m, PREG_SET_ORDER);
    $o = [];
    foreach ($m as $c) { $o[$c[1]] = ($o[$c[1]] ?? '') . $c[2]; }
    return $o;
}

/** Source with block comments, line comments and `*` doc lines removed, so only real code is compared. */
function codeOnly(string $src): string
{
    $src = (string)preg_replace('~/\*.*?\*/~s', '', $src);
    return (string)preg_replace('~(?<![:\'"])//[^\n]*~', '', $src);
}

const CALLS = '/\bcaptureException(?:Set|Remove)\(/';
const GATE  = "/userHasEntitlement\\('manage_capture_exceptions'/";

$files = allPhp($repo);

echo "1. ONE writer\n";
$writers = tableWriters($files);
ck('only includes/capture_protection.php (and the test fixtures) write the exceptions table', $writers === ['appWeb/public_html/includes/capture_protection.php'], implode(', ', $writers));

echo "2. every caller asks for manage_capture_exceptions first\n";
$callers = [];
foreach ($files as $path => $src) {
    if ($path === 'appWeb/public_html/includes/capture_protection.php') { continue; }
    $code = preg_replace('~/\*.*?\*/~s', '', $src);
    if (preg_match(CALLS, (string)$code) === 1) { $callers[] = $path; }
}
sort($callers);
ck('the callers are found (the manage page and api.php)', $callers === ['appWeb/public_html/api.php', 'appWeb/public_html/manage/capture-exceptions.php'], implode(', ', $callers));

$apiCases = caseBlocks($files['appWeb/public_html/api.php']);
$apiCalling = [];
foreach ($apiCases as $name => $body) {
    $code = preg_replace('~/\*.*?\*/~s', '', $body);
    if (preg_match(CALLS, (string)$code) === 1) { $apiCalling[] = $name; }
}
sort($apiCalling);
ck('the API actions that call the writes are found', $apiCalling === ['admin_capture_exception_remove', 'admin_capture_exception_set'], implode(', ', $apiCalling));
foreach ($apiCalling as $name) {
    $body = codeOnly((string)$apiCases[$name]);
    $posGate = preg_match(GATE, $body, $gm, PREG_OFFSET_CAPTURE) ? $gm[0][1] : -1;
    $posCall = preg_match(CALLS, $body, $cm2, PREG_OFFSET_CAPTURE) ? $cm2[0][1] : -1;
    ck("api action {$name} asks for manage_capture_exceptions BEFORE it writes", $posGate >= 0 && $posCall > $posGate);
}
$page = codeOnly($files['appWeb/public_html/manage/capture-exceptions.php']);
$pgGate = preg_match(GATE, $page, $pm, PREG_OFFSET_CAPTURE) ? $pm[0][1] : -1;
$pgCall = preg_match(CALLS, $page, $pc, PREG_OFFSET_CAPTURE) ? $pc[0][1] : -1;
$pgPost = strpos($page, "REQUEST_METHOD'] === 'POST'");
$pgDeny = strpos($page, "adminDenyEntitlement('manage_capture_exceptions')");
/* ORDER, not "near the top": the check comes first, then it refuses (exits), and only after that is the form handled and any write called. */
ck('the manage page: the entitlement check, its refusal, the POST handling and the first write come in that order',
    $pgGate >= 0 && $pgDeny !== false && $pgPost !== false && $pgCall >= 0 && $pgGate < $pgDeny && $pgDeny < $pgPost && $pgPost < $pgCall,
    "gate=$pgGate deny=" . var_export($pgDeny, true) . " post=" . var_export($pgPost, true) . " call=$pgCall");
ck('the entitlement is global-admin only', preg_match("/'manage_capture_exceptions'\s*=>\s*\['global_admin'\]/", $files['appWeb/public_html/includes/entitlements.php']) === 1);
$listing = $apiCases['admin_capture_exceptions'] ?? '';
ck('even the READ action (the list) needs manage_capture_exceptions', preg_match(GATE, $listing) === 1);

echo "3. the pause is global-admin only and web-only\n";
$cfg = $files['appWeb/public_html/manage/configuration.php'];
preg_match("/elseif \\(\\\$action === 'save_capture_pause'\\) \\{(.*?)\\} elseif \\(\\\$action ===/s", $cfg, $pz);
ck('the save_capture_pause handler asks for manage_capture_exceptions', isset($pz[1]) && preg_match(GATE, $pz[1]) === 1);
$setKeyFiles = [];
$setKeyWriters = [];
foreach ($files as $path => $src) {
    if (str_contains($path, '/tests/')) { continue; }
    $code = codeOnly($src);
    if (preg_match('/CAPTURE_PAUSE_SETTING_KEY|capture_protection_paused_channels/', $code) !== 1) { continue; }
    $setKeyFiles[] = $path;
    /* a WRITE: the key and a settings-write call (the page's closure, the shared core or a raw statement) in one file */
    if (preg_match('/\$saveSetting\(|setAppSetting\(|saveAppSetting\(|updateAppSetting\(|INSERT\s+INTO\s+`?tblAppSettings|UPDATE\s+`?tblAppSettings/i', $code) === 1) { $setKeyWriters[] = $path; }
}
sort($setKeyFiles); sort($setKeyWriters);
ck('the files that name the pause setting are exactly the core and the configuration page',
    $setKeyFiles === ['appWeb/public_html/includes/capture_protection.php', 'appWeb/public_html/manage/configuration.php'], implode(', ', $setKeyFiles));
ck('only the configuration page writes the pause setting (never an API action, never the core)',
    $setKeyWriters === ['appWeb/public_html/manage/configuration.php'], implode(', ', $setKeyWriters));
/* the page's write comes AFTER its entitlement check inside the one handler (order, not presence) */
$cfgCode = codeOnly($cfg);
preg_match("/elseif \\(\\\$action === 'save_capture_pause'\\) \\{(.*?)\\} elseif \\(\\\$action ===/s", $cfgCode, $pz2);
$pzBody = $pz2[1] ?? '';
$pzGate = preg_match(GATE, $pzBody, $g2, PREG_OFFSET_CAPTURE) ? $g2[0][1] : -1;
$pzWrite = strpos($pzBody, '$saveSetting(');
ck('inside the pause handler the entitlement check comes before the write', $pzGate >= 0 && $pzWrite !== false && $pzGate < $pzWrite, "gate=$pzGate write=" . var_export($pzWrite, true));

echo "3b. the admin help explains the exceptions page and the pause\n";
$helpSrc = (string)file_get_contents($web . '/manage/help.php');
preg_match('/<section id="capture-exceptions".*?<\/section>/s', $helpSrc, $hs);
$hsText = $hs[0] ?? '';
ck('help.php has a "capture-exceptions" section in its table of contents and body', str_contains($helpSrc, "'id'    => 'capture-exceptions'") && $hsText !== '');
ck('...that explains the end date, ending one, the three-day limit and the pause', $hsText !== '' && str_contains($hsText, 'end date') && str_contains($hsText, 'three days') && stripos($hsText, 'pause') !== false && stripos($hsText, 'everyone who can take screenshots') !== false);

echo "4. migration and schema.sql agree\n";
$mig = (string)file_get_contents($repo . '/appWeb/.sql/migrate-capture-exceptions.php');
$sch = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
$norm = static fn(string $t): string => preg_replace('/\s+/', ' ', trim($t));
preg_match('/CREATE TABLE tblCaptureExceptions \((.*?)\) ENGINE/s', $mig, $mm);
preg_match('/CREATE TABLE IF NOT EXISTS tblCaptureExceptions \((.*?)\) ENGINE/s', $sch, $sm);
ck('the table definition is the same in the migration and in schema.sql', isset($mm[1], $sm[1]) && $norm($mm[1]) === $norm($sm[1]));
ck('the end date column is NOT NULL (an end date is required, D-136)', isset($sm[1]) && preg_match('/\bEndsAt\s+DATETIME\s+NOT NULL\b/', $sm[1]) === 1);
ck('the site is a VARCHAR, never an ENUM (rule #20)', isset($sm[1]) && preg_match('/\bSite\s+VARCHAR\(\d+\)/', $sm[1]) === 1 && stripos(preg_replace("/COMMENT '[^']*'/", '', $sm[1]), 'ENUM(') === false);
ck('the migration adds no rows (nobody is given an exception by it)', !preg_match('/INSERT\s+(IGNORE\s+)?INTO/i', preg_replace('/^\s*(\*|\/\/).*$/m', '', $mig)));

/* ---- self-tests: each check must FAIL on a deliberately broken copy ---- */
echo "5. self-tests (each check fails on a broken copy)\n";
$broken = $files;
$broken['appWeb/public_html/rogue.php'] = '<?php $db->query("INSERT INTO tblCaptureExceptions (UserId) VALUES (1)");';
ck('self-test: a second writer of the table is noticed', tableWriters($broken) !== ['appWeb/public_html/includes/capture_protection.php']);
$noGate = str_replace("userHasEntitlement('manage_capture_exceptions'", "userHasEntitlement('manage_user_groups'", $apiCases['admin_capture_exception_set'] ?? '');
ck('self-test: a set action without the entitlement is noticed', preg_match(GATE, $noGate) !== 1);
$driftMig = str_replace('EndsAt     DATETIME     NOT NULL', 'EndsAt     DATETIME     NULL', $mig);
preg_match('/CREATE TABLE tblCaptureExceptions \((.*?)\) ENGINE/s', $driftMig, $dm);
ck('self-test: a drifted migration is noticed', !isset($dm[1], $sm[1]) || $norm($dm[1]) !== $norm($sm[1]));

/* (the page-order check is proved on the REAL file by moving a write above the gate, and by removing the pause check: both go red) */
$rogueSet = $files; $rogueSet['appWeb/public_html/api.php'] .= "\n\$saveSetting(\$db, 'capture_protection_paused_channels', 'none');";
$rogueWriters = [];
foreach ($rogueSet as $path => $src) { $c = codeOnly($src); if (preg_match('/capture_protection_paused_channels/', $c) === 1 && preg_match('/\$saveSetting\(|setAppSetting\(/', $c) === 1) { $rogueWriters[] = $path; } }
ck('self-test: a second writer of the pause setting is noticed', in_array('appWeb/public_html/api.php', $rogueWriters, true));
echo ($fail === 0 ? "\nPASS: capture exception gates\n" : "\nFAIL: {$fail} check(s) failed\n");
exit($fail === 0 ? 0 : 1);
