<?php

/**
 * The export settings page (#2439 step 9): only a Global Admin changes the three settings, switching the rule off
 * needs the typed word, and each change is logged. Real requests to the page through /manage/access.
 *
 * Proved able to fail (mutations of manage/export-settings.php): without the typed-word check, without logActivity,
 * and without the CSRF check.
 */

declare(strict_types=1);

require __DIR__ . '/lib/live_http_harness.php';

$ctx = lh_boot('ihymns_t2439_settings');
if ($ctx === null) { echo "SKIP: set IHYMNS_TEST_DSN to run the export settings page test.\n"; exit(0); }

$pass = 0; $fail = 0;
$check = static function (string $what, bool $ok, string $extra = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "  PASS  {$what}\n"; } else { $fail++; echo "  FAIL  {$what} {$extra}\n"; }
};

try {
    $seed = lh_seed($ctx);
    $db = $ctx['db'];
    $admin = $seed['token'];     /* user 1 */
    $plain = $seed['token2'];    /* user 2 */
    $db->query("UPDATE tblUsers SET Role = 'global_admin' WHERE Id = 1");

    $setting = static function (string $key) use ($db): ?string {
        $st = $db->prepare('SELECT `SettingValue` FROM `tblAppSettings` WHERE `SettingKey` = ?');
        $st->bind_param('s', $key); $st->execute();
        $row = $st->get_result()->fetch_row(); $st->close();
        return $row ? (string)$row[0] : null;
    };
    $stored = static fn(): array => [$setting('export_rule_channels'), $setting('export_pd_basis'), $setting('export_pd_basis_org_choice')];
    $logged = static fn(): int => (int)$db->query("SELECT COUNT(*) FROM tblActivityLog WHERE EntityId = 'export_rule_channels'")->fetch_row()[0];
    $page = static fn(string $who, ?array $post = null): array => lh_page($ctx, 'production', '/manage/access.php',
        ['cookie' => $who, 'query' => '?tab=who&view=exports'] + ($post === null ? [] : ['post' => $post]));
    $form = static fn(array $sites, string $basis, string $orgs, string $confirm = ''): array =>
        ['action' => 'save_export_settings', 'sites' => $sites, 'pd_basis' => $basis, 'org_choice' => $orgs, 'confirm' => $confirm];
    $all = ['alpha', 'beta', 'production'];

    $r = $page($admin);
    $check('the Global Admin sees the page, every site ticked by default',
        $r['status'] === 200 && substr_count($r['raw'], 'name="sites[]"') === 3 && substr_count($r['raw'], 'name="sites[]" value') === 3
        && preg_match_all('~name="sites\[\]"[^>]*checked~', $r['raw']) === 3, (string)$r['status']);

    $before = $stored();
    $r = $page($plain, $form([], 'flagged', 'all', 'SWITCH OFF'));
    $check('an ordinary account is refused and changes nothing', $r['status'] === 403 && $stored() === $before, (string)$r['status']);

    $r = $page($admin, $form(['alpha'], 'flagged', 'all'));
    $check('switching off without the word changes nothing', $r['status'] === 400, (string)$r['status']);
    $check('  (nothing stored, nothing logged, and it says why)', $stored() === $before && $logged() === 0 && str_contains($r['raw'], 'Nothing was changed'));

    $r = $page($admin, $form(['alpha'], 'flagged', 'all', 'switch off'));
    $check('the word must be exact', $stored() === $before);

    $r = $page($admin, $form(['alpha'], 'flagged', 'all', 'SWITCH OFF'));
    $check('with the word, all three are saved', $stored() === ['alpha', 'flagged', 'all'], json_encode($stored()));
    $check('the change is logged once', $logged() === 1);

    $r = $page($admin, $form($all, 'confirmed', 'selected'));
    $check('switching on needs no word', $stored() === ['alpha,beta,production', 'confirmed', 'selected'], json_encode($stored()));

    $r = $page($admin, $form([], 'confirmed', 'selected', 'SWITCH OFF'));
    $check('off everywhere is stored as none', $stored()[0] === 'none', json_encode($stored()));

    $before = $stored();
    $r = $page($admin, $form($all, 'anything', 'none'));
    $check('an unknown answer changes nothing', $stored() === $before);

    /* A forged form from another site: no code, wrong Origin. */
    $ch = curl_init($ctx['servers']['production'] . '/manage/access.php?tab=who&view=exports');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_COOKIE => 'ihymns_auth=' . $admin,
        CURLOPT_POSTFIELDS => http_build_query($form($all, 'confirmed', 'none')), CURLOPT_HTTPHEADER => ['Origin: https://elsewhere.example']]);
    curl_exec($ch);
    $check('a form sent from another site changes nothing', $stored() === $before);
} finally {
    lh_stop($ctx);
}

echo "export settings page: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
