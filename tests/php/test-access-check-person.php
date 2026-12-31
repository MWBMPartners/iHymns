<?php

declare(strict_types=1);

/**
 * iHymns - "Check a person" (#2419 phase 1): what would this person see, and why?
 * ============================================================================
 *
 * ELI5: the Check a Person page and its API twin only READ, ask the same code real readers go
 * through, and never show a song's words. This file proves that two ways.
 *
 * Part 1 (no database; always runs) - the wiring, derived from the tree, never from a typed list (rule #34):
 *   - every action in TIER_ACTION_CAP_MAP has plain wording, so a new ability can never print as nothing;
 *   - the page, its menu entry and the API action all use the SAME entitlement;
 *   - the report builder asks the real deciders and holds no tier matrix or rule of its own;
 *   - nothing in the page, the builder or the API case can read or print lyric text or write to the database.
 *
 * Part 2 (needs IHYMNS_TEST_DSN; otherwise prints SKIP = NOT RUN) - real rows in a real database copy:
 *   levels, church-raised levels, licences, the public-domain rule per site, one song, never lyrics.
 *
 * Each check was broken on purpose once and watched going red (see the commit that added this file).
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-access-check-person.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

/** Remove comments so a word in a doc-block cannot satisfy or break a check. */
function stripPhpComments(string $src): string
{
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) {
            if (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) { $out .= str_repeat("\n", substr_count($t[1], "\n")); continue; }
            $out .= $t[1];
        } else {
            $out .= $t;
        }
    }
    return $out;
}

$builderPath = $web . '/includes/access_check_person.php';
$pagePath    = $web . '/manage/access-check.php';
$builder = stripPhpComments((string)file_get_contents($builderPath));
$page    = stripPhpComments((string)file_get_contents($pagePath));
$apiSrc  = (string)file_get_contents($web . '/api.php');
$links   = (string)file_get_contents($web . '/manage/includes/admin-links.php');

echo "Part 1: wiring\n";

/* every gateable action has plain wording (derived from the real map) */
preg_match('/const TIER_ACTION_CAP_MAP = \[(.*?)\];/s', (string)file_get_contents($web . '/includes/ccli_validator.php'), $m);
preg_match_all("/'([a-z_]+)'\s*=>/", $m[1] ?? '', $actions);
chk('the ability map was found in the tree', count($actions[1]) >= 6, (string)count($actions[1]));
preg_match('/const ACCESS_CHECK_ACTION_LABELS = \[(.*?)\];/s', $builder, $lm);
foreach ($actions[1] as $a) {
    chk("ability '$a' has plain wording", str_contains($lm[1] ?? '', "'$a'"));
}

/* one entitlement for page, menu and API */
/* The page is now a tab of /manage/access (#2419): the entitlement is the one the Access tab registry
   advertises for this page, the menu has the single Access entry, and the page checks it itself. */
$areaSrc = (string)file_get_contents($web . '/manage/includes/access-area.php');
preg_match("/'page'\s*=>\s*'access-check',\s*'entitlement'\s*=>\s*'([a-z_]+)'/", $areaSrc, $nav);
$navEnt = $nav[1] ?? '';
chk('the menu lists the page (through the one Access entry)', $navEnt !== '' && str_contains($links, "['access',"));
chk('the page checks the entitlement its Access tab advertises', $navEnt !== '' && substr_count($page, "userHasEntitlement('$navEnt'") === 1 && str_contains($page, "adminDenyEntitlement('$navEnt')"));
$i = strpos($apiSrc, "case 'admin_access_check'");
$apiCase = $i === false ? '' : substr($apiSrc, $i, 1800);
chk('the API action exists', $apiCase !== '');
chk('the API action checks the same entitlement', $navEnt !== '' && str_contains($apiCase, "userHasEntitlement('$navEnt'"));
chk('the API action is GET only', str_contains($apiCase, "!== 'GET'"));
chk('the same entitlement as the Users page (plan 3.7)', $navEnt === 'view_users');

/* delegates to the real deciders; has none of its own */
foreach (['accessViewerContext(', 'pdScopeDecide(', 'checkContentAccess(', 'licenceCovers(', 'pdScopeTierAllowsCopyrighted(', 'pdScopeUserLicenceCoversLyrics('] as $call) {
    chk("the builder asks $call", str_contains($builder, $call));
}
chk('the builder holds no tier matrix of its own', !preg_match("/'(public|free|ccli|premium|pro)'\s*=>\s*\[/", $builder));
chk('the builder does not call checkTierAccess itself (the viewer struct does)', !str_contains($builder, 'checkTierAccess('));
chk('the page and the API both use the one builder', str_contains($page, 'accessCheckPersonReport(') && str_contains($apiCase, 'accessCheckPersonReport('));

/* read only, never lyrics */
foreach (['page' => $page, 'builder' => $builder, 'API case' => $apiCase] as $label => $src) {
    chk("$label never writes to the database", !preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP)\b\s+(INTO|`|tbl|TABLE)/i', $src) && !str_contains($src, 'setAppSetting('));
    chk("$label never touches lyric text", !preg_match('/LinesJson|tblLyricLines|lyric_lines_read|lyricLines|getSongById|SongData|`Text`/', $src));
}
chk('the page is a plain GET form (works without JavaScript)', str_contains($page, 'method="get"') && !str_contains($page, 'method="post"'));
chk('the page uses the shared menu and footer', str_contains($page, 'admin-nav.php') && str_contains($page, 'admin-footer.php') && str_contains($page, 'head-libs.php'));
chk('the page escapes its output', substr_count($page, '$h(') > 10);

echo "\nPart 2: real rows\n";
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - the real-rows checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    echo $fail === 0 ? "\nOK (part 1 only)\n" : "\n$fail FAILED\n";
    exit($fail === 0 ? 0 : 1);
}
$hh = '127.0.0.1'; $pt = 3306; $us = 'root'; $pw = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $val] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $hh = $val; } if ($k === 'port') { $pt = (int)$val; } if ($k === 'user') { $us = $val; } if ($k === 'pass') { $pw = $val; }
}
mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($hh, $us, $pw, '', $pt);
if ($db->connect_errno) {
    echo "  SKIP  cannot connect - the real-rows checks did NOT run.\n";
    echo $fail === 0 ? "\nOK (part 1 only)\n" : "\n$fail FAILED\n";
    exit($fail === 0 ? 0 : 1);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2419_access_check';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

$GLOBALS['_mysqliConnection'] = $db;
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/access_check_person.php';
$GLOBALS['_mysqliConnection'] = $db;

function setSetting(\mysqli $db, string $k, string $v): void
{
    $db->query("DELETE FROM tblAppSettings WHERE SettingKey = '$k'");
    $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('$k', '$v')");
    $c = &appSettingMemory();
    $c = [];
    if (function_exists('pdScopeReset')) { pdScopeReset(); }
}
function mkUser(\mysqli $db, int $id, string $tier): void
{
    $db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, PasswordHash, Role, IsActive, AccessTier)
                VALUES ($id, 'person$id', 'Person $id', 'p$id@example.test', 'h', 'user', 1, '$tier')");
}
function sentences(array $r): string
{
    return json_encode($r, JSON_UNESCAPED_UNICODE);
}

mkUser($db, 1, 'free');
mkUser($db, 2, 'public');
mkUser($db, 3, 'premium');
mkUser($db, 4, 'public');   /* the church member: made before anyone asks about them, because licences are remembered per person for the request */
setSetting($db, 'content_gating_channels', 'none');
setSetting($db, 'pd_scope_channels', 'none');

$r1 = accessCheckPersonReport($db, 1);
chk('a person is found with their level', $r1 !== null && $r1['level']['effective'] === 'free' && $r1['level']['ownLabel'] === 'Free');
chk('an unknown person gives null', accessCheckPersonReport($db, 999) === null);
chk('with locking off the report says levels are not enforced', $r1 !== null && $r1['contentLocking']['on'] === false && str_contains($r1['contentLocking']['sentence'], 'OFF'));
$byAction = [];
foreach ($r1['abilities'] as $a) { $byAction[$a['action']] = $a['allowed']; }
chk('the Free level (built-in values) can read lyrics and cannot play audio', ($byAction['view_lyrics'] ?? null) === true && ($byAction['play_audio'] ?? null) === false);
chk('the public-domain rule is reported off on every site when nothing is ticked', count($r1['publicDomain']) === 3 && !array_filter($r1['publicDomain'], static fn($s) => $s['ruleOn']));

setSetting($db, 'content_gating_channels', 'alpha,beta,production');
$on = accessCheckPersonReport($db, 1);
chk('with locking on the report says so', $on['contentLocking']['on'] === true && str_contains($on['contentLocking']['sentence'], 'ON'));
chk('and does not call every ability a level ability, since a person\'s own licence opens words (#2448)',
    !str_contains($on['contentLocking']['sentence'], 'membership-level abilities') && str_contains($on['contentLocking']['sentence'], 'licence of their own'));

/* public-domain rule: ticked on alpha only; Free allows copyrighted (built-in), so licensed there; Public does not */
setSetting($db, 'pd_scope_channels', 'alpha');
$free = accessCheckPersonReport($db, 1);
$pub  = accessCheckPersonReport($db, 2);
$stateOf = static fn(array $r, string $site): string => array_values(array_filter($r['publicDomain'], static fn($s) => $s['site'] === $site))[0]['state'];
chk('on a ticked site a visitor-level person is restricted', $stateOf($pub, 'alpha') === 'restricted');
chk('...and on an unticked site the rule is off', $stateOf($pub, 'production') === 'off' && $stateOf($pub, 'beta') === 'off');
chk('a level that allows copyrighted lyrics is not restricted on the ticked site', $stateOf($free, 'alpha') === 'licensed');
$db->query("UPDATE tblAccessTiers SET CanViewCopyrighted = 0 WHERE Name = 'free'");
$free2 = accessCheckPersonReport($db, 1);
chk('the live level setting drives it (Free changed to no copyrighted lyrics)', $stateOf($free2, 'alpha') === 'restricted');
chk('the sentence names the reason in plain words', str_contains(sentences($free2), 'no licence they hold covers lyrics'));
$db->query("UPDATE tblAccessTiers SET CanViewCopyrighted = 1 WHERE Name = 'free'");

/* a church licence raises the level */
$db->query("INSERT INTO tblOrganisations (Id, Name, Slug) VALUES (1, 'Test Church', 'test-church')");
$db->query("INSERT INTO tblOrganisationMembers (UserId, OrgId, Role) VALUES (4, 1, 'member')");
$db->query("INSERT INTO tblOrganisationLicences (OrganisationId, LicenceType, LicenceNumber, IsActive) VALUES (1, 'ccli', '1234567', 1)");
pdScopeReset();
$church = accessCheckPersonReport($db, 4);
chk('church membership is listed', $church['churches'] === ['Test Church']);
chk('a church licence that brings a higher level is reported as raising it', $church['level']['effective'] === 'ccli' && $church['level']['raisedByChurch'] === true);
chk('...and the licence is listed', in_array('ccli', array_column($church['licences']['items'], 'key'), true));

/* one song: title and verdicts only, never words */
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name) VALUES ('CP', 'Test Book')");
$db->query("INSERT INTO tblSongs (SongId, SongbookAbbr, Number, Title, LyricsPublicDomain, LyricsPdConfirmedAt, MusicPublicDomain, MusicPdConfirmedAt)
            VALUES ('CP-1', 'CP', 1, 'Test Title', 1, UTC_TIMESTAMP(), 0, NULL)");
setSetting($db, 'pd_scope_channels', 'alpha');
$song = accessCheckPersonReport($db, 2, 'CP-1');
chk('the song section names the title', ($song['song']['found'] ?? false) === true && $song['song']['title'] === 'Test Title');
chk('words-only confirmed song: restricted person sees words without music on the ticked site', $stateOf($song, 'alpha') === 'licensed' || str_contains(sentences($song['song']), 'words but not the music'));
$none = accessCheckPersonReport($db, 2, 'NOPE-9');
chk('an unknown song is reported plainly', $none['song']['found'] === false);
chk('the report contains no lyric field names', !preg_match('/lyric(Text|Lines)|"lines"|"text"/i', sentences($song)));

$db->query("DROP DATABASE `{$name}`");
echo $fail === 0 ? "\nOK\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
