/**
 * #2416 W2 — the download message names must be the same in js/constants.js (pages) and
 * js/sw/download-core.js (the worker), and the worker must answer every one of them (rule #35).
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const pub = path.join(root, 'appWeb/public_html');
const strip = (t) => t.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
let failed = 0;
const ok = (l, c) => { console.log((c ? '  ✅ ' : '  ❌ ') + l); if (!c) failed++; };

const pairs = (src, startRe) => {
    const m = startRe.exec(src); if (!m) return null;
    const body = src.slice(m.index, src.indexOf('}', m.index));
    return Object.fromEntries([...body.matchAll(/(\w+)\s*:\s*'(DOWNLOAD_\w+)'/g)].map((x) => [x[1], x[2]]));
};
const page = pairs(strip(fs.readFileSync(path.join(pub, 'js/constants.js'), 'utf8')), /export const DOWNLOAD_MSG\s*=\s*Object\.freeze\(\{/);
const core = pairs(strip(fs.readFileSync(path.join(pub, 'js/sw/download-core.js'), 'utf8')), /var MSG\s*=\s*Object\.freeze\(\{/);
ok('both lists were found and have seven names', page && core && Object.keys(page).length === 7 && Object.keys(core).length === 7);
ok('the page list and the worker list are identical', JSON.stringify(page) === JSON.stringify(core));

const sw = strip(fs.readFileSync(path.join(pub, 'service-worker.js.php'), 'utf8'));
for (const name of Object.values(core || {})) {
    if (name === 'DOWNLOAD_STATE') continue;   // sent by the worker, never received
    ok(`the worker answers ${name}`, sw.includes(`'${name}'`));
}
console.log(failed === 0 ? '\nAll download message assertions passed.' : '\n' + failed + ' FAILED');
process.exit(failed === 0 ? 0 : 1);
