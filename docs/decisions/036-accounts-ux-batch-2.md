# D-036 · Accounts UX: sync, conflicts, undo, requests, Apple parity, VoiceOver, extras

**Date:** 2026-12-22

**Question:** How should sync status, conflicts, undo, request updates, Apple account features and accessibility work?

**Answer:** Passkeys and authenticator-app codes wait for the owner's SIGNula.id single sign-on; iHymns sign-in is built so it can plug in later (supersedes the open part of D-035; the owner should say roughly when SIGNula.id will exist). Web shows a sync status line in the account menu and Settings ("Synced 2 min ago", "3 changes waiting", "Offline", "Couldn't sync: Retry"). Newest change wins, with a short note and the overwritten version kept 30 days under "Earlier versions". Set lists and favourites get a 10-second Undo message plus a "Recently deleted" area for set lists kept 30 days. Song-request changes: email only if the requester gave an email and ticked "Tell me", an "Updated" dot, an "Open song" link when Added, and a separate "Message to requester" box for curators (staff notes stay private). Apple apps build natively: create account, forgot password, edit profile, change password, download my data, My requests, duplicate set list. VoiceOver labels and hints on the account, settings, favourites, set list and sign-in screens, with an automatic check that fails the build on an unlabelled icon-only button. Extras approved: merging on sign-in (ask before adding local favourites to the account), security emails with a "This wasn't me" link, history controls (pause, clear, remove one), and a signed-in devices list on Apple.

**Rules out:** Building passkeys or 2FA inside iHymns before SIGNula.id; silent overwrites with no earlier version; opening the website inside the app for account tasks.

**Where:** #2300.

**Supersedes:** D-035, in part (the open passkeys/2FA question only).
