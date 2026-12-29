/* ==========================================================================
 *  export-left-out.js — tells the person which songs did NOT go into a file
 *  or a printout, and why (#2439 step 4, plan section 5).
 *
 *  ELI5: the server sends back a list of songs it left out. This turns that
 *  list into plain words, shows it in a pop-up BEFORE the file is saved, and
 *  keeps it there until the person closes it.
 *
 *  The server says WHY with a fixed word (not_licensed, special_rule,
 *  not_available, check_failed). We act on the word, never on a sentence
 *  (rule #35). Everything that exports or prints songs uses this ONE module.
 *
 *  Copyright (c) 2026 iHymns. All rights reserved.
 *  Dialog: ../utils/confirm-dialog.js (announced to screen readers as an
 *  alert dialog: https://www.w3.org/WAI/ARIA/apg/patterns/alertdialog/).
 * ========================================================================== */

import { chooseDialog } from '../utils/confirm-dialog.js';

/** How many left-out song names the pop-up lists before "and N more". */
const MAX_NAMES = 30;

/** The songs the server left out. An older saved reply has no list: nothing. */
export function leftOutSongs(leftOut) {
    return (leftOut && Array.isArray(leftOut.songs)) ? leftOut.songs : [];
}

/** How many songs were left out (0 when the reply has no list at all). */
export function leftOutCount(leftOut) {
    const n = Number(leftOut && leftOut.count);
    return (Number.isFinite(n) && n > 0) ? n : leftOutSongs(leftOut).length;
}

/**
 * The left-out songs that must not be named anywhere (screen, paper or text): hidden ones, and ones the
 * server could not check (we cannot tell they may be named, so we take the safest reading).
 *
 * @param {{songs?:Array<{id:string,reason:string}>}|undefined} leftOut
 * @returns {Set<string>} song ids
 */
export function unnameableSongIds(leftOut) {
    return new Set(leftOutSongs(leftOut)
        .filter((s) => s && (s.reason === 'not_available' || s.reason === 'check_failed'))
        .map((s) => s.id));
}

/**
 * The words for what was left out.
 *
 * @param {{count?:number,songs?:Array<{id:string,reason:string}>}|undefined} leftOut
 * @param {object} opts
 * @param {number} opts.total  songs asked for (kept + left out)
 * @param {Object<string,string>} [opts.titles] id → title; give it to NAME the songs (set lists)
 * @returns {string} '' when nothing was left out
 */
export function describeLeftOut(leftOut, opts = {}) {
    const count = leftOutCount(leftOut);
    if (!count) { return ''; }
    const total = Math.max(Number(opts.total) || 0, count);
    const songs = leftOutSongs(leftOut);
    const groups = { not_licensed: 0, check_failed: 0, unavailable: 0 };
    for (const s of songs) {
        const reason = s && s.reason;
        if (reason === 'not_licensed' || reason === 'check_failed') { groups[reason] += 1; }
        else { groups.unavailable += 1; }          // special_rule, not_available, any new word
    }
    groups.unavailable += Math.max(0, count - songs.length);

    const lines = [];
    const subject = (n) => (total === 1 ? 'This song' : n.toLocaleString() + ' of ' + total.toLocaleString() + ' songs');
    const was = (n) => (total === 1 || n === 1 ? 'was' : 'were');
    const it = (n) => (n === 1 ? 'it' : 'them');
    if (groups.not_licensed) {
        const n = groups.not_licensed;
        lines.push(subject(n) + ' ' + was(n) + ' left out because your account or licence does not cover ' + it(n) + '.');
    }
    if (groups.check_failed) {
        const n = groups.check_failed;
        lines.push(subject(n) + ' could not be checked, so ' + (n === 1 ? 'it was' : 'they were') + ' left out. Please try again.');
    }
    if (groups.unavailable) {
        const n = groups.unavailable;
        lines.push(subject(n) + ' ' + was(n) + ' left out because ' + (n === 1 ? 'it is' : 'they are') + ' not available.');
    }

    if (opts.titles) {
        const unnameable = unnameableSongIds(leftOut);
        const names = songs.slice(0, MAX_NAMES).map((s) => (
            /* A hidden, missing or unchecked song is never named: the answer must not say it exists. */
            unnameable.has(s.id) ? 'Song not available' : (opts.titles[s.id] || s.id || 'Song not available')
        ));
        if (songs.length > MAX_NAMES) { names.push('and ' + (songs.length - MAX_NAMES).toLocaleString() + ' more'); }
        if (names.length) { lines.push(names.map((n) => '• ' + n).join('\n')); }
    }
    return lines.join('\n');
}

/**
 * Show what was left out and wait until the person closes it.
 *
 * @param {object|undefined} leftOut  the reply's `leftOut`
 * @param {object} opts
 * @param {number} opts.total         songs asked for
 * @param {number} opts.kept          songs that CAN go into the file
 * @param {'export'|'print'} [opts.verb]
 * @param {Object<string,string>} [opts.titles]
 * @returns {Promise<boolean>} true = carry on and make the file; false = stop
 *   (nothing left to put in it, or the person chose to sign in first)
 */
export async function showLeftOut(leftOut, opts = {}) {
    const total = Number(opts.total) || 0;
    if (!leftOutCount(leftOut)) { return true; }
    const nothing = !(Number(opts.kept) > 0);
    const print = opts.verb === 'print';

    let body = describeLeftOut(leftOut, opts);
    if (nothing) { body = (print ? 'Nothing was printed.' : 'No file was made.') + '\n' + body; }

    const auth = (typeof window !== 'undefined' && window.iHymnsApp) ? window.iHymnsApp.userAuth : null;
    const offerSignIn = !!(auth && typeof auth.isLoggedIn === 'function' && !auth.isLoggedIn()
        && leftOutSongs(leftOut).some((s) => s && s.reason === 'not_licensed'));
    const choices = [];
    if (offerSignIn) { choices.push({ id: 'signin', label: 'Sign in' }); }
    /* 'stay' is the shared dialog's safe choice: Escape and the backdrop mean it too. */
    choices.push({ id: 'stay', label: nothing ? 'Close' : 'Continue', primary: true });

    const picked = await chooseDialog({
        title: nothing
            ? (total === 1 ? 'This song was left out' : 'Every song was left out')
            : 'Some songs were left out',
        body: body,
        choices: choices,
    });
    if (picked === 'signin') {
        auth.showAuthModal('login');
        return false;
    }
    return !nothing;
}
