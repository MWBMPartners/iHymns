/**
 * iHymns — form-refill.js: put what was typed back after a refused save (#2579)
 *
 * ELI5: the server said no. This finds the form you sent, types your words back
 * into it and shows the message right there.
 *
 * DETAILED: manage/includes/form-refill.php prints the refused POST as a JSON
 * block. The form is the one whose hidden fields (action, and any record id)
 * match it. A form that is filled by script for one record (Licence Types) is
 * opened first through its button, marked data-refill-open="<action>:<id>".
 * It runs on `load`, after the unsaved-changes warning has taken the page as it
 * arrived, so the values put back count as unsaved and leaving asks first.
 */

/** Hidden fields that say which record a form is for. */
const IDENTITY = ['action', 'id', 'org_id', 'licence_id', 'user_id', 'catalogue_id', 'song_id'];

const valuesOf = (fields, name) => fields.filter(([n]) => n === name).map(([, v]) => v);

function findForm(doc, fields) {
    return Array.from(doc.querySelectorAll('form')).find((form) => {
        const ids = Array.from(form.elements).filter((el) => el.type === 'hidden' && IDENTITY.includes(el.name));
        return ids.some((el) => el.name === 'action')
            && ids.every((el) => valuesOf(fields, el.name)[0] === el.value);
    }) || null;
}

/** Open every closed section between this element and the top of the page. */
function reveal(el) {
    for (let n = el.parentElement; n; n = n.parentElement) {
        if (n.tagName === 'DETAILS') n.open = true;
        if (n.classList.contains('collapse')) n.classList.add('show');
    }
}

/**
 * Put the values into the form's controls. Returns how many controls a person types or
 * picks in; with none, nothing at all is written. A section that hides a changed value
 * (the "Edit slug (advanced)" box) is opened.
 */
function fill(form, fields) {
    const used = new Map();
    const writes = [];
    let typed = 0;
    for (const el of Array.from(form.elements)) {
        const name = el.name;
        if (!name || name === 'csrf_token' || ['submit', 'button', 'file', 'password', 'reset'].includes(el.type)) continue;
        if (el.type === 'hidden' && IDENTITY.includes(name)) continue;
        const sent = valuesOf(fields, name);
        let changes;
        let write;
        if (el.type === 'checkbox' || el.type === 'radio') {
            const on = sent.includes(el.value);
            changes = el.checked !== on;
            write = () => { el.checked = on; };
        } else if (el.multiple) {
            changes = Array.from(el.options).some((o) => o.selected !== sent.includes(o.value));
            write = () => { for (const o of Array.from(el.options)) o.selected = sent.includes(o.value); };
        } else {
            const at = used.get(name) || 0;
            used.set(name, at + 1);
            if (at >= sent.length) continue;
            changes = el.value !== sent[at];
            write = () => { el.value = sent[at]; };
        }
        if (el.type !== 'hidden') typed += 1;
        writes.push(() => { write(); if (changes && el.type !== 'hidden') reveal(el); });
    }
    if (typed > 0) for (const w of writes) w();
    return typed;
}

/** Put a refused POST back. Returns the form it filled, or null. */
export function refillForm(data, doc = document) {
    const fields = Array.isArray(data?.fields) ? data.fields : [];
    let form = findForm(doc, fields);
    if (!form) {
        const wanted = `${valuesOf(fields, 'action')[0]}:${valuesOf(fields, 'id')[0]}`;
        const opener = Array.from(doc.querySelectorAll('[data-refill-open]'))
            .find((b) => b.getAttribute('data-refill-open') === wanted);
        if (opener) { opener.click(); form = findForm(doc, fields); }
    }
    if (!form || fill(form, fields) === 0) return null;

    reveal(form);
    const note = doc.createElement('div');
    note.className = 'alert alert-danger py-2 small col-12 w-100';
    note.setAttribute('data-refill-note', '');
    note.textContent = String(data.error || 'That was not saved.');
    form.prepend(note);
    if (typeof note.scrollIntoView === 'function') note.scrollIntoView({ block: 'center' });
    return form;
}

if (typeof window !== 'undefined') {
    const run = () => {
        const block = window.document.getElementById('ihymns-form-refill');
        if (!block) return;
        try { refillForm(JSON.parse(block.textContent || '{}'), window.document); } catch (_e) { /* the message is still at the top */ }
    };
    if (window.document.readyState === 'complete') run(); else window.addEventListener('load', run, { once: true });
}
