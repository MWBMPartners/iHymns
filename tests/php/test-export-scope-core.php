<?php

declare(strict_types=1);

/**
 * test-export-scope-core.php - which songs may go into an export or printout (#2439)
 * ============================================================================
 *
 * ELI5: builds a real database from schema.sql, puts real people, levels, licences, rules and songs in it, and asks
 * the ONE core (includes/export_scope.php) what each person may export.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-export-scope-core.php
 *
 * Without IHYMNS_TEST_DSN the database checks print SKIP and do NOT run; the tree checks still run.
 *
 * Mutation-proven (rule #34): each change below was made once, seen to fail this test, and put back.
 *   M1 drop the admin role test            M2 level check ignores "needs a CCLI number"   M3 licence ignored
 *   M4 no-reason people not filtered       M5 viewing rule skipped                        M6 special rules skipped
 *   M7 a failed check keeps the songs      M8 unreadable facts ignored                    M9 lock setting not read strictly
 *   M10 return the viewing copy (blanked)  M11 attached files not followed                M12 'flagged' ignored
 *   M13 a level named in the core          M14 another file passes a public-domain basis
 *   M15 missing switch means off           M16 unreadable switch means off                M17 release flag ignored
 *   M18 any role may change a setting      M19 loosest organisation choice wins           M20 'selected' ignores permission
 *   M21 unreadable organisation choices use the site value            M22 switch off returns the whole song
 *   M23 words blanked on screen exported   M24 ... even for admins                        M25 ... even for partner keys
 *   M26 feature rules applied to a key     M27 the migration needs the brand-colour columns
 *   M28 a personal licence is not passed to the viewer   M29 any licence counts, not only lyric ones
 *   M30 the general verdict ignores a personal licence
 *   M31 church licences counted as the person's own     M32 a personal licence also opens audio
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
/** The file's code with every comment removed. */
function codeOnly(string $file): string
{
    $out = '';
    foreach (token_get_all((string)file_get_contents($file)) as $t) {
        if (is_array($t)) { if ($t[0] !== T_COMMENT && $t[0] !== T_DOC_COMMENT) { $out .= $t[1]; } } else { $out .= $t; }
    }
    return $out;
}

/* ===== 0. tree checks (no database) ===== */
echo "0. the core holds no rules of its own\n";
$core = codeOnly($web . '/includes/export_scope.php');
$schema = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
preg_match('/INSERT IGNORE INTO tblAccessTiers.*?;/s', $schema, $m);
preg_match_all("/\(\s*'([a-z_]+)',\s*'/", $m[0] ?? '', $mm);
$levels = $mm[1];
chk('the seeded level names were read from schema.sql', count($levels) >= 5, implode(',', $levels));
foreach ($levels as $level) {
    if ($level === 'public') { continue; }   /* 'public' means signed out */
    chk("export_scope.php does not name the level '{$level}'", !preg_match("/['\"]{$level}['\"]/", $core));
}
/* Only the export core may ask for the looser 'flagged' public-domain basis. */
$passers = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $rel = substr($f->getPathname(), strlen($web) + 1);
    $src = codeOnly($f->getPathname());
    $offset = 0;
    while (($p = strpos($src, 'pdScopeSongFactsMany(', $offset)) !== false) {
        $offset = $p + 1;
        if (substr($src, max(0, $p - 9), 9) === 'function ') { continue; }
        $depth = 0; $commas = 0;
        for ($i = $p + strlen('pdScopeSongFactsMany'); $i < strlen($src); $i++) {
            $c = $src[$i];
            if ($c === '(' || $c === '[') { $depth++; }
            elseif ($c === ')' || $c === ']') { if (--$depth === 0) { break; } }
            elseif ($c === ',' && $depth === 1) { $commas++; }
        }
        if ($commas >= 2) { $passers[$rel] = true; }
    }
}
chk('only includes/export_scope.php passes a public-domain basis', array_keys($passers) === ['includes/export_scope.php'], implode(', ', array_keys($passers)));

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - the real-rows checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit($fail === 0 ? 0 : 1);
}
$hh = '127.0.0.1'; $pt = 3306; $us = 'root'; $pw = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $val] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $hh = $val; } if ($k === 'port') { $pt = (int)$val; } if ($k === 'user') { $us = $val; } if ($k === 'pass') { $pw = $val; }
}
mysqli_report(MYSQLI_REPORT_OFF);
$probe = @new mysqli($hh, $us, $pw, '', $pt);
if ($probe->connect_errno) {
    echo "  SKIP  cannot connect - the real-rows checks did NOT run.\n";
    exit($fail === 0 ? 0 : 1);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/** A real connection that can be told to fail for any statement holding a word. */
final class FlakyDb extends \mysqli
{
    public ?string $breakOn = null;
    public function prepare(string $query): \mysqli_stmt|false
    {
        if ($this->breakOn !== null && str_contains($query, $this->breakOn)) { throw new \mysqli_sql_exception('broken on purpose'); }
        return parent::prepare($query);
    }
    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): \mysqli_result|bool
    {
        if ($this->breakOn !== null && str_contains($query, $this->breakOn)) { throw new \mysqli_sql_exception('broken on purpose'); }
        return parent::query($query, $result_mode);
    }
}
$db = new FlakyDb($hh, $us, $pw, '', $pt);
$name = 'ihymns_t2439_export';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(static function () use ($probe, $name): void { $probe->query("DROP DATABASE IF EXISTS `{$name}`"); });
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query($schema);
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

/* A made-up capability for the feature-rule checks (added first: the capability list is remembered per request). */
$db->query("INSERT INTO tblGatingCapabilities (CapKey, Label, DefaultValue) VALUES ('CanChkThing', 'x', 0)");
$_SERVER['HTTP_HOST'] = 'example.test';
/* The rule is not yet part of a release (includes/export_settings.php); the test turns it on. */
$GLOBALS['ihymnsExportRuleReleased'] = true;
/* Stand-ins for the partner-key check, which api.php normally loads. */
function apiKeyFromRequest(): ?string { return $GLOBALS['testKey'] ?? null; }
function apiKeyVerify(\mysqli $db, string $raw, string $scope): ?array { return $raw === 'ihk_good' && $scope === 'content:gated' ? ['Id' => 1] : null; }
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/export_scope.php';
$GLOBALS['_mysqliConnection'] = $db;   // after the requires: loading db_mysql.php resets the shared handle

/* ---- songs: A both confirmed, B words confirmed, C copyright, D marked but never confirmed ---- */
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name) VALUES ('T', 'Test book')");
$facts = ['T-1' => [1, 1, 1, 1], 'T-2' => [1, 1, 0, 0], 'T-3' => [0, 0, 0, 0], 'T-4' => [1, 0, 1, 0]];
$n = 0;
foreach ($facts as $id => [$lp, $lc, $mp, $mc]) {
    $lcSql = $lc ? 'UTC_TIMESTAMP()' : 'NULL';
    $mcSql = $mc ? 'UTC_TIMESTAMP()' : 'NULL';
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, LyricsPublicDomain, LyricsPdConfirmedAt, MusicPublicDomain, MusicPdConfirmedAt)
                VALUES ('{$id}', " . (++$n) . ", 'Song {$id}', 'T', {$lp}, {$lcSql}, {$mp}, {$mcSql})");
}
function song(string $id, array $facts): array
{
    return ['id' => $id, 'title' => "Song {$id}", 'lyricsPublicDomain' => (bool)$facts[$id][0], 'tuneName' => 'TUNE', 'hasAudio' => true, 'hasSheetMusic' => true,
            'media' => [['kind' => 'audio'], ['kind' => 'sheet-music']],
            'components' => [['type' => 'verse', 'lines' => ["words of {$id}"], 'chords' => [['G']]]]];
}
$all = array_map(static fn($id) => song($id, $facts), array_keys($facts));

/* ---- people ---- */
function mkUser(\mysqli $db, int $id, string $role, string $tier, string $ccli = ''): array
{
    $st = $db->prepare("INSERT INTO tblUsers (Id, Username, DisplayName, Email, PasswordHash, Role, AccessTier, CcliNumber, IsActive) VALUES (?, ?, ?, ?, 'h', ?, ?, ?, 1)");
    $u = "u{$id}"; $mail = "u{$id}@example.test";
    $st->bind_param('issssss', $id, $u, $u, $mail, $role, $tier, $ccli);
    $st->execute();
    return ['Id' => $id, 'Role' => $role];
}
$people = [
    'signed out'                                => [null, 'none'],
    'free account'                              => [mkUser($db, 1, 'user', 'free'), 'level'],
    'premium account'                           => [mkUser($db, 2, 'user', 'premium'), 'level'],
    'account level that may not, no licence'    => [mkUser($db, 3, 'user', 'public'), 'none'],
    'same level, own CCLI licence'              => [mkUser($db, 4, 'user', 'public', '1234567'), 'licence'],
    'same level, organisation licence'          => [mkUser($db, 5, 'user', 'public'), 'level'],   /* the church's licence raises the level */
    'ccli level with no number'                 => [mkUser($db, 6, 'user', 'ccli'), 'none'],
    'ccli level with a number'                  => [mkUser($db, 7, 'user', 'ccli', '7654321'), 'level'],
    'editor, level may not'                     => [mkUser($db, 8, 'editor', 'public'), 'none'],
    'admin, level may not'                      => [mkUser($db, 9, 'admin', 'public'), 'admin'],
    'global admin'                              => [mkUser($db, 10, 'global_admin', 'public'), 'admin'],
];
$db->query("INSERT INTO tblOrganisations (Id, Name, Slug, LicenceType, LicenceNumber) VALUES (1, 'Church', 'church', 'ccli', '2222222')");
$db->query("INSERT INTO tblOrganisationMembers (UserId, OrgId) VALUES (5, 1)");

/** Set the two site switches and forget everything remembered from before. */
function sites(\mysqli $db, bool $lock, bool $viewing): void
{
    $v = $lock ? 'production' : 'none';
    $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('content_gating_channels', '{$v}') ON DUPLICATE KEY UPDATE SettingValue = '{$v}'");
    $memo = &appSettingMemory(); $memo = [];
    pdScopeReset();
    if ($viewing) { $_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = 'public-domain'; } else { unset($_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE']); }
}
/** id => 'all' (whole song), 'words' (no chords, no tune, no files), 'blank' or a left-out reason. */
function outcome(array $r): array
{
    $o = [];
    foreach ($r['songs'] as $s) {
        $o[$s['id']] = empty($s['components'][0]['lines']) ? 'blank' : ($s['components'][0]['chords'] === null ? 'words' : 'all');
    }
    foreach ($r['leftOut']['songs'] as $l) { $o[$l['id']] = $l['reason']; }
    ksort($o);
    return $o;
}
$whole   = ['T-1' => 'all', 'T-2' => 'all', 'T-3' => 'all', 'T-4' => 'all'];
$pdOnly  = ['T-1' => 'all', 'T-2' => 'words', 'T-3' => 'not_licensed', 'T-4' => 'not_licensed'];
$pdView  = ['T-1' => 'all', 'T-2' => 'words', 'T-3' => 'not_available', 'T-4' => 'not_available'];

echo "1. who may export what, with content locking and the public-domain viewing rule each on and off\n";
$db->query("INSERT INTO tblContentRestrictions (EntityType, EntityId, RestrictionType, TargetType, TargetId, AppliesToAction) VALUES ('song', 'T-1', 'require_licence', 'licence_type', 'mrl', 'export')");
foreach ([false, true] as $lock) {
    foreach ([false, true] as $viewing) {
        foreach ($people as $who => [$user, $basis]) {
            sites($db, $lock, $viewing);
            $label = "{$who} (lock " . ($lock ? 'on' : 'off') . ', viewing rule ' . ($viewing ? 'on' : 'off') . ')';
            $v = exportViewer($user);
            chk("{$label}: reason is {$basis}", $v['basis'] === $basis, $v['basis']);
            /* What the viewing rule calls licensed (its own decision, not the export core's). */
            $restricted = $viewing && pdScopeViewerState($v['userId']) === 'restricted';
            $want = $basis === 'none' ? $pdOnly : $whole;
            if ($restricted) { $want = $pdView; }
            if ($lock && $basis !== 'admin') { $want['T-1'] = 'special_rule'; }
            $got = outcome(exportPartition($db, $all, $v));
            chk("{$label}: songs", $got === $want, json_encode($got));
        }
    }
}
sites($db, false, true);
chk('the viewing rule does restrict somebody in this list (the check above is not empty)', pdScopeViewerState(null) === 'restricted' && pdScopeViewerState(9) === 'restricted');

echo "2. words, chords and attached files\n";
sites($db, false, false);
$r = exportPartition($db, $all, exportViewer(null));
$b = $r['songs'][1];
chk('words only: words kept, chords, tune and files gone', $b['components'][0]['lines'] === ['words of T-2'] && $b['components'][0]['chords'] === null && $b['tuneName'] === '' && $b['media'] === [] && $b['hasAudio'] === false);
chk('a song that is not allowed is removed, not sent blank', count($r['songs']) === 2 && $r['leftOut']['count'] === 2);
sites($db, true, false);
$r = exportPartition($db, [song('T-3', $facts)], exportViewer($people['same level, own CCLI licence'][0]));
chk('locking on: a personal CCLI licence shows the words on screen, so they are exported (D-164)', ($r['songs'][0]['components'][0]['lines'] ?? null) === ['words of T-3'] && $r['leftOut']['count'] === 0, json_encode($r));
$no = ['allowed' => false, 'reason' => 'level', 'upgradeTo' => 'ccli'];
$mine = static fn(string $who): ?int => $people[$who][0]['Id'] ?? null;
chk('tier_check answers yes for words with the person\'s own licence (#2448)', function_exists('tierCheckWithOwnLicence')
    && tierCheckWithOwnLicence($no, 'view_copyrighted', $mine('same level, own CCLI licence'))['allowed'] === true);
chk('and leaves audio, and people without a licence, as the level says', function_exists('tierCheckWithOwnLicence')
    && tierCheckWithOwnLicence($no, 'play_audio', $mine('same level, own CCLI licence')) === $no
    && tierCheckWithOwnLicence($no, 'view_copyrighted', $mine('account level that may not, no licence')) === $no
    && tierCheckWithOwnLicence($no, 'view_copyrighted', null) === $no);
$r = exportPartition($db, [song('T-3', $facts)], exportViewer($people['free account'][0]));
chk('locking on: attached files and saving offline follow the viewing rules', $r['songs'][0]['media'] === [] && $r['songs'][0]['hasAudio'] === false && $r['songs'][0]['offlineAllowed'] === false
    && ($r['songs'][0]['components'][0]['lines'] ?? null) === ['words of T-3'], json_encode($r['songs'][0]));

/* What is blanked on screen is left out (never sent blank, never sent in full). */
/* A level nobody above has used yet: level settings are remembered for the length of a request. */
$db->query("UPDATE tblAccessTiers SET CanViewLyrics = 0 WHERE Name = 'pro'");
chk("the 'pro' level exists", $db->affected_rows === 1);
$blind = mkUser($db, 11, 'user', 'pro');
sites($db, true, false);
$r = exportPartition($db, [song('T-2', $facts), song('T-3', $facts)], exportViewer($blind));
chk('a level that may not view words: left out, not sent blank or whole', $r['songs'] === [] && array_column($r['leftOut']['songs'], 'reason') === ['special_rule', 'special_rule'], json_encode($r));
foreach (['admin, level may not', 'global admin'] as $a) {
    chk("... {$a}: still gets the whole song", outcome(exportPartition($db, [song('T-3', $facts)], exportViewer($people[$a][0]))) === ['T-3' => 'all']);
}
$GLOBALS['testKey'] = 'ihk_good';
chk('... and so does a partner key', outcome(exportPartition($db, [song('T-3', $facts)], exportViewer($blind))) === ['T-3' => 'all']);
unset($GLOBALS['testKey']);
sites($db, false, false);
chk('... with locking off the words are on screen, so they go in', outcome(exportPartition($db, [song('T-3', $facts)], exportViewer($blind))) === ['T-3' => 'all']);
sites($db, true, false);
$rights = song('T-2', $facts) + ['lyricsRightsLicenceKey' => 'mrl'];
chk("a song's own lyrics-rights check is followed", outcome(exportPartition($db, [$rights], exportViewer($people['free account'][0]))) === ['T-2' => 'special_rule']);
chk('... but not for an admin', outcome(exportPartition($db, [$rights], exportViewer($people['global admin'][0]))) === ['T-2' => 'all']);

/* Admin-defined feature rules: followed for people, not for a partner key (on screen a key bypasses them). */
$db->query("INSERT INTO tblGatingRules (CapKey, BehaviorKind, ParamsJson, Enabled) VALUES ('CanChkThing', 'strip_payload_keys', '{\"keys\":[\"components\"]}', 1)");
$db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('feature_gating_rules_enabled', '1') ON DUPLICATE KEY UPDATE SettingValue = '1'");
sites($db, true, false);
chk('a feature rule leaves a free account\'s song out', outcome(exportPartition($db, [song('T-3', $facts)], exportViewer($people['free account'][0]))) === ['T-3' => 'special_rule']);
$GLOBALS['testKey'] = 'ihk_good';
chk('... and does not apply to a partner key', outcome(exportPartition($db, [song('T-3', $facts)], exportViewer(null))) === ['T-3' => 'all']);
unset($GLOBALS['testKey']);
$db->query("UPDATE tblAppSettings SET SettingValue = '0' WHERE SettingKey = 'feature_gating_rules_enabled'");
$db->query("DELETE FROM tblGatingRules");
sites($db, false, false);

echo "2b. a valid personal licence lets its holder view the words (D-164)\n";
function mkLicence(\mysqli $db, int $uid, string $type, string $key, ?string $expires = null, int $active = 1): void
{
    $st = $db->prepare('INSERT INTO tblContentLicences (UserId, LicenceType, LicenceKey, ExpiresAt, IsActive) VALUES (?, ?, ?, ?, ?)');
    $st->bind_param('isssi', $uid, $type, $key, $expires, $active);
    $st->execute();
}
$cases = [
    /* label => [id, CCLI number on the account, licence row or null, may view?] */
    'own well-formed CCLI number'       => [30, '1234567', null, true],
    'own badly formed CCLI number'      => [31, '12ab', null, false],
    'no licence at all'                 => [32, '', null, false],
    'own live CCLI licence row'         => [33, '', ['ccli', '', null, 1], true],
    'own expired CCLI licence row'      => [34, '', ['ccli', '', '2000-01-01 00:00:00', 1], false],
    'own switched-off CCLI licence row' => [35, '', ['ccli', '', null, 0], false],
    'own licence that covers no lyrics' => [36, '', ['mrl', '', null, 1], false],
    'own plan licence, no coverage'     => [37, '', ['ihymns_basic', '', null, 1], false],
];
foreach ($cases as $label => [$uid, $ccli, $row, $may]) {
    mkUser($db, $uid, 'user', 'public', $ccli);
    if ($row !== null) { mkLicence($db, $uid, ...$row); }
    sites($db, true, false);
    $viewer = accessViewerContext($uid, 'PWA', null, []);
    $out = accessApplySong(song('T-3', $facts), $viewer);
    chk("{$label}: words " . ($may ? 'shown' : 'hidden'), isset($out['components']) === $may, json_encode($out['restrictionReason'] ?? null));
    chk("{$label}: the general verdict agrees", accessResolve($viewer, [], 'view_copyrighted')['allowed'] === $may);
    chk("{$label}: a licence opens words only, not files", empty($viewer['caps']['play_audio']) && $out['media'] === [] && !accessMediaAllowed('audio', [], $viewer));
    chk("{$label}: the song page agrees", !empty($viewer['caps']['view_copyrighted']) === $may);
}
sites($db, true, false);
chk('an inactive account\'s own number gives nothing', (static function () use ($db, $facts): bool {
    mkUser($db, 38, 'user', 'public', '1234567');
    $db->query('UPDATE tblUsers SET IsActive = 0 WHERE Id = 38');
    return !isset(accessApplySong(song('T-3', $facts), accessViewerContext(38, 'PWA', null, []))['components']);
})());
/* A church licence is not the person's own: it keeps working through the level only, as before. */
mkUser($db, 39, 'user', 'public');
$db->query("INSERT INTO tblOrganisations (Id, Name, Slug) VALUES (9, 'Nine', 'nine')");
$db->query('INSERT INTO tblOrganisationMembers (UserId, OrgId) VALUES (39, 9)');
$db->query("INSERT INTO tblContentLicences (OrgId, LicenceType, LicenceKey) VALUES (9, 'ccli', '')");
sites($db, true, false);
chk('a church licence row that raises no level is not treated as the person\'s own',
    !isset(accessApplySong(song('T-3', $facts), accessViewerContext(39, 'PWA', null, []))['components']));
sites($db, false, false);
chk('locking off: the song is returned byte for byte, licence or not',
    contentGatingApply(song('T-3', $facts), 30) === song('T-3', $facts) && contentGatingApply(song('T-3', $facts), 32) === song('T-3', $facts)
    && accessApplySong(song('T-3', $facts), accessViewerContext(30, 'PWA', null, [])) === song('T-3', $facts));

echo "3. order, repeats, moved, unknown and unreadable songs\n";
sites($db, false, false);
$moved = song('T-3', $facts) + ['redirectedFrom' => 'OLD-3'];
$list = [$moved, song('T-1', $facts), exportMissingSong('NOPE-1'), song('T-1', $facts), exportUnreadableSong('BAD-1')];
$r = exportPartition($db, $list, exportViewer(null));
chk('repeats and order are kept', array_column($r['songs'], 'id') === ['T-1', 'T-1']);
chk('left-out songs carry the id that was asked for and why', $r['leftOut']['songs'] === [['id' => 'OLD-3', 'reason' => 'not_licensed'], ['id' => 'NOPE-1', 'reason' => 'not_available'], ['id' => 'BAD-1', 'reason' => 'check_failed']], json_encode($r['leftOut']));
chk('an empty list is fine', exportPartition($db, [], exportViewer(null)) === ['songs' => [], 'leftOut' => ['count' => 0, 'songs' => []]]);
chk('every reason used is in the published list', array_diff(array_column($r['leftOut']['songs'], 'reason'), EXPORT_LEFT_OUT_REASONS) === []);

echo "4. the looser 'flagged' basis\n";
sites($db, false, false);
$v = exportViewer(null); $v['pdBasis'] = 'flagged';
chk("'flagged' counts a marked but unconfirmed song", outcome(exportPartition($db, $all, $v)) === ['T-1' => 'all', 'T-2' => 'words', 'T-3' => 'not_licensed', 'T-4' => 'all']);
$v['pdBasis'] = 'nonsense';
chk('an unknown basis means confirmed', outcome(exportPartition($db, $all, $v)) === $pdOnly);
sites($db, false, true);
$v = exportViewer(null); $v['pdBasis'] = 'flagged';
chk("'flagged' never widens what the viewing rule hides", outcome(exportPartition($db, $all, $v)) === $pdView);

echo "5. a partner key, and the level setting read live\n";
sites($db, false, false);
$GLOBALS['testKey'] = 'ihk_good';
chk('an approved partner key is a reason', exportViewer(null)['basis'] === 'key');
$GLOBALS['testKey'] = 'ihk_bad';
chk('any other key is not', exportViewer(null)['basis'] === 'none');
unset($GLOBALS['testKey']);
$db->query("UPDATE tblAccessTiers SET CanViewCopyrighted = 0 WHERE Name = 'free'");
chk('turning a level off takes effect at once (D-020)', exportViewer($people['free account'][0])['basis'] === 'none');
$db->query("UPDATE tblAccessTiers SET CanViewCopyrighted = 1 WHERE Name = 'free'");

echo "6. any failure leaves songs out\n";
sites($db, false, false);
$db->breakOn = 'AccessTier';
chk('the level cannot be read => no reason', exportViewer($people['free account'][0])['basis'] === 'none');
chk('an admin is still recognised by role', exportViewer($people['global admin'][0])['basis'] === 'admin');
$allFailed = static fn(array $r): bool => $r['songs'] === [] && $r['leftOut']['count'] === 4 && array_unique(array_column($r['leftOut']['songs'], 'reason')) === ['check_failed'];
$db->breakOn = null; sites($db, false, false); $anon = exportViewer(null);
$db->breakOn = 'FROM `tblSongs`';
chk('the public-domain facts cannot be read => everything left out', $allFailed(exportPartition($db, $all, $anon)));
$db->breakOn = null; sites($db, true, false); $free = exportViewer($people['premium account'][0]);
$db->breakOn = 'tblContentRestrictions';
pdScopeReset(); $memo = &appSettingMemory(); $memo = [];
$broken = exportPartition($db, $all, $free);
chk('the special rules cannot be read => everything left out', $allFailed($broken), json_encode($broken['leftOut']));
$db->breakOn = null; sites($db, false, false);
$db->breakOn = 'SettingValue';
chk('the locking setting cannot be read => everything left out', $allFailed(exportPartition($db, $all, exportViewer($people['global admin'][0]))));
$db->breakOn = null;

echo "7. the site switch\n";
sites($db, false, false);
$put = static function (string $k, ?string $v) use ($db): void {
    if ($v === null) { $db->query("DELETE FROM tblAppSettings WHERE SettingKey = '{$k}'"); }
    else { $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('{$k}', '{$v}') ON DUPLICATE KEY UPDATE SettingValue = '{$v}'"); }
    $memo = &appSettingMemory(); $memo = [];
    pdScopeReset();
};
foreach ([[null, true], ['', true], ['rubbish', true], ['production', true], ['alpha,beta,production', true], ['alpha,beta', false], ['none', false]] as [$stored, $on]) {
    $put('export_rule_channels', $stored);
    $v = exportViewer(null);
    chk('switch ' . var_export($stored, true) . ' => the rule is ' . ($on ? 'on' : 'off') . ' for the live site', $v['basis'] === ($on ? 'none' : 'off'), $v['basis']);
    chk('... and the songs follow', outcome(exportPartition($db, $all, $v)) === ($on ? $pdOnly : $whole));
}
$put('export_rule_channels', 'none');
$db->breakOn = 'SettingValue';
chk('a switch that cannot be read counts as ON', exportRuleOnHere($db) === true);
$db->breakOn = null;
$GLOBALS['ihymnsExportRuleReleased'] = false;
$put('export_rule_channels', null);
chk('until the rule is released it is off whatever the switch says', exportViewer(null)['basis'] === 'off');
$GLOBALS['ihymnsExportRuleReleased'] = true;

/* Switch off = what exports held before: the viewing rules, including a blanked lyric body when locking is on. */
sites($db, true, false);
$put('export_rule_channels', 'none');
$off = exportPartition($db, $all, exportViewer($people['account level that may not, no licence'][0]));
chk('switch off, locking on: special rules and the viewing copy apply, as before', ($off['leftOut']['songs'][0] ?? null) === ['id' => 'T-1', 'reason' => 'special_rule']
    && !empty($off['songs'][1]['contentRestricted']) && !isset($off['songs'][1]['components']), json_encode($off));
$off = exportPartition($db, $all, exportViewer($people['admin, level may not'][0]));
chk('switch off: admins are not special', ($off['leftOut']['songs'][0]['reason'] ?? null) === 'special_rule');
sites($db, false, true);
chk('switch off: the public-domain viewing rule still applies', outcome(exportPartition($db, $all, exportViewer(null))) === ['T-1' => 'all', 'T-2' => 'words', 'T-3' => 'not_available', 'T-4' => 'not_available']);
$put('export_rule_channels', null);

echo "8. who may change the settings\n";
foreach (['user', 'editor', 'admin', ''] as $role) {
    chk("role '{$role}' cannot change them", !exportRuleSetSites($db, [], $role) && !exportPdBasisSet($db, 'flagged', $role) && !exportPdOrgChoiceSet($db, 'all', $role));
}
chk('nothing was written by those', (int)$db->query("SELECT COUNT(*) FROM tblAppSettings WHERE SettingKey LIKE 'export\\_%'")->fetch_row()[0] === 0);
chk('a global admin can turn the switch off', exportRuleSetSites($db, [], 'global_admin') && exportRuleSitesFromStored(getAppSettingStrict('export_rule_channels', null, $db)) === []);
chk('... and on for some sites', exportRuleSetSites($db, ['beta', 'Alpha', 'nowhere'], 'global_admin') && getAppSettingStrict('export_rule_channels', null, $db) === 'alpha,beta');
chk('a global admin can set the basis and the choice, but not to other words', exportPdBasisSet($db, 'flagged', 'global_admin') && exportPdOrgChoiceSet($db, 'all', 'global_admin')
    && !exportPdBasisSet($db, 'x', 'global_admin') && !exportPdOrgChoiceSet($db, 'x', 'global_admin') && exportPdBasisGlobal($db) === 'flagged' && exportPdOrgChoiceMode($db) === 'all');
$put('export_rule_channels', null); $put('export_pd_basis', null); $put('export_pd_basis_org_choice', null);

echo "9. which songs count as public domain\n";
$db->query("INSERT INTO tblOrganisations (Id, Name, Slug) VALUES (2, 'Two', 'two'), (3, 'Three', 'three')");
$db->query("INSERT INTO tblOrganisationMembers (UserId, OrgId) VALUES (3, 2), (3, 3)");
$org = static function (int $id, ?string $basis, int $allowed, int $active = 1) use ($db): void {
    $b = $basis === null ? 'NULL' : "'{$basis}'";
    $db->query("UPDATE tblOrganisations SET ExportPdBasis = {$b}, ExportPdBasisAllowed = {$allowed}, IsActive = {$active} WHERE Id = {$id}");
};
$basisFor = static fn(?int $u): string => exportPdBasisFor($db, $u);
chk('nothing set => confirmed', $basisFor(3) === 'confirmed' && $basisFor(null) === 'confirmed');
$put('export_pd_basis', 'rubbish');
chk('an unknown site-wide value => confirmed', $basisFor(3) === 'confirmed');
$put('export_pd_basis', 'flagged');
chk('the site-wide value applies to everybody', $basisFor(3) === 'flagged' && $basisFor(null) === 'flagged' && exportViewer(null)['pdBasis'] === 'flagged');
$put('export_pd_basis', null);
$org(2, 'flagged', 1); $org(3, null, 0);
chk('organisations may not choose => their choice is ignored', $basisFor(3) === 'confirmed');
$put('export_pd_basis_org_choice', 'selected');
chk('selected: an allowed organisation that chose counts', $basisFor(3) === 'flagged' && exportViewer($people['account level that may not, no licence'][0])['pdBasis'] === 'flagged');
chk('... only for its own members', $basisFor(1) === 'confirmed');
$org(2, 'flagged', 0);
chk('selected: permission withdrawn => the kept value is ignored', $basisFor(3) === 'confirmed');
$put('export_pd_basis_org_choice', 'all');
chk('all: every organisation that chose counts', $basisFor(3) === 'flagged');
$org(3, 'confirmed', 0);
chk('two organisations => the strictest choice', $basisFor(3) === 'confirmed');
$org(3, 'confirmed', 0, 0);
chk('an inactive organisation does not count', $basisFor(3) === 'flagged');
$put('export_pd_basis', 'flagged'); $org(2, 'confirmed', 0);
chk("an organisation may be stricter than the site", $basisFor(3) === 'confirmed');
$org(2, 'wat', 0);
chk('an unknown organisation value => confirmed', $basisFor(3) === 'confirmed');
$db->breakOn = 'ExportPdBasisAllowed`';
chk('organisation choices cannot be read => confirmed, not the looser site value', $basisFor(3) === 'confirmed');
$db->breakOn = null;

echo "10. before and after the migration\n";
$db->query('ALTER TABLE tblOrganisations DROP COLUMN ExportPdBasis, DROP COLUMN ExportPdBasisAllowed');
chk('columns missing => the site-wide value, no error', $basisFor(3) === 'flagged' && !exportPdOrgColumnsReady($db));
$defs = static function () use ($db): array {
    return $db->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_COMMENT FROM INFORMATION_SCHEMA.COLUMNS
                        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblOrganisations' ORDER BY ORDINAL_POSITION")->fetch_all(MYSQLI_ASSOC);
};
define('DB_HOST', $hh); define('DB_USER', $us); define('DB_PASS', $pw); define('DB_NAME', $name); define('DB_PORT', $pt);
define('IHYMNS_SETUP_DASHBOARD', true);
$migrate = static function () use ($repo): string { ob_start(); require $repo . '/appWeb/.sql/migrate-export-pd-basis.php'; return (string)ob_get_clean(); };
$first = $migrate();
$second = $migrate();
chk('the migration adds both columns, then skips them', substr_count($first, '[OK]') === 2 && substr_count($second, '[SKIP]') === 2, $first . $second);
$after = $defs();
$db->query('CREATE TABLE fresh_org LIKE tblOrganisations');
preg_match('/CREATE TABLE IF NOT EXISTS tblOrganisations \(.*?\) ENGINE[^;]*;/s', $schema, $ddl);
$db->query('SET FOREIGN_KEY_CHECKS = 0');
$db->query('DROP TABLE tblOrganisations');
$db->query($ddl[0]);
$db->query('SET FOREIGN_KEY_CHECKS = 1');
chk('a migrated table matches a fresh install, column for column', $defs() === $after, json_encode([array_column($after, 'COLUMN_NAME'), array_column($defs(), 'COLUMN_NAME')]));

/* The brand-colour migration is separate: this one must run without it (F5). */
$db->query('ALTER TABLE tblOrganisations DROP COLUMN ExportPdBasis, DROP COLUMN ExportPdBasisAllowed, DROP COLUMN BrandColor, DROP COLUMN BrandJson');
$third = $migrate();
chk('the migration runs where the brand-colour migration has not', substr_count($third, '[OK]') === 2 && !str_contains($third, 'ERROR')
    && (int)$db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblOrganisations' AND COLUMN_NAME LIKE 'ExportPd%'")->fetch_row()[0] === 2, $third);

echo $fail === 0 ? "\nAll export-scope assertions passed.\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
