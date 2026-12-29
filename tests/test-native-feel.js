/**
 * tests/test-native-feel.js — keep the web app feeling like an app (#2305, plan phase N1)
 *
 * ELI5: docs/standards/native-feel-web.md lists what makes a web app feel like a
 * phone app (it fills the screen, stays out of the notch and home bar, does not
 * zoom or bounce by accident, has fingertip-sized buttons, respects "reduce
 * motion", installs and runs full-screen). This test checks the parts a machine
 * can check, by reading app.css, admin.css, index.php and manifest.json.
 *
 * NOTHING IS A TYPED FILE LIST OR RULE LIST: every CSS rule is read from the real
 * stylesheet, so a new fixed bar or a new service button is covered the day it
 * is written (CLAUDE.md rule #34).
 *
 * THE RULES (numbers match the standard)
 *   R1  viewport meta: width=device-width + viewport-fit=cover, zoom never disabled
 *   R2  manifest: standalone, start_url, scope, colours, a maskable icon
 *   R3  head: installable-app meta tags, both theme-colour variants, touch icon
 *   R4  every position:fixed rule that sits on a screen edge allows for the
 *       notch / home bar (env(safe-area-inset-*))
 *   R5  fingertip size: every button-like class in the service / set-list
 *       families is at least 44px tall
 *   R6  100vh never alone: a 100vh height also states 100dvh
 *   R7  the page does not bounce or pull-to-refresh by accident (overscroll-behavior)
 *   R8  double-tap zoom off on controls (touch-action: manipulation)
 *   R9  the grey tap flash is handled (-webkit-tap-highlight-color)
 *   R10 one global "reduce motion" block that stops animations and transitions
 *   R11 a global :focus-visible ring exists
 *   R12 a tap gives haptic feedback where the web allows (navigator.vibrate)
 *
 * PENDING: a rule the app does not meet YET is listed in PENDING with the issue
 * that will fix it and a plain reason. A pending rule that now PASSES fails the
 * test ("remove it from PENDING"), so the list can only shrink. Nothing in the
 * service / set-list family may be pending (STRICT_FAMILY).
 *
 * ALLOW (R4 only): a fixed rule that is deliberately not safe-area aware is listed
 * with the reason. An entry that no longer matches a real rule fails the test.
 *
 * MUTATION PROOF: the bottom of this file breaks the input one rule at a time and
 * requires the checker to go red for each (run on every execution).
 *
 *   node tests/test-native-feel.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { stripBlockComments, stripHtmlComments } from './lib/strip-source.js';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const WEB = path.join(ROOT, 'appWeb/public_html');
const read = (p) => fs.readFileSync(path.join(WEB, p), 'utf8');

/* ------------------------------------------------------------------ */
/* Lists with reasons (every entry says WHY).                          */
/* ------------------------------------------------------------------ */

/** Classes in these families are the ones a leader taps mid-service; no pending, no allow. */
const STRICT_FAMILY = /^\.(service-|setlist-end|setlist-note|playlist-bar)/;

/** Button-like endings inside the strict family that must be at least 44px tall. */
const TAPPABLE_SUFFIX = /(-btn|-link|-row|-exit|-switch|-small|-list|-btn-dir)$/;
/** Of those, class names that are only text or containers, not something tapped (reason each). */
const NOT_TAPPABLE = new Map([
    ['.service-list', 'the <ul> that holds the rows; each row (.service-list-row) is the tappable thing'],
    ['.service-ready-row', 'a status line in the Ready for Worship list (name plus Saved / Not saved); it is not a button'],
    ['.playlist-bar-list', 'also carries .playlist-bar-btn in the markup, which sets the 44px height; its own rule only adds width and layout'],
    ['.service-cue-btn-dir', 'a small text label inside .service-cue-btn, which carries the size'],
    ['.service-follow-cue-next', 'plain text line, not a control'],
    ['.service-edge-prompt', 'plain text notice with pointer-events: none'],
    ['.setlist-note-btn.has-note', 'colour state only; the size comes from .setlist-note-btn'],
]);

/** R8: the kinds of control that must not zoom on a quick second tap (#2311). */
const CONTROLS = ['a', 'button', '.btn', 'input', 'select', 'summary'];

/** Rules the app does not meet yet: id -> { issue, reason }. Filled in with real issue numbers. */
const PENDING = {
    R7:  { issue: 2310, reason: 'no overscroll-behavior on html/body, so a pull down on the installed app bounces or reloads' },
    R12: { issue: 2313, reason: 'no navigator.vibrate anywhere; taps on Previous / Next give no haptic tick where the browser allows one' },
};

/** R4: fixed rules not safe-area aware YET: "file selector" -> reason with the issue (every entry must name an issue). */
const ALLOW_FIXED = new Map();

/** R6: 100vh declarations that lack a 100dvh twin YET: "file selector property" -> reason with the issue. */
const PENDING_VH = new Map();

/* ------------------------------------------------------------------ */
/* A small CSS reader (comments removed, nested @media understood).    */
/* ------------------------------------------------------------------ */

/** Returns [{ selectors:[..], decls:{prop:[values]}, body, media:[..] }] for every style rule. */
export function parseCss(source) {
    const css = stripBlockComments(source);
    const rules = [];
    function block(start, media) {
        let i = start;
        while (i < css.length) {
            while (i < css.length && /\s/.test(css[i])) i++;
            if (i >= css.length || css[i] === '}') return i + 1;
            const open = css.indexOf('{', i);
            if (open < 0) return css.length;
            const head = css.slice(i, open).trim();
            if (head.startsWith('@')) {
                const nested = /^@(media|supports|layer|container)\b/.test(head);
                if (nested) { i = block(open + 1, [...media, head]); continue; }
                // @keyframes, @font-face, @page …: skip the whole braced body.
                let depth = 1, j = open + 1;
                while (j < css.length && depth) { if (css[j] === '{') depth++; else if (css[j] === '}') depth--; j++; }
                i = j; continue;
            }
            const close = css.indexOf('}', open);
            if (close < 0) return css.length;
            const body = css.slice(open + 1, close);
            const decls = {};
            for (const d of body.split(';')) {
                const k = d.indexOf(':');
                if (k < 0) continue;
                const prop = d.slice(0, k).trim().toLowerCase();
                const val = d.slice(k + 1).trim();
                if (prop) (decls[prop] ||= []).push(val);
            }
            rules.push({ selectors: head.split(',').map((s) => s.trim()).filter(Boolean), decls, body, media });
            i = close + 1;
        }
        return i;
    }
    block(0, []);
    return rules;
}

const px = (v) => {
    const m = /^(-?\d*\.?\d+)(px|rem|em)$/.exec(String(v).trim());
    return m ? (m[2] === 'px' ? parseFloat(m[1]) : parseFloat(m[1]) * 16) : null;
};
const lastCompound = (sel) => sel.trim().split(/\s+/).pop();

/* ------------------------------------------------------------------ */
/* The checker: pure, takes the sources, returns plain-English problems */
/* ------------------------------------------------------------------ */

export function runChecks(src, { allowFixed = ALLOW_FIXED, pendingVh = PENDING_VH } = {}) {
    const out = [];       // problems
    const passed = {};    // ruleId -> true when the rule is genuinely met
    const bad = (id, msg) => { out.push(`${id}: ${msg}`); };

    const appRules = parseCss(src.appCss);
    const adminRules = parseCss(src.adminCss);

    // R1 viewport
    {
        const html = stripHtmlComments(src.indexPhp);
        const m = /<meta\s+name="viewport"\s+content="([^"]*)"/i.exec(html);
        if (!m) bad('R1', 'index.php has no viewport meta tag');
        else {
            const c = m[1];
            if (!/width=device-width/.test(c)) bad('R1', 'viewport lacks width=device-width');
            if (!/viewport-fit=cover/.test(c)) bad('R1', 'viewport lacks viewport-fit=cover (safe-area insets stay 0 without it)');
            if (/user-scalable\s*=\s*(no|0)/i.test(c)) bad('R1', 'viewport turns pinch-zoom off (blocks low-vision users; stop accidental zoom with touch-action instead)');
            const mx = /maximum-scale\s*=\s*([\d.]+)/i.exec(c);
            if (mx && parseFloat(mx[1]) < 5) bad('R1', `viewport caps zoom at ${mx[1]} (must allow at least 5)`);
        }
    }

    // R2 manifest
    {
        let mf = null;
        try { mf = JSON.parse(src.manifest); } catch { bad('R2', 'manifest.json is not valid JSON'); }
        if (mf) {
            if (mf.display !== 'standalone') bad('R2', 'manifest display is not "standalone"');
            if (!Array.isArray(mf.display_override) || !mf.display_override.includes('standalone')) bad('R2', 'manifest display_override does not fall back to "standalone"');
            for (const k of ['start_url', 'scope', 'theme_color', 'background_color', 'name', 'short_name']) {
                if (!mf[k]) bad('R2', `manifest is missing ${k}`);
            }
            const icons = Array.isArray(mf.icons) ? mf.icons : [];
            const maskable = icons.filter((i) => /maskable/.test(i.purpose || '') && /(\d+)x\1/.test(i.sizes || '') && parseInt(i.sizes, 10) >= 192);
            if (!maskable.length) bad('R2', 'manifest has no maskable icon of at least 192x192 (Android crops a plain icon into a white-bordered square)');
        }
    }

    // R3 head tags
    {
        const html = stripHtmlComments(src.indexPhp);
        if (!/<meta\s+name="mobile-web-app-capable"\s+content="yes"/i.test(html)) bad('R3', 'missing <meta name="mobile-web-app-capable">');
        if (!/<meta\s+name="apple-mobile-web-app-capable"\s+content="yes"/i.test(html)) bad('R3', 'missing <meta name="apple-mobile-web-app-capable"> (iOS home-screen app)');
        if (!/<link\s+rel="apple-touch-icon"/i.test(html)) bad('R3', 'missing apple-touch-icon link');
        if (!/<meta\s+name="theme-color"[^>]*prefers-color-scheme:\s*light/i.test(html) || !/<meta\s+name="theme-color"[^>]*prefers-color-scheme:\s*dark/i.test(html)) bad('R3', 'theme-color meta must exist for both light and dark');
        if (!/<link\s+rel="manifest"/i.test(html)) bad('R3', 'missing manifest link');
    }

    // R4 fixed rules on a screen edge allow for the notch / home bar
    const seenAllow = new Set();
    for (const [file, rules] of [['app.css', appRules], ['admin.css', adminRules]]) {
        // A selector may be split over several rules (a phone-only block adds the
        // safe-area padding), so judge each selector across ALL its rules.
        const bySel = new Map(); // selector -> { fixedEdge, safe }
        for (const r of rules) {
            const isFixed = (r.decls.position || []).at(-1) === 'fixed' && ['top', 'bottom', 'left', 'right', 'inset'].some((p) => r.decls[p]);
            const safe = /env\(\s*safe-area-inset/.test(r.body);
            for (const sel of r.selectors) {
                const e = bySel.get(sel) || { fixedEdge: false, safe: false };
                e.fixedEdge ||= isFixed; e.safe ||= safe;
                bySel.set(sel, e);
            }
        }
        for (const [sel, e] of bySel) {
            if (!e.fixedEdge || e.safe) continue;
            const key = `${file} ${sel}`;
            if (allowFixed.has(key)) { seenAllow.add(key); continue; }
            bad('R4', `${key} is position:fixed on a screen edge with no env(safe-area-inset-*)`);
        }
    }
    for (const k of allowFixed.keys()) if (!seenAllow.has(k)) bad('R4', `ALLOW_FIXED entry "${k}" no longer matches a real unsafe rule: remove it`);

    // R5 fingertip size in the strict family
    {
        const families = new Map(); // class -> max min-height seen
        for (const r of appRules) {
            for (const sel of r.selectors) {
                const comp = lastCompound(sel);
                if (!STRICT_FAMILY.test(comp)) continue;
                const cls = comp.replace(/::?[\w-]+(\(.*\))?$/, '');
                const mh = (r.decls['min-height'] || []).map(px).filter((x) => x != null);
                families.set(cls, Math.max(families.get(cls) ?? 0, ...mh, 0));
            }
        }
        const tapped = [...families.keys()].filter((c) => /^\.[\w-]+$/.test(c) && TAPPABLE_SUFFIX.test(c));
        if (!tapped.length) bad('R5', 'no tappable service / set-list classes found: the family pattern no longer matches anything');
        for (const cls of tapped) {
            if (NOT_TAPPABLE.has(cls)) continue;
            if (families.get(cls) < 44) bad('R5', `${cls} is smaller than 44px tall (min-height ${families.get(cls)}px)`);
        }
        for (const k of NOT_TAPPABLE.keys()) {
            if (!families.has(k) && !k.includes('.', 1)) bad('R5', `NOT_TAPPABLE entry "${k}" no longer exists in app.css: remove it`);
        }
    }

    // R6 100vh needs a 100dvh twin in the same rule
    {
        const seenVh = new Set();
        for (const [file, rules] of [['app.css', appRules], ['admin.css', adminRules]]) {
            for (const r of rules) {
                for (const [prop, vals] of Object.entries(r.decls)) {
                    if (!/^(min-|max-)?height$/.test(prop)) continue;
                    if (!vals.some((v) => /\b100vh\b/.test(v))) continue;
                    if (vals.some((v) => /\b100dvh\b/.test(v))) continue;
                    for (const sel of r.selectors) {
                        const key = `${file} ${sel} ${prop}`;
                        if (pendingVh.has(key)) { seenVh.add(key); continue; }
                        bad('R6', `${key} uses 100vh with no 100dvh line after it (phone toolbars make 100vh too tall)`);
                    }
                }
            }
        }
        for (const k of pendingVh.keys()) if (!seenVh.has(k)) bad('R6', `PENDING_VH entry "${k}" no longer matches a 100vh rule: remove it`);
    }

    // Rules that may be pending: compute whether each is really met.
    const topRule = (re) => appRules.filter((r) => r.selectors.some((s) => re.test(s)));
    passed.R7 = topRule(/^(html|body|:root)$/).some((r) => (r.decls['overscroll-behavior'] || r.decls['overscroll-behavior-y'] || []).some((v) => /\b(none|contain)\b/.test(v)));
    // R8: every kind of control stops double-tap zoom, on all screen sizes; the words stay pinch-zoomable.
    {
        const set = new Set(appRules.filter((r) => !r.media.length && (r.decls['touch-action'] || []).includes('manipulation')).flatMap((r) => r.selectors));
        for (const sel of CONTROLS) if (!set.has(sel)) bad('R8', `${sel} has no touch-action: manipulation (a quick second tap can zoom the page)`);
        for (const sel of set) if (/^(\*|html|body|:root)$|lyric/.test(sel)) bad('R8', `${sel} sets touch-action: manipulation: never on the page or the lyric text`);
    }
    // R9: no grey tap flash, but every tap still shows a pressed look; the app's own bars cannot be text-selected.
    {
        const plain = appRules.filter((r) => !r.media.length);
        const having = (prop, re) => new Set(plain.filter((r) => (r.decls[prop] || []).some((v) => re.test(v))).flatMap((r) => r.selectors));
        const clear = having('-webkit-tap-highlight-color', /^transparent$/);
        const pressed = new Set(plain.filter((r) => ['opacity', 'filter', 'transform'].some((p) => r.decls[p])).flatMap((r) => r.selectors));
        for (const t of ['a', 'button', '.btn']) {
            if (!clear.has(t)) bad('R9', `${t} has no -webkit-tap-highlight-color: transparent`);
            if (!pressed.has(`:where(${t}):active`)) bad('R9', `${t} has no :where(${t}):active pressed look (a tap must still be visibly answered)`);
        }
        const noSelect = having('user-select', /^none$/), noSelectWk = having('-webkit-user-select', /^none$/), noCallout = having('-webkit-touch-callout', /^none$/);
        const textAgain = having('user-select', /^text$/);
        // The bars come from the stylesheet: header, footer, the two banners made in script, and every fixed service / set-list piece.
        const bars = new Set(['.app-header', '.app-footer', '#service-follow-banner', '#live-follow-banner']);
        for (const r of appRules) if ((r.decls.position || []).at(-1) === 'fixed') for (const sel of r.selectors) if (STRICT_FAMILY.test(sel)) bars.add(sel);
        if (bars.size < 8) bad('R9', `only ${bars.size} bars found: the reader has stopped matching`);
        for (const sel of bars) {
            if (!noSelect.has(sel) || !noSelectWk.has(sel) || !noCallout.has(sel)) bad('R9', `${sel} can be text-selected or shows the long-press menu`);
            for (const field of ['input', 'textarea']) if (!textAgain.has(`${sel} ${field}`)) bad('R9', `${sel} ${field} does not give text selection back to a form field`);
        }
        for (const sel of noSelect) if (/^(\*|html|body|:root)$/.test(sel)) bad('R9', `${sel} turns text selection off for the whole page`);
        // iOS applies :active only where something listens for touches.
        for (const [file, text] of [['js/app.js', src.appJs], ['manage/includes/admin-footer.php', src.adminFooter]]) {
            if (!/addEventListener\(\s*'touchstart',\s*\(\)\s*=>\s*\{\},\s*\{\s*passive:\s*true\s*\}\s*\)/.test(stripBlockComments(text))) bad('R9', `${file} has no touchstart listener, so iOS never shows the pressed look`);
        }
    }
    passed.R12 = src.jsFiles.some((t) => /navigator\.vibrate\s*\(/.test(stripBlockComments(t)));

    // R10 / R11 are always required
    {
        const reduce = appRules.some((r) => r.media.some((m) => /prefers-reduced-motion:\s*reduce/.test(m))
            && r.selectors.some((s) => s === '*' || s === '*::before')
            && (r.decls['animation-duration'] || []).length && (r.decls['transition-duration'] || []).length);
        if (!reduce) bad('R10', 'no global @media (prefers-reduced-motion: reduce) block setting animation-duration and transition-duration on *');
        if (!appRules.some((r) => r.selectors.includes(':focus-visible') && (r.decls.outline || r.decls['outline-width'] || r.decls['box-shadow'] || []).length)) bad('R11', 'no global :focus-visible ring');
    }

    for (const id of Object.keys(PENDING)) {
        if (passed[id]) bad(id, 'now met, but still listed in PENDING: remove it so the rule is enforced');
        else if (!PENDING[id].issue) bad(id, 'PENDING entry has no issue number');
        else if (!PENDING[id].reason) bad(id, 'PENDING entry has no reason');
    }
    for (const id of ['R7', 'R12']) {
        if (!passed[id] && !PENDING[id]) bad(id, 'not met and not listed in PENDING with an issue');
    }
    // Nothing in the strict family may sit in an allow list.
    for (const [k, why] of [...ALLOW_FIXED, ...PENDING_VH]) {
        if (!/#\d+/.test(why)) bad('R4/R6', `"${k}" is allow-listed without an issue number`);
        if (STRICT_FAMILY.test(k.split(' ')[1] || '')) bad('R4/R6', `"${k}" is in the strict service / set-list family and may not be allow-listed`);
    }
    return out;
}

/* ------------------------------------------------------------------ */
/* Load the real files and run                                         */
/* ------------------------------------------------------------------ */

function walkJs(dir, acc = []) {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        const p = path.join(dir, e.name);
        if (e.isDirectory()) { if (e.name !== 'vendor') walkJs(p, acc); } else if (e.name.endsWith('.js')) acc.push(fs.readFileSync(p, 'utf8'));
    }
    return acc;
}

const real = {
    appCss: read('css/app.css'),
    adminCss: read('css/admin.css'),
    indexPhp: read('index.php'),
    manifest: read('manifest.json'),
    jsFiles: walkJs(path.join(WEB, 'js')),
    appJs: read('js/app.js'),
    adminFooter: read('manage/includes/admin-footer.php'),
};

let failures = 0, passes = 0;
const ok = (m) => { passes++; console.log('  ok    ' + m); };
const no = (m) => { failures++; console.log('  FAIL  ' + m); };

const problems = runChecks(real);
if (problems.length) problems.forEach((p) => no(p)); else ok('every native-feel rule is met or pending with an issue');

/* The pop-up is placed by script, so it must measure from the inset layer, not from the screen (#2308). */
{
    const js = read('js/modules/song-markup.js');
    const from = js.indexOf('function positionPopover(');
    const to = js.indexOf('\nfunction ', from + 10);
    const place = new Function('window', `${js.slice(from, to)}; return positionPopover;`)({ innerWidth: 390, innerHeight: 844 });
    const box = { style: {} };
    // A phone with a 47px notch and a 34px home bar: the layer covers only the part between them.
    const layer = { querySelector: () => box, getBoundingClientRect: () => ({ left: 0, top: 47, width: 390, height: 763 }) };
    place(layer, { getBoundingClientRect: () => ({ left: 40, top: 100, bottom: 120 }) });
    if (box.style.top === '81px' && box.style.left === '40px') ok('song pop-up is placed below its line, measured from the inset layer');
    else no(`song pop-up placed at ${box.style.top} / ${box.style.left}, expected 81px / 40px`);
    place(layer, { getBoundingClientRect: () => ({ left: 40, top: 30, bottom: 800 }) });
    if (box.style.top === '8px') ok('song pop-up with no room stays 8px inside the inset layer');
    else no(`song pop-up with no room placed at ${box.style.top}, expected 8px`);
}

/* ---- R4 proof for every safe fixed bar: take its inset away and the checker must notice ---- */
{
    const safe = [];
    for (const r of parseCss(real.appCss)) {
        if ((r.decls.position || []).at(-1) !== 'fixed' || !/env\(\s*safe-area-inset/.test(r.body)) continue;
        safe.push(...r.selectors);
    }
    let missed = 0;
    for (const sel of safe) {
        // Blank the insets in every rule that names this selector (comments removed first, as the checker does).
        const css = stripBlockComments(real.appCss).replace(/([^{}]+)\{([^{}]*)\}/g, (all, head, body) => (
            head.split(',').map((x) => x.trim()).includes(sel) ? `${head}{${body.replace(/env\(\s*safe-area-inset[\w-]*(\s*,\s*[\d.a-z]+)?\s*\)/g, '0px')}}` : all));
        if (!runChecks({ ...real, appCss: css }).some((p) => p.includes(`app.css ${sel} is position:fixed`))) { missed++; no(`mutation NOT caught: inset removed from ${sel}`); }
    }
    if (safe.length >= 10 && !missed) ok(`mutation caught: inset removed from each of ${safe.length} safe fixed selectors`);
    else if (safe.length < 10) no(`only ${safe.length} safe fixed selectors found: the reader has stopped matching`);
    if (runChecks(real, { allowFixed: new Map([['app.css .gone-bar', 'gap, #1']]) }).some((p) => /no longer matches/.test(p))) ok('mutation caught: stale ALLOW_FIXED entry');
    else no('mutation NOT caught: stale ALLOW_FIXED entry');
}

/* ---- R6 proof for every dvh line: delete it and the checker must notice ---- */
{
    let n = 0, missed = 0;
    for (const key of ['appCss', 'adminCss']) {
        const css = stripBlockComments(real[key]);
        for (const m of css.matchAll(/(min-|max-)?height\s*:[^;{}]*\b100dvh\b[^;{}]*;/g)) {
            const cut = css.slice(0, m.index) + css.slice(m.index + m[0].length);
            n++;
            if (!runChecks({ ...real, [key]: cut }).some((p) => p.startsWith('R6'))) { missed++; no(`mutation NOT caught: removed "${m[0].replace(/\s+/g, ' ')}" from ${key}`); }
        }
    }
    if (n >= 8 && !missed) ok(`mutation caught: each of ${n} 100dvh lines removed`);
    else if (n < 8) no(`only ${n} 100dvh lines found, expected at least 8`);
    if (runChecks(real, { pendingVh: new Map([['app.css .gone height', 'gap, #1']]) }).some((p) => /PENDING_VH entry/.test(p))) ok('mutation caught: stale PENDING_VH entry');
    else no('mutation NOT caught: stale PENDING_VH entry');
}

/* ---- mutation proof: break one thing, the checker must go red ---- */
const mutations = [
    ['R1 viewport-fit removed', (s) => ({ ...s, indexPhp: s.indexPhp.replace('viewport-fit=cover', '') }), /R1/],
    ['R1 pinch-zoom disabled', (s) => ({ ...s, indexPhp: s.indexPhp.replace('viewport-fit=cover', 'viewport-fit=cover, user-scalable=no') }), /R1/],
    ['R2 display changed', (s) => ({ ...s, manifest: s.manifest.replace('"display": "standalone"', '"display": "browser"') }), /R2/],
    ['R2 maskable icons removed', (s) => ({ ...s, manifest: s.manifest.replaceAll('maskable', 'any') }), /R2/],
    ['R3 apple-touch-icon removed', (s) => ({ ...s, indexPhp: s.indexPhp.replace('rel="apple-touch-icon"', 'rel="x-touch-icon"') }), /R3/],
    ['R4 new unsafe fixed bar', (s) => ({ ...s, appCss: s.appCss + '\n.service-new-bar { position: fixed; bottom: 0; left: 0; }\n' }), /R4/],
    ['R4 safe-area dropped from the service strip', (s) => ({ ...s, appCss: s.appCss.replace(/(\.service-strip \{[^}]*?)top: calc\(var\(--header-height\) \+ env\(safe-area-inset-top, 0px\)\);/, '$1top: var(--header-height);') }), /R4/],
    ['R5 service button shrunk', (s) => ({ ...s, appCss: s.appCss.replace(/(\.service-strip-btn \{[^}]*?)min-height: 44px;/, '$1min-height: 30px;') }), /R5/],
    ['R5 new small tappable', (s) => ({ ...s, appCss: s.appCss + '\n.service-new-btn { min-height: 20px; }\n' }), /R5/],
    ['R6 new 100vh', (s) => ({ ...s, appCss: s.appCss + '\n.some-overlay { max-height: 100vh; }\n' }), /R6/],
    ['R7 stale pending (now met)', (s) => ({ ...s, appCss: s.appCss + '\nbody { overscroll-behavior-y: none; }\n' }), /R7.*now met/],
    ['R12 stale pending (now met)', (s) => ({ ...s, jsFiles: [...s.jsFiles, 'navigator.vibrate(10);'] }), /R12.*now met/],
    ...CONTROLS.map((c) => [`R8 ${c} left out`, (s) => ({ ...s, appCss: s.appCss.replace(/\/\* controls \(#2311\) \*\/\n[^{]*\{/, (m) => m.split('\n').map((l) => (l.trim().replace(/[,{ ]+$/, '') === c ? (l.includes('{') ? '.gone-control {' : '.gone-control,') : l)).join('\n')) }), new RegExp(`R8: ${c.replace('.', '\\.')} has no`)]),
    ['R8 manipulation put on the lyrics', (s) => ({ ...s, appCss: s.appCss + '\n.lyric-line { touch-action: manipulation; }\n' }), /R8.*lyric/],
    ['R9 tap colour removed', (s) => ({ ...s, appCss: s.appCss.replace('-webkit-tap-highlight-color: transparent', '-webkit-tap-highlight-color: grey') }), /R9.*tap-highlight/],
    ['R9 pressed look removed', (s) => ({ ...s, appCss: s.appCss.replace(':where(button):active', ':where(button):hover') }), /R9: button has no/],
    ['R9 a bar made selectable', (s) => ({ ...s, appCss: s.appCss.replace(/\.playlist-bar,(\n\.service-strip,)/, '.gone-bar,$1') }), /R9: \.playlist-bar can be/],
    ['R9 a new fixed service bar not covered', (s) => ({ ...s, appCss: s.appCss + '\n.service-new-strip { position: fixed; top: env(safe-area-inset-top, 0px); }\n' }), /R9: \.service-new-strip/],
    ['R9 form field left unselectable', (s) => ({ ...s, appCss: s.appCss.replace('.setlist-end-screen textarea', '.gone textarea') }), /R9: \.setlist-end-screen textarea/],
    ['R9 selection off for the whole page', (s) => ({ ...s, appCss: s.appCss + '\nbody { user-select: none; }\n' }), /R9: body turns/],
    ['R9 iOS touch listener removed (site)', (s) => ({ ...s, appJs: s.appJs.replace("addEventListener('touchstart', () => {}", "addEventListener('touchend', () => {}") }), /R9: js\/app\.js/],
    ['R9 iOS touch listener removed (admin)', (s) => ({ ...s, adminFooter: s.adminFooter.replace("addEventListener('touchstart', () => {}", "addEventListener('touchend', () => {}") }), /R9: manage/],
    ['R10 reduce-motion block removed', (s) => ({ ...s, appCss: s.appCss.replaceAll('prefers-reduced-motion: reduce', 'prefers-reduced-motion: no-preference') }), /R10/],
    ['R11 focus ring removed', (s) => ({ ...s, appCss: s.appCss.replaceAll(':focus-visible', '.never-focus-visible') }), /R11/],
];
for (const [name, mutate, expect] of mutations) {
    const found = runChecks(mutate(real));
    if (found.some((p) => expect.test(p))) ok(`mutation caught: ${name}`);
    else no(`mutation NOT caught: ${name} (got ${found.length ? found.join(' | ') : 'no problems'})`);
}

console.log(`\n${passes} passed, ${failures} failed`);
process.exit(failures ? 1 : 0);
