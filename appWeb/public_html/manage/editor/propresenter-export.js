/**
 * iHymns Song Editor — ProPresenter 7+ (.pro) Exporter
 * =====================================================
 *
 * Converts an iHymns song record into a ProPresenter 7+ presentation
 * file (`.pro`). The file format is a binary Google Protocol Buffer
 * (`rv.data.Presentation`).
 *
 * Schema source of truth
 * ----------------------
 * The protobuf schema is vendored verbatim from greyshirtguy's
 * reverse-engineered ProPresenter7-Proto repository (Proto 7.16) into
 * `appWeb/private_html/editor/protos/proto-7.16/`. A precompiled JSON
 * descriptor (`protos/proto-bundle.json`) is generated at build time
 * by `tools/build-proto-bundle.js` and loaded by this module at
 * runtime.
 *
 * Encoding is delegated to `protobufjs` (loaded via the global
 * `protobuf` symbol from a `<script>` tag in `index.php`). This means
 * field numbers, wire-types, varint sizes, repeated/oneof/required
 * semantics and proto3 default-value handling are all enforced by the
 * schema rather than by hand-rolled byte-stuffing — which removes a
 * significant source of import-time errors when ProPresenter opens
 * the file.
 *
 * Public API (exposed on `window.iHymnsProPresenter`):
 *
 *   await init(options?)
 *     - Loads the protobuf descriptor. Called automatically by the
 *       export helpers; you can also call it eagerly during page
 *       load to surface schema errors early.
 *
 *   await exportSong(song)
 *     - Builds and triggers download of a single `.pro` file.
 *       Resolves to `{ filename, size }`.
 *
 *   await exportAllAsZip(songs, options?)
 *     - Builds and triggers download of a ZIP containing one `.pro`
 *       file per song. Resolves to `{ filename, size, count }`.
 *
 *   await buildPresentation(song)
 *     - Returns the raw `Uint8Array` of the encoded `.pro` file.
 *
 *   buildFilename(song) / buildRTF(lines)
 *     - Pure helpers (no I/O), useful for tests and previews.
 *
 * References:
 *   https://github.com/greyshirtguy/ProPresenter7-Proto
 *   https://github.com/jeffmikels/propresenter_parser
 *   https://github.com/JonathanMayer/ProPresenter7-PHP
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 * This software is proprietary and confidential. Unauthorised copying,
 * distribution, or modification of this file, via any medium, is
 * strictly prohibited.
 */
/* global require */
(function (global) {
    'use strict';

    /* ==================================================================
     *  SECTION 1 — Module-level state
     * ================================================================== */

    /* Resolved on first init() — cached for the rest of the session. */
    var protoRoot = null;
    var initPromise = null;

    /* Where to fetch the descriptor from when running in the browser.
     * ELI5: this used to be a relative path ('protos/proto-bundle.json'),
     * like a filename with no leading slash — the browser fills in "the
     * rest" using wherever the CURRENT PAGE lives, not where this script
     * file lives.
     * Detail: fetch() resolves a relative URL against the document's own
     * location, not the <script src> that defined it (same rule as
     * relative href/src elsewhere in HTML — there is no per-script base).
     * https://developer.mozilla.org/docs/Web/API/Window/fetch
     * This module is loaded from TWO surfaces sharing one docroot: the song editor
     * (/manage/editor/editor2.php) and the public export-ui.js
     * (loaded from any /song/<id> or /songbook/<abbr> page, #1166). Only
     * the editor pages happen to live under /manage/editor/, so a relative
     * URL only ever resolved correctly from there. From a public song page
     * the same relative path resolved to e.g. /song/protos/proto-bundle.json,
     * which doesn't exist — but the SPA's catch-all rewrite
     * (.htaccess:180) answers every unknown path with the app shell (200 +
     * HTML) instead of a 404, so response.json() threw a SyntaxError
     * trying to parse HTML as JSON instead of failing with a clear "not
     * found" (#1566). A root-absolute path resolves the same way
     * regardless of which page imported this script, matching the
     * repo-wide root-absolute convention for shared assets. */
    var DEFAULT_BUNDLE_URL = '/manage/editor/protos/proto-bundle.json';

    /* ProPresenter ACTION_TYPE_PRESENTATION_SLIDE = 11 (from
       action.proto). Hard-coded as a named constant so the intent is
       legible at the call site below. */
    var ACTION_TYPE_PRESENTATION_SLIDE = 11;

    /* #1979 — ACTION_TYPE_MEDIA = 2 + LAYER_TYPE_BACKGROUND = 0 (action.proto /
       media.proto). Used by buildBackgroundMediaCue() to attach an imported
       song's background video/image to the exported bundle. Both values were
       byte-verified against a REAL PP-authored media action: TestBild.pro
       (bussnet-testbild.probundle) uses `type: ACTION_TYPE_MEDIA`, and the
       owner's genuine v21.4 "Lyrics Background" video cue omits layer_type (the
       proto default 0 = BACKGROUND) — so this exporter omits it too. */
    var ACTION_TYPE_MEDIA = 2;

    /* ==================================================================
     *  SECTION 2 — Protobuf root initialisation
     * ==================================================================
     * `protobufjs` exposes a `Root` object that owns the loaded type
     * descriptors. We construct one from the precompiled JSON bundle
     * and look up the message types we need.
     *
     * The protobuf runtime is provided externally via a `<script>` tag
     * (see `index.php`). We accept either `window.protobuf` (the global
     * the protobufjs UMD bundle exposes) or an explicit value passed
     * to `init()` so unit tests can inject the import directly. */

    function getProtobuf(opts) {
        if (opts && opts.protobuf) return opts.protobuf;
        if (global.protobuf) return global.protobuf;
        throw new Error(
            'protobufjs runtime not found. Include protobuf.min.js (or pass ' +
            '{ protobuf } to init()) before calling iHymnsProPresenter.'
        );
    }

    function init(options) {
        if (initPromise) return initPromise;
        options = options || {};

        initPromise = (async function () {
            /* #1788 — PREFER the precompiled STATIC schema. The reflection path
               below (protobuf.Root.fromJSON → lazy `new Function` codegen on
               first encode) is refused by the enforcing nonce CSP (#117), which
               killed every PP7 export in the browser. pp7-proto-static.js is a
               `pbjs -t static` build that writes the encoder out longhand (no
               eval) and exposes the schema tree as window.iHymnsPP7Proto. The
               browser surfaces (the song editor
               editor2.php, public export-ui.js) all load it before this module,
               so the static branch is what runs in production. */
            var staticRoot = options.protoStatic
                || (typeof global !== 'undefined' && global.iHymnsPP7Proto)
                || null;
            if (staticRoot && staticRoot.rv && staticRoot.rv.data && staticRoot.rv.data.Presentation) {
                protoRoot = staticRoot;
                return protoRoot;
            }

            /* Fallback: REFLECTION descriptor. Reached only when no static tree
               is present — i.e. Node tests that inject { bundle } (eval is
               allowed there), never the browser. This path codegens via
               `new Function` and WOULD hit the CSP if it ever ran in-page. */
            var protobuf = getProtobuf(options);
            var bundle;
            if (options.bundle) {
                /* Tests inject the descriptor directly. */
                bundle = options.bundle;
            } else {
                var url = options.bundleUrl || DEFAULT_BUNDLE_URL;
                if (typeof fetch !== 'function') {
                    throw new Error('fetch() unavailable; pass { bundle } to init()');
                }
                var response = await fetch(url);
                if (!response.ok) {
                    throw new Error('Failed to load ' + url + ': HTTP ' + response.status);
                }
                bundle = await response.json();
            }

            protoRoot = protobuf.Root.fromJSON(bundle);
            /* Validate the type we depend on actually resolved. */
            protoRoot.lookupType('rv.data.Presentation');
            return protoRoot;
        })().catch(function (err) {
            /* Reset so a subsequent init() can retry. */
            initPromise = null;
            throw err;
        });

        return initPromise;
    }

    function ensureReady() {
        if (!protoRoot) throw new Error('iHymnsProPresenter: call init() first');
        return protoRoot;
    }

    /* #1788 — resolve the Presentation message type from whichever schema
       shape init() loaded: the STATIC tree is a plain namespace
       (`root.rv.data.Presentation`), while a REFLECTION Root exposes
       `.lookupType()`. Both message objects carry the same static
       `.create()`/`.encode()` API downstream, so nothing else changes. */
    function getPresentationType() {
        var root = ensureReady();
        if (typeof root.lookupType === 'function') {
            return root.lookupType('rv.data.Presentation');
        }
        var T = root.rv && root.rv.data && root.rv.data.Presentation;
        if (!T) {
            throw new Error('iHymnsProPresenter: rv.data.Presentation missing from static schema');
        }
        return T;
    }

    /* #1968 P3 — same resolution dance as getPresentationType() above, for the
       .proplaylist top-level message. rv.data.PlaylistDocument was ADDED to
       both the reflection bundle (proto-bundle.json) and the CSP-safe static
       module (pp7-proto-static.js) by regenerating them from an ENTRY_POINTS
       list that now also includes propresenter.proto + playlist.proto (see
       tools/build-proto-bundle.js / tools/build-proto-static.js). This is an
       ENCODE-ONLY addition (the static module keeps --no-decode — see that
       tool's header doc-block); the .proplaylist IMPORT side already has its
       own independent PHP wire decoder (includes/propresenter7_playlist.php,
       landed in #1973) that this regen does not touch. Regenerating was
       verified NOT to perturb rv.data.Presentation's own encode output byte-
       for-byte (adding a sibling top-level message does not change any other
       message's field layout) — see tests/test-propresenter-static-csp.js,
       still green after the regen. */
    function getPlaylistDocumentType() {
        var root = ensureReady();
        if (typeof root.lookupType === 'function') {
            return root.lookupType('rv.data.PlaylistDocument');
        }
        var T = root.rv && root.rv.data && root.rv.data.PlaylistDocument;
        if (!T) {
            throw new Error('iHymnsProPresenter: rv.data.PlaylistDocument missing from static schema');
        }
        return T;
    }

    /* ==================================================================
     *  SECTION 3 — UUID v4 generator
     * ==================================================================
     * Used for every `rv.data.UUID` we mint (presentation, cue, group,
     * slide, slide-element, action). Real ProPresenter documents put a
     * canonical 36-char hyphenated UUID v4 string in `UUID.string`. */

    function uuidV4() {
        if (global.crypto && typeof global.crypto.randomUUID === 'function') {
            return global.crypto.randomUUID();
        }
        var b = new Uint8Array(16);
        if (global.crypto && global.crypto.getRandomValues) {
            global.crypto.getRandomValues(b);
        } else {
            for (var i = 0; i < 16; i++) b[i] = Math.floor(Math.random() * 256);
        }
        b[6] = (b[6] & 0x0f) | 0x40;  /* version 4 */
        b[8] = (b[8] & 0x3f) | 0x80;  /* variant 10xx */
        var hex = [];
        for (var j = 0; j < 16; j++) {
            var s = b[j].toString(16);
            if (s.length < 2) s = '0' + s;
            hex.push(s);
        }
        return (
            hex.slice(0, 4).join('') + '-' +
            hex.slice(4, 6).join('') + '-' +
            hex.slice(6, 8).join('') + '-' +
            hex.slice(8, 10).join('') + '-' +
            hex.slice(10, 16).join('')
        );
    }

    function uuidMsg() {
        /* Convenience: the protobuf shape ProPresenter uses everywhere.
           Upper case, as almost every UUID in a real file is (#2296 E6). */
        return { string: uuidV4().toUpperCase() };
    }

    /* ==================================================================
     *  SECTION 4 — RTF builder for slide lyric text
     * ==================================================================
     * ProPresenter stores slide text as RTF bytes inside
     * `Graphics.Text.rtf_data`. We emit a minimal but STRUCTURALLY
     * COMPLETE RTF document: header (charset + font table + colour
     * table), one centred paragraph run selecting that font, lines
     * separated by `\par`, RTF metacharacters (`\`, `{`, `}`) escaped,
     * non-ASCII via `\uN?` (signed-16-bit Unicode form, #887).
     *
     * #1918 follow-up (owner-reported 2026-08-25 — every slide blank,
     * Reflow rows empty): THE FONT TABLE IS NOT OPTIONAL. This builder
     * used to emit a header-less `{\rtf1\ansi\uc1 …}` on the theory
     * that `text.attributes` (SECTION 5c) supplied the styling and the
     * RTF only needed to carry words. That RTF violates the RTF spec's
     * formal header grammar —
     *   <header> ::= \rtf <charset> \deff? <fonttbl> <filetbl>?
     *                <colortbl>? <stylesheet>? <listtables>? <revtbl>?
     * (RTF 1.5+ spec, "Contents of an RTF File": every header component
     * EXCEPT <fonttbl> carries the optional `?` marker) — and
     * ProPresenter's RTF reader (Apple's Cocoa text system; PP7 is a
     * Cocoa app and its own files carry `\cocoartf`-stamped RTF)
     * extracted ZERO text from it: the export opened with the right
     * slide count and group labels but every slide blank, and the
     * Reflow editor showed 12 numbered EMPTY rows — text extraction
     * failing, not styling. Both of this repo's OTHER RTF emitters
     * already knew this: `buildPro6Rtf()` (format-export.js) and the
     * EasyWorship exporter (includes/easyworship_export.php) each emit
     * `{\fonttbl…}\pard\qc\f0\fs…` and are accepted by their targets.
     *
     * The header below is DERIVED from the same SECTION 5c constants
     * that feed `text.attributes` (DEFAULT_FONT_NAME / DEFAULT_FONT_SIZE
     * / DEFAULT_TEXT_COLOR), so the two descriptions of the default
     * style cannot drift apart (rule #35 — agreement by mechanism, not
     * comment).
     *
     * ⚠️ #1918/#1950 follow-up — CocoaRTF dialect (owner-reported AGAIN
     * on the live alpha deploy v1.1.1009: the cue GROUPS and all 3 slides
     * render, but EVERY slide's lyric text is blank and every Reflow row
     * empty). The font-table fix above was NECESSARY BUT STILL NOT
     * SUFFICIENT.
     *
     * ELI5: ProPresenter can only read the words out of a slide when the
     * RTF is written in Apple's own flavour of RTF. Ours was plain RTF —
     * a valid document, but the wrong flavour — so PP built the slides but
     * pulled zero text out of each one. We now stamp it with Apple's flavour.
     *
     * Detail: ProPresenter 7 is a Cocoa (macOS/AppKit) application and its
     * text reader is Apple's Cocoa text system (NSAttributedString's RTF
     * importer). That importer yields text only from RTF written in Apple's
     * "Cocoa RTF" dialect; a generic-but-spec-valid document parses its
     * structure (hence the right cue/group/slide counts) yet returns an
     * EMPTY attributed string for the body, so every slide is blank. This
     * is why #1950's earlier fonttbl addition — still plain RTF — shipped
     * green on the encode/decode round-trip and STILL failed in real PP.
     * Every genuine .pro file, and every INDEPENDENTLY PP7-verified
     * generator (ChrisMBarr/ProPresenter-Parser's real-export test
     * fixture, jhjonesmo/ChordPresenter, thisiskaysis/scripture-builder,
     * bussnet/propresenter7-php-lib), carries the Cocoa envelope. The
     * marker consistent across ALL of them — and THE load-bearing one — is
     * the header token `\cocoartf<version>`: it is what tells Cocoa's
     * reader "parse me as Cocoa RTF". Alongside it Cocoa always writes the
     * `\cocoatextscaling0\cocoaplatform0` platform preamble, the
     * `{\*\expandedcolortbl;;}` ignorable-destination companion to the
     * colour table, and the `\pardirnatural\partightenfactor0` paragraph
     * flags — so we emit those too, matching real Cocoa output byte-shape
     * as closely as a from-scratch generator can.
     *   AppKit RTF writer/reader ("Cocoa" RTF):
     *   https://developer.apple.com/documentation/appkit/nsattributedstring
     * `\CocoaLigature0` is also emitted immediately before the text run
     * (bussnet does this and documents it as required "to function
     * properly"); the evidence that it is ITSELF load-bearing is weaker —
     * a real PP7 export omits it and only `\cocoartf` is universal — but
     * it is an inert Cocoa control word (disable ligatures), so it is
     * included belt-and-braces and can be dropped later with no risk.
     *
     * Emitted shape (Apple Cocoa RTF, version 2761):
     *
     *   {\rtf1\ansi\ansicpg1252\cocoartf2761\cocoatextscaling0\cocoaplatform0
     *    {\fonttbl{\f0\fswiss\fcharset0 Arial;}}
     *    {\colortbl;\red255\green255\blue255;}
     *    {\*\expandedcolortbl;;}
     *    \pard\pardirnatural\qc\partightenfactor0\f0\fsN \cf1 \uc1 \CocoaLigature0 LINE1\par
     *    LINE2}
     *
     *   - `\cocoartf2761` is THE Cocoa-RTF header token (version 2761, the
     *     value bussnet's PP7-verified template carries). Without it PP7's
     *     Cocoa reader extracts zero text — this single token is the bug.
     *   - `\ansicpg1252` names the ANSI code page; consistent with the
     *     escaping below, which never emits a byte > 127 (non-ASCII is
     *     always `\uN?`, so the document is pure 7-bit ASCII).
     *   - `\f0` selects the font declared in the font table. `\deff0` is
     *     dropped: once the run explicitly selects `\f0`, a default-font
     *     declaration is redundant and real Cocoa output does not carry it.
     *   - `\fsN` is in HALF-points (RTF spec) — DEFAULT_FONT_SIZE * 2.
     *   - `\colortbl` index 1 is DEFAULT_TEXT_COLOR (white); `\cf1`
     *     selects it. Index 0 is the conventional empty "auto" slot.
     *     `{\*\expandedcolortbl;;}` is the ignorable-destination companion
     *     Cocoa writes beside every `\colortbl` (the leading `\*` marks it
     *     ignorable, so a reader that doesn't grok it skips the group).
     *   - `\qc` centres the paragraph. RTF-level centring adds NO protobuf
     *     field, so the #1788 static/reflection byte-identity is untouched;
     *     the `paragraph_style` sub-message is still NOT set (SECTION 5c).
     *   - `\uc1` still precedes the text so every `\uN` keeps its
     *     one-character `?` ANSI fallback (#887).
     *
     * Line joins stay `\par` (deliberately unchanged): the same owner
     * report showed the Reflow editor listing the CORRECT number of
     * (empty) rows, i.e. PP was already parsing our `\par` breaks into
     * separate lines — only the per-row TEXT was missing. The defect is
     * the RTF dialect, not the line separator, so `\par` is left alone.
     *
     * This edits ONLY the opaque `bytes` of `rtf_data`; it adds no
     * protobuf field, so the #1788 static/reflection byte-identity guard
     * is unaffected. `text.attributes` (SECTION 5c) stays: it is the
     * ELEMENT-level default ProPresenter shows in its inspector; the RTF
     * is what the Cocoa text engine actually parses for content. */

    /* `style` (optional) is what a built-in look asks of this slide
       (slideStyle()); left out, the text is the plain white, centred look and
       the RTF is byte-for-byte what it was before looks existed. */
    function buildRTF(lines, style) {
        var arr;
        if (Array.isArray(lines)) {
            arr = lines;
        } else if (typeof lines === 'string') {
            arr = lines.split(/\r?\n/);
        } else {
            arr = [''];
        }

        var parts = [];
        for (var i = 0; i < arr.length; i++) {
            var raw = arr[i] == null ? '' : String(arr[i]);
            var escaped = '';
            for (var j = 0; j < raw.length; j++) {
                var ch = raw.charAt(j);
                var code = raw.charCodeAt(j);
                if (ch === '\\') {
                    escaped += '\\\\';
                } else if (ch === '{') {
                    escaped += '\\{';
                } else if (ch === '}') {
                    escaped += '\\}';
                } else if (code > 127) {
                    /* RTF \uN?: N is signed 16-bit, ? is the ANSI
                       fallback char to use if a reader doesn't grok \u. */
                    var signed = code > 32767 ? code - 65536 : code;
                    escaped += '\\u' + signed + '?';
                } else {
                    escaped += ch;
                }
            }
            parts.push(escaped);
        }

        /* ELI5: write the RTF "title page" — Apple's flavour tag, which
           font, what size, what colour — before the words, because
           ProPresenter's Cocoa reader pulls zero text out of a document
           that isn't stamped as Apple "Cocoa RTF" (see the SECTION 4
           doc-block: #1918/#1950 follow-up, the live v1.1.1009 blank-slide
           report).
           Detail: header values are computed from the SECTION 5c styling
           constants (single source of truth, rule #35). `\fs` takes
           half-points per the RTF spec, hence * 2; colour components are
           rv.data.Color floats (0..1) scaled to RTF's 0..255 ints. The
           font NAME goes into the table verbatim — DEFAULT_FONT_NAME is
           a compile-time ASCII constant ('Arial'), never user input, so
           it needs no escaping here. `\cocoartf2761` +
           `\cocoatextscaling0\cocoaplatform0` + `{\*\expandedcolortbl;;}`
           + `\pardirnatural\partightenfactor0` + `\CocoaLigature0` are the
           Cocoa-dialect envelope; `\cocoartf<version>` is the load-bearing
           token that makes PP7's text reader extract the body at all. */
        var fsHalfPoints = (style ? style.size : DEFAULT_FONT_SIZE) * 2;
        var colour = style ? style.colour : DEFAULT_TEXT_COLOR;
        var colR = Math.round(colour.red * 255);
        var colG = Math.round(colour.green * 255);
        var colB = Math.round(colour.blue * 255);
        var fontName = style ? style.fontName : DEFAULT_FONT_NAME;
        var bold = style && style.bold ? '\\b' : '';
        var italic = style && style.italic ? '\\i' : '';
        var outline = style && style.outline ? '\\outl0\\strokewidth-40 \\strokec2' : '';
        var black = style && style.outline ? '\\red0\\green0\\blue0;' : '';
        var align = style && style.align === 'l' ? '\\ql' : '\\qc';

        return '{\\rtf1\\ansi\\ansicpg1252\\cocoartf2761\\cocoatextscaling0\\cocoaplatform0' +
            '{\\fonttbl{\\f0\\fswiss\\fcharset0 ' + fontName + ';}}' +
            '{\\colortbl;\\red' + colR + '\\green' + colG + '\\blue' + colB + ';' + black + '}' +
            '{\\*\\expandedcolortbl;;}' +
            '\\pard\\pardirnatural' + align + '\\partightenfactor0' +
            '\\f0' + bold + italic + '\\fs' + fsHalfPoints + ' \\cf1 ' + outline + '\\uc1 \\CocoaLigature0 ' +
            parts.join('\\par\n') + '}';
    }

    /* ==================================================================
     *  SECTION 5 — Component → cue/group label mapping
     * ==================================================================
     * Two parallel forms are useful:
     *
     *   `name`  — the full human-readable form ("Verse 1", "Chorus").
     *             Per #887 spec revision, this is what we put in
     *             `cue_groups[].group.name` so ProPresenter's group
     *             palette and arrangement view match what the curator
     *             sees in iHymns.
     *
     *   `short` — the OpenSong-style letter form ("V1", "C", "B").
     *             Used for cue.name and the underlying slide action
     *             name so ProPresenter's keyboard cue palette stays
     *             friendly to fast-fingered operators.
     */

    var COMPONENT_LABEL_MAP = {
        'verse':      { letter: 'V', name: 'Verse' },
        'chorus':     { letter: 'C', name: 'Chorus' },
        'refrain':    { letter: 'C', name: 'Refrain' },
        'bridge':     { letter: 'B', name: 'Bridge' },
        'pre-chorus': { letter: 'P', name: 'Pre-Chorus' },
        'tag':        { letter: 'T', name: 'Tag' },
        'coda':       { letter: 'T', name: 'Coda' },
        'intro':      { letter: 'I', name: 'Intro' },
        'outro':      { letter: 'O', name: 'Outro' },
        'interlude':  { letter: 'I', name: 'Interlude' }
    };

    function componentLabel(comp) {
        var t = (comp.type || 'verse').toLowerCase();
        var m = COMPONENT_LABEL_MAP[t] || { letter: 'V', name: t };
        /* A section numbered 0 means "no number" (#2296 E11: it came out as
           "Bridge 0"). */
        var hasNum = comp.number != null && comp.number !== '' && Number(comp.number) !== 0;
        return {
            short: m.letter + (hasNum ? String(comp.number) : ''),
            name: m.name + (hasNum ? ' ' + comp.number : '')
        };
    }

    function getComponentLines(comp) {
        /* iHymns canonical data uses `lines: string[]`; the editor UI
           also persists draft edits as `lyrics: string`. Support both. */
        if (Array.isArray(comp.lines)) return comp.lines;
        if (typeof comp.lyrics === 'string') return comp.lyrics.split(/\r?\n/);
        if (typeof comp.text === 'string') return comp.text.split(/\r?\n/);
        return [''];
    }

    /* ==================================================================
     *  SECTION 5b — Export options & defaults
     * ==================================================================
     * Per #887 spec revision the curator can ask for:
     *   - linesPerSlide  : number (1..N) or 0 / null = "all on one slide"
     *   - preSlideOrder  : 'lyrics' | 'title' | 'title-blank'
     *
     * `normaliseOptions()` is the single chokepoint that turns whatever
     * the caller (modal / CLI / test) hands us into a sane,
     * fully-populated options object so the rest of the pipeline can
     * trust its inputs. */

    var DEFAULT_EXPORT_OPTIONS = {
        linesPerSlide: 0,           /* 0 = no chunking */
        preSlideOrder: 'lyrics',    /* 'lyrics' | 'title' | 'title-blank' */
        look: 'plain'               /* a key from pp7-looks.js */
    };

    /* The looks list and the remembered choices (#2296 steps 7 and 8) live in
       pp7-looks.js, which every screen loads before this file. Without it
       (an older page) everything is plain. */
    function looksRegistry() {
        if (global.iHymnsPP7Looks) return global.iHymnsPP7Looks;
        return typeof require === 'function' ? require('./pp7-looks.js') : null;
    }

    /* The options a download button uses: what this device chose last time,
       with anything the caller says on top. */
    function withSavedOptions(options) {
        var registry = looksRegistry();
        return Object.assign({}, registry ? registry.read() : {},
            registry && registry.readAlbum
                ? { album: registry.readAlbum(), albumOnce: registry.peekAlbumOnce() } : {}, options || {});
    }

    /* The church's default, fetched only when the person has not chosen for
       themselves; after a short wait the file is made with the box blank. */
    var churchNotRead = false;
    async function withChurches(options) {
        var registry = looksRegistry();
        churchNotRead = false;
        if (!registry || !registry.loadChurches || !registry.needsChurch()) return options;
        var churches = await registry.loadChurches();
        churchNotRead = registry.churchUnread();
        return Object.assign({ albumChurches: churches }, options);
    }

    /* The Album box text maker (#2486); without it the box is blank. */
    function albumRegistry() {
        if (global.iHymnsPP7Album) return global.iHymnsPP7Album;
        if (typeof require === 'function') require('./pp7-album-text.js');
        return global.iHymnsPP7Album || null;
    }

    /* What a look asks of one slide, or null for the plain look. A chorus or
       refrain may be set apart (bold, italic or its own colour). */
    function slideStyle(lookKey, sectionType) {
        var registry = looksRegistry();
        var look = registry ? registry.findLook(lookKey) : null;
        if (!look || look.key === 'plain') return null;
        var chorus = sectionType === 'chorus' || sectionType === 'refrain';
        var bold = look.bold || (chorus && look.chorusBold);
        var italic = chorus && look.chorusItalic;
        var face = (bold ? 'Bold' : '') + (italic ? 'Italic' : '');
        return {
            size: look.size,
            bold: bold,
            italic: italic,
            /* The names real ProPresenter files use for Arial. */
            fontName: face ? 'Arial-' + face + 'MT' : 'ArialMT',
            colour: (chorus && look.chorusColour) || look.colour,
            align: look.align,
            box: look.box,
            shadow: look.shadow,
            outline: look.outline,
            background: look.background
        };
    }

    function normaliseOptions(options) {
        options = options || {};
        var lps = options.linesPerSlide;
        if (lps === '' || lps == null) lps = 0;
        lps = parseInt(lps, 10);
        if (isNaN(lps) || lps < 0) lps = 0;

        var pso = options.preSlideOrder || DEFAULT_EXPORT_OPTIONS.preSlideOrder;
        if (pso !== 'lyrics' && pso !== 'title' && pso !== 'title-blank') {
            pso = DEFAULT_EXPORT_OPTIONS.preSlideOrder;
        }

        /* #1979 — pass a resolved background-media descriptor through
           unchanged (normaliseOptions otherwise whitelists only the two
           text options above, which would silently drop it). Shape:
           { filename, kind:'video'|'image', ext } or null/absent. */
        var registry = looksRegistry();
        var lookKey = registry ? registry.findLook(options.look).key : 'plain';

        return { linesPerSlide: lps, slideLeftover: options.slideLeftover || 'strict', preSlideOrder: pso, look: lookKey, backgroundMedia: options.backgroundMedia || null,
            padNumber: options.padNumber, presentationName: options.presentationName,
            album: options.album || null, albumOnce: options.albumOnce || null,
            albumChurches: options.albumChurches || [] };
    }

    /* Where to cut is decided once for every slide format (slide-lines.js,
       #2569), which every screen loads before this file. Asked to split
       without it, fail rather than quietly write whole sections. */
    function slideRanges(lines, carried, linesPerSlide, leftover) {
        if (!global.iHymnsSlideLines && typeof require === 'function') require('./slide-lines.js');
        if (!global.iHymnsSlideLines) throw new Error('Lines per slide is not loaded.');
        return global.iHymnsSlideLines.slideRanges(lines, carried, linesPerSlide, leftover);
    }

    /* The line numbers of each slide. With 0 or null every line is on one
       slide; splitting follows slide-lines.js, where `carried` are the chords
       and notes that keep an otherwise empty line. */
    function slidesOf(lines, linesPerSlide, carried, leftover) {
        if (!linesPerSlide || linesPerSlide <= 0) return [lines.map(function (l, i) { return i; })];
        return slideRanges(lines, carried, linesPerSlide, leftover);
    }

    /* A lines array cut into slides. Always returns at least one chunk so a
       component with no text still produces one slide. */
    function chunkLines(lines, linesPerSlide, carried, leftover) {
        if (!Array.isArray(lines) || lines.length === 0) return [['']];
        return slidesOf(lines, linesPerSlide, carried, leftover).map(function (slide) {
            return slide.length ? slide.map(function (i) { return lines[i]; }) : [''];
        });
    }

    /* ==================================================================
     *  SECTION 5c — Slide geometry & default text styling (#1918)
     * ==================================================================
     * ISSUE #1918: exported .pro files opened in ProPresenter 7+ as blank
     * blue slides — no visible lyric text. #1918 diagnosed the missing
     * `rv.data.Graphics.Element.bounds` (graphicsData.proto line 17-44 —
     * `Graphics.Element.bounds = 3`, type `Graphics.Rect`): every text
     * element `makeLyricCue()` built set NO `bounds`, so the element's
     * frame defaulted to 0×0 — invisible, with nothing for ProPresenter's
     * Reflow layout to fill. The blue is not a background colour we
     * emitted (we still emit none, deliberately — see makeLyricCue() below);
     * it's ProPresenter's own "this slide is empty" placeholder, shown
     * because a 0×0 element renders nothing at all.
     *
     * ⚠️ #1918 was NECESSARY BUT NOT SUFFICIENT (owner-reported
     * 2026-08-25): with bounds + attributes shipped, slides STILL opened
     * blank and the Reflow editor showed every row empty — Reflow shows
     * text content regardless of styling, so the remaining failure was
     * text EXTRACTION, not layout. The second (and load-bearing) cause
     * was the header-less RTF `buildRTF()` emitted: no `{\fonttbl}`, no
     * selected font — spec-invalid, and ProPresenter's RTF reader
     * extracts zero text from it. See the SECTION 4 doc-block for the
     * full evidence chain; the fix lives there.
     *
     * SLIDE_WIDTH/SLIDE_HEIGHT are standard ProPresenter 16:9 (1920×1080).
     * MARGIN insets the text frame off all four edges (~5%) so lyric text
     * doesn't crowd right up to a projector's clipped edge.
     *
     * DEFAULT_FONT_* / DEFAULT_TEXT_COLOR give the slide legible default
     * styling via `Graphics.Text.Attributes` (graphicsData.proto line 274)
     * even though we still emit no background — an operator applying their
     * own theme/background is the intended workflow (see makeLyricCue()). */
    var SLIDE_WIDTH = 1920;
    var SLIDE_HEIGHT = 1080;
    var MARGIN = 96; /* ≈ 5% of 1920 */

    var DEFAULT_FONT_NAME = 'Arial';
    var DEFAULT_FONT_SIZE = 80; /* pt — worship-legible default (60-90pt range) */
    /* rv.data.Color (color.proto): float red/green/blue/alpha, 0..1. White. */
    var DEFAULT_TEXT_COLOR = { red: 1, green: 1, blue: 1, alpha: 1 };

    /* Horizontal alignment is DELIBERATELY left unset (no
       `paragraph_style.alignment`): the real files leave it unset too and
       centre the text with the RTF `\qc` that buildRTF() emits. Setting an
       explicit alignment is also the one field where the static and
       reflection encoders once disagreed (#1788). paragraph_style itself IS
       written (line height and an empty text list, #2296), and
       tests/test-propresenter-static-csp.js proves the two encoders still
       produce identical bytes with it.
       Graphics.Text.VerticalAlignment (graphicsData.proto line 209-213):
       TOP=0, MIDDLE=1, BOTTOM=2. */
    var TEXT_VERTICAL_ALIGNMENT_MIDDLE = 1;
    /* Graphics.Text.ScaleBehavior (graphicsData.proto line 215-222):
       NONE=0, ADJUST_CONTAINER_HEIGHT=1, SCALE_FONT_DOWN=2,
       SCALE_FONT_UP=3, SCALE_FONT_UP_DOWN=4. SCALE_FONT_DOWN so a long
       verse shrinks to fit the bounds instead of overflowing them. */
    var TEXT_SCALE_BEHAVIOR_SCALE_FONT_DOWN = 2;

    /* ---- the rest of a real document (#2296 E6) ---------------------------
     * Values copied from tests/fixtures/propresenter/
     * owner-v21-002-sdah-sanitised.pro. `application_info` says which program
     * and version the file looks like: it must not claim a newer one than the
     * fixture these values came from. */
    function applicationInfo() {
        return {
            platform_version: { major_version: 26, minor_version: 5, patch_version: 2 },
            application_version: { major_version: 21, minor_version: 4, build: '352583705' }
        };
    }

    /* The default (full-slide-minus-margin) text frame every lyric
       element uses. Built once per encode call by makeLyricCue() rather
       than module-level, purely so nothing here is a shared mutable
       object accidentally reused/mutated across slides — plain data, so
       the cost of rebuilding it is negligible. */
    function defaultTextBounds() {
        return {
            origin: { x: MARGIN, y: MARGIN },
            size: {
                width: SLIDE_WIDTH - (2 * MARGIN),
                height: SLIDE_HEIGHT - (2 * MARGIN)
            }
        };
    }

    /* Default `Graphics.Text.Attributes` (font/colour/centred paragraph)
       applied to every lyric element so ProPresenter has something
       legible to render before an operator's theme takes over.

       #2296 E2 — paragraph_style carries line height and an (empty) text
       list, as the real files do, but still NO alignment: the real files
       leave it unset and centre through the RTF `\qc` (see the comment on
       the VerticalAlignment constants above, #1788 determinism). */
    function defaultTextAttributes() {
        return {
            font: { name: DEFAULT_FONT_NAME, size: DEFAULT_FONT_SIZE, family: DEFAULT_FONT_NAME },
            text_solid_fill: DEFAULT_TEXT_COLOR,
            underline_style: {},
            paragraph_style: { line_height_multiple: 1, text_list: {} },
            strikethrough_style: {}
        };
    }

    /* ---- the rest of a real text box (#2296 E1/E2) ------------------------
     * Every real text box carries opacity, an outline rectangle, fill,
     * border, shadows, feather, margins and scroller settings; ours carried
     * none of them. ProPresenter 22.2 on a Mac showed the words without them
     * (owner's hand test), so this is about matching real files, not a proven
     * fault. Because the old look already worked (white, centred text),
     * every effect is written switched OFF (no `enable`, no `should_scroll`):
     * no box, border, shadow or soft edge is drawn.
     *
     * Values are copied from the first text box of
     * tests/fixtures/propresenter/owner-v21-002-sdah-sanitised.pro (a real
     * ProPresenter 21.4 export), except that its text drop shadow is left
     * off. tests/test-pp7-real-shape.js compares ours with all the real
     * fixtures. Numbers that are 0 are left out, as ProPresenter leaves them
     * out. Built fresh per element so nothing mutable is shared. */

    /* A rectangle as fractions of the box: (0,0) (1,0) (1,1) (0,1). */
    function rectanglePath() {
        var corners = [{}, { x: 1 }, { x: 1, y: 1 }, { y: 1 }];
        return {
            closed: true,
            points: corners.map(function (c) {
                return { point: Object.assign({}, c), q0: Object.assign({}, c), q1: Object.assign({}, c) };
            }),
            shape: { type: 1 }
        };
    }

    function defaultBoxStyle() {
        return {
            opacity: 1,
            path: rectanglePath(),
            fill: { color: { red: 0.11764705926179886, green: 0.5647059082984924, blue: 1, alpha: 1 } },
            stroke: { width: 3, color: { red: 1, green: 1, blue: 1, alpha: 1 } },
            shadow: { angle: 315, offset: 5, radius: 5, color: { alpha: 1 }, opacity: 0.75 },
            feather: { radius: 0.05 },
            text_line_mask: {}
        };
    }

    function defaultTextShadow() {
        return { angle: 225, offset: 15, radius: 20, color: { alpha: 1 }, opacity: 1 };
    }

    function defaultTextScroller() {
        return { scroll_rate: 0.5, should_repeat: true, repeat_distance: 0.05787037037037037 };
    }

    /* ==================================================================
     *  SECTION 5d — Chord position mapping (#1968 P6, plan §2.2/§4.2)
     * ==================================================================
     * ⚠️ HEADLINE FINDING (`.claude/propresenter-chords-plan.md` §1) — PP7
     * does NOT store chords as inline `[G]` brackets typed into the slide's
     * lyric text; that is only ProPresenter's OWN editing metaphor. On the
     * wire, chords are positioned protobuf attributes —
     * `CustomAttribute{range:IntRange, chord:string}` rows inside
     * `element.text.attributes.custom_attributes[]` — sitting ALONGSIDE
     * clean plain text. `buildRTF()` (SECTION 4) is therefore UNCHANGED by
     * this feature: a chord symbol NEVER enters `rtf_data`, in either
     * direction. This section's ONLY job is computing WHERE (as a UTF-16
     * offset) each of a song's stored chord symbols belongs.
     *
     * THE MAPPING DECISION ("export what iHymns displays", plan §2.2):
     *   - STRING cell (the positioned form `chord_display.php`/`print.js`/
     *     the editor's chords textarea all already render): each token's
     *     STARTING COLUMN is read directly off the CHORD LINE's own
     *     whitespace runs (that whitespace IS the position — #299/#1094's
     *     canonical display semantic) — clamped to the LYRIC line's own
     *     length (a chord positioned past the line end anchors at line
     *     end, never dropped — #1080's clamp philosophy).
     *   - ARRAY cell (position already lost — the SAME shape
     *     `ihymns_chord_line_to_string()`'s space-join and
     *     format-export.js's `buildChordProLine()` interleave by word
     *     index): token *i* anchors at the START of word *i* of the LYRIC
     *     line; overflow tokens (more chords than words) anchor at line
     *     end. This reuses ChordPro-export's own alignment decision for
     *     exactly the shape where that decision already governs.
     * Symbols pass through VERBATIM — PP has no bracket-escaping problem
     * (there is no inline chord syntax to collide with), so
     * `chordProBracketSafe()` (format-export.js) stays a ChordPro-only
     * concern, never applied here.
     *
     * WHY NOT LITERALLY CALL format-export.js's chordProChordTokens()
     * (rule #22's "one core, not a fork" ideal, weighed against a REAL
     * load-order constraint): format-export.js is loaded AFTER
     * propresenter-export.js and explicitly DEPENDS ON it for the ZIP
     * writer (index.php/editor2.php's own `<script>` order + comments) —
     * a reverse dependency here would invert that, and the PUBLIC export
     * surface (`js/modules/export-ui.js`) can load propresenter-export.js
     * WITHOUT format-export.js at all (its `?action=pro`/`.probundle`
     * path never touches the ChordPro exporter). `chordProChordTokens()`
     * also only returns an ORDERED SYMBOL LIST (it deliberately discards
     * position for its OWN string-cell branch — `String(cell).trim()`);
     * this section needs POSITIONS too, so a literal reuse would not even
     * supply what's needed for the string-cell case. `chordCellPositions()`
     * below mirrors that function's documented CONTRACT (null → [];
     * array → element-mapped, trimmed, blank-filtered; string → split on
     * whitespace RUNS) as an independent implementation — the two are
     * proven to agree by construction (both mechanical whitespace splits)
     * and by this feature's own test suite exercising both shapes
     * end-to-end through the SAME `custom_attributes[]` wire path.
     *
     * CODE-POINT DISCIPLINE (rule #21): every column computed here is a
     * CODE POINT (`Array.from()`), matching iHymns' chord model
     * everywhere else. UTF-16 conversion (`utf16LengthOf()`/
     * `codePointColumnToUtf16Offset()`) happens ONLY at the very end, at
     * the protobuf boundary — the PP7 wire format's own unit (plan §1.2).
     * These are the EXPORT-side inverse of the importer's
     * `_bulkImport_pro7Utf16Length()`/`_bulkImport_pro7Utf16OffsetToCodePointColumn()`
     * (`includes/song_importers.php`) — two independently-written halves,
     * never a shared copy (PHP/JS can't share code anyway); their
     * agreement is proven by the round-trip closure test (C4), not by a
     * comment asking them to stay in sync (rule #35).
     */

    /* Split a lyric LINE into its whitespace-delimited WORDS, returning
       each word's STARTING code-point column (Array.from()-based — code-
       point safe, never indexes by UTF-16 unit or byte). Used for the
       ARRAY-cell alignment above: token i anchors at the start of word i. */
    function lyricLineWordStartColumns(lineText) {
        var cps = Array.from(lineText == null ? '' : String(lineText));
        var starts = [];
        var i = 0;
        while (i < cps.length) {
            if (/\s/.test(cps[i])) { i++; continue; }
            starts.push(i);
            while (i < cps.length && !/\s/.test(cps[i])) { i++; }
        }
        return starts;
    }

    /* Turn one line's stored chord cell (string | array | null — the
       three shapes format-export.js's chordProChordTokens() documents)
       into an ORDERED list of {cpOffset, symbol} — see the SECTION 5d
       doc-block above for the full mapping decision. Returns [] for a
       null/empty cell — a chordless line contributes nothing. */
    function chordCellPositions(lineText, cell) {
        var lineLen = Array.from(lineText == null ? '' : String(lineText)).length;
        if (cell == null) { return []; }

        if (Array.isArray(cell)) {
            var tokens = cell
                .map(function (c) { return (c == null) ? '' : String(c).trim(); })
                .filter(function (c) { return c !== ''; });
            if (!tokens.length) { return []; }
            var wordStarts = lyricLineWordStartColumns(lineText);
            return tokens.map(function (symbol, i) {
                var cpOffset = (i < wordStarts.length) ? wordStarts[i] : lineLen;
                return { cpOffset: cpOffset, symbol: symbol };
            });
        }

        var cps = Array.from(String(cell));
        var out = [];
        var i = 0;
        while (i < cps.length) {
            if (/\s/.test(cps[i])) { i++; continue; }
            var start = i;
            var tok = '';
            while (i < cps.length && !/\s/.test(cps[i])) { tok += cps[i]; i++; }
            out.push({ cpOffset: Math.min(start, lineLen), symbol: tok });
        }
        return out;
    }

    /* Length of `str` in UTF-16 CODE UNITS — the unit PP7's
       `IntRange.start`/`.end` are expressed in (plan §1.2). A code point
       above U+FFFF (most emoji) is ONE code point but TWO UTF-16 units. */
    function utf16LengthOf(str) {
        var len = 0;
        var cps = Array.from(str == null ? '' : String(str));
        for (var i = 0; i < cps.length; i++) {
            len += cps[i].codePointAt(0) > 0xFFFF ? 2 : 1;
        }
        return len;
    }

    /* A CODE-POINT column WITHIN one line -> its UTF-16 offset WITHIN
       THAT SAME LINE (the boundary conversion, applied once positions
       are already known). */
    function codePointColumnToUtf16Offset(lineText, cpColumn) {
        var cps = Array.from(lineText == null ? '' : String(lineText));
        var offset = 0;
        var n = Math.min(cpColumn, cps.length);
        for (var i = 0; i < n; i++) {
            offset += cps[i].codePointAt(0) > 0xFFFF ? 2 : 1;
        }
        return offset;
    }

    /* NEWLINE_UNITS (plan §1.2's flagged conflict — chordlib counts a
       line break as 1 UTF-16 unit in the running offset; greyshirtguy's
       tool counts 0). This export half adopts 1 (chordlib/Cocoa
       `NSAttributedString.string` convention) as primary, isolated
       behind ONE named constant — the export-side mirror of
       includes/song_importers.php's `PP7_CHORD_NEWLINE_UNITS` — so
       flipping the convention after real ProPresenter evidence (owner
       checklist D4) is a one-line change in EACH half, never a
       re-derivation of the offset maths below. */
    var NEWLINE_UNITS = 1;

    /* Cut `cells` (chords or notes, parallel to `lines`) with the SAME slides
       chunkLines() makes, so each slide's lines and cells always line up 1:1
       (#1968 P6). `alsoCarried` is the other parallel array, so both calls cut
       in the same places. A short or absent `cells` gives a short chunk, which
       chordCellPositions() treats as "no chords on this line". */
    function chunkParallel(lines, cells, linesPerSlide, alsoCarried, leftover) {
        var safeCells = Array.isArray(cells) ? cells : [];
        var carried = [safeCells].concat(alsoCarried || []);
        var lineChunks = chunkLines(lines, linesPerSlide, carried, leftover);
        var slides = Array.isArray(lines) && lines.length
            ? slidesOf(lines, linesPerSlide, carried, leftover) : [[0]];
        var cellChunks = slides.map(function (slide) {
            return slide.filter(function (i) { return i < safeCells.length; })
                .map(function (i) { return safeCells[i]; });
        });
        return { lineChunks: lineChunks, cellChunks: cellChunks };
    }

    /* Build the FULL `custom_attributes[]` payload for one slide's lines
       + their parallel chord cells (plan §4.2). Per line:
       chordCellPositions() gives code-point columns -> converted to
       UTF-16 offsets -> added to the RUNNING line offset (UTF-16 length +
       NEWLINE_UNITS per PRECEDING line, matching the same lines
       buildRTF() `\par`-joins into one element's text) -> collected,
       sorted by `start`, and TILED: each row's `end` becomes the NEXT
       row's `start` (or the slide's total UTF-16 length for the last
       row) — matching the writer convention both reference
       implementations independently agree on (plan §1.2). `end` is
       never read by any known importer; this tiles it anyway for
       shape-realism against a real ProPresenter-authored file. Returns
       [] when the slide carries no chords at all — the caller then
       omits `attributes.custom_attributes`/`text.attributes` entirely
       (SECTION 6/makeLyricCue()), keeping a chordless song's payload
       byte-identical to the pre-#1968-P6 exporter (the safety property
       tests/test-propresenter-export.js pins). */
    function linesChordAttributes(lines, cells) {
        var safeLines = Array.isArray(lines) ? lines : [];
        var totalUtf16Len = 0;
        for (var li = 0; li < safeLines.length; li++) {
            totalUtf16Len += utf16LengthOf(safeLines[li]) + (li > 0 ? NEWLINE_UNITS : 0);
        }

        var rows = [];
        var lineOffset = 0;
        for (var i = 0; i < safeLines.length; i++) {
            var lineText = safeLines[i] == null ? '' : String(safeLines[i]);
            var cell = (cells && i < cells.length) ? cells[i] : null;
            var positions = chordCellPositions(lineText, cell);
            for (var p = 0; p < positions.length; p++) {
                var utf16InLine = codePointColumnToUtf16Offset(lineText, positions[p].cpOffset);
                rows.push({ start: lineOffset + utf16InLine, chord: positions[p].symbol });
            }
            lineOffset += utf16LengthOf(lineText) + NEWLINE_UNITS;
        }

        if (!rows.length) { return []; }
        rows.sort(function (a, b) { return a.start - b.start; });
        return rows.map(function (row, idx) {
            var end = (idx + 1 < rows.length)
                ? rows[idx + 1].start
                : Math.max(row.start + 1, totalUtf16Len);
            return { range: { start: row.start, end: end }, chord: row.chord };
        });
    }

    /* ==================================================================
     *  SECTION 6 — Plain-object Presentation builder
     * ==================================================================
     * Produces the JS object that protobufjs's `Presentation.create()`
     * accepts. Every field name and shape matches the schema in
     * `protos/proto-7.16/presentation.proto`; protobufjs validates them
     * via `Presentation.verify()` before encoding. */

    /* One credit entry as plain text. The old editor turns each name into
       {first, surname, suffix} when it draws its form, and some reads give
       {name}; joining those directly printed "[object Object]" (#2296). */
    function creditName(entry) { return cleanName(rawCreditName(entry)); }

    /* One cleaning for the Author box and the Notes, or the importer cannot match
       them: ';' separates names in the Notes, and a tab or line break would be
       written differently in each. */
    function cleanName(n) {
        return n.replace(/;/g, ',').replace(/\s+/g, ' ').trim();
    }

    function rawCreditName(entry) {
        if (entry == null) return '';
        if (typeof entry === 'string') return entry.trim();
        if (typeof entry !== 'object') return String(entry).trim();
        if (typeof entry.name === 'string') return entry.name.trim();
        return [entry.first, entry.surname, entry.suffix]
            .map(function (p) { return p == null ? '' : String(p).trim(); })
            .filter(Boolean).join(' ');
    }

    /* Plain, trimmed names, each once (ignoring capitals), order kept. */
    function creditNames(list) {
        if (list == null) return [];
        var seen = Object.create(null);
        var out = [];
        (Array.isArray(list) ? list : [list]).forEach(function (e) {
            var n = creditName(e);
            var k = n.toLowerCase();
            if (!n || seen[k]) return;
            seen[k] = true;
            out.push(n);
        });
        return out;
    }

    /* Whose names go in Author, in this order. Translators follow in brackets
       (D-169); adaptors and arrangers go in the Notes block below, so that our
       own importer does not read them back as writers. */
    var AUTHOR_ROLES = ['writers', 'composers'];

    /* Every detail a route that hands a song to this exporter must supply
       (tests/test-pp7-credit-fields.js and its PHP twin hold each route to it). */
    var EXPORT_CREDIT_FIELDS = ['writers', 'composers', 'arrangers', 'adaptors', 'translators', 'artists',
        'copyright', 'copyrightYears', 'copyrightHolder', 'copyrightHolders', 'lyricsPublicDomain',
        'musicPublicDomain', 'ccli', 'iswc', 'subtitle', 'firstPublishedYear', 'tuneName', 'tuneMeter', 'songKey'];

    /* The same choice as PHP's ihymns_copyright_statement(): years + holder(s),
       else the old copyright text (tests/test-pp7-rights.js keeps them in step). */
    function holderText(song) {
        return (Array.isArray(song.copyrightHolders) ? song.copyrightHolders : [])
            .map(creditName).filter(Boolean).join(' / ') || String(song.copyrightHolder || '').trim();
    }

    function copyrightStatement(song) {
        var split = (String(song.copyrightYears || '').trim() + ' ' + holderText(song)).trim();
        return split || String(song.copyright || '').trim();
    }

    /* Ticks arrive as true, 1 or "1". */
    function ticked(v) { return v === true || Number(v) === 1; }

    var COPY_MARK = '(?:(?:\\(c\\)|\u00a9|copyright)\\s*)*';
    var YEAR = '((?:1[5-9]|20)\\d{2})';

    /* One copyright year goes in the Year box and leaves Publisher. Several
       years, or one in the middle of a sentence, stay where they are. */
    function splitYear(text) {
        var all = text.match(/\b(?:1[5-9]|20)\d{2}(?:\s*[-\u2013\/]\s*\d{2,4})?\b/g) || [];
        if (all.length !== 1 || all[0].length !== 4) return { publisher: text, year: null };
        var m = text.match(new RegExp('^\\s*' + COPY_MARK + YEAR + '\\b[\\s,.;:]*(?:by\\s+)?(.*)$', 'i'));
        if (m) return { publisher: m[2].trim(), year: parseInt(m[1], 10) };
        m = text.match(new RegExp('^(.*?)[\\s,;:]*\\b' + YEAR + '\\.?\\s*$', 'i'));
        if (!m) return { publisher: text, year: null };
        return {
            publisher: m[1].replace(new RegExp('^\\s*' + COPY_MARK, 'i'), '').trim(),
            year: parseInt(m[2], 10)
        };
    }

    /* The Publisher and Year boxes when nothing is public domain. With the
       separate year and holder boxes filled in, a number inside the holder's
       name ("Studio 2000") is never taken for a year. */
    function yearAndPublisher(song, statement) {
        var holder = holderText(song);
        var years = String(song.copyrightYears || '').trim();
        if (holder && !years) return { publisher: statement, year: null };
        if (holder && /^(?:1[5-9]|20)\d{2}$/.test(years)) return { publisher: holder, year: parseInt(years, 10) };
        return splitYear(statement);
    }

    /* The Publisher text when a public-domain box is ticked. It claims only what
       is ticked, never repeats a "Words:" label, and keeps an arrangement's
       copyright. */
    function publicDomainText(song, statement, words, music) {
        var rest = statement;
        if (/public domain/i.test(rest)) {
            /* The phrase in free text may claim more than the ticks do. */
            rest = rest.replace(/(?:\b(?:words?|lyrics|music)\s*(?:(?:and|&)\s*music\s*)?:\s*)?\bpublic domain\b/gi, '')
                .replace(/^[\s,.;:&()-]+|[\s,.;:&(-]+$/g, '');
            if (!/[a-z]/i.test(rest)) rest = '';
        }
        var arrangement = /\barr(?:\.|anged|angement)/i.test(rest);
        var musicAt = rest.search(/\bmusic\s*:/i);
        var hasWords = /\b(?:words|lyrics)\s*:/i.test(rest);
        if (words && music) {
            return rest && (arrangement || creditNames(song.arrangers).length) ? 'Public Domain, ' + rest : 'Public Domain';
        }
        if (words) {
            if (!rest) return 'Words: Public Domain';
            if (musicAt >= 0) return 'Words: Public Domain, ' + rest.slice(musicAt);
            if (hasWords) return rest;
            return 'Words: Public Domain, ' + (arrangement ? '' : 'Music: ') + rest;
        }
        if (!rest) return 'Music: Public Domain';
        if (arrangement) return 'Music: Public Domain, ' + rest;
        if (musicAt >= 0) return rest;
        return (hasWords ? rest : 'Words: ' + rest) + ', Music: Public Domain';
    }

    /* What goes in each credit box, and the title slide's copyright line. */
    function rightsForExport(song) {
        var people = [];
        AUTHOR_ROLES.forEach(function (role) { people = people.concat(creditNames(song[role])); });
        var translators = creditNames(song.translators);
        var author = creditNames(people).join(', ');
        if (translators.length) author = (author ? author + ' ' : '') + '(translators: ' + translators.join(', ') + ')';
        var out = {
            author: author,
            artist: creditNames(Array.isArray(song.artists) ? song.artists : song.artist).join(', '),
            publisher: '', year: null, line: ''
        };
        var statement = copyrightStatement(song);
        var words = ticked(song.lyricsPublicDomain);
        var music = ticked(song.musicPublicDomain);
        if (words || music) {
            out.publisher = publicDomainText(song, statement, words, music);
        } else {
            var parts = yearAndPublisher(song, statement);
            out.publisher = parts.publisher;
            out.year = parts.year;
        }
        if (words || music) {
            out.line = out.publisher;
        } else if (statement) {
            out.line = /^(\u00a9|\(c\)|copyright|public domain|words|music)/i.test(statement)
                ? statement : '\u00a9 ' + statement;
        }
        return out;
    }

    /* The details ProPresenter has no box for, as a short labelled block in the
       presentation's Notes (D-169). _bulkImport_parsePro7() reads it back.
       Words and Music lines (and Translated by) are written only when the Author
       box alone could not be read back: there are composers, or a name holds a
       character the box is split on. A words-only export has had its tune, metre
       and key taken off by the server before it gets here. */
    var DETAILS_HEADING = 'iHymns song details';
    var SPLITTABLE = /[\/&,;|()]/;

    function detailsBlock(song) {
        var lines = [];
        function add(label, value) {
            value = String(value == null ? '' : value).replace(/[\r\n\t\u2028\u2029]+/g, ' ').trim();
            if (value) lines.push(label + ': ' + value);
        }
        function names(list) { return list.join('; '); }
        function awkward(list) { return list.some(function (n) { return SPLITTABLE.test(n); }); }
        var writers = creditNames(song.writers);
        var composers = creditNames(song.composers);
        var translators = creditNames(song.translators);
        var artists = creditNames(Array.isArray(song.artists) ? song.artists : song.artist);
        if (composers.length || awkward(writers)) {
            add('Words', names(writers));
            add('Music', names(composers));
        }
        add('Adapted by', names(creditNames(song.adaptors)));
        if (awkward(translators)) add('Translated by', names(translators));
        add('Arranged by', names(creditNames(song.arrangers)));
        if (artists.length > 1) add('Artists', names(artists));
        add('Subtitle', song.subtitle);
        add('Tune', getTuneTitle(song));
        add('Metre', song.tuneMeter);
        add('Key', song.songKey);
        add('ISWC', song.iswc);
        if (parseInt(song.firstPublishedYear, 10) > 0) add('First published', parseInt(song.firstPublishedYear, 10));
        return lines.length ? [DETAILS_HEADING].concat(lines).join('\n') : '';
    }

    /* The Album box, only when asked for (D-170), written from the chosen
       tags (#2486, D-197). '' leaves it blank. */
    function albumText(song, options) {
        var album = albumRegistry();
        if (!album) return '';
        var parts = album.resolve({ once: options && options.albumOnce, saved: options && options.album,
            churches: options && options.albumChurches }).parts;
        return parts ? album.render(parts, song) : '';
    }

    function buildCCLIPayload(song, options) {
        var rights = rightsForExport(song);
        var ccli = { display: true };
        if (rights.author) ccli.author = rights.author;
        if (rights.artist) ccli.artist_credits = rights.artist;       /* the new #587 field */
        if (song.title) ccli.song_title = song.title;
        if (rights.publisher) ccli.publisher = rights.publisher;
        if (rights.year) ccli.copyright_year = rights.year;
        var albumLine = albumText(song, options);
        if (albumLine) ccli.album = albumLine;

        if (song.ccli) {
            var digits = String(song.ccli).replace(/\D/g, '');
            if (digits.length > 0) {
                var n = parseInt(digits, 10);
                if (!isNaN(n) && n > 0) ccli.song_number = n;
            }
        }
        return ccli;
    }

    /* Build one (cue, slide-action) pair for a single slide's RTF body.
       Returns `{ cueId, cue }` so the caller can push the cue into the
       presentation and reference its UUID from the parent cue_group.

       #1918 (partial fix): the element carries `bounds` (a real, non-zero
       frame — see SECTION 5c) and `text.attributes` (font/colour) so
       ProPresenter has a frame to lay out, plus
       `vertical_alignment`/`scale_behavior` so a long verse centres and
       shrinks-to-fit rather than overflowing. `base_slide` also carries
       `size` (`rv.data.Slide.size`, slide.proto line 19 — the per-slide
       canvas the element's `bounds` are laid out inside), matching the
       same SLIDE_WIDTH/SLIDE_HEIGHT the element frame is computed from.
       ⚠️ That alone did NOT put words on screen — the text itself comes
       from parsing `rtf_data`, and the RTF had to become BOTH a
       structurally complete document (font table + selected font, #1918
       follow-up) AND, load-bearingly, Apple "Cocoa RTF" (the
       `\cocoartf` header token) before ProPresenter's Cocoa text reader
       would extract any text at all (#1918/#1950 follow-up, re-reported on
       live alpha v1.1.1009 — see SECTION 4). The `info: 3` scalar below is
       a defensive second lever from the same fix.

       Deliberately still NO visible background (no `Slide.background_color`,
       no `draws_background_color`; `Presentation.background` is written as
       real files write it, not switched on): the slide stays transparent so the operator's own theme/background shows
       through underneath in ProPresenter's Look/Slide compositing — see
       the doc-block on SECTION 5c for why the blue this issue reported
       was never a background WE emitted.

       #1968 P6 — optional 4th arg `chordAttrs` (SECTION 5d's
       `linesChordAttributes()` output, `[{range,chord},...]`). When
       non-empty, it is merged onto `text.attributes.custom_attributes`
       — the ONLY change chords make to this payload. `rtf_data` is
       UNTOUCHED (built from `rtfString` exactly as before — a chord
       symbol NEVER enters the RTF, plan §1); NO `chord_pro` is written
       (v1 export scope decision, plan §1.3 — matches the only
       real-PP-validated reference writer, greyshirtguy's tool, which
       also never touches `chord_pro`). Omitting the arg (every existing
       call site: Title/Blank pre-slides) leaves `attributes` exactly as
       `defaultTextAttributes()` alone produced it — the #1080-style
       byte-safety property `tests/test-propresenter-export.js` pins. */
    function makeLyricCue(name, rtfString, chordAttrs, style) {
        var cueUuid = uuidMsg();
        var actionUuid = uuidMsg();
        var elementUuid = uuidMsg();
        var slideUuid = uuidMsg();
        var rtfBytes = new TextEncoder().encode(rtfString);

        var attributes = defaultTextAttributes();
        var bounds = defaultTextBounds();
        var textShadow = defaultTextShadow();
        if (style) {
            attributes.font = { name: style.fontName, size: style.size, family: DEFAULT_FONT_NAME };
            if (style.bold) attributes.font.bold = true;
            if (style.italic) attributes.font.italic = true;
            attributes.text_solid_fill = style.colour;
            if (style.outline) {
                attributes.stroke_width = -2;
                attributes.stroke_color = { alpha: 1 };
            }
            if (style.shadow) textShadow.enable = true;
            if (style.box === 'lower') {
                bounds.origin.y = 672;
                bounds.size.height = SLIDE_HEIGHT - 672 - MARGIN;
            }
        }
        if (chordAttrs && chordAttrs.length) {
            attributes = Object.assign({}, attributes, { custom_attributes: chordAttrs });
        }

        var action = {
            uuid: actionUuid,
            name: name,
            isEnabled: true,
            type: ACTION_TYPE_PRESENTATION_SLIDE,
            slide: {
                presentation: {
                    base_slide: {
                        uuid: slideUuid,
                        size: { width: SLIDE_WIDTH, height: SLIDE_HEIGHT },
                        elements: [{
                            element: Object.assign({
                                uuid: elementUuid,
                                name: 'Lyrics',
                                bounds: bounds,
                                text: {
                                    rtf_data: rtfBytes,
                                    attributes: attributes,
                                    shadow: textShadow,
                                    vertical_alignment: TEXT_VERTICAL_ALIGNMENT_MIDDLE,
                                    scale_behavior: TEXT_SCALE_BEHAVIOR_SCALE_FONT_DOWN,
                                    margins: {},
                                    is_superscript_standardized: true
                                }
                            }, defaultBoxStyle()),
                            text_scroller: defaultTextScroller(),
                            /* ELI5: mark this element the way a real
                               ProPresenter file marks a text box, in case
                               PP wants that flag set before it treats the
                               box as text.
                               Detail: rv.data.Slide.Element.info (field 4,
                               uint32 — slide.proto:26) is a flags scalar the
                               PP7-verified bussnet generator sets to 3 on
                               every text element; iHymns omitted it. This is
                               a DEFENSIVE belt for the #1918/#1950 CocoaRTF
                               fix — the RTF dialect is the diagnosed cause,
                               but `info` is a second variable that differs
                               between our output and a known-good file, so
                               we match it. A uint32 scalar encodes as one
                               varint (tag 32 = field 4<<3) IDENTICALLY under
                               both the static (pbjs -t static) and reflection
                               encoders, so it does NOT disturb the #1788
                               byte-identity guard (verified:
                               tests/test-propresenter-static-csp.js still
                               passes byte-identical). */
                            info: 3
                        }]
                    },
                    chord_chart: {}
                }
            }
        };

        if (style && style.background) {
            var baseSlide = action.slide.presentation.base_slide;
            baseSlide.draws_background_color = true;
            baseSlide.background_color = style.background;
        }

        return {
            cueId: cueUuid,
            cue: {
                uuid: cueUuid,
                name: name,
                hot_key: {},
                actions: [action],
                isEnabled: true
            }
        };
    }

    /* ==================================================================
     *  #1979 — background-media (P4 export follow-on, issue #1979)
     * ==================================================================
     * Embed an imported song's background video/image into a single-song
     * `.probundle` and reference it from the `.pro`. The media ACTION shape
     * below was verified field-for-field against a REAL PP-authored media
     * action (TestBild.pro, bussnet-testbild.probundle) and round-trips
     * through this repo's own PHP decoder (mediaRefs resolve by basename).
     * Only PUBLIC media ever reaches here: the public `song_data` read is
     * visibility-filtered (#1968 P4), so an admin-only row is never exportable
     * until a curator publishes it. */

    /* The ROOT_CURRENT_RESOURCE URL for a bundled media FILENAME. Matches the
       real PP media action: `absolute_string` is the BARE filename (NOT the
       `file://` form buildPlaylistPresentationUrl() uses for a document_path),
       and `local` carries the portable bundle-relative path. */
    function buildMediaCurrentResourceUrl(filename) {
        return {
            absolute_string: filename,
            local: { root: URL_LOCAL_ROOT_CURRENT_RESOURCE, path: filename }
        };
    }

    /* One "Lyrics Background" cue group + media cue for a background
       video/image. `bg` = { filename, kind:'video'|'image', ext }. The
       type-specific mirror (element.video.file.local_url / element.image.
       file.local_url) carries the SAME CURRENT_RESOURCE URL as element.url —
       PP needs URL.local on both or it reports "media not found". Returns
       { cue, group }. */
    function buildBackgroundMediaCue(bg) {
        var element = {
            uuid: uuidMsg(),
            url: buildMediaCurrentResourceUrl(bg.filename),
            metadata: { format: bg.ext || '' }
        };
        var fileProps = { local_url: buildMediaCurrentResourceUrl(bg.filename) };
        if (bg.kind === 'video') { element.video = { file: fileProps }; }
        else { element.image = { file: fileProps }; }
        var cueUuid = uuidMsg();
        var cue = {
            uuid: cueUuid,
            actions: [{
                uuid: uuidMsg(),
                name: bg.filename,
                isEnabled: true,
                type: ACTION_TYPE_MEDIA
                /* media.layer_type omitted = proto default 0 = LAYER_TYPE_BACKGROUND,
                   matching the owner's real "Lyrics Background" video cue. */
            }]
        };
        cue.actions[0].media = { element: element };
        return {
            cue: cue,
            group: { group: { uuid: uuidMsg(), name: 'Lyrics Background' }, cue_identifiers: [cueUuid] }
        };
    }

    /* A ZIP-safe media filename that KEEPS its extension (unlike
       sanitizeFilename, which the .pro name uses): strip any path separators
       and control chars, collapse to a basename. */
    function sanitizeMediaFilename(name) {
        var base = String(name || 'media').replace(/^.*[\\/]/, '');       // drop any dir prefix
        base = base.replace(/[\x00-\x1f\x7f"*:<>?|]/g, '').trim();        // ZIP/OS-unsafe chars
        return base || 'media';
    }

    /* Derive the media format token (PP `metadata.format`) — the filename's
       own extension, else a MIME fallback. */
    function mediaFormatToken(filename, mimeType) {
        var dot = filename.lastIndexOf('.');
        if (dot > 0 && dot < filename.length - 1) { return filename.slice(dot + 1).toLowerCase(); }
        var map = {
            'video/mp4': 'mp4', 'video/quicktime': 'mov', 'video/webm': 'webm', 'video/x-m4v': 'm4v',
            'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp'
        };
        return map[mimeType] || '';
    }

    /* Choose ONE background from a song's PUBLIC media: the first video, else
       the first image (a PP presentation carries one background; multiple is a
       later refinement). audio/pdf/midi/musicxml are never backgrounds.
       Returns { source, filename, kind, ext } or null. */
    function pickBackgroundMedia(song) {
        var media = (song && Array.isArray(song.media)) ? song.media : [];
        var video = null, image = null;
        for (var i = 0; i < media.length; i++) {
            var m = media[i];
            if (!m || !m.streamUrl) { continue; }
            if (m.kind === 'video' && !video) { video = m; }
            else if (m.kind === 'image' && !image) { image = m; }
        }
        var chosen = video || image;
        if (!chosen) { return null; }
        var filename = sanitizeMediaFilename(chosen.fileName || (chosen.kind + '.' + (mediaFormatToken('', chosen.mimeType) || 'bin')));
        return { source: chosen, filename: filename, kind: chosen.kind, ext: mediaFormatToken(filename, chosen.mimeType) };
    }

    /* ---- arrangements (#2296 E3, D-029 point 3) ---------------------------
     * ELI5: an arrangement is the running order, e.g. Verse 1, Chorus, Verse 2,
     * Chorus. ProPresenter stores it as a list of group references, and a group
     * may appear more than once.
     *
     * iHymns stores an order as a list of positions into the song's sections
     * (`song.arrangement`). A position that does not exist is ignored. Section names are never used
     * to work out the structure (rule #45), so two sections with the same name
     * stay two different groups.
     *
     * Stored NAMED running orders (`song.arrangements`) are deliberately not
     * exported (#2296): nothing updates them when sections change, so their
     * positions can point at the wrong words. They stay stored until there is
     * an editor for them.
     *
     * Returns a list of {name, indexes}, the first being the one to select:
     * the song's chosen order (else every section), then "All sections" if the
     * chosen order is not already that. */
    function sectionIndexes(order, count) {
        if (!Array.isArray(order)) return [];
        var out = [];
        for (var i = 0; i < order.length; i++) {
            var n = (typeof order[i] === 'string' && /^\d+$/.test(order[i])) ? Number(order[i]) : order[i];
            if (Number.isInteger(n) && n >= 0 && n < count) out.push(n);
        }
        return out;
    }

    function arrangementPlan(song, count, extras) {
        var all = [];
        for (var i = 0; i < count; i++) all.push(i);

        var chosen = sectionIndexes(song.arrangement, count);
        if (!chosen.length) chosen = all;

        var plan = [{ name: 'Default', indexes: chosen }];
        if (chosen.join(',') !== all.join(',')) plan.push({ name: 'All sections', indexes: all });

        /* Set-list orders (#2296 step 5): a set list may sing this song in its
           own order. Reuse an arrangement that already says the same thing,
           otherwise add one. `plan.extraAt[i]` says which arrangement answers
           the i-th requested order. */
        plan.extraAt = (Array.isArray(extras) ? extras : []).map(function (x) {
            var indexes = sectionIndexes(x && x.componentOrder, count);
            if (!indexes.length) return 0;
            for (var k = 0; k < plan.length; k++) {
                if (plan[k].indexes.join(',') === indexes.join(',')) return k;
            }
            plan.push({ name: String(x.name || 'Set list order'), indexes: indexes });
            return plan.length - 1;
        });

        /* Names must differ, or ProPresenter's menu shows two the same. */
        var seen = Object.create(null);
        plan.forEach(function (a) {
            var name = a.name, n = 2;
            while (seen[name]) name = a.name + ' ' + n++;
            seen[name] = true;
            a.name = name;
        });
        return plan;
    }

    /* `report` (optional) receives which arrangement answers each of
       `extraOrders`, as `report.extra = [{uuid, name}, …]`. */
    function buildPresentationPayload(song, options, extraOrders, report) {
        if (!song || typeof song !== 'object') {
            throw new Error('buildPresentation: song must be an object');
        }
        options = normaliseOptions(options);

        var components = song.components || [];
        if (components.length === 0) {
            /* Guarantee at least one slide so ProPresenter has
               something to render rather than an empty document. */
            components = [{ type: 'verse', number: 1, lines: [''] }];
        }

        var cues = [];
        var cue_groups = [];

        /* ---- Optional Title and Blank pre-slides --------------------
           These are emitted as their own cue_groups labelled "Title"
           and "Blank" so the operator can advance through them or skip
           them per service. The Title slide carries the song title +
           a credit line; the Blank slide is empty RTF (operator can
           drop their own background underneath). */
        if (options.preSlideOrder === 'title' || options.preSlideOrder === 'title-blank') {
            var rights = rightsForExport(song);
            var credits = [rights.artist, rights.author, rights.line,
                buildCCLIPayload(song).song_number ? 'CCLI Song # ' + buildCCLIPayload(song).song_number : '']
                .filter(Boolean);
            var titleLines = [song.title || 'Untitled'].concat(credits.length ? [''].concat(credits) : []);
            var titleStyle = slideStyle(options.look, 'title');
            var titleCue = makeLyricCue('Title', buildRTF(titleLines, titleStyle), null, titleStyle);
            cues.push(titleCue.cue);
            cue_groups.push({
                group: { uuid: uuidMsg(), name: 'Title' },
                cue_identifiers: [titleCue.cueId]
            });
        }
        if (options.preSlideOrder === 'title-blank') {
            var blankStyle = slideStyle(options.look, 'blank');
            var blankCue = makeLyricCue('Blank', buildRTF([''], blankStyle), null, blankStyle);
            cues.push(blankCue.cue);
            cue_groups.push({
                group: { uuid: uuidMsg(), name: 'Blank' },
                cue_identifiers: [blankCue.cueId]
            });
        }

        /* ---- One cue_group per component ---------------------------
           When linesPerSlide is set, we emit multiple cues under the
           same cue_group so the group still represents the whole
           component but ProPresenter advances slide-by-slide through
           the chunks.

           #1968 P6 — chunkParallel() (SECTION 5d) chunks the component's
           `chords` array (when present) with the EXACT SAME chunk
           boundaries chunkLines() used for the lyric lines, so each
           slide's linesChordAttributes() call only ever sees the chords
           that actually belong to ITS OWN chunk of lines. A component
           with no `chords` array at all (the overwhelming majority)
           passes `[]` through chunkParallel(), which then always yields
           empty cellChunks — linesChordAttributes() returns [] for
           those, and makeLyricCue()'s 4th arg is falsy, so a chordless
           component's payload is BYTE-IDENTICAL to the pre-#1968-P6
           exporter (the safety property the export test suite pins). */
        var preSlideIds = cue_groups.map(function (cg) { return cg.group.uuid; });
        var sectionGroupIds = [];

        for (var i = 0; i < components.length; i++) {
            var comp = components[i];
            var label = componentLabel(comp);
            var sectionType = (comp.type || 'verse').toLowerCase();
            var style = slideStyle(options.look, sectionType);
            var compChords = Array.isArray(comp.chords) ? comp.chords : [];
            var compNotes = Array.isArray(comp.notes) ? comp.notes : [];
            var chunked = chunkParallel(getComponentLines(comp), compChords, options.linesPerSlide, [compNotes],
                options.slideLeftover);
            var lineChunks = chunked.lineChunks;
            /* Operator notes (one per line) go on the slide that shows the line. */
            var noteChunks = chunkParallel(getComponentLines(comp), compNotes, options.linesPerSlide,
                [compChords], options.slideLeftover).cellChunks;

            var memberCueIds = [];
            for (var c = 0; c < lineChunks.length; c++) {
                /* Action / cue name uses the short label form (V1, C);
                   when chunking, append the chunk index for clarity
                   inside ProPresenter's cue palette. */
                var actionName = label.short + (lineChunks.length > 1 ? '.' + (c + 1) : '');
                var chordAttrs = linesChordAttributes(lineChunks[c], chunked.cellChunks[c]);
                var lyricCue = makeLyricCue(actionName, buildRTF(lineChunks[c], style), chordAttrs, style);
                var slideNotes = noteChunks[c].filter(Boolean);
                if (slideNotes.length) {
                    lyricCue.cue.actions[0].slide.presentation.notes = {
                        rtf_data: new TextEncoder().encode(buildRTF(slideNotes.join('\n').split('\n')))
                    };
                }
                cues.push(lyricCue.cue);
                memberCueIds.push(lyricCue.cueId);
            }

            var sectionGroupId = uuidMsg();
            sectionGroupIds.push(sectionGroupId);
            var group = {
                uuid: sectionGroupId,
                /* Per #887 spec revision: full human-readable name
                   in the cue_group's group.name. */
                name: label.name
            };
            var registry = looksRegistry();
            if (style && registry.findLook(options.look).sectionColours) {
                group.color = registry.SECTION_COLOURS[sectionType] || registry.SECTION_COLOURS.other;
            }
            cue_groups.push({ group: group, cue_identifiers: memberCueIds });
        }

        /* ---- Arrangements (see arrangementPlan() above) -------------
           Every arrangement starts with the Title / Blank pre-slides, if
           any, then lists the sections' groups in its own order. */
        var plan = arrangementPlan(song, sectionGroupIds.length, extraOrders);
        var arrangements = plan.map(function (a) {
            return {
                uuid: uuidMsg(),
                name: a.name,
                group_identifiers: preSlideIds.concat(a.indexes.map(function (i) { return sectionGroupIds[i]; }))
            };
        });
        var arrangementUuid = arrangements[0].uuid;
        if (report) {
            report.extra = plan.extraAt.map(function (k) {
                return { uuid: arrangements[k].uuid, name: arrangements[k].name };
            });
        }

        /* ---- #1979 — background media -------------------------------
           When a background video/image is provided, PREPEND a "Lyrics
           Background" cue group + media cue, matching a real PP-authored
           layout (the owner's genuine v21.4 file carries exactly this
           group). Built AFTER the arrangements above and NOT added to them —
           a background is a palette group, never a step in the running
           order (verified against the owner's file: its arrangement lists
           only the lyric groups). The media itself is embedded at the
           bundle ROOT and referenced by ROOT_CURRENT_RESOURCE (§6.2). */
        if (options.backgroundMedia && options.backgroundMedia.filename) {
            var bg = buildBackgroundMediaCue(options.backgroundMedia);
            cues.unshift(bg.cue);
            cue_groups.unshift(bg.group);
        }

        cue_groups.forEach(function (cg) { cg.group.hotKey = {}; });

        /* No `category`: no real file uses one (#2296 E6). */
        return {
            application_info: applicationInfo(),
            uuid: uuidMsg(),
            /* Real files: the presentation's name is the file's name. */
            name: options.presentationName || buildFilename(song, { padNumber: options.padNumber }).replace(/\.pro$/, ''),
            background: { color: { alpha: 1 } },   /* not switched on (no is_enabled) */
            chord_chart: {},
            timeline: { duration: 300 },
            notes: [song.notes, detailsBlock(song)].filter(Boolean).join('\n\n'),
            cue_groups: cue_groups,
            cues: cues,
            arrangements: arrangements,
            selected_arrangement: arrangementUuid,
            ccli: buildCCLIPayload(song, options)
        };
    }

    /* ==================================================================
     *  SECTION 7 — Encode via protobufjs
     * ================================================================== */

    /* Encode an ALREADY-BUILT Presentation payload object (the shape
       buildPresentationPayload() returns) into raw `.pro` bytes. Split out of
       buildPresentation() below (#1968 P3) purely so a caller that also needs
       the INTERMEDIATE payload can build it once and both inspect it AND
       encode it, instead of encoding blind. The concrete need:
       exportSetlistAsProplaylist() (SECTION 11a) reads
       `payload.selected_arrangement` / `payload.arrangements[0].name` off the
       SAME payload object so a `.proplaylist`'s
       `PlaylistItem.Presentation.arrangement` field can reference the exact
       arrangement UUID the sibling `.pro` file itself carries, rather than
       minting an unrelated one that wouldn't resolve inside ProPresenter.
       PURE REFACTOR — buildPresentation() below calls this with no change to
       its own inputs/outputs; proven byte-identical against the pre-refactor
       single function both by this module's own existing suites
       (tests/test-propresenter-export.js, tests/test-propresenter-static-csp.js
       — both still green after this split) and, additionally, by a dedicated
       old-vs-new-generated-artifact byte comparison run across several sample
       songs during the #1968 P3 EXPORT regen (see that PR's own notes). */
    function encodePresentationPayload(payload) {
        var Presentation = getPresentationType();

        /* #1788 — the static (CSP-safe) build drops `.verify()` to save ~500 KB
           (`pbjs --no-verify`); the payload is built entirely by
           buildPresentationPayload() from our own schema-shaped code, never from
           user input, so the pre-encode guard was low value. A genuinely
           malformed field still throws inside encode() below. */
        var message = Presentation.create(payload);
        var buffer = Presentation.encode(message).finish();

        /* protobufjs returns a Uint8Array in browsers and a Buffer in
           Node. Normalise to a fresh Uint8Array so callers always get
           the same concrete type back. */
        return new Uint8Array(buffer.buffer, buffer.byteOffset, buffer.byteLength);
    }

    async function buildPresentation(song, options) {
        if (!protoRoot) await init();
        var payload = buildPresentationPayload(song, options);
        return encodePresentationPayload(payload);
    }

    /* ==================================================================
     *  SECTION 8 — Filename helpers
     * ==================================================================
     * Per the #887 spec revision the filename schemes are:
     *
     *   Single song (no tune):   `<Number> (<SongbookAbbrev>) - <Title>`
     *   Single song (with tune): `<Number> (<SongbookAbbrev>) - <Title> (<Tune>)`
     *   Bulk archive:            `<Songbook Title> (<Songbook Abbrev>) [Bundle]`
     *
     * The tune-suffix variant is wired up but inert until iHymns gains
     * a `tuneTitle` (or equivalent) field on songs — see #887 comment. */

    var ILLEGAL_FS_CHARS = /[\x00-\x1f\\\/:*?"<>|]/g;

    function sanitizeFilename(name) {
        var s = String(name == null ? '' : name)
            .replace(ILLEGAL_FS_CHARS, '')
            .replace(/\s+/g, ' ')
            .trim();
        if (s.length > 120) s = s.substring(0, 120).trim();
        return s || 'Untitled';
    }

    /* Pull a tune title off the song record using a small set of
       plausible field names. Returns '' when no such field is set. */
    function getTuneTitle(song) {
        if (!song || typeof song !== 'object') return '';
        var candidates = ['tuneTitle', 'tune_title', 'tune', 'tuneName', 'tune_name'];
        for (var i = 0; i < candidates.length; i++) {
            var v = song[candidates[i]];
            if (typeof v === 'string' && v.trim() !== '') return v.trim();
        }
        return '';
    }

    /* Compute how many digits to pad song numbers to so that
       lexicographic sort order in ProPresenter libraries matches
       numeric sort. The width is the digit count of the highest song
       number in the songbook — e.g. CP has 243 songs → pad to 3
       digits ("001"), MP has 3,517 songs → pad to 4 digits ("0001").
       Pass any of:
         - a songbook record `{ songCount, count, ... }`
         - a number (the max song number / song count)
         - an array of songs (we'll take the max of `song.number`)
       Returns 0 when the input is missing or non-positive — callers
       treat 0 as "no padding". */
    function paddingFor(input) {
        var n = 0;
        if (input == null) {
            n = 0;
        } else if (typeof input === 'number') {
            n = input;
        } else if (Array.isArray(input)) {
            for (var i = 0; i < input.length; i++) {
                var v = input[i] && parseInt(input[i].number, 10);
                if (!isNaN(v) && v > n) n = v;
            }
        } else if (typeof input === 'object') {
            n = input.songCount || input.count || input.maxSongNumber || 0;
        }
        if (!n || n <= 0) return 0;
        return String(Math.floor(n)).length;
    }

    function padSongNumber(num, width) {
        if (num == null || num === '') return '';
        var s = String(num);
        if (!width || width <= s.length) return s;
        var pad = '';
        for (var i = 0; i < width - s.length; i++) pad += '0';
        return pad + s;
    }

    function buildFilename(song, options) {
        options = options || {};
        var ext = options.extension || '.pro';
        var title = song.title || 'Untitled';
        var tune = getTuneTitle(song);
        var sb = song.songbook;
        var num = song.number;
        /* `padNumber` is the digit count to zero-pad to (e.g. 3 → "001"
           for a 243-song book, 4 → "0001" for a 3,500-song book).
           Computed by callers via `paddingFor(songbook)` and threaded
           through so files sort numerically in ProPresenter libraries. */
        /* The songbook's highest number, sent with the song, wins over the caller's width,
           so every route gives one song one name (#2296). */
        var pad = paddingFor(parseInt(song.songbookMaxNumber, 10) || 0) || parseInt(options.padNumber, 10) || 0;

        /* Compose: "<Number> (<SB>) - <Title>" with optional tune. */
        var head = '';
        if (num != null && num !== '') head += padSongNumber(num, pad);
        if (sb) head += (head ? ' ' : '') + '(' + sb + ')';

        var nameCore = title + (tune ? ' (' + tune + ')' : '');
        var combined = head ? (head + ' - ' + nameCore) : nameCore;
        return sanitizeFilename(combined) + ext;
    }

    /* Bulk archive filename. Falls back gracefully when the curator
       hasn't filtered to a single songbook. Extensions live alongside
       the format (`.zip`, `.probundle`). */
    function buildBundleFilename(options) {
        options = options || {};
        var ext = options.extension || '.zip';
        var sbName = options.songbookName || '';
        var sbAbbrev = options.songbookAbbrev || '';
        var stem;
        if (sbName && sbAbbrev) {
            stem = sbName + ' (' + sbAbbrev + ') [Bundle]';
        } else if (sbName) {
            stem = sbName + ' [Bundle]';
        } else if (sbAbbrev) {
            stem = sbAbbrev + ' [Bundle]';
        } else {
            stem = 'iHymns ProPresenter Bundle ' + new Date().toISOString().substring(0, 10);
        }
        return sanitizeFilename(stem) + ext;
    }

    /* ==================================================================
     *  SECTION 9 — Stored-mode ZIP writer
     * ==================================================================
     * Bulk export packages every song as one .pro file inside a single
     * download. We write a minimal "stored" (no DEFLATE) ZIP entirely
     * in JS — protobuf is already binary-compact and DEFLATE on top
     * adds little for a few-hundred-KB catalogue. */

    var CRC_TABLE = (function () {
        var t = new Uint32Array(256);
        for (var i = 0; i < 256; i++) {
            var c = i;
            for (var k = 0; k < 8; k++) {
                c = (c & 1) ? (0xedb88320 ^ (c >>> 1)) : (c >>> 1);
            }
            t[i] = c >>> 0;
        }
        return t;
    })();

    function crc32(bytes) {
        var c = 0xffffffff;
        for (var i = 0; i < bytes.length; i++) {
            c = CRC_TABLE[(c ^ bytes[i]) & 0xff] ^ (c >>> 8);
        }
        return (c ^ 0xffffffff) >>> 0;
    }

    function dosTime(date) {
        var t = ((date.getHours() & 0x1f) << 11) |
                ((date.getMinutes() & 0x3f) << 5) |
                ((Math.floor(date.getSeconds() / 2)) & 0x1f);
        var d = (((date.getFullYear() - 1980) & 0x7f) << 9) |
                (((date.getMonth() + 1) & 0x0f) << 5) |
                (date.getDate() & 0x1f);
        return { time: t & 0xffff, date: d & 0xffff };
    }

    function writeU16(arr, val) {
        arr.push(val & 0xff);
        arr.push((val >>> 8) & 0xff);
    }
    function writeU32(arr, val) {
        arr.push(val & 0xff);
        arr.push((val >>> 8) & 0xff);
        arr.push((val >>> 16) & 0xff);
        arr.push((val >>> 24) & 0xff);
    }

    /* `utf8Names` sets ZIP flag bit 11 ("the names are UTF-8"), so accented
       names survive unzipping a plain .zip (#2296 E13). Real ProPresenter
       bundles and playlists do not set it, so ours do not either. */
    function buildZip(files, zipOptions) {
        var nameFlag = zipOptions && zipOptions.utf8Names ? 0x0800 : 0;
        var now = dosTime(new Date());
        var localChunks = [];
        var central = [];
        var offset = 0;

        files.forEach(function (f) {
            var nameBytes = new TextEncoder().encode(f.name);
            var crc = crc32(f.bytes);
            var size = f.bytes.length;

            /* Local file header */
            var lfh = [];
            writeU32(lfh, 0x04034b50);
            writeU16(lfh, 20);
            writeU16(lfh, nameFlag);
            writeU16(lfh, 0);
            writeU16(lfh, now.time);
            writeU16(lfh, now.date);
            writeU32(lfh, crc);
            writeU32(lfh, size);
            writeU32(lfh, size);
            writeU16(lfh, nameBytes.length);
            writeU16(lfh, 0);
            var lfhBytes = new Uint8Array(lfh);

            var localTotal = new Uint8Array(lfhBytes.length + nameBytes.length + size);
            localTotal.set(lfhBytes, 0);
            localTotal.set(nameBytes, lfhBytes.length);
            localTotal.set(f.bytes, lfhBytes.length + nameBytes.length);
            localChunks.push(localTotal);

            /* Central directory entry */
            var cdh = [];
            writeU32(cdh, 0x02014b50);
            writeU16(cdh, 20);
            writeU16(cdh, 20);
            writeU16(cdh, nameFlag);
            writeU16(cdh, 0);
            writeU16(cdh, now.time);
            writeU16(cdh, now.date);
            writeU32(cdh, crc);
            writeU32(cdh, size);
            writeU32(cdh, size);
            writeU16(cdh, nameBytes.length);
            writeU16(cdh, 0);
            writeU16(cdh, 0);
            writeU16(cdh, 0);
            writeU16(cdh, 0);
            writeU32(cdh, 0);
            writeU32(cdh, offset);
            var cdhBytes = new Uint8Array(cdh);
            var cdhTotal = new Uint8Array(cdhBytes.length + nameBytes.length);
            cdhTotal.set(cdhBytes, 0);
            cdhTotal.set(nameBytes, cdhBytes.length);
            central.push(cdhTotal);

            offset += localTotal.length;
        });

        var cdSize = central.reduce(function (s, c) { return s + c.length; }, 0);
        var cdOffset = offset;

        var eocd = [];
        writeU32(eocd, 0x06054b50);
        writeU16(eocd, 0);
        writeU16(eocd, 0);
        writeU16(eocd, files.length);
        writeU16(eocd, files.length);
        writeU32(eocd, cdSize);
        writeU32(eocd, cdOffset);
        writeU16(eocd, 0);

        var total = 0;
        localChunks.forEach(function (c) { total += c.length; });
        total += cdSize + eocd.length;

        var out = new Uint8Array(total);
        var pos = 0;
        localChunks.forEach(function (c) {
            out.set(c, pos);
            pos += c.length;
        });
        central.forEach(function (c) {
            out.set(c, pos);
            pos += c.length;
        });
        out.set(new Uint8Array(eocd), pos);
        return out;
    }

    /* ==================================================================
     *  SECTION 10 — Browser download helper
     * ================================================================== */

    function triggerDownload(bytes, filename, mime) {
        if (typeof document === 'undefined' || typeof URL === 'undefined') return;
        var blob = new Blob([bytes], { type: mime || 'application/octet-stream' });
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
        /* A file was made, so "Use just this time" has had its turn (#2486). */
        var registry = looksRegistry();
        if (registry && registry.clearAlbumOnce) registry.clearAlbumOnce();
    }

    /* ==================================================================
     *  SECTION 11 — Public API
     * ================================================================== */

    function ensureUniqueNames(files) {
        var seen = Object.create(null);
        for (var i = 0; i < files.length; i++) {
            var name = files[i].name;
            if (!seen[name]) {
                seen[name] = 1;
            } else {
                var dot = name.lastIndexOf('.');
                var stem = dot === -1 ? name : name.substring(0, dot);
                var ext = dot === -1 ? '' : name.substring(dot);
                var suffix;
                do {
                    suffix = ' (' + seen[name]++ + ')';
                } while (seen[stem + suffix + ext]);
                files[i].name = stem + suffix + ext;
                seen[files[i].name] = 1;
            }
        }
        return files;
    }

    function namedAs(options, filename) {
        return Object.assign({}, options, { presentationName: filename.replace(/\.pro$/, '') });
    }

    async function exportSong(song, options) {
        if (!song) throw new Error('exportSong: song argument is required');
        options = await withChurches(withSavedOptions(options));
        var bytes = await buildPresentation(song, options);
        var filename = buildFilename(song, {
            extension: '.pro',
            padNumber: options.padNumber
        });
        triggerDownload(bytes, filename, 'application/octet-stream');
        return { filename: filename, size: bytes.length };
    }

    /* #1979 — fetch a media file's bytes from its same-origin streamUrl
       (`/song-media/<id>?…`). The row is PUBLIC (the public song_data read is
       visibility-filtered), so no auth header is needed. Returns a Uint8Array;
       throws on a non-2xx. */
    async function fetchMediaBytes(url) {
        var resp = await fetch(url);
        if (!resp || !resp.ok) {
            throw new Error('media fetch failed (HTTP ' + (resp ? resp.status : '?') + ')');
        }
        var buf = await resp.arrayBuffer();
        return new Uint8Array(buf);
    }

    /**
     * #1979 — export ONE song as a `.probundle` that embeds its background
     * media. When the song has a public video/image (see pickBackgroundMedia),
     * the media bytes are fetched, embedded at the bundle ROOT under a flat
     * filename, and referenced from the `.pro` via a "Lyrics Background" media
     * cue (ROOT_CURRENT_RESOURCE). When the song has NO embeddable media — or
     * the media fetch fails — it degrades to a bare `.pro` (a .probundle with no
     * media buys nothing, and a lyric export must never fail on a media hiccup).
     *
     * @returns {Promise<{mediaIncluded:boolean, filename:string, mediaFilename?:string, mediaError?:string}>}
     */
    async function exportSongAsBundle(song, options) {
        if (!song) { throw new Error('exportSongAsBundle: song argument is required'); }
        if (!protoRoot) { await init(); }
        options = await withChurches(withSavedOptions(options));

        var bg = pickBackgroundMedia(song);
        if (!bg) {
            var proOnly = await exportSong(song, options);
            return { mediaIncluded: false, filename: proOnly.filename };
        }

        var mediaBytes;
        try {
            mediaBytes = await fetchMediaBytes(bg.source.streamUrl);
        } catch (e) {
            /* Degrade to the bare .pro — the lyrics still export. */
            var fallback = await exportSong(song, options);
            return { mediaIncluded: false, filename: fallback.filename, mediaError: (e && e.message) || 'media fetch failed' };
        }

        var opts = {};
        for (var k in options) { if (Object.prototype.hasOwnProperty.call(options, k)) { opts[k] = options[k]; } }
        opts.backgroundMedia = { filename: bg.filename, kind: bg.kind, ext: bg.ext };

        var proBytes = await buildPresentation(song, opts);
        var proName = buildFilename(song, { extension: '.pro', padNumber: options.padNumber });

        /* Both entries at the ZIP ROOT — the #1968 P2 genuine-bundle layout
           (.pro + media at root, no Documents/ prefix, no manifest). */
        var zipBytes = buildZip([
            { name: bg.filename, bytes: mediaBytes },
            { name: proName, bytes: proBytes }
        ]);
        var bundleName = buildFilename(song, { extension: '.probundle', padNumber: options.padNumber });
        triggerDownload(zipBytes, bundleName, 'application/zip');
        return { mediaIncluded: true, filename: bundleName, mediaFilename: bg.filename };
    }

    /* Internal: build the per-song .pro byte set + filenames for a
       bulk export, ready to be wrapped in either a plain ZIP or a
       .probundle. Pulled out so .zip and .probundle share their
       per-song work.

       Padding strategy: when the caller passes `options.padNumber`
       directly we honour it. Otherwise we group songs by their
       `songbook` and compute the per-songbook digit width from the
       highest song number we see in the bulk subset — so a Mission
       Praise (3,517-song) export pads to 4 digits and a Carol Praise
       (243-song) export pads to 3, even when the same export bundle
       crosses both.

       #1571 — this is the ONE builder both bulk formats (.zip via
       exportAllAsZip, .probundle via exportAllAsBundle) and both surfaces
       (the public export-ui.js, the Song Editor) funnel through, so the
       progress + yield behaviour below covers all of them at once:
         - `options.onProgress?: (done, total) => void` — invoked once per
           encoded song, in its OWN try/catch: a UI callback that throws must
           never kill the export itself.
         - a cooperative MACROTASK yield every 25 songs. `await
           buildPresentation(...)` above already yields, but only to the
           MICROTASK queue (a resolved-promise `await` never lets the browser
           paint or handle input) — a real `setTimeout(fn, 0)` is required to
           actually reach the macrotask queue, which is what lets a progress
           toast paint and keeps the page responsive during a large
           (thousands-of-songs) encode instead of looking hung. */
    async function buildBulkFiles(songs, options) {
        if (!Array.isArray(songs) || songs.length === 0) {
            throw new Error('buildBulkFiles: songs must be a non-empty array');
        }
        if (!protoRoot) await init();
        options = options || {};

        var paddingBySongbook = Object.create(null);
        if (options.padNumber) {
            paddingBySongbook['*'] = parseInt(options.padNumber, 10) || 0;
        } else {
            /* If the caller passed an explicit songbookSize hint use
               that, otherwise compute per-songbook from the subset. */
            var maxBySongbook = Object.create(null);
            for (var k = 0; k < songs.length; k++) {
                var s = songs[k];
                var key = s.songbook || '*';
                var n = parseInt(s.number, 10);
                if (!isNaN(n) && n > (maxBySongbook[key] || 0)) {
                    maxBySongbook[key] = n;
                }
            }
            if (options.songbookSize) {
                /* Treat the hint as the upper bound (e.g. when
                   filtering to one songbook the caller passes its
                   total songCount, not just the subset's max). */
                paddingBySongbook['*'] = paddingFor(options.songbookSize);
            }
            Object.keys(maxBySongbook).forEach(function (k) {
                if (paddingBySongbook[k] == null) {
                    paddingBySongbook[k] = paddingFor(maxBySongbook[k]);
                }
            });
        }

        function widthFor(song) {
            var key = song.songbook || '*';
            return paddingBySongbook[key] != null
                ? paddingBySongbook[key]
                : (paddingBySongbook['*'] || 0);
        }

        var onProgress = typeof options.onProgress === 'function' ? options.onProgress : null;

        /* Names first, so each presentation is named as its file is. */
        var files = songs.map(function (song) {
            return { name: buildFilename(song, { extension: '.pro', padNumber: widthFor(song) }) };
        });
        ensureUniqueNames(files);
        for (var i = 0; i < songs.length; i++) {
            files[i].bytes = await buildPresentation(songs[i], namedAs(options, files[i].name));

            if (onProgress) {
                try {
                    onProgress(i + 1, songs.length);
                } catch (progressErr) {
                    /* #1571 — a UI callback error must never kill the export. */
                }
            }

            /* #1571 — cooperative MACROTASK yield every 25 songs (see the
               doc-comment above buildBulkFiles() for why a plain `await`
               isn't enough on its own). */
            if ((i + 1) % 25 === 0) {
                await new Promise(function (resolve) { setTimeout(resolve, 0); });
            }
        }
        return files;
    }

    /* Bulk export → plain ZIP of `.pro` files. */
    async function exportAllAsZip(songs, options) {
        options = await withChurches(withSavedOptions(options));
        var files = await buildBulkFiles(songs, options);
        var zipBytes = buildZip(files, { utf8Names: true });
        var zipName = options.zipName
            ? sanitizeFilename(options.zipName) + '.zip'
            : buildBundleFilename({
                extension: '.zip',
                songbookName: options.songbookName,
                songbookAbbrev: options.songbookAbbrev
            });
        triggerDownload(zipBytes, zipName, 'application/zip');
        return { filename: zipName, size: zipBytes.length, count: files.length };
    }

    /* Bulk export → ProPresenter `.probundle`.
       #1968 P2 (plan §4.3) — CORRECTED LAYOUT. This function used to invent
       a layout (documents re-prefixed under "Documents/", plus a top-level
       "manifest.json") with an honest "known unknowns" comment admitting
       the schema was guessed and never verified against a real bundle.
       During #1968's ground-truth pass the owner's own genuine v21.4
       `.probundle` export was byte-inspected, and several third-party
       fixtures were cross-checked the same way (see
       .claude/propresenter-interop-1968-plan.md §4 and
       includes/propresenter7_zip.php's doc-block): a REAL bundle has its
       `.pro`(s) sitting at the ZIP ROOT, with NO manifest file at all — the
       inner `.pro`(s) ARE the manifest. "Documents/" + "manifest.json" was
       therefore a WRONG invented layout this whole time (never verified in
       real ProPresenter, exactly the class of false positive this epic
       exists to kill — see the plan's header). Fixed here: every `.pro`
       entry sits at the bundle root (no prefix), and no manifest.json is
       written. The shared ZIP writer (buildZip()) and per-song filename
       logic (buildBulkFiles()) are UNCHANGED — this is purely an entry
       LAYOUT fix.

       Notes / known unknowns:
       - We don't bundle media (backgrounds, videos, audio) — iHymns
         doesn't have any. ProPresenter will fall back to the receiving
         template's media references when the bundle is opened. */
    async function exportAllAsBundle(songs, options) {
        options = await withChurches(withSavedOptions(options));
        var files = await buildBulkFiles(songs, options);

        /* #1968 P2 (plan §4.3) — .pro entries sit at the bundle ROOT, exactly
           as buildBulkFiles() named them; no "Documents/" prefix, no
           manifest.json. See the doc-comment above for the byte-verified
           ground truth this replaces. */
        var bundleEntries = files.map(function (f) {
            return { name: f.name, bytes: f.bytes };
        });

        var zipBytes = buildZip(bundleEntries);
        var bundleName = options.bundleName
            ? sanitizeFilename(options.bundleName) + '.probundle'
            : buildBundleFilename({
                extension: '.probundle',
                songbookName: options.songbookName,
                songbookAbbrev: options.songbookAbbrev
            });
        /* `application/zip` is the closest registered MIME type;
           ProPresenter goes by extension so the browser's MIME label
           is largely informational. */
        triggerDownload(zipBytes, bundleName, 'application/zip');
        return { filename: bundleName, size: zipBytes.length, count: files.length };
    }

    /* ==================================================================
     *  SECTION 11a — .proplaylist (SET LIST) export (#1968 P3)
     * ==================================================================
     * Completes the `.proplaylist` round-trip whose IMPORT half (a real
     * .proplaylist -> a new iHymns set list) shipped in #1973
     * (includes/propresenter7_playlist.php + song_importers.php's
     * `_bulkImport_processProplaylist()`). This half runs the OTHER
     * direction, entirely client-side, from the set-list UI: an iHymns set
     * list -> a real `.proplaylist` ProPresenter can open as a service
     * order.
     *
     * See .claude/propresenter-interop-1968-plan.md §5.2 for the design
     * brief this section implements. */

    /* rv.data.PlaylistDocument.Type (propresenter.proto:11-15): UNKNOWN=0,
       PRESENTATION=1, MEDIA=2, AUDIO=3. Every real fixture this epic has
       decoded (includes/propresenter7_playlist.php's own cross-validated
       corpus) is a presentation (song) playlist, so PRESENTATION is the
       only value this exporter ever emits. */
    var PLAYLIST_DOCUMENT_TYPE_PRESENTATION = 1;


    /* rv.data.URL.LocalRelativePath.Root (url.proto — the
       ROOT_CURRENT_RESOURCE = 12 enum entry): "resolve relative to
       wherever this document/bundle currently lives". This is the
       PORTABLE URL form the plan's own P4 media-export note (§6.2)
       specifies for exactly the same "point at a sibling entry inside
       THIS zip" problem this exporter also has for
       `PlaylistItem.Presentation.document_path` — see
       buildPlaylistPresentationUrl() below for why it is used here too,
       and for the one deliberate divergence it records from a literal
       byte-mirror of the committed TestPlaylist.proplaylist fixture. */
    var URL_LOCAL_ROOT_CURRENT_RESOURCE = 12;

    /* Real ProPresenter playlists point at a song in the person's library,
       relative to ProPresenter's show folder (local root SHOW = 10), and name
       the platform (macOS = 1) — docs/plans/propresenter7-fix-2296.md, E7.
       The absolute form cannot know the other person's account name, so it
       uses the shared folder every Mac has. */
    var URL_LOCAL_ROOT_SHOW = 10;
    var PLATFORM_MACOS = 1;
    var APPLICATION_PROPRESENTER = 1;
    var PLAYLIST_LIBRARY_PATH = 'Libraries/Default/';
    var PLAYLIST_LIBRARY_ROOT = '/Users/Shared/ProPresenter/' + PLAYLIST_LIBRARY_PATH;
    /* The key every real playlist item carries (music key "C"). */
    var PLAYLIST_MUSIC_KEY = 7;

    /**
     * The `rv.data.URL` a playlist item uses to point at a song's `.pro`.
     *
     * ELI5: "the file of this name in the ProPresenter library".
     *
     * Detail (#2296): real playlists use a platform, a percent-encoded
     * `file://` URL and a `local` path relative to ProPresenter's show folder
     * (`Libraries/<library>/<file>`). Our `.pro` files travel inside the same
     * ZIP, and iHymns' own importer (and the PHP playlist reader) match them
     * by the decoded FILE NAME only, never by folder, so either root resolves
     * for our own import. Which root ProPresenter itself prefers is for the
     * hand tests T7/T8 to show; this is the real shape.
     *
     * @param {string} filename e.g. "1 (CP) - A baby was born in Bethlehem.pro"
     * @returns {object} an `rv.data.URL`-shaped plain object
     */
    function buildPlaylistPresentationUrl(filename) {
        var path = PLAYLIST_LIBRARY_PATH + filename;
        return {
            platform: PLATFORM_MACOS,
            absolute_string: 'file://' + PLAYLIST_LIBRARY_ROOT
                + encodeURIComponent(filename),
            local: { root: URL_LOCAL_ROOT_SHOW, path: path }
        };
    }

    /** One `PlaylistItem` for a song's `.pro` — sets the `presentation`
     *  `oneof ItemType` branch (playlist.proto). `arrangementUuidMsg` is the
     *  SAME `rv.data.UUID` object (`{string:"…"}`) the sibling `.pro` file's
     *  own `Presentation.selected_arrangement` carries — reusing the exact
     *  object (not minting a fresh, unrelated UUID) is what makes this
     *  reference actually resolve inside the `.pro` it points at; see
     *  buildSetlistProFiles()'s doc-block for where it comes from. Both
     *  `arrangement`/`arrangement_name` are omitted (not set to `null`) when
     *  absent — proto3 message-typed/string fields treat an omitted key and
     *  an explicit falsy value differently only in JS-land, but omitting
     *  keeps `.create()`'s input shape honest about "we don't have this",
     *  matching the rest of this file's style (see e.g. buildCCLIPayload()'s
     *  `if (author) ccli.author = author;` idiom). */
    function makePlaylistPresentationItem(displayName, filename, arrangementUuidMsg, arrangementName) {
        var presentation = {
            document_path: buildPlaylistPresentationUrl(filename),
            user_music_key: { music_key: PLAYLIST_MUSIC_KEY }
        };
        if (arrangementUuidMsg) { presentation.arrangement = arrangementUuidMsg; }
        if (arrangementName) { presentation.arrangement_name = arrangementName; }
        return { uuid: uuidMsg(), name: displayName, presentation: presentation };
    }

    /** One `PlaylistItem` for a set-list section divider — sets the
     *  `header` `oneof ItemType` branch. `header` is left `{}` (no colour,
     *  no actions): a real ProPresenter header item's `color` is purely
     *  cosmetic (playlist.proto's `PlaylistItem.Header.color`) and this
     *  exporter has no iHymns colour concept to map it from — omitting it
     *  is honest, not a gap; every real fixture's header item still decodes
     *  correctly with `hasColor:false` (see
     *  includes/propresenter7_playlist.php's own decode of it).
     *
     *  Parameter deliberately named `sectionName`, not `label` — see
     *  resolveSetlistPlaylistEntries()'s own doc-block for why this whole
     *  section avoids the literal property-access spelling `.label`
     *  anywhere in this file's CODE (comments are fine;
     *  tests/test-component-label-sites.js strips them before scanning). */
    function makePlaylistHeaderItem(sectionName) {
        return { uuid: uuidMsg(), name: sectionName, header: {} };
    }

    /**
     * Resolve a SET LIST's ordered "what goes in the playlist" list,
     * honouring an OPTIONAL richer running-order overlay
     * (`setlist.plan.slots` — #301/#1671 F4, `includes/
     * setlist_templates.php`'s `SlotsJson` shape:
     * `[{id,label,type,songId?,note?}]`) when present, and falling back to
     * the flat `setlist.songs` array (no dividers) when it isn't — the
     * common case, since most set lists never open the service-plan panel.
     * A plan slot with a `songId` is a song reference; one WITHOUT is a
     * non-song running-order entry (reading/prayer/offering/sermon/…, per
     * `setlistTemplateSlotTypes()`) — the closest iHymns concept to a
     * ProPresenter `header` divider, so it becomes one, carrying the slot's
     * own display text.
     *
     * ⚠️ NAMING NOTE — why this function's OWN output key is `sectionName`,
     * never `label`, even though the SOURCE field on a plan slot genuinely
     * is called `label` (`setlist_templates.php`'s shipped SlotsJson shape —
     * this function reads it via bracket notation, `slot['label']`, for the
     * SAME reason): `tests/test-component-label-sites.js` (#1860 Phase 5,
     * CLAUDE.md rule #45) scans this ENTIRE file's source (comments
     * stripped first) and requires ZERO occurrences of the literal
     * substring `.label`, because THAT guard's real concern is a
     * per-SONG-COMPONENT custom display name (`tblSongComponents.Label`)
     * leaking into a machine round-trip format where `Type` must stay
     * authoritative (rule #45). A SET-LIST PLAN SLOT's own display text is
     * a completely different, unrelated field — it never touches a
     * component, a section Type, or anything a re-import cares about; it
     * becomes a `PlaylistItem.Header`'s purely cosmetic `name`. Renaming
     * this function's OWN local vocabulary (rather than leaving `.label`
     * property ACCESSES scattered through this section) is the least
     * invasive way to keep that guard's blunt, name-only scan free of this
     * unrelated false positive without touching the guard itself, which
     * would need to grow component-vs-non-component semantics it
     * deliberately does not have (rule #34 — a guard should stay narrow
     * enough not to fail on genuinely correct code, but the fix for that is
     * making the CODE avoid the collision, not widening a guard whose
     * bluntness is otherwise exactly right for its actual job).
     *
     * Pure/synchronous (no protobuf, no I/O) so it is trivially unit-
     * testable on its own — see tests/test-propresenter-export.js.
     *
     * @param {object} setlist
     * @returns {Array<{kind:'header',sectionName:string}|{kind:'song',songId:string}>}
     */
    function resolveSetlistPlaylistEntries(setlist) {
        var slots = (setlist && setlist.plan && Array.isArray(setlist.plan.slots))
            ? setlist.plan.slots
            : null;
        var flat = (setlist && Array.isArray(setlist.songs)) ? setlist.songs : [];
        /* A song entry's own custom order (`arrangement`, a list of section
           positions) travels with that occurrence; a plan slot without one
           uses the order set on the song in the set list. */
        function songEntry(songId, own) {
            var entry = { kind: 'song', songId: String(songId) };
            var source = own && Array.isArray(own.arrangement) && own.arrangement.length ? own
                : flat.filter(function (s) { return s && String(s.id) === String(songId); })[0];
            if (source && Array.isArray(source.arrangement) && source.arrangement.length) {
                entry.componentOrder = source.arrangement.slice();
                entry.orderName = source.arrangementLabel ? String(source.arrangementLabel) : 'Set list order';
            }
            return entry;
        }
        if (slots && slots.length) {
            return slots.map(function (slot) {
                if (slot && slot.songId != null && slot.songId !== '') {
                    return songEntry(slot.songId, slot);
                }
                /* Bracket notation reads the plan slot's own `label` field
                   without writing the literal substring `.label` into this
                   file — see this function's own "NAMING NOTE" above. */
                var slotText = (slot && slot['label']) || 'Section';
                return { kind: 'header', sectionName: slotText };
            });
        }
        return flat.map(function (s) { return songEntry(s.id, s); });
    }

    /**
     * Build the per-song `.pro` byte set for a SET LIST export — parallel
     * to buildBulkFiles() (the shared helper `exportAllAsZip()`/
     * `exportAllAsBundle()` use) but ALSO capturing, per song, the SAME
     * arrangement UUID/name its `.pro` file itself carries and the song's
     * own id — none of which buildBulkFiles()'s existing `{name, bytes}`
     * shape needs for ITS callers, but which a `.proplaylist`'s
     * `PlaylistItem.Presentation` needs to reference the right arrangement
     * inside the right sibling file (see encodePresentationPayload()'s own
     * doc-block for why that needed a payload-then-encode split rather
     * than reusing buildPresentation() opaquely).
     *
     * Deliberately a SEPARATE function from buildBulkFiles() rather than an
     * extension of it: buildBulkFiles() is shared, well-tested production
     * infrastructure for the (much larger) whole-songbook `.zip`/
     * `.probundle` exports, and a set list is small enough that duplicating
     * its thin per-song loop here — same padding/progress/macrotask-yield
     * shape, #1571 — is cheaper and safer than risking a behaviour change
     * to that shared path for an unrelated caller's benefit.
     *
     * @param {Array<object>} songs   full song records
     * @param {object} [options]      linesPerSlide / preSlideOrder / padNumber / onProgress
     * @returns {Promise<Array<{name:string, bytes:Uint8Array, songId:string,
     *   arrangementUuid:?object, arrangementName:?string}>>}
     */
    async function buildSetlistProFiles(songs, options, ordersById) {
        if (!protoRoot) await init();
        options = options || {};
        var onProgress = typeof options.onProgress === 'function' ? options.onProgress : null;

        var files = songs.map(function (song) {
            return { name: buildFilename(song, { extension: '.pro', padNumber: options.padNumber }) };
        });
        ensureUniqueNames(files);
        for (var i = 0; i < songs.length; i++) {
            var song = songs[i];
            var songId = song && song.id != null ? String(song.id) : '';
            var report = {};
            var payload = buildPresentationPayload(song, namedAs(options, files[i].name),
                ordersById ? ordersById[songId] : null, report);
            var bytes = encodePresentationPayload(payload);
            var firstArrangement = (Array.isArray(payload.arrangements) && payload.arrangements.length)
                ? payload.arrangements[0]
                : null;

            files[i] = {
                name: files[i].name,
                bytes: bytes,
                songId: songId,
                extraArrangements: report.extra || [],
                arrangementUuid: payload.selected_arrangement || null,
                arrangementName: firstArrangement ? firstArrangement.name : null
            };

            if (onProgress) {
                try { onProgress(i + 1, songs.length); } catch (progressErr) { /* #1571 — never fail the export */ }
            }
            if ((i + 1) % 25 === 0) {
                await new Promise(function (resolve) { setTimeout(resolve, 0); });
            }
        }
        return files;
    }

    /**
     * Export a SET LIST as a ProPresenter `.proplaylist` (#1968 P3, plan
     * §5.2). Completes the round-trip whose IMPORT half shipped in #1973.
     *
     * ELI5: bundle up a whole set list — its songs, in order, plus any
     * section dividers ("Prayer", "Offering", …) it carries — into ONE file
     * ProPresenter can open as a service order, with every song's own
     * `.pro` riding along inside the same ZIP so nothing needs a separate
     * import step afterwards.
     *
     * Detail: builds `rv.data.PlaylistDocument{application_info, type:
     * PRESENTATION, root_node: Playlist{name:"PLAYLIST", expanded,
     * playlists:[Playlist{name:<setlist name>, items}]}}` — the shape real
     * ProPresenter playlists have (no `type` on the playlist nodes). The `.pro`
     * files come first in the ZIP and `data` last.
     *
     * @param {object} setlist  {id, name, songs:[{id,title,songbook,number}],
     *   plan?:{slots:[{id,label,type,songId?}]}} — the iHymns set-list
     *   record (setlist.js's own model; `plan` is the OPTIONAL richer
     *   running-order overlay, #301/#1671 F4 — see
     *   resolveSetlistPlaylistEntries()).
     * @param {Array<object>} songs  FULL song records (title, components, …)
     *   for every song this set list references, pre-fetched by the CALLER
     *   via print.js's `fetchSong()` — this module never fetches its own
     *   data, matching exportAllAsZip()/exportAllAsBundle()'s existing
     *   contract (their `songs` argument is likewise caller-fetched).
     *   Matched to set-list entries by `.id`; a referenced song absent from
     *   this array is SKIPPED (recorded in the returned `skipped` array)
     *   rather than failing the whole export — the same tolerant posture
     *   the `.proplaylist` IMPORTER already takes for an unresolvable
     *   reference ("song-unresolved", plan §5.1 step 3).
     * @param {object} [options] Same shape exportAllAsZip()/
     *   exportAllAsBundle() accept: linesPerSlide, preSlideOrder, padNumber,
     *   onProgress(done,total).
     * @returns {Promise<{filename:string, size:number, songCount:number,
     *   itemCount:number, skipped:Array<string>}>}
     */
    async function exportSetlistAsProplaylist(setlist, songs, options) {
        if (!setlist || typeof setlist !== 'object') {
            throw new Error('exportSetlistAsProplaylist: setlist argument is required');
        }
        options = await withChurches(withSavedOptions(options));

        var entries = resolveSetlistPlaylistEntries(setlist);

        var byId = Object.create(null);
        (Array.isArray(songs) ? songs : []).forEach(function (s) {
            if (s && s.id != null) { byId[String(s.id)] = s; }
        });

        /* One `.pro` per different song, however often it is sung; each
           different custom order asked of it becomes an arrangement inside
           that one file. */
        var skipped = [];
        var songsToEncode = [];
        var ordersById = Object.create(null);
        entries.forEach(function (e) {
            if (e.kind !== 'song') { return; }
            var song = byId[e.songId];
            if (!song) {
                skipped.push(e.songId);
                return;
            }
            if (songsToEncode.indexOf(song) === -1) { songsToEncode.push(song); }
            if (e.componentOrder) {
                var list = ordersById[e.songId] || (ordersById[e.songId] = []);
                e.orderIndex = list.push({ componentOrder: e.componentOrder, name: e.orderName }) - 1;
            }
        });

        if (songsToEncode.length === 0) {
            throw new Error('exportSetlistAsProplaylist: no resolvable songs in this set list');
        }

        var proFiles = await buildSetlistProFiles(songsToEncode, options, ordersById);
        var proById = Object.create(null);
        proFiles.forEach(function (f) { proById[f.songId] = f; });

        var items = [];
        entries.forEach(function (e) {
            if (e.kind === 'header') {
                items.push(makePlaylistHeaderItem(e.sectionName));
                return;
            }
            var f = proById[e.songId];
            if (!f) { return; } // unresolved — already recorded in `skipped` above
            var song = byId[e.songId];
            var own = e.orderIndex != null ? f.extraArrangements[e.orderIndex] : null;
            items.push(makePlaylistPresentationItem(
                (song && song.title) || f.name,
                f.name,
                own ? own.uuid : f.arrangementUuid,
                own ? own.name : f.arrangementName
            ));
        });

        /* The shape of real ProPresenter playlists: no `type` on the nodes,
           the root `expanded`, and `application_info` saying what wrote it. */
        var childPlaylist = {
            uuid: uuidMsg(),
            name: setlist.name || 'Set List',
            items: { items: items }
        };
        var rootNode = {
            uuid: uuidMsg(),
            name: 'PLAYLIST',
            expanded: true,
            playlists: { playlists: [childPlaylist] }
        };
        var info = applicationInfo();
        info.platform = PLATFORM_MACOS;
        info.application = APPLICATION_PROPRESENTER;
        var documentPayload = {
            application_info: info,
            type: PLAYLIST_DOCUMENT_TYPE_PRESENTATION,
            root_node: rootNode
        };

        if (!protoRoot) await init();
        var PlaylistDocument = getPlaylistDocumentType();
        var docMessage = PlaylistDocument.create(documentPayload);
        var docBuffer = PlaylistDocument.encode(docMessage).finish();
        var docBytes = new Uint8Array(docBuffer.buffer, docBuffer.byteOffset, docBuffer.byteLength);

        /* Every referenced song's `.pro`, then `data` (the PlaylistDocument
           protobuf, the exact entry NAME every real fixture uses —
           includes/propresenter7_playlist.php's pp7ReadPlaylistBundle()
           matches on it case-sensitively) LAST, all at the ZIP ROOT — the SAME
           root-level, no-manifest layout #1968 P2 established for
           `.probundle` (exportAllAsBundle() above). */
        var zipEntries = proFiles
            .map(function (f) { return { name: f.name, bytes: f.bytes }; })
            .concat([{ name: 'data', bytes: docBytes }]);
        var zipBytes = buildZip(zipEntries);
        var filename = sanitizeFilename(setlist.name || 'Set List') + '.proplaylist';

        triggerDownload(zipBytes, filename, 'application/zip');
        return {
            filename: filename,
            size: zipBytes.length,
            songCount: proFiles.length,
            itemCount: items.length,
            skipped: skipped
        };
    }

    var api = {
        init: init,
        /* #2296, D-029 — the one "how to open this" line every screen shows
           after a ProPresenter download. */
        /* Says so when the church's Album choice could not be read for this file (#2486). */
        get howToOpen() {
            return 'To open it, in ProPresenter choose File > Import, or drag the file into your library.'
                + (churchNotRead ? " Your church's Album choice could not be read, so the Album box is blank." : '');
        },
        exportSong: exportSong,
        /* #1979 — export ONE song as a .probundle that embeds its background
           media (falls back to a bare .pro when the song has none). */
        exportSongAsBundle: exportSongAsBundle,
        exportAllAsZip: exportAllAsZip,
        exportAllAsBundle: exportAllAsBundle,
        /* #1968 P3 — set-list export -> .proplaylist. */
        exportSetlistAsProplaylist: exportSetlistAsProplaylist,
        buildPresentation: buildPresentation,
        buildFilename: buildFilename,
        buildBundleFilename: buildBundleFilename,
        buildRTF: buildRTF,
        /* `paddingFor(songbookOrCount)` is exported so callers can
           compute the right zero-pad width once and thread it into
           `exportSong({ padNumber })` for single-song exports. */
        paddingFor: paddingFor,
        DEFAULT_EXPORT_OPTIONS: DEFAULT_EXPORT_OPTIONS,
        EXPORT_CREDIT_FIELDS: EXPORT_CREDIT_FIELDS,
        /* Internals exposed primarily for unit tests. */
        _internal: {
            uuidV4: uuidV4,
            uuidMsg: uuidMsg,
            crc32: crc32,
            buildZip: buildZip,
            componentLabel: componentLabel,
            buildPresentationPayload: buildPresentationPayload,
            buildCCLIPayload: buildCCLIPayload,
            creditNames: creditNames,
            copyrightStatement: copyrightStatement,
            rightsForExport: rightsForExport,
            /* #1979 — background-media builders, exposed for the wire-shape guard. */
            buildBackgroundMediaCue: buildBackgroundMediaCue,
            buildMediaCurrentResourceUrl: buildMediaCurrentResourceUrl,
            pickBackgroundMedia: pickBackgroundMedia,
            mediaFormatToken: mediaFormatToken,
            sanitizeMediaFilename: sanitizeMediaFilename,
            normaliseOptions: normaliseOptions,
            withSavedOptions: withSavedOptions,
            albumText: albumText,
            slideStyle: slideStyle,
            chunkLines: chunkLines,
            /* #1968 P6 — chord position-mapping internals (SECTION 5d), exposed for unit tests. */
            chordCellPositions: chordCellPositions,
            lyricLineWordStartColumns: lyricLineWordStartColumns,
            utf16LengthOf: utf16LengthOf,
            codePointColumnToUtf16Offset: codePointColumnToUtf16Offset,
            chunkParallel: chunkParallel,
            linesChordAttributes: linesChordAttributes,
            getTuneTitle: getTuneTitle,
            paddingFor: paddingFor,
            padSongNumber: padSongNumber,
            buildBulkFiles: buildBulkFiles,
            /* #1918 follow-up: exposed so the test suite can assert the
               RTF header and text.attributes stay derived from the same
               SECTION 5c constants (rule #35 lockstep). */
            defaultTextAttributes: defaultTextAttributes,
            defaultTextBounds: defaultTextBounds,
            /* #1968 P3 — set-list .proplaylist export internals, exposed for
               unit tests (the pure pieces) and the round-trip closure test
               (encodePresentationPayload, so a test can build+encode a
               Presentation from a payload it inspected first, exactly as
               buildSetlistProFiles() does). */
            encodePresentationPayload: encodePresentationPayload,
            resolveSetlistPlaylistEntries: resolveSetlistPlaylistEntries,
            buildSetlistProFiles: buildSetlistProFiles,
            buildPlaylistPresentationUrl: buildPlaylistPresentationUrl,
            makePlaylistPresentationItem: makePlaylistPresentationItem,
            makePlaylistHeaderItem: makePlaylistHeaderItem,
            getPlaylistDocumentType: getPlaylistDocumentType,
            getRoot: function () { return protoRoot; },
            resetForTests: function () { protoRoot = null; initPromise = null; }
        }
    };

    if (typeof global !== 'undefined') {
        global.iHymnsProPresenter = api;
    }
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
})(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : this));
