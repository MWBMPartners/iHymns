<?php

declare(strict_types=1);

/**
 * iHymns — the Licence Types page offers Edit, Disable and Delete (#2578)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the page listed licence types with the reader the rest of the site uses.
 * That reader has no row number and leaves out switched-off types, so every row
 * said "read-only" and a switched-off type disappeared. This asks the real page,
 * on a throw-away database, and also saves through it: editing must not switch
 * a type back on or wipe the fields the form does not show.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-licence-types-page.php
 *
 * Without IHYMNS_TEST_DSN this prints SKIP loudly and exits 0: NOT RUN.
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(string $label, bool $cond): void { global $pass, $fail; if ($cond) { $pass++; echo "  PASS  {$label}\n"; } else { $fail++; echo "  FAIL  {$label}\n"; } }

$ctx = lh_boot('ihymns_t2578_licence_page');
if ($ctx === null) {
    echo "  SKIP  no database - the page tests are NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$db = $ctx['db'];
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });

$token = bin2hex(random_bytes(32));
$db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES (7001, 'boss', 'x', 'global_admin', 1)");
$db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt) VALUES ('" . hash('sha256', $token) . "', 7001, NOW() + INTERVAL 1 DAY)");
$db->query("INSERT INTO tblLicenceTypes (LicenceKey, Label, Authority, AuthorityRef, Enabled, SortOrder, Source)
            VALUES ('added_one', 'Added one', 'ccli', 'REF-9', 0, 90, 'curator')");
$added  = (int)$db->insert_id;
$system = (int)($db->query("SELECT Id FROM tblLicenceTypes WHERE LicenceKey = 'mrl'")->fetch_row()[0] ?? 0);
ok('the seeded and added rows exist', $system > 0 && $added > 0);

/** The one table row for a licence key. */
$rowFor = static function (string $html, string $key): string {
    foreach (explode('<tr', $html) as $tr) {
        if (str_contains($tr, '<code>' . $key . '</code>')) { return $tr; }
    }
    return '';
};
$page = static fn(array $o = []): array => lh_page($ctx, 'alpha', '/manage/access.php', ['cookie' => $token, 'query' => '?tab=who&view=licences'] + $o);

$res = $page();
ok('the page answers 200', $res['status'] === 200);
$sys = $rowFor($res['raw'], 'mrl');
$own = $rowFor($res['raw'], 'added_one');
ok('a shipped type has Edit and Disable', str_contains($sys, 'lt-edit') && str_contains($sys, '>Disable</button>'));
ok('a shipped type has no Delete', $sys !== '' && !str_contains($sys, 'value="delete"'));
ok('a switched-off added type is still listed', $own !== '');
ok('...with Edit, Enable and Delete', str_contains($own, 'lt-edit') && str_contains($own, '>Enable</button>') && str_contains($own, 'value="delete"'));
ok('no row says read-only', !str_contains($res['raw'], '>read-only<'));

preg_match('/name="csrf_token" value="([^"]+)"/', $res['raw'], $m);
$csrf = html_entity_decode($m[1] ?? '');
$read = static fn(): array => $db->query("SELECT Label, Enabled, Authority, AuthorityRef FROM tblLicenceTypes WHERE Id = {$added}")->fetch_assoc() ?: [];

/* The edit form exactly as a browser sends it: an unticked box sends nothing. */
$edit = ['csrf_token' => $csrf, 'action' => 'update', 'id' => $added, 'label' => 'Renamed', 'description' => '', 'confers_tier' => '', 'sort_order' => '90'];
$page(['post' => $edit]);
$r = $read();
ok('editing saves the label', ($r['Label'] ?? '') === 'Renamed');
ok('...leaves the Enabled box unticked as off', (int)($r['Enabled'] ?? 1) === 0);
ok('...and keeps the issuing body, which the form does not show', ($r['Authority'] ?? null) === 'ccli' && ($r['AuthorityRef'] ?? null) === 'REF-9');
$page(['post' => $edit + ['enabled' => '1']]);
ok('ticking Enabled switches it on', (int)($read()['Enabled'] ?? 0) === 1);

/* The app API: a field left out of an update keeps its stored value; an explicit null clears it. */
$db->query("UPDATE tblLicenceTypes SET Enabled = 0 WHERE Id = {$added}");
$api = static fn(array $body): array => lh_call($ctx, 'alpha', 'admin_licence_type_update', ['bearer' => $token, 'body' => ['id' => $added, 'label' => 'Via API'] + $body]);
ok('the API update is accepted', $api([])['status'] === 200);
$r = $read();
ok('...and omitted enabled / authority are kept', (int)$r['Enabled'] === 0 && $r['Authority'] === 'ccli' && $r['AuthorityRef'] === 'REF-9');
$api(['authority' => null, 'authority_ref' => null]);
ok('...while an explicit null clears the authority', $read()['Authority'] === null && $read()['AuthorityRef'] === null);

$page(['post' => ['csrf_token' => $csrf, 'action' => 'delete', 'id' => $added]]);
ok('Delete removes the added type', $read() === []);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
