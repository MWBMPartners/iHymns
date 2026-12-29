/**
 * Every route hands the exporter every credit (#2296). The list is
 * EXPORT_CREDIT_FIELDS in propresenter-export.js; the credit roles are read from
 * schema.sql, so a new role cannot be forgotten. This side covers the song editor's
 * screen song; tests/php/test-pp7-credit-fields.php covers the server's routes.
 *
 * Run: node tests/test-pp7-credit-fields.js
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (f) => fs.readFileSync(path.join(ROOT, f), 'utf8');

const box = { window: {} };
vm.createContext(box);
vm.runInContext(read('appWeb/public_html/manage/editor/propresenter-export.js'), box);
const fields = [...box.window.iHymnsProPresenter.EXPORT_CREDIT_FIELDS];

/* A credit role is a tblSong* table that is nothing but a list of names. */
const plain = new Set(['Id', 'SongId', 'Name', 'SortOrder', 'CreatedAt']);
const roles = [...read('appWeb/.sql/schema.sql').matchAll(/CREATE TABLE IF NOT EXISTS tblSong(\w+) \(([\s\S]*?)\n\) ENGINE/g)]
    .filter(([, , body]) => {
        const cols = [...body.matchAll(/^ {4}(\w+)\s+[A-Z]/gm)].map((m) => m[1]).filter((c) => !['CONSTRAINT', 'INDEX', 'UNIQUE', 'KEY', 'FOREIGN', 'ON'].includes(c));
        return cols.includes('SongId') && cols.includes('Name') && cols.every((c) => plain.has(c));
    })
    .map(([, name]) => name[0].toLowerCase() + name.slice(1));
assert.ok(roles.length >= 6, 'credit tables found: ' + roles.join(', '));
for (const role of roles) assert.ok(fields.includes(role), 'EXPORT_CREDIT_FIELDS names ' + role);

const source = read('appWeb/public_html/manage/editor/v2/export.js');
const lift = (name) => {
    const at = source.indexOf('function ' + name + '(');
    assert.ok(at >= 0, name);
    return source.slice(at, source.indexOf('\n}\n', at) + 3);
};
const v2 = {};
vm.createContext(v2);
vm.runInContext(lift('runningOrder') + lift('buildExportSong'), v2);
const credits = {};
roles.forEach((r) => { credits[r] = [{ name: 'Zan ' + r }]; });
const slices = {
    song: { SongId: 'ZZ-1', Title: 'Invented', Copyright: 'old', CopyrightYears: '1978', CopyrightHolder: 'Zed', Ccli: '12',
        Iswc: 'T-1', Subtitle: 'Sub', FirstPublishedYear: 1901, TuneName: 'TUNE', LyricsPublicDomain: '0', MusicPublicDomain: '1' },
    credits, components: [], copyrightHolders: [{ name: 'Zed' }, { name: 'Quill House' }],
    musicDetails: { songKey: 'G', tuneMeter: '87.87', tuneName: 'TUNE' },
};
const song = v2.buildExportSong({ get: (k) => slices[k] });
for (const f of fields) assert.ok(f in song, 'the editor\'s song has ' + f);
for (const r of roles) assert.deepEqual([...song[r]], ['Zan ' + r], r);
assert.deepEqual([...song.copyrightHolders], ['Zed', 'Quill House']);
assert.equal(song.lyricsPublicDomain, false);
assert.equal(song.musicPublicDomain, true);
assert.equal(song.copyrightYears, '1978');
assert.equal(song.songKey, 'G');
assert.equal(song.tuneMeter, '87.87');
slices.song.TuneName = 'OTHER';
assert.equal(v2.buildExportSong({ get: (k) => slices[k] }).tuneMeter, '', 'the old tune\'s metre is not used for a new tune');

/* The editor keeps the holder list where Export reads it. */
assert.match(read('appWeb/public_html/manage/editor/editor2.php'), /store\.set\('copyrightHolders', data\.copyrightHolders/);
assert.match(read('appWeb/public_html/manage/editor/v2/metadata-tab.js'), /store\.set\('copyrightHolders', holders\)/);

console.log('  ✓ the editor\'s export song carries ' + fields.length + ' credit fields, ' + roles.length + ' roles');
