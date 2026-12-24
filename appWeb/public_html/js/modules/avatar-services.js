/**
 * iHymns — Avatar choices and the initials circle (#2300 W11)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the browser's twin of includes/avatar.php. It holds the list of avatar choices, the colours
 * for the initials circle, and the little functions that turn a name into two capital letters and a
 * colour. The page asks THIS file for everything; the typed copies that used to sit in user-auth.js
 * and settings.js are gone.
 *
 * It is a twin by necessity (the browser cannot read the PHP), so
 * tests/php/test-avatar-services-lockstep.php compares the two and fails if the choices, the
 * outside-service addresses, the colours, the colour hash or the initials rules ever differ.
 *
 * @see appWeb/public_html/includes/avatar.php
 */

/** Same keys, order and flags as userAvatarServices() in PHP. `url` is the outside service's address template. */
export const AVATAR_SERVICES = [
    { key: 'initials',   external: false, selectable: true,  url: null },
    { key: 'upload',     external: false, selectable: true,  url: null },
    { key: 'gravatar',   external: true,  selectable: true,  url: 'https://www.gravatar.com/avatar/{hash}?s={size}&d=identicon&r=g' },
    { key: 'libravatar', external: true,  selectable: true,  url: 'https://seccdn.libravatar.org/avatar/{hash}?s={size}&d=identicon&r=g' },
    { key: 'dicebear',   external: true,  selectable: true,  url: 'https://api.dicebear.com/7.x/identicon/svg?seed={hash}&size={size}' },
    { key: 'none',       external: false, selectable: false, url: null },
];

/** Same colours as USER_AVATAR_COLOURS in PHP: all dark enough for white text. */
export const AVATAR_COLOURS = [
    '#1d4ed8', '#047857', '#b45309', '#be123c', '#6d28d9',
    '#0e7490', '#a21caf', '#3f6212', '#9a3412', '#334155',
];

/** What a stored choice means today: nothing chosen, an unknown value and the old "none" all mean initials. */
export function effectiveService(stored) {
    const v = typeof stored === 'string' ? stored.trim().toLowerCase() : '';
    if (v === '' || v === 'none' || !AVATAR_SERVICES.some(s => s.key === v)) return 'initials';
    return v;
}

/** The 32-bit colour hash (djb2 over UTF-8 bytes). Identical to userAvatarSeedHash() in PHP. */
export function avatarSeedHash(seed) {
    let h = 5381;
    for (const b of new TextEncoder().encode(String(seed))) {
        h = (h * 33 + b) >>> 0;
    }
    return h;
}

/** The circle colour for a person, from the username. */
export function avatarColour(username) {
    return AVATAR_COLOURS[avatarSeedHash(String(username || '').trim().toLowerCase()) % AVATAR_COLOURS.length];
}

/** Up to two capital letters: first letters of the first and last words of the name, else the first two characters. */
export function avatarInitials(displayName, username) {
    for (const source of [displayName, username]) {
        const words = String(source || '').trim().split(/\s+/u).filter(Boolean);
        if (words.length === 0) continue;
        let out;
        if (words.length === 1) {
            out = Array.from(words[0]).slice(0, 2).join('');
        } else {
            out = (Array.from(words[0])[0] || '') + (Array.from(words[words.length - 1])[0] || '');
        }
        out = Array.from(out.toUpperCase()).slice(0, 2).join('');
        if (out !== '') return out;
    }
    return '?';
}

/** SHA-256 of the lower-cased email, as hex (what the outside services are sent). */
export async function emailHash(email) {
    const e = String(email || '').trim().toLowerCase();
    if (!e || !globalThis.crypto?.subtle) return '';
    const buf = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(e));
    return Array.from(new Uint8Array(buf)).map(b => b.toString(16).padStart(2, '0')).join('');
}

/**
 * Decide what to draw for a signed-in person. Mirrors userAvatarResolve() in PHP.
 * Nothing is requested from an outside service unless the person chose one.
 *
 * @param {{username?:string,display_name?:string,email?:string,avatar_service?:?string,avatar_photo_url?:?string}} user
 * @param {number} size
 * @returns {Promise<{type:'photo'|'external'|'initials',url:?string,initials:string,colour:string}>}
 */
export async function resolveAvatar(user, size = 64) {
    const username = user?.username || '';
    const initials = avatarInitials(user?.display_name || '', username);
    const colour = avatarColour(username);
    const svc = effectiveService(user?.avatar_service);
    if (svc === 'upload' && typeof user?.avatar_photo_url === 'string' && /^\/avatar\?id=[a-f0-9]{32}$/.test(user.avatar_photo_url)) {
        return { type: 'photo', url: user.avatar_photo_url, initials, colour };
    }
    const def = AVATAR_SERVICES.find(s => s.key === svc);
    if (def && def.url) {
        const hash = await emailHash(user?.email);
        if (hash) {
            const px = Math.max(16, Math.min(512, size));
            return { type: 'external', url: def.url.replace('{hash}', hash).replace('{size}', String(px)), initials, colour };
        }
    }
    return { type: 'initials', url: null, initials, colour };
}
