# D-128 · Offline download in the background: the six owner answers

**Date:** 2026-12-28

**Question:** For saving songbooks for offline use in the background (plan `docs/plans/offline-background-download-2416.md`): mobile data, cancelling, the Lock Screen card, server pushes to the card, a finish alert, and whose card to use.

**Answer:**
1. Mobile data: song words download on any connection; audio and sheet music wait for Wi-Fi by default. This is a setting each person can change (allow everything on mobile data, or Wi-Fi only for everything).
2. Cancelling keeps the songs already saved, with a message such as "412 songs kept" and a Remove button.
3. Download progress shows on the Lock Screen and in the Dynamic Island by default, with a switch in Settings. The card shows the songbook name and a count, never song titles.
4. Our server may push live updates to the card while the app is asleep, but only as a setting each person can turn on or off. The privacy page must say what the phone tells the server.
5. A finish alert is off by default, with a "Tell me when it finishes" switch; permission is asked only when it is turned on.
6. On iPhone and iPad, Apple's own progress card first and our own as the backup.

**Rules out:** Surprise mobile-data use for audio or sheet music; removing saved songs on cancel; pushing download details to our server for anyone who has not chosen it; asking for notification permission at the first download.

**Where:** Not built yet (#2416). Answer 4 differs from the planner's recommendation (no push), so the plan's push step needs a per-person switch and a privacy-page change.

**Supersedes:** Nothing.

**Related:** D-125, #2416.
