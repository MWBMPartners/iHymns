/**
 * tests/test-editor-v1-autosave-policy.js — the legacy song editor follows the save rules (#2287, #2288, plan P10)
 *
 * ELI5: the old song editor (editor.js, reached with ?legacy=1) used to save by itself 3 seconds after
 * every change. Now it saves only when someone presses Save or Ctrl+S, unless an admin switched auto-save
 * on, and even then it never auto-saves a song that could create a tune, publisher or new song. It also
 * uses the shared dialogs and the shared time formatter instead of the browser's own boxes.
 *
 * HOW IT WORKS: everything is derived from the tree. The real functions are cut out of editor.js and run
 * (a truth table over the policy and the holdbacks); the rest are source checks on comment-stripped code.
 *
 * Mutation log (each was broken, the named checks went red, then restored):
 *   1. put back `var _autoSaveDelayMs = 3000` and use it       -> "no fixed 3-second timer"
 *   2. remove the `if (!policy.autoSave) return` line            -> "auto-save off: scheduleAutoSave returns before any timer"
 *   3. drop the /^song-/ draft-id test in isHeldBackFromAutoSave -> "a never-saved (draft id) song is held back"
 *   4. add a native confirm('x') call to editor.js               -> "no native confirm()/alert() calls"
 *   5. make init() add warnBeforeUnload unconditionally          -> "leave-page warning only as a fallback"
 *   6. restore lastSaveTime.toLocaleTimeString()                 -> "no raw toLocale*String"
 *
 *   node tests/test-editor-v1-autosave-policy.js
 */
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import { stripBlockComments, stripHtmlComments } from './lib/strip-source.js';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PUB = path.join(ROOT, 'appWeb', 'public_html');
const read = (rel) => fs.readFileSync(path.join(PUB, rel), 'utf8');

let pass = 0, fail = 0;
const check = (label, cond, detail = '') => {
    if (cond) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error('FAIL: ' + label + (detail ? ' — ' + detail : '')); }
};

const codeOnly = (src) => stripBlockComments(stripHtmlComments(src, ' '), ' ').split('\n').map((l) => {
    const t = l.trimStart();
    return t.startsWith('//') ? '' : l.replace(/\s\/\/ .*$/, '');
}).join('\n');

const raw = read('manage/editor/editor.js');
const code = codeOnly(raw);
const indexCode = codeOnly(read('manage/editor/index.php'));

/** Cut `function name(...) { ... }` out of source by brace matching. */
function extractFn(src, name) {
    const start = src.indexOf('function ' + name + '(');
    if (start < 0) return null;
    const open = src.indexOf('{', start);
    let depth = 0;
    for (let i = open; i < src.length; i++) {
        if (src[i] === '{') depth++;
        else if (src[i] === '}') { depth--; if (depth === 0) return src.slice(start, i + 1); }
    }
    return null;
}

/* ---- 1. no native dialogs ------------------------------------------------ */
const nativeCall = /(^|[^\w$.])(?:window\.)?(confirm|alert)\s*\(/g;
const found = [];
for (const m of code.matchAll(nativeCall)) found.push(m[2]);
check('no native confirm()/alert() calls', found.length === 0, found.join(','));
check('the five old confirm sites use the shared dialog (askConfirm)', (code.match(/askConfirm\(/g) || []).length >= 5);
check('askConfirm goes through window.iHymnsConfirm', /window\.iHymnsConfirm\.confirm\(/.test(code));
check('the toast fallback uses the admin toast', /window\.iHymnsToast\.show\(/.test(code));

/* ---- 2. the policy -------------------------------------------------------- */
check('no fixed 3-second timer', !/_autoSaveDelayMs/.test(code) && !/\b3000\b/.test(extractFn(code, 'scheduleAutoSave') || ''));
const sched = extractFn(code, 'scheduleAutoSave') || '';
const iPolicyGate = sched.search(/if\s*\(\s*!policy\.autoSave\s*\)/);
const iTimeout = sched.indexOf('setTimeout(');
check('auto-save off: scheduleAutoSave returns before any timer', iPolicyGate >= 0 && iTimeout > iPolicyGate);
check('the wait comes from the policy', /},\s*policy\.delayMs\s*\)/.test(sched));
check('the timer callback filters songs through the holdbacks', /isHeldBackFromAutoSave/.test(sched));

const ctx = { window: {}, songs: {} };
ctx.findSongById = (id) => ctx.songs[id] || null;
vm.createContext(ctx);
for (const n of ['editorAutoSavePolicy', 'noteRegistryBaseline', 'isHeldBackFromAutoSave']) {
    const f = extractFn(code, n);
    check('function ' + n + ' exists in editor.js', f !== null);
    if (f) vm.runInContext(f, ctx);
}
vm.runInContext('var _registryBaseline = {};', ctx);
const policyOf = (bridge) => { ctx.window.iHymnsEditorV1 = bridge; return vm.runInContext('editorAutoSavePolicy()', ctx); };
check('no bridge → off', policyOf(undefined).autoSave === false);
check('policy autoSave:false → off', policyOf({ policy: { autoSave: false, delayMs: 20000 } }).autoSave === false);
check('policy autoSave:"true" (not boolean) → off', policyOf({ policy: { autoSave: 'true', delayMs: 20000 } }).autoSave === false);
check('policy on keeps the admin wait', JSON.stringify(policyOf({ policy: { autoSave: true, delayMs: 30000 } })) === '{"autoSave":true,"delayMs":30000}');
check('wait is clamped to 10 s at the low end', policyOf({ policy: { autoSave: true, delayMs: 100 } }).delayMs === 10000);
check('wait is clamped to 120 s at the high end', policyOf({ policy: { autoSave: true, delayMs: 9e9 } }).delayMs === 120000);
check('a garbage wait falls back to 15 s', policyOf({ policy: { autoSave: true, delayMs: 'x' } }).delayMs === 15000);

/* ---- 3. holdbacks --------------------------------------------------------- */
ctx.songs = {
    'song-abc1': { id: 'song-abc1', tuneName: '', copyright: '' },
    'MP-1': { id: 'MP-1', tuneName: 'Old Tune', copyright: '© A' },
    'MP-2': { id: 'MP-2', tuneName: 'Same', copyright: '' },
};
const held = (id) => vm.runInContext('isHeldBackFromAutoSave(' + JSON.stringify(id) + ')', ctx);
check('a never-saved (draft id) song is held back', held('song-abc1') === true);
check('an ordinary edited song is not held back', held('MP-1') === false);
vm.runInContext('noteRegistryBaseline(findSongById("MP-1"), "tuneName")', ctx);
ctx.songs['MP-1'].tuneName = 'New Tune';
check('a changed tune name holds the song back', held('MP-1') === true);
ctx.songs['MP-1'].tuneName = 'Old Tune';
check('typing the tune back to its saved value releases it', held('MP-1') === false);
vm.runInContext('noteRegistryBaseline(findSongById("MP-1"), "copyright")', ctx);
ctx.songs['MP-1'].copyright = '© B';
check('changed copyright text holds the song back', held('MP-1') === true);
vm.runInContext('noteRegistryBaseline(findSongById("MP-2"), "title")', ctx);
check('other fields never set a holdback', held('MP-2') === false);
check('the baseline keeps the FIRST value only', (() => {
    vm.runInContext('noteRegistryBaseline(findSongById("MP-1"), "copyright")', ctx); // second call, value now © B
    ctx.songs['MP-1'].copyright = '© A';
    return held('MP-1') === false;
})());
check('a save clears the baseline (both save paths)', (code.match(/delete _registryBaseline\[id\]/g) || []).length >= 2);
check('the metadata handler records the baseline before overwriting', /noteRegistryBaseline\(song, field\.key\);[\s\S]{0,200}song\[field\.key\]\s*=/.test(code));

/* ---- 4. unsaved source and Ctrl+S ----------------------------------------- */
const reg = extractFn(code, 'registerEditorUnsavedSource') || '';
check('registers a source of kind "editor" (Ctrl/Cmd+S picks it)', /kind:\s*'editor'/.test(reg) && /registerSource\(/.test(reg));
check('its dirty test is the modified-songs set', /isDirty:\s*function\s*\(\)\s*\{\s*return modifiedSongIds\.size\s*>\s*0/.test(reg));
check('its save() is the manual Save and returns its promise', /save:\s*function\s*\(\)\s*\{\s*return saveSongs\(\)/.test(reg) && /return enqueueSave\(ids\)\.then/.test(extractFn(code, 'saveSongs') || ''));
const initSrc = extractFn(code, 'init') || '';
check('leave-page warning only as a fallback', /if\s*\(\s*!registerEditorUnsavedSource\(\)\s*\)\s*\{\s*window\.addEventListener\('beforeunload', warnBeforeUnload\)/.test(initSrc)
    && (code.match(/addEventListener\('beforeunload'/g) || []).length === 1);

/* The shared Ctrl/Cmd+S rule really picks an editor source (real module). */
{
    const us = await import(path.join(PUB, 'js/modules/unsaved-changes.js'));
    us._resetUnsaved();
    us.registerSource({ id: 'legacy-song-editor', kind: 'editor', isDirty: () => false, save: async () => true, discard() {} });
    const picked = us.pickSaveSource(null);
    check('shared Ctrl/Cmd+S picks the editor source', picked && picked.id === 'legacy-song-editor');
    us._resetUnsaved();
}

/* ---- 5. time formatter and the page bridge --------------------------------- */
check('no raw toLocale*String', !/\.toLocale(?:Date|Time)?String\(/.test(code));
check('the status clock uses the shared formatter', /formatInstantText\(lastSaveTime\.getTime\(\)/.test(code));
check('revision times use the shared formatter', /formatInstantText\(rev\.createdAt\)/.test(code));
const bridgeKeys = new Set([...code.matchAll(/bridge(?:\s*&&\s*bridge)?\.(\w+)/g)].map((m) => m[1]));
const used = [...code.matchAll(/window\.iHymnsEditorV1/g)].length;
check('editor.js reads the page bridge', used >= 2);
const setLine = (indexCode.match(/window\.iHymnsEditorV1\s*=\s*\{([^}]*)\}/) || [])[1] || '';
check('index.php sets policy and formatInstant on the bridge', /policy:\s*readSavePolicy\(document\)/.test(setLine) && /formatInstant:\s*formatInstant/.test(setLine));
check('index.php imports the real shared modules', /from '\/js\/modules\/save-policy\.js/.test(indexCode) && /from '\/js\/utils\/datetime\.js/.test(indexCode));
check('every bridge key editor.js reads is one index.php sets', [...bridgeKeys].every((k) => new RegExp('\\b' + k + '\\s*:').test(setLine)), [...bridgeKeys].join(','));
check('the bridge module sits before the admin footer include', indexCode.indexOf('window.iHymnsEditorV1 =') > 0 && indexCode.indexOf('window.iHymnsEditorV1 =') < indexCode.indexOf("'admin-footer.php'"));

/* ---- 6. allow-lists no longer name this file -------------------------------- */
const nd = fs.readFileSync(path.join(ROOT, 'tests/test-no-native-dialogs.js'), 'utf8');
const ts = fs.readFileSync(path.join(ROOT, 'tests/test-timestamp-render-sites.js'), 'utf8');
check('editor.js is out of the native-dialog PENDING list', !/PENDING = new Set\(\[[^\]]*manage\/editor\/editor\.js/.test(nd));
check('editor.js is out of the timestamp allow-list', !/\['manage\/editor\/editor\.js'/.test(ts));

console.log('\n' + pass + ' passed, ' + fail + ' failed');
process.exit(fail ? 1 : 0);
