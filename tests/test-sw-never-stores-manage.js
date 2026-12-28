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
ok('cache layout revision bumped past 4 (static files from /manage/ were purged by revision 4)', rev && Number(rev[1]) >= 5);

/* Review S5: public pages load some STATIC files from /manage/ (the Export libraries). Those must stay
   storable so Export still works offline; only pages (HTML / PHP / extensionless) are never stored.
   The list of such files is derived from the tree: every '/manage/...<static ext>' literal in the public
   JS and PHP outside /manage/. */
const PUB = path.join(root, 'appWeb/public_html');
const STATIC_EXT = /\.(?:js|css|json|svg|png|jpe?g|webp|gif|ico|woff2?|ttf|otf|map|wasm)$/i;
const found = new Set();
const walk = (dir) => {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        const p = path.join(dir, e.name);
        if (e.isDirectory()) { if (p === path.join(PUB, 'manage') || e.name === 'vendor' || e.name === 'node_modules') continue; walk(p); }
        else if (/\.(?:js|php)$/.test(e.name)) {
            const t = fs.readFileSync(p, 'utf8');
            for (const m of t.matchAll(/['"`](\/manage\/[A-Za-z0-9_.\/-]+)['"`]/g)) if (STATIC_EXT.test(m[1])) found.add(m[1]);
        }
    }
};
walk(PUB);
ok('found the /manage/ static files public pages load (derived from the tree)', found.size >= 4 && [...found].some((u) => u.endsWith('/propresenter-export.js')), [...found].join(' '));
const helper = /function\s+swIsManageStaticAsset\s*\(([^)]*)\)\s*\{/.exec(src);
ok('the worker has swIsManageStaticAsset()', !!helper);
let isStatic = () => false;
if (helper) { const body = block(helper.index, /function\s+swIsManageStaticAsset\s*\([^)]*\)\s*\{/); isStatic = new Function(helper[1], body.replace(/\}\s*$/, "")); }
for (const u of found) ok('static file stays storable: ' + u, isStatic(u) === true);
for (const u of ['/manage/', '/manage', '/manage/songs', '/manage/logout', '/manage/index.php', '/manage/editor/', '/manage/users.php', '/manage/editor/api2.php', '/manage/x.js.php', '/manage/help.html']) ok('a page is never storable: ' + u, isStatic(u) === false);
ok('the fetch handler lets a /manage static file through instead of returning', /swIsManageStaticAsset\(url\.pathname\)/.test(fetchBody));
ok('the purge keeps static files', /swIsManageStaticAsset\(/.test(purge));
console.log(failed ? `\n${failed} failed` : '\nall passed');
process.exit(failed ? 1 : 0);
