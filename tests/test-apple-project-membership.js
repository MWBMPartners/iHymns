/**
 * iHymns — every file in an app folder is part of that app's target.
 *
 * ELI5: since the Xcode project is edited by hand, a new file that nobody adds to it is silently left out of the
 * app. This compares the folders with the project.
 *
 * WHY: XcodeGen used to take everything under `Apps/<target>/Sources`. The tracked project lists files one by
 * one, so a dropped `IHymnsAppShortcuts.swift` would remove Siri shortcuts with nothing going red (review of #2219).
 *
 * The folders and files come from `git ls-files`, never from a typed list.
 */
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

/** id → { isa, body } for every top-level object in a project.pbxproj. */
function objects(text) {
    const out = new Map();
    /* An object is either one line (`{...};`) or runs until a `};` at the same two-tab indent. */
    const re = /^\t\t([0-9A-F]{24})(?: \/\*[^\n]*?\*\/)? = \{(?:([^\n]*)\};$|\n([\s\S]*?)^\t\t\};$)/gm;
    for (const m of text.matchAll(re)) {
        const body = m[2] ?? m[3];
        out.set(m[1], { isa: /isa = (\w+);/.exec(body)?.[1], body });
    }
    return out;
}
const value = (body, key) => new RegExp(`\\b${key} = ("[^"]*"|[^;]+);`).exec(body)?.[1].replace(/^"|"$/g, '');
const list = (body, key) => [...(new RegExp(`\\b${key} = \\(([^)]*)\\)`).exec(body)?.[1] ?? '').matchAll(/[0-9A-F]{24}/g)].map((m) => m[0]);

/** target name → set of file paths (relative to appApple/) that are in its Sources or Resources phase. */
function membership(text) {
    const all = objects(text);
    const paths = new Map();
    const walk = (id, prefix) => {
        const o = all.get(id);
        if (!o) return;
        const own = value(o.body, 'path');
        const here = own ? path.posix.join(prefix, own) : prefix;
        if (o.isa === 'PBXGroup') list(o.body, 'children').forEach((c) => walk(c, here));
        else paths.set(id, here);
    };
    for (const o of all.values()) if (o.isa === 'PBXProject') walk(value(o.body, 'mainGroup').slice(0, 24), '');
    const result = new Map();
    for (const o of all.values()) {
        if (o.isa !== 'PBXNativeTarget') continue;
        const files = new Set();
        for (const phase of list(o.body, 'buildPhases').map((i) => all.get(i))) {
            if (phase?.isa !== 'PBXSourcesBuildPhase' && phase?.isa !== 'PBXResourcesBuildPhase') continue;
            for (const bf of list(phase.body, 'files')) {
                const ref = /fileRef = ([0-9A-F]{24})/.exec(all.get(bf)?.body ?? '')?.[1];
                if (ref && paths.has(ref)) files.add(paths.get(ref));
            }
        }
        result.set(value(o.body, 'name'), files);
    }
    return result;
}

/** Files under Apps/<target>/Sources that the target does not build. An .xcassets folder counts as one file. */
function missing(text, tracked) {
    const members = membership(text);
    const wanted = new Set(tracked.map((f) => f.replace(/(\.xcassets|\.lproj)\/.*$/, '$1')));
    return [...wanted].filter((f) => {
        const target = /^Apps\/([^/]+)\/Sources\//.exec(f)?.[1];
        return target && !members.get(target)?.has(f);
    });
}

let failed = 0;
const check = (ok, label) => { console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${label}`); if (!ok) failed++; };

const pbx = fs.readFileSync(path.join(ROOT, 'appApple/iHymns.xcodeproj/project.pbxproj'), 'utf8');
const tracked = execFileSync('git', ['ls-files', 'appApple/Apps'], { cwd: ROOT, encoding: 'utf8' })
    .split('\n').filter((f) => /^appApple\/Apps\/[^/]+\/Sources\//.test(f)).map((f) => f.slice('appApple/'.length));

check(tracked.length > 0, `found files under Apps/*/Sources (${tracked.length})`);
const gone = missing(pbx, tracked);
check(gone.length === 0, 'every one of them is built by its own target');
gone.forEach((f) => console.log(`        not in its target: appApple/${f} (add it to the target in Xcode)`));

/* H2 (#2344): the Top Shelf extension is a real target and builds its own files (a new extension file that nobody
 * adds is caught by the scan above; this proves the target itself is there to be scanned). */
const topShelf = membership(pbx).get('iHymnsTopShelf');
check(!!topShelf && topShelf.has('Apps/iHymnsTopShelf/Sources/ContentProvider.swift'), 'the Top Shelf extension target builds ContentProvider.swift');
check(!!topShelf && [...topShelf].every((f) => f.startsWith('Apps/iHymnsTopShelf/')), 'the Top Shelf extension builds only its own files');
check(tracked.some((f) => f.startsWith('Apps/iHymnsTopShelf/Sources/')), 'the extension sources are tracked by git (git add them)');

/* Self-tests: a file the project has never heard of, and a file taken out of a build phase. */
check(missing(pbx, [...tracked, 'Apps/iHymns/Sources/NotAdded.swift']).length === 1, 'self-test: an unlisted new file is caught');
const dropped = pbx.replace(/^\t\t\t\t[0-9A-F]{24} \/\* IHymnsAppShortcuts\.swift in Sources \*\/,\n/m, '');
check(dropped !== pbx && missing(dropped, tracked).length === 1, 'self-test: a file removed from its Sources phase is caught');

console.log(failed === 0 ? '\nAll checks passed.' : `\n${failed} check(s) failed.`);
process.exit(failed === 0 ? 0 : 1);
