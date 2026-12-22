/**
 * tests/test-no-native-dialogs.js — no raw alert() popups in the web app (#2289, P12)
 * ====================================================================================
 * ELI5: the browser's built-in alert() box stops the whole page until someone clicks OK,
 * and it looks nothing like the rest of the app. The app has one toast helper for quick
 * messages (window.iHymnsToast.show on admin pages, this.app.showToast on public pages).
 * This guard fails the build if any web file calls alert() directly, or if an admin page
 * still falls back to window.showToast (which is never defined on admin pages).
 *
 * HOW IT WORKS
 * - Walks appWeb/public_html/**\/*.{php,js} from the tree (vendor folders skipped), so a
 *   new file is covered without anyone editing a list here (rule #34).
 * - Strips block comments, HTML comments and whole-line `//` / `*` comments first, so a
 *   comment that mentions alert() cannot trip the check.
 * - Flags call-position alert( and window.alert( (not obj.alert( methods), including
 *   inline on*="…alert(" attributes.
 * - PENDING lists the files that P11 still own (see the plan
 *   docs/plans/editor-safety-and-timezones-2286.md, sections 8 P10/P11). Each must still
 *   contain an alert; once one is clean the check tells you to remove it from the list,
 *   so the list only ever shrinks. When P10 and P11 land, PENDING becomes empty.
 *
 * CONFIRM HALF (#2289, P13a-P13c): native confirm( is flagged with NO baseline. Every
 * live confirm( in the web tree must be gone, except the one no-Bootstrap fallback
 * inside js/utils/confirm-dialog.js (CONFIRM_ALLOWED). Ask with confirmDialog() (ES
 * modules), window.iHymnsConfirm.confirm() (classic scripts) or data-confirm="…".
 * The guard fails on any live confirm( call outside that one file.
 *
 * NOT COVERED HERE: prompt( (not decided, see plan section 8).
 *
 * MUTATIONS PROVEN (each made this file fail, then was restored — see the commit message):
 *   1. adding alert('x') to a non-pending JS module        -> "no raw alert" red
 *   2. adding window.alert('x') to a non-pending PHP page   -> "no raw alert" red
 *   3. adding window.showToast(...) to an admin page        -> "no window.showToast" red
 *   4. adding alert() inside a /* comment *\/                -> stays green (comments are not code)
 *   5. (P13a) adding confirm('x') to manage/tiers.php       -> "not in the baseline" red
 *   6. (P13a) adding one more confirm( to a baselined file   -> "more than its baseline" red
 *   7. (P13a) removing one confirm( from a baselined file    -> "fewer than its baseline" red
 *   8. (P13a) adding "manage/x.php" to the baseline          -> "manage/ pages clean" red
 *   9. (P13b, baseline removed) adding confirm('x') to
 *      manage/editor/v2/media-tab.js                         -> "no native confirm(" red
 *  10. (P13b) adding confirm('x') to js/app.js               -> "no native confirm(" red
 *  11. (P13b) adding window.confirm('x') inside a comment    -> stays green (comments are not code)
 *
 * Usage: node tests/test-no-native-dialogs.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { stripBlockComments, stripHtmlComments } from './lib/strip-source.js';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PUB = path.join(ROOT, 'appWeb', 'public_html');
const SKIP_DIRS = new Set(['vendor', 'protos', 'node_modules']);

/* Files P10 / P11 still own. Remove each one when its alerts are gone; the check
   below fails if a listed file no longer has an alert, so this list only shrinks. */
const PENDING = new Set([
    /* empty: P10 (legacy editor) and P11 (musicians, tunes, publishers) have landed. */
]);

const ALERT_CALL = /(^|[^\w$.])((?:window\.)?)alert\s*\(/g;
const WINDOW_SHOWTOAST = /(^|[^\w$.])window\.showToast\b/g;
const CONFIRM_CALL = /(^|[^\w$.])((?:window\.)?)confirm\s*\(/g;
/* The one allowed native confirm(): the no-Bootstrap fallback inside the shared module. */
const CONFIRM_ALLOWED = new Set(['js/utils/confirm-dialog.js']);

function walk(dir, out = []) {
    for (const ent of fs.readdirSync(dir, { withFileTypes: true })) {
        if (ent.isDirectory()) {
            if (!SKIP_DIRS.has(ent.name)) walk(path.join(dir, ent.name), out);
        } else if (/\.(php|js)$/.test(ent.name)) {
            out.push(path.join(dir, ent.name));
        }
    }
    return out;
}

/** Remove comments so only live code is checked. Lines are kept so the line numbers still match. */
function codeOnly(src) {
    const noBlock = stripBlockComments(stripHtmlComments(src, ' '), ' ');
    return noBlock.split('\n').map((line) => {
        const t = line.trimStart();
        return (t.startsWith('//') || t.startsWith('*')) ? '' : line;
    }).join('\n');
}

function hits(re, code) {
    const lines = [];
    const rx = new RegExp(re.source, 'g');
    let m;
    while ((m = rx.exec(code))) {
        const line = code.slice(0, m.index + m[1].length).split('\n').length;
        lines.push(line);
    }
    return lines;
}

let failed = 0;
function ok(label, cond, detail = '') {
    console.log((cond ? '  ✅ ' : '  ❌ ') + label);
    if (!cond) { failed++; if (detail) console.log('       ' + detail); }
}

const files = walk(PUB);
const alertFiles = new Map();   // rel path -> [line numbers]
const toastFallbackFiles = [];  // rel paths that still use window.showToast
for (const abs of files) {
    const rel = path.relative(PUB, abs).split(path.sep).join('/');
    const code = codeOnly(fs.readFileSync(abs, 'utf8'));
    const a = hits(ALERT_CALL, code);
    if (a.length) alertFiles.set(rel, a);
    if (rel.startsWith('manage/') && hits(WINDOW_SHOWTOAST, code).length) toastFallbackFiles.push(rel);
}

/* ---- confirm half (#2289): no baseline; any live confirm( outside confirm-dialog.js fails ---- */
const confirmCounts = new Map(); // rel path -> count of live confirm( calls
for (const abs of files) {
    const rel = path.relative(PUB, abs).split(path.sep).join('/');
    if (CONFIRM_ALLOWED.has(rel)) continue;
    const n = hits(CONFIRM_CALL, codeOnly(fs.readFileSync(abs, 'utf8'))).length;
    if (n) confirmCounts.set(rel, n);
}

console.log(`Scanned ${files.length} web files under appWeb/public_html.`);

const unexpected = [...alertFiles.keys()].filter((rel) => !PENDING.has(rel));
ok('no raw alert( outside the P10/P11 pending list', unexpected.length === 0,
    unexpected.map((rel) => `${rel} lines ${alertFiles.get(rel).join(', ')}`).join('\n       '));

const stale = [...PENDING].filter((rel) => !alertFiles.has(rel));
ok('PENDING list has no file that is already clean (remove it from PENDING)', stale.length === 0,
    stale.join(', '));

ok('no window.showToast on admin pages (it is never defined there; use window.iHymnsToast.show)',
    toastFallbackFiles.length === 0, toastFallbackFiles.join(', '));

const toastSrc = fs.readFileSync(path.join(PUB, 'js/modules/toast.js'), 'utf8');
ok('the shared toast helper still exposes window.iHymnsToast.show',
    /window\.iHymnsToast\s*=\s*\{\s*show\s*:\s*show\s*\}/.test(toastSrc));

const confirmFiles = [...confirmCounts].map(([rel, n]) => `${rel} (${n})`);
ok('no native confirm( anywhere in the web tree (use confirmDialog, window.iHymnsConfirm.confirm or data-confirm)',
    confirmFiles.length === 0, confirmFiles.join(', '));

if (failed) {
    console.log(`\n${failed} check(s) failed.`);
    process.exit(1);
}
console.log('\nAll native-dialog (alert) checks passed.');
