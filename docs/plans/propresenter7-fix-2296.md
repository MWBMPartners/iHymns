# ProPresenter 7+ export and import: findings and build plan (#2296, D-029)

Date 2026-12-29. Code read at 028b4bf7; the only later commit (2f679cd8, import size limits) does not touch the exporter. Nothing in the repo was changed.
Evidence base: 52 real `.pro` files (51 Mac, 1 Windows; mostly version 21.4, also 20, 18.4 and 7.x), 7 real bundles, 2 real playlists, against 10 files made by our real exporter from invented songs. ProPresenter itself was NOT available, so "ours differs" is proven and "that is why it fails" is not, unless stated.

**Correction, 2026-12-29 (owner hand test, ProPresenter 22.2 on Mac):** files T1 (today's code) and T2 both show their words. Missing opacity is therefore NOT the cause of blank slides; read E1 and section 2 with that in mind. The public site ihymns.app was found to be serving the exporter from `main` (August, before the #1918 and #1950 fixes), whose text boxes have no size and no font information. That is now the likeliest cause, pending the owner's test of a file made with that old code.

## 1. Proven faults

### Export
| # | Fault | Evidence |
|---|---|---|
| E1 | The text box is written with no **opacity**. In this file format a missing number is read as 0, which means fully see-through. **Best candidate for blank slides.** | All 952 real text/shape boxes write it (951 are 1); ours never does. An independent MIT generator (bussnet) also always writes 1. |
| E2 | The text box has no path (its outline rectangle), fill, stroke, shadow, feather, margins, paragraph style, font family or scroller settings. | Present on every real box, absent from all of ours. |
| E3 | **Running order lost.** Only one arrangement, "Default", listing each section once. A song stored as V1 C V2 C B C exports as V1 C V2 B. | `buildPresentationPayload` never reads `song.arrangement`. Our test had order 0,1,2,1,3,1 and got 4 entries. Real files repeat groups (478 references to 168 different groups in 81 arrangements). |
| E4 | **Set list: a song's custom order is ignored**, though the set list stores it (`entry.arrangement`). | Generated and decoded. |
| E5 | **Set list: the same song twice** writes two files, and both items point to the second; the first is never used. | Generated and decoded (`proById` is keyed by song id). |
| E6 | No `application_info` (which app and version wrote the file), background or chord-chart block; category "Song", which no real file uses; UUIDs lowercase (real: almost all uppercase). | 52/52 real files carry application_info; 0/10 of ours. |
| E7 | Playlist shape differs: type set where real files leave it unset, no `expanded`, song paths `file:///Name.pro` with root CURRENT_RESOURCE (real: root SHOW, `Libraries/<library>/Name.pro`), no platform, no music key, no application_info, `data` entry first (real: last). | 2 real playlists. |
| E8 | Media background: no `transport` block, so play rate reads as 0; no drawing block (natural size, scaling); no platform; format holds a file extension where real files hold a codec name. | Real media cues. |
| E9 | Whole songbook goes into ONE `.probundle`. All 7 real owner bundles hold exactly one song, media first and song last. | ZIP listings. Whether ProPresenter accepts several is unknown (test T5). |
| E10 | Editor v2 ignores "lines per slide" for ProPresenter 7 (passes `{}`), and passes no arrangement or media. | `manage/editor/v2/export.js` `exportPP7`, `buildExportSong`. |
| E11 | A section numbered 0 is labelled "Bridge 0". | Generated. |
| E12 | If one export script fails to load once, the retry finds the dead `<script>` tag, treats it as loaded, and export stays broken until the page is reloaded. | `export-ui.js` `loadScript` (code reading). |
| E13 | Plain `.zip`: names are UTF-8 but not flagged, so some unzip tools garble accents. (Real ProPresenter bundles also lack the flag, so do not add it to bundles.) | ZIP headers. |

**#1950's explanation is not supported.** It blamed the RTF (formatted text) header. Apple's own RTF reader extracts the text from the old header-less version as well as the new one, so that change was never shown to fix blank slides. E1/E2 fit better. Its other symptom (empty Reflow editor) is not explained by opacity and must be checked by hand.

**Not faults:** every path (song, songbook bundle, songbook zip, media bundle, set list) produced a file with the right name and extension with `eval` disabled, as our security policy requires. The three scripts load in the right order, and the live site served the schema script to an anonymous request (HTTP 200). RTF text, accents and emoji are read correctly. ZIP storage method and lack of ZIP64 are valid.

### Import
| # | Fault | Evidence |
|---|---|---|
| I1 | **Songs lost from playlists.** A "placeholder" that has a song attached is imported as an empty slot. | Real service playlist: 16 placeholders, 11 with a song; all 11 songs are inside the file; none imported. |
| I2 | **Real playlists are too big.** Both owner playlists (381 MB and 852 MB, nearly all media) are refused at our 100 MB cap. | Run. |
| I3 | Only the selected arrangement is kept; others are dropped. A playlist item's chosen arrangement is read, then not used. | Code reading. |
| I4 | Service items (welcome, prayer, titles, announcements) are imported as songs with sections typed "refrain". | Run: 8 of the service playlist's `.pro` files have no lyrics and fail; most other non-song files become "songs". |
| I5 | Noise: "arrangement referenced an unresolved group" for groups we skipped on purpose; a section called "Romans 7:24-25" gets number 25. | Run. |

**Working:** all 364 different text blocks in the real files are read exactly as Apple's reader reads them; real songs come in with the right sections and running order; all 7 real bundles open.

## 2. Suspicions only real ProPresenter can settle
- E1/E2 are the cause of blank slides (T1 to T3).
- Missing application_info or lowercase UUIDs matter (T3 against T4).
- A bundle with several songs imports all, one or none (T5).
- Our playlist paths resolve to the enclosed songs (T7 against T8).
- Media with play rate 0 stays frozen or black (files made in step 6).
- Safari may unzip or rename bundles, because we label them `application/zip`, and may cancel large downloads because the link is released immediately.
- Chord position after a line break; no real file we hold has a chord.
- Windows behaviour.

## 3. Build steps (Sonnet, medium effort; one commit each; Opus review at the end)
Main file: `appWeb/public_html/manage/editor/propresenter-export.js`. Never use our own output as the right answer (rule #47): expected values come from the committed MIT or sanitised real fixtures.

1. **Fixture-derived guard first (must fail today).** New `tests/test-pp7-real-shape.js`: from the genuine ProPresenter fixtures (not the bussnet *generated* ones: doxology, amazing-grace, stille-nacht), work out which fields EVERY real text box, slide, cue, group and document carries, then require ours to carry them. Each exception is listed with a reason. Assert values where all real files agree (opacity 1, scale, paragraph alignment). Fail if fewer than 5 real files are found.
2. **Text box (E1, E2, E11).** Add opacity, path, fill, stroke, shadow, feather, margins, paragraph style, font family, scroller. Copy values from a real fixture, noting which. Keep RTF bytes unchanged. Omit the number when it is 0 or empty.
3. **Document block (E6).** application_info, background, chord chart, hot keys, uppercase UUIDs; drop the category. Do not claim to be a newer version than the fixture the values came from.
4. **Arrangements (E3; D-029 point 3).** Emit the song's chosen order (selected), then every named one from `include=arrangements`, then "All sections" if different. Map section positions to group UUIDs, repeats included; ignore positions that do not exist. Never use section labels as structure (rule #45). Pass the arrangement from the public page, set list, v1 and v2. Note: nothing writes `tblSongArrangements` today, so this will usually be the chosen order plus "All sections". Tests: repeats, out-of-range positions, sections split over several slides, two sections with the same name.
5. **Set lists (E4, E5, E7).** One `.pro` per different song; a custom order becomes an extra arrangement in that file and the item points to its UUID. Real playlist shape and entry order. Path root: whichever of T7/T8 passes; default to the real shape. Tests: same song twice with different orders gives one file and two arrangements.
6. **Media (E8).** Transport (play rate 1), drawing, platform, media first in the ZIP. Codec only if known; otherwise leave it out. Compare with `bussnet-media-macro.pro` and `owner-v21-001-media-sanitised.probundle`. Add a small self-made PNG and MP4 test bundle to the hand-test pack.
7. **Songbook delivery (E9, E13).** If T5 fails, export a songbook as a `.zip` of `.pro` files with the UTF-8 name flag, keeping bundles for one song. If T8 passes, a playlist may be offered later.
8. **Buttons (E10, E12).** v2 honours lines per slide and uses the media-aware export; a failed script tag is removed so a retry works; add a version to the three script addresses so a fix is not hidden by the 4-hour browser cache; `application/octet-stream` for bundles and playlists; release the download link after a delay. Add the D-029 "how to open this in ProPresenter" line.
9. **Playlist import (I1, I3).** Decode `linked_data` for placeholders (field 1) and Planning Center items (field 2) and treat a linked presentation as a normal song; stay an empty slot when nothing is linked. Use the item's own arrangement for that set-list entry. Fixture: build a playlist from `bussnet-testplaylist` parts by protobuf reflection.
10. **Large playlists (I2).** In the browser, read only the ZIP's index, `data` and `.pro` entries with `File.slice()`, and upload a small copy without the media. Say plainly that media was left out. No server limit changes. The reader must cope with ZIP64 and ProPresenter's 98-byte size error (`synthetic-zip64.probundle`).
11. **Import tidying (I3, I4, I5).** Store the other arrangements by name in `tblSongArrangements`. For playlist entries that look like service items (no verse, chorus or similar group), make a labelled slot by default with an "import as songs too" choice. Quieten the warning for groups we skipped; take a section number only from a known section word.
12. **Hand-test tool.** Turn the scratch hand-test script into `tools/pp7-hand-test-pack.js` (invented words only, output not committed) and replace the checklist in `PROPRESENTER-TESTING.md`. Correct the #1950 account and the docs saying no real playlist sample exists.

Steps 1 to 4 need no owner answer. Steps 5 and 7 have a safe default; the T5, T7 and T8 results confirm it.

## 4. What the owner does by hand (about 15 minutes)
Files are ready in `_temp/pp7-hand-test/` (on the owner's Mac only, not committed). All words are invented. Import each with File > Import, or drag into a library. Note the ProPresenter version, and Mac or Windows.

| File | Look for |
|---|---|
| T1 as exported today | Do slides show words, or are they blank? Click a slide so it goes to the output. Open Reflow: is the text there? |
| T2 opacity only | Same. If T1 is blank and T2 is not, the cause is proven. |
| T3 full text box | Same. Is the text centred, white and large? Can you edit it? |
| T4 everything | Same, plus the arrangement menu: "Default" should run Verse 1, Chorus, Verse 2, Chorus, and "Short" should run Verse 1, Chorus. |
| T5 three songs in one bundle | How many songs arrive: Red, Green, Blue, or only one? |
| T6 three songs.zip | Unzip, select all three, import. Do all arrive? |
| T7 playlist our shape | Does the playlist appear, and does each of the three songs open, or show as missing? |
| T8 playlist real shape | Same. Before T7 and T8, delete Red, Green and Blue from the library, or they will be found there and hide a fault. |

If anything fails, send the exact message and a screenshot.

## 5. Samples that would help (public-domain or invented words, no media unless stated)
1. A song with chords, including a chord on the first letter and one on the second line.
2. A song with two arrangements, one repeating the chorus.
3. T4 opened, one word changed, saved and exported again. This is the most useful: it shows what ProPresenter adds or corrects.
4. A small playlist of two songs, a header and a placeholder with a song linked.
5. A bundle with a tiny image and one with a very short video.
6. Items 1, 2 and 4 from Windows, if available.

## 6. NOT RUN
- Opening any file in real ProPresenter, Mac or Windows.
- Clicking the export buttons in a real browser (the export code was run in Node with `eval` disabled).
- A complete import into a database: parsing and playlist planning were run, saving was not.
- Placeholder import from the real playlist as a whole upload (its parts were extracted first because of the cap).
- Media and chords in the hand-test pack.

Note for whoever builds: on 2026-12-29 other agents had uncommitted edits in `js/modules/export-ui.js`, `manage/editor/v2/export.js`, `editor2.php`, `api.php` and `api2.php`. Step 8 must start after those land.

## 7. Credit boxes (29 December 2026)

Taken from the owner's real files. Built in `propresenter-export.js` `rightsForExport()`; guard `tests/test-pp7-rights.js`.

- **Author:** writers, composers, `, ` between, each name once, then ` (translators: A, B)` when there are translators (D-169).
- **Notes:** a block headed `iHymns song details`, one `Label: value` line each, `; ` between names: `Words` and `Music` (when there are composers, or a writer's name holds `/ & , ; | ( )`), `Adapted by`, `Translated by` (only when a translator's name holds such a character), `Arranged by`, `Artists` (two or more), `Subtitle`, `Tune`, `Metre`, `Key`, `ISWC`, `First published`. A words-only export has no tune, metre or key (the server takes them off).
- **Album:** blank unless the export option is ticked (D-170); then the chosen style's tags, `<songbook name> (<abbreviation>) #<number>` as standard, an empty tag dropping its punctuation (D-197, `propresenter-album-text-2296.md`, `manage/editor/pp7-album-text.js`).
- **Import:** the Notes lines are believed only while they still agree with the Author (or Artist) box. Writers, composers, adaptors, translators, arrangers, artists, tune, key, metre (never over a different one), first-published year, subtitle and ISWC come back; a value that cannot be read is reported. Public domain is never ticked. Without a matching Notes block the Author box is split on `/ & , ; |`, keeping Jr/Sr/II/III/IV with the name.
- **Artist:** artists, `, ` between.
- **Publisher / Year:** both public-domain ticks = `Public Domain`; one tick = `Words: Public Domain, Music: <rights>` (or the reverse); else years + holder(s), else the old text. One year at the start or end goes in Year and leaves Publisher (with a leading (C)); several, or one mid-sentence, stay in Publisher. First-published year is never used.
- **Presentation name:** the file name without its ending. **Title slide:** title, artist, authors, copyright line, CCLI number.
- **Import:** the Year is added to the old copyright text only if the text lacks it, year first.
- **Number padding:** every route pads the song number to the width of the songbook's highest number (`songbookMaxNumber`, sent with the song), so one song has one file name; guard `tests/test-pp7-padding.js`.
