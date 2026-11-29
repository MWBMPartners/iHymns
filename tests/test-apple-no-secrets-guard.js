/**
 * iHymns — the Apple secrets check can actually fail.
 *
 * ELI5: puts a fake secret in a throwaway folder and makes sure the check complains.
 *
 * WHY: `appApple/Scripts/no-secrets-grep.sh` passed for its whole life with a planted private key, because
 * grep's file filters sat after `--` and every run ended in grep's "error" status, which read as "nothing found".
 * It also searched its own log under `build/` until the disk filled. This RUNS the real script on small copies.
 */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const SCRIPT = path.join(ROOT, 'appApple/Scripts/no-secrets-grep.sh');

/* Built from pieces so this file never holds anything that looks like a secret itself. */
const KEY_HEADER = ['-----BEGIN', 'PRIVATE KEY-----'].join(' ');
const VALUE = 'A1b2'.repeat(8);
const TOKEN = `let apiKey = "${VALUE}"`;

/** Runs a copy of the script over a temporary appApple/ holding `files`. */
function run(files) {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'ihymns-secrets-'));
    try {
        for (const [name, text] of Object.entries({ 'Scripts/no-secrets-grep.sh': fs.readFileSync(SCRIPT, 'utf8'), ...files })) {
            fs.mkdirSync(path.dirname(path.join(dir, name)), { recursive: true });
            fs.writeFileSync(path.join(dir, name), text);
        }
        const r = spawnSync('bash', [path.join(dir, 'Scripts/no-secrets-grep.sh')], { encoding: 'utf8', timeout: 20000, maxBuffer: 1e6 });
        return { status: r.status, out: `${r.stdout}${r.stderr}` };
    } finally {
        fs.rmSync(dir, { recursive: true, force: true });
    }
}

let failed = 0;
const check = (ok, label) => { console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${label}`); if (!ok) failed++; };

check(run({
    'Apps/Fine.swift': 'let apiKey = loadFromKeychain()\nsignIn(token: response.sessionTokenFromTheServer)\n',
    'dev-docs/Guide.md': `paste the whole file, including \`${KEY_HEADER}\`\n`,
    'Packages/Kit/Tests/Fixtures/join.json': `{"presenceToken": "${VALUE}"}\n`,
}).status === 0, 'ordinary code, a guide quoting the key header, and test data pass');
for (const [label, name, text] of [
    ['a private key in a Swift file', 'Apps/Leak.swift', `${KEY_HEADER}\n`],
    ['a private key in a JSON file', 'Config/leak.json', `${KEY_HEADER}\n`],
    ['a long token given to a secret-named field', 'Apps/Token.swift', `${TOKEN}\n`],
    ['a key saved as its own .p8 file', 'Config/AuthKey_X.p8', `${KEY_HEADER}\n`],
    ['a token with a Swift type written out', 'Apps/Typed.swift', `let apiKey: String = "${VALUE}"\n`],
    ['a plain token constant', 'Apps/Plain.swift', `let token = "${VALUE}"\n`],
    ['a hard-coded Bearer header', 'Apps/Header.swift', `request.setValue("Bearer ${VALUE}", forHTTPHeaderField: h)\n`],
    ['a private key even inside Tests/', 'Packages/Kit/Tests/key.pem', `${KEY_HEADER}\n`],
    ['an unquoted value in a settings file', 'Config/Leak.xcconfig', `API_KEY = ${VALUE}\n`],
    ['a token in a JSON file', 'Config/token.json', `{"apiKey": "${VALUE}"}\n`],
]) {
    const r = run({ [name]: text });
    check(r.status === 1 && r.out.includes(`${name}:1`), `${label} is refused, naming the file and line`);
    check(!r.out.includes(text.trim()) && !r.out.includes(VALUE), `${label}: the matched text is not printed`);
}
check(run({ 'build/check-1/Copy.swift': `${KEY_HEADER}\n`, '.build/x/Copy.swift': `${TOKEN}\n` }).status === 0,
    'build output folders are not searched');

console.log(failed === 0 ? '\nAll checks passed.' : `\n${failed} check(s) failed.`);
process.exit(failed === 0 ? 0 : 1);
