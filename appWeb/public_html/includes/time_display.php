<?php

declare(strict_types=1);

/**
 * iHymns — shared time display (PHP half) (#2290, D-026)
 *
 * ELI5: the database stores every moment in UTC. This file turns one stored
 * moment into a `<time>` tag that already reads correctly in UTC (so it is right
 * with JavaScript off). One small script (`js/utils/datetime.js`,
 * `installTimeUpgrader`) then rewrites it to the viewer's own time zone.
 *
 * Detail: storage never changes (D-026). The visible fallback ALWAYS carries the
 * word "UTC", so a time is never shown without a zone. Pages must not format
 * instants themselves; they call these helpers (rule #22). Calendar dates
 * (DATE columns, partial dates) are NOT instants and must never be passed here,
 * because converting them would shift the day.
 *
 * Styles (mirrored by js/utils/datetime.js `formatInstant`):
 *   readable  YYYY-MM-DD HH:MM UTC
 *   compact   YYYY-MM-DD HH:MM UTC (dense tables; same text, shorter title)
 *   seconds   YYYY-MM-DD HH:MM:SS UTC
 *   date      YYYY-MM-DD (the local date of the instant, no zone label needed)
 *
 * @see docs/decisions/026-timestamps-in-local-time-zone.md
 * @see https://developer.mozilla.org/en-US/docs/Web/HTML/Reference/Elements/time
 */

/** The styles both halves understand. One list, read by the guard test. */
const IHYMNS_TIME_STYLES = ['readable', 'compact', 'seconds', 'date'];

/**
 * Database value → ISO-8601 UTC string, or null. Pure.
 *
 * Space becomes `T`; an existing `Z` or ±HH:MM offset is kept; otherwise `Z` is
 * appended (naked database values are UTC); microseconds are kept.
 */
function ihymnsTimeIsoUtc(?string $dbValue): ?string
{
    if ($dbValue === null) {
        return null;
    }
    $v = trim($dbValue);
    if ($v === '' || str_starts_with($v, '0000-00-00')) {
        return null;
    }
    $iso = preg_replace('/^(\d{4}-\d{2}-\d{2}) /', '$1T', $v);
    if (!is_string($iso)
        || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})?$/', $iso) !== 1) {
        return null;
    }
    if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $iso) !== 1) {
        $iso .= 'Z';
    }
    return $iso;
}

/**
 * Epoch seconds → `<time>` element. Used where a query returns
 * UNIX_TIMESTAMP(col) (the activity log). Zero or negative → an em dash.
 */
function ihymnsTimeHtmlEpoch(int $ts, string $style = 'readable'): string
{
    if ($ts <= 0) {
        return '&mdash;';
    }
    return ihymnsTimeHtml(gmdate('Y-m-d H:i:s', $ts), $style);
}

/**
 * Database value → `<time datetime data-ihymns-time>` element (escaped). An
 * unusable value returns the escaped raw text, or an em dash when empty.
 */
function ihymnsTimeHtml(?string $dbValue, string $style = 'readable'): string
{
    $iso = ihymnsTimeIsoUtc($dbValue);
    if ($iso === null) {
        $raw = trim((string)$dbValue);
        return $raw === '' ? '&mdash;' : htmlspecialchars($raw, ENT_QUOTES, 'UTF-8');
    }
    if (!in_array($style, IHYMNS_TIME_STYLES, true)) {
        $style = 'readable';
    }
    $ts = strtotime($iso);
    if ($ts === false) {
        return htmlspecialchars((string)$dbValue, ENT_QUOTES, 'UTF-8');
    }
    $full = gmdate('Y-m-d H:i:s', $ts);
    $visible = match ($style) {
        'seconds' => $full . ' UTC',
        'date'    => substr($full, 0, 10),
        default   => substr($full, 0, 16) . ' UTC',
    };
    return '<time datetime="' . htmlspecialchars($iso, ENT_QUOTES, 'UTF-8')
        . '" data-ihymns-time="' . $style
        . '" title="' . htmlspecialchars($full . ' UTC', ENT_QUOTES, 'UTF-8') . '">'
        . htmlspecialchars($visible, ENT_QUOTES, 'UTF-8') . '</time>';
}
