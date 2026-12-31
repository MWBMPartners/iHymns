<?php

declare(strict_types=1);

/**
 * iHymns — the book import inbox: what each API action sends and calls (#1766 step 4)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: api.php signs the person in and checks the permission, then hands the
 * request here. This checks what was sent and calls the shared function. The
 * website's own pages use these same actions.
 *
 * Plan: docs/plans/book-import-screens-1766.md sections 3 and 4.6.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox_archive.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox_read.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox_split.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lyrics_review_queue.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox_remove.php';

/**
 * @param array<string,mixed> $query the address's own values
 * @param array<string,mixed> $body  the decoded JSON body of a POST
 * @return array{status:int, body:array<string,mixed>}
 */
function importApi(\mysqli $db, string $action, array $query, array $body, int $userId): array
{
    $bad = importRefusal(422, 'bad_request', 'Something needed was not sent.');
    $text = static function (array $from, string $key): string {
        return is_string($from[$key] ?? null) ? trim($from[$key]) : '';
    };
    $number = static function (array $from, string $key): int {
        $value = $from[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        return is_string($value) && ctype_digit($value) ? (int)$value : 0;
    };

    /* Every decision about a song names the song and the version the person was looking at. */
    $itemId = $number($body, 'itemId');
    $version = $number($body, 'version');
    if (str_starts_with($action, 'admin_import_item_') && ($itemId < 1 || $version < 1)) {
        return $bad;
    }

    switch ($action) {
        case 'admin_import_items':
            return $number($query, 'source') > 0 ? importItemsList($db, $number($query, 'source'),
                ['show' => $text($query, 'show'), 'after' => $number($query, 'after')]) : $bad;
        case 'admin_import_item':
            return $number($query, 'id') > 0 ? importItemView($db, $number($query, 'id')) : $bad;
        case 'admin_import_page_picture':
            return $number($body, 'sourceId') > 0 && $number($body, 'page') > 0
                ? importPagePicture($db, $number($body, 'sourceId'), $number($body, 'page'), $userId) : $bad;
        case 'admin_import_item_edit':
            return is_array($body['draft'] ?? null) ? importItemEdit($db, $itemId, $version, $body['draft'], $userId) : $bad;
        case 'admin_import_item_accept':
            return importItemAccept($db, $itemId, $version, $userId, ($body['confirmDifferent'] ?? false) === true);
        case 'admin_import_item_reject':
            return importItemReject($db, $itemId, $version, $text($body, 'note'), $userId);
        case 'admin_import_item_set_aside':
            return importItemSetAside($db, $itemId, $version, $userId, $text($body, 'note'));
        case 'admin_import_item_already_there':
            return $text($body, 'songId') !== ''
                ? importItemAlreadyThere($db, $itemId, $version, $text($body, 'songId'), $userId) : $bad;
        case 'admin_import_item_reopen':
            return importItemReopen($db, $itemId, $version, $userId);
        case 'admin_import_item_split':
            /* Both count from 0, so a missing one must not be read as the first. */
            if (!is_int($body['section'] ?? null) || !is_int($body['line'] ?? null)) {
                return $bad;
            }
            return importItemSplit($db, $itemId, $version, $body['section'], $body['line'], $userId);
        case 'admin_import_item_join':
            return $number($body, 'otherId') > 0 && $number($body, 'otherVersion') > 0
                ? importItemJoin($db, $itemId, $version, $number($body, 'otherId'), $number($body, 'otherVersion'), $userId) : $bad;
        case 'admin_import_item_correct':
            return $text($body, 'songId') !== ''
                ? importItemSendCorrection($db, $itemId, $version, $text($body, 'songId'), $userId) : $bad;
        case 'admin_import_clear_preview':
            return $number($query, 'source') > 0 ? importSourceClearPreview($db, $number($query, 'source')) : $bad;
        case 'admin_import_clear':
            return $number($body, 'sourceId') > 0 && $text($body, 'fingerprint') !== ''
                ? importSourceClear($db, $number($body, 'sourceId'), $text($body, 'fingerprint'), $userId) : $bad;
        case 'admin_import_search':
            return importArchiveSearch($db, $text($query, 'q'), max(1, $number($query, 'page')));
        case 'admin_import_look':
            return importArchiveLook($db, $text($query, 'item'));
        case 'admin_import_sources':
            return importSourcesList($db);
        case 'admin_import_source':
            return $number($query, 'id') > 0 ? importSourceView($db, $number($query, 'id')) : $bad;
        case 'admin_import_source_add':
            return $text($body, 'item') !== '' ? importArchiveAdd($db, $text($body, 'item'), $text($body, 'partLabel'), $userId) : $bad;
        case 'admin_import_source_update':
            if ($number($body, 'sourceId') < 1 || $number($body, 'version') < 1) {
                return $bad;
            }
            return importSourceUpdate($db, $number($body, 'sourceId'), $number($body, 'version'),
                ['partLabel' => $text($body, 'partLabel'), 'language' => $text($body, 'language')], $userId);
        case 'admin_import_source_book':
            if ($number($body, 'sourceId') < 1 || $number($body, 'songbookId') < 1) {
                return $bad;
            }
            $answer = importSourceSetTarget($db, $number($body, 'sourceId'), $number($body, 'songbookId'));
            if ($answer['status'] === 200) {
                logActivity('import.source.book', 'import_source', (string)$number($body, 'sourceId'),
                    ['songbookId' => $number($body, 'songbookId')], 'success', $userId);
            }
            return $answer;
        case 'admin_import_check':
            if ($number($body, 'sourceId') < 1) {
                return $bad;
            }
            return importArchiveCheck($db, $number($body, 'sourceId'), $text($body, 'kind'), ($body['ticked'] ?? false) === true,
                $text($body, 'reason'), $userId);
        case 'admin_import_read_start':
            return $number($body, 'sourceId') > 0
                ? importReadStart($db, $number($body, 'sourceId'), $text($body, 'clientRef'), $userId) : $bad;
        case 'admin_import_read_next':
            return $number($body, 'runId') > 0 ? importReadNext($db, $number($body, 'runId'), $userId) : $bad;
        case 'admin_import_read_stop':
            return $number($body, 'runId') > 0 ? importReadStop($db, $number($body, 'runId'), $userId) : $bad;
    }
    return importRefusal(404, 'unknown_action', 'There is no such action.');
}

/**
 * ELI5: the proposed-corrections list and the answers to it. api.php has checked
 * `review_lyrics_queue`, and each shared function checks the person again.
 *
 * @param array<string,mixed> $query the address's own values
 * @param array<string,mixed> $body  the decoded JSON body of a POST
 * @return array{status:int, body:array<string,mixed>}
 */
function importQueueApi(\mysqli $db, string $action, array $query, array $body, int $userId): array
{
    $bad = importRefusal(422, 'bad_request', 'Something needed was not sent.');
    $number = static function (mixed $value): int {
        if (is_int($value)) {
            return $value;
        }
        return is_string($value) && ctype_digit($value) ? (int)$value : 0;
    };
    switch ($action) {
        case 'admin_lyrics_queue':
            return lyricsQueueList($db, $userId);
        case 'admin_lyrics_queue_entry':
            $id = $number($query['id'] ?? null);
            return $id > 0 ? lyricsQueueGet($db, $id, $userId) : $bad;
        case 'admin_lyrics_queue_decide':
            $id = $number($body['queueId'] ?? null);
            if ($id < 1) {
                return $bad;
            }
            return lyricsQueueDecide($db, $id, is_string($body['decision'] ?? null) ? $body['decision'] : '',
                is_string($body['note'] ?? null) ? $body['note'] : null, $userId, [
                    'proposalSha' => is_string($body['proposalSha'] ?? null) ? $body['proposalSha'] : '',
                    'confirmDrop' => ($body['confirmDrop'] ?? false) === true,
                ]);
    }
    return importRefusal(404, 'unknown_action', 'There is no such action.');
}
