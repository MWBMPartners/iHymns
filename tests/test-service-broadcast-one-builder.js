/**
 * iHymns — every church service change goes out through the ONE builder (#2423, rule #22/#35)
 *
 * ELI5: the server REPLACES the whole service state on every send, so a second place that built its own state
 * (the old round-step button did: `state:{round}` alone) would wipe the set-list place. This scans the tree and
 * fails if anything other than the leader's controls posts `service_broadcast`, or if the controls post it from
 * more than one place, or if the body is not built from the one state builder.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
let failed = 0;
const ok = (c, m) => { if (!c) { failed++; console.log('FAIL: ' + m); } };

function walk(dir, out) {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        if (e.name === 'vendor' || e.name === 'node_modules') { continue; }
        const p = path.join(dir, e.name);
        if (e.isDirectory()) { walk(p, out); } else if (/\.(js|php)$/.test(e.name)) { out.push(p); }
    }
    return out;
}
const strip = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:'"`\\])\/\/[^\n]*/g, '$1');
const POSTS = /(?:apiCall|apiFetch\w*|fetch)\(\s*['"`][^'"`]*service_broadcast/g;

function scan(files, readFn) {
    const bad = []; let owner = 0;
    for (const f of files) {
        const rel = path.relative(root, f).split(path.sep).join('/');
        if (rel === 'api.php' || rel.startsWith('includes/')) { continue; }
        const src = strip(readFn(f));
        const n = (src.match(POSTS) || []).length;
        if (rel === 'js/modules/service-broadcast.js') { owner = n; } else if (n > 0) { bad.push(rel); }
    }
    return { bad, owner };
}

const files = walk(root, []);
const real = scan(files, (f) => fs.readFileSync(f, 'utf8'));
ok(files.some((f) => f.endsWith('service-broadcast.js')), 'scan finds the leader controls (floor)');
ok(real.owner === 1, 'the leader controls post service_broadcast from exactly one place (found ' + real.owner + ')');
ok(real.bad.length === 0, 'nothing else posts service_broadcast: ' + real.bad.join(', '));

const bc = strip(fs.readFileSync(path.join(root, 'js/modules/service-broadcast.js'), 'utf8'));
ok(/_buildState\(\)\s*\{/.test(bc), 'the one state builder exists');
ok((bc.match(/_buildState\(\)\s*\{/g) || []).length === 1, 'and there is only one');
ok(/_stateBody\(\)[\s\S]*?this\._buildState\(\)/.test(bc), 'the request state is made from the builder');
ok(/const state = this\._stateBody\(\)/.test(bc) && /body\.state = state/.test(bc), '_flush builds the state at send time and puts it in the body');
const proj = strip(fs.readFileSync(path.join(root, 'manage/service-projection.php'), 'utf8'));
ok(!/state\s*:\s*\{\s*round/.test(proj), 'the screen page no longer posts its own state:{round}');
ok(/broadcaster\.setRound\(/.test(proj), 'the round step goes through the broadcaster');

// self-checks: the scanner can fail
{
    const fake = [path.join(root, 'js/modules/service-broadcast.js'), path.join(root, 'manage/x.php')];
    const r = scan(fake, (f) => f.endsWith('x.php') ? "apiCall('service_broadcast', {body:{state:{round:1}}})" : "this.apiCall('service_broadcast', {})");
    ok(r.bad.includes('manage/x.php'), 'mutation: a second poster is caught');
    const r2 = scan(fake, (f) => f.endsWith('x.php') ? '// apiCall(\'service_broadcast\')' : "this.apiCall('service_broadcast', {}); this.apiCall('service_broadcast', {})");
    ok(r2.owner === 2 && r2.bad.length === 0, 'mutation: two posts inside the controls are counted, a comment is ignored');
}
console.log(failed ? failed + ' FAILED' : 'service broadcast one builder: all passed');
process.exit(failed ? 1 : 0);
