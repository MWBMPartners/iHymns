<?php
/**
 * iHymns - on public pages only web addresses are shown as links
 *
 * ELI5: gives a song, a songbook and a work one web address and one other address in
 * a throw-away database, opens their public pages, and checks which became links.
 *
 * Needs IHYMNS_TEST_DSN; prints SKIP loudly without it.
 * USAGE: IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-public-link-addresses.php
 */
require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "FAIL: $m\n"; } }

$ctx = lh_boot('ihymns_tmus_publinks');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
lh_seed($ctx);
$db = $ctx['db'];

try {
    $db->query("INSERT INTO tblExternalLinkTypes (Id,Slug,Name,Category,AppliesTo,IsActive) VALUES (901,'t-ok','Ok site','other','song,songbook,work',1)");
    $bookId = (int)$db->query("SELECT Id FROM tblSongbooks WHERE Abbreviation='CP'")->fetch_row()[0];
    $db->query("INSERT INTO tblWorks (Id,Title,Slug) VALUES (1,'A Work','a-work')");
    foreach (['tblSongExternalLinks' => ['SongId', "'CP-1'"], 'tblSongbookExternalLinks' => ['SongbookId', $bookId],
              'tblWorkExternalLinks' => ['WorkId', 1]] as $table => [$column, $value]) {
        $db->query("INSERT INTO `{$table}` (`{$column}`,LinkTypeId,Url,SortOrder) VALUES
            ($value,901,'https://example.org/web-address',0),($value,901,'ftp://example.org/other-address',1)");
    }

    foreach ([
        'song'     => ['?page=song&id=CP-1', '/song/CP-1'],
        'songbook' => ['?page=songbook&id=CP', '/songbook/CP'],
        'work'     => ['?page=work&slug=a-work', '/work/a-work'],
    ] as $what => [$query, $path]) {
        $part = lh_page($ctx, 'alpha', '/api.php', ['query' => $query])['raw'];
        ok(str_contains($part, 'href="https://example.org/web-address"'), "$what page: the web address is a link");
        ok(str_contains($part, 'ftp://example.org/other-address'), "$what page: the other address is still shown");
        ok(!preg_match('/href="ftp:/i', $part), "$what page: and is not a link");

        $full = lh_page($ctx, 'alpha', $path)['raw'];
        preg_match_all('/<script type="application\/ld\+json"[^>]*>(.*?)<\/script>/s', $full, $ld);
        $sameAs = [];
        foreach ($ld[1] as $json) { $sameAs = array_merge($sameAs, (array)(json_decode($json, true)['sameAs'] ?? [])); }
        ok(in_array('https://example.org/web-address', $sameAs, true), "$what sameAs holds the web address");
        ok(preg_grep('/^ftp:/i', $sameAs) === [], "$what sameAs holds nothing else");
        ok(!preg_match('/href="ftp:/i', $full), "$what full page: no such link");
    }
} finally {
    lh_stop($ctx);
}
echo "public link addresses: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
