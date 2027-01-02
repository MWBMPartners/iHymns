/**
 * tests/test-openlyrics-songbook-zip.js — what a many-song OpenLyrics download is called (#2576)
 *
 * ELI5: a whole songbook for OpenLP is a plain zip of song files. OpenLP treats a file ending ".osz"
 * as one of its own saved services, which this is not, so the download must end ".zip", and nothing
 * on the site may offer or promise ".osz".
 *
 * Usage: node tests/test-openlyrics-songbook-zip.js
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const editor = path.join(root, 'appWeb/public_html/manage/editor');
require(path.join(editor, 'slide-lines.js'));
require(path.join(editor, 'propresenter-export.js'));
require(path.join(editor, 'format-export.js'));
const fmt = globalThis.iHymnsFormatExport;

const song = { id: 'CP-1', number: 1, title: 'One', songbook: 'CP', components: [{ type: 'verse', number: 1, lines: ['a line'] }] };
let failed = 0;
function test(label, fn) {
    try { fn(); console.log(`  PASS  ${label}`); }
    catch (err) { failed++; console.log(`  FAIL  ${label}\n        ${err.message}`); }
}

test('a named songbook downloads as "Name (ABBR) [OpenLyrics].zip"', () => {
    const r = fmt.openLyrics.exportSongbook([song], { songbookName: 'Carol Praise', songbookAbbr: 'CP' });
    assert.equal(r.filename, 'Carol Praise (CP) [OpenLyrics].zip');
    assert.equal(r.count, 1);
});
test('with an abbreviation only, or nothing, it is still a .zip', () => {
    assert.equal(fmt.openLyrics.exportSongbook([song], { songbookAbbr: 'CP' }).filename, 'CP [OpenLyrics].zip');
    assert.equal(fmt.openLyrics.exportSongbook([song]).filename, 'OpenLP Export [OpenLyrics].zip');
});
test('nothing on the site or in the help names ".osz"', () => {
    const found = [];
    const walk = (dir) => {
        for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
            const p = path.join(dir, e.name);
            if (e.isDirectory()) { if (!['vendor', 'node_modules'].includes(e.name)) { walk(p); } }
            else if (/\.(php|js|md|html|yaml|json)$/.test(e.name) && /\.osz\b/i.test(fs.readFileSync(p, 'utf8'))) { found.push(path.relative(root, p)); }
        }
    };
    walk(path.join(root, 'appWeb/public_html'));
    walk(path.join(root, 'help'));
    assert.deepEqual(found, []);
});

process.exit(failed ? 1 : 0);
