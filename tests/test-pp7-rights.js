/**
 * What goes in each ProPresenter credit box (#2296): a table of cases, the
 * years/holder/old-text choice against the shared PHP<->JS fixture and PHP
 * itself, and the built file decoded again with the protos.
 *
 * All names and words are invented. Run: node tests/test-pp7-rights.js
 */
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import protobuf from 'protobufjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const EDITOR = path.join(ROOT, 'appWeb/public_html/manage/editor');
const bundle = JSON.parse(fs.readFileSync(path.join(EDITOR, 'protos/proto-bundle.json'), 'utf8'));
const sandbox = { window: {}, protobuf, crypto: globalThis.crypto, TextEncoder, TextDecoder, Uint8Array, Uint32Array, setTimeout, console };
vm.createContext(sandbox);
for (const file of ['pp7-album-text.js', 'propresenter-export.js']) {
    vm.runInContext(fs.readFileSync(path.join(EDITOR, file), 'utf8'), sandbox);
}
/* The standard Album style (#2486), as a saved choice. */
const albumOn = { album: { mode: 'own', parts: sandbox.window.iHymnsPP7Album.STYLES[0].parts } };
const pp7 = sandbox.window.iHymnsProPresenter;
const { rightsForExport, copyrightStatement } = pp7._internal;

/* ---- the choice between years/holder and the old text ---- */
const cases = JSON.parse(fs.readFileSync(path.join(ROOT, 'tests/fixtures/copyright-statement-cases.json'), 'utf8')).cases;
assert.ok(cases.length > 5);
for (const c of cases) {
    assert.equal(copyrightStatement({ copyrightYears: c.years, copyrightHolder: c.holder, copyright: c.legacy }), c.expected, c.label);
}
const holderCases = [
    ['1978', 'Old Single', 'old text', [' Zed Press ', '', 'Quill House']],
    ['', 'Old Single', 'old text', ['', '  ']],
    ['', '', 'old text', []],
    ['1990, 1991', '', '', ['Zed Press']],
];
let php = null;
try {
    php = JSON.parse(execFileSync('php', ['-r',
        'require $argv[1]; $o=[]; foreach (json_decode($argv[2]) as $c) { $o[] = ihymns_copyright_statement($c[0],$c[1],$c[2],$c[3]); } echo json_encode($o);',
        path.join(ROOT, 'appWeb/public_html/includes/copyright_display.php'), JSON.stringify(holderCases)]).toString());
} catch (e) {
    if (e.code !== 'ENOENT') { throw e; }
    console.log('  (PHP not installed: several-holder comparison NOT RUN)');
}
if (php) {
    holderCases.forEach(([years, holder, legacy, holders], i) => {
        assert.equal(copyrightStatement({ copyrightYears: years, copyrightHolder: holder, copyright: legacy, copyrightHolders: holders }), php[i], 'holders case ' + i);
    });
}

/* ---- the boxes ---- */
const box = (song) => { const r = rightsForExport(song); return [r.publisher, r.year, r.line]; };
const table = [
    ['years + holder', { copyrightYears: '1978', copyrightHolder: 'Zed Press', copyright: 'ignored 2001' }, ['Zed Press', 1978, '© 1978 Zed Press']],
    ['several years', { copyrightYears: '1978, 1987', copyrightHolder: 'Zed Press' }, ['1978, 1987 Zed Press', null, '© 1978, 1987 Zed Press']],
    ['a range', { copyright: '1978-80 Zed Press' }, ['1978-80 Zed Press', null, '© 1978-80 Zed Press']],
    ['1899', { copyright: '1899 Zed Press' }, ['Zed Press', 1899, '© 1899 Zed Press']],
    ['(C) in the old text', { copyright: '(C) 1978 Zed Press' }, ['Zed Press', 1978, '(C) 1978 Zed Press']],
    ['(C) with several years', { copyright: '(C) 1978, 1987 Zed' }, ['(C) 1978, 1987 Zed', null, '(C) 1978, 1987 Zed']],
    ['year at the end', { copyright: '© Zed Press, 2004.' }, ['Zed Press', 2004, '© Zed Press, 2004.']],
    ['year mid-sentence', { copyright: 'Words 1978 Zed; tune Quill' }, ['Words 1978 Zed; tune Quill', null, 'Words 1978 Zed; tune Quill']],
    ['year alone', { copyrightYears: '1978' }, ['', 1978, '© 1978']],
    ['old text, no year', { copyright: 'Public Domain' }, ['Public Domain', null, 'Public Domain']],
    ['nothing', {}, ['', null, '']],
    ['both public domain', { lyricsPublicDomain: true, musicPublicDomain: 1, copyrightYears: '1978' }, ['Public Domain', null, 'Public Domain']],
    ['words public domain', { lyricsPublicDomain: '1', musicPublicDomain: '0', copyrightYears: '1978', copyrightHolder: 'Zed' },
        ['Words: Public Domain, Music: 1978 Zed', null, 'Words: Public Domain, Music: 1978 Zed']],
    ['music public domain', { musicPublicDomain: true, copyright: 'Zed' }, ['Words: Zed, Music: Public Domain', null, 'Words: Zed, Music: Public Domain']],
    ['words public domain, no rights text', { lyricsPublicDomain: true }, ['Words: Public Domain', null, 'Words: Public Domain']],
    ['several holders', { copyrightYears: '1978', copyrightHolder: 'Zed', copyrightHolders: ['Zed', 'Quill House'] }, ['Zed / Quill House', 1978, '© 1978 Zed / Quill House']],
    ['first published is never a copyright year', { firstPublishedYear: 1901, copyrightHolder: 'Zed' }, ['Zed', null, '© Zed']],
];
for (const [label, song, expected] of table) assert.deepEqual(box(song), expected, label);

const people = rightsForExport({ writers: ['Ann One', 'Bo Both'], composers: ['bo both', 'Cy Three'],
    adaptors: ['Ada'], translators: ['Tam', 'Ula'], arrangers: ['Arr'], artists: ['First Choir', 'Second Choir'] });
assert.equal(people.author, 'Ann One, Bo Both, Cy Three (translators: Tam, Ula)', 'each person once; translators in brackets; adaptors and arrangers stay out');
assert.equal(rightsForExport({ translators: ['Tam'] }).author, '(translators: Tam)');
assert.equal(people.artist, 'First Choir, Second Choir');

/* Public domain: never a claim the ticks do not make, no doubled label, no arrangement copyright lost. */
const pub = (song) => rightsForExport(song).publisher;
for (const [label, song, expected] of [
    ['words ticked, old text says public domain', { lyricsPublicDomain: true, copyright: 'Public Domain' }, 'Words: Public Domain'],
    ['words ticked, public domain and a holder', { lyricsPublicDomain: true, copyright: 'Public Domain; 2001 Zed' }, 'Words: Public Domain, Music: 2001 Zed'],
    ['words ticked, text labels the music', { lyricsPublicDomain: true, copyright: 'Words: old, Music: 1990 Zed' }, 'Words: Public Domain, Music: 1990 Zed'],
    ['words ticked, arrangement', { lyricsPublicDomain: true, copyright: 'Arr. 2001 Zed' }, 'Words: Public Domain, Arr. 2001 Zed'],
    ['music ticked, text already labelled', { musicPublicDomain: true, copyright: 'Words: 1990 Zed' }, 'Words: 1990 Zed, Music: Public Domain'],
    ['music ticked, arrangement', { musicPublicDomain: true, copyright: 'Arrangement 2001 Zed' }, 'Music: Public Domain, Arrangement 2001 Zed'],
    ['both ticked, arrangement text', { lyricsPublicDomain: true, musicPublicDomain: true, copyright: 'Arr. 2001 Zed' }, 'Public Domain, Arr. 2001 Zed'],
    ['both ticked, arranger holds it', { lyricsPublicDomain: true, musicPublicDomain: true, arrangers: ['Zed'], copyrightYears: '2001', copyrightHolder: 'Zed' }, 'Public Domain, 2001 Zed'],
]) assert.equal(pub(song), expected, label);

/* A year inside a holder's name is part of the name. */
assert.deepEqual(box({ copyrightHolder: 'Studio 2000' }), ['Studio 2000', null, '© Studio 2000']);
assert.deepEqual(box({ copyrightYears: '1978', copyrightHolder: 'Studio 2000' }), ['Studio 2000', 1978, '© 1978 Studio 2000']);

/* A ';' or a tab inside a name is cleaned the same way for the Author box and the Notes. */
const odd = rightsForExport({ writers: ['Ann;\tOne'], composers: ['Cy\nThree'] });
assert.equal(odd.author, 'Ann, One, Cy Three');

/* ---- the file itself, read back with the protos ---- */
await pp7.init({ protobuf, bundle });
const Presentation = protobuf.Root.fromJSON(bundle).lookupType('rv.data.Presentation');
const song = { id: 'ZZ-0042', number: 42, title: 'Invented Song', songbook: 'ZZ', tuneName: 'MADE UP', ccli: '1234',
    writers: ['Ann One'], composers: ['Cy Three'], artists: ['First Choir'],
    copyrightYears: '1978', copyrightHolder: 'Zed Press', components: [{ type: 'verse', number: 1, lines: ['blorp fen'] }] };
const doc = Presentation.decode(await pp7.buildPresentation(song, { preSlideOrder: 'title', padNumber: 3 }));
assert.equal(doc.name, '042 (ZZ) - Invented Song (MADE UP)');
assert.equal(doc.ccli.author, 'Ann One, Cy Three');
assert.equal(doc.ccli.publisher, 'Zed Press');
assert.equal(doc.ccli.copyrightYear ?? doc.ccli.copyright_year, 1978);
assert.equal(doc.ccli.display, true);
const rtf = doc.cues[0].actions[0].slide.presentation.baseSlide ?? doc.cues[0].actions[0].slide.presentation.base_slide;
const title = Buffer.from((rtf.elements[0].element.text.rtfData ?? rtf.elements[0].element.text.rtf_data)).toString('latin1');
for (const wanted of ['Invented Song', 'First Choir', 'Ann One, Cy Three', '1978 Zed Press', 'CCLI Song # 1234']) {
    assert.ok(title.includes(wanted), 'title slide shows ' + wanted);
}

/* The details with no box go in the Notes, the Album only when asked (D-169, D-170). */
assert.equal(doc.notes, ['iHymns song details', 'Words: Ann One', 'Music: Cy Three', 'Tune: MADE UP'].join('\n'));
assert.equal(doc.ccli.album, '');
const full = { ...song, songbookName: 'Zed Book', adaptors: ['Ada Four'], translators: ['Tam Five'], arrangers: ['Arr Six'],
    songKey: 'G', tuneMeter: '87.87', firstPublishedYear: 1901,
    subtitle: 'A second name', iswc: 'T-034.524.680-1' };
const fullDoc = Presentation.decode(await pp7.buildPresentation(full, {}));
assert.equal(fullDoc.ccli.author, 'Ann One, Cy Three (translators: Tam Five)');
assert.equal(fullDoc.notes, ['iHymns song details', 'Words: Ann One', 'Music: Cy Three', 'Adapted by: Ada Four', 'Arranged by: Arr Six',
    'Subtitle: A second name', 'Tune: MADE UP', 'Metre: 87.87', 'Key: G', 'ISWC: T-034.524.680-1', 'First published: 1901'].join('\n'));
const oddDoc = Presentation.decode(await pp7.buildPresentation({ ...song, writers: ['Ann;\tOne'] }, {}));
assert.ok(oddDoc.notes.includes('Words: Ann, One\n'), oddDoc.notes);
assert.equal(oddDoc.ccli.author, 'Ann, One, Cy Three');
assert.equal(fullDoc.ccli.album, '', 'Album stays blank unless switched on');
const albumLine = 'Zed Book (' + full.songbook + ') #' + full.number;
assert.equal(Presentation.decode(await pp7.buildPresentation(full, albumOn)).ccli.album, albumLine);
assert.equal(Presentation.decode(await pp7.buildPresentation(full, { album: { mode: 'off' } })).ccli.album, '');
/* A words-only song as the server sends it (no tune, metre or key) has no line for them. */
const words = Presentation.decode(await pp7.buildPresentation({ ...full, tuneName: '', tuneMeter: null, songKey: null }, {}));
assert.ok(!/Tune:|Metre:|Key:/.test(words.notes), words.notes);
/* Every bulk route honours the choice. */
for (const f of [...await pp7._internal.buildBulkFiles([full], albumOn),
    ...await pp7._internal.buildSetlistProFiles([full], albumOn)]) {
    assert.equal(Presentation.decode(f.bytes).ccli.album, albumLine);
}
assert.equal(Presentation.decode(await pp7.buildPresentation({ title: 'Bare', components: song.components }, {})).notes, '');

/* A bundle's and a set list's presentations are named as their files are. */
const bulk = await pp7._internal.buildBulkFiles([song, { ...song, id: 'ZZ-0043' }], {});
assert.equal(new Set(bulk.map((f) => f.name)).size, 2);
const set = await pp7._internal.buildSetlistProFiles([song, { ...song, id: 'ZZ-0043' }], {});
for (const f of [...bulk, ...set]) assert.equal(Presentation.decode(f.bytes).name + '.pro', f.name);

console.log('  ✓ ProPresenter credit boxes: ' + table.length + ' cases, ' + cases.length + ' shared copyright cases, decoded file');
