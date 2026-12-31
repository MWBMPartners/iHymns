# Linked song details: the screens (#2441, steps 12 to 15)

**Date:** 31 December 2026. **Status:** built to step 14; see the closing line. **Planned by:** Opus. **Built by:** Sonnet, medium effort. **Reviewed by:** Opus at high effort, then Codex.

The same song can be in several songbooks. Each copy keeps its own details (D-157). The code to compare copies, preview a copy-across, do it, undo it and mark a difference as correct is built (`appWeb/public_html/includes/linked_details.php`) and has API actions. No screen uses it yet. This plan covers the screens and the few backend gaps they need closed first.

**Decisions followed, not reopened:** D-157, D-158, D-183, D-187, D-188, D-193, D-194, D-018, D-019; project rules 13, 29, 33, 34, 35, 48, 58, 59. Search `docs/decisions/` for the wording.

## 1. Where things live

| Place | What is added | Who sees it |
|---|---|---|
| **New page `/manage/linked-songs`** ("Linked songs", in the Songs menu after Find Duplicates) | The list of linked songs that disagree, and the compare-and-copy screen for one set | `edit_songs` |
| **Find Duplicates** | A link to the new page. After "Link" works, a "Compare details" link | as today |
| **Song editor** | One quiet line after a save, and a "Compare details" link in the Links tab | as today |

A new page, not a fourth Find Duplicates tab: that page is about finding songs that might be the same; this one is about songs already known to be.

**Permissions, the same as the API actions:**

- Compare, answer the words and music questions, mark a difference correct, join two sets: `edit_songs`.
- Preview, copy, undo: `bulk_edit_songs`. Without it the page is compare only, with the line "You can compare these songs. Copying details needs the bulk edit permission."
- Confirm out of copyright: `confirm_public_domain`. Without it that part is not shown.

**Files:** `manage/linked-songs.php` (a thin page: gate, nav, headings, empty containers), `js/modules/linked-songs.js` (screen) and `js/modules/linked-songs-state.js` (pure decisions, no page access, so Node can test it). All data comes from `/api`. Values are put on the page as text, never as HTML.

**Address:** `?song=ID` opens a set; `&source=ID` picks the copy to copy from. No `song` shows the list. Every link to the page uses these names.

## 2. The list (no `?song=`)

Linked songs whose details are out of step, 25 sets at a time. Each row: title, the copies (songbook and number), which details differ, and "Compare".

- A switch: "Only those out of step" (default) or "All linked songs".
- The page says how far it looked: "Checked 140 sets of linked songs. 25 are out of step." with "Check more". It never shows a total it has not worked out.
- Differences marked as correct do not count.
- Sets over 51 songs are listed with "Too many copies to check in one go" and "Compare", which opens the chooser in section 3.
- Nothing found, all checked: "All linked songs have matching details, or their differences are marked as correct."

This needs a new read action (step 12a).

## 3. One set of linked songs (`?song=ID`)

Top to bottom:

1. **Copy from.** Choose the copy to copy from. The suggested one says "Suggested". If the person has already made choices, changing it asks first (`iHymnsConfirm`), because the choices are lost.
2. **One card per other copy.** Heading: title, songbook, number, "Open in editor" (new tab). Its notes are shown, such as "Linked automatically" or that it is a translation. Then only the details that differ:

   | Detail | In this copy | In the song you copy from | What to do |
   |---|---|---|---|
   | Composer | (blank) | A. Person | Fill in |
   | Themes | Praise | Praise, Prayer | Add what is missing |

   - "What to do" is a normal drop-down with only what the API offers for that detail: Leave as it is, Fill in, Add what is missing, Replace. It starts on the planner's own suggestion (`tick`). D-187's "nothing is ticked" is about Find Duplicates only. Nothing is written until the final button.
   - A warning is written under the detail, never shown by colour alone.
   - "Show matching details" opens the rest.
3. **Are the words the same? Is the music the same?** Per copy: the current answer, where it came from and the facts behind it. Buttons for the allowed answers (words: same, slightly altered, different, not sure; music: same, different, not sure). An answer that no longer holds says "The words have changed since this was answered. Please look again." "Look at the words" shows both sets of words side by side, stacked on a phone. No match score is shown (D-183).
4. **"This difference is correct"** beside each difference. The detail then moves to "Marked as correct", with who, when and "Take back".
5. **Choose for all copies.** Pick a detail and an action and set it on every copy that offers it; or "Leave everything as it is".
6. **Preview** (section 4), then **History** (section 5), **Out of copyright** (section 6), **Join with another song** (section 7).

**More than 51 copies:** the API refuses and sends the member list. Show it with tick boxes: "Choose up to 50 copies to compare with this one."

## 4. Preview and copy

1. When a set opens, for people who may copy: ask for a preview with no `choices`, naming the `songIds`, to get the starting choices.
2. "Preview" sends the person's choices. The result, per copy: detail, before, after.
3. **Warnings sit above the table and are repeated on the final button's confirm box.** For a copy confirmed as out of copyright (D-194): "[Song] is confirmed as out of copyright. You are about to change its [details]. The confirmation stays. Check it is still right." Use the `message` the API sends; do not write a second version. It is a warning, not a block.
4. The button names the size of the change: "Copy 6 details to 3 songs". It sends back `sourceId`, `choices`, `fingerprints` and `previewKey` exactly as the preview gave them.
5. Changing any choice, answer, mark or the copy-from song throws the preview away. The button is off until the next preview.
6. While copying, the button is off, so a double press sends one request.

**All or nothing:** a copy either writes every chosen detail or none. The page must never say "some were copied".

**After it works:** "Copied 6 details to 3 songs." with "Undo", focus moved to that message, and the set loaded again.

## 5. History and undo

The latest 50 copies for this set, newest first: who, when (shared time formatter), from which song, to which songs, what changed, and "Undo". An undo from History asks first; the button straight after copying does not.

The message comes from `restored` and `left`, **never** from "undone by", which is filled in even when nothing was put back (#2480 item 5):

| Result | Message |
|---|---|
| All put back | "Undone. 6 details are back as they were." |
| Some | "4 details are back as they were. 2 were left alone:" and each song, detail and reason (changed since, song removed, could not be put back). "Undo" stays, so it can be tried again. |
| None | "Nothing was put back:" and the same list |

Any `notes` are shown too. If a set was split, the same copy appears in the history of both halves. That is expected (#2484 item 2); one help line says so.

## 6. Out of copyright

Asked for by the owner on #2441 (29 December). For people with `confirm_public_domain`. A table of the copies: words and music each shown as "Not marked", "Marked, not confirmed" or "Confirmed".

- Two separate buttons: "Confirm words", "Confirm music". Nothing starts ticked; any copy can be left out.
- Only a copy already marked as out of copyright can be ticked. The others say "Mark this in the editor first". This page never marks a copy itself.
- Uses the existing `admin_pd_confirm`; Undo is its `unconfirm`, sent only for the songs that reply says it changed.
- Copying details never confirms anything, and never removes a confirmation (D-194).

## 7. Join with another song

"Join with another song" uses the shared song search. The preview shows both sets in full and marks songs that have been removed. The confirm box says: "This joins 3 songs with 2 songs. It cannot be undone in one step; you can unlink songs one at a time." It sends exactly one song from each set, then `preview:false` with the `groups` from the preview.

| Reply | Message |
|---|---|
| 422 `same_songbook` | "Both sets have a song from [songbook]. Two songs in one songbook cannot be linked." (D-193) Nothing happens. |
| 409 `changed_since_preview` | "These links changed while you were looking. Here they are now." Preview again. |
| 409 `not_two_groups` | The reply does not say which of two things is true. If the chosen song is in the set on screen: "These songs are already linked." Otherwise: "That song is not linked to anything yet", with a Link button (`admin_song_link`) |
| 400 or 404 | "That song could not be found. Choose another." |

## 8. Editor

**The quiet line (D-158),** beside the "All changes saved" text, after a successful save by hand or by auto-save:

- "Also in 3 other songbooks. 2 have different details. **Compare**"
- "Also in 3 other songbooks, with the same details."
- Nothing at all if the song is not linked, the request fails, or the person has moved to another song.

It is never a pop-up, takes no focus and changes nothing. Saves close together make one request, sent after the last. It only reads. "Compare" opens the page in a new tab with this song as the copy to copy from.

**Links tab:** when the song is linked, "Compare details" sits beside the list of linked songs.

## 9. Every state

The screen decides by HTTP status and `reason`, never by the server's sentence (rule 35).

| State | What the person sees |
|---|---|
| Loading | "Comparing linked songs", announced once to screen readers |
| Nothing differs | "These songs have the same details." History and the other parts stay |
| Every difference marked correct | "Every difference here is marked as correct." with that list open |
| Differs, but nothing can be copied this way (this copy has more, or the copy-from song is blank) | "The other song has nothing to add." with "Copy from this one instead" and "This difference is correct" |
| Detail not available on this site | "Not available on this site yet"; no drop-down |
| Not linked (409 `not_linked`) | "This song is not linked to another." Links to Find Duplicates and the editor |
| Not found (404) | "That song no longer exists." and the list |
| Not ready (409 `not_ready`) | "This site's database needs an update first." A link to the database page for people who may use it |
| Nothing chosen (422 `nothing_chosen`) | Stopped before sending: "Choose at least one detail to copy." |
| Not offered (422 `not_offered`) | Names the song and detail; loads the set again |
| **Out of date (409 `changed_since_preview`)** | "Nothing was copied. These songs changed since your preview:" with their names. Loads again, keeps choices still offered, lists the ones dropped, asks for a new preview. Never copies by itself |
| 409 `not_as_previewed` | "Nothing was copied, because the result would not match the preview." Preview again |
| Bad value or would not match (422) | "Nothing was copied." and the song and detail that stopped it |
| Server error | "Nothing was copied. Please try again." Choices kept |
| Connection lost while copying | "We could not tell whether the copy finished." History is loaded and shown first, then trying again is allowed. Never a repeat by itself |
| Undo already done (409 `already_undone`) | "This was already undone." History loaded again |
| Mark or answer refused (409, 422) | "This changed while you were looking." Loads again |
| Signed out (401) | The usual signed-out message with sign in; choices stay on the page |
| Not allowed (403) | "You do not have permission to do this." |

**Accepted differences** return to the open list by themselves when either copy's value changes. The API does not say it was marked before, so the page shows it as an ordinary difference.

**Leaving the page** with choices not yet copied asks first, using `js/modules/unsaved-changes.js`. Opening a set and changing nothing does not count.

**Accessibility (WCAG 2.2 AA):** a heading per copy; each drop-down's label names the detail and the song; one polite live region; focus goes to the result or the error; everything works by keyboard; 44px targets; tables use `admin-table-responsive` and sortable headers; checked in light, dark and high contrast at 320px wide.

## 10. Build steps

Each step: tests first and seen failing, then the code, then break the code on purpose to prove the test fails. Each is one commit, reviewed before the next. An `orphan-allowlist.php` line goes in the step whose screen first calls that action, no earlier.

**12a. Backend first** (Sonnet)

1. New `GET admin_linked_details_groups` (`edit_songs`; `after`, `all`). Goes through linked sets in id order. Split today's compare into "load the songs" and a pure "compare them", so many small sets share one load of up to 51 songs. Stop at 25 rows, 500 songs or 3 seconds, always finishing the current set. Returns `groups`, `checked`, `next`. Skips sets with one song left. No second copy of the compare rules.
2. An optional `words=ID` on `admin_linked_details` returns the words of the copy-from song and that one other copy, already in the comparison. Words are otherwise still left out.
3. A signed-out caller gets 401 `signed_out`, not 403, on these actions and `admin_song_link_join`. Existing tests expect 403: change them in the same commit.
4. #2488 item 3: the database card can say "done" while the code says "not ready", because an old key is still there. The card must check what `linkedDetailsDifferencesReady()` checks.
5. Merging two songs: `duplicate_song_admin.php` does not name the four linked-details tables, so the removed copy's history, answers and marks look lost. Prove it with a real-database test first. If proved: move the history to the kept song; drop answers and marks about the removed copy, because they were about different words and values; say so in the merge preview.
6. Update `api-docs.yaml` and the action coverage lists.

*Tests:* `test-linked-details-groups.php` on a real database (a set over 51, one song left, a set across a page break, accepted differences, nothing listed twice or missed); additions to `test-linked-details-core.php` and the API gate tests. *Break:* stop in the middle of a set; ignore accepted marks.

**12b. Page: compare, answers, marks** (Sonnet)

The page, menu entry, help section, set view, source picker, the over-51 chooser and the section 9 states that apply. Remove allowlist lines `admin_linked_details` and `admin_linked_details_mark`.
*Tests:* `tests/test-linked-songs-state.js` (each status and reason to its state; nothing to add; dropped choices) and `tests/php/test-linked-songs-page.php` (gate equals menu entry; copying hidden without `bulk_edit_songs`; reads `song` and `source`; no `innerHTML` with values). *Break:* swap two reasons; loosen the gate.

**12c. Preview, copy, undo, history** (Sonnet)

Sections 4 and 5. Remove `admin_linked_details_preview`, `_apply` and `_undo`.
*Tests:* a changed choice throws the preview away; copy sends the preview's four values untouched; D-194's message shows above the table and in the confirm box; every undo message comes from `restored` and `left`; a lost connection loads History and does not send again. *Break:* keep the old preview after a change; use `batchStatus` for the undo message.

**12d. The list** (Sonnet)

Section 2. *Tests:* "Check more" carries on from `next`; the count is what was checked; the empty message shows only when everything was checked.

**13. Join, and the Find Duplicates links** (Sonnet)

Section 7. Remove `admin_song_link_join`. *Tests:* never joins without a preview; sends one song from each set; each reply's message. *Break:* send without `groups`.

**14. Editor line and out of copyright** (Sonnet; two commits)

Sections 8 and 6. *Tests:* one request for several quick saves; a late reply for another song is ignored; a failure shows nothing; only marked copies can be ticked; words and music are sent separately; undo sends only the songs changed. *Break:* drop the "same song" check; tick copies at the start.

**15. Documents and final check** (Haiku for the edits, Opus for the review)

`manage/help.php`, `wiki/Find-Duplicates.md` and a new `wiki/Linked-Songs.md`, `CHANGELOG.md`, `docs/HANDOFF.md`, comments on #2441, #2480, #2484 and #2488, and a closing line here. Not `WHATS-NEW.md`: only administrators see this. Then the polish checklist and a real browser pass (keyboard, phone width, screen reader). Anything not done is written as **NOT RUN**.

**Order:** 12a first. 12b, 12c and 12d in order. 13 and 14 need 12b. 15 last.

**Before any live copying:** run the existing real-database tests with `IHYMNS_TEST_DSN` set. Without it their database parts skip.

## 11. Settled from existing principles, not owner decisions

- A new page, not a fourth tab.
- Drop-downs start on the planner's suggestion; nothing is written without a preview and a press.
- Joining warns that it has no one-step undo; no new undo is built.
- Only already-marked copies can be confirmed as out of copyright.

## 12. Left out

- Finding songs that are linked but whose words differ a lot. It relies on word matching that is not tested yet (D-183; section 9 of `title-and-words-matching-2441.md`). File an issue.
- Changing "undone by" on the server (#2480 item 5). The screen does not rely on it.
- Any change to how matches are scored.

---

**Closing line (31 December 2026):** steps 12a to 14 are built on `chore/llm-rules-v3.8.0`, not released. Step 15: help, wiki pages in `wiki/` and changelog written; the GitHub wiki was not updated, and the polish checklist and real browser pass (keyboard, phone width, screen reader) are **NOT RUN**.
