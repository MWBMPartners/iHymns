/**
 * iHymns — join messages and code rules agree between PHP and JS (#2423, rule #35)
 *
 * ELI5: the server and the browser each know why a join code can be refused and the
 * sentence to show. They must say the same thing. This reads BOTH files and compares
 * the code alphabet, the code length, every reason word and every sentence, and checks
 * that the browser's code check and the server's agree on a table of sample codes.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.join(__dirname, '..', 'appWeb', 'public_html');
const php = fs.readFileSync(path.join(root, 'includes', 'service_mode.php'), 'utf8');
const jsText = fs.readFileSync(path.join(root, 'js', 'utils', 'join-reasons.js'), 'utf8');
let failed = 0;
const ok = (c, m) => { if (!c) { failed++; console.log('FAIL: ' + m); } };

(async () => {
    const mod = await import(pathToFileURL(path.join(root, 'js', 'utils', 'join-reasons.js')).href);

    const alpha = /const SERVICE_MODE_CODE_ALPHABET\s*=\s*'([A-Z0-9]+)'/.exec(php);
    ok(alpha && alpha[1] === mod.JOIN_CODE_ALPHABET, 'code alphabet matches');
    const len = /const SERVICE_MODE_JOIN_CODE_LENGTH\s*=\s*(\d+)/.exec(php);
    ok(len && Number(len[1]) === mod.JOIN_CODE_LENGTH, 'code length matches');
    ok(!/[ILOU01]/.test(mod.JOIN_CODE_ALPHABET), 'alphabet has none of I L O U 0 1');

    // The wrong-site sentence is a PHP constant built from three joined strings.
    const wc = /const SERVICE_MODE_WRONG_CHANNEL_MESSAGE\s*=\s*([\s\S]*?);/.exec(php);
    const wrong = wc ? [...wc[1].matchAll(/'((?:[^'\\]|\\.)*)'/g)].map(m => m[1]).join('') : '';
    const block = /const SERVICE_MODE_JOIN_MESSAGES\s*=\s*\[([\s\S]*?)\n\];/.exec(php);
    ok(!!block, 'PHP message table found');
    const phpMsgs = {};
    if (block) {
        for (const m of block[1].matchAll(/'(\w+)'\s*=>\s*(SERVICE_MODE_WRONG_CHANNEL_MESSAGE|'((?:[^'\\]|\\.)*)')/g)) {
            phpMsgs[m[1]] = m[2] === 'SERVICE_MODE_WRONG_CHANNEL_MESSAGE' ? wrong : m[3].replace(/\\'/g, "'");
        }
    }
    const jsKeys = Object.keys(mod.JOIN_MESSAGES).sort();
    ok(JSON.stringify(Object.keys(phpMsgs).sort()) === JSON.stringify(jsKeys), 'same reason words on both sides');
    for (const k of jsKeys) { ok(phpMsgs[k] === mod.JOIN_MESSAGES[k], 'same sentence for ' + k); }

    // Every reason word the server can send is known to the browser.
    const sent = new Set([...php.matchAll(/serviceMode_joinFailBody\('(\w+)'\)/g)].map(m => m[1]));
    const api = fs.readFileSync(path.join(root, 'api.php'), 'utf8');
    for (const m of api.matchAll(/serviceMode_joinFailBody\('(\w+)'\)/g)) { sent.add(m[1]); }
    for (const w of sent) { ok(jsKeys.includes(w), 'browser knows server reason word ' + w); }

    // Sample codes: the browser check and the server check agree (the server regex is read from the PHP).
    ok(/preg_match\('\/\[ILOU01\]\/', \$code\)/.test(php), 'server bad-character rule is the one the browser copies');
    ok(/\/\[ILOU01\]\/\.test\(code\)/.test(jsText), 'browser bad-character rule present');
    const samples = [['', 'empty'], ['abc', 'wrong_length'], ['ABCDEFG', 'wrong_length'], ['AB1OIL', 'bad_characters'], [' k7 m2 ' + 'pq', null], ['K7M2PQ', null]];
    for (const [raw, want] of samples) { ok(mod.classifyJoinCode(raw).reason === want, `classify '${raw}' -> ${want}`); }
    ok(mod.joinMessage('nonsense', 'server words') === 'server words', 'unknown reason falls back to the server sentence');
    console.log(failed === 0 ? 'join reasons: all passed' : `join reasons: ${failed} failed`);
    process.exit(failed === 0 ? 0 : 1);
})();
