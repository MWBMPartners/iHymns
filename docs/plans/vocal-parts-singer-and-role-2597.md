# Who sings: a role, a musician, or both (#2597, part of #2073)

**Goal.** In the Song Editor's "Who sings" panel, any lines or words can be given a **role** (Lead, Women, Choir), a **musician**
(Anna Smith), or **both**. Either one is enough; only leaving both empty is refused.

**Owner requirement, 1 January 2027 (decided):** "Can we have it so you can add either the role or the Musician or both?"
Recorded as D-253.

**The owner had not misunderstood.** The original #2073 plan designed a musician search here. It was left out because no
editor search returned a musician's id, so only a typed name was built, and only as a role called "Named singer".

**Status:** plan only. One owner question (section 9); only step 5 waits for it.

## 1. What is true today (read from the code)

- One `tblVocalParts` row already holds `PartKind` (role), `Label`, `MusicianId` and `SingerName`. **No new schema is needed.**
- `PartKind` cannot be empty, but the existing value `named-singer` already means "a person, no role". We keep it for that.
- The API already accepts a musician or a name with any role. Only the panel stops it.
- `vocalPartsDisplayLabel()` shows the first of: label, typed name, musician's name, role. So a name hides the role.
- **Trap 1: naming a singer would rename other lines.** For every role except "Named singer", the "does this part exist?"
  check compares role and label only. Adding "Lead, Anna" would find the song's plain "Lead" part and turn all its lines into Anna's.
- **Trap 2: the link is lost when musicians are merged.** `musicianMergeExecute()` does not move `tblVocalParts.MusicianId`, so
  the database empties it. Deleting a musician empties it too. With no typed name stored, the singer disappears.
- **Trap 3: the panel redraws on every tick.** Each redraw rebuilds the controls, so a chosen role or half-typed name would reset.

## 2. The editor

```
Who sings                       Lines 1-2: Lead: Anna Smith · Lines 3-4: Women
 [x] Line 1: Amazing grace...
 [x] Line 2: That saved a wretch...

 Already in this song:  (Lead: Anna Smith)  (Women)  (Ben Jones)

 Choose a role, a musician, or both.
 Role [ Lead        v ]    Musician [ Search Musicians...        ] [Clear]
 Readers will see:  Lead: Anna Smith
 [ ] Echo / background     [ ] Add to any voices already on these lines
 [ Assign to 2 lines ]
```

- **Role** and **Musician** are always visible, side by side, and neither is marked as required.
- Role starts on **"No role"**, the first item. It must not start on "Lead", or picking only a musician would save a role nobody chose.
  "Named singer" leaves the list, because "No role" plus a musician is the same thing.

| Role | Musician | On Assign |
|---|---|---|
| Women | empty | Saves the role |
| No role | Anna Smith | Saves the person |
| Lead | Anna Smith | Saves both |
| No role | empty | Saves nothing. Says "Choose a role, a musician, or both." beside the two fields |

- **Already in this song** buttons reuse an existing part in one press. They replace the "This song's parts" half of the old list.
- **Readers will see** updates as choices change, using the same wording rule as the server.
- **Musician** searches from two letters. A name that is not there can still be used (section 9).
- "Group" keeps its number box. The word picker uses the same two fields; its button reads "Assign to words".
- Two soloists on one line are two parts: assign the first, then the second with "Add to any voices" ticked.
- **Manage parts:** each row has Role, Musician, "Shown as" (today's label) and Delete. Either can be added, changed or removed
  later, but not both removed. A change applies everywhere the part is used, and the row says so. A typed name with no link
  shows "Not in Musicians" and a "Find in Musicians" button.

## 3. What readers see

One rule, in `vocalPartsDisplayLabel()`, so the page, print and API agree. Role word = label if set, else the role's name.
Person = the linked musician's current name, else the typed name.

| Part | Shown |
|---|---|
| Role only | `Women` (as today) |
| Musician only | `Anna Smith` (as today; if the part has a label, the label) |
| Both | `Lead: Anna Smith` |
| Both, with the role's own wording | `Worship leader: Anna Smith` |
| Both, label equal to the person's name | `Anna Smith` (never the name twice) |
| Any of these as an echo | adds `(echo)`, for example `Lead: Anna Smith (echo)` |

"Role: Name" is used because "(echo)" is added after it, and "Anna Smith (Lead) (echo)" reads badly.

## 4. Every place that uses a part

**Exports, for all three cases:**

| Format | Role only | Musician only | Both |
|---|---|---|---|
| OpenLyrics (`part=`) | `women` | `Anna Smith` | `lead` |
| Plain text/Proclaim, ChordPro, OpenSong | `WOMEN` | `ANNA SMITH` | `LEAD` |
| ProPresenter and the others | nothing, as today | nothing | nothing |

With both, the export writes the role, because other software and our own importer recognise a fixed word. "LEAD (ANNA SMITH)"
would not be recognised as a singing cue and could come back as lyrics. The Export help text must say the name is left out in that case. With a musician only, the name is
all there is, so it is written, as today. It does not come back as a singer on import: OpenLyrics returns it as a named group, and
the plain text formats do not recognise a person's name as a cue. That limit exists today.

| Other places | Result |
|---|---|
| Song page, print, PDF | The new text arrives through the existing `label`. Labels are in capitals on screen; long names must wrap |
| Presentation | Ordinary slides show only sung words, unchanged. A round's slide shows the new text, unless that voice has its own label |
| Public API | `voices[].label` carries the new text. `?include=vocalParts` keeps every field and gains `roleLabel` and `personName`, each empty when not given |
| Apple and Android | They read `label` but do not draw voices yet. No app change |
| Imports and voice-part suggestions | Still set a role only, and must match only parts with no person |
| Apple Music (TTML) import | Already stores role and name; the role now shows too |
| Duplicate-song merge | Uses the same wording. Parts naming different people no longer look alike |
| Hidden words (gating) | Voice data is already removed with the words. No change |
| Old editor | Removed (D-173). Nothing to do |

## 5. Data rules

1. **No migration, no bulk change.** Every existing part keeps its id, lines, words, echoes and rounds.
2. **What is stored:** role only = the role, no person. Musician only = `named-singer` plus the person. Both = the role plus the
   person. If both are empty, the save is refused.
3. **Existing named singers become "musician only" and look the same.** They are never matched to Musicians by name automatically:
   two people can share one. A curator links them with "Find in Musicians".
4. **A linked part also stores the name** in `SingerName`, taken from Musicians by the server. It is the safety copy.
5. **Same part** = same lyrics version, role, label and person. Person means the same `MusicianId`; or no link and the same typed
   name; or neither. A musician-only part keeps its present rule, which ignores the label.
6. Left out means keep; `null` means clear. A different typed name sent without `musicianId` removes the old link.
7. Lines stay attached by line id (rule 51). This work never moves an assignment.
8. Naming a singer does not add them to the song's credits.

## 6. Build steps (Sonnet, medium effort; review by Codex, then Opus)

Write the failing tests first. Prove each new guard can fail. Backtick names in new or changed SQL.

**Step 1. Saving, wording and matching (`includes/vocal_parts.php`).**
- `vocalPartsUpsert()`: a new part with a person and no `kind` (missing or `null`) is stored as `named-singer`. On an edit, `kind: null`
  removes the role. Neither role nor person: 400, "Choose a role, a musician, or both." An unknown `kind` is still refused.
- Add `vocalPartsRoleLabel()` (empty for musician only) and `vocalPartsPersonName()`; rebuild `vocalPartsDisplayLabel()` on them
  (section 3). Append `roleLabel` and `personName` to `vocalPartsShape()` and to the `SongData.php` block.
- `vocalPartsKindsProjection()`: add `personOnly`, true only for `named-singer`, so the panel needs no typed copy of that word.
- Apply rule 5.5 in **both** `vocalPartsUpsert()` and `vocalPartsFindOrCreate()`, with `ORDER BY Id`. The TTML id match stays first.
- On an edit, refuse (400, plain sentence) a change that makes the part identical to another one in the song.
- Apply rules 5.4 and 5.6 in `vocalPartsUpsert()`.
- `vocalPartsExportKeyword()`: for musician only, use `displayLabel` first, then `singerName`, matching the JavaScript exporter.
- `api-docs.yaml`: `part.kind` is no longer required; describe the three cases and the new fields.
- Tests: extend `test-vocal-parts-vocab.php` and `test-vocal-parts-core.php` with the tables in sections 2 to 4, and both export
  tests with a "both" case. New `test-vocal-parts-singer-db.php` on a real database: save all three cases, and refuse a part with both empty; add
  and remove each half on an edit; plain Lead on line 1, then Lead + Anna on line 2, gives two parts with line 1 unchanged; the
  same again makes no third.

**Step 2. Never lose a singer (`includes/musician_helpers.php`).**
- In `musicianMergeExecute()`, before the delete, move `MusicianId` to the surviving musician and refresh `SingerName`.
- Add `musicianKeepSingerNames()`, which copies the current name into `SingerName`. Call it before the delete in
  `manage/musicians.php` and in `api.php`, in one transaction with it. If the copy fails, do not delete.
- Skip both when `vocalPartsTablesReady()` is false.
- Tests, real database: merge keeps the link; delete keeps the name; rename shows the new name.

**Step 3. Search (`manage/editor/api2.php`).**
- Add GET `musician_search`, returning `{id, name}` from the existing `searchMusicianMergeTargets($db, $q, 0, '', $limit)`. A result
  with no id is a name used in credits but not in Musicians; treat it as a typed name.
- Add it to `ED2_GET_SAFE_ACTIONS`, `api-client.js` and `api-docs.yaml`. Same access as the other editor searches.

**Step 4. The panel (`v2/voices-panel.js`).**
- Keep the draft choice (role, group number, person, echo, add) in panel variables, not the controls, so a redraw keeps it.
- After a redraw, put focus back on the control that had it. Detach the search box before each redraw and in `destroy()`.
- Use `window.iHymnsPlaceSearch.attach()` with `pickMode: 'value'`. Typing after a pick clears the picked id.
- Send only what was chosen: `kind`, or `musicianId`/`singerName`, or both. Delete `findExistingPartForKind()`; the server now
  decides. Update the checks in `tests/test-v2-voices-ui.js` and correct the file's "NAMED SINGER" note.
- Build the section 2 layout and the new Manage parts rows. The preview rule is one small exported function, tested against the
  PHP one with shared example cases.
- Browser checks: assign a role only, a musician only, both, and neither (refused), to lines and then to words. Tick another line
  after choosing (choices stay). Add a second singer. Try a section not yet saved. Reload after each.

**Step 5. A name that is not in Musicians (after the answer to section 9).**
- The assignment saves the typed name straight away, as now. Nothing is created in Musicians at that moment (rule 58).
- Adding to Musicians waits for Save: a new list in `structure-tab.js` with `phase: 'registry'`, calling a new POST action
  `vocal_part_singer_register {songId, partId}`. It uses `registerMusicianByName()`, then links the part.
- Show "Anna Smith will be added to Musicians when you save". If Save fails or is abandoned, the typed name remains.
- Add "singer" to the two "waiting for Save" messages in `editor2.php`. Add the method to `REGISTRY_WRITES` in
  `test-editor-deferred-writes.js`, and change the count of eight voice methods in `test-v2-voices-ui.js`.

**Step 6. Words and finish.** Update `help/who-sings-each-part.md`, in-app help, wiki, Export help text, `WHATS-NEW.md`, `CHANGELOG.md`
and #2597/#2073. Run the full PHP and JavaScript suites, the existing voice export and import tests, and the polish and native-feel checks.

Steps 1 and 2 must ship before or with step 4. Without them the new box can rename other lines or lose a singer.

## 7. Accessibility

- Role and Musician sit in one labelled group whose description is "Choose a role, a musician, or both." Each has a visible label.
- The Musician box uses the shared search control's keyboard and screen-reader support.
- "Already in this song" is a labelled group of real buttons with `aria-pressed`, and a tick as well as colour.
- The preview is a polite status message, announced after a choice, not on each letter.
- Errors sit beside the fields and are linked to them. Focus never drops to the top of the page after a tick or an assign.
- Targets are at least 24 by 24 pixels. Check at 320 pixels wide, 200% zoom, light, dark and high contrast.
- On the song page the group is announced as "Lead: Anna Smith", or "Women, echoed by Lead: Anna Smith".

## 8. Settled from recorded rules (my reading, not new owner decisions)

- Readers see role and person together when both are given.
- Exports with both write the role, not the name (the #2073 export rule).
- Old typed names are not linked automatically (when unsure, change nothing).
- Assigning on a saved section still happens straight away; creating a musician waits for Save (D-024, rule 58).

**Not in this work; each needs its own issue:** linking the name on the song page to the musician's page; listing songs a person
sings on that page; drawing voices in the Apple and Android apps.

## 9. Owner question (answered: B, always add, D-255)

**The owner chose B.** On Save, a name not already in Musicians is added, the same way song credits do it. Build step 5 that way: no tick box.

**A curator types a singer's name that is not in Musicians. What should happen?** Everyone in Musicians gets a public page on the
website. A singer could be a well-known artist, or a child in the church choir.

| Option | What it does to people |
|---|---|
| **A. Ask each time (recommended)** | A tick box appears, off at first: "Also add Anna Smith to Musicians (creates a public page)". Left off, the name shows on this song only |
| **B. Always add** | Every new name joins Musicians on Save. Less to think about, and it matches song credits, but private people get a public page and spelling mistakes become new musicians |
| **C. Never add here** | Only existing musicians can be linked. Others stay as typed names until someone adds them on the Musicians page |

**Why A:** it allows "picked from Musicians, or added" as #2597 asks, without publishing a page about someone by accident.
