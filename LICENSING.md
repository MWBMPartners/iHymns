# Licensing

This document covers the legal and licensing position of **iHymns** — the
project's own licence, the licences of the third-party software it depends on,
and the rights position of the song content it serves.

> **Summary:** the iHymns source code is **proprietary — © 2026 iHymns / MWBM
> Partners Ltd, all rights reserved**. It is built on top of permissively
> licensed open-source libraries (mostly MIT/Apache-2.0/BSD), each retained under
> its own licence. Song lyrics and music are **not** owned by iHymns and are
> governed by their respective copyright holders + CCLI/PD rules (see
> [§ Song content](#song-content--copyright)).

## 1. iHymns source code

**Proprietary. © 2026 iHymns / MWBM Partners Ltd. All rights reserved.**

The source in this repository (PHP, JavaScript, CSS, Swift, Kotlin, SQL, build
tooling and assets authored by the project) is proprietary and confidential. No
licence to use, copy, modify, distribute, sublicense or create derivative works
is granted except by a separate written agreement with the copyright holder.
Per-file headers read `@license Proprietary — All rights reserved`.

`package.json` declares `"license": "SEE LICENSE IN LICENSE"` and points here.

## 2. Third-party software dependencies

iHymns bundles / loads the following third-party libraries. Each remains under
its own licence; this list is provided for attribution and compliance. Versions
are those currently pinned in the web app (verify against the source on update).

| Library | Version | Licence | Notes |
|---|---|---|---|
| **Bootstrap** | 5.3.x | MIT | UI framework (CSS + JS bundle) |
| **Bootstrap Icons** | 1.11.3 | MIT | Icon set |
| **Font Awesome Free** | 6.7.2 | Icons **CC BY 4.0**, Fonts **SIL OFL 1.1**, Code **MIT** | Free tier — **attribution required**; do not imply FA endorsement |
| **Tone.js** | 15.1.x | MIT | Web-Audio MIDI playback |
| **pdf.js** (`pdfjs-dist`) | 4.9.124 | **Apache-2.0** | Sheet-music PDF viewer |
| **SortableJS** | 1.15.2 | MIT | Drag-and-drop card/list reorder |
| **animate.css** | 4.1.1 | **Hippocratic License 2.1** | ⚠️ See note below |
| **Swagger UI** (`swagger-ui-dist`) | 5.32.11 | Apache-2.0 | API documentation UI (`/manage/api-docs`) — pinned with SRI + local fallback (#1587) |
| **jQuery** | 3.7.1 | MIT | Limited legacy use |
| **protobuf.js** (`protobufjs`) | ^8.8.0 | BSD-3-Clause | Dev dependency (ProPresenter import/export tooling — the CSP-safe static protobuf encoder is generated from this at build time) — **and** vendored as a runtime file at `manage/editor/vendor/protobuf.min.js` (fetched by `tools/download-vendor.sh`, pinned to the same 8.8.0, loaded by the public export/present pages) |
| **ProPresenter 7 proto schema** (`greyshirtguy/propresenter7-proto`) | Proto 7.16 generation | MIT — © greyshirtguy | The `.proto` message definitions under `appWeb/public_html/manage/editor/protos/proto-7.16/` (118 files, `rv.data` package) are **vendored from** this reverse-engineered, auto-refreshed-from-real-binaries schema project — the source the ProPresenter import/export encoder is generated against (epic #1968). Attribution + companion reference sources recorded in `.claude/propresenter-reference-sources.md` |
| **jsdom** | ^30.0.1 | MIT | Dev dependency (DOM-backed unit tests, #1594) — **never shipped**; test-time only |
| **mPDF** (`mpdf/mpdf`) | 8.3.x | **GPL-2.0-only** | ⚠️ See note below. Server-side HTML→PDF engine (#1767 remainder P3) — vendored via Composer at `appWeb/private_html/lib/pdf/vendor/`, **outside every web docroot**, never loaded by a browser. Its own runtime dependencies (`setasign/fpdi`, `mpdf/psr-http-message-shim`, `mpdf/psr-log-aware-trait`, `myclabs/deep-copy`, `paragonie/random_compat`, `psr/http-message`, `psr/log`) are all separately MIT-licensed and ship in the same vendored tree |

> ⚠️ **mPDF licence note.** mPDF is **GPL-2.0-only**. Using it SERVER-SIDE inside
> a proprietary SaaS app is legally sound: GPLv2's copyleft obligations trigger
> on *distributing* the software, and this repository (and the PHP process that
> runs mPDF) is never distributed to an end user — only the PDF FILES it
> produces are. Generated PDFs are ordinary program OUTPUT, not a derivative
> work of mPDF's source, and carry no GPL obligation of their own (the same
> reasoning that lets a proprietary app link GPL `ffmpeg`/`ImageMagick`
> binaries to produce media files). If mPDF's presence in the tree at all is
> ever a concern for a distribution channel, `includes/pdf_renderer.php` is
> the ONE swappable module a different engine (LGPL Dompdf, or a self-hosted
> Chromium render service) would replace — see
> `.claude/print-templates-1767-remainder-plan.md`'s engine-decision record.

> ⚠️ **animate.css 4.x licence note.** animate.css moved from MIT to the
> **Hippocratic License 2.1** in v4 — an *ethical-source* licence with use
> restrictions (it is **not** OSI-approved). It is used only for optional,
> non-essential UI animations and is loaded from a CDN. If its restrictions are a
> concern for any distribution channel, the animations can be replaced with the
> project's own CSS keyframes (the motion layer is already abstracted behind the
> reduced-motion guards) — tracked as a licensing-review consideration.

> **QR codes — no bundled library; a first-party server-side service.** QR
> codes (the Service-Projection join code, print/PDF QR blocks) are generated
> by **CueRCode** (`github.com/MWBMPartners/CueRCode`), a separate first-party
> service by the same developer (MWBM Partners Ltd) called server-side via
> `includes/cuercode_client.php` and served same-origin at `/qr.php` — it is
> an internal service dependency, not a third-party open-source library, so it
> carries no OSS licence entry here. The previously-vendored client-side
> `qrcode-generator` (MIT) library was **removed** when this shipped (owner
> directive 2026-08-05) — no QR code is ever generated in the browser.

**Compliance practice.** CDN libraries are version-pinned (with Subresource
Integrity where applicable). On any dependency add/update: record it here with
its licence, confirm licence compatibility with proprietary distribution, and
check the version against published CVEs.

**Test fixtures (dev/test-only, never shipped to a user).** A handful of the
ProPresenter import/export tests under `tests/fixtures/propresenter/` are
genuine, public-domain-hymn or synthetic sample files drawn from other
MIT-licensed open-source ProPresenter projects (`ChrisMBarr/propresenter-parser`,
`bussnet/propresenter7-php-lib`) — used to cross-validate the decoder/encoder
against real, independently-produced files rather than only iHymns's own
round-trip. Full source list, licences, and the copyright-safety triage:
`.claude/propresenter-reference-sources.md`.

**Correction (2026-09-07).** This paragraph previously claimed the triage "kept every copyrighted
sample out of the repo". That was not true, and it is worth saying so plainly rather than quietly
rewording it. Two separate sets of copyrighted material had been committed:

- Twelve ProPresenter sample files under `_temp/_ProPresenter Sample Files/`, including commercially
  published worship songs. Untracked in `cea84808` (issue #2096). (An earlier draft of this note said
  seventeen. The number of files git was actually tracking, counted from that commit, is twelve —
  there are more files in that folder on the developer's own machine, but only twelve were ever
  committed.)
- A database dump at `appWeb/.sql/.fulldata/ihymns-full.sql` holding the full lyrics of about 3,500
  songs, of which roughly 1,300 carried a copyright statement naming publishers such as Thankyou
  Music and Integrity Music. Untracked in the same batch.

Both were removed from the current files. **Untracking does not remove them from the project's
history**, which is a separate and much more expensive job — tracked in #2096. The statement above
now describes the reference fixtures under `tests/fixtures/propresenter/` only, which is what the
triage actually covered.

### Apple app (`appApple/`)

| Component | Version | Licence | Notes |
|---|---|---|---|
| **GRDB.swift** | 7.11.1 (exact-pinned, `Package.swift`) | MIT — © 2015-2025 Gwendal Roué | The offline cache engine (`IHPersistence`) — full-text search, on-disk migrations, Swift 6 concurrency support for saved songs, setlists, and favourites |
| **OpenDyslexic** | Regular/Bold/Italic/BoldItalic | **SIL Open Font License 1.1** — © 2019 Abbie Gonzalez, Reserved Font Name "OpenDyslexic" ([scripts.sil.org/OFL](https://scripts.sil.org/OFL)) | Bundled font for the dyslexia-friendly reading mode (`IHDesign/IHReadingMode.swift`'s `dyslexiaFontName`/`dyslexiaItalicFontName`), registered at launch via CoreText (`IHDesign/IHFonts.swift`). The four `.otf` files + the full licence text ship at `appApple/Packages/iHymnsKit/Sources/IHDesign/Resources/Fonts/` (incl. `OpenDyslexic-OFL.txt`) |
| **Bitter** (letter outlines only) | SemiBold | **SIL Open Font License 1.1** — Copyright 2011 The Bitter Project Authors (https://github.com/solmatas/BitterPro), Reserved Font Name "Bitter Pro" | The letters **i**, **H** and the name "iHymns" in the Hymn Board app icons and launch picture were drawn as outlines from Bitter. No font file is bundled or installed. Full licence text: `appApple/Brand/HymnBoard/OFL-Bitter.txt`; provenance: `appApple/Brand/HymnBoard/README.md` |

Surfaced to the user in-app via Settings → Legal → Acknowledgements
(`IHFeatures/AcknowledgementsView.swift`, backed by
`IHAppSupport/IHAcknowledgement.swift`'s `IHAcknowledgements.all()` — #190).

## 3. Song content — copyright

iHymns is a catalogue/reader; it **does not claim ownership of the hymns and
worship songs** it indexes. Lyric and music rights remain with their respective
authors, composers and publishers. The app models this explicitly:

- Per-song **public-domain** flags are tracked **independently** for lyrics and
  music (`tblSongs.LyricsPublicDomain` / `MusicPublicDomain`) — a song may be PD
  on one axis only.
- **CCLI** licence numbers, content **access tiers**, and per-song/per-songbook
  **content restrictions** gate display vs reproduction vs export
  (`checkContentAccess()`), so copyrighted material is shown only where permitted.
- Engraving/typesetting copyright on sheet music is distinct from the underlying
  composition and is tracked per-score where applicable.

Curators and importers must respect source licensing; imported content is queued
for review and never overwrites verified records (see the import pipeline).

## 4. Trademarks

"iHymns" and associated logos are trademarks of MWBM Partners Ltd. Third-party
names (CCLI, ProPresenter, OpenLP, MediaShout, EasyWorship, MuseScore,
MusicBrainz, Hymnary.org, etc.) are trademarks of their respective owners and are
used only for identification/interoperability.

---

_Questions about licensing or commercial use: contact the repository owner.
This document is informational and not legal advice._
