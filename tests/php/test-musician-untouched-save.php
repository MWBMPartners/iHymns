<?php
/**
 * iHymns - saving a musician without changing anything must change nothing
 *
 * ELI5: puts musicians with something in every box into a throw-away database, opens
 * the real admin page, sends back exactly what the edit panel would send when nobody
 * types anything, and compares every column of every row before and after.
 *
 * DETAILED: the columns are read from the database itself (SELECT *), and the test
 * fails if a column is empty in every seeded row, so a new column cannot be added
 * without being covered. The form's field names are read from the rendered page, so a
 * new field fails the test until this file sends it the way the panel would. It does
 * not run the page's JavaScript.
 *
 * Needs IHYMNS_TEST_DSN; prints SKIP loudly without it.
 * USAGE: IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-musician-untouched-save.php
 */
require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "FAIL: $m\n"; } }

/** One admin signed in by token, one songbook and three songs. This branch has no
 *  token-minting function, so the token's sha256 is stored directly. */
function seedAdmin(array $ctx): array
{
    $db = $ctx['db'];
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, PasswordHash, Role, IsActive) VALUES
        (1, 'leader', 'Leader One', 'l1@example.test', 'h', 'admin', 1)");
    $db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt) VALUES ('{$hash}', 1, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY))");
    $db->query("INSERT INTO tblSongbooks (Abbreviation, Name) VALUES ('CP', 'Test Book')");
    foreach ([1, 2, 3] as $n) {
        $db->query("INSERT INTO tblSongs (SongId, SongbookAbbr, Number, Title) VALUES ('CP-{$n}', 'CP', {$n}, 'Song {$n}')");
    }
    return ['token' => $token];
}

$ctx = lh_boot('ihymns_tmus_untouched');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
$seed = seedAdmin($ctx);
$T = $seed['token'];
$db = $ctx['db'];

const TABLES = ['tblMusicians', 'tblMusicianExternalLinks', 'tblMusicianIdentifiers', 'tblMusicianAliases', 'tblMusicianRelations'];

function snapshot(\mysqli $db): array
{
    $out = [];
    foreach (TABLES as $t) {
        foreach ($db->query("SELECT * FROM `{$t}`")->fetch_all(MYSQLI_ASSOC) as $r) {
            $out[$t . '#' . ($r['Id'] ?? implode('-', $r))] = $r;
        }
    }
    ksort($out);
    return $out;
}

/** What differs, as "row.column" names. */
function differences(array $a, array $b): array
{
    $d = [];
    foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $k) {
        if (!isset($a[$k]) || !isset($b[$k])) { $d[] = $k . (isset($a[$k]) ? ' deleted' : ' added'); continue; }
        foreach ($a[$k] as $col => $v) {
            if ($b[$k][$col] !== $v) { $d[] = "$k.$col"; }
        }
    }
    return $d;
}

/** The page: each musician's row data, and the edit form's field names. */
function loadPage(array $ctx, string $token): array
{
    $r = lh_page($ctx, 'alpha', '/manage/musicians.php', ['cookie' => $token]);
    preg_match_all("/data-person='([^']*)'/", $r['raw'], $m);
    $people = [];
    foreach ($m[1] as $json) {
        $p = json_decode(html_entity_decode($json, ENT_QUOTES | ENT_HTML5), true);
        $people[(int)$p['registry_id']] = $p;
    }
    $start = (int)strpos($r['raw'], 'id="mus-drawer-form"');
    $form = substr($r['raw'], $start, (int)strpos($r['raw'], '</form>', $start) - $start);
    preg_match_all('/<template id="mus-[a-z-]+-row-template">.*?<\/template>/s', $r['raw'], $tpl);
    preg_match_all('/\sname="([^"]+)"/', $form . implode('', $tpl[0]), $n);
    preg_match('/name="csrf_token" value="([^"]+)"/', $r['raw'], $c);
    return ['status' => $r['status'], 'people' => $people, 'fields' => array_unique($n[1]), 'csrf' => $c[1] ?? '', 'raw' => $r['raw']];
}

/** The POST the edit panel sends when it is opened and saved as it is. */
function drawerPost(array $p, string $csrf): array
{
    $s = static fn($v): string => (string)($v ?? '');
    $type = $p['type'];
    $individual = !in_array($type, ['group', 'orchestra', 'character', 'other'], true);
    $special = in_array($type, ['character', 'other'], true);
    $post = [
        'csrf_token' => $csrf, 'action' => 'update_person', 'id' => $p['registry_id'],
        'links_sent' => '1', 'otherid_sent' => '1', 'aliases_sent' => '1', 'classification_sent' => '1',
        'suggested_first_names' => '', 'suggested_surname' => '', 'suggested_suffix' => '', 'form_end' => '1',
        'name' => $p['name'], 'type' => $type, 'notes' => $s($p['notes']),
        'biography' => $s($p['biography']), 'disambiguation' => $s($p['disambiguation']),
        'birth_place_id' => $s($p['birth_place_id']), 'death_place_id' => $s($p['death_place_id']),
    ];
    if ($individual) {
        $post += ['first_names' => $s($p['first_names']), 'surname' => $s($p['surname']),
                  'suffix' => $s($p['suffix']), 'maiden_surname' => $s($p['maiden_surname'])];
    }
    /* Greyed-out boxes are not sent by a browser. */
    if (!$special) {
        $post += ['birth_date' => $s($p['birth_date_input']), 'death_date' => $s($p['death_date_input']),
                  'ipi_sent' => '1', 'isni_sent' => '1'];
    }
    if ($individual) {
        $post += ['birth_place' => $s($p['birth_place']), 'death_place' => $s($p['death_place'])];
    }
    if ($type === 'group' || $type === 'orchestra') { $post['is_group'] = '1'; }
    if ($special) { $post['is_special_case'] = '1'; }
    foreach ($p['links'] as $i => $l) {
        $post['links'][$i] = ['id' => $l['id'], 'type_id' => $l['type_id'], 'url' => $l['url'], 'label' => $s($l['label']), 'sort_order' => $l['sort_order']];
    }
    foreach (['ipi', 'isni'] as $k) {
        if ($special) { break; }
        foreach ($p[$k] as $i => $r) {
            $post[$k][$i] = ['id' => $r['id'], 'number' => $r['number'], 'name_used' => $s($r['name_used']), 'notes' => $s($r['notes'])];
        }
    }
    foreach ($p['otherid'] as $i => $r) {
        $post['otherid'][$i] = ['id' => $r['id'], 'type' => $r['type'], 'value' => $r['number'], 'name_used' => $s($r['name_used']), 'notes' => $s($r['notes'])];
    }
    foreach ($p['aliases'] as $i => $a) {
        $post['aliases'][$i] = ['id' => $a['Id'], 'name' => $a['Name'], 'type' => $a['Type'], 'locale' => $s($a['Locale']), 'sort_order' => $a['SortOrder']];
    }
    /* The browser sends textarea line breaks as CR LF. */
    foreach (['notes', 'biography'] as $k) { $post[$k] = str_replace("\n", "\r\n", $post[$k]); }
    return $post;
}

function save(array $ctx, string $token, array $post): string
{
    $r = lh_page($ctx, 'alpha', '/manage/musicians.php', ['cookie' => $token, 'post' => $post]);
    preg_match('/alert-(?:success|danger)[^>]*>(.*?)<\/div>/s', $r['raw'], $m);
    return $r['status'] . ' ' . trim(html_entity_decode(strip_tags($m[1] ?? ''), ENT_QUOTES | ENT_HTML5));
}

try {
    $db->query("INSERT INTO tblPlaces (Id, Name, DisplayName) VALUES (5,'London','London')");
    $db->query("INSERT INTO tblMusicians (Id,Name,Slug,FirstNames,Surname,MaidenSurname,Suffix,Notes,Biography,Disambiguation,Type,IsGroup,IsSpecialCase,BirthPlace,BirthPlaceId,BirthDate,BirthDatePrecision,DeathPlace,DeathPlaceId,DeathDate,DeathDatePrecision,MusicBrainzArtistMBID) VALUES
        (1,'Cecil Frances Alexander','cfa','Cecil Frances','Alexander','Humphreys','Jr','note 1\nnote 2 ','bio\n\ntext','the elder','person',0,0,'London',5,'1818-01-01','year','Derry',5,'1895-10-12',NULL,'757ea68b-15a5-4a52-9dfe-9bf1a476b0da'),
        (2,'Hill Band','hill',NULL,NULL,NULL,NULL,'n','group bio','aus','orchestra',1,0,'Sydney',5,'1990-01-01','year','Nowhere',NULL,'2000-01-01','year',NULL),
        (3,'Wesley, Charles','wc',NULL,NULL,NULL,NULL,NULL,NULL,'','person',0,0,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
        (4,'Moses','moses',NULL,NULL,NULL,NULL,NULL,'A character','','character',0,1,'Egypt',NULL,'1800-01-01','year',NULL,NULL,NULL,NULL,NULL)");
    $db->query("INSERT INTO tblExternalLinkTypes (Id,Slug,Name,Category,AppliesTo,IsActive) VALUES (901,'t-ok','Ok site','other','person,song',1),(902,'t-off','Switched off','other','person',0),(903,'t-song','Songs only','other','song',1)");
    foreach ([1, 2, 3, 4] as $m) {
        $db->query("INSERT INTO tblMusicianExternalLinks (MusicianId,LinkTypeId,Url,Note,SortOrder,Verified) VALUES ($m,901,'https://example.org/$m','lbl',0,1),($m,902,'https://example.org/off$m',NULL,1,1),($m,903,'https://example.org/song$m','s',7,0)");
        $db->query("INSERT INTO tblMusicianIdentifiers (MusicianId,IdentifierType,IdentifierValue,NameUsed,Notes) VALUES ($m,'ipi','0012$m','nm','nt'),($m,'isni','00000001210326$m$m',NULL,NULL),($m,'viaf','12345$m','v','w'),($m,'cae','C$m',NULL,'old')");
        $db->query("INSERT INTO tblMusicianAliases (MusicianId,Name,SortName,Type,Locale,IsPrimary,SortOrder,Note) VALUES ($m,'Alias $m','$m, Alias','legal','en-GB',1,3,'a note'),($m,'Odd $m',NULL,'stage-odd',NULL,0,4,NULL)");
    }
    $db->query("INSERT INTO tblMusicianRelations (SubjectMusicianId,ObjectMusicianId,RelationType) VALUES (1,4,'portrays'),(2,1,'member')");

    /* Every column of the row and its lists holds something somewhere: a new column must be seeded. */
    foreach (['tblMusicians', 'tblMusicianExternalLinks', 'tblMusicianIdentifiers', 'tblMusicianAliases'] as $t) {
        $rows = $db->query("SELECT * FROM `{$t}`")->fetch_all(MYSQLI_ASSOC);
        foreach (array_keys($rows[0]) as $col) {
            ok(array_filter(array_column($rows, $col), static fn($v) => (string)$v !== '') !== [], "$t.$col has a seeded value");
        }
    }

    $page = loadPage($ctx, $T);
    ok($page['status'] === 200 && count($page['people']) === 4, 'the page lists the four musicians');
    $before = snapshot($db);

    $sent = [];
    foreach ($page['people'] as $id => $p) {
        $post = drawerPost($p, $page['csrf']);
        foreach ($post as $k => $v) {
            if (!is_array($v)) { $sent[$k] = true; continue; }
            foreach ($v as $row) { foreach (array_keys((array)$row) as $f) { $sent["{$k}[{i}][{$f}]"] = true; } }
        }
        $msg = save($ctx, $T, $post);
        ok(str_contains($msg, 'updated'), "musician $id: untouched save is accepted ($msg)");
        ok(differences($before, snapshot($db)) === [], "musician $id: untouched save changes nothing: " . implode(', ', differences($before, snapshot($db))));
    }
    /* Lists the panel shows but this handler never writes. */
    $notSent = array_filter($page['fields'], static fn($f) => !isset($sent[$f]) && !preg_match('/^(members|portrayedby|portrayed_by)/', $f));
    ok($notSent === [], 'every field of the edit panel is covered by this test: ' . implode(', ', $notSent));

    /* A request that names nothing else keeps everything. */
    foreach ($page['people'] as $id => $p) {
        $msg = save($ctx, $T, ['csrf_token' => $page['csrf'], 'action' => 'update_person', 'id' => $id, 'form_end' => '1']);
        ok(str_contains($msg, 'updated') && differences($before, snapshot($db)) === [], "musician $id: a bare save changes nothing ($msg)");
    }

    /* Refusals write nothing. */
    $base = drawerPost($page['people'][1], $page['csrf']);
    $try = $base; $try['notes'] = 'changed'; $try['links'][9] = ['id' => '', 'type_id' => '', 'url' => 'https://example.org/new', 'label' => '', 'sort_order' => 9];
    $msg = save($ctx, $T, $try);
    ok(str_contains($msg, 'Choose a type') && differences($before, snapshot($db)) === [], "a new link with no type is refused, nothing written ($msg)");
    $try = $base; $try['notes'] = 'changed'; $try['otherid'][9] = ['id' => '', 'type' => 'viaf', 'value' => 'not a number', 'name_used' => '', 'notes' => ''];
    $msg = save($ctx, $T, $try);
    ok(str_contains($msg, 'Nothing was saved') && differences($before, snapshot($db)) === [], "a bad new identifier is refused, nothing written ($msg)");
    $try = $base; $try['notes'] = 'changed'; $try['links'][0]['url'] = 'ftp://example.org/x';
    $msg = save($ctx, $T, $try);
    ok(str_contains($msg, 'Nothing was saved') && differences($before, snapshot($db)) === [], "a non-web address is refused, nothing written ($msg)");

    /* Real edits are written, and only they are. */
    $linkIds = array_column($page['people'][1]['links'], 'id');
    $try = $base;
    $try['biography'] = 'new bio';
    $try['links'][0]['url'] = 'https://example.org/moved';
    $try['links'][1]['label'] = 'now labelled';
    unset($try['links'][2]);
    $try['links'][9] = ['id' => '', 'type_id' => '901', 'url' => 'https://example.org/new', 'label' => '', 'sort_order' => 9];
    $try['aliases'][0]['name'] = 'Renamed alias';
    $try['otherid'] = [];
    $msg = save($ctx, $T, $try);
    $after = snapshot($db);
    $m = $after['tblMusicians#1'];
    ok($m['Biography'] === 'new bio' && $m['Notes'] === $before['tblMusicians#1']['Notes'], "an edited field is written ($msg)");
    $l0 = $after["tblMusicianExternalLinks#{$linkIds[0]}"]; $l1 = $after["tblMusicianExternalLinks#{$linkIds[1]}"];
    ok($l0['Url'] === 'https://example.org/moved' && (int)$l0['Verified'] === 0, 'a changed address loses its verified tick');
    ok($l1['Note'] === 'now labelled' && (int)$l1['Verified'] === 1, 'a relabelled link keeps its tick');
    ok(!isset($after["tblMusicianExternalLinks#{$linkIds[2]}"]), 'a removed link is removed');
    ok(count(array_filter($after, static fn($r) => ($r['Url'] ?? '') === 'https://example.org/new')) === 1, 'a new link is added');
    $a = $after['tblMusicianAliases#' . $page['people'][1]['aliases'][0]['Id']];
    ok($a['Name'] === 'Renamed alias' && $a['SortName'] === '1, Alias' && (int)$a['IsPrimary'] === 1 && $a['Note'] === 'a note', 'a renamed alias keeps what the panel does not show');
    ok(count(array_filter($after, static fn($r) => (int)($r['MusicianId'] ?? 0) === 1 && isset($r['IdentifierType']) && !in_array($r['IdentifierType'], ['ipi', 'isni'], true))) === 0, 'removing every other identifier removes them');
    ok(count(array_filter($after, static fn($r) => (int)($r['MusicianId'] ?? 0) === 1 && ($r['IdentifierType'] ?? '') === 'ipi')) === 1, 'and leaves IPI alone');

    /* Public page and search-engine data: only web addresses become links. */
    $db->query("INSERT INTO tblMusicianExternalLinks (MusicianId,LinkTypeId,Url,SortOrder) VALUES (1,901,'ftp://example.org/old-address',20)");
    $public = lh_page($ctx, 'alpha', '/musician/cfa')['raw']
            . lh_page($ctx, 'alpha', '/api.php', ['query' => '?page=musician&slug=cfa'])['raw'];
    ok(str_contains($public, 'ftp://example.org/old-address'), 'a stored non-web address is still shown as text');
    ok(!preg_match('/href="ftp:/i', $public), 'and is never a link');
    /* The structured data, read as JSON whatever its spacing. */
    preg_match_all('/<script type="application\/ld\+json"[^>]*>(.*?)<\/script>/s', $public, $ld);
    $sameAs = [];
    foreach ($ld[1] as $json) { $sameAs = array_merge($sameAs, (array)(json_decode($json, true)['sameAs'] ?? [])); }
    ok(in_array('https://example.org/moved', $sameAs, true), 'web addresses are still in sameAs');
    ok(preg_grep('/^ftp:/i', $sameAs) === [], 'and the non-web address is left out of it');
} finally {
    lh_stop($ctx);
}

echo "$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
