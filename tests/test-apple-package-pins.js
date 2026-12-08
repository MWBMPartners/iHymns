/**
 * iHymns — the two Apple dependency lock files must agree.
 *
 * ELI5: the app and the shared package each keep a note of which version of a library they use. This checks the
 * two notes say the same thing.
 *
 * WHY: the Xcode project is tracked source, so it carries its own `Package.resolved` beside the one in
 * `appApple/Packages/`. The weekly dependency update moves only the package's files. On 2026-11-29 the app's
 * file was still on GRDB 7.11.1 while the package was on 7.12.0, which nothing reported.
 *
 * The files are found by walking `appApple/`, never from a typed list.
 */
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

/** Returns one message per library whose version or revision differs between lock files. */
function disagreements(files) {
    const seen = new Map();
    const problems = [];
    for (const { name, text } of files) {
        for (const pin of JSON.parse(text).pins) {
            const here = `${pin.state.version ?? ''}@${pin.state.revision}`;
            const first = seen.get(pin.identity);
            if (!first) seen.set(pin.identity, { here, name });
            else if (first.here !== here) problems.push(`${pin.identity}: ${first.name} has ${first.here}, ${name} has ${here}`);
        }
    }
    for (const [identity] of seen) {
        for (const { name, text } of files) {
            if (!JSON.parse(text).pins.some((p) => p.identity === identity)) problems.push(`${identity}: missing from ${name}`);
        }
    }
    return problems;
}

let failed = 0;
function check(ok, label) {
    console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${label}`);
    if (!ok) failed++;
}

const files = execFileSync('git', ['ls-files', 'appApple/**/Package.resolved'], { cwd: ROOT, encoding: 'utf8' })
    .split('\n').filter(Boolean)
    .map((name) => ({ name, text: fs.readFileSync(path.join(ROOT, name), 'utf8') }));

check(files.length >= 2, `found the app's and the package's lock files (${files.length})`);
const problems = disagreements(files);
check(problems.length === 0, 'every shared library is on the same version in all of them');
problems.forEach((p) => console.log(`        ${p}`));
if (problems.length) console.log('        To fix: copy the "pins" entries from appApple/Packages/iHymnsKit/Package.resolved into the app\'s file\n        (see appApple/dev-docs/Native-Xcode-Migration.md, "Dependency updates").');

/* Self-test: change one file's revision in memory and the check must notice. */
if (files.length >= 2) {
    const broken = JSON.parse(files[0].text);
    broken.pins[0].state.revision = '0'.repeat(40);
    check(disagreements([{ name: files[0].name, text: JSON.stringify(broken) }, ...files.slice(1)]).length > 0,
        'self-test: a changed revision is caught');
    const emptied = { name: files[0].name, text: JSON.stringify({ pins: [] }) };
    check(disagreements([emptied, ...files.slice(1)]).length > 0, 'self-test: a library missing from one file is caught');
}

console.log(failed === 0 ? '\nAll checks passed.' : `\n${failed} check(s) failed.`);
process.exit(failed === 0 ? 0 : 1);
