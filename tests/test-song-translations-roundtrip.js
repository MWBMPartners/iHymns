/**
 * iHymns — song translation-link round-trip test (#1626)
 *
 * The bug this guards was SILENT DATA LOSS. A curator added a link in the
 * editor's Translations panel (#352), got a green "Translation link added."
 * toast, saved — and nothing was written. `tblSongTranslations` appeared
 * ZERO times in the whole-song save core; the only writers were the legacy
 * api.php add_translation / remove_translation endpoints, which have no JS
 * call sites at all. Almost certainly lost when the whole-corpus `save` was
 * tombstoned (#1016) and the per-record save_song became the only write path.
 *
 * That is the same silent-no-op class as #1565 (fragment scripts) and #1581
 * (event-name typos): the surrounding UI works, so the feature LOOKS alive and
 * only fails on reload. A round trip is only real if all four legs hold, so
 * this test pins all four against the SHIPPED source:
 *
 *   1. LOAD    — SongData emits `translations` on the single-song read.
 *   2. WIRE    — the editor's serialiser forwards the key to the save.
 *   3. SAVE    — editorSaveSongCore() actually writes tblSongTranslations,
 *                gated, fully bound, and as a DIFF rather than a wipe.
 *   4. HONESTY — the toast no longer claims a write that hasn't happened.
 *
 * Section 5 exercises the diff LOGIC behaviourally. There is no MySQL in CI,
 * so the resolver is re-declared here against the same contract (the
 * test-setlist-playback.js pattern); the structural checks above fail if the
 * real implementation's shape drifts away from it.
 *
 *   node tests/test-song-translations-roundtrip.js
 *
 * Exit status 0 = all pass, 1 = at least one failure.
 */

import { readFileSync, readdirSync, statSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const __dirname = dirname(fileURLToPath(import.meta.url));
const WEB = join(__dirname, '..', 'appWeb', 'public_html');
const SAVE_CORE = join(WEB, 'manage', 'editor', 'save_song_core.php');
const EDITOR_JS = join(WEB, 'manage', 'editor', 'editor.js');
const SONG_DATA = join(WEB, 'includes', 'SongData.php');
const SCHEMA_SQL = join(__dirname, '..', 'appWeb', '.sql', 'schema.sql');
/* #2137 review — steps 1–4 of the save moved into songTranslationsSaveLinks()
   in this file, so they can be tested against a real database
   (tests/php/test-song-translations-sync.php); the save core calls it. */
const SYNC_PHP = join(WEB, 'includes', 'song_translations_sync.php');

const saveSrc = readFileSync(SAVE_CORE, 'utf8');
const editorSrc = readFileSync(EDITOR_JS, 'utf8');
const songDataSrc = readFileSync(SONG_DATA, 'utf8');
const schemaSrc = readFileSync(SCHEMA_SQL, 'utf8');
const syncSrc = readFileSync(SYNC_PHP, 'utf8');
/* #1601 / D-144 — the table probe now lives with the schema helpers (both the whole-song save and the v2 panel use it),
   and the panel's server half is its own file. */
const SCHEMA_PHP = join(WEB, 'includes', 'song_translations_schema.php');
const PANEL_PHP = join(WEB, 'includes', 'song_translations_panel.php');
const schemaPhpSrc = readFileSync(SCHEMA_PHP, 'utf8');
const panelPhpSrc = readFileSync(PANEL_PHP, 'utf8');

let passed = 0;
let failed = 0;
const failures = [];

function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  PASS  ${label}`); }
    else { failed++; failures.push(`${label}${detail ? ` — ${detail}` : ''}`); console.log(`  FAIL  ${label}${detail ? ` — ${detail}` : ''}`); }
}

/* The save's translations block, sliced out so the SQL assertions below can't
   accidentally match some unrelated statement elsewhere in a 1400-line file. */
const blockStart = saveSrc.indexOf('Translation links (#352)');
const blockEnd = saveSrc.indexOf('$db->commit();', blockStart);
const saveLinksAt = syncSrc.indexOf('function songTranslationsSaveLinks');
const transBlock = blockStart > -1 && blockEnd > blockStart && saveLinksAt > -1
    ? saveSrc.slice(blockStart, blockEnd) + '\n' + syncSrc.slice(saveLinksAt)
    : '';

/* ---------------------------------------------------------------------- */
/* 1. LOAD — the panel is populated from the single-song read              */
/* ---------------------------------------------------------------------- */

check('SongData exposes translation links on the single-song read path',
    /\$row\['translations'\]\s*=\s*\$translations/.test(songDataSrc));

check('the load reads the DIRECTIONAL source side (WHERE SourceSongId = ?)',
    /_getTranslations[\s\S]{0,600}?FROM tblSongTranslations[\s\S]{0,120}?WHERE SourceSongId = \?/.test(songDataSrc));

check('the loaded shape is {songId, language} — what the editor panel renders',
    /TranslatedSongId AS songId,\s*TargetLanguage AS language/.test(songDataSrc));

/* ---------------------------------------------------------------------- */
/* 2. WIRE — the key survives the trip back to the server                  */
/* ---------------------------------------------------------------------- */

check('the editor merges the full loaded record into the in-memory song',
    /Object\.assign\(song, full\)/.test(editorSrc));

check('serialiseSongForSave forwards every song key (translations included)',
    /Object\.keys\(song \|\| \{\}\)\.forEach\(function \(k\) \{ out\[k\] = song\[k\]; \}\)/.test(editorSrc));

/* ---------------------------------------------------------------------- */
/* 3. SAVE — the write that was missing, and the shape it must have        */
/* ---------------------------------------------------------------------- */

check('the whole-song save core references tblSongTranslations at all',
    /tblSongTranslations/.test(saveSrc),
    'this is the exact regression: grep -c returned 0 before #1626');

check('the translations block was located for inspection',
    transBlock.length > 0);

/* #2137 review round 5 (L2) — through the all-or-nothing wrapper, which undoes
   every link write if one fails; never the bare steps, whose partial writes the
   old catch used to commit. */
check('the save core hands the links to songTranslationsSaveLinksAllOrNothing() (the code tested against a database)',
    /songTranslationsSaveLinksAllOrNothing\(\$db, \$songId, \$song\['translations'\]\)/.test(saveSrc)
    && !/songTranslationsSaveLinks\(\$db/.test(saveSrc));

/* #2137 review round 6 (the fifth review's finding 7) — and the call sits in
   NO try of its own: the only try around it may be the one holding the whole
   transaction (begin_transaction() … commit()), whose catch rolls back. The
   wrapper lets through only an error that has already ended the transaction
   and a failed undo; both must stop the save. The review planted
   `try { … } catch (\Throwable $_x) { … }` around the call and every check
   stayed green. Comments and strings are blanked first, so a "try {" in either
   cannot confuse the count. (tests/php/test-song-translations-sync.php, Part
   A7, checks the same with PHP's own tokenizer.) */
function blankPhpCommentsAndStrings(src) {
    let out = '';
    let i = 0;
    while (i < src.length) {
        const c = src[i];
        const two = src.slice(i, i + 2);
        if (two === '/*') {
            const end = src.indexOf('*/', i + 2);
            const stop = end === -1 ? src.length : end + 2;
            out += src.slice(i, stop).replace(/[^\n]/g, ' ');
            i = stop;
        } else if (two === '//' || (c === '#' && src[i + 1] !== '[')) {
            let stop = src.indexOf('\n', i);
            if (stop === -1) stop = src.length;
            out += ' '.repeat(stop - i);
            i = stop;
        } else if (c === '\'' || c === '"') {
            let j = i + 1;
            while (j < src.length && src[j] !== c) { j += src[j] === '\\' ? 2 : 1; }
            out += c + src.slice(i + 1, j).replace(/[^\n]/g, ' ') + c;
            i = j + 1;
        } else if (two === '<<' && src[i + 2] === '<') {
            throw new Error('a heredoc in the song save: this check cannot read it — teach blankPhpCommentsAndStrings() first');
        } else {
            out += c;
            i++;
        }
    }
    return out;
}
function tryBlocks(code) {
    /* every `try {` with the index of its matching `}` */
    const blocks = [];
    const re = /\btry\s*\{/g;
    let m;
    while ((m = re.exec(code)) !== null) {
        const open = m.index + m[0].length - 1;
        let depth = 0;
        let close = -1;
        for (let k = open; k < code.length; k++) {
            if (code[k] === '{') depth++;
            else if (code[k] === '}') { depth--; if (depth === 0) { close = k; break; } }
        }
        blocks.push({ start: m.index, open, close });
    }
    return blocks;
}
function linksCallOutsideOwnTry(phpSrc) {
    const code = blankPhpCommentsAndStrings(phpSrc);
    const calls = [...code.matchAll(/\bsongTranslationsSaveLinksAllOrNothing\s*\(/g)].map((m) => m.index);
    const begins = [...code.matchAll(/->\s*begin_transaction\s*\(/g)].map((m) => m.index);
    if (calls.length !== 1) return `expected one call, found ${calls.length}`;
    if (begins.length !== 1) return `expected one begin_transaction(), found ${begins.length}`;
    const blocks = tryBlocks(code);
    const around = (at) => blocks.filter((b) => b.open < at && at < b.close);
    const tx = around(begins[0]);
    const mine = around(calls[0]);
    if (tx.length === 0) return 'begin_transaction() is not inside a try';
    if (mine.length !== tx.length || mine.some((b, n) => b !== tx[n])) {
        return `the call is inside ${mine.length} try block(s); only the transaction's (${tx.length}) is allowed`;
    }
    const outer = tx[tx.length - 1];
    const after = code.slice(outer.close + 1);
    const catchMatch = /^\s*catch\s*\([^)]*\)\s*\{/.exec(after);
    if (!catchMatch) return 'the transaction\'s try has no catch';
    let depth = 0;
    let body = '';
    for (let k = catchMatch[0].length - 1; k < after.length; k++) {
        if (after[k] === '{') depth++;
        else if (after[k] === '}') { depth--; if (depth === 0) { body = after.slice(catchMatch[0].length, k); break; } }
    }
    return /->\s*rollback\s*\(/.test(body) ? '' : 'the transaction\'s catch does not roll back';
}
{
    const why = linksCallOutsideOwnTry(saveSrc);
    check('the links are saved in no try of the save\'s own — only the transaction\'s, whose catch rolls back', why === '', why);
    const callLine = "foreach (songTranslationsSaveLinksAllOrNothing($db, $songId, $song['translations']) as $w) { $translationWarnings[] = $w; }";
    const frame = (body) => `<?php\nfunction f() {\n    try {\n        $db->begin_transaction();\n        if ($x) {\n            ${body}\n        }\n        $db->commit();\n    } catch (\\Throwable $e) {\n        try { $db->rollback(); } catch (\\Throwable $_) {}\n    }\n}\n`;
    check('…the check accepts the call in the transaction\'s try, with "try {" in a comment and a string beside it',
        linksCallOutsideOwnTry(frame(`/* try { */ $s = 'try {'; // try {\n ${callLine}`)) === '');
    check('…and refuses the review\'s planted try { … } catch (\\Throwable) {} around the call',
        linksCallOutsideOwnTry(frame(`try { ${callLine} } catch (\\Throwable $_x) { $translationWarnings[] = 'x'; }`)) !== '');
    check('…a try … finally around it, and a try inside a closure called at once',
        linksCallOutsideOwnTry(frame(`try { ${callLine} } finally { }`)) !== ''
        && linksCallOutsideOwnTry(frame(`(function () { try { ${callLine} } catch (\\Throwable $_x) {} })();`)) !== '');
}

check('the write is gated on the table existing (un-migrated env degrades)',
    /_songTranslationsTableExists\(\$db\)/.test(transBlock)
    && /function _songTranslationsTableExists/.test(schemaPhpSrc)
    && !/function _songTranslationsTableExists/.test(saveSrc));

check('the gate probes INFORMATION_SCHEMA rather than try/catching a query',
    /_songTranslationsTableExists[\s\S]{0,500}?INFORMATION_SCHEMA\.TABLES/.test(schemaPhpSrc));

check('an ABSENT translations key is a no-op (never deletes a stub-save\'s links)',
    /is_array\(\$song\['translations'\] \?\? null\)/.test(transBlock));

check('it DIFFS — no blanket "DELETE ... WHERE SourceSongId" wipe',
    !/DELETE FROM tblSongTranslations WHERE SourceSongId/.test(saveSrc),
    'a wipe+reinsert would reset the curator-owned Translator / Verified columns');

/* #2137 review — the same in-place UPDATE now also carries the tidied
   language (a link stored as `iw` becomes `he` without losing its row). */
check('a re-pointed link (or a tidied language) UPDATEs in place, preserving Translator / Verified',
    /UPDATE tblSongTranslations SET TranslatedSongId = \?, TargetLanguage = \? WHERE Id = \?/.test(transBlock));

check('removals DELETE by primary key',
    /DELETE FROM tblSongTranslations WHERE Id = \?/.test(transBlock));

check('new links INSERT the three columns the payload models',
    /INSERT INTO tblSongTranslations \(SourceSongId, TranslatedSongId, TargetLanguage\)/.test(transBlock));

/* Rule #5 — every VALUE bound; the only legal interpolation is a placeholder
   string built from a COUNT. */
check('every translation statement binds its values',
    (transBlock.match(/->prepare\(/g) || []).length
        === (transBlock.match(/->bind_param\(/g) || []).length,
    'prepare() and bind_param() counts must match');

check('IN-list placeholders are built from a count, never from user data',
    /array_fill\(0, count\(\$wantLangs\), '\?'\)/.test(transBlock)
    && /array_fill\(0, count\(\$wantIds\), '\?'\)/.test(transBlock));

check('no string concatenation of values into any translation SQL',
    !/(SELECT|INSERT|UPDATE|DELETE)[^;]{0,400}?tblSongTranslations[^;]{0,400}?['"]\s*\.\s*\$/.test(transBlock));

/* #2131 — the language is no longer tied to tblLanguages. That link
   (fk_Trans_Lang) held bare codes only, so a `pt-BR` or `zh-Hans` translation
   could never be recorded. schema.sql drops it (existing servers run
   migrate-drop-song-translations-language-fk.php); the one-translation-per-
   language rule stays. */
check('schema no longer ties TargetLanguage to tblLanguages, and keeps uq_Translation (#2131)',
    !/CONSTRAINT fk_Trans_Lang/.test(schemaSrc)
    && !/REFERENCES tblLanguages\(Code\)/.test(schemaSrc)
    && /UNIQUE KEY uq_Translation \(SourceSongId, TargetLanguage\)/.test(schemaSrc));

/* The language is tidied by the ONE shared rule before anything else, and the
   old registry lookup survives ONLY for a server that has not run the migration
   yet — there the link still exists, and a `pt-BR` INSERT inside the save
   transaction could cost the curator their lyrics edit. */
check('the language is tidied by the shared rule before it is used (#2131 / #2137)',
    /\$tidyLang = mediaLanguageTagForStorage\(\$tLang\)/.test(transBlock));

check('the tblLanguages lookup runs only while the old link still exists on the server',
    /\$langFkPresent = songTranslationsLanguageFkPresent\(\$db\)/.test(transBlock)
    && /if \(\$langFkPresent\) \{\s*\$lp/.test(transBlock)
    && /SELECT Code FROM tblLanguages WHERE Code IN \(\$lp\)/.test(transBlock)
    && /if \(\$langFkPresent && !isset\(\$langOk/.test(transBlock));

check('the target song is validated against tblSongs before insert',
    /SELECT SongId FROM tblSongs WHERE SongId IN \(\$ip\)/.test(transBlock));

check('a self-link is rejected server-side, not just in the UI',
    /strcasecmp\(\$tId, \$songId\) === 0/.test(transBlock));

check('a translation failure cannot roll back the curator\'s song edit',
    /catch \(\\Throwable \$_e\)[\s\S]{0,900}?translation links failed/.test(transBlock));

check('skipped links are reported to the client, never dropped silently',
    /\$respBody\['translationWarnings'\]/.test(saveSrc)
    && /translationWarnings/.test(editorSrc));

check('translationWarnings is omitted on the happy path (wire shape unchanged)',
    /if \(\$translationWarnings !== \[\]\) \{/.test(saveSrc));

/* ---------------------------------------------------------------------- */
/* 4. HONESTY — staged vs saved                                            */
/* ---------------------------------------------------------------------- */

check('the add toast no longer claims a completed write',
    !/showToast\('Translation link added\.'/.test(editorSrc),
    'that wording is what let the missing persistence go unnoticed');

check('the add toast says the link is staged until Save',
    /Translation link staged\. Click Save to persist\./.test(editorSrc));

check('the remove toast is equally explicit about staging',
    /Translation link removed\. Click Save to persist\./.test(editorSrc));

check('the UI mirrors the (SourceSongId, TargetLanguage) UNIQUE key',
    /uq_Translation \(SourceSongId, TargetLanguage\)/.test(schemaSrc)
    && /sameLangIdx/.test(editorSrc),
    'without this a curator can stage two links the DB can only store one of');

/* ---------------------------------------------------------------------- */
/* 5. The diff resolver, behaviourally                                     */
/* ---------------------------------------------------------------------- */

/**
 * A deliberately small stand-in for the shared language rule
 * (mediaLanguageTagForStorage(), includes/media_language.php) covering only the
 * shapes the cases below use — language, optional script, optional region —
 * with its letter-case tidying. The structural check above pins that the real
 * code calls the shared rule; the rule itself is tested against the policy's
 * own cases by tests/php/test-media-language-conformance.php.
 */
function tidyTag(tag) {
    const m = /^([A-Za-z]{2,3})(?:-([A-Za-z]{4}))?(?:-([A-Za-z]{2}|\d{3}))?$/.exec(tag);
    if (!m) return null;
    return [
        m[1].toLowerCase(),
        m[2] ? m[2][0].toUpperCase() + m[2].slice(1).toLowerCase() : '',
        m[3] ? m[3].toUpperCase() : '',
    ].filter(Boolean).join('-');
}

/**
 * Mirrors the PHP diff in editorSaveSongCore(): keyed on the TIDIED
 * TargetLanguage (case-insensitively, matching the utf8mb4_unicode_ci UNIQUE
 * key), returning the writes it would issue. `payload === null` models an
 * ABSENT key. `fkPresent` models whether the server has run the #2131
 * migration yet (true = not yet: the old tblLanguages link still exists).
 */
function diffTranslations(payload, existingRows, sourceId, knownLangs, knownSongs, fkPresent = true) {
    if (!Array.isArray(payload)) return { skipped: true, deletes: [], updates: [], inserts: [], warnings: [] };

    const warnings = [];
    const desired = new Map();
    /* #2137 review — two links SENT for one language (not the same link
       twice): nothing changes for that language (keep), and a warning. */
    const sentByKey = new Map();
    const keep = new Set();
    for (const t of payload) {
        if (!t) continue;
        const id = String(t.songId || '').trim();
        const lang = String(t.language || '').trim();
        if (!id || !lang) continue;
        if (id.toLowerCase() === sourceId.toLowerCase()) {
            warnings.push('self');
            continue;
        }
        const tidy = tidyTag(lang);
        if (!tidy) { warnings.push('lang'); keep.add(lang.toLowerCase()); continue; }
        const k = tidy.toLowerCase();
        const list = sentByKey.get(k) || [];
        if (!list.some((e) => e.raw === lang.toLowerCase() && e.songId.toLowerCase() === id.toLowerCase())) {
            list.push({ songId: id, language: tidy, raw: lang.toLowerCase() });
        }
        sentByKey.set(k, list);
    }
    for (const [k, list] of sentByKey) {
        if (list.length > 1) { warnings.push('same-language'); keep.add(k); continue; }
        desired.set(k, list[0]);
    }
    for (const [k, d] of [...desired]) {
        if (fkPresent && !knownLangs.includes(d.language.toLowerCase())) { warnings.push('lang'); desired.delete(k); keep.add(k); continue; }
        if (!knownSongs.includes(d.songId.toLowerCase())) { warnings.push('song'); desired.delete(k); keep.add(k); }
    }

    /* #2137 review — stored rows are matched by their TIDIED language too
       (a link stored as `iw` matches `he`), and a tidied match updates the
       language in place. Two stored rows that tidy to one language are left
       alone with a warning; that case, and the retired codes that cause it,
       need the real shared rule, so they are tested against the real PHP in
       tests/php/test-song-translations-sync.php rather than modelled here. */
    const existing = new Map(existingRows.map((r) => [(tidyTag(r.language) || r.language).toLowerCase(), r]));
    const deletes = [];
    const updates = [];
    const inserts = [];
    for (const [k, ex] of existing) if (!desired.has(k) && !keep.has(k)) deletes.push(ex.id);
    for (const [k, d] of desired) {
        const ex = existing.get(k);
        if (!ex) { inserts.push(d); continue; }
        if (ex.songId.toLowerCase() !== d.songId.toLowerCase() || ex.language !== d.language) {
            updates.push({ id: ex.id, songId: d.songId, language: d.language });
        }
    }
    return { skipped: false, deletes, updates, inserts, warnings };
}

const LANGS = ['en', 'es', 'fr'];
const SONGS = ['mp-1008', 'sdah-123', 'hlc-9', 'mp-1'];
const run = (p, e, known = SONGS) => diffTranslations(p, e, 'MP-1008', LANGS, known);
/* #2131 — the same diff on a server that HAS run the migration. */
const runMigrated = (p, e) => diffTranslations(p, e, 'MP-1008', LANGS, SONGS, false);

/* The common path: a song that has never used the panel must issue NO writes. */
let r = run([], []);
check('empty payload + empty table ⇒ zero writes',
    !r.skipped && r.deletes.length === 0 && r.updates.length === 0 && r.inserts.length === 0);

/* The safety valve: a caller that doesn't manage the collection changes nothing. */
r = run(null, [{ id: 7, songId: 'SDAH-123', language: 'es' }]);
check('absent key leaves stored links untouched',
    r.skipped && r.deletes.length === 0);

/* The reported bug: a staged link is persisted. */
r = run([{ songId: 'SDAH-123', language: 'es' }], []);
check('a newly staged link becomes an INSERT',
    r.inserts.length === 1 && r.inserts[0].songId === 'SDAH-123' && r.deletes.length === 0);

/* An unrelated save must not churn rows. */
r = run([{ songId: 'SDAH-123', language: 'es' }], [{ id: 7, songId: 'SDAH-123', language: 'es' }]);
check('an unchanged link issues no write at all',
    r.inserts.length === 0 && r.updates.length === 0 && r.deletes.length === 0);

/* Removing the last link must actually remove it — the mirror-image of the bug. */
r = run([], [{ id: 7, songId: 'SDAH-123', language: 'es' }]);
check('clearing the panel DELETEs the stored link',
    r.deletes.length === 1 && r.deletes[0] === 7);

/* Re-pointing keeps the row (and its Translator / Verified) alive. */
r = run([{ songId: 'HLC-9', language: 'es' }], [{ id: 7, songId: 'SDAH-123', language: 'es' }]);
check('re-pointing a language UPDATEs the existing row instead of churning it',
    r.updates.length === 1 && r.updates[0].id === 7 && r.inserts.length === 0 && r.deletes.length === 0);

/* The UNIQUE key allows one row per language — the diff must not emit two.
   #2137 review — nor guess which one was meant ("last wins" lost a stored
   link's translator): two sent links for one language change nothing. */
r = run([{ songId: 'SDAH-123', language: 'es' }, { songId: 'HLC-9', language: 'es' }], []);
check('two same-language links to different songs: neither is stored, with a warning',
    r.inserts.length === 0 && r.warnings.includes('same-language'));
r = run([{ songId: 'SDAH-123', language: 'es' }, { songId: 'HLC-9', language: 'es' }], [{ id: 7, songId: 'SDAH-123', language: 'es' }]);
check('…and a stored link for that language is kept as it is',
    r.deletes.length === 0 && r.updates.length === 0 && r.inserts.length === 0);

/* Different languages coexist happily. */
r = run([{ songId: 'SDAH-123', language: 'es' }, { songId: 'HLC-9', language: 'fr' }], []);
check('links in different languages both persist',
    r.inserts.length === 2);

/* Repeated saves must not accumulate duplicates. */
r = run([{ songId: 'SDAH-123', language: 'es' }], [{ id: 7, songId: 'sdah-123', language: 'ES' }]);
/* #2137 review — no duplicate and no delete; the stored `ES` is tidied to
   `es` in place (same row, so Translator / Verified survive). */
check('case differences do not create a duplicate row (the stored spelling is tidied in place)',
    r.inserts.length === 0 && r.deletes.length === 0
    && r.updates.length === 1 && r.updates[0].id === 7 && r.updates[0].language === 'es');

/* Guard rails. */
r = run([{ songId: 'MP-1008', language: 'en' }], []);
check('a self-link is dropped with a warning',
    r.inserts.length === 0 && r.warnings.includes('self'));

r = run([{ songId: 'SDAH-123', language: 'pt-BR' }], []);
check('before the #2131 migration: a regional tag absent from tblLanguages is skipped, not thrown',
    r.inserts.length === 0 && r.warnings.includes('lang'));

/* #2131 — after the migration: regional and script forms are real languages. */
r = runMigrated([{ songId: 'SDAH-123', language: 'pt-BR' }], []);
check('after the migration: a pt-BR translation link is stored',
    r.inserts.length === 1 && r.inserts[0].language === 'pt-BR' && r.warnings.length === 0);

r = runMigrated([{ songId: 'SDAH-123', language: 'zh-hant' }], []);
check('after the migration: letter case is tidied (zh-hant is stored as zh-Hant)',
    r.inserts.length === 1 && r.inserts[0].language === 'zh-Hant');

r = runMigrated([{ songId: 'SDAH-123', language: 'pt-br' }, { songId: 'HLC-9', language: 'pt-BR' }], []);
check('two spellings of one language to different songs: neither is stored, with a warning (#2137 review)',
    r.inserts.length === 0 && r.warnings.includes('same-language'));

r = runMigrated([{ songId: 'SDAH-123', language: 'pt-BR' }, { songId: 'HLC-9', language: 'pt-PT' }], []);
check('pt-BR and pt-PT are two different languages (policy TEXT-050)',
    r.inserts.length === 2);

r = runMigrated([{ songId: 'SDAH-123', language: 'Portuguese' }], []);
check('a language NAME is skipped with a warning, never stored as a tag',
    r.inserts.length === 0 && r.warnings.includes('lang'));

r = run([{ songId: 'GONE-1', language: 'es' }], [], SONGS);
check('a vanished target song is skipped with a warning',
    r.inserts.length === 0 && r.warnings.includes('song'));
r = run([{ songId: 'GONE-1', language: 'es' }], [{ id: 7, songId: 'SDAH-123', language: 'es' }], SONGS);
check('…and the link stored for that language is NOT deleted (#2137 review)',
    r.deletes.length === 0 && r.updates.length === 0);

/* #1601 / D-144 — the v2 panel's save is the SECOND caller of the shared core. Derive every caller from the tree
   (never a typed list) and hold each to the same rule: called inside the transaction's own try only, whose catch rolls back. */
{
    const callers = [];
    const walk = (dir) => {
        for (const name of readdirSync(dir)) {
            const full = join(dir, name);
            if (statSync(full).isDirectory()) { walk(full); continue; }
            if (!name.endsWith('.php') || full === SYNC_PHP) { continue; }
            const src = readFileSync(full, 'utf8');
            if (!/songTranslationsSaveLinksAllOrNothing/.test(src)) { continue; }   // cheap pre-filter: only these files are parsed
            if (/\bsongTranslationsSaveLinksAllOrNothing\s*\(/.test(blankPhpCommentsAndStrings(src))) { callers.push(full); }
        }
    };
    walk(WEB);
    check('the shared save core has exactly the two known callers (whole-song save, translation panel)',
        callers.length === 2 && callers.includes(SAVE_CORE) && callers.includes(PANEL_PHP), callers.map((c) => c.replace(WEB, '')).join(', '));
    for (const c of callers) {
        const why = linksCallOutsideOwnTry(readFileSync(c, 'utf8'));
        check(`${c.replace(WEB, '')}: the links are saved in no try of its own — only the transaction's, whose catch rolls back`, why === '', why);
    }
}

/* A bad entry must not take its valid siblings down with it. */
r = run([{ songId: 'SDAH-123', language: 'es' }, { songId: 'GONE-1', language: 'fr' }], []);
check('one bad link does not block the valid ones',
    r.inserts.length === 1 && r.inserts[0].songId === 'SDAH-123' && r.warnings.includes('song'));

/* ---------------------------------------------------------------------- */

console.log(`\n${passed} passed, ${failed} failed`);
if (failed > 0) {
    console.error('\nFailures:');
    for (const f of failures) console.error(`  - ${f}`);
    process.exit(1);
}
console.log('\nAll song translation round-trip assertions passed.');
