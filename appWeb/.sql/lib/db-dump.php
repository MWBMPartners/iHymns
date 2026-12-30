<?php

declare(strict_types=1);

/**
 * iHymns — reading a database backup file (#2375)
 * ===============================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: a backup is a long list of database instructions. Before a restore
 * changes anything, these functions cut the file into single instructions, make
 * sure each one is a kind our own backups write, and make sure the file is all
 * there.
 *
 * Plain functions only. It loads nothing from the public folder, so it works
 * from the command line and from the Setup page alike (the public folder is
 * named differently on each site).
 *
 * @see appWeb/.sql/restore.php
 * @see docs/plans/backup-restore-2375.md
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'restore-marker.php';

/** A backup file that must not be used. Nothing has been changed when this is thrown by a check. */
final class IhymnsDumpError extends \RuntimeException
{
}

/** The load stopped before it had removed anything: the database is as it was. */
final class IhymnsDumpUntouched extends \RuntimeException
{
}

/**
 * The file's text, a piece at a time.
 *
 * A packed (.gz) file is unpacked here with inflate rather than gzread(),
 * because gzread() accepts a file that was cut short and says nothing.
 *
 * @param int $chunkSize How many bytes of the file to read at a time.
 * @return \Generator<int, string>
 * @link https://www.php.net/manual/en/function.inflate-get-status.php
 */
function ihymnsDumpChunks(string $path, int $chunkSize = 65536): \Generator
{
    $handle = is_file($path) ? @fopen($path, 'rb') : false;
    if ($handle === false) {
        throw new IhymnsDumpError('The backup file cannot be opened.');
    }
    try {
        $inflate = str_ends_with($path, '.gz') ? inflate_init(ZLIB_ENCODING_GZIP) : null;
        while (!feof($handle)) {
            $piece = fread($handle, max(1, $chunkSize));
            if ($piece === false) {
                throw new IhymnsDumpError('The backup file cannot be read.');
            }
            if ($piece === '') {
                continue;
            }
            if ($inflate !== null) {
                $piece = @inflate_add($inflate, $piece);
                if ($piece === false) {
                    throw new IhymnsDumpError('The backup file is damaged: it cannot be unpacked.');
                }
            }
            if ($piece !== '') {
                yield $piece;
            }
        }
        if ($inflate !== null) {
            clearstatcache(true, $path);
            if (inflate_get_status($inflate) !== ZLIB_STREAM_END || inflate_get_read_len($inflate) !== filesize($path)) {
                throw new IhymnsDumpError('The backup file is cut short or damaged.');
            }
        }
    } finally {
        fclose($handle);
    }
}

/**
 * Cut the text into statements and comment lines.
 *
 * Yields ['sql', statement without its semicolon] and ['comment', line]. It
 * gives the same answer however the text is split into pieces: whenever it
 * needs to see a later byte, it keeps what it has and waits for the next piece.
 *
 * Inside '…' or "…" a backslash always takes the next byte with it, so a value
 * that ends in a backslash still ends at its own closing quote.
 *
 * Comments that the database runs (slash-star-exclamation) stay part of the statement.
 *
 * @param iterable<string> $chunks
 * @return \Generator<int, array{0: string, 1: string}>
 * @link https://dev.mysql.com/doc/refman/8.0/en/comments.html
 */
function ihymnsDumpPieces(iterable $chunks): \Generator
{
    $withEnd = (static function () use ($chunks): \Generator {
        foreach ($chunks as $chunk) {
            yield [$chunk, false];
        }
        yield ['', true];
    })();

    $buf = '';
    $sql = '';
    $comment = '';
    $state = '';   /* '' | a quote character | 'line' | 'block' */

    foreach ($withEnd as [$chunk, $atEnd]) {
        $buf .= $chunk;
        $len = strlen($buf);
        $i = 0;
        while ($i < $len) {
            if ($state === '') {
                $run = strcspn($buf, "'\"`;-#/", $i);
                if ($run > 0) {
                    $sql .= substr($buf, $i, $run);
                    $i += $run;
                    continue;
                }
                $ch = $buf[$i];
                if ($ch === ';') {
                    $statement = trim($sql);
                    $sql = '';
                    $i++;
                    if ($statement !== '') {
                        yield ['sql', $statement];
                    }
                } elseif ($ch === "'" || $ch === '"' || $ch === '`') {
                    $state = $ch;
                    $sql .= $ch;
                    $i++;
                } elseif ($ch === '#') {
                    $state = 'line';
                    $comment = '';
                } elseif ($ch === '-') {
                    if ($i + 2 >= $len && !$atEnd) {
                        break;
                    }
                    $third = $buf[$i + 2] ?? '';
                    if (($buf[$i + 1] ?? '') === '-' && ($third === '' || ctype_space($third) || ctype_cntrl($third))) {
                        $state = 'line';
                        $comment = '';
                    } else {
                        $sql .= $ch;
                        $i++;
                    }
                } else { /* '/' */
                    if ($i + 3 >= $len && !$atEnd) {
                        break;
                    }
                    $third = $buf[$i + 2] ?? '';
                    $runs = $third === '!' || ($third === 'M' && ($buf[$i + 3] ?? '') === '!');
                    if (($buf[$i + 1] ?? '') === '*' && !$runs) {
                        $state = 'block';
                        $i += 2;
                    } else {
                        $sql .= $ch;
                        $i++;
                    }
                }
            } elseif ($state === 'line') {
                $run = strcspn($buf, "\n", $i);
                $comment .= substr($buf, $i, $run);
                $i += $run;
                if ($i < $len) {
                    yield ['comment', rtrim($comment, "\r")];
                    $state = '';
                    $sql .= "\n";
                    $i++;
                }
            } elseif ($state === 'block') {
                $close = strpos($buf, '*/', $i);
                if ($close === false) {
                    /* Keep a last '*' in case the '/' starts the next piece. */
                    $i = $len - (($buf[$len - 1] === '*' && $len - 1 >= $i) ? 1 : 0);
                    break;
                }
                $i = $close + 2;
                $state = '';
                $sql .= ' ';
            } else {
                $run = strcspn($buf, $state === '`' ? '`' : $state . '\\', $i);
                $sql .= substr($buf, $i, $run);
                $i += $run;
                if ($i >= $len) {
                    break;
                }
                if ($buf[$i] === '\\') {
                    if ($i + 1 >= $len) {
                        break;
                    }
                    $sql .= $buf[$i] . $buf[$i + 1];
                    $i += 2;
                } else {
                    $sql .= $state;
                    $state = '';
                    $i++;
                }
            }
        }
        $buf = substr($buf, $i);
    }

    if ($state === 'line') {
        yield ['comment', rtrim($comment, "\r")];
    } elseif ($state !== '') {
        throw new IhymnsDumpError('The backup file is cut short: it ends inside a value or a comment.');
    }
    if (trim($sql) !== '') {
        throw new IhymnsDumpError('The backup file is cut short: its last instruction is not finished.');
    }
}

/**
 * Which kind of statement is this, and what does it name? Null means our
 * backups never write it, so the whole file is refused.
 *
 * @return array{kind: string, name: string}|null
 */
function ihymnsDumpClassify(string $sql): ?array
{
    static $sets = [
        '/^SET\s+NAMES\s+[A-Za-z0-9_]+$/i',
        '/^SET\s+FOREIGN_KEY_CHECKS\s*=\s*[01]$/i',
        "/^SET\\s+time_zone\\s*=\\s*'[A-Za-z0-9+\\-:_\\/]+'$/i",
        "/^SET\\s+sql_mode\\s*=\\s*'[A-Za-z0-9_,]*'$/i",
    ];
    foreach ($sets as $pattern) {
        if (preg_match($pattern, $sql) === 1) {
            return ['kind' => 'set', 'name' => ''];
        }
    }

    $name = '`((?:[^`]|``)+)`';
    $account = '(?:`(?:[^`]|``)*`|\'[^\']*\'|[A-Za-z0-9_.%]+)';
    $shapes = [
        'drop_table'   => "/^DROP\\s+TABLE\\s+IF\\s+EXISTS\\s+{$name}$/i",
        'drop_view'    => "/^DROP\\s+VIEW\\s+IF\\s+EXISTS\\s+{$name}$/i",
        'create_table' => "/^CREATE\\s+TABLE\\s+(?:IF\\s+NOT\\s+EXISTS\\s+)?{$name}\\s*\\(/i",
        'create_view'  => "/^CREATE\\s+(?:OR\\s+REPLACE\\s+)?(?:ALGORITHM\\s*=\\s*[A-Za-z]+\\s+)?"
                        . "(?:DEFINER\\s*=\\s*(?:CURRENT_USER(?:\\(\\))?|{$account}@{$account})\\s+)?"
                        . "(?:SQL\\s+SECURITY\\s+(?:DEFINER|INVOKER)\\s+)?VIEW\\s+{$name}/i",
        'insert'       => "/^INSERT\\s+INTO\\s+{$name}\\s*\\(/i",
    ];
    foreach ($shapes as $kind => $pattern) {
        if (preg_match($pattern, $sql, $m) === 1) {
            return ['kind' => $kind, 'name' => str_replace('``', '`', $m[1])];
        }
    }
    return null;
}

/** Where the quoted value that opens at $at ends (the byte after its closing quote), or null. */
function ihymnsDumpEndOfQuoted(string $sql, int $at): ?int
{
    $len = strlen($sql);
    $i = $at + 1;
    while ($i < $len) {
        $i += strcspn($sql, "'\\", $i);
        if ($i >= $len) {
            break;
        }
        if ($sql[$i] === '\\') {
            $i += 2;
        } elseif (($sql[$i + 1] ?? '') === "'") {
            $i += 2;
        } else {
            return $i + 1;
        }
    }
    return null;
}

/**
 * Take an INSERT apart. Only plain written values are allowed (NULL, a number,
 * a quoted value, or a quoted binary value): that is all our backups write.
 *
 * @return array{table: string, columns: list<string>, rows: list<list<string>>}|null
 *         Each value is returned exactly as written. Null when the shape is not ours.
 */
function ihymnsDumpParseInsert(string $sql): ?array
{
    if (preg_match('/^INSERT\s+INTO\s+`((?:[^`]|``)+)`\s*\(\s*/i', $sql, $m) !== 1) {
        return null;
    }
    $table = str_replace('``', '`', $m[1]);
    $i = strlen($m[0]);

    $columns = [];
    do {
        if (preg_match('/\G`((?:[^`]|``)+)`\s*([,)])\s*/', $sql, $m, 0, $i) !== 1) {
            return null;
        }
        $columns[] = str_replace('``', '`', $m[1]);
        $i += strlen($m[0]);
    } while ($m[2] === ',');

    if (preg_match('/\GVALUES\s*/i', $sql, $m, 0, $i) !== 1) {
        return null;
    }
    $i += strlen($m[0]);

    $len = strlen($sql);
    $space = " \t\r\n";
    $rows = [];
    while (true) {
        if (($sql[$i] ?? '') !== '(') {
            return null;
        }
        $i++;
        $row = [];
        while (true) {
            $i += strspn($sql, $space, $i);
            $start = $i;
            if (($sql[$i] ?? '') === "'") {
                $end = ihymnsDumpEndOfQuoted($sql, $i);
            } elseif (substr_compare($sql, "_binary'", $i, 8, true) === 0) {
                $end = ihymnsDumpEndOfQuoted($sql, $i + 7);
            } elseif (preg_match('/\G(?:NULL|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)/i', $sql, $m, 0, $i) === 1) {
                $end = $i + strlen($m[0]);
            } else {
                return null;
            }
            if ($end === null || $end > $len) {
                return null;
            }
            $row[] = substr($sql, $start, $end - $start);
            $i = $end + strspn($sql, $space, $end);
            $next = $sql[$i] ?? '';
            $i++;
            if ($next === ')') {
                break;
            }
            if ($next !== ',') {
                return null;
            }
        }
        $rows[] = $row;
        $i += strspn($sql, $space, $i);
        if ($i >= $len) {
            return ['table' => $table, 'columns' => $columns, 'rows' => $rows];
        }
        if ($sql[$i] !== ',') {
            return null;
        }
        $i++;
        $i += strspn($sql, $space, $i);
    }
}

/**
 * The same INSERT without the named columns and their values. Used for columns
 * the database works out for itself, which refuse a supplied value.
 *
 * @param list<string> $remove Column names (capitals do not matter).
 */
function ihymnsDumpRemoveColumns(string $sql, array $remove): string
{
    if ($remove === []) {
        return $sql;
    }
    $parsed = ihymnsDumpParseInsert($sql);
    if ($parsed === null) {
        throw new IhymnsDumpError('An INSERT in the backup cannot be read.');
    }
    $remove = array_map('strtolower', $remove);
    $drop = [];
    foreach ($parsed['columns'] as $index => $column) {
        if (in_array(strtolower($column), $remove, true)) {
            $drop[$index] = true;
        }
    }
    if ($drop === []) {
        return $sql;
    }
    $quote = static fn(string $name): string => '`' . str_replace('`', '``', $name) . '`';
    $rows = [];
    foreach ($parsed['rows'] as $row) {
        $rows[] = '(' . implode(', ', array_diff_key($row, $drop)) . ')';
    }
    return 'INSERT INTO ' . $quote($parsed['table'])
        . ' (' . implode(', ', array_map($quote, array_diff_key($parsed['columns'], $drop))) . ") VALUES\n"
        . implode(",\n", $rows);
}

/**
 * A view without the name of the database account that made it, so that another
 * account can restore it. SQL SECURITY is kept.
 */
function ihymnsDumpStripDefiner(string $sql): string
{
    $account = '(?:`(?:[^`]|``)*`|\'[^\']*\'|[A-Za-z0-9_.%]+)';
    return preg_replace(
        "/^(CREATE\\s+(?:OR\\s+REPLACE\\s+)?(?:ALGORITHM\\s*=\\s*[A-Za-z]+\\s+)?)DEFINER\\s*=\\s*(?:CURRENT_USER(?:\\(\\))?|{$account}@{$account})\\s+/i",
        '$1',
        $sql,
        1
    ) ?? $sql;
}

/**
 * Read the whole file and make sure it can be restored. Changes nothing.
 *
 * A newer backup says "-- Format: 2" and ends with a row count for each table
 * and "-- End of backup". An older one ends by switching link checking back on.
 *
 * @return array{format: int, takenAt: string, tables: array<string, int>, views: list<string>, longest: int}
 * @throws IhymnsDumpError with the reason, when the file must not be used.
 */
function ihymnsDumpCheck(string $path, int $chunkSize = 65536): array
{
    $format = 1;
    $takenAt = '';
    $tables = [];
    $views = [];
    $counts = [];
    $longest = 0;
    $number = 0;
    $last = null;
    $lastSql = '';

    foreach (ihymnsDumpPieces(ihymnsDumpChunks($path, $chunkSize)) as $last) {
        [$type, $text] = $last;
        if ($type === 'comment') {
            if ($number === 0 && $text === '-- Format: 2') {
                $format = 2;
            } elseif ($number === 0 && preg_match('/^-- Generated:\s*(.+?)\s*$/', $text, $m) === 1) {
                $takenAt = $m[1];
            } elseif (preg_match('/^-- Rows: (.+) (\d+)$/', $text, $m) === 1) {
                $counts[$m[1]] = (int)$m[2];
            }
            continue;
        }
        $number++;
        $lastSql = $text;
        $longest = max($longest, strlen($text));
        $what = ihymnsDumpClassify($text);
        if ($what === null) {
            throw new IhymnsDumpError("Instruction {$number} in the file is not one our backups write.");
        }
        $name = $what['name'];
        if ($what['kind'] === 'create_table') {
            if (isset($tables[$name])) {
                throw new IhymnsDumpError("The file creates the table {$name} twice.");
            }
            $tables[$name] = 0;
        } elseif ($what['kind'] === 'create_view') {
            $views[] = $name;
        } elseif ($what['kind'] === 'insert') {
            if (!isset($tables[$name])) {
                throw new IhymnsDumpError("The file has rows for {$name} but never creates that table.");
            }
            $insert = ihymnsDumpParseInsert($text);
            if ($insert === null) {
                throw new IhymnsDumpError("Instruction {$number} (rows for {$name}) cannot be read.");
            }
            foreach ($insert['rows'] as $row) {
                if (count($row) !== count($insert['columns'])) {
                    throw new IhymnsDumpError("A row for {$name} has the wrong number of values.");
                }
            }
            $tables[$name] += count($insert['rows']);
        }
    }

    if ($format === 2) {
        if ($last !== ['comment', '-- End of backup']) {
            throw new IhymnsDumpError('The backup file is cut short: its end line is missing.');
        }
        ksort($counts);
        $found = $tables;
        ksort($found);
        if ($counts !== $found) {
            throw new IhymnsDumpError('The row counts at the end of the file do not match what is in it.');
        }
    } elseif (preg_match('/^SET\s+FOREIGN_KEY_CHECKS\s*=\s*1$/i', $lastSql) !== 1) {
        throw new IhymnsDumpError('The backup file is cut short: its last instruction is missing.');
    }

    return ['format' => $format, 'takenAt' => $takenAt, 'tables' => $tables, 'views' => $views, 'longest' => $longest];
}

/* =========================================================================
 * PUTTING A CHECKED FILE INTO THE DATABASE
 * ========================================================================= */

/** A name ready to put in SQL. */
function ihymnsDumpName(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

/**
 * What the database holds now.
 *
 * @return array{tables: list<string>, views: list<string>}
 */
function ihymnsDumpObjects(\mysqli $db): array
{
    $out = ['tables' => [], 'views' => []];
    $result = $db->query('SHOW FULL TABLES');
    while ($row = $result->fetch_row()) {
        /* The "restore in progress" note outlives the tables a restore replaces. */
        if (strcasecmp((string)$row[0], IHYMNS_RESTORE_MARKER_TABLE) === 0) {
            continue;
        }
        $out[strtoupper((string)$row[1]) === 'VIEW' ? 'views' : 'tables'][] = (string)$row[0];
    }
    $result->free();
    return $out;
}

/** The columns of a table the database fills in by itself; it refuses a supplied value for these. */
function ihymnsDumpGeneratedColumns(\mysqli $db, string $table): array
{
    $stmt = $db->prepare(
        "SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS`
          WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?
            AND `GENERATION_EXPRESSION` IS NOT NULL AND `GENERATION_EXPRESSION` <> ''"
    );
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $columns = array_column($stmt->get_result()->fetch_all(MYSQLI_NUM), 0);
    $stmt->close();
    return $columns;
}

/**
 * Empty the database and load a file that ihymnsDumpCheck() has accepted.
 *
 * Every view and table is removed first (found in the live database, so
 * anything added since the backup goes too), then the file is run in its own
 * order with link checking off throughout. The file's own "checking on" line is
 * skipped; the caller switches checking back on when it is ready.
 *
 * The site is still in use while this runs, and a visitor's page view can write a
 * row into a table as soon as it has been made. So just before a table's first
 * rows go in it is emptied again, in the same open transaction: what a visitor
 * wrote is removed, and the lock that removal holds makes later writes wait until
 * the rows are saved. Without this, one such row could stop both the restore and
 * the putting back of the snapshot with "duplicate key".
 *
 * Use a new connection: this changes its settings, and so may the file. If it
 * fails, the open transaction is ended before the error is passed on: otherwise
 * its hold on the tables would leave the next load (putting the snapshot back)
 * waiting for ever.
 *
 * @return array<string, int> rows the database accepted, by table
 */
function ihymnsDumpLoad(\mysqli $db, string $path): array
{
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    /* Fail, rather than wait all day, if something else is holding a table. */
    $db->query('SET SESSION lock_wait_timeout = 120');
    /* The emptying below only makes other writers wait at this level. */
    $db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    /* Keeps a row numbered 0 as 0, and matches the settings backups are read with. */
    $db->query("SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");

    /* Views first. If the very first removal is refused (MySQL does this for a view made by a
       more powerful account), nothing has changed and the caller can say so. */
    $now = ihymnsDumpObjects($db);
    $drops = [];
    foreach ($now['views'] as $view) {
        $drops[] = 'DROP VIEW IF EXISTS ' . ihymnsDumpName($view);
    }
    foreach ($now['tables'] as $table) {
        $drops[] = 'DROP TABLE IF EXISTS ' . ihymnsDumpName($table);
    }
    foreach ($drops as $index => $drop) {
        try {
            $db->query($drop);
        } catch (\mysqli_sql_exception $e) {
            if ($index === 0) {
                throw new IhymnsDumpUntouched($e->getMessage(), 0, $e);
            }
            throw $e;
        }
    }

    $inserted = [];
    $generated = [];
    $emptied = [];
    $db->autocommit(false);
    try {
        foreach (ihymnsDumpPieces(ihymnsDumpChunks($path)) as [$type, $text]) {
            if ($type !== 'sql') {
                continue;
            }
            $what = ihymnsDumpClassify($text);
            if ($what === null) {
                throw new IhymnsDumpError('The file changed after it was checked.');
            }
            $name = $what['name'];
            switch ($what['kind']) {
                case 'set':
                    if (preg_match('/^SET\s+FOREIGN_KEY_CHECKS\s*=\s*1$/i', $text) === 1) {
                        continue 2;
                    }
                    break;
                case 'create_table':
                    unset($emptied[$name]);
                    $inserted[$name] = 0;
                    break;
                case 'create_view':
                    $text = ihymnsDumpStripDefiner($text);
                    break;
                case 'insert':
                    $generated[$name] ??= ihymnsDumpGeneratedColumns($db, $name);
                    $text = ihymnsDumpRemoveColumns($text, $generated[$name]);
                    break;
            }
            try {
                if ($what['kind'] === 'insert' && !isset($emptied[$name])) {
                    $db->query('DELETE FROM ' . ihymnsDumpName($name));
                    $emptied[$name] = true;
                }
                $db->query($text);
            } catch (\mysqli_sql_exception $e) {
                /* Name the table, never the values: a backup holds personal data. */
                throw new \RuntimeException(str_replace('_', ' ', $what['kind']) . ' ' . $name . ': database error ' . $e->getCode(), 0, $e);
            }
            if ($what['kind'] === 'insert') {
                $inserted[$name] += max(0, (int)$db->affected_rows);
            }
        }
        $db->commit();
    } catch (\Throwable $e) {
        try { $db->rollback(); } catch (\Throwable $ignored) { /* the first error is the one to report */ }
        throw $e;
    } finally {
        try { $db->autocommit(true); } catch (\Throwable $ignored) { /* a lost connection */ }
    }
    return $inserted;
}

/**
 * The tables whose row count in the database differs from the file.
 *
 * @param array<string, int> $expected rows in the file, by table
 * @return array<string, int> the count found, for each table that differs
 */
function ihymnsDumpCountDifferences(\mysqli $db, array $expected): array
{
    $out = [];
    foreach ($expected as $table => $rows) {
        $found = (int)$db->query('SELECT COUNT(*) FROM ' . ihymnsDumpName((string)$table))->fetch_row()[0];
        if ($found !== $rows) {
            $out[$table] = $found;
        }
    }
    return $out;
}

/**
 * Rows that point at a row which is not there.
 *
 * @return array<string, int> "table.link name" => how many rows
 */
function ihymnsDumpBrokenLinks(\mysqli $db): array
{
    $result = $db->query(
        'SELECT `TABLE_NAME`, `CONSTRAINT_NAME`, `COLUMN_NAME`, `REFERENCED_TABLE_NAME`, `REFERENCED_COLUMN_NAME`
           FROM `information_schema`.`KEY_COLUMN_USAGE`
          WHERE `TABLE_SCHEMA` = DATABASE() AND `REFERENCED_TABLE_NAME` IS NOT NULL
          ORDER BY `TABLE_NAME`, `CONSTRAINT_NAME`, `ORDINAL_POSITION`'
    );
    $links = [];
    while ($row = $result->fetch_row()) {
        [$table, $constraint, $column, $parent, $parentColumn] = $row;
        $key = $table . '.' . $constraint;
        $links[$key]['table'] = $table;
        $links[$key]['parent'] = $parent;
        $links[$key]['pairs'][] = [$column, $parentColumn];
    }
    $result->free();

    $broken = [];
    foreach ($links as $key => $link) {
        $on = [];
        $set = [];
        foreach ($link['pairs'] as [$column, $parentColumn]) {
            $on[] = 'p.' . ihymnsDumpName($parentColumn) . ' = c.' . ihymnsDumpName($column);
            $set[] = 'c.' . ihymnsDumpName($column) . ' IS NOT NULL';
        }
        $count = (int)$db->query(
            'SELECT COUNT(*) FROM ' . ihymnsDumpName($link['table']) . ' c LEFT JOIN ' . ihymnsDumpName($link['parent']) . ' p ON '
            . implode(' AND ', $on) . ' WHERE ' . implode(' AND ', $set) . ' AND p.' . ihymnsDumpName($link['pairs'][0][1]) . ' IS NULL'
        )->fetch_row()[0];
        if ($count > 0) {
            $broken[$key] = $count;
        }
    }
    return $broken;
}
