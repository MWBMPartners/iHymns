/**
 * #2395 — a sign-in redirect is NOT a successful save. The shared helper
 * js/utils/admin-fetch.js recognises "you were signed out" (HTTP 401, a redirect to
 * /manage/login, or a 200 that is not JSON) and tells the person plainly, without
 * reloading the page (so what they typed stays). Pages that did their own
 * fetch(...) + r.json() must use it: derived from the tree.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const web = path.join(root, 'appWeb/public_html');
let failed = 0;
const ok = (l, c) => { console.log((c ? '  ✅ ' : '  ❌ ') + l); if (!c) failed++; };

const M = await import(path.join(web, 'js/utils/admin-fetch.js'));
const resp = (o) => ({ ok: true, status: 200, redirected: false, url: 'https://x.test/manage/tags', headers: { get: () => 'application/json' }, ...o });
ok('a normal JSON 200 is not signed-out', M.adminResponseSignedOut(resp({})) === false);
ok('a normal JSON 422 (validation) is not signed-out', M.adminResponseSignedOut(resp({ ok: false, status: 422 })) === false);
ok('a 403 is not signed-out (it is "not allowed")', M.adminResponseSignedOut(resp({ ok: false, status: 403 })) === false);
ok('HTTP 401 is signed-out', M.adminResponseSignedOut(resp({ ok: false, status: 401 })) === true);
ok('a followed redirect to /manage/login is signed-out', M.adminResponseSignedOut(resp({ redirected: true, url: 'https://x.test/manage/login' })) === true);
ok('a 200 HTML page is NOT "signed out" (review small item 10)', M.adminResponseSignedOut(resp({ headers: { get: () => 'text/html; charset=utf-8' } })) === false);
ok('...it is an "unexpected reply", which has its own message', M.adminResponseUnexpected(resp({ headers: { get: () => 'text/html; charset=utf-8' } })) === true && M.UNEXPECTED_MESSAGE !== M.SIGNED_OUT_MESSAGE && !/signed out/i.test(M.UNEXPECTED_MESSAGE));
ok('a normal JSON 200 is not unexpected', M.adminResponseUnexpected(resp({})) === false);
ok('a 401 or a login redirect is not "unexpected" (it is signed-out)', M.adminResponseUnexpected(resp({ ok: false, status: 401, headers: { get: () => 'text/html' } })) === false);
{
    let shown = [];
    globalThis.window = { iHymnsToast: { show: (m, k) => shown.push([m, k]) } };
    const r = await M.adminFetch('/x', {}, async () => resp({ headers: { get: () => 'text/html' } }));
    ok('adminFetch on a 200 page: not signed-out, not ok, and the page keeps its own message', r.signedOut === false && r.ok === false && r.unexpected === true && (await r.json()).error === M.UNEXPECTED_MESSAGE && shown.length === 0);
    const r2 = await M.adminFetch('/x', {}, async () => resp({ ok: false, status: 401 }));
    ok('adminFetch on a 401: signed-out and the toast says so', r2.signedOut === true && shown.length === 1 && shown[0][0] === M.SIGNED_OUT_MESSAGE);
    delete globalThis.window;
}
ok('a redirect elsewhere is not, by itself, signed-out', M.adminResponseSignedOut(resp({ redirected: true, url: 'https://x.test/manage/other' })) === false);
ok('the message says the typing is still there and what to do', /still on this page/.test(M.SIGNED_OUT_MESSAGE) && /sign in/i.test(M.SIGNED_OUT_MESSAGE));

/* Tree-derived: every /manage page that does fetch(...) of its own action URL then r.json() */
const stripJs = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:])\/\/.*$/gm, '$1');
/* every admin page / script that uses the helper is found from the tree, not typed here */
const users = [];
const walkDir = (dir) => { for (const e of fs.readdirSync(dir, { withFileTypes: true })) { const p = path.join(dir, e.name); if (e.isDirectory()) { if (e.name !== 'vendor') walkDir(p); } else if (/\.(php|js)$/.test(e.name) && !p.endsWith('js/utils/admin-fetch.js')) { if (/iHymnsAdminFetch\(/.test(stripJs(fs.readFileSync(p, 'utf8')))) users.push(p); } } };
walkDir(path.join(web, 'manage')); walkDir(path.join(web, 'js'));
const names = users.map((p) => path.basename(p));
ok('the scan found the pages that use the helper, including Tags and Languages (' + names.join(', ') + ')', names.includes('tags.php') && names.includes('languages.php'));
for (const p of users) {
    const f = path.basename(p);
    const code = stripJs(fs.readFileSync(p, 'utf8'));
    const bare = (code.match(/[^.\w]fetch\(\s*(URL_|ACTION_URL)/g) || []).length;
    ok(`${f}: no bare fetch() of its own action URL left`, bare === 0);
    const uses = (code.match(/iHymnsAdminFetch\(/g) || []).length;
    const checks = (code.match(/\.signedOut/g) || []).length;
    ok(`${f}: every call checks .signedOut (${uses} calls, ${checks} checks)`, uses > 0 && checks >= uses);
}
const footer = fs.readFileSync(path.join(web, 'manage/includes/admin-footer.php'), 'utf8');
ok('the admin footer loads the helper on every admin page', /utils\/admin-fetch\.js/.test(footer));
const auth = fs.readFileSync(path.join(web, 'manage/includes/auth.php'), 'utf8');
ok('a signed-out script request is answered with HTTP 401 JSON, not a redirect, by the one shared function', /function adminSignedOutResponse[\s\S]{0,400}adminSignedOutDecision[\s\S]{0,300}http_response_code\(401\)/.test(auth));
ok('...which decides by X-Requested-With: XMLHttpRequest and not a page navigation', /xmlhttprequest/.test(auth) && /navigate/.test(auth.slice(auth.indexOf('function adminSignedOutDecision'))));
console.log(failed ? `\n${failed} failed` : '\nall passed');
process.exit(failed ? 1 : 0);
