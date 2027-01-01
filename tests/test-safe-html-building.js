/**
 * iHymns — a record's text is shown as text, not as markup
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a song title or a person's name may contain < and &. When a script
 * builds HTML by joining strings, every such value has to be escaped first, or
 * the page shows the wrong thing.
 *
 * Detail: every script under appWeb/public_html (and every <script> block in
 * its PHP pages) is parsed. In each string join or template that contains a
 * tag, a value is refused when it is a record's text field (see TEXT_FIELDS),
 * or a local variable that was filled from one, and nothing has escaped it.
 * A link address taken from a record's `url` field must be checked for
 * http/https before it is put in an href.
 *
 * WHAT IT CANNOT SEE: values that arrive as function arguments; values
 * returned by a function (a helper is trusted to escape); a field whose name is
 * not in TEXT_FIELDS; obj[key] lookups; a variable filled by push() or
 * forEach(); markup and value joined in separate steps where neither join holds
 * a tag; jQuery-style helpers; and HTML printed by PHP itself.
 *
 * USAGE: node tests/test-safe-html-building.js
 */
import { readFileSync, readdirSync } from 'node:fs';
import { join, relative, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { Linter } from 'eslint';

const ROOT = fileURLToPath(new URL('..', import.meta.url));
const DOCROOT = join(ROOT, 'appWeb/public_html');

const TEXT_FIELDS = new Set(['title', 'Title', 'name', 'Name', 'label', 'Label', 'note', 'Note', 'notes', 'Notes',
    'url', 'Url', 'subtitle', 'disambiguation', 'description', 'reason', 'message', 'abbr', 'abbreviation',
    'Abbreviation', 'SongbookAbbr', 'songbookName', 'publisher', 'displayName', 'username', 'email']);
const ESCAPERS = /esc|encodeURI|saniti[sz]|^Number$|^parseInt$|^parseFloat$/i;
const TAG = /<\/?[a-zA-Z]/;

/* Places the rule flags that are correct, by file and value, with the reason.
   The count is exact: a new one fails, and so does a stale entry. */
const ALLOWED = {
    'appWeb/public_html/js/modules/integration-connect-wizard.js :: portal.url':
        { count: 1, why: 'a fixed https address from includes/integration_registry.php' },
    'appWeb/public_html/js/modules/pwa.js :: meta.name':
        { count: 1, why: 'a store name from the fixed NATIVE_STORE_META map in the same file' },
    'appWeb/public_html/manage/editor/v2/external-ids-panel.js :: row.url':
        { count: 1, why: 'built by the server from a fixed https template with the value URL-encoded' },
};

const calleeName = (c) => (c.type === 'Identifier' ? c.name : c.type === 'MemberExpression' ? (c.property.name || '') : '');

/** The variable a name refers to, walking outwards from where it is used. */
function lookup(context, node) {
    for (let s = context.sourceCode.getScope(node); s; s = s.upper) {
        const v = s.set.get(node.name);
        if (v) return v;
    }
    return null;
}

/** Does this expression carry a record's text that nothing has escaped?
    `quoted` means it lands inside a "…" attribute, where replacing " is enough. */
function isRaw(context, node, quoted = false, seen = new Set()) {
    if (!node) return false;
    const again = (n) => isRaw(context, n, quoted, seen);
    switch (node.type) {
        case 'MemberExpression':
            return !node.computed && TEXT_FIELDS.has(node.property.name);
        case 'ChainExpression': return again(node.expression);
        case 'LogicalExpression': return again(node.left) || again(node.right);
        case 'ConditionalExpression': return again(node.consequent) || again(node.alternate);
        case 'BinaryExpression': return node.operator === '+' && (again(node.left) || again(node.right));
        case 'TemplateLiteral': return node.expressions.some(again);
        case 'CallExpression': {
            const name = calleeName(node.callee);
            if (ESCAPERS.test(name)) return false;
            /* A hand-written escape: .replace(/</g, '&lt;'). */
            if (name === 'replace' && node.arguments[1]?.value === '&lt;') return false;
            if (quoted && name === 'replace' && node.arguments[1]?.value === '&quot;') return false;
            if (name === 'String' || /title ?case/i.test(name)) return node.arguments.some(again);
            if (/^(trim|replace|slice|substring|toUpperCase|toLowerCase|padStart|concat)$/.test(name)
                && node.callee.type === 'MemberExpression') return again(node.callee.object);
            return false;
        }
        case 'Identifier': {
            const v = lookup(context, node);
            if (!v || seen.has(v)) return false;
            seen.add(v);
            return v.references.some((r) => r.writeExpr && again(r.writeExpr));
        }
        default: return false;
    }
}

/** The joined pieces of a chain of + signs. */
const pieces = (n) => (n.type === 'BinaryExpression' && n.operator === '+' ? [...pieces(n.left), ...pieces(n.right)] : [n]);
const hasTag = (n) => (n.type === 'Literal' && typeof n.value === 'string' && TAG.test(n.value))
    || (n.type === 'TemplateLiteral' && n.quasis.some((q) => TAG.test(q.value.raw)));

/** Is this assignment inside an if (or ?:) that tests for http/https? */
function checkedForWebAddress(context, node) {
    for (let n = node.parent; n; n = n.parent) {
        if ((n.type === 'IfStatement' || n.type === 'ConditionalExpression')
            && /https\?|['"]https?:/.test(context.sourceCode.getText(n.test))) return true;
    }
    return false;
}

const plugin = {
    rules: {
        safe: {
            create(context) {
                const found = lastFound;
                const src = (n) => context.sourceCode.getText(n).replace(/\s+/g, ' ');
                const report = (kind, n) => found.push({ kind, line: n.loc.start.line, value: src(n) });
                const checkLink = (at, value) => {
                    if (value.type === 'MemberExpression' && /^(url|Url)$/.test(value.property.name || '')
                        && !checkedForWebAddress(context, at)) report('link', value);
                };
                return {
                    BinaryExpression(node) {
                        if (node.operator !== '+') return;
                        if (node.parent.type === 'BinaryExpression' && node.parent.operator === '+') return;
                        const all = pieces(node);
                        if (!all.some(hasTag)) return;
                        all.forEach((p, i) => {
                            const quoted = /="$/.test(all[i - 1]?.value ?? '');
                            if (!hasTag(p) && isRaw(context, p, quoted)) report('html', p);
                        });
                    },
                    TemplateLiteral(node) {
                        if (!hasTag(node)) return;
                        node.expressions.forEach((p, i) => {
                            if (isRaw(context, p, /="$/.test(node.quasis[i].value.raw))) report('html', p);
                        });
                    },
                    AssignmentExpression(node) {
                        const left = node.left;
                        if (left.type !== 'MemberExpression') return;
                        if (left.property.name === 'href') checkLink(node, node.right);
                        if (/^(innerHTML|outerHTML)$/.test(left.property.name) && isRaw(context, node.right)
                            && node.right.type === 'MemberExpression') report('html', node.right);
                    },
                    CallExpression(node) {
                        const name = calleeName(node.callee);
                        if (name === 'setAttribute' && node.arguments[0]?.value === 'href' && node.arguments[1]) {
                            checkLink(node, node.arguments[1]);
                        }
                    },
                };
            },
        },
    },
};

const linter = new Linter({ configType: 'flat' });
let lastFound = [];

/** Findings in one piece of JavaScript; a parse failure is a finding too. */
function check(code) {
    let failure = null;
    for (const sourceType of ['module', 'script']) {
        lastFound = [];
        const messages = linter.verify(code, [{
            languageOptions: { ecmaVersion: 'latest', sourceType },
            linterOptions: { noInlineConfig: true },
            plugins: { t: plugin },
            rules: { 't/safe': 'error' },
        }]);
        const fatal = messages.find((m) => m.fatal);
        if (!fatal) return lastFound;
        failure = `line ${fatal.line}: ${fatal.message}`;
    }
    return [{ kind: 'parse', line: 0, value: failure }];
}

/** Where the PHP block starting at `from` ends, stepping over its strings and comments. */
function phpEnd(source, from) {
    const token = /\?>|'(?:\\[\s\S]|[^'\\])*'|"(?:\\[\s\S]|[^"\\])*"|\/\*[\s\S]*?\*\/|(?:\/\/|#(?!\[))(?:(?!\?>)[^\n])*|<<<[ \t]*(["']?)(\w+)\1\r?\n[\s\S]*?\n[ \t]*\2\b/g;
    token.lastIndex = from;
    for (let m = token.exec(source); m; m = token.exec(source)) {
        if (m[0] === '?>') return m.index + 2;
    }
    return source.length;
}

/** The <script> blocks of a PHP page, with each PHP block replaced by a stand-in. */
function phpScripts(source) {
    let blank = '';
    let done = 0;
    const open = /<\?(=|php\b)/g;
    for (let m = open.exec(source); m; m = open.exec(source)) {
        const end = phpEnd(source, open.lastIndex);
        const block = source.slice(m.index, end);
        const printed = m[1] === '=' || /\becho\b/.test(block);
        blank += source.slice(done, m.index) + (printed ? '0' : '') + '\n'.repeat((block.match(/\n/g) || []).length);
        done = end;
        open.lastIndex = end;
    }
    blank += source.slice(done);
    const out = [];
    /* Comments and scripts are read in one pass, whichever opens first: a comment
       may mention <script>, and a script may contain "<!--". */
    for (const m of blank.matchAll(/<!--[\s\S]*?-->|<script\b([^>]*)>([\s\S]*?)<\/script>/gi)) {
        if (m[2] === undefined || m[2].trim() === '') continue;
        if (/type\s*=\s*["'](?!module|text\/javascript)/i.test(m[1])) continue;
        const before = blank.slice(0, m.index).split('\n').length - 1;
        out.push('\n'.repeat(before) + m[2]);
    }
    return out;
}

function files(dir) {
    return readdirSync(dir, { withFileTypes: true }).flatMap((e) => {
        const p = join(dir, e.name);
        if (e.isDirectory()) return e.name === 'vendor' ? [] : files(p);
        return /\.(php|js)$/.test(p) && !p.endsWith('.min.js') ? [p] : [];
    });
}

let passed = 0;
let failed = 0;
const ok = (label, cond) => {
    if (cond) { passed++; console.log(`  ✅ ${label}`); } else { failed++; console.log(`  ❌ ${label}`); }
};

console.log('\n(1) the check can fail:');
const finds = (code, kind = 'html') => check(code).some((f) => f.kind === kind);
const clean = (code) => check(code).length === 0;
ok('a field joined into markup is found', finds("function f(s) { el.innerHTML = '<li>' + s.Title + '</li>'; }"));
ok('a variable filled from a field is found',
    finds("function f(s) { const t = s.Title || '(untitled)'; return '<li>'\n + t\n + '</li>'; }"));
ok('a variable joined from two fields is found',
    finds("function f(s) { const r = (s.SongbookAbbr || '?') + (s.Number ? '-' + s.Number : ''); return '<code>' + r + '</code>'; }"));
ok('a field in a template is found', finds('function f(s) { return `<b>${s.name}</b>`; }'));
ok('a field through String() and trim() is found', finds("function f(s) { return '<b>' + String(s.label).trim() + '</b>'; }"));
ok('a field given straight to innerHTML is found', finds('function f(s) { el.innerHTML = s.description; }'));
ok('a record address used as a link is found', finds('function f(l) { a.href = l.url; }', 'link')
    && finds("function f(l) { a.setAttribute('href', l.url); }", 'link'));
ok('a checked address is accepted', clean('function f(l) { if (/^https?:\\/\\//i.test(l.url)) { a.href = l.url; } }'));
ok('escaped values are accepted',
    clean("function f(s) { const t = esc(s.Title); return '<li>' + t + escapeHtml(s.name) + `<i>${musEsc(s.label)}</i>` + Number(s.id) + '</li>'; }"));
ok('text set as text is accepted', clean("function f(s) { el.textContent = s.Title; const m = 'Saved ' + s.name; }"));
ok('a script after a comment that mentions <script> is read once',
    phpScripts('<!-- a <script> note --><?php /* ?> */ ?><script>var a = 1;</script>').join('').trim() === 'var a = 1;');
ok('a script that cannot be read is reported', finds('function (', 'parse'));

console.log('\n(2) every script:');
let scripts = 0;
const problems = [];
const used = {};
for (const path of files(DOCROOT)) {
    const name = relative(ROOT, path).split(sep).join('/');
    const source = readFileSync(path, 'utf8');
    for (const code of path.endsWith('.php') ? phpScripts(source) : [source]) {
        scripts++;
        for (const f of check(code)) {
            const key = `${name} :: ${f.value}`;
            used[key] = (used[key] || 0) + 1;
            if (used[key] > (ALLOWED[key]?.count || 0)) problems.push(`${name}:${f.line} [${f.kind}] ${f.value}`);
        }
    }
}
problems.forEach((p) => console.log(`     ${p}`));
ok(`no record text joined into markup unescaped (${scripts} scripts)`, scripts > 150 && problems.length === 0);
const stale = Object.entries(ALLOWED).filter(([k, v]) => used[k] !== v.count).map(([k]) => k);
stale.forEach((k) => console.log(`     stale allowance: ${k}`));
ok('every allowance is still needed', stale.length === 0);

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed === 0 ? 0 : 1);
