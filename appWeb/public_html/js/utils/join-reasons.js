/**
 * join-reasons.js — why a join can fail, in plain English, in ONE place (#2423)
 *
 * ELI5: when a person types a code to follow a live session or church service
 * and it does not work, the app now says WHY — "that service has ended", "that is
 * a church service code", "codes never use the letter O" — instead of one
 * catch-all line. The server sends a short reason word with every refusal; this
 * file turns each word into a sentence and also checks a typed code before it
 * is even sent.
 *
 * DETAILED — the reason words, the code alphabet and the sentences mirror
 * SERVICE_MODE_JOIN_MESSAGES / SERVICE_MODE_CODE_ALPHABET in
 * includes/service_mode.php. They are held in step by
 * tests/test-join-reasons.js (derived from both files, rule #35), not by a
 * "keep these in sync" comment. The screen branches on the HTTP status plus the
 * reason word, never on the server's sentence; the server's sentence is only the
 * fallback for a reason word this file does not know yet.
 */

export const JOIN_CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTVWXYZ23456789';
export const JOIN_CODE_LENGTH = 6;

export const JOIN_MESSAGES = {
    empty:           'Type the code shown on the screen.',
    wrong_length:    'A code has 6 letters and numbers. Check what you typed.',
    bad_characters:  'Codes never use the letters I, L, O or U, or the numbers 0 and 1. Check what you typed.',
    code_not_active: 'That code has expired. Check the screen for the new code.',
    not_found:       'No live session has that code. Check the code, and that the leader’s screen still shows “Live”. A session that has been quiet for a while closes by itself.',
    wrong_channel:   'That code belongs to a different iHymns environment (for example the live site vs a preview). Make sure both devices are using the same web address, then try again.',
    service_ended:   'That service has ended.',
    service_code:    'That code is for a church service, not a Go Live session.',
    rate_limited:    'Too many join attempts from this network. Please wait a moment and try again.',
};

/** Shown only when BOTH kinds of join were tried and neither knew the code. */
export const JOIN_MESSAGE_NEITHER =
    'No live session or church service has that code. A church service code changes every minute or so, so check the screen for the newest one. For a Go Live session, check the leader’s screen still shows “Live”.';

/**
 * Tidy a typed code and say whether it can possibly be right.
 * @returns {{code: string, reason: (string|null)}}
 */
export function classifyJoinCode(raw) {
    const code = String(raw == null ? '' : raw).toUpperCase().replace(/[^A-Z0-9]/g, '');
    if (code === '') { return { code, reason: 'empty' }; }
    if (/[ILOU01]/.test(code)) { return { code, reason: 'bad_characters' }; }
    if (code.length !== JOIN_CODE_LENGTH) { return { code, reason: 'wrong_length' }; }
    return { code, reason: null };
}

/** The sentence for a reason word; falls back to the server's own sentence, then a generic line. */
export function joinMessage(reason, serverText) {
    if (reason && Object.prototype.hasOwnProperty.call(JOIN_MESSAGES, reason)) { return JOIN_MESSAGES[reason]; }
    return serverText || JOIN_MESSAGES.code_not_active;
}

/** Reasons that mean "the code is fine but the join is refused for another reason": never try the other kind of join. */
export const JOIN_STOP_REASONS = ['wrong_channel', 'rate_limited', 'service_ended', 'empty', 'wrong_length', 'bad_characters'];
