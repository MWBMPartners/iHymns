/**
 * iHymns — tag-builder.js: put tags in order, with their punctuation (#2486, D-197)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a list of parts (a song's number, a songbook's name, your own words) that
 * you can add, remove and move with buttons, or drag, with the result shown at the
 * top and ready-made styles to start from.
 *
 * Detail: knows nothing about ProPresenter. It is given the tags, the styles, the
 * limits, a preview function and a check function, so file names could use it
 * later. A part is { k, join?, before?, after?, v? (only when k is 'text') }.
 * Everything is put on the page with textContent. Buttons come first; dragging
 * (SortableJS) is an extra, added only when the library loads (WCAG 2.2 2.5.7).
 * Each change is spoken once; the preview is deliberately not a live region, or
 * it would be read twice.
 *
 * @see appWeb/public_html/js/modules/pp7-album-dialog.js  the one caller so far
 */

import { announce } from '../utils/announce.js';
import { loadSortable } from '../utils/sortable-loader.js';
import { prefersReducedMotion } from '../utils/motion.js';

const TEXT_KEY = 'text';
const CUSTOM = 'custom';
const AFFIXES = [
    ['before', 'Before it'],
    ['after', 'After it'],
    ['join', 'Between this and the one before'],
];
const NAMED = {
    '(': 'open bracket', ')': 'close bracket', '[': 'open square bracket', ']': 'close square bracket',
    '#': 'hash sign', ',': 'comma', '.': 'full stop', '-': 'hyphen', ':': 'colon', ';': 'semicolon',
    '/': 'slash', '|': 'vertical bar', '\u2013': 'dash', '\u2014': 'long dash', '"': 'quotation mark', "'": 'apostrophe',
};

/** Punctuation and spaces in words, so a screen reader says what is there. */
export function describeText(text) {
    if (!text) { return 'nothing'; }
    if (/[\p{L}\p{N}]/u.test(text)) { return '“' + text + '”'; }
    return Array.from(text).map((c) => (c === ' ' ? 'a space' : NAMED[c] || c)).join(', ');
}

const copy = (parts) => parts.map((p) => ({ ...p }));
/* Punctuation left empty is not kept, so two equal rows compare equal. */
const tidy = (part) => {
    const out = { k: part.k };
    ['join', 'before', 'after', 'v'].forEach((f) => { if (part[f]) { out[f] = part[f]; } });
    return out;
};
const same = (a, b) => JSON.stringify(a.map(tidy)) === JSON.stringify(b.map(tidy));

let uid = 0;

/**
 * @param {object} config
 * @param {Document} [config.document]
 * @param {Array<{key:string,name:string,group:string,presets?:Array<{label:string,before?:string,after?:string}>}>} config.tags
 * @param {Array<{key:string,name:string,parts:object[]}>} config.styles
 * @param {{parts:number,affix:number,text:number}} config.limits
 * @param {object[]} config.parts  the starting row
 * @param {(parts:object[])=>Array<{label:string,text:string}>} config.preview  first line is the main one
 * @param {(parts:object[])=>boolean} [config.check]  false = too big to keep
 * @param {(parts:object[])=>void} [config.onChange]
 * @returns {{element:HTMLElement, getParts:()=>object[], refresh:()=>void, destroy:()=>void}}
 */
export function createTagBuilder(config) {
    const doc = config.document || document;
    const { tags, styles, limits } = config;
    const id = 'tag-builder-' + (++uid);
    let parts = copy(config.parts);
    let custom = !styles.some((s) => same(s.parts, parts));
    let open = -1;
    let sortable = null;
    let gone = false;

    const make = (tag, className, text) => {
        const el = doc.createElement(tag);
        if (className) { el.className = className; }
        if (text !== undefined) { el.textContent = text; }
        return el;
    };
    const button = (className, text, label, run) => {
        const b = make('button', 'btn btn-sm tag-builder-btn ' + className, text);
        b.type = 'button';
        if (label) { b.setAttribute('aria-label', label); }
        b.addEventListener('click', run);
        return b;
    };
    const known = (key) => tags.find((t) => t.key === key);
    const nameOf = (part) => (part.k === TEXT_KEY ? 'Your own words' : (known(part.k)?.name || 'Not available here'));
    const mainText = (list) => config.preview(list)[0]?.text || 'blank';

    const root = make('div', 'tag-builder');
    const previewBox = make('div', 'tag-builder-preview mb-3');
    const styleBox = make('fieldset', 'mb-3');
    const editor = make('div', 'tag-builder-editor');
    const list = make('ol', 'tag-builder-parts list-unstyled mb-2');
    const addRow = make('div', 'd-flex flex-wrap gap-2 align-items-end');
    const message = make('p', 'tag-builder-message small mb-1');
    root.append(previewBox, styleBox, editor);
    editor.append(list, message, addRow);

    /* Add: the tags grouped as they were given, then your own words. */
    const addLabel = make('label', 'small mb-0', 'Add a part');
    const addSelect = make('select', 'form-select form-select-sm tag-builder-add');
    addSelect.id = id + '-add';
    addLabel.htmlFor = addSelect.id;
    const groups = new Map();
    tags.forEach((t) => {
        if (!groups.has(t.group)) {
            const g = make('optgroup');
            g.label = t.group;
            groups.set(t.group, g);
            addSelect.append(g);
        }
        const o = make('option', '', t.name);
        o.value = t.key;
        groups.get(t.group).append(o);
    });
    const textGroup = make('optgroup');
    textGroup.label = 'Text';
    const textOption = make('option', '', 'Your own words');
    textOption.value = TEXT_KEY;
    textGroup.append(textOption);
    addSelect.append(textGroup);
    const addButton = button('btn-outline-primary', 'Add', '', () => {
        if (parts.length >= limits.parts) { return; }
        const part = { k: addSelect.value };
        if (parts.length) { part.join = ' '; }
        const preset = known(part.k)?.presets?.[0];
        if (preset?.before) { part.before = preset.before; }
        if (preset?.after) { part.after = preset.after; }
        if (part.k === TEXT_KEY) { part.v = 'Text'; }
        parts.push(part);
        open = parts.length - 1;
        changed(nameOf(part) + ' added, ' + parts.length + ' of ' + parts.length);
        focusIn(open, part.k === TEXT_KEY ? '[data-field="v"]' : '.tag-builder-options');
    });
    const addWrap = make('div');
    addWrap.append(addLabel, addSelect);
    addRow.append(addWrap, addButton);

    function focusIn(index, selector) {
        const li = list.children[index];
        const target = li && li.querySelector(selector);
        if (target) { target.focus(); }
        return !!target;
    }

    function drawPreview() {
        previewBox.textContent = '';
        config.preview(parts).forEach((line) => {
            const p = make('p', 'mb-1 text-break');
            p.append(make('span', 'small text-body-secondary me-1', line.label + ':'),
                make('strong', '', line.text || 'blank'));
            previewBox.append(p);
        });
    }

    function drawStyles() {
        styleBox.textContent = '';
        styleBox.append(make('legend', 'fs-6', 'Styles'));
        const choice = (value, label, checked) => {
            const wrap = make('div', 'form-check tag-builder-style');
            const radio = make('input', 'form-check-input');
            radio.type = 'radio';
            radio.name = id + '-style';
            radio.id = id + '-style-' + value;
            radio.value = value;
            radio.checked = checked;
            const l = make('label', 'form-check-label text-break', label);
            l.htmlFor = radio.id;
            radio.addEventListener('change', () => {
                custom = value === CUSTOM;
                if (!custom) { parts = copy(styles.find((s) => s.key === value).parts); }
                open = -1;
                drawPreview();
                drawEditor();
                config.onChange?.(copy(parts));
                announce(label);
            });
            wrap.append(radio, l);
            styleBox.append(wrap);
        };
        const match = custom ? null : styles.find((s) => same(s.parts, parts));
        styles.forEach((s) => choice(s.key, mainText(s.parts), match === s));
        choice(CUSTOM, 'Make my own', !match);
    }

    /* One change to the row: redraw, tell the caller, say it once. */
    function changed(spoken) {
        custom = true;
        styleBox.querySelector('[value="' + CUSTOM + '"]').checked = true;
        drawPreview();
        drawEditor();
        config.onChange?.(copy(parts));
        announce(spoken + '. ' + mainText(parts));
    }

    function move(from, to) {
        if (to < 0 || to >= parts.length || to === from) { return; }
        const [part] = parts.splice(from, 1);
        const wasFirst = from === 0 ? part : parts[0];
        parts.splice(to, 0, part);
        /* A part that was first never needed anything before it; once another is
           ahead of it, a space stops the two running together. */
        if (wasFirst !== parts[0] && wasFirst.join === undefined) { wasFirst.join = ' '; }
        if (open === from) { open = to; } else { open = -1; }
        changed(nameOf(part) + ' moved to ' + (to + 1) + ' of ' + parts.length);
    }

    function moveByButton(from, step) {
        const to = from + step;
        move(from, to);
        const wanted = step < 0 ? '.tag-builder-up' : '.tag-builder-down';
        const other = step < 0 ? '.tag-builder-down' : '.tag-builder-up';
        if (!focusIn(to, wanted + ':not([disabled])')) { focusIn(to, other + ':not([disabled])'); }
    }

    function remove(index) {
        const [part] = parts.splice(index, 1);
        open = -1;
        changed(nameOf(part) + ' removed');
        if (!focusIn(Math.min(index, parts.length - 1), '.tag-builder-options')) { addSelect.focus(); }
    }

    /* The fields of one part. Typing redraws the preview only, so focus and the
       cursor stay where they are. */
    function optionsFor(part, index, summary) {
        const box = make('div', 'tag-builder-fields mt-2');
        box.id = id + '-fields-' + index;
        const limitNote = make('p', 'small mb-0');
        const field = (name, label, max) => {
            const wrap = make('div', 'mb-2');
            const input = make('input', 'form-control form-control-sm');
            input.type = 'text';
            input.maxLength = max;
            input.id = box.id + '-' + name;
            input.dataset.field = name;
            input.value = part[name] || '';
            const l = make('label', 'form-label small mb-0', label);
            l.htmlFor = input.id;
            const said = make('div', 'form-text', describeText(input.value));
            said.id = input.id + '-said';
            input.setAttribute('aria-describedby', said.id);
            input.addEventListener('input', () => {
                if (input.value) { part[name] = input.value; } else { delete part[name]; }
                said.textContent = describeText(input.value);
                limitNote.textContent = input.value.length >= max ? label + ': ' + max + ' characters is the most.' : '';
                custom = true;
                styleBox.querySelector('[value="' + CUSTOM + '"]').checked = true;
                summary.textContent = summaryOf(part);
                drawPreview();
                checkSize();
                config.onChange?.(copy(parts));
            });
            input.addEventListener('change', () => announce(label + ': ' + describeText(input.value) + '. ' + mainText(parts)));
            wrap.append(l, input, said);
            return wrap;
        };
        if (part.k === TEXT_KEY) { box.append(field('v', 'Words', limits.text)); }

        const presets = known(part.k)?.presets;
        if (presets) {
            const wrap = make('div', 'mb-2');
            const select = make('select', 'form-select form-select-sm');
            select.id = box.id + '-preset';
            const l = make('label', 'form-label small mb-0', 'How it looks');
            l.htmlFor = select.id;
            presets.forEach((p, i) => {
                const o = make('option', '', p.label);
                o.value = String(i);
                select.append(o);
            });
            const other = make('option', '', 'Something else');
            other.value = '';
            select.append(other);
            const at = presets.findIndex((p) => (p.before || '') === (part.before || '') && (p.after || '') === (part.after || ''));
            select.value = at < 0 ? '' : String(at);
            select.addEventListener('change', () => {
                const p = presets[Number(select.value)];
                if (select.value === '' || !p) { return; }
                ['before', 'after'].forEach((n) => { if (p[n]) { part[n] = p[n]; } else { delete part[n]; } });
                changed(nameOf(part) + ' looks like ' + p.label);
                focusIn(index, '.tag-builder-fields select');
            });
            wrap.append(l, select);
            box.append(wrap);
        }
        AFFIXES.forEach(([name, label]) => {
            if (name === 'join' && index === 0) { return; }
            box.append(field(name, label, limits.affix));
        });
        box.append(limitNote);
        return box;
    }

    function summaryOf(part) {
        const bits = [];
        if (part.k === TEXT_KEY) { bits.push('says ' + describeText(part.v)); }
        AFFIXES.forEach(([name, label]) => { if (part[name]) { bits.push(label.toLowerCase() + ': ' + describeText(part[name])); } });
        return bits.join('; ');
    }

    function checkSize() {
        const ok = !config.check || config.check(copy(parts));
        const full = parts.length >= limits.parts;
        addButton.disabled = addSelect.disabled = full;
        message.textContent = !parts.length ? 'Add at least one part.'
            : full ? limits.parts + ' parts is the most.'
                : ok ? ''
                    : parts.some((p) => p.k === TEXT_KEY && !p.v) ? 'Type the words, or remove that part.'
                        : 'This is too long to keep. Make it shorter.';
    }

    function drawEditor() {
        editor.hidden = !custom;
        list.textContent = '';
        parts.forEach((part, index) => {
            const name = nameOf(part);
            const li = make('li', 'tag-builder-part border rounded p-2 mb-2');
            const row = make('div', 'd-flex flex-wrap gap-1 align-items-center');
            const handle = make('span', 'tag-builder-handle', '⠿');
            handle.setAttribute('aria-hidden', 'true');
            const title = make('span', 'tag-builder-name me-auto text-break', name);
            const summary = make('div', 'small text-body-secondary text-break', summaryOf(part));
            const options = button('btn-outline-secondary tag-builder-options', 'Options', 'Options for ' + name, () => {
                open = open === index ? -1 : index;
                drawEditor();
                focusIn(index, '.tag-builder-options');
            });
            options.setAttribute('aria-expanded', String(open === index));
            const up = button('btn-outline-secondary tag-builder-up', '↑', 'Move ' + name + ' earlier', () => moveByButton(index, -1));
            const down = button('btn-outline-secondary tag-builder-down', '↓', 'Move ' + name + ' later', () => moveByButton(index, 1));
            up.disabled = index === 0;
            down.disabled = index === parts.length - 1;
            const del = button('btn-outline-danger tag-builder-remove', '×', 'Remove ' + name, () => remove(index));
            row.append(handle, title, options, up, down, del);
            li.append(row, summary);
            if (open === index) { li.append(optionsFor(part, index, summary)); }
            list.append(li);
        });
        checkSize();
    }

    function refresh() {
        drawPreview();
        drawStyles();
        drawEditor();
    }
    refresh();

    /* Dragging is an extra: without the library the buttons do everything. */
    loadSortable().then((Sortable) => {
        if (gone) { return; }
        sortable = new Sortable(list, {
            handle: '.tag-builder-handle',
            animation: prefersReducedMotion() ? 0 : 150,
            onEnd: (e) => move(e.oldIndex, e.newIndex),
        });
        root.classList.add('tag-builder-draggable');
    }).catch(() => { /* no handles shown */ });

    return {
        element: root,
        getParts: () => parts.map(tidy),
        refresh,
        destroy: () => {
            gone = true;
            sortable?.destroy();
            sortable = null;
            root.remove();
        },
    };
}
