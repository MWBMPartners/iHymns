/**
 * tests/test-slide-lines-openlp.js — where OpenLyrics and OpenSong mark a slide
 * break, and that our own importers give whole sections back (#2569)
 *
 * ELI5: OpenLP and OpenSong each have their own "new slide here" mark. An
 * empty line or a separate block is not enough. Bringing the file back in must
 * not lose a word or cut a verse in two.
 *
 * Usage: node tests/test-slide-lines-openlp.js   (needs php on the PATH)
 */
import assert from 'node:assert/strict';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const REPO = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const ED = path.join(REPO, 'appWeb/public_html/manage/editor');
require(path.join(ED, 'slide-lines.js'));
require(path.join(ED, 'format-export.js'));
const formats = globalThis.iHymnsFormatExport;

const BREAK = '<p style="page-break-after: always;"/>';
const verse = { type: 'verse', number: 1, lines: ['l1', 'l2', 'l3', '', 'l4', 'l5'] };
const voiced = { type: 'chorus', number: 1, lines: ['c1', 'c2', 'c3', 'c4'],
    voices: [{ from: 1, to: 2, parts: [{ id: 1, kind: 'female', label: 'Women' }] }] };
const song = { title: 'T', writers: [], composers: [], components: [verse, voiced] };
const two = { maxLinesPerSlide: 2 };

const php = (parser, text) => JSON.parse(execFileSync('php', ['-r',
    '$d = dirname($argv[1]); require $d . "/song_importers.php"; $in = stream_get_contents(STDIN);'
    + ' echo json_encode($argv[2] === "ol" ? array_values(array_filter(_bulkImport_parseOpenLyrics($in)[0]["components"], "is_array")) : _bulkImport_parseOpenSongLyrics($in));',
    path.join(REPO, 'appWeb/public_html/includes/song_importers.php'), parser], { input: text, encoding: 'utf8' }));
const words = (components) => components.map((c) => c.lines);

let passed = 0;
const test = (name, fn) => { fn(); passed++; console.log('  PASS  ' + name); };

const ol = formats.openLyrics.build(song, two);
const blocks = [...ol.matchAll(/<lines( part="[^"]*")?>(.*?)<\/lines>/g)].map((m) => [(m[1] || '').trim(), m[2]]);

test('OpenLyrics: every slide but the last of a verse ends with the forced break, inside its block', () => {
    assert.deepEqual(blocks, [
        ['', 'l1<br/>l2' + BREAK], ['', 'l3' + BREAK], ['', 'l4<br/>l5'],
        ['', 'c1'], ['part="women"', 'c2' + BREAK], ['part="women"', 'c3'], ['', 'c4'],
    ]);
    assert.ok(!ol.includes('break='), 'not the optional break, which OpenLP only uses when words do not fit');
    /* OpenLP drops words that follow the break inside one block. */
    assert.ok(!/<p [^>]*\/>(?!<\/lines>)/.test(ol));
});

test('OpenLyrics: with no number there is no break and one block per run', () => {
    const whole = formats.openLyrics.build(song, {});
    assert.ok(!whole.includes('page-break'));
    assert.equal((whole.match(/<lines/g) || []).length, 4);
});

test('OpenLyrics comes back as whole sections', () => {
    assert.deepEqual(words(php('ol', ol)), [['l1', 'l2', 'l3', 'l4', 'l5'], ['c1', 'c2', 'c3', 'c4']]);
});

test('OpenLyrics: a break in the middle of a block, with or without <br/>, separates two lines', () => {
    for (const middle of [BREAK, '<br/>' + BREAK, BREAK + '<br/>', '<br/>' + BREAK + '<br/>']) {
        const xml = '<song xmlns="http://openlyrics.info/namespace/2009/song" version="0.8"><properties><titles>'
            + '<title>T</title></titles></properties><lyrics><verse name="v1"><lines>a' + middle + 'b</lines></verse></lyrics></song>';
        assert.deepEqual(words(php('ol', xml)), [['a', 'b']], middle);
    }
});

const os = formats.openSong.build(song, two);
const lyrics = os.match(/<lyrics>([\s\S]*)<\/lyrics>/)[1];

test('OpenSong: each slide but the last of a section ends with ||, and no empty line', () => {
    assert.equal(lyrics, '[V1]\n l1\n l2||\n l3||\n l4\n l5\n[C1]\n c1\n[WOMEN]\n c2||\n[WOMEN]\n c3\n c4\n');
});

test('OpenSong comes back with no marks in the words and no section cut in two', () => {
    const plain = formats.openSong.build({ ...song, components: [verse] }, two).match(/<lyrics>([\s\S]*)<\/lyrics>/)[1];
    assert.deepEqual(words(php('os', plain)), [['l1', 'l2', 'l3', 'l4', 'l5']]);
    /* Only a || after words at the end of a line is a slide break; every other | is the song's own. */
    assert.deepEqual(words(php('os', '[V1]\n |: Alleluia :|\n Lord | Savior\n a || b\n ||\n c|d||\n')),
        [['|: Alleluia :|', 'Lord | Savior', 'a || b', '||', 'c|d']]);
    assert.equal(php('os', lyrics).flatMap((c) => c.lines).join(), 'l1,l2,l3,l4,l5,c1,c2,c3,c4');
});

test('OpenLyrics: a section with no words still has a lines block, or OpenLP refuses the whole song', () => {
    for (const lines of [['', ''], []]) {
        for (const options of [two, {}]) {
            const xml = formats.openLyrics.build({ ...song, components: [{ type: 'verse', number: 1, lines }] }, options);
            assert.match(xml, /<verse name="v1">\s*<lines>(<br\/>)?<\/lines>\s*<\/verse>/, JSON.stringify([lines, options]));
        }
    }
});

test('OpenSong: no || before a different singing group unless that section comes back (no blank slide)', () => {
    const turns = { type: 'verse', number: 1, lines: ['a', 'b', 'c', 'd'],
        voices: [{ from: 2, to: 3, parts: [{ id: 1, kind: 'female', label: 'Women' }] }] };
    const words2 = (components) => formats.openSong.build({ ...song, components }, two).match(/<lyrics>([\s\S]*)<\/lyrics>/)[1];
    assert.equal(words2([turns]), '[V1]\n a\n b\n[WOMEN]\n c\n d\n');
    assert.equal(words2([turns, { type: 'verse', number: 1, lines: ['e'] }]), '[V1]\n a\n b||\n[WOMEN]\n c\n d\n[V1]\n e\n');
});

test('OpenSong: a wordless line with a chord or note never leaves a lone || (it came back as words)', () => {
    for (const carried of [{ chords: [null, null, 'C', null] }, { notes: [null, null, 'hold', null] }]) {
        const part = { type: 'verse', number: 1, lines: ['a', 'b', '', 'c'], ...carried };
        for (const n of [1, 2, 3]) {
            const words2 = formats.openSong.build({ ...song, components: [part] }, { maxLinesPerSlide: n })
                .match(/<lyrics>([\s\S]*)<\/lyrics>/)[1];
            assert.ok(!/^\s*\|\|$/m.test(words2), n + ': ' + JSON.stringify(words2));
            assert.deepEqual(words(php('os', words2)), [['a', 'b', 'c']], String(n));
        }
    }
    /* A last slide with no words leaves no break behind the one before it. */
    const tail = { type: 'verse', number: 1, lines: ['a', 'b', ''], chords: [null, null, 'C'] };
    assert.match(formats.openSong.build({ ...song, components: [tail] }, two), /<lyrics>\[V1\]\n a\n b\n<\/lyrics>/);
});

test('Proclaim: an empty line between slides, the group named again, and nothing changed with no number', () => {
    assert.equal(formats.proclaim.build(song, two),
        'T\n\nVerse 1\nl1\nl2\n\nl3\n\nl4\nl5\n\nChorus 1\nc1\nWOMEN\nc2\n\nWOMEN\nc3\nc4\n');
    assert.equal(formats.proclaim.build(song, {}),
        'T\n\nVerse 1\nl1\nl2\nl3\n\nl4\nl5\n\nChorus 1\nc1\nWOMEN\nc2\nc3\nc4\n');
});

console.log('\n' + passed + ' checks passed.');
