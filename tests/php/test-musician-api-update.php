<?php
/**
 * iHymns - the API updates a musician without losing what it was not sent (#2582)
 *
 * ELI5: puts a musician with something in every list into a throw-away database, then
 * asks the API (both action names) and the web form to change one thing at a time, and
 * to swap values round, and checks that nothing else moved.
 *
 * Needs IHYMNS_TEST_DSN; prints SKIP loudly without it.
 * USAGE: IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-musician-api-update.php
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

$ctx = lh_boot('ihymns_tmus_apiupd');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
$T = seedAdmin($ctx)['token'];
$db = $ctx['db'];

function snap(\mysqli $db): array
{
    $out = [];
    foreach (['tblMusicians', 'tblMusicianExternalLinks', 'tblMusicianIdentifiers', 'tblMusicianAliases'] as $t) {
        foreach ($db->query("SELECT * FROM `{$t}` ORDER BY Id")->fetch_all(MYSQLI_ASSOC) as $r) {
            unset($r['UpdatedAt']);
            $out[$t][(int)$r['Id']] = $r;
        }
    }
    return $out;
}

function api(array $body, string $action = 'admin_musician_update'): array
{
    global $ctx, $T;
    return lh_call($ctx, 'alpha', $action, ['bearer' => $T, 'body' => $body]);
}

try {
    $db->query("INSERT INTO tblMusicians (Id,Name,Slug,Notes,Biography,Type,IsGroup,IsSpecialCase,BirthDate,BirthDatePrecision,DeathDate,DeathDatePrecision) VALUES
        (1,'Ann Person','ann','note','bio','person',0,0,'1500-01-01','year','1600-03-01','month'),
        (2,'Moses','moses',NULL,NULL,'character',0,1,NULL,NULL,NULL,NULL),
        (3,'Hill Band','hill',NULL,NULL,'orchestra',1,0,NULL,NULL,NULL,NULL)");
    $db->query("INSERT INTO tblExternalLinkTypes (Id,Slug,Name,Category,AppliesTo,IsActive) VALUES (901,'t-ok','Ok site','other','person',1),(902,'t-off','Switched off','other','person',0)");
    $db->query("INSERT INTO tblMusicianExternalLinks (Id,MusicianId,LinkTypeId,Url,SortOrder,Verified) VALUES (11,1,901,'https://example.org/a',0,1),(12,1,902,'https://example.org/b',1,1)");
    $db->query("INSERT INTO tblMusicianIdentifiers (Id,MusicianId,IdentifierType,IdentifierValue,NameUsed,Notes) VALUES (21,1,'ipi','111','n1','x'),(22,1,'ipi','222','n2',NULL),(23,1,'viaf','12345','v',NULL)");
    $db->query("INSERT INTO tblMusicianAliases (Id,MusicianId,Name,SortName,Type,IsPrimary,SortOrder) VALUES (31,1,'Alpha','A','legal',1,0),(32,1,'Beta','B','artist',0,1),(33,1,'Gamma','G','artist',0,2)");
    $start = snap($db);

    /* Only what is sent is changed, under both action names. */
    foreach (['admin_musician_update', 'admin_credit_person_update'] as $action) {
        $r = api(['id' => 1, 'name' => 'Ann Person', 'notes' => "note $action"], $action);
        ok($r['status'] === 200 && ($r['data']['fields_changed'] ?? null) === ['Notes'], "$action: one field changed ({$r['status']} " . json_encode($r['data']) . ')');
        $now = snap($db);
        $db->query("UPDATE tblMusicians SET Notes='note' WHERE Id=1");
        $now['tblMusicians'][1]['Notes'] = 'note';
        ok($now === $start, "$action: everything else is kept");
    }

    $same = function (array $body, string $label) use ($db, $start): void {
        $r = api($body);
        ok($r['status'] === 200 && snap($db) === $start, "$label changes nothing ({$r['status']} " . json_encode($r['data']) . ')');
    };
    $same(['id' => 1], 'an id on its own');
    $same(['id' => 1, 'links' => null, 'ipi' => null, 'isni' => null, 'otherid' => null, 'aliases' => null], 'null lists');
    $same(['id' => 1, 'links_sent' => 1, 'aliases_sent' => 1, 'classification_sent' => 1], 'form markers over the API');
    $same(['id' => 1, 'birth_date' => '1500-01-01', 'death_date' => '1600-03-01'], 'the stored date sent back');
    $same(['id' => 2, 'is_group' => false], 'is_group false on a character');
    $same(['id' => 2, 'is_special_case' => true], 'is_special_case true on a character');
    $same(['id' => 3, 'is_special_case' => false], 'is_special_case false on an orchestra');
    $same(['id' => 3, 'is_group' => true], 'is_group true on an orchestra');
    $same(['id' => 1, 'links' => [['type' => 't-ok', 'url' => 'https://example.org/a'], ['type' => 't-off', 'url' => 'https://example.org/b']]], 'links by type name');
    $same(['id' => 1, 'links' => [['type' => 'no such kind', 'url' => 'https://example.org/a'], ['url' => 'https://example.org/b']]], 'links with an unknown or no type');

    /* Refusals: a plain sentence, 400, nothing written. */
    $refused = function (array $body, string $needle, string $label) use ($db, $start): void {
        $r = api($body);
        $e = (string)($r['data']['error'] ?? '');
        ok($r['status'] === 400 && str_contains($e, $needle) && !str_contains($e, 'Duplicate entry') && snap($db) === $start,
            "$label is refused, nothing written ({$r['status']} $e)");
    };
    $refused(['id' => 1, 'notes' => ['a']], 'single value', 'a list in a text field');
    $refused(['id' => 1, 'links' => 'none'], 'must be a list', 'text where a list belongs');
    $refused(['id' => 1, 'aliases' => [['name' => ['a']]]], 'must be a list', 'a list inside a row');
    $refused(['id' => 1, 'aliases' => [['nom' => 'Alpha']]], 'must be a list', 'a row with no name key');
    $refused(['id' => 1, 'name' => 'Other Name'], 'Rename', 'a changed name');
    $refused(['id' => 1, 'notes' => 'z', 'aliases' => [['id' => 31, 'name' => 'Beta'], ['id' => 32, 'name' => 'Beta']]], 'listed twice', 'two aliases renamed alike');
    $refused(['id' => 1, 'aliases' => [['id' => 31, 'name' => 'Alpha'], ['id' => 32, 'name' => 'ALPHA'], ['id' => 33, 'name' => 'Gamma']]], 'listed twice', 'an alias renamed to match another');
    $refused(['id' => 1, 'ipi' => [['id' => 21, 'number' => '222'], ['id' => 22, 'number' => '222']]], 'listed twice', 'two IPI numbers alike');
    $refused(['id' => 1, 'ipi' => [['number' => '999'], ['number' => '999']]], 'listed twice', 'the same new IPI twice');
    $r = api(['id' => 99999, 'notes' => 'x']);
    ok($r['status'] === 404, "an unknown id is a 404 ({$r['status']})");

    /* Swaps and chains keep each row's id and other columns. */
    $r = api(['id' => 1, 'ipi' => [['id' => 21, 'number' => '222'], ['id' => 22, 'number' => '111']],
        'aliases' => [['id' => 31, 'name' => 'Beta'], ['id' => 32, 'name' => 'Alpha'], ['id' => 33, 'name' => 'Gamma']]]);
    $n = snap($db);
    ok($r['status'] === 200, "swaps are saved ({$r['status']} " . json_encode($r['data']) . ')');
    ok($n['tblMusicianIdentifiers'][21]['IdentifierValue'] === '222' && $n['tblMusicianIdentifiers'][21]['NameUsed'] === 'n1'
        && $n['tblMusicianIdentifiers'][22]['IdentifierValue'] === '111' && $n['tblMusicianIdentifiers'][22]['NameUsed'] === 'n2'
        && count($n['tblMusicianIdentifiers']) === 3, 'IPI numbers swapped in place');
    ok($n['tblMusicianAliases'][31]['Name'] === 'Beta' && $n['tblMusicianAliases'][31]['SortName'] === 'A'
        && $n['tblMusicianAliases'][32]['Name'] === 'Alpha' && $n['tblMusicianAliases'][32]['SortName'] === 'B', 'alias names swapped in place');
    /* A chain: 31 takes 32's name while 32 takes a new one; 33 takes the name freed by 31. */
    $r = api(['id' => 1, 'aliases' => [['id' => 31, 'name' => 'Alpha'], ['id' => 32, 'name' => 'Delta'], ['id' => 33, 'name' => 'Beta']]]);
    $a = snap($db)['tblMusicianAliases'];
    ok($r['status'] === 200 && [$a[31]['Name'], $a[32]['Name'], $a[33]['Name']] === ['Alpha', 'Delta', 'Beta']
        && [$a[31]['SortName'], $a[32]['SortName'], $a[33]['SortName']] === ['A', 'B', 'G'], "an alias chain is saved ({$r['status']} " . json_encode($r['data']) . ')');

    /* Sent lists are the whole list; links by type name are added. */
    $r = api(['id' => 1, 'aliases' => [], 'links' => [['id' => 11, 'url' => 'https://example.org/a'], ['type' => 't-ok', 'url' => 'https://example.org/new']]]);
    $n = snap($db);
    ok($r['status'] === 200 && !isset($n['tblMusicianAliases']), '[] removes every alias');
    ok(array_column($n['tblMusicianExternalLinks'], 'Url') === ['https://example.org/a', 'https://example.org/new']
        && (int)$n['tblMusicianExternalLinks'][11]['Verified'] === 1 && count($n['tblMusicianIdentifiers']) === 3, 'links follow the sent list, identifiers are kept');
    $r = api(['id' => 2, 'is_group' => true]);
    ok($r['status'] === 200 && snap($db)['tblMusicians'][2]['Type'] === 'group', 'is_group true alone makes a group');
    $r = api(['id' => 1, 'death_date' => '1601']);
    ok($r['status'] === 200 && in_array('DeathDate', $r['data']['fields_changed'] ?? [], true), 'a changed death date is reported');
} finally {
    lh_stop($ctx);
}
echo "api musician update: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
