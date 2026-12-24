/**
 * tests/test-account-delete-paths.js - every way of deleting a set list or a favourite goes through Undo (#2300 W7, D-036)
 * =========================================================================================================================
 *
 * ELI5
 * ----
 * Deleting a set list or removing a favourite must show "Undo" for ten seconds before it is carried out. That only
 * stays true if EVERY piece of code that deletes one goes through the one helper, deferAccountDelete(). This test
 * finds those pieces of code ITSELF, from the files, and fails on any that does not (so a new "delete" button added
 * next year cannot quietly skip Undo).
 *
 * How it finds them (rule #34: derived from the tree, never a typed list)
 *  1. In every browser script it finds the methods that RECORD a deletion for the account (_recordDelete,
 *     _queuePendingDelete) and every method that calls one of those (repeated until nothing new turns up). These are
 *     the "delete primitives".
 *  2. It finds every CALL of a primitive: `this.name(` inside the file that defines it, and `setList.` / `favorites.`
 *     / `favStore.` / `listStore.` calls anywhere.
 *  3. A call is fine when it sits inside the arguments of a deferAccountDelete( call (the commit step), when it is
 *     inside another primitive's own body (that primitive is checked on its own), or when a written
 *     `@undo-exempt: <reason>` comment is within the 4 lines above it. The set of exemptions is pinned, so adding
 *     one needs a deliberate edit of this file.
 *  4. A floor: the known primitives must all be found (a scanner that finds nothing is broken, not clean).
 * It also checks the questions people are (not) asked: one set list and one favourite no longer ask first; "remove
 * all favourites" still asks; and the Recently deleted screen, its API actions and their docs exist.
 *
 * Mutation-proven (see the W7 commit): taking deferAccountDelete out of the batch remove, adding a bare
 * `this.delete(` call, removing the exemption comment above toggle(), bringing back the "Delete this set list?"
 * question, and dropping the "Remove all favourites?" question each turned exactly the named rows red.
 *
 * Usage: node tests/test-account-delete-paths.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const JS = path.join(ROOT, 'appWeb', 'public_html', 'js');

let failed = 0;
function ok(label, cond, detail = '') {
    console.log((cond ? '  PASS  ' : '  FAIL  ') + label);
    if (!cond) { failed++; if (detail) console.log('        ' + detail); }
}

/** Live code only: block comments and whole-line / trailing `//` comments removed, line numbers kept. */
function live(text) {
    /* each comment becomes spaces + its own newlines, so line numbers in the result match the file */
    const noBlock = text.replace(/\/\*[\s\S]*?\*\//g, (c) => c.replace(/[^\n]/g, ' '));
    return noBlock.split('\n').map((l) => l.replace(/^\s*\/\/.*$/, '').replace(/(\s)\/\/\s.*$/, '$1')).join('\n');
}

function walk(dir, out = []) {
    for (const ent of fs.readdirSync(dir, { withFileTypes: true })) {
        if (ent.isDirectory()) { if (!['vendor', 'protos', 'node_modules'].includes(ent.name)) walk(path.join(dir, ent.name), out); }
        else if (ent.name.endsWith('.js')) out.push(path.join(dir, ent.name));
    }
    return out;
}
const files = walk(JS).map((abs) => {
    const raw = fs.readFileSync(abs, 'utf8');
    return { rel: path.relative(JS, abs).split(path.sep).join('/'), raw, code: live(raw) };
});
const byRel = (rel) => files.find((f) => f.rel === rel);
ok('the browser scripts were walked', files.length > 50, String(files.length));

/* ---- 1. the methods (4-space-indented class methods) and their bodies ---- */
function methodsOf(code) {
    const out = [];
    const re = /^ {4}(?:async\s+)?([A-Za-z_$][\w$]*)\s*\([^)]*\)\s*\{\s*$/gm;
    let m;
    while ((m = re.exec(code))) {
        if (['if', 'for', 'while', 'switch', 'catch', 'function'].includes(m[1])) continue;
        const open = m.index + m[0].length - 1;
        let depth = 0; let end = -1;
        for (let i = open; i < code.length; i++) {
            if (code[i] === '{') depth++;
            else if (code[i] === '}') { depth--; if (depth === 0) { end = i; break; } }
        }
        if (end > 0) out.push({ name: m[1], start: m.index, bodyStart: open, end });
    }
    return out;
}
const RECORDERS = ['_recordDelete', '_queuePendingDelete'];
const RECV = '(?:setList|favorites|favStore|listStore|favourites)\\??\\.';

/** is `idx` inside the argument list of a deferAccountDelete( call? */
function insideDefer(code, idx) {
    let from = code.lastIndexOf('deferAccountDelete(', idx);
    while (from >= 0) {
        let depth = 0; let i = from + 'deferAccountDelete'.length;
        for (; i < code.length; i++) {
            if (code[i] === '(') depth++;
            else if (code[i] === ')') { depth--; if (depth === 0) break; }
        }
        if (idx > from && idx < i) return true;
        from = code.lastIndexOf('deferAccountDelete(', from - 1);
    }
    return false;
}
/** the written reason of an `@undo-exempt:` comment in the 4 lines above `idx`, or null */
function exemptReason(f, idx) {
    const line = f.code.slice(0, idx).split('\n').length;   /* the live copy keeps line numbers */
    const above = f.raw.split('\n').slice(Math.max(0, line - 5), line).join('\n');
    return (above.match(/@undo-exempt:\s*(\S[^\n*]*)/) || [])[1] || null;
}
/** every place in file `f` where `name` is called (this.name( in its own file; setList./favorites./... anywhere) */
function callSites(f, name, selfFile) {
    const out = [];
    const pats = [new RegExp('(?:^|[^\\w$.])(?:' + RECV + ')' + name + '\\(', 'g')];
    if (selfFile) pats.push(new RegExp('\\bthis\\.' + name + '\\(', 'g'));
    for (const re of pats) {
        let m;
        while ((m = re.exec(f.code))) out.push(m.index + m[0].indexOf(name + '('));
    }
    return out;
}

/* A primitive = a method that records a deletion for the account, or that calls one outside an Undo wrapper
   (repeated until nothing new turns up). A call inside deferAccountDelete(...) or under a written exemption does
   not make its caller a primitive: the caller is then already behind Undo. */
const prims = new Map();   /* name -> {file, ranges:[{file,start,end}]} */
for (const f of files) {
    const ms = methodsOf(f.code);
    const here = new Set();
    let changed = true;
    while (changed) {
        changed = false;
        for (const mm of ms) {
            if (here.has(mm.name)) continue;
            const body = f.code.slice(mm.bodyStart, mm.end);
            const records = RECORDERS.some((r) => callSites(f, r, true).some((idx) => idx > mm.bodyStart && idx < mm.end && !insideDefer(f.code, idx) && !exemptReason(f, idx)));
            let callsPrim = false;
            for (const p of [...here]) {
                for (const idx of callSites(f, p, true)) {
                    if (idx > mm.bodyStart && idx < mm.end && !insideDefer(f.code, idx) && !exemptReason(f, idx)) callsPrim = true;
                }
            }
            if (records || callsPrim) { here.add(mm.name); changed = true; }
        }
    }
    for (const mm of ms) {
        if (!here.has(mm.name)) continue;
        if (!prims.has(mm.name)) prims.set(mm.name, { file: f.rel, ranges: [] });
        prims.get(mm.name).ranges.push({ file: f.rel, start: mm.start, end: mm.end });
    }
}
/* the two recorders themselves are primitives too (a script outside the stores must not call them bare) */
for (const f of files) {
    for (const mm of methodsOf(f.code)) {
        if (!RECORDERS.includes(mm.name)) continue;
        if (!prims.has(mm.name)) prims.set(mm.name, { file: f.rel, ranges: [] });
        prims.get(mm.name).ranges.push({ file: f.rel, start: mm.start, end: mm.end });
    }
}
const primNames = [...prims.keys()];
if (process.env.DEBUG_PRIMS) console.log([...prims].map(([n, d]) => d.file + ':' + n).join('\n'));
ok('the delete primitives were found from the tree (set lists and favourites)',
    ['delete', 'clearAll', 'removeMany', 'remove', '_recordDelete', '_queuePendingDelete'].every((n) => primNames.includes(n)), primNames.join(','));
ok('delete() is the set-list primitive and clearAll()/removeMany() the favourites ones',
    prims.get('delete')?.file === 'modules/setlist.js' && prims.get('clearAll')?.file === 'modules/favorites.js' && prims.get('removeMany')?.file === 'modules/favorites.js');
ok('the screens that call them are NOT primitives themselves (they sit behind Undo)',
    !primNames.some((n) => ['batchRemove', 'initSongPage', 'renderSetListOverview', 'loadFavoritesList'].includes(n)), primNames.join(','));

/* ---- 2 + 3. every call of a primitive ---- */
const rangesIn = (rel) => [...prims.values()].flatMap((p) => p.ranges).filter((r) => r.file === rel);
const exempt = [];
const bad = [];
let calls = 0;
for (const f of files) {
    for (const name of primNames) {
        const def = prims.get(name);
        for (const idx of callSites(f, name, def.file === f.rel)) {
            calls++;
            if (rangesIn(f.rel).some((r) => idx > r.start && idx < r.end)) continue;   /* inside a primitive's own body */
            if (insideDefer(f.code, idx)) continue;                                      /* the commit step of a deferAccountDelete */
            if (exemptReason(f, idx)) { exempt.push(`${f.rel}:${name}`); continue; }
            bad.push(`${f.rel}:${f.code.slice(0, idx).split('\n').length} ${name}()`);
        }
    }
}
ok('every call that deletes a set list or favourite goes through deferAccountDelete (or has a written @undo-exempt reason)', bad.length === 0, bad.join('; '));
ok('the scanner really saw calls (a silent scanner is a broken one)', calls >= 6, String(calls));
const expectedExempt = ['modules/favorites.js:remove', 'modules/settings.js:_queuePendingDelete', 'modules/settings.js:_recordDelete'];
ok('the exemptions are exactly the three known ones (adding one is a deliberate edit of this test)',
    JSON.stringify([...new Set(exempt)].sort()) === JSON.stringify(expectedExempt), [...new Set(exempt)].sort().join(', '));
ok('no exemption comment is written without a reason', !files.some((f) => /@undo-exempt:\s*(\n|\*\/|$)/.test(f.raw)));

/* ---- the questions people are (not) asked ---- */
const sl = byRel('modules/setlist.js');
const fav = byRel('modules/favorites.js');
ok('deleting one set list no longer asks first', !/showConfirm\('Delete this set list\?'/.test(sl.code) && /btn-delete-setlist[\s\S]{0,900}deferAccountDelete\(/.test(sl.code));
ok('removing one favourite (the heart on a song page) no longer asks and goes through Undo', /initSongPage\(\)[\s\S]{0,2600}deferAccountDelete\(/.test(fav.code));
const batchAt = fav.code.indexOf('    batchRemove() {');
const batch = fav.code.slice(batchAt, fav.code.indexOf('\n    }\n', batchAt));
ok('removing several favourites goes through Undo', /deferAccountDelete\(/.test(batch) && /removeMany\(ids\)/.test(batch) && !/showConfirm/.test(batch));
const clearAt = fav.code.indexOf("showConfirm('Remove all favourites?'");
ok('"remove all favourites" STILL asks first, and then offers Undo',
    clearAt > 0 && fav.code.indexOf('deferAccountDelete(', clearAt) > clearAt && fav.code.indexOf('deferAccountDelete(', clearAt) - clearAt < 600);

/* ---- the Recently deleted screen and its API ---- */
ok('set lists offers a Recently deleted screen that calls the three actions', /renderRecentlyDeleted\(\)/.test(sl.code)
    && /action=setlists_deleted/.test(sl.code) && /'setlist_restore'/.test(sl.code) && /'setlist_delete_forever'/.test(sl.code));
ok('signed-out people are told why the screen is empty', /Sign in to see set lists you deleted/.test(sl.code) && /isLoggedIn\?\.\(\)/.test(sl.code));
ok('expired lists are marked "Expired"', /l\.reason === 'expired'/.test(sl.code) && /Expired<\/span>/.test(sl.code));
ok('"Delete for good" asks first through the shared dialog', /Delete for good[\s\S]{0,400}showConfirm|showConfirm\([\s\S]{0,200}Delete this set list for good/.test(sl.code));
ok('restore and delete-for-good branch on the HTTP status and the machine reason word, never the sentence (rule #35)',
    /status === 404 && reason === 'deleted_not_found'/.test(sl.code) && /reason === 'account_writes_off_here'/.test(sl.code) && !/body\??\.error/.test(sl.code.slice(sl.code.indexOf('async _restoreDeleted'))));
ok('restore fetches the new list through the normal sync (which applies the public-domain rule), never from the restore answer', /triggerSetlistSync\(true\)/.test(sl.code));
const yaml = fs.readFileSync(path.join(ROOT, 'appWeb', 'public_html', 'api-docs.yaml'), 'utf8');
for (const a of ['setlists_deleted', 'setlist_restore', 'setlist_delete_forever']) {
    ok(`api-docs.yaml documents ${a}`, new RegExp('/api\\.php\\?action=' + a + ':').test(yaml));
}

if (failed) { console.log(`\n${failed} check(s) failed.`); process.exit(1); }
console.log('\nAll account-delete-path checks passed.');
