# App Review notes (paste into App Store Connect → App Review Information → Notes)

Issue #2276 · Decisions D-013 to D-016. Fill every **CREATE BEFORE SUBMIT** item first. Never write a real password into this file or the repo: type it straight into App Store Connect.

## Sign-in information (App Store Connect fields)

| Field | Value |
|---|---|
| Sign-in required | Yes, but only for optional account features |
| User name | **CREATE BEFORE SUBMIT** (a dedicated review account, e.g. `appreview`; create it on the live site) |
| Password | **CREATE BEFORE SUBMIT** (typed into App Store Connect only; rotate after review) |
| Contact first name, last name, phone, email | **CREATE BEFORE SUBMIT** (owner) |

**Server-side step (owner):** the sign-in screen can show a "prove you are human" check (Cloudflare Turnstile). The review account must be exempt from it on the live site (D-015), or the reviewer cannot sign in.

## Notes to paste

iHymns is a reader for hymns and worship songs. The whole catalogue can be browsed and read without an account, so you can review most features straight away.

**What it is.** Public-domain hymnbooks, search, lyrics, favourites, setlists, offline saving, live services, an Apple TV app and a watch remote. It has no purchases, no subscriptions, no adverts and no payment screens.

**Where to look.**
1. Home, Songbooks and Search tabs: browse, search by title or number, filter by language. Open a song to read it; the toolbar changes text size and shows chords where a song has them.
2. Favourites and Setlists tabs: need the sign-in below. Add a song to a setlist from the song toolbar.
3. Live tab: "Join with a Code…" needs no account. A code is only valid while a service is open; to test it, sign in, tap "Go Live", and use the code it shows. **CREATE BEFORE SUBMIT:** confirm "Go Live" works for the review account.
4. Settings → Storage & Offline: songs saved for offline reading.
5. Settings → Account: sign in with the user name and password above.

**Account deletion.** Settings → Account → Delete Account (in the "Danger Zone" section). It asks for the account password (or an emailed code) and then deletes the account.

**Accounts.** Accounts are created on the iHymns website (ihymns.app), not in the app. The review account above already exists.

**Hardware features that cannot be tried on a single device.** The Apple TV app can be paired with an iPhone to act as a remote (Live tab → TV Remote, local network permission). The Apple Watch app is a remote that relays through the paired iPhone. A Live Activity shows the song being followed in a live session. If you cannot pair devices, the iPhone and iPad apps are fully usable on their own.

**Permissions.** Local network (TV remote, asked only when you use it) and camera (only to scan a pairing QR code from the TV). The app contains no code that asks for the notification permission. Analytics are off by default and need an explicit switch in Settings → Privacy.

**Song rights.** The store build shows only songs whose public-domain status has been confirmed (decision D-017); it does not show songs under copyright. **CREATE BEFORE SUBMIT:** do not submit until issue #2280 (the store builds ask the server for public-domain songs only, and the server enforces it) is done and checked on a real build.

**Privacy.** Policy: https://ihymns.app/privacy · Terms: https://ihymns.app/terms · Support: https://ihymns.app/help

## Public-domain songs only (#2280)

Store builds send the content-scope header and show only songs confirmed as
public domain. The App Review demo account MUST hold no licence and belong to no
organisation, and the free tier's "Copyrighted" ability must be OFF on
`/manage/tiers` (D-020), otherwise the reviewer would see copyrighted songs.
