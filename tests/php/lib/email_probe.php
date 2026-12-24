<?php

declare(strict_types=1);

/**
 * Harness for the email-address suites (test-email-change.php,
 * test-email-reverify.php): a scratch database built from schema.sql, the real
 * api.php and /manage/ pages served by PHP's built-in server with several
 * workers (so requests really overlap), and a small SMTP server that keeps each
 * message, so the links in the mail are the ones used.
 */

function probeStart(string $root): void
{
    global $db, $dsn, $port, $mailDir, $fail, $dbName;
    $fail = 0;

    $dsn = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
    foreach (explode(';', (string)getenv('IHYMNS_TEST_DSN')) as $kv) {
        [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
        if (isset($dsn[$k])) { $dsn[$k] = $v; }
    }
    try {
        mysqli_report(MYSQLI_REPORT_OFF);
        $db = @new mysqli($dsn['host'], $dsn['user'], $dsn['pass'], '', (int)$dsn['port']);
        if ($db->connect_errno) { $db = null; }
    } catch (\Throwable $e) {
        $db = null;
    }
    if ($db === null) {
        echo "  SKIP  no MySQL/MariaDB reachable — these checks did not run.\n";
        exit(0);
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    $dbName = 'ihymns_email_probe_' . bin2hex(random_bytes(4));
    $db->query("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db->select_db($dbName);

    $work    = sys_get_temp_dir() . '/ihymns_email_' . bin2hex(random_bytes(4));
    $mailDir = $work . '/mail';
    mkdir($mailDir, 0700, true);

    foreach (preg_split('/;\s*\n/', (string)file_get_contents($root . '/appWeb/.sql/schema.sql')) as $chunk) {
        $keep = [];
        foreach (explode("\n", $chunk) as $line) {
            if ($keep === [] && (trim($line) === '' || str_starts_with(trim($line), '--'))) { continue; }
            $keep[] = $line;
        }
        if (trim(implode("\n", $keep)) !== '') { $db->query(implode("\n", $keep)); }
    }

    /* ---- the SMTP sink ---------------------------------------------------- */
    file_put_contents($work . '/smtp.php', <<<'SINK'
<?php
$server = stream_socket_server('tcp://127.0.0.1:' . $argv[1]);
$n = 0;
while (true) {
    $c = @stream_socket_accept($server, 3600);
    if (!$c) { continue; }
    fwrite($c, "220 sink\r\n");
    $data = false; $body = ''; $auth = 0;
    while (($line = fgets($c)) !== false) {
        if ($data) {
            if (rtrim($line, "\r\n") === '.') {
                file_put_contents($argv[2] . '/' . sprintf('%06d', ++$n), $body);
                $data = false;
                fwrite($c, "250 ok\r\n");
            } else {
                $body .= $line;
            }
            continue;
        }
        $verb = strtoupper(substr($line, 0, 4));
        if ($auth === 1) { $auth = 2; fwrite($c, "334 UGFzcw==\r\n"); }
        elseif ($auth === 2) { $auth = 0; fwrite($c, "235 ok\r\n"); }
        elseif ($verb === 'AUTH') { $auth = 1; fwrite($c, "334 VXNlcg==\r\n"); }
        elseif ($verb === 'DATA') { $data = true; $body = ''; fwrite($c, "354 go\r\n"); }
        elseif ($verb === 'QUIT') { fwrite($c, "221 bye\r\n"); break; }
        else { fwrite($c, "250 ok\r\n"); }
    }
    fclose($c);
}
SINK);
    global $smtpPort;
    $smtpPort = probeFreePort();
    $smtp = proc_open([PHP_BINARY, $work . '/smtp.php', (string)$smtpPort, $mailDir],
        [1 => ['file', $work . '/smtp.log', 'a'], 2 => ['file', $work . '/smtp.log', 'a']], $p1);

    foreach ([
        'email_service' => 'smtp', 'email_smtp_host' => '127.0.0.1', 'email_smtp_port' => (string)$smtpPort,
        'email_smtp_user' => 'sink', 'email_smtp_pass' => 'sink', 'email_smtp_secure' => 'none',
        'email_from_address' => 'noreply@example.org',
    ] as $key => $value) {
        probeSetting($key, $value);
    }

    /* ---- the web server --------------------------------------------------- */
    $public = $root . '/appWeb/public_html';
    $defines = '';
    foreach (['DB_HOST' => $dsn['host'], 'DB_PORT' => (int)$dsn['port'], 'DB_USER' => $dsn['user'],
              'DB_PASS' => $dsn['pass'], 'DB_NAME' => $dbName] as $name => $value) {
        $defines .= "define('$name', " . var_export($value, true) . ");\n";
        define($name, $value);   /* the suites also call the functions directly */
    }
    file_put_contents($work . '/router.php', "<?php\n" . $defines
        . "\$p = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);\n"
        . "\$f = \$p === '/api.php' ? '/api.php' : (preg_match('#^/manage/(users|email-reverify)$#', \$p, \$m) ? \"/manage/\$m[1].php\" : null);\n"
        . "if (\$f === null) { http_response_code(404); exit; }\n"
        . "require " . var_export($public, true) . " . \$f;\n");
    $port = probeFreePort();
    $env  = getenv();
    $env['PHP_CLI_SERVER_WORKERS'] = '8';
    $web = proc_open([PHP_BINARY, '-d', "session.save_path=$work", '-S', "127.0.0.1:$port", $work . '/router.php'],
        [1 => ['file', $work . '/web.log', 'a'], 2 => ['file', $work . '/web.log', 'a']], $p2, null, $env);

    foreach ([$smtpPort, $port] as $wait) {
        for ($i = 0; $i < 100; $i++) {
            $s = @fsockopen('127.0.0.1', $wait);
            if ($s) { fclose($s); break; }
            usleep(50000);
        }
    }

    global $smtpProc;
    $smtpProc = $smtp;
    register_shutdown_function(static function () use ($web, $db, $work, $dbName): void {
        global $smtpProc;
        /* The workers are children of the server: stop them too. */
        $pid = proc_get_status($web)['pid'];
        $children = preg_split('/\s+/', (string)@file_get_contents("/proc/$pid/task/$pid/children"), -1, PREG_SPLIT_NO_EMPTY);
        proc_terminate($web);
        foreach ($children as $child) {
            if (function_exists('posix_kill')) { posix_kill((int)$child, 15); }
        }
        proc_close($web);
        if (is_resource($smtpProc)) { proc_terminate($smtpProc); proc_close($smtpProc); }
        try { $db->query("DROP DATABASE IF EXISTS `$dbName`"); } catch (\Throwable $_e) {}
        foreach (array_merge(glob("$work/mail/*") ?: [], glob("$work/*") ?: []) as $f) {
            if (is_file($f)) { @unlink($f); }
        }
        @rmdir("$work/mail");
        @rmdir($work);
    });
    global $webLog;
    $webLog = $work . '/web.log';
}

function probeFreePort(): int
{
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr((string)stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    return $port;
}

function probeFinish(string $what): void
{
    global $fail, $webLog;
    if ($fail > 0) {
        echo "\n--- server log (errors) ---\n"
            . substr(implode("\n", preg_grep('/Accepted|Closing/', explode("\n", (string)file_get_contents($webLog)), PREG_GREP_INVERT)), -3000)
            . "\n$fail assertion(s) failed.\n";
        exit(1);
    }
    echo "\nAll $what assertions passed.\n";
}

function ok(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? "  PASS  " : "  FAIL  ") . $label . "\n";
    if (!$cond) {
        $fail++;
        if ($detail !== '') { echo "        $detail\n"; }
    }
}

/* ---- requests -------------------------------------------------------------- */
function probeRequest(string $path, array $headers, ?string $content): \CurlHandle
{
    global $port;
    $c = curl_init("http://127.0.0.1:$port$path");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 60]);
    if ($content !== null) {
        curl_setopt($c, CURLOPT_POSTFIELDS, $content);
    }
    return $c;
}
function apiRequest(string $action, ?array $body, ?string $token = null): \CurlHandle
{
    $headers = ['Content-Type: application/json', 'X-Requested-With: XMLHttpRequest'];
    if ($token !== null) { $headers[] = "Authorization: Bearer $token"; }
    return probeRequest("/api.php?action=$action", $headers, $body === null ? null : json_encode((object)$body));
}
/** @return array{0:int,1:array} status and decoded body */
function apiResult(\CurlHandle $c, string $raw): array
{
    $body = substr($raw, (int)curl_getinfo($c, CURLINFO_HEADER_SIZE));
    return [(int)curl_getinfo($c, CURLINFO_RESPONSE_CODE), json_decode($body, true) ?: ['raw' => $body]];
}
function call(string $action, ?array $body, ?string $token = null): array
{
    $c = apiRequest($action, $body, $token);
    return apiResult($c, (string)curl_exec($c));
}
/**
 * `account_delete` as the app itself sends it: the Origin header is what the
 * endpoint accepts in place of a form token.
 */
function deleteAccount(array $user, string $password): array
{
    global $port;
    $c = probeRequest('/api.php?action=account_delete', [
        'Content-Type: application/json', 'X-Requested-With: XMLHttpRequest',
        "Origin: http://127.0.0.1:$port", "Authorization: Bearer {$user['token']}",
    ], json_encode(['password' => $password]));
    return apiResult($c, (string)curl_exec($c));
}
/** Send all at once; results in the same order. */
function together(array $handles): array
{
    $multi = curl_multi_init();
    foreach ($handles as $h) { curl_multi_add_handle($multi, $h); }
    do {
        curl_multi_exec($multi, $running);
        if ($running) { curl_multi_select($multi, 0.1); }
    } while ($running);
    return array_map(static fn($h) => apiResult($h, (string)curl_multi_getcontent($h)), $handles);
}
/**
 * Run `$request` while `$holder` has an open transaction: the request is sent,
 * given time to reach the lock, then `$holder` commits.
 */
function whileHolding(\mysqli $holder, \CurlHandle $request): array
{
    $multi = curl_multi_init();
    curl_multi_add_handle($multi, $request);
    $until = microtime(true) + 1.5;
    do {
        curl_multi_exec($multi, $running);
        if ($running) { curl_multi_select($multi, 0.05); }
    } while ($running && microtime(true) < $until);
    $holder->commit();
    while ($running) {
        curl_multi_exec($multi, $running);
        if ($running) { curl_multi_select($multi, 0.05); }
    }
    return apiResult($request, (string)curl_multi_getcontent($request));
}
function secondConnection(): \mysqli
{
    global $dsn, $dbName;
    return new mysqli($dsn['host'], $dsn['user'], $dsn['pass'], $dbName, (int)$dsn['port']);
}

/* ---- mail ------------------------------------------------------------------ */
/** @return list<string> decoded messages to `$to`, oldest first */
function mailTo(string $to): array
{
    global $mailDir;
    $out = [];
    foreach (glob("$mailDir/*") ?: [] as $file) {
        $raw = (string)file_get_contents($file);
        if (!preg_match('/^To:.*' . preg_quote($to, '/') . '/mi', $raw)) { continue; }
        /* Decode each MIME part by its own transfer encoding. */
        $text = $raw;
        foreach (preg_split('/^--[^\r\n]+\r?$/m', $raw) as $part) {
            [$head, $body] = array_pad(preg_split('/\r?\n\r?\n/', ltrim($part), 2), 2, '');
            if (stripos($head, 'base64') !== false) { $text .= "\n" . base64_decode($body); }
            elseif (stripos($head, 'quoted-printable') !== false) { $text .= "\n" . quoted_printable_decode($body); }
        }
        $out[] = $text;
    }
    return $out;
}
/** The token in the newest link mailed to `$to` ('' if none). */
function linkTo(string $to): string
{
    $all = mailTo($to);
    for ($i = count($all) - 1; $i >= 0; $i--) {
        if (preg_match('/verify_token=([0-9a-f]{48})/', $all[$i], $m)) { return $m[1]; }
    }
    return '';
}

/* ---- fixtures -------------------------------------------------------------- */
function probeSetting(string $key, string $value): void
{
    global $db;
    $stmt = $db->prepare('INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES (?, ?) ON DUPLICATE KEY UPDATE SettingValue = VALUES(SettingValue)');
    $stmt->bind_param('ss', $key, $value);
    $stmt->execute();
    $stmt->close();
}
function makeUser(string $username, string $email, string $password, string $role = 'user', int $verified = 1): array
{
    global $db;
    $hash = $password === '' ? '' : password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
    $stmt = $db->prepare('INSERT INTO tblUsers (Username, Email, EmailVerified, PasswordHash, DisplayName, Role) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('ssisss', $username, $email, $verified, $hash, $username, $role);
    $stmt->execute();
    $id = (int)$db->insert_id;
    $stmt->close();
    $token = bin2hex(random_bytes(32));
    $db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt) VALUES ('" . hash('sha256', $token) . "', $id, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY))");
    return ['id' => $id, 'token' => $token, 'email' => $email, 'username' => $username];
}
function row(int $id): array
{
    global $db;
    return $db->query("SELECT DisplayName, Email, EmailVerified FROM tblUsers WHERE Id = $id")->fetch_assoc();
}
function num(string $sql): int
{
    global $db;
    return (int)$db->query($sql)->fetch_row()[0];
}
/** @return string the raw link token of a sign-in code row */
function loginCode(?int $userId, string $email, string $code): string
{
    global $db;
    $raw  = bin2hex(random_bytes(24));
    $hash = hash('sha256', $raw);
    $stmt = $db->prepare('INSERT INTO tblEmailLoginTokens (Email, UserId, Token, Code, ExpiresAt) VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))');
    $stmt->bind_param('siss', $email, $userId, $hash, $code);
    $stmt->execute();
    $stmt->close();
    return $raw;
}
