/* ==========================================================================
 *  slide-lines-control.js — the "Lines per slide" box (#2569, D-240)
 *
 *  Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 *  This software is proprietary.
 *
 *  ELI5: the one box beside every export: "My church's setting", "Whole
 *  section" or 1 to 8 lines, with where the number comes from and a button to
 *  make it your usual. Changing it counts for this download only. At 2 lines
 *  or more, a closed line below says what happens to a line left over (D-241).
 *
 *  Detail: every screen that calls an exporter mounts this and asks
 *  slideLinesFor() when the button is pressed (tests/test-slide-lines-screens.js
 *  checks both). The rules and the saved choice are in
 *  manage/editor/slide-lines.js. The public export menu is in a page copy
 *  shared by everyone, so the person's choice is filled in here, never by the
 *  server (.claude/CLAUDE.md rule #6).
 * ========================================================================== */

/* Side effects only: sets window.iHymnsSlideLines. */
import '../../manage/editor/slide-lines.js';
/* Sets window.iHymnsExportChurches and how it fetches. */
import './export-churches.js';

const rules = () => window.iHymnsSlideLines;

/* In an export menu, Bootstrap takes Up and Down to move between the menu
   items, before the list sees them. It listens on the document on the way
   down, so this stops them one step earlier; the list still changes. */
const keepArrows = (e) => {
    if ((e.key === 'ArrowUp' || e.key === 'ArrowDown')
        && e.target?.classList?.contains('slide-lines-select')) { e.stopPropagation(); }
};
const churchList = () => rules().churchesFrom(window.iHymnsExportChurches?.list());
const unread = () => !!window.iHymnsExportChurches?.unread();
const loadChurches = () => window.iHymnsExportChurches?.load() || Promise.resolve([]);

const counted = (n) => (n === 1 ? '1 line' : n + ' lines');
/* The three choices: [stored word, short name, said after a download]. */
const LEFTOVER = [
    ['strict', 'On its own slide', ''],
    ['even', 'Share lines out evenly', 'lines shared out evenly'],
    ['join', 'Add it to the last slide', 'a leftover line added to the last slide'],
];
let groups = 0;   /* each box needs its own radio group: tiles repeat it */
const ASK = 'Your churches use different numbers, so each section is on one slide.';
const UNREAD = 'Your church’s setting could not be read, so each section is on one slide.';
/* Said instead of the number: nothing may claim the slides were split. */
const NOT_SPLIT = {
    chordPro: 'ChordPro does not use slides.',
    proclaim: 'The file has an empty line between slides. We could not confirm that Proclaim splits there.',
};
/* Formats whose files are marked, where something is still to be said. */
const ALSO_SAY = {
    openSong: 'Not yet tried in OpenSong itself. OpenLP may ignore these breaks, so use the OpenLP file there.',
    openLyrics: 'Not yet tried in OpenLP itself, and OpenLP 2.4 ignores these breaks.',
};

/**
 * Add the box to `parent`, once.
 * @param {Element|null} parent
 * @param {{before?: Element|null, settings?: boolean}} [where]
 *   settings: the box on the Settings page, where there is no one download, so
 *   a change is saved as the usual and "not set" can be chosen
 * @returns {Element|null} the box
 */
export function mountSlideLines(parent, where = {}) {
    if (!parent || typeof parent.insertBefore !== 'function') { return null; }
    const existing = parent.querySelector('.slide-lines');
    if (existing) { return existing; }
    const doc = parent.ownerDocument || document;
    /* The same function each time, so it is only ever listening once. */
    doc.defaultView?.addEventListener('keydown', keepArrows, true);
    const make = (tag, className, text) => {
        const el = doc.createElement(tag);
        el.className = className;
        if (text !== undefined) { el.textContent = text; }
        return el;
    };
    const panel = doc.createElement(parent.tagName === 'UL' ? 'li' : 'div');
    panel.className = 'slide-lines px-3 py-1';
    /* A click inside a dropdown must not close it. */
    panel.addEventListener('click', (e) => e.stopPropagation());

    /* A wrapping <label> names the list without an id, which would repeat on
       /songbooks (one menu per tile). */
    const label = make('label', 'd-block small mb-1');
    const select = make('select', 'form-select form-select-sm w-auto slide-lines-select');
    label.append(make('span', 'text-body-secondary d-block', 'Lines per slide'), select);
    const source = make('div', 'slide-lines-source small text-body-secondary');
    source.setAttribute('aria-live', 'polite');
    const ask = make('fieldset', 'slide-lines-ask small mb-1');
    ask.hidden = true;
    const usual = make('button', 'btn btn-outline-secondary btn-sm slide-lines-usual mb-1', 'Make this my usual');
    usual.type = 'button';
    usual.hidden = true;

    /* Shut in an export menu, open in Settings. */
    const leftover = make('details', 'slide-lines-leftover small mb-1');
    leftover.open = !!where.settings;
    leftover.hidden = true;
    const summary = make('summary', '');
    const set = make('fieldset', '');
    set.append(make('legend', 'visually-hidden', 'What happens to a leftover line'));
    const name = 'slide-lines-leftover-' + (groups += 1);
    const radios = LEFTOVER.map(([word]) => {
        const row = make('label', 'd-block');
        const radio = make('input', 'form-check-input me-1');
        radio.type = 'radio';
        radio.name = name;
        radio.value = word;
        const text = make('span', '');
        row.append(radio, text);
        set.append(row);
        radio.addEventListener('change', () => { if (radio.checked) { setLeftover(word); } });
        return { radio, text };
    });
    leftover.append(summary, set);

    const inForce = () => rules().resolve({
        once: panel.slideLinesOnce, saved: rules().readSaved(), churches: churchList(),
    });
    const setLeftover = (word) => {
        const choice = { mode: 'own', lines: inForce().lines, leftover: word };
        if (where.settings) { rules().saveUsual(choice); } else { panel.slideLinesOnce = choice; }
        refresh();
    };
    /* Each choice with what it does to a verse one line longer than two slides. */
    const showLeftover = (answer) => {
        leftover.hidden = answer.lines < 2;
        if (leftover.hidden) { return; }
        const example = answer.lines * 2 + 1;
        LEFTOVER.forEach(([word, label_], i) => {
            radios[i].radio.checked = word === answer.leftover;
            radios[i].text.textContent =
                `${label_} (${example} lines: ${rules().slideSizes(example, answer.lines, word).join(', ')})`;
        });
        summary.textContent = 'Leftover line: '
            + LEFTOVER.find(([word]) => word === answer.leftover)[1].toLowerCase();
    };

    /* "Just this time": held by this box until the page is left. */
    panel.slideLinesOnce = null;
    let built = '';
    let asked = '';
    /* The leftover last in force at 2 lines or more. At 1 line or the whole
       section there is none to store, so it is held here for the way back. */
    let kept = 'strict';
    /* What "My church's setting" would give, whatever is picked now. */
    const churchAnswer = () => {
        const saved = rules().readSaved();
        return rules().resolve({ saved: saved?.mode === 'org' ? saved : null, churches: churchList() });
    };

    const fill = (church, extra) => {
        const choices = [];
        if (church) { choices.push(['org', `My church’s setting (${church.lines ? counted(church.lines) : 'whole section'})`]); }
        else if (where.settings) { choices.push(['org', 'Not set (follow my church)']); }
        choices.push(['0', 'Whole section']);
        const numbers = new Set(extra.filter((n) => n > 0));
        for (let n = 1; n <= rules().LIMITS.picker; n++) { numbers.add(n); }
        [...numbers].sort((a, b) => a - b).forEach((n) => choices.push([String(n), counted(n)]));
        const key = JSON.stringify(choices);
        if (key === built) { return; }
        built = key;
        select.textContent = '';
        choices.forEach(([value, text]) => {
            const option = make('option', '', text);
            option.value = value;
            select.appendChild(option);
        });
    };

    const askWhich = (list) => {
        const key = JSON.stringify(list);
        if (key === asked) { return; }
        asked = key;
        ask.textContent = '';
        ask.append(make('legend', 'small mb-1 fs-6', 'Your churches use different numbers. Follow one?'));
        list.forEach((church) => {
            const button = make('button', 'btn btn-outline-secondary btn-sm me-1 mb-1',
                `Follow ${church.name} (${church.lines ? counted(church.lines) : 'whole section'})`);
            button.type = 'button';
            button.addEventListener('click', () => {
                panel.slideLinesOnce = null;
                rules().saveUsual({ mode: 'org', org: church.id });
                refresh();
                select.focus?.();
            });
            ask.append(button);
        });
    };

    const refresh = () => {
        const saved = rules().readSaved();
        const once = rules().normalise(panel.slideLinesOnce);
        const answer = rules().resolve({ once, saved, churches: churchList() });
        const fromChurch = churchAnswer();
        const church = fromChurch.from === 'church' ? fromChurch.church : null;
        fill(church, [once?.lines, saved?.lines, church?.lines]);
        const chosen = once || (saved?.mode === 'own' ? saved : null);
        if (chosen?.mode === 'own') { select.value = String(chosen.lines); }
        else { select.value = church || where.settings ? 'org' : '0'; }
        const from = { once: 'Just this time', usual: 'Your usual', church: 'From ' + (answer.church?.name || '') };
        source.textContent = from[answer.from]
            || (answer.ask ? ASK : (unread() ? UNREAD : ''));
        source.hidden = source.textContent === '';
        ask.hidden = !answer.ask;
        if (answer.ask) { askWhich(churchList()); }
        showLeftover(answer);
        if (answer.lines >= 2) { kept = answer.leftover; }
        usual.hidden = !once || (once.mode === 'own'
            ? saved?.mode === 'own' && saved.lines === once.lines && saved.leftover === once.leftover
            : saved === null || saved.mode === 'org');
    };

    select.addEventListener('change', () => {
        /* Another number keeps the leftover then in force (D-241). */
        const now = inForce();
        const own = { mode: 'own', lines: Number(select.value), leftover: now.lines >= 2 ? now.leftover : kept };
        if (where.settings) {
            rules().saveUsual(select.value === 'org' ? null : own);
            refresh();
            return;
        }
        const answer = churchAnswer();
        const church = answer.church;
        if (select.value !== 'org' || !church) { panel.slideLinesOnce = own; }
        /* Churches that differ only in the leftover are not followed by name:
           that would pick one church's leftover. */
        else if (answer.leftover === (church.leftover || 'strict')
            && churchList().find((c) => c.id === church.id)?.leftover === church.leftover) {
            panel.slideLinesOnce = { mode: 'org', org: church.id };
        } else { panel.slideLinesOnce = { mode: 'own', lines: church.lines }; }
        refresh();
    });
    usual.addEventListener('click', () => {
        const once = panel.slideLinesOnce;
        if (!once) { return; }
        /* Following the church is "not set", unless the person's churches differ. */
        const differ = new Set(churchList().map((c) => c.lines + ' ' + (c.leftover || 'strict'))).size > 1;
        panel.slideLinesOnce = null;
        rules().saveUsual(once.mode === 'own' || differ ? once : null);
        refresh();
        select.focus?.();
    });

    const loadThenRefresh = () => { loadChurches().then(refresh); };
    /* Another box may have changed the choice since this one was built. */
    select.addEventListener('focus', refresh);
    if (typeof parent.closest === 'function') {
        parent.closest('.dropdown, .btn-group, .modal')?.addEventListener('show.bs.dropdown', loadThenRefresh);
    }
    rules().onUsualChange(() => {
        if (panel.isConnected === false) { return false; }
        refresh();
        return true;
    });

    panel.append(label, leftover, source, ask, usual);
    parent.insertBefore(panel, where.before || null);
    refresh();
    loadThenRefresh();
    return panel;
}

/**
 * The number to export with, asked when the button is pressed. The church is
 * only waited for (a few seconds at most) when the answer depends on it.
 * @param {Element|null} parent where the box was mounted
 * @returns {Promise<{lines: number, leftover: string, note: string}>} note: what to tell the person
 */
export async function slideLinesFor(parent) {
    const panel = parent?.querySelector?.('.slide-lines');
    if (!panel) { return { lines: 0, leftover: 'strict', note: '' }; }
    const once = rules().normalise(panel.slideLinesOnce);
    const saved = rules().readSaved();
    const needsChurch = (once || saved)?.mode !== 'own';
    if (needsChurch) { await loadChurches(); }
    const answer = rules().resolve({ once, saved, churches: churchList() });
    let note = '';
    if (answer.lines) {
        const said = LEFTOVER.find(([word]) => word === answer.leftover)[2];
        note = counted(answer.lines) + ' per slide'
            + (said ? ', ' + said : '')
            + (answer.from === 'church' ? ', from ' + answer.church.name : '') + '.';
    } else if (answer.ask) {
        note = ASK;
    } else if (needsChurch && unread()) {
        note = UNREAD;
    }
    return { lines: answer.lines, leftover: answer.leftover, note };
}

/** What to say after a download in `format`. */
export function slideLinesNote(format, answer) {
    if (NOT_SPLIT[format]) { return answer.lines ? NOT_SPLIT[format] : ''; }
    if (format === 'ihymns' || format === 'every-detail') { return ''; }
    return answer.lines && ALSO_SAY[format] ? answer.note + ' ' + ALSO_SAY[format] : answer.note;
}
