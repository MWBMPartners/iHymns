<?php
/**
 * iHymns - the pretend-phones harness (#2423, phase 0)
 * ============================================================================
 * ELI5: builds a throw-away copy of the database from schema.sql, starts one small
 * web server per site (alpha and live), and gives the test simple functions to make
 * real requests to the real api.php, as the leader (signed in) or as a pretend phone
 * (not signed in, with its own network address).
 *
 * Needs IHYMNS_TEST_DSN (like the other database tests); returns null when there is
 * none so the caller prints a loud SKIP.
 */

require_once __DIR__ . '/test_server.php';

function lh_boot(string $dbName): ?array
{
    $repo = dirname(__DIR__, 3);
    $dsn = getenv('IHYMNS_TEST_DSN') ?: '';
    if ($dsn === '') { return null; }
    $h = '127.0.0.1'; $p = 3306; $u = 'root'; $w = '';
    foreach (explode(';', $dsn) as $kv) {
        [$k, $val] = array_pad(explode('=', $kv, 2), 2, '');
        if ($k === 'host') { $h = $val; } if ($k === 'port') { $p = (int)$val; } if ($k === 'user') { $u = $val; } if ($k === 'pass') { $w = $val; }
    }
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = @new mysqli($h, $u, $w, '', $p);
    if ($db->connect_errno) { return null; }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db->query("DROP DATABASE IF EXISTS `{$dbName}`");
    $db->query("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db->select_db($dbName);
    $db->set_charset('utf8mb4');
    $db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
    do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

    $ctx = ['db' => $db, 'dbName' => $dbName, 'servers' => [], 'procs' => [], 'repo' => $repo, 'dsn' => compact('h', 'p', 'u', 'w')];
    foreach (['alpha', 'production'] as $channel) {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
        $port = (int)explode(':', (string)stream_socket_get_name($sock, false))[1];
        fclose($sock);
        $env = array_merge(getenv(), [
            'LH_DB_HOST' => $h, 'LH_DB_PORT' => (string)$p, 'LH_DB_USER' => $u, 'LH_DB_PASS' => $w,
            'LH_DB_NAME' => $dbName, 'LH_CHANNEL' => $channel,
        ]);
        $proc = testServerStart(
            [PHP_BINARY, '-d', 'auto_prepend_file=' . $repo . '/tests/php/lib/live_http_prepend.php', '-S', "127.0.0.1:{$port}", '-t', $repo . '/appWeb/public_html', $repo . '/tests/php/lib/live_http_router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', getenv('LH_ERRLOG') ?: '/dev/null', 'a']],
            $repo, $env
        );
        $ctx['procs'][$channel] = $proc;
        $ctx['servers'][$channel] = "http://127.0.0.1:{$port}";
    }
    foreach ($ctx['servers'] as $base) {
        for ($i = 0; $i < 50; $i++) {
            $c = @fsockopen('127.0.0.1', (int)parse_url($base, PHP_URL_PORT));
            if ($c) { fclose($c); break; }
            usleep(100000);
        }
    }
    return $ctx;
}

function lh_stop(array $ctx): void
{
    foreach ($ctx['procs'] as $proc) { testServerStop($proc); }
    $ctx['db']->query('DROP DATABASE IF EXISTS `' . $ctx['dbName'] . '`');
}

/** One real request. Returns ['status' => int, 'data' => array, 'raw' => string]. */
function lh_call(array $ctx, string $channel, string $action, array $o = []): array
{
    $url = $ctx['servers'][$channel] . '/api.php?action=' . $action . ($o['query'] ?? '');
    $headers = ['X-Requested-With: XMLHttpRequest', 'X-Test-Remote-Addr: ' . ($o['ip'] ?? '10.0.0.1')];
    if (!empty($o['bearer'])) { $headers[] = 'Authorization: Bearer ' . $o['bearer']; }
    $ch = curl_init($url);
    $method = $o['method'] ?? (isset($o['body']) ? 'POST' : 'GET');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 20]);
    if (isset($o['body'])) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($o['body']));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    /* Response headers too (lower-case name => value), so a test can check Cache-Control. */
    $respHeaders = [];
    curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($c, string $line) use (&$respHeaders): int {
        if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $respHeaders[strtolower(trim($k))] = trim($v); }
        return strlen($line);
    });
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $data = json_decode($raw, true);
    return ['status' => $status, 'data' => is_array($data) ? $data : [], 'raw' => $raw, 'headers' => $respHeaders];
}

/** Seed: one church admin (token), one church, one venue, optional schedule, three songs. */
/**
 * A real page request (an admin page under /manage/), signed in by the browser cookie like a real browser (D-131 review).
 * Options: cookie (the raw 64-hex token), post (form fields), query (e.g. '&tab=x'), method.
 * Sends the same-origin header the CSRF check wants. Returns ['status', 'raw'].
 */
function lh_page(array $ctx, string $channel, string $path, array $o = []): array
{
    $url = $ctx['servers'][$channel] . $path . ($o['query'] ?? '');
    /* A real browser POST names its own site in Origin: the admin write check wants that. */
    $headers = ['X-Requested-With: XMLHttpRequest', 'Origin: ' . $ctx['servers'][$channel], 'X-Test-Remote-Addr: ' . ($o['ip'] ?? '10.0.0.1')];
    $ch = curl_init($url);
    $method = $o['method'] ?? (isset($o['post']) ? 'POST' : 'GET');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 30]);
    if (!empty($o['cookie'])) { curl_setopt($ch, CURLOPT_COOKIE, 'ihymns_auth=' . $o['cookie']); }
    if (isset($o['post'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($o['post'])); }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return ['status' => $status, 'raw' => $raw];
}

function lh_seed(array $ctx): array
{
    $db = $ctx['db'];
    require_once $ctx['repo'] . '/appWeb/public_html/includes/api_tokens.php';
    $GLOBALS['_mysqliConnection'] = $db;
    $db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, PasswordHash, Role, IsActive) VALUES
        (1, 'leader', 'Leader One', 'l1@example.test', 'h', 'admin', 1),
        (2, 'other', 'Other Leader', 'l2@example.test', 'h', 'user', 1)");
    $db->query("INSERT INTO tblOrganisations (Id, Name, Slug) VALUES (1, 'Test Church', 'test-church')");
    $db->query("INSERT INTO tblOrgVenues (Id, OrgId, Name, TimeZone) VALUES (1, 1, 'Main Hall', 'UTC')");
    $db->query("INSERT INTO tblSongbooks (Abbreviation, Name) VALUES ('CP', 'Test Book')");
    foreach ([1, 2, 3] as $n) {
        $db->query("INSERT INTO tblSongs (SongId, SongbookAbbr, Number, Title) VALUES ('CP-{$n}', 'CP', {$n}, 'Song {$n}')");
    }
    $tok = apiTokenMint($db, 1, null, 'password');
    $token = is_array($tok) ? ($tok['token'] ?? $tok['Token'] ?? reset($tok)) : $tok;
    $tok2 = apiTokenMint($db, 2, null, 'password');
    $token2 = is_array($tok2) ? ($tok2['token'] ?? $tok2['Token'] ?? reset($tok2)) : $tok2;
    return ['token' => (string)$token, 'token2' => (string)$token2];
}
