<?php

declare(strict_types=1);

/**
 * iHymns — the clean-up of stored titles, with a real database (#2544, #2295)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: puts some untidy titles in a throwaway database, then lists, changes,
 * keeps and undoes them through the admin page and the API, and reads the
 * database to see what really happened. Plan:
 * docs/plans/title-case-song-titles.md section 4.
 *
 * Needs IHYMNS_TEST_DSN. Without it, says NOT RUN.
 *   php tests/php/test-title-case-cleanup-db.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $ok, mixed $detail = ''): void
{
    global $fail, $pass;
    if ($ok) { $pass++; echo "  PASS  {$label}\n"; return; }
    $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : ' - ' . (is_string($detail) ? $detail : json_encode($detail))) . "\n";
}

$ctx = lh_boot('ihymns_t2544_tidy_' . getmypid());
if ($ctx === null) {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });

$tokens = lh_seed($ctx);
$token = $tokens['token'];       /* an admin */
$plain = $tokens['token2'];      /* an ordinary user */
$db = $ctx['db'];

function one(\mysqli $db, string $sql): ?string
{
    $row = $db->query($sql)->fetch_row();
    return $row === null ? null : (string)$row[0];
}
function titleOf(\mysqli $db, string $id): ?string { return one($db, "SELECT Title FROM tblSongs WHERE SongId = '{$id}'"); }

$db->query("INSERT INTO tblSongbooks (Abbreviation, Name) VALUES ('TB', 'Second Book')");
$add = $db->prepare('INSERT INTO tblSongs (SongId, SongbookAbbr, Number, Title, Language, TitleAsTyped) VALUES (?, ?, ?, ?, ?, ?)');
foreach ([
    ['CP-10', 'CP', 10, 'AMAZING GRACE', 'en', 0],
    ['CP-11', 'CP', 11, 'the old rugged cross', 'en', 0],
    ['CP-12', 'CP', 12, 'MCDONALD\'S HYMN', 'en', 0],
    ['CP-13', 'CP', 13, 'still', 'en', 0],
    ['CP-14', 'CP', 14, 'dios es amor', 'es', 0],
    ['CP-15', 'CP', 15, 'kept AS typed', 'en', 1],
    ['CP-16', 'CP', 16, 'HOW GREAT', 'de', 0],
    ['TB-1', 'TB', 1, 'ANOTHER BOOK TITLE', 'en', 0],
    ['TB-2', 'TB', 2, 'grace and mercy', 'und', 0],
    ['TB-3', 'TB', 3, 'PEACE AND REST', '', 0],
    ['TB-4', 'TB', 4, 'lamm gottes', 'de', 0],
    ['TB-5', 'TB', 5, 'lamb of god', 'en', 0],
    ['TB-6', 'TB', 6, 'cordero de dios', 'es', 0],
] as $song) {
    $add->bind_param('ssissi', $song[0], $song[1], $song[2], $song[3], $song[4], $song[5]);
    $add->execute();
}
$add->close();
$db->query("INSERT INTO tblSongAlternativeTitles (SongId, Title) VALUES ('CP-10', 'SWEET SOUND')");
$alt = (int)$db->insert_id;
$db->query("INSERT INTO tblWorks (Title, Slug) VALUES ('THE OLD HUNDREDTH', 'old-hundredth')");
$work = (int)$db->insert_id;
/** A work holding the given songs; returns nothing. */
$workOf = static function (string $title, array $songIds) use ($db): void {
    static $n = 0;
    $n++;
    $db->query("INSERT INTO tblWorks (Title, Slug) VALUES ('{$title}', 'd233-{$n}')");
    $id = (int)$db->insert_id;
    foreach ($songIds as $s) { $db->query("INSERT INTO tblWorkSongs (WorkId, SongId) VALUES ({$id}, '{$s}')"); }
};
$workOf('grace and mercy work', ['TB-2', 'TB-3']);
$workOf('a mixed work', ['TB-5', 'TB-6']);

$get = static fn(string $bearer, string $q = ''): array => lh_call($ctx, 'alpha', 'admin_title_cleanup', ['bearer' => $bearer, 'query' => $q]);
$post = static fn(string $action, array $body, ?string $bearer = null): array => lh_call($ctx, 'alpha', $action, ['bearer' => $bearer ?? $token, 'body' => $body]);

echo "The list\n";
$r = $get($token);
$rows = array_column($r['data']['titles'] ?? [], null, 'old');
chk('the list answers', $r['status'] === 200, [$r['status'], substr($r['raw'], 0, 400)]);
chk('it shows old beside new', ($rows['AMAZING GRACE']['new'] ?? null) === 'Amazing Grace', $rows);
chk('a ticked title is not listed', !isset($rows['kept AS typed']));
chk('a German title is not listed', !isset($rows['HOW GREAT']));
chk('other titles and works are listed', isset($rows['SWEET SOUND'], $rows['THE OLD HUNDREDTH']) && $rows['THE OLD HUNDREDTH']['songbook'] === 'WORKS');
chk('a clear change carries no doubt', array_key_exists('doubt', $rows['the old rugged cross'] ?? []) && $rows['the old rugged cross']['doubt'] === null, $rows['the old rugged cross'] ?? null);
chk('an all-capitals Mc name is doubtful', ($rows["MCDONALD'S HYMN"]['doubt'] ?? null) !== null);
chk('one small-letter word is doubtful', ($rows['still']['doubt'] ?? null) !== null);
chk('a title not in English is doubtful', ($rows['dios es amor']['doubt'] ?? null) !== null);
$counts = [];
foreach ($r['data']['counts'] ?? [] as $c) { $counts[$c['songbook'] . '/' . $c['language']] = $c; }
echo "No language set (D-233)\n";
chk('a song with no language set is a clear change, every word capitalised', ($rows['grace and mercy']['new'] ?? null) === 'Grace And Mercy'
    && $rows['grace and mercy']['doubt'] === null && $rows['PEACE AND REST']['doubt'] === null, $rows['grace and mercy'] ?? null);
chk('so is a work whose songs have none', array_key_exists('doubt', $rows['grace and mercy work'] ?? []) && $rows['grace and mercy work']['doubt'] === null, $rows['grace and mercy work'] ?? null);
chk('a work whose songs have different languages is still doubtful', ($rows['a mixed work']['doubt'] ?? null) !== null, $rows['a mixed work'] ?? null);
chk('counts are by songbook and language', ($counts['CP/es']['doubtful'] ?? null) === 1 && ($counts['TB/en']['clear'] ?? null) === 2, $counts);
chk('one songbook can be asked for', array_unique(array_column($get($token, '&songbook=TB')['data']['titles'] ?? [], 'songbook')) === ['TB']);
chk('an ordinary user is refused', $get($plain)['status'] === 403);
chk('listing changes nothing', titleOf($db, 'CP-10') === 'AMAZING GRACE');

echo "Changing\n";
$item = static fn(string $old): array => ['kind' => $rows[$old]['kind'], 'id' => $rows[$old]['id'], 'check' => $rows[$old]['check']];
$picked = [$item('AMAZING GRACE'), $item('the old rugged cross'), $item('SWEET SOUND'), $item('ANOTHER BOOK TITLE')];
$r = $post('admin_title_cleanup_apply', ['songbook' => 'CP', 'confirm' => 'TB', 'items' => $picked]);
chk('the wrong confirmation is 422 and changes nothing', $r['status'] === 422 && titleOf($db, 'CP-10') === 'AMAZING GRACE', [$r['status'], $r['raw']]);
chk('an ordinary user cannot change', $post('admin_title_cleanup_apply', ['songbook' => 'CP', 'confirm' => 'CP', 'items' => $picked], $plain)['status'] === 403
    && titleOf($db, 'CP-10') === 'AMAZING GRACE');
chk('an empty pick is 400', $post('admin_title_cleanup_apply', ['songbook' => 'CP', 'confirm' => 'CP', 'items' => []])['status'] === 400);
$db->query("UPDATE tblSongs SET UpdatedAt = '2020-01-01 00:00:00' WHERE SongId IN ('CP-10', 'CP-11')");
$db->query("UPDATE tblSongs SET Title = 'the old rugged cross of mine' WHERE SongId = 'CP-11'");
$r = $post('admin_title_cleanup_apply', ['songbook' => 'CP', 'confirm' => 'CP', 'items' => $picked]);
$batch = (string)($r['data']['batch'] ?? '');
chk('the picked titles change', $r['status'] === 200 && titleOf($db, 'CP-10') === 'Amazing Grace', [$r['status'], $r['raw']]);
chk('one edited since the list and one from another book are left alone', ($r['data']['changed'] ?? null) === 2 && ($r['data']['skipped'] ?? null) === 2
    && titleOf($db, 'CP-11') === 'the old rugged cross of mine' && titleOf($db, 'TB-1') === 'ANOTHER BOOK TITLE', $r['raw']);
require_once $ctx['repo'] . '/appWeb/public_html/includes/title_normalize.php';
chk('the search copy changes with it', one($db, "SELECT NormalizedTitle FROM tblSongs WHERE SongId = 'CP-10'") === ihymns_normalize_title('Amazing Grace'));
chk('the song gets a new "last updated" time', one($db, "SELECT UpdatedAt > '2021-01-01' FROM tblSongs WHERE SongId = 'CP-10'") === '1');
chk('the other title changes', one($db, "SELECT Title FROM tblSongAlternativeTitles WHERE Id = {$alt}") === 'Sweet Sound');
chk('each change is written down', one($db, "SELECT COUNT(*) FROM tblTitleCaseChanges WHERE Batch = '{$batch}'") === '2');
chk('one activity-log entry for the batch', one($db, "SELECT COUNT(*) FROM tblActivityLog WHERE Action = 'song.title_case.batch'") === '1');
chk('the batch is listed', ($get($token)['data']['batches'][0]['batch'] ?? null) === $batch);

chk('the old title is kept as the typed wording', one($db, "SELECT TitleTyped FROM tblSongs WHERE SongId = 'CP-10'") === 'AMAZING GRACE'
    && one($db, "SELECT TitleTyped FROM tblSongAlternativeTitles WHERE Id = {$alt}") === 'SWEET SOUND');
$db->query("UPDATE tblSongs SET Title = 'Abide With The Lord', TitleTyped = 'ABIDE WITH THE LORD', Language = 'en' WHERE SongId = 'TB-3'");
$rows = array_column($get($token)['data']['titles'] ?? [], null, 'old');
$post('admin_title_cleanup_apply', ['songbook' => 'TB', 'confirm' => 'TB', 'items' => [['kind' => 'song', 'id' => 'TB-3', 'check' => md5('Abide With The Lord')]]]);
chk('wording already kept for this title is not replaced', one($db, "SELECT CONCAT(Title, '|', TitleTyped) FROM tblSongs WHERE SongId = 'TB-3'") === 'Abide With the Lord|ABIDE WITH THE LORD');

echo "Keeping\n";
$r = $post('admin_title_cleanup_keep', ['items' => [$item('still')]]);
chk('keep sets the tick and changes nothing', $r['status'] === 200 && titleOf($db, 'CP-13') === 'still'
    && one($db, "SELECT TitleAsTyped FROM tblSongs WHERE SongId = 'CP-13'") === '1', $r['raw']);
chk('a kept title is not listed again', !in_array('still', array_column($get($token)['data']['titles'] ?? [], 'old'), true));

echo "Undo\n";
$db->query("UPDATE tblSongAlternativeTitles SET Title = 'Sweet sound' WHERE Id = {$alt}");
$r = $post('admin_title_cleanup_undo', ['batch' => $batch]);
chk('undo puts the title back exactly', $r['status'] === 200 && titleOf($db, 'CP-10') === 'AMAZING GRACE', [$r['status'], $r['raw']]);
chk('a title edited since the batch is left alone', ($r['data']['restored'] ?? null) === 1 && ($r['data']['leftAlone'] ?? null) === 1
    && one($db, "SELECT Title FROM tblSongAlternativeTitles WHERE Id = {$alt}") === 'Sweet sound', $r['raw']);
chk('the typed wording survives Undo', one($db, "SELECT TitleTyped FROM tblSongs WHERE SongId = 'CP-10'") === 'AMAZING GRACE');
chk('an unknown batch is 404', $post('admin_title_cleanup_undo', ['batch' => 'nope'])['status'] === 404);

echo "The page\n";
$page = static fn(array $o = []): array => lh_page($ctx, 'alpha', '/manage/data-cleanup.php', ['cookie' => $token] + $o);
$r = $page();
chk('the page shows the counts', $r['status'] === 200 && str_contains($r['raw'], 'Song titles in Title Case') && str_contains($r['raw'], '?songbook=TB'), [$r['status'], substr($r['raw'], 0, 500)]);
$r = $page(['query' => '?songbook=WORKS']);
chk('one group lists old and new', str_contains($r['raw'], 'THE OLD HUNDREDTH') && str_contains($r['raw'], 'The Old Hundredth'));
preg_match('/name="csrf_token" value="([^"]+)"/', $r['raw'], $m);
$value = 'work|' . $work . '|' . md5('THE OLD HUNDREDTH');
$r = $page(['query' => '?songbook=WORKS', 'post' => ['csrf_token' => $m[1] ?? '', 'action' => 'title_apply', 'confirm' => 'WORKS', 'items' => [$value]]]);
chk('the page changes a picked work', one($db, "SELECT Title FROM tblWorks WHERE Id = {$work}") === 'The Old Hundredth', [$r['status'], substr(strip_tags($r['raw']), 0, 600)]);
chk('and says so, with an Undo', str_contains($r['raw'], 'Changed 1 title(s).') && str_contains($r['raw'], 'value="title_undo"'));
$r = lh_page($ctx, 'alpha', '/manage/data-cleanup.php', ['cookie' => $plain]);
chk('the page refuses an ordinary user', $r['status'] === 403, $r['status']);

echo "A site that has not run the database card\n";
$db->query('DROP TABLE tblTitleCaseChanges');
$r = $get($token);
chk('the API answers 409', $r['status'] === 409 && ($r['data']['reason'] ?? null) === 'not_migrated', $r['raw']);
chk('a change answers 409 and changes nothing', $post('admin_title_cleanup_apply', ['songbook' => 'TB', 'confirm' => 'TB', 'items' => [$item('ANOTHER BOOK TITLE')]])['status'] === 409
    && titleOf($db, 'TB-1') === 'ANOTHER BOOK TITLE');
chk('the page says to run the card', str_contains($page()['raw'], 'Database setup'));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
