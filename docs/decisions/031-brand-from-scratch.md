# D-031 · Brand: a new identity from scratch, shared tokens, one icon set

**Date:** 2026-12-22

**Question:** Finish an earlier Claude Design attempt or rebrand?

**Answer:** Start from scratch (the owner found an earlier attempt but is not committed to it). New identity: colour, wordmark and icon. One brand colour, logo and type across web and apps, with native controls on each platform. One design-tokens file with a generator writing web CSS, Swift and Android values, plus a CI check that fails on drift (also adds a spacing scale). System fonts plus one free-licence (OFL) brand font for headings and the wordmark only; lyrics stay in a system font. Bootstrap Icons on all web pages (apps keep their built-in icons). New app icon and favicon, which replaces the "no new icon design" part of D-014. Song Editor list columns are fixed now as a plain bug (v2 `sidebar.js` songRowLabel, restore the fixed-width right-aligned number column). Admin teal buttons and the purple favicon go away with the rebrand.

**Rules out:** Building from the earlier Claude Design attempt; per-platform brand colours; hand-copied colour values.

**Where:** #2298.

**Supersedes:** D-014, in part (the "no new icon design" rule only).
