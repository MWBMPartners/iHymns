/**
 * iHymns — the live features keep ONE set of names in every sentence a person reads (#2423, D-135)
 *
 * ELI5: a quick session anyone can start from a song is "Go Live". A church's own service, with a code
 * on the big screen, is a "church service". Followers have ONE button, "Join live". "Service mode" belongs
 * to the set-list screen only (D-037). This scans the whole web app (and the user documents) and fails
 * when an old name creeps back into text a person reads.
 *
 * The list of files comes from the tree (every .php/.js under appWeb/public_html, plus wiki/*.md and the
 * top-level user documents) — never a typed list (rule #34). Comments are stripped first, because code
 * comments may still name the old internal history. Internal names (route addresses such as
 * /manage/service-projection, table names, migration file names, identifiers) are never matched, because
 * every banned phrase has a space and capital letters.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repo = path.join(__dirname, '..');
const web = path.join(repo, 'appWeb', 'public_html');

/** Old name -> what to say now. Capital letters matter: lower-case "service mode" is the set-list screen. */
export const BANNED = [
    ['Live Follow', 'Go Live'],
    ['Quick Live Follow', 'Go Live'],
    ['Service Mode', 'church service (or "Service mode" for the set-list screen only)'],
    ['Projector Screen', 'Church service screen'],
    ['Projector screen', 'Church service screen'],
    ['Lead a Service', 'Lead a church service'],
    ['Join a live service', 'Join live'],
    ['Join Live', 'Join live'],
    ['Join service', 'Join live'],
    ['Join live session', 'Join live'],
    ['Live Service setup', 'Church service setup'],
    ['Live Services', 'Live'],
];

const SKIP_DIRS = new Set(['vendor', 'node_modules', '.git', 'lib']);
const walk = (dir, exts, out = []) => {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        if (SKIP_DIRS.has(e.name)) continue;
        const p = path.join(dir, e.name);
        if (e.isDirectory()) walk(p, exts, out);
        else if (exts.includes(path.extname(e.name))) out.push(p);
    }
    return out;
};

/** Drop comments so history notes in code do not count. Keeps strings (including "https://"). */
export const stripComments = (src, ext) => {
    let s = src.replace(/<!--[\s\S]*?-->/g, '').replace(/\/\*[\s\S]*?\*\//g, '');
    if (ext === '.md') return src.replace(/<!--[\s\S]*?-->/g, '');
    return s.split('\n').filter(l => !/^\s*(\/\/|#|\*)/.test(l)).map(l => l.replace(/(^|\s)\/\/\s.*$/, '$1')).join('\n');
};

export const findOldNames = (text) => {
    const hits = [];
    const lines = text.split('\n');
    lines.forEach((line, i) => {
        for (const [bad, good] of BANNED) {
            if (line.includes(bad)) hits.push({ line: i + 1, bad, good, text: line.trim().slice(0, 120) });
        }
    });
    return hits;
};

const run = () => {
    let failed = 0;
    const fail = (m) => { failed++; console.log('FAIL: ' + m); };
    const files = [
        ...walk(web, ['.php', '.js']),
        ...walk(path.join(repo, 'wiki'), ['.md']),
        ...walk(path.join(repo, 'help'), ['.md']),   /* the user guides the app's Help pages show (review item 8) */
        ...['README.md'].map(f => path.join(repo, f)).filter(f => fs.existsSync(f)),
    ];
    if (!files.some(f => f.includes(`${path.sep}help${path.sep}live-follow.md`))) fail('the help guides were not scanned');
    if (files.length < 100) fail('expected to scan the whole web app, found only ' + files.length + ' files');
    for (const f of files) {
        const ext = path.extname(f);
        const hits = findOldNames(stripComments(fs.readFileSync(f, 'utf8'), ext));
        for (const h of hits) fail(`${path.relative(repo, f)}: "${h.bad}" -> say "${h.good}": ${h.text}`);
    }

    // The guard can fail: feed it sentences that must be caught and ones that must pass.
    const must = ['Tap Join a live service now', 'Leading with Live Follow', 'Lead a Service from a phone', '<h1>Projector Screen</h1>', "'Quick Live Follow'", 'Service Mode is on'];
    const mustNot = ['Join live', 'Church service screen', 'Service mode (set list)', '// Service Mode history note', '/* Live Follow */ x', '/manage/service-projection'];
    for (const t of must) if (findOldNames(stripComments(t, '.php')).length === 0) fail('guard missed: ' + t);
    for (const t of mustNot) if (findOldNames(stripComments(t, '.php')).length !== 0) fail('guard wrongly flagged: ' + t);

    // The one-button wording is the same on every surface a follower sees.
    const read = (rel) => fs.readFileSync(path.join(web, rel), 'utf8');
    if (!/>Join live\s*</.test(read('includes/pages/home.php'))) fail('home page button must read "Join live"');
    if (!read('js/modules/live-follow.js').includes(">Join live'")) fail('song page button must read "Join live"');
    if (!read('manage/service-projection.php').includes('tap <strong>Join live</strong>')) fail('big screen must say "Join live"');

    console.log(failed ? `live names: ${failed} failed` : `live names: all passed (${files.length} files scanned)`);
    process.exit(failed ? 1 : 0);
};
if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) run();
