/**
 * tests/test-apple-phone-remote.js - the full phone remote stays safe (Apple TV programme R2, #2346)
 *
 * ELI5
 * ----
 * The phone remote now lists a song's sections, shows its words on the phone, has a number pad, searches
 * by words and plays a set list. Four promises: (1) the words and titles stay on the phone: the only things
 * sent to the TV are a song id and a section number, through messages that already existed; (2) a song the
 * phone's own list does not hold is never shown, even if the server slips; (3) a set list is followed by
 * PLACE (position), never by looking a song id up in the list (rule #51); (4) the section list hides itself
 * when the TV and phone disagree on how many sections there are. This guard reads the Swift source.
 *
 * Detailed (rule #34, #35)
 * ------------------------
 * The R2 files are found by what they contain (they construct `IHRPMessage` values or hold the R2 types),
 * not from a typed file list; each judge is a function run on the real source and then on a mutated copy.
 *   1. Every `IHRPMessage` value built or sent in the R2 files is `.selectSong(...)` or `.prepare(...)`;
 *      no argument names a title, words, lines, a label or text.
 *   2. The picker shows server word hits only through `RemoteWordSearch.merge`, and `merge` keeps a hit
 *      only when the catalogue holds it.
 *   3. The set-list driver never looks a song up by id in its places (`firstIndex(of:`, `first(where:`,
 *      `.contains(` on the places, `[songId]`), and stores no title.
 *   4. The section list is drawn only after `matches(tvSectionCount:` is true, and that check needs an
 *      exact, present count.
 *   5. The number pad uses `NumberEntryModel` and never reaches the network.
 *   6. Buttons in the R2 views are at least 44 points tall.
 *
 * Mutations tried when written (each turned it red, then was restored): sending `title:` in a selectSong;
 * a new message `.setSection`; showing `found` straight from the server; dropping the catalogue check in
 * `merge`; `slots.firstIndex(of:` in the driver; dropping the `matches(tvSectionCount:` gate; `apiClient`
 * in the number pad; `minHeight: 20`.
 *
 * Usage: node tests/test-apple-phone-remote.js
 */
import { appSwiftFiles, read, stripSwift, selfTest } from './lib/swift-source.js';

selfTest();
let failures = 0;
function check(name, cond, detail) {
    if (cond) { console.log('  PASS  ' + name); return; }
    failures++;
    console.log('  FAIL  ' + name + (detail ? '\n        ' + String(detail).slice(0, 600) : ''));
}
const strip = (s) => stripSwift(s, { blankStrings: true });

const BANNED = ['lyric', 'lyrics', 'title', 'word', 'words', 'text', 'lines', 'label', 'name', 'token', 'body', 'caption'];
const words = (n) => n.replace(/([a-z0-9])([A-Z])/g, '$1 $2').toLowerCase().split(/\s+/);

/** The IHRPMessage cases built in a file, and any argument label or value naming banned words. */
function judgeMessages(code) {
    const problems = [];
    const built = [...code.matchAll(/(?:IHRPMessage)?\.(selectSong|prepare|nextComponent|prevComponent|nextLine|prevLine|jumpLine|setDisplayState|scroll|setAppearance|endControl|hello|ping|state|error|pong|capabilities|[a-z]\w*)\(([^()]*)\)/g)]
        .filter((m) => /Message|intent|send\(|onIntent\(|return \./.test(code.slice(Math.max(0, m.index - 40), m.index + 1)) || m[1] === 'selectSong' || m[1] === 'prepare');
    for (const m of code.matchAll(/\bsend\(\s*\.(\w+)/g)) {
        if (!['selectSong', 'prepare', 'nextComponent', 'prevComponent'].includes(m[1])) problems.push('sends .' + m[1]);
    }
    for (const m of code.matchAll(/\.(selectSong|prepare)\(([^()]*)\)/g)) {
        for (const lab of m[2].matchAll(/(\w+)\s*:/g)) {
            if (words(lab[1]).some((w) => BANNED.includes(w))) problems.push(m[1] + ' label ' + lab[1]);
        }
        if (m[1] === 'selectSong' && /lines|label|title|\.text/.test(m[2])) problems.push('selectSong argument carries words: ' + m[2]);
    }
    return { problems, built: built.length };
}

const swift = appSwiftFiles();
const find = (re) => swift.filter((f) => re.test(strip(read(f))));
const sectionFile = find(/struct\s+RemoteSectionPlan\b/)[0];
const driverFile = find(/final\s+class\s+RemoteSetlistDriver\b/)[0];
const searchFile = find(/enum\s+RemoteWordSearch\b/)[0];
const padFile = find(/struct\s+PhoneNumberPadView\b/)[0];
const keypadFile = find(/struct\s+NumberKeypad</)[0]; // the keys, shared with the Number screen (#2580)
const pickerFile = find(/struct\s+RemoteSongPickerView\b/)[0];
const setlistViewFile = find(/struct\s+RemoteSetlistCard\b/)[0];
check('found every R2 file in the tree', [sectionFile, driverFile, searchFile, padFile, keypadFile, pickerFile, setlistViewFile].every(Boolean));
const code = (f) => strip(read(f));

/* 1. Only existing messages, nothing wordy */
const r2Files = [sectionFile, driverFile, padFile, pickerFile, setlistViewFile, searchFile];
const allSends = r2Files.map((f) => judgeMessages(code(f)));
check('the R2 files send only selectSong / prepare, with no words, titles or text', allSends.every((j) => j.problems.length === 0), allSends.flatMap((j) => j.problems).join('; '));
const sectionJudge = judgeMessages(code(sectionFile));
check('the section list does build a selectSong with a section number', /selectSong\(songId:\s*songId,\s*componentIndex:\s*index/.test(code(sectionFile)), sectionJudge.problems.join('; '));
const mutTitle = code(sectionFile).replace('lineIndex: nil)', 'lineIndex: nil, title: "x")');
check('self-test: a title argument in selectSong is caught', judgeMessages(mutTitle).problems.length > 0);
const mutSend = code(driverFile) + '\n link.send(.setAppearance(theme: nil, textScale: 1))';
check('self-test: sending another message kind is caught', judgeMessages(mutSend).problems.length > 0);

/* 2. Word search is filtered by the catalogue */
function judgePicker(picker, search) {
    const problems = [];
    if (!/RemoteWordSearch\.merge\(/.test(picker)) problems.push('picker does not use merge');
    if (/wordMatches\s*=\s*found\b/.test(picker)) problems.push('picker shows the server result directly');
    if (!/allowed\.contains\(\$0\.songId\)/.test(search)) problems.push('merge no longer requires the catalogue to hold the song');
    return problems;
}
check('word-search hits are shown only through the catalogue-filtered merge', judgePicker(code(pickerFile), code(searchFile)).length === 0, judgePicker(code(pickerFile), code(searchFile)).join('; '));
check('self-test: showing the server result directly is caught', judgePicker(code(pickerFile).replace(/wordMatches = RemoteWordSearch\.merge\([\s\S]*?\)\n/, 'wordMatches = found\n'), code(searchFile)).length > 0);
check('self-test: dropping the catalogue check in merge is caught', judgePicker(code(pickerFile), code(searchFile).replace('allowed.contains($0.songId) && ', '')).length > 0);

/* 3. Set list by place, not by song id */
function judgeDriver(d) {
    const problems = [];
    if (/slots\.(firstIndex|lastIndex|first|contains|filter)\b/.test(d)) problems.push('looks a song up in the places');
    if (/\[\s*songId\s*\]|\bindex\(of:/.test(d)) problems.push('indexes by song id');
    if (/\b(title|lyric|words)\w*\s*[:=]/.test(d)) problems.push('stores a title or words');
    if (!/slots\.indices\.contains\(slot\)/.test(d)) problems.push('no range check on the place');
    return problems;
}
check('the set-list driver follows places, never a song id lookup, and keeps no title', judgeDriver(code(driverFile)).length === 0, judgeDriver(code(driverFile)).join('; '));
check('self-test: a first-index lookup by song id is caught', judgeDriver(code(driverFile) + '\n let i = slots.firstIndex(of: songId)').length > 0);
check('self-test: storing a title is caught', judgeDriver(code(driverFile) + '\n var title: String = ""').length > 0);

/* 4. The list hides when counts differ */
function judgeSections(s) {
    const problems = [];
    if (!/if\s+plan\.matches\(tvSectionCount:\s*state\.sectionCount\)/.test(s)) problems.push('the list is not behind the count check');
    if (!/guard\s+let\s+tvSectionCount\b/.test(s) || !/tvSectionCount\s*==\s*sections\.count/.test(s)) problems.push('the count check allows a missing or different count');
    return problems;
}
check('the section list is drawn only when the TV reports the same section count', judgeSections(code(sectionFile)).length === 0, judgeSections(code(sectionFile)).join('; '));
check('self-test: removing the count gate is caught', judgeSections(code(sectionFile).replace('if plan.matches(tvSectionCount: state.sectionCount)', 'if true')).length > 0);
check('self-test: accepting a missing count is caught', judgeSections(code(sectionFile).replace('guard let tvSectionCount else { return false }', '')).length > 0);

/* 5. Number pad: shared model, no network */
function judgePad(p) {
    const problems = [];
    if (!/NumberEntryModel\(/.test(p) || !/model\.result\(in:\s*catalogue\)/.test(p)) problems.push('not built on NumberEntryModel');
    if (/apiClient|URLSession|\.search\(|songDetail\(/.test(p)) problems.push('reaches the network');
    return problems;
}
check('the number pad uses the shared model over the held catalogue and never the network', judgePad(code(padFile)).length === 0, judgePad(code(padFile)).join('; '));
check('the shared keypad never reaches the network', !/apiClient|URLSession|\.search\(|songDetail\(/.test(code(keypadFile)));
check('self-test: a network call in the pad is caught', judgePad(code(padFile) + '\n _ = rootViewModel.apiClient').length > 0);

/* 6. Touch targets */
function judgeTargets(src) {
    const problems = [];
    for (const m of src.matchAll(/minHeight:\s*(\d+)/g)) if (Number(m[1]) < 44) problems.push('minHeight ' + m[1]);
    return problems;
}
const targets = [sectionFile, setlistViewFile, padFile, keypadFile].flatMap((f) => judgeTargets(code(f)));
check('no button in the R2 views is shorter than 44 points', targets.length === 0, targets.join('; '));
check('self-test: a 20-point button is caught', judgeTargets(code(keypadFile).replace('minHeight: 56', 'minHeight: 20')).length > 0);

if (failures) { console.log('\n' + failures + ' check(s) failed'); process.exit(1); }
console.log('\nAll phone-remote checks passed');
