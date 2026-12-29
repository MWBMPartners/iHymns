# Book import, step 3: the inbox tables and the shared save path (#1766)

Written 2026-12-29 by an Opus planning agent from the real code. **Status: plan only.** Nothing was built or run.

Decisions followed, not re-asked: D-034 (one inbox, evidence, corrections go to the review queue), D-163 ("already there" means the same title), D-166 (website first, then the Mac helper, then Windows; borrow-only books stay out), D-172 (System Admins and Global Admins only), D-017 to D-020 (only a person can confirm public domain).

**In short:** one database change adds eight tables that hold a scanned book, the check that it may be used, its pages, the words read from them, and one waiting item per song. One shared set of functions is the only way out of the inbox. Accepting a new song saves the song and closes the item together, or does neither. A correction to a song we already have never touches that song: it goes to the lyrics review queue, and a person approves it there. The same tables serve Internet Archive books, your own PDFs and images, and the helper apps, so later steps need no second database change.

**Words used here**
- **Source:** one scanned book, PDF or set of images.
- **Item:** one song found in a source, waiting for a person.
- **Machine words:** the text exactly as the computer read it.
- **Draft:** a person's edited copy of the machine words.
- **Hidden book:** a songbook that is switched off for the public (`tblSongbooks.IsDisabled = 1`).

## 1. What exists today, and why it is not enough

- `tblIaImportCandidates` keeps only about the first 1,000 characters of each piece, is for the Internet Archive only, and has no pages, evidence or draft. It is also keyed on title plus first line, so **two pieces with the same title and first line (or both blank) become one row and one is lost**. It stays as it is, for the comparison page. The inbox gets its own tables.
- `tblLyricsReviewQueue` has the right columns, but **no code reads or writes it**. This step adds the code. The table does not change. It needs a `tblLyrics` row first, and allows one queue entry per `tblLyrics` row.
- `create_song_from_draft` in `manage/editor/api2.php` already saves a whole new song in one transaction (all or nothing). Its middle part is moved to a shared function and reused. `ed2_allocateSongId()` is in that same page file and moves too.
- The bulk importer `_bulkImport_saveSong()` opens its own transaction, so it cannot save a song and close an inbox item together. It also skips any song whose ID exists, even when it is a different song. **Not used here.** Neither is `lyricsIngest_resolveSong()`, which guesses the song from its title.
- `songbookAdminCreate()` always makes a visible book and tells partner systems about it straight away.
- Two separate pieces of code switch a book on or off: `toggle_disable` in `manage/songbooks.php` and `admin_songbook_update` in `api.php`. A rule about switching on must cover both.
- Page pictures would live in `appWeb/uploads/`, which is **not in the site's database backup**.

## 2. The rules, settled from recorded decisions and the owner's principles

| Rule | From |
|---|---|
| No words are stored in the inbox until the book passes its check: evidence plus the "I have checked" tick, or an override with a written reason | D-034; change nothing when unsure |
| Every check is a new record. Old ones are never edited or removed | D-034 ("logged") |
| Machine words are never changed. Edits go in the draft | Never lose the only good copy |
| Reading a book again adds a new set. It never replaces anything a person has edited or decided | Never lose the only good copy |
| Pieces that look the same are all kept and marked "looks repeated" | Keep both and report |
| Nothing is accepted automatically. The automatic check only raises flags | D-034 |
| Accepting never marks a song public domain, neither as a flag nor as a confirmation | D-017 to D-020, rule 57 |
| Number already used by another song: refuse, name that song, change nothing | Change nothing when unsure |
| Same title already in that book, ignoring capitals and punctuation: stop and ask | D-163 |
| Words already in the catalogue are changed only through the review queue, whether the book is live or hidden | D-034 |
| Language is `und` ("not known") until a person chooses one | Language policy, rule 21 |
| Names of writers and tunes read by the computer are shown as hints. They are saved only when a person has confirmed them, so misread names do not fill the people and tune lists | Rule 43 |
| A new book is hidden from the moment it is made, and cannot be switched on while any item is undecided | #1766 ("both review gates") |
| "Set aside" is a decision. The song stays out of the book and in the inbox, so a few unreadable pages do not hold up a whole book | Sensible for real users |
| A printed number such as "123a" cannot be stored as a song number. The printed form is kept, the number is left blank and flagged | Change nothing when unsure |
| The source of a song is shown to staff only | D-034 |
| Borrow-only books are refused, and re-checked before an item is shown or accepted | D-166 |
| The person's own PDF is not uploaded. The site stores its name, fingerprint and page count, plus the page pictures and text | Keeps the original with its owner; avoids very large uploads |
| Page pictures are kept until a person removes them. There is no automatic clean-up | Never lose the only good copy |

## 3. The tables

One migration, `appWeb/.sql/migrate-import-inbox.php`, slug `import-inbox`, creates all eight in the order below. Everything is new. No existing table changes.

**Notes for the builder**
- The table text in `schema.sql` must match the migration exactly. Put it after `tblSongDetailDifferences`, so that every table it links to already exists.
- Leave the names in the `CREATE TABLE` text **without backticks**: several tests read `CREATE TABLE IF NOT EXISTS (tbl\w+)`. Use backticks in all new queries.
- Lists of allowed words are `VARCHAR`, checked in PHP against the constants in section 4.1. Never `ENUM`.
- MySQL 8.0 can treat a value bound after a NULL as binary, which a JSON column refuses. Write JSON values as `CONVERT(? USING utf8mb4)`, as `ed2_persistComponents()` does.
- `MetaJson` is for small extra facts later. No program logic may depend on it without a plan.

```sql
CREATE TABLE IF NOT EXISTS tblImportSources (
    Id                 INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    Kind               VARCHAR(20)   NOT NULL COMMENT 'ia | pdf | images (app-validated)',
    SourceKey          VARCHAR(190)  NOT NULL COMMENT 'What makes it the same source again: the archive.org identifier, the sha256 of the PDF, or a random key for a set of images',
    PartLabel          VARCHAR(100)  NOT NULL DEFAULT '' COMMENT 'Volume or part when one book is made of several sources',
    Title              VARCHAR(500)  NOT NULL DEFAULT '',
    Creator            VARCHAR(500)  NULL DEFAULT NULL,
    Publisher          VARCHAR(500)  NULL DEFAULT NULL,
    PublishedText      VARCHAR(100)  NULL DEFAULT NULL COMMENT 'The date as printed or as listed',
    SourceUrl          VARCHAR(1000) NULL DEFAULT NULL COMMENT 'Staff only, never shown to the public',
    OriginalFileName   VARCHAR(255)  NULL DEFAULT NULL,
    OriginalSha256     CHAR(64)      NULL DEFAULT NULL,
    PageCount          INT UNSIGNED  NULL DEFAULT NULL,
    Language           VARCHAR(35)   NULL DEFAULT NULL COMMENT 'Suggested language for new songs, NULL = not known',
    TargetSongbookId   INT UNSIGNED  NULL DEFAULT NULL COMMENT 'The songbook, meaning the exact edition, these songs belong to',
    HoldsBookHidden    TINYINT(1)    NOT NULL DEFAULT 0 COMMENT '1 = the book was hidden when linked and stays hidden until every item is decided',
    Status             VARCHAR(20)   NOT NULL DEFAULT 'open' COMMENT 'open | finished | archived (app-validated)',
    CreatedBy          INT UNSIGNED  NULL DEFAULT NULL,
    Version            INT UNSIGNED  NOT NULL DEFAULT 1 COMMENT 'Goes up on every change, so two people cannot overwrite each other',
    MetaJson           JSON          NULL DEFAULT NULL,
    CreatedAt          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UpdatedAt          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_Import_Source (Kind, SourceKey),
    INDEX idx_Target (TargetSongbookId, HoldsBookHidden),
    INDEX idx_Status (Status, UpdatedAt),
    CONSTRAINT fk_ImportSource_Songbook FOREIGN KEY (TargetSongbookId) REFERENCES tblSongbooks (Id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_ImportSource_CreatedBy FOREIGN KEY (CreatedBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One scanned book, PDF or set of images in the import inbox (#1766).';

CREATE TABLE IF NOT EXISTS tblImportChecks (
    Id             INT UNSIGNED      AUTO_INCREMENT PRIMARY KEY,
    SourceId       INT UNSIGNED      NOT NULL,
    Kind           VARCHAR(20)       NOT NULL COMMENT 'checked | override | withdrawn (app-validated). The newest row decides',
    EvidenceType   VARCHAR(30)       NULL DEFAULT NULL COMMENT 'ia_copyright_field | publication_year (app-validated)',
    EvidenceText   VARCHAR(1000)     NULL DEFAULT NULL COMMENT 'The words or date relied on, copied as they were that day',
    PublishedYear  SMALLINT UNSIGNED NULL DEFAULT NULL,
    CutoffYear     SMALLINT UNSIGNED NULL DEFAULT NULL COMMENT 'Latest year the rule allowed on that day',
    PersonTicked   TINYINT(1)        NOT NULL DEFAULT 0 COMMENT '1 = the person ticked: I have checked',
    Reason         TEXT              NULL DEFAULT NULL COMMENT 'Required for override and withdrawn',
    MadeBy         INT UNSIGNED      NULL DEFAULT NULL,
    MadeAt         DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_Source (SourceId, Id),
    CONSTRAINT fk_ImportCheck_Source FOREIGN KEY (SourceId) REFERENCES tblImportSources (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportCheck_MadeBy FOREIGN KEY (MadeBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Who decided a source may be imported, and why. Rows are only ever added (#1766).';

CREATE TABLE IF NOT EXISTS tblImportRuns (
    Id             INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    SourceId       INT UNSIGNED  NOT NULL,
    Route          VARCHAR(20)   NOT NULL COMMENT 'archive | pdf_text | helper_mac | helper_windows | browser | cloud (app-validated)',
    Engine         VARCHAR(100)  NOT NULL DEFAULT '' COMMENT 'Name and version of the text recognition used',
    Splitter       VARCHAR(40)   NOT NULL DEFAULT '' COMMENT 'Name and version of the song splitter used',
    ClientRef      CHAR(36)      NOT NULL COMMENT 'Random id chosen by the caller, so asking twice starts one run',
    Status         VARCHAR(20)   NOT NULL DEFAULT 'queued' COMMENT 'queued | running | finished | failed | cancelled (app-validated)',
    PageFrom       INT UNSIGNED  NULL DEFAULT NULL,
    PageTo         INT UNSIGNED  NULL DEFAULT NULL,
    PagesDone      INT UNSIGNED  NOT NULL DEFAULT 0,
    StartedBy      INT UNSIGNED  NULL DEFAULT NULL,
    ClaimKeyHash   CHAR(64)      NULL DEFAULT NULL COMMENT 'sha256 of the key held by the helper doing this run',
    ClaimedUntil   DATETIME      NULL DEFAULT NULL COMMENT 'UTC. After this another helper may take the run over',
    ErrorText      VARCHAR(500)  NULL DEFAULT NULL,
    CostMinor      INT UNSIGNED  NULL DEFAULT NULL COMMENT 'Paid recognition only: cost in the smallest unit of the currency',
    CostCurrency   CHAR(3)       NULL DEFAULT NULL,
    FinishedAt     DATETIME      NULL DEFAULT NULL,
    MetaJson       JSON          NULL DEFAULT NULL,
    CreatedAt      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UpdatedAt      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_Import_Run (SourceId, ClientRef),
    INDEX idx_Status (Status, ClaimedUntil),
    CONSTRAINT fk_ImportRun_Source FOREIGN KEY (SourceId) REFERENCES tblImportSources (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportRun_StartedBy FOREIGN KEY (StartedBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One reading of a source by one route. Also the job list for the helper apps (#1766).';

CREATE TABLE IF NOT EXISTS tblImportFiles (
    Id             INT UNSIGNED    AUTO_INCREMENT PRIMARY KEY,
    SourceId       INT UNSIGNED    NOT NULL,
    Kind           VARCHAR(20)     NOT NULL COMMENT 'page_picture | musicxml (app-validated)',
    UploadSha256   CHAR(64)        NOT NULL COMMENT 'Fingerprint of the bytes as sent, so sending twice stores once',
    Sha256         CHAR(64)        NOT NULL COMMENT 'Fingerprint of the bytes as stored',
    StorageBackend VARCHAR(20)     NOT NULL DEFAULT 'filesystem' COMMENT 'filesystem (app-validated)',
    StoragePath    VARCHAR(255)    NOT NULL COMMENT 'Relative to appWeb/uploads/imports, never an address',
    MimeType       VARCHAR(127)    NOT NULL,
    SizeBytes      BIGINT UNSIGNED NOT NULL,
    Width          INT UNSIGNED    NULL DEFAULT NULL,
    Height         INT UNSIGNED    NULL DEFAULT NULL,
    ItemId         INT UNSIGNED    NULL DEFAULT NULL COMMENT 'Soft reference to tblImportItems.Id for a file that belongs to one song',
    SongMediaId    INT UNSIGNED    NULL DEFAULT NULL COMMENT 'Soft reference to tblSongMedia.Id once attached to a song',
    IsExperimental TINYINT(1)      NOT NULL DEFAULT 0 COMMENT '1 = computer-read music that a person must check',
    AddedBy        INT UNSIGNED    NULL DEFAULT NULL,
    MetaJson       JSON            NULL DEFAULT NULL,
    CreatedAt      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_Import_File (SourceId, Kind, UploadSha256),
    INDEX idx_Item (ItemId),
    CONSTRAINT fk_ImportFile_Source FOREIGN KEY (SourceId) REFERENCES tblImportSources (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportFile_AddedBy FOREIGN KEY (AddedBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Page pictures and music files kept for the import inbox (#1766).';

CREATE TABLE IF NOT EXISTS tblImportPages (
    Id           INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    SourceId     INT UNSIGNED  NOT NULL,
    PageNumber   INT UNSIGNED  NOT NULL COMMENT 'Position in the scan, counting from 1',
    PrintedLabel VARCHAR(20)   NULL DEFAULT NULL COMMENT 'The page number printed on the page, if known',
    FileId       INT UNSIGNED  NULL DEFAULT NULL COMMENT 'The stored picture, NULL until there is one',
    RemoteRef    VARCHAR(500)  NULL DEFAULT NULL COMMENT 'How the server can fetch the picture from the Archive. Never a free address',
    MetaJson     JSON          NULL DEFAULT NULL,
    CreatedAt    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UpdatedAt    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_Import_Page (SourceId, PageNumber),
    INDEX idx_File (FileId),
    CONSTRAINT fk_ImportPage_Source FOREIGN KEY (SourceId) REFERENCES tblImportSources (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportPage_File FOREIGN KEY (FileId) REFERENCES tblImportFiles (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One page of a source (#1766).';

CREATE TABLE IF NOT EXISTS tblImportPageTexts (
    Id          INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    PageId      INT UNSIGNED  NOT NULL,
    RunId       INT UNSIGNED  NOT NULL,
    PageText    MEDIUMTEXT    NOT NULL COMMENT 'Machine words, never edited',
    WordsJson   MEDIUMTEXT    NULL DEFAULT NULL COMMENT 'List of [word, left, top, width, height, sureness 0-100 or null], positions in ten-thousandths of the page',
    Confidence  DECIMAL(4,3)  NULL DEFAULT NULL COMMENT 'Average sureness from 0 to 1, NULL = not given',
    Sha256      CHAR(64)      NOT NULL COMMENT 'sha256 of PageText, a zero byte, then WordsJson',
    CreatedAt   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_Import_PageText (PageId, RunId),
    INDEX idx_Run (RunId),
    CONSTRAINT fk_ImportPageText_Page FOREIGN KEY (PageId) REFERENCES tblImportPages (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportPageText_Run FOREIGN KEY (RunId) REFERENCES tblImportRuns (Id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What one run read on one page. Reading again adds a row and keeps the old one (#1766).';

CREATE TABLE IF NOT EXISTS tblImportItems (
    Id               INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    SourceId         INT UNSIGNED  NOT NULL,
    RunId            INT UNSIGNED  NOT NULL,
    PieceKey         VARCHAR(40)   NOT NULL COMMENT 'Place within the run, for example 12, or 12/1 and 12/2 after a split',
    SortOrder        INT UNSIGNED  NOT NULL COMMENT 'Book order, in steps of 1000 so split pieces fit between',
    PrintedNumber    VARCHAR(20)   NULL DEFAULT NULL COMMENT 'As printed, for example 123a',
    SongNumber       INT UNSIGNED  NULL DEFAULT NULL COMMENT 'The whole number, NULL when the printed form is not one',
    PageStart        INT UNSIGNED  NULL DEFAULT NULL,
    PageEnd          INT UNSIGNED  NULL DEFAULT NULL,
    MachineTitle     VARCHAR(500)  NOT NULL DEFAULT '',
    MachineFirstLine VARCHAR(500)  NOT NULL DEFAULT '',
    MachineText      MEDIUMTEXT    NOT NULL COMMENT 'All the words of this piece as read, never edited',
    MachineJson      JSON          NULL DEFAULT NULL COMMENT 'Guessed sections, writer and tune hints, doubtful words',
    TitleKey         VARCHAR(500)  NOT NULL DEFAULT '' COMMENT 'ihymns_normalize_title() of the title in use',
    DraftJson        JSON          NULL DEFAULT NULL COMMENT 'The edited version, NULL until a person edits',
    CheckResult      VARCHAR(20)   NOT NULL DEFAULT 'not_checked' COMMENT 'not_checked | clean | look (app-validated)',
    CheckFlags       JSON          NULL DEFAULT NULL COMMENT 'List of flag words from the automatic check',
    Confidence       DECIMAL(4,3)  NULL DEFAULT NULL,
    ProposedAction   VARCHAR(20)   NOT NULL DEFAULT 'unsure' COMMENT 'new_song | correction | already_there | unsure (app-validated)',
    MatchSongId      VARCHAR(20)   NULL DEFAULT NULL COMMENT 'The existing song this looks like',
    MatchScore       DECIMAL(4,3)  NULL DEFAULT NULL,
    State            VARCHAR(20)   NOT NULL DEFAULT 'waiting' COMMENT 'waiting | set_aside | accepted | correction_sent | corrected | already_there | rejected | replaced (app-validated)',
    DecidedBy        INT UNSIGNED  NULL DEFAULT NULL,
    DecidedAt        DATETIME      NULL DEFAULT NULL,
    DecisionNote     TEXT          NULL DEFAULT NULL,
    SongId           VARCHAR(20)   NULL DEFAULT NULL COMMENT 'The song made from this item, or the song corrected by it',
    LyricsId         INT UNSIGNED  NULL DEFAULT NULL COMMENT 'The proposed version in the lyrics review queue',
    BaseFingerprint  CHAR(64)      NULL DEFAULT NULL COMMENT 'Fingerprint of the song when the correction was sent',
    FromItemId       INT UNSIGNED  NULL DEFAULT NULL COMMENT 'The piece this was split or joined from',
    Version          INT UNSIGNED  NOT NULL DEFAULT 1 COMMENT 'Goes up on every change by a person',
    MetaJson         JSON          NULL DEFAULT NULL,
    CreatedAt        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UpdatedAt        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_Import_Item (RunId, PieceKey),
    INDEX idx_Source_State (SourceId, State, SortOrder),
    INDEX idx_Source_Number (SourceId, SongNumber),
    INDEX idx_Match (MatchSongId),
    INDEX idx_Song (SongId),
    CONSTRAINT fk_ImportItem_Source FOREIGN KEY (SourceId) REFERENCES tblImportSources (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportItem_Run FOREIGN KEY (RunId) REFERENCES tblImportRuns (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportItem_Match FOREIGN KEY (MatchSongId) REFERENCES tblSongs (SongId) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_ImportItem_Song FOREIGN KEY (SongId) REFERENCES tblSongs (SongId) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_ImportItem_Lyrics FOREIGN KEY (LyricsId) REFERENCES tblLyrics (Id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_ImportItem_From FOREIGN KEY (FromItemId) REFERENCES tblImportItems (Id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_ImportItem_DecidedBy FOREIGN KEY (DecidedBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One song found in a source, waiting for a person (#1766).';

CREATE TABLE IF NOT EXISTS tblImportItemEvents (
    Id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ItemId      INT UNSIGNED  NOT NULL,
    Action      VARCHAR(30)   NOT NULL COMMENT 'edited | accepted | correction_sent | corrected | correction_refused | already_there | rejected | set_aside | reopened | split | joined | replaced (app-validated)',
    FromState   VARCHAR(20)   NOT NULL DEFAULT '',
    ToState     VARCHAR(20)   NOT NULL DEFAULT '',
    BeforeJson  JSON          NULL DEFAULT NULL COMMENT 'The draft before this change, so an edit can be taken back',
    SongIdText  VARCHAR(20)   NULL DEFAULT NULL COMMENT 'The song id on that day, kept even if the song is later removed',
    Note        TEXT          NULL DEFAULT NULL,
    MadeBy      INT UNSIGNED  NULL DEFAULT NULL,
    MadeAt      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_Item (ItemId, Id),
    CONSTRAINT fk_ImportEvent_Item FOREIGN KEY (ItemId) REFERENCES tblImportItems (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportEvent_MadeBy FOREIGN KEY (MadeBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What happened to each item, by whom, with the earlier draft (#1766). Rows are only ever added.';
```

**How the later steps fit without another database change**

| Later step | Uses |
|---|---|
| 4 Find a book, evidence screen | Sources, Checks. Several sources can point at one songbook; `PartLabel` names the volume |
| 5 Review screen | Pages (picture), PageTexts (`WordsJson` gives doubtful words and where to highlight them), Items, ItemEvents, review queue. Progress is counted from `State`, never stored |
| 6 Own PDFs with text | `Kind = pdf`, `Route = pdf_text`; PDF.js in the browser sends each page's text and picture |
| 7 Upload address and job list | Runs (`queued`, claim key, time limit), idempotent page upload (4.4) |
| 8 and 10 Mac and Windows helpers | `helper_mac`, `helper_windows` |
| 9 Images, browser and cloud recognition | `Kind = images`; `browser`, `cloud`; cost columns |
| 11 Sheet music | `tblImportFiles`: a page attached through the existing song-media code (`SongMediaId`); Audiveris results as `musicxml` with `IsExperimental = 1` |

**Size:** very roughly 15 to 30 MB of database text for each reading of a 700-page book, mostly `WordsJson`. Pictures are on disk, perhaps 200 MB a book. Both are estimates, not measured.

## 4. The code

New files only. The existing `ia_*` files must stay free of song writes; `test-ia-reconcile-guards.php` enforces that. In every `catch` inside a transaction, first rethrow when `songRelocateIsTransactionFatal($e)` is true.

### 4.1 `includes/import_inbox.php`: vocabularies, readiness, the book check
- Constants for every word list above, each used by the code that writes that column. `importInboxReady($db)` is true only when all eight tables exist; otherwise callers answer 409 `not_migrated`.
- **Answers** use the shape of `includes/device_signin.php`: status, body and a `reason` word. Pages and the API print the same thing, and callers never match on sentences.
- `importCutoffYear(): int` is the **only** place the year rule lives. It returns 1930 today (see question 1).
- `importEvidenceAssess(array $facts, int $cutoff)`: no database use. Passes on a four-digit year at or before the cutoff, or on an Archive copyright field that exactly matches a short list in the code (Public Domain Mark address; `NOT_IN_COPYRIGHT`). Everything else, such as a date range, "19--", "circa" or a reprint note, does **not** pass and says why. A range passes only if its **latest** year does.
- `importCheckRecord($db, $sourceId, $kind, $data, $userId)`: `checked` needs passing evidence, worked out again on the server, **and** the tick. `override` needs a reason of at least 20 characters. `withdrawn` needs a reason.
- `importSourceIsOpen($db, $sourceId)`: the newest check is `checked` or `override`. No row, or a read error, means no. **Every function that stores or accepts words calls this inside its own transaction.**
- Withdrawing a check stops new uploads and accepts. Songs already accepted are not touched; the answer lists them so a person can decide.
- `importSourceCreate()`: the same `Kind` and `SourceKey` returns the existing source, never a second one.
- `importSourceSetTarget()`: sets the songbook, and sets `HoldsBookHidden = 1` when that book is hidden. The target cannot change once any item is accepted or sent (409 `book_in_use`).

### 4.2 Splitter change (`ia_layout.php`, `ia_reconcile.php`): additive only
- Both splitters also return `bodyLines` (all lines, joined syllables included), `pageEnd`, and `doubtful` (words the scan marks below 60 out of 100, or null when no figure is given). `bodyExcerpt` and every existing key stay the same.
- `iaRecPersistRun()` keeps ignoring the new keys, so the comparison page and its API answer do not change. The API must not start sending full words: strip the new keys before it replies.
- The splitters drop pieces under 4 or over 400 lines, and stop at 2,000. For the inbox, return how many were dropped and on which pages, and store that in the run's `MetaJson`, so the review screen can say so.

### 4.3 `includes/import_draft.php`: from machine words to a draft (no database use)
- `importDraftFromMachine(array $piece)` removes the heading number, title and credit lines, finds verse numbers and "Chorus" or "Refrain", and returns the normal editor shape: `{title, number, language, components: [{type, number, lines}], hints: {writers, tunes}}`. If it cannot tell, everything goes in one verse with the flag `sections_unsure`. Nothing it removes is lost: `MachineText` still has it.
- `importDraftNormalise(array $draft)` keeps only allowed parts and passes them to `songDraftNormalise()`. It **removes** `LyricsPublicDomain`, `MusicPublicDomain`, every `*PdConfirmed*` key and `Verified`. A credit or tune is kept only when it carries `confirmed: true`.
- `importItemCheck(array $item, array $neighbours, ?array $match)` returns `clean` or `look`, with flags: `no_title`, `no_words`, `very_short`, `very_long`, `number_missing`, `number_not_whole`, `number_repeated`, `number_out_of_order`, `verse_gap`, `odd_characters`, `many_doubtful_words`, `sections_unsure`, `looks_repeated`, `matches_existing`. Limits are named constants.
- Matching uses the existing `iaRecSongFeatures()` and `iaRecScoreCandidates()`. No second scoring code.

### 4.4 `includes/import_inbox_store.php`: putting things in
- `importRunStart()`: same `ClientRef` returns the same run. `importRunClaim()` hands out a random key, stores only its fingerprint and sets a 15-minute limit; each page sent extends it. An expired claim can be taken over; the old key then gets 409 `claim_lost`.
- `importPageStore()`: at most 20 pages a call, one transaction. The same page with the same fingerprint answers "already have it". The same page and run with **different** words answers 409 `page_differs` and changes nothing.
- `importItemsStore($db, $runId, $pieces)`: one transaction for the whole run. It inserts all items, checks them, then marks the run finished. Only then does it mark as `replaced` those older items of the same source and page range that are still `waiting`, have no draft and have `Version = 1`. If the new reading fails, or finds nothing for those pages, nothing older changes. A new piece that looks like one already edited or decided is kept with `looks_repeated`.

### 4.5 `includes/import_inbox_files.php`: page pictures
- Stored at `appWeb/uploads/imports/<first two characters>/<sha256>.<ext>`, outside the public folder. Path worked out as `SongMediaStorage::fsRoot()` does.
- JPEG, PNG and WebP only. No SVG. At most 12 MB and 40 million pixels, both checked **before** decoding. The type comes from the bytes, not the name. The picture is redrawn, which also removes hidden data such as a phone's location. MusicXML is accepted only from step 11.
- Write to a temporary name, compare the fingerprint, then rename, then insert the row. If the disk is full: 507 `storage_full`, nothing recorded.
- Shown only through a gated address, `/manage/import-file?id=`, added in step 5: `import_scanned_books`, `nosniff`, private caching. A missing file is reported as "picture missing" and its row is kept.
- Archive pictures: the server fetches one page at a time through `ia_client.php` when a person opens that page, then keeps it. So every page a person reviewed stays available.
- `importFileRemove()` is not written in this step. Removing a book's stored words and pictures is an explicit admin action in step 5, listing exactly what will go. The Sources and Checks rows stay.

### 4.6 `includes/song_create.php`: one shared "save a new song"
- Move `ed2_allocateSongId()` from `api2.php` to `song_editor_core.php`, unchanged.
- Move the inside of `create_song_from_draft` into `songCreateFromDraft($db, array $draft, ?int $userId, array $opts = []): array`. **The caller owns the transaction.** It returns the new ID or a refusal (`songbook_not_found`, `number_taken` with the other song's ID). The editor then calls it and must behave exactly as before.
- Two options, both off for the editor. `strictRevision`: the song's first history copy must be saved, or everything is undone. `numberedId`: use the usual `ABBR-0123` form when the number is known and that ID is free, otherwise the normal next ID.

### 4.7 `includes/import_inbox_decide.php`: the only way out

Every function takes the item ID, the `Version` the person was looking at, and the person's ID. A different version gives 409 `changed_elsewhere`, and nothing is lost. **Each writes one event row and one activity-log line** (`import.item.accept` and so on: IDs and counts only, never words).

**Accept as a new song: `importItemAccept()`**
1. For an Archive source, call `iaMayShowSaved()` first. It uses the network, so it must be outside the transaction. Refuse if the book is no longer open.
2. Begin. Lock in this order everywhere: source, target songbook, item, then songs.
3. Already accepted: answer with the same song ID. Not `waiting` or `set_aside`: 409 `already_decided`.
4. Check again: book check still open; target set; title and at least one line of words present. Automatic check `not_checked`: run it now. Flags do not block; the person has seen them.
5. Same `ihymns_normalize_title()` title in that book, **including hidden and soft-deleted songs**: 409 `same_title` with that song's ID, unless the caller sends `confirmDifferent: true`.
6. `songCreateFromDraft()` with `strictRevision` and `numberedId`. The normal check answers `number_taken`.
7. Set the state, `SongId`, `DecidedBy` and `DecidedAt`; add the event; commit.
8. After commit, best effort: `songbookRecomputeSongCount()`, activity log. The song's duplicate check is already queued by `ed2_touchRevision()`.

In a **live** book the song appears as soon as it is accepted. The person's acceptance is the review D-034 asks for. It is not confirmed as public domain, so the existing viewing rules still apply.

**Send a correction: `importItemSendCorrection($itemId, $version, $songId, …)`.** The live song is not changed.
1. Same first four checks. Lock the song; it must be in the target book and not deleted.
2. The draft's sections must each carry the `id` of the song's section they came from, or none for a new section. Section names and links are copied from the section with that **ID, never by position** (rule 51). An unknown ID: 422.
3. Same words already: answer `no_change` and offer "already there".
4. Insert one `tblLyrics` row: `Source = 'scan-import:<itemId>'` (one per item, so nothing clashes), `IsPrimary = 0`, `Status = 'pending_review'`, `SubmittedBy`. Sending again after a refusal reuses this row.
5. Save the proposed version in `tblLyricsSourceDocuments` with `Format = 'import-draft-json'`. **Write no `tblLyricLines`,** so no reader can show it by mistake.
6. Add or reopen the `tblLyricsReviewQueue` row, with `QueuedReason = 'manual_review'` (an existing value). Save the song's fingerprint in `BaseFingerprint`. The fingerprint covers the whole output of `ed2_currentComponents()`: words, chords, notes, languages and labels.
7. State `correction_sent`; event; commit.

**Other decisions:** `importItemReject()` (note required), `importItemSetAside()`, `importItemAlreadyThere($songId)` (writes nothing to the song), `importItemReopen()` (for set aside, rejected and already there; a sent correction must first be answered in the queue), `importItemEdit()` (saves the draft and keeps the earlier one in the event), `importItemSplit()` and `importItemJoin()` (new items made; originals become `replaced` and are kept).

### 4.8 `includes/lyrics_review_queue.php`: the first code to use the queue
- `lyricsQueueList()`, `lyricsQueueGet()` and `lyricsQueueDecide($queueId, $decision, $note, $userId, $opts)`. New permission `review_lyrics_queue`, for System Admins and Global Admins by default (see question 2).
- **Approve:**
  1. `ed2_ensureBaselineRevision()` first. It opens its own transaction, so it must be before `begin`.
  2. Lock the import item (if any), the queue row, then the song. An already answered row returns the same answer.
  3. Compare the fingerprint. Song changed since: 409 `song_changed`, nothing written. The person can send the correction again against today's words.
  4. Save a forced, strict copy of the song as it is now, then write with `ed2_persistComponents()`. Send `chords`, `notes` or `languages` only if the person edited them; leaving them out keeps them by line identity.
  5. Read `lyricLinesDroppedDataTally()`. If chords, notes, singing parts or translations would be lost: undo everything, answer 409 `would_drop_details` with the counts, and go ahead only when the person confirms.
  6. Save the "after" copy (forced, strict). Mark the queue row `approved` and the item `corrected`. Set the `tblLyrics` row to **`archived`**, not `approved`: one reader in `SongData.php` falls back to any approved version. Commit.
- **Refuse:** note required. Queue row `rejected`, `tblLyrics` row `rejected`. The item goes back to `waiting` with its draft intact, plus a `correction_refused` event.
- **`needs_edits`** also returns the item. **`deferred`** leaves it in the queue.

### 4.9 A new book, and switching it on
- `songbookAdminCreate()` gets an optional `isDisabled` field. When it is 1 the insert and the switch-off happen in one transaction and **no partner message is sent**. If the site has no `IsDisabled` column: 409, no book made. Other callers are unchanged.
- One new function, `songbookSetDisabled($db, $songbookId, bool $disabled, ?int $userId)`, in `includes/songbook_visibility.php`. Both existing writers call it, so the page and the API cannot differ.
- Switching on calls `importInboxBookMayOpen($db, $songbookId)`. For every source with that target and `HoldsBookHidden = 1` that is not archived: the book check is still open; at least one run finished; none running; and no item `not_checked`, `waiting` or `correction_sent`. Otherwise 409 `import_not_finished`, with the counts, so the page can say "12 songs still need a decision".
- No inbox tables: allowed, as today. A read error: refused. Hiding a book is never blocked.
- When allowed, set `HoldsBookHidden = 0` in the same transaction and send the delayed `songbook.created` message. After that, new readings of the book do not hide it again.

### 4.10 Access
- `import_scanned_books` for everything except the review queue. Helpers use their normal device sign-in and may only start and claim runs and send pages. The functions in 4.7 are never offered to them.
- No page and no API action is added in this step. Each later action needs an entry in `api-docs.yaml` and in `test-manage-action-api-coverage.php`.

## 5. Build steps

Sonnet builds at medium effort. One commit each, in this order. Opus reviews at high effort after 3d, 3g and 3h, then Codex as usual. Run the whole PHP and JavaScript test set before each push. Database tests follow `tests/php/test-ia-persist-run-db.php`: a temporary database, strict mode, and a loud "NOT RUN" when none is available. This Mac has no database program on its normal path, so arrange a test database before 3a, or the main tests prove nothing. **Test text must be invented.** Break each new guard on purpose once and check that it fails.

| Step | Build | Tests |
|---|---|---|
| **3a Tables** | Migration, `schema.sql`, one entry in `migration-registry.php` whose check covers all eight tables. Add `fk_ImportItem_Match` and `fk_ImportItem_Song` to `SONG_RELOCATE_EXPECTED_SONGID_FKS`. Add all tables with a person column to `accountExportExcludedTables()` ("work done by site curators") and to `test-account-write-gate.php` as catalogue work. Teach the duplicate-song merge in `duplicate_song_admin.php` to move `SongId` and `MatchSongId` to the surviving song, with its own update that runs only when the table exists. **Do not** add the table to that file's existing lists: those also delete rows | New `test-import-inbox-schema-db.php`: runs twice safely; a half-finished run stays "pending" and completes; result equals a fresh install; renaming a song follows through; removing a song or person blanks the link and keeps the item; a source with contents cannot be deleted. Existing schema, registry, parity, install, deploy-path, relocate, export and erasure tests |
| **3b Book check** | 4.1 | New `test-import-check.php`: table of years (at, before and after the cutoff), ranges, "circa", empty, unknown copyright wording; tick missing; short reason; newest row wins; withdrawn closes; read error closes; old rows never change |
| **3c Splitter and draft** | 4.2, 4.3 | Extend `test-ia-reconcile-guards.php` and the layout tests: old output unchanged, all lines returned, dropped pieces counted, API answer holds no full words. New `test-import-draft.php`: verses, chorus, no numbers, "123a", every flag, public-domain keys removed, unconfirmed names removed |
| **3d Storing** | 4.4, 4.5 | New `test-import-store-db.php`: nothing stored before the check; same page twice; different words refused; claim expiry; two identical pieces both kept; second reading keeps edited and decided items; failed reading changes nothing. New `test-import-files.php`: wrong type, SVG, too large, too many pixels, location data gone, disk failure leaves no row |
| **3e Shared new-song save** | 4.6 | Existing `create_song_from_draft` tests pass **unchanged**. New cases: caller's rollback leaves nothing behind; numbered ID free and taken; a failed history copy undoes everything |
| **3f Accept and other decisions** | 4.7 except corrections | New `test-import-accept-db.php`: song, history copy and item saved together; a failure forced at each stage leaves nothing; pressing twice makes one song; two people at once make one song; number taken, including by a deleted song; same title; no language gives `und`; **no public-domain flag or stamp even when the draft contains one**; withdrawn check refuses; split and join keep originals; reopen |
| **3g Corrections and queue** | Correction part of 4.7, 4.8, the new permission in every entitlement list | New `test-lyrics-review-queue-db.php`: the song and its public page data are identical before and after sending; approve changes only the words; chords, notes and singing parts stay with their lines after an added or moved line; loss needs confirming; changed song refused; refuse returns the draft; sending again works; approving twice changes once |
| **3h New and hidden books** | 4.9 | New `test-import-book-open-db.php`: made hidden, no partner message; blocked with waiting, unchecked or sent items, or a running or missing run; allowed when all are decided or set aside; an ordinary book unaffected; read error refuses. Guard: `IsDisabled` is written only by `songbookSetDisabled()`, `songbookAdminCreate()` and the existing staging-book code |
| **3i Guard and documents** | New `test-import-inbox-guard.php`, finding files from the tree: only the shared functions write songs, no inbox file names a public-domain column, only named files write the eight tables, every storing function calls `importSourceIsOpen()`, no inbox table is read outside staff code. Update `DEV_NOTES.md`, `CHANGELOG.md`, `docs/HANDOFF.md`, #1766 and the project rules. No What's New entry: nobody can see a difference yet | The guard, and the full test set |

## 6. Limits and risks
- **The three website copies share one database.** The switch-on rule works only on a copy that has this code. Until it reaches beta and the main site, an admin there could switch on an unfinished book. Finish the first real book only after all three have it, or switch books on only from alpha until then.
- **Page pictures are not in the database backup.** Reviewed Archive pages and helper pictures would be lost with the server's disk; the words would not. This needs its own issue, before large use.
- A publication date shows a book is out of copyright in the United States. In the UK it depends on when the authors died. The person's tick covers this, so step 4 must say it plainly beside the tick.
- The splitter has been tried on two real books only, and not on alpha. Expect many "please look" flags.
- The faults in `tblIaImportCandidates` (section 1) stay on the comparison page and need an issue. Its table comment still calls it the future import queue; this plan replaces that.

## 7. Questions for the owner

Neither blocks building. The recommended answer is used, or today's rule kept, until you reply.

**1. Should the "published in or before" year move forward by itself each January?**
D-034 fixed it at 1930. That matches the United States rule for 2026. On 1 January 2027 the rule there becomes 1931.
- **A. Move it forward one year every January (recommended).** Books become usable on time, with no change to the site. The tick and your check stay the same.
- **B. Keep 1930 until you change it.** Safest and simplest, but each newly free year needs an override with a written reason, or a new decision.

*Why A:* it is the same rule you chose, kept up to date. Until you answer, 1930 stays.

**2. Who may approve a correction to a song that is already in the songbook?**
A correction is a better reading of the words found in a scan. It waits in a review list, and the song changes only when somebody approves it. Importing itself is for System Admins and Global Admins only (D-172). Song editors can already change any song's words by hand.
- **A. System Admins and Global Admins only, and the same person may send and approve (recommended).** Matches who can import. One person can finish a book alone, and both actions are recorded.
- **B. Song editors as well.** Shares out the checking, but editors would see scanned pages from the import, which D-172 keeps to admins.
- **C. Admins only, and always a second person.** Catches more mistakes, but nothing moves when only one admin is around.

*Why A:* it is the most careful choice that still lets one person finish. It is a permission, so you can widen it later on the permissions page without new code.

---
*Closing line to add when built: "Shipped in <commit>, #1766 step 3."*
