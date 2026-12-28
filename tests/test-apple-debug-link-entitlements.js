/**
 * tests/test-apple-debug-link-entitlements.js (#2396 Part A)
 *
 * ELI5: Debug builds installed straight from Xcode may fetch the website's link-permission file directly
 * (`?mode=developer`), so link testing does not wait for Apple's saved copy. That switch must NEVER reach
 * a Release / TestFlight / App Store build. This guard reads the project file and the entitlements files
 * from the tree and checks: Release has no `mode=developer`; Debug has it on EVERY applinks line; and the
 * Debug file lists exactly the same domains as the Release file.
 *
 * Run: node tests/test-apple-debug-link-entitlements.js  (add --self-test to prove it can fail)
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
const ROOT = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'appApple');

function settingsOf(pbx, cfgName) {
  // every XCBuildConfiguration block of this name that sets CODE_SIGN_ENTITLEMENTS for the iHymns app
  const out = [];
  const re = /\/\* (Debug|Release) \*\/ = \{\s*isa = XCBuildConfiguration;\s*buildSettings = \{([\s\S]*?)\n\t\t\t\};/g;
  let m;
  while ((m = re.exec(pbx))) {
    if (m[1] !== cfgName) continue;
    const base = /^\s*CODE_SIGN_ENTITLEMENTS = "?([^";]*iHymns[^";/]*\.entitlements)"?;/m.exec(m[2]);
    const mac = /CODE_SIGN_ENTITLEMENTS\[sdk=macosx\*\]"? = "?([^";]+)"?;/.exec(m[2]);
    if (base && /Generated\//.test(base[1]) && mac) out.push({ ios: base[1], mac: mac[1] });
  }
  return out;
}
function applinks(file) {
  const t = fs.readFileSync(path.join(ROOT, file), 'utf8');
  return [...t.matchAll(/<string>(applinks:[^<]*)<\/string>/g)].map((x) => x[1]);
}
function check(pbx, read) {
  const errs = [];
  const dbg = settingsOf(pbx, 'Debug'), rel = settingsOf(pbx, 'Release');
  if (dbg.length !== 1 || rel.length !== 1) return ['expected one Debug and one Release iHymns app config, got ' + dbg.length + '/' + rel.length];
  for (const kind of ['ios', 'mac']) {
    const d = read(dbg[0][kind]), r = read(rel[0][kind]);
    if (d.length === 0 || r.length === 0) errs.push(kind + ': no applinks lines found');
    if (dbg[0][kind] === rel[0][kind]) errs.push(kind + ': Debug and Release share one entitlements file');
    if (r.some((l) => /mode=/.test(l))) errs.push(kind + ': Release applinks line carries a mode');
    if (!d.every((l) => /\?mode=developer$/.test(l))) errs.push(kind + ': a Debug applinks line lacks ?mode=developer');
    const strip = (a) => a.map((l) => l.replace(/\?mode=developer$/, '')).sort().join('|');
    if (strip(d) !== strip(r)) errs.push(kind + ': Debug and Release list different domains');
  }
  const relText = rel.flatMap((x) => [x.ios, x.mac]).map((f) => fs.readFileSync(path.join(ROOT, f), 'utf8')).join('');
  if (/mode=developer/.test(relText)) errs.push('Release file text contains mode=developer');
  return errs;
}

const pbx = fs.readFileSync(path.join(ROOT, 'iHymns.xcodeproj', 'project.pbxproj'), 'utf8');
const read = (f) => applinks(f);
if (process.argv.includes('--self-test')) {
  // mutation: point Release at the Debug files, and drop a Debug mode, and each must fail
  const d = settingsOf(pbx, 'Debug')[0];
  const rel0 = settingsOf(pbx, 'Release')[0];
  const bad1 = pbx.replace('CODE_SIGN_ENTITLEMENTS = ' + rel0.ios + ';', 'CODE_SIGN_ENTITLEMENTS = ' + d.ios + ';');
  const e1 = check(bad1, read);
  const e2 = check(pbx, (f) => read(f).map((l, i) => (i === 0 ? l.replace('?mode=developer', '') : l)));
  const e3 = check(pbx, (f) => (/Debug/.test(f) ? read(f).slice(1) : read(f)));
  if (!e1.length || !e2.length || !e3.length) { console.error('SELF-TEST FAILED: a mutation passed', e1, e2, e3); process.exit(1); }
  console.log('self-test ok: 3 mutations all caught');
}
const errs = check(pbx, read);
if (errs.length) { console.error('FAIL\n' + errs.join('\n')); process.exit(1); }
console.log('ok: Release clean, Debug has mode=developer on every applinks line, domains match');
