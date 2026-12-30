/**
 * iHymns — the Album box text made from tags, and which choice wins (#2486, D-197)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: every rule of the plan (docs/plans/propresenter-album-text-2296.md
 * section 3), every ready-made style, and the order of "just this time",
 * "usual", "church" and blank. All words are invented.
 *
 * USAGE: node tests/test-pp7-album-text.js
 */
import assert from 'node:assert/strict';
import '../appWeb/public_html/manage/editor/pp7-album-text.js';

const { render, normalise, resolve, STYLES, TAGS, LIMITS } = globalThis.iHymnsPP7Album;

let passed = 0;
function test(name, fn) { fn(); passed++; console.log('  PASS  ' + name); }

const style = (key) => STYLES.find((s) => s.key === key).parts;
const STANDARD = STYLES[0].parts;
const song = { songbookName: 'Zed Book', songbook: 'ZB', number: 42 };

test('the standard style drops each empty part with its punctuation', () => {
    assert.equal(render(STANDARD, song), 'Zed Book (ZB) #42');
    assert.equal(render(STANDARD, { ...song, number: null }), 'Zed Book (ZB)');
    assert.equal(render(STANDARD, { songbook: 'ZB', number: 42 }), '(ZB) #42');
    assert.equal(render(STANDARD, {}), '');
    assert.equal(render(STANDARD, { ...song, songbook: ' zed book ' }), 'Zed Book #42',
        'an abbreviation that is the name is not said twice');
    const same = { songbookName: 'MP', songbook: 'MP', number: 1008 };
    assert.equal(render(style('abbr-hash'), same), 'MP #1008',
        'a style without the name still shows an abbreviation equal to it');
    assert.equal(render(STANDARD, same), 'MP #1008');
});

test('every combination of missing values leaves no stray punctuation', () => {
    for (let mask = 0; mask < 8; mask++) {
        const s = { songbookName: mask & 1 ? 'Zed Book' : '', songbook: mask & 2 ? 'ZB' : ' ', number: mask & 4 ? 42 : 0 };
        const out = render(STANDARD, s);
        const want = [mask & 1 ? 'Zed Book' : '', mask & 2 ? '(ZB)' : '', mask & 4 ? '#42' : ''].filter(Boolean).join(' ');
        assert.equal(out, want, 'mask ' + mask);
        assert.doesNotMatch(out, /\(\)| {2}|^ | $|#$/, 'mask ' + mask);
    }
});

test('all seven ready-made styles, and each name matches what it writes', () => {
    const example = { songbookName: 'Mission Praise', songbook: 'MP', number: 1008 };
    assert.equal(STYLES.length, 7);
    for (const s of STYLES) {
        assert.equal(render(s.parts, example), s.name, s.key);
        assert.ok(normalise({ mode: 'own', parts: s.parts }), s.key);
    }
    assert.equal(render(style('comma-no'), { songbookName: 'Zed Book' }), 'Zed Book');
    assert.equal(render(style('number-first'), { songbookName: 'Zed Book' }), 'Zed Book', 'no leading space');
    assert.equal(render(style('abbr-hash'), { songbook: 'ZB' }), 'ZB');
});

test('fixed text: kept beside a filled tag, blank when every tag is empty, alone as written', () => {
    const parts = [{ k: 'text', v: 'Hymnal' }, { k: 'song.number', join: ' ', before: '#' }];
    assert.equal(render(parts, { number: 7 }), 'Hymnal #7');
    assert.equal(render(parts, { number: '0' }), '');
    assert.equal(render([{ k: 'text', v: 'Hymnal' }], {}), 'Hymnal');
    assert.equal(render([{ k: 'song.unheardOf', before: '[' }], song), '', 'an unknown tag writes nothing');
    assert.equal(render([{ k: 'song.unheardOf', after: '!' }, { k: 'song.number', join: ' ' }], song), '42');
});

test('each tag reads its own detail, tidied to one line', () => {
    const full = {
        id: 'ZB-0042', number: 42, title: 'A\r\nB', subtitle: ' Sub ', songbook: 'ZB', songbookName: 'Zed Book',
        songbookDisplayAbbr: 'Z_B', songbookPublisher: 'Quill House', songbookYear: '2nd edition', tuneName: 'PLUM',
        tuneMeter: 'CM', songKey: 'G', firstPublishedYear: 1901, copyrightYears: '1999-2001', copyrightHolder: 'Zed Press', ccli: '123',
    };
    const got = Object.fromEntries(TAGS.map((t) => [t.key, render([{ k: t.key }], full)]));
    assert.deepEqual(got, {
        'songbook.name': 'Zed Book', 'songbook.abbr': 'Z_B', 'song.number': '42', 'songbook.publisher': 'Quill House',
        'songbook.year': '2nd edition', 'song.title': 'A B', 'song.subtitle': 'Sub', 'song.tune': 'PLUM', 'song.metre': 'CM',
        'song.key': 'G', 'song.firstPublished': '1901', 'song.copyrightYears': '1999-2001', 'song.copyrightHolder': 'Zed Press',
        'song.ccli': '123', 'song.id': 'ZB-0042',
    });
    assert.ok(TAGS.every((t) => render([{ k: t.key }], {}) === ''));
});

test('long text is cut at 255 characters, never through one', () => {
    const title = (t) => render([{ k: 'song.title' }], { title: t });
    assert.equal(title('a'.repeat(300)).length, LIMITS.output);
    assert.equal(title('a'.repeat(254) + '\u{1F600}b'), 'a'.repeat(254) + '\u{1F600}');
    assert.equal(title('a'.repeat(254) + 'e\u0301b'), 'a'.repeat(254), 'the letter goes with its accent');
    assert.equal(title('a'.repeat(253) + '\u{1F469}\u200D\u{1F680}'), 'a'.repeat(253));
});

test('a damaged or over-long saved choice is refused', () => {
    const own = (parts) => normalise({ mode: 'own', parts });
    assert.deepEqual(normalise({ mode: 'off', parts: 1 }), { mode: 'off' });
    assert.deepEqual(normalise({ mode: 'org', org: 3 }), { mode: 'org', org: 3 });
    assert.deepEqual(own([{ k: 'song.later', join: '', junk: 1 }]), { mode: 'own', parts: [{ k: 'song.later' }] });
    for (const bad of [null, 7, 'own', [], {}, { mode: 'x' }, { mode: 'org', org: '3' }, { mode: 'org', org: 0 }]) {
        assert.equal(normalise(bad), null, JSON.stringify(bad));
    }
    const k = 'song.title';
    for (const parts of [null, [], [null], [{}], [{ k: 'a b' }], [{ k, join: 5 }], [{ k, before: 'x'.repeat(13) }],
        [{ k, after: 'a\nb' }], [{ k: 'text' }], [{ k: 'text', v: 'x'.repeat(61) }], Array(13).fill({ k }),
        Array(12).fill({ k: 'text', v: '\u{1F600}'.repeat(60), join: '\u{1F600}'.repeat(12), before: '\u{1F600}'.repeat(12), after: '\u{1F600}'.repeat(12) })]) {
        assert.equal(own(parts), null, JSON.stringify(parts)?.slice(0, 60));
    }
    assert.ok(own(Array(12).fill({ k })));
});

test('just this time, then usual, then church, then blank', () => {
    const one = { mode: 'own', parts: style('name') };
    const two = { mode: 'own', parts: style('abbr-hash') };
    const mary = { id: 1, name: "St Zed's", on: true, parts: STANDARD };
    const other = { id: 2, name: 'Quill Chapel', on: true, parts: style('name') };
    const at = (input) => { const r = resolve(input); return [r.from, r.parts && render(r.parts, song), r.ask]; };

    assert.deepEqual(at({}), ['none', null, false]);
    assert.deepEqual(at({ once: one, saved: two, churches: [mary] }), ['once', 'Zed Book', false]);
    assert.deepEqual(at({ saved: two, churches: [mary] }), ['usual', 'ZB #42', false]);
    assert.deepEqual(at({ saved: { mode: 'off' }, churches: [mary] }), ['usual', null, false]);
    assert.deepEqual(at({ churches: [mary] }), ['church', 'Zed Book (ZB) #42', false]);
    assert.deepEqual(at({ churches: [{ ...mary, on: false }] }), ['church', null, false]);
    assert.deepEqual(at({ churches: [mary, other] }), ['none', null, true], 'two churches that differ: ask');
    assert.deepEqual(at({ churches: [mary, { ...mary, id: 3 }] }), ['church', 'Zed Book (ZB) #42', false]);
    assert.deepEqual(at({ saved: { mode: 'org', org: 2 }, churches: [mary, other] }), ['church', 'Zed Book', false]);
    assert.deepEqual(at({ saved: { mode: 'org', org: 9 }, churches: [mary] }), ['church', 'Zed Book (ZB) #42', false],
        'a church since left counts as nothing saved');
    assert.deepEqual(at({ churches: [{ ...mary, parts: [] }] }), ['none', null, false], 'a damaged default is none');
});

console.log(`pp7 album text: ${passed} passed`);
