/**
 * tests/test-high-contrast-surfaces.js — High contrast theme: no light
 * background left under white text (#2529).
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: High contrast mode turns the words white. If any box keeps a white
 * background, the words vanish. This reads the real colours from the CSS
 * and checks every background the theme names against white.
 *
 * It also checks the accent colour, Bootstrap's greys, emphasis colours and
 * pale tints, and the places that draw words on those.
 *
 * app.css's `[data-ihymns-theme="high-contrast"]` block names light
 * backgrounds; accessibility.css's `[data-ihymns-contrast="high"]` block
 * (same element, loaded after) forces white text. Every `--*-bg*` and
 * `--surface-*` token is derived from app.css, so a new one is checked too.
 * @link https://www.w3.org/WAI/WCAG22/Understanding/contrast-minimum.html
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');

const css = (f) => fs.readFileSync(path.join(root, 'appWeb', 'public_html', 'css', f), 'utf8')
    .replace(/\/\*[\s\S]*?\*\//g, '');

/** Custom properties declared in the rule whose selector is exactly `selector`. */
function tokens(source, selector) {
    const out = {};
    const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const re = new RegExp('(?<=^|\\})\\s*' + escaped + '\\s*\\{([^}]*)\\}', 'g');
    let m;
    while ((m = re.exec(source)) !== null) {
        for (const d of m[1].matchAll(/(--[\w-]+)\s*:\s*([^;]+);/g)) {
            out[d[1]] = d[2].replace('!important', '').trim();
        }
    }
    return out;
}

function luminance(hex) {
    let h = hex.slice(1);
    if (h.length === 3) h = [...h].map((c) => c + c).join('');
    const [r, g, b] = [0, 2, 4].map((i) => {
        const v = parseInt(h.slice(i, i + 2), 16) / 255;
        return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}
const ratio = (a, b) => {
    const [x, y] = [luminance(a), luminance(b)].sort((p, q) => q - p);
    return (x + 0.05) / (y + 0.05);
};

const theme = tokens(css('app.css'), '[data-ihymns-theme="high-contrast"]');
const a11y = css('accessibility.css');
const effective = { ...theme, ...tokens(a11y, '[data-ihymns-contrast="high"]') };
const resolve = (map, value) => {
    const m = /^var\((--[\w-]+)\)$/.exec(value || '');
    return m ? resolve(map, map[m[1]]) : value;
};

let failures = 0;
let checked = 0;
function check(label, fg, bg) {
    checked++;
    const ok = /^#[0-9a-f]{3,6}$/i.test(fg || '') && /^#[0-9a-f]{3,6}$/i.test(bg || '') && ratio(fg, bg) >= 4.5;
    if (!ok) {
        failures++;
        console.error(`FAIL: ${label}: ${fg} on ${bg}`);
    }
}

const text = resolve(effective, effective['--text-primary']);
const backgrounds = Object.keys(theme).filter((n) => /^--surface-|-bg(-|$)|-btn-(hover|active)$/.test(n));
if (backgrounds.length < 8) {
    console.error(`FAIL: only ${backgrounds.length} background tokens found in app.css`);
    process.exit(1);
}
for (const name of backgrounds) {
    check(`white text on ${name}`, text, resolve(effective, effective[name]));
}

/* The words and pale boxes that come from the accent and from Bootstrap's
   light values (data-bs-theme stays "light" in this mode). Bootstrap is not in
   the repository, so a token this file does not override has no value here and
   fails, which is what we want. */
/** A selector list split at its commas, but not at the commas inside :is(). */
function selectorList(list) {
    const out = [''];
    let depth = 0;
    for (const ch of list) {
        if (ch === '(') depth++;
        if (ch === ')') depth--;
        if (ch === ',' && depth === 0) out.push('');
        else out[out.length - 1] += ch;
    }
    return out.map((x) => x.trim().replace(/\s+/g, ' '));
}
const sheet = [...a11y.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map((m) => [selectorList(m[1]), m[2]]);
/** The last value accessibility.css gives `prop` for this High contrast selector. */
function decl(selector, prop) {
    let found;
    for (const [selectors, body] of sheet) {
        if (!selectors.includes('[data-ihymns-contrast="high"] ' + selector)) continue;
        for (const d of body.matchAll(/(?:^|;)\s*([\w-]+)\s*:\s*([^;]+)/g)) {
            if (d[1] === prop) found = d[2].replace('!important', '').trim();
        }
    }
    return resolve(effective, found);
}
const token = (name) => {
    const v = resolve(effective, effective[name]);
    const rgb = /^(\d+),\s*(\d+),\s*(\d+)$/.exec(v || '');
    return rgb ? '#' + rgb.slice(1).map((n) => Number(n).toString(16).padStart(2, '0')).join('') : v;
};

const black = '#000';
const chorusBg = token('--lyric-chorus-bg');

/* Words drawn straight on the page, a card or a chorus box (chords, home
   icons and the verified tick all take --accent-solid). */
const words = ['--accent-solid', '--accent-text', '--bs-secondary-color', '--bs-secondary-color-rgb',
    '--bs-tertiary-color', '--bs-tertiary-color-rgb', '--bs-body-color-rgb', '--bs-emphasis-color-rgb',
    ...['primary', 'secondary', 'success', 'danger', 'warning', 'info', 'light', 'dark'].map((c) => `--bs-${c}-text-emphasis`)];
for (const name of words) {
    check(`${name} on black`, token(name), black);
    check(`${name} on a chorus box`, token(name), chorusBg);
}

/* Boxes Bootstrap paints pale: highlighted lines, toasts, bg-body-tertiary. */
for (const name of ['--bs-body-bg-rgb', '--bs-secondary-bg-rgb', '--bs-tertiary-bg-rgb',
    ...['primary', 'secondary', 'success', 'danger', 'warning', 'info', 'light', 'dark'].map((c) => `--bs-${c}-bg-subtle`)]) {
    check(`white text on ${name}`, text, token(name));
}

check('chorus label', decl('.lyric-chorus .lyric-label', 'color'), token('--lyric-chorus-border'));
check('refrain label', decl('.lyric-refrain .lyric-label', 'color'), token('--lyric-chorus-border'));
check('white text on .bg-light', decl('.bg-light', 'color'), decl('.bg-light', 'background-color'));
check('.text-dark on black', decl('.text-dark:not([class*="bg-"])', 'color'), black);
for (const c of ['success', 'danger']) {
    check(`.text-${c} on a chorus box`, decl(`.text-${c}:not([class*="bg-"])`, 'color'), chorusBg);
}
for (const s of ['.hero-title', '.text-gradient', '.stat-card .stat-number', '.login-card h1',
    '.setup-card h1', '.navbar-admin .navbar-brand', '.navbar-editor .navbar-brand']) {
    check(`${s} on black`, decl(s, '-webkit-text-fill-color'), black);
}
check('scroll-to-top arrow', decl('.scroll-to-top-btn', 'color'), decl('.scroll-to-top-btn', 'background'));
check('install banner', decl('.pwa-install-banner', 'color'), decl('.pwa-install-banner', 'background'));
check('icon inside a hovered button', decl('.btn:hover :is(i, small, span:not(.badge))', 'color'), '#fff');
check('icon inside a primary button', decl(':is(.btn-primary, .btn-success) :is(i, small, span:not(.badge))', 'color'), '#ffff00');
checked++;
if (!String(decl('.accordion-button::after', 'filter')).includes('invert(1)')) {
    failures++;
    console.error('FAIL: the accordion arrow stays dark on black');
}

if (failures > 0) {
    console.error(`${failures} of ${checked} high-contrast pairs fail.`);
    process.exit(1);
}
console.log(`OK: ${checked} high-contrast pairs are readable.`);
