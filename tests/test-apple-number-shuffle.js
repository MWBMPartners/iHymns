/**
 * Apple apps: rules for Number, Shuffle and Shake to Shuffle (#2580, CLAUDE.md rule #57, D-082).
 * Files are found from the tree, never typed in. Each rule is also run against a broken copy.
 *
 *   node tests/test-apple-number-shuffle.js
 */
import assert from 'node:assert';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { stripSwift } from './lib/swift-source.js';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
function swiftFiles(dir) {
    return fs.readdirSync(dir, { withFileTypes: true }).flatMap((e) => {
        const p = path.join(dir, e.name);
        if (e.isDirectory()) return e.name.startsWith('.') || e.name === 'Tests' ? [] : swiftFiles(p);
        return e.name.endsWith('.swift') ? [p] : [];
    });
}
const sources = new Map(
    [path.join(root, 'appApple/Packages/iHymnsKit/Sources'), path.join(root, 'appApple/Apps')]
        .flatMap(swiftFiles)
        .map((p) => [path.relative(root, p), stripSwift(fs.readFileSync(p, 'utf8'))])
);

/** Number and shuffle code picks only from the list already served: no API client, no random action. */
function serverPicks(files) {
    return [...files]
        .filter(([p]) => /\/(Number|Shuffle|SongShuffle|Shake)[A-Za-z]*\.swift$/.test(p))
        .filter(([, s]) => /apiClient|APIClient|\.random\b(?!Element)|action:\s*"random"/.test(s))
        .map(([p]) => p);
}

/** The shake is heard in one place, and whoever listens asks ShakeRules. */
function shakeFaults(files) {
    const hears = [...files].filter(([, s]) => /motionEnded|motionBegan|motionShake/.test(s)).map(([p]) => p);
    const listens = [...files].filter(([, s]) => /publisher\(for:\s*\.ihDeviceShaken/.test(s));
    const faults = [];
    if (hears.length !== 1) faults.push(`shake heard in ${hears.length} places: ${hears.join(', ')}`);
    if (listens.length !== 1) faults.push(`${listens.length} listeners`);
    for (const [p, s] of listens) if (!/ShakeRules\.allows\(/.test(s)) faults.push(`${p} does not ask ShakeRules`);
    return faults;
}

/** Shaking is never the only way: each list screen has the visible button, and the song menu has it too. */
function buttonFaults(files) {
    const text = (name) => [...files].find(([p]) => p.endsWith(`/IHFeatures/${name}`))?.[1] ?? '';
    const faults = ['HomeView.swift', 'CatalogueListView.swift', 'SongbooksView.swift', 'NumberEntryView.swift']
        .filter((f) => !/\.shuffleToolbar\(/.test(text(f)));
    if (!/song\.shuffle/.test(text('SongDetailToolbar.swift'))) faults.push('SongDetailToolbar.swift');
    return faults;
}

/** Every change of section goes through `go(to:)`, so a section with no tab is never selected. */
function directSelections(files) {
    return [...files]
        .filter(([p]) => !/\/AppNavigationState[A-Za-z+]*\.swift$/.test(p))
        .filter(([, s]) => /\b(navigationState|navigation|mailbox|target|state)\??\.selectedSection\s*=(?!=)/.test(s))
        .map(([p]) => p);
}

/** The tab choice is kept under one name, and both the shell and the editor read it through TabPlan. */
function tabFaults(files) {
    const faults = [...files]
        .filter(([p, s]) => !p.endsWith('/RootSection.swift') && /"ihTabChoice"/.test(s))
        .map(([p]) => p);
    for (const name of ['AdaptiveTabShell.swift', 'TabBarSettingsView.swift']) {
        const text = [...files].find(([p]) => p.endsWith(`/IHFeatures/${name}`))?.[1] ?? '';
        if (!/@AppStorage\(TabPlan\.storageKey\)/.test(text) || !/TabPlan\(saved:/.test(text)) faults.push(name);
    }
    return faults;
}

/**
 * A link routed to a song is handled inside `.onChange`, part of a view update, where iPhone's split view can
 * miss the move to its song column (seen on a simulator: no song, no tab bar). So the route waits first.
 */
function routeFaults(files) {
    const text = [...files].find(([p]) => p.endsWith('/IHFeatures/RootContainerView.swift'))?.[1] ?? '';
    const body = text.slice(text.indexOf('func openInPlace('), text.indexOf('var liveStatusBanner'));
    return /Task \{[^}]*?Task\.sleep\([^}]*?\.show\(\.song\(/s.test(body) ? [] : ['openInPlace shows the song without waiting'];
}

/** My Library's shelves stay alive, so each one holding its own loaded list empties it when what may be seen changes. */
function shelfFaults(files) {
    return ['ViewingHistoryView.swift', 'OfflineStorageView.swift'].filter((name) => {
        const text = [...files].find(([p]) => p.endsWith(`/IHFeatures/${name}`))?.[1] ?? '';
        return !/publisher\(for:\s*\.ihContentScopeDidReset\)\) \{ _ in\s*(view)?[mM]odel\.reset\(\)/.test(text);
    });
}

assert.ok(sources.size > 100, 'found the Swift sources');
assert.deepStrictEqual(serverPicks(sources), []);
assert.deepStrictEqual(shakeFaults(sources), []);
assert.deepStrictEqual(buttonFaults(sources), []);
assert.deepStrictEqual(directSelections(sources), []);
assert.deepStrictEqual(tabFaults(sources), []);
assert.deepStrictEqual(routeFaults(sources), []);
assert.deepStrictEqual(shelfFaults(sources), []);

// Each rule must be able to fail.
const broken = (suffix, change) =>
    new Map([...sources].map(([p, s]) => [p, p.endsWith(suffix) ? change(s) : s]));
assert.strictEqual(serverPicks(broken('/SongShuffle.swift', (s) => `${s}\nlet x = apiClient`)).length, 1);
assert.ok(shakeFaults(broken('/ShakeSupport.swift', (s) => s.replace('ShakeRules.allows(', 'skip('))).length > 0);
assert.ok(shakeFaults(broken('/HomeView.swift', (s) => `${s}\nfunc motionEnded() {}`)).length > 0);
assert.deepStrictEqual(buttonFaults(broken('/HomeView.swift', (s) => s.replace('.shuffleToolbar(', '.x('))), ['HomeView.swift']);

assert.strictEqual(directSelections(broken('/LiveStatusBanner.swift', (s) => `${s}\nnavigationState.selectedSection = .live`)).length, 1);

assert.deepStrictEqual(tabFaults(broken('/AdaptiveTabShell.swift', (s) => s.replace('TabPlan(saved:', 'TabPlan(x:'))), ['AdaptiveTabShell.swift']);

assert.strictEqual(routeFaults(broken('/RootContainerView.swift', (s) => s.replace('Task.sleep(', 'skip('))).length, 1);

assert.deepStrictEqual(shelfFaults(broken('/ViewingHistoryView.swift', (s) => s.replace('model.reset()', 'skip()'))), ['ViewingHistoryView.swift']);

assert.deepStrictEqual(shelfFaults(broken('/OfflineStorageView.swift', (s) => s.replace('viewModel.reset()', 'skip()'))), ['OfflineStorageView.swift']);
assert.ok(!/loadIfNeeded/.test([...sources].find(([p]) => p.endsWith('/OfflineStorageView.swift'))[1]), 'Saved reloads every time it appears');

/* A failed load can be tried again from the Number screen. */
const retries = (files) => /"Try Again"\)? \{ Task \{ await rootViewModel\.loadCatalogue\(\)/.test([...files].find(([p]) => p.endsWith('/IHFeatures/NumberEntryView.swift'))?.[1] ?? '');
assert.ok(retries(sources), 'Number offers a retry');
assert.ok(!retries(broken('/NumberEntryView.swift', (s) => s.replace('loadCatalogue()', 'skip()'))));

console.log('Apple number, shuffle and shake rules: passed.');
