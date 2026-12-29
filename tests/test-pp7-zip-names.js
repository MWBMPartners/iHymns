/**
 * iHymns — accented file names in downloaded ZIPs (#2296 step 9, E13)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: a plain .zip says its file names are UTF-8, so "café" stays "café"
 * when unzipped. ProPresenter bundles and playlists do not say it, because
 * real ones do not. The flag is bit 11 of the general purpose field
 * (PKWARE APPNOTE 4.4.4).
 *
 * USAGE: node tests/test-pp7-zip-names.js
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const PUB = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
require(path.join(PUB, 'manage/editor/propresenter-export.js'));
const { buildZip } = globalThis.iHymnsProPresenter._internal;

/* The flag in every local header and every central directory entry. */
function flags(zip) {
    const b = Buffer.from(zip);
    const out = [];
    for (let i = 0; i + 4 <= b.length; i++) {
        const sig = b.readUInt32LE(i);
        if (sig === 0x04034b50) out.push(b.readUInt16LE(i + 6) & 0x0800);
        if (sig === 0x02014b50) out.push(b.readUInt16LE(i + 8) & 0x0800);
    }
    return out;
}
const files = [{ name: 'café.pro', bytes: new Uint8Array([1]) }];

assert.deepEqual(flags(buildZip(files, { utf8Names: true })), [0x0800, 0x0800]);
assert.deepEqual(flags(buildZip(files)), [0, 0]);

/* Which download sets it: the plain .zip ones only. */
const src = fs.readFileSync(path.join(PUB, 'manage/editor/propresenter-export.js'), 'utf8');
const bodyOf = (name) => {
    const at = src.indexOf('async function ' + name + '(');
    assert.ok(at !== -1, name);
    return src.slice(at, src.indexOf('\n    }\n', at));
};
assert.ok(bodyOf('exportAllAsZip').includes('utf8Names: true'));
for (const name of ['exportSongAsBundle', 'exportAllAsBundle', 'exportSetlistAsProplaylist']) {
    assert.ok(!bodyOf(name).includes('utf8Names'), name + ' leaves the flag off');
}
assert.ok(fs.readFileSync(path.join(PUB, 'manage/editor/format-export.js'), 'utf8')
    .includes('buildZip(files, { utf8Names: true })'));
console.log('ZIP name flag: all checks passed');
