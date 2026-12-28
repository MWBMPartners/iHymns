/**
 * service-end-bar.js — "this service ends at …" plus Add time, for the leader's screens (#2423, D-135)
 *
 * ELI5: a church service now has an end time. This small strip tells the leader when it ends, warns them
 * in the last five minutes, and has an "Add 30 minutes" button. It is the one copy used by both the
 * projection page and the leader's own page. It never decides anything itself: the server owns the end time;
 * this only shows what the server last said (`endsAt`) and asks the server to add time.
 *
 * DETAILED — the page calls `bar.update(endsAtIso)` with the `endsAt` the server returns from code rotate /
 * current, and `bar.setEnded()` when the server answers with the reason word `session_ended`. Add time posts
 * `service_session_extend`; success updates the strip, a `session_ended` answer calls `onEnded`, any other
 * failure says so in plain words and keeps the strip (rule #35: reason words, never the server's sentence).
 * The warning is a polite live region, so a screen reader hears it once; the strip is a plain element, not
 * a modal, so it never blocks the song controls.
 */

import { formatInstant } from '../utils/datetime.js';

const WARN_SECONDS = 300;
const ADD_MINUTES = 30;

/** The end time in the viewer's own time zone, with the zone named (rule #59: the one shared formatter). '' when unreadable. */
export function formatEndTime(iso) {
    const f = formatInstant(iso, { style: 'compact' });
    return f ? f.text : '';
}

/** The line shown for a given end and "now": pure, so it can be tested without a page. */
export function endLine(iso, nowMs) {
    const t = Date.parse(iso || '');
    if (!Number.isFinite(t)) { return { text: '', warn: false }; }
    const left = Math.round((t - nowMs) / 1000);
    const at = formatEndTime(iso);
    if (left <= 0) { return { text: 'This service has ended.', warn: true }; }
    if (left <= WARN_SECONDS) {
        const mins = Math.max(1, Math.ceil(left / 60));
        return { text: 'Ending in about ' + mins + (mins === 1 ? ' minute' : ' minutes') + ' (' + at + '). Add time to keep it going.', warn: true };
    }
    return { text: 'Planned to end at ' + at + '. It carries on while you are changing songs.', warn: false };
}

export function createServiceEndBar({ mount, apiCall, getSessionId, onEnded }) {
    const wrap = document.createElement('div');
    wrap.className = 'svc-end-bar d-flex flex-wrap align-items-center gap-2 small';
    const line = document.createElement('span');
    line.setAttribute('role', 'status');
    line.setAttribute('aria-live', 'polite');
    const add = document.createElement('button');
    add.type = 'button';
    add.className = 'btn btn-sm btn-outline-secondary';
    add.textContent = 'Add ' + ADD_MINUTES + ' minutes';
    const note = document.createElement('span');
    note.className = 'text-secondary';
    wrap.appendChild(line);
    wrap.appendChild(add);
    wrap.appendChild(note);
    wrap.hidden = true;
    mount.appendChild(wrap);

    let endsAt = '';
    let timer = null;
    let lastWarnText = '';

    function paint() {
        const r = endLine(endsAt, Date.now());
        if (!endsAt) { wrap.hidden = true; return; }
        wrap.hidden = false;
        if (r.text !== lastWarnText) { line.textContent = r.text; lastWarnText = r.text; }
        line.classList.toggle('text-danger', r.warn);
    }

    add.addEventListener('click', async function () {
        const sid = getSessionId();
        if (!sid) { return; }
        add.disabled = true;
        note.textContent = '';
        try {
            const d = await apiCall('service_session_extend', { method: 'POST', body: { sessionId: sid, minutes: ADD_MINUTES } });
            if (d && d.ok) {
                endsAt = d.endsAt || endsAt;
                note.textContent = d.atHardStop ? 'That is the latest a service can run.' : '';
                paint();
            } else if (d && d.reason === 'session_ended') {
                api.setEnded();
                if (typeof onEnded === 'function') { onEnded(); }
            } else {
                note.textContent = 'Could not add time. Try again.';
            }
        } catch (_e) {
            note.textContent = 'Could not add time. Check your connection and try again.';
        }
        add.disabled = false;
    });

    const api = {
        update(iso) { if (iso) { endsAt = iso; paint(); if (!timer) { timer = setInterval(paint, 15000); } } },
        setEnded() { endsAt = ''; wrap.hidden = true; },
        destroy() { if (timer) { clearInterval(timer); timer = null; } wrap.remove(); },
    };
    return api;
}
