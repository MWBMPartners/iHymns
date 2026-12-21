# TestFlight "What to Test" text

Issue #2276 · D-013 (audiences), D-015 (servers), D-016 (alpha groups), D-017 (public-domain songs only). Paste into App Store Connect → TestFlight → "What to Test" for each build (limit 4000 characters; each block is far below). Do not put the build number in the text.

Fields that are the same for every channel: Beta App Description = the store description; Feedback email = **CREATE BEFORE SUBMIT** (owner); Marketing URL https://ihymns.app; Privacy Policy https://ihymns.app/privacy; Review sign-in = see `review-notes.md` (external groups only).

## Alpha (branch `alpha`; internal group and private external group; server dev.ihymns.app)

```
This is an early alpha build for named testers only. It talks to the development server (dev.ihymns.app), so accounts there are test data and may be reset at any time.

Please try:
1. Browse a songbook, search by title and by number, and filter by language.
2. Open a song: change the text size, show and hide chords, play audio and open sheet music where a song has them.
3. Save a few songs for offline reading, switch to flight mode and open them (Settings > Storage & Offline).
4. Sign in (Settings > Account), favourite a song, build a setlist, then check they appear on a second device.
5. Live tab: join with a code, and sign in and try Go Live.
6. On Apple TV, Apple Watch, Mac or Apple Vision Pro: open the app and use every tab. Note anything that cannot be reached with the remote, keyboard or hands.

Tell us: anything that crashes, looks cut off on your screen size, or is hard to read. Please say which device and OS version you used. If you see any song that is not an old public-domain hymn, tell us at once.
```

## Beta (branch `beta`; public TestFlight link with registration; server beta.ihymns.app)

```
Thank you for testing iHymns. This beta build uses the beta server (beta.ihymns.app); favourites and setlists there are for testing and may be cleared.

Please try:
1. Browse songbooks, search by title or number, and open a few songs.
2. Save a song for offline reading and open it without a connection.
3. Build a setlist, add songs, and share it.
4. Follow a live service by entering a code, if a leader has given you one.
5. Try Settings > Appearance (theme, colour-vision mode, dyslexia-friendly reading).

Use the TestFlight "Send Beta Feedback" button for problems, with a screenshot if you can. Tell us what you expected and what happened.
```

## Release candidate (branch `release-candidate`; public TestFlight link with registration; server rc.ihymns.app)

```
This is a release candidate: we plan to submit it to the App Store if no serious problem is found. It uses the release-candidate server (rc.ihymns.app).

Please check the basics carefully:
1. First launch and the welcome tour.
2. Browse, search, read a song, save it offline.
3. Sign in, sync favourites and setlists, sign out.
4. If you made a test account, delete it (Settings > Account > Delete Account).
5. Settings > Help, Legal and Acknowledgements open and read correctly.

Report anything that crashes, loses data or reads wrongly, using TestFlight feedback.
```

**NOT VERIFIED:** the rc server is not set up yet (D-015). Store builds only show public-domain songs once #2280 is built; until then these builds would show the whole catalogue (see the checklist). App Store Connect's wording rules were not checked live.
