/**
 * tests/test-service-sections-shared.js — one place turns a church-service section number into a section (#2423, rules #22/#34/#35)
 *
 * ELI5: the service sends "section 3". The leader's buttons and the big screen's words must both count the
 * song's sections in the same order, or the big screen shows the wrong verse. The counting lives in ONE file,
 * js/modules/service-sections.js. This guard finds every browser file that uses a broadcast section number
 * against a song's sections (the list comes from the source tree, not a typed list) and fails if one does not
 * import that file, or has its own copy of the arrangement counting.
 *
 * It also proves it can fail: the same check is run on a pretend file that forgot the import, and must object.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
let failed = 0;
const ok = (c, m) => { if (!c) { failed++; console.log('FAIL: ' + m); } else { console.log('PASS: ' + m); } };

function walk(dir, out = []) {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        const p = path.join(dir, e.name);
        if (e.isDirectory()) { if (!/^(vendor|node_modules)$/.test(e.name)) walk(p, out); }
        else if (/\.(js|php)$/.test(e.name) && !/\.min\.js$/.test(e.name)) out.push(p);
    }
    return out;
}
const strip = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:'"`])\/\/[^\n]*/g, '$1');

/** A file "uses a section number against a song's sections" when it names componentIndex AND walks a song's components/arrangement. */
function usesSections(src) {
    return /componentIndex/.test(src) && /(\.components\b|\barrangement\b|projectSections\()/.test(src);
}
function problems(src) {
    const out = [];
    if (!/service-sections\.js/.test(src)) out.push('does not import service-sections.js');
    if (/arrangement\s*\)?\s*\.map\s*\(/.test(src) || /arr\.map\(\s*\(?\s*i\s*\)?\s*=>\s*comps\[/.test(src)) out.push('has its own copy of the arrangement counting');
    return out;
}

const files = [...walk(path.join(root, 'js')), ...walk(path.join(root, 'manage'))]
    .filter((f) => !f.endsWith(path.join('js', 'modules', 'service-sections.js')));
const users = files.filter((f) => usesSections(strip(fs.readFileSync(f, 'utf8'))));
const rel = (f) => path.relative(root, f);

// Floor: the scanner must keep finding the sites we know about (a scanner that finds nothing would pass anything).
for (const must of ['js/modules/service-broadcast.js', 'js/modules/service-screen-words.js']) {
    ok(users.map(rel).includes(must), 'the scan finds ' + must);
}
for (const f of users) {
    const p = problems(strip(fs.readFileSync(f, 'utf8')));
    ok(p.length === 0, rel(f) + ' uses the shared sections module' + (p.length ? ' — ' + p.join('; ') : ''));
}
// The module itself is the only place the counting is written.
const mod = fs.readFileSync(path.join(root, 'js', 'modules', 'service-sections.js'), 'utf8');
ok(/export function projectSections/.test(mod) && /export function sectionLabel/.test(mod), 'service-sections.js exports both functions');
// Mutation proof: a file that forgot the import, or kept its own copy, is caught.
ok(problems('const c = componentIndex; song.components; ').length === 1, 'a file with no import is caught');
ok(problems("import { projectSections } from './service-sections.js'; arr.map((i) => comps[i]); componentIndex .components").length === 1, 'a file with its own copy is caught');

console.log(failed === 0 ? '\nservice sections shared: all passed' : `\nservice sections shared: ${failed} failed`);
process.exit(failed === 0 ? 0 : 1);
