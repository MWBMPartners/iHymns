#!/usr/bin/env node
/* ==========================================================================
 * iHymns — the web address of a song keeps its full ID
 * Copyright © 2026–2027 MWBM Partners Ltd. All rights reserved.
 *
 * A song saved without a number gets a six-digit ID (MISC-000005). The router
 * used to strip the zeros and re-pad to four, asking for MISC-0005, which does
 * not exist, so the song could not be opened. The router may only PAD a short,
 * hand-typed number; an ID with four or more digits is left as it is (the
 * server already forgives extra zeros after trying the exact ID).
 *
 * The function is read out of router.js itself, so this cannot drift from it.
 * ========================================================================== */
import fs from 'node:fs';

const file = process.argv[2] || new URL('../appWeb/public_html/js/modules/router.js', import.meta.url);
const src = fs.readFileSync(file, 'utf8');
const m = src.match(/^ {4}normalizeSongId\(id\) \{\n([\s\S]*?)\n {4}\}\n/m);
if (!m) { console.error('FAIL: normalizeSongId() not found in router.js'); process.exit(1); }
const normalise = new Function('id', m[1]);

let failed = 0;
for (const [input, want] of [
    ['MISC-000005', 'MISC-000005'],   // unnumbered song: six digits stay
    ['misc-000005', 'MISC-000005'],
    ['MP-1008', 'MP-1008'],
    ['MP-0008', 'MP-0008'],
    ['MP-8', 'MP-0008'],              // short typed forms are still padded
    ['mp-008', 'MP-0008'],
    ['MP-00008', 'MP-00008'],         // left for the server's fallback
    ['ILS0000012345', 'ILS0000012345'],
    ['', ''],
]) {
    const got = normalise(input);
    if (got !== want) { console.error(`FAIL: ${JSON.stringify(input)} gave ${got}, wanted ${want}`); failed++; }
}
if (failed) process.exit(1);
console.log('OK: song IDs keep their full number in web addresses.');
