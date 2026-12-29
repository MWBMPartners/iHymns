<?php

declare(strict_types=1);

/**
 * iHymns — write the iHymns interchange JSON (#1601, D-144, plan section D)
 *
 * ELI5: turn songs from the database into the one JSON file shape the iHymns
 * importer reads back, so an export can be imported again.
 *
 * Detail: the shape is tests/fixtures/songs.schema.json ({meta, songbooks,
 * songs}, no extra keys) and the reader is _bulkImport_parseIHymnsJson() in
 * includes/song_importers.php. Pure: no database, no headers, no output. The
 * input rows are SongData's shape (getSongById() / getSongs()).
 *
 * The importer refuses the WHOLE file if one song is bad, so a song it would
 * refuse is left out here and reported. The format holds words and main
 * details only: no chords, section names, singing parts, arrangers or tags.
 *
 * @see https://www.php.net/manual/en/function.json-encode.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/** The section types the interchange schema allows (mirrors _BULK_IMPORT_IHYMNS_COMPONENT_TYPES; guarded by test). */
const IHYMNS_INTERCHANGE_COMPONENT_TYPES = [
    'verse', 'chorus', 'refrain', 'bridge', 'pre-chorus', 'tag', 'coda',
    'intro', 'outro', 'interlude', 'vamp', 'ad-lib',
];

/** Credit names as plain non-empty strings (rows may hold strings or {name: …}). */
function ihymnsInterchangeNames(mixed $list): array
{
    $out = [];
    foreach (is_array($list) ? $list : [] as $item) {
        $name = trim((string)(is_array($item) ? ($item['name'] ?? '') : $item));
        if ($name !== '') {
            $out[] = $name;
        }
    }
    return $out;
}

/**
 * One song in interchange shape.
 *
 * @return array{song:?array, reason:?string, notes:string[]} song is null when the importer would refuse it.
 */
function ihymnsInterchangeSong(array $row): array
{
    $leftOut = static fn(string $why): array => ['song' => null, 'reason' => $why, 'notes' => []];
    $notes = [];

    $id    = trim((string)($row['id'] ?? ''));
    $book  = trim((string)($row['songbook'] ?? ''));
    $title = trim((string)($row['title'] ?? ''));
    if (preg_match('/^([A-Za-z0-9]{1,10})-(\d+)$/', $id, $m) !== 1) {
        return $leftOut('its song ID is not in the SONGBOOK-NUMBER form');
    }
    if ($m[1] !== $book) {
        return $leftOut('its song ID does not match its songbook');
    }
    if ($title === '') {
        return $leftOut('it has no title');
    }

    $number = (int)($row['number'] ?? 0);
    if ($number < 1) {
        /* The format requires a number; unnumbered songs use the one in their ID. */
        $number = (int)$m[2];
        if ($number < 1) {
            return $leftOut('it has no song number');
        }
        $notes[] = 'no song number; the number from its song ID was used';
    }

    $components = [];
    $indexMap   = [];   /* old section position => position in the file, for the running order */
    foreach (array_values(is_array($row['components'] ?? null) ? $row['components'] : []) as $i => $c) {
        $type = strtolower(trim((string)($c['type'] ?? '')));
        $lines = array_values(array_map('strval', is_array($c['lines'] ?? null) ? $c['lines'] : []));
        if ($lines === []) {
            $notes[] = 'a section with no lines was left out';
            continue;
        }
        if (!in_array($type, IHYMNS_INTERCHANGE_COMPONENT_TYPES, true)) {
            return $leftOut('it has a section type this format does not allow ("' . $type . '")');
        }
        $cnum = (int)($c['number'] ?? 0);
        $out = ['type' => $type, 'number' => $cnum > 0 ? $cnum : null, 'lines' => $lines];
        if (is_array($c['lineLanguages'] ?? null) && count($c['lineLanguages']) === count($lines)) {
            $out['lineLanguages'] = array_map(
                static fn($t): ?string => is_string($t) && $t !== '' ? $t : null,
                array_values($c['lineLanguages'])
            );
        }
        $indexMap[$i] = count($components);
        $components[] = $out;
    }
    if ($components === []) {
        return $leftOut('it has no lyrics');
    }

    $language = trim((string)($row['language'] ?? ''));
    $song = [
        'id'                 => $id,
        'number'             => $number,
        'title'              => $title,
        'songbook'           => $book,
        'songbookName'       => trim((string)($row['songbookName'] ?? '')) ?: $book,
        'language'           => $language !== '' ? $language : 'und',
        'writers'            => ihymnsInterchangeNames($row['writers'] ?? []),
        'composers'          => ihymnsInterchangeNames($row['composers'] ?? []),
        'copyright'          => (string)($row['copyright'] ?? ''),
        'ccli'               => (string)($row['ccli'] ?? ''),
        'verified'           => !empty($row['verified']),
        'lyricsPublicDomain' => !empty($row['lyricsPublicDomain']),
        'musicPublicDomain'  => !empty($row['musicPublicDomain']),
        'hasAudio'           => !empty($row['hasAudio']),
        'hasSheetMusic'      => !empty($row['hasSheetMusic']),
        'components'         => $components,
    ];

    if (is_array($row['arrangement'] ?? null) && $row['arrangement'] !== []) {
        $order = [];
        foreach ($row['arrangement'] as $idx) {
            if (isset($indexMap[(int)$idx])) {
                $order[] = $indexMap[(int)$idx];
            }
        }
        if ($order !== []) {
            $song['arrangement'] = $order;
        }
    }

    $alts = [];
    foreach (is_array($row['alternativeTitles'] ?? null) ? $row['alternativeTitles'] : [] as $a) {
        $t = trim((string)($a['title'] ?? ''));
        if ($t === '') {
            continue;
        }
        $alt = ['title' => $t];
        $lang = trim((string)($a['language'] ?? ''));
        $note = trim((string)($a['note'] ?? ''));
        if (strlen($lang) >= 2) {
            $alt['language'] = $lang;
        }
        if ($note !== '') {
            $alt['note'] = $note;
        }
        $alts[] = $alt;
    }
    if ($alts !== []) {
        $song['alternativeTitles'] = $alts;
    }

    return ['song' => $song, 'reason' => null, 'notes' => $notes];
}

/**
 * The whole document.
 *
 * @param array<int,array> $rows Songs in SongData's shape.
 * @return array{document:array, leftOut:array<int,array{id:string,reason:string}>, notes:array<int,array{id:string,note:string}>}
 */
function ihymnsInterchangeDocument(array $rows, string $generatorVersion, string $generatedAt): array
{
    $songs = [];
    $books = [];
    $leftOut = [];
    $notes = [];
    foreach ($rows as $row) {
        $r = ihymnsInterchangeSong($row);
        $id = (string)($row['id'] ?? '?');
        if ($r['song'] === null) {
            $leftOut[] = ['id' => $id, 'reason' => (string)$r['reason']];
            continue;
        }
        foreach ($r['notes'] as $n) {
            $notes[] = ['id' => $id, 'note' => $n];
        }
        $songs[] = $r['song'];
        $abbr = $r['song']['songbook'];
        if (!isset($books[$abbr])) {
            $books[$abbr] = ['id' => $abbr, 'name' => $r['song']['songbookName'], 'songCount' => 0];
        }
        $books[$abbr]['songCount']++;
    }

    return [
        'document' => [
            'meta' => [
                'generatedAt'      => $generatedAt,
                'generatorVersion' => preg_match('/^\d+\.\d+\.\d+$/', $generatorVersion) === 1 ? $generatorVersion : '1.0.0',
                'totalSongs'       => count($songs),
                'totalSongbooks'   => count($books),
            ],
            'songbooks' => array_values($books),
            'songs'     => $songs,
        ],
        'leftOut' => $leftOut,
        'notes'   => $notes,
    ];
}
