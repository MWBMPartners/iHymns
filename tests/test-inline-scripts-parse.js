/**
 * iHymns — every inline <script> on a page must at least be valid JavaScript (#2423, rule #34)
 *
 * ELI5: the church screen page once carried the same `const` line twice. One duplicate stopped the WHOLE script from
 * loading, so the page was dead, and nothing in the test suite noticed because no test parsed the script. This test
 * pulls every inline <script> out of every PHP file in the folders listed in DIRS below (the site root pages such as
 * index.php, manage/, manage/editor/, manage/includes/ with its partials/, includes/ with pages/ and partials/; each folder is read
 * on its own, sub-folders only where they are listed), swaps each PHP tag for a harmless stand-in, and asks node to parse it (node --check, as a module
 * when the tag says type="module"). It also proves, on every run, that the checker really can fail: a copy of the
 * duplicate-line mistake must be rejected.
 *
 * The list of files comes from the folders, never from a typed list. A script that cannot be parsed in isolation for a
 * legitimate reason must be listed in ALLOWED below WITH its reason, and a stale entry fails the test too.
 */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.join(here, '..', 'appWeb', 'public_html');
const DIRS = ['.', 'manage', 'manage/editor', 'manage/includes', 'manage/includes/partials', 'includes', 'includes/pages', 'includes/partials'];
/** file (relative to public_html) + "#" + script number (1-based) -> reason. Empty on purpose. */
const ALLOWED = {};

let failed = 0;
const ok = (c, m) => { if (!c) { failed++; console.log('FAIL: ' + m); } };

/**
 * Swap PHP for stand-ins: `<?= expr ?>` becomes `null`; any other PHP block becomes nothing.
 * The PHP is scanned, not matched with one pattern, so a `?>` or a `<script>` written inside a PHP comment or a string does not
 * end the block early or count as a tag (PHP comments are skipped; a `//` or `#` comment still ends at a real `?>`).
 */
export function stripPhp(src) {
    let out = ''; let i = 0;
    while (i < src.length) {
        const open = src.indexOf('<?', i);
        if (open < 0) { out += src.slice(i); break; }
        out += src.slice(i, open);
        const isEcho = src.startsWith('<?=', open);
        let j = open + (isEcho ? 3 : (src.startsWith('<?php', open) ? 5 : 2));
        let closed = false;
        while (j < src.length) {
            const c = src[j]; const c2 = src.slice(j, j + 2);
            if (c2 === '?>') { j += 2; closed = true; break; }
            if (c2 === '/*') { const e = src.indexOf('*/', j + 2); j = e < 0 ? src.length : e + 2; continue; }
            if (c2 === '//' || c === '#') {
                if (c === '#' && src[j + 1] === '[') { j++; continue; }   // a PHP attribute, not a comment
                while (j < src.length && src[j] !== '\n' && src.slice(j, j + 2) !== '?>') { j++; }
                continue;
            }
            if (c === "'" || c === '"') {
                j++;
                while (j < src.length && src[j] !== c) { if (src[j] === '\\') { j++; } j++; }
                j++; continue;
            }
            j++;
        }
        out += isEcho ? 'null' : '';
        i = closed ? j : src.length;
    }
    return out;
}

/** The inline scripts of one file: [{ n, module, code }]. */
export function inlineScripts(source) {
    /* PHP goes first (so a `<script>` written inside a PHP comment or an echo is not mistaken for a real tag), then HTML comments */
    const src = stripPhp(source).replace(/<!--[\s\S]*?-->/g, '');
    const out = [];
    const re = /<script\b([^>]*)>([\s\S]*?)<\/script>/gi;
    let m; let n = 0;
    while ((m = re.exec(src)) !== null) {
        n++;
        const attrs = m[1];
        if (/\bsrc\s*=/i.test(attrs)) { continue; }
        const t = (attrs.match(/\btype\s*=\s*["']?([^"'\s>]+)/i) || [])[1];
        const type = t ? t.toLowerCase() : '';
        if (type && type !== 'module' && type !== 'text/javascript' && type !== 'application/javascript') { continue; }
        out.push({ n, module: type === 'module', code: m[2] });
    }
    return out;
}

const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'ihymns-inline-'));
let seq = 0;
/** null when the code parses, otherwise the first line of node's complaint. */
export function parseProblem(code, module) {
    const f = path.join(tmp, 'script' + (++seq) + (module ? '.mjs' : '.js'));
    fs.writeFileSync(f, code);
    const r = spawnSync(process.execPath, ['--check', f], { encoding: 'utf8' });
    if (r.status === 0) { return null; }
    return String(r.stderr || 'failed').split('\n').filter((l) => /Error/.test(l))[0] || 'failed';
}

// 0. the checker can fail: the duplicate-declaration mistake that killed the church screen is rejected, a good copy passes
{
    const bad = '<script type="module">\n  const feed = screenFeed;\n  const feed = screenFeed;\n</script>';
    const good = '<script type="module">\n  const feed = screenFeed;\n</script>';
    const b = inlineScripts(bad); const g = inlineScripts(good);
    ok(b.length === 1 && b[0].module && parseProblem(b[0].code, b[0].module) !== null, 'the checker rejects a duplicated const');
    ok(g.length === 1 && parseProblem(g[0].code, g[0].module) === null, 'and accepts the single one');
    ok(inlineScripts('<script src="/a.js"></script><script type="application/ld+json">{}</script><script type="importmap">{}</script>').length === 0, 'src, ld+json and other data scripts are skipped');
    ok(inlineScripts('<script>var a = <?= json_encode($x) ?>; <?php if ($y) { ?>var b = 1;<?php } ?></script>')[0].code === 'var a = null; var b = 1;', 'PHP is replaced by stand-ins');
    ok(inlineScripts('<?php /* a <script>x</script> ?> in a comment */ $a = 1; // <script>y</script>\n?><p>hi</p>').length === 0, 'a <script> or a ?> inside a PHP comment does not count');
    ok(inlineScripts('<?php /* a <script> in a comment */ ?><!-- <script>x</script> --><p>hi</p>').length === 0, 'a <script> written in a PHP or HTML comment is not a script');
}

// 1. every inline script in the tree parses
const seen = new Set();
let total = 0;
for (const d of DIRS) {
    const dir = path.join(root, d);
    const files = fs.readdirSync(dir).filter((f) => f.endsWith('.php')).sort();
    ok(files.length > 0, d + ' has pages');
    for (const f of files) {
        const rel = (d === '.' ? '' : d + '/') + f;
        const src = fs.readFileSync(path.join(dir, f), 'utf8');
        for (const s of inlineScripts(src)) {
            total++;
            const key = rel + '#' + s.n;
            const problem = parseProblem(s.code, s.module);
            if (Object.prototype.hasOwnProperty.call(ALLOWED, key)) {
                seen.add(key);
                ok(problem !== null, key + ' is allowed but now parses: remove it from ALLOWED');
                continue;
            }
            ok(problem === null, key + ' does not parse: ' + problem);
        }
    }
}
for (const k of Object.keys(ALLOWED)) { ok(seen.has(k), 'stale ALLOWED entry: ' + k); }
ok(total > 5, 'found a believable number of inline scripts (' + total + ')');
fs.rmSync(tmp, { recursive: true, force: true });
console.log(failed ? failed + ' FAILED' : 'inline scripts parse: all passed (' + total + ' scripts)');
process.exit(failed ? 1 : 0);
