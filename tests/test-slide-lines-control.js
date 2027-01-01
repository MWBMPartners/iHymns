/**
 * tests/test-slide-lines-control.js — the "Lines per slide" box (#2569)
 *
 * ELI5: the box shows the number that will be used and where it comes from,
 * a change counts for this download only until "Make this my usual", and two
 * churches that disagree are asked about, never guessed.
 *
 * The real module in a real (jsdom) page.
 *
 * Usage: node tests/test-slide-lines-control.js
 */
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://ihymns.test/' });
globalThis.window = dom.window;
globalThis.document = dom.window.document;
globalThis.localStorage = dom.window.localStorage;

const ui = await import('../appWeb/public_html/js/modules/slide-lines-control.js');
const rules = window.iHymnsSlideLines;
const churches = window.iHymnsExportChurches;
const told = [];
window.iHymnsApp = { syncStorage: (k) => told.push(k) };

const org = (id, name, lines) => ({ id, name, exportDefaults: { linesPerSlide: { lines } } });
const settle = () => new Promise((r) => setTimeout(r, 0));
const mount = async (orgs) => {
    churches.setLoader(async () => orgs);
    await churches.load();
    document.body.innerHTML = '<ul class="menu"></ul>';
    const menu = document.querySelector('.menu');
    ui.mountSlideLines(menu);
    await settle();
    const $ = (s) => menu.querySelector(s);
    const select = $('.slide-lines-select');
    return {
        menu, select, source: $('.slide-lines-source'), usual: $('.slide-lines-usual'), ask: $('.slide-lines-ask'),
        texts: () => [...select.options].map((o) => o.textContent),
        pick: (value) => { select.value = value; select.dispatchEvent(new window.Event('change')); },
    };
};

let passed = 0;
const test = async (name, fn) => {
    localStorage.clear(); told.length = 0;
    await fn(); passed++; console.log('  PASS  ' + name);
};

await test('with no church and nothing saved: whole section, 1 to 8, mounted once', async () => {
    const box = await mount([]);
    assert.deepEqual(box.texts(), ['Whole section', '1 line', '2 lines', '3 lines', '4 lines', '5 lines', '6 lines', '7 lines', '8 lines']);
    assert.equal(box.select.value, '0');
    assert.ok(box.usual.hidden && box.ask.hidden);
    ui.mountSlideLines(box.menu);
    assert.equal(box.menu.querySelectorAll('.slide-lines').length, 1);
    assert.deepEqual(await ui.slideLinesFor(box.menu), { lines: 0, leftover: 'strict', note: '' });
    assert.ok(box.select.closest('label').textContent.includes('Lines per slide'), 'the list has a name');
});

await test('the church is followed and named', async () => {
    const box = await mount([org(1, 'Hope Church', 2)]);
    assert.equal(box.select.value, 'org');
    assert.equal(box.texts()[0], 'My church’s setting (2 lines)');
    assert.equal(box.source.textContent, 'From Hope Church');
    assert.deepEqual(await ui.slideLinesFor(box.menu), { lines: 2, leftover: 'strict', note: '2 lines per slide, from Hope Church.' });
});

await test('a change is for this download only, until made the usual; whole section beats the church', async () => {
    const box = await mount([org(1, 'Hope Church', 2)]);
    box.pick('0');
    assert.equal(box.source.textContent, 'Just this time');
    assert.equal(localStorage.getItem(rules.KEY), null);
    assert.deepEqual(told, []);
    assert.equal((await ui.slideLinesFor(box.menu)).lines, 0);
    assert.equal(box.usual.hidden, false);
    box.usual.click();
    assert.deepEqual(JSON.parse(localStorage.getItem(rules.KEY)), { mode: 'own', lines: 0 });
    assert.deepEqual(told, [rules.KEY]);
    assert.deepEqual([box.source.textContent, box.usual.hidden, box.select.value], ['Your usual', true, '0']);
    /* Back to the church: its setting, made usual, is "not set" again. */
    box.pick('org');
    assert.equal((await ui.slideLinesFor(box.menu)).lines, 2);
    box.usual.click();
    assert.equal(localStorage.getItem(rules.KEY), null);
    assert.equal(box.source.textContent, 'From Hope Church');
});

await test('two churches that differ are asked about, and the one followed is remembered', async () => {
    const box = await mount([org(1, 'Hope Church', 2), org(2, 'Grace Church', 4)]);
    assert.equal(box.ask.hidden, false);
    assert.equal(box.select.value, '0');
    assert.match((await ui.slideLinesFor(box.menu)).note, /different numbers/);
    const buttons = [...box.ask.querySelectorAll('button')];
    assert.deepEqual(buttons.map((b) => b.textContent), ['Follow Hope Church (2 lines)', 'Follow Grace Church (4 lines)']);
    buttons[1].click();
    assert.deepEqual(JSON.parse(localStorage.getItem(rules.KEY)), { mode: 'org', org: 2 });
    assert.deepEqual([box.ask.hidden, box.select.value, box.source.textContent], [true, 'org', 'From Grace Church']);
    assert.equal((await ui.slideLinesFor(box.menu)).lines, 4);
});

await test('a saved number above 8 is shown; the editor\'s old number is moved over once, and 0 is not set', async () => {
    localStorage.setItem(rules.OLD_KEY, '12');
    const box = await mount([]);
    assert.equal(box.select.value, '12');
    assert.ok(box.texts().includes('12 lines'));
    assert.equal(localStorage.getItem(rules.OLD_KEY), null);
    assert.deepEqual(told, [], 'not sent like a choice: the account may hold a newer number');
    assert.equal(localStorage.getItem(rules.MOVED_KEY), '1', 'the sync settles it after reading the account');
    localStorage.clear();
    delete window.iHymnsApp;
    localStorage.setItem(rules.OLD_KEY, '3');
    rules.readSaved();
    assert.equal(localStorage.getItem(rules.MOVED_KEY), '1', 'the same with no sync on the page');
    assert.equal(localStorage.getItem(rules.UNSENT_KEY), null);
    window.iHymnsApp = { syncStorage: (k) => told.push(k) };
    localStorage.clear();
    localStorage.setItem(rules.OLD_KEY, '0');
    assert.equal(rules.readSaved(), null);
    assert.equal(localStorage.getItem(rules.KEY), null);
});

await test('a saved number is used without asking about churches; an unreadable church is said', async () => {
    localStorage.setItem(rules.KEY, JSON.stringify({ mode: 'own', lines: 3 }));
    let box = await mount([]);
    let asked = 0;
    churches.setLoader(async () => { asked++; throw new Error('offline'); });
    assert.deepEqual(await ui.slideLinesFor(box.menu), { lines: 3, leftover: 'strict', note: '3 lines per slide.' });
    assert.equal(asked, 0);
    localStorage.clear();
    const answer = await ui.slideLinesFor(box.menu);
    assert.equal(answer.lines, 0);
    assert.match(answer.note, /could not be read/);
});

await test('in Settings a change is saved as the usual, and "not set" can be chosen', async () => {
    churches.setLoader(async () => []);
    await churches.load();
    document.body.innerHTML = '<div class="box"></div>';
    const box = document.querySelector('.box');
    ui.mountSlideLines(box, { settings: true });
    await settle();
    const select = box.querySelector('select');
    assert.deepEqual([select.value, select.options[0].textContent], ['org', 'Not set (follow my church)']);
    select.value = '3';
    select.dispatchEvent(new window.Event('change'));
    assert.deepEqual(JSON.parse(localStorage.getItem(rules.KEY)), { mode: 'own', lines: 3 });
    assert.ok(box.querySelector('.slide-lines-usual').hidden);
    select.value = 'org';
    select.dispatchEvent(new window.Event('change'));
    assert.equal(localStorage.getItem(rules.KEY), null);
    assert.equal(select.value, 'org');
});

await test('the leftover line: shown from 2 lines, changed for this download, kept with another number', async () => {
    const box = await mount([]);
    const line = box.menu.querySelector('.slide-lines-leftover');
    const radio = (word) => line.querySelector(`input[value="${word}"]`);
    const choose = (word) => { radio(word).checked = true; radio(word).dispatchEvent(new window.Event('change')); };
    assert.ok(line.hidden, 'whole section has no leftover');
    box.pick('1');
    assert.ok(line.hidden, 'nor has one line per slide');
    box.pick('2');
    assert.deepEqual([line.hidden, line.open], [false, false]);
    assert.equal(line.querySelector('summary').textContent, 'Leftover line: on its own slide');
    assert.equal(radio('join').parentElement.textContent, 'Add it to the last slide (5 lines: 2, 3)');
    choose('join');
    assert.equal(line.querySelector('summary').textContent, 'Leftover line: add it to the last slide');
    box.pick('4');
    assert.ok(radio('join').checked, 'another number keeps it');
    assert.equal(localStorage.getItem(rules.KEY), null);
    assert.deepEqual(await ui.slideLinesFor(box.menu),
        { lines: 4, leftover: 'join', note: '4 lines per slide, a leftover line added to the last slide.' });
    box.usual.click();
    assert.deepEqual(JSON.parse(localStorage.getItem(rules.KEY)), { mode: 'own', lines: 4, leftover: 'join' });
    assert.ok(box.usual.hidden);
    choose('even');
    assert.equal(box.usual.hidden, false, 'a different leftover can be made the usual');
});

await test('3 lines to 1 (or the whole section) and back keeps the leftover choice', async () => {
    for (const where of [{}, { settings: true }]) {
        localStorage.clear();
        document.body.innerHTML = '<div class="box"></div>';
        const box = document.querySelector('.box');
        ui.mountSlideLines(box, where);
        await settle();
        const select = box.querySelector('select');
        const pick = (v) => { select.value = v; select.dispatchEvent(new window.Event('change')); };
        const join = box.querySelector('input[value="join"]');
        pick('3');
        join.checked = true;
        join.dispatchEvent(new window.Event('change'));
        for (const away of ['1', '0']) {
            pick(away);
            pick('3');
            assert.equal((await ui.slideLinesFor(box)).leftover, 'join', `by way of ${away}, ${JSON.stringify(where)}`);
        }
    }
});

await test('in an export menu, Up and Down stay with the list and do not move to the next menu item', async () => {
    const box = await mount([]);
    /* As Bootstrap listens: on the document, before the event reaches the list. */
    const taken = [];
    const menuKeys = (e) => taken.push(e.key);
    document.addEventListener('keydown', menuKeys, true);
    const press = (el, key) => {
        const event = new window.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true });
        el.dispatchEvent(event);
        return event.defaultPrevented;
    };
    assert.equal(press(box.select, 'ArrowDown'), false, 'the list still changes');
    press(box.select, 'ArrowUp');
    assert.deepEqual(taken, []);
    press(box.select, 'Escape');
    press(box.usual, 'ArrowDown');
    assert.deepEqual(taken, ['Escape', 'ArrowDown'], 'everything else is left to the menu');
    document.removeEventListener('keydown', menuKeys, true);
});

await test('churches that differ only in the leftover are not asked about, nor one of them picked', async () => {
    const two = [org(1, 'Hope', 2), org(2, 'Grace', 2)];
    two[1].exportDefaults.linesPerSlide.leftover = 'join';
    two[0].exportDefaults.linesPerSlide.leftover = 'even';
    const box = await mount(two);
    assert.ok(box.ask.hidden);
    assert.equal((await ui.slideLinesFor(box.menu)).leftover, 'strict');
    box.pick('org');
    assert.deepEqual([(await ui.slideLinesFor(box.menu)).lines, (await ui.slideLinesFor(box.menu)).leftover], [2, 'strict']);
});

await test('formats that cannot be promised to split say so', () => {
    const two = { lines: 2, leftover: 'strict', note: '2 lines per slide.' };
    assert.equal(ui.slideLinesNote('proPresenter7', two), two.note);
    assert.match(ui.slideLinesNote('chordPro', two), /does not use slides/);
    assert.match(ui.slideLinesNote('proclaim', two), /could not confirm/);
    assert.match(ui.slideLinesNote('openSong', two), /2 lines per slide\. Not yet tried in OpenSong/);
    assert.match(ui.slideLinesNote('openLyrics', two), /Not yet tried in OpenLP/);
    assert.equal(ui.slideLinesNote('openSong', { lines: 0, leftover: 'strict', note: '' }), '');
    assert.equal(ui.slideLinesNote('chordPro', { lines: 0, leftover: 'strict', note: '' }), '');
    assert.equal(ui.slideLinesNote('ihymns', two), '');
});

console.log('\n' + passed + ' checks passed.');
