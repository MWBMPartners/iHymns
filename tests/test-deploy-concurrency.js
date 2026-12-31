/**
 * iHymns — deploys that write to the same server folders must take turns (#2513)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: the live, beta and test sites each have their own web folder, but some
 * folders beside them are one folder shared by all three. Two uploads into a
 * shared folder at the same moment get in each other's way and one fails.
 *
 * DETAILED: deploy.yml uploads `.sql/`, `data_share/` and `.auth/` to the
 * parent of the channel's web folder, and `private_html/` to a single path.
 * While it does, its concurrency group must be the same for every branch.
 * `queue: max` matters as much: without it GitHub keeps only ONE waiting run
 * per group and cancels the others, so a shared group alone would silently
 * drop deploys.
 *
 * @see https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#concurrency
 */
import assert from 'node:assert';
import { readFileSync } from 'node:fs';

const yml = readFileSync(new URL('../.github/workflows/deploy.yml', import.meta.url), 'utf8');

/** What is wrong with this workflow text; empty when it is safe. */
function problems(text) {
    const code = text.split('\n').filter((l) => !l.trim().startsWith('#')).join('\n');
    const shared = /dirname "\$REMOTE_PATH"\)\/|secrets\.SFTP_PRIVATE_PATH/.test(code);
    if (!shared) return [];
    const block = (code.match(/^concurrency:\n((?:[ \t]+.*\n|\n)+)/m) || [])[1] || '';
    const value = (key) => ((block.match(new RegExp(`^\\s+${key}:\\s*(.+?)\\s*$`, 'm')) || [])[1]);
    const found = [];
    if (!value('group')) found.push('no concurrency group');
    else if (value('group').includes('${{')) found.push('the group differs between branches');
    if (value('queue') !== 'max') found.push('waiting deploys can be cancelled (queue is not max)');
    if (value('cancel-in-progress') !== 'false') found.push('a running upload can be cancelled');
    return found;
}

assert.deepStrictEqual(problems(yml), [], 'deploy.yml lets uploads into shared folders collide or be dropped');

/* The check must be able to fail. */
const bad = (from, to) => problems(yml.replace(from, to)).length > 0;
assert.ok(bad(/^  group: .*$/m, '  group: deploy-${{ github.ref_name }}'), 'a per-branch group must be refused');
assert.ok(bad(/^  queue: max$/m, ''), 'a missing queue: max must be refused');
assert.ok(bad(/^  cancel-in-progress: false$/m, '  cancel-in-progress: true'), 'cancelling must be refused');

/* Server folder paths must be hidden from the build log before they are used. */
function unhidden(text) {
    const found = [];
    for (const step of text.split(/^ {6}- /m)) {
        const lines = step.split('\n').map((l) => l.trim()).filter((l) => l && !l.startsWith('#'));
        const names = lines.map((l) => (l.match(/^(\w+_PATH)=\$\(dirname /) || [])[1]).filter(Boolean);
        if (step.includes('secrets.SFTP_PRIVATE_PATH')) names.push('REMOTE_PATH');
        /* The web upload steps take the path from an earlier step. */
        if (step.includes('REMOTE_PATH: ${{ steps.target.outputs.remote_path }}') && step.includes('lftp')
            && !lines.includes('echo "::add-mask::${REMOTE_PATH%/}"')) {
            found.push(`${lines[0]}: web upload`);
        }
        for (const name of names) {
            const first = lines.indexOf(`echo "::add-mask::$${name}"`);
            const second = lines.indexOf(`echo "::add-mask::\${${name}%/}"`);
            const use = lines.findIndex((l) => new RegExp(`\\$\\{?${name}\\b`).test(l)
                && !l.includes('::add-mask::') && !l.startsWith('if [[ -z'));
            if (first < 0 || second < 0 || (use >= 0 && use < Math.max(first, second))) {
                found.push(`${lines[0]}: ${name}`);
            }
        }
    }
    return found;
}

assert.deepStrictEqual(unhidden(yml), [], 'deploy.yml can print a server folder path in the build log');
assert.ok(unhidden(yml.replace(/^.*::add-mask::\$SQL_PATH.*\n/m, '')).length > 0, 'a missing mask must be refused');
assert.ok(unhidden(yml.replace(/^.*::add-mask::\$\{REMOTE_PATH%\/\}.*\n/gm, '')).length > 0, 'a missing trailing-slash mask must be refused');

console.log('PASS: deploys that share server folders take turns and none is dropped; server paths are hidden');
