/**
 * tests/test-opensong-empty-lines.js — an empty line inside a verse comes back
 * from an OpenSong file as the same one verse (#2574 item 13)
 *
 * ELI5: with "Whole section" we write an empty lyric line as a line holding one
 * space. Our importer read that as the end of the verse. Our files now say so in
 * an XML comment; files from elsewhere are read exactly as before.
 *
 * The real exporter and the real PHP importer. Usage: node <this file> (needs php).
 */
import assert from 'node:assert/strict';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const REPO = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
globalThis.window = globalThis;
require(path.join(REPO, 'appWeb/public_html/manage/editor/slide-lines.js'));
require(path.join(REPO, 'appWeb/public_html/manage/editor/format-export.js'));
const { buildOpenSong } = globalThis.iHymnsFormatExport._internal;

const importXml = (xml) => {
    const out = execFileSync('php', ['-r',
        'require $argv[1]; [$s, $e] = _bulkImport_parseOpenSong(stream_get_contents(STDIN), "TST", "T", 1, static fn() => 1); echo json_encode($s["components"] ?? $e);',
        path.join(REPO, 'appWeb/public_html/includes/song_importers.php')], { input: xml, encoding: 'utf8' });
    return JSON.parse(out).map((c) => [c.type, c.number, c.lines]);
};
const song = (components) => ({ title: 'Gap', number: 1, writers: [], composers: [], components });

let passed = 0, failed = 0;
const test = (name, fn) => {
    try { fn(); passed++; console.log('  PASS  ' + name); }
    catch (e) { failed++; console.log('  FAIL  ' + name + ' — ' + e.message); }
};

const original = [
    { type: 'verse', number: 1, lines: ['a', '', 'b'] },
    { type: 'chorus', number: null, lines: ['c', '   ', '', 'd', ''] },
    { type: 'verse', number: 2, lines: ['', 'e'] },
];
test('Whole section: each section comes back whole, empty lines and all', () => {
    assert.deepEqual(importXml(buildOpenSong(song(original), {})),
        [['verse', 1, ['a', '', 'b']], ['chorus', 0, ['c', '', '', 'd', '']], ['verse', 2, ['', 'e']]]);
});
test('a line with a chord or note but no words does not split the section either', () => {
    const xml = buildOpenSong(song([{ type: 'verse', number: 1, lines: ['a', '', 'b'], chords: [null, ['G'], null] }]), {});
    assert.deepEqual(importXml(xml), [['verse', 1, ['a', '', 'b']]]);
});
test('a song with no empty lines is written as before, with no comment', () => {
    assert.ok(!buildOpenSong(song([{ type: 'verse', number: 1, lines: ['a', 'b'] }]), {}).includes('<!--'));
});
test('split into slides, empty lines are not written, so no comment is needed', () => {
    const xml = buildOpenSong(song(original), { maxLinesPerSlide: 2, slideLeftover: 'strict' });
    assert.ok(!xml.includes('<!--'));
});

/* A file from elsewhere: a line of one space ends a section, as it always has. */
const elsewhere = '<?xml version="1.0"?>\n<song><title>T</title><lyrics>[V1]\n a\n \n b\n\n[C]\n c\n \n[V2]\n d\n</lyrics></song>';
test('a file made elsewhere is read as before', () => {
    assert.deepEqual(importXml(elsewhere),
        [['verse', 1, ['a']], ['verse', 1, ['b']], ['chorus', 0, ['c']], ['verse', 2, ['d']]]);
});
test('in our own file a truly empty line still ends the section', () => {
    const ours = buildOpenSong(song(original), {}).replace(/<lyrics>[\s\S]*<\/lyrics>/, '<lyrics>[V1]\n a\n\n[C]\n c\n</lyrics>');
    assert.ok(ours.includes('<!--'));
    assert.deepEqual(importXml(ours), [['verse', 1, ['a']], ['chorus', 0, ['c']]]);
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
