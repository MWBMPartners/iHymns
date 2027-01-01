<?php
/**
 * iHymns - a musician save that cannot be stored as typed is refused in plain words (#2582)
 *
 * ELI5: puts musicians into a throw-away database, sends the edit panel and the API
 * things that must not be saved, and checks that a plain sentence comes back and that
 * nothing at all changed.
 *
 * Needs IHYMNS_TEST_DSN; prints SKIP loudly without it.
 * USAGE: IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-musician-save-refusals.php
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

$ctx = lh_boot('ihymns_tmus_refusals');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
$T = seedAdmin($ctx)['token'];
$db = $ctx['db'];

function snap(\mysqli $db): string
{
    $out = [];
    foreach (['tblMusicians', 'tblMusicianExternalLinks', 'tblMusicianIdentifiers', 'tblMusicianAliases'] as $t) {
        $out[$t] = $db->query("SELECT * FROM `{$t}` ORDER BY Id")->fetch_all(MYSQLI_ASSOC);
    }
    return json_encode($out);
}

/** Send the edit panel's form; returns the alert shown on the page. */
function form(array $post, bool $marker = true): array
{
    global $ctx, $T, $csrf;
    $post = ['csrf_token' => $csrf] + $post + ($marker ? ['form_end' => '1'] : []);
    $r = lh_page($ctx, 'alpha', '/manage/musicians.php', ['cookie' => $T, 'post' => $post]);
    preg_match('/alert-(?:success|danger)[^>]*>(.*?)<\/div>/s', $r['raw'], $m);
    return ['msg' => trim(html_entity_decode(strip_tags($m[1] ?? ''), ENT_QUOTES | ENT_HTML5)), 'raw' => $r['raw']];
}

function api(array $body, string $action = 'admin_musician_update'): array
{
    global $ctx, $T;
    $r = lh_call($ctx, 'alpha', $action, ['bearer' => $T, 'body' => $body]);
    return ['status' => $r['status'], 'msg' => (string)($r['data']['error'] ?? '')];
}

/** Nothing of the database's own wording, table names or file paths. */
function plain(string $s): bool
{
    return preg_match('/tbl[A-Z]|\.php|SQL|Duplicate entry|Data too long|foreign key|Out of range|Database error/i', $s) !== 1;
}

try {
    $db->query("INSERT INTO tblPlaces (Id, Name, DisplayName) VALUES (5,'London','London')");
    $db->query("INSERT INTO tblMusicians (Id,Name,Slug,Notes,Type,BirthDate,BirthDatePrecision) VALUES (1,'Ann Person','ann','note','person','1800-01-01','year')");
    $db->query("INSERT INTO tblExternalLinkTypes (Id,Slug,Name,Category,AppliesTo,IsActive) VALUES (901,'t-ok','Ok site','other','person',1)");
    $db->query("INSERT INTO tblMusicianExternalLinks (Id,MusicianId,LinkTypeId,Url,SortOrder) VALUES (11,1,901,'https://example.org/a',4)");
    $db->query("INSERT INTO tblMusicianIdentifiers (Id,MusicianId,IdentifierType,IdentifierValue) VALUES (21,1,'isni','0000 0001 2103 2683')");
    $db->query("INSERT INTO tblMusicianAliases (Id,MusicianId,Name,Type,IsPrimary,SortOrder) VALUES (31,1,'Alpha','legal',1,3)");
    $page = lh_page($ctx, 'alpha', '/manage/musicians.php', ['cookie' => $T])['raw'];
    preg_match('/name="csrf_token" value="([^"]+)"/', $page, $c);
    $csrf = $c[1] ?? '';
    $start = snap($db);

    /* The end marker is the last field of the edit panel. */
    $from = (int)strpos($page, 'id="mus-drawer-form"');
    preg_match_all('/<(?:input|select|textarea)\b[^>]*\sname="([^"]+)"/', substr($page, $from, (int)strpos($page, '</form>', $from) - $from), $n);
    ok(end($n[1]) === 'form_end', 'form_end is the last field of the edit panel');

    /* A form with more fields than PHP reads (max_input_vars, 1,000). */
    $aliases = [];
    for ($i = 0; $i < 233; $i++) {
        $aliases[$i] = ['id' => '', 'name' => "Extra $i", 'type' => 'other', 'locale' => '', 'sort_order' => $i];
    }
    foreach (['update_person' => ['id' => 1], 'add' => ['name' => 'Big Record']] as $action => $more) {
        $r = form(['action' => $action, 'aliases_sent' => '1', 'aliases' => $aliases] + $more);
        ok(str_contains($r['msg'], 'Nothing was saved') && plain($r['msg']) && snap($db) === $start,
            "$action: a cut-off form is refused, nothing written ({$r['msg']})");
    }
    $r = form(['action' => 'update_person', 'id' => 1, 'notes' => 'changed'], false);
    ok(str_contains($r['msg'], 'Nothing was saved') && snap($db) === $start, "a form with no end marker is refused ({$r['msg']})");

    /* Refused by the panel and by the API (400), each naming the field. */
    $cases = [
        'ISNI with no digits'  => [['isni' => [['number' => 'abc']]], 'ISNI'],
        'ISNI of just an X'    => [['isni' => [['number' => 'X']]], 'ISNI'],
        'long surname'         => [['surname' => str_repeat('a', 256)], 'Surname'],
        'long place of birth'  => [['birth_place' => str_repeat('a', 256)], 'Place of birth'],
        'long disambiguation'  => [['disambiguation' => str_repeat('a', 256)], 'Disambiguation'],
        'long notes'           => [['notes' => str_repeat('a', 65536)], 'Notes'],
        'long link note'       => [['links' => [['type_id' => 901, 'url' => 'https://example.org/n', 'label' => str_repeat('a', 256)]]], 'Link note'],
        'long IPI number'      => [['ipi' => [['number' => str_repeat('1', 65)]]], 'IPI number'],
        'long alternative name' => [['aliases' => [['name' => str_repeat('a', 256)]]], 'Alternative name'],
        'long language'        => [['aliases' => [['name' => 'Zed', 'locale' => str_repeat('a', 36)]]], 'language'],
        'negative sort order'  => [['aliases' => [['name' => 'Zed', 'sort_order' => -1]]], 'sort order'],
        'unknown place id'     => [['birth_place_id' => 999999], 'Place of birth'],
        'unreadable place id'  => [['death_place_id' => 'abc'], 'Place of death'],
    ];
    foreach ($cases as $label => [$in, $needle]) {
        $r = form(['action' => 'update_person', 'id' => 1] + $in);
        ok(str_contains($r['msg'], 'Nothing was saved') && str_contains($r['msg'], $needle) && plain($r['msg']) && snap($db) === $start,
            "panel edit, $label ({$r['msg']})");
        $r = form(['action' => 'add', 'name' => 'New Person'] + $in);
        ok(str_contains($r['msg'], 'Nothing was saved') && str_contains($r['msg'], $needle) && plain($r['msg']) && snap($db) === $start,
            "panel add, $label ({$r['msg']})");
        $r = api(['id' => 1] + $in);
        ok($r['status'] === 400 && str_contains($r['msg'], $needle) && plain($r['msg']) && snap($db) === $start,
            "API update, $label ({$r['status']} {$r['msg']})");
    }
    /* The API add takes fewer fields. */
    foreach (['ISNI with no digits', 'long place of birth', 'long link note', 'long IPI number', 'long alternative name'] as $label) {
        [$in, $needle] = $cases[$label];
        $r = api(['name' => 'New Person'] + $in, 'admin_musician_add');
        ok($r['status'] === 400 && str_contains($r['msg'], $needle) && plain($r['msg']) && snap($db) === $start,
            "API add, $label ({$r['status']} {$r['msg']})");
    }
    $r = api(['id' => 1, 'isni' => [['id' => 21, 'number' => 'unknown']]]);
    ok($r['status'] === 400 && snap($db) === $start, "a stored ISNI is not replaced by one with no digits ({$r['status']} {$r['msg']})");

    /* true/false where text belongs. */
    foreach (['notes' => ['notes' => false], 'birth_date' => ['birth_date' => false],
              'note' => ['aliases' => [['id' => 31, 'name' => 'Alpha', 'note' => false]]]] as $needle => $in) {
        $r = api(['id' => 1] + $in);
        ok($r['status'] === 400 && str_contains($r['msg'], $needle) && snap($db) === $start, "false for $needle is refused ({$r['status']} {$r['msg']})");
    }

    /* Extra true/false values in a row are not text, so they are ignored. */
    $r = api(['id' => 1, 'aliases' => [['id' => 31, 'name' => 'Alpha', 'isPrimary' => true, 'is_primary' => true]],
              'links' => [['id' => 11, 'url' => 'https://example.org/a', 'verified' => true]]]);
    ok($r['status'] === 200 && snap($db) === $start, "extra true/false in a row is ignored ({$r['status']} {$r['msg']})");

    /* Keeps what is stored. */
    foreach ([
        'an unrecognised alias kind' => ['aliases' => [['id' => 31, 'name' => 'Alpha', 'type' => 'stage name']]],
        'the same kind in capitals'  => ['aliases' => [['id' => 31, 'name' => 'Alpha', 'type' => 'Legal']]],
        'null row flags'             => ['aliases' => [['id' => 31, 'name' => 'Alpha', 'sort_order' => null, 'is_primary' => null]],
                                         'links' => [['id' => 11, 'url' => 'https://example.org/a', 'sort_order' => null]]],
    ] as $label => $in) {
        $r = api(['id' => 1] + $in);
        ok($r['status'] === 200 && snap($db) === $start, "$label changes nothing ({$r['status']} {$r['msg']})");
    }
    $r = api(['id' => 1, 'aliases' => [['id' => 31, 'name' => 'Alpha', 'type' => 'NickName'], ['name' => 'Beta', 'type' => 'Artist']]]);
    $types = array_column($db->query('SELECT Type FROM tblMusicianAliases ORDER BY Id')->fetch_all(MYSQLI_ASSOC), 'Type');
    ok($r['status'] === 200 && $types === ['nickname', 'artist'], "kinds in capitals are read ({$r['status']} " . implode(',', $types) . ')');

    /* Any other database failure: its wording stays in the log. */
    $db->query("CREATE TRIGGER t_stop BEFORE UPDATE ON tblMusicians FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Data too long in tblMusicians'");
    $r = form(['action' => 'update_person', 'id' => 1, 'notes' => 'changed']);
    ok($r['msg'] !== '' && plain($r['msg']) && !str_contains($r['raw'], 'Data too long in'), "panel: no database message ({$r['msg']})");
    $r = api(['id' => 1, 'notes' => 'changed']);
    ok($r['status'] === 500 && plain($r['msg']), "API: no database message ({$r['msg']})");
} finally {
    lh_stop($ctx);
}
echo "musician save refusals: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
