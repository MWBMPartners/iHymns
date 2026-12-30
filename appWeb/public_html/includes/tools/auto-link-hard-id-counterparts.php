<?php

declare(strict_types=1);

/* @pd-scope-exempt-file: a staff batch tool that links counterparts; curators see every song (#2280). */

/**
 * iHymns — Hard-key counterpart auto-promoter (#1125)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Finds songs that share an EXACT hard external identifier (ISWC / CCLI /
 * ISRC) across different songbooks and offers each set as one tblSongLinks
 * counterpart group. A shared code is strong but not proof (D-188), so nothing
 * is linked until a person has seen the list and ticked the group (D-187,
 * #2441 step 6): the first call lists, the second links what was ticked. A
 * group holding two songs with different words is listed and cannot be linked
 * here.
 *
 * This file is a PURE LIBRARY (function definitions only — no top-level work), so
 * it is safe to `require` from the page handler AND from a unit test. It lives
 * under includes/tools/ (web-blocked by the parent .htaccess "Deny from all" on
 * includes/) and is reachable only via PHP require, never a direct HTTP GET —
 * the same placement rationale as build-song-link-suggestions.php (#937).
 *
 * Web entry: /manage/duplicate-songs (POST action=auto_link), gated on the
 * manage_duplicate_songs entitlement (a bulk write).
 *
 * DESIGN INVARIANTS:
 *  - CROSS-BOOK ONLY. Two songs sharing an id within the SAME songbook are NOT
 *    counterparts (the cross-book HAVING + the same-official-songbook drop both
 *    enforce this); a same-official-songbook collision is the §2 "different hymns
 *    sharing a title" case, never auto-linked.
 *  - RESPECT THE CURATOR. A candidate group with ANY dismissed internal pair
 *    (tblSongLinkSuggestionsDismissed) is skipped wholesale — a dismissal is an
 *    explicit "not the same hymn", which overrides even a shared code. A song
 *    dismissed against ANY song already in the group it would join is left out,
 *    even when that song does not carry the code.
 *  - NEVER AUTO-MERGE GROUPS. A candidate spanning ≥2 existing tblSongLinks
 *    groups is skipped + counted as a conflict (a group merge is a curator call).
 *  - IDEMPOTENT. A second run finds the songs already grouped and links 0.
 *  - STRICT-safe. Optional tables (suggestions / dismissed) and the Origin column
 *    are existence-gated, so this runs on an un-migrated install too (the #1228
 *    white-screen lesson) — without Origin it tags the link via Note instead.
 */

/**
 * PURE planning step (no DB) — decide, per candidate group, what to link.
 *
 * Kept pure so the eligibility rules (same-official drop, cross-book requirement,
 * dismissal suppression, existing-group join/conflict) are unit-testable without
 * a database (tests/php/test-auto-link-hard-id.php).
 *
 * @param array $candidateGroups Each: ['idType'=>'iswc'|'ccli'|'isrc',
 *              'members'=>[ ['sid'=>string,'book'=>string,'official'=>bool], … ]].
 * @param array $existingGroupOf  sid => existing tblSongLinks GroupId (int).
 * @param array $dismissedPairs   set keyed by "A|B" (canonical A<B) => true.
 * @param array $groupBooks       GroupId => [songbook => true] for every member of
 *              each existing group, so a group never gains a second song of a book (D-193).
 * @return array ['decisions'=>[ ['idType','target'=>'new'|int,'insert'=>[sid],'members'=>[sid]] ],
 *                'counts'=>['skippedNotCounterpart','skippedDismissed','skippedConflict','skippedLinked']]
 */
function autoLinkPlanGroups(array $candidateGroups, array $existingGroupOf, array $dismissedPairs, array $groupBooks = []): array
{
    $decisions = [];
    $counts = [
        'skippedNotCounterpart' => 0,
        'skippedDismissed'      => 0,
        'skippedConflict'       => 0,
        'skippedLinked'         => 0,
    ];

    foreach ($candidateGroups as $g) {
        $members = $g['members'] ?? [];

        /* (1) Drop same-official-songbook collisions: a member in an OFFICIAL book
           that appears ≥2× in this group is almost certainly a DIFFERENT hymn that
           merely shares the id/title (mirrors the page's $distinct rule). */
        $bookCount = [];
        foreach ($members as $m) {
            $bookCount[$m['book']] = ($bookCount[$m['book']] ?? 0) + 1;
        }
        $kept = [];
        foreach ($members as $m) {
            $collision = !empty($m['official']) && ($bookCount[$m['book']] ?? 0) >= 2;
            if (!$collision) { $kept[] = $m; }
        }

        /* Re-check counterpart eligibility on the survivors: ≥2 distinct songs
           spanning ≥2 distinct books. */
        $sids  = array_values(array_unique(array_map(static fn($m) => $m['sid'], $kept)));
        $books = array_values(array_unique(array_map(static fn($m) => $m['book'], $kept)));
        if (count($sids) < 2 || count($books) < 2) {
            $counts['skippedNotCounterpart']++;
            continue;
        }

        /* (2) Dismissal suppression — skip the whole group if ANY internal pair was
           dismissed (an explicit curator override beats a shared code). */
        $dismissed = false;
        $n = count($sids);
        for ($i = 0; $i < $n && !$dismissed; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $a = $sids[$i]; $b = $sids[$j];
                if ($a > $b) { [$a, $b] = [$b, $a]; }
                if (isset($dismissedPairs[$a . '|' . $b])) { $dismissed = true; break; }
            }
        }
        if ($dismissed) { $counts['skippedDismissed']++; continue; }

        /* (3) Existing counterpart-group membership among the survivors. */
        $gids = [];
        foreach ($sids as $sid) {
            if (isset($existingGroupOf[$sid])) { $gids[(int)$existingGroupOf[$sid]] = true; }
        }
        if (count($gids) >= 2) { $counts['skippedConflict']++; continue; } /* never auto-merge groups */

        if (count($gids) === 1) {
            $target = (int)array_key_first($gids);
            $insert = array_values(array_filter($sids, static fn($sid) => !isset($existingGroupOf[$sid])));
            if (!$insert) { $counts['skippedLinked']++; continue; } /* all already linked */
        } else {
            $target = 'new';
            $insert = $sids;
        }

        /* A dismissal against ANY song already in the target group keeps the new song out, whether or not
           that song shares the code. */
        if ($target !== 'new') {
            $there = array_map('strval', array_keys($existingGroupOf, $target, true));
            $before = count($insert);
            $insert = array_values(array_filter($insert, static function (string $sid) use ($there, $dismissedPairs): bool {
                foreach ($there as $other) {
                    $pair = $sid < $other ? $sid . '|' . $other : $other . '|' . $sid;
                    if (isset($dismissedPairs[$pair])) { return false; }
                }
                return true;
            }));
            $counts['skippedDismissed'] += $before - count($insert);
            if (!$insert) { continue; }
        }

        /* (4) D-193 — a group never gains two songs of one songbook. A book the group already holds takes no
           more, and of two new songs of one book neither is chosen: a person decides which. */
        $bookOf = array_column($kept, 'book', 'sid');
        $held = $target === 'new' ? [] : ($groupBooks[$target] ?? []);
        foreach ($sids as $sid) {
            if (isset($existingGroupOf[$sid])) { $held[$bookOf[$sid]] = true; }
        }
        $per = array_count_values(array_map(static fn($sid) => $bookOf[$sid], $insert));
        $insert = array_values(array_filter($insert, static fn($sid) => !isset($held[$bookOf[$sid]]) && $per[$bookOf[$sid]] === 1));
        if (count($insert) < ($target === 'new' ? 2 : 1)) { $counts['skippedNotCounterpart']++; continue; }
        $sids = array_values(array_filter($sids, static fn($sid) => isset($existingGroupOf[$sid]) || in_array($sid, $insert, true)));

        $decisions[] = [
            'idType'  => (string)($g['idType'] ?? ''),
            'target'  => $target,
            'insert'  => $insert,
            'members' => $sids,
        ];
    }

    return ['decisions' => $decisions, 'counts' => $counts];
}

/**
 * Every group that could be linked now. Reads only; nothing is written.
 *
 * Each group holds every song the counterpart group would have afterwards (the
 * ones already in it included) and the words answer of each pair of them, the
 * words alone, so a recorded translation reads as different. `key` changes when
 * the songs or an answer change, so a tick can be checked against what was
 * shown.
 *
 * @return array{groups:list<array{key:string, codes:list<string>, target:int|string, insert:list<string>,
 *     songs:list<array{id:string,title:string,songbook:string,linked:bool}>,
 *     pairs:list<array{a:string,b:string,words:string}>, linkable:bool}>, counts:array<string,int>}
 */
function autoLinkListHardIdGroups(\mysqli $db): array
{
    /* Fixed allow-list: maps an origin label → the exact tblSongs column. The
       column name is interpolated into SQL, so it MUST come only from this
       hardcoded map (never user input) — rule #5. */
    $ID_COLS = ['iswc' => 'Iswc', 'ccli' => 'Ccli', 'isrc' => 'Isrc'];

    $tblExists = static function (\mysqli $db, string $t): bool {
        $st = $db->prepare(
            "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1"
        );
        $st->bind_param('s', $t);
        $st->execute();
        $ok = $st->get_result()->fetch_row() !== null;
        $st->close();
        return $ok;
    };

    $dismissedExists = $tblExists($db, 'tblSongLinkSuggestionsDismissed');

    /* Existing memberships (the link table only holds already-linked songs — small). */
    $existingGroupOf = [];
    if ($r = $db->query('SELECT SongId, GroupId FROM tblSongLinks')) {
        while ($row = $r->fetch_assoc()) { $existingGroupOf[(string)$row['SongId']] = (int)$row['GroupId']; }
        $r->close();
    }

    /* The songbooks each group already holds (D-193). */
    $groupBooks = [];
    /* @disabled-visible: admin surface (#1765) — every member counts, shown or not. */
    if ($r = $db->query('SELECT l.GroupId, s.SongbookAbbr FROM tblSongLinks l JOIN tblSongs s ON s.SongId = l.SongId')) {
        while ($row = $r->fetch_assoc()) { $groupBooks[(int)$row['GroupId']][(string)$row['SongbookAbbr']] = true; }
        $r->close();
    }

    /* Curator-dismissed pairs (canonical A<B). */
    $dismissedPairs = [];
    if ($dismissedExists && ($r = $db->query('SELECT SongIdA, SongIdB FROM tblSongLinkSuggestionsDismissed'))) {
        while ($row = $r->fetch_assoc()) {
            /* Keyed by the pair's order, whatever order it was stored in (#2441). */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'duplicate_song_groups.php';
            $dismissedPairs[duplicateSongPairKey((string)$row['SongIdA'], (string)$row['SongIdB'])] = true;
        }
        $r->close();
    }

    $counts = ['skippedNotCounterpart' => 0, 'skippedDismissed' => 0,
        'skippedConflict' => 0, 'skippedLinked' => 0, 'skippedSuspect' => 0];
    $proposals = [];
    $membersOf = [];
    foreach ($existingGroupOf as $sid => $gid) { $membersOf[$gid][] = (string)$sid; }

    /* Guard against PLACEHOLDER ids that would auto-link a huge false group
       (e.g. Ccli='0' / 'N/A' / 'traditional' shared across many books, or a key
       so generic it spans implausibly many songs). The manual page can surface
       these for a human to ignore; the auto-writer must not act on them. */
    $suspectKey = static function (string $key, int $memberCount): bool {
        $k = trim($key);
        if (mb_strlen($k) < 4) { return true; }                 /* real ISWC≈11 / ISRC≈12 / CCLI≥4 */
        if (preg_match('/^[0\-\s\.]+$/', $k)) { return true; }   /* all zeros / dashes / dots */
        $placeholders = ['n/a', 'na', 'none', 'null', 'nil', 'tbd', 'unknown', 'public domain',
                         'pd', 'traditional', 'trad', 'various', '0000', '00000'];
        if (in_array(mb_strtolower($k), $placeholders, true)) { return true; }
        if ($memberCount > 50) { return true; }                  /* explosion = almost surely a placeholder */
        return false;
    };

    foreach ($ID_COLS as $idType => $col) {
        /* All members of cross-book groups that share a non-empty value of $col.
           TRIM(col) <> '' excludes both NULL (Iswc/Isrc) and '' (Ccli's NOT-NULL
           placeholder) in one predicate. $col is a hardcoded constant (allow-list). */
        /* #1694 — both the outer scan AND the shared-keys subquery are
           filtered: a hidden song must neither be auto-linked nor keep a
           group alive by contributing to the HAVING counts.
           @disabled-visible: admin surface (#1765) — this batch tool is
           reachable only from /manage/duplicate-songs; a song in a disabled
           songbook is exactly the kind of row a curator still needs to see
           auto-link suggestions for (disabled ≠ deleted, and the admin
           surface always sees everything). */
        require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'song_soft_delete.php';
        $sql =
            "SELECT LOWER(TRIM(s.`{$col}`)) AS HardKey, s.SongId,
                    s.SongbookAbbr, COALESCE(sb.IsOfficial, 0) AS IsOfficial
               FROM tblSongs s
               LEFT JOIN tblSongbooks sb ON sb.Abbreviation = s.SongbookAbbr
              WHERE TRIM(s.`{$col}`) <> ''
                AND " . songVisibleSql($db, 's') . "
                AND LOWER(TRIM(s.`{$col}`)) IN (
                      SELECT k FROM (
                        SELECT LOWER(TRIM(s2.`{$col}`)) AS k FROM tblSongs s2
                         WHERE TRIM(s2.`{$col}`) <> ''
                           AND " . songVisibleSql($db, 's2') . "
                         GROUP BY LOWER(TRIM(s2.`{$col}`))
                        HAVING COUNT(DISTINCT s2.SongId) > 1
                           AND COUNT(DISTINCT s2.SongbookAbbr) > 1
                         LIMIT 5000
                      ) AS shared_keys
                    )
              ORDER BY HardKey, s.SongId";
        /* NB: the LIMIT lives in a DERIVED TABLE, not directly in the IN() —
           MySQL rejects "LIMIT & IN subquery" (error 1235) otherwise. */
        $byKey = [];
        if ($res = $db->query($sql)) {
            while ($row = $res->fetch_assoc()) {
                $byKey[(string)$row['HardKey']][] = [
                    'sid'      => (string)$row['SongId'],
                    'book'     => (string)$row['SongbookAbbr'],
                    'official' => ((int)$row['IsOfficial'] === 1),
                ];
            }
            $res->free();
        }
        $candidateGroups = [];
        foreach ($byKey as $key => $members) {
            if ($suspectKey((string)$key, count($members))) { $counts['skippedSuspect']++; continue; }
            $candidateGroups[] = ['idType' => $idType, 'members' => $members];
        }

        /* Planned against the links as they are; two codes naming the same songs are one group. */
        $plan = autoLinkPlanGroups($candidateGroups, $existingGroupOf, $dismissedPairs, $groupBooks);
        foreach ($plan['counts'] as $k => $v) { $counts[$k] += $v; }
        foreach ($plan['decisions'] as $d) {
            $insert = $d['insert'];
            sort($insert, SORT_STRING);
            $same = $d['target'] . '|' . implode(',', $insert);
            if (isset($proposals[$same])) { $proposals[$same]['codes'][] = $idType; continue; }
            $all = $d['target'] === 'new' ? $insert : array_merge($membersOf[(int)$d['target']] ?? [], $insert);
            sort($all, SORT_STRING);
            $proposals[$same] = ['codes' => [$idType], 'target' => $d['target'], 'insert' => $insert, 'all' => $all];
        }
    }

    return ['groups' => autoLinkDescribeGroups($db, array_values($proposals)), 'counts' => $counts];
}

/**
 * Add titles, books and words answers to the proposals. Words are read in
 * batches, so a long list does not hold every song's words at once.
 *
 * @param list<array{codes:list<string>, target:int|string, insert:list<string>, all:list<string>}> $proposals
 */
function autoLinkDescribeGroups(\mysqli $db, array $proposals): array
{
    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'song_match_index.php';   /* songMatchLoad() */
    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'song_similarity.php';

    $out = [];
    $batch = [];
    $ids = [];
    $flush = static function () use (&$batch, &$ids, &$out, $db): void {
        $songs = [];
        foreach (array_chunk(array_keys($ids), SONG_MATCH_BATCH) as $chunk) {
            $songs += songMatchLoad($db, array_map('strval', $chunk));
        }
        foreach ($batch as $p) {
            $present = array_values(array_filter($p['all'], static fn(string $id): bool => isset($songs[$id])));   /* a removed member has no words to compare */
            $pairs = [];
            $different = false;
            foreach ($present as $i => $a) {
                foreach (array_slice($present, $i + 1) as $b) {
                    $words = ihymns_sim_compare($songs[$b], $songs[$a])['words'];
                    $different = $different || $words === 'different';
                    $pairs[] = ['a' => $a, 'b' => $b, 'words' => $words];
                }
            }
            $out[] = [
                'key'      => hash('sha256', (string)json_encode([$p['target'], $p['insert'], $pairs])),
                'codes'    => $p['codes'],
                'target'   => $p['target'],
                'insert'   => $p['insert'],
                'held'     => array_values(array_diff($p['all'], $p['insert'])),   /* every song of the group being joined, removed ones too */
                'songs'    => array_map(static fn(string $id): array => ['id' => $id, 'title' => (string)$songs[$id]['title'],
                    'songbook' => (string)$songs[$id]['songbook'], 'linked' => !in_array($id, $p['insert'], true)], $present),
                'pairs'    => $pairs,
                'linkable' => !$different,
            ];
        }
        $batch = [];
        $ids = [];
    };
    foreach ($proposals as $p) {
        $batch[] = $p;
        $ids += array_flip($p['all']);
        if (count($ids) >= SONG_MATCH_BATCH) { $flush(); }
    }
    if ($batch !== []) { $flush(); }
    return $out;
}

/**
 * Link the ticked groups. Every tick is checked against the list as it is now
 * before anything is written. Each group is then written in turn with every
 * other linking; one whose link group changed in between counts as failed.
 *
 * @param list<string> $keys      `key` of each ticked group, from autoLinkListHardIdGroups().
 * @param int|null     $createdBy tblUsers.Id of the operator (audit), or null.
 * @return array{ok:bool, status?:int, reason?:string, error?:string, groupsCreated?:int, songsLinked?:int, joined?:int, failed?:int, failures?:list<string>}
 */
function autoLinkHardIdGroups(\mysqli $db, array $keys, ?int $createdBy): array
{
    $keys = array_values(array_unique($keys));
    if ($keys === []) {
        return ['ok' => false, 'status' => 400, 'error' => 'Tick at least one group to link.'];
    }
    $changed = ['ok' => false, 'status' => 409, 'reason' => 'groups_changed',
        'error' => 'Nothing was linked: the songs have changed since the list was shown. Open the list again.'];
    $now = array_column(autoLinkListHardIdGroups($db)['groups'], null, 'key');
    $ticked = [];
    $seen = [];
    foreach ($keys as $key) {
        $g = $now[$key] ?? null;
        if ($g === null) { return $changed; }
        if (!$g['linkable']) {
            return ['ok' => false, 'status' => 409, 'reason' => 'words_differ',
                'error' => 'Nothing was linked: a ticked group holds songs with different words.'];
        }
        /* Linking one group changes any other that shares a song or a link group with it. */
        $uses = array_column($g['songs'], 'id');
        if ($g['target'] !== 'new') { $uses[] = 'group ' . $g['target']; }
        foreach ($uses as $u) {
            if (isset($seen[$u])) {
                /* Songs come first in $uses, so a shared song is named before the shared link group is. */
                $title = array_column($g['songs'], 'title', 'id')[$u] ?? null;
                $what = $title === null ? 'would join the same group of linked songs' : "share {$title} ({$u})";
                return ['error' => "Nothing was linked: two ticked groups {$what}. Tick one of them, then open the list again."] + $changed;
            }
            $seen[$u] = true;
        }
        $ticked[] = $g;
    }

    $has = static function (string $sql) use ($db): bool { return $db->query($sql)->fetch_row() !== null; };
    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'song_link_admin.php';   /* songLinkNumberLock(), songLinkLock() */
    $originCol  = $has("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongLinks' AND COLUMN_NAME = 'Origin'");
    $suggExists = $has("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongLinkSuggestions'");

    /* Prepared inserts (one shape per Origin-availability). */
    if ($originCol) {
        $ins = $db->prepare('INSERT INTO tblSongLinks (GroupId, SongId, Note, Origin, CreatedBy) VALUES (?, ?, ?, ?, ?)');
    } else {
        $ins = $db->prepare('INSERT INTO tblSongLinks (GroupId, SongId, Note, CreatedBy) VALUES (?, ?, ?, ?)');
    }
    $delSugg = $suggExists ? $db->prepare('DELETE FROM tblSongLinkSuggestions WHERE SongIdA = ? AND SongIdB = ?') : null;

    $result = ['ok' => true, 'groupsCreated' => 0, 'songsLinked' => 0, 'joined' => 0, 'failed' => 0, 'failures' => []];
    $fail = static function (array $g, string $why) use (&$result): void {
        $result['failed']++;
        $result['failures'][] = implode(', ', $g['insert']) . ': ' . $why;
        error_log('[auto-link] group not linked (' . implode(', ', $g['insert']) . '): ' . $why);
    };
    foreach ($ticked as $g) {
        $idType = $g['codes'][0];
        $note   = $originCol ? '' : ('auto-link: shared ' . strtoupper($idType));
        $origin = 'auto-' . $idType;
        $isNew  = $g['target'] === 'new';
        /* Joining as well as a new number: the list was read without the turn, so what it says may be old. */
        if (!songLinkNumberLock($db)) { $fail($g, 'other songs were being linked. Try again.'); continue; }
        try {
            $db->begin_transaction();
            /* Before any read, so the reads below see what an earlier linking wrote. */
            songLinkLock($db, array_column($g['songs'], 'id'));
            if ($isNew) {
                /* MAX+1, as the manual link actions; safe under songLinkNumberLock(). */
                $groupId = (int)$db->query('SELECT COALESCE(MAX(GroupId), 0) + 1 FROM tblSongLinks')->fetch_row()[0];
            } else {
                $groupId = (int)$g['target'];
                $sel = $db->prepare('SELECT SongId FROM tblSongLinks WHERE GroupId = ? FOR UPDATE');
                $sel->bind_param('i', $groupId);
                $sel->execute();
                $there = array_column($sel->get_result()->fetch_all(MYSQLI_NUM), 0);
                $sel->close();
                /* Exactly those listed: a newcomer's words and songbook were never checked. */
                if (array_diff($there, $g['held']) !== [] || array_diff($g['held'], $there) !== []) {
                    $db->rollback();
                    $fail($g, 'the group it was to join has changed. Open the list again.');
                    continue;
                }
            }
            foreach ($g['insert'] as $sid) {
                if ($originCol) {
                    $ins->bind_param('isssi', $groupId, $sid, $note, $origin, $createdBy);
                } else {
                    $ins->bind_param('issi', $groupId, $sid, $note, $createdBy);
                }
                $ins->execute();
            }
            $db->commit();
        } catch (\Throwable $e) {
            try { $db->rollback(); } catch (\Throwable $_) {}
            error_log('[auto-link] ' . $e->getMessage());   /* may name tables: logged, not shown */
            $fail($g, 'it could not be saved.');   /* a UNIQUE race or a vanished song does not abort the others */
            continue;
        } finally {
            songLinkNumberUnlock($db);
        }

        $result['songsLinked'] += count($g['insert']);
        if ($isNew) { $result['groupsCreated']++; } else { $result['joined'] += count($g['insert']); }

        /* Best-effort: drop now-resolved fuzzy suggestion rows for every pair. */
        if ($delSugg) {
            foreach ($g['pairs'] as $pair) {
                [$a, $b] = [$pair['a'], $pair['b']];
                if ($a > $b) { [$a, $b] = [$b, $a]; }
                try { $delSugg->bind_param('ss', $a, $b); $delSugg->execute(); }
                catch (\Throwable $_) { /* best-effort */ }
            }
        }
    }

    $ins->close();
    if ($delSugg) { $delSugg->close(); }

    return $result;
}
