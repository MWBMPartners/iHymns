/**
 * iHymns — Present stays clear of a phone's notch and home bar (#2308)
 *
 * ELI5: the words and buttons keep their own gap AND step past the notch. "Whichever is bigger"
 * (max) is not enough: the gap is then swallowed by the notch and the words touch it.
 *
 *   node tests/test-present-safe-area.js
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
const css = readFileSync(join(root, 'css', 'app.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const js = readFileSync(join(root, 'js', 'modules', 'present-mode.js'), 'utf8');

let passed = 0, failed = 0;
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  PASS  ${label}`); }
    else { failed++; console.log(`  FAIL  ${label}${detail ? ` — ${detail}` : ''}`); }
}

/* Split a shorthand on spaces that are not inside brackets. */
function parts(v) {
    const out = []; let depth = 0, cur = '';
    for (const ch of v.trim()) {
        if (ch === '(') depth++; if (ch === ')') depth--;
        if (ch === ' ' && depth === 0) { if (cur) out.push(cur); cur = ''; } else cur += ch;
    }
    if (cur) out.push(cur);
    return out;
}
const SIDES = ['top', 'right', 'bottom', 'left'];

/* Every `.presentation-overlay {…}` rule, applied in file order, as the browser cascades them. */
const rules = [...css.matchAll(/(?:^|\})\s*\.presentation-overlay\s*\{([^}]*)\}/g)].map((m) => m[1]);
check('there is a .presentation-overlay rule', rules.length > 0);
const pad = {};
for (const body of rules) {
    for (const decl of body.split(';')) {
        const i = decl.indexOf(':'); if (i < 0) continue;
        const prop = decl.slice(0, i).trim(), value = decl.slice(i + 1).replace(/\s+/g, ' ').trim();
        if (prop === 'padding') {
            const p = parts(value);
            const [t, r = t, b = t, l = r] = p;
            Object.assign(pad, { top: t, right: r, bottom: b, left: l });
        } else if (prop.startsWith('padding-')) { pad[prop.slice(8)] = value; }
    }
}
for (const side of SIDES) {
    const v = pad[side] || '';
    check(`overlay padding-${side} adds the ${side} inset to its own gap`,
        new RegExp(`^calc\\(\\s*[1-9][\\d.]*rem \\+ env\\(safe-area-inset-${side}, 0px\\)\\s*\\)$`).test(v), v);
}

const toolbar = (js.match(/class="present-toolbar" style="([^"]*)"/) || [])[1] || '';
for (const side of ['top', 'left']) {
    check(`Countdown/Blank toolbar ${side} adds the ${side} inset`,
        new RegExp(`(^|;)${side}:calc\\(1rem \\+ env\\(safe-area-inset-${side}, 0px\\)\\)(;|$)`).test(toolbar), toolbar);
}

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
