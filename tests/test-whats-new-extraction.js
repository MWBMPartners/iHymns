/**
 * tests/test-whats-new-extraction.js — regression guard for #1589
 *
 * ELI5: checks that the "What's New" page gets a short, tidy list of recent
 * changes covering several releases — not one enormous blob that stops in the
 * middle of a word.
 *
 * WHY THIS EXISTS
 * ---------------
 * `.github/workflows/deploy.yml` builds `public_html/data/whats-new.md` from
 * `WHATS-NEW.md` on every deploy, and `includes/pages/whats-new.php` renders
 * it. It once used `CHANGELOG.md`, and the original extractor took the first
 * THREE top-level `## ` sections and
 * hard-capped the result at 49152 bytes:
 *
 *     awk '/^## / { section++; if (section > 3) exit }
 *          section >= 1 { print }' CHANGELOG.md | head -c 49152
 *
 * That is a section-count budget guarding a byte-count problem, and a section
 * has no bounded size. `## [unreleased] — alpha` alone reached 70,627 bytes,
 * so `head -c` cut *inside section one*: the deployed page was one giant blob,
 * truncated mid-sentence, that never reached a second release at all. Nothing
 * failed — the workflow was green, the file was written, the page rendered.
 * The only symptom was a tester saying it looked wrong. Same silent-no-op
 * class as CLAUDE.md rules #30 and #1581.
 *
 * WHAT IS ACTUALLY UNDER TEST
 * ---------------------------
 * The awk program is LIFTED OUT OF deploy.yml AND EXECUTED — this suite does
 * not keep a copy of the logic. A copy would drift, and a test that exercises
 * its own private reimplementation is the "54/54 passing, zero real coverage"
 * failure this project has already shipped once. The workflow step is located
 * by name, its `run:` body is dedented, the one `${{ }}` expression is
 * substituted with a scratch directory, and the result is run under `bash -e`
 * (matching the Actions default shell), against the REAL `WHATS-NEW.md` and
 * against a made-up file big enough to hit every limit.
 *
 * PROVEN ABLE TO FAIL: the historical three-section program is run through the
 * exact same assertions as a control and MUST violate them — see section 5,
 * "the guard's own guard". Observed failing output for the pre-fix workflow is
 * recorded in the #1589 PR description. To re-run it against a real pre-fix
 * file rather than the embedded control:
 *
 *     git show <sha>:.github/workflows/deploy.yml > /tmp/old-deploy.yml
 *     WHATS_NEW_WORKFLOW=/tmp/old-deploy.yml node tests/test-whats-new-extraction.js
 *
 * @see .github/workflows/deploy.yml            step "Extract What's New from CHANGELOG.md"
 * @see appWeb/public_html/includes/pages/whats-new.php
 * @see https://docs.github.com/en/actions/using-workflows/workflow-syntax-for-github-actions#jobsjob_idstepsrun
 */

import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, writeFileSync, rmSync, existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const REPO_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const WORKFLOW = process.env.WHATS_NEW_WORKFLOW
    || join(REPO_ROOT, '.github', 'workflows', 'deploy.yml');
const WHATS_NEW = join(REPO_ROOT, 'WHATS-NEW.md');
const STEP_NAME = "Extract What's New for the app";

/* The cap deploy.yml enforces. Asserted against the workflow text below so a
   future edit to one number cannot silently desync this suite from reality. */
const MAX_BYTES = 131072;

let passed = 0;
let failed = 0;

function check(label, actual, expected) {
    if (actual === expected) {
        passed++;
    } else {
        failed++;
        console.error(`  FAIL ${label}\n       expected: ${JSON.stringify(expected)}\n       actual:   ${JSON.stringify(actual)}`);
    }
}

function ok(label, condition, detail) {
    check(label, condition === true, true);
    if (condition !== true && detail) console.error(`       ${detail}`);
}

/* ------------------------------------------------------------------------
   1. Lift the step's shell body out of the workflow.

   Hand-rolled rather than YAML-parsed on purpose: this repo's test runner
   (`node tests/test-*.js`, see .github/workflows/test.yml) has no dependency
   install step, so the suite must run on a bare Node with zero packages.
   The scan is deliberately strict — it throws rather than guessing — because
   a silently-empty script would make every assertion below vacuously pass,
   which is precisely the failure mode this file exists to prevent.
   ------------------------------------------------------------------------ */
function extractRunBlock(workflowPath, stepName) {
    const lines = readFileSync(workflowPath, 'utf8').split('\n');

    const nameIdx = lines.findIndex(l => l.trim() === `- name: ${stepName}`);
    if (nameIdx === -1) throw new Error(`step "${stepName}" not found in ${workflowPath}`);

    // `run: |` (or `run: |-`) somewhere in this step's key block.
    let runIdx = -1;
    for (let i = nameIdx + 1; i < lines.length; i++) {
        if (/^\s*- name:/.test(lines[i])) break;          // next step — gone too far
        if (/^\s*run:\s*\|-?\s*$/.test(lines[i])) { runIdx = i; break; }
    }
    if (runIdx === -1) throw new Error(`no block-scalar "run: |" under step "${stepName}"`);

    // A YAML block scalar ends at the first non-blank line indented no more
    // than its key. https://yaml.org/spec/1.2.2/#8111-block-indentation-indicator
    const keyIndent = lines[runIdx].match(/^\s*/)[0].length;
    const body = [];
    for (let i = runIdx + 1; i < lines.length; i++) {
        const line = lines[i];
        if (line.trim() === '') { body.push(''); continue; }
        if (line.match(/^\s*/)[0].length <= keyIndent) break;
        body.push(line);
    }
    if (body.length === 0) throw new Error(`empty run body for step "${stepName}"`);

    // Dedent by the block's own indentation.
    const indent = Math.min(...body.filter(l => l !== '').map(l => l.match(/^\s*/)[0].length));
    return body.map(l => l.slice(indent)).join('\n');
}

/* ------------------------------------------------------------------------
   2. Run it exactly as Actions would.

   `${{ steps.target.outputs.source_dir }}` is the only expression in this
   step; deploy.yml appends "data" to it directly (`"${SOURCE_DIR}data"`), so
   the substitute MUST carry its trailing slash. The default Actions shell is
   `bash -e {0}` with no `-o pipefail`, and this step's pipeline relies on
   that (`... | iconv ... || true`), so the harness must not add pipefail —
   doing so would test a stricter shell than the one that actually deploys.
   https://docs.github.com/en/actions/using-workflows/workflow-syntax-for-github-actions#defaultsrunshell
   ------------------------------------------------------------------------ */
function runExtractor(script, files) {
    const scratch = mkdtempSync(join(tmpdir(), 'whats-new-'));
    try {
        for (const [name, text] of Object.entries(files)) writeFileSync(join(scratch, name), text);
        const shell = script.replace(
            /\$\{\{\s*steps\.target\.outputs\.source_dir\s*\}\}/g,
            `${scratch}/`,
        );
        if (shell.includes('${{')) {
            throw new Error(`unsubstituted workflow expression remains: ${shell.match(/\$\{\{[^}]*\}\}/)[0]}`);
        }
        const stdout = execFileSync('bash', ['-e', '-c', shell], {
            cwd: scratch,
            encoding: 'utf8',
            env: { ...process.env, GITHUB_OUTPUT: join(scratch, 'gh-output') },
        });
        const out = join(scratch, 'data', 'whats-new.md');
        return {
            log: stdout,
            exists: existsSync(out),
            // Read as BYTES. Every budget in the extractor is a byte budget
            // (the changelog is dense with em-dashes and emoji), and a
            // JS string length would silently measure UTF-16 code units.
            bytes: existsSync(out) ? readFileSync(out) : Buffer.alloc(0),
        };
    } finally {
        rmSync(scratch, { recursive: true, force: true });
    }
}

/* ------------------------------------------------------------------------
   3. The assertions, applied to whatever extractor produced `result`.
      Returns the number of failures so the control in section 5 can demand
      that the OLD extractor produces some.
   ------------------------------------------------------------------------ */
function assertExcerpt(result, source, label, record) {
    const before = failed;
    const sourceLines = new Set(source.split('\n'));
    const text = result.bytes.toString('utf8');
    const lines = text.split('\n');
    const nonEmpty = lines.filter(l => l.trim() !== '');
    const headings = nonEmpty.filter(l => l.startsWith('## '));
    const entries = nonEmpty.filter(l => l.startsWith('- '));

    record(`${label}: ${result.bytes.length} bytes, ${headings.length} releases, ${entries.length} entries`);

    ok(`${label}: writes a non-empty file`, result.bytes.length > 0);

    /* (a) Under the cap. This one already held before #1589 — it is the
       *only* one that did, which is exactly why the bug shipped. */
    ok(`${label}: excerpt is within the ${MAX_BYTES}-byte cap`,
        result.bytes.length <= MAX_BYTES,
        `got ${result.bytes.length} bytes`);

    /* (b) More than one release. THE #1589 REGRESSION: a byte cap reached
       inside section one means the reader never sees anything older. */
    ok(`${label}: covers more than one release heading`,
        headings.length > 1,
        `got ${headings.length} heading(s): ${headings.join(' | ') || '(none)'}`);

    /* (c) Ends at an entry boundary, not mid-word. Checked structurally
       rather than by sniffing for sentence punctuation: EVERY line in the
       output must exist verbatim as a whole line in the source. A byte
       cut mid-line produces a prefix that matches nothing. */
    const orphans = nonEmpty.filter(l => !sourceLines.has(l));
    ok(`${label}: every emitted line is a complete line from the source`,
        orphans.length === 0,
        orphans.length ? `first truncated/foreign line: ${JSON.stringify(orphans[0].slice(-90))}` : '');

    /* (d) The last thing on the page is a finished entry — not a heading
       introducing a release whose entries were all budgeted away, and not
       a dangling continuation. */
    const lastLine = nonEmpty[nonEmpty.length - 1] || '';
    ok(`${label}: last line is not an orphan heading`,
        !lastLine.startsWith('## '),
        `last line: ${JSON.stringify(lastLine.slice(0, 90))}`);
    ok(`${label}: output ends with a newline`, text.endsWith('\n'));

    /* (e) Valid UTF-8 — markdown_lite.php's ENT_SUBSTITUTE depends on never
       being handed an incomplete sequence, which is what the `iconv -f UTF-8
       -t UTF-8 -c` stage in the pipeline is there to guarantee.
       https://www.php.net/manual/en/function.htmlspecialchars.php */
    let utf8Clean = true;
    try {
        new TextDecoder('utf-8', { fatal: true }).decode(result.bytes);
    } catch (_e) {
        utf8Clean = false;
    }
    ok(`${label}: output is well-formed UTF-8`, utf8Clean);

    /* (f) No heading without at least one entry under it. */
    let orphanHeading = '';
    for (let i = 0; i < nonEmpty.length; i++) {
        if (!nonEmpty[i].startsWith('## ')) continue;
        const next = nonEmpty[i + 1];
        if (!next || next.startsWith('## ')) { orphanHeading = nonEmpty[i]; break; }
    }
    ok(`${label}: no release heading is emitted without entries`,
        orphanHeading === '',
        orphanHeading && `orphan: ${orphanHeading}`);

    return failed - before;
}

/* ======================================================================== */

console.log('#1589 — What\'s New extraction\n');

const notes = [];
const record = m => notes.push(m);

/* 4. The real, current deploy.yml extractor. */
const script = extractRunBlock(WORKFLOW, STEP_NAME);
const setting = (name) => Number((script.match(new RegExp(`WHATS_NEW_${name}=(\\d+)`)) || [])[1]);

check('byte cap', setting('MAX_BYTES'), MAX_BYTES);
check('release cap', setting('MAX_SECTIONS'), 60);
check('per-release cap', setting('PER_SECTION'), 40);
check('bullet cap', setting('MAX_ENTRIES'), 500);
ok('the lifted step still normalises UTF-8 with iconv (rule: ENT_SUBSTITUTE needs valid input)',
    script.includes('iconv -f UTF-8 -t UTF-8 -c'));
ok('the lifted step still keeps head -c as a byte backstop',
    script.includes('head -c'));

/* Made-up releases, so each limit can be reached whatever the real files hold. */
const made = (releases, bullets, width) => Array.from({ length: releases }, (_, r) =>
    `## 9.${releases - r}.0 — 1 May 2026\n\n` + Array.from({ length: bullets }, (_, b) =>
        `- Release ${r} bullet ${b} — ${'é'.repeat(width)}\n`).join('') + '\n').join('');
const count = (result, mark) => result.bytes.toString('utf8').split('\n').filter(l => l.startsWith(mark)).length;
const run = (text) => runExtractor(script, { 'WHATS-NEW.md': text });

/* 4a. A first release far over the byte cap: whole bullets, and later releases still shown (#1589). */
const oversized = made(3, 100, 900);
const current = run(oversized);
assertExcerpt(current, oversized, 'current extractor', record);
check('at most 40 bullets from a release', count(current, '- Release 0 '), 40);
/* 4b. Release, bullet and byte limits. */
check('at most 60 releases', count(run(made(70, 1, 1)), '## '), 60);
check('at most 500 bullets', count(run(made(20, 40, 1)), '- '), 500);
ok('at most 128 KB', run(made(10, 40, 400)).bytes.length <= MAX_BYTES);

/* 4c. No WHATS-NEW.md: nothing is written, even with a CHANGELOG.md beside it,
   so the page shows its own empty card. */
check('CHANGELOG.md is never used', runExtractor(script, { 'CHANGELOG.md': made(2, 2, 1) }).exists, false);

/* 4d. The REAL file. Every release and every bullet must reach the page (D-182). */
const whatsNew = readFileSync(WHATS_NEW, 'utf8');
const wn = run(whatsNew);
ok('WHATS-NEW.md: extractor writes a non-empty excerpt', wn.bytes.length > 0);
const wnText = wn.bytes.toString('utf8');
ok('WHATS-NEW.md: within the byte cap', wn.bytes.length <= MAX_BYTES);
const published = whatsNew.split(/^(?=## )/m).filter((s) => s.startsWith('## ')).join('');
const total = (s, mark) => s.split('\n').filter(l => l.startsWith(mark)).length;
check('WHATS-NEW.md: every release reaches the page', total(wnText, '## '), total(published, '## '));
check('WHATS-NEW.md: every bullet reaches the page', total(wnText, '- '), total(published, '- '));

/* No-internals scan on the EXTRACTED, user-visible text (the `## ` headings +
   `- ` bullets only — the awk already drops the developer note at the top of
   WHATS-NEW.md, which intentionally names files). Patterns are chosen to catch
   leakage without tripping on ordinary prose. */
const LEAKS = [
    [/\btbl[A-Z]\w+/, 'a database table name'],
    [/[\w-]+\.(?:php|js|css|md|json|ya?ml|sql)\b/i, 'a source/asset file name'],
    [/(?:^|\s)#\d{2,}\b/, 'an issue/PR number'],
    [/\b(?:includes|manage|appWeb|js\/modules|js\/utils)\//, 'a code path'],
    [/\bIHYMNS_[A-Z_]+\b/, 'an internal constant'],
];
let leak = '';
for (const line of wnText.split('\n')) {
    for (const [re, what] of LEAKS) {
        if (re.test(line)) { leak = `${what}: ${JSON.stringify(line.trim().slice(0, 80))}`; break; }
    }
    if (leak) break;
}
ok('WHATS-NEW.md: the user-facing excerpt leaks no technical internals', leak === '', leak);

/* ------------------------------------------------------------------------
   5. THE GUARD'S OWN GUARD.

   The historical three-section extractor, verbatim from deploy.yml before
   #1589, run through the identical assertions. It MUST fail some of them.
   If it ever stops failing, the assertions above have stopped discriminating
   and this suite is lying about its coverage.
   ------------------------------------------------------------------------ */
const LEGACY_STEP = [
    'SOURCE_DIR="${{ steps.target.outputs.source_dir }}"',
    'WHATS_NEW_DIR="${SOURCE_DIR}data"',
    'WHATS_NEW_FILE="${WHATS_NEW_DIR}/whats-new.md"',
    'WHATS_NEW_MAX_BYTES=49152',
    '',
    'if [[ ! -f "CHANGELOG.md" ]]; then',
    '  echo "CHANGELOG.md not found"',
    'else',
    '  mkdir -p "$WHATS_NEW_DIR"',
    '  awk \'',
    '    /^## / { section++; if (section > 3) exit }',
    '    section >= 1 { print }',
    '  \' "CHANGELOG.md" | head -c "$WHATS_NEW_MAX_BYTES" \\',
    '    | iconv -f UTF-8 -t UTF-8 -c > "$WHATS_NEW_FILE" || true',
    'fi',
].join('\n');

/* Run the legacy extractor with the counters swapped out (and console.error
   muted), so its EXPECTED failures are tallied separately and reported as
   evidence instead of being mistaken for real ones. */
const realPassed = passed;
const realFailed = failed;
const realConsoleError = console.error;
passed = 0;
failed = 0;
const legacyNotes = [];
let legacyFailures;
let legacyChecks;
try {
    console.error = () => {};
    legacyFailures = assertExcerpt(
        runExtractor(LEGACY_STEP, { 'CHANGELOG.md': oversized }),
        oversized,
        'legacy 3-section extractor',
        m => legacyNotes.push(m),
    );
    legacyChecks = passed + failed;
} finally {
    console.error = realConsoleError;
    passed = realPassed;
    failed = realFailed;
}

check('the legacy 3-section extractor still fails these assertions', legacyFailures > 0, true);
record(`legacy extractor: ${legacyFailures} of ${legacyChecks} assertions violated (expected — that is #1589)`);
legacyNotes.forEach(record);

console.log(notes.map(n => `  · ${n}`).join('\n'));
console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed === 0 ? 0 : 1);
