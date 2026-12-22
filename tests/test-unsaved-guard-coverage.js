/**
 * iHymns — unsaved-changes markers cover every admin POST form (#2288, plan P5a)
 * ===============================================================================
 * Every `<form method="post">` under appWeb/public_html/manage/ (found from the
 * tree, never a typed list of pages) must say what happens to unsaved work:
 *   - `data-unsaved`                       armed: leaving the page asks first
 *   - `data-unsaved="off"` + a reason      deliberately unarmed (button-only action)
 *   - listed in PENDING below              not marked yet, with the owner-agreed reason
 *
 * PENDING is an allow-list that can only shrink. It holds a count per page. The
 * guard fails when a page has MORE unmarked forms than its count (a new form was
 * added without a marker) and when it has FEWER (a form was marked, so the count
 * must come down). A page not in PENDING must have every form marked.
 *
 * Also checked: `data-draft` only on an armed form, never on the configuration or
 * users pages (plan section 2.3), and `data-unsaved="off"` always has a reason.
 *
 * Comments are blanked before scanning, so a form quoted in a doc-block is ignored.
 *
 * MUTATIONS PROVEN (each made this file fail, then was restored):
 *   1. an unmarked form added to a page not in PENDING       -> "unmarked form" red
 *   2. an unmarked form added to a page with a full allowance -> "more unmarked than allowed" red
 *   3. a PENDING count raised by one                          -> "allow-list can only shrink" red
 *   4. a `data-unsaved="off"` with the reason removed         -> "off needs a reason" red
 *   5. data-draft added to manage/users.php                   -> "no drafts on users" red
 *   6. (P5b) openGuard( call removed from the drawer's Edit path -> "drawer.show() call(s) but only" red
 *      data-draft added to an edit-guard form; guard script tag removed -> red
 *   (run against a scratch copy with UNSAVED_GUARD_MANAGE=<dir>; the repo was never edited for the proof)
 *
 * Usage: node tests/test-unsaved-guard-coverage.js
 *        UNSAVED_GUARD_MANAGE=/path/to/manage node tests/test-unsaved-guard-coverage.js   (mutation runs)
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const MANAGE = process.env.UNSAVED_GUARD_MANAGE
    ? path.resolve(process.env.UNSAVED_GUARD_MANAGE)
    : path.join(ROOT, 'appWeb', 'public_html', 'manage');

let failed = 0;
const ok = (label, cond, detail = '') => {
    console.log((cond ? '  ✅ ' : '  ❌ ') + label);
    if (!cond) { failed++; if (detail) console.log('       ' + detail); }
};

/**
 * Pages still waiting for markers, with how many of their POST forms are unmarked.
 * Each count is reviewed. Only lower a count (after marking the form), never raise one.
 * P5b (musician drawer, tune, publisher and work editors) has landed: what is left is the
 * sign-in form and confirm-only actions (delete, remove, switch off).
 */
const PENDING = {
    'login.php': { count: 1, reason: 'sign-in form: owner-agreed exclusion for this phase' },
    'musicians.php': { count: 2, reason: 'confirm-only action (delete, or add all unregistered credits)' },
    'tunes.php': { count: 1, reason: 'confirm-only action (delete)' },
    'publishers.php': { count: 1, reason: 'confirm-only action (delete)' },
    'works.php': { count: 1, reason: 'confirm-only action (delete)' },
    'catalogues.php': { count: 2, reason: 'confirm-only action (delete or remove), nothing typed to lose' },
    'data-health.php': { count: 1, reason: 'confirm-only action (disconnect fallbacks)' },
    'feature-gating.php': { count: 2, reason: 'confirm-only action (delete or remove)' },
    'gating.php': { count: 1, reason: 'confirm-only action (switch content locking off)' },
    'groups.php': { count: 2, reason: 'confirm-only action (delete or remove)' },
    'licence-types.php': { count: 1, reason: 'confirm-only action (delete)' },
    'my-organisations.php': { count: 2, reason: 'confirm-only action (remove or revoke)' },
    'notifications.php': { count: 1, reason: 'confirm-only action (delete)' },
    'organisations.php': { count: 2, reason: 'confirm-only action (delete or remove member)' },
    'print-templates.php': { count: 1, reason: 'confirm-only action (delete)' },
    'restrictions.php': { count: 1, reason: 'confirm-only action (delete)' },
    'songbooks.php': { count: 4, reason: 'confirm-only action (delete, auto-colour, typed-phrase reassign, cascade delete)' },
    'tiers.php': { count: 1, reason: 'confirm-only action (delete)' },
    'users.php': { count: 1, reason: 'confirm-only action (disable, enable or erase)' },
    'venues.php': { count: 2, reason: 'confirm-only action (delete)' },
    'webhooks.php': { count: 1, reason: 'confirm-only action (delete)' },
};

/** Every .php file under the manage folder, found from the tree. */
function walk(dir, out = []) {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        const p = path.join(dir, e.name);
        if (e.isDirectory()) walk(p, out);
        else if (e.name.endsWith('.php')) out.push(p);
    }
    return out;
}

/** Blank out comments, keeping length and line breaks, so commented-out forms are ignored. */
const blankComments = (s) => s.replace(/<!--[\s\S]*?-->|\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\n]/g, ' '));

/** Classify one opening <form> tag. */
function classify(tag) {
    const offMatch = tag.match(/\sdata-unsaved\s*=\s*"off"/i);
    const reasonMatch = tag.match(/\sdata-unsaved-reason\s*=\s*"([^"]*)"/i);
    const armedMatch = /\sdata-unsaved(?=[\s>\/=]|$)/i.test(tag) && !offMatch;
    if (armedMatch) return { state: 'armed' };
    if (offMatch) return { state: reasonMatch && reasonMatch[1].trim() ? 'off' : 'off-no-reason' };
    return { state: 'unmarked' };
}

/** Form tags with their bodies (up to the next </form>), comments already blanked. */
function formsWithBody(srcWithPhp) {
    /* PHP tags hold a `>` of their own (`?>`), which would end a tag early, so blank them first. */
    const src = srcWithPhp.replace(/<\?[\s\S]*?\?>/g, (m) => m.replace(/[^\n]/g, ' '));
    const out = [];
    const re = /<form\b[^>]*>/gi;
    let m;
    while ((m = re.exec(src))) {
        const end = src.indexOf('</form>', m.index);
        out.push({ tag: m[0], body: src.slice(m.index, end < 0 ? src.length : end) });
    }
    return out;
}
/** A typed-confirmation box: a text input named confirm / confirm_*. Typing in it is not work to keep. */
const TYPED_CONFIRM = /<input\b(?=[^>]*\sname\s*=\s*"confirm(?:_[a-z_]+)?")(?![^>]*\stype\s*=\s*"(?:hidden|submit|checkbox|radio)")[^>]*>/i;
/** A control that submits its own form as soon as it changes: no typed work to lose either. */
const SELF_SUBMIT = /\sonchange\s*=\s*"[^"]*(?:this\.form\.(?:submit|requestSubmit)\()/i;
const confirmProblems = [];

const files = walk(MANAGE).sort();
const perPageUnmarked = {};
let formCount = 0;
const problems = [];

for (const file of files) {
    const rel = path.relative(MANAGE, file).split(path.sep).join('/');
    const raw = fs.readFileSync(file, 'utf8');
    const src = blankComments(raw);
    const tags = (src.match(/<form\b[^>]*>/gi) || []).filter((t) => /method\s*=\s*["']?post["']?/i.test(t));
    for (const { tag, body } of formsWithBody(src)) {
        if (!/method\s*=\s*["']?post["']?/i.test(tag) || classify(tag).state !== 'armed') continue;
        if (TYPED_CONFIRM.test(body)) confirmProblems.push(`${rel}: armed form holds a typed-confirm box (use data-unsaved="off" with a reason)`);
        if (SELF_SUBMIT.test(body)) confirmProblems.push(`${rel}: armed form holds a control that submits itself on change (use data-unsaved="off" with a reason)`);
    }
    for (const tag of tags) {
        formCount++;
        const c = classify(tag);
        if (c.state === 'off-no-reason') problems.push(`${rel}: data-unsaved="off" has no data-unsaved-reason`);
        if (c.state === 'unmarked') perPageUnmarked[rel] = (perPageUnmarked[rel] || 0) + 1;
        if (/\sdata-draft\s*=/i.test(tag)) {
            if (c.state !== 'armed') problems.push(`${rel}: data-draft on a form that is not armed (data-unsaved)`);
            if (/^(configuration|users)\.php$/.test(rel)) problems.push(`${rel}: data-draft is not allowed on this page`);
        }
    }
    if (/\sdata-draft\s*=/i.test(src) && /^(configuration|users)\.php$/.test(rel)) {
        problems.push(`${rel}: contains data-draft`);
    }
}

console.log(`Scanned ${files.length} PHP files and ${formCount} POST forms under manage/.`);

/* 1. Every page with unmarked forms is on PENDING with exactly that count. */
const pages = new Set([...Object.keys(perPageUnmarked), ...Object.keys(PENDING)]);
const unmarkedNotPending = [];
const tooMany = [];
const tooFew = [];
for (const page of [...pages].sort()) {
    const have = perPageUnmarked[page] || 0;
    const allowed = PENDING[page] ? PENDING[page].count : 0;
    if (have > allowed) {
        if (allowed === 0) unmarkedNotPending.push(`${page} has ${have} unmarked POST form(s)`);
        else tooMany.push(`${page}: ${have} unmarked, allowed ${allowed}`);
    }
    if (have < allowed) tooFew.push(`${page}: ${have} unmarked, but PENDING still says ${allowed}: lower the count`);
}
ok('every POST form is marked, or sits in the reviewed PENDING allow-list', unmarkedNotPending.length === 0, unmarkedNotPending.join('\n       '));
ok('no page has more unmarked forms than its PENDING count', tooMany.length === 0, tooMany.join('\n       '));
ok('PENDING can only shrink: no count is higher than the unmarked forms', tooFew.length === 0, tooFew.join('\n       '));

/* 2. PENDING names only pages that exist. */
const missing = Object.keys(PENDING).filter((p) => !fs.existsSync(path.join(MANAGE, p)));
ok('every PENDING entry names a page that exists', missing.length === 0, missing.join(', '));

/* 3. Each PENDING entry carries a reason. */
const noReason = Object.entries(PENDING).filter(([, v]) => !v.reason || !v.reason.trim()).map(([k]) => k);
ok('every PENDING entry has a reason', noReason.length === 0, noReason.join(', '));

/* 4. Markers that are present are well formed. */
ok('every data-unsaved="off" form has a data-unsaved-reason', !problems.some((p) => p.includes('has no data-unsaved-reason')), problems.filter((p) => p.includes('reason')).join('\n       '));
ok('data-draft only on armed forms, never on configuration or users', !problems.some((p) => p.includes('data-draft')), problems.filter((p) => p.includes('data-draft')).join('\n       '));

/* 4b. Typed-confirmation boxes and self-submitting selects are never work to keep (review S6). */
ok('no armed form holds a typed-confirm box or a self-submitting select', confirmProblems.length === 0, confirmProblems.join('\n       '));

/* 5. Every page with drafts is also in the scan (sanity: at least one armed form exists). */
const armedTotal = files.reduce((n, f) => n + (blankComments(fs.readFileSync(f, 'utf8')).match(/<form\b[^>]*\sdata-unsaved(?=[\s>\/=]|$)[^>]*>/gi) || []).length, 0);
ok('at least one form is armed', armedTotal > 0, `armed forms found: ${armedTotal}`);

/* 6. Edit drawers and modals (P5b): forms marked data-edit-guard are re-filled by JavaScript on every open,
      so the page must attach the guard and call it after each fill (it re-takes the baseline and re-keys the draft). */
const guardProblems = [];
let guardForms = 0;
const MODULE = path.join(ROOT, 'appWeb', 'public_html', 'js', 'modules', 'edit-form-guard.js');
for (const file of files) {
    const rel = path.relative(MANAGE, file).split(path.sep).join('/');
    const src = blankComments(fs.readFileSync(file, 'utf8'));
    const tags = (src.match(/<form\b[^>]*\sdata-edit-guard\s*=[^>]*>/gi) || []);
    if (!tags.length) continue;
    if (!/<script\b[^>]*type\s*=\s*"module"[^>]*edit-form-guard\.js/.test(src)) guardProblems.push(`${rel}: does not load js/modules/edit-form-guard.js`);
    /* A page either wraps the call in its own openGuard() helper (count the helper's call sites, not its
       definition or its inner .opened()), or calls guard.opened() directly at each open. */
    const defs = (src.match(/function\s+openGuard\(/g) || []).length;
    const callSites = defs
        ? (src.match(/\bopenGuard\(/g) || []).length - defs
        : (src.match(/\.opened\(/g) || []).length;
    const drawerShows = (src.match(/\bdrawer\.show\(\)/g) || []).length;
    if (callSites < 1) guardProblems.push(`${rel}: never calls opened()/openGuard() after filling the form`);
    if (drawerShows && callSites < drawerShows) guardProblems.push(`${rel}: ${drawerShows} drawer.show() call(s) but only ${callSites} opened()/openGuard() call(s)`);
    for (const tag of tags) {
        guardForms++;
        const id = (tag.match(/\sid\s*=\s*"([^"]+)"/i) || [])[1];
        const scope = (tag.match(/\sdata-edit-guard\s*=\s*"([^"]+)"/i) || [])[1];
        if (classify(tag).state !== 'armed') guardProblems.push(`${rel}: data-edit-guard form is not armed (data-unsaved)`);
        if (/\sdata-draft\s*=/i.test(tag)) guardProblems.push(`${rel}: data-edit-guard form has a fixed data-draft (the key must be set per open)`);
        if (!id) { guardProblems.push(`${rel}: data-edit-guard form has no id`); continue; }
        if (!src.includes(`getElementById('${id}')`)) guardProblems.push(`${rel}: nothing attaches the guard to #${id}`);
        if (!new RegExp(`scope:\\s*'${scope}'`).test(src)) guardProblems.push(`${rel}: no attachEditGuard with scope '${scope}'`);
    }
}
ok('edit drawers and modals attach the guard and call it on every open', guardProblems.length === 0, guardProblems.join('\n       '));
ok('at least one edit-guard form exists (the scan is not empty)', guardForms > 0, `found: ${guardForms}`);
const modSrc = fs.existsSync(MODULE) ? fs.readFileSync(MODULE, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '') : '';
ok('edit-form-guard.js does not import unsaved-changes.js (would load a second registry)', modSrc !== '' && !/import\s[^;]*unsaved-changes\.js/.test(modSrc));

console.log(failed ? `\n${failed} failed` : '\nall passed');
process.exit(failed ? 1 : 0);
