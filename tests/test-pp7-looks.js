/**
 * iHymns — ProPresenter looks and the options panel (#2296 steps 7 and 8)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: the plain look changes nothing; the other looks write bold, italic,
 * outline, shadow and section colours the way a REAL ProPresenter file writes
 * them; the choice is remembered; every screen with a ProPresenter button
 * shows the panel.
 *
 * The expected spellings come from tests/fixtures/propresenter/
 * owner-v21-002-sdah-sanitised.pro (a real ProPresenter export), never from
 * our own output (rule #47).
 *
 * USAGE: node tests/test-pp7-looks.js
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PUB = path.join(ROOT, 'appWeb', 'public_html');

const store = new Map();
globalThis.localStorage = {
    getItem: (k) => (store.has(k) ? store.get(k) : null),
    setItem: (k, v) => store.set(k, String(v)),
};

const protobuf = require('protobufjs');
const bundle = JSON.parse(fs.readFileSync(path.join(PUB, 'manage/editor/protos/proto-bundle.json'), 'utf8'));
/* All are classic browser scripts: loading them sets the globals. */
require(path.join(PUB, 'manage/editor/pp7-album-text.js'));
require(path.join(PUB, 'manage/editor/pp7-looks.js'));
require(path.join(PUB, 'manage/editor/propresenter-export.js'));
const looks = globalThis.iHymnsPP7Looks;
const PP = globalThis.iHymnsProPresenter;
await PP.init({ protobuf, bundle });
const Presentation = protobuf.Root.fromJSON(bundle).lookupType('rv.data.Presentation');

/* The real file. */
const real = Presentation.decode(fs.readFileSync(path.join(ROOT, 'tests/fixtures/propresenter/owner-v21-002-sdah-sanitised.pro')));
const slidesOf = (p) => p.cues.flatMap((c) => c.actions)
    .filter((a) => a.slide)
    .map((a) => a.slide.presentation.base_slide);
const textOf = (slide) => slide.elements[0].element.text;
const rtfOf = (slide) => Buffer.from(textOf(slide).rtf_data).toString();
const realSlide = slidesOf(real).find((s) => /Arial-BoldMT/.test(rtfOf(s)));
assert.ok(realSlide, 'the real file has a bold slide to compare with');

const song = {
    title: 'Invented', writers: ['A Writer'],
    components: [
        { type: 'verse', number: 1, lines: ['alpha one', 'alpha two'] },
        { type: 'chorus', lines: ['beta one'] },
    ],
};
const build = async (options) => Presentation.decode(await PP.buildPresentation(song, options));

let pass = 0, fail = 0;
async function test(name, fn) {
    try { await fn(); console.log(`  ✓ ${name}`); pass++; }
    catch (err) { console.error(`  ✗ ${name}\n      ${err && err.message}`); fail++; }
}
console.log('ProPresenter looks (#2296):');

const plainOf = (p) => slidesOf(p).map((s) => ({
    rtf: rtfOf(s), font: textOf(s).attributes.font, box: s.elements[0].element.bounds,
    shadow: textOf(s).shadow.enable, bg: !!s.draws_background_color,
}));

await test('the plain look writes exactly what no look wrote', async () => {
    const a = await build({});
    const b = await build({ look: 'plain' });
    assert.deepEqual(plainOf(a), plainOf(b));
    assert.ok(plainOf(a).every((s) => /\\pard\\pardirnatural\\qc\\partightenfactor0\\f0\\fs160 \\cf1 \\uc1/.test(s.rtf)));
    assert.ok(a.cue_groups.every((g) => !g.group.color));
});

await test('bold, outline and shadow are spelled as the real file spells them', async () => {
    const [verse, chorus] = slidesOf(await build({ look: 'bold' }));
    const r = textOf(realSlide);
    for (const key of ['name', 'size', 'bold']) {
        assert.equal(textOf(verse).attributes.font[key], r.attributes.font[key], 'font.' + key);
    }
    assert.equal(textOf(verse).attributes.stroke_width, r.attributes.stroke_width);
    assert.equal(textOf(verse).shadow.enable, r.shadow.enable);
    for (const word of ['\\b', '\\fs220', '\\outl0', '\\strokewidth-40']) {
        assert.ok(rtfOf(realSlide).includes(word), 'the real file has ' + word);
        assert.ok(rtfOf(verse).includes(word), 'ours has ' + word);
    }
    assert.equal(textOf(chorus).attributes.font.name, 'Arial-BoldItalicMT');
    assert.ok(/\\b\\i\\fs220/.test(rtfOf(chorus)));
});

await test('section colours, background, lower third and left alignment', async () => {
    const colour = await build({ look: 'colour' });
    assert.ok(colour.cue_groups[0].group.color.blue > 0.5, 'verse is blue');
    assert.ok(colour.cue_groups[1].group.color.red > 0.5, 'chorus is red');
    const dark = slidesOf(await build({ look: 'ihymns' }));
    assert.ok(dark.every((s) => s.draws_background_color === true && s.background_color.blue > 0));
    const low = slidesOf(await build({ look: 'lower-third' }))[0].elements[0].element.bounds;
    assert.ok(low.origin.y >= 648 && low.origin.y + low.size.height <= 1080);
    assert.ok(/\\ql\\partightenfactor0/.test(rtfOf(slidesOf(await build({ look: 'left' }))[0])));
});

await test('the choice is remembered, and a download uses it unless told otherwise', async () => {
    assert.deepEqual(looks.read(), { preSlideOrder: 'lyrics', look: 'plain' });
    looks.save({ preSlideOrder: 'title-blank', look: 'bold' });
    assert.deepEqual(looks.read(), { preSlideOrder: 'title-blank', look: 'bold' });
    const o = PP._internal.withSavedOptions({ linesPerSlide: 2 });
    assert.deepEqual([o.preSlideOrder, o.look, o.linesPerSlide], ['title-blank', 'bold', 2]);
    assert.equal(PP._internal.withSavedOptions({ look: 'left' }).look, 'left');
    store.set(looks.STORAGE_KEY, '{"look":"nonsense","preSlideOrder":7}');
    assert.deepEqual(looks.read(), { preSlideOrder: 'lyrics', look: 'plain' });
    store.set(looks.STORAGE_KEY, 'not json');
    assert.deepEqual(looks.read(), { preSlideOrder: 'lyrics', look: 'plain' });
});

await test('every download entry point reads the remembered choice', async () => {
    const src = fs.readFileSync(path.join(PUB, 'manage/editor/propresenter-export.js'), 'utf8');
    const names = [...src.matchAll(/async function (export\w+)\(/g)].map((m) => m[1]);
    assert.ok(names.length >= 5);
    for (const name of names) {
        const at = src.indexOf('async function ' + name + '(');
        assert.ok(src.slice(at, src.indexOf('\n    }\n', at)).includes('withSavedOptions('), name);
    }
});

await test('every screen with a ProPresenter button shows the panel and loads the looks', async () => {
    const walk = (dir) => fs.readdirSync(dir, { withFileTypes: true }).flatMap((e) =>
        e.isDirectory() ? (e.name === 'vendor' || e.name === 'protos' ? [] : walk(path.join(dir, e.name))) : [path.join(dir, e.name)]);
    const files = walk(PUB).filter((f) => /\.(js|php)$/.test(f));
    /* Comments stripped, so a mention is not taken for a call. */
    const read = (f) => fs.readFileSync(f, 'utf8').replace(/\/\*[\s\S]*?\*\/|<!--[\s\S]*?-->/g, '');
    const callers = files.filter((f) => !f.endsWith('propresenter-export.js')
        && /iHymnsProPresenter[\s\S]*\.export\w+\(|\bpp7\.export\w+\(/.test(read(f)));
    assert.ok(callers.length >= 3, 'found the screens: ' + callers.length);
    for (const f of callers) {
        assert.ok(read(f).includes('mountPp7Options('), path.relative(PUB, f) + ' shows the panel');
    }
    const pages = files.filter((f) => /<script src="propresenter-export\.js/.test(read(f)));
    assert.ok(pages.length >= 1);
    for (const f of pages) {
        const s = read(f);
        const at = s.indexOf('<script src="pp7-looks.js');
        assert.ok(at !== -1 && at < s.indexOf('<script src="propresenter-export.js'), path.relative(PUB, f));
        const text = s.indexOf('<script src="pp7-album-text.js');
        assert.ok(text !== -1 && text < at, path.relative(PUB, f) + ' loads the Album text maker first');
    }
});

await test('the Album choice has its own key, blank until switched on; an old tick reads as the standard style', async () => {
    const constants = fs.readFileSync(path.join(PUB, 'js/constants.js'), 'utf8');
    assert.ok(constants.includes(`STORAGE_PP7_ALBUM = '${looks.ALBUM_KEY}'`), 'the two files spell one key');
    const standard = { mode: 'own', parts: globalThis.iHymnsPP7Album.STYLES[0].parts };
    store.clear();
    assert.equal(looks.readAlbum(), null);
    store.set(looks.STORAGE_KEY, JSON.stringify({ look: 'bold', albumSongbook: true }));
    looks.save({ look: 'left' });   /* a later change of look must not lose the old tick */
    assert.deepEqual(looks.readAlbum(), standard);
    looks.saveAlbum({ mode: 'off' });
    store.set(looks.STORAGE_KEY, JSON.stringify({ albumSongbook: true }));
    assert.deepEqual(looks.readAlbum(), { mode: 'off' }, 'the new key wins');
    store.set(looks.ALBUM_KEY, 'not json');
    assert.equal(looks.readAlbum(), null);
    looks.saveAlbum(standard);
    assert.deepEqual(PP._internal.withSavedOptions({}).album, standard, 'a download uses it');
});

await test('the panel builds two labelled choices and the Album tick, result, source and Change', async () => {
    const make = (tag) => ({
        tagName: tag.toUpperCase(), children: [], dataset: {}, listeners: {}, attributes: {},
        addEventListener(t, f) { this.listeners[t] = f; },
        setAttribute(k, v) { this.attributes[k] = v; },
        append(...c) { this.children.push(...c); },
        appendChild(c) { this.children.push(c); },
    });
    const menu = Object.assign(make('ul'), {
        ownerDocument: { createElement: make },
        querySelector: () => null,
        insertBefore(c) { this.children.push(c); },
    });
    globalThis.window = { iHymnsPP7Looks: looks, iHymnsPP7Album: globalThis.iHymnsPP7Album };
    const { mountPp7Options } = await import(pathToFileURL(path.join(PUB, 'js/modules/pp7-options.js')).href);
    store.clear();
    const panel = mountPp7Options(menu);
    assert.equal(panel.tagName, 'LI');
    const selects = panel.children.slice(0, 2).map((label) => label.children[1]);
    const tick = panel.children[2].children[0];
    const [preview, source, , change] = panel.children.slice(3, 7);
    assert.equal(tick.type, 'checkbox');
    assert.equal(tick.checked, false, 'Album is off until ticked');
    assert.ok(preview.hidden && source.hidden);
    assert.equal(change.textContent, 'Change');
    tick.checked = true;
    tick.listeners.change();
    assert.equal(looks.readAlbum().mode, 'own');
    assert.equal(preview.textContent, 'Example: Mission Praise (MP) #1008');
    assert.equal(source.textContent, 'Your usual choice');

    /* "Just this time" shows as such, and every panel hears of it. */
    looks.setAlbumOnce({ mode: 'own', parts: globalThis.iHymnsPP7Album.STYLES.find((s) => s.key === 'comma-no').parts });
    assert.equal(preview.textContent, 'Example: Mission Praise, no. 1008');
    assert.equal(source.textContent, 'Just this time');
    looks.clearAlbumOnce();
    assert.equal(source.textContent, 'Your usual choice');

    tick.checked = false;
    tick.listeners.change();
    assert.deepEqual(looks.readAlbum(), { mode: 'off' });

    /* The one song on screen is previewed instead of the example, with its
       full details fetched only when a chosen tag needs them. */
    looks.saveAlbum({ mode: 'own', parts: [{ k: 'song.title' }] });
    let fetched = 0;
    const onSong = mountPp7Options(Object.assign(make('ul'), {
        ownerDocument: { createElement: make }, querySelector: () => null, insertBefore() {},
    }), {
        song: () => ({ songbookName: 'Zed Book', songbook: 'ZB', number: 3 }),
        fullSong: async () => { fetched++; return { title: 'Full title' }; },
    });
    await new Promise((r) => setTimeout(r, 0));
    assert.equal(onSong.children[3].textContent, 'This song: Full title');
    assert.equal(fetched, 1);
    assert.deepEqual(selects.map((s) => s.dataset.pp7Option), ['preSlideOrder', 'look']);
    assert.equal(selects[1].children.length, looks.LOOKS.length);
    selects[1].value = 'left';
    selects[1].listeners.change();
    assert.equal(looks.read().look, 'left');

    /* Beside a list of formats, the choices show only while ProPresenter 7 is the one picked. */
    let built = null;
    const box = Object.assign(make('div'), {
        ownerDocument: { createElement: make },
        querySelector: () => built,
        insertBefore(c) { built = c; },
    });
    const list = Object.assign(make('select'), { value: 'openSong' });
    const only = { showFor: { select: list, value: 'proPresenter7' } };
    const p = mountPp7Options(box, only);
    assert.equal(p.hidden, true);
    list.value = 'proPresenter7'; list.listeners.change();
    assert.equal(p.hidden, false);
    list.value = 'openSong'; list.listeners.change();
    assert.equal(p.hidden, true);
    list.value = 'proPresenter7';
    assert.equal(mountPp7Options(box, only).hidden, false, 'opening the box again follows the list');

    /* #2570 — a list of formats: the choices show for each of them and no other. */
    built = null;
    const two = Object.assign(make('select'), { value: 'openSong' });
    const both = mountPp7Options(box, { showFor: { select: two, value: ['pp7Songs', 'pp7Playlist'] } });
    assert.equal(both.hidden, true);
    for (const [value, hidden] of [['pp7Songs', false], ['pp7Playlist', false], ['proPresenter7', true]]) {
        two.value = value; two.listeners.change();
        assert.equal(both.hidden, hidden, value);
    }
    assert.ok(fs.readFileSync(path.join(PUB, 'manage/editor/editor2.php'), 'utf8').includes("value: 'proPresenter7'"),
        'the whole-book box asks for it');
});

await test('"just this time" wins for one download, is kept until a file is made, then forgotten', async () => {
    const standard = globalThis.iHymnsPP7Album.STYLES[0].parts;
    const once = { mode: 'own', parts: [{ k: 'song.number' }] };
    looks.saveAlbum({ mode: 'own', parts: standard });
    looks.setAlbumOnce(once);
    const song = { songbookName: 'Mission Praise', songbook: 'MP', number: 7 };
    assert.equal(PP._internal.albumText(song, PP._internal.withSavedOptions({})), '7');
    assert.deepEqual(looks.peekAlbumOnce(), once, 'reading it for a file does not use it up');
    looks.clearAlbumOnce({ mode: 'off' });
    assert.ok(looks.peekAlbumOnce(), 'a later choice is not dropped by an earlier download');
    looks.clearAlbumOnce();
    assert.equal(looks.peekAlbumOnce(), null);
    looks.setAlbumOnce(once);
    looks.saveAlbum({ mode: 'own', parts: standard });
    assert.equal(looks.peekAlbumOnce(), null, 'a newer usual choice wins');
    const src = fs.readFileSync(path.join(PUB, 'manage/editor/propresenter-export.js'), 'utf8');
    const at = src.indexOf('function triggerDownload(');
    const body = src.slice(at, src.indexOf('\n    }\n', at));
    assert.ok(body.indexOf('a.click()') < body.indexOf('clearAlbumOnce()'), 'only after the file is made');
});

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
