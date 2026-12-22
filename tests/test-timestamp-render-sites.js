/**
 * iHymns — JavaScript pages show stored times in the viewer's time zone (#2290, D-026)
 * ====================================================================================
 * ELI5: any JavaScript that puts a stored moment (created, updated, expires, last
 * seen …) on screen must go through the shared formatter in js/utils/datetime.js
 * (formatInstant / timeElement), so people see their own time zone with the zone
 * name beside it. This is the JavaScript half of the guard the plan calls 6.6;
 * the PHP half is tests/php/test-time-display-sites.php.
 *
 * Nothing is listed by hand except the allow-list at the bottom (each entry says why):
 *   1. INSTANT names come from appWeb/.sql/schema.sql (every TIMESTAMP/DATETIME
 *      column, as Pascal, camel and snake case). DATE names come from the same file.
 *   2. Every .js file under js/ and manage/ (and the inline scripts of manage/*.php)
 *      is scanned.
 *   (a) A line that SHOWS an instant name (textContent/innerHTML/append/${...}/title)
 *       must also call the shared formatter.
 *   (b) A raw date-formatting call (toLocaleDateString, toLocaleTimeString, or
 *       toLocaleString on a Date) is banned unless allow-listed.
 *   (c) A DATE column name must never be an argument to the formatter, because
 *       converting a calendar day would shift it by a day.
 *
 * Usage: node tests/test-timestamp-render-sites.js [--list]
 *
 * MUTATIONS PROVEN (each made this file fail, then was restored):
 *   1. unwrap notifications.js back to then.toLocaleDateString()  -> (b) red
 *   2. a raw `x.createdAt` in a textContent line (fixture)        -> (a) red
 *   3. passing ScheduledDate to formatInstant (fixture)           -> (c) red
 *   4. an unused allow-list entry                                  -> stale-entry red
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PUB = path.join(ROOT, 'appWeb', 'public_html');
const LIST = process.argv.includes('--list');

let failed = 0;
function ok(label, cond, detail = '') {
    console.log((cond ? '  ✅ ' : '  ❌ ') + label);
    if (!cond) { failed++; if (detail) console.log('       ' + detail); }
}

const snake = (n) => n.replace(/(?<!^)([A-Z])/g, '_$1').toLowerCase();
const schema = fs.readFileSync(path.join(ROOT, 'appWeb', '.sql', 'schema.sql'), 'utf8');
const instantCols = [...new Set([...schema.matchAll(/^\s*`?([A-Za-z_]\w*)`?\s+(?:TIMESTAMP|DATETIME)\b/gmi)].map((m) => m[1]))];
const dateCols = [...new Set([...schema.matchAll(/^\s*`?([A-Za-z_]\w*)`?\s+DATE\b/gmi)].map((m) => m[1]))];
ok('schema yields instant columns', instantCols.length >= 40, 'found ' + instantCols.length);
ok('schema yields DATE columns', dateCols.length >= 3, 'found ' + dateCols.length);

const instantNames = new Set();
for (const c of instantCols) {
    instantNames.add(c); instantNames.add(c[0].toLowerCase() + c.slice(1)); instantNames.add(snake(c));
}
const nameRe = new RegExp('(?:\\.|\\[\\s*[\'"])(' + [...instantNames].sort((a, b) => b.length - a.length).join('|') + ')\\b(?![\\w(])');
const dateAlt = dateCols.map((c) => c[0].toLowerCase() + c.slice(1)).concat(dateCols).join('|');

/* The shared helpers a displayed instant may pass through. */
const WRAPPERS = /\b(formatInstant|formatInstantText|timeElement|upgradeTimes|ihymnsTimeHtml|ihymnsTimeHtmlEpoch|renderSaveStatus)\s*\(/;
const RENDER = /textContent|innerHTML|insertAdjacentHTML|\.append\(|\$\{|\.title\s*=|'<[a-z]|<time|escapeHtml\(/;
const RAW_FORMAT = /\.toLocale(?:Date|Time)String\(|\bnew Date\([^)]*\)\.toLocaleString\(|\b(?:when|then|d|date|dt)\.toLocaleString\(/;

/* Allow-list: [file ends with, line contains, reason]. Every entry must match at least one line. */
const ALLOW = [
    ['js/modules/setlist.js', "return new Date(iso).toLocaleDateString(undefined", 'formatDate(): CALENDAR dates only (ScheduledDate, user-chosen day); shifting a day is the bug'],
    ['js/modules/setlist.js', 'localEnd.toLocaleDateString()', 'echoes the end-of-day the person just chose in their own zone, not a stored moment'],
    ['js/modules/setlist.js', 'const dateStr = new Date().toLocaleDateString(', 'today in the viewer\'s own clock for a printout header, not a stored moment'],
    ['js/modules/print.js', "'{{date}}':", 'today\'s date for the print template placeholder, not a stored moment'],
    ['js/modules/notifications.js', 'formatRelative(n.created_at)', 'formatRelative(): relative age, falling back to formatInstant beyond a week'],
    ['js/modules/song-media-editor.js', 'formatDate(row.uploaded_at)', 'local formatDate() is a thin wrapper over formatInstant (see its body)'],
    ['manage/organisations.php', "body.append('licence_row_expires_at[]'", 'form submission of the stored value, not display'],
    ['manage/service-projection.php', 'dkFmtDate(k.lastUsedAt)', 'dkFmtDate() is a thin wrapper over formatInstant (see its body)'],
    ['manage/service-projection.php', "toLocaleDateString('en-CA')", 'today as a YYYY-MM-DD calendar value for a date input'],
];
const used = new Set();
const allowed = (rel, line) => {
    for (let i = 0; i < ALLOW.length; i++) {
        const [f, needle] = ALLOW[i];
        if (rel.endsWith(f) && line.includes(needle)) { used.add(i); return true; }
    }
    return false;
};

function walk(dir, out) {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        const p = path.join(dir, e.name);
        if (e.isDirectory()) { if (e.name !== 'vendor' && e.name !== 'node_modules') walk(p, out); }
        else out.push(p);
    }
    return out;
}
export const files = [
    ...walk(path.join(PUB, 'js'), []).filter((p) => p.endsWith('.js') && !p.endsWith(path.join('utils', 'datetime.js'))),
    ...walk(path.join(PUB, 'manage'), []).filter((p) => p.endsWith('.js')),
    ...fs.readdirSync(path.join(PUB, 'manage')).filter((n) => n.endsWith('.php')).map((n) => path.join(PUB, 'manage', n)),
];
ok('scan finds JS files', files.length >= 60, 'found ' + files.length);

const strip = (l) => l.replace(/\/\*.*?\*\//g, '').replace(/^\s*(\/\/|\*|\/\*).*$/, '').replace(/\s\/\/\s.*$/, '');

function scan(rel, text) {
    const bad = []; const inv = [];
    const isPhp = rel.endsWith('.php');
    let inScript = !isPhp;
    text.split('\n').forEach((raw, i) => {
        if (isPhp) {
            if (/<script\b/i.test(raw)) inScript = true;
            if (!inScript) return;
            if (/<\/script>/i.test(raw)) inScript = false;
        }
        const line = strip(raw);
        if (line.trim() === '') return;
        const where = rel + ':' + (i + 1);
        const wrapped = WRAPPERS.test(line);
        if (RAW_FORMAT.test(line) && !wrapped) {
            inv.push(where + '  [raw-format] ' + line.trim());
            if (!allowed(rel, line)) bad.push(where + '  raw date formatting: ' + line.trim());
        }
        if (nameRe.test(line) && RENDER.test(line) && !wrapped) {
            inv.push(where + '  [instant-name] ' + line.trim());
            if (!allowed(rel, line)) bad.push(where + '  stored time shown unformatted: ' + line.trim());
        }
        if (dateAlt && new RegExp('\\b(?:formatInstant|formatInstantText|timeElement)\\s*\\([^)]*\\b(?:' + dateAlt + ')\\b').test(line)) {
            bad.push(where + '  DATE column passed to the time formatter: ' + line.trim());
        }
    });
    return { bad, inv };
}

const allBad = []; const allInv = [];
for (const f of files) {
    const rel = path.relative(PUB, f).split(path.sep).join('/');
    const { bad, inv } = scan(rel, fs.readFileSync(f, 'utf8'));
    allBad.push(...bad); allInv.push(...inv);
}
if (LIST) { console.log(allInv.join('\n')); }
ok('no stored time is shown unformatted and no raw date formatting remains', allBad.length === 0, '\n       ' + allBad.join('\n       '));
const stale = ALLOW.map((a, i) => [a, i]).filter(([, i]) => !used.has(i)).map(([a]) => a[0] + ' :: ' + a[1]);
ok('every allow-list entry still matches a line (no stale entries)', stale.length === 0, stale.join('; '));

/* Fixture proofs: the scanner can fail. */
const fx = (src) => scan('js/fixture.js', src).bad.length;
ok('fixture: raw instant in textContent is caught', fx("el.textContent = row.createdAt;") === 1);
ok('fixture: wrapped instant passes', fx("el.textContent = formatInstant(row.createdAt).text;") === 0);
ok('fixture: raw toLocaleDateString is caught', fx("x.textContent = new Date(v).toLocaleDateString();") === 1);
ok('fixture: DATE column passed to the formatter is caught', fx("x.append(timeElement(row.scheduledDate));") === 1 || dateCols.length === 0);
ok('fixture: toLocaleString on a number is not flagged', fx("x.textContent = count.toLocaleString();") === 0);

if (failed) { console.log('\n' + failed + ' check(s) failed'); process.exit(1); }
console.log('\nAll timestamp render-site checks passed');
