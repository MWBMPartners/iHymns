/**
 * tests/test-avatar-photo-ui.js - choosing, cropping and showing a profile picture (accounts plan W11, #2300)
 *
 * ELI5
 * ----
 * Checks the browser half of avatars: the crop arithmetic never picks a square outside the picture, files the
 * server would refuse are refused here first with a plain sentence, the browser's limits are the SAME numbers the
 * server uses, a person who made no choice is never sent to an outside service, and only a picture address on THIS
 * site is ever drawn as an uploaded photo (so a tampered saved record cannot point the header at somebody else's site).
 *
 * Detailed (rule #34): the limits are read from includes/avatar.php, not typed here; the wiring checks read settings.js and
 * user-auth.js from the tree with comments removed. Mutation proofs (recorded in the W11 commit): the crop clamp removed,
 * the same-site check on the photo address removed, a Content-Type header added to the upload (it would break the multipart
 * boundary), and the file-size limit changed in one place only each turn this red.
 *
 * Usage: node tests/test-avatar-photo-ui.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const PUB = path.join(__dirname, '..', 'appWeb', 'public_html');
const MODULES = path.join(PUB, 'js', 'modules');
const MOD = process.env.IHYMNS_AVATAR_UI_MODULES || MODULES;
let failures = 0;
const check = (label, cond, detail = '') => {
    console.log((cond ? '  PASS  ' : '  FAIL  ') + label + (cond || !detail ? '' : ' - ' + String(detail).slice(0, 300)));
    if (!cond) failures++;
};
const strip = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:'"`])\/\/[^\n]*/g, '$1');

const crop = await import(pathToFileURL(path.join(MOD, 'avatar-crop.js')).href);
const svc = await import(pathToFileURL(path.join(MOD, 'avatar-services.js')).href);

console.log('1. the crop never leaves the picture');
const sizes = [[400, 200], [200, 400], [512, 512], [1, 1], [4000, 3000], [3000, 4000]];
let allInside = true; let bad = '';
for (const [w, h] of sizes) {
    for (const zoom of [0, 0.5, 1, 1.5, 2, 3, 4, 99, NaN, -2, '2']) {
        for (const pan of [-1, 0, 0.3, 0.5, 1, 2, NaN, undefined]) {
            const r = crop.cropRect(w, h, zoom, pan, pan);
            const ok = r.side >= 1 && r.side <= Math.min(w, h) + 1e-9 && r.sx >= -1e-9 && r.sy >= -1e-9 && r.sx + r.side <= w + 1e-9 && r.sy + r.side <= h + 1e-9 && Number.isFinite(r.sx + r.sy + r.side);
            if (!ok) { allInside = false; bad = JSON.stringify({ w, h, zoom, pan, r }); }
        }
    }
}
check('for every size, zoom and move (including nonsense) the square is inside the picture', allInside, bad);
let r = crop.cropRect(400, 200, 1, 0.5, 0.5);
check('a wide picture at zoom 1, centred: the full height square from the middle', r.side === 200 && r.sx === 100 && r.sy === 0);
r = crop.cropRect(400, 200, 2, 0, 0);
check('zoom 2 moved fully to the corner: half-size square at 0,0', r.side === 100 && r.sx === 0 && r.sy === 0);
r = crop.cropRect(400, 200, 2, 1, 1);
check('zoom 2 moved fully to the far corner: the square ends exactly at the picture edge', r.sx + r.side === 400 && r.sy + r.side === 200);

console.log('2. files the server would refuse are refused here first');
check('a JPEG, PNG and WebP of a sensible size pass', ['image/jpeg', 'image/png', 'image/webp'].every(t => crop.avatarFileProblem({ type: t, size: 1000 }) === ''));
check('an SVG is refused', crop.avatarFileProblem({ type: 'image/svg+xml', size: 1000 }) !== '');
check('a GIF is refused', crop.avatarFileProblem({ type: 'image/gif', size: 1000 }) !== '');
check('no file, and a file with no type, are refused', crop.avatarFileProblem(null) !== '' && crop.avatarFileProblem({ type: '', size: 10 }) !== '');
check('an empty file is refused', crop.avatarFileProblem({ type: 'image/png', size: 0 }) !== '');
check('exactly the limit passes and one byte more is refused', crop.avatarFileProblem({ type: 'image/png', size: crop.AVATAR_MAX_BYTES }) === '' && crop.avatarFileProblem({ type: 'image/png', size: crop.AVATAR_MAX_BYTES + 1 }) !== '');

console.log('3. the browser and the server use the same limits');
const php = strip(fs.readFileSync(path.join(PUB, 'includes', 'avatar.php'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, ''));
const phpMax = php.match(/const USER_AVATAR_PHOTO_MAX_BYTES = (\d+) \* 1024 \* 1024;/);
const phpSize = php.match(/const USER_AVATAR_PHOTO_SIZE = (\d+);/);
check('the size limit is the same number (' + (phpMax && phpMax[1]) + ' MB)', !!phpMax && Number(phpMax[1]) * 1024 * 1024 === crop.AVATAR_MAX_BYTES);
check('the cut-out size is the same number (' + (phpSize && phpSize[1]) + ')', !!phpSize && Number(phpSize[1]) === crop.AVATAR_OUTPUT_SIZE);
const phpTypes = ['IMAGETYPE_JPEG', 'IMAGETYPE_PNG', 'IMAGETYPE_WEBP'].every(t => php.includes(t));
check('the accepted types are the three the server reads', phpTypes && crop.AVATAR_ACCEPTED_TYPES.join() === 'image/jpeg,image/png,image/webp');

console.log('4. nothing goes to an outside service unless the person chose one');
let fetched = 0;
globalThis.fetch = () => { fetched++; return Promise.reject(new Error('no network in this test')); };
const person = { username: 'sam', display_name: 'Sam Smith', email: 'sam@example.org' };
for (const choice of [undefined, null, '', 'initials', 'none', 'bogus', 'upload']) {
    const a = await svc.resolveAvatar({ ...person, avatar_service: choice }, 64);
    check(`choice ${JSON.stringify(choice)} with no photo gives initials and no address`, a.type === 'initials' && a.url === null && a.initials === 'SS');
}
for (const choice of ['gravatar', 'libravatar', 'dicebear']) {
    const a = await svc.resolveAvatar({ ...person, avatar_service: choice }, 64);
    check(`choice "${choice}" gives an outside address with the scrambled address in it and never the email`, a.type === 'external' && a.url.startsWith('https://') && !a.url.includes('sam@') && !a.url.includes('example.org') && /[0-9a-f]{64}/.test(a.url));
}
check('an outside choice with no email gives initials', (await svc.resolveAvatar({ ...person, email: '', avatar_service: 'gravatar' }, 64)).type === 'initials');
check('resolving a picture never makes a request itself (the browser only asks when it draws the picture)', fetched === 0);

console.log('5. only a picture from this site is drawn as an uploaded photo');
const good = await svc.resolveAvatar({ ...person, avatar_service: 'upload', avatar_photo_url: '/avatar?id=' + 'a'.repeat(32) }, 64);
check('a same-site photo address is used', good.type === 'photo' && good.url === '/avatar?id=' + 'a'.repeat(32));
for (const evil of ['https://evil.example/x.png', '//evil.example/x.png', 'javascript:alert(1)', 'data:image/svg+xml,<svg/>', '/other?id=1', '']) {
    const a = await svc.resolveAvatar({ ...person, avatar_service: 'upload', avatar_photo_url: evil }, 64);
    check(`a saved photo address of ${JSON.stringify(evil)} is NOT drawn (initials instead)`, a.type === 'initials' && a.url === null);
}

console.log('6. the wiring, read from the real files');
const settings = strip(fs.readFileSync(path.join(MOD, 'settings.js'), 'utf8'));
const upIdx = settings.indexOf('action=avatar_upload');
const upBlock = settings.slice(Math.max(0, upIdx - 200), upIdx + 400);
check('the upload is sent as a form with the field "photo"', upIdx > 0 && /form\.append\('photo'/.test(settings));
check("the upload sets X-Requested-With and does NOT set Content-Type (the browser must add the multipart boundary)", upBlock.includes("'X-Requested-With'") && !/Content-Type/.test(upBlock));
check('the file is checked here before anything is drawn or sent', /avatarFileProblem\(file\)/.test(settings));
check('a removal calls avatar_delete', /action=avatar_delete/.test(settings));
const ua = strip(fs.readFileSync(path.join(MOD, 'user-auth.js'), 'utf8'));
check('the header falls back to initials when a picture cannot load', /el\.onerror = \(\) => \{[\s\S]{0,120}_initialsElement\(av\)/.test(ua));
check('the header never builds a service address itself', !/gravatar|libravatar|dicebear/i.test(ua));
check('the header initials are decorative (hidden from screen readers, the name is beside them)', /setAttribute\('aria-hidden', 'true'\)/.test(ua.slice(ua.indexOf('_initialsElement(av) {'))));

if (failures) { console.log(`\n${failures} FAILED`); process.exit(1); }
console.log('\nAll avatar picture checks passed.');
