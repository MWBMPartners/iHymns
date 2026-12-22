/**
 * tests/test-apple-setlist-roundtrip.js - the Apple app hands back every set-list key it does not understand,
 * and keeps the screen awake only while a service runs (#2305 phase A1, plan docs/plans/set-list-service-2305.md)
 *
 * ELI5
 * ----
 * The web is adding leader notes and a service plan to set lists. If the Apple app only copies the keys it
 * knows, its next sync would quietly wipe those new keys. So the app must keep every unknown key and send it
 * back as it came. Separately, a leader must never find the screen asleep mid-service, and the "stay awake"
 * switch must be let go when the app goes to the background.
 *
 * Detailed (rule #34, #35)
 * ------------------------
 * Swift cannot be compiled here, so this reads the source (comments stripped, files found from the tree, not typed).
 * Real behaviour is proven by `swift test` (SetlistTests, ServiceKeepAwakeTests); this guard stops the wiring being
 * quietly removed. Checks, each run on the real source AND on mutated copies that must turn red:
 *   1. `Setlist` and `SetlistSongEntry` each keep `extras: [String: JSONValue]`, decode every key not in their known
 *      list into it, and encode it back; the known list matches the CodingKeys cases.
 *   2. The offline cache keeps the set list's own extras (`extrasJson`) and a migration adds that column.
 *   3. `ServiceKeepAwake.appDidEnterBackground()` calls `end()`, `end()` switches the platform call off, and the
 *      iOS/tvOS and macOS implementations use `isIdleTimerDisabled` and `.idleDisplaySleepDisabled` (and release).
 * Mutations tried (each turned it red, then restored): deleting the extras decode loop; deleting the extras encode
 * loop; dropping `arrangement` from the known list; removing `end()` from appDidEnterBackground; removing the
 * macOS `endActivity`; removing the migration.
 *
 * Usage: node tests/test-apple-setlist-roundtrip.js
 */
import { swiftFiles, read, stripSwift, braceBlock, selfTest } from './lib/swift-source.js';

selfTest();
let failures = 0;
function check(name, problems) {
    if (problems.length === 0) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + '\n        ' + problems.join('\n        '));
}

const appFiles = swiftFiles().filter((f) => !/(^|\/)Tests\//.test(f));
const find = (suffix) => {
    const hit = appFiles.filter((f) => f.endsWith(suffix));
    if (hit.length !== 1) throw new Error('expected exactly one ' + suffix + ', found ' + hit.length);
    return hit[0];
};

/** The text of `struct|class|enum|extension NAME ... { }`. */
function typeBody(code, name) {
    const m = new RegExp('(struct|final class|class|enum)\\s+' + name + '\\b[^{]*\\{').exec(code);
    if (!m) return null;
    const b = braceBlock(code, m.index + m[0].length - 1);
    return b ? b.text : null;
}

function judgeModel(src) {
    const code = stripSwift(src, { blankStrings: false });
    const problems = [];
    for (const type of ['SetlistSongEntry', 'Setlist']) {
        const body = typeBody(code, type);
        if (!body) { problems.push(type + ' not found'); continue; }
        if (!/var\s+extras\s*:\s*\[String:\s*JSONValue\]/.test(body)) problems.push(type + ' has no extras');
        const keysBlock = /enum\s+CodingKeys[^{]*\{/.exec(body);
        const kb = keysBlock && braceBlock(body, keysBlock.index + keysBlock[0].length - 1);
        if (!kb) { problems.push(type + ' has no CodingKeys'); continue; }
        const cases = [...kb.text.matchAll(/case\s+([^=\n]+?)(?:\s*=\s*"([^"]+)")?\s*$/gm)]
            .flatMap((m) => m[1].includes(',') ? m[1].split(',').map((x) => x.trim()) : [m[2] || m[1].trim()]);
        const known = /allKnown[^=]*=\s*\[([^\]]*)\]/.exec(kb.text);
        const knownNames = known ? [...known[1].matchAll(/"([^"]+)"/g)].map((m) => m[1]).sort() : [];
        if (!known) problems.push(type + ' has no allKnown list');
        else if (JSON.stringify(knownNames) !== JSON.stringify([...cases].sort())) {
            problems.push(type + ' allKnown ' + JSON.stringify(knownNames) + ' != CodingKeys ' + JSON.stringify([...cases].sort()));
        }
        if (!/for\s+key\s+in\s+\w+\.allKeys\s+where\s+!CodingKeys\.allKnown\.contains\(key\.stringValue\)[\s\S]*?found\[key\.stringValue\]\s*=/.test(body)) problems.push(type + ' does not decode unknown keys');
        if (!/extras\s*=\s*found/.test(body)) problems.push(type + ' does not store decoded extras');
        if (!/for\s*\(key,\s*value\)\s+in\s+extras[\s\S]*?\.encode\(value,\s*forKey:\s*DynamicCodingKey\(key\)\)/.test(body)) problems.push(type + ' does not encode extras back');
    }
    return problems;
}

function judgeCache(cacheSrc, storeSrc) {
    const c = stripSwift(cacheSrc);
    const problems = [];
    if (!/var\s+extrasJson\s*:\s*String\?/.test(c)) problems.push('cache rows have no extrasJson');
    if (!/extras:\s*Self\.decodeExtras\(extrasJson\)/.test(c)) problems.push('toSetlist() does not restore extras');
    if (!/extrasJson\s*=\s*Self\.encodeExtras\(setlist\.extras\)/.test(c)) problems.push('cache does not save extras');
    if (!/add\(column:\s*"extrasJson"/.test(stripSwift(storeSrc, { blankStrings: false }))) problems.push('no migration adds extrasJson');
    return problems;
}

function judgeAwake(src) {
    const code = stripSwift(src);
    const problems = [];
    const bg = /func\s+appDidEnterBackground\(\)\s*\{/.exec(code);
    const bgBody = bg && braceBlock(code, bg.index + bg[0].length - 1);
    if (!bgBody || !/\bend\(\)/.test(bgBody.text)) problems.push('appDidEnterBackground() does not call end()');
    const en = /func\s+end\(\)\s*\{/.exec(code);
    const enBody = en && braceBlock(code, en.index + en[0].length - 1);
    if (!enBody || !/setKeepAwake\(false\)/.test(enBody.text)) problems.push('end() does not switch the platform call off');
    if (!/isIdleTimerDisabled\s*=\s*enabled/.test(code)) problems.push('iOS/tvOS does not set isIdleTimerDisabled');
    if (!/beginActivity\([\s\S]*?\.idleDisplaySleepDisabled/.test(code)) problems.push('macOS does not begin an idleDisplaySleepDisabled activity');
    if (!/endActivity\(/.test(code)) problems.push('macOS never ends the activity');
    return problems;
}

const modelFile = find('IHModels/Setlist.swift');
const cacheFile = find('IHPersistence/CachedSetlist.swift');
const storeFile = find('IHPersistence/OfflineStore.swift');
const awakeFile = find('IHAppSupport/ServiceKeepAwake.swift');
const model = read(modelFile), cache = read(cacheFile), store = read(storeFile), awake = read(awakeFile);

check('Setlist and SetlistSongEntry keep and re-encode unknown keys', judgeModel(model));
check('the offline cache keeps the set list extras', judgeCache(cache, store));
check('keep-awake is released at the end and in the background, on every platform', judgeAwake(awake));

// Self-tests: mutated copies of the real source must be judged red.
function mustFail(label, problems) {
    if (problems.length === 0) { failures++; console.log('  FAIL  self-test: ' + label + ' was NOT detected'); }
    else console.log('  PASS  self-test: ' + label + ' detected');
}
const cut = (s, re) => { if (!re.test(s)) throw new Error('mutation target not found: ' + re); return s.replace(re, ''); };
mustFail('extras decode loop removed', judgeModel(cut(model, /for key in all\.allKeys where[\s\S]*?\n        \}\n/)));
mustFail('extras encode loop removed', judgeModel(cut(model, /for \(key, value\) in extras where[\s\S]*?\n        \}\n/)));
mustFail('arrangement dropped from known list', judgeModel(model.replace('"number", "arrangement"]', '"number"]')));
mustFail('background no longer ends keep-awake', judgeAwake(awake.replace(/(func appDidEnterBackground\(\) \{\s*)end\(\)/, '$1')));
mustFail('macOS endActivity removed', judgeAwake(cut(awake, /ProcessInfo\.processInfo\.endActivity\(held\)/)));
mustFail('migration removed', judgeCache(cache, cut(store, /add\(column: "extrasJson", \.text\)\s*\}\n\s*try database\.alter\(table: "setlist_pending_op"\) \{ \$0\.add\(column: "extrasJson", \.text\)/).replace(/try database\.alter\(table: "setlist"\) \{ \$0\.add\(column: "extrasJson", \.text\) \}/, '')));

if (failures) { console.log('\n' + failures + ' check(s) failed'); process.exit(1); }
console.log('\nAll checks passed');
