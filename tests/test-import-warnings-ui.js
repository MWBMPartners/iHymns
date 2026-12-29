/**
 * An import's warnings are shown, not only counted (#2296): the import page's
 * summary and the zip progress widget.
 *
 *     node tests/test-import-warnings-ui.js
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const ROOT = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
const read = (f) => fs.readFileSync(path.join(ROOT, f), 'utf8');

assert.ok(read('manage/editor/import2.php').includes('data.warnings'), 'the import page lists warnings');
/* The zip progress widget: draw a finished job and look in the box. */
const progress = read('js/modules/bulk-import-progress.js');
const from = progress.indexOf('function render(job)');
const parts = {};
const part = (sel) => (parts[sel] ||= { style: {}, classList: { add() {}, remove() {}, toggle() {} }, setAttribute() {} });
const waits = [];
const widget = {
    widgetEl: { querySelector: part, classList: { add() {}, remove() {} } },
    escapeHtml: (s) => String(s).replace(/</g, '&lt;'),
    scheduleAutoDismiss: (ms) => waits.push(ms),
    autoDismissTimer: null, autoDismissPaused: false, activeJob: null,
    AUTO_DISMISS_SUCCESS_MS: 1, AUTO_DISMISS_FAILURE_MS: 2,
};
vm.createContext(widget);
vm.runInContext(progress.slice(from, progress.indexOf('\n}\n', from) + 3), widget);
widget.render({ status: 'completed', warnings: ['the metre <b> was kept'] });
assert.ok(parts['[data-warnings]'].innerHTML.includes('the metre &lt;b> was kept'), 'the zip progress widget lists warnings');
assert.equal(parts['[data-detail]'].style.display, 'block', 'the box holding them is shown');
assert.equal(waits[0], 2, 'and stays up as long as a failure does');
const help = fs.readFileSync(path.join(ROOT, '..', '..', 'help', 'exporting.md'), 'utf8');
assert.ok(!help.includes('not yet included') && help.includes('translators in brackets'), 'the help page says where translators go');
console.log('✓ import warnings are shown');
