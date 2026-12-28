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
ok('a 200 HTML page (the login page) is signed-out', M.adminResponseSignedOut(resp({ headers: { get: () => 'text/html; charset=utf-8' } })) === true);
ok('a redirect elsewhere is not, by itself, signed-out', M.adminResponseSignedOut(resp({ redirected: true, url: 'https://x.test/manage/other' })) === false);
ok('the message says the typing is still there and what to do', /still on this page/.test(M.SIGNED_OUT_MESSAGE) && /sign in/i.test(M.SIGNED_OUT_MESSAGE));

/* Tree-derived: every /manage page that does fetch(...) of its own action URL then r.json() */
const stripJs = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:])\/\/.*$/gm, '$1');
const must = ['tags.php', 'languages.php'];
for (const f of must) {
    const code = stripJs(fs.readFileSync(path.join(web, 'manage', f), 'utf8'));
    const bare = (code.match(/[^.\w]fetch\(\s*(URL_|ACTION_URL)/g) || []).length;
    ok(`${f}: no bare fetch() of its own action URL left`, bare === 0);
    ok(`${f}: uses window.iHymnsAdminFetch`, /iHymnsAdminFetch\(/.test(code));
    const uses = (code.match(/iHymnsAdminFetch\(/g) || []).length;
    const checks = (code.match(/\.signedOut/g) || []).length;
    ok(`${f}: every call checks .signedOut (${uses} calls, ${checks} checks)`, uses > 0 && checks >= uses);
}
const footer = fs.readFileSync(path.join(web, 'manage/includes/admin-footer.php'), 'utf8');
ok('the admin footer loads the helper on every admin page', /utils\/admin-fetch\.js/.test(footer));
const auth = fs.readFileSync(path.join(web, 'manage/includes/auth.php'), 'utf8');
ok('requireAuth answers a script request (X-Requested-With) with HTTP 401, not a redirect', /HTTP_X_REQUESTED_WITH[\s\S]{0,400}http_response_code\(401\)/.test(auth.slice(auth.indexOf('function requireAuth'))));
console.log(failed ? `\n${failed} failed` : '\nall passed');
process.exit(failed ? 1 : 0);
