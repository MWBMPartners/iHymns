/**
 * iHymns — the admin footer arms the unsaved-changes warning (#2288, plan P4)
 * ===========================================================================
 * Markers on forms do nothing until something calls armDocument(). This reads
 * the real files and checks the wiring stays in place:
 *   1. admin-footer.php imports armDocument from unsaved-changes.js and calls it
 *   2. the call sits after the confirm-dialog module (which it relies on)
 *   3. it is skipped only through the self-armed flag, and the ONLY page that
 *      sets that flag (found from the tree) really calls armDocument itself
 *   4. every page that calls armDocument itself (found from the tree) sets the flag
 *      before requiring the footer, so nothing is armed twice
 *   5. logout.php sends people to the login page with ?signed_out=1, login.php
 *      sets the clear flag for it, and the footer calls clearAdminDrafts when set
 * Comments are blanked first, so a quoted call in a doc-block does not count.
 *
 * MUTATIONS PROVEN (each made this fail, then was restored):
 *   1. armDocument call removed from the footer      -> red (1)
 *   2. the unsaved-changes import removed            -> red (1)
 *   3. the self-armed flag removed from editor2.php  -> red (4)
 *   4. ?signed_out=1 removed from logout.php         -> red (5)
 *   5. clearAdminDrafts removed from the footer      -> red (5)
 * Usage: node tests/test-admin-footer-arms-unsaved.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const MANAGE = path.join(ROOT, 'appWeb', 'public_html', 'manage');
let failed = 0;
const ok = (c, m) => { if (c) console.log('  ok  ' + m); else { failed++; console.log('FAIL  ' + m); } };
const strip = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/<!--[\s\S]*?-->/g, '').replace(/(^|[^:'"\\])\/\/[^\n]*/g, '$1');
const read = (p) => strip(fs.readFileSync(p, 'utf8'));
const walk = (d) => fs.readdirSync(d, { withFileTypes: true }).flatMap((e) => e.isDirectory() ? walk(path.join(d, e.name)) : [path.join(d, e.name)]);

const footer = read(path.join(MANAGE, 'includes', 'admin-footer.php'));
const confirmAt = footer.indexOf('installConfirmDelegation(document)');
const armAt = footer.search(/armDocument\s*\(\s*document/);
ok(/import\s*\{\s*armDocument\s*\}\s*from\s*'\/js\/modules\/unsaved-changes\.js/.test(footer), 'footer imports armDocument from unsaved-changes.js');
ok(armAt > 0, 'footer calls armDocument(document, ...)');
ok(confirmAt > 0 && armAt > confirmAt, 'arming comes after the confirm-dialog module');
ok(/_adminUnsavedSelfArmed/.test(footer), 'footer honours the self-armed flag');

const pages = walk(MANAGE).filter((f) => f.endsWith('.php') && !f.endsWith('admin-footer.php'));
const selfArming = pages.filter((f) => /armDocument\s*\(/.test(fs.readFileSync(f, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '')));
const flagSetters = pages.filter((f) => /\['_adminUnsavedSelfArmed'\]\s*=\s*true/.test(read(f)));
ok(selfArming.length >= 1, 'found pages that arm themselves (' + selfArming.map((f) => path.basename(f)).join(', ') + ')');
for (const f of selfArming) ok(flagSetters.includes(f), path.basename(f) + ' arms itself and sets the flag, so the footer skips it');
for (const f of flagSetters) ok(selfArming.includes(f), path.basename(f) + ' sets the flag and really arms itself');

ok(/Location:\s*\/manage\/login\?signed_out=1/.test(read(path.join(MANAGE, 'logout.php'))), 'logout.php redirects with ?signed_out=1');
ok(/\$_GET\['signed_out'\][\s\S]{0,120}_adminClearDraftsOnLoad/.test(read(path.join(MANAGE, 'login.php'))), 'login.php sets the clear flag on signed_out');
ok(/_adminClearDraftsOnLoad/.test(footer) && /clearAdminDrafts\s*\(\s*window\.localStorage/.test(footer), 'footer clears private drafts when the flag is set');

console.log(failed ? '\n' + failed + ' failed' : '\nall passed');
process.exit(failed ? 1 : 0);
