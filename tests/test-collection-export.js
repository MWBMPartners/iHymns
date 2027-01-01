/**
 * tests/test-collection-export.js — the Export pop-up on the Collections page (#2570)
 *
 * ELI5: every format in the list really makes a file, for the right Collection,
 * without the songs you may not export, and closing the pop-up saves nothing.
 *
 * Runs js/modules/collection-export.js with the real export check and the real
 * songbook builder; only the network, the file writers and the pop-up's DOM are
 * stand-ins. The list of formats is read from the PHP the page is built from.
 *
 * Usage: node tests/test-collection-export.js
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const PUB = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
const php = fs.readFileSync(path.join(PUB, 'includes/export_formats.php'), 'utf8');
const listed = [...php.match(/const IHYMNS_EXPORT_FORMATS = \[([\s\S]*?)\];/)[1].matchAll(/'(\w+)'\s*=>/g)].map((m) => m[1]);
const FORMATS = [...listed, 'proPresenter7Playlist', 'easyWorship'];

/* What the exporters were asked to do. */
let made, asked, world;
const reset = (over = {}) => {
    made = [];
    asked = [];
    world = Object.assign({
        lists: { 5: ['A-1', 'A-2', 'A-3'], 6: ['B-1'] },
        leftOut: [],
        status: {},          /* url part → HTTP status to answer with */
        hold: null,          /* url part whose answer waits */
        ewCount: null,
        carryOn: true,
    }, over);
};
let release = null;

globalThis.window = {
    location: { origin: 'https://example.test' },
    iHymnsFormatExport: Object.fromEntries(listed.filter((k) => k !== 'proPresenter7').map((k) => [k, {
        exportSongbook: (songs, options) => made.push({ key: k, songs: songs.map((s) => s.id), options }),
    }])),
    iHymnsProPresenter: {
        howToOpen: 'HOW-TO-OPEN',
        init: async () => {},
        exportAllAsBundle: async (songs, options) => { made.push({ key: 'proPresenter7', songs: songs.map((s) => s.id), options }); return {}; },
        exportSetlistAsProplaylist: async (setlist, songs, options) => {
            made.push({ key: 'proPresenter7Playlist', setlist, songs: songs.map((s) => s.id), options });
            return { skipped: [] };
        },
    },
};
/* A script tag "already there" means loadPP7() loads nothing. */
globalThis.document = { querySelector: () => ({}), querySelectorAll: () => [] };

globalThis.fetch = async (url, init = {}) => {
    url = String(url);
    asked.push(url);
    if (world.hold && url.includes(world.hold)) { await new Promise((r) => { release = r; }); }
    const status = Object.entries(world.status).find(([part]) => url.includes(part))?.[1] || 200;
    const answer = (body, headers = {}) => ({
        ok: status < 300, status,
        headers: { get: (name) => headers[name] ?? null },
        json: async () => body,
        blob: async () => 'the-database',
    });
    if (url.includes('admin_catalogue_songs')) {
        const id = new URL(url, 'https://example.test').searchParams.get('id');
        return answer({ ok: true, songs: (world.lists[id] || []).map((s) => ({ id: s, title: 'Title ' + s })) });
    }
    if (url.includes('easyworship_export')) {
        const id = new URL(url, 'https://example.test').searchParams.get('catalogue_id');
        return answer(null, {
            'Content-Disposition': 'attachment; filename="Name Songs.db"',
            'X-Song-Count': String(world.ewCount ?? world.lists[id].length - world.leftOut.length),
        });
    }
    const ids = JSON.parse(init.body).ids;
    return answer({
        ok: true, checked: true,
        songs: ids.filter((s) => !world.leftOut.includes(s)).map((s) => ({ id: s, title: 'Title ' + s })),
        leftOut: { count: 0, songs: ids.filter((s) => world.leftOut.includes(s)).map((s) => ({ id: s, reason: 'not_licensed' })) },
    });
};

const { initCollectionExport } = await import(pathToFileURL(path.join(PUB, 'js/modules/collection-export.js')).href);

/* The pop-up: the parts the module looks up, and Bootstrap's events. */
function popUp() {
    const handlers = {};
    const node = () => {
        const on = {};
        const attrs = {};
        const me = {
            textContent: '', value: '', disabled: false, hidden: false,
            addEventListener: (type, fn) => { on[type] = fn; },
            fire: (type) => on[type]?.(),
            setAttribute: (k, v) => { attrs[k] = String(v); },
            getAttribute: (k) => attrs[k] ?? null,
            removeAttribute: (k) => { delete attrs[k]; },
            classList: { toggle: () => {} },
            focus: () => { focused = me; },
        };
        return me;
    };
    const parts = Object.fromEntries(['title', 'format', 'options', 'progress', 'error', 'go', 'cancel', 'close'].map((n) => [n, node()]));
    const fire = (type, extra = {}) => {
        const event = Object.assign({ prevented: false, preventDefault() { this.prevented = true; } }, extra);
        handlers[type]?.(event);
        return event;
    };
    const modal = {
        dataset: {},
        querySelector: (sel) => parts[sel.match(/data-export-part="(\w+)"/)[1]],
        addEventListener: (type, fn) => { handlers[type] = fn; },
    };
    /* Closing, as Bootstrap does it: it may be refused. */
    const close = () => { if (fire('hide.bs.modal').prevented) { return false; } fire('hidden.bs.modal'); return true; };
    parts.cancel.click = close;
    let from = null;
    const open = (id, title) => {
        from = { dataset: { collectionId: id, collectionTitle: title }, focus: () => { focused = from; } };
        return fire('show.bs.modal', { relatedTarget: from });
    };
    const reshow = () => fire('show.bs.modal', {});
    return { modal, parts, open, close, reshow, opener: () => from };
}

let focused = null;
const off = (button) => button.getAttribute('aria-disabled') === 'true';

const toasts = [];
const shown = [];
const saved = [];
function screen(over) {
    toasts.length = 0; shown.length = 0; saved.length = 0;
    const p = popUp();
    initCollectionExport(p.modal, {
        mountSlideLines: () => {},
        mountPp7Options: () => {},
        slideLinesFor: async () => ({ lines: 2, leftover: 'together', note: 'NOTE' }),
        slideLinesNote: () => 'NOTE',
        showLeftOut: async (leftOut, o) => { shown.push({ leftOut, o }); return world.carryOn && o.kept > 0; },
        saveFile: (blob, name) => saved.push({ blob, name }),
        toast: (message, type) => toasts.push({ message, type }),
        ...over,
    });
    return p;
}
const press = async (p, format) => { p.parts.format.value = format; await p.parts.go.fire('click'); };
const settle = () => new Promise((r) => setImmediate(r));

let passed = 0, failed = 0;
async function test(name, fn) {
    try { await fn(); passed++; console.log('  PASS  ' + name); }
    catch (e) { failed++; console.log('  FAIL  ' + name + '\n        ' + e.message); }
}

await test('every format offered makes a file, with the lines per slide and the leftover', async () => {
    for (const format of FORMATS) {
        reset();
        const p = screen();
        p.open('5', 'Christmas');
        await press(p, format);
        assert.equal(p.parts.error.textContent, '', format);
        if (format === 'easyWorship') {
            assert.equal(saved.length, 1, format);
            assert.equal(saved[0].name, 'Name Songs.db');
            assert.ok(asked.some((u) => u.includes('catalogue_id=5&maxLinesPerSlide=2&slideLeftover=together')), asked.join(' '));
        } else {
            assert.equal(made.length, 1, format);
            assert.equal(made[0].key, format);
            assert.deepEqual(made[0].songs, ['A-1', 'A-2', 'A-3'], format);
            const o = made[0].options;
            const lines = format.startsWith('proPresenter7') ? o.linesPerSlide : o.maxLinesPerSlide;
            assert.equal(lines, 2, format + ' lines');
            assert.equal(o.slideLeftover, 'together', format + ' leftover');
            if (format !== 'proPresenter7Playlist') { assert.equal(o.songbookName, 'Christmas', format + ' file name'); }
        }
        assert.equal(toasts.length, 1, format);
        assert.match(toasts[0].message, /“Christmas” \(3 songs\)\. NOTE/, format);
        assert.equal(/HOW-TO-OPEN/.test(toasts[0].message), format.startsWith('proPresenter7'), format);
    }
});

await test('two Collections opened in turn each export their own songs', async () => {
    reset();
    const p = screen();
    p.open('5', 'Christmas');
    await press(p, 'openSong');
    p.open('6', 'Easter');
    assert.equal(p.parts.title.textContent, 'Export “Easter”');
    await press(p, 'proPresenter7Playlist');
    assert.deepEqual(made.map((m) => m.songs), [['A-1', 'A-2', 'A-3'], ['B-1']]);
    assert.equal(made[1].setlist.name, 'Easter');
    assert.deepEqual(made[1].setlist.songs, [{ id: 'B-1' }]);
});

await test('a song left out is shown by name first and is not in the file or the playlist', async () => {
    for (const format of ['openSong', 'proPresenter7', 'proPresenter7Playlist', 'easyWorship']) {
        reset({ leftOut: ['A-2'] });
        const p = screen();
        p.open('5', 'Christmas');
        await press(p, format);
        assert.equal(shown.length, 1, format + ': shown once');
        assert.equal(shown[0].o.titles['A-2'], 'Title A-2');
        assert.deepEqual([shown[0].o.total, shown[0].o.kept], [3, 2]);
        if (format === 'easyWorship') { assert.equal(saved.length, 1); }
        else { assert.deepEqual(made[0].songs, ['A-1', 'A-3'], format); }
        if (format === 'proPresenter7Playlist') { assert.deepEqual(made[0].setlist.songs, [{ id: 'A-1' }, { id: 'A-3' }]); }
        assert.match(toasts[0].message, /\(2 songs\)/, format);
    }
});

await test('every song left out, or the person stopping, makes no file', async () => {
    for (const format of FORMATS) {
        reset({ leftOut: ['A-1', 'A-2', 'A-3'] });
        const p = screen();
        p.open('5', 'Christmas');
        await press(p, format);
        assert.equal(made.length + saved.length + toasts.length, 0, format);
        assert.equal(off(p.parts.go), false, format);
    }
    reset({ leftOut: ['A-2'], carryOn: false });
    const p = screen();
    p.open('5', 'Christmas');
    await press(p, 'openSong');
    assert.equal(made.length + toasts.length, 0);
});

await test('EasyWorship says how many songs could not be added', async () => {
    reset({ ewCount: 2 });
    const p = screen();
    p.open('5', 'Christmas');
    await press(p, 'easyWorship');
    assert.equal(toasts[0].type, 'warning');
    assert.match(toasts[0].message, /\(2 songs\)\. 1 song could not be added/);
});

await test('a failure keeps the pop-up open, worded by the status', async () => {
    const words = { 401: /signed out\. Sign in again/, 403: /don’t have permission/, 429: /wait a moment/, 500: /couldn’t create that file/ };
    for (const [part, format] of [['admin_catalogue_songs', 'openSong'], ['export_songs', 'openSong'], ['easyworship_export', 'easyWorship']]) {
        for (const [status, text] of Object.entries(words)) {
            reset({ status: { [part]: Number(status) } });
            const p = screen();
            p.open('5', 'Christmas');
            await press(p, format);
            assert.match(p.parts.error.textContent, text, part + ' ' + status);
            assert.equal(p.parts.error.hidden, false);
            assert.equal(made.length + saved.length + toasts.length, 0, part + ' ' + status);
            assert.equal(off(p.parts.go), false);
        }
    }
    reset({ lists: { 5: [] } });
    const p = screen();
    p.open('5', 'Christmas');
    await press(p, 'openSong');
    assert.equal(p.parts.error.textContent, 'This Collection has no songs to export.');
});

await test('closing the pop-up part way saves nothing, and the next one starts clean', async () => {
    for (const [hold, format] of [['admin_catalogue_songs', 'openSong'], ['export_songs', 'proPresenter7'],
        ['export_songs', 'proPresenter7Playlist'], ['easyworship_export', 'easyWorship']]) {
        reset({ hold });
        const p = screen();
        p.open('5', 'Christmas');
        const going = press(p, format);
        await settle(); await settle();
        assert.equal(off(p.parts.go), true, hold + ': Export is off while working');
        const first = release;
        assert.ok(first, hold + ': the answer is being waited for');
        assert.equal(p.close(), true, hold);
        p.open('6', 'Easter');
        first();
        await going;
        assert.equal(made.length + saved.length + toasts.length, 0, hold + ' ' + format);
        assert.equal(p.parts.progress.textContent + p.parts.error.textContent, '', hold);
        assert.equal(off(p.parts.go), false, hold);
        release = null;
    }
});

await test('a pop-up closed during the check asks nothing afterwards', async () => {
    reset({ hold: 'export_songs', leftOut: ['A-2'] });
    const p = screen();
    p.open('5', 'Christmas');
    const going = press(p, 'openSong');
    await settle(); await settle();
    const first = release;
    p.close();
    first();
    await going;
    release = null;
    assert.equal(shown.length, 0, 'no “left out” pop-up for a screen that has been closed');
});

await test('it cannot be closed while a file is being built', async () => {
    for (const format of ['proPresenter7', 'proPresenter7Playlist']) {
        reset();
        let finish;
        const wait = () => new Promise((r) => { finish = r; });
        const pp = window.iHymnsProPresenter;
        const real = { bundle: pp.exportAllAsBundle, list: pp.exportSetlistAsProplaylist };
        pp.exportAllAsBundle = async () => { await wait(); return {}; };
        pp.exportSetlistAsProplaylist = async () => { await wait(); return {}; };
        const p = screen();
        p.open('5', 'Christmas');
        const going = press(p, format);
        for (let i = 0; i < 20 && !finish; i++) { await settle(); }
        assert.equal(p.close(), false, format);
        assert.equal(off(p.parts.cancel), true, format);
        finish();
        await going;
        assert.equal(off(p.parts.cancel), false, format);
        assert.equal(toasts.length, 1, format);
        Object.assign(pp, { exportAllAsBundle: real.bundle, exportSetlistAsProplaylist: real.list });
    }
});

await test('put back after the Album box pop-up, it still exports the same Collection (#2570)', async () => {
    reset();
    const p = screen();
    p.open('6', 'Easter');
    /* The Album box hides this pop-up, then shows it again from script: no button, so no relatedTarget. */
    p.close();
    p.reshow();
    assert.equal(p.parts.title.textContent, 'Export “Easter”');
    await press(p, 'openSong');
    assert.deepEqual(made.map((m) => m.songs), [['B-1']]);
    assert.equal(toasts.length, 1);
});

await test('after that, closing it gives focus back to the row’s Export button', async () => {
    reset();
    const p = screen();
    p.open('5', 'Christmas');
    p.close();
    p.reshow();
    focused = null;
    p.close();
    assert.equal(focused, p.opener());
});

await test('the Export button keeps focus while it works, and gets it back when no file is made', async () => {
    for (const [over, format] of [[{ hold: 'export_songs', leftOut: ['A-1', 'A-2', 'A-3'] }, 'openSong'],
        [{ hold: 'export_songs', status: { export_songs: 500 } }, 'openSong']]) {
        reset(over);
        const p = screen();
        p.open('5', 'Christmas');
        focused = null;
        const going = press(p, format);
        await settle(); await settle();
        /* A button that is `disabled` drops focus to the page behind the pop-up. */
        assert.equal(p.parts.go.disabled, false);
        assert.equal(off(p.parts.go), true);
        assert.equal(focused, p.parts.go);
        assert.equal(p.parts.options.disabled, true, 'lines per slide and the ProPresenter choices are off while it works');
        assert.equal(p.parts.format.disabled, true);
        focused = null;
        release();
        await going;
        assert.equal(focused, p.parts.go);
        assert.equal(p.parts.options.disabled, false);
        release = null;
    }
});

await test('a second press while it works does nothing', async () => {
    reset({ hold: 'admin_catalogue_songs' });
    const p = screen();
    p.open('5', 'Christmas');
    const going = press(p, 'openSong');
    await settle();
    await p.parts.go.fire('click');
    assert.equal(asked.length, 1);
    release();
    await going;
    release = null;
});

await test('the help does not promise a rule the site has not switched on (#2439)', async () => {
    const released = !/const EXPORT_RULE_RELEASED = false;/.test(fs.readFileSync(path.join(PUB, 'includes/export_settings.php'), 'utf8'));
    const help = fs.readFileSync(path.join(PUB, 'manage/help.php'), 'utf8');
    const section = help.slice(help.indexOf('Exporting a Collection to a presentation program'), help.indexOf('id="external-links" class="help-section'));
    assert.ok(section.length > 200, 'the section was not found');
    assert.equal(/not yet switched on/.test(section), !released, released
        ? 'the rule is released: rewrite the help without "not yet switched on"'
        : 'EXPORT_RULE_RELEASED is false: say the limit is not yet switched on');
});

console.log('\ncollection export: ' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
