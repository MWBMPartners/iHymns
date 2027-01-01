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
    .replace('<?= json_encode($csrf) ?>', '"t"')
    .replace(/<\?= json_encode\(userHasEntitlement\('confirm_public_domain', \$role\)\) \?>/, 'true');

/* D-236 — the page first asks what the merge would move; here, nothing. */
const nothingArriving = () => Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true, arriving: [] }) });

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

    /* 4. #2441 step 5 — different words are asked about again, naming both songs. */
    async function mergeDiffer(secondAnswer) {
        const seen = { asked: [], posts: [], toasts: [], removed: false };
        let click = null;
        const ticked = ['A-1', 'B-1'].map((value) => ({ value, dataset: { book: value.split('-')[0] } }));
        const rows = ticked.map((t) => ({ dataset: { song: t.value }, querySelector: () => ({ textContent: 'Song of ' + t.value }) }));
        const form = {
            querySelectorAll: (s) => (s === '.dup-pick:checked' ? ticked : s === 'tr[data-song]' ? rows : []),
            querySelector: () => ({ value: 'A-1' }),
        };
        const button = {
            dataset: {},
            closest: (s) => (s === '.dup-form' ? form : { remove: () => { seen.removed = true; } }),
            addEventListener: (_e, fn) => { click = fn; },
        };
        vm.runInNewContext(script, {
            window: {
                iHymnsToast: { show: (m) => seen.toasts.push(m) },
                iHymnsConfirm: { confirm: (o) => { seen.asked.push(o.body); return Promise.resolve(seen.asked.length === 1 || secondAnswer); } },
            },
            document: { querySelectorAll: (s) => (s === '.dup-merge-btn' ? [button] : []), querySelector: () => null },
            fetch: (_url, o) => {
                const sent = new URLSearchParams(String(o.body));
                if (sent.get('action') === 'merge_preview') { return nothingArriving(); }
                seen.posts.push(sent);
                const yes = sent.get('confirmDifferent') === '1';
                return Promise.resolve({ ok: yes, json: () => Promise.resolve(yes ? { success: true } : { error: 'no', reason: 'words_differ' }) });
            },
            URLSearchParams,
            setTimeout: () => {},
        });
        await click();
        return seen;
    }
    const no = await mergeDiffer(false);
    check('different words are asked about again, naming both songs',
        no.asked.length === 2 && no.asked[1].includes('Song of A-1') && no.asked[1].includes('Song of B-1'));
    check('saying no merges nothing', no.posts.length === 1 && !no.posts[0].has('confirmDifferent') && !no.removed);
    const yes = await mergeDiffer(true);
    check('saying yes sends confirmDifferent', yes.posts.length === 2 && yes.posts[1].get('confirmDifferent') === '1' && yes.removed);

    /* 4b. Saying no to one of several carries on with the rest. */
    {
        const posts = [];
        const toasts = [];
        let asked = 0;
        let click = null;
        const ticked = ['A-1', 'B-1', 'C-1'].map((value) => ({ value, dataset: { book: value.split('-')[0] } }));
        const form = {
            querySelectorAll: (s) => (s === '.dup-pick:checked' ? ticked : []),
            querySelector: () => ({ value: 'A-1' }),
        };
        const button = { dataset: {}, closest: () => form, addEventListener: (_e, fn) => { click = fn; } };
        vm.runInNewContext(script, {
            window: {
                iHymnsToast: { show: (m) => toasts.push(m) },
                iHymnsConfirm: { confirm: () => Promise.resolve(++asked === 1) },
            },
            document: { querySelectorAll: (s) => (s === '.dup-merge-btn' ? [button] : []), querySelector: () => null },
            fetch: (_url, o) => {
                const sent = new URLSearchParams(String(o.body));
                if (sent.get('action') === 'merge_preview') { return nothingArriving(); }
                posts.push(sent);
                const ok = sent.get('duplicate_id') === 'C-1';
                return Promise.resolve({ ok, json: () => Promise.resolve(ok ? { success: true } : { error: 'no', reason: 'words_differ' }) });
            },
            URLSearchParams,
            setTimeout: () => {},
        });
        await click();
        check('saying no to one song still merges the next',
            posts.map((p) => p.get('duplicate_id')).join() === 'B-1,C-1' && posts.every((p) => !p.has('confirmDifferent')));
        check('and says how many were merged and left', /Merged 1 song\(s\) into A-1; 1 left/.test(toasts[0] || ''));
    }

    /* 4c. D-236 — files or chords arriving on confirmed music are asked about with the shared dialog. */
    async function mergeArriving(choice, theirs = false) {
        const seen = { posts: [], dialogs: [] };
        let click = null;
        const ticked = ['A-1', 'B-1'].map((value) => ({ value, dataset: { book: value.split('-')[0] } }));
        const form = {
            querySelectorAll: (s) => (s === '.dup-pick:checked' ? ticked : []),
            querySelector: () => ({ value: 'A-1' }),
        };
        const button = { dataset: {}, closest: (s) => (s === '.dup-form' ? form : { remove: () => {} }), addEventListener: (_e, fn) => { click = fn; } };
        vm.runInNewContext(script, {
            window: {
                iHymnsToast: { show: () => {} },
                iHymnsConfirm: { confirm: () => Promise.resolve(true), choose: (o) => { seen.dialogs.push(o); return Promise.resolve(choice); } },
            },
            document: { querySelectorAll: (s) => (s === '.dup-merge-btn' ? [button] : []), querySelector: () => null },
            fetch: (_url, o) => {
                const sent = new URLSearchParams(String(o.body));
                if (sent.get('action') === 'merge_preview') {
                    return Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true, removedMusicConfirmed: theirs, arriving: [{ key: 'file:7', label: 'Audio: x.mp3' }, { key: 'chords:3:ab', label: 'Chords on 2 lines' }] }) });
                }
                seen.posts.push(sent);
                return Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true }) });
            },
            URLSearchParams,
            setTimeout: () => {},
        });
        await click();
        return seen;
    }
    const arrYes = await mergeArriving('yes');
    check('what is arriving is listed in the dialog', arrYes.dialogs.length === 1
        && arrYes.dialogs[0].body.includes('Audio: x.mp3') && arrYes.dialogs[0].body.includes('Chords on 2 lines'));
    check('yes sends the keys that were shown', arrYes.posts.length === 1 && arrYes.posts[0].get('arrivingPublicDomain') === 'yes'
        && arrYes.posts[0].get('arrivingShown') === 'file:7,chords:3:ab');
    check('nothing is said about the removed copy\'s music when it was not confirmed', !/confirmed as out of copyright too/.test(arrYes.dialogs[0].body));
    check('a confirmed removed copy is said in the dialog', /The music of B-1 was confirmed as out of copyright too\./.test((await mergeArriving('stay', true)).dialogs[0].body));
    const arrNo = await mergeArriving('no');
    check('no merges without a yes', arrNo.posts.length === 1 && !arrNo.posts[0].has('arrivingPublicDomain'));
    check('"Do not merge" (or closing the dialog) sends no merge', (await mergeArriving('stay')).posts.length === 0);

    /* 4d. #2508 — nothing is deleted: what stays on the removed copy is said, never asked about. */
    async function mergeStaying(accept, refuse) {
        const seen = { asked: [], posts: [], notes: [] };
        let click = null;
        const ticked = ['A-1', 'B-1'].map((value) => ({ value, dataset: { book: value.split('-')[0] } }));
        const form = {
            querySelectorAll: (s) => (s === '.dup-pick:checked' ? ticked : []),
            querySelector: () => ({ value: 'A-1' }),
        };
        const card = { remove: () => {}, parentNode: { insertBefore: (n) => { seen.notes.push(n); return n; } } };
        const button = { dataset: {}, closest: (s) => (s === '.dup-form' ? form : card), addEventListener: (_e, fn) => { click = fn; } };
        vm.runInNewContext(script, {
            window: {
                iHymnsToast: { show: () => {} },
                iHymnsConfirm: { confirm: (o) => { seen.asked.push(o.body); return Promise.resolve(seen.asked.length === 1 || accept); } },
            },
            document: {
                querySelectorAll: (s) => (s === '.dup-merge-btn' ? [button] : []), querySelector: () => null,
                createElement: () => ({ style: {}, setAttribute() {}, appendChild() {} }),
            },
            fetch: (_url, o) => {
                const sent = new URLSearchParams(String(o.body));
                if (sent.get('action') === 'merge_preview') { return nothingArriving(); }
                seen.posts.push(sent);
                const ok = !refuse || sent.get('confirmDifferent') === '1';
                return Promise.resolve({ ok, json: () => Promise.resolve(ok ? { success: true, leftOnRemoved: ['G - one lantern'] } : { error: 'no', ...refuse }) });
            },
            URLSearchParams,
            setTimeout: () => {},
        });
        await click();
        return seen;
    }
    const kept = await mergeStaying(true);
    check('the first question promises nothing is deleted', kept.asked.length === 1
        && /Deleted songs/.test(kept.asked[0]) && /nothing is deleted/.test(kept.asked[0]) && !/cannot be undone/.test(kept.asked[0]));
    check('what did not move is said on the page', kept.notes.length === 1 && /G - one lantern/.test(kept.notes[0].textContent || ''));
    const stays = await mergeStaying(true, { reason: 'words_differ', lost: ['Presenter note: softly'], chordsLost: ['C - two kettles'] });
    check('different words: what stays on the removed copy is listed', stays.asked.length === 2
        && /stay only on B-1:\nPresenter note: softly\nC - two kettles/.test(stays.asked[1]) && !/delet.*cannot/i.test(stays.asked[1]));
    check('saying yes sends confirmDifferent and no "delete" answer', stays.posts.length === 2 && stays.posts[1].get('confirmDifferent') === '1'
        && !stays.posts[1].has('confirmWordsLost') && !stays.posts[1].has('confirmChordsLost'));

    /* 4e. #2508, D-238 — one question for the whole run about the details nobody can be sure of. */
    async function mergeAsking({ choices, ticked = false, stale = false, dropped = false, ids = ['A-1', 'B-1', 'C-1', 'D-1'] }) {
        const seen = { posts: [], dialogs: [], previews: 0, notes: [] };
        let click = null;
        const picks = ids.map((value) => ({ value, dataset: { book: value.split('-')[0] } }));
        const form = {
            querySelectorAll: (s) => (s === '.dup-pick:checked' ? picks : []),
            querySelector: () => ({ value: 'A-1' }),
        };
        const card = { remove: () => {}, parentNode: { insertBefore: (n) => { seen.notes.push(n); return n; } } };
        const button = { dataset: {}, closest: (s) => (s === '.dup-form' ? form : card), addEventListener: (_e, fn) => { click = fn; } };
        const ask = (id, extra = '') => [{ key: 'subtitle:' + id + extra, kind: 'subtitle', label: 'Subtitle of ' + id + extra, why: 'the song you keep has none' }];
        vm.runInNewContext(script, {
            window: {
                iHymnsToast: { show: () => {} },
                iHymnsConfirm: { confirm: () => Promise.resolve(true), choose: (o) => { seen.dialogs.push(o); return Promise.resolve(choices[seen.dialogs.length - 1]); } },
            },
            document: {
                querySelectorAll: (s) => (s === '.dup-merge-btn' ? [button] : []),
                querySelector: (s) => (s === '.dup-copy-unsure' ? { checked: ticked } : null),
                createElement: () => ({ style: {}, setAttribute() {}, appendChild() {} }),
                createTextNode: () => ({}),
            },
            fetch: (_url, o) => {
                const sent = new URLSearchParams(String(o.body));
                const id = sent.get('duplicate_id');
                if (sent.get('action') === 'merge_preview') {
                    seen.previews++;
                    return Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true, arriving: [], details: { ask: ask(id).concat(dropped ? [{ key: 'field_copyright:' + id, kind: 'field_copyright', label: 'Copyright of ' + id, why: 'x' }] : []), stay: [{ label: 'Tune of ' + id }] } }) });
                }
                seen.posts.push(sent);
                const again = stale && seen.posts.length === 1;
                return Promise.resolve({ ok: !again, json: () => Promise.resolve(again
                    ? { error: 'no', reason: 'details_ask', details: { ask: ask(id, 'x'), stay: [] } }
                    : { success: true, detailsCopied: sent.get('detailsCopy') ? ['Subtitle of ' + id] : [] }) });
            },
            URLSearchParams,
            setTimeout: () => {},
        });
        await click();
        return seen;
    }
    const sentCopy = (r) => r.posts.map((p) => p.get('detailsCopy')).join();
    const all = await mergeAsking({ choices: ['all'] });
    check('three songs are asked about in one dialog that names each and what stays', all.dialogs.length === 1
        && ['B-1', 'C-1', 'D-1'].every((id) => all.dialogs[0].body.includes('Subtitle of ' + id) && all.dialogs[0].body.includes('Tune of ' + id)));
    check('its buttons are the four of the plan', all.dialogs[0].choices.map((c) => c.id).join() === 'all,each,none,stay');
    check('Copy all sends every shown key as accepted', all.posts.length === 3 && sentCopy(all) === 'subtitle:B-1,subtitle:C-1,subtitle:D-1'
        && all.posts.every((p) => p.get('detailsShown') === p.get('detailsCopy')));
    check('and what was copied is said on the page', /Subtitle of D-1/.test((all.notes[0] || {}).textContent || ''));
    const none = await mergeAsking({ choices: ['none'] });
    check('Copy none shows the keys and accepts none', none.posts.length === 3 && sentCopy(none) === ',,'
        && none.posts.every((p) => p.get('detailsShown') !== null));
    check('"Do not merge" (or closing the dialog) sends no merge', (await mergeAsking({ choices: ['stay'] })).posts.length === 0);
    const each = await mergeAsking({ choices: ['each', 'all', 'none', 'stay'] });
    check('song by song: each is asked and answered on its own', each.dialogs.length === 4 && each.posts.length === 2
        && sentCopy(each) === 'subtitle:B-1,' && each.posts.map((p) => p.get('duplicate_id')).join() === 'B-1,C-1');
    const one = await mergeAsking({ choices: ['none'], ids: ['A-1', 'B-1'] });
    check('one song has no "song by song" button', one.dialogs[0].choices.map((c) => c.id).join() === 'all,none,stay');
    const quick = await mergeAsking({ choices: [], ticked: true });
    check('with the page box ticked nothing is asked and everything is copied', quick.dialogs.length === 0 && quick.posts.length === 3
        && quick.posts.every((p) => p.get('detailsShown') === p.get('detailsCopy')) && quick.notes.length === 1);
    const changed = await mergeAsking({ choices: ['all', 'none'], stale: true });
    check('a changed question is asked again for that song only', changed.dialogs.length === 2
        && changed.dialogs[1].title.includes('B-1') && changed.posts.length === 4 && changed.posts[1].get('detailsShown') === 'subtitle:B-1x'
        && changed.posts[1].get('detailsCopy') === '' && changed.posts[2].get('detailsCopy') === 'subtitle:C-1');
    const first = /only the first/i;
    check('two songs offering the same detail: the box says only the first is used', first.test(all.dialogs[0].body)
        && each.dialogs.slice(1, 3).every((d) => first.test(d.body)));
    check('and says nothing of it for one song', !first.test(one.dialogs[0].body));
    const gone = await mergeAsking({ choices: ['none', 'all'], stale: true, dropped: true });
    check('a no to a question that has gone is still sent', gone.posts[1].get('detailsShown') === 'subtitle:B-1x,field_copyright:B-1'
        && gone.posts[1].get('detailsCopy') === 'subtitle:B-1x');

    /* 5. #2441 step 6 — Auto-link lists first, ticks nothing, then sends the ticked groups. */
    const made = [];
    const el = (tag) => {
        const node = {
            tag, children: [], className: '', textContent: '', value: '', checked: false, disabled: false,
            appendChild(c) { this.children.push(c); return c; },
            addEventListener(_e, fn) { this.click = fn; },
            focus() {},
        };
        made.push(node);
        return node;
    };
    const panel = el('div');
    panel.querySelectorAll = () => made.filter((n) => n.tag === 'input' && n.checked);
    const auto = el('button');
    const posts = [];
    const counts = { skippedConflict: 2, skippedDismissed: 3, skippedNotCounterpart: 0 };
    /* Three songs: the doubt is between the second and third, not with the first. */
    const trio = {
        key: 'k3', linkable: true, codes: ['ccli'], target: 'new',
        songs: ['A-1', 'B-1', 'C-1'].map((id) => ({ id, title: 'Lantern', songbook: id[0], linked: false })),
        pairs: [{ a: 'A-1', b: 'B-1', words: 'altered' }, { a: 'A-1', b: 'C-1', words: 'unknown' }, { a: 'B-1', b: 'C-1', words: 'unknown' }],
    };
    const group = (key, linkable) => ({
        key, linkable, codes: ['ccli'], target: 'new',
        songs: [{ id: 'A-1', title: '<b>Kettle</b>', songbook: 'A', linked: false }, { id: 'B-1', title: 'Kettle', songbook: 'B', linked: false }],
        pairs: [{ a: 'A-1', b: 'B-1', words: linkable ? 'same' : 'different' }],
    });
    vm.runInNewContext(script, {
        window: { iHymnsToast: { show: () => {} }, iHymnsConfirm: { confirm: () => Promise.resolve(true) } },
        document: {
            querySelectorAll: () => [],
            querySelector: (s) => (s === '.dup-autolink-btn' ? auto : s === '.dup-autolink-panel' ? panel : null),
            createElement: el,
            createTextNode: (t) => ({ tag: '#text', textContent: t, children: [] }),
        },
        fetch: (_url, o) => {
            posts.push(new URLSearchParams(String(o.body)));
            return Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true, listed: true, groups: [group('k1', true), group('k2', false), trio], counts, songsLinked: 2, groupsCreated: 1 }) });
        },
        URLSearchParams,
        setTimeout: () => {},
        encodeURIComponent,
    });
    const tick = () => new Promise((r) => setImmediate(r));
    auto.click(); await tick(); await tick();
    const ticks = made.filter((n) => n.tag === 'input');
    check('the first press only lists', posts.length === 1 && posts[0].get('action') === 'auto_link' && !posts[0].has('groups'));
    check('nothing in the list arrives ticked', ticks.length === 3 && ticks.every((t) => !t.checked));
    check('a group with different words cannot be ticked', ticks.length === 3 && !ticks[0].disabled && ticks[1].disabled);
    check('a title is shown as text', made.some((n) => n.tag === 'a' && n.textContent.startsWith('<b>Kettle</b>')));
    const said = made.filter((n) => n.tag === 'li').map((li) => li.children.map((c) => c.textContent).join(''));
    check('an answer about the first song reads "with" and "from"',
        said.includes('Kettle (B, B-1): different words from A-1') && said.includes('Lantern (B, B-1): some of the words are the same as A-1'));
    check('a doubt between two later songs is shown too',
        said.includes('Lantern (C, C-1): words could not be compared with A-1; words could not be compared with B-1'));
    const lines = made.map((n) => n.textContent);
    check('what was left out is said, and nothing that was not',
        lines.includes('Left out because the songs are already in different linked groups: 2.')
        && lines.includes('Left out because a curator has dismissed the match: 3.')
        && !lines.some((t) => t.includes('different songbooks')));
    const sets = made.filter((n) => n.tag === 'fieldset');
    check('each group\'s fieldset starts with a legend', sets.length === 3
        && sets.every((f, i) => f.children[0].tag === 'legend' && f.children[0].textContent.startsWith('Group ' + (i + 1))));
    const go = made.find((n) => n.className.includes('dup-autolink-go'));
    go.click(); await tick();
    check('pressing Link with nothing ticked sends nothing', posts.length === 1);
    ticks[0].checked = true;
    go.click(); await tick();
    check('the second press sends the ticked group only', posts.length === 2 && posts[1].get('groups') === 'k1');

    process.exit(fail ? 1 : 0);
})();
