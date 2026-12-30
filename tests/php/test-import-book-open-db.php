<?php

declare(strict_types=1);

/**
 * iHymns — new and hidden books in the import inbox (#1766 step 3h)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: a book made for an import starts hidden, tells no partner, and cannot be
 * switched on while a song still waits for a person. It also guards that only
 * the shared functions write the hidden flag.
 *
 * Without IHYMNS_TEST_DSN the database part prints SKIP loudly: NOT RUN.
 */

require __DIR__ . '/fixtures/import_db.php';
$root = dirname(__DIR__, 2);
$web = $root . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');

echo "who may write the hidden flag (every PHP file, comments removed)\n";
/* How many writes each file may hold. Another one, anywhere, must go through songbookSetDisabled(). */
$allowed = [
    'appWeb/public_html/includes/songbook_visibility.php' => 1, /* songbookSetDisabled() */
    'appWeb/public_html/includes/songbook_admin.php'      => 1, /* songbookAdminCreate(), a book made hidden */
    'appWeb/public_html/manage/editor/api2.php'           => 1, /* the staging book for duplicated songs */
];
$found = [];
$files = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/appWeb', FilesystemIterator::SKIP_DOTS)) as $f) {
    $path = str_replace('\\', '/', $f->getPathname());
    if (substr($path, -4) !== '.php' || str_contains($path, '/private_html/lib/') || str_contains($path, '/vendor/')) { continue; }
    $files++;
    $code = '';
    foreach (PhpToken::tokenize((string)file_get_contents($path)) as $t) {
        if (!$t->is([T_COMMENT, T_DOC_COMMENT])) { $code .= $t->text; }
    }
    /* An UPDATE that sets it, or an INSERT that names it. A statement ends at a quote or a semicolon. */
    $n = preg_match_all('/UPDATE\s+`?tblSongbooks`?\b[^\'";]*?\bSET\b[^\'";]*?`?IsDisabled`?\s*=(?=[^\'";]*)/i', $code, $m)
        + preg_match_all('/INSERT\b[^\'";]*?\bINTO\s+`?tblSongbooks`?\s*\([^)\'"]*\bIsDisabled\b/i', $code, $m2);
    if ($n > 0) { $found[substr($path, strlen($root) + 1)] = $n; }
}
ksort($found);
ksort($allowed);
chk('files were searched', $files > 200, (string)$files);
chk('only the switch, the creator and the staging book write IsDisabled', $found === $allowed, json_encode($found));
foreach (['appWeb/public_html/manage/songbooks.php', 'appWeb/public_html/api.php'] as $writer) {
    chk("{$writer} uses the one switch", str_contains((string)file_get_contents("{$root}/{$writer}"), 'songbookSetDisabled('));
}

$db = importTestDb('open');
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/import_inbox.php';
require_once $web . '/includes/songbook_admin.php';

/* Partner messages switched on with one listener, so a message sent is a row we can count. */
$db->query("REPLACE INTO tblAppSettings (SettingKey, SettingValue) VALUES ('webhooks_enabled_channels', 'production')");
$db->query("INSERT INTO tblWebhookSubscriptions (Channel, Label, TargetUrl, TargetHost, Secret, Events, Status)
            VALUES ('production', 'test', 'https://example.org/hook', 'example.org', 'x', '*', 'active')");
$db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('curator', 'Curator', 'x', 'admin')");
$uid = (int)$db->insert_id;

$one = static fn(string $sql): mixed => $db->query($sql)->fetch_row()[0] ?? null;
$sent = static fn(string $abbr): int => (int)$one("SELECT COUNT(*) FROM tblWebhookEvents WHERE EventType = 'songbook.created' AND EntityId = '{$abbr}'");
$hidden = static fn(int $id): bool => (int)$one("SELECT IsDisabled FROM tblSongbooks WHERE Id = {$id}") === 1;
$make = static function (string $abbr, array $extra = []) use ($db): int {
    [$fields, $err] = songbookAdminValidateCreate($db, ['abbreviation' => $abbr, 'name' => "Invented {$abbr}"]);
    if ($err !== null) { throw new RuntimeException($err); }
    return songbookAdminCreate($db, $extra + $fields, [])['id'];
};

/* Run a create in a new process and report "made" or "refused <code>". */
$inChild = static function (string $create, string $abbr) use ($web): string {
    $child = sprintf('$_SERVER["SCRIPT_FILENAME"]="test"; define("DB_HOST",%s); define("DB_PORT",%s); define("DB_USER",%s); define("DB_PASS",%s); define("DB_NAME",%s);
require %s; require %s; $db = getDbMysqli(); [$f] = songbookAdminValidateCreate($db, ["abbreviation"=>%s,"name"=>"x"]);
try { %s } catch (SongbookAdminHiddenUnavailableException $e) { echo "refused " . $e->getCode(); }',
        var_export(DB_HOST, true), var_export(DB_PORT, true), var_export(DB_USER, true), var_export(DB_PASS, true), var_export(DB_NAME, true),
        var_export($web . '/includes/db_mysql.php', true), var_export($web . '/includes/songbook_admin.php', true), var_export($abbr, true), $create);
    return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($child) . ' 2>&1');
};

echo "\nmaking a book\n";
$plain = $make('PLN');
chk('an ordinary book is shown, and partners are told', !$hidden($plain) && $sent('PLN') === 1);
chk('…with the time of the event stored as a time', (int)$one('SELECT COUNT(*) FROM tblWebhookEvents WHERE OccurredAt > UTC_TIMESTAMP() - INTERVAL 1 DAY') === 1);
$id = $make('NEW', ['isDisabled' => true]);
chk('a book asked for hidden is hidden', $hidden($id));
chk('…and no partner message is sent', $sent('NEW') === 0);
$dup = null;
try {
    [$f] = songbookAdminValidateCreate($db, ['abbreviation' => 'TMP', 'name' => 'x']);
    songbookAdminCreate($db, ['abbr' => 'NEW', 'isDisabled' => true] + $f, []);
} catch (SongbookAdminDuplicateAbbreviationException $e) { $dup = $e; }
chk('a hidden book whose short name is taken is refused and undone', $dup !== null && (int)$one("SELECT COUNT(*) FROM tblSongbooks WHERE Abbreviation = 'NEW'") === 1
    && (int)$one('SELECT @@autocommit') === 1);

echo "\nan ordinary book\n";
chk('can be hidden', songbookSetDisabled($db, $plain, true, $uid)['status'] === 200 && $hidden($plain));
chk('can be switched on again', songbookSetDisabled($db, $plain, false, $uid)['status'] === 200 && !$hidden($plain));
chk('…and is not announced a second time', $sent('PLN') === 1);
chk('a missing book is refused', songbookSetDisabled($db, 999999, false, $uid)['body']['reason'] === 'no_songbook');

echo "\nan import holds its book hidden\n";
$src = (int)importSourceCreate($db, ['kind' => 'pdf', 'sourceKey' => str_repeat('a', 64)], $uid)['body']['sourceId'];
importSourceSetTarget($db, $src, $id);
$try = static fn(): array => songbookSetDisabled($db, $id, false, $uid);
$blocked = static function (string $count, int $n) use ($try, $hidden, $id): bool {
    $r = $try();
    return $r['status'] === 409 && $r['body']['reason'] === 'import_not_finished' && $r['body']['counts'][$count] === $n && $hidden($id);
};
chk('blocked with no tick and no reading', $blocked('notChecked', 1) && $blocked('notRead', 1));
importCheckRecord($db, $src, 'checked', ['ticked' => true], $uid);
$db->query("INSERT INTO tblImportRuns (SourceId, Route, ClientRef, Status) VALUES ({$src}, 'pdf_text', 'r1', 'failed')");
$run = (int)$db->insert_id;
chk('blocked when the only reading failed', $blocked('notRead', 1));
$db->query("UPDATE tblImportRuns SET Status = 'finished' WHERE Id = {$run}");
$db->query("INSERT INTO tblImportRuns (SourceId, Route, ClientRef, Status) VALUES ({$src}, 'pdf_text', 'r2', 'running')");
chk('blocked while a reading is running', $blocked('reading', 1));
$db->query("UPDATE tblImportRuns SET Status = 'cancelled' WHERE ClientRef = 'r2'");

$item = static function (string $key, string $state, string $check) use ($db, $src, $run): int {
    $db->query("INSERT INTO tblImportItems (SourceId, RunId, PieceKey, SortOrder, MachineText, State, CheckResult)
                VALUES ({$src}, {$run}, '{$key}', 1000, 'invented', '{$state}', '{$check}')");
    return (int)$db->insert_id;
};
$a = $item('1', 'waiting', 'clean');
$b = $item('2', 'waiting', 'look');
chk('blocked while songs wait, with the count', $blocked('waiting', 2));
chk('…and the sentence says how many', str_contains($try()['body']['error'], '2 songs still need a decision'));
$db->query("UPDATE tblImportItems SET State = 'accepted' WHERE Id = {$a}");
$db->query("UPDATE tblImportItems SET State = 'correction_sent' WHERE Id = {$b}");
chk('blocked while a correction waits', $blocked('sent', 1));
$db->query("UPDATE tblImportItems SET State = 'set_aside', CheckResult = 'not_checked' WHERE Id = {$b}");
chk('blocked while a song is unchecked', $blocked('unchecked', 1));
$db->query("UPDATE tblImportItems SET CheckResult = 'look' WHERE Id = {$b}");
$item('3', 'rejected', 'clean');
$item('4', 'already_there', 'clean');
$item('5', 'corrected', 'clean');
$item('6', 'replaced', 'not_checked');
chk('hiding is never blocked', songbookSetDisabled($db, $id, true, $uid)['status'] === 200);

/* A second source for the same book, so one unfinished one is enough to block. */
$other = (int)importSourceCreate($db, ['kind' => 'pdf', 'sourceKey' => str_repeat('b', 64)], $uid)['body']['sourceId'];
importSourceSetTarget($db, $other, $id);
chk('a second unfinished source blocks too', $blocked('notRead', 1));
$db->query("UPDATE tblImportSources SET Status = 'archived' WHERE Id = {$other}");

echo "\na failed read\n";
$db->query('RENAME TABLE tblImportItems TO tblImportItemsAway');
$r = $try();
chk('refuses, and the book stays hidden', $r['status'] === 500 && $r['body']['reason'] === 'check_failed' && $hidden($id), json_encode($r));
$db->query('RENAME TABLE tblImportItemsAway TO tblImportItems');

echo "\ninside a caller's transaction (the API)\n";
$db->begin_transaction();
$in = songbookSetDisabled($db, $id, false, $uid, ['inTransaction' => true]);
chk('allowed, but nothing is sent before the commit', $in['status'] === 200 && $sent('NEW') === 0);
$db->rollback();
chk('…and the caller\'s rollback undoes it all', $hidden($id) && (int)$one("SELECT HoldsBookHidden FROM tblImportSources WHERE Id = {$src}") === 1);

echo "\nswitching on when every song is decided or set aside\n";
$r = $try();
chk('allowed', $r['status'] === 200 && $r['body']['changed'] && !$hidden($id), json_encode($r));
chk('the hold is released on every source of the book', (int)$one("SELECT COUNT(*) FROM tblImportSources WHERE TargetSongbookId = {$id} AND HoldsBookHidden = 1") === 0);
chk('the held partner message is sent, once', $sent('NEW') === 1);
chk('asking again changes nothing and sends nothing', !$try()['body']['changed'] && $sent('NEW') === 1);
$item('7', 'waiting', 'clean');
chk('a later reading does not hide it or stop it being switched', songbookSetDisabled($db, $id, true, $uid)['status'] === 200
    && $try()['status'] === 200 && $sent('NEW') === 1);

echo "\nwho is still owed the announcement\n";
$owed = static fn(int $id): int => (int)$one("SELECT AnnouncementOwed FROM tblSongbooks WHERE Id = {$id}");
$link = static function (string $key, int $book) use ($db, $uid): int {
    $s = (int)importSourceCreate($db, ['kind' => 'pdf', 'sourceKey' => str_repeat($key, 64)], $uid)['body']['sourceId'];
    importSourceSetTarget($db, $s, $book);
    importCheckRecord($db, $s, 'checked', ['ticked' => true], $uid);
    $db->query("INSERT INTO tblImportRuns (SourceId, Route, ClientRef, Status) VALUES ({$s}, 'pdf_text', 'r1', 'finished')");
    return $s;
};
/* Partners already know of this book. A curator hid it, and only then was an import linked. */
$old = $make('OLD');
songbookSetDisabled($db, $old, true, $uid);
$oldSrc = $link('c', $old);
chk('a book partners know, hidden then linked, holds the hold', (int)$one("SELECT HoldsBookHidden FROM tblImportSources WHERE Id = {$oldSrc}") === 1 && $owed($old) === 0);
chk('…and switching it on does not announce it a second time', songbookSetDisabled($db, $old, false, $uid)['status'] === 200 && $sent('OLD') === 1, (string)$sent('OLD'));

/* Made hidden and never announced: the switch-on tells partners even with no import link. */
$lone = $make('LON', ['isDisabled' => true]);
chk('a book made hidden is owed an announcement', $owed($lone) === 1);
chk('…and switching it on with no import linked sends it', songbookSetDisabled($db, $lone, false, $uid)['status'] === 200 && $sent('LON') === 1, (string)$sent('LON'));
chk('…and clears the debt', $owed($lone) === 0);
songbookSetDisabled($db, $lone, true, $uid);
songbookSetDisabled($db, $lone, false, $uid);
chk('…so it is never sent twice', $sent('LON') === 1);

/* The API may rename in the same transaction as the switch-on. */
$ren = $make('REN', ['isDisabled' => true]);
$link('d', $ren);
$db->begin_transaction();
$sw = songbookSetDisabled($db, $ren, false, $uid, ['inTransaction' => true]);
$db->query("UPDATE tblSongbooks SET Abbreviation = 'RENB' WHERE Id = {$ren}");
$db->commit();
songbookAnnounceOpened($db, $sw);
$payload = (string)$one("SELECT PayloadJson FROM tblWebhookEvents WHERE EventType = 'songbook.created' AND EntityId = 'RENB'");
chk('a rename with the switch-on announces the new short name and the title', $sent('REN') === 0 && $sent('RENB') === 1 && str_contains($payload, 'Invented REN'), $payload);

echo "\nupgrading an install that has no AnnouncementOwed column\n";
$db->query('ALTER TABLE tblSongbooks DROP COLUMN AnnouncementOwed');
ob_start();
define('IHYMNS_SETUP_DASHBOARD', true);
require $root . '/appWeb/.sql/migrate-import-inbox.php';
require $root . '/appWeb/.sql/migrate-import-inbox.php';
$log = (string)ob_get_clean();
chk('the migration adds it, and can run twice', $db->query("SHOW COLUMNS FROM tblSongbooks LIKE 'AnnouncementOwed'")->num_rows === 1 && !str_contains($log, 'ERROR'), $log);

echo "\nno AnnouncementOwed column\n";
/* The probe remembers its answer for the whole request, so this needs a fresh process. */
$db->query('ALTER TABLE tblSongbooks DROP COLUMN AnnouncementOwed');
$out = $inChild('songbookAdminCreate($db, ["isDisabled"=>true] + $f, []); echo "made";', 'NOA');
chk('a hidden book is refused until the database is updated', $out === 'refused 409' && (int)$one("SELECT COUNT(*) FROM tblSongbooks WHERE Abbreviation = 'NOA'") === 0, $out);
$db->query('ALTER TABLE tblSongbooks ADD COLUMN AnnouncementOwed TINYINT(1) NOT NULL DEFAULT 0');

echo "\nno inbox tables\n";
songbookSetDisabled($db, $plain, true, $uid);
$db->query('SET FOREIGN_KEY_CHECKS = 0');
$db->query('DROP TABLE ' . implode(', ', IMPORT_TABLES));
chk('a book can be switched on as before', songbookSetDisabled($db, $plain, false, $uid)['status'] === 200 && !$hidden($plain));

echo "\nno IsDisabled column\n";
/* The readiness probe remembers a yes for the whole request, so this needs a fresh process. */
$db->query('ALTER TABLE tblSongbooks DROP COLUMN IsDisabled');
$out = $inChild('songbookAdminCreate($db, ["isDisabled"=>true] + $f, []); echo "made";', 'NOC');
chk('a hidden book is refused with 409 and none is made', $out === 'refused 409' && (int)$one("SELECT COUNT(*) FROM tblSongbooks WHERE Abbreviation = 'NOC'") === 0, $out);

importTestDone();
