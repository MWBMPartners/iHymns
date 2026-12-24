# D-044 · TV account sign-in, phone as remote, voice search

**Date:** 2026-12-24

**Question:** (1) Should the Apple TV app support iHymns accounts, with easy sign-in from a nearby Apple device, including a device using the same Apple ID? (2) Is the iPhone or iPad app meant to act as the remote for the TV app? (3) Should Siri (and, later on Android, Google's assistant) be able to find songs by voice?

**Answer:**
1. **Yes.** The TV app supports iHymns account sign-in, with the simplest route available: approval from an iPhone or iPad on the same network, and any Apple-provided sign-in sharing between devices on the same Apple ID that is allowed for apps like this. What Apple actually allows is to be checked before design (NOT yet verified). Once signed in, the TV "pulls in" the songs the account may see, exactly like the web app and every other native app. Only the App Store builds default to confirmed public-domain songs (D-017 to D-020).
2. **Yes, restated.** The phone or tablet app is the remote: search for songs, type song numbers, "fling" a song to the TV, and move between slides or verses within a song. This was the original idea and stays the main way to drive the TV.
3. **Yes, as far as the platforms allow.** Apple apps: Siri through App Intents and App Shortcuts, so a person can say words from a song (or a title or number) and open the matching song. "Sing it" matching depends on what Apple allows and on how good speech-to-words is; the planner is to say honestly what works. Android later (D-028): Google assistant actions, with the same honesty.

**Rules out:** treating the TV as a signed-out-only device; making the paired-phone remote an extra instead of the main control; promising tune recognition before it has been shown to work.

**Where:** epic #2331, the plan `docs/plans/apple-tv-programme.md` (to be written); LAN remote code in `appApple/Packages/iHymnsKit/Sources/IHLive/LANRemote/`; rules #55 and #56 for per-device sign-in.

**Supersedes:** Nothing.

**Related:** D-043 (design direction), D-028 (Android last), D-036 (sign-in choices).
