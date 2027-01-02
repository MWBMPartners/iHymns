<?php

declare(strict_types=1);

/**
 * test-song-book-spelling.php — a songbook code is stored with the book's own
 * spelling, however it is sent (#2605, #2598)
 * =============================================================================
 *
 * ELI5: the book is written "Misc". Sending "MISC" to move a song, or to save
 * a whole song, must store "Misc", and must not re-number a song that is
 * already in that book.
 *
 * Runs the real songRelocate() (both move actions call it) and the real
 * editorSaveSongCore() against a database built from schema.sql.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3306;user=root;pass=" php tests/php/test-song-book-spelling.php
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 */

/* The save reads who is signed in; a session begun after output only warns. */
session_start();

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$fail = 0;
function chk(string $label, bool $ok, string $detail = ''): void
{
    global $fail;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $label . (!$ok && $detail !== '' ? " - {$detail}" : '') . "\n";
    if (!$ok) { $fail++; }
}

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - nothing was exercised. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$cfg = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) {
    [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k !== '') { $cfg[$k] = $v; }
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$admin = new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], '', (int)$cfg['port']);
$name  = 'ihymns_t2605_spelling_' . getmypid();
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(static function () use ($admin, $name): void { $admin->query("DROP DATABASE IF EXISTS `{$name}`"); });
$admin->select_db($name);
$admin->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $admin->store_result()) { $r->free(); } } while ($admin->more_results() && $admin->next_result());

/* The request body, handed to the save through a stand-in for `php://input`
   (as test-song-save-whole-rollback.php does). */
final class SpellingRequestBody
{
    public static string $body = '';
    private int $pos = 0;
    /** @var resource|null */
    public $context;
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->pos = 0;
        return strtolower($path) === 'php://input';
    }
    public function stream_read(int $count): string|false
    {
        $out = substr(self::$body, $this->pos, $count);
        $this->pos += strlen($out);
        return $out;
    }
    public function stream_eof(): bool { return $this->pos >= strlen(self::$body); }
    public function stream_stat(): array|false { return []; }
    public function stream_close(): void { stream_wrapper_restore('php'); }
}

define('DB_HOST', $cfg['host']); define('DB_USER', $cfg['user']); define('DB_PASS', $cfg['pass']);
define('DB_NAME', $name); define('DB_PORT', (int)$cfg['port']);
$_SERVER['REQUEST_METHOD'] = 'POST';
$inc = $web . '/includes/';
require_once $web . '/manage/includes/auth.php';
foreach (['db_mysql', 'api_tokens', 'activity_log', 'webhooks', 'notifications', 'csv_safe', 'external_link_helpers',
          'SongMediaStorage', 'song_media_visibility', 'song_importers', 'lyric_lines_sync', 'line_enrichment',
          'media_language', 'vocal_parts', 'lyric_rounds', 'arrangement', 'song_relocate', 'songbook_count',
          'musician_helpers', 'identifier_normalize', 'media_identifiers', 'song_external_ids', 'song_alt_titles',
          'tune_helpers', 'publisher_helpers', 'song_copyright_holders', 'song_media_flags', 'pd_suggest',
          'work_admin', 'ilyrics_id'] as $f) {
    require_once $inc . $f . '.php';
}
require_once $web . '/manage/editor/save_song_core.php';

$db = getDbMysqli();
$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, SongCount) VALUES ('Misc','Miscellaneous',0), ('CP','Chorus Praise',0)");
$seed = static function (string $id, string $book) use ($db): void {
    $st = $db->prepare('INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr) VALUES (?, NULL, ?, ?)');
    $title = 'Seeded ' . $id;
    $st->bind_param('sss', $id, $title, $book);
    $st->execute();
};
/** @return array{0:string,1:string} the song's stored id and book, found by title */
$where = static function (string $id) use ($db): array {
    $st = $db->prepare('SELECT SongId, SongbookAbbr FROM tblSongs WHERE Title = ?');
    $title = 'Seeded ' . $id;
    $st->bind_param('s', $title);
    $st->execute();
    return $st->get_result()->fetch_row() ?? ['', ''];
};
$show = static fn(array $r): string => implode(' in ', $r);

echo "moving a song (songRelocate)\n";
$seed('CP-0001', 'CP');
$db->begin_transaction();
$rel = songRelocate($db, 'CP-0001', 'MISC', null);
$db->commit();
$row = $where('CP-0001');
chk('a move to "MISC" stores "Misc"', $row[1] === 'Misc', $show($row));
chk('and the new id takes the same spelling', str_starts_with($row[0], 'Misc-') && $rel['songId'] === $row[0], $show($row));

$seed('Misc-0040', 'Misc');
$db->begin_transaction();
$rel = songRelocate($db, 'Misc-0040', 'MISC', null);
$db->commit();
chk('"MISC" for a song already in "Misc" is not a move', $rel['renamed'] === false && $where('Misc-0040') === ['Misc-0040', 'Misc'], $show($where('Misc-0040')));

$seed('MISC-0041', 'MISC');
$db->query("INSERT INTO tblSongbookEntries (SongbookAbbr, SongId, IsHome) VALUES ('MISC', 'MISC-0041', 1)");
$db->begin_transaction();
$rel = songRelocate($db, 'MISC-0041', 'Misc', null);
$db->commit();
chk('a song stored as "MISC" is re-spelled "Misc" and keeps its id', $rel['renamed'] === false && $where('MISC-0041') === ['MISC-0041', 'Misc'], $show($where('MISC-0041')));
$home = $db->query("SELECT SongbookAbbr FROM tblSongbookEntries WHERE SongId = 'MISC-0041' AND IsHome = 1")->fetch_row()[0] ?? '';
chk('and its home row in tblSongbookEntries is re-spelled too', $home === 'Misc', $home);

echo "the whole-song save (editorSaveSongCore)\n";
$save = static function (array $song): array {
    SpellingRequestBody::$body = (string)json_encode($song);
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', SpellingRequestBody::class);
    try {
        return editorSaveSongCore();
    } finally {
        if (!in_array('php', stream_get_wrappers(), true)) { @stream_wrapper_restore('php'); }
    }
};
$check = static function (string $label, string $id, string $sent, array $want) use ($save, $where, $show): void {
    $res = $save(['id' => $id, 'title' => 'Seeded ' . $id, 'songbook' => $sent, 'components' => []]);
    $row = $where($id);
    chk($label, $res['status'] === 200 && $row === $want, 'answer ' . $res['status'] . ' ' . json_encode($res['body']) . ', stored ' . $show($row));
};
$seed('Misc-0050', 'Misc');
$check('saving with "MISC" keeps the song where it is, as "Misc"', 'Misc-0050', 'MISC', ['Misc-0050', 'Misc']);
$seed('MISC-0051', 'MISC');
$check('saving a song stored as "MISC" with "Misc" re-spells it and keeps its id', 'MISC-0051', 'Misc', ['MISC-0051', 'Misc']);
$seed('MISC-0052', 'MISC');
$check('saving a song stored as "MISC" without a songbook re-spells it', 'MISC-0052', '', ['MISC-0052', 'Misc']);
$res = $save(['id' => 'MISC-0060', 'title' => 'Seeded MISC-0060', 'songbook' => 'MISC', 'components' => []]);
$row = $where('MISC-0060');
chk('a song first saved with "MISC" is stored as "Misc"', $res['status'] === 200 && $row[1] === 'Misc', 'answer ' . $res['status'] . ', stored ' . $show($row));

echo $fail === 0 ? "\nAll passed\n" : "\n{$fail} failed\n";
exit($fail === 0 ? 0 : 1);
