/**
 * iHymns — shared viewer-local time formatter (#2290, D-026)
 * ===========================================================
 * Calls the real functions in js/utils/datetime.js with forced zones, and
 * derives the adopters from the tree (rule #34).
 *
 * MUTATIONS PROVEN (each made this file fail, then was restored):
 *   1. formatInstant ignoring `timeZone` (always UTC)            -> Kolkata/St_Johns checks red
 *   2. dropping the zone label from `text`                       -> "label always present" red
 *   3. removing `:not([data-tz-done])` from upgradeTimes          -> idempotence red
 *   4. revisions-tab.js going back to raw `rev.createdAt` text    -> adopter scan red
 *
 * Usage: node tests/test-datetime-format.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PUB = path.join(ROOT, 'appWeb', 'public_html');
const dt = await import(pathToFileURL(path.join(PUB, 'js', 'utils', 'datetime.js')).href);

let failed = 0;
function ok(label, cond, detail = '') {
    console.log((cond ? '  ✅ ' : '  ❌ ') + label);
    if (!cond) { failed++; if (detail) console.log('       ' + detail); }
}

const V = '2026-12-22 09:00:00';
const f = (tz, style = 'readable') => dt.formatInstant(V, { style, timeZone: tz });

ok('UTC: text ends with a UTC label', f('UTC').text === '2026-12-22 09:00 UTC', JSON.stringify(f('UTC')));
const kol = f('Asia/Kolkata');
ok('Asia/Kolkata (+05:30) shows 14:30', kol.text.startsWith('2026-12-22 14:30 '), kol.text);
const stj = f('America/St_Johns');
ok('America/St_Johns (-03:30 in December) shows 05:30', stj.text.startsWith('2026-12-22 05:30 '), stj.text);
ok('every zoned text carries a non-empty zone label after the minutes',
   [kol, stj, f('UTC')].every((r) => /\d{2}:\d{2} \S+$/.test(r.text)));
ok('seconds style includes seconds', f('UTC', 'seconds').text === '2026-12-22 09:00:00 UTC');
ok('date style is the LOCAL date (Kolkata crossing midnight)',
   dt.formatInstant('2026-12-22 20:00:00', { style: 'date', timeZone: 'Asia/Kolkata' }).text === '2026-12-23');
ok('zone that Intl rejects falls back to UTC label',
   dt.formatInstant(V, { timeZone: 'Not/AZone' }).text === '2026-12-22 09:00 UTC');
ok('no readable zone (null) falls back to UTC label',
   dt.formatInstant(V, { timeZone: null }).text === '2026-12-22 09:00 UTC');
ok('unusable values give null', dt.formatInstant('nope') === null && dt.formatInstant('') === null && dt.formatInstant(null) === null);
ok('iso is the UTC instant', f('Asia/Kolkata').iso === '2026-12-22T09:00:00Z');

/* ---- upgradeTimes / installTimeUpgrader on a minimal fake DOM ---- */
function fakeTime(iso, style) {
    const attrs = { datetime: iso, 'data-ihymns-time': style };
    return {
        textContent: 'orig', title: '',
        getAttribute: (k) => (k in attrs ? attrs[k] : null),
        setAttribute: (k, v) => { attrs[k] = String(v); },
        has: (k) => k in attrs,
    };
}
function fakeRoot(list) {
    return {
        querySelectorAll: (sel) => {
            if (!sel.includes(':not([data-tz-done])')) return list; /* mutation 3 would land here */
            return list.filter((e) => !e.has('data-tz-done'));
        },
    };
}
const a = fakeTime('2026-12-22T09:00:00Z', 'readable');
const root = fakeRoot([a]);
ok('upgradeTimes upgrades one element', dt.upgradeTimes(root) === 1 && a.textContent !== 'orig');
ok('upgradeTimes is idempotent', dt.upgradeTimes(root) === 0);

let observed = 0;
let observerCb = null;
globalThis.MutationObserver = class { constructor(cb) { observerCb = cb; observed++; } observe() {} };
const list = [];
const doc = { body: {}, documentElement: {}, querySelectorAll: (sel) => fakeRoot(list).querySelectorAll(sel) };
dt.installTimeUpgrader(doc);
dt.installTimeUpgrader(doc);
ok('installTimeUpgrader installs ONE observer even when called twice', observed === 1);
const late = fakeTime('2026-12-22T10:00:00Z', 'compact');
list.push(late);
observerCb();
ok('observer upgrades nodes appended later', late.textContent !== 'orig');

/* ---- adopters, derived from the tree (rule #34) ---- */
const rev = fs.readFileSync(path.join(PUB, 'manage', 'editor', 'v2', 'revisions-tab.js'), 'utf8');
const revCode = rev.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
const createdLines = revCode.split('\n').filter((l) => l.includes('createdAt'));
const unwrapped = createdLines.filter((l) => !/localWhen\(|timeElement\(/.test(l) && !/^\s*createdAt:\s*[\w.\[\]]+,?\s*$/.test(l));
ok('revisions-tab.js: every createdAt render goes through the shared formatter (plain data hand-offs excepted)',
   createdLines.length > 0 && unwrapped.length === 0, unwrapped.join(' | '));
ok('revisions-tab.js imports the shared formatter', /from '\.\.\/\.\.\/\.\.\/js\/utils\/datetime\.js'/.test(rev));
ok('no raw createdAt text assignment left in revisions-tab.js',
   !/textContent\s*=\s*[^;\n]*\.createdAt/.test(revCode) && !/'\s*on\s*'\s*\+\s*\(info\.createdAt/.test(revCode));

const footer = fs.readFileSync(path.join(PUB, 'manage', 'includes', 'admin-footer.php'), 'utf8');
ok('admin-footer.php installs the upgrader once', (footer.match(/installTimeUpgrader\(document\)/g) || []).length === 1);
const app = fs.readFileSync(path.join(PUB, 'js', 'app.js'), 'utf8');
ok('app.js imports and calls the upgrader', /import \{ installTimeUpgrader \} from '\.\/utils\/datetime\.js'/.test(app) && /installTimeUpgrader\(document\)/.test(app));
const sw = fs.readFileSync(path.join(PUB, 'service-worker.js.php'), 'utf8');
ok('service worker pre-caches datetime.js', /PRECACHE_ASSETS = \[[\s\S]*?'\/js\/utils\/datetime\.js'[\s\S]*?\];/.test(sw));
const log = fs.readFileSync(path.join(PUB, 'manage', 'activity-log.php'), 'utf8');
ok('activity-log.php uses ihymnsTimeHtmlEpoch and no #805 converter remains',
   log.includes('ihymnsTimeHtmlEpoch(') && !log.includes('NS.localiseTimes') && !log.includes('data-ts='));

if (failed) { console.error(`${failed} assertion(s) failed.`); process.exit(1); }
console.log('All datetime-format assertions passed.');
