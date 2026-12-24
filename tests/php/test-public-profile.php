<?php

declare(strict_types=1);

/**
 * iHymns - the optional public profile page (#2300, plan phase W12)
 *
 * ELI5
 * ----
 * A person's public page must show ONLY name, picture and the set lists they chose, never anything
 * else; an unknown, switched-off and hidden page must look the same; the page must never sit in the
 * shared page cache; hidden songs must read "Song not available"; and the page must disappear with the
 * account. This guard checks those by calling the real pure functions and by reading the real files.
 *
 * Detailed (rules #34, #35): nothing here is a typed list of files. The wiring checks read the tree, and
 * `wiringProblems()` is a pure function over the sources so the mutation proofs at the bottom can feed it
 * damaged copies and require it to go red (break, see red, restore).
 *
 *  1. Handle rules (pure): length, characters, reserved words (exact and contained), capitals, the username match.
 *  2. The reply is an ALLOW-LIST: a row and an avatar stuffed with private fields still give only the named keys;
 *     an outside-service picture is shown as initials; an unavailable song carries no title.
 *  3. The wiring: not in the shared cache, noindex, one 404 path, song visibility through the shared helper,
 *     set lists only through the share core, one writer of the table and of the flag, erased and exported with the
 *     account, router and shell wired as a real module, reserved list in one place.
 *
 *   php tests/php/test-public-profile.php
 *
 * NOT RUN here (no MySQL): the real-database read of a profile, the unique-handle refusal, and a real
 * account deletion. The rules above ARE run.
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/public_profile.php';
require_once $web . '/includes/account_lifecycle.php';
require_once $web . '/includes/account_export.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

echo "1. the handle rules\n";
chk('a plain handle is accepted and lower-cased', publicProfileCheckHandle('  Grace-Notes_1 ') === ['ok' => true, 'handle' => 'grace-notes_1']);
chk('two characters is too short', (publicProfileCheckHandle('ab')['reason'] ?? '') === 'handle_too_short');
chk('31 characters is too long', (publicProfileCheckHandle(str_repeat('a', 31))['reason'] ?? '') === 'handle_too_long');
chk('30 characters is fine', publicProfileCheckHandle(str_repeat('a', 30))['ok'] === true);
foreach (['has space', 'dot.name', '-leading', 'trailing-', '_x_', 'caf' . "\u{e9}", 'a/b', '<b>x</b>'] as $bad) {
    chk('"' . $bad . '" is refused as invalid', (publicProfileCheckHandle($bad)['reason'] ?? '') === 'handle_invalid');
}
$reserved = publicProfileReservedHandles();
foreach ($reserved['exact'] as $w) {
    if (strlen($w) < PUBLIC_PROFILE_HANDLE_MIN) { continue; }
    chk("reserved word \"$w\" is refused", (publicProfileCheckHandle($w)['reason'] ?? '') === 'handle_reserved');
}
foreach (['Admin', 'the_admin', 'ihymns-support', 'OfficialChoir', 'mystaff', 'moderator1', 'xxIHYMNSxx'] as $mis) {
    chk("misleading handle \"$mis\" is refused", (publicProfileCheckHandle($mis)['reason'] ?? '') === 'handle_reserved');
}
chk('"admin" and "support" are on the one list', in_array('admin', $reserved['contains'], true) && in_array('support', $reserved['contains'], true));
chk('the sign-in username match ignores capitals', publicProfileHandleMatchesUsername('Ruth', 'ruth') && !publicProfileHandleMatchesUsername('ruth2', 'ruth') && !publicProfileHandleMatchesUsername('ruth', ''));

echo "2. the reply is an allow-list\n";
$dirtyRow = ['Handle' => 'ruth', 'DisplayName' => 'Ruth', 'UserId' => 41, 'Email' => 'ruth@example.org', 'Username' => 'ruth.login',
             'HiddenReason' => 'secret reason', 'HiddenBy' => 7, 'IsPublic' => 1, 'AvatarService' => 'gravatar'];
$dirtyAvatar = ['type' => 'external', 'url' => 'https://www.gravatar.com/avatar/0123abcd', 'initials' => 'RU', 'colour' => '#336699', 'email' => 'ruth@example.org'];
$dirtyLists = [[
    'name' => 'Sunday', 'url' => '/setlist/shared/abcd1234', 'songCount' => 2, 'ownerUserId' => 41, 'token' => 'SECRET', 'shareId' => 'abcd1234',
    'songs' => [
        ['title' => 'Amazing Grace', 'label' => 'CP 12', 'url' => '/song/CP-0012', 'unavailable' => false, 'songId' => 'CP-0012', 'lyrics' => 'secret words'],
        ['title' => 'Hidden Title', 'label' => 'MP 5', 'url' => '/song/MP-0005', 'unavailable' => true],
    ],
]];
$out = publicProfileShapePublic($dirtyRow, $dirtyAvatar, $dirtyLists);
chk('the top level has exactly handle, displayName, avatar, setlists', array_keys($out) === ['handle', 'displayName', 'avatar', 'setlists']);
chk('the avatar has exactly type, url, initials, colour', array_keys($out['avatar']) === ['type', 'url', 'initials', 'colour']);
chk('an outside-service picture (its address holds a fingerprint of the email) is shown as initials', $out['avatar']['type'] === 'initials' && $out['avatar']['url'] === null);
chk('an uploaded photo is kept', publicProfileShapePublic($dirtyRow, ['type' => 'photo', 'url' => '/avatar?id=abc', 'initials' => 'R', 'colour' => '#fff'], [])['avatar']['type'] === 'photo');
chk('a set list has exactly name, url, songCount, songs', array_keys($out['setlists'][0]) === ['name', 'url', 'songCount', 'songs']);
chk('a song has exactly unavailable, title, label, url', array_keys($out['setlists'][0]['songs'][0]) === ['unavailable', 'title', 'label', 'url']);
chk('an unavailable song carries no title, label or address', $out['setlists'][0]['songs'][1] === ['unavailable' => true, 'title' => '', 'label' => '', 'url' => '']);
$json = json_encode($out);
foreach (['ruth@example.org', 'ruth.login', 'secret reason', 'SECRET', 'secret words', 'Hidden Title', 'gravatar', '"UserId"', 'ownerUserId'] as $leak) {
    chk("\"$leak\" never appears in the public reply", !str_contains((string)$json, $leak));
}
$many = array_fill(0, PUBLIC_PROFILE_MAX_SETLISTS + 5, ['name' => 'x', 'url' => '/s', 'songCount' => 0, 'songs' => []]);
chk('the number of set lists shown is capped', count(publicProfileShapePublic($dirtyRow, $dirtyAvatar, $many)['setlists']) === PUBLIC_PROFILE_MAX_SETLISTS);

echo "3. the wiring, read from the tree\n";
/**
 * @param array<string,string> $src the sources by short name
 * @return list<string>
 */
function wiringProblems(array $src): array
{
    $p = [];
    $core = (string)preg_replace('#/\*.*?\*/#s', '', $src['core']);
    $api = $src['api'];
    $cacheable = (preg_match('/\$_cacheablePages\s*=\s*\[(.*?)\];/s', $api, $m) ? $m[1] : '');
    if (str_contains($cacheable, "'profile'")) { $p[] = 'profile is in the shared page cache list'; }
    $caseAt = (int)strpos($api, "case 'profile':");
    $case = (string)preg_replace('#/\*.*?\*/#s', '', substr($api, $caseAt, (int)strpos($api, 'break;', $caseAt) - $caseAt));
    if (!str_contains($case, 'no-store') || !str_contains($case, 'noindex')) { $p[] = 'the page case does not send no-store and noindex'; }
    if (str_contains($case, 'ETag')) { $p[] = 'the page case sets an ETag'; }
    if (preg_match('/<script/i', (string)preg_replace('#<\?php.*?\?>#s', '', $src['page']))) { $p[] = 'the page fragment carries a script'; }
    if (!str_contains($src['page'], 'publicProfilePageData(') || substr_count($src['page'], 'http_response_code(404)') !== 1) { $p[] = 'the page must have exactly one 404 path through publicProfilePageData()'; }
    if (!str_contains($core, 'songAudienceSql(')) { $p[] = 'the song lookup does not use songAudienceSql()'; }
    if (preg_match('/LyricsPdConfirmedAt|MusicPdConfirmedAt|LyricsIsPublicDomain|IsPublicDomain/', $core)) { $p[] = 'a hand-written public-domain predicate in the profile core'; }
    if (!str_contains($core, 'sharedSetlistResolveWire(')) { $p[] = 'set lists are not read through the share core'; }
    $shownFn = substr($core, (int)strpos($core, 'function publicProfileShownSetlists'), 1500);
    if (!preg_match("/Scope = 'view'/", $shownFn)) { $p[] = 'edit links are not excluded from the listing'; }
    if (!preg_match('/ShowOnProfile = 1/', $core)) { $p[] = 'the ShowOnProfile flag is not used'; }
    $find = substr($core, (int)strpos($core, 'function publicProfileFindVisible'), 1800);
    foreach (['IsPublic = 1', 'HiddenAt IS NULL', 'IsActive = 1'] as $need) {
        if (!str_contains($find, $need)) { $p[] = "the one visibility query lacks $need"; }
    }
    if (!str_contains($core, 'array_slice(')) { $p[] = 'no caps on lists'; }
    foreach (['public_profile', 'public_profile_update', 'admin_public_profile_hide'] as $act) {
        if (!str_contains($api, "case '$act':")) { $p[] = "api.php lacks case $act"; }
    }
    $upd = substr($api, (int)strpos($api, "case 'public_profile_update':"), 1700);
    foreach (['validateCsrfRequest(null)', 'getAuthenticatedUser()', 'accountWritesRefuseIfOff()', 'publicProfileSave('] as $need) {
        if (!str_contains($upd, $need)) { $p[] = "public_profile_update lacks $need"; }
    }
    $adm = substr($api, (int)strpos($api, "case 'admin_public_profile_hide':"), 2600);
    foreach (["userHasEntitlement('edit_users'", 'validateCsrfRequest(null)', 'roleLevel(', 'publicProfileAdminHide('] as $need) {
        if (!str_contains($adm, $need)) { $p[] = "admin_public_profile_hide lacks $need"; }
    }
    if (!preg_match('/hiding|\$hide\b/i', $core) || !str_contains($core, "'reason_required'") || !str_contains($core, "logActivity(")) { $p[] = 'admin hide must demand and log a reason'; }
    if (!str_contains($src['router'], "case 'profile':") || !preg_match("/import\('\.\/public-profile\.js'\)[\s\S]{0,80}bootPublicProfilePage/", $src['router'])) { $p[] = 'router does not wire the page module'; }
    if (!preg_match("/import\('\.\/public-profile\.js'\)[\s\S]{0,80}bootPublicProfileCard/", $src['router'])) { $p[] = 'router does not wire the Settings card module'; }
    $profBlock = substr($src['index'], (int)strpos($src['index'], "str_starts_with(\$requestPath, '/profile/')"), 400);
    if (!str_contains($profBlock, '$ogNoindex = true;') || !str_contains($profBlock, 'X-Robots-Tag: noindex')) { $p[] = 'the shell does not mark /profile/ noindex'; }
    if (!str_contains($src['settings'], 'data-public-profile-card')) { $p[] = 'the Settings card is missing'; }
    if (preg_match('/<input[^>]*id="public-profile-on"[^>]*\bchecked\b/', $src['settings'])) { $p[] = 'the page must be OFF by default'; }
    if (!str_contains($src['sql'], 'IsPublic     TINYINT(1)   NOT NULL DEFAULT 0')) { $p[] = 'IsPublic must default to 0'; }
    if (!preg_match('/tblUserPublicProfiles.*?fk_PublicProfiles_User\s+FOREIGN KEY \(UserId\) REFERENCES tblUsers\(Id\) ON DELETE CASCADE/s', $src['sql'])) { $p[] = 'the profile is not erased with the account (needs ON DELETE CASCADE)'; }
    if (preg_match('/\b(admin|support|ihymns)\b/', (string)preg_replace('#/\*.*?\*/#s', '', $src['js'])) && preg_match("/\['[^']*admin[^']*'/", $src['js'])) { $p[] = 'a reserved-handle list is typed in the browser module'; }
    return $p;
}
$srcs = [
    'core'     => (string)file_get_contents($web . '/includes/public_profile.php'),
    'api'      => (string)file_get_contents($web . '/api.php'),
    'page'     => (string)file_get_contents($web . '/includes/pages/profile.php'),
    'router'   => (string)file_get_contents($web . '/js/modules/router.js'),
    'index'    => (string)file_get_contents($web . '/index.php'),
    'settings' => (string)file_get_contents($web . '/includes/pages/settings.php'),
    'sql'      => (string)file_get_contents($repo . '/appWeb/.sql/schema.sql'),
    'js'       => (string)file_get_contents($web . '/js/modules/public-profile.js'),
];
$problems = wiringProblems($srcs);
chk('no wiring problem in the real tree' . ($problems ? ': ' . implode('; ', $problems) : ''), $problems === []);

echo "4. one writer, erasure and export\n";
$writers = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($web) + 1);
    if (!str_ends_with($rel, '.php') || str_contains($rel, 'vendor/') || str_starts_with($rel, 'lib/')) { continue; }
    $code = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents($f->getPathname()));
    if (preg_match('/(INSERT\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+tblUserPublicProfiles\b/i', $code)) { $writers[] = $rel; }
}
sort($writers);
chk('only the profile core writes the table (' . implode(', ', $writers) . ')', $writers === ['includes/public_profile.php']);
$flagWriters = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($web) + 1);
    if (!str_ends_with($rel, '.php') || str_contains($rel, 'vendor/') || str_starts_with($rel, 'lib/')) { continue; }
    $code = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents($f->getPathname()));
    if (preg_match('/SET[^;]*ShowOnProfile\s*=/i', $code)) { $flagWriters[] = $rel; }
}
sort($flagWriters);
chk('only the profile core sets ShowOnProfile (' . implode(', ', $flagWriters) . ')', $flagWriters === ['includes/public_profile.php']);
chk('a CASCADE link means the profile row is deleted with the account', accountEraseActionFor('tblUserPublicProfiles', 'UserId', 'CASCADE') === 'delete');
chk('...and a drifted RESTRICT link would refuse, not guess', accountEraseActionFor('tblUserPublicProfiles', 'UserId', 'RESTRICT') === 'refuse');
$plan = accountExportPlan([['table' => 'tblUserPublicProfiles', 'column' => 'UserId'], ['table' => 'tblUserPublicProfiles', 'column' => 'HiddenBy']]);
$exported = array_map(fn($e) => $e['table'] . '.' . $e['column'], $plan['export']);
chk('tblUserPublicProfiles.UserId is in the data download', in_array('tblUserPublicProfiles.UserId', $exported, true));
chk('...and is not listed as excluded', !isset(accountExportExcludedTables()['tbluserpublicprofiles']));

echo "5. mutation proofs (each damage must turn the wiring check red)\n";
$mut = static function (string $label, string $key, string $from, string $to) use ($srcs): void {
    if (!str_contains($srcs[$key], $from)) { chk("mutation \"$label\" can be applied", false, 'the text to damage was not found'); return; }
    $copy = $srcs;
    $copy[$key] = str_replace($from, $to, $srcs[$key]);
    chk("mutation \"$label\" goes red", wiringProblems($copy) !== []);
};
$mut('profile added to the shared cache list', 'api', "'themes',\n    ];", "'themes', 'profile',\n    ];");
$mut('the page case stops sending no-store', 'api', "header('Cache-Control: private, no-store');\n            header('X-Robots-Tag: noindex, nofollow');\n            \$profileSlug", "\$profileSlug");
$mut('songs looked up without the public-domain helper', 'core', "' AND ' . songAudienceSql(\$db, 's')", "''");
$mut('set lists read without the share core', 'core', 'sharedSetlistResolveWire($db, (string)$shareId)', '[\'name\'=>\'x\',\'songs\'=>[],\'scope\'=>\'view\']');
$mut('edit links allowed', 'core', "Scope = 'view' AND RevokedAt IS NULL $" . "flag", "RevokedAt IS NULL $" . "flag");
$mut('a hidden page still shows', 'core', 'AND p.HiddenAt IS NULL', '');
$mut('a switched-off page still shows', 'core', 'p.IsPublic = 1 AND', '');
$mut('the admin action loses its entitlement check', 'api', "userHasEntitlement('edit_users', \$authUser['Role'] ?? null)) {\n                sendJson(['error' => 'The edit_users entitlement is required.'], 403);\n                break;\n            }\n            require_once __DIR__ . DIRECTORY_SEPARATOR . 'manage' . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';\n            require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'public_profile.php';", "true) {\n            }\n            require_once __DIR__ . DIRECTORY_SEPARATOR . 'manage' . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';\n            require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'public_profile.php';");
$mut('the shell stops marking /profile/ noindex', 'index', '$ogNoindex = true;
    if (!headers_sent())', '$ogNoindexX = true;
    if (!headers_sent())');
$mut('the page is on by default', 'settings', 'id="public-profile-on">', 'id="public-profile-on" checked>');
$mut('the table stops cascading', 'sql', 'fk_PublicProfiles_User
        FOREIGN KEY (UserId) REFERENCES tblUsers(Id) ON DELETE CASCADE', 'fk_PublicProfiles_User
        FOREIGN KEY (UserId) REFERENCES tblUsers(Id) ON DELETE RESTRICT');
$mut('a script in the page fragment', 'page', '<section class="page-profile"', '<script>alert(1)</script><section class="page-profile"');
$mut('router stops wiring the page module', 'router', 'm.bootPublicProfilePage()', 'm.nothing()');

echo "\n  NOT RUN  the real-database read, the unique-handle refusal and a real account deletion (no MySQL here); the rules above ARE run.\n";
exit($fail === 0 ? 0 : 1);
