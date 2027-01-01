<?php

declare(strict_types=1);

/**
 * iHymns — updating a musician without losing anything
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * Saving a musician changes only what the person actually changed. Anything the
 * form did not send, or sent back exactly as it was shown, stays byte for byte
 * as it is stored: the row itself, each link (and its "verified" tick), each
 * identifier and each alternative name.
 *
 * DETAILED
 * --------
 * The old save rewrote every column from the posted values and deleted and
 * re-inserted every child row, so anything the form did not show was wiped on
 * each save. This core instead compares and writes differences only:
 *
 *   - a key that is absent from $in means "leave it alone" (a disabled field is
 *     not sent by a browser, so this also covers greyed-out fields); a list sent
 *     as null is treated the same, and `[]` removes every row of that list;
 *   - a value equal to what is stored (ignoring line-ending style and outer
 *     spaces) means "leave it alone";
 *   - child lists are only looked at when the list itself was sent: the key is
 *     present, or `<key>_sent` is (so that removing every row still works);
 *     rows are matched to stored rows by id, otherwise by what they hold, and
 *     only the columns that differ are written.
 *
 * $in uses the names of the edit drawer's fields (`notes`, `birth_date`,
 * `links[i][url]`, …), which are also the keys of the API body.
 * A list where a text belongs (or text where a list belongs) is refused.
 *
 * @see https://www.php.net/manual/en/mysqli.begin-transaction.php
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'musician_helpers.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'partial_date.php';

/** Refused input: nothing was written. The message is meant for the person saving. */
class MusicianUpdateRefused extends \InvalidArgumentException {}

/** There is no musician with that id. */
class MusicianUpdateNotFound extends MusicianUpdateRefused {}

/** The single-value keys of $in, and the key each list's rows must carry. */
const MUSICIAN_UPDATE_VALUE_KEYS = [
    'name', 'type', 'notes', 'biography', 'disambiguation', 'musicbrainz_mbid',
    'birth_place', 'birth_place_id', 'birth_date', 'death_place', 'death_place_id', 'death_date',
    'first_names', 'surname', 'suffix', 'maiden_surname',
    'suggested_first_names', 'suggested_surname', 'suggested_suffix', 'is_group', 'is_special_case',
];
const MUSICIAN_UPDATE_LIST_KEYS = [
    'links' => 'url', 'ipi' => 'number', 'isni' => 'number', 'otherid' => 'value', 'aliases' => 'name',
];

/** The keys of a list row that the save reads as text. */
const MUSICIAN_UPDATE_ROW_TEXT_KEYS = [
    'url', 'label', 'number', 'value', 'name', 'name_used', 'notes', 'sort_name', 'locale', 'note', 'type', 'sort_order',
];

/** Refuse input of the wrong shape, so a list is never saved as the word "Array". */
function musicianCheckInputShape(array $in): void
{
    $single = static fn(mixed $v): bool => $v === null || is_scalar($v);
    /* true or false where text belongs would otherwise empty the stored text. */
    $flags = ['is_group', 'is_special_case'];
    $noFlag = static function (array $values) use ($flags): void {
        foreach ($values as $key => $v) {
            if (is_bool($v) && !in_array($key, $flags, true)) {
                throw new MusicianUpdateRefused("Nothing was saved. “{$key}” cannot be true or false.");
            }
        }
    };
    $noFlag(array_intersect_key($in, array_flip(MUSICIAN_UPDATE_VALUE_KEYS)));
    foreach (MUSICIAN_UPDATE_VALUE_KEYS as $key) {
        if (!$single($in[$key] ?? null)) {
            throw new MusicianUpdateRefused("Nothing was saved. “{$key}” must be a single value, not a list.");
        }
    }
    foreach (MUSICIAN_UPDATE_LIST_KEYS as $key => $required) {
        $rows = $in[$key] ?? null;
        if ($rows === null) continue;
        $ok = is_array($rows);
        foreach ($ok ? $rows : [] as $row) {
            $ok = $ok && is_array($row) && array_key_exists($required, $row)
                && count(array_filter($row, $single)) === count($row);
        }
        if (!$ok) {
            throw new MusicianUpdateRefused("Nothing was saved. “{$key}” must be a list of entries, each with “{$required}” and single values.");
        }
        /* Only the row keys the save reads as text. Anything else in a row, such
           as a client echoing back `verified: true`, is ignored as before. */
        foreach ($rows as $row) $noFlag(array_intersect_key($row, array_flip(MUSICIAN_UPDATE_ROW_TEXT_KEYS)));
    }
}

/** Is the posted value just the stored one again? */
function musicianFormSame(mixed $posted, mixed $stored): bool
{
    /* Browsers send textarea line breaks as CR LF, and the form trims nothing it shows. */
    $norm = static fn(mixed $v): string => musTrimmed(str_replace("\r", '', (string)($v ?? '')));
    return $norm($posted) === $norm($stored);
}

/** Write only the given columns of one row. Column names are constants from this file. */
function musicianWriteColumns(\mysqli $db, string $table, int $id, array $changes): void
{
    if ($changes === []) return;
    $set = implode(', ', array_map(static fn(string $c): string => "`{$c}` = ?", array_keys($changes)));
    $stmt = $db->prepare("UPDATE `{$table}` SET {$set} WHERE `Id` = ?");
    $vals = array_values($changes);
    $vals[] = $id;
    $stmt->bind_param(str_repeat('s', count($changes)) . 'i', ...$vals);
    $stmt->execute();
    $stmt->close();
}

/** Every stored child row of one musician, keyed by Id. */
function musicianChildRows(\mysqli $db, string $table, int $musicianId): array
{
    $stmt = $db->prepare("SELECT * FROM `{$table}` WHERE `MusicianId` = ? ORDER BY `Id`");
    $stmt->bind_param('i', $musicianId);
    $stmt->execute();
    $rows = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $rows[(int)$r['Id']] = $r;
    }
    $stmt->close();
    return $rows;
}

/**
 * Pair posted rows with stored rows.
 *
 * @param array<int,array>    $stored    Stored rows by Id.
 * @param array<int|string,array> $posted
 * @param list<callable>      $matchers  fn(array $posted, array $stored): bool, tried in order
 *                                       for rows that carry no usable id.
 * @return array{0: array<int|string,int>, 1: list<int>}  [posted key => stored Id], ids removed
 */
function musicianPairRows(array $stored, array $posted, array $matchers): array
{
    $pairs = [];
    $taken = [];
    foreach ($posted as $k => $row) {
        $id = (int)($row['id'] ?? 0);
        if ($id > 0 && isset($stored[$id]) && !isset($taken[$id])) {
            $pairs[$k] = $id;
            $taken[$id] = true;
        }
    }
    foreach ($matchers as $matches) {
        foreach ($posted as $k => $row) {
            if (isset($pairs[$k])) continue;
            foreach ($stored as $id => $s) {
                if (!isset($taken[$id]) && $matches($row, $s)) {
                    $pairs[$k] = $id;
                    $taken[$id] = true;
                    break;
                }
            }
        }
    }
    return [$pairs, array_values(array_diff(array_keys($stored), array_keys($taken)))];
}

/** The posted rows of one list, or null when the list was not sent at all. */
function musicianPostedRows(array $in, string $key, string $required): ?array
{
    if (!isset($in[$key]) && empty($in[$key . '_sent'])) return null;
    $rows = is_array($in[$key] ?? null) ? $in[$key] : [];
    /* A row with its main box empty is a blank or removed row. */
    return array_filter($rows, static fn($r): bool => is_array($r) && musTrimmed($r[$required] ?? '') !== '');
}

/** Plan the link changes. Refuses a bad address or a missing type before anything is written. */
function musicianPlanLinks(\mysqli $db, int $id, array $posted): array
{
    $stored = musicianChildRows($db, 'tblMusicianExternalLinks', $id);
    /* A row may name its type ("website") instead of giving the number. Turn the
       name into the number first, so it pairs with the right stored link. */
    $unknownName = [];
    $bySlug = null;
    foreach ($posted as $k => $row) {
        $name = mb_strtolower(musTrimmed($row['type'] ?? ''));
        if ($name === '' || (int)($row['type_id'] ?? 0) > 0) continue;
        $bySlug ??= array_column(
            $db->query('SELECT `Id`, `Slug` FROM `tblExternalLinkTypes`')->fetch_all(MYSQLI_ASSOC), 'Id', 'Slug'
        );
        $typeId = $bySlug[$name] ?? $bySlug[MUSICIAN_LEGACY_SLUG_MAP[$name] ?? ''] ?? null;
        if ($typeId === null) $unknownName[$k] = true;
        else $posted[$k]['type_id'] = (int)$typeId;
    }
    [$pairs, $removed] = musicianPairRows($stored, $posted, [
        static fn(array $p, array $s): bool => musicianFormSame($p['url'], $s['Url'])
            && (int)($p['type_id'] ?? 0) === (int)$s['LinkTypeId'],
        static fn(array $p, array $s): bool => musicianFormSame($p['url'], $s['Url']),
    ]);
    /* A stored link keeps its type even when that type is switched off or no longer offered. */
    $allow = [];
    foreach ($pairs as $k => $sid) $allow[$k] = (int)$stored[$sid]['LinkTypeId'];
    normaliseMusicianLinks($db, $posted, $allow); /* throws MusicianLinkAddressException */

    $updates = [];
    $inserts = [];
    $position = 0;
    foreach ($posted as $k => $row) {
        $url = musTrimmed($row['url']);
        $s = isset($pairs[$k]) ? $stored[$pairs[$k]] : null;
        $typeId = (int)($row['type_id'] ?? 0);
        /* An unrecognised type name never changes a stored link's type. */
        if ($s !== null && isset($unknownName[$k])) $typeId = (int)$s['LinkTypeId'];
        if ($s === null || $typeId !== (int)$s['LinkTypeId']) {
            $typeId = resolveMusicianLinkTypeId($db, $row['type_id'] ?? null, $row['type'] ?? null)
                ?? ($s !== null && $typeId === 0 && !isset($row['type']) ? (int)$s['LinkTypeId'] : ($allow[$k] ?? 0));
        }
        if ($s === null) {
            $inserts[] = [
                'type_id'    => $typeId,
                'url'        => $url,
                'label'      => musTrimmed($row['label'] ?? '') ?: null,
                'sort_order' => (int)($row['sort_order'] ?? $position),
            ];
        } else {
            $c = [];
            if (!musicianFormSame($url, $s['Url'])) {
                $c['Url'] = $url;
                $c['Verified'] = 0; /* the tick vouched for the old address */
            }
            if ($typeId !== (int)$s['LinkTypeId']) $c['LinkTypeId'] = $typeId;
            if (array_key_exists('label', $row) && !musicianFormSame($row['label'], $s['Note'])) {
                $c['Note'] = musTrimmed($row['label']) ?: null;
            }
            if (($row['sort_order'] ?? '') !== '' && (int)$row['sort_order'] !== (int)$s['SortOrder']) {
                $c['SortOrder'] = (int)$row['sort_order'];
            }
            if ($c) $updates[(int)$s['Id']] = $c;
        }
        $position++;
    }
    return ['delete' => $removed, 'update' => $updates, 'insert' => $inserts, 'count' => count($posted)];
}

/**
 * Plan the identifier changes of the lists that were sent.
 *
 * @param array<string,array> $lists  Any of 'ipi', 'isni', 'otherid' => posted rows.
 */
function musicianPlanIdentifiers(\mysqli $db, int $id, array $lists): array
{
    $all = musicianChildRows($db, 'tblMusicianIdentifiers', $id);
    $plan = ['delete' => [], 'update' => [], 'insert' => [],
             'keys' => array_map(static fn(array $r): string => (string)$r['IdentifierValue'], $all)];
    foreach ($lists as $list => $posted) {
        $generic = $list === 'otherid';
        $field = $generic ? 'value' : 'number';
        $stored = array_filter($all, static function (array $r) use ($list, $generic): bool {
            $t = (string)$r['IdentifierType'];
            return $generic ? ($t !== 'ipi' && $t !== 'isni') : $t === $list;
        });
        $sameValue = static fn(string $a, string $b): bool => musicianFormSame($a, $b)
            || ($list === 'isni' && preg_match('/\d/', $a) === 1 && canonicaliseIsni($a) === canonicaliseIsni($b));
        [$pairs, $removed] = musicianPairRows($stored, $posted, [
            static fn(array $p, array $s): bool => $sameValue((string)$p[$field], (string)$s['IdentifierValue'])
                && (!$generic || strtolower((string)($p['type'] ?? '')) === strtolower((string)$s['IdentifierType'])),
        ]);
        array_push($plan['delete'], ...$removed);

        foreach ($posted as $k => $row) {
            $s = isset($pairs[$k]) ? $stored[$pairs[$k]] : null;
            $value = musTrimmed($row[$field]);
            $type = $generic ? strtolower(musTrimmed($row['type'] ?? '')) : $list;
            if ($s !== null && ($type === '' || strcasecmp($type, (string)$s['IdentifierType']) === 0)) {
                $type = (string)$s['IdentifierType'];
            }
            $valueChanged = $s === null || !$sameValue($value, (string)$s['IdentifierValue']);
            $typeChanged = $s === null || $type !== (string)$s['IdentifierType'];
            if ($valueChanged || $typeChanged) {
                if ($generic) {
                    $clean = normaliseMusicianOtherId([['type' => $type, 'value' => $value]]);
                    if ($clean === []) {
                        throw new MusicianUpdateRefused("Nothing was saved. “{$value}” is not a valid identifier of that kind. Correct it or remove the row.");
                    }
                    $value = $clean[0]['value'];
                } elseif ($list === 'isni') {
                    if (preg_match('/\d/', $value) !== 1) {
                        throw new MusicianUpdateRefused("Nothing was saved. The ISNI “{$value}” has no digits. Correct it or remove the row.");
                    }
                    $value = canonicaliseIsni($value);
                }
            }
            if ($s === null) {
                $plan['insert'][] = [
                    'type'      => $type,
                    'value'     => $value,
                    'name_used' => musTrimmed($row['name_used'] ?? '') ?: null,
                    'notes'     => musTrimmed($row['notes'] ?? '') ?: null,
                ];
                continue;
            }
            $c = [];
            if ($valueChanged) $c['IdentifierValue'] = $value;
            if ($typeChanged) $c['IdentifierType'] = $type;
            foreach (['name_used' => 'NameUsed', 'notes' => 'Notes'] as $key => $col) {
                if (array_key_exists($key, $row) && !musicianFormSame($row[$key], $s[$col])) {
                    $c[$col] = musTrimmed($row[$key]) ?: null;
                }
            }
            if ($c) $plan['update'][(int)$s['Id']] = $c;
        }
    }
    return $plan;
}

/** Plan the alternative-name changes. */
function musicianPlanAliases(\mysqli $db, int $id, array $posted): array
{
    $stored = musicianChildRows($db, 'tblMusicianAliases', $id);
    [$pairs, $removed] = musicianPairRows($stored, $posted, [
        static fn(array $p, array $s): bool => mb_strtolower(musTrimmed($p['name'])) === mb_strtolower(musTrimmed((string)$s['Name'])),
    ]);
    $updates = [];
    $fresh = [];
    foreach ($posted as $k => $row) {
        if (!isset($pairs[$k])) {
            $fresh[] = $row;
            continue;
        }
        $s = $stored[$pairs[$k]];
        $c = [];
        $text = ['name' => ['Name', 255], 'sort_name' => ['SortName', 255], 'locale' => ['Locale', 35], 'note' => ['Note', 255]];
        foreach ($text as $key => [$col, $max]) {
            if (array_key_exists($key, $row) && !musicianFormSame($row[$key], $s[$col])) {
                $v = mb_substr(musTrimmed($row[$key]), 0, $max);
                $c[$col] = $v !== '' ? $v : null;
            }
        }
        /* An unrecognised kind never changes the stored one. */
        $type = mb_strtolower(musTrimmed($row['type'] ?? ''));
        if (in_array($type, MUSICIAN_ALIAS_TYPE_KEYS, true) && $type !== mb_strtolower((string)$s['Type'])) {
            $c['Type'] = $type;
        }
        if (($row['is_primary'] ?? '') !== '' && (int)!empty($row['is_primary']) !== (int)$s['IsPrimary']) {
            $c['IsPrimary'] = (int)!empty($row['is_primary']);
        }
        if (($row['sort_order'] ?? '') !== '' && (int)$row['sort_order'] !== (int)$s['SortOrder']) {
            $c['SortOrder'] = (int)$row['sort_order'];
        }
        if ($c) $updates[(int)$s['Id']] = $c;
    }
    /* A new row repeating a name already on a kept row is left out, as before. */
    $have = [];
    foreach ($pairs as $k => $sid) $have[mb_strtolower(musTrimmed($posted[$k]['name']))] = true;
    $inserts = array_values(array_filter(
        normaliseMusicianAliases($fresh),
        static fn(array $a): bool => !isset($have[mb_strtolower($a['name'])])
    ));
    return ['delete' => $removed, 'update' => $updates, 'insert' => $inserts, 'count' => count($posted),
            'keys' => array_map(static fn(array $r): string => (string)$r['Name'], $stored)];
}

/**
 * Delete, then change, then add (in that order so a unique key is free again).
 *
 * $unique names the columns a list may not repeat for one musician; the first is
 * the value column. Rows swapping or passing on values are first moved to a
 * temporary value, so each stored row keeps its Id and its other columns. A real
 * repeat still meets the database's unique key and is refused in plain words.
 */
function musicianApplyPlan(\mysqli $db, string $table, int $musicianId, array $plan, array $columns, array $unique = []): void
{
    if ($plan['delete']) {
        $del = $db->prepare("DELETE FROM `{$table}` WHERE `Id` = ? AND `MusicianId` = ?");
        foreach ($plan['delete'] as $rowId) {
            $del->bind_param('ii', $rowId, $musicianId);
            $del->execute();
        }
        $del->close();
    }

    $updates = $plan['update'];
    $rekeyed = array_filter($updates, static fn(array $c): bool => array_intersect_key($c, array_flip($unique)) !== []);
    if (count($rekeyed) > 1) {
        $key = $unique[0];
        foreach ($rekeyed as $rowId => $changes) {
            musicianWriteColumns($db, $table, (int)$rowId, [$key => '~moving~' . $rowId]);
            $updates[$rowId][$key] = $changes[$key] ?? $plan['keys'][$rowId];
        }
    }

    $value = '';
    try {
        foreach ($updates as $rowId => $changes) {
            $value = (string)($unique ? ($changes[$unique[0]] ?? $plan['keys'][$rowId]) : '');
            musicianWriteColumns($db, $table, (int)$rowId, $changes);
        }
        if ($plan['insert']) {
            $names = '`MusicianId`, `' . implode('`, `', array_values($columns)) . '`';
            $marks = implode(', ', array_fill(0, count($columns) + 1, '?'));
            $ins = $db->prepare("INSERT INTO `{$table}` ({$names}) VALUES ({$marks})");
            foreach ($plan['insert'] as $row) {
                $vals = [$musicianId];
                foreach (array_keys($columns) as $col) $vals[] = $row[$col];
                $value = (string)($row['value'] ?? $row['name'] ?? '');
                $ins->bind_param('i' . str_repeat('s', count($columns)), ...$vals);
                $ins->execute();
            }
            $ins->close();
        }
    } catch (\mysqli_sql_exception $e) {
        if ($e->getCode() !== 1062 || !$unique) throw $e;
        throw new MusicianUpdateRefused($table === 'tblMusicianAliases'
            ? "Nothing was saved. The alternative name “{$value}” is listed twice (capital letters and accents do not count as a difference). Remove or change one."
            : "Nothing was saved. The identifier “{$value}” is listed twice for the same kind. Remove or change one.");
    }
}

/**
 * Update one registry row and its lists. The Name is never changed here.
 *
 * @throws MusicianUpdateRefused|MusicianLinkAddressException  Nothing was written.
 *         MusicianUpdateNotFound (a MusicianUpdateRefused) when the id is unknown.
 * @return array{name:string,type:string,before:array,after:array,changed:list<string>,
 *               link_count:?int,ipi_count:?int,isni_count:?int,alias_count:?int}
 */
function musicianUpdateFromInput(\mysqli $db, int $id, array $in): array
{
    musicianCheckInputShape($in);
    $problem = musicianInputProblem($db, $in);
    if ($problem !== null) throw new MusicianUpdateRefused($problem);
    /* Warm the schema probes before the transaction opens. */
    $hasAliases = musicianAliasesTableExists($db);

    $db->begin_transaction();
    try {
        $stmt = $db->prepare('SELECT * FROM `tblMusicians` WHERE `Id` = ? FOR UPDATE');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        if ($row === null) throw new MusicianUpdateNotFound('Person not found.');

        /* A column this install does not have yet is simply not in $row. */
        $has = static fn(string $col): bool => array_key_exists($col, $row);
        $changes = [];
        $text = static function (string $key, string $col, ?string $empty = null) use (&$changes, $in, $row, $has): void {
            if (!array_key_exists($key, $in) || !$has($col) || musicianFormSame($in[$key], $row[$col])) return;
            $v = musTrimmed($in[$key]);
            $changes[$col] = $v !== '' ? $v : $empty;
        };
        $text('notes', 'Notes');
        $text('biography', 'Biography');
        $text('birth_place', 'BirthPlace');
        $text('death_place', 'DeathPlace');
        if (array_key_exists('disambiguation', $in) && $has('Disambiguation')
            && !musicianFormSame($in['disambiguation'], $row['Disambiguation'])) {
            $changes['Disambiguation'] = mb_substr(musTrimmed($in['disambiguation']), 0, 255);
        }
        foreach (['birth_place_id' => 'BirthPlaceId', 'death_place_id' => 'DeathPlaceId'] as $key => $col) {
            if (array_key_exists($key, $in) && $has($col) && (int)$in[$key] !== (int)$row[$col]) {
                $changes[$col] = (int)$in[$key] ?: null;
            }
        }
        foreach (['birth_date' => 'Birth', 'death_date' => 'Death'] as $key => $prefix) {
            if (!array_key_exists($key, $in)) continue;
            $shown = musicianDateInput($db, $row[$prefix . 'Date'], $row[$prefix . 'DatePrecision'] ?? null);
            /* The stored date sent back in full ("1500-01-01" for a year-only
               date) is not a claim to know the day. */
            $storedDate = substr((string)$row[$prefix . 'Date'], 0, 10);
            if (musicianFormSame($in[$key], $shown) || ($storedDate !== '' && musTrimmed($in[$key]) === $storedDate)) continue;
            $p = partialDateParse((string)$in[$key]);
            if (!$p['ok']) throw new MusicianUpdateRefused($prefix . ' date: ' . $p['error']);
            if ((string)$p['date'] !== (string)$row[$prefix . 'Date']) $changes[$prefix . 'Date'] = $p['date'];
            if ($has($prefix . 'DatePrecision') && (string)$p['precision'] !== (string)$row[$prefix . 'DatePrecision']) {
                $changes[$prefix . 'DatePrecision'] = $p['precision'];
            }
        }
        if (array_key_exists('musicbrainz_mbid', $in) && $has('MusicBrainzArtistMBID')
            && !musicianFormSame($in['musicbrainz_mbid'], $row['MusicBrainzArtistMBID'])) {
            $mbid = musicianMbidFromInput((string)$in['musicbrainz_mbid']);
            if ($mbid === null) throw new MusicianUpdateRefused('MusicBrainz artist ID must be an id like 757ea68b-15a5-4a52-9dfe-9bf1a476b0da, or a musicbrainz.org/artist/… address.');
            $clash = musicianMbidClashName($db, $mbid, $id);
            if ($clash !== null) throw new MusicianUpdateRefused("That MusicBrainz artist ID already belongs to '{$clash}'. Merge the two musicians instead if they are the same person.");
            $changes['MusicBrainzArtistMBID'] = $mbid !== '' ? $mbid : null;
        }

        /* ---- Classification: written only when it really differs. ---- */
        $group = (int)($row['IsGroup'] ?? 0);
        $special = (int)($row['IsSpecialCase'] ?? 0);
        $storedType = (string)($row['Type'] ?? ($group ? 'group' : ($special ? 'other' : 'person')));
        $posted = musTrimmed($in['type'] ?? '');
        $newType = null;
        if ($posted !== '' && array_key_exists($posted, MUSICIAN_TYPES)) {
            $differs = $has('Type')
                ? $posted !== $storedType
                : ((int)in_array($posted, ['group', 'orchestra'], true) !== $group
                    || (int)in_array($posted, ['character', 'other'], true) !== $special);
            if ($differs) $newType = $posted;
        } elseif (isset($in['is_group']) || isset($in['is_special_case']) || !empty($in['classification_sent'])) {
            /* The form sends both boxes (an unticked one is simply absent). Any
               other caller's missing flag keeps the stored value, except that
               "is_group: true" on its own replaces a stored special case. */
            $form = !empty($in['classification_sent']);
            $s = isset($in['is_special_case']) ? (int)!empty($in['is_special_case'])
                : ($form || !empty($in['is_group']) ? 0 : $special);
            $g = $s ? 0 : (isset($in['is_group']) ? (int)!empty($in['is_group']) : ($form ? 0 : $group));
            if ($s !== $special || $g !== $group) $newType = $g ? 'group' : ($s ? 'other' : 'person');
        }
        $type = $newType ?? $storedType;
        $individual = $newType !== null
            ? !in_array($newType, ['group', 'orchestra', 'character', 'other'], true)
            : (!$group && !$special);

        /* ---- Name parts. The drawer suggests parts for a row that has none;
               a suggestion sent back untouched is not a change. ---- */
        $partCols = ['first_names' => 'FirstNames', 'surname' => 'Surname', 'suffix' => 'Suffix'];
        $partsChanged = false;
        if ($has('FirstNames')) {
            $noneStored = (string)$row['FirstNames'] . (string)$row['Surname'] . (string)$row['Suffix'] === '';
            foreach ($partCols as $key => $col) {
                if (!array_key_exists($key, $in)) continue;
                $shown = $noneStored ? ($in['suggested_' . $key] ?? '') : $row[$col];
                if (!musicianFormSame($in[$key], $shown)) $partsChanged = true;
            }
        }
        $name = (string)$row['Name'];
        $wanted = isset($in['name']) ? musTrimmed($in['name']) : null;
        if ($partsChanged && $individual) {
            $parts = [];
            foreach ($partCols as $key => $col) {
                $parts[$col] = musTrimmed(array_key_exists($key, $in) ? $in[$key] : $row[$col]);
                if (!musicianFormSame($parts[$col], $row[$col])) $changes[$col] = $parts[$col] !== '' ? $parts[$col] : null;
            }
            if ($parts['FirstNames'] !== '' || $parts['Surname'] !== '') {
                $wanted = composePersonName($parts['FirstNames'], $parts['Surname'], $parts['Suffix']);
            }
        }
        if ($wanted !== null && !musicianFormSame($wanted, $name)) {
            if ($wanted === '') throw new MusicianUpdateRefused('Name is required.');
            throw new MusicianUpdateRefused('Use the Rename action to change a person\'s name — the change cascades to every song that cites them, so it has its own confirmation flow.');
        }
        if (!$individual && $newType !== null) {
            /* Becoming a group or special case: those have no name parts. */
            foreach (['FirstNames', 'Surname', 'Suffix', 'MaidenSurname'] as $col) {
                if ($has($col) && $row[$col] !== null) $changes[$col] = null;
            }
        } elseif ($individual) {
            $text('maiden_surname', 'MaidenSurname');
        }

        /* ---- Child lists: plan (and refuse) before the first write. ---- */
        $linkRows = musicianPostedRows($in, 'links', 'url');
        $links = $linkRows === null ? null : musicianPlanLinks($db, $id, $linkRows);
        $idLists = [];
        foreach (['ipi' => 'number', 'isni' => 'number', 'otherid' => 'value'] as $key => $required) {
            $rows = musicianPostedRows($in, $key, $required);
            if ($rows !== null) $idLists[$key] = $rows;
        }
        $identifiers = $idLists ? musicianPlanIdentifiers($db, $id, $idLists) : null;
        $aliasRows = $hasAliases ? musicianPostedRows($in, 'aliases', 'name') : null;
        $aliases = $aliasRows === null ? null : musicianPlanAliases($db, $id, $aliasRows);

        musicianWriteColumns($db, 'tblMusicians', $id, $changes);
        if ($newType !== null) musicianTypeApply($db, $id, $newType);
        if ($links) {
            musicianApplyPlan($db, 'tblMusicianExternalLinks', $id, $links,
                ['type_id' => 'LinkTypeId', 'url' => 'Url', 'label' => 'Note', 'sort_order' => 'SortOrder']);
        }
        if ($identifiers) {
            musicianApplyPlan($db, 'tblMusicianIdentifiers', $id, $identifiers,
                ['type' => 'IdentifierType', 'value' => 'IdentifierValue', 'name_used' => 'NameUsed', 'notes' => 'Notes'],
                ['IdentifierValue', 'IdentifierType']);
        }
        if ($aliases) {
            musicianApplyPlan($db, 'tblMusicianAliases', $id, $aliases,
                ['name' => 'Name', 'sort_name' => 'SortName', 'type' => 'Type', 'locale' => 'Locale',
                 'is_primary' => 'IsPrimary', 'sort_order' => 'SortOrder', 'note' => 'Note'],
                ['Name']);
        }
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        throw $e;
    }

    return [
        'name'        => $name,
        'type'        => $type,
        'before'      => array_intersect_key($row, $changes),
        'after'       => $changes,
        'changed'     => array_keys($changes),
        'link_count'  => $links['count'] ?? null,
        'ipi_count'   => isset($idLists['ipi']) ? count($idLists['ipi']) : null,
        'isni_count'  => isset($idLists['isni']) ? count($idLists['isni']) : null,
        'alias_count' => $aliases['count'] ?? null,
    ];
}
