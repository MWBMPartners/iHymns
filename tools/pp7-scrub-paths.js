/**
 * tools/pp7-scrub-paths.js — neutralise folder paths inside ProPresenter fixtures
 * =============================================================================
 *
 * ELI5: a real ProPresenter file remembers where its pictures and music sat on
 * the computer that made it, including account and organisation folder names.
 * This rewrites those folder names to made-up ones before a file is committed.
 *
 * DETAILED: only DIRECTORY names that follow `Users/` or `CloudStorage/` are
 * changed (plus the account name itself), never the file name (media is matched
 * by file name). Each ASCII letter or digit is replaced by the letter at the
 * same position of a fixed filler word, so:
 *   - every length stays the same (protobuf and ZIP sizes are untouched; only
 *     ZIP CRCs need recomputing);
 *   - spaces, punctuation and %XX escapes stay, so the plain and the
 *     percent-encoded spellings of one folder still agree;
 *   - running it twice changes nothing, which is how the guard test
 *     (tests/test-pp7-fixture-paths.js) tells a neutral path from a real one.
 *
 * USAGE: node tools/pp7-scrub-paths.js <file> [<file> …]   (rewrites in place)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const FILLER = 'examplefolder';

/** Folder names every computer (or this repo's own invented fixtures) has. */
const GENERIC = new Set([
  'users', 'shared', 'curator', 'me', 'library', 'cloudstorage', 'application support', 'renewedvision',
  'propresenter', 'media', 'assets', 'music', 'documents', 'downloads', 'my drive', 'shared drives',
  'videos', 'images', 'appdata', 'roaming', 'local', 'pp-test',
]);
/** The service's own name may stay in front of a cloud folder; what follows it may not. */
const PROVIDER = /^(?:OneDrive|GoogleDrive|Dropbox|Box)-/;

/* One separator, as it appears in binary paths, Windows paths, percent-encoded URLs and JSON strings. */
const SEP = String.raw`(?:\\?/|\\|%2F)`;
const NAME = String.raw`(?:(?!%2F)[^/\\\x00-\x1f"'\x60<>])+`;
const PATH_RUN = new RegExp(`((?:Users|CloudStorage)${SEP})(${NAME})((?:${SEP}${NAME})*)(${SEP})?`, 'g');

/** One folder name, neutralised. Generic names are returned unchanged. */
export function neutralName(name) {
  let decoded = name;
  try { decoded = decodeURIComponent(name); } catch (_e) { /* not percent-encoded text */ }
  if (GENERIC.has(decoded.toLowerCase())) { return name; }
  const keep = (PROVIDER.exec(name) || [''])[0];
  let at = 0;
  return keep + name.slice(keep.length).replace(/%[0-9A-Fa-f]{2}|[\s\S]/g, (c) => {
    const i = at++;
    return /^[A-Za-z0-9]$/.test(c) ? FILLER[i % FILLER.length] : c;
  });
}

/**
 * Neutralise every path in a string of bytes (latin1) or text.
 * `onChange(before, after)` is told each folder name that was not neutral.
 */
export function scrubPathText(text, onChange = () => {}) {
  return text.replace(PATH_RUN, (whole, root, first, rest, trail) => {
    const parts = (first + rest).split(new RegExp(`(${SEP})`, 'g'));
    for (let i = 0; i < parts.length; i += 2) {
      const isFile = i === parts.length - 1 && !trail && i > 0;   // the file name stays
      if (isFile) { continue; }
      const after = neutralName(parts[i]);
      if (after !== parts[i]) { onChange(parts[i], after); parts[i] = after; }
    }
    return root + parts.join('') + (trail || '');
  });
}

const CRC_TABLE = Array.from({ length: 256 }, (_v, n) => {
  let c = n;
  for (let k = 0; k < 8; k++) { c = (c & 1) ? (0xEDB88320 ^ (c >>> 1)) : (c >>> 1); }
  return c >>> 0;
});
function crc32(buf) {
  let c = 0xFFFFFFFF;
  for (let i = 0; i < buf.length; i++) { c = CRC_TABLE[(c ^ buf[i]) & 0xFF] ^ (c >>> 8); }
  return (c ^ 0xFFFFFFFF) >>> 0;
}

/**
 * Neutralise a whole file's bytes. Lengths never change; in a ZIP container the
 * CRC of each changed STORED entry is corrected in both of its headers.
 */
export function scrubPathBuffer(buf, onChange) {
  const out = Buffer.from(scrubPathText(buf.toString('latin1'), onChange), 'latin1');
  if (out.length !== buf.length) { throw new Error('scrubbing changed the length'); }
  if (out.length < 30 || out.readUInt32LE(0) !== 0x04034b50 || out.equals(buf)) { return out; }
  const crcs = new Map();   // old CRC -> new CRC, for the central directory
  for (let i = out.indexOf('PK\x03\x04', 0, 'latin1'); i >= 0; i = out.indexOf('PK\x03\x04', i + 4, 'latin1')) {
    const method = out.readUInt16LE(i + 8);
    const nameLen = out.readUInt16LE(i + 26);
    const extraLen = out.readUInt16LE(i + 28);
    const start = i + 30 + nameLen + extraLen;
    let size = out.readUInt32LE(i + 18);
    if (size === 0xFFFFFFFF) {   // ZIP64: the real size is in the extra field
      for (let p = i + 30 + nameLen; p + 4 <= start; p += 4 + out.readUInt16LE(p + 2)) {
        if (out.readUInt16LE(p) === 0x0001) { size = Number(out.readBigUInt64LE(p + 4)); break; }
      }
    }
    if (method !== 0) {
      if (!out.subarray(start, start + size).equals(buf.subarray(start, start + size))) { throw new Error('a compressed entry cannot be edited in place'); }
      continue;
    }
    const was = out.readUInt32LE(i + 14);
    const now = crc32(out.subarray(start, start + size));
    if (was !== now) { out.writeUInt32LE(now, i + 14); crcs.set(was, now); }
  }
  for (let i = out.indexOf('PK\x01\x02', 0, 'latin1'); i >= 0; i = out.indexOf('PK\x01\x02', i + 4, 'latin1')) {
    const was = out.readUInt32LE(i + 16);
    if (crcs.has(was)) { out.writeUInt32LE(crcs.get(was), i + 16); }
  }
  return out;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  for (const file of process.argv.slice(2)) {
    let changes = 0;
    const out = scrubPathBuffer(fs.readFileSync(file), () => { changes++; });
    if (changes) { fs.writeFileSync(file, out); }
    console.log(`  ${path.basename(file)}: ${changes} folder name(s) neutralised`);
  }
}
