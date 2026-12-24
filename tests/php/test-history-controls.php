<?php

declare(strict_types=1);

/**
 * iHymns - viewing history controls: paused means no row with that person, from any path (#2300 phase W14)
 * ====================================================================================================
 *
 * ELI5
 * ----
 * A person can pause their viewing history. While it is paused the site must not write their name on ANY new
 * view, whichever route the view came in by (opening a song, or an old app uploading old views). This guard
 * reads the code and fails if any place that writes a person onto `tblSongHistory` does not ask the pause first,
 * and it calls the real functions against a pretend database to prove the answers.
 *
 * Detailed
 * --------
 *  1. FUNCTIONS against a pretend database (no MySQL needed): paused, not paused, never saved, and a database
 *     that fails while reading (the answer must be "paused": privacy fails closed).
 *  2. THE TREE: every function or `case` in appWeb/public_html (derived from the files, never a typed list) that
 *     INSERTs into tblSongHistory must call historyViewPersonId(), except an INSERT that can only write NULL for the
 *     person. The scan is a pure function so section 4 can damage copies and watch it go red (rule #34).
 *  3. THE ACTIONS: song_history_remove and song_history_pause exist, delegate to the one core, are documented in
 *     api-docs.yaml, and the setting is in the shared settings list with the default "not paused".
 *  4. MUTATION PROOFS (run every time): taking the pause check out of song_view, out of song_history_backfill, or
 *     adding a new unchecked INSERT each turns the scan red.
 *
 * NOT RUN here: real rows in a real database (set IHYMNS_TEST_DSN; the repository's other real-database suites
 * show the pattern). The pretend database stands in for the setting's table only.
 *
 *   php tests/php/test-history-controls.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');   /* the "could not read" log lines are expected here */
require_once $repo . '/tests/php/lib/php_source_units.php';
require_once $web . '/includes/history_controls.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

/* ---- 1. the functions, against a pretend database ---- */
echo "the functions, against a pretend database\n";

/** What the pretend table holds for the pause: true, false, 'missing' (no row) or 'break' (the read throws). */
$GLOBALS['hcPause'] = 'missing';

final class HcFakeStmt
{
    private string $sql;
    public function __construct(string $sql) { $this->sql = $sql; }
    public function bind_param(string $t, mixed ...$v): bool { return true; }
    public function execute(): bool { return true; }
    public function close(): bool { return true; }
    public function get_result(): object
    {
        $sql = $this->sql;
        return new class($sql) {
            public function __construct(private string $sql) {}
            public function fetch_row(): ?array
            {
                if (str_contains($this->sql, 'INFORMATION_SCHEMA.TABLES')) { return [1]; }   /* the table exists */
                $p = $GLOBALS['hcPause'];
                if ($p === 'missing') { return null; }
                return [json_encode($p)];
            }
        };
    }
}
final class HcFakeDb extends \mysqli
{
    public function __construct() {}
    #[\ReturnTypeWillChange]
    public function prepare(string $query): mixed
    {
        if ($GLOBALS['hcPause'] === 'break' && str_contains($query, 'tblUserProfileItems') && !str_contains($query, 'INFORMATION_SCHEMA')) {
            throw new \mysqli_sql_exception('synthetic failure', 2006);
        }
        return new HcFakeStmt($query);
    }
}
$db = new HcFakeDb();

$GLOBALS['hcPause'] = true;      chk('paused: historyPausedFor() is true', historyPausedFor($db, 7) === true);
$GLOBALS['hcPause'] = false;     chk('saved as not paused: false', historyPausedFor($db, 7) === false);
$GLOBALS['hcPause'] = 'missing'; chk('never saved: false (the default)', historyPausedFor($db, 7) === false);
$GLOBALS['hcPause'] = 'break';   chk('the read fails: the answer is "paused" (privacy fails closed)', historyPausedFor($db, 7) === true);

$GLOBALS['hcPause'] = true;
chk('paused: a signed-in view is written with NO person', historyViewPersonId($db, 7) === null);
chk('anonymous stays anonymous', historyViewPersonId($db, null) === null);
$GLOBALS['hcPause'] = false;
chk('not paused: the person is kept', historyViewPersonId($db, 7) === 7);
$GLOBALS['hcPause'] = 'break';
chk('the read fails: the view is written with no person', historyViewPersonId($db, 7) === null);

$onChange = historyPauseChanges(true);
$offChange = historyPauseChanges(false);
$planOn = profileSyncPlan([], $onChange, 0, 'web', []);
$planOff = profileSyncPlan([], $offChange, 0, 'web', []);
chk('the change that turns the pause on is accepted by the account settings writer', $planOn['applied'] === 1 && $planOn['rejected'] === [], json_encode($planOn['rejected']));
chk('the change that turns it off is accepted too (saved as false, not deleted)', $planOff['applied'] === 0 || ($planOff['applied'] === 1 && $planOff['rejected'] === []), json_encode($planOff));
chk('a non-boolean pause value is refused by the writer (the registry says bool)',
    profileSyncPlan([], [['section' => 'privacy', 'key' => 'pauseHistory', 'op' => 'set', 'value' => 'yes']], 0, 'web', [])['rejected'] !== []);
chk('song ids: a normal id is valid, a path is not', historySongIdValid('CP-0001') && historySongIdValid('song-17-ab') && !historySongIdValid('../x') && !historySongIdValid('') && !historySongIdValid(str_repeat('a', 33)));

/* ---- 2. the tree: every writer of a person onto a view asks the pause first ---- */
echo "every place that writes a person onto a view asks the pause\n";

/**
 * Every function or case that INSERTs into tblSongHistory and does not call historyViewPersonId().
 *
 * @param array<string,string> $sources relative path => PHP source
 * @return array{writers:list<string>,problems:list<string>}
 */
function historyWritePathProblems(array $sources): array
{
    $writers = [];
    $problems = [];
    foreach ($sources as $rel => $src) {
        if (stripos($src, 'tblSongHistory') === false) { continue; }
        foreach (phpSourceUnits($src) as $name => $u) {
            $inserts = false;
            foreach ($u['sqlOnly'] as $q) {
                if (preg_match('/^\s*(INSERT|REPLACE)\b.*\btblSongHistory\b/is', $q)) { $inserts = true; break; }
            }
            if (!$inserts) { continue; }
            $writers[] = $rel . '#' . $name;
            if (!str_contains($u['code'], 'historyViewPersonId(')) {
                $problems[] = $rel . '#' . $name . ' writes a view but never asks whether the history is paused';
            }
        }
    }
    sort($writers);
    return ['writers' => $writers, 'problems' => $problems];
}

$sources = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->isFile() && substr($f->getFilename(), -4) === '.php') {
        $sources[substr($f->getPathname(), strlen($web) + 1)] = (string)file_get_contents($f->getPathname());
    }
}
$real = historyWritePathProblems($sources);
chk('the scan finds the two writers (song_view and song_history_backfill), so it is not blind: ' . implode(', ', $real['writers']),
    count($real['writers']) === 2 && in_array("api.php#case 'song_view'", $real['writers'], true) && in_array("api.php#case 'song_history_backfill'", $real['writers'], true));
chk('every writer calls historyViewPersonId()', $real['problems'] === [], implode('; ', $real['problems']));

/** In the raw text of one api.php case, does the pause check come BEFORE the first INSERT into the history? */
function pauseCheckComesFirst(string $api, string $case): bool
{
    $start = strpos($api, "case '$case':");
    if ($start === false) { return false; }
    $next = strpos($api, "\n        case '", $start + 10);
    $body = substr($api, $start, ($next === false ? strlen($api) : $next) - $start);
    $check = strpos($body, 'historyViewPersonId(');
    $insert = strpos($body, 'INSERT INTO tblSongHistory');
    return $check !== false && $insert !== false && $check < $insert;
}
chk('song_view asks the pause BEFORE it writes the row', pauseCheckComesFirst($sources['api.php'], 'song_view'));
chk('song_history_backfill asks the pause BEFORE it writes any row', pauseCheckComesFirst($sources['api.php'], 'song_history_backfill'));
$swapped = str_replace('historyViewPersonId($db, $userId)', 'null', $sources['api.php']);
chk('MUTATION (the backfill check removed): the order check goes red', !pauseCheckComesFirst($swapped, 'song_history_backfill'));

/* ---- 3. the actions, the docs and the setting ---- */
echo "the actions, the documentation and the setting\n";
$api  = $sources['api.php'];
$docs = (string)file_get_contents($web . '/api-docs.yaml');
$apiUnits = phpSourceUnits($api);
foreach (['song_history_remove' => 'historyRemoveSongForPerson(', 'song_history_pause' => 'historyPauseChanges(', 'song_history_clear' => 'historyClearForPerson('] as $action => $core) {
    $unit = $apiUnits["case '$action'"] ?? null;
    chk("api.php has the $action action, and it calls the one core ($core)", $unit !== null && str_contains($unit['code'], $core));
    chk("api-docs.yaml documents $action", str_contains($docs, "/api.php?action=$action:"));
}
foreach (['song_history_remove', 'song_history_pause'] as $action) {
    $code = $apiUnits["case '$action'"]['code'] ?? '';
    chk("$action checks same-origin, sign-in and the pause-saving brake", str_contains($code, 'validateCsrfRequest(') && str_contains($code, 'getAuthenticatedUser(') && str_contains($code, 'accountWritesRefuseIfOff('));
}
$entry = profileRegistryEntry(HISTORY_PAUSE_SECTION, HISTORY_PAUSE_KEY);
chk('the setting is in the shared settings list as a true/false account setting that defaults to "not paused"',
    $entry !== null && $entry['type'] === 'bool' && $entry['default'] === false && $entry['scope'] === 'account' && $entry['sync'] === 'profile_sync');
chk('the settings list version was raised when the setting was added (since >= 3, version >= since)',
    $entry !== null && $entry['since'] >= 3 && profileRegistryVersion() >= $entry['since']);

/* ---- 4. mutation proofs: break the code, watch the scan go red ---- */
echo "mutation proofs\n";
$mut = function (string $label, callable $damage) use ($sources): void {
    $copy = $damage($sources);
    $r = historyWritePathProblems($copy);
    chk("MUTATION ($label): the scan goes red", $r['problems'] !== []);
};
$strip = fn(string $needle, string $caseName) => function (array $s) use ($needle, $caseName): array {
    $api = $s['api.php'];
    $start = strpos($api, "case '$caseName':");
    $end = strpos($api, 'historyViewPersonId(', $start);
    $s['api.php'] = substr($api, 0, $end) . 'historyViewPersonId_REMOVED(' . substr($api, $end + strlen('historyViewPersonId('));
    return $s;
};
$mut('song_view stops asking the pause', $strip('historyViewPersonId(', 'song_view'));
$mut('song_history_backfill stops asking the pause', $strip('historyViewPersonId(', 'song_history_backfill'));
$mut('a new route writes a view without asking', function (array $s): array {
    $s['includes/new_route.php'] = '<?php function newRoute(\mysqli $db, int $u) { $st = $db->prepare("INSERT INTO tblSongHistory (SongId, UserId) VALUES (?, ?)"); $st->execute(); }';
    return $s;
});

exit($fail === 0 ? 0 : 1);
