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

    switch ($action) {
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
