<?php

declare(strict_types=1);

/**
 * test-lock-check-failure.php — locked words stay locked for any form of a song's id, and when the check fails
 * ============================================================================
 *
 * ELI5: starts a small web server, locks one song, and asks for it by its other addresses (its short permanent
 * id, its number with extra zeros). Then it breaks the tables the lock check reads, and looks that no words
 * come out while locking is on, and that nothing changes while locking is off (decisions D-175, D-176).
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-lock-check-failure.php
 *
 * Without IHYMNS_TEST_DSN the database checks print SKIP and do NOT run.
 *
 * Mutation-proven (rule #34), each made once, seen red, put back: the typed id passed to the check on the song
 * page; the song page, contentGatingApply() and the media gate failing open again; the missing-table case
 * treated as a failure; the strip-rule and level read failures ignored.
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }

$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$ctx = lh_boot('ihymns_t_lock_check_failure');
if ($ctx === null) {
    echo "  SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n";
    exit(0);
}
try {
    $tokens = lh_seed($ctx);
    $db = $ctx['db'];
    require_once $web . '/includes/lyric_lines_sync.php';
    foreach (['CP-1', 'CP-2', 'CP-3'] as $id) {   /* every song, so a random pick always has words to hide */
        lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => ["Zebrawords $id first", "Zebrawords $id second"]]]);
    }
    $db->query("UPDATE tblSongs SET PublicId = 'ABCDEF12' WHERE SongId = 'CP-2'");
    $db->query("UPDATE tblSongs SET LyricsText = 'quaggaword', HasAudio = 1 WHERE SongId IN ('CP-1', 'CP-2')");
    $db->query("UPDATE tblAccessTiers SET CanViewLyrics = 1, CanViewCopyrighted = 1, CanPlayAudio = 1 WHERE Name = 'public'");
    $setting = static function (string $key, string $value) use ($db): void {
        $st = $db->prepare('INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES (?, ?) ON DUPLICATE KEY UPDATE SettingValue = VALUES(SettingValue)');
        $st->bind_param('ss', $key, $value); $st->execute(); $st->close();
    };
    $locking = static fn(bool $on) => $setting('content_gating_channels', $on ? 'production' : 'none');
    $call = static fn(string $action, string $q = ''): array => lh_call($ctx, 'production', $action, ['query' => $q]);
    $page = static fn(string $id): array => lh_call($ctx, 'production', '', ['query' => "&page=song&id=$id"]);
    $hasWords = static fn(array $r): bool => str_contains($r['raw'], 'Zebrawords');
    $setting('pd_scope_channels', 'none');

    echo "1. a rule for one song holds whatever form of its id is used\n";
    $locking(true);
    ok($hasWords($page('CP-2')) && $hasWords($page('ABCDEF12')) && $hasWords($page('CP-0002')), 'without a rule all three forms show the words');
    $db->query("INSERT INTO tblContentRestrictions (EntityType, EntityId, RestrictionType, TargetType, TargetId, Effect) VALUES ('song', 'CP-2', 'require_licence', 'licence_type', 'ccli', 'deny')");
    foreach (['CP-2', 'ABCDEF12', 'CP-0002'] as $form) {
        $r = $page($form);
        ok($r['status'] === 200 && !$hasWords($r), "song page as $form: no words");
        ok(!$hasWords($call('song_detail', "&id=$form")), "song_detail as $form: no words");
        $a = $call('content_access', "&entity_type=song&entity_id=$form");
        ok(($a['data']['allowed'] ?? null) === false, "content_access as $form: refused");
    }
    $db->query('DELETE FROM tblContentRestrictions');

    /* Each entry: what is broken, the SQL that breaks it, the SQL that mends it. */
    $breaks = [
        'the rules table' => ['ALTER TABLE tblContentRestrictions RENAME COLUMN EntityType TO EntityTypeX',
            'ALTER TABLE tblContentRestrictions RENAME COLUMN EntityTypeX TO EntityType'],
        'the access levels' => ['ALTER TABLE tblAccessTiers CHANGE CanViewCopyrighted CanViewCopyrightedX TINYINT(1) NOT NULL DEFAULT 0',
            'ALTER TABLE tblAccessTiers CHANGE CanViewCopyrightedX CanViewCopyrighted TINYINT(1) NOT NULL DEFAULT 0'],
        'the strip rules' => ['ALTER TABLE tblGatingRules CHANGE ParamsJson ParamsJsonX JSON NULL',
            'ALTER TABLE tblGatingRules CHANGE ParamsJsonX ParamsJson JSON NULL'],
    ];
    $setting('feature_gating_rules_enabled', '1');
    $n = 2;
    foreach ($breaks as $what => [$break, $mend]) {
        echo $n++ . ". a failed check ($what) hides the words while locking is on\n";
        $db->query($break);
        try {
            $locking(true);
            /* The website page and the audio list never apply strip rules (follow-up issue), so a failed read of
               them says nothing about those two. */
            $strip = $what === 'the strip rules';
            if (!$strip) {
                $r = $page('CP-2');
                /* 503, so no copy of this page can be stored over a saved one (the worker stores only OK replies). */
                ok($r['status'] === 503 && !$hasWords($r) && str_contains($r['headers']['cache-control'] ?? '', 'no-store'), 'song page: no words, never stored');
            }
            foreach (['song_detail', 'song_data'] as $action) {
                $r = $call($action, '&id=CP-2');
                ok($r['status'] === 200 && !$hasWords($r) && ($r['data']['song']['restrictionReason'] ?? '') === 'check_failed', $action);
            }
            $r = $call('random', '&songbook=CP');
            ok($r['status'] === 200 && !$hasWords($r) && !empty($r['data']['song']['contentRestricted']), 'random');
            $r = $call('offline_songs', '&songbook=CP&ids=CP-2');
            ok(!$hasWords($r) && ($r['data']['results'][0]['status'] ?? '') === 'check_failed', 'offline download: not sent, and not a reason to delete a saved copy');
            if (!$strip) {
                $r = $call('bulk_songs', '&songbook=CP');
                ok(!$hasWords($r), 'whole-book download');
                $r = $call('bulk_audio', '&songbook=CP');
                ok(($r['data']['audio'] ?? null) === [], 'offline audio list is empty');
            }
            $r = $call('search', '&lyrics=1&q=quaggaword');
            ok(!str_contains($r['raw'], 'CP-2'), 'search does not look in the words');
            ok(!str_contains(lh_page($ctx, 'production', '/song/CP-2')['raw'], 'Zebrawords'), 'page head preview');

            $locking(false);
            ok($hasWords($page('CP-2')) && $hasWords($call('song_detail', '&id=CP-2')) && $hasWords($call('random', '&songbook=CP'))
                && count($call('bulk_audio', '&songbook=CP')['data']['audio'] ?? []) === 2, 'with locking off nothing is hidden');
        } finally {
            $db->query($mend);
        }
    }

    echo "4b. a strip rule on an ability an administrator made: its failed read hides the words too\n";
    $db->query("INSERT INTO tblGatingCapabilities (CapKey, Label, DefaultValue, Enabled) VALUES ('CanSeeExtra', 'Extra', 0, 1)");
    $db->query("INSERT INTO tblGatingRules (CapKey, BehaviorKind, ParamsJson, Enabled) VALUES ('CanSeeExtra', 'strip_payload_keys', '{\"keys\":[\"components\"]}', 1)");
    $locking(true);
    $r = $call('song_detail', '&id=CP-2');
    ok($r['status'] === 200 && !$hasWords($r), 'healthy: the rule strips the words');
    $db->query('ALTER TABLE tblGatingCapabilities RENAME COLUMN Label TO LabelX');
    try {
        $r = $call('song_detail', '&id=CP-2');
        ok(!$hasWords($r) && ($r['data']['song']['restrictionReason'] ?? '') === 'check_failed', 'song_detail: ability list unreadable, no words');
    } finally {
        $db->query('ALTER TABLE tblGatingCapabilities RENAME COLUMN LabelX TO Label');
    }
    $db->query('DELETE FROM tblGatingRules');
    $db->query('DELETE FROM tblGatingCapabilities');

    echo "4c. a church licence that cannot be read is a failed check, not a refusal\n";
    $db->query('INSERT INTO tblOrganisationMembers (UserId, OrgId) VALUES (2, 1)');
    $db->query('UPDATE tblAccessTiers SET CanViewLyrics = 1, CanViewCopyrighted = 1, CanOfflineSave = 1');
    $db->query("INSERT INTO tblOrganisationLicences (OrganisationId, LicenceType, LicenceNumber) VALUES (1, 'ccli', '123456')");
    $db->query("INSERT INTO tblContentRestrictions (EntityType, EntityId, RestrictionType, TargetType, TargetId, Effect) VALUES ('song', 'CP-2', 'require_licence', 'licence_type', 'ccli', 'deny')");
    $member = static fn(string $action, string $q): array => lh_call($ctx, 'production', $action, ['query' => $q, 'bearer' => $tokens['token2']]);
    $r = $member('offline_songs', '&songbook=CP&ids=CP-2');
    ok(($r['data']['results'][0]['status'] ?? '') === 'ok' && $hasWords($r), 'healthy: the member may save the song');
    /* Two different reads: the level (ExpiresAt breaks both) and the licence list alone (only it reads the number). */
    foreach (['ExpiresAt', 'LicenceNumber'] as $column) {
        $db->query("ALTER TABLE tblOrganisationLicences RENAME COLUMN $column TO {$column}X");
        try {
            $r = $member('offline_songs', '&songbook=CP&ids=CP-2');
            ok(!$hasWords($r) && ($r['data']['results'][0]['status'] ?? '') === 'check_failed', "offline download ($column unreadable): check_failed, so the saved copy stays");
            $r = $member('song_detail', '&id=CP-2');
            ok(($r['data']['song']['restrictionReason'] ?? '') === 'check_failed', "song_detail ($column unreadable) says check_failed");
        } finally {
            $db->query("ALTER TABLE tblOrganisationLicences RENAME COLUMN {$column}X TO $column");
        }
    }
    $db->query('DELETE FROM tblContentRestrictions');

    echo "4d. the worker stores a fetched song page only when the reply is OK\n";
    $sw = (string)file_get_contents($web . '/service-worker.js.php');
    preg_match_all('/const (\w+) = await fetch\((?:url|event\.data\.url)[^\n]*\n(.{0,600}?)\.put\(/s', $sw, $m, PREG_SET_ORDER);
    $unchecked = array_filter($m, static fn(array $h): bool => !preg_match('/\b' . $h[1] . '\.(ok\b|status === 200)/', $h[2]));
    ok(count($m) >= 3 && $unchecked === [], count($m) . ' fetch-then-store places, ' . count($unchecked) . ' without an OK check');

    echo "5. a table that has not been created is not a failure\n";
    $locking(true);
    $db->query('RENAME TABLE tblContentRestrictions TO tblContentRestrictionsAway');
    try {
        ok($hasWords($page('CP-2')) && $hasWords($call('song_detail', '&id=CP-2')), 'no rules table: no rules');
        ok(str_contains($call('search', '&lyrics=1&q=quaggaword')['raw'], 'CP-2'), 'and search still reads the words');
    } finally {
        $db->query('RENAME TABLE tblContentRestrictionsAway TO tblContentRestrictions');
    }

    echo "6. files: a failed check refuses them\n";
    $locking(true);
    require_once $web . '/includes/content_gating.php';
    require_once $web . '/includes/access_context.php';
    require_once $web . '/includes/access_resolver.php';
    $GLOBALS['_mysqliConnection'] = $db;
    $_SERVER['HTTP_HOST'] = 'ihymns.app';
    /* A premium member: the built-in fallback levels would let them hear it, so only the noted failure refuses. */
    $db->query("UPDATE tblUsers SET AccessTier = 'premium' WHERE Id = 2");
    $db->query($breaks['the access levels'][0]);
    try {
        ok(contentGatingMediaAllowed('audio', 2) === false, 'a song file is not handed out');
    } finally {
        $db->query($breaks['the access levels'][1]);
    }
} finally {
    lh_stop($ctx);
}
echo "lock check failure: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
