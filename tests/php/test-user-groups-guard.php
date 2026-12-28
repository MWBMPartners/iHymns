<?php

declare(strict_types=1);

/**
 * iHymns - user groups: ONE core, and the exception can only be handed out by a global admin (#2419 phase 2a, D-131)
 * ============================================================================
 *
 * ELI5: the group rules live in ONE file (includes/user_groups.php). This check reads the whole source tree and
 * fails if somebody (a) reads or writes the membership table from anywhere else, (b) writes a person's old single
 * group directly, (c) calls "add a member" or "set abilities" from the page or the API WITHOUT first asking the
 * who-may-do-this question, or (d) lets the migration and schema.sql drift apart or seeds somebody into a group.
 *
 * Every list below is DERIVED from the tree (rule #34), and every check is run against a deliberately broken copy
 * of the source at the bottom, to prove it can fail (the self-tests). Pure source reading: no database needed.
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

/** Every .php and .js file under the web root, relative path => source. */
function treeSources(string $web): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) { continue; }
        $path = str_replace('\\', '/', $f->getPathname());
        if (!preg_match('/\.(php|js)$/', $path) || str_contains($path, '/vendor/') || str_contains($path, '/lib/')) { continue; }
        $out[substr($path, strlen($web) + 1)] = (string)file_get_contents($path);
    }
    return $out;
}

/** Files allowed to name the membership table, each with its reason. */
const TABLE_OWNERS = [
    'includes/user_groups.php'                  => 'THE core: the only reader and writer',
    'manage/includes/migration-registry.php'    => 'the Database-setup card probe reads the live table to decide pending / applied',
    'includes/account_export.php'               => 'names the AddedBy column (lower-case) in the person-data download review list',
];
/** Files allowed to write tblUsers.GroupId directly, each with its reason. */
const GROUPID_WRITERS = [
    'includes/user_groups.php'       => 'the core keeps the old column as a mirror of the first group',
    'includes/account_lifecycle.php' => 'the account eraser blanks the old column when it anonymises a person (memberships are removed by the foreign key)',
];

/**
 * Run every source check on a set of sources and return the list of problems (empty = clean).
 *
 * @param array<string,string> $src relative path => source
 * @return list<string>
 */
function groupProblems(array $src): array
{
    $problems = [];

    /* (a) ONE reader/writer of the membership table. */
    foreach ($src as $path => $code) {
        if (stripos($code, 'tblUserGroupMemberships') !== false && !isset(TABLE_OWNERS[$path])) {
            $problems[] = "{$path} names tblUserGroupMemberships but is not the core or an allowed reader";
        }
    }

    /* (b) nobody else writes the old single column. */
    foreach ($src as $path => $code) {
        if (preg_match('/UPDATE\s+`?tblUsers`?\s+SET\b[^;]*?`?\bGroupId`?\s*=/is', $code) && !isset(GROUPID_WRITERS[$path])) {
            $problems[] = "{$path} writes tblUsers.GroupId directly (use userGroupAddMember / userGroupRemoveMember)";
        }
        if (preg_match('/INSERT\s+INTO\s+`?tblUsers`?[^;]*?\bGroupId\b/is', $code) && !isset(GROUPID_WRITERS[$path]) && !str_contains($path, 'install')) {
            $problems[] = "{$path} inserts a tblUsers row with a GroupId";
        }
    }

    /* (c) each caller asks WHO MAY before it changes anything. Derived: every call outside the core. */
    $pairs = [
        'userGroupAddMember('        => 'userGroupMembershipChangeAllowed(',
        'userGroupSetCapabilities(' => 'userGroupCapsChangeAllowed(',
    ];
    $callers = ['userGroupAddMember(' => [], 'userGroupSetCapabilities(' => []];
    foreach ($src as $path => $code) {
        if ($path === 'includes/user_groups.php' || !str_ends_with($path, '.php')) { continue; }
        foreach ($pairs as $write => $check) {
            $off = 0;
            while (($pos = strpos($code, $write, $off)) !== false) {
                $off = $pos + strlen($write);
                $callers[$write][] = $path;
                /* Skip a mention inside a comment line. */
                $lineStart = strrpos(substr($code, 0, $pos), "\n");
                $line = substr($code, $lineStart === false ? 0 : $lineStart + 1, $pos - ($lineStart === false ? 0 : $lineStart + 1));
                if (preg_match('/^\s*(\/\/|\*|#|\/\*)/', $line)) { continue; }
                $window = substr($code, max(0, $pos - 4000), min($pos, 4000));
                if (!str_contains($window, $check)) {
                    $problems[] = "{$path} calls {$write} with no {$check} before it";
                }
            }
        }
    }
    foreach ($pairs as $write => $check) {
        /* The rule must be in force on BOTH surfaces (page and API twin), or this check would pass vacuously. */
        $files = array_unique($callers[$write]);
        if (!in_array('manage/groups.php', $files, true)) { $problems[] = "the page manage/groups.php no longer calls {$write}"; }
        if (!in_array('api.php', $files, true))           { $problems[] = "api.php no longer calls {$write}"; }
    }

    /* The screenshot permission stays global-admin only on BOTH maps. */
    if (!preg_match("/'manage_capture_exceptions'\s*=>\s*\['global_admin'\]/", $src['includes/entitlements.php'] ?? '')) {
        $problems[] = 'includes/entitlements.php: manage_capture_exceptions is not exactly [global_admin]';
    }
    if (!preg_match('/manage_capture_exceptions:\s*\[\'global_admin\'\]/', $src['js/modules/entitlements.js'] ?? '')) {
        $problems[] = 'js/modules/entitlements.js: manage_capture_exceptions is not exactly [global_admin]';
    }

    /* Removal needs no extra permission, so it must NOT demand the exception right (it only takes an ability away). */
    return $problems;
}

echo "1. the real tree\n";
$src = treeSources($web);
$problems = groupProblems($src);
ck('no source problems in the tree', $problems === [], implode('; ', $problems));
$ownersFound = 0;
foreach (TABLE_OWNERS as $p => $why) { if (isset($src[$p]) && stripos($src[$p], 'tblUserGroupMemberships') !== false) { $ownersFound++; } }
ck('every allowed table owner really names the table (no stale allowance)', $ownersFound === count(TABLE_OWNERS), "found {$ownersFound} of " . count(TABLE_OWNERS));
$groupWritersFound = 0;
foreach (GROUPID_WRITERS as $p => $why) { if (isset($src[$p]) && preg_match('/\bGroupId`?\s*=/', $src[$p])) { $groupWritersFound++; } }
ck('every allowed GroupId writer really writes it (no stale allowance)', $groupWritersFound === count(GROUPID_WRITERS));

echo "2. the migration, schema.sql and the seeds agree\n";
$mig = (string)file_get_contents($repo . '/appWeb/.sql/migrate-user-groups-multi.php');
$sch = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
preg_match_all("/ADD COLUMN `(\w+)`[^\"]*?COMMENT '((?:[^']|'')*)'/", $mig, $m, PREG_SET_ORDER);
ck('the migration adds the three columns', count($m) === 3);
foreach ($m as [, $col, $comment]) {
    ck("schema.sql carries tblUserGroups.{$col} with the byte-identical comment", str_contains($sch, "`{$col}`") && str_contains($sch, "COMMENT '{$comment}'"));
}
ck('the migration declares a doctag for every column and the table', substr_count($mig, '@migration-adds') === 4);
preg_match("/<<<'SQL'\n(CREATE TABLE tblUserGroupMemberships.*?)\nSQL\);/s", $mig, $t);
$norm = static fn(string $x): string => preg_replace('/\s+/', ' ', trim(str_replace('IF NOT EXISTS ', '', $x)));
ck('the table in schema.sql equals the migration table (whitespace aside)', isset($t[1]) && str_contains($norm($sch), $norm($t[1])));
ck('nobody is seeded into a group by schema.sql', stripos($sch, 'INSERT IGNORE INTO tblUserGroupMemberships') === false && !preg_match('/INSERT\s+(IGNORE\s+)?INTO\s+tblUserGroupMemberships\s*\([^)]*\)\s*VALUES/i', $sch));
ck('the migration only COPIES existing single groups, never a literal person', preg_match_all('/INSERT\s+(IGNORE\s+)?INTO\s+`?tblUserGroupMemberships`?/i', $mig) === 1 && preg_match('/INSERT IGNORE INTO `tblUserGroupMemberships`[^;]*SELECT u\.`Id`, u\.`GroupId`[^;]*FROM `tblUsers` u WHERE u\.`GroupId` IS NOT NULL/s', $mig) === 1);
ck('the migration copies only once (behind the seed marker) and skips a protected group (review S1)', preg_match('/if \(\$seeded\) \{\s*_migUGM_out\(\'  \[SKIP\] Old single groups/', $mig) === 1 && str_contains($mig, 'GROUP_CAPS_MIG_PROTECTED'));
preg_match_all("/'(\\w+)'\\s*=>\\s*\\[\\s*'label'[^\\]]*?'protected'\\s*=>\\s*true/s", (string)file_get_contents($repo . '/appWeb/public_html/includes/user_groups.php'), $pm);
preg_match("/define\\('GROUP_CAPS_MIG_PROTECTED', \\[([^\\]]*)\\]\\)/", $mig, $pmig);
ck('the migration list of protected abilities equals GROUP_CAPS (kept in step by this check)', isset($pmig[1]) && preg_replace("/[\\s']/", '', $pmig[1]) === implode(',', $pm[1]), (string)($pmig[1] ?? ''));
ck('the three starting groups are seeded in schema.sql with their fixed keys', substr_count($sch, "'mwbm-team'") >= 1 && substr_count($sch, "'developers'") >= 1 && substr_count($sch, "'mwbm-insiders'") >= 1);
ck('the group ability and the site list are VARCHAR/JSON, never an ENUM (rule #20)', !preg_match('/`(GroupKey|Capabilities|CapSites)`\s+ENUM/i', $sch));

echo "3. self-tests: each check can fail (rule #34)\n";
$mut = $src;
$mut['manage/stray.php'] = '<?php $db->query("SELECT * FROM tblUserGroupMemberships");';
ck('MUT-1 a stray reader of the membership table is caught', in_array(true, array_map(static fn($p) => str_contains($p, 'manage/stray.php names'), groupProblems($mut)), true));
$mut = $src;
$mut['manage/stray.php'] = '<?php $db->query("UPDATE tblUsers SET GroupId = 4 WHERE Id = 1");';
ck('MUT-2 a stray direct write of the old group column is caught', in_array(true, array_map(static fn($p) => str_contains($p, 'manage/stray.php writes'), groupProblems($mut)), true));
$mut = $src;
$mut['api.php'] = str_replace('userGroupMembershipChangeAllowed(', 'userGroupMembershipChangeAllowedX(', $mut['api.php']);
ck('MUT-3 the API adding a member WITHOUT the who-may check is caught', (bool)array_filter(groupProblems($mut), static fn($p) => str_contains($p, 'api.php calls userGroupAddMember(')));
$mut = $src;
$mut['manage/groups.php'] = str_replace('userGroupMembershipChangeAllowed(', 'userGroupMembershipChangeAllowedX(', $mut['manage/groups.php']);
ck('MUT-4 the page adding a member WITHOUT the who-may check is caught', (bool)array_filter(groupProblems($mut), static fn($p) => str_contains($p, 'manage/groups.php calls userGroupAddMember(')));
$mut = $src;
$mut['manage/groups.php'] = str_replace('userGroupCapsChangeAllowed(', 'userGroupCapsChangeAllowedX(', $mut['manage/groups.php']);
ck('MUT-5 the page setting abilities WITHOUT the check is caught', (bool)array_filter(groupProblems($mut), static fn($p) => str_contains($p, 'userGroupCapsChangeAllowed(')));
$mut = $src;
$mut['includes/entitlements.php'] = str_replace("'manage_capture_exceptions' => ['global_admin']", "'manage_capture_exceptions' => ['admin', 'global_admin']", $mut['includes/entitlements.php']);
ck('MUT-6 widening the permission to ordinary admins is caught', (bool)array_filter(groupProblems($mut), static fn($p) => str_contains($p, 'manage_capture_exceptions')));
$mut = $src;
$mut['api.php'] = str_replace('userGroupAddMember(', 'userGroupAddMemberX(', $mut['api.php']);
ck('MUT-7 the API dropping the rule entirely (no longer calls the core) is caught, not passed vacuously', (bool)array_filter(groupProblems($mut), static fn($p) => str_contains($p, 'api.php no longer calls')));

echo "4. real requests: an ordinary admin is refused by api.php and manage/groups.php, and each Access tab needs its own permission\n";
if ((getenv('IHYMNS_TEST_DSN') ?: '') === '' || !function_exists('proc_open')) {
    echo "  SKIP  NOT RUN: needs IHYMNS_TEST_DSN (a test database) to start the real site; the source checks above still ran.\n";
} else {
    $p = proc_open([PHP_BINARY, __DIR__ . '/test-user-groups-requests.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = is_resource($p) ? (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]) : '';
    $code = is_resource($p) ? proc_close($p) : 1;
    ck('the real-request test passes (test-user-groups-requests.php)', $code === 0 && !str_contains($out, 'FAIL') && str_contains($out, ' passed, 0 failed'), trim(substr($out, -400)));
}

echo "\n" . ($fail === 0 ? 'All user-group guard assertions passed.' : "{$fail} FAILED.") . "\n";
exit($fail === 0 ? 0 : 1);
