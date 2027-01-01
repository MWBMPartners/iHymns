/**
 * tests/test-slide-lines.js — lines per slide: which number is used and where
 * the slides are cut (#2569, D-240)
 *
 * ELI5: "just this time" beats your usual, which beats your church's, which
 * beats the whole section; and a verse of 5 lines at 2 is 2, 2, 1.
 *
 * Usage: node tests/test-slide-lines.js
 */
import assert from 'node:assert/strict';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const ED = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb/public_html/manage/editor');
/* Classic browser scripts: loading them sets the globals. */
require(path.join(ED, 'slide-lines.js'));
require(path.join(ED, 'export-churches.js'));
const lines = globalThis.iHymnsSlideLines;
const churches = globalThis.iHymnsExportChurches;

let passed = 0;
const test = async (name, fn) => { await fn(); passed++; console.log('  PASS  ' + name); };

const own = (n) => ({ mode: 'own', lines: n });
const church = (id, n) => ({ id, name: 'Church ' + id, lines: n });
const got = (input) => { const a = lines.resolve(input); return [a.lines, a.from, a.ask]; };

await test('just this time, then usual, then the church, then the whole section', () => {
    const list = [church(1, 2)];
    assert.deepEqual(got({ once: own(6), saved: own(4), churches: list }), [6, 'once', false]);
    assert.deepEqual(got({ saved: own(4), churches: list }), [4, 'usual', false]);
    assert.deepEqual(got({ churches: list }), [2, 'church', false]);
    assert.deepEqual(got({}), [0, 'none', false]);
});

await test('"whole section" is a choice; "not set" follows the church', () => {
    const list = [church(1, 2)];
    assert.deepEqual(got({ saved: own(0), churches: list }), [0, 'usual', false]);
    assert.deepEqual(got({ saved: null, churches: list }), [2, 'church', false]);
    assert.deepEqual(got({ churches: [church(1, 0)] }), [0, 'church', false]);
    assert.deepEqual(got({ once: { mode: 'org', org: 1 }, saved: own(6), churches: list }), [2, 'church', false]);
});

await test('two churches: the same number is used, different ones are asked about', () => {
    assert.deepEqual(got({ churches: [church(1, 2), church(2, 2)] }), [2, 'church', false]);
    const differ = [church(1, 2), church(2, 4)];
    assert.deepEqual(got({ churches: differ }), [0, 'none', true]);
    const a = lines.resolve({ saved: { mode: 'org', org: 2 }, churches: differ });
    assert.deepEqual([a.lines, a.church.name], [4, 'Church 2']);
});

await test('a church left counts as not set; one that sets nothing, or cannot be read, is not there', () => {
    assert.deepEqual(got({ saved: { mode: 'org', org: 9 }, churches: [church(1, 2)] }), [2, 'church', false]);
    assert.deepEqual(got({ saved: { mode: 'org', org: 9 }, churches: [] }), [0, 'none', false]);
    const orgs = [
        { id: '3', name: 'Hope', exportDefaults: { linesPerSlide: { lines: 2 } } },
        { id: 4, name: 'No setting', exportDefaults: { linesPerSlide: null } },
        { id: 5, name: 'Bad', exportDefaults: { linesPerSlide: { lines: 99 } } },
    ];
    assert.deepEqual(lines.churchesFrom(orgs), [{ id: 3, name: 'Hope', lines: 2 }]);
    assert.deepEqual(lines.churchesFrom(null), []);
});

await test('a saved choice that is damaged is no choice', () => {
    for (const bad of [null, 4, 'own', {}, own(-1), own(21), own(1.5), own(''), { mode: 'org', org: 0 }, { mode: 'off' }]) {
        assert.equal(lines.normalise(bad), null, JSON.stringify(bad));
    }
    assert.deepEqual(lines.normalise(own('4')), own(4));
    assert.deepEqual(lines.normalise({ mode: 'org', org: '7', extra: 1 }), { mode: 'org', org: 7 });
});

const verse = ['a', 'b', 'c', 'd', 'e'];

await test('5 lines at 2 is 2, 2, 1; at 4 is 4, 1; at 0 is one slide', () => {
    assert.deepEqual(lines.slideRanges(verse, [], 2), [[0, 1], [2, 3], [4]]);
    assert.deepEqual(lines.slideRanges(verse, [], 4), [[0, 1, 2, 3], [4]]);
    assert.deepEqual(lines.slideRanges(verse, [], 0), [[0, 1, 2, 3, 4]]);
    assert.equal(lines.slideRanges(verse, [], 1).length, 5);
    const long = Array.from({ length: 25 }, (_, i) => 'l' + i);
    assert.deepEqual(lines.slideRanges(long, [], 20).map((r) => r.length), [20, 5]);
    assert.deepEqual(lines.slideRanges(long, [], 21).map((r) => r.length), [25]);
});

await test('when splitting, an empty line ends the slide and is dropped, unless it carries a chord or note', () => {
    const src = ['a', '', 'b', 'c', 'd', '  ', ''];
    assert.deepEqual(lines.slideRanges(src, [], 2), [[0], [2, 3], [4]]);
    const chords = ['', '', '', '', '', 'G', ''];
    const notes = ['', 'slow', '', '', '', '', ''];
    assert.deepEqual(lines.slideRanges(src, [chords, notes], 2), [[0, 1], [2, 3], [4, 5]]);
    assert.deepEqual(lines.slideRanges(src, [], 0), [[0, 1, 2, 3, 4, 5, 6]]);
    assert.deepEqual(lines.slideRanges(['', ''], [], 2), [[]]);
    assert.deepEqual(lines.slideRanges([], [], 2), [[]]);
});

await test('a leftover line: on its own slide, shared out evenly, or on the last slide (D-241)', () => {
    const sizes = (count, n, leftover) => lines.slideRanges(Array.from({ length: count }, (_, i) => 'l' + i), [], n, leftover)
        .map((r) => r.length);
    for (const [count, n, strict, even, join] of [
        [5, 2, [2, 2, 1], [2, 2, 1], [2, 3]],
        [5, 4, [4, 1], [3, 2], [5]],
        [7, 4, [4, 3], [4, 3], [4, 3]],
        [9, 4, [4, 4, 1], [3, 3, 3], [4, 5]],
        [6, 4, [4, 2], [3, 3], [4, 2]],
        [1, 4, [1], [1], [1]],
        [3, 1, [1, 1, 1], [1, 1, 1], [1, 1, 1]],
    ]) {
        assert.deepEqual([sizes(count, n, 'strict'), sizes(count, n, 'even'), sizes(count, n, 'join')],
            [strict, even, join], count + ' at ' + n);
        assert.deepEqual(sizes(count, n), strict);
        assert.deepEqual(sizes(count, n, 'nonsense'), strict);
    }
    /* Each side of an empty line is worked out on its own. */
    assert.deepEqual(lines.slideRanges(['a', 'b', 'c', '', 'd', 'e', 'f'], [], 2, 'join'), [[0, 1, 2], [4, 5, 6]]);
});

await test('the leftover travels with whoever gave the number', () => {
    const joined = (n) => ({ mode: 'own', lines: n, leftover: 'join' });
    const pick = (input) => { const a = lines.resolve(input); return [a.lines, a.leftover]; };
    const list = [Object.assign(church(1, 2), { leftover: 'even' })];
    assert.deepEqual(pick({ churches: list }), [2, 'even']);
    assert.deepEqual(pick({ saved: own(4), churches: list }), [4, 'strict']);
    assert.deepEqual(pick({ saved: joined(4), churches: list }), [4, 'join']);
    assert.deepEqual(pick({ once: own(3), saved: joined(4), churches: list }), [3, 'strict']);
    assert.deepEqual(pick({ churches: [list[0], Object.assign(church(2, 2), { leftover: 'even' })] }), [2, 'even']);
    const differ = lines.resolve({ churches: [list[0], Object.assign(church(2, 2), { leftover: 'join' })] });
    assert.deepEqual([differ.lines, differ.leftover, differ.ask], [2, 'strict', false]);
    assert.deepEqual(pick({ saved: { mode: 'org', org: 2 }, churches: [list[0], Object.assign(church(2, 2), { leftover: 'join' })] }),
        [2, 'join']);
    assert.deepEqual(lines.normalise(joined(2)), joined(2));
    for (const dropped of [joined(1), joined(0), { mode: 'own', lines: 2, leftover: 'strict' }, { mode: 'own', lines: 2, leftover: 'x' }]) {
        assert.equal(lines.normalise(dropped).leftover, undefined, JSON.stringify(dropped));
    }
    assert.deepEqual(lines.churchesFrom([{ id: 3, name: 'Hope', exportDefaults: { linesPerSlide: { lines: 2, leftover: 'join' } } }]),
        [{ id: 3, name: 'Hope', lines: 2, leftover: 'join' }]);
});

await test('the churches are fetched once for everyone, and never hold up a download', async () => {
    let asked = 0;
    churches.setLoader(async () => { asked++; return [{ id: 1, name: 'Hope' }]; });
    const [a, b] = await Promise.all([churches.load(), churches.load()]);
    assert.deepEqual([asked, a, b, churches.unread()], [1, [{ id: 1, name: 'Hope' }], [{ id: 1, name: 'Hope' }], false]);
    churches.setLoader(async () => { throw new Error('offline'); });
    assert.deepEqual([await churches.load(), churches.unread()], [[], true]);
    churches.setLoader(() => new Promise(() => {}));
    assert.deepEqual([await churches.load(20), churches.unread()], [[], true]);
    assert.equal(churches.WAIT_MS, 3000);
});

console.log('\n' + passed + ' checks passed.');
