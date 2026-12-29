/**
 * iHymns — the old Song Editor stays removed (#1601, D-173)
 *
 * ELI5: the old editor was deleted. This fails if its files come back, or if
 * any page, script or server rule under public_html points at it again.
 *
 * The file list is walked from the tree. Comments are stripped first, so a
 * note that mentions the old editor is not a link to it.
 *
 *   node tests/test-editor-v1-gone.js
 */

import { readFileSync, readdirSync, existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join, relative } from 'node:path';
import { stripBlockComments, stripHtmlComments } from './lib/strip-source.js';

const PUB = join(dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');

let passed = 0, failed = 0;
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  ✅ ${label}`); }
    else { failed++; console.log(`  ❌ ${label}${detail ? ` — ${detail}` : ''}`); }
}

console.log('\n#1601 — the old editor stays removed\n');

for (const gone of ['manage/editor/api.php', 'manage/editor/editor.js', 'js/modules/song-media-editor.js']) {
    check(`${gone} does not exist`, !existsSync(join(PUB, gone)));
}

function walk(dir, out = []) {
    for (const e of readdirSync(dir, { withFileTypes: true })) {
        if (e.name === 'vendor' || e.name === 'node_modules' || e.name === 'lib') continue;
        const p = join(dir, e.name);
        if (e.isDirectory()) walk(p, out);
        else if (/\.(php|js|mjs|html)$/.test(e.name) || e.name === '.htaccess') out.push(p);
    }
    return out;
}

function code(file) {
    let s = readFileSync(file, 'utf8');
    if (file.endsWith('.htaccess')) return s.replace(/^\s*#.*$/gm, '');
    s = stripBlockComments(stripHtmlComments(s));
    /* `//` line comments: only after a space or at the start, so URLs survive. */
    return s.replace(/(^|\s)\/\/.*$/gm, '$1');
}

const files = walk(PUB);
check(`walked the tree (${files.length} files)`, files.length > 300);

/* What a link or a call to the old editor looks like. `api2` never matches:
   the old API's name ends at `api`, `api?` or `api.php`. */
const BANNED = [
    ['asks for the old page (legacy=1)', /legacy=1(?!\d)/],
    ['calls the old editor API', /manage\/editor\/api(?![A-Za-z0-9_-])/],
    ['calls the old editor API by a relative address', /['"`](?:\.\/)?api(?:\.php)?\?action=/, /^manage[/\\]editor[/\\]/],
    ['reads or writes the old which-editor setting', /editor_v2_default/],
    ['loads an old editor script', /(?<![A-Za-z0-9_-])(?:editor|song-media-editor)\.js(?![A-Za-z0-9_])['"?]/],
];
for (const [label, re, only] of BANNED) {
    const hits = files.filter((f) => (!only || only.test(relative(PUB, f))) && re.test(code(f)))
        .map((f) => relative(PUB, f));
    check(`nothing under public_html ${label}`, hits.length === 0, hits.join(', '));
}

const index = code(join(PUB, 'manage/editor/index.php'));
check('the old address forwards with a 302 to the current editor',
    /header\(\s*'Location: \/manage\/editor\/editor2\.php'[^;]*,\s*true,\s*302\s*\)/.test(index));
/* The query string is read into one variable and that variable ends the Location. */
const qs = /(\$\w+)\s*=\s*implode\(\s*'&'[\s\S]*?\$_SERVER\['QUERY_STRING'\]/.exec(index);
check('the old address keeps the query string', !!qs && new RegExp(
    `header\\(\\s*'Location: /manage/editor/editor2\\.php'\\s*\\.\\s*\\(\\s*\\${qs[1]}\\s*!==\\s*''\\s*\\?\\s*'\\?'\\s*\\.\\s*\\${qs[1]}\\s*:\\s*''\\s*\\)`).test(index));
check('the old address drops `legacy`', /\^legacy\(=\|\$\)/.test(index));
check('the old address serves no page of its own', !/<!DOCTYPE|<html/i.test(index));

const htaccess = code(join(PUB, 'manage/.htaccess'));
const rule = /^RewriteRule\s+(\S+)\s+-\s+\[G,L\]/m.exec(htaccess);
const pattern = rule ? new RegExp(rule[1]) : null;
check('the old API address answers 410 Gone',
    !!pattern && pattern.test('editor/api') && pattern.test('editor/api.php')
    && !pattern.test('editor/api2') && !pattern.test('editor/api2.php'));
check('no rule rewrites to the old API file', !/\seditor\/api\.php/.test(htaccess));

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed > 0 ? 1 : 0);
