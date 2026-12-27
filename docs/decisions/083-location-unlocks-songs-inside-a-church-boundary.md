# D-083 · Location can unlock songs inside a church's boundary, when the church opts in

**Date:** 2026-12-27

**Question:** Should the apps open access to the songs a church's licence covers automatically when the person is inside that church's boundary (and during its service times), as well as through the rotating on-screen code?

**Answer:** Yes. A church draws its boundary (and optional service times) on the website's admin pages and ticks a box accepting that a phone's location is a convenience check that can be faked. Inside the boundary, songs open automatically on the website and the Apple apps (and native apps later). The code stays as the sturdier fallback, and the church can switch location off or require the code. The check is made on the server, only with the reader's permission, coarsely, and the position is not stored.

**Rules out:** Location that opens anything with no church opt-in; location that only pre-fills the join code; requiring a second proof (such as a registered Wi-Fi network).

**Where:** #2386.

**Supersedes:** Nothing.

**Note:** this changes the repository rule (#26 in `.claude/CLAUDE.md`) that said never to use location as the gate, which was a design stance and not a decision record.

**Related:** D-017, D-018, D-019, D-020.
