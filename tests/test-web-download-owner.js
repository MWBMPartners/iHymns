/**
 * #2416 guard 2 — on the website, no page owns a download, and every worker download path is inside waitUntil.
 *  - No script under js/ (outside js/sw/) fetches the bulk song actions or keeps its own download state:
 *    only the service worker's manager talks to bulk_songs / offline_manifest / offline_songs.
 *  - In the worker, every download entry point keeps the worker alive with event.waitUntil.
 * Files are found from the tree; comments are ignored. Mutation-proven in the commit message.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const pub = path.join(root, 'appWeb/public_html');
const strip = (t) => t.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
let failed = 0;
const ok = (l, c) => { console.log((c ? '  ✅ ' : '  ❌ ') + l); if (!c) failed++; };
const walk = (d) => fs.readdirSync(d, { withFileTypes: true }).flatMap((e) => e.isDirectory() ? (e.name === 'vendor' || e.name === 'sw' ? [] : walk(path.join(d, e.name))) : [path.join(d, e.name)]);

const BULK = /action=(?:bulk_songs|offline_manifest|offline_songs)\b|['"`](?:bulk_songs|offline_manifest|offline_songs)['"`]/;
const pageFiles = walk(path.join(pub, 'js')).filter((f) => f.endsWith('.js'));
ok('found the page scripts', pageFiles.length > 20);
const offenders = pageFiles.filter((f) => BULK.test(strip(fs.readFileSync(f, 'utf8'))));
ok('no page script fetches the bulk song actions (' + (offenders.map((f) => path.relative(pub, f)).join(', ') || 'none') + ')', offenders.length === 0);
const keepers = pageFiles.filter((f) => /\bnew AbortController\(\)[\s\S]{0,200}offline|downloadQueue|let\s+bulkDownload/i.test(strip(fs.readFileSync(f, 'utf8'))));
ok('no page script keeps its own download queue', keepers.length === 0);

const sw = strip(fs.readFileSync(path.join(pub, 'service-worker.js.php'), 'utf8'));
const keep = /function swKeepAliveFor\([^)]*\)\s*\{([\s\S]*?)\n\}/.exec(sw);
ok('the worker has a keep-alive helper that calls event.waitUntil', !!keep && /event\.waitUntil\(/.test(keep[1]));
for (const t of ['DOWNLOAD_START', 'DOWNLOAD_PAUSE', 'DOWNLOAD_RESUME', 'DOWNLOAD_CANCEL', 'DOWNLOAD_STATUS']) {
    const i = sw.indexOf(`'${t}'`);
    const chunk = i < 0 ? '' : sw.slice(i, i + 400);
    ok(`${t} is handled inside waitUntil`, /swKeepAliveFor\(event/.test(chunk));
}
const cas = sw.slice(sw.indexOf("event.data.type === 'CACHE_ALL_SONGS'"));
const iFetch = cas.indexOf('action=bulk_songs');
ok('the basic bulk_songs path (fallback) is inside waitUntil', iFetch > 0 && cas.slice(0, iFetch).includes('event.waitUntil((async'));
ok('the manager path for CACHE_ALL_SONGS is inside waitUntil', /swDownloads\(\)\)\s*\{[\s\S]{0,400}swKeepAliveFor\(event/.test(cas));
console.log(failed === 0 ? '\nAll web download-owner assertions passed.' : '\n' + failed + ' FAILED');
process.exit(failed === 0 ? 0 : 1);
