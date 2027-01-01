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

assert.ok(sources.size > 100, 'found the Swift sources');
assert.deepStrictEqual(serverPicks(sources), []);
assert.deepStrictEqual(shakeFaults(sources), []);
assert.deepStrictEqual(buttonFaults(sources), []);
assert.deepStrictEqual(directSelections(sources), []);

// Each rule must be able to fail.
const broken = (suffix, change) =>
    new Map([...sources].map(([p, s]) => [p, p.endsWith(suffix) ? change(s) : s]));
assert.strictEqual(serverPicks(broken('/SongShuffle.swift', (s) => `${s}\nlet x = apiClient`)).length, 1);
assert.ok(shakeFaults(broken('/ShakeSupport.swift', (s) => s.replace('ShakeRules.allows(', 'skip('))).length > 0);
assert.ok(shakeFaults(broken('/HomeView.swift', (s) => `${s}\nfunc motionEnded() {}`)).length > 0);
assert.deepStrictEqual(buttonFaults(broken('/HomeView.swift', (s) => s.replace('.shuffleToolbar(', '.x('))), ['HomeView.swift']);

assert.strictEqual(directSelections(broken('/LiveStatusBanner.swift', (s) => `${s}\nnavigationState.selectedSection = .live`)).length, 1);

console.log('Apple number, shuffle and shake rules: passed.');
