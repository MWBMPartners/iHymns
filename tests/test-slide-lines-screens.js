/**
 * tests/test-slide-lines-screens.js — every screen that exports for a
 * presentation program offers "Lines per slide" and passes it on (#2569)
 *
 * ELI5: a new export button that forgets the box fails here.
 *
 * The screens are found from the tree: any web file that calls an exporter.
 *
 * Usage: node tests/test-slide-lines-screens.js
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { stripBlockComments } from './lib/strip-source.js';

const PUB = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
const walk = (dir) => fs.readdirSync(dir, { withFileTypes: true }).flatMap((e) => {
    if (e.name === 'vendor' || e.name === 'protos') { return []; }
    const p = path.join(dir, e.name);
    return e.isDirectory() ? walk(p) : (/\.(js|php)$/.test(e.name) ? [p] : []);
});
const code = (f) => stripBlockComments(fs.readFileSync(f, 'utf8')).split('\n')
    .filter((l) => !/^\s*(\/\/|\*)/.test(l)).join('\n');

/* The exporters themselves, and the server's builder. */
const EXPORTERS = new Set(['manage/editor/format-export.js', 'manage/editor/propresenter-export.js',
    'manage/editor/api2.php', 'includes/easyworship_export.php']);
const CALL = /\.(exportSong|exportSongbook|exportSongAsBundle|exportAllAsBundle|exportSetlistAsProplaylist)\(|action=easyworship_export|(?<!function )\bexportWholeSongbook\(/;
/* Takes the box's answer from its caller, which is itself found by CALL. */
const HANDED_IN = new Set(['manage/editor/v2/book-export.js']);

const screens = walk(PUB).map((f) => [path.relative(PUB, f), code(f)])
    .filter(([name, src]) => !EXPORTERS.has(name) && CALL.test(src));

let passed = 0;
const test = (name, fn) => { fn(); passed++; console.log('  PASS  ' + name); };

test('the screens are found', () => {
    for (const known of ['js/modules/export-ui.js', 'js/modules/setlist.js', 'manage/editor/editor2.php',
        'manage/editor/v2/export.js', 'manage/editor/v2/book-export.js', 'js/modules/collection-export.js']) {
        assert.ok(screens.some(([name]) => name === known), known);
    }
});

test('each one mounts the box and asks it', () => {
    for (const [name, src] of screens) {
        if (HANDED_IN.has(name)) {
            assert.match(src, /\{[^}]*\bslides \}/, name + ' takes the answer');
            continue;
        }
        assert.match(src, /\bmountSlideLines\(/, name + ' has no lines-per-slide box');
        assert.match(src, /\bslideLinesFor\(/, name + ' does not ask the box');
    }
});

test('no screen passes a number of its own, or reads the old editor setting', () => {
    for (const [name, src] of screens) {
        assert.ok(!src.includes('ihymns_export_lines_per_slide'), name + ' reads the old setting');
        for (const m of src.matchAll(/\b(?:maxLinesPerSlide|linesPerSlide)\b\s*(?::|=' \+ encodeURIComponent\(String\()\s*([\w.]+)/g)) {
            assert.ok(['slides.lines', 'options.linesPerSlide', 'linesPerSlide', 'lines'].includes(m[1]), name + ': ' + m[0]);
        }
    }
});

test('a screen that passes the number passes the leftover too (D-241)', () => {
    for (const [name, src] of screens) {
        /* The variable or answer holding the number, then each place it is handed on. */
        const numbers = (src.match(/\b(?:maxLinesPerSlide|linesPerSlide)\b\s*(?::|=')|(?:options|options\b)\.linesPerSlide|\{ linesPerSlide\b/g) || []).length;
        const leftovers = (src.match(/\bslideLeftover\b\s*(?::|=')|options\.slideLeftover|linesPerSlide, slideLeftover\b/g) || []).length;
        assert.ok(leftovers >= numbers, `${name}: ${numbers} places pass the number, ${leftovers} the leftover`);
        if (/buildSongbookExport\(data,/.test(src)) {
            assert.match(src, /buildSongbookExport\(data,[^;]*\bslideLeftover\b/, name);
        }
    }
});

test('both editor boxes have the box, and the whole-songbook one is handed the answer', () => {
    const src = code(path.join(PUB, 'manage/editor/editor2.php'));
    assert.equal((src.match(/\bmountSlideLines\(/g) || []).length, 2);
    assert.match(src, /exportWholeSongbook\(\{[^}]*\bslides: slides\b/);
});

console.log('\n' + passed + ' checks passed.');
