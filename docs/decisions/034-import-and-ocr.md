# D-034 · Import and OCR of songbooks (Internet Archive, PDFs, images, sheet music)

**Date:** 2026-12-22

**Question:** How do we finish importing songbook content from Internet Archive and from PDFs, images and sheet music?

**Answer:** One shared import inbox. Internet Archive (IA) first, then the owner's own PDFs and images, in the same inbox and review screens. Text recognition can run three ways (an admin chooses): a small helper app on a Mac using Apple's text recognition (a Windows helper is also wanted), a paid cloud OCR service called by the server, or in the browser (Tesseract.js). Two-column pages use IA's word-position files fetched one page at a time, with the Mac helper as the fallback. A book may be imported only with evidence it is out of copyright (IA's copyright field or a publication date of 1930 or earlier) plus a logged "I have checked" tick; an admin may override with a written reason and carries the responsibility. New and corrected songs for a book already live wait in the import inbox (page image beside the text); corrections go to the lyrics review queue. Sheet music: attach the scanned page, and also try recognising notes into MusicXML with Audiveris (AGPL licence approved only as a separate local tool, never inside the website; results marked Experimental and checked by a person). Curators find books by pasting a link or ID or searching IA by title; several IA items can be tied to one book. The source of imported words is recorded for staff only. Extras approved: real test books kept as automatic tests, a progress page per book, highlighting likely misread words, and a Windows helper. The live smoke test (#1803) is run first from the build Mac, then the owner does one click-through on alpha.

**Rules out:** Importers confirming public domain (D-017 to D-020, rule #57); auto-approving any song; importing with no book-level check unless an admin overrides; a public source credit (for now); embedding Audiveris in the website.

**Where:** #1766 (epic), #1803. Duplicate #2303 closed.

**Supersedes:** Nothing.

**Superseded in part by:** D-186 (only the out-of-copyright evidence, the 1930 year and the override; the rest stands).
