/**
 * iHymns — ProPresenter slide notes on export (#2296 step 12)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * A section's operator notes (one per line) must reach the notes of the slide
 * that shows that line, and a slide with no note must carry none. The field is
 * `PresentationSlide.notes.rtf_data` (presentationSlide.proto lines 13 and 19),
 * read back here from the vendored schema. The second half also runs the
 * CSP-safe precompiled encoder, which is what a real browser uses.
 * Not yet checked in ProPresenter itself: no sample file has slide notes.
 *
 * USAGE: node tests/test-pp7-slide-notes.js
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const ED = path.join(ROOT, 'appWeb', 'public_html', 'manage', 'editor');

globalThis.localStorage = { getItem: () => null, setItem: () => {} };
const protobuf = require('protobufjs');
const bundle = JSON.parse(fs.readFileSync(path.join(ED, 'protos/proto-bundle.json'), 'utf8'));
require(path.join(ED, 'pp7-looks.js'));
require(path.join(ED, 'slide-lines.js'));
require(path.join(ED, 'propresenter-export.js'));
const PP = globalThis.iHymnsProPresenter;
await PP.init({ protobuf, bundle });
const Presentation = protobuf.Root.fromJSON(bundle).lookupType('rv.data.Presentation');

const song = {
    title: 'Invented',
    components: [
        { type: 'verse', number: 1, lines: ['alpha', 'beta', 'gamma'], notes: ['Softly', null, 'Build here'] },
        { type: 'chorus', lines: ['delta'] },
    ],
};

const notesOf = async () => {
    const p = Presentation.decode(await PP.buildPresentation(song, { linesPerSlide: 1 }));
    return p.cues.flatMap((c) => c.actions).filter((a) => a.slide).map((a) => {
        const n = a.slide.presentation.notes;
        return n && n.rtf_data && n.rtf_data.length ? Buffer.from(n.rtf_data).toString() : null;
    });
};

const check = async (label) => {
    const got = await notesOf();
    assert.equal(got.length, 4, 'four slides');
    assert.ok(got[0] && got[0].startsWith('{\\rtf1') && got[0].includes('Softly'), 'first slide note');
    assert.equal(got[1], null, 'a slide with no note has none');
    assert.ok(got[2] && got[2].includes('Build here') && !got[2].includes('Softly'), 'third slide note');
    assert.equal(got[3], null, 'a section without notes has none');
    console.log(`  ✓ ${label}`);
};

await check('slide notes follow their line (reflection encoder)');
globalThis.self = globalThis;
globalThis.protobuf = protobuf;
require(path.join(ED, 'protos/pp7-proto-static.js'));
assert.ok(globalThis.iHymnsPP7Proto, 'the precompiled schema loaded');
await PP.init({ protobuf });
await check('slide notes follow their line (precompiled encoder)');
console.log('All slide-notes checks passed.');
