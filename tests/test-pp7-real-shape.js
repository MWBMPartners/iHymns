/**
 * iHymns — ProPresenter export: "does ours look like a real file?" guard (#2296)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: this test reads the genuine ProPresenter files we keep in
 * tests/fixtures/propresenter/, works out what EVERY real text box, slide,
 * cue, group and document carries, and requires our export to carry it too.
 * It also checks that no box effect is switched on, so slides keep the plain
 * white centred text that already works in ProPresenter.
 *
 * Why this is the right oracle (.claude/CLAUDE.md rules #47 and #34): the
 * expected values come from files the real program wrote (MIT samples and
 * sanitised copies of the owner's own exports), never from our exporter.
 *
 * "Carries" means present on the wire: protobuf does not store a number that
 * is 0, so both sides are decoded with the same independent reflection
 * decoder and compared field by field.
 *
 * Files left out: the three bussnet "generated" samples (doxology,
 * amazing-grace, stille-nacht) were written by another program, not by
 * ProPresenter; synthetic-* files were built by our own tools.
 *
 * USAGE: node tests/test-pp7-real-shape.js   (also run by npm test)
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import zlib from 'node:zlib';
import { fileURLToPath } from 'node:url';
import protobuf from 'protobufjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const ED = path.join(ROOT, 'appWeb', 'public_html', 'manage', 'editor');
const FIX = path.join(ROOT, 'tests', 'fixtures', 'propresenter');

const bundle = JSON.parse(fs.readFileSync(path.join(ED, 'protos', 'proto-bundle.json'), 'utf8'));
const Presentation = protobuf.Root.fromJSON(bundle).lookupType('rv.data.Presentation');

/* Other programs' output, or our own tools' output — not ProPresenter's. */
const NOT_GENUINE = new Set(['bussnet-doxology.pro', 'bussnet-amazing-grace.pro', 'bussnet-stille-nacht.pro']);

/* Fields every real file has that we deliberately do not write, each with why. */
const EXCEPTIONS = {
    'text.chord_pro': 'the chord display colour; rule #47: v1 export writes no chord_pro (matches the only real-validated chord writer)',
};

let pass = 0, fail = 0;
function test(name, fn) {
    try { fn(); console.log(`  ✓ ${name}`); pass++; }
    catch (err) { console.error(`  ✗ ${name}\n      ${err && err.message}`); fail++; }
}

/* ---- read the real files ------------------------------------------------ */

/* Minimal ZIP reader (local headers, stored or deflated) for .probundle. */
function zipEntries(buf) {
    const out = [];
    let i = 0;
    while (i + 30 <= buf.length && buf.readUInt32LE(i) === 0x04034b50) {
        const method = buf.readUInt16LE(i + 8);
        const size = buf.readUInt32LE(i + 18);
        const nameLen = buf.readUInt16LE(i + 26);
        const extraLen = buf.readUInt16LE(i + 28);
        const name = buf.subarray(i + 30, i + 30 + nameLen).toString('utf8');
        const start = i + 30 + nameLen + extraLen;
        let data = buf.subarray(start, start + size);
        if (method === 8) data = zlib.inflateRawSync(data);
        out.push({ name, data });
        i = start + size;
    }
    return out;
}

function realDocuments() {
    const docs = [];
    for (const f of fs.readdirSync(FIX).sort()) {
        if (f.startsWith('synthetic-') || NOT_GENUINE.has(f)) continue;
        if (f.endsWith('.pro')) docs.push({ name: f, bytes: fs.readFileSync(path.join(FIX, f)) });
        if (f.endsWith('.probundle')) {
            for (const e of zipEntries(fs.readFileSync(path.join(FIX, f)))) {
                if (e.name.endsWith('.pro')) docs.push({ name: f + ':' + e.name, bytes: e.data });
            }
        }
    }
    return docs;
}

/* ---- our export --------------------------------------------------------- */

const SONG = {
    id: 'TS-0001', number: 1, title: 'Invented Sample', songbook: 'TS',
    writers: ['Test Writer'], composers: [], copyright: 'Public Domain',
    components: [
        { type: 'verse', number: 1, lines: ['First line', 'Second line'] },
        { type: 'chorus', lines: ['Chorus line, café'] },
        { type: 'bridge', number: 0, lines: ['Bridge line'] },
    ],
};

function loadExporter() {
    const sb = {
        window: {}, protobuf, crypto: globalThis.crypto, TextEncoder, TextDecoder,
        Uint8Array, Uint32Array, Math, Object, Error, Array, String, Number, Boolean,
        JSON, isNaN, parseInt, Date, Promise, Buffer,
    };
    vm.createContext(sb);
    const file = path.join(ED, 'propresenter-export.js');
    vm.runInContext(fs.readFileSync(file, 'utf8'), sb, { filename: file });
    return sb.window.iHymnsProPresenter;
}

function ourDocument() {
    const ex = loadExporter();
    const payload = ex._internal.buildPresentationPayload(SONG, { preSlideOrder: 'title-blank' });
    const staticSb = { self: null, protobuf, Uint8Array, Math, Object, String, Number, Error, Array, Boolean };
    staticSb.self = staticSb;
    vm.createContext(staticSb);
    const staticFile = path.join(ED, 'protos', 'pp7-proto-static.js');
    vm.runInContext(fs.readFileSync(staticFile, 'utf8'), staticSb, { filename: staticFile });
    const bytes = staticSb.iHymnsPP7Proto.rv.data.Presentation.encode(payload).finish();
    return Buffer.from(bytes);
}

/* ---- walk a decoded document into "kinds" of object --------------------- */

function decode(bytes) {
    return Presentation.toObject(Presentation.decode(bytes), { longs: Number, defaults: false });
}

/* Every object of each kind in one document. Slide-level kinds come only from
   slides that carry a text box (media and macro cues are a different thing). */
function objectsByKind(doc) {
    const out = {};
    const add = (kind, o) => { if (o) (out[kind] = out[kind] || []).push(o); };
    add('document', doc);
    add('application_info', doc.application_info);
    add('application_version', doc.application_info && doc.application_info.application_version);
    add('platform_version', doc.application_info && doc.application_info.platform_version);
    for (const arr of doc.arrangements || []) add('arrangement', arr);
    for (const g of doc.cue_groups || []) { add('cue_group', g); add('group', g.group); }
    for (const cue of doc.cues || []) {
        add('cue', cue);
        for (const action of cue.actions || []) {
            const pres = action.slide && action.slide.presentation;
            if (!pres) continue;
            add('action', action);
            add('slide_presentation', pres);
            add('base_slide', pres.base_slide);
            for (const wrap of (pres.base_slide && pres.base_slide.elements) || []) {
                const el = wrap.element;
                if (!el || !el.text) continue;
                add('element_wrapper', wrap);
                add('element', el);
                add('path', el.path);
                add('text', el.text);
                add('attributes', el.text.attributes);
                add('font', el.text.attributes && el.text.attributes.font);
            }
        }
    }
    return out;
}

/* ---- tests -------------------------------------------------------------- */

console.log('ProPresenter export compared with genuine ProPresenter files (#2296):');

const real = realDocuments().map((d) => ({ name: d.name, doc: decode(d.bytes) }));
const ours = decode(ourDocument());
const oursByKind = objectsByKind(ours);

const realByKind = {};
let filesWithText = 0;
for (const r of real) {
    const kinds = objectsByKind(r.doc);
    if (kinds.element) filesWithText++;
    for (const [kind, list] of Object.entries(kinds)) (realByKind[kind] = realByKind[kind] || []).push(...list);
}

test('at least 5 genuine files with text boxes were read', () => {
    assert.ok(filesWithText >= 5, `only ${filesWithText} real files with text boxes found in ${FIX}`);
});

/* The required fields: what every real object of that kind has. */
for (const kind of Object.keys(realByKind)) {
    let required = null;
    for (const o of realByKind[kind]) {
        const keys = Object.keys(o);
        required = required === null ? keys : required.filter((k) => keys.includes(k));
    }
    const needed = required.filter((k) => !EXCEPTIONS[`${kind}.${k}`]);
    test(`${kind}: ours carries every field all ${realByKind[kind].length} real ones carry`, () => {
        /* We may emit no arrangement or other kind at all — that is a miss too. */
        assert.ok(oursByKind[kind] && oursByKind[kind].length, `our export has no ${kind} at all`);
        const missing = new Set();
        for (const o of oursByKind[kind]) for (const k of needed) if (!(k in o)) missing.add(k);
        assert.equal(missing.size, 0, `missing from ours: ${[...missing].join(', ')}`);
    });
}

test('every exception names a field the real files really do all carry', () => {
    for (const key of Object.keys(EXCEPTIONS)) {
        const [kind, field] = key.split('.');
        assert.ok(realByKind[kind] && realByKind[kind].every((o) => field in o), `stale exception: ${key}`);
    }
});

/* ---- values ------------------------------------------------------------- */

/* The value most real boxes use, and the share that use it. */
function dominant(kind, pick, { onlySet = false } = {}) {
    const counts = new Map();
    let total = 0;
    for (const o of realByKind[kind]) {
        const v = pick(o);
        if (onlySet && v === undefined) continue;
        const key = v === undefined ? 'undefined' : JSON.stringify(v);
        counts.set(key, (counts.get(key) || 0) + 1);
        total++;
    }
    const [key, n] = [...counts].sort((a, b) => b[1] - a[1])[0];
    return { value: key === 'undefined' ? undefined : JSON.parse(key), share: n / total };
}

const VALUE_CHECKS = [
    ['opacity', 'element', (e) => e.opacity, {}],
    ['text box outline (path)', 'element', (e) => e.path, {}],
    ['text scale behaviour', 'text', (t) => t.scale_behavior, { onlySet: true }],
    ['text vertical alignment', 'text', (t) => t.vertical_alignment, { onlySet: true }],
    ['text margins', 'text', (t) => t.margins, {}],
    ['superscript flag', 'text', (t) => t.is_superscript_standardized, {}],
    ['paragraph alignment', 'attributes', (a) => a.paragraph_style && a.paragraph_style.alignment, {}],
    ['line height', 'attributes', (a) => a.paragraph_style && a.paragraph_style.line_height_multiple, { onlySet: true }],
];
for (const [label, kind, pick, opts] of VALUE_CHECKS) {
    test(`${label}: ours matches what the real files agree on`, () => {
        const d = dominant(kind, pick, opts);
        assert.ok(d.share >= 0.95, `the real files do not agree (${Math.round(d.share * 100)}%)`);
        for (const o of oursByKind[kind] || []) {
            assert.equal(JSON.stringify(pick(o)), JSON.stringify(d.value), `real: ${JSON.stringify(d.value)}`);
        }
    });
}

test('no box, border, shadow, soft edge, scroller or background is switched on', () => {
    for (const wrap of oursByKind.element_wrapper) {
        const el = wrap.element;
        const on = ['fill', 'stroke', 'shadow', 'feather'].filter((k) => el[k] && el[k].enable);
        if (el.text.shadow && el.text.shadow.enable) on.push('text shadow');
        if (wrap.text_scroller && wrap.text_scroller.should_scroll) on.push('scroller');
        assert.equal(on.join(', '), '', `switched on: ${on.join(', ')}`);
    }
    for (const bs of oursByKind.base_slide) assert.ok(!bs.draws_background_color, 'slide background drawn');
    assert.ok(!(ours.background && ours.background.is_enabled), 'document background on');
});

test('we do not claim a ProPresenter version that no real fixture has', () => {
    assert.ok(ours.application_info, 'no application_info');
    const claimed = JSON.stringify(ours.application_info);
    assert.ok(real.some((r) => JSON.stringify(r.doc.application_info) === claimed),
        `application_info ${claimed} matches none of the real files`);
});

test('no category (no real file uses one)', () => {
    assert.ok(real.every((r) => r.doc.category === undefined), 'a real file now has a category');
    assert.equal(ours.category, undefined);
});

test('UUIDs are upper case, as in the real files', () => {
    const lower = [];
    (function walk(o) {
        if (!o || typeof o !== 'object') return;
        if (typeof o.string === 'string' && /^[0-9a-f-]{36}$/i.test(o.string) && o.string !== o.string.toUpperCase()) lower.push(o.string);
        Object.values(o).forEach(walk);
    })(ours);
    assert.equal(lower.length, 0, `${lower.length} lower-case UUIDs, e.g. ${lower[0]}`);
});

test('a section numbered 0 is not labelled with a 0', () => {
    const names = (ours.cue_groups || []).map((g) => g.group.name);
    assert.ok(names.includes('Bridge'), `group names: ${names.join(', ')}`);
});

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
