/**
 * tests/test-apple-app-icon.js - every Apple app ships a real icon in the format its platform needs (#2274)
 *
 * Copyright © 2026 iHymns. All rights reserved.
 *
 * ELI5: iPhone, iPad, Mac and Watch take one layered `AppIcon.icon` file; Apple Vision and Apple TV need
 * stacks of picture layers instead. Get that wrong and some platforms build with NO icon and no error (Vision
 * does exactly that). This reads the Xcode project, the artwork and the icon script and checks they agree.
 *
 * DETAILED (docs/plans/apple-app-icon-2274.md): the targets come from the project file and the layers from
 * icon.json, never from a typed list (CLAUDE.md rule #34). Formats: Apple, "Creating your app icon using Icon
 * Composer" and "Configuring your app icon using an asset catalog". The bottom of this file breaks the input
 * one rule at a time and requires the checker to go red for each.
 *
 *   node tests/test-apple-app-icon.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { APPLE } from './lib/swift-source.js';

const PROJECT = 'iHymns.xcodeproj/project.pbxproj';
const SCRIPT = 'Scripts/make-icons.sh';
const ARTWORK = 'Brand/HymnBoard/icon-light.svg';
const ROW = 'Packages/iHymnsKit/Sources/IHFeatures/AppIconChoice.swift';

/** Every file under appApple/ (path relative to it -> Buffer), skipping build output. */
function load() {
    const world = new Map();
    const walk = (dir) => {
        for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
            if (['.build', 'build', 'DerivedData', 'xcuserdata', 'node_modules', '.DS_Store'].includes(e.name)) continue;
            const full = path.join(dir, e.name);
            if (e.isDirectory()) walk(full);
            else world.set(path.relative(APPLE, full), fs.readFileSync(full));
        }
    };
    walk(APPLE);
    return world;
}

/* ---- the Xcode project ------------------------------------------------------------------------------ */

function objects(text) {
    const out = new Map();
    const re = /^\t\t([0-9A-F]{24})(?: \/\*[^\n]*?\*\/)? = \{(?:([^\n]*)\};$|\n([\s\S]*?)^\t\t\};$)/gm;
    for (const m of text.matchAll(re)) out.set(m[1], m[2] ?? m[3]);
    return out;
}
const value = (body, key) => new RegExp(`\\b${key} = ("[^"]*"|[^;\\s]+)`).exec(body ?? '')?.[1].replace(/^"|"$/g, '');
const ids = (body, key) =>
    [...(new RegExp(`\\b${key} = \\(([^)]*)\\)`).exec(body ?? '')?.[1] ?? '').matchAll(/[0-9A-F]{24}/g)].map((m) => m[0]);

/** App targets: name, the icon names their configurations ask for, platforms, and their resource paths. */
function appTargets(text) {
    const all = objects(text);
    const paths = new Map();
    const walk = (id, prefix) => {
        const body = all.get(id);
        if (!body) return;
        const own = value(body, 'path');
        const root = value(body, 'sourceTree') === 'SOURCE_ROOT' ? '' : prefix;
        const here = own ? path.posix.join(root, own) : prefix;
        if (/isa = PBXGroup;/.test(body)) ids(body, 'children').forEach((c) => walk(c, here));
        else paths.set(id, here);
    };
    for (const body of all.values()) if (/isa = PBXProject;/.test(body)) walk(value(body, 'mainGroup'), '');
    const out = [];
    for (const body of all.values()) {
        if (!/isa = PBXNativeTarget;/.test(body) || !/product-type\.application"/.test(body)) continue;
        const resources = [];
        for (const phase of ids(body, 'buildPhases').map((i) => all.get(i))) {
            if (!/isa = PBXResourcesBuildPhase;/.test(phase ?? '')) continue;
            for (const bf of ids(phase, 'files')) {
                const ref = value(all.get(bf), 'fileRef');
                if (paths.has(ref)) resources.push(paths.get(ref));
            }
        }
        const configs = ids(all.get(value(body, 'buildConfigurationList')), 'buildConfigurations').map((i) => all.get(i));
        out.push({
            name: value(body, 'name'),
            icons: [...new Set(configs.map((c) => value(c, 'ASSETCATALOG_COMPILER_APPICON_NAME') ?? ''))],
            alternates: [...new Set(configs.map((c) =>
                /ALTERNATE_APPICON_NAMES(?:\[[^\]]*\])?"? = "?([^";]*)/.exec(c)?.[1] ?? ''))],
            platforms: configs.map((c) => `${value(c, 'SDKROOT')} ${value(c, 'SUPPORTED_PLATFORMS') ?? ''}`).join(' '),
            resources,
        });
    }
    return out;
}

/** Alternate icons: the project builds each one, and the Swift code asks for exactly those names (rule #35). */
function checkAlternates(world, targets, fail) {
    const built = [];
    for (const t of targets) {
        if (t.alternates.length !== 1) fail(`${t.name}: every configuration must list the same alternate icons`);
        for (const name of t.alternates.join(' ').split(' ').filter(Boolean)) {
            built.push(name);
            if (!t.resources.some((r) => path.posix.basename(r) === `${name}.icon` && world.has(`${r}/icon.json`))) {
                fail(`${t.name}: ${name}.icon is not in its Resources`);
            }
        }
    }
    const asked = [...world].filter(([f]) => f.endsWith('.swift') && f.startsWith('Packages/iHymnsKit/Sources/'))
        .flatMap(([, data]) => [...data.toString().matchAll(/"(AppIcon-[\w-]+)"/g)].map((m) => m[1]));
    if ([...new Set(asked)].sort().join() !== [...new Set(built)].sort().join()) {
        fail(`the app asks for icons [${asked}] but the project builds [${built}]`);
    }
}

/* ---- checks ----------------------------------------------------------------------------------------- */

const json = (world, file) => JSON.parse(world.get(file)?.toString() ?? 'null');

function checkTargets(world, fail) {
    const targets = appTargets(world.get(PROJECT).toString());
    if (targets.length < 3) fail(`expected the iPhone, Watch and TV app targets, found ${targets.length}`);
    for (const t of targets) {
        if (t.icons.length !== 1 || !t.icons[0]) {
            fail(`${t.name}: every configuration must name the same app icon`);
            continue;
        }
        const icon = t.icons[0];
        const catalogs = t.resources.filter((r) => r.endsWith('.xcassets'));
        const inCatalog = (folder) => catalogs.map((c) => `${c}/${folder}`)
            .find((d) => world.has(`${d}/Contents.json`));
        if (t.platforms.includes('appletvos')) {
            const brand = inCatalog(`${icon}.brandassets`);
            if (!brand) { fail(`${t.name}: no ${icon}.brandassets in its catalogs`); continue; }
            const stacks = json(world, `${brand}/Contents.json`).assets.filter((a) => a.role === 'primary-app-icon');
            if (!stacks.length) fail(`${t.name}: the brand assets hold no app icon`);
            for (const s of stacks) {
                const layers = json(world, `${brand}/${s.filename}/Contents.json`)?.layers ?? [];
                if (layers.length < 2 || layers.length > 5) fail(`${t.name}: ${s.filename} needs 2 to 5 layers`);
                checkLayers(world, `${brand}/${s.filename}`, layers, fail);
            }
            continue;
        }
        if (!t.resources.some((r) => path.posix.basename(r) === `${icon}.icon` && world.has(`${r}/icon.json`))) {
            fail(`${t.name}: ${icon}.icon is not in its Resources`);
        }
        if (/\bxros\b/.test(t.platforms)) {
            const stack = inCatalog(`${icon}.solidimagestack`);
            if (!stack) { fail(`${t.name}: builds for Vision but has no ${icon}.solidimagestack (no icon, no error)`); continue; }
            const layers = json(world, `${stack}/Contents.json`).layers;
            if (layers.length < 2 || layers.length > 3) fail(`${t.name}: the Vision stack needs 2 or 3 layers`);
            checkLayers(world, stack, layers, fail);
        }
    }
    checkAlternates(world, targets, fail);
    for (const file of world.keys()) {
        if (file.includes('AppIcon.appiconset/')) fail(`${file}: the flat icon set is back`);
    }
}

/** Each listed layer has its pictures, and none was saved as grey (ImageMagick does that to empty canvases). */
function checkLayers(world, stack, layers, fail) {
    for (const layer of layers) {
        const set = `${stack}/${layer.filename}/Content.imageset`;
        const images = json(world, `${set}/Contents.json`)?.images ?? [];
        if (!images.length) fail(`${set}: no picture`);
        for (const image of images) {
            const png = world.get(`${set}/${image.filename}`);
            if (!png) fail(`${set}/${image.filename}: missing`);
            else if ([0, 4].includes(png[25])) fail(`${set}/${image.filename}: saved as grey`);
        }
    }
}

/** The shapes of an SVG: the drawing tag, its geometry, and every transform above it. */
function shapes(svg) {
    const found = [];
    const stack = [];
    for (const m of svg.replace(/<!--[\s\S]*?-->/g, '').replace(/<title>[\s\S]*?<\/title>/g, '')
        .matchAll(/<(\/?)([A-Za-z][\w:-]*)([^>]*?)(\/?)>/g)) {
        const [, close, tag, rest, empty] = m;
        const attr = (k) => new RegExp(`(?:^|\\s)${k}="([^"]*)"`).exec(rest)?.[1];
        if (tag === 'svg') continue;
        if (tag === 'g') {
            if (close) stack.pop();
            else stack.push(attr('transform') ?? '');
            continue;
        }
        if (tag === 'rect' && attr('height') === '1024') continue;       // the ground
        const transform = [...stack, attr('transform') ?? ''].join(' ')
            .replace(/translate\(0 0\)|scale\(1\)/g, ' ').split(/\s+(?=[a-z]+\()/).map((s) => s.trim()).join(' ').trim();
        found.push([tag, transform, ...['x', 'y', 'width', 'height', 'rx', 'd'].map((k) => attr(k) ?? '')].join('|'));
    }
    return found.sort();
}

const luminance = (solid) => {
    const [r, g, b] = solid.split(':')[1].split(',').slice(0, 3).map(Number)
        .map((c) => (c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};
const contrast = (a, b) => {
    const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x);
    return (hi + 0.05) / (lo + 0.05);
};
const fill = (list, appearance) => list?.find((s) => s.appearance === appearance)?.value?.solid;

function checkIcon(world, fail) {
    const icons = [...world.keys()].filter((f) => f.endsWith('.icon/icon.json') && !f.startsWith('build/'));
    if (!icons.length) fail('no .icon file found');
    for (const file of icons) {
        const dir = path.posix.dirname(file);
        const doc = json(world, file);
        if (doc.groups.length > 4) fail(`${dir}: more than four groups`);
        const layers = doc.groups.flatMap((g) => g.layers);
        const used = new Set(layers.map((l) => l['image-name']));
        for (const name of used) if (!world.has(`${dir}/Assets/${name}`)) fail(`${dir}: ${name} is missing`);
        for (const asset of world.keys()) {
            if (asset.startsWith(`${dir}/Assets/`) && !used.has(path.posix.basename(asset))) fail(`${asset}: not used`);
        }
        for (const l of layers) {
            for (const look of [undefined, 'dark', 'tinted']) {
                if (!fill(l['fill-specializations'], look)) fail(`${dir}: ${l.name} has no ${look ?? 'default'} fill`);
            }
        }
        const drawn = [];
        for (const name of used) {
            const svg = world.get(`${dir}/Assets/${name}`)?.toString() ?? '';
            const odd = [...svg.matchAll(/<([A-Za-z][\w:-]*)/g)].map((m) => m[1])
                .filter((t) => !['svg', 'g', 'path', 'rect'].includes(t));
            if (odd.length || /filter|gradient|shadow|url\(|style=/i.test(svg)) {
                fail(`${dir}/${name}: only plain paths and rectangles (the system adds the effects)`);
            }
            drawn.push(...shapes(svg));
        }
        if (drawn.sort().join('\n') !== shapes(world.get(ARTWORK).toString()).join('\n')) {
            fail(`${dir}: the shapes differ from ${ARTWORK}; run ${SCRIPT}`);
        }
        const find = (part) => layers.find((l) => l.name.endsWith(part))?.['fill-specializations'];
        for (const look of [undefined, 'dark']) {
            for (const [front, back, what] of [
                [fill(find('letters'), look), fill(find('cards'), look), 'letters on cards'],
                [fill(find('board'), look), fill(doc['fill-specializations'], look), 'board on background'],
            ]) {
                if (!front || !back || contrast(front, back) < 4.5) {
                    fail(`${dir}: ${what} is under 4.5:1 (${look ?? 'default'})`);
                }
            }
        }
    }
}

/** Every `rm -rf` in the icon script removes an icon folder or a work folder, never a whole catalog. */
function checkScript(world, fail) {
    const lines = world.get(SCRIPT).toString().split('\n').filter((l) => !/^\s*#/.test(l));
    const vars = new Map();
    for (const l of lines) {
        const m = /^\s*([A-Z_]+)="([^"]*)"/.exec(l);
        if (m) vars.set(m[1], m[2]);
    }
    const resolve = (word, seen = 0) => word.replace(/\$\{?([A-Z_]+)\}?/g,
        (all, name) => (seen < 5 && vars.has(name) ? resolve(vars.get(name), seen + 1) : all));
    for (const l of lines) {
        const m = /\brm\s+-[a-z]*[rR][a-z]*\s+([^;|&']+)/.exec(l);
        if (!m) continue;
        for (const [, quoted, bare] of m[1].matchAll(/"([^"]*)"|([^\s"]+)/g)) {
            const target = resolve(quoted ?? bare);
            if (!/\.(appiconset|solidimagestack|brandassets|icon)$/.test(target) && !/\$\(mktemp|\$WORK/.test(target)) {
                fail(`${SCRIPT}: rm -rf ${quoted ?? bare} could remove more than an icon folder`);
            }
        }
    }
}

/** "Could not be changed" goes away once the choice is already right, or another window changes it. */
function checkFailureMessage(world, fail) {
    const src = world.get(ROW).toString().replace(/\/\/[^\n]*/g, '');
    if (!/guard new\.alternateName != UIApplication\.shared\.alternateIconName else \{\s*failed = false/.test(src)) {
        fail('choosing the icon the system already has leaves the failure message up');
    }
    if (!/\.onReceive\([^\n]*didChange\)\)\s*\{[^}]*failed = false/.test(src)) {
        fail('another window changing the icon leaves the failure message up');
    }
    if (!/post\(name: IHAppIconChoice\.didChange, object: succeeded\)/.test(src) || !/as\? Bool == true/.test(src)) {
        fail('the change notice must say whether it worked, or a failure clears its own message');
    }
}

export function check(world) {
    const failures = [];
    const fail = (m) => failures.push(m);
    checkTargets(world, fail);
    checkIcon(world, fail);
    checkScript(world, fail);
    checkFailureMessage(world, fail);
    return failures;
}

/* ---- run, then prove each rule can fail ------------------------------------------------------------- */

const world = load();
const failures = check(world);
let bad = 0;
for (const f of failures) { console.error(`FAIL: ${f}`); bad += 1; }

/** A copy of the world with one text file changed; throws if the change did nothing. */
function edit(file, from, to) {
    const copy = new Map(world);
    const before = copy.get(file).toString();
    const after = before.replace(from, to);
    if (after === before) throw new Error(`mutation did nothing: ${file} ${from}`);
    copy.set(file, Buffer.from(after));
    return copy;
}
const without = (test) => new Map([...world].filter(([f]) => !test(f)));
const added = (file, data) => new Map([...world, [file, Buffer.from(data)]]);
const ICON = 'Brand/HymnBoard/AppIcon.icon';
const front = [...world.keys()].find((f) => f.includes('.solidimagestack/Front') && f.endsWith('.png'));
const greyPng = Buffer.from(world.get(front) ?? Buffer.alloc(32));
greyPng[25] = 4;

const mutations = {
    'iPhone app without the .icon': () => edit(PROJECT, /\t+A1C0000000000000000000B4 \/\* AppIcon\.icon in Resources \*\/,\n/, ''),
    'Watch app without the .icon': () => edit(PROJECT, /\t+A1C0000000000000000000B5 \/\* AppIcon\.icon in Resources \*\/,\n/, ''),
    'an app with no icon name': () => edit(PROJECT, /ASSETCATALOG_COMPILER_APPICON_NAME = AppIcon;\n/g, ''),
    'no Vision stack': () => without((f) => f.includes('.solidimagestack/')),
    'a grey Vision layer': () => new Map([...world, [front, greyPng]]),
    'Apple TV down to one layer': () => {
        const file = [...world.keys()].find((f) => f.endsWith('App Icon.imagestack/Contents.json'));
        return new Map([...world, [file, Buffer.from('{"layers":[{"filename":"Back.imagestacklayer"}]}')]]);
    },
    'the flat icon set back': () => added('Apps/iHymns/Resources/Assets.xcassets/AppIcon.appiconset/Contents.json', '{}'),
    'a missing drawing': () => without((f) => f === `${ICON}/Assets/3-ledge.svg`),
    'an unused drawing': () => added(`${ICON}/Assets/9-extra.svg`, '<svg/>'),
    'five groups': () => edit(`${ICON}/icon.json`, '"groups": [', '"groups": [{"layers":[]},{"layers":[]},'),
    'no dark fill': () => edit(`${ICON}/icon.json`, '"appearance": "dark",\n              "value"', '"appearance": "other",\n              "value"'),
    'a shadow in the art': () => edit(`${ICON}/Assets/3-ledge.svg`, '<rect', '<filter id="s"/><rect'),
    'a moved shape': () => edit(`${ICON}/Assets/3-ledge.svg`, 'y="38"', 'y="39"'),
    'pale letters': () => edit(`${ICON}/icon.json`, 'srgb:0.47843,0.12157,0.23922', 'srgb:0.90000,0.80000,0.80000'),
    'the high-contrast icon not built': () => edit(PROJECT, /\t+A1C0000000000000000000B6 \/\* AppIcon-HighContrast\.icon in Resources \*\/,\n/, ''),
    'no alternate icon setting': () => edit(PROJECT, /.*ALTERNATE_APPICON_NAMES.*\n/g, ''),
    'the app asking for another name': () => edit('Packages/iHymnsKit/Sources/IHFeatures/AppIconChoice.swift',
        '"AppIcon-HighContrast"', '"AppIcon-Contrast"'),
    'a failure left up on choosing the current icon': () => edit(ROW, /else \{\s*failed = false/, 'else {'),
    'a failure left up after another window': () => edit(ROW, /as\? Bool == true \{ failed = false \}/, 'as? Bool == true {}'),
    'the script wiping a catalog': () => edit(SCRIPT, 'mkdir -p "$ICON/Assets"', 'rm -rf "$CAT_APP"\nmkdir -p "$ICON/Assets"'),
};
for (const [name, mutate] of Object.entries(mutations)) {
    if (!check(mutate()).length) { console.error(`FAIL: the guard stays green with ${name}`); bad += 1; }
}

console.log(bad ? `test-apple-app-icon: ${bad} failure(s)` : `test-apple-app-icon: passed (${Object.keys(mutations).length} broken inputs caught)`);
process.exit(bad ? 1 : 0);
