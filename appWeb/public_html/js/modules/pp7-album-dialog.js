/**
 * iHymns — pp7-album-dialog.js: the dialog for what ProPresenter's Album box says (#2486, D-197)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a pop-up with the tag builder in it and the buttons the screen asks for,
 * such as "Use just this time" or "Save as my usual". Closing it after making a
 * change asks first.
 *
 * Detail: opened from the export menus, Settings and the church's page; each
 * passes its own buttons. The tags, styles and text come from
 * manage/editor/pp7-album-text.js, which the caller has already loaded.
 * A dialog opened from inside another pop-up puts that one away and brings it
 * back afterwards, because Bootstrap cannot stack them.
 */

import { createTagBuilder } from './tag-builder.js';
import { confirmDialog } from '../utils/confirm-dialog.js';
import { registerSource, unregisterSource } from './unsaved-changes.js';

/** Shown where there is no one song to preview. */
export const EXAMPLE_SONG = Object.freeze({
    songbookName: 'Mission Praise', songbook: 'MP', number: 1008, title: 'Amazing grace', id: 'MP-1008',
    songbookPublisher: 'Example Publisher', songbookYear: '1990', firstPublishedYear: 1779, copyrightYears: '1990',
    copyrightHolder: 'Example Holder', ccli: '1234567', tuneName: 'New Britain', tuneMeter: 'CM', songKey: 'G',
});

const NUMBER_LOOKS = [
    { label: '#1008', before: '#' },
    { label: 'No. 1008', before: 'No. ' },
    { label: 'no. 1008', before: 'no. ' },
    { label: '1008' },
];

/** How long to wait for the song's full details before previewing what is on the page. */
const SONG_WAIT_MS = 3000;

async function songFor(song, fullSong) {
    if (typeof fullSong !== 'function') { return song; }
    let timer;
    const late = new Promise((resolve) => { timer = setTimeout(resolve, SONG_WAIT_MS, null); });
    const full = await Promise.race([Promise.resolve().then(fullSong).catch(() => null), late]);
    clearTimeout(timer);
    return full || song;
}

/**
 * @param {object} opts
 * @param {Element} [opts.trigger]  gets focus back when the dialog closes
 * @param {object|null} [opts.song]  the song on this screen; null = the example
 * @param {() => Promise<object>} [opts.fullSong]  the same song with every detail
 * @param {object[]} [opts.parts]  the starting row (default: the standard style)
 * @param {Array<{id:string,label:string,primary?:boolean,needsParts?:boolean,run:(parts:object[])=>(void|Promise<void>)}>} opts.actions
 *   needsParts false = the button does not use the row, so it is never disabled
 * @returns {Promise<boolean>} false when the dialog could not be shown
 */
export async function openAlbumDialog(opts) {
    const album = window.iHymnsPP7Album;
    const Modal = window.bootstrap?.Modal;
    if (!album || !Modal) { return false; }
    const doc = document;
    const chosen = await songFor(opts.song || null, opts.fullSong);
    const song = chosen || EXAMPLE_SONG;
    const start = opts.parts || album.STYLES[0].parts;
    const usable = (parts) => album.normalise({ mode: 'own', parts }) !== null;

    const make = (tag, className, text) => {
        const el = doc.createElement(tag);
        if (className) { el.className = className; }
        if (text !== undefined) { el.textContent = text; }
        return el;
    };
    const root = make('div', 'modal fade pp7-album-dialog');
    root.tabIndex = -1;
    /* Bootstrap's own pop-up: it adds the dialog role, holds focus inside and closes on Escape. */
    root.setAttribute('aria-labelledby', 'pp7-album-dialog-title');
    const dialog = make('div', 'modal-dialog modal-dialog-centered modal-dialog-scrollable');
    const content = make('div', 'modal-content');
    const header = make('div', 'modal-header');
    const title = make('h2', 'modal-title fs-5', 'ProPresenter: the Album box');
    title.id = 'pp7-album-dialog-title';
    const close = make('button', 'btn-close');
    close.type = 'button';
    close.setAttribute('aria-label', 'Close');
    header.append(title, close);
    const body = make('div', 'modal-body');
    const footer = make('div', 'modal-footer flex-wrap');
    content.append(header, body, footer);
    dialog.append(content);
    root.append(dialog);

    let buttons = [];
    const enable = (parts) => buttons.forEach(([b, a]) => { b.disabled = a.needsParts !== false && !usable(parts); });
    const builder = createTagBuilder({
        tags: album.TAGS.map((t) => (t.key === 'song.number' ? { ...t, presets: NUMBER_LOOKS } : t)),
        styles: album.STYLES,
        limits: album.LIMITS,
        parts: start,
        preview: (parts) => [
            { label: chosen ? 'This song' : 'Example song', text: album.render(parts, song) },
            { label: 'A song with no number', text: album.render(parts, { ...song, number: null }) },
        ],
        check: usable,
        onChange: enable,
    });
    body.append(builder.element);

    const before = JSON.stringify(builder.getParts());
    let settled = false;   /* a button was used, or the changes were given up */
    const dirty = () => !settled && JSON.stringify(builder.getParts()) !== before;

    const host = opts.trigger?.closest?.('.modal') || null;
    const hostModal = host ? Modal.getInstance(host) : null;
    const modal = new Modal(root);

    const cancel = make('button', 'btn btn-secondary', 'Cancel');
    cancel.type = 'button';
    cancel.addEventListener('click', () => modal.hide());
    close.addEventListener('click', () => modal.hide());
    footer.append(cancel);
    buttons = opts.actions.map((action) => {
        const b = make('button', 'btn ' + (action.primary ? 'btn-primary' : 'btn-outline-primary'), action.label);
        b.type = 'button';
        b.addEventListener('click', async () => {
            settled = true;
            await action.run(builder.getParts());
            modal.hide();
        });
        footer.append(b);
        return [b, action];
    });
    enable(builder.getParts());

    const source = {
        id: 'pp7-album-dialog',
        label: 'ProPresenter Album box',
        isDirty: dirty,
        save: async () => {
            const main = opts.actions.find((a) => a.primary);
            if (!main || !usable(builder.getParts())) { return false; }
            await main.run(builder.getParts());
            settled = true;
            return true;
        },
        discard: () => { settled = true; },
    };
    registerSource(source);

    let asking = false;
    root.addEventListener('hide.bs.modal', (e) => {
        if (!dirty()) { return; }
        e.preventDefault();
        if (asking) { return; }
        asking = true;
        /* The shared question is a pop-up too, so this one steps aside for it. */
        setTimeout(async () => {
            root.classList.add('d-none');
            const give = await confirmDialog({
                title: 'Unsaved changes', body: 'Close without keeping what you changed?',
                confirmLabel: 'Discard changes', cancelLabel: 'Keep editing',
            });
            root.classList.remove('d-none');
            asking = false;
            if (give) { settled = true; modal.hide(); }
        }, 0);
    });
    root.addEventListener('hidden.bs.modal', () => {
        unregisterSource(source.id);
        builder.destroy();
        modal.dispose?.();
        root.remove();
        const back = opts.trigger;
        const giveFocus = () => { if (back && doc.contains(back)) { back.focus(); } };
        if (hostModal) {
            /* The host pop-up takes focus as it opens, so hand it on afterwards. */
            host.addEventListener('shown.bs.modal', giveFocus, { once: true });
            hostModal.show();
        } else {
            giveFocus();
        }
    });

    hostModal?.hide();
    doc.body.append(root);
    modal.show();
    return true;
}
