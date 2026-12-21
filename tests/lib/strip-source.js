/**
 * iHymns — shared "remove comments / script blocks from source text" helpers
 * for the guard tests under tests/.
 *
 * WHY THIS FILE EXISTS (plain English): many guard tests read a source file
 * and first remove its comments so a comment that merely DESCRIBES a feature
 * cannot make the check pass. They used to do that with a chain of regular
 * expressions such as .replace(/<!--[\s\S]*?-->/g, ''). GitHub's code scanner
 * (CodeQL) correctly points out that one pass of such a replace can leave a
 * new, joined-up comment opener behind (for example "<!<!---->--" becomes
 * "<!--" after the inner part is removed). These helpers instead walk the text
 * with indexOf and keep going until nothing more can be removed, so the result
 * can never still contain a complete comment or script block. They are also
 * shared, so there is one copy of the logic instead of a dozen (modularity
 * rule in .claude/CLAUDE.md).
 *
 * Detail: each helper removes every complete "open ... close" span; an open
 * marker with no matching close is left alone (same as a lazy regex match).
 * Repeating until the text stops changing handles nested/joined markers.
 *
 * Refs: CodeQL js/incomplete-multi-character-sanitization and
 * js/bad-tag-filter — https://codeql.github.com/codeql-query-help/javascript/
 */

/** Remove every complete open..close span (case-sensitive), replacing it with `repl`. */
function stripSpans(s, open, close, repl) {
    let prev;
    do {
        prev = s;
        let out = '';
        let i = 0;
        for (;;) {
            const a = s.indexOf(open, i);
            if (a === -1) { out += s.slice(i); break; }
            const b = s.indexOf(close, a + open.length);
            if (b === -1) { out += s.slice(i); break; }
            out += s.slice(i, a) + (typeof repl === 'function' ? repl(s.slice(a, b + close.length)) : repl);
            i = b + close.length;
        }
        s = out;
    } while (s !== prev);
    return s;
}

/**
 * A replacement for the helpers below that blanks a removed span but keeps
 * every newline in it, so a line number worked out on the stripped text still
 * points at the real source line. Pass it as the `repl` argument.
 */
export const blankKeepingNewlines = (m) => m.replace(/[^\n]/g, ' ');

/** Remove HTML comments  <!-- ... -->  */
export const stripHtmlComments = (s, repl = '') => stripSpans(s, '<!--', '-->', repl);

/** Remove block comments  /* ... *\/  (JS, CSS, PHP). */
export const stripBlockComments = (s, repl = '') => stripSpans(s, '/*', '*/', repl);

/** Remove PHP tags  <? ... ?>  */
export const stripPhpTags = (s, repl = '') => stripSpans(s, '<?', '?>', repl);

/**
 * Remove whole <script ...> ... </script> blocks, case-insensitively. The
 * closing tag may carry spaces or attributes (</script >, </script foo>) —
 * browsers accept those, so a filter that only knows "</script>" is too weak.
 */
export function stripScriptBlocks(s, repl = ' ') {
    let prev;
    do {
        prev = s;
        const lower = s.toLowerCase();
        let out = '';
        let i = 0;
        for (;;) {
            let a = lower.indexOf('<script', i);
            // "<script" must be followed by a non-word character (\b).
            while (a !== -1 && /\w/.test(lower.charAt(a + 7))) a = lower.indexOf('<script', a + 7);
            if (a === -1) { out += s.slice(i); break; }
            const c = lower.indexOf('</script', a + 7);
            const e = c === -1 ? -1 : lower.indexOf('>', c + 8);
            if (e === -1) { out += s.slice(i); break; }
            out += s.slice(i, a) + repl;
            i = e + 1;
        }
        s = out;
    } while (s !== prev);
    return s;
}

/** Escape a string so it matches literally inside a RegExp. */
export const escapeRegExp = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
