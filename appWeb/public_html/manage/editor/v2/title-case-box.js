/**
 * iHymns — v2 editor: title-case-box.js (#2544, D-227)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the server saves song titles in Title Case. This little helper sits under
 * the Title box and says so: "Saved as "X"", with a button to keep what you typed,
 * and a tick "Keep my capitals exactly as typed". When the song's language changes
 * the server adjusts the title (D-232) and this says so. It never saves by itself:
 * every change joins the tab's waiting list and goes out on Save (decision D-024).
 *
 * The rule itself lives only on the server (includes/song_title_case.php).
 *
 * @see docs/plans/title-case-song-titles.md section 3
 */

/**
 * @param {object}   o
 * @param {HTMLInputElement} o.input   the Title box
 * @param {boolean}  o.ready           the site has the "keep my capitals" column (the tick is hidden without it)
 * @param {boolean}  o.asTyped         the tick as it is stored now
 * @param {Function} o.onTick          (0|1) => void, queues the tick
 * @param {Function} o.onTitle         (string) => void, queues a title
 * @param {Function} [o.onAdjusted]    (was, now) => void, the server changed the stored title
 * @returns {{asTyped: function(): (boolean|undefined), saved: Function, languageSaved: Function}}
 */
export function mountTitleCaseBox(o) {
    const input = o.input;
    const note = document.createElement('div');
    note.id = 'meta-title-case-note';
    note.className = 'form-text small';
    note.setAttribute('role', 'status');
    let box = null;
    let wrap = null;
    if (o.ready) {
        wrap = document.createElement('div');
        wrap.className = 'form-check mt-1';
        box = document.createElement('input');
        box.type = 'checkbox';
        box.className = 'form-check-input';
        box.id = 'meta-titleAsTyped';
        box.checked = !!o.asTyped;
        const label = document.createElement('label');
        label.className = 'form-check-label small';
        label.htmlFor = box.id;
        label.textContent = 'Keep my capitals exactly as typed';
        wrap.append(box, label);
        box.addEventListener('change', () => { o.onTick(box.checked ? 1 : 0); });
        input.after(wrap, note);
    } else {
        input.after(note);
    }

    function show(text, buttonLabel, onClick) {
        note.textContent = text;
        if (!buttonLabel) { return; }
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-link btn-sm p-0 ms-2 align-baseline';
        b.textContent = buttonLabel;
        b.addEventListener('click', onClick);
        note.appendChild(b);
    }
    function put(title) {
        input.value = title;
        o.onTitle(title);
    }
    input.addEventListener('input', () => { note.textContent = ''; });

    return {
        /** What to send with a title save: the tick, or undefined when the site has no column. */
        asTyped: () => (box ? box.checked : undefined),
        /** The server answered a title save: show what it saved when that differs from what was sent. */
        saved(sent, res) {
            if (!res || typeof res.value !== 'string' || res.value === sent) { note.textContent = ''; return; }
            /* Somebody may have typed on while this was on its way: leave their words alone. */
            if (input.value !== sent) { return; }
            input.value = res.value;
            show('Saved as "' + res.value + '".', box ? 'Keep what I typed' : '', () => {
                box.checked = true;
                o.onTick(1);
                put(res.typed || sent);
                note.textContent = 'Press Save to keep what you typed.';
            });
        },
        /** A language save answered (D-232): say what happened to the title. */
        languageSaved(res) {
            if (!res || (box && box.checked)) { return; }
            if (typeof res.previousTitle === 'string' && typeof res.title === 'string') {
                if (o.onAdjusted) { o.onAdjusted(res.previousTitle, res.title); }
                /* Somebody typed another title since: leave their words alone. */
                if (input.value !== res.previousTitle) { return; }
                input.value = res.title;
                show('Title changed to "' + res.title + '" to match the language.', box ? 'Keep the earlier capitals' : '', () => {
                    box.checked = true;
                    o.onTick(1);
                    put(res.previousTitle);
                    note.textContent = 'Press Save to keep the earlier capitals.';
                });
            } else if (res.titleCheck) {
                const typed = typeof res.titleTyped === 'string' ? res.titleTyped : '';
                show('Titles in this language are kept as typed. Please check the capitals.', typed ? 'Use what was typed' : '', () => {
                    put(typed);
                    note.textContent = 'Press Save to use this title.';
                });
            }
        },
    };
}

/**
 * ELI5: which "keep my capitals" tick, if any, goes with a save.
 *
 * A title save carries the box as it stands, so the server applies it to those words. A language
 * save carries it only when the person changed the tick here: an editor left open would otherwise
 * clear a tick a colleague set since (#2553). Left out, the server uses the stored tick.
 */
export function tickToSend(field, titleBox, song) {
    if (!titleBox) { return undefined; }
    if (field === 'title') { return titleBox.asTyped(); }
    if (field === 'language' && song && song.titleTickChanged) { return titleBox.asTyped(); }
    return undefined;
}
