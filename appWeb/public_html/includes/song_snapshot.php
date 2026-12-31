<?php

declare(strict_types=1);

/**
 * iHymns — song snapshot normaliser: one shape in, one shape out (#1601, D-144)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * Every time a song is saved, the editor keeps a copy (a "revision"). Over the
 * years three different kinds of copy were kept. The old editor kept the form
 * it sent (small-letter names: `title`, `writers`, `arrangement`). The new
 * editor keeps the whole song under a `song` heading with database column
 * names (`Title`). Some copies are a bare database row. "Restore this version"
 * only understood the second and third kinds well, so restoring an old copy
 * made by the old editor skipped fields, left credits alone and cleared the
 * running order while saying it had worked.
 *
 * This file turns any of the three into the ONE shape the restore code already
 * understands, and says plainly what it could not carry over. It is pure: it
 * reads nothing and writes nothing, so it can be tested without a database.
 *
 * THE ONE RULE THAT MATTERS: a key a copy never mentioned means "not mentioned",
 * never "empty". Only a key that is present (even if its value is null) is
 * written back. That is what stops a restore from wiping the running order or
 * a credit list the old copy never knew about (rule #51: when in doubt, change
 * nothing).
 *
 * SHAPES
 *   v2      {song:{Title,…}, components, credits, tags, links}   — passed through
 *   row     {Title, Number, …} a bare tblSongs row                — wrapped as {song: row}
 *   payload {title, number, writers, arrangement, components…}    — converted
 *   unknown anything else                                         — refused (caller answers 422)
 *
 * Language tags go through includes/media_language.php, the one door to the
 * shared language rules (rule #21 pointer).
 *
 * @see appWeb/public_html/manage/editor/api2.php  ed2_applySongSnapshot(), revision_restore
 * @see appWeb/public_html/manage/editor/v2/revisions-tab.js  canonicalScalarsOf() — the same folding rule
 * @see tests/php/test-song-snapshot-normalise.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'media_language.php';

if (!function_exists('songSnapshotCreditRoles')) {
    /** The credit lists a payload may carry, in the order the editor shows them. */
    function songSnapshotCreditRoles(): array
    {
        return ['writers', 'composers', 'arrangers', 'adaptors', 'translators', 'artists'];
    }
}

if (!function_exists('songSnapshotTidyLanguage')) {
    /**
     * Tidy one language tag through the shared rule.
     *
     * @return array{ok:bool, value:?string}  ok=false when the tag is not storable
     *         (value is then null); a blank tag becomes null ("not given").
     */
    function songSnapshotTidyLanguage(mixed $raw): array
    {
        if ($raw === null) { return ['ok' => true, 'value' => null]; }
        if (!is_string($raw)) { return ['ok' => false, 'value' => null]; }
        try {
            $t = mediaLanguageTagForStorage($raw);
        } catch (\RuntimeException $_e) {
            /* The shared rules are not installed: keep the value as it was
               rather than refuse a whole restore over a tidy-up. */
            $t = trim($raw) === '' ? null : trim($raw);
        }
        if ($t === false) { return ['ok' => false, 'value' => null]; }
        return ['ok' => true, 'value' => $t];
    }
}

if (!function_exists('songSnapshotShapeOf')) {
    /** @return 'v2'|'row'|'payload'|'unknown' */
    function songSnapshotShapeOf(array $snap): string
    {
        if (array_key_exists('song', $snap)) {
            return is_array($snap['song']) ? 'v2' : 'unknown';
        }
        if (array_key_exists('Title', $snap) || array_key_exists('SongId', $snap)) { return 'row'; }
        if (array_key_exists('title', $snap) || (array_key_exists('id', $snap) && array_key_exists('components', $snap))) {
            return 'payload';
        }
        return 'unknown';
    }
}

if (!function_exists('songSnapshotGaps')) {
    /**
     * PURE: which parts of a song a normalised copy does not hold at all, and, when it has no sections,
     * the plain words it does hold (a bare database row keeps them in LyricsText). An empty list that
     * IS in the copy is not a gap: it restores as empty.
     *
     * @return array{missing:list<string>, words:string}
     */
    function songSnapshotGaps(array $normalised): array
    {
        $missing = [];
        foreach (['components' => 'sections', 'credits' => 'credits', 'tags' => 'tags', 'links' => 'links'] as $key => $word) {
            if (!array_key_exists($key, $normalised)) { $missing[] = $word; }
        }
        $words = in_array('sections', $missing, true) ? (string)($normalised['song']['LyricsText'] ?? '') : '';
        return ['missing' => $missing, 'words' => $words];
    }
}

if (!function_exists('songSnapshotConvertComponent')) {
    /**
     * One old-editor section -> the shape ed2_persistComponents() takes.
     * Only keys the old section actually carried are copied, so an omitted
     * key still means "keep what the song has" (rule #51).
     *
     * @param array<string,mixed> $c
     * @param list<array{field:string,reason:string}> $notRestorable
     */
    function songSnapshotConvertComponent(array $c, int $index, array &$notRestorable): array
    {
        $out = [
            'type'      => (string)($c['type'] ?? 'verse'),
            'number'    => (int)($c['number'] ?? 0),
            'sortOrder' => $index,
            'lines'     => is_array($c['lines'] ?? null) ? array_values(array_map('strval', $c['lines'])) : [],
        ];
        $where = ucfirst($out['type']) . ($out['number'] > 0 ? ' ' . $out['number'] : '');
        if (array_key_exists('chords', $c))  { $out['chords'] = $c['chords']; }
        if (array_key_exists('notes', $c))   { $out['notes']  = $c['notes']; }
        if (array_key_exists('label', $c))   { $out['label']  = $c['label']; }
        if (array_key_exists('sourceWorkId', $c)) { $out['sourceWorkId'] = $c['sourceWorkId']; }
        $secLang = null;
        if (array_key_exists('language', $c)) {
            $t = songSnapshotTidyLanguage($c['language']);
            if ($t['ok']) { $out['language'] = $t['value']; $secLang = $t['value']; }
            else { $notRestorable[] = ['field' => 'language of ' . $where, 'reason' => 'The old language code is not one this site can store, so the section keeps its current language.']; }
        }
        if (array_key_exists('languages', $c)) {
            $out['languages'] = $c['languages'];
        } elseif (is_array($c['lineLanguages'] ?? null)) {
            /* A list of the language each line is effectively in -> only the
               lines that differ from the section's own language are overrides
               (the same rule the old editor's own load applied). */
            $sec = array_key_exists('language', $out) ? $out['language'] : (isset($c['language']) && $c['language'] !== '' ? (string)$c['language'] : null);
            $over = [];
            $any  = false;
            foreach ($c['lineLanguages'] as $lv) {
                $ov = ($lv !== null && $lv !== '' && $lv !== $sec) ? $lv : null;
                $over[] = $ov;
                if ($ov !== null) { $any = true; }
            }
            $out['languages'] = $any ? $over : null;
        }
        return $out;
    }
}

if (!function_exists('songSnapshotNormalise')) {
    /**
     * @param array<string,mixed>             $snap       a decoded revision snapshot
     * @param array<string,array{0:string,1:string}> $metaFields ED2_META_FIELDS (field => [column, type])
     * @return array{shape:string, snapshot:array<string,mixed>, notRestorable:list<array{field:string,reason:string}>}
     */
    function songSnapshotNormalise(array $snap, array $metaFields): array
    {
        $shape = songSnapshotShapeOf($snap);
        $notRestorable = [];

        if ($shape === 'unknown') {
            return ['shape' => 'unknown', 'snapshot' => [], 'notRestorable' => []];
        }

        if ($shape === 'v2') {
            $out = ['song' => $snap['song']];
            foreach (['components', 'credits', 'tags', 'links', 'copyrightHolders'] as $k) {
                if (array_key_exists($k, $snap) && is_array($snap[$k])) { $out[$k] = $snap[$k]; }
            }
            return ['shape' => 'v2', 'snapshot' => $out, 'notRestorable' => []];
        }

        if ($shape === 'row') {
            $out = ['song' => $snap];
            foreach (['components', 'credits', 'tags', 'links', 'copyrightHolders'] as $k) {
                if (array_key_exists($k, $snap) && is_array($snap[$k])) { $out[$k] = $snap[$k]; }
            }
            return ['shape' => 'row', 'snapshot' => $out, 'notRestorable' => []];
        }

        /* ---- payload (the old editor's own form) ---- */
        $song = [];
        foreach ($metaFields as $field => $spec) {
            $column = (string)$spec[0];
            if (!array_key_exists($field, $snap)) { continue; }   // not mentioned = not touched
            $value = $snap[$field];
            if ($field === 'language') {
                $t = songSnapshotTidyLanguage($value);
                if (!$t['ok']) {
                    $notRestorable[] = ['field' => 'language', 'reason' => 'The old language code is not one this site can store, so the song keeps its current language.'];
                    continue;
                }
                /* An empty language in an old copy meant "not known", never English (policy LANG-003). */
                $value = $t['value'] ?? IHYMNS_LANGUAGE_UNKNOWN;
            }
            $song[$column] = $value;
        }
        if (array_key_exists('titleTyped', $snap)) { $song['TitleTyped'] = $snap['titleTyped']; }   /* #2544 — travels with the title */
        if (array_key_exists('arrangement', $snap)) {
            $arr = $snap['arrangement'];
            /* Present but null/empty = "no running order" (written as NULL); the
               key being ABSENT is what means "leave the current one alone". */
            $song['ArrangementJson'] = (is_array($arr) && $arr !== []) ? json_encode(array_values($arr), JSON_UNESCAPED_UNICODE) : null;
        }
        $out = ['song' => $song];

        if (array_key_exists('components', $snap) && is_array($snap['components'])) {
            $comps = [];
            foreach (array_values($snap['components']) as $i => $c) {
                if (!is_array($c)) { continue; }
                $comps[] = songSnapshotConvertComponent($c, count($comps), $notRestorable);
            }
            $out['components'] = $comps;
        }

        $credits = [];
        foreach (songSnapshotCreditRoles() as $role) {
            if (array_key_exists($role, $snap) && is_array($snap[$role])) {
                $list = [];
                foreach ($snap[$role] as $entry) {
                    if (is_string($entry) || is_array($entry)) { $list[] = $entry; }
                }
                $credits[$role] = $list;
            }
        }
        if ($credits !== []) { $out['credits'] = $credits; }

        if (array_key_exists('externalLinks', $snap) && is_array($snap['externalLinks'])) {
            $out['links'] = array_values(array_filter($snap['externalLinks'], 'is_array'));
        } elseif (array_key_exists('links', $snap) && is_array($snap['links'])) {
            $out['links'] = array_values(array_filter($snap['links'], 'is_array'));
        }

        if (array_key_exists('tags', $snap) && is_array($snap['tags'])) {
            $tags = [];
            foreach ($snap['tags'] as $t) {
                if (is_int($t)) { $tags[] = ['id' => $t]; }
                elseif (is_string($t) && trim($t) !== '') { $tags[] = ['name' => trim($t), 'slug' => trim($t)]; }
                elseif (is_array($t)) { $tags[] = $t; }
            }
            $out['tags'] = $tags;
        }

        if (array_key_exists('translations', $snap)) {
            $notRestorable[] = ['field' => 'translation links', 'reason' => 'Links to the same hymn in other languages are not part of a restore. They were left as they are.'];
        }

        return ['shape' => 'payload', 'snapshot' => $out, 'notRestorable' => $notRestorable];
    }
}
