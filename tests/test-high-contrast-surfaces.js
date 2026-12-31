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
    const re = new RegExp('(?:^|\\})\\s*' + escaped + '\\s*\\{([^}]*)\\}', 'g');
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

/* Accent-coloured words and icons inside the (now black) admin cards. */
const card = { ...effective, ...tokens(a11y, '[data-ihymns-contrast="high"] .card-admin') };
for (const name of ['--accent-solid', '--accent-text']) {
    check(`${name} inside .card-admin`, resolve(card, card[name]), resolve(card, card['--surface-card']));
}

if (failures > 0) {
    console.error(`${failures} of ${checked} high-contrast pairs fail.`);
    process.exit(1);
}
console.log(`OK: ${checked} high-contrast pairs are readable.`);
