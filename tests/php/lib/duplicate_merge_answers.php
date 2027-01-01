<?php

declare(strict_types=1);

/**
 * iHymns — answering a merge's questions in a test (#2508, D-238)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * A merge with questions answers 409 `details_ask` and changes nothing. This merges
 * again with every question shown, and all of them answered yes or none.
 */

function mergeAnswering(\mysqli $db, bool $yes, string $a, string $b, bool $force = false, ?int $userId = null, bool $differ = false,
    bool $wordsOk = false, ?array $arriving = null, bool $chordsOk = false): array
{
    $r = duplicateSongMergeExecute($db, $a, $b, $force, $userId, $differ, $wordsOk, $arriving, $chordsOk);
    if (($r['reason'] ?? '') !== 'details_ask') { return $r; }
    $keys = array_column($r['details']['ask'], 'key');
    return duplicateSongMergeExecute($db, $a, $b, $force, $userId, $differ, $wordsOk, $arriving, $chordsOk, $keys, $yes ? $keys : []);
}
