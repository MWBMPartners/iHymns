<?php

declare(strict_types=1);

/**
 * iHymns - updating a work that has no tune name (#2548)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a work with no tune stores "nothing" for the tune name. Changing only its title through the
 * API must still work, and must leave the stored values it did not send as they were.
 *
 * Detailed: real requests to the real api.php (admin_work_update) against a throw-away database.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-work-update-null-fields.php
 *
 * Without IHYMNS_TEST_DSN this prints SKIP loudly and exits 0: NOT RUN.
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

$ctx = lh_boot('ihymns_t2548_work_update');
if ($ctx === null) {
    echo "  SKIP  no database - the checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
try {
    $seed = lh_seed($ctx);
    $db = $ctx['db'];
    /* A work as a create with only a title leaves it: tune name, subtitle and the rest are NULL. */
    $db->query("INSERT INTO tblWorks (Id, Title, Slug, TuneName) VALUES (1, 'Plain Work', 'plain-work', NULL)");

    $r = lh_call($ctx, 'alpha', 'admin_work_update', ['bearer' => $seed['token'], 'body' => ['id' => 1, 'title' => 'Plain Work Renamed']]);
    chk('a work with no tune name can be renamed without sending one', $r['status'] === 200, $r['status'] . ' ' . substr($r['raw'], 0, 200));

    $row = $db->query('SELECT Title, TuneName, TuneId, Subtitle, CopyrightHolder, CopyrightHolderId FROM tblWorks WHERE Id = 1')->fetch_assoc();
    chk('the new title was saved', $row['Title'] === 'Plain Work Renamed', (string)$row['Title']);
    chk('the tune name and tune stay empty', $row['TuneName'] === null && $row['TuneId'] === null);
    chk('the other fields that were not sent stay empty', $row['Subtitle'] === null && $row['CopyrightHolder'] === '' && $row['CopyrightHolderId'] === null);

    /* An explicit null clears a field, as the API describes; it must not fail either. */
    $r = lh_call($ctx, 'alpha', 'admin_work_update', ['bearer' => $seed['token'], 'body' => ['id' => 1, 'title' => 'Plain Work Renamed', 'tune_name' => null]]);
    chk('sending tune_name as null also works', $r['status'] === 200, $r['status'] . ' ' . substr($r['raw'], 0, 200));
} finally {
    lh_stop($ctx);
}
echo $fail ? "\n{$fail} failed\n" : "\nAll checks passed\n";
exit($fail ? 1 : 0);
