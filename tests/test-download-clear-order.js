/**
 * #2416 guard 3 — on a sign-out or change of reading rights, the website stops downloads and raises the
 * generation number BEFORE it clears anything (fault F2). Read from the real source, comments ignored.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const pub = path.join(root, 'appWeb/public_html');
const strip = (t) => t.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
let failed = 0;
const ok = (l, c) => { console.log((c ? '  ✅ ' : '  ❌ ') + l); if (!c) failed++; };

const core = strip(fs.readFileSync(path.join(pub, 'js/sw/download-core.js'), 'utf8'));
const m = /async function clearAll\([^)]*\)\s*\{([\s\S]*?)\n        \}\n/.exec(core);
ok('the manager has clearAll()', !!m);
const body = m ? m[1] : '';
const iAbort = body.indexOf('abort(');
const iGen = body.indexOf('setGeneration(');
const iStore = body.indexOf('store.clearAll(');
const iContent = body.indexOf('clearContent(');
ok('1. it stops the running downloads first', iAbort > -1);
ok('2. it raises the generation number second', iGen > iAbort);
ok('3. it clears the saved state and the stored songs last', iStore > iGen && iContent > iGen);

const sw = strip(fs.readFileSync(path.join(pub, 'service-worker.js.php'), 'utf8'));
const h = sw.slice(sw.indexOf("event.data.type === 'CLEAR_SONG_CACHES'"), sw.indexOf("event.data.type === 'DOWNLOAD_START'"));
const iClearAll = h.indexOf('mgr.clearAll(');
const firstDelete = h.indexOf('caches.delete(');
ok('the worker hands the clearing to the manager (clearAll with a clearContent callback)', iClearAll > -1 && /clearAll\([^)]*clearContent\)/.test(h));
ok('the only caches.delete is inside clearContent, which clearAll calls last', firstDelete > -1 && firstDelete < iClearAll && /const clearContent = async \(\) => \{[\s\S]*caches\.delete\([\s\S]*?\};/.test(h));
console.log(failed === 0 ? '\nAll clear-order assertions passed.' : '\n' + failed + ' FAILED');
process.exit(failed === 0 ? 0 : 1);
