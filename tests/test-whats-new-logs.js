/**
 * tests/test-whats-new-logs.js
 *
 * Copyright © 2026 iHymns. All rights reserved.
 *
 * Keeps the plain-language "What's New" logs honest (D-180).
 *
 * There is one log per product: WHATS-NEW.md at the top for the website, and
 * appXxx/WHATS-NEW.md for each app. The list of products is read from the
 * folders in the repository, so a new app folder without a log fails here.
 *
 * It checks: each log exists; release headings are dated and newest first; no
 * internal names, paths, issue numbers or commit ids; and an app's store text
 * is short enough, uses no banned phrase (the list is read from the store-text
 * check script) and matches the store listing files.
 *
 * It cannot tell whether a change people can notice was left out of a log.
 */
import { readFileSync, readdirSync, existsSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const read = (p) => readFileSync(join(ROOT, p), 'utf8');

/* appWeb is the website, whose log sits at the top of the repository. */
const APPS = readdirSync(ROOT, { withFileTypes: true })
    .filter((d) => d.isDirectory() && /^app[A-Z]/.test(d.name) && d.name !== 'appWeb')
    /* An empty placeholder folder is not a product yet. */
    .filter((d) => readdirSync(join(ROOT, d.name)).some((f) => !f.startsWith('.')))
    .map((d) => d.name);
const LOGS = ['WHATS-NEW.md', ...APPS.map((a) => `${a}/WHATS-NEW.md`)];

const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July',
    'August', 'September', 'October', 'November', 'December'];

/* The part a reader sees: from the first release heading on. */
const published = (text) => text.slice(Math.max(0, text.search(/^## /m)));

const INTERNALS = [
    [/\btbl[A-Z]\w+/, 'a database table name'],
    [/[\w-]+\.(?:php|js|css|md|json|ya?ml|sql|swift|kt|xcconfig|sh)\b/i, 'a file name'],
    [/(?:^|[\s(])#\d+\b/m, 'an issue number'],
    [/\bD-\d{2,}\b/, 'a decision number'],
    [/\b(?:appWeb|appApple|appAndroid|includes|manage|js)\//, 'a code path'],
    [/\b[a-z]+_[a-z_]+\b/, 'an internal name'],
    [/\b(?=[0-9a-f]*\d)(?=[0-9a-f]*[a-f])[0-9a-f]{8,40}\b/, 'a commit id'],
];

export function headingProblems(text, isApp) {
    const problems = [];
    let last = null;
    const headings = [...published(text).matchAll(/^## (.*)$/gm)].map((m) => m[1]);
    headings.forEach((h, i) => {
        if (h === 'Earlier updates — 2026' && i === headings.length - 1) return;
        if (isApp && h === 'Store text' && i === headings.length - 1) return;
        if (isApp && i === 0 && /^Next release — \d+\.\d+\.\d+ \(not yet released\)$/.test(h)) return;
        const m = h.match(/^(\d+)\.(\d+)\.(\d+) — (\d{1,2}) (\w+) (\d{4})$/);
        if (!m || !MONTHS.includes(m[5])) { problems.push(`bad heading: ${h}`); return; }
        const version = Number(m[1]) * 1e8 + Number(m[2]) * 1e4 + Number(m[3]);
        const date = Date.UTC(Number(m[6]), MONTHS.indexOf(m[5]), Number(m[4]));
        if (last && (version >= last.version || date > last.date)) problems.push(`out of order: ${h}`);
        last = { version, date };
    });
    return problems;
}

export function internalProblems(text) {
    return INTERNALS.filter(([re]) => re.test(published(text))).map(([, what]) => what);
}

const banned = new RegExp(`(?<![\\w])(?:${read('appApple/Scripts/check-store-text.sh')
    .match(/^BANNED='([^']+)'/m)[1]})(?![\\w])`, 'i');

export function storeProblems(text, listings) {
    const block = text.match(/^```text\n([\s\S]*?)^```/m);
    if (!block) return ['no store text block'];
    const problems = [];
    const body = block[1];
    if (body.length > 4000) problems.push('store text over 4000 characters');
    if (banned.test(body)) problems.push('banned phrase in store text');
    for (const [locale, listed] of listings) {
        const want = locale === 'en-US' ? body.replaceAll('favourite', 'favorite') : body;
        if (listed.trim() !== want.trim()) problems.push(`${locale} store listing differs from the log`);
    }
    return problems;
}

/*
 * The website shows only part of WHATS-NEW.md: the deploy step keeps so many
 * releases, bullets and bytes. Those limits are read from the workflow itself.
 * Every section must fit the per-release limit, and the newest releases
 * together must fit the other two, or bullets vanish with no error.
 */
const deploy = read('.github/workflows/deploy.yml');
const limit = (name) => {
    const m = deploy.match(new RegExp(`^\\s*WHATS_NEW_${name}=(\\d+)`, 'm'));
    if (!m) throw new Error(`WHATS_NEW_${name} not found in deploy.yml`);
    return Number(m[1]);
};
const LIMITS = {
    sections: limit('MAX_SECTIONS'), perSection: limit('PER_SECTION'),
    entries: limit('MAX_ENTRIES'), bytes: limit('MAX_BYTES'),
};

export function cutProblems(text, limits) {
    const problems = [];
    const sections = published(text).split(/^(?=## )/m).map((s) => ({
        heading: s.split('\n')[0], count: (s.match(/^- /gm) || []).length, text: s,
    })).filter((s) => s.count > 0);
    for (const s of sections) {
        if (s.count > limits.perSection) problems.push(`${s.heading} has ${s.count} bullets (limit ${limits.perSection})`);
    }
    const shown = sections.slice(0, limits.sections);
    const total = shown.reduce((n, s) => n + s.count, 0);
    if (total > limits.entries) problems.push(`newest releases hold ${total} bullets (limit ${limits.entries})`);
    const bytes = shown.reduce((n, s) => n + Buffer.byteLength(s.text), 0);
    if (bytes > limits.bytes) problems.push(`newest releases are ${bytes} bytes (limit ${limits.bytes})`);
    return problems;
}

let failed = 0;
const check = (name, problems) => {
    if (problems.length === 0) { console.log(`  ✓ ${name}`); return; }
    failed += 1;
    console.log(`  ✗ ${name}: ${problems.join('; ')}`);
};

for (const log of LOGS) {
    if (!existsSync(join(ROOT, log))) { check(log, ['missing']); continue; }
    const text = read(log);
    const isApp = log !== 'WHATS-NEW.md';
    check(`${log} headings`, headingProblems(text, isApp));
    check(`${log} has no internals`, internalProblems(text));
    /* An app with store listing files must have store text that matches them. */
    const meta = join(dirname(log), 'fastlane', 'metadata');
    if (isApp && existsSync(join(ROOT, meta))) {
        const listings = readdirSync(join(ROOT, meta), { withFileTypes: true })
            .filter((d) => d.isDirectory())
            .map((d) => [d.name, read(join(meta, d.name, 'release_notes.txt'))]);
        check(`${log} store text`, storeProblems(text, listings));
    }
}

check('WHATS-NEW.md fits the deploy limits', cutProblems(read('WHATS-NEW.md'), LIMITS));

/* Proof that each check can fail: break a copy and expect a complaint. */
const mustFail = (name, problems) => check(`can fail: ${name}`, problems.length ? [] : ['did not fail']);
const good = '## 1.2.0 — 2 May 2026\n\n- A thing.\n';
check('sample passes', [...headingProblems(good, false), ...internalProblems(good)]);
mustFail('undated heading', headingProblems('## 1.2.0\n', false));
mustFail('wrong order', headingProblems(`${good}## 1.3.0 — 1 May 2026\n`, false));
for (const bad of ['tblSongs', 'see api.php', 'fixed (#123)', 'D-180', 'in js/app', 'pd_scope', 'commit 92796643ab']) {
    mustFail(bad, internalProblems(`${good}- ${bad}\n`));
}
const tiny = { sections: 2, perSection: 1, entries: 9, bytes: 999 };
mustFail('too many in one release', cutProblems(`${good}- Another.\n`, tiny));
mustFail('too many in one older release', cutProblems(`${good}## 1.1.0 — 1 May 2026\n\n- a\n## 1.0.0 — 1 May 2026\n\n- a\n- b\n`, tiny));
mustFail('too many overall', cutProblems(good, { ...tiny, entries: 0 }));
mustFail('too many bytes', cutProblems(good, { ...tiny, bytes: 5 }));
mustFail('banned store word', storeProblems('```text\nNow in beta\n```\n', []));
mustFail('long store text', storeProblems(`\`\`\`text\n${'a'.repeat(4001)}\n\`\`\`\n`, []));
mustFail('listing differs', storeProblems('```text\nHello\n```\n', [['en-GB', 'Bye']]));

console.log(failed ? `\n${failed} failed` : '\nAll What\'s New log checks passed.');
process.exit(failed ? 1 : 0);
