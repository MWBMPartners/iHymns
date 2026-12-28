/**
 * #2395 — the service worker must never keep /manage pages (admin pages carry a
 * form code and private data), must delete copies an older worker stored, and
 * must clear them on sign-out. Read from the real source (tree-derived), comments
 * stripped, so a refactor that drops a rule goes red.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const raw = fs.readFileSync(path.join(root, 'appWeb/public_html/service-worker.js.php'), 'utf8');
const src = raw.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
let failed = 0;
const ok = (l, c) => { console.log((c ? '  ✅ ' : '  ❌ ') + l); if (!c) failed++; };

function block(from, openRe) {
    const m = openRe.exec(src.slice(from));
    if (!m) return '';
    let i = from + m.index + m[0].length, d = 1; const s = i;
    while (i < src.length && d > 0) { const c = src[i++]; if (c === '{') d++; else if (c === '}') d--; }
    return src.slice(s, i);
}
const fetchBody = block(0, /addEventListener\('fetch',\s*\(event\)\s*=>\s*\{/);
ok('found the fetch handler', fetchBody.length > 200);
const iManage = fetchBody.search(/startsWith\('\/manage\/?'\)|isManagePath\(/);
const iFirstCache = fetchBody.search(/caches\.(open|match)|networkFirst|respondWith/);
ok('fetch handler recognises /manage paths', iManage > -1);
ok('...before it uses any cache or respondWith', iManage > -1 && iManage < iFirstCache);
const guard = fetchBody.slice(iManage, iManage + 400);
ok('...and returns without handling the request', /return;/.test(guard));
ok('/manage/logout purges the stored admin pages', /manage\/logout/.test(fetchBody) && /swPurgeManageEntries\(/.test(fetchBody));

const purge = block(0, /function swPurgeManageEntries\([^)]*\)\s*\{/);
ok('swPurgeManageEntries() exists', purge.length > 20);
ok('it walks every bucket and deletes /manage keys', /caches\.keys\(\)/.test(purge) && /\.delete\(/.test(purge) && /\/manage\//.test(purge));
const act = block(0, /addEventListener\('activate',\s*\(event\)\s*=>\s*\{/);
ok('activation purges stored admin pages', /swPurgeManageEntries\(/.test(act));
const msg = src.slice(src.indexOf("'CLEAR_USER_CACHES'"));
ok('CLEAR_USER_CACHES purges stored admin pages too', /swPurgeManageEntries\(/.test(msg.slice(0, 900)));
const rev = /SW_CACHE_REVISION\s*=\s*'(\d+)'/.exec(src);
ok('cache layout revision bumped past 3', rev && Number(rev[1]) >= 4);
console.log(failed ? `\n${failed} failed` : '\nall passed');
process.exit(failed ? 1 : 0);
