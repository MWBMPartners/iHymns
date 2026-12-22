# D-038 · Set lists in a service: six details settled

**Date:** 2026-12-22

**Question:** Six details the build plan (`docs/plans/set-list-service-2305.md`) needed before the build: edits from another device, what a limited follower sees as "Next", songs not placed in a plan step, pedal behaviour, what the projector shows for a cue card, and the starting value of the Apple "Swipe to change song" setting.

**Answer:**
1. Changes made on another device during a service show within about 30 seconds, through a quiet background check that runs only while Service mode is open, with a note such as "Order changed: Next is now X".
2. A follower whose app may not show the next song (store apps show public-domain songs only, D-017; some songs need a church licence) sees "Next: song 4 of 7" with no title.
3. Songs not placed in any step of a service plan run after the last step, and "Start service" shows a warning naming them.
4. In Service mode a pedal or MIDI controller press scrolls a screenful; verse-by-verse jumping (#1267) stays available as a choice in Settings.
5. For a cue card (Prayer, Sermon…) the projector shows the step name in large text; the B key still blanks the screen.
6. The Apple "Swipe to change song" setting starts switched on.

**Rules out:** Showing a next-song title the follower's app may not show (would break D-017); dropping unplaced songs silently; removing verse-jumping for existing pedal users.

**Where:** #2305; plan `docs/plans/set-list-service-2305.md`.

**Supersedes:** Nothing. It adds detail to the earlier set-list decision and replaces none of it.
