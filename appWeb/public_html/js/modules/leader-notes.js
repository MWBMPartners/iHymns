/**
 * iHymns — the leader's private notes on a set list song (#2305, D-037, plan phase W8)
 *
 * ELI5: a worship leader can write a note against a song in their own set list
 * ("Key of G. Lead in on line two."). The note belongs to the leader. It is kept
 * on the song's entry in the set list, so it travels to their other devices with
 * the set list, but it is never put in a share link, never sent to people
 * following along and never shown to someone else who edits the list.
 *
 * Detail:
 *   - No screen, no network and no storage here: only the rules for cleaning a
 *     note and changing an entry, so Node tests run the real code.
 *   - The note lives in the entry's `notes` key (the server's own name for it,
 *     includes/setlist_collab.php). The server's rule is mirrored: sending the
 *     key sets it, an empty string clears it, leaving the key out leaves the
 *     stored note alone. The cleaning and the 2000-character limit match
 *     `setlistLeaderNoteClean()` / `setlistLeaderNoteMax()`; tests/test-leader-notes.js
 *     reads both and fails if they drift (rule #35).
 *   - A note is only ever drawn as text (never as markup).
 *
 * Guards: tests/test-leader-notes.js
 */

/** The longest note, in characters. Must equal the server's `setlistLeaderNoteMax()`. */
export const LEADER_NOTE_MAX = 2000;

/**
 * Clean a note the way the server does: line breaks kept as "\n", other control
 * characters removed, trimmed, cut at the limit (by whole characters).
 * @param {unknown} text
 * @returns {string} '' means "no note"
 */
export function cleanLeaderNote(text) {
    if (typeof text !== 'string') return '';
    const t = text.replace(/\r\n?/g, '\n').replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/g, '').trim();
    return Array.from(t).slice(0, LEADER_NOTE_MAX).join('');
}

/**
 * The note on one set list entry ('' when there is none).
 * @param {{notes?: unknown}|null|undefined} entry
 * @returns {string}
 */
export function entryNote(entry) {
    return entry && typeof entry.notes === 'string' ? entry.notes : '';
}

/**
 * A copy of the entry with its note set. A cleaned empty note is stored as ''
 * (not by deleting the key) so the next sync tells the server to CLEAR it; a key
 * that was never there stays absent. Every other key on the entry is kept as it
 * was, including keys this app does not know (they must survive a round trip).
 * @param {object} entry
 * @param {string} text
 * @returns {object}
 */
export function withNote(entry, text) {
    const note = cleanLeaderNote(text);
    if (note === '' && !('notes' in entry)) return { ...entry };
    return { ...entry, notes: note };
}

/**
 * Does any entry of the list carry a note? (Used to decide whether to draw a
 * Notes marker.)
 * @param {Array<{notes?: unknown}>} songs
 * @returns {boolean}
 */
export function hasAnyNote(songs) {
    return Array.isArray(songs) && songs.some((s) => entryNote(s) !== '');
}
