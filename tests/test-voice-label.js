/**
 * tests/test-voice-label.js — the "Readers will see" preview uses the server's wording (#2597)
 *
 * ELI5: the editor shows what readers will see before anything is saved. It
 * must use the same words as the server, so both run the same example cases
 * (tests/php/fixtures/vocal-label-cases.json).
 *
 *   node tests/test-voice-label.js
 */
import fs from 'node:fs';
import { voiceShownAs } from '../appWeb/public_html/manage/editor/v2/voice-label.js';

const cases = JSON.parse(fs.readFileSync(new URL('./php/fixtures/vocal-label-cases.json', import.meta.url), 'utf8'));
const KIND_LABELS = { female: 'Women', lead: 'Lead', 'named-singer': 'Named singer' };
let fail = 0;
const check = (label, got, want) => {
    if (got !== want) { fail++; console.error(`FAIL: ${label} — ${JSON.stringify(got)} !== ${JSON.stringify(want)}`); }
    else { console.log('PASS: ' + label); }
};
if (cases.length < 6) { fail++; console.error('FAIL: the shared cases were not read'); }
for (const c of cases) {
    check(c.name, voiceShownAs({
        personOnly: c.kind === 'named-singer', kindLabel: KIND_LABELS[c.kind], label: c.label,
        person: c.musicianName || c.singerName,
    }), c.shown);
}
check('an echo adds (echo)', voiceShownAs({ kindLabel: 'Lead', person: 'Anna Smith', echo: true }), 'Lead: Anna Smith (echo)');
check('no role and no name shows nothing', voiceShownAs({ kindLabel: '', label: '', person: '' }), '');
check('a name with no role', voiceShownAs({ kindLabel: '', person: 'Anna Smith' }), 'Anna Smith');
process.exit(fail ? 1 : 0);
