/**
 * iHymns — no real folder paths in the committed ProPresenter fixtures (#2296)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: this repository is public, so a fixture must not carry a real account or
 * organisation folder name. Every file under tests/fixtures/ is read (ZIP
 * entries unpacked too), and any folder under Users/ or CloudStorage/ must be
 * a generic or already-neutralised name (tools/pp7-scrub-paths.js).
 * A failure names the file only, never the folder.
 *
 * USAGE: node tests/test-pp7-fixture-paths.js   (also run by npm test)
 */

import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';
import { fileURLToPath } from 'node:url';
import { neutralName, scrubPathText, scrubPathBuffer } from '../tools/pp7-scrub-paths.js';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const FIXTURES = path.join(ROOT, 'tests', 'fixtures');
let pass = 0, fail = 0;
const check = (label, ok) => { if (ok) { pass++; } else { fail++; console.log('  FAIL  ' + label); } };

/* The finder itself, on invented names, so a broken finder cannot pass the fixtures. */
const found = (s) => { const out = []; scrubPathText(s, (a) => out.push(a)); return out; };
check('finds a plain account name', found('/Users/pat.smith/Documents/a.png').join() === 'pat.smith');
check('finds it percent-encoded and in JSON', found('file:%2F%2F%2FUsers%2Fpat%2Fa.png').join() === 'pat' && found('"\\/Users\\/pat\\/a.png"').join() === 'pat');
check('finds a Windows account name', found('C:\\Users\\pat\\a.png').join() === 'pat');
check('finds cloud folders but not the file name', found('Library/CloudStorage/OneDrive-Some%20Church/Team%20Files/Music/Song.mp4').join('|') === 'OneDrive-Some%20Church|Team%20Files');
check('leaves generic and invented names alone', found('/Users/Shared/ProPresenter/a.pro').length === 0 && found('/Users/curator/Downloads/x/y.png').join() === 'x');
check('neutralising twice changes nothing', neutralName(neutralName('Pat O’Brien')) === neutralName('Pat O’Brien'));
check('plain and encoded spellings agree', decodeURIComponent(neutralName('Some%20Church')) === neutralName('Some Church'));

/* Every committed fixture. */
const files = fs.readdirSync(FIXTURES, { recursive: true }).map((f) => path.join(FIXTURES, String(f))).filter((f) => fs.statSync(f).isFile());
check('the fixtures were found', files.length > 30);
for (const file of files) {
  const rel = path.relative(ROOT, file);
  const buf = fs.readFileSync(file);
  const blobs = [buf];
  for (let i = buf.indexOf('PK\x03\x04', 0, 'latin1'); i >= 0; i = buf.indexOf('PK\x03\x04', i + 4, 'latin1')) {
    if (buf.readUInt16LE(i + 8) !== 8) { continue; }
    blobs.push(zlib.inflateRawSync(buf.subarray(i + 30 + buf.readUInt16LE(i + 26) + buf.readUInt16LE(i + 28)), { finishFlush: zlib.constants.Z_SYNC_FLUSH }));
  }
  let bad = 0;
  for (const b of blobs) { scrubPathText(b.toString('latin1'), () => { bad++; }); }
  check(rel + ': ' + bad + ' folder name(s) not neutral (run tools/pp7-scrub-paths.js)', bad === 0);
  if (bad === 0) { check(rel + ': scrubbing is a no-op', scrubPathBuffer(buf).equals(buf)); }
}

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
