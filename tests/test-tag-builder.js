/**
 * tests/test-tag-builder.js — the tag builder (#2486 step 6)
 *
 * The real module in jsdom: add, move, remove, where focus goes, what is spoken,
 * what each button is called, and that it all works with the drag library missing.
 *
 * Usage: node tests/test-tag-builder.js
 */
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://example.test/' });
const { window } = dom;
globalThis.window = window;
globalThis.document = window.document;
/* The announcer writes on the next frame; take what it was asked to say. */
let spoken = [];
globalThis.requestAnimationFrame = (fn) => { fn(); spoken.push(document.getElementById('ihymns-live-region').textContent); };
/* The drag library cannot load: every script tag fails at once. */
const realAppend = window.document.head.appendChild.bind(window.document.head);
window.document.head.appendChild = (el) => { realAppend(el); if (el.tagName === 'SCRIPT') { setTimeout(() => el.onerror?.()); } return el; };
const warn = console.warn;
console.warn = () => {};

const { createTagBuilder, describeText } = await import('../appWeb/public_html/js/modules/tag-builder.js');

const tags = [
    { key: 'name', name: 'Songbook name', group: 'Songbook' },
    { key: 'number', name: 'Song number', group: 'Songbook', presets: [{ label: '#1', before: '#' }, { label: 'No. 1', before: 'No. ' }] },
    { key: 'title', name: 'Song title', group: 'Song' },
];
const styles = [{ key: 'std', name: 'x', parts: [{ k: 'name' }, { k: 'number', join: ' ', before: '#' }] }];
const values = { name: 'Mission Praise', number: '1008', title: 'Abide' };
const render = (parts) => parts.map((p, i) => (i ? p.join || '' : '') + (p.before || '') + (p.k === 'text' ? p.v : values[p.k] || '') + (p.after || '')).join('');

let changes = 0;
const build = (parts = styles[0].parts) => {
    document.body.textContent = '';
    spoken = [];
    const b = createTagBuilder({ tags, styles, limits: { parts: 3, affix: 12, text: 60 }, parts,
        preview: (p) => [{ label: 'This song', text: render(p) }], check: () => true, onChange: () => changes++ });
    document.body.append(b.element);
    return b;
};
const $ = (s) => document.querySelector(s);
const $$ = (s) => [...document.querySelectorAll(s)];
const press = (label) => { const el = $$('button').find((b) => b.getAttribute('aria-label') === label || b.textContent === label); assert.ok(el, 'no button ' + label); el.click(); };
const radio = (value) => { const r = $('input[value="' + value + '"]'); r.checked = true; r.dispatchEvent(new window.Event('change')); };

let passed = 0;
const test = async (name, fn) => { await fn(); passed++; console.log('  PASS  ' + name); };

await test('a ready-made style is chosen, shows its real result, and the parts are hidden', () => {
    build();
    assert.equal($('input[value="std"]').checked, true);
    assert.equal($('input[value="std"]').nextSibling.textContent, 'Mission Praise #1008');
    assert.equal($('.tag-builder-editor').hidden, true);
    assert.equal($('.tag-builder-preview strong').textContent, 'Mission Praise #1008');
    assert.equal($('.tag-builder-preview').hasAttribute('aria-live'), false);
});

await test('moving says what moved and the result, keeps focus, and never runs two parts together', () => {
    const b = build();
    radio('custom');
    spoken = [];
    press('Move Song number earlier');
    assert.deepEqual(b.getParts().map((p) => p.k), ['number', 'name']);
    assert.equal(spoken.length, 1);
    assert.equal(spoken[0], 'Song number moved to 1 of 2. #1008 Mission Praise');
    assert.equal(document.activeElement.getAttribute('aria-label'), 'Move Song number later', 'earlier is now unavailable');
    press('Move Song number later');
    assert.equal(document.activeElement.getAttribute('aria-label'), 'Move Song number earlier');
});

await test('adding and removing, the limit in words, and focus after removal', () => {
    const b = build();
    radio('custom');
    $('.tag-builder-add').value = 'title';
    press('Add');
    assert.equal(b.getParts().length, 3);
    assert.equal(b.getParts()[2].join, ' ');
    assert.equal(document.activeElement.getAttribute('aria-label'), 'Options for Song title');
    assert.equal($('.tag-builder-add').disabled, true);
    assert.match($('.tag-builder-message').textContent, /3 parts is the most/);
    press('Remove Song number');
    assert.equal(document.activeElement.getAttribute('aria-label'), 'Options for Song title');
    press('Remove Song title');
    press('Remove Songbook name');
    assert.equal(document.activeElement, $('.tag-builder-add'));
    assert.match($('.tag-builder-message').textContent, /at least one part/);
});

await test('options: punctuation in words, the preset list, and your own words', () => {
    const b = build();
    radio('custom');
    press('Options for Song number');
    assert.equal($('.tag-builder-fields select').value, '0');
    $('.tag-builder-fields select').value = '1';
    $('.tag-builder-fields select').dispatchEvent(new window.Event('change'));
    assert.equal(b.getParts()[1].before, 'No. ');
    const before = $('[data-field="before"]');
    before.value = '(';
    before.dispatchEvent(new window.Event('input'));
    assert.equal(document.getElementById(before.getAttribute('aria-describedby')).textContent, 'open bracket');
    assert.equal($('.tag-builder-preview strong').textContent, 'Mission Praise (1008');
    assert.equal(describeText(', '), 'comma, a space');
    $('.tag-builder-add').value = 'text';
    press('Add');
    const words = $('[data-field="v"]');
    assert.equal(document.activeElement, words);
    words.value = '<b>x</b>';
    words.dispatchEvent(new window.Event('input'));
    assert.equal($('.tag-builder b'), null, 'never read as markup');
});

await test('every button says what it does and to what', () => {
    build();
    radio('custom');
    const labels = $$('.tag-builder-part button').map((b) => b.getAttribute('aria-label'));
    assert.ok(labels.includes('Move Songbook name earlier') && labels.includes('Remove Song number'), labels.join());
    assert.ok(labels.every(Boolean));
});

await test('with the drag library missing there are no handles and the buttons still work', async () => {
    build();
    await new Promise((r) => setTimeout(r, 20));
    assert.equal($('.tag-builder').classList.contains('tag-builder-draggable'), false);
});

await test('choosing a style again puts its parts back', () => {
    const b = build([{ k: 'title' }]);
    assert.equal($('input[value="custom"]').checked, true);
    radio('std');
    assert.deepEqual(b.getParts(), styles[0].parts);
    assert.ok(changes > 0);
});

console.warn = warn;
console.log('\n' + passed + ' checks passed.');
