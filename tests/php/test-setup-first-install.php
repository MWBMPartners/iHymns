<?php

declare(strict_types=1);

/**
 * iHymns — the first-install pages open only on a first install
 * =============================================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: a copy of the site is served by PHP's own web server and asked for its
 * setup pages: before a database is configured, with the database away, on an
 * empty database, after the first account exists, and around a restore.
 *
 * Without IHYMNS_TEST_DSN it prints NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-setup-first-install.php
 *
 * @see appWeb/public_html/manage/includes/auth.php  needsSetup()
 * @see appWeb/.sql/lib/restore-marker.php
 */

require_once __DIR__ . '/lib/test_server.php';

$repo = dirname(__DIR__, 2);
$pass = 0; $fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : ' - ' . substr($detail, 0, 400)) . "\n";
}

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
$name = 'ihymns_first_install_' . getmypid();
$limited = 'ih_fi_' . getmypid();

/* ---- a copy of the site, so its settings file can be changed ---- */
$root = sys_get_temp_dir() . '/ihymns-first-install-' . getmypid();
$site = $root . '/appWeb';
$copy = static function (string $from, string $to) use (&$copy): void {
    if (is_dir($from)) {
        @mkdir($to, 0700, true);
        foreach (array_diff(scandir($from), ['.', '..', '.auth', 'node_modules', 'vendor']) as $entry) {
            $copy("$from/$entry", "$to/$entry");
        }
        return;
    }
    copy($from, $to);
};
foreach (['public_html/manage', 'public_html/includes', 'public_html/css', 'public_html/api.php', '.sql'] as $part) {
    $copy("$repo/appWeb/$part", "$site/$part");
}
mkdir("$site/.auth", 0700);
mkdir("$root/sessions", 0700);

$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$configure = static function (?array $with) use ($site, $o, $name): void {
    $file = "$site/.auth/db_credentials.php";
    if ($with === null) { @unlink($file); return; }
    $with += ['DB_HOST' => $o['host'], 'DB_PORT' => (int)$o['port'], 'DB_NAME' => $name, 'DB_USER' => $o['user'], 'DB_PASS' => $o['pass']];
    $php = "<?php\n";
    foreach ($with as $key => $value) { $php .= 'define(' . var_export($key, true) . ', ' . var_export($value, true) . ");\n"; }
    file_put_contents($file, $php);
};

/* ---- the web server ---- */
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$server = testServerStart(
    [PHP_BINARY, '-d', 'session.save_path=' . $root . '/sessions', '-d', 'opcache.enable=0', '-d', 'error_log=' . $root . '/server.log',
        '-S', '127.0.0.1:' . $port, '-t', "$site/public_html"],
    [1 => ['file', $root . '/server.out', 'a'], 2 => ['file', $root . '/server.out', 'a']]);
register_shutdown_function(static function () use ($server, $o, $name, $limited, $root): void {
    testServerStop($server);
    $c = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
    $c->query("DROP DATABASE IF EXISTS `{$name}`");
    $c->query("DROP USER IF EXISTS '{$limited}'@'%'");
    $remove = static function (string $path) use (&$remove): void {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $entry) { $remove("$path/$entry"); }
            rmdir($path);
        } else {
            unlink($path);
        }
    };
    $remove($root);
});
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(50000); }

$jar = [];
$open = static function (string $path, ?array $post = null, ?array $upload = null) use ($port, &$jar) {
    $body = $post === null ? '' : http_build_query($post);
    $type = 'application/x-www-form-urlencoded';
    if ($upload !== null) {   /* [field, file name, contents], sent with the posted fields as a file form */
        $edge = 'ihymns' . bin2hex(random_bytes(8));
        $body = '';
        foreach ((array)$post as $key => $value) { $body .= "--$edge\r\nContent-Disposition: form-data; name=\"$key\"\r\n\r\n$value\r\n"; }
        $body .= "--$edge\r\nContent-Disposition: form-data; name=\"{$upload[0]}\"; filename=\"{$upload[1]}\"\r\n"
            . "Content-Type: application/octet-stream\r\n\r\n{$upload[2]}\r\n--$edge--\r\n";
        $type = "multipart/form-data; boundary=$edge";
    }
    $head = ($post === null ? 'GET' : 'POST') . " $path HTTP/1.0\r\nHost: 127.0.0.1:$port\r\n";
    if ($jar !== []) {
        $head .= 'Cookie: ' . implode('; ', array_map(static fn($k, $v) => "$k=$v", array_keys($jar), $jar)) . "\r\n";
    }
    if ($post !== null) {
        $head .= "Content-Type: $type\r\nContent-Length: " . strlen($body) . "\r\n";
    }
    $s = fsockopen('127.0.0.1', $port);
    stream_set_timeout($s, 120);
    fwrite($s, $head . "\r\n" . $body);
    return $s;
};
$read = static function ($s) use (&$jar): array {
    [$head, $body] = array_pad(explode("\r\n\r\n", (string)stream_get_contents($s), 2), 2, '');
    fclose($s);
    preg_match_all('/^Set-Cookie: ([^=]+)=([^;\r\n]*)/mi', $head, $cookies, PREG_SET_ORDER);
    foreach ($cookies as $c) { $jar[$c[1]] = $c[2]; }
    preg_match('#^HTTP/\S+ (\d+)#', $head, $status);
    preg_match('/^Location: (.*?)\r?$/mi', $head, $location);
    return ['status' => (int)($status[1] ?? 0), 'location' => $location[1] ?? '', 'body' => $body, 'head' => $head];
};
$get = static function (string $path, ?array $post = null, ?array $upload = null) use ($open, $read): array {
    return $read($open($path, $post, $upload));
};
$pages = ['/manage/setup.php', '/manage/setup-database.php', '/manage/setup-database.php?action=install',
    '/manage/setup-database.php?action=cleanup&format=text', '/manage/login.php', '/manage/index.php'];
$closed = static function (array $r): bool {
    return $r['status'] === 503 && $r['location'] === ''
        && str_contains($r['body'], 'temporarily unavailable')
        && preg_match('/mysqli|SQLSTATE|refused|denied|Stack trace|db_credentials|<form|tblUsers/i', $r['body']) !== 1;
};
$allClosed = static function (string $when) use ($pages, $get, $closed): void {
    foreach ($pages as $page) {
        $r = $get($page);
        chk("$when: $page answers 503 and nothing else", $closed($r), $r['status'] . ' ' . $r['location'] . ' ' . strip_tags($r['body']));
    }
    $r = $get('/manage/setup.php', ['username' => 'visitor', 'password' => 'password123', 'password_confirm' => 'password123']);
    chk("$when: a posted account form answers 503", $closed($r), (string)$r['status']);
};
$setupOpen = static function (string $when) use ($get): void {
    $r = $get('/manage/setup.php');
    chk("$when: the first-account page opens", $r['status'] === 200 && str_contains($r['body'], 'Create Global Admin Account'), $r['status'] . ' ' . $r['location']);
    $r = $get('/manage/setup-database.php');
    chk("$when: Database setup opens with no sign-in", $r['status'] === 200 && str_contains($r['body'], 'Database Setup'), $r['status'] . ' ' . $r['location']);
    $r = $get('/manage/login.php');
    chk("$when: sign-in sends you to setup", $r['status'] === 302 && $r['location'] === '/manage/setup', $r['status'] . ' ' . $r['location']);
};
$setupShut = static function (string $when) use ($get): void {
    global $jar;
    foreach (['/manage/setup.php', '/manage/setup-database.php'] as $page) {
        $r = $get($page);
        chk("$when: $page asks for sign-in", $r['status'] === 302 && $r['location'] === '/manage/login', $r['status'] . ' ' . $r['location']);
    }
};

echo "no database configured yet\n";
$configure(null);
$setupOpen('no settings file');
$r = $get('/manage/setup-database.php');
chk('the database details form is offered', str_contains($r['body'], 'save-credentials'));
/* A first visit, with no session yet and no output buffering: the form must still be accepted. */
$jar = [];
preg_match('/name="csrf_token" value="([^"]+)"/', $get('/manage/setup-database.php')['body'], $m);
$r = $get('/manage/setup-database.php', ['csrf_token' => $m[1] ?? '', 'action' => 'save-credentials', 'host' => $o['host'],
    'port' => $o['port'], 'name' => $name, 'user' => $o['user'], 'pass' => $o['pass'], 'prefix' => '']);
chk('the database details can be saved', $r['status'] === 302 && $r['location'] === '?saved=1'
    && is_file("$site/.auth/db_credentials.php"), $r['status'] . ' ' . strip_tags(substr($r['body'], 0, 200)));

echo "\nthe database cannot be reached\n";
$configure(['DB_PORT' => 1]);
$allClosed('database away');
$configure(['DB_PASS' => 'not-the-password', 'DB_USER' => 'nobody_here']);
$allClosed('wrong password');
file_put_contents("$site/.auth/db_credentials.php", "<?php\n");
$allClosed('settings file with nothing in it');

echo "\na new, empty database\n";
$configure([]);
$setupOpen('no tables');
/* Some versions put a token on the Install button; follow the button as the page draws it, on a first visit. */
$jar = [];
preg_match('/href="(\?action=install[^"]*)"/', $get('/manage/setup-database.php')['body'], $button);
$r = $get('/manage/setup-database.php' . html_entity_decode($button[1] ?? '?action=install'));
$db = new mysqli($o['host'], $o['user'], $o['pass'], $name, (int)$o['port']);
chk('Install Tables runs', $r['status'] === 200 && $db->query("SHOW TABLES LIKE 'tblUsers'")->num_rows === 1, $r['status'] . ' ' . substr(strip_tags($r['body']), -300));
$setupOpen('empty users table');

/* No sign-up or sign-in makes the first account. */
$count = static fn(): int => (int)$db->query('SELECT COUNT(*) FROM tblUsers')->fetch_row()[0];
$api = static function (string $action, array $body) use ($port, $read): array {
    $json = json_encode($body);
    $s = fsockopen('127.0.0.1', $port);
    stream_set_timeout($s, 120);
    fwrite($s, "POST /api.php?action=$action HTTP/1.0\r\nHost: 127.0.0.1:$port\r\nX-Requested-With: XMLHttpRequest\r\n"
        . "Content-Type: application/json\r\nContent-Length: " . strlen($json) . "\r\n\r\n" . $json);
    return $read($s);
};
$register = static fn(string $u): array => $api('auth_register', ['username' => $u, 'password' => 'password123', 'email' => $u . '@example.org']);
$code = static function (string $email) use (&$db, $api): array {
    $db->query("INSERT INTO tblEmailLoginTokens (Email, Token, Code, ExpiresAt)
        VALUES ('$email', SHA2(UUID(), 256), '123456', DATE_ADD(NOW(), INTERVAL 10 MINUTE))");
    return $api('auth_email_login_verify', ['email' => $email, 'code' => '123456']);
};
$refused = static fn(array $r): bool => $r['status'] === 503 && str_contains($r['body'], 'cannot be created right now');
$r = $register('stranger');
chk('sign-up with no accounts answers 503 and creates nothing', $refused($r) && $count() === 0, $r['status'] . ' ' . $r['body']);
$r = $code('stranger@example.com');
chk('an email code with no accounts answers 503 and creates nothing', $refused($r) && $count() === 0, $r['status'] . ' ' . $r['body']);
/* Apple sign-in needs a signed token from Apple, so its account maker is run on its own. */
preg_match('/^function _authAppleCreateAndLink\(.*?^\}/ms', (string)file_get_contents("$repo/appWeb/public_html/api.php"), $maker);
eval($maker[0] ?? 'function _authAppleCreateAndLink() { return []; }');
$db->begin_transaction();
try {
    $made = _authAppleCreateAndLink($db, 'sub-1', ['email' => 'apple@example.com'], null);
} catch (\Throwable $e) {
    $made = ['threw' => $e->getMessage()];
}
chk('an Apple sign-in with no accounts answers 503 and creates nothing',
    ($made['status'] ?? 0) === 503 && $count() === 0, (string)json_encode($made));
$db->rollback();
$db->query('DELETE FROM tblLoginAttempts');
$setupOpen('after refused sign-ups');

echo "\na restore part way through\n";
require $repo . '/appWeb/.sql/lib/restore-marker.php';
$token = ihymnsRestoreMarkerSet($db);
$allClosed('restoring, users empty');
$db->query('SET FOREIGN_KEY_CHECKS = 0');
$db->query('RENAME TABLE tblUsers TO tblUsersAway');
$allClosed('restoring, users missing');
$db->query('RENAME TABLE tblUsersAway TO tblUsers');
ihymnsRestoreMarkerClear($db, $token);
chk('the note is removed when the restore ends', $db->query("SHOW TABLES LIKE 'tblRestoreInProgress'")->num_rows === 0);
$setupOpen('after the restore, still no accounts');

echo "\nthe users table cannot be read\n";
$admin->query("CREATE USER '{$limited}'@'%' IDENTIFIED BY 'x'");
$admin->query("GRANT SELECT ON `{$name}`.`tblSongs` TO '{$limited}'@'%'");
$configure(['DB_USER' => $limited, 'DB_PASS' => 'x']);
$allClosed('no permission');
$configure([]);

echo "\ncreating the first account\n";
$form = static function () use (&$jar, $get): array {
    $jar = [];
    preg_match('/name="csrf_token" value="([^"]+)"/', $get('/manage/setup.php')['body'], $m);
    return ['csrf_token' => $m[1] ?? '', 'username' => 'firstadmin', 'password' => 'password123', 'password_confirm' => 'password123'];
};
/* Another request gets there while this request is waiting. */
$post = $form();
$db->query("SELECT GET_LOCK('ihymns_first_admin', 10)");
$waiting = $open('/manage/setup.php', $post);
for ($i = 0; $i < 100; $i++) {
    if ($db->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = '{$name}' AND STATE = 'User lock'")->fetch_row()[0] > 0) { break; }
    usleep(100000);
}
$db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('someoneelse','S','x','global_admin')");
$db->query("SELECT RELEASE_LOCK('ihymns_first_admin')");
$r = $read($waiting);
chk('it looks again before creating, and creates nothing',
    (int)$db->query('SELECT COUNT(*) FROM tblUsers')->fetch_row()[0] === 1 && !str_contains($r['body'], 'created successfully'), strip_tags($r['body']));
$db->query('DELETE FROM tblUsers');

$r = $get('/manage/setup.php', $form());
chk('the first account is created', str_contains($r['body'], 'created successfully')
    && $db->query("SELECT Role FROM tblUsers WHERE Username = 'firstadmin'")->fetch_row()[0] === 'global_admin', strip_tags($r['body']));
$jar = [];

echo "\nan installed site\n";
$setupShut('one account');
$r = $register('member');
$r2 = $code('second@example.com');
chk('once there is an administrator, sign-up and email codes make plain users',
    $r['status'] === 201 && $r2['status'] === 200
    && $db->query("SELECT COUNT(*) FROM tblUsers WHERE Role = 'user'")->fetch_row()[0] == 2, $r['status'] . ' ' . $r['body'] . ' ' . $r2['status'] . ' ' . $r2['body']);
$jar = [];
$token = ihymnsRestoreMarkerSet($db);
$setupShut('one account and an old note');
ihymnsRestoreMarkerClear($db, $token);
$configure(['DB_PORT' => 1]);
$allClosed('installed site, database away');
$configure([]);

echo "\nwhat a restore leaves behind\n";
$cli = static function (string ...$args) use ($site): array {
    $p = proc_open([PHP_BINARY, '-d', 'error_log=/dev/null', "$site/.sql/" . array_shift($args), ...$args], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($p), $out];
};
$has = static fn(): bool => $db->query("SHOW TABLES LIKE 'tblRestoreInProgress'")->num_rows === 1;
ihymnsRestoreMarkerSet($db);
[$code, $out] = $cli('backup.php');
$files = glob("$site/data_share/backups/ihymns-backup-*.sql*") ?: [];
chk('a backup is taken', $code === 0 && count($files) === 1, $out);
$sql = (string)gzdecode((string)file_get_contents($files[0] ?? ''));
chk('the note is not copied into a backup', $sql !== '' && !str_contains($sql, 'tblRestoreInProgress'));
$good = 'ihymns-backup-20200101-000001.sql.gz';
$bad = 'ihymns-backup-20200101-000002.sql.gz';
copy($files[0], "$site/data_share/backups/$good");
/* A file that passes the check and then fails to load: one row is there twice. */
preg_match('/^INSERT INTO `tblUsers`[^\n]*?VALUES\s*(\(.*?\));$/ms', $sql, $m);
$broken = str_replace($m[0] ?? '-', ($m[0] ?? '') . "\n" . ($m[0] ?? ''), $sql);
/* The count at the end says so too, or the check refuses the file before anything is loaded. */
$broken = preg_replace_callback('/^-- Rows: tblUsers (\d+)$/m', static fn(array $n) => '-- Rows: tblUsers ' . (2 * $n[1]), $broken);
file_put_contents("$site/data_share/backups/$bad", gzencode($broken));
$db->query('DROP TABLE tblRestoreInProgress');

[$code, $out] = $cli('restore.php', "--file=$bad", '--confirm');
chk('a failed restore that is put back leaves no note', $code === 1 && str_contains($out, 'put back') && !$has(), $out);
[$code, $out] = $cli('restore.php', "--file=$bad", '--confirm', '--skip-snapshot');
chk('a failed restore that cannot be undone leaves the note and says so', $code === 1 && $has() && str_contains($out, 'remove the table tblRestoreInProgress'), $out);
[$code, $out] = $cli('restore.php', "--file=$good", '--confirm', '--skip-snapshot');
chk('the next good restore removes every note', $code === 0 && !$has(), $code . ' ' . ($has() ? 'note there ' : '') . substr($out, -350));

/* #2260 — on the page, a restore or a delete needs a POST, the page's token and the typed word,
   all checked by the server. */
echo "\nrestore and delete on the Setup page\n";
$jar = [];
preg_match('/name="csrf_token" value="([^"]+)"/', $get('/manage/login.php')['body'], $m);
$r = $get('/manage/login.php', ['csrf_token' => $m[1] ?? '', 'username' => 'firstadmin', 'password' => 'password123']);
chk('the administrator signs in', $r['status'] === 302, $r['status'] . ' ' . substr(strip_tags($r['body']), 0, 300));
$r = $get('/manage/setup-database.php');
preg_match('/name="csrf_token" value="([^"]+)"/', $r['body'], $m);
$csrf = $m[1] ?? '';
chk('the restore form is sent as a POST', preg_match('/<form[^>]*method="post"[^>]*>\s*<input type="hidden" name="action" value="restore">/', $r['body']) === 1
    && preg_match('/method="get"/', $r['body']) !== 1);
/* A row the backups do not hold: it goes only if a restore really ran. */
$db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('test_since_backup', '1')");
$untouched = static function () use (&$db): bool {
    return $db->query("SELECT COUNT(*) FROM tblAppSettings WHERE SettingKey = 'test_since_backup'")->fetch_row()[0] == 1;
};
$page = '/manage/setup-database.php';
foreach (['', '&format=text'] as $format) {
    $r = $get("$page?action=restore&file=$good&confirm=1&confirm_word=RESTORE&csrf_token=" . rawurlencode($csrf) . $format);
    chk("a link cannot restore ($page$format)", $r['status'] === 405 && $untouched(), $r['status'] . ' ' . substr(strip_tags($r['body']), -300));
}
$post = ['action' => 'restore', 'file' => $good, 'confirm' => '1', 'csrf_token' => $csrf];
foreach (['no word' => [], 'a wrong word' => ['confirm_word' => 'restore'], 'a list for a word' => ['confirm_word' => ['RESTORE']]] as $what => $word) {
    $r = $get($page, $post + $word);
    chk("a posted restore with $what changes nothing", $untouched() && str_contains($r['body'], 'RESTORE was not typed'), $r['status'] . ' ' . substr(strip_tags($r['body']), -300));
}
$r = $get($page, ['csrf_token' => 'wrong'] + $post + ['confirm_word' => 'RESTORE']);
chk('a posted restore with a bad token changes nothing', $r['status'] === 403 && $untouched(), (string)$r['status']);

$spare = 'ihymns-backup-20200101-000003.sql.gz';
copy("$site/data_share/backups/$good", "$site/data_share/backups/$spare");
$delete = ['action' => 'delete-backup', 'file' => $spare, 'confirm' => '1', 'csrf_token' => $csrf];
foreach (['no word' => [], 'a wrong word' => ['confirm_word' => 'delete']] as $what => $word) {
    $r = $get($page, $delete + $word);
    clearstatcache();
    chk("a posted delete with $what removes nothing", is_file("$site/data_share/backups/$spare") && str_contains($r['body'], 'DELETE was not typed'), (string)$r['status']);
}
$r = $get($page, $delete + ['confirm_word' => 'DELETE']);
clearstatcache();
chk('a posted delete with the word removes the file', $r['status'] === 302 && !is_file("$site/data_share/backups/$spare"), $r['status'] . ' ' . substr(strip_tags($r['body']), -300));

/* A form on this page posts back to the address it was drawn on, which may name an action.
   A posted form must never run that action. A table the schema does not know shows whether
   Drop Legacy Tables ran; the backups folder shows whether Backup did. */
$db->query('CREATE TABLE tblStrayForTest (Id INT PRIMARY KEY)');
$kept = static function () use (&$db): bool {
    return $db->query("SHOW TABLES LIKE 'tblStrayForTest'")->num_rows === 1;
};
$backups = static fn(): array => array_map('basename', glob("$site/data_share/backups/ihymns-backup-*.sql*") ?: []);
$dropAddress = "$page?action=drop-legacy&confirm=1&csrf_token=" . rawurlencode($csrf);
$backupAddress = "$page?action=backup&csrf_token=" . rawurlencode($csrf);

copy("$site/data_share/backups/$good", "$site/data_share/backups/$spare");
$r = $get($dropAddress, $delete + ['confirm_word' => 'delete']);
clearstatcache();
chk('a mistyped delete from a Drop Tables address drops nothing', $kept() && is_file("$site/data_share/backups/$spare")
    && str_contains($r['body'], 'DELETE was not typed'), $r['status'] . ' ' . substr(strip_tags($r['body']), -300));
unlink("$site/data_share/backups/$spare");

mkdir("$site/data_share/aside", 0700);
foreach (array_diff($backups(), [$good]) as $file) { rename("$site/data_share/backups/$file", "$site/data_share/aside/$file"); }
$r = $get($backupAddress, ['file' => $good, 'confirm_word' => 'DELETE'] + $delete);
clearstatcache();
chk('refusing to delete the only backup, from a Backup address, takes no backup', $backups() === [$good]
    && str_contains($r['body'], 'only remaining backup'), implode(' ', $backups()));
foreach (glob("$site/data_share/aside/*") as $file) { rename($file, "$site/data_share/backups/" . basename($file)); }
rmdir("$site/data_share/aside");

$sent = ['backup', 'ihymns-backup-20200101-000004.sql.gz', (string)file_get_contents("$site/data_share/backups/$good")];
$r = $get($dropAddress, ['action' => 'upload-backup', 'csrf_token' => $csrf], $sent);
clearstatcache();
chk('an upload from a Drop Tables address saves the file and drops nothing',
    $kept() && is_file("$site/data_share/backups/{$sent[1]}"), $r['status'] . ' ' . substr(strip_tags($r['body']), -300));

$r = $get("$page?action=backup&csrf_token=out-of-date", ['action' => 'restore', 'file' => $good, 'csrf_token' => $csrf]);
chk('a posted form is judged by its own token, not an old one in the address',
    $r['status'] === 200 && str_contains($r['body'], 'DRY RUN') && $untouched(), $r['status'] . ' ' . substr(strip_tags($r['body']), -300));
$db->query('DROP TABLE IF EXISTS tblStrayForTest');

$r = $get($page, ['action' => 'restore', 'file' => $good, 'csrf_token' => $csrf]);
chk('Preview is posted and changes nothing', str_contains($r['body'], 'DRY RUN') && $untouched(), substr(strip_tags($r['body']), -300));
$r = $get($page, $post + ['confirm_word' => 'RESTORE']);
chk('a posted restore with the word restores', !$untouched() && str_contains($r['body'], "'Complete'"), $r['status'] . ' ' . substr(strip_tags($r['body']), -500));

/* #2521 — the "Backup encryption" card: the recovery key, the switch, and encrypting older files. */
echo "\nbackup encryption on the Setup page\n";
require_once $repo . '/appWeb/.sql/lib/db-dump.php';
$masterHex = hash('sha256', 'ihymns first install test key');
file_put_contents("$site/.auth/secrets_master_key.php", "<?php\nreturn " . var_export(['active' => 'k1', 'keys' => ['k1' => $masterHex]], true) . ";\n");
$key = ihymnsBackupKeyFromMaster($masterHex);
$shownKey = ihymnsBackupRecoveryText($key);
$jar = [];
preg_match('/name="csrf_token" value="([^"]+)"/', $get('/manage/login.php')['body'], $m);
$get('/manage/login.php', ['csrf_token' => $m[1] ?? '', 'username' => 'firstadmin', 'password' => 'password123']);
$r = $get($page);
preg_match('/name="csrf_token" value="([^"]+)"/', $r['body'], $m);
$csrf = $m[1] ?? '';
$dir = "$site/data_share/backups";
$mark = ihymnsBackupSwitchPath($dir);
$act = static function (string $action, array $fields = []) use ($get, $page, &$csrf): array {
    clearstatcache();
    $r = $get($page, ['action' => $action, 'csrf_token' => $csrf] + $fields);
    clearstatcache();
    return $r;
};
$says = static fn(array $r, string $words): bool => str_contains(html_entity_decode($r['body'], ENT_QUOTES), $words);
$tail = static fn(array $r): string => $r['status'] . ' ' . substr(strip_tags($r['body']), -600);
chk('the card starts as not encrypted, and shows no key', $says($r, 'Backup encryption') && $says($r, 'Not encrypted') && !str_contains($r['body'], $shownKey) && !is_file($mark), $tail($r));
chk('the restore form has a box for a recovery key', str_contains($r['body'], 'name="recovery_key"'));
$r = $act('backup-recovery-key', ['password' => 'wrong-password']);
chk('a wrong password shows no key', $says($r, 'That password is not right') && !str_contains($r['body'], $shownKey) && !str_contains($r['body'], substr($shownKey, 0, 8)), $tail($r));
$r = $act('backup-recovery-key', ['password' => 'password123']);
chk('the right password shows the recovery key, not to be kept by the browser', str_contains($r['body'], $shownKey) && preg_match('/^Cache-Control:.*no-store/mi', $r['head']) === 1, $tail($r));
$r = $get($page);
chk('and it is not shown again', !str_contains($r['body'], $shownKey));
$r = $get($page, ['action' => 'backup-encryption-on', 'csrf_token' => 'wrong', 'key_end' => substr(bin2hex($key), -8)]);
clearstatcache();
chk('a bad token turns nothing on', $r['status'] === 403 && !is_file($mark), (string)$r['status']);
$r = $act('backup-encryption-on', ['key_end' => '00000000']);
chk('the wrong last characters turn nothing on', $says($r, 'nothing has been changed') && !is_file($mark), $tail($r));
$plainBefore = ihymnsBackupPlainFiles($dir);
$r = $act('backup-encryption-on', ['key_end' => strtoupper(substr(bin2hex($key), -8))]);
$encrypted = glob("$dir/*.sql.gz.enc") ?: [];
chk('the right ones turn it on, after an encrypted backup is made and read back', is_file($mark) && count($encrypted) === 1 && $says($r, 'Backup encryption is on'), $tail($r));
chk('turning it on leaves the older files as they are', $plainBefore !== [] && ihymnsBackupPlainFiles($dir) === $plainBefore);
$all = true;
foreach ($plainBefore as $n) { $all = $all && $says($r, $n); }
chk('every unencrypted file is listed before anything is deleted', $all && $says($r, 'unencrypted backup(s)'), $tail($r));
$r = $act('backup-encrypt-old', ['files' => $plainBefore, 'confirm_word' => 'encrypt']);
chk('without the word ENCRYPT nothing changes', ihymnsBackupPlainFiles($dir) === $plainBefore && $says($r, 'was not typed'), $tail($r));
$holder = new mysqli($o['host'], $o['user'], $o['pass'], $name, (int)$o['port']);
$holder->query("SELECT GET_LOCK(CONCAT('ihymns_restore_', MD5(LOWER(DATABASE()))), 0)");
$r = $act('backup-encrypt-old', ['files' => $plainBefore, 'confirm_word' => 'ENCRYPT']);
chk('nothing is encrypted or deleted while a restore holds the database', ihymnsBackupPlainFiles($dir) === $plainBefore && $says($r, 'A restore is running'), $tail($r));
$holder->close();
$writeMaster = static function (string $hex) use ($site): void {
    file_put_contents("$site/.auth/secrets_master_key.php", "<?php\nreturn " . var_export(['active' => 'k1', 'keys' => ['k1' => $hex]], true) . ";\n");
};
$writeMaster(hash('sha256', 'ihymns first install changed key'));
$r = $act('backup-encrypt-old', ['files' => $plainBefore, 'confirm_word' => 'ENCRYPT']);
chk('with a changed master key not yet confirmed, nothing is encrypted or deleted', ihymnsBackupPlainFiles($dir) === $plainBefore
    && $says($r, 'Save the current recovery key') && !str_contains($r['body'], 'name="confirm_word" required'), $tail($r));
$writeMaster($masterHex);
$one = $plainBefore[0];
$holds = static fn(string $file): string => implode('', iterator_to_array(ihymnsDumpChunks("$dir/$file", 65536, new IhymnsBackupKeys([], $key)), false));
$was = $holds($one);
$r = $act('backup-encrypt-old', ['files' => [$one, '../../.auth/db_credentials.php'], 'confirm_word' => 'ENCRYPT']);
$copy = ihymnsBackupEncryptedName($one);
chk('only the listed file is encrypted, holds the same, and its plain copy goes', !is_file("$dir/$one") && is_file("$dir/$copy") && $holds($copy) === $was
    && ihymnsBackupPlainFiles($dir) === array_values(array_diff($plainBefore, [$one])) && is_file("$site/.auth/db_credentials.php"), $tail($r));
$r = $act('backup-encryption-off', ['password' => 'wrong-password']);
chk('a wrong password leaves it on', is_file($mark), $tail($r));
$r = $act('backup-encryption-off', ['password' => 'password123']);
chk('the right password turns it off', !is_file($mark) && $says($r, 'Backup encryption is off'), $tail($r));
for ($i = 0; $i < 3; $i++) { $act('backup-recovery-key', ['password' => 'wrong-password']); }
$r = $act('backup-recovery-key', ['password' => 'password123']);
chk('five wrong passwords lock it for a while', $says($r, 'Too many wrong passwords') && !str_contains($r['body'], $shownKey), $tail($r));
$kept = (string)@file_get_contents($root . '/server.log') . (string)@file_get_contents($root . '/server.out');
foreach ($db->query('SHOW TABLES')->fetch_all() as [$table]) {
    if (in_array($table, ['tblActivityLog', 'tblAppSettings', 'tblLoginAttempts'], true)) {
        $kept .= json_encode($db->query("SELECT * FROM `{$table}`")->fetch_all(), JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
foreach (glob("$site/data_share/*.{txt,log,json}", GLOB_BRACE) ?: [] as $f) { $kept .= (string)file_get_contents($f); }
chk('no key is in the server log, the database or the shared folder', str_contains($kept, 'backup.recovery_key_shown')
    && !str_contains($kept, $shownKey) && !str_contains($kept, bin2hex($key)) && !str_contains($kept, $masterHex)
    && !str_contains($kept, 'wrong-password'));

echo "\n{$pass} passed, {$fail} failed\n";
if ($fail) {
    echo substr((string)@file_get_contents($root . '/server.log'), -2000);
}
exit($fail ? 1 : 0);
