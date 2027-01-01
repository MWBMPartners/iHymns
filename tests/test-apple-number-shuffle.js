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
 * A song opened from a button, a task or a link goes through `openSong`, which moves the split view there
 * and then. The old route (set `pendingDeepLink`, react in `.onChange`, wait a moment) is kept only for
 * App Intents and the menu/shake shuffle, which have no action of their own; no other route has a timed wait.
 */
function routeFaults(files) {
    const text = (name) => [...files].find(([p]) => p.endsWith(`/IHFeatures/${name}`))?.[1] ?? '';
    const faults = [...files]
        .filter(([p]) => !/\/(AppIntents|ScreenshotDemo)\/|\/ShuffleButton\.swift$/.test(p) && !/AppNavigationState\+Paths\.swift$/.test(p))
        .filter(([, s]) => /pendingDeepLink\s*=\s*\.song\(/.test(s))
        .map(([p]) => `${p} uses the onChange route`);
    const paths = text('AppNavigationState+Paths.swift');
    if (!/func openSong\(_ songId: SongID\) \{\s*#if os\(iOS\)[^#]*?show\(\.song\(songId\)/.test(paths)) faults.push('openSong does not show the song');
    const root = text('RootContainerView.swift');
    const body = root.slice(root.indexOf('func openInPlace('), root.indexOf('var liveStatusBanner'));
    // The one timed wait left: one stored task, the earlier one cancelled, and the place and sign-in re-checked.
    if (!/linkOpening\?\.cancel\(\)[\s\S]*linkOpening = Task[\s\S]*!Task\.isCancelled[\s\S]*selectedSection == section[\s\S]*selection\[section\] == selection[\s\S]*isSignedIn \|\| !wasSignedIn[\s\S]*openSong\(songId\)/.test(body)) {
        faults.push('a waiting link is not cancelled and re-checked');
    }
    // The menu and shake shuffle run off an `.onChange`, so they take the waiting route.
    const menu = text('ShuffleButton.swift');
    if (!/navigationState\.pendingDeepLink = \.song\(song\.songId\)/.test(menu.slice(menu.indexOf('struct MenuShuffle')))) {
        faults.push('the menu shuffle opens straight from its onChange');
    }
    const sleepers = ['ShuffleButton.swift', 'SectionScreens.swift', 'NumberEntryView.swift', 'AppNavigationState+Paths.swift', 'WindowRootView.swift']
        .filter((f) => /Task\.sleep/.test(text(f)));
    if (sleepers.length) faults.push(`a timed wait in ${sleepers.join(', ')}`);
    if (!/onChange\(of: navigationState\.songOpenings\)[^}]*isPresentingSongDetail = false[^}]*presentedDeepLink = nil/.test(root)) faults.push('sheets are left over the opened song');
    if (!/navigationState\.openSong\(songId\)/.test(text('WindowRootView.swift'))) faults.push('a tapped link takes the onChange route');
    return faults;
}

/**
 * iPhone can send a song page that stays on screen `onDisappear` (#2580). So the page's load must not die
 * with the view's task, and nothing about "this page is open" may rest on those two messages.
 */
function flickerFaults(files) {
    const text = (name) => [...files].find(([p]) => p.endsWith(`/IHFeatures/${name}`))?.[1] ?? '';
    const model = text('SongDetailViewModel.swift');
    const faults = [];
    if (!/await Task \{ await self\.fetchAll\(\) \}\.value/.test(model)) faults.push('the song load is cancelled with the page');
    if (!/await Task \{ await self\.fetchForReading\(\) \}\.value/.test(model)) faults.push('the companion load is cancelled with the page');
    const registration = text('SongPageRegistration.swift');
    const page = registration.slice(registration.indexOf('struct SongPageRegistration'), registration.indexOf('struct HostSectionKey'));
    if (!/onScreenPresence\(/.test(page) || /onAppear|onDisappear/.test(page)) faults.push('the page entry rests on onAppear/onDisappear');
    if (!/override func didMoveToWindow\(\)/.test(text('ScreenPresence.swift'))) faults.push('presence is not read from the window');
    for (const name of ['ShuffleButton.swift', 'SongKeepAwake.swift']) {
        if (!/\.onScreenPresence\(/.test(text(name))) faults.push(`${name} counts the page from onAppear`);
    }
    return faults;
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
assert.deepStrictEqual(flickerFaults(sources), []);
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

assert.strictEqual(routeFaults(broken('/RootContainerView.swift', (s) => s.replace('linkOpening?.cancel()', ''))).length, 1);
assert.strictEqual(routeFaults(broken('/ShuffleButton.swift', (s) => s.replace('navigationState.pendingDeepLink = .song(song.songId)', 'navigationState.openSong(song.songId)'))).length, 1);
assert.strictEqual(routeFaults(broken('/SectionScreens.swift', (s) => `${s}\nnavigationState.pendingDeepLink = .song(id)`)).length, 1);
assert.strictEqual(routeFaults(broken('/WindowRootView.swift', (s) => s.replace('navigationState.openSong(songId)', 'skip()'))).length, 1);
assert.strictEqual(flickerFaults(broken('/SongDetailViewModel.swift', (s) => s.replace('await Task { await self.fetchAll() }.value', 'await self.fetchAll()'))).length, 1);
assert.strictEqual(flickerFaults(broken('/SongPageRegistration.swift', (s) => s.replace('.onScreenPresence(of: buttonsShown)', '.onAppear'))).length, 1);
assert.strictEqual(flickerFaults(broken('/SongKeepAwake.swift', (s) => s.replace('.onScreenPresence(', '.x('))).length, 1);

assert.deepStrictEqual(shelfFaults(broken('/ViewingHistoryView.swift', (s) => s.replace('model.reset()', 'skip()'))), ['ViewingHistoryView.swift']);

assert.deepStrictEqual(shelfFaults(broken('/OfflineStorageView.swift', (s) => s.replace('viewModel.reset()', 'skip()'))), ['OfflineStorageView.swift']);
assert.ok(!/loadIfNeeded/.test([...sources].find(([p]) => p.endsWith('/OfflineStorageView.swift'))[1]), 'Saved reloads every time it appears');

/* A failed load can be tried again from the Number screen. */
const retries = (files) => /"Try Again"\)? \{ Task \{ await rootViewModel\.loadCatalogue\(\)/.test([...files].find(([p]) => p.endsWith('/IHFeatures/NumberEntryView.swift'))?.[1] ?? '');
assert.ok(retries(sources), 'Number offers a retry');
assert.ok(!retries(broken('/NumberEntryView.swift', (s) => s.replace('loadCatalogue()', 'skip()'))));

console.log('Apple number, shuffle and shake rules: passed.');
