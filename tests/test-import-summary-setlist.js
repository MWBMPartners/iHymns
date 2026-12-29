/**
 * iHymns — the import summary says when a set list was made
 *
 * ELI5: a ProPresenter playlist import also makes a set list; the summary on
 * the import page must say so (or, for a preview, that it would).
 *
 * DETAILED: runs the page's own renderSummary() against a stand-in document.
 *
 *   node tests/test-import-summary-setlist.js
 */

import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const src = readFileSync(join(dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html', 'manage', 'editor', 'import2.php'), 'utf8');

let passed = 0, failed = 0;
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  ✅ ${label}`); }
    else { failed++; console.log(`  ❌ ${label}${detail ? ` — ${detail}` : ''}`); }
}

const fn = /\n(\s*)function renderSummary\(data\) \{[\s\S]*?\n\1\}/.exec(src);
check('found renderSummary()', !!fn);

function summary(data) {
    const node = () => ({
        children: [], textContent: '', className: '',
        appendChild(c) { this.children.push(c); return c; },
        set innerHTML(v) { this.children = []; },
    });
    const resultEl = node();
    new Function('resultEl', 'document', `${fn[0]}; return renderSummary;`)(resultEl, { createElement: node })(data);
    const text = (n) => [n.textContent, ...n.children.map(text)].join(' ');
    return text(resultEl);
}

const list = { name: 'Sunday <AM>', songCount: 3 };
const real = summary({ songs_created: 3, setlists_created: 1, setlist: list });
check('a real import names the set list it made', /Set list created: Sunday <AM> \(3 songs\)/.test(real), real);
const preview = summary({ dry_run: true, songs_created: 3, setlists_created: 1, setlist: list });
check('a preview says it would be created', /Set list that would be created: Sunday <AM> \(3 songs\)/.test(preview) && !/Set list created/.test(preview), preview);
check('one song is "1 song"', /\(1 song\)/.test(summary({ setlists_created: 1, setlist: { name: 'A', songCount: 1 } })));
check('no set list, no line', !/set list/i.test(summary({ songs_created: 2, setlists_created: 0, setlist: null })));

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed > 0 ? 1 : 0);
