/**
 * tests/test-settings-badges.js - Settings as one page: badges in words, jump links, old tab links (#2300, plan phase W9)
 *
 * ELI5
 * ----
 * Settings is one page with twelve sections. Each setting has a small label in words saying where it applies. This test
 * checks that the words the server prints and the words the browser swaps in agree; that every setting in the shared
 * settings list (settings-sync-registry.js, the one rule #52 list) is on the page; that every link anywhere in the site
 * that points at "/settings#tab-profile" or "#tab-app" (the two old tabs) still lands in a real section; that the jump
 * links work and move the keyboard focus; and that the new files never use the browser's own alert or confirm.
 *
 * Detailed (rules #33, #34, #35, #52)
 *  1. WORDS: BADGE_WORDS (JavaScript) equals settingsBadgeWords() (PHP, read by running php). Unknown kind gives ''.
 *  2. SWAP: badgeText() gives the signed-in words only when signed in AND sync is on, both exactly true; the page half
 *     changes the text and nothing else.
 *  3. THE SHARED LIST: every key in CROSS_SITE_KEYS maps (through the PHP registry's legacyWebKey) to an id that the
 *     Settings page badges. Derived from the two registries, never typed here.
 *  4. SECTIONS: the ids in SECTION_IDS are exactly the sections and jump links in settings.php, in order.
 *  5. OLD LINKS: every "/settings#..." link found in the tree (appWeb, help) resolves to a section. The old two do.
 *  6. JUMP: clicking a link scrolls, focuses the section heading, and updates the address; a missing section lets the
 *     browser do its own thing; binding twice does not bind twice.
 *  7. SOURCE: no raw alert/confirm, no smooth scrolling, settings.js uses the modules.
 *  8. MUTATION PROOFS are recorded in the commit: a changed word, a swapped scope, a legacy hash dropped, a section
 *     renamed, a link to a section that is not there, and a typed key list each turn this red.
 *
 * Usage: node tests/test-settings-badges.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const REPO = path.join(__dirname, '..');
const PUB = path.join(REPO, 'appWeb', 'public_html');
const MODULES = path.join(PUB, 'js', 'modules');
const url = (p) => pathToFileURL(p).href;
const read = (p) => fs.readFileSync(p, 'utf8');
let failures = 0;
const check = (label, cond, detail = '') => {
    console.log((cond ? '  PASS  ' : '  FAIL  ') + label + (cond || !detail ? '' : ' - ' + String(detail).slice(0, 300)));
    if (!cond) failures++;
};
/** Comments out of JS text, so a word in a comment never satisfies or breaks a check (rule #34). */
const stripJs = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:\\'"`])\/\/[^\n]*/g, '$1');

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/settings' });
Object.assign(globalThis, { window: dom.window, document: dom.window.document, history: dom.window.history, CSS: { escape: (s) => String(s).replace(/[^a-zA-Z0-9_-]/g, '\\$&') } });

const Badges = await import(url(path.join(MODULES, 'settings-badges.js')));
const Sections = await import(url(path.join(MODULES, 'settings-sections.js')));
const Registry = await import(url(path.join(MODULES, 'settings-sync-registry.js')));
const PAGE = read(path.join(PUB, 'includes', 'pages', 'settings.php'));

const php = (code) => execFileSync('php', ['-r', code], { encoding: 'utf8', cwd: PUB });

/* ================= 1. words ================= */
console.log('\n1 - the words agree\n');
{
    const serverWords = JSON.parse(php("require 'includes/settings_badges.php'; echo json_encode(settingsBadgeWords());"));
    const kinds = Object.keys(serverWords).sort();
    check('both sides know the same kinds', JSON.stringify(kinds) === JSON.stringify(Object.keys(Badges.BADGE_WORDS).sort()), kinds.join(','));
    for (const k of kinds) {
        check(`${k}: signed-out words equal the server's printed words`, Badges.BADGE_WORDS[k].signedOut === serverWords[k].text, Badges.BADGE_WORDS[k].signedOut);
        check(`${k}: signed-in words equal the server's signed-in words`, Badges.BADGE_WORDS[k].signedIn === serverWords[k].textSignedIn, Badges.BADGE_WORDS[k].signedIn);
    }
    check('an unknown kind gives no words, never a guess', Badges.badgeText('nonsense', { signedIn: true, syncOn: true }) === '');
}

/* ================= 2. swap ================= */
console.log('\n2 - the swap\n');
{
    const t = Badges.badgeText;
    check('signed out: cautious words', t('account', { signedIn: false, syncOn: true }) === 'Follows you when you sign in and sync is on');
    check('signed in, sync off: cautious words', t('account', { signedIn: true, syncOn: false }) === 'Follows you when you sign in and sync is on');
    check('signed in, sync on: "Follows your account"', t('account', { signedIn: true, syncOn: true }) === 'Follows your account');
    check('a truthy string is not enough (only a real true counts)', t('account', { signedIn: 'yes', syncOn: 'yes' }) === 'Follows you when you sign in and sync is on');
    check('no state at all: cautious words', t('account') === 'Follows you when you sign in and sync is on');
    check('"This device only" never changes', t('device', { signedIn: true, syncOn: true }) === 'This device only');

    document.body.innerHTML = '<div id="r"><span data-settings-badge data-badge-scope="account" class="settings-badge"><i></i><span data-badge-text>Follows you when you sign in and sync is on</span></span>'
        + '<span data-settings-badge data-badge-scope="device" class="settings-badge"><span data-badge-text>This device only</span></span></div>';
    const root = document.getElementById('r');
    const n = Badges.refreshSettingsBadges(root, { signedIn: true, syncOn: true });
    const texts = [...root.querySelectorAll('[data-badge-text]')].map((e) => e.textContent);
    check('only the account badge changed', n === 1 && texts[0] === 'Follows your account' && texts[1] === 'This device only', texts.join('|'));
    check('the class and the icon are untouched', root.querySelector('.settings-badge').className === 'settings-badge' && !!root.querySelector('i'));
    check('refreshing again changes nothing', Badges.refreshSettingsBadges(root, { signedIn: true, syncOn: true }) === 0);
    check('signing out puts the cautious words back', Badges.refreshSettingsBadges(root, { signedIn: false, syncOn: false }) === 1
        && root.querySelector('[data-badge-text]').textContent === 'Follows you when you sign in and sync is on');
}

/* ================= 3. the shared list ================= */
console.log('\n3 - every shared setting is on the page\n');
{
    const byKey = JSON.parse(php("require 'includes/profile_registry.php'; $m = []; foreach (profileRegistry() as $e) { if ($e['legacyWebKey'] !== null) { $m[$e['legacyWebKey']] = $e['id']; } } echo json_encode($m);"));
    const onPage = new Set([...PAGE.matchAll(/settingsRegistryBadge\('([A-Za-z]+\.[A-Za-z]+)'\)/g)].map((m) => m[1]));
    check('the shared list is not empty (the check is looking at something)', Registry.CROSS_SITE_KEYS.length >= 14, String(Registry.CROSS_SITE_KEYS.length));
    for (const key of Registry.CROSS_SITE_KEYS) {
        const id = byKey[key];
        check(`${key} has a registry id`, typeof id === 'string', String(id));
        check(`${key} (${id}) is badged on the Settings page`, onPage.has(id));
    }
}

/* ================= 4. sections ================= */
console.log('\n4 - the sections\n');
{
    const sectionsInPage = [...PAGE.matchAll(/<section class="settings-section" id="settings-([a-z]+)"/g)].map((m) => m[1]);
    const linksInPage = [...PAGE.matchAll(/data-settings-jump="([a-z]+)"/g)].map((m) => m[1]);
    check('SECTION_IDS equals the sections in the page, in order', JSON.stringify(sectionsInPage) === JSON.stringify(Sections.SECTION_IDS), sectionsInPage.join(','));
    check('and the links in the page, in order', JSON.stringify(linksInPage) === JSON.stringify(Sections.SECTION_IDS), linksInPage.join(','));
    const wanted = ['Account', 'Security and devices', 'Sync', 'Appearance', 'Reading', 'Search and home', 'Offline and this device', 'Exporting', 'Notifications', 'Privacy and history', 'Your data'];
    const labels = [...PAGE.matchAll(/class="settings-jump-link"[^>]*>([^<]+)</g)].map((m) => m[1]);
    check('the sections the plans name are there, in the plan\'s order', wanted.every((w, i) => labels[i] === w), labels.join('|'));
}

/* ================= 5. old links ================= */
console.log('\n5 - every link to Settings still lands\n');
{
    const found = [];
    const walk = (dir) => {
        for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
            if (e.name === 'vendor' || e.name === 'node_modules' || e.name.startsWith('.')) continue;
            const p = path.join(dir, e.name);
            if (e.isDirectory()) walk(p);
            else if (/\.(php|js|md|html)$/.test(e.name)) {
                const text = read(p);
                for (const m of text.matchAll(/\/settings(#[A-Za-z0-9_-]+)/g)) found.push([path.relative(REPO, p), m[1]]);
            }
        }
    };
    walk(PUB);
    walk(path.join(REPO, 'help'));
    check('the walk found the links the plan names (index, home, manage index, admin nav)', ['index.php', 'home.php', 'manage/index.php', 'admin-nav.php'].every((f) => found.some(([p]) => p.endsWith(f))), found.map(([p]) => p).join(','));
    for (const [file, hash] of found) {
        check(`${file} -> ${hash} lands in a section`, SECTION_OK(hash), hash);
    }
    function SECTION_OK(h) { const s = Sections.sectionForHash(h); return s !== null && Sections.SECTION_IDS.includes(s); }
    check('#tab-profile lands in Account', Sections.sectionForHash('#tab-profile') === 'account');
    check('#tab-app lands in Appearance', Sections.sectionForHash('#tab-app') === 'appearance');
    check('case does not matter', Sections.sectionForHash('#TAB-Profile') === 'account');
    check('#settings-sync lands in sync', Sections.sectionForHash('#settings-sync') === 'sync');
    check('a made-up section is null', Sections.sectionForHash('#settings-nope') === null && Sections.sectionForHash('#tab-x') === null && Sections.sectionForHash('') === null && Sections.sectionForHash(undefined) === null);
    check('the old anchors still exist in the page for a browser to scroll to', PAGE.includes('id="tab-profile"') && PAGE.includes('id="tab-app"'));
}

/* ================= 6. jump ================= */
console.log('\n6 - the jump links\n');
{
    document.body.innerHTML = '<nav><a href="#settings-sync" data-settings-jump="sync">Sync</a><a href="#settings-gone" data-settings-jump="gone">Gone</a></nav>'
        + '<section id="settings-sync"><h2 class="settings-section-title" tabindex="-1">Sync</h2></section>';
    const calls = [];
    const section = document.getElementById('settings-sync');
    section.scrollIntoView = (o) => calls.push(['scroll', JSON.stringify(o)]);
    const h = section.querySelector('h2');
    h.focus = (o) => calls.push(['focus', JSON.stringify(o)]);
    check('two links wired', Sections.bindSettingsJumpNav(document) === 2);
    check('binding again wires none', Sections.bindSettingsJumpNav(document) === 0);
    const ev = new dom.window.MouseEvent('click', { bubbles: true, cancelable: true });
    document.querySelector('[data-settings-jump="sync"]').dispatchEvent(ev);
    check('a click scrolls to the section and focuses its heading', calls.length === 2 && calls[0][0] === 'scroll' && calls[1][0] === 'focus', JSON.stringify(calls));
    check('scrolling is never animated', !/smooth/.test(calls[0][1]));
    check('focus does not scroll a second time', calls[1][1].includes('"preventScroll":true'));
    check('the click was handled (default prevented)', ev.defaultPrevented === true);
    check('the address names the section', dom.window.location.hash === '#settings-sync', dom.window.location.hash);
    const ev2 = new dom.window.MouseEvent('click', { bubbles: true, cancelable: true });
    document.querySelector('[data-settings-jump="gone"]').dispatchEvent(ev2);
    check('a link to a missing section is left to the browser', ev2.defaultPrevented === false);
    check('jumpToSection says false for a missing section', Sections.jumpToSection(document, 'gone') === false);
}

/* ================= 7. source ================= */
console.log('\n7 - the source\n');
{
    for (const f of ['settings-badges.js', 'settings-sections.js']) {
        const code = stripJs(read(path.join(MODULES, f)));
        check(`${f}: no raw alert() or confirm()`, !/\b(alert|confirm)\s*\(/.test(code));
        check(`${f}: no smooth scrolling`, !/smooth/.test(code));
        check(`${f}: no personal data read (no localStorage, no fetch)`, !/localStorage|fetch\(|apiFetch/.test(code));
    }
    const settingsJs = stripJs(read(path.join(MODULES, 'settings.js')));
    check('settings.js uses the badge refresher in refreshAccountSection', /refreshSettingsBadges\(document/.test(settingsJs));
    check('settings.js wires the sections on page init', /_initSettingsSections\(\)/.test(settingsJs) && /bindSettingsJumpNav\(document\)/.test(settingsJs));
    check('the old tab-switching code is gone', !/tab-profile-btn|tab-app-btn|Bs\.Tab|bootstrap\.Tab/.test(settingsJs));
    check('settings.js does not keep a second list of the shared settings', !/\[\s*STORAGE_THEME\s*,\s*STORAGE_FONT_SIZE/.test(settingsJs));
    const css = read(path.join(PUB, 'css', 'app.css'));
    check('jump links are at least 44 px tall', /\.settings-jump-link\s*\{[^}]*min-height:\s*44px/.test(css));
    check('hover is only for devices that hover', /@media \(hover: hover\)\s*\{\s*\.settings-jump-link:hover/.test(css));
}

console.log(failures === 0 ? '\nALL PASS' : `\n${failures} FAILED`);
process.exit(failures === 0 ? 0 : 1);
