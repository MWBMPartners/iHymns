# Songbook details ("i" button) and a songbook description (#2377)

Written 2026-12-27 by an Opus planning agent from the real code. **Status: plan only.** Nothing was built or run.
Decisions followed, not re-asked: D-017 to D-020 (public-domain rule), D-022 and D-023 (iPhone Duo), D-028 (Android last), D-030 (the Watch is a remote), D-043 and D-045 (Apple TV).

**In short:** the server already sends most of what curators enter, and the iPhone app already receives it but shows none of it. This plan adds the missing pieces (description, city, full publisher list, related songbooks), puts one details screen behind an "i" button on Apple devices, and shows the same details on the website.

"Restricted reader" means someone who may see only confirmed public-domain songs (rule #57): anyone signed out, when that rule is on.

## 1. What exists today

Editor page: `/manage/songbooks` (`manage/songbooks.php`, shared fields in `manage/includes/songbook-form-fields.php`). API: `?action=songbooks` (`SongData::getSongbooks()`); there is no JSON action for one book. Web page: `includes/pages/songbook.php` (`SongData::getSongbook()`). Apple: `IHModels/Songbook.swift`; the list screen is `IHFeatures/SongbookSongsView.swift`.

| Detail | Stored in | In the API? | On the web page? | In the Apple model? |
|---|---|---|---|---|
| **Description** | **nowhere** | no | no | no |
| Name, short code, display label, number of songs | `tblSongbooks` | yes | yes | yes |
| Official or unofficial | `IsOfficial` | yes | badge | yes |
| Publisher (main one, text) | `Publisher` | yes | **no** | yes |
| All publishers, with roles and notes; city | `tblSongbookPublishers`, `tblPublishers`; `PublicationCity`, `PublicationCityId` | **no** | **no** | no |
| Year or edition (free text) | `PublicationYear` | yes | **no** | yes |
| Copyright line, affiliation | `Copyright`, `Affiliation` | yes | **no** | yes |
| Language | `Language` | yes | only as a hidden page setting | yes |
| Book itself marked public domain | `IsPublicDomain` | yes | yes | **no** |
| Compilers, other names | `tblSongbookCompilers`, `tblSongbookAlternativeTitles` | yes | yes | yes |
| Series | `tblSongbookSeries`, `tblSongbookSeriesMembership` | name and colour only; not its description or the "volume 2" note | **no** | name and colour |
| The book this one is based on (translation, edition, abridgement) | `ParentSongbookId`, `ParentRelationship` | yes (`parent`) | **no** | yes |
| Books based on this one | same columns, read the other way | **no** | **no** | no |
| External links | `tblSongbookExternalLinks` | yes (`links`) | yes | yes, never shown |
| Website, Wikipedia, Internet Archive addresses (older fields) | three columns | yes | **no** | yes, never shown |
| Library numbers (ISBN, OCLC, LCCN and others) | columns | yes | **no** | yes, except the two Open Library numbers |

**Most books have little filled in.** In the test copy of the list (54 books, recorded July 2026) 8 have a publisher, 5 a year, 3 a copyright line, 5 a link, 8 a series and 20 a parent book. The screen must look right when nearly empty, and curators have filling-in to do.

**Faults found while reading (all fixed in this plan)**
- a. A website or Wikipedia address typed under "Online links" is never shown anywhere. A comment in `songbook.php` says it is a fallback; no code does that.
- b. The Edit songbook form is marked "nothing is typed into this form", so leaving it loses typing with no warning. That breaks rule #58, and the test allows it by count.
- c. For a restricted reader, `parent` still names a book they may not see, and `/songbook/<code>` still opens a hidden book's header with its full song count. The public-domain plan (#2280, row 12 and 4.5) says that page is a 404.
- d. `ExternalLinksSection.swift` identifies links by type, so two links of the same type clash and one may not show. It also opens any kind of address.
- e. `api-docs.yaml` is out of date for songbooks (#1435): the year is text, not a number; many fields are missing; "official" is described wrongly.

## 2. Design

### 2.1 The description
- **Storage:** a new table, `tblSongbookDescriptions`: `Id`, `SongbookId` (link to the book, deleted with it), `LanguageCode VARCHAR(35)`, `Body TEXT`, `CreatedAt`, `UpdatedAt`, and one row per book and language. A table, not a column, because one text per language is foreseeable and a column would force a second database change later (rule #20). The language code has no link to the language table (rule #21) and goes through `includes/media_language.php`.
- **Format:** plain text. A blank line starts a new paragraph. No bold, no links inside the text: links have their own section, and plain text is safe and looks the same everywhere.
- **Length:** up to 2,000 characters, counted as characters, not bytes. Longer text is refused with a clear message, never cut off.
- **Editor:** one box, "About this songbook", straight after the name in the shared fields file, so Add and Edit both get it, with a character count. Under it: "Write it in your own words. Don't paste from the publisher or Wikipedia. Don't name songs that may still be in copyright." The last sentence depends on question 1. Emptying the box removes the description; the old text stays in the activity log.
- **One save function,** `songbookDescriptionSave()` in a new `includes/songbook_description.php`, used by the page, the "new songbook" code and the API. In `admin_songbook_update` a missing `description` means "leave alone" (as `is_disabled` does), so older callers cannot wipe it.
- **API:** `description` (text or null) and `descriptionLanguage`.

### 2.2 The other new API fields (all optional additions, on the list and the single book)
- `publicationCity`; `publishers` (name, slug, role, note; the text `publisher` stays); `series[].note` and `series[].description`.
- `related`: direct relations only, each with code, name, relationship and direction ("this is a translation of" or "has a translation"). Other translations of the same parent are one tap away through the parent, which keeps the list small.
- `links` also includes the three older addresses when that address is not already there (fault a). Only `http` and `https`.
- `getSongbooks()` and `getSongbook()` have already drifted apart once. Both will call **one** function that attaches all extras. Every new read copes with a site where the database step has not been run.

### 2.3 What a restricted reader sees (server side, so web and apps agree)
- A book with no visible song does not exist: 404, and not named under `related` or `parent` (fault c). Any error hides it.
- Facts about a visible book (publisher, year, city, copyright line, numbers) are shown as they are.
- **Links:** only the types official, information, authority and social. Read, sheet music, listen, watch, purchase, other and any new type are left out, because they can lead to copyrighted words and music (D-018). In the recorded list this hides the four Internet Archive scans, including two of old books (1845 and 1900); a safe loss, because nobody has confirmed a whole scan.
- The description follows question 1. "Public domain" on the book is information only and never unlocks anything.

### 2.4 The Apple details screen
**Opening it:** an "i" button (`info.circle`, spoken as "About this songbook") in the songbook's toolbar, always there, first in the group. It opens a sheet with a Done button: half height or full on iPhone, a normal sheet on iPad, Mac and Vision. Command-I on Mac and iPad. The order in which buttons drop into the "more" menu on a crowded iPhone Duo bar: Share, Save, then "i".

| Order | Section | Content |
|---|---|---|
| 1 | Heading | Name, short code in the book's colour, number of songs, "Official songbook" or "Unofficial songbook" |
| 2 | About | The description |
| 3 | Publication | Publishers with roles, year or edition, city, compilers (tap for the person), affiliation, language by name |
| 4 | Copyright | The copyright line; "This songbook is marked as public domain" only when it is |
| 5 | Also known as | Other names with notes |
| 6 | Series | Series name, its description, this book's note |
| 7 | Related songbooks | "Translation of ..." and "Translations", "Editions" and so on. Tapping one closes the sheet and opens that book |
| 8 | Find this elsewhere | Links, grouped as on the web, with notes and the "Verified" mark |
| 9 | Library numbers | ISBN shown; the rest behind "More library numbers". Can be copied |

- **Empty details are not drawn, and a section with nothing in it has no heading.** A nearly empty book still shows section 1 and its language. No "not known" lines. "Not marked public domain" is never shown, because it does not mean "in copyright".
- **Links** open in the person's own browser, only if `http` or `https`, spoken as "Opens in your browser". **Purchase links are left out of the Apple apps** until Apple's current rules on outside shops are checked (none exist in the recorded list).
- **Text size and VoiceOver:** system text sizes only; label above value at the largest sizes; headings marked; each row read as one sentence ("Published, 1985"); the description read in its own language.
- **Loading and offline:** it opens at once with what the app already holds and refreshes quietly, so there is no spinner, and it works offline whenever the songbook screen does. If the reader changes (sign-out), the sheet closes.
- **Apple TV:** the same screen, read-only, from the Songbooks tab and from a songbook opened on Home. A TV has no browser, so links show as names only and nothing is tappable except related books. Each block can take focus, so the remote can scroll it. **Apple Watch:** nothing; it has no songbook screen (D-030).
- **One source:** `SongbookDetails.swift` is a pure list-maker (songbook in; sections and rows out; "can open links" as a setting). `SongbookDetailsView.swift` draws it for every device. `ExternalLinksSection` is reused after its fix. All new model fields are optional: a songbook is stored inside the saved place in the app, and a required field would make an older saved place unreadable.

### 2.5 The website
An "About this songbook" button with the same icon under the page title opens the same sections in the same order, on the page itself (a plain HTML `<details>` block in a new shared partial: works by keyboard, needs no script, safe in a shared cached page, rules #6 and #30). "Compiled by", "Also known as", "Public Domain" and the links card move into it. Closed at first, so the song list stays near the top. Publishers link to their existing pages. `lang` is set on the description.

## 3. Build plan

One builder at a time. Steps 5 to 7 start only when the Apple files being changed now are committed; they do not touch Home (#2376). Swift tests only with `bash appApple/Scripts/swift-test-isolated.sh --filter <name>`; nothing touches the Keychain (rule #60).

| Step | What | Tier | How it is tested |
|---|---|---|---|
| 1 | Database: `migrate-songbook-descriptions.php`, matching `schema.sql` text, one registry entry with a real check for the table, in one commit. Every table and column name in backticks | Sonnet, medium | `test-schema-coverage.php`, `test-migration-registry.php`. Real MariaDB: `docker start ihymns-test-mariadb`, then `IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass="`: new install equals upgraded install, run twice, book deletion removes the text, second text in one language refused |
| 2 | Save function; editor box on Add and Edit; page, new-songbook code and API create/update; Edit form gets the unsaved-changes warning (fault b) | Sonnet, medium | Real MariaDB: save, change, clear, 2,000 and 2,001 characters with accents and emoji, missing field leaves text alone, HTML stored and shown as plain text. `test-songbook-form-parity.php`; `test-unsaved-guard-coverage.js` with its allowed count lowered and the Edit form named as armed |
| 3 | API fields in 2.2, one attach function, rules in 2.3, faults a and c | Sonnet, medium | Real MariaDB: list and single book agree field by field; un-migrated site still answers; disabled and hidden books never named; link types cut for restricted readers and unchanged for licensed ones; database error hides. `test-pd-scope-guard.php`, `test-songbook-visibility-guard.php` pass |
| 4 | Website block and tidy-up of the old header lines; `api-docs.yaml` songbook part corrected in full (fault e, updates #1435) | Sonnet, medium | New `tests/php/test-songbook-details.php`: section order, empty book, full book, escaping. `test-songbook-render-parity.php`, `test-fragment-inline-scripts.php`, `test-native-feel.js`. Look at it in light, dark and on a phone |
| 5 | Apple model fields and `SongbookDetails.swift`; `ExternalLinksSection` fix (fault d) | Sonnet, medium | Swift tests: today's recorded answer and an older saved place still decode; empty, full and odd books; order; bad address dropped; two links of one type both shown |
| 6 | `SongbookDetailsView`, the "i" button, related books, iPhone, iPad, Mac, Vision | Sonnet, medium | Guard `tests/test-apple-songbook-details.js`: one view, button has a spoken label, no fixed text sizes, no second copy of the section list. `test-native-feel-apple.js`, `test-apple-duo-navigation.js`, `test-apple-duo-layout.js` |
| 7 | Apple TV version | Sonnet, medium | Swift test: no openable link when the setting is off. `test-apple-tv-home.js` |
| 8 | `help/songbooks.md` (its typed list of books and counts is replaced by how to use the details), `/manage/help`, `WHATS-NEW.md`, `CHANGELOG.md`, handoff, #2377, #1435, wiki (API, Schema; there is no local wiki copy, so clone it or report NOT DONE) | Haiku, medium | `node tools/run-node-tests.js` and the PHP suite |
| 9 | Review of the whole change, then a second AI tool (rule A6) | Opus, high | Serious problems fixed, only the fixes re-checked, three rounds at most |

**Every new guard must be proven able to fail** (break the code, see red, restore, note it in the file header; rule #34).
**Build check after steps 5 to 7, unsigned:** `bash appApple/Scripts/check.sh build`, plus the visionOS build command in `docs/plans/apple-home-review-2376.md`. Not possible means NOT RUN. **By eye:** a nearly empty book (Mission Praise) and a full one (Seventh-day Adventist Hymnal) on iPhone, iPad, Mac, Vision and TV; largest text size; VoiceOver.
**Owner step after the code is live on all three sites (they share one database):** press the "Songbook descriptions" card on `/manage/setup-database`. Until then everything else works and the box is hidden. **Later:** Android joins #2293 (D-028).

## 4. Owner questions

**Question 1. Should people who are not signed in see a songbook's description, even though it might mention a song that is still in copyright?**
- *Why it needs deciding:* D-018 says signed-out people, and Apple's reviewer, get "no other mention" of songs that are not public domain. A description is free text, so the software cannot tell whether it names one.
- **A. Show it to everyone, and tell curators not to name such songs (recommended).** Simple, and every reader gets the description. If a curator forgets, a song title could be seen; never its words or music.
- **B. Show it only to signed-in people whose account may see all songs.** Nothing can slip through, but new visitors and Apple's reviewer see no descriptions at all.
- **C. Add a tick box, "This text names no songs that may be in copyright", off at first.** Signed-out people see the text only once it is ticked. Safest while still useful; costs one more tick per book, and a forgotten tick quietly hides the text.
- *Recommendation: A,* because only trusted curators write these texts, there are about 54 books, and the reminder sits under the box. Choose C if you want D-018 followed to the letter. **C adds a column, so please answer before step 1;** no answer means A.

**Question 2. Which language should descriptions be written in to start with?**
- *Why it needs deciding:* about a third of the books are translations, so many readers of those books may not read English, but the apps' own buttons and headings are English only for now (#2324).
- **A. English for every book (recommended).** One box, quick to fill in, matches the rest of the app. A Spanish congregation reads about its book in English.
- **B. The book's own language.** Suits that congregation, but curators and other visitors may not be able to read or check it.
- **C. Both, from the start.** Best for readers; about twice the writing, and a more complicated editor.
- *Recommendation: A.* The storage already holds one text per language, so B or C can be added later without another database change. Blocks nothing; doing nothing means A.

### Settled from principles (no answer needed; say if you disagree)
- Plain text, 2,000 characters, too long is refused rather than cut (never lose typing).
- Empty details are left out, not shown as "unknown". The apps and the website share the same order and wording.
- Restricted readers do not get outside links that could lead to copyrighted words or music (D-018); they do get facts such as publisher, year and copyright line. Purchase links stay out of the Apple apps until Apple's rules are checked.
- Editors' working settings (default rights, display order, disabled) are never shown. The TV version is read-only and the Watch has none.
- No automatic filling-in of descriptions from library records or other sites, because that text belongs to someone else.
