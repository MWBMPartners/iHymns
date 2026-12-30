/**
 * iHymns — Find Duplicates ticks nothing for the curator (#2441)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the page must not tick any song itself, and Link and Merge must ask
 * for at least two ticked songs before they do anything.
 *
 * DETAILED: reads manage/duplicate-songs.php, then runs the page's own inline
 * script against a tiny made-up document
 * (https://nodejs.org/api/vm.html), pressing the real click handlers. No
 * database is needed. The server half is checked by reading the source.
 */
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));

const page = fs.readFileSync(path.join(here, '..', 'appWeb', 'public_html', 'manage', 'duplicate-songs.php'), 'utf8');
let fail = 0;
function check(label, ok) {
    console.log((ok ? '  PASS  ' : '  FAIL  ') + label);
    if (!ok) { fail++; }
}

/* 1. No Pick box arrives ticked. */
const boxes = page.split('\n').filter((l) => l.includes('class="dup-pick"'));
check('the Pick box line is found', boxes.length === 1);
check('no Pick box is ticked by the page', boxes.every((l) => !/checked/.test(l)));
check('no checkbox of any list is ticked by the page', page.split('\n').filter((l) => l.includes('type="checkbox"')).every((l) => !/\bchecked\b/.test(l)));
check('the different-words list gets no Pick box', /\$actions = \$list !== 'differ';/.test(page)
    && /if \(\$actions\) \{\s*echo '<td><input type="checkbox" class="dup-pick"/.test(page));

/* 2. The browser asks for at least two. */
const start = page.indexOf('<script>\n(function');
const script = page.slice(start + 8, page.indexOf('</script>', start))
    .replace('<?= json_encode($csrf) ?>', '"t"');

async function press(selector, ticked, keep, yes = false) {
    const seen = { toasts: [], posts: [], asked: 0 };
    let click = null;
    const boxesOf = ticked.map((value) => ({ value, dataset: { book: value.split('-')[0] } }));
    const form = {
        dataset: { blocks: 'A-1,B-1|C-1' },
        querySelectorAll: (s) => (s === '.dup-pick:checked' ? boxesOf : []),
        querySelector: (s) => (s === 'input[name="survivor"]:checked' && keep ? { value: keep } : null),
    };
    const button = {
        dataset: {},
        closest: (s) => (s === '.dup-form' ? form : null),
        addEventListener: (_event, fn) => { click = fn; },
    };
    const toast = { show: (m) => seen.toasts.push(m) };
    const confirmer = { confirm: () => { seen.asked++; return Promise.resolve(yes); } };
    /* Older copies of the page use the browser's own alert() and confirm(). */
    vm.runInNewContext(script, {
        window: { iHymnsToast: toast, iHymnsConfirm: confirmer },
        alert: (m) => seen.toasts.push(m),
        confirm: () => { seen.asked++; return false; },
        document: {
            querySelectorAll: (s) => (s === selector ? [button] : []),
            querySelector: () => null,
        },
        fetch: (_url, o) => { seen.posts.push(String(o.body)); return new Promise(() => {}); },
        URLSearchParams,
    });
    await click();
    return seen;
}

(async () => {
    const told = (r) => r.toasts.length === 1 && /at least two songs/.test(r.toasts[0]) && r.posts.length === 0 && r.asked === 0;
    check('Link with nothing ticked asks for two and sends nothing', told(await press('.dup-link-btn', [], 'A-1')));
    check('Link with one ticked asks for two and sends nothing', told(await press('.dup-link-btn', ['A-1'], 'A-1')));
    const linked = await press('.dup-link-btn', ['B-1', 'C-1'], 'A-1');
    check('Link with two ticked sends those two only',
        linked.posts.length === 1 && new URLSearchParams(linked.posts[0]).get('song_ids') === 'B-1,C-1');
    check('Merge with nothing ticked asks for two', told(await press('.dup-merge-btn', [], 'A-1')));
    check('Merge with one ticked (not the kept song) asks for two', told(await press('.dup-merge-btn', ['B-1'], 'A-1')));
    check('Merge with only the kept song ticked asks for two', told(await press('.dup-merge-btn', ['A-1'], 'A-1')));
    const unticked = await press('.dup-merge-btn', ['B-1', 'C-1'], 'A-1');
    check('Merge into a song that is not ticked is refused',
        unticked.asked === 0 && unticked.posts.length === 0 && /keeping/.test(unticked.toasts[0] || ''));
    const merge = await press('.dup-merge-btn', ['A-1', 'B-1'], 'A-1');
    check('Merge with the kept song and one other asks to confirm', merge.asked === 1 && merge.toasts.length === 0);

    const oneBook = await press('.dup-link-btn', ['A-1', 'A-2'], 'A-1');
    check('Link with two songs of one songbook is refused in words and sends nothing',
        oneBook.posts.length === 0 && /same songbook/.test(oneBook.toasts[0] || '') && /Merge|Dismiss/.test(oneBook.toasts[0] || ''));

    const dismiss = await press('.dup-dismiss-btn', [], null, true);
    check('Dismiss sends the card\'s groups', dismiss.posts.length === 1 && new URLSearchParams(dismiss.posts[0]).get('blocks') === 'A-1,B-1|C-1');

    /* 3. The server refuses too, before anything is written. */
    const block = (name, next) => page.slice(page.indexOf("if ($action === '" + name + "')"), page.indexOf("if ($action === '" + next + "')"));
    check('the server refuses a link of fewer than two songs',
        /count\(\$ids\) < 2\)[\s\S]*?http_response_code\(400\)[\s\S]*?exit;/.test(block('link', 'unlink')));
    check('the server refuses a merge that does not name two different songs',
        /\$survivor === '' \|\| \$duplicate === '' \|\| \$survivor === \$duplicate\)\s*\{\s*http_response_code\(400\);\s*echo json_encode\(\['error' => 'Pick at least two songs/.test(block('merge', 'link')));

    process.exit(fail ? 1 : 0);
})();
