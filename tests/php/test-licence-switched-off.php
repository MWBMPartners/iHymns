<?php

declare(strict_types=1);

/**
 * tests/php/test-licence-switched-off.php — a save keeps a switched-off licence
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: an admin can switch a licence type off. A church or songbook that already
 * has it keeps it: the edit form still shows it, marked "(switched off)", and
 * saving sends it back. Nobody can newly choose it.
 *
 * Detail: runs the real admin pages, api.php and the editor's api2.php against a
 * throw-away database built from schema.sql. The web form is sent exactly as the
 * page renders it (read with DOMDocument), which is what a browser would send.
 * Needs IHYMNS_TEST_DSN; without it the database part does NOT run.
 *
 * USAGE: php tests/php/test-licence-switched-off.php
 */

require __DIR__ . '/lib/live_http_harness.php';

$passed = 0; $failed = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  \xE2\x9C\x85 {$label}\n"; }
    else { $failed++; echo "  \xE2\x9D\x8C {$label}" . ($detail === '' ? '' : " - {$detail}") . "\n"; }
}

$ctx = lh_boot('ihymns_t_licence_off');
if ($ctx === null) {
    echo "  SKIP  no database - the switched-off licence checks did NOT run. Set IHYMNS_TEST_DSN.\n";
    exit(0);
}
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });
$db    = $ctx['db'];
$token = lh_seed($ctx)['token'];
$web   = $ctx['repo'] . '/appWeb/public_html';
require_once $web . '/includes/org_licence_admin.php';
$db->query("UPDATE tblUsers SET Role = 'global_admin' WHERE Id = 1");
$db->query("UPDATE tblLicenceTypes SET Enabled = 0 WHERE LicenceKey IN ('mrl','custom')");

$reset = static function () use ($db): void {
    $db->query("DELETE FROM tblOrganisationLicences WHERE OrganisationId = 1");
    $db->query("UPDATE tblOrganisations SET LicenceType = 'mrl', LicenceNumber = 'M-1' WHERE Id = 1");
    $db->query("INSERT INTO tblOrganisationLicences (OrganisationId, LicenceType, LicenceNumber, Notes) VALUES
        (1, 'mrl', 'M-1', 'music'), (1, 'custom', 'C-9', 'keep me'), (1, 'ccli', 'L-2', '')");
};
$held = static function () use ($db): string {
    $rows = $db->query('SELECT LicenceType, LicenceNumber, Notes FROM tblOrganisationLicences
                         WHERE OrganisationId = 1 ORDER BY LicenceType')->fetch_all(MYSQLI_NUM);
    return implode(',', array_map(static fn(array $r): string => implode(':', array_map('strval', $r)), $rows));
};
$primary = static function () use ($db): string {
    $r = $db->query('SELECT LicenceType, LicenceNumber FROM tblOrganisations WHERE Id = 1')->fetch_row();
    return $r[0] . ':' . $r[1];
};
$ALL = 'ccli:L-2:,custom:C-9:keep me,mrl:M-1:music';

echo "\n(1) the shared core:\n";
$reset();
orgLicenceSyncSet($db, 1, ['ccli'], 'ccli', '');
ok('a call that does not mention a switched-off licence keeps it', $held() === $ALL, $held());
orgLicenceSyncSet($db, 1, [], 'none', '', true, ['ccli', 'mrl']);
ok('a form removes only what it offered and the person unticked', $held() === 'custom:C-9:keep me', $held());
orgLicenceSyncSet($db, 1, ['mrl'], 'mrl', 'X');
ok('a switched-off type cannot be added', $held() === 'custom:C-9:keep me', $held());

/** The fields a browser would send for the page's form whose "action" is $action. */
$formFields = static function (string $html, string $action): array {
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8">' . $html);
    $xp   = new DOMXPath($doc);
    $form = $xp->query("//form[.//input[@name='action' and @value='{$action}']]")->item(0);
    if (!$form) { return []; }
    $pairs = [];
    foreach ($xp->query('.//input|.//select|.//textarea', $form) as $el) {
        $name = $el->getAttribute('name');
        if ($name === '' || $el->hasAttribute('disabled')) { continue; }
        if ($el->nodeName === 'select') {
            $chosen = $xp->query('.//option[@selected]', $el)->item(0) ?? $xp->query('.//option', $el)->item(0);
            $value  = $chosen ? $chosen->getAttribute('value') : '';
        } else {
            $type = strtolower($el->getAttribute('type'));
            if (($type === 'checkbox' || $type === 'radio') && !$el->hasAttribute('checked')) { continue; }
            $value = $el->nodeName === 'textarea' ? $el->textContent : $el->getAttribute('value');
        }
        $pairs[] = urlencode($name) . '=' . urlencode($value);
    }
    parse_str(implode('&', $pairs), $out);
    return $out;
};

echo "\n(2) the organisation edit page:\n";
$reset();
$get  = lh_page($ctx, 'alpha', '/manage/organisations.php', ['cookie' => $token, 'query' => '?edit=1']);
$form = $formFields($get['raw'], 'update');
ok('the stored primary stays selected', ($form['licence_type'] ?? null) === 'mrl', 'status ' . $get['status']);
ok('held switched-off licences stay ticked', in_array('custom', $form['additional_licences'] ?? [], true)
    && in_array('mrl', $form['additional_licences'] ?? [], true));
ok('and say they are switched off', substr_count($get['raw'], '(switched off)') >= 3);
lh_page($ctx, 'alpha', '/manage/organisations.php', ['cookie' => $token, 'post' => $form]);
ok('saving unchanged keeps them all', $primary() === 'mrl:M-1' && $held() === $ALL, $primary() . ' ' . $held());
$untick = $form;
$untick['additional_licences'] = array_values(array_diff($form['additional_licences'] ?? [], ['custom']));
lh_page($ctx, 'alpha', '/manage/organisations.php', ['cookie' => $token, 'post' => $untick]);
ok('unticking one removes it', $held() === 'ccli:L-2:,mrl:M-1:music', $held());
$db->query("UPDATE tblOrganisations SET LicenceType = 'ccli' WHERE Id = 1");
$newly = $form; $newly['licence_type'] = 'custom';
$res = lh_page($ctx, 'alpha', '/manage/organisations.php', ['cookie' => $token, 'post' => $newly]);
ok('a switched-off type cannot be newly chosen', str_starts_with($primary(), 'ccli:') && str_contains($res['raw'], 'Unknown licence type'), $primary());

echo "\n(3) the organisation update in the API:\n";
$api = static function (array $extra) use ($ctx, $token): int {
    return lh_call($ctx, 'alpha', 'admin_organisation_update', ['bearer' => $token,
        'body' => ['id' => 1, 'name' => 'Test Church', 'slug' => 'test-church', 'is_active' => 1] + $extra])['status'];
};
$reset();
$s = $api([]);
ok('a call naming no licence keeps the switched-off ones', $s === 200 && $primary() === 'mrl:M-1'
    && str_contains($held(), 'custom:C-9:keep me') && str_contains($held(), 'mrl:M-1:music'), "{$s} " . $primary() . ' ' . $held());
$reset();
$s = $api(['licence_type' => 'mrl', 'licence_number' => 'M-1', 'additional_licences' => ['ccli']]);
ok('sending the stored one back unchanged is accepted', $s === 200 && $held() === $ALL, "{$s} " . $held());
$db->query("UPDATE tblOrganisations SET LicenceType = 'ccli' WHERE Id = 1");
$s = $api(['licence_type' => 'custom']);
ok('newly choosing a switched-off one is refused', $s === 400 && str_starts_with($primary(), 'ccli:'), (string)$s);

echo "\n(4) a songbook's default rights:\n";
$db->query("UPDATE tblSongbooks SET DefaultLyricsRightsLicenceKey = 'mrl', DefaultMusicRightsLicenceKey = NULL WHERE Abbreviation = 'CP'");
$bookId = (int)$db->query("SELECT Id FROM tblSongbooks WHERE Abbreviation = 'CP'")->fetch_row()[0];
$page = lh_page($ctx, 'alpha', '/manage/songbooks.php', ['cookie' => $token]);
ok('the page hands the edit box the switched-off label',
    str_contains(html_entity_decode($page['raw']), '"rights_switched_off":{"mrl":"MRL (switched off)"}'), 'status ' . $page['status']);
$book = static function (array $extra) use ($ctx, $token, $bookId, $db): string {
    lh_page($ctx, 'alpha', '/manage/songbooks.php', ['cookie' => $token,
        'post' => ['action' => 'update', 'id' => $bookId, 'name' => 'Test Book'] + $extra]);
    $r = $db->query("SELECT DefaultLyricsRightsLicenceKey, DefaultMusicRightsLicenceKey FROM tblSongbooks WHERE Id = {$bookId}")->fetch_row();
    return (string)$r[0] . '/' . (string)$r[1];
};
$v = $book(['default_lyrics_rights' => 'mrl', 'default_music_rights' => '', 'apply_rights_to_songs' => '1']);
ok('saving it back keeps it', $v === 'mrl/', $v);
ok('and does not give it to more songs', (int)$db->query("SELECT COUNT(*) FROM tblSongs WHERE LyricsRightsLicenceKey IS NOT NULL")->fetch_row()[0] === 0);
$v = $book([]);
ok('a save that does not send the field keeps it', $v === 'mrl/', $v);
$v = $book(['default_lyrics_rights' => 'mrl', 'default_music_rights' => 'custom']);
ok('a switched-off type cannot be newly chosen', $v === 'mrl/', $v);
$v = $book(['default_lyrics_rights' => '', 'default_music_rights' => '']);
ok('the person can still clear it', $v === '/', $v);

echo "\n(5) the song editor's API:\n";
$db->query("UPDATE tblSongs SET LyricsRightsLicenceKey = 'mrl' WHERE SongId = 'CP-1'");
$song = static function (string $field, string $value, string $songId) use ($ctx, $token): int {
    $ch = curl_init($ctx['servers']['alpha'] . '/manage/editor/api2.php?action=metadata_field_update');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['songId' => $songId, 'field' => $field, 'value' => $value])]);
    curl_exec($ch);
    return (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
};
$s = $song('lyricsRightsLicenceKey', 'mrl', 'CP-1');
ok('sending the stored one back is accepted', $s === 200, (string)$s);
$s = $song('lyricsRightsLicenceKey', 'mrl', 'CP-2');
ok('putting it on another song is refused', $s === 422, (string)$s);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
