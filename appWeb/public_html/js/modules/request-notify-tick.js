/**
 * iHymns — the "Tell me when this changes" tick on both song-request forms (#2300, plan phase W13)
 *
 * ELI5: the tick is off unless you turn it on, and you can only turn it on once you have typed
 * an email, because the email is how we tell you. Both request forms (the /request page and the
 * pop-up on a song page) use this one small module, so they behave the same (rule #22).
 *
 * The SERVER makes the final decision (api.php stores the tick only with a usable email and
 * answers `notifyRequester` with what it stored); this only keeps the form honest.
 *
 * @see appWeb/public_html/includes/song_request_admin.php — songRequestNotifyFlag()
 */

/** A loose "looks like an email" check; the server's own check is the real one. */
export function notifyTickAllowed(email) {
    return typeof email === 'string' && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.trim());
}

/**
 * Keep the tick usable only while the email box holds an address; clear it when the address goes.
 *
 * @param {HTMLInputElement|null} emailInput
 * @param {HTMLInputElement|null} tick
 */
export function bindNotifyTick(emailInput, tick) {
    if (!emailInput || !tick) return;
    const sync = () => {
        const ok = notifyTickAllowed(emailInput.value);
        tick.disabled = !ok;
        if (!ok) tick.checked = false;
    };
    emailInput.addEventListener('input', sync);
    sync();
}
