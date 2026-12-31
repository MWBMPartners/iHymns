/**
 * iHymns — an upload stops when its target folder is not set (#2560)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: if nobody told the deploy which folder to upload to, it must stop, not
 * upload into whatever folder it happens to start in.
 *
 * DETAILED: deploy.yml sets the target folder only for main, beta and alpha,
 * and its uploads use `mirror --delete`. A hand-started run on another branch
 * left the folder empty. This test lifts the check out of each workflow and
 * runs it in bash with made-up folder names, so it tests the deployed text.
 *
 * @see https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepsrun
 */
import assert from 'node:assert';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';

const dir = new URL('../.github/workflows/', import.meta.url);
const read = (name) => readFileSync(new URL(name, dir), 'utf8');

const DEPLOY_STEP = 'Check the upload folders are set';
const CHANGELOG_STEP = 'Resolve SFTP upload settings';

/* Folder values that must never be uploaded to, and ones that must pass. */
const UNSAFE = ['', '.', '/', './', '//', '/.', '..', '   '];
const SAFE = ['/srv/example/site/public_html/', '/public_html', 'site/public_html_dev', 'public_html_beta/', '/a.b/.hidden'];

/** The steps of a workflow with one job, as { name, text }. */
const steps = (yml) => yml.split(/\n(?= {6}- )/).slice(1).map((text) => ({
    name: ((text.match(/^ {6}- name: (.+)$/m) || [])[1] || '').trim(),
    text,
}));

/** A step's `run:` script, or '' when there is no such step. */
function script(yml, name) {
    const step = steps(yml).find((s) => s.name === name);
    const body = step && step.text.split(/^ {8}run: \|\n/m)[1];
    if (!body) return '';
    const lines = [];
    for (const line of body.split('\n')) {
        if (line !== '' && !line.startsWith('          ')) break;
        lines.push(line.slice(10));
    }
    return lines.join('\n');
}

function bash(code, env) {
    const tmp = mkdtempSync(path.join(tmpdir(), 'deploy-guard-'));
    try {
        const out = path.join(tmp, 'output');
        writeFileSync(out, '');
        const run = spawnSync('bash', ['--noprofile', '--norc', '-eo', 'pipefail', '-c', code],
            { env: { PATH: process.env.PATH, GITHUB_OUTPUT: out, ...env }, encoding: 'utf8' });
        return { status: run.status, log: run.stdout + run.stderr };
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
}

/** What is wrong with deploy.yml's check; empty when it is safe. */
function deployProblems(yml) {
    const found = [];
    const all = steps(yml);
    const at = all.findIndex((s) => s.name === DEPLOY_STEP);
    const first = all.findIndex((s) => /\blftp -[fu] /.test(s.text));
    if (at < 0) return ['no check step'];
    if (first < 0) return ['no upload step found: update this test'];
    if (at > first) found.push('the check runs after an upload');
    if (/^ {8}(if|continue-on-error):/m.test(all[at].text)) found.push('the check can be skipped or ignored');

    /* Every place an upload takes its folder from must be one the check reads. */
    const sources = (text) => [...text.matchAll(/^ {10}\w*(?:REMOTE|TARGET|PRIVATE)_PATH: (.+)$/gm)].map((m) => m[1]);
    const checked = new Set(sources(all[at].text));
    for (const step of all) {
        for (const source of sources(step.text)) {
            if (!checked.has(source)) found.push(`${step.name} uploads to a folder the check does not read`);
        }
    }

    const code = script(yml, DEPLOY_STEP);
    const good = '/srv/example/site/public_html/';
    const run = (remote, privatePath) => bash(code, { REMOTE_PATH: remote, PRIVATE_PATH: privatePath });
    for (const value of UNSAFE) {
        const r = run(value, '');
        if (r.status === 0 || !r.log.includes('::error::')) found.push(`target ${JSON.stringify(value)} is not stopped`);
        /* An unset private folder is allowed: those steps skip themselves. */
        if (value !== '' && run(good, value).status === 0) found.push(`private folder ${JSON.stringify(value)} is not stopped`);
    }
    for (const value of SAFE) {
        for (const [remote, privatePath] of [[value, ''], [good, value]]) {
            const r = run(remote, privatePath);
            if (r.status !== 0) found.push(`a normal folder is refused: ${value}`);
            if (r.log.includes(value)) found.push('a server folder is printed in the log');
        }
    }
    return found;
}

/** What is wrong with changelog.yml's check; empty when it is safe. */
function changelogProblems(yml) {
    const code = script(yml, CHANGELOG_STEP).replaceAll('${{ github.ref_name }}', '$REF');
    if (!code) return ['no settings step'];
    const found = [];
    for (const REF of ['main', 'beta']) {
        const key = REF === 'main' ? 'SFTP_LIVE_PATH' : 'SFTP_BETA_PATH';
        const run = (value, auth) => bash(code, { REF, RAW_PORT: '', SFTP_KEY: '', SFTP_PASSWORD: auth, [key]: value });
        for (const value of UNSAFE) {
            if (run(value, 'x').status === 0) found.push(`${REF}: target ${JSON.stringify(value)} is not stopped`);
        }
        for (const value of SAFE) {
            const r = run(value, 'x');
            if (r.status !== 0 || r.log.includes(value)) found.push(`${REF}: a normal folder is refused or printed`);
        }
        /* With no sign-in details the upload is skipped, as before. */
        if (run('', '').status !== 0) found.push(`${REF}: a skipped upload now fails`);
    }
    return found;
}

/* A new workflow that uploads needs its own check here. */
assert.deepStrictEqual(
    readdirSync(dir).filter((f) => /\.ya?ml$/.test(f) && /\blftp -[fu] /.test(read(f))).sort(),
    ['changelog.yml', 'deploy.yml'],
    'a workflow uploads by lftp and has no target-folder check in this test',
);

const deploy = read('deploy.yml');
const changelog = read('changelog.yml');
assert.deepStrictEqual(deployProblems(deploy), [], 'deploy.yml can upload to a folder that is not set');
assert.deepStrictEqual(changelogProblems(changelog), [], 'changelog.yml can upload to a folder that is not set');

/* The checks must be able to fail. */
const broken = (yml, from, to, check) => {
    const changed = yml.replace(from, to);
    assert.notStrictEqual(changed, yml, `mutation did not apply: ${from}`);
    assert.ok(check(changed).length > 0, `the test did not notice: ${from}`);
};
broken(deploy, `name: ${DEPLOY_STEP}`, 'name: Something else', deployProblems);
broken(deploy, `name: ${DEPLOY_STEP}`, `name: ${DEPLOY_STEP}\n        if: false`, deployProblems);
broken(deploy, 'exit 1 # unsafe target', 'exit 0', deployProblems);
broken(deploy, 'exit 1 # unsafe private folder', 'exit 0', deployProblems);
broken(changelog, 'exit 1 # unsafe target', 'exit 0', changelogProblems);

console.log('PASS: an upload stops when its target folder is not set');
