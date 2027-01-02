<?php

declare(strict_types=1);

/**
 * test-room-keep.php — "may this answer be kept on the device?" (#2613, D-266)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: proves the site says "do not keep this" exactly when a church's room pass is what opens the songs,
 * on every route that sends songs or files, and that the answers about the person ignore the pass.
 *
 * Sections 4 and 5 need a real database (IHYMNS_TEST_DSN); without one they are reported NOT RUN.
 */

$root = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = __FILE__;
require_once $root . '/includes/room_keep.php';

$fail = 0;
function t(string $name, bool $ok): void { global $fail; echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . "\n"; if (!$ok) { $fail++; } }

echo "1. the whole table\n";
$bad = [];
foreach ([false, true] as $pass) { foreach ([false, true] as $failed) { foreach ([false, true] as $church) {
foreach ([false, true] as $pdOn) { foreach ([false, true] as $pdRestricted) { foreach ([false, true] as $lockOn) { foreach ([false, true] as $opens) {
    $f = ['pass' => $pass, 'failed' => $failed, 'churchLicensed' => $church, 'pdRuleOn' => $pdOn,
          'pdRestricted' => $pdRestricted, 'lockOn' => $lockOn, 'lockOpens' => $opens];
    $want = !$pass ? null : (($failed || ($church && (($pdOn && $pdRestricted) || ($lockOn && !$opens)))) ? 'no' : 'yes');
    if (roomKeepDecide($f) !== $want) { $bad[] = json_encode($f); }
}}}}}}}
t('all 128 combinations: ' . count($bad) . ' wrong ' . ($bad[0] ?? ''), $bad === []);
t('a pass and nothing else known => no', roomKeepDecide(['pass' => true]) === 'no');
$open = ['pass' => true, 'failed' => false, 'churchLicensed' => true, 'pdRuleOn' => false, 'pdRestricted' => false, 'lockOn' => false, 'lockOpens' => false];
t('a file or a song rule that refuses the person without the pass => no', roomKeepDecide($open) === 'yes'
    && roomKeepDecide($open + ['passOpens' => true]) === 'no'
    && roomKeepDecide(['passOpens' => true, 'churchLicensed' => false] + $open) === 'no');

echo "2. never throws\n";
$threw = false;
try {
    roomKeepSend(null);
    $_COOKIE['ihymns_sf_presence_token'] = str_repeat('a', 43);
    @roomKeepSend(5);
    @roomKeepSignedInUserId();
} catch (\Throwable $e) { $threw = true; }
unset($_COOKIE['ihymns_sf_presence_token']);
t('roomKeepSend and the sign-in reader swallow every error', $threw === false);

echo "3. wiring, read from the tree\n";
$code = static fn(string $p): string => (string)preg_replace('~/\*.*?\*/|^\s*//[^\n]*~ms', '', (string)file_get_contents($root . '/' . $p));
/* Each entry file, and the line that shows the person is known before the call. */
$entries = [
    'api.php'         => 'getAuthenticatedUser()',
    'index.php'       => 'roomKeepSignedInUserId()',
    'song-media.php'  => '_songMedia_resolveViewer();',
    'audio-media.php' => '_audioMedia_resolveUserId()',
    'og-image.php'    => 'roomKeepSignedInUserId()',
];
foreach ($entries as $file => $who) {
    $src = $code($file);
    $call = strpos($src, 'roomKeepSend(');
    $known = $call === false ? false : strpos(substr($src, 0, $call + 160), $who);
    t("$file calls roomKeepSend, once the person is known", $call !== false && $known !== false);
}
/* The five files that read the room pass cookie themselves are all on that list (api.php reads it for the others). */
$readers = [];
foreach (glob($root . '/*.php') ?: [] as $path) {
    if (str_contains($code(basename($path)), 'ihymns_sf_presence_token')) { $readers[] = basename($path); }
}
t('every top-level script that reads the room pass is covered: ' . implode(', ', $readers),
    $readers !== [] && array_diff($readers, array_keys($entries)) === []);
$core = $code('includes/room_keep.php');
t('the two rules are asked, not copied', str_contains($core, 'pdScopeViewerState(') && str_contains($core, 'accessViewerContext(')
    && str_contains($core, 'pdScopePresenceLicensed(')
    && !preg_match('/CanViewCopyrighted|tblLiveFollowSessions|tblContentRestrictions|tblOrganisationLicences/', $core));
$api = $code('api.php');
$blind = strpos($api, "pdScopeState('roomBlind', true)");
$first = strpos($api, 'if (pdScopeRuleOn())');
t('api.php sets the room-blind flag before its first scope check', $blind !== false && $first !== false && $blind < $first);
t('the blind list', ROOM_BLIND_ACTIONS === ['app_status', 'auth_me', 'song_history']);

require_once __DIR__ . '/lib/live_http_harness.php';
putenv('LH_AUDIO_KEY=' . str_repeat('k', 32));   /* section 6: signed audio links */
$ctx = lh_boot('ihymns_t_room_keep');
if ($ctx === null) {
    echo "  SKIP (NOT RUN): sections 4 and 5, no IHYMNS_TEST_DSN or database unreachable.\n";
} else {
    try {
        $tokens = lh_seed($ctx);
        $db = $ctx['db'];
        require_once $root . '/includes/lyric_lines_sync.php';
        lyricLinesWriteComponents($db, 'CP-2', [['type' => 'verse', 'number' => 1, 'lines' => ['Zebrawords one']]]);
        $setting = static function (string $key, string $value) use ($db): void {
            $st = $db->prepare('INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES (?, ?) ON DUPLICATE KEY UPDATE SettingValue = VALUES(SettingValue)');
            $st->bind_param('ss', $key, $value); $st->execute(); $st->close();
        };
        $pass = str_repeat('p', 43);
        $db->query("INSERT INTO tblOrganisationLicences (OrganisationId, LicenceType, LicenceNumber) VALUES (1, 'ccli', '123456')");
        $db->query("INSERT INTO tblLiveFollowSessions (Id, SessionCode, SessionKind, OrgId, Channel, IsActive, StartedAt, LastHeartbeatAt)
                    VALUES (1, 'ABC123', 'service', 1, 'production', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $db->query("INSERT INTO tblServicePresence (SessionId, Channel, PresenceDeviceId, PresenceToken, IsActive, JoinedAt, LastSeenAt, ExpiresAt)
                    VALUES (1, 'production', 'device-1', '$pass', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 1 HOUR)");
        $db->query("UPDATE tblAccessTiers SET CanViewLyrics = 1, CanViewCopyrighted = 0 WHERE Name IN ('free', 'public')");
        $db->query("UPDATE tblAccessTiers SET CanViewLyrics = 1, CanViewCopyrighted = 1 WHERE Name = 'premium'");
        $db->query("UPDATE tblUsers SET AccessTier = 'premium' WHERE Id = 2");
        $db->query('DELETE FROM tblOrganisationMembers WHERE UserId = 2');

        /* A request with a room pass and, optionally, the browser's sign-in cookie. */
        $get = static function (string $path, ?string $signedIn = null, ?string $token = null) use ($ctx, $pass): array {
            $headers = [];
            $cookie = 'ihymns_sf_presence_token=' . ($token ?? $pass) . ($signedIn !== null ? "; ihymns_auth=$signedIn" : '');
            $ch = curl_init($ctx['servers']['production'] . $path);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIE => $cookie,
                CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest', 'X-Test-Remote-Addr: 10.0.0.9'],
                CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$headers): int {
                    if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $headers[strtolower(trim($k))] = trim($v); }
                    return strlen($line);
                }]);
            $raw = (string)curl_exec($ch);
            return ['raw' => $raw, 'data' => json_decode($raw, true) ?: [], 'headers' => $headers,
                    'keep' => $headers['x-ihymns-keep'] ?? null, 'cache' => $headers['cache-control'] ?? ''];
        };
        $songRoutes = ['/api.php?action=song_detail&id=CP-2', '/api.php?page=song&id=CP-2', '/api.php?action=songs_index', '/song/CP-2', '/og-image.php?song=CP-2'];
        $expect = static function (string $label, ?string $want, ?string $signedIn = null) use ($songRoutes, $get): void {
            $wrong = [];
            foreach ($songRoutes as $path) {
                $r = $get($path, $signedIn);
                if ($r['keep'] !== $want) { $wrong[] = "$path said " . var_export($r['keep'], true); }
                if ($want === 'no' && $r['cache'] !== 'private, no-store') { $wrong[] = "$path Cache-Control: {$r['cache']}"; }
            }
            t("$label" . ($wrong ? ': ' . implode('; ', $wrong) : ''), $wrong === []);
        };

        echo "4. each route says what may be kept\n";
        $setting('pd_scope_channels', 'none');
        $setting('content_gating_channels', 'none');
        $expect('no rule in force: yes', 'yes');
        $setting('content_gating_channels', 'production');
        $expect('content lock on, signed out follower: no, and never stored', 'no');
        $expect('content lock on, signed in with the right of their own: yes', 'yes', $tokens['token2']);
        $setting('content_gating_channels', 'none');
        $setting('pd_scope_channels', 'production');
        $expect('public-domain rule on, signed out follower: no', 'no');
        $expect('public-domain rule on, licensed person: yes', 'yes', $tokens['token2']);
        t('a request with no pass has no header', !isset(lh_call($ctx, 'production', 'song_detail', ['query' => '&id=CP-2'])['headers']['x-ihymns-keep']));
        $db->query('ALTER TABLE tblOrganisationLicences RENAME COLUMN LicenceNumber TO LicenceNumberX');
        try {
            t('the church licence cannot be read: no', $get('/api.php?action=song_detail&id=CP-2')['keep'] === 'no');
        } finally {
            $db->query('ALTER TABLE tblOrganisationLicences RENAME COLUMN LicenceNumberX TO LicenceNumber');
        }

        echo "5. answers about the person ignore the pass\n";
        foreach (ROOM_BLIND_ACTIONS as $action) {
            $r = $get("/api.php?action=$action");
            t("$action: no keep header", $r['keep'] === null);
        }
        t('app_status gives the person\'s own word', ($get('/api.php?action=app_status')['data']['contentScope'] ?? null) === 'public-domain');
        /* auth_me needs a sign-in, so it is asked by a signed-in follower with no right of their own. */
        $db->query("UPDATE tblUsers SET AccessTier = 'free' WHERE Id = 2");
        t('auth_me gives the person\'s own word', ($get('/api.php?action=auth_me', $tokens['token2'])['data']['contentScope'] ?? null) === 'public-domain');
        t('while the same person\'s song answer still rides the pass, and is not kept', $get('/api.php?action=song_detail&id=CP-2', $tokens['token2'])['keep'] === 'no');
        $db->query("UPDATE tblUsers SET AccessTier = 'premium' WHERE Id = 2");

        echo "6. what the pass opens beyond the right to view copyrighted words\n";
        $db->query("INSERT INTO tblSongMedia (Id, SongId, Kind, StorageBackend, FileName, MimeType, SizeBytes, Sha256, Content)
                    VALUES (1, 'CP-2', 'audio', 'database', 'a.mp3', 'audio/mpeg', 3, REPEAT('a', 64), 'abc')");
        $audioDir = $root . '/data/audio';
        $madeDirs = [];
        foreach ([$root . '/data', $audioDir] as $d) { if (!is_dir($d)) { mkdir($d); array_unshift($madeDirs, $d); } }
        $madeFile = !is_file("$audioDir/CP-2.mp3");
        if ($madeFile) { file_put_contents("$audioDir/CP-2.mp3", 'abc'); }
        try {
            $exp = time() + 600;
            $signed = "/audio-media.php?id=CP-2&exp=$exp&sig=" . hash_hmac('sha256', "CP-2|$exp", str_repeat('k', 32));
            $file = static function (string $label, string $path, string $want, ?string $signedIn = null) use ($get): void {
                $r = $get($path, $signedIn);
                $ok = $r['raw'] === 'abc' && $r['keep'] === $want && ($want !== 'no' || $r['cache'] === 'private, no-store');
                t($label . ($ok ? '' : ': sent ' . var_export($r['raw'], true) . ', said ' . var_export($r['keep'], true) . ", {$r['cache']}"), $ok);
            };
            $rule = static function (bool $on) use ($db): void {
                $db->query('DELETE FROM tblContentRestrictions');
                if ($on) {
                    $db->query("INSERT INTO tblContentRestrictions (EntityType, EntityId, RestrictionType, TargetType, TargetId) VALUES ('song', 'CP-2', 'require_licence', 'licence_type', 'ccli')");
                }
            };
            $media = '/song-media.php?id=1';
            $setting('pd_scope_channels', 'none');
            $setting('content_gating_channels', 'production');
            $db->query("UPDATE tblAccessTiers SET CanViewCopyrighted = 1, CanPlayAudio = 1 WHERE Name = 'premium'");

            $rule(false);
            $file('no rule, a level with audio: the file may be kept', $media, 'yes', $tokens['token2']);
            $db->query("UPDATE tblAccessTiers SET CanViewCopyrighted = 1, CanPlayAudio = 0 WHERE Name = 'free'");
            $db->query("UPDATE tblUsers SET AccessTier = 'free' WHERE Id = 2");
            $expect('free level, no rule: the words may still be kept', 'yes', $tokens['token2']);
            $file('A2: free level without audio: the file may not', $media, 'no', $tokens['token2']);

            $db->query("UPDATE tblUsers SET AccessTier = 'premium' WHERE Id = 2");
            $rule(true);
            $expect('A1: right to view but no licence, song needs one: the words may not be kept', 'no', $tokens['token2']);
            $file('A1: nor the audio', $media, 'no', $tokens['token2']);
            $setting('audio_signing_enabled', '1');
            $file('A1: nor the signed audio file', $signed, 'no', $tokens['token2']);
            $setting('audio_signing_enabled', '0');
            /* The whole-songbook audio list, and the signed file, for a level without audio. */
            $db->query('UPDATE tblSongs SET HasAudio = 1 WHERE SongId = \'CP-2\'');
            $list = static function (string $label, string $want, string $signedIn) use ($get): void {
                $r = $get('/api.php?action=bulk_audio&songbook=CP', $signedIn);
                $listed = count($r['data']['audio'] ?? []);
                $ok = $listed > 0 && $r['keep'] === $want && ($want !== 'no' || $r['cache'] === 'private, no-store');
                t($label . ($ok ? '' : ": $listed listed, said " . var_export($r['keep'], true) . ", {$r['cache']}"), $ok);
            };
            $rule(false);
            $db->query("UPDATE tblUsers SET AccessTier = 'free' WHERE Id = 2");
            foreach (['0' => 'signing off', '1' => 'signing on'] as $signing => $label) {
                $setting('audio_signing_enabled', (string)$signing);
                $list("free level, $label: the songbook audio list may not be kept", 'no', $tokens['token2']);
            }
            $file('free level, signing on: nor the signed audio file', $signed, 'no', $tokens['token2']);
            $expect('free level, signing on: the words still may', 'yes', $tokens['token2']);
            $db->query("UPDATE tblUsers SET AccessTier = 'premium' WHERE Id = 2");
            $list('a level with audio, signing on: the list may be kept', 'yes', $tokens['token2']);
            $file('a level with audio: and the signed file', $signed, 'yes', $tokens['token2']);
            $setting('audio_signing_enabled', '0');
            $list('a level with audio, signing off: the list may be kept', 'yes', $tokens['token2']);
            $rule(true);
            $db->query('INSERT INTO tblOrganisationMembers (UserId, OrgId) VALUES (2, 1)');
            $expect('the same rule, a person with their own licence: yes', 'yes', $tokens['token2']);
            $file('and their audio: yes', $media, 'yes', $tokens['token2']);
            $db->query('DELETE FROM tblOrganisationMembers WHERE UserId = 2');

            $setting('content_gating_channels', 'none');
            $file('A3: locking off, song needs a licence: the file may not be kept', $media, 'no');
            $rule(false);
            $file('locking off, no rule: yes', $media, 'yes');

            $setting('content_gating_channels', 'production');
            $db->query('ALTER TABLE tblContentRestrictions RENAME COLUMN RestrictionType TO RestrictionTypeX');
            try {
                t('the rules cannot be read: no', $get('/api.php?action=song_detail&id=CP-2', $tokens['token2'])['keep'] === 'no');
            } finally {
                $db->query('ALTER TABLE tblContentRestrictions RENAME COLUMN RestrictionTypeX TO RestrictionType');
            }
            $setting('content_gating_channels', 'none');
        } finally {
            if ($madeFile) { @unlink("$audioDir/CP-2.mp3"); }
            foreach ($madeDirs as $d) { @rmdir($d); }
        }

        $db->query('DELETE FROM tblOrganisationLicences');
        $db->query("UPDATE tblOrganisations SET LicenceType = '', LicenceNumber = '' WHERE Id = 1");
        $expect('a church with no licence: the pass opens nothing, yes', 'yes');
    } finally {
        lh_stop($ctx);
    }
}

echo $fail === 0 ? "\nAll room-keep assertions passed.\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
