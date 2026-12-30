<?php

declare(strict_types=1);

/**
 * iHymns - link names in schema.sql must not clash, ignoring capitals
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a database keeps one list of link ("constraint") names for all tables
 * and does not care about capitals. A new table cannot reuse a name an old
 * table still holds.
 *
 * DETAILED: foreign-key and CHECK constraint names are unique per database in
 * MySQL, compared without case. Databases built by older versions keep tables
 * that schema.sql no longer has, with their names. `fk_UGM_User` clashed with
 * the old `fk_Ugm_User` and the groups card failed on a real upgraded database.
 * RETIRED below lists those old names (taken from git history of appWeb/.sql);
 * when a table with named constraints is removed from schema.sql, add it here.
 */

$schema = (string)file_get_contents(dirname(__DIR__, 2) . '/appWeb/.sql/schema.sql');

/* Table no longer in schema.sql => the constraint names it was created with. */
const RETIRED = [
    'tblUserGroupMembers'        => ['fk_Ugm_User', 'fk_Ugm_Group'],
    'tblSessions'                => ['fk_Sessions_User'],
    'tblUserPermissions'         => ['fk_Perms_User'],
    'tblUserPreferences'         => ['fk_Prefs_User'],
    'tblUserPurchases'           => ['fk_Purchases_User'],
    'tblSongChords'              => ['fk_Chords_Component'],
    'tblCreditPeople'            => ['fk_CreditPeople_BirthPlace', 'fk_CreditPeople_DeathPlace'],
    'tblCreditPersonAliases'     => ['fk_alias_person'],
    'tblCreditPersonLinks'       => ['fk_CreditPersonLinks_Person'],
    'tblCreditPersonIPI'         => ['fk_CreditPersonIPI_Person'],
    'tblCreditPersonIdentifiers' => ['fk_CreditPersonId_Person'],
    'tblCreditPersonExternalLinks' => ['fk_link_person', 'fk_link_type_person'],
    'tblCreditPersonMembers'     => ['fk_creditpersonmembers_group', 'fk_creditpersonmembers_member'],
];
/* NOT listed, on purpose: the lower-case tables (songs, song_writers,
   song_composers, song_components) of the first schema, replaced the same day
   (2026-04-12). Their names do clash with today's, and a real upgraded
   database holds none of those tables. */

/* Comments may mention a constraint; only real statements count. */
$code = (string)preg_replace(['/^\s*--.*$/m', '/\/\*.*?\*\//s', "/COMMENT\s*=?\s*'(?:[^']|'')*'/i"], '', $schema);
preg_match_all('/\bCONSTRAINT\s+`?(\w+)`?\s+(?:FOREIGN\s+KEY|CHECK)\b/i', $code, $m);
$names = $m[1];
preg_match_all('/^CREATE TABLE(?:\s+IF NOT EXISTS)?\s+`?(\w+)`?/mi', $code, $t);
$tables = array_map('strtolower', $t[1]);

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    if (!$cond) { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

chk('constraint names were found', count($names) > 100, (string)count($names));
$counts = array_count_values(array_map('strtolower', $names));
$dups = array_keys(array_filter($counts, static fn(int $c): bool => $c > 1));
chk('no two constraints in schema.sql share a name, ignoring capitals', $dups === [], implode(', ', $dups));

$clash = [];
$back = [];
foreach (RETIRED as $table => $old) {
    if (preg_match('/^CREATE TABLE(?:\s+IF NOT EXISTS)?\s+`?' . $table . '`?\s*\(/mi', $code)) { $back[] = $table; }
    foreach ($old as $name) {
        if (isset($counts[strtolower($name)])) { $clash[] = "{$name} (old {$table})"; }
    }
}
chk('no constraint reuses a name held by a table older versions created', $clash === [], implode(', ', $clash));
chk('every table in the old-name list is really gone from schema.sql', $back === [], implode(', ', $back));

exit($fail === 0 ? 0 : 1);
