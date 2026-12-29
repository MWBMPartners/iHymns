<?php
/**
 * iHymns — a song request never records a guessed or cut-off language (#2134)
 *
 * ELI5: the website's request form asks for no language, yet every request was
 * filed as English; and anything typed was cut to 10 characters, which can turn
 * one language into another. Real requests to the real api.php, then the
 * database step that changes the column's default, run on a real database.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-song-request-language.php
 *
 * SKIP = NOT RUN without the database. Exit 0 = all passed.
 */

declare(strict_types=1);

$repo = dirname(__DIR__, 2);
require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function chk(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  {$label}\n"; return; }
    $fail++; echo "  FAIL  {$label}" . ($detail !== '' ? "  -- {$detail}" : '') . "\n";
}

echo "tests/php/test-song-request-language.php\n";

/* ---- the Apple app must not send a guess either ---- */
$guesses = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appApple/Packages/iHymnsKit/Sources', FilesystemIterator::SKIP_DOTS)) as $f) {
    if (str_contains($f->getFilename(), 'SongRequest') && preg_match('/language:\s*String\s*=\s*"[a-z]/', (string)file_get_contents($f->getPathname()))) {
        $guesses[] = $f->getFilename();
    }
}
chk('no Swift song-request code fills in a language by default', $guesses === [], implode(', ', $guesses));

$ctx = lh_boot('ihymns_t2134_request_language');
if ($ctx === null) {
    echo "  SKIP  no IHYMNS_TEST_DSN: the real requests and the database step were NOT RUN.\n";
    echo "\n{$pass} passed, {$fail} failed\n";
    exit($fail ? 1 : 0);
}
register_shutdown_function(static fn() => lh_stop($ctx));
$db = $ctx['db'];
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name) VALUES ('CP', 'Test Book')");
$db->query("INSERT INTO tblSongs (SongId, SongbookAbbr, Number, Title) VALUES ('CP-1', 'CP', 1, 'Song one')");
/* The signed-out public may only correct a song it can see; this test is not about that rule. */

$last = static fn(): array => $db->query('SELECT `Language`, `Details` FROM `tblSongRequests` ORDER BY `Id` DESC LIMIT 1')->fetch_assoc() ?? [];
$n = 0;
$send = static function (string $action, array $body) use ($ctx, &$n): array {
    $n++;
    return lh_call($ctx, 'production', $action, ['body' => $body, 'ip' => "10.9.0.{$n}"]);
};
$request = static function (array $extra) use ($send, $last): array {
    $r = $send('song_request', ['title' => 'A missing hymn'] + $extra);
    return ['status' => $r['status'], 'raw' => $r['raw']] + $last();
};

$r = $request([]);
chk('no language given is stored as und, not English', $r['status'] === 201 && ($r['Language'] ?? '') === 'und', json_encode($r));
chk('an empty language is und too', ($request(['language' => '  '])['Language'] ?? '') === 'und');
chk('a language that is not text is und', ($request(['language' => ['en']])['Language'] ?? '') === 'und');
chk('a long tag is kept whole', ($request(['language' => 'sr-Latn-ME-x-a'])['Language'] ?? '') === 'sr-Latn-ME-x-a');
chk('a tag is stored in its standard form', ($request(['language' => 'EN-gb'])['Language'] ?? '') === 'en-GB');
chk('words that are not a tag are kept as typed', ($request(['language' => 'Português (Brasil)'])['Language'] ?? '') === 'Português (Brasil)');
$long = 'The Portuguese spoken in northern Brazil';
$r = $request(['language' => $long, 'details' => 'first line']);
chk('something too long for the column is not cut into another value: und, and the words go to the details',
    ($r['Language'] ?? '') === 'und' && str_contains($r['Details'] ?? '', $long) && str_contains($r['Details'] ?? '', 'first line'), json_encode($r));

$r = $send('song_request_submit', ['title' => 'From the website form', 'email' => '']);
chk('the website request records und', $r['status'] === 200 && ($last()['Language'] ?? '') === 'und', $r['raw']);
$r = $send('song_correction_submit', ['songId' => 'CP-1', 'field' => 'lyrics', 'proposed' => 'A better line']);
chk('a correction records und', $r['status'] === 200 && ($last()['Language'] ?? '') === 'und', $r['raw']);

/* ---- the database step ---- */
$def = static fn(): string => trim((string)$db->query("SELECT COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongRequests' AND COLUMN_NAME = 'Language'")->fetch_row()[0], "'");
$shape = static fn(): array => $db->query("SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_COMMENT FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongRequests' AND COLUMN_NAME = 'Language'")->fetch_assoc();
chk('a fresh install defaults to und', $def() === 'und', $def());
$fresh = $shape();
$script = $repo . '/appWeb/.sql/migrate-song-request-language-und.php';
if (!is_file($script)) {
    chk('the database step exists', false);
} else {
    /* The shape of an install made before this change. */
    $db->query("ALTER TABLE `tblSongRequests` MODIFY COLUMN `Language` VARCHAR(35) NOT NULL DEFAULT 'en' COMMENT 'old'");
    $db->query("INSERT INTO `tblSongRequests` (`Title`, `Language`) VALUES ('Older request', 'en')");
    $old = (int)$db->insert_id;
    define('DB_HOST', $ctx['dsn']['h']); define('DB_USER', $ctx['dsn']['u']); define('DB_PASS', $ctx['dsn']['w']);
    define('DB_NAME', $ctx['dbName']); define('DB_PORT', $ctx['dsn']['p']);
    define('IHYMNS_SETUP_DASHBOARD', true);
    $migrate = static function () use ($script): string { ob_start(); require $script; return (string)ob_get_clean(); };

    if (!function_exists('_migProbe_columnDefaultValue')) {
        $hasCredentials = true;   /* the setup page sets this before it loads the registry */
        $registry = require $repo . '/appWeb/public_html/manage/includes/migration-registry.php';
    }
    $probe = $registry['song-request-language-und']['probe'] ?? null;
    chk('the setup page shows the step as pending on an older install', $probe !== null && $probe($db) === true);
    $first = $migrate();
    chk('the step changes the default', str_contains($first, '[OK]') && $def() === 'und', $first);
    chk('...to exactly what a fresh install has', $shape() === $fresh, json_encode([$shape(), $fresh]));
    chk('...and then shows as applied', $probe !== null && $probe($db) === false);
    chk('running it again does nothing', str_contains($migrate(), '[SKIP]'));
    chk('no older request was rewritten', $db->query("SELECT `Language` FROM `tblSongRequests` WHERE `Id` = {$old}")->fetch_row()[0] === 'en');
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
