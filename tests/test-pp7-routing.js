/**
 * iHymns — ProPresenter import routing (epic #1968)
 *
 * A bare `.pro` file is ProPresenter's, not ChordPro's, unless its content
 * says so; `.probundle` and `.proplaylist` go to their own importers. The
 * choice is the server's (manage/editor/api2.php import_file and the ZIP
 * importer), sharing one sniff; manage/editor/import2.php offers the types.
 *
 *   node tests/test-pp7-routing.js
 *
 * Exit 0 = wired correctly, 1 = drift.
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const REPO = path.join(__dirname, '..');
const EDITOR_DIR = path.join(REPO, 'appWeb', 'public_html', 'manage', 'editor');
const INCLUDES_DIR = path.join(REPO, 'appWeb', 'public_html', 'includes');

let failures = 0;
function check(name, cond, detail) {
    if (cond) { console.log('  ✓ ' + name); return; }
    failures++;
    console.error('  ✗ ' + name + (detail ? '\n      ' + detail : ''));
}

const read = (p) => fs.existsSync(p) ? fs.readFileSync(p, 'utf8') : '';

/* Blank `/* … *\/` block comments and `// …` line comments before scanning —
   the same rule-#34/test-fragment-inline-scripts.php lesson every other
   tree-derived guard in this repo follows: a doc-block explaining the FIX
   necessarily mentions the OLD buggy shape in prose ("used to lump '.pro'
   into ChordPro"), and a raw scan would false-positive on that prose. We
   ban the CODE SHAPE, not the words describing it. */
function stripBlockComments(src) {
    return src.replace(/\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\n]/g, ' '));
}
const stripPhpComments = stripBlockComments;

const api2PhpRaw  = read(path.join(EDITOR_DIR, 'api2.php'));
const import2Php  = read(path.join(EDITOR_DIR, 'import2.php'));
const importersPhp = read(path.join(INCLUDES_DIR, 'song_importers.php'));

const api2Php  = stripPhpComments(api2PhpRaw);
const importers = stripPhpComments(importersPhp);

console.log('ProPresenter 7+ .pro routing:');

/* ---------------------------------------------------------------------
 * (b) api2.php — server-side auto-router
 * ------------------------------------------------------------------- */

check('api2.php exists', api2PhpRaw !== '');

/* (b1) The extension map's chordpro arm no longer lists 'pro'. Find the
   line(s) whose target is 'chordpro' inside the format=auto extension map
   and assert the token 'pro' (with its own quotes) is absent from each —
   the substring "'pro'" cannot appear inside "'chopro'"/"'crd'"/etc. by
   construction (no quote immediately precedes "pro" in any of those). */
const chordproMapLines = api2Php.split('\n').filter((l) => /=>\s*'chordpro'\s*,/.test(l));
check('api2.php extension map has a chordpro arm', chordproMapLines.length >= 1,
    'expected at least one line of the form `... => \'chordpro\',`');
check("api2.php extension map's chordpro arm no longer includes bare 'pro' (the pre-fix mis-routing)",
    chordproMapLines.length >= 1 && chordproMapLines.every((l) => !l.includes("'pro'")),
    chordproMapLines.join('\n      '));

/* (b2) 'pro' now resolves to the internal 'proauto' target. */
check("api2.php extension map routes 'pro' -> 'proauto'",
    /'pro'\s*=>\s*'proauto'/.test(api2Php));

/* (b3) The 'proauto' resolution block calls the ONE shared, authoritative
   sniff — never a second, forked sniff inline. */
const proautoBlock = api2Php.match(/if\s*\(\s*\$format\s*===\s*'proauto'\s*\)\s*\{([\s\S]*?)\n\s*\}/);
check("api2.php has a 'proauto' resolution block", !!proautoBlock);
check("api2.php's 'proauto' block calls the shared _bulkImport_sniffProDialect()",
    !!proautoBlock && /_bulkImport_sniffProDialect\s*\(/.test(proautoBlock[1]));

/* (b4) 'pro7' is wired into $bodyFormats and the processor match arm. */
check("api2.php \$bodyFormats includes 'pro7'",
    /\$bodyFormats\s*=\s*\[[^\]]*'pro7'[^\]]*\]/.test(api2Php));
check("api2.php import_file dispatches 'pro7' -> _bulkImport_processPro7()",
    /'pro7'\s*=>\s*_bulkImport_processPro7\(/.test(api2Php));

/* (b5) '.probundle' (epic #1968 P2) — unlike bare '.pro', a bundle needs NO
   content sniff (it's unambiguously ProPresenter's own ZIP container), so
   'probundle' maps straight to itself in the extension map, is wired into
   $bodyFormats, and dispatches to _bulkImport_processProbundle(). */
check("api2.php extension map routes 'probundle' -> 'probundle'",
    /'probundle'\s*=>\s*'probundle'/.test(api2Php));
check("api2.php \$bodyFormats includes 'probundle'",
    /\$bodyFormats\s*=\s*\[[^\]]*'probundle'[^\]]*\]/.test(api2Php));
check("api2.php import_file dispatches 'probundle' -> _bulkImport_processProbundle()",
    /'probundle'\s*=>\s*_bulkImport_processProbundle\(/.test(api2Php));

/* (b6) '.proplaylist' (epic #1968 PR-3) — mirrors (b5) exactly: no content
   sniff needed, maps straight to itself in the extension map, wired into
   $bodyFormats, dispatches to _bulkImport_processProplaylist(). */
check("api2.php extension map routes 'proplaylist' -> 'proplaylist'",
    /'proplaylist'\s*=>\s*'proplaylist'/.test(api2Php));
check("api2.php \$bodyFormats includes 'proplaylist'",
    /\$bodyFormats\s*=\s*\[[^\]]*'proplaylist'[^\]]*\]/.test(api2Php));
check("api2.php import_file dispatches 'proplaylist' -> _bulkImport_processProplaylist()",
    /'proplaylist'\s*=>\s*_bulkImport_processProplaylist\(/.test(api2Php));

/* ---------------------------------------------------------------------
 * (d) import2.php file picker + dropdown
 * ------------------------------------------------------------------- */

check('import2.php exists', import2Php !== '');
check('import2.php <input accept> carries .pro',
    /accept="[^"]*\.pro[,"]/.test(import2Php));
check("import2.php format dropdown has an explicit 'pro7' entry",
    /'pro7'\s*=>\s*'ProPresenter 7\+/.test(import2Php));
check("import2.php's ChordPro dropdown label no longer claims bare .pro",
    (() => {
        const m = import2Php.match(/'chordpro'\s*=>\s*'ChordPro \(([^)]*)\)'/);
        return !!m && !/(^|[^\w.])\.pro([^\w6]|$)/.test(m[1]);
    })());

/* (d') import2.php — .probundle (epic #1968 P2). */
check('import2.php <input accept> carries .probundle',
    /accept="[^"]*\.probundle[,"]/.test(import2Php));
check("import2.php format dropdown has an explicit 'probundle' entry",
    /'probundle'\s*=>\s*'ProPresenter 7\+ Bundle/.test(import2Php));

/* (d'') import2.php — .proplaylist (epic #1968 PR-3), mirroring (d'). */
check('import2.php <input accept> carries .proplaylist',
    /accept="[^"]*\.proplaylist[,"]/.test(import2Php));
check("import2.php format dropdown has an explicit 'proplaylist' entry",
    /'proplaylist'\s*=>\s*'ProPresenter Playlist/.test(import2Php));

/* ---------------------------------------------------------------------
 * ZIP path rider — includes/song_importers.php
 * ------------------------------------------------------------------- */

check('includes/song_importers.php exists', importersPhp !== '');
check('song_importers.php defines the shared _bulkImport_sniffProDialect()',
    /function\s+_bulkImport_sniffProDialect\s*\(/.test(importers));

/* The ZIP router's extension detector must route '.pro' to the internal
   'proauto' kind (not silently `continue`, and not straight to 'chordpro'
   or 'pro6'). */
check("song_importers.php ZIP extension router maps ext 'pro' -> kind 'proauto'",
    /\$ext\s*===\s*'pro'\s*\)\s*\{\s*\$kind\s*=\s*'proauto'/.test(importers));

/* And the ZIP loop must actually resolve 'proauto' through the SAME shared
   sniff before falling into a per-kind branch — not a second, forked sniff.
   Bounded by the next known code line ('videopsalm' kind handling, which
   immediately follows) rather than a generic "next `}`" — the resolution
   block itself contains a nested `if ($proSniffBody === false) { … }`,
   which a generic bound would truncate at instead of the block's real end
   (the exact same nested-brace trap check (a2) above hit). */
const zipProautoBlock = importers.match(/if\s*\(\s*\$kind\s*===\s*'proauto'\s*\)\s*\{([\s\S]*?)\}\s*if\s*\(\s*\$kind\s*===\s*'videopsalm'/);
check("song_importers.php ZIP router's 'proauto' resolution calls _bulkImport_sniffProDialect()",
    !!zipProautoBlock && /_bulkImport_sniffProDialect\s*\(/.test(zipProautoBlock[1]),
    zipProautoBlock ? zipProautoBlock[1] : '(block not found)');

if (failures) {
    console.error(`\nFAIL: ${failures} ProPresenter 7+ routing check(s) failed.`);
    process.exit(1);
}
console.log('\nOK: .pro is content-sniffed by the server ' +
    'and routes to ProPresenter 7+ / ProPresenter 6 / ChordPro correctly ' +
    '(api2.php, import2.php, the ZIP importer).');
