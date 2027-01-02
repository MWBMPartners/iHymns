#!/usr/bin/env node
/* ==========================================================================
 * iHymns — a hand-typed link with extra zeros finds the saved offline copy (#2601)
 * Copyright © 2026–2027 MWBM Partners Ltd. All rights reserved.
 *
 * Saved songs are kept under their own ID (MP-0001). Typing /song/MP-00001
 * while offline asked for a key nothing was saved under. The service worker may
 * now try the four-digit form, but ONLY for an ID that cannot be a real one:
 * six digits with leading zeros is how a song without a number is written
 * (MISC-000005), and MISC-0005 is a different song.
 *
 * The function is read out of service-worker.js.php, so this cannot drift.
 * ========================================================================== */
import fs from 'node:fs';

const src = fs.readFileSync(process.argv[2] || new URL('../appWeb/public_html/service-worker.js.php', import.meta.url), 'utf8');
const m = src.match(/^function swTypedSongKey\(rawUrl\) \{\n([\s\S]*?)\n\}\n/m);
let failed = 0;
const check = (ok, label) => { if (!ok) { console.error(`FAIL: ${label}`); failed++; } };
check(!!m, 'swTypedSongKey() is in service-worker.js.php');
if (m) {
    const typed = new Function('self', 'rawUrl', m[1]).bind(null, { location: { origin: 'https://example.test' } });
    for (const [id, want] of [
        ['MP-00001', '/api?page=song&id=MP-0001'],
        ['MP-00000012', '/api?page=song&id=MP-0012'],
        ['MISC-000005', null],      // a real unnumbered song's ID
        ['MP-0001', null],          // already the saved form
        ['MP-10000', null],         // a real five-digit number
        ['ILS0000012345', null],
    ]) {
        const got = typed(`https://example.test/api?page=song&id=${id}`);
        check(got === want, `${id} gave ${got}, wanted ${want}`);
    }
}
check(/caches\.match\(event\.request\)\.then\([\s\S]{0,300}swTypedSongKey\(event\.request\.url\)/.test(src),
    'the offline fallback tries it after the exact address misses');
if (failed) process.exit(1);
console.log('OK: extra zeros in a typed link still find the saved song.');
